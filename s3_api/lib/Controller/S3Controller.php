<?php

declare(strict_types=1);

namespace OCA\S3Api\Controller;

use OCA\S3Api\Db\Bucket;
use OCA\S3Api\Http\S3HeartbeatResponse;
use OCA\S3Api\Http\S3ObjectResponse;
use OCA\S3Api\Service\BodyHash;
use OCA\S3Api\Service\BucketService;
use OCA\S3Api\Service\ChunkSignatureVerifier;
use OCA\S3Api\Service\ContentAccess;
use OCA\S3Api\Service\CorsConfigException;
use OCA\S3Api\Service\CorsService;
use OCA\S3Api\Service\EtagService;
use OCA\S3Api\Service\HashFilter;
use OCA\S3Api\Service\ReadDigest;
use OCA\S3Api\Service\KeyRules;
use OCA\S3Api\Service\MultipartService;
use OCA\S3Api\Service\ObjectLockService;
use OCA\S3Api\Service\PayloadIntegrity;
use OCA\S3Api\Service\S3AuthException;
use OCA\S3Api\Service\S3AuthService;
use OCA\S3Api\Service\S3RequestBody;
use OCA\S3Api\Service\S3ResponseBuilder;
use OCA\S3Api\Service\TempFiles;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Lock\LockedException;
use OCP\Security\Bruteforce\IThrottler;
use Psr\Log\LoggerInterface;

class S3Controller extends Controller {

	/** S3's limit on the keys in one DeleteObjects request. */
	private const MAX_DELETE_KEYS = 1000;

	/** S3's limit on the parts of one multipart upload. */
	private const MAX_COMPLETE_PARTS = 10000;

	/**
	 * Largest object one PUT, and largest part one UploadPart, may carry: 5
	 * GiB, as on S3. Anything bigger goes up as a multipart upload. The body
	 * passes through the temp directory before Nextcloud stores it, so
	 * without a bound one request could fill that directory for the whole
	 * instance, whatever the uploader's quota.
	 */
	private const MAX_OBJECT_BYTES = 5 * 1024 * 1024 * 1024;

	/**
	 * Largest XML body accepted, before parsing. A full DeleteObjects (1000
	 * keys of up to 1024 bytes) or CompleteMultipartUpload (10000 parts)
	 * stays well below it. The body is held in memory and parsed into a tree
	 * several times its size, and post_max_size does not apply to a raw
	 * `application/xml` body -- without this the web server's limit is the
	 * only one.
	 */
	private const MAX_XML_BODY_BYTES = 4 * 1024 * 1024;

	/**
	 * Brute force protection bucket for failed credentials. Nextcloud delays
	 * further requests from an address that keeps failing, per action, so
	 * this slows guessing at keys without touching the login's own counter.
	 */
	private const THROTTLE_ACTION = 's3_api_auth';

	/**
	 * Seconds between the heartbeats of a CompleteMultipartUpload that takes
	 * long, see S3HeartbeatResponse. Well below the 60 s that nginx, Apache
	 * and most load balancers wait for a response by default. Admins can
	 * change it in config.php: `occ config:system:set
	 * s3_api.heartbeat_interval --type=integer --value=N`.
	 */
	private const HEARTBEAT_INTERVAL = 10;

	/**
	 * When a waiting CompleteMultipartUpload breaks another one's lock on
	 * the same upload, past the lease its size earns: as for object locks.
	 */
	private const COMPLETE_LOCK_STALE_SECONDS = 900;

	/** Auth failures that are a wrong guess, as opposed to a stale clock. */
	private const THROTTLED_CODES = ['InvalidAccessKeyId', 'SignatureDoesNotMatch'];

	/**
	 * Chunk signature chain for this request, when it carries signed chunks.
	 *
	 * Set once the request is authenticated, read by the handlers that consume a
	 * body. Safe as state because a controller instance serves one request.
	 */
	private ?ChunkSignatureVerifier $chunkVerifier = null;

	/**
	 * Lower-case names of the headers the request signed, and the access
	 * key it authenticated with. Request state like $chunkVerifier.
	 *
	 * @var string[]
	 */
	private array $signedHeaders = [];

	private string $accessKey = '';

	/** Whether the request's own signature checked out. */
	private bool $authenticated = false;

	/**
	 * The query parameters, as S3AuthService parsed them for the signature.
	 * Request state like $chunkVerifier.
	 *
	 * @var array<string, string>
	 */
	private array $query = [];

	/**
	 * The bucket the request authenticated for and addressed, once
	 * dispatch() has established both: its CORS rules, and only its, apply
	 * to the response. Request state like $chunkVerifier.
	 */
	private ?Bucket $resolvedBucket = null;

	public function __construct(
		string $appName,
		IRequest $request,
		private S3AuthService $authService,
		private BucketService $bucketService,
		private S3ResponseBuilder $responseBuilder,
		private S3RequestBody $requestBody,
		private EtagService $etagService,
		private MultipartService $multipartService,
		private ObjectLockService $objectLock,
		private TempFiles $tempFiles,
		private IEventDispatcher $eventDispatcher,
		private IFilenameValidator $filenameValidator,
		private IConfig $config,
		private IThrottler $throttler,
		private IUserManager $userManager,
		private IUserSession $userSession,
		private IAppManager $appManager,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	// The handlers take no parameters, on purpose: the routed `{path}` is
	// not used. Asking the framework for any parameter makes it decode the
	// body of a PUT sent as `application/json` or
	// `application/x-www-form-urlencoded` -- the default of `curl
	// --data-binary`, and what rclone sends for `.json` files -- and a
	// `path` in that body replaced the route's. See requestedPath().
	//
	// That alone does not keep such a body out of memory: whoever calls
	// getParam() first triggers the decoding, and the Text app does so
	// whenever a file is written (DocumentService's constructor), for
	// WebDAV just the same. A JSON body large enough then ends in a fatal
	// error in Nextcloud itself; see the README.

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function listBucketsOrRoot(): Response {
		return $this->handleRequest();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function handleGet(): Response {
		return $this->handleRequest();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function handlePut(): Response {
		return $this->handleRequest();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function handleDelete(): Response {
		return $this->handleRequest();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function handlePost(): Response {
		return $this->handleRequest();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function handleHead(): Response {
		return $this->handleRequest();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: self::THROTTLE_ACTION)]
	public function handleHeadRoot(): Response {
		return $this->handleRequest();
	}

	/**
	 * CORS preflight. Unauthenticated by nature, so not throttled: every
	 * browser request across origins starts with one.
	 *
	 * Bucket names are unique per user only, and the preflight names no
	 * user. So the rules of every bucket by that name with CORS switched on
	 * are asked, oldest bucket first, and the first rule that allows the
	 * request answers. That is safe because a preflight grants nothing: the
	 * request that follows still needs a signature, and its response is
	 * checked against the rules of the bucket it authenticated for alone
	 * (addCorsHeaders()). At worst a browser sends a request that then
	 * cannot read its answer.
	 *
	 * Every refusal is the same 403, whether the bucket does not exist, has
	 * CORS off or no rule allows the request, so a refusal tells nothing
	 * about which bucket names exist. A 200 does tell that some bucket by
	 * that name lets this origin in -- for a `*` rule, any origin. That is
	 * what CORS is: the rules are public by design, and nothing is reached
	 * without a key.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function handleOptions(): Response {
		$bucketName = $this->bucketNameOf($this->requestedPath());
		$origin = (string)$this->request->getHeader('Origin');
		$method = (string)$this->request->getHeader('Access-Control-Request-Method');
		$requestHeaders = CorsService::parseRequestHeaders((string)$this->request->getHeader('Access-Control-Request-Headers'));

		$rule = null;
		if ($bucketName !== null && $origin !== '' && $method !== '') {
			try {
				$rule = $this->matchAnyBucket($bucketName, $origin, $method, $requestHeaders);
			} catch (\Throwable $e) {
				// Same 403 as any refusal, not the framework's HTML 500.
				$this->logger->error('Could not evaluate the CORS rules', ['app' => 's3_api', 'exception' => $e]);
			}
		}

		if ($rule === null) {
			$response = $this->errorResponse(
				'AccessForbidden',
				'CORSResponse: This CORS request is not allowed. This is usually because the evaluation of Origin, request method / Access-Control-Request-Method or Access-Control-Request-Headers are not whitelisted by the resource\'s CORS spec.',
				'',
				Http::STATUS_FORBIDDEN,
			);
		} else {
			$response = new DataDisplayResponse('', Http::STATUS_OK);
			foreach (CorsService::preflightHeaders($rule, $origin, $requestHeaders) as $name => $value) {
				$response->addHeader($name, $value);
			}
		}
		$response->addHeader('Vary', CorsService::VARY_PREFLIGHT);
		return $response;
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function handleOptionsRoot(): Response {
		return $this->handleOptions();
	}

	private function handleRequest(): Response {
		$requested = $this->requestedPath();
		// For the error responses' <Resource>.
		$path = $requested ?? '';
		try {
			$response = $this->dispatch($requested);
		} catch (\Throwable $e) {
			$response = $this->exceptionResponse($e, '/' . $path);
		}

		// Before the HEAD stripping below, which copies the headers.
		$this->addCorsHeaders($response, $requested);

		// A client that got its secret wrong for a while, and now has it
		// right, should not keep paying for that until the attempts age
		// out. Only once the whole request went through -- a chunk
		// signature fails past authentication -- and only this key's own
		// failures, by the metadata errorResponse() throttles with:
		// holding one valid key does not wipe the guesses at others.
		// Asked first: with the database backend the check is a read, the
		// reset a delete, and almost every request has nothing to reset.
		if ($this->authenticated && !$response->isThrottled() && $response->getStatus() < 400
			&& $this->throttler->getDelay($this->request->getRemoteAddress(), self::THROTTLE_ACTION) > 0) {
			$this->throttler->resetDelay(
				$this->request->getRemoteAddress(),
				self::THROTTLE_ACTION,
				['accessKey' => $this->accessKey],
			);
		}

		// A response to HEAD must not carry a body. Error paths build XML
		// bodies, so strip them centrally instead of relying on every caller.
		if ($this->request->getMethod() === 'HEAD' && $response instanceof DataDisplayResponse) {
			$stripped = new DataDisplayResponse('', $response->getStatus());
			foreach ($response->getHeaders() as $name => $value) {
				if (strtolower($name) === 'content-length') {
					continue;
				}
				$stripped->addHeader($name, $value);
			}
			if ($response->isThrottled()) {
				$stripped->throttle($response->getThrottleMetadata());
			}
			return $stripped;
		}

		return $response;
	}

	/**
	 * The bucket a request path names, or null for the endpoint itself and
	 * for a path requestedPath() could not account for.
	 */
	private function bucketNameOf(?string $path): ?string {
		if ($path === null || $path === '') {
			return null;
		}
		$slash = strpos($path, '/');
		return $slash === false ? $path : substr($path, 0, $slash);
	}

	/**
	 * The first rule of any user's CORS-enabled bucket by this name that
	 * allows the request. See handleOptions() for why that is enough.
	 *
	 * @param list<string> $requestHeaders
	 * @return array<string, mixed>|null
	 */
	private function matchAnyBucket(string $bucketName, string $origin, string $method, array $requestHeaders): ?array {
		foreach ($this->bucketService->corsBucketsByName($bucketName) as $bucket) {
			$rule = CorsService::match($bucket->getCorsRuleList() ?? [], $origin, $method, $requestHeaders);
			if ($rule !== null) {
				return $rule;
			}
		}
		return null;
	}

	/**
	 * CORS headers on the answer to an actual request, error or not -- a
	 * browser client needs to read a 412 or a 404 just as much.
	 *
	 * Once dispatch() resolved the bucket for an authenticated request,
	 * only that bucket's rules apply, and only with CORS switched on.
	 * Before that -- a bad signature, a bucket the key does not reach -- the
	 * request is answered as a preflight would be, so the client sees the
	 * S3 error instead of an opaque network failure.
	 *
	 * `Vary: Origin` goes on every response for a bucket, CORS or not, with
	 * an Origin or without: it is never wrong, and setting it only where
	 * CORS is on would tell who has it on.
	 */
	private function addCorsHeaders(Response $response, ?string $path): void {
		$bucketName = $this->bucketNameOf($path);
		if ($bucketName === null) {
			return;
		}
		$response->addHeader('Vary', CorsService::VARY_ACTUAL);

		$origin = (string)$this->request->getHeader('Origin');
		if ($origin === '') {
			return;
		}
		$method = $this->request->getMethod();

		try {
			if ($this->resolvedBucket !== null) {
				$rule = $this->resolvedBucket->isCorsEnabled()
					? CorsService::match($this->resolvedBucket->getCorsRuleList() ?? [], $origin, $method, [])
					: null;
			} else {
				$rule = $this->matchAnyBucket($bucketName, $origin, $method, []);
			}
		} catch (\Throwable $e) {
			// The response itself is fine; without the headers the browser
			// will not hand it over, which is the safe way to fail.
			$this->logger->error('Could not evaluate the CORS rules', ['app' => 's3_api', 'exception' => $e]);
			return;
		}

		if ($rule !== null) {
			foreach (CorsService::responseHeaders($rule, $origin) as $name => $value) {
				$response->addHeader($name, $value);
			}
		}
	}

	/**
	 * The S3 error for an exception a handler did not catch itself.
	 */
	private function exceptionResponse(\Throwable $e, string $resource): Response {
		if ($e instanceof S3AuthException) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}
		if ($e instanceof LockedException) {
			// Nextcloud's locking surfaces as 423, which S3 clients treat as a
			// permanent failure. 503 is the retryable equivalent.
			return $this->errorResponse('SlowDown', 'The resource is locked, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
		}
		if ($e instanceof InvalidPathException) {
			// A name Nextcloud will not store: too long for one path segment, a
			// reserved name, a character the admin has forbidden.
			return $this->errorResponse('InvalidArgument', 'The specified key is not valid', $resource, Http::STATUS_BAD_REQUEST);
		}
		if ($e instanceof NotPermittedException || $e instanceof ForbiddenException) {
			// The bucket folder is a read-only share, the quota is used up, an
			// access control rule applies, or Nextcloud refused the name (such
			// as `.htaccess`). The client's doing, not a server fault.
			return $this->errorResponse('AccessDenied', 'Access Denied', $resource, Http::STATUS_FORBIDDEN);
		}

		// Without this the framework renders an HTML error page, which no S3
		// client can parse, and the failure looks like a protocol error
		// rather than a server fault.
		$this->logger->error('Unhandled error serving S3 request', [
			'app' => 's3_api',
			'exception' => $e,
		]);
		return $this->errorResponse('InternalError', 'We encountered an internal error, please try again', $resource, Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	/**
	 * @param string|null $path from requestedPath(): '' for the endpoint
	 *        itself, null when the URI could not be accounted for
	 */
	private function dispatch(?string $path): Response {
		try {
			$auth = $this->authService->authenticate($this->request);
		} catch (S3AuthException $e) {
			// For the log and the throttle in errorResponse(), which handles
			// wrong guesses.
			$this->accessKey = $e->getAccessKey() ?? '';
			if (!in_array($e->getS3Code(), self::THROTTLED_CODES, true)) {
				$this->logger->info('S3 request refused', [
					'app' => 's3_api',
					'code' => $e->getS3Code(),
					'accessKey' => $this->accessKey,
					'remoteAddress' => $this->request->getRemoteAddress(),
				]);
			}
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), '/' . ($path ?? ''), $e->getHttpStatus());
		}

		// The key's owner as the user of this request, for this request
		// only: without one, every check that asks who is acting -- a
		// workflow rule on group membership (files_accesscontrol), the
		// author of a file version, activity, the audit log -- saw nobody.
		$owner = $this->userManager->get($auth['userId']);
		if ($owner === null) {
			return $this->errorResponse('InvalidAccessKeyId', 'The access key ID you provided does not exist in our records', '/' . ($path ?? ''), Http::STATUS_FORBIDDEN);
		}
		// An app restricted to groups is still routed for a request without
		// a session, as every S3 request is: the restriction has to be
		// checked here, or it did not apply to S3 at all.
		if (!$this->appManager->isEnabledForUser('s3_api', $owner)) {
			return $this->errorResponse('AccessDenied', 'The S3 API is not enabled for this account', '/' . ($path ?? ''), Http::STATUS_FORBIDDEN);
		}
		$this->userSession->setVolatileActiveUser($owner);

		// Set for this request only; the controller is instantiated per request.
		$this->authenticated = true;
		$this->chunkVerifier = $auth['chunkVerifier'];
		$this->signedHeaders = $auth['signedHeaders'];
		$this->accessKey = $auth['accessKey'];
		$this->query = $auth['query'];

		$userId = $auth['userId'];
		$permission = $auth['permission'];
		$method = $this->request->getMethod();

		if ($path === null) {
			return $this->errorResponse('InvalidURI', "Couldn't parse the specified URI", '/', Http::STATUS_BAD_REQUEST);
		}

		// Parse bucket and key from path
		if ($path === '') {
			// ListBuckets
			if ($method === 'GET') {
				return $this->listBuckets($userId, $auth['bucketId']);
			}
			return $this->errorResponse('MethodNotAllowed', 'Method not allowed', '/', Http::STATUS_METHOD_NOT_ALLOWED);
		}
		$slashPos = strpos($path, '/');
		if ($slashPos === false) {
			$bucketName = $path;
			$objectKey = '';
		} else {
			$bucketName = substr($path, 0, $slashPos);
			$objectKey = substr($path, $slashPos + 1);
		}

		// A key reaches exactly one bucket. Any other name gets the same answer
		// whether or not the owner has a bucket by that name: telling the two
		// apart would let a key enumerate its owner's other buckets, which
		// ListBuckets deliberately does not reveal.
		//
		// Before the key checks: from here on only this bucket's CORS rules
		// apply to the response, an error about the key included, never
		// those of another user's bucket by the same name.
		$bucket = $this->bucketService->getBucketByName($userId, $bucketName);
		if ($bucket === null || $auth['bucketId'] !== $bucket->getId()) {
			return $this->errorResponse('NoSuchBucket', 'The specified bucket does not exist', '/' . $bucketName, Http::STATUS_NOT_FOUND);
		}
		$this->resolvedBucket = $bucket;

		if (strlen($objectKey) > KeyRules::MAX_KEY_BYTES) {
			return $this->errorResponse('KeyTooLongError', 'Your key is too long', '/' . $bucketName, Http::STATUS_BAD_REQUEST);
		}

		if ($objectKey !== '' && !$this->isUsableKey($objectKey)) {
			return $this->errorResponse('InvalidArgument', 'The specified key is not valid', '/' . $bucketName . '/' . $objectKey, Http::STATUS_BAD_REQUEST);
		}

		// By the folder's file id, not its path: see BucketService.
		$bucketFolder = $this->bucketService->resolveFolder($bucket);
		if ($bucketFolder === null) {
			return $this->errorResponse('NoSuchBucket', 'Bucket folder not found', '/' . $bucketName, Http::STATUS_NOT_FOUND);
		}

		$query = $this->query;

		if ($objectKey === '') {
			return $this->dispatchBucket($method, $query, $userId, $bucket, $bucketFolder, $bucketName, $permission);
		}

		return $this->dispatchObject($method, $query, $bucket, $bucketFolder, $bucketName, $objectKey, $permission);
	}

	/**
	 * Bucket-level requests.
	 *
	 * @param array<string, string> $query
	 */
	private function dispatchBucket(
		string $method,
		array $query,
		string $userId,
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $permission,
	): Response {
		$resource = '/' . $bucketName;

		// Subresources have to be recognised explicitly. Falling through to the
		// default handler would answer a request for, say, ?versioning with an
		// object listing, which clients then misparse. `cors` is handled
		// here, on the bucket; on an object it stays NotImplemented, through
		// unsupportedSubresource().
		foreach (['uploads', 'delete', 'location', 'versioning', 'cors'] as $known) {
			if (!array_key_exists($known, $query)) {
				continue;
			}

			return match (true) {
				$known === 'uploads' && $method === 'GET' => $this->listMultipartUploads($bucket, $bucketName, $query, $permission),
				$known === 'delete' && $method === 'POST' => $this->deleteObjects($bucketFolder, $bucketName, $permission),
				$known === 'location' && $method === 'GET' => $this->xmlResponse($this->responseBuilder->locationXml()),
				$known === 'versioning' && $method === 'GET' => $this->xmlResponse($this->responseBuilder->versioningXml()),
				$known === 'cors' && $method === 'GET' => $this->getBucketCors($bucket, $resource),
				$known === 'cors' && $method === 'PUT' => $this->putBucketCors($bucket, $resource, $permission),
				$known === 'cors' && $method === 'DELETE' => $this->deleteBucketCors($bucket, $resource, $permission),
				default => $this->errorResponse('MethodNotAllowed', 'Method not allowed', $resource, Http::STATUS_METHOD_NOT_ALLOWED),
			};
		}

		$unsupported = $this->unsupportedSubresource($query, $resource);
		if ($unsupported !== null) {
			return $unsupported;
		}

		return match ($method) {
			'GET' => $this->listObjects($userId, $bucket, $bucketFolder),
			// HeadBucket: existence and access were already established above.
			'HEAD' => new DataDisplayResponse('', Http::STATUS_OK),
			default => $this->errorResponse('MethodNotAllowed', 'Method not allowed', $resource, Http::STATUS_METHOD_NOT_ALLOWED),
		};
	}

	/**
	 * Object-level requests.
	 *
	 * @param array<string, string> $query
	 */
	private function dispatchObject(
		string $method,
		array $query,
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		// There are no versions, so the only version an object has is the
		// `null` one, as on an unversioned S3 bucket. Any other id used to be
		// ignored: a DELETE meant for one old version took the object.
		$versionId = $query['versionId'] ?? null;
		if ($versionId !== null && $versionId !== 'null') {
			return $this->errorResponse('InvalidArgument', 'Invalid version id specified', $resource, Http::STATUS_BAD_REQUEST);
		}

		$guarantee = $this->unsupportedGuarantee();
		if ($guarantee !== null) {
			return $this->errorResponse('NotImplemented', 'The ' . $guarantee . ' header is not supported', $resource, Http::STATUS_NOT_IMPLEMENTED);
		}

		// Everything that can write to the key: PutObject, CopyObject, and
		// the multipart calls, which store under it in the end. Reads and
		// deletes still reach a name stored some other way.
		if ($method === 'PUT' || $method === 'POST') {
			$this->assertWritableKey($objectKey);
		}

		// Multipart upload subresources.
		if (array_key_exists('uploads', $query) && $method === 'POST') {
			return $this->createMultipartUpload($bucket, $bucketFolder, $bucketName, $objectKey, $permission);
		}

		$uploadId = $query['uploadId'] ?? null;
		if ($uploadId !== null) {
			$partNumber = $query['partNumber'] ?? null;

			$copySource = trim((string)$this->request->getHeader('x-amz-copy-source'));

			return match (true) {
				$method === 'PUT' && $partNumber === null => $this->errorResponse('InvalidRequest', 'partNumber is required', $resource, Http::STATUS_BAD_REQUEST),
				// UploadPartCopy: a part sourced from another object rather than
				// from the request body.
				$method === 'PUT' && $copySource !== '' => $this->uploadPartCopy($bucket, $bucketFolder, $bucketName, $objectKey, $uploadId, $partNumber, $copySource, $permission),
				$method === 'PUT' => $this->uploadPart($bucket, $bucketFolder, $bucketName, $objectKey, $uploadId, $partNumber, $permission),
				$method === 'POST' => $this->completeMultipartUpload($bucket, $bucketFolder, $bucketName, $objectKey, $uploadId, $permission),
				$method === 'DELETE' => $this->abortMultipartUpload($bucket, $bucketFolder, $bucketName, $objectKey, $uploadId, $permission),
				$method === 'GET' => $this->listParts($bucket, $bucketFolder, $bucketName, $objectKey, $uploadId, $query, $permission),
				default => $this->errorResponse('MethodNotAllowed', 'Method not allowed', $resource, Http::STATUS_METHOD_NOT_ALLOWED),
			};
		}

		// A multipart call that lost its uploadId, or `?uploads` with another
		// method, would otherwise be served as PutObject or GetObject: a
		// single part stored as the whole object, replacing it. GET and HEAD
		// with partNumber read one part on S3; here they are served the
		// whole object as before, which writes nothing.
		if (array_key_exists('uploads', $query)
			|| ($method !== 'GET' && $method !== 'HEAD' && array_key_exists('partNumber', $query))) {
			return $this->errorResponse('InvalidRequest', 'Multipart requests need an uploadId; ?uploads is for POST only', $resource, Http::STATUS_BAD_REQUEST);
		}

		$unsupported = $this->unsupportedSubresource($query, $resource);
		if ($unsupported !== null) {
			return $unsupported;
		}

		$copySource = trim((string)$this->request->getHeader('x-amz-copy-source'));

		return match (true) {
			$method === 'GET' => $this->getObject($bucketFolder, $objectKey, $bucketName),
			$method === 'HEAD' => $this->headObject($bucketFolder, $objectKey, $bucketName),
			// CopyObject is a PUT that names a source instead of sending a body.
			// Treating it as a plain PUT would truncate the target to nothing.
			$method === 'PUT' && $copySource !== '' => $this->copyObject($bucketFolder, $bucketName, $objectKey, $copySource, $permission),
			$method === 'PUT' => $this->putObject($bucketFolder, $objectKey, $bucketName, $permission),
			$method === 'DELETE' => $this->deleteObject($bucketFolder, $objectKey, $bucketName, $permission),
			default => $this->errorResponse('MethodNotAllowed', 'Method not allowed', $resource, Http::STATUS_METHOD_NOT_ALLOWED),
		};
	}

	/**
	 * The first header that asks for a guarantee this store cannot give, or
	 * null. Ignoring them answered 200, and the client believed the object
	 * encrypted with its own or a KMS key, under retention or hold, or a
	 * delete bound to a condition it then ran without.
	 *
	 * By prefix, so variants AWS adds later are refused too. Not refused:
	 * `x-amz-server-side-encryption: AES256`, encryption with keys the
	 * server manages -- the Terraform/OpenTofu S3 backend sends it with
	 * `encrypt = true`; at rest, that is Nextcloud's server-side encryption
	 * or the disk's, the admin's choice.
	 */
	private function unsupportedGuarantee(): ?string {
		$prefixes = [
			'x-amz-server-side-encryption-',
			'x-amz-copy-source-server-side-encryption-',
			'x-amz-object-lock-',
			'x-amz-if-match-',
		];
		foreach (array_keys($_SERVER) as $name) {
			if (!is_string($name) || !str_starts_with($name, 'HTTP_X_AMZ_')) {
				continue;
			}
			$header = strtolower(str_replace('_', '-', substr($name, 5)));
			foreach ($prefixes as $prefix) {
				if (str_starts_with($header, $prefix)) {
					return $header;
				}
			}
		}

		$sse = strtolower(trim((string)$this->request->getHeader('x-amz-server-side-encryption')));
		if ($sse !== '' && $sse !== 'aes256') {
			return 'x-amz-server-side-encryption';
		}
		return null;
	}

	/**
	 * Reject subresources we do not implement instead of silently treating the
	 * request as an operation on the object itself.
	 *
	 * @param array<string, string> $query
	 */
	private function unsupportedSubresource(array $query, string $resource): ?Response {
		$unsupported = [
			'acl', 'tagging', 'lifecycle', 'policy', 'cors', 'website',
			'replication', 'encryption', 'notification', 'logging',
			'accelerate', 'requestPayment', 'analytics', 'inventory',
			'metrics', 'object-lock', 'legal-hold', 'retention',
			'attributes', 'select', 'torrent', 'restore', 'publicAccessBlock',
			'ownershipControls', 'intelligent-tiering', 'versions',
		];

		foreach ($unsupported as $name) {
			if (array_key_exists($name, $query)) {
				return $this->errorResponse(
					'NotImplemented',
					'The requested subresource "' . $name . '" is not implemented',
					$resource,
					Http::STATUS_NOT_IMPLEMENTED,
				);
			}
		}

		return null;
	}

	/**
	 * The `bucket/key` the client addressed, with every slash it sent; ''
	 * for the endpoint itself.
	 *
	 * Read from the raw request URI, not from the routed `{path}`. That one
	 * has lost slashes: Nextcloud collapses each run of them in the request
	 * URI before routing — a guard against reverse proxies that double them —
	 * so `a//b` arrives as `a/b`. In S3 those are two different keys, and
	 * the client signed its request for the first; serving the second
	 * silently aliases another object, a DELETE included. From the raw URI
	 * the key keeps its empty segment and isUsableKey() refuses it. And
	 * asking for the routed parameter would decode some request bodies, see
	 * the handlers.
	 *
	 * Slashes between the endpoint and the bucket are skipped: a client whose
	 * endpoint is configured with a trailing slash sends `…/s3//bucket/…`, and
	 * that names no key.
	 *
	 * The URI is checked against the path Nextcloud routed by
	 * (getRawPathInfo(), collapsed the same way): the two may differ in
	 * collapsed slashes and nothing else. A request URI of any other shape is
	 * refused rather than guessed at, so the aliasing cannot come back the
	 * day a Nextcloud release or a proxy rewrites URIs in some new way.
	 *
	 * @return string|null null when the request URI does not account for the
	 *         routed path
	 */
	private function requestedPath(): ?string {
		$uri = $this->request->getRequestUri();
		$query = strpos($uri, '?');
		if ($query !== false) {
			$uri = substr($uri, 0, $query);
		}

		try {
			$routed = $this->request->getRawPathInfo();
		} catch (\Exception) {
			$routed = null;
		}

		if ($routed === null || preg_match('#/apps/s3_api/s3(/.*)?$#', $uri, $match) !== 1) {
			$this->logger->warning('S3 request URI does not match the routed path', [
				'app' => 's3_api',
				'uri' => $uri,
				'routed' => $routed,
			]);
			return null;
		}

		$rest = ltrim($match[1] ?? '', '/');
		$collapsed = '/apps/s3_api/s3/' . preg_replace('#/{2,}#', '/', $rest);
		if (rtrim($collapsed, '/') !== rtrim($routed, '/')) {
			$this->logger->warning('S3 request URI does not match the routed path', [
				'app' => 's3_api',
				'uri' => $uri,
				'routed' => $routed,
			]);
			return null;
		}

		return rawurldecode($rest);
	}

	/**
	 * Whether a key can be stored as a path under the bucket folder.
	 *
	 * S3 keys are opaque byte strings, but here they become file paths, so the
	 * ones that cannot be are rejected up front. Nextcloud refuses these anyway
	 * -- nothing escapes the bucket -- but it does so by raising, which would
	 * surface as an unhelpful 500 instead of a client error naming the problem.
	 *
	 * The segment rules live in KeyRules, shared with the listing prefix. A
	 * trailing slash -- a "directory marker", which has no file to store it in
	 * -- fails them as an empty last segment.
	 */
	private function isUsableKey(string $objectKey): bool {
		return KeyRules::isPlainPath($objectKey) && !KeyRules::isInScratchArea($objectKey);
	}

	/**
	 * Refuse a key whose file or folders Nextcloud would not let a client
	 * create, before anything is read or created.
	 *
	 * Folder::newFile() and newFolder() do not check names; WebDAV calls
	 * verifyPath() itself before it gets there, and so has to this app.
	 * Without it the admin's naming rules -- forbidden characters, names,
	 * extensions, the Windows compatibility mode -- did not apply to S3.
	 *
	 * `.part` is the one that matters most, so it is checked on its own too,
	 * whatever the configuration: Nextcloud takes a name ending in it for an
	 * upload in progress, anywhere in the path. The quota wrapper does not
	 * limit what is written to it, and the file cache never records it, so
	 * such an object sat on the disk outside the quota and outside every
	 * listing, the web UI's included -- up to 5 GiB per PUT, as often as a
	 * key liked.
	 *
	 * @throws InvalidPathException
	 */
	private function assertWritableKey(string $objectKey): void {
		foreach (explode('/', $objectKey) as $segment) {
			if (KeyRules::isPartName($segment)) {
				throw new InvalidPathException('Names ending in .part are reserved');
			}
			$this->filenameValidator->validateFilename($segment);
		}
	}

	/**
	 * ListBuckets, restricted to the bucket the credential is scoped to.
	 *
	 * Credentials are issued per bucket, so listing every bucket the owning
	 * account happens to have would tell the holder of one key about buckets it
	 * cannot address.
	 */
	private function listBuckets(string $userId, int $bucketId): Response {
		$buckets = array_values(array_filter(
			$this->bucketService->listBuckets($userId),
			static fn($bucket): bool => $bucket->getId() === $bucketId,
		));

		$xml = $this->responseBuilder->listBucketsXml($userId, $buckets);
		return $this->xmlResponse($xml);
	}

	private function listObjects(string $userId, $bucket, Folder $bucketFolder): Response {
		// Read from the raw query string: getParam() would rewrite dots in keys
		// such as start-after=wal/dead.beef.pack.
		$query = $this->query;

		$prefix = $query['prefix'] ?? '';
		$delimiter = $query['delimiter'] ?? '';
		$maxKeysRaw = $query['max-keys'] ?? '';
		$maxKeys = ctype_digit($maxKeysRaw) ? (int)$maxKeysRaw : 1000;

		if (($query['list-type'] ?? '1') === '2') {
			$xml = $this->responseBuilder->listObjectsV2Xml(
				$bucket->getBucketName(),
				$bucketFolder,
				$prefix,
				$delimiter,
				$query['start-after'] ?? '',
				$query['continuation-token'] ?? '',
				$maxKeys,
			);
		} else {
			$xml = $this->responseBuilder->listObjectsXml(
				$bucket->getBucketName(),
				$bucketFolder,
				$prefix,
				$delimiter,
				$query['marker'] ?? '',
				$maxKeys,
			);
		}

		return $this->xmlResponse($xml);
	}

	private function getObject(Folder $bucketFolder, string $objectKey, string $bucketName): Response {
		return $this->serveObject($bucketFolder, $objectKey, $bucketName, true);
	}

	private function headObject(Folder $bucketFolder, string $objectKey, string $bucketName): Response {
		return $this->serveObject($bucketFolder, $objectKey, $bucketName, false);
	}

	/**
	 * Serve an object while holding its key through ETag evaluation and open.
	 * A writer therefore cannot commit new bytes between those two steps.
	 */
	private function serveObject(Folder $bucketFolder, string $objectKey, string $bucketName, bool $includeBody): Response {
		// Before the lock and the hash: an empty condition is a 400 whatever
		// the object, not worth waiting for a lock or reading the file.
		$ifMatch = $this->conditionHeader('If-Match');
		$ifNoneMatch = $this->conditionHeader('If-None-Match');

		return $this->objectLock->withLock(
			$bucketFolder,
			$objectKey,
			fn(): Response => $this->serveObjectLocked($bucketFolder, $objectKey, $bucketName, $includeBody, $ifMatch, $ifNoneMatch),
		);
	}

	private function serveObjectLocked(Folder $bucketFolder, string $objectKey, string $bucketName, bool $includeBody, string $ifMatch, string $ifNoneMatch): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		try {
			$node = $bucketFolder->get($objectKey);
		} catch (NotFoundException) {
			return $this->errorResponse('NoSuchKey', 'The specified key does not exist', $resource, Http::STATUS_NOT_FOUND, $includeBody);
		}

		if (!($node instanceof File)) {
			return $this->errorResponse('NoSuchKey', 'The specified key is not a file', $resource, Http::STATUS_NOT_FOUND, $includeBody);
		}

		// HEAD shows metadata, but a view-only share must not become a content
		// oracle either: without download permission, use the listing placeholder
		// instead of hashing (or revealing a previously cached) content MD5.
		$canDownload = ContentAccess::canDownload($node);
		if ($includeBody && !$canDownload) {
			return $this->viewOnlyResponse($resource, $includeBody);
		}

		// Not Nextcloud's etag either: on external S3 storage it is the
		// upstream ETag, for a single-part object the content MD5.
		$etag = $canDownload ? $this->etagService->get($node) : S3ResponseBuilder::VIEW_ONLY_ETAG;

		// An ETag condition would otherwise distinguish a matching content MD5
		// (passes here, fails on download later) from a wrong guess (412).
		if (!$canDownload && ($ifMatch !== '' || $ifNoneMatch !== '')) {
			return $this->viewOnlyResponse($resource, $includeBody);
		}

		// RFC 9110 order: If-Match, else If-Unmodified-Since; then
		// If-None-Match, else If-Modified-Since. A date only counts without
		// the ETag condition of its pair, as on S3.
		$ifUnmodifiedSince = $this->httpDate((string)$this->request->getHeader('If-Unmodified-Since'));
		if (($ifMatch !== '' && !$this->etagMatches($ifMatch, $etag))
			|| ($ifMatch === '' && $ifUnmodifiedSince !== null && $node->getMTime() > $ifUnmodifiedSince)) {
			return $this->errorResponse('PreconditionFailed', 'At least one of the pre-conditions you specified did not hold', $resource, Http::STATUS_PRECONDITION_FAILED, $includeBody);
		}

		// A matching If-None-Match means the caller's copy is current. This is
		// the cheap freshness check clients poll with, so it must not send a
		// body.
		$ifModifiedSince = $this->httpDate((string)$this->request->getHeader('If-Modified-Since'));
		if (($ifNoneMatch !== '' && $this->etagMatches($ifNoneMatch, $etag))
			|| ($ifNoneMatch === '' && $ifModifiedSince !== null && $node->getMTime() <= $ifModifiedSince)) {
			$response = new DataDisplayResponse('', Http::STATUS_NOT_MODIFIED);
			$response->addHeader('ETag', '"' . $etag . '"');
			return $response;
		}

		$size = $node->getSize();
		$range = $this->parseRange((string)$this->request->getHeader('Range'), $size);

		if ($range === false) {
			$response = $this->errorResponse('InvalidRange', 'The requested range is not satisfiable', $resource, Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE, $includeBody);
			$response->addHeader('Content-Range', 'bytes */' . $size);
			return $response;
		}

		$handle = null;
		if ($includeBody) {
			// Here, while an error can still have its own status: a file
			// that a writer holds locked throws LockedException, which
			// becomes 503 SlowDown. See S3ObjectResponse.
			$handle = $node->fopen('rb');
			if ($handle === false) {
				return $this->errorResponse('InternalError', 'The object could not be read', $resource, Http::STATUS_INTERNAL_SERVER_ERROR);
			}

			// The ETag and the size above were read before the file was
			// opened, with possibly a hash of the whole file in between. A
			// write that landed meanwhile would go out under the old ETag,
			// cut to the old length. Looked up again now that the file is
			// open. With file locking on, the shared lock keeps it as it is
			// from here on. With `filelocking.enabled` false nothing does:
			// this narrows the window, it does not close it, and a write
			// while the body goes out still sends a mix -- never more than
			// the Content-Length, see S3ObjectResponse.
			if ($this->changedSince($bucketFolder, $objectKey, $node)) {
				fclose($handle);
				return $this->errorResponse('SlowDown', 'The object changed while it was being read, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
			}
		}

		if ($range === null) {
			return new S3ObjectResponse($node, $handle, $etag, $includeBody);
		}

		return new S3ObjectResponse($node, $handle, $etag, $includeBody, $range[0], $range[1]);
	}

	/**
	 * Whether the file a key names is no longer what `$seen` was: another
	 * file, size, mtime or Nextcloud etag.
	 */
	private function changedSince(Folder $bucketFolder, string $objectKey, File $seen): bool {
		try {
			$now = $bucketFolder->get($objectKey);
		} catch (NotFoundException) {
			return true;
		}
		return !($now instanceof File)
			|| $now->getId() !== $seen->getId()
			|| $now->getSize() !== $seen->getSize()
			|| $now->getMTime() !== $seen->getMTime()
			|| $now->getEtag() !== $seen->getEtag();
	}

	/**
	 * Parse a `Range` header.
	 *
	 * Only a single range is honoured; multipart/byteranges responses are not
	 * worth the complexity for an S3 endpoint, and clients that ask for several
	 * ranges accept the whole object instead.
	 *
	 * @return array{0: int, 1: int}|null|false offsets (inclusive), null for no
	 *         range, false when the range cannot be satisfied
	 */
	private function parseRange(string $header, int $size): array|null|false {
		$header = trim($header);
		if ($header === '' || !str_starts_with($header, 'bytes=')) {
			return null;
		}

		$spec = substr($header, 6);
		if (str_contains($spec, ',')) {
			// Multiple ranges: serve the entire object, which is always legal.
			return null;
		}

		$dash = strpos($spec, '-');
		if ($dash === false) {
			return null;
		}

		$fromRaw = trim(substr($spec, 0, $dash));
		$toRaw = trim(substr($spec, $dash + 1));

		if ($fromRaw === '') {
			// Suffix range: the last N bytes.
			if ($toRaw === '' || !ctype_digit($toRaw)) {
				return null;
			}
			$suffix = (int)$toRaw;
			if ($suffix === 0) {
				return false;
			}
			if ($size === 0) {
				return false;
			}
			$start = $suffix >= $size ? 0 : $size - $suffix;
			return [$start, $size - 1];
		}

		if (!ctype_digit($fromRaw)) {
			return null;
		}

		$start = (int)$fromRaw;
		if ($start >= $size) {
			return false;
		}

		if ($toRaw === '') {
			return [$start, $size - 1];
		}

		if (!ctype_digit($toRaw)) {
			return null;
		}

		$end = min((int)$toRaw, $size - 1);
		if ($end < $start) {
			return false;
		}

		return [$start, $end];
	}

	private function putObject(Folder $bucketFolder, string $objectKey, string $bucketName, string $permission): Response {
		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', '/' . $bucketName . '/' . $objectKey, Http::STATUS_FORBIDDEN);
		}

		$resource = '/' . $bucketName . '/' . $objectKey;

		$ifMatch = $this->conditionHeader('If-Match');
		$ifNoneMatch = $this->conditionHeader('If-None-Match');

		// Read the body before taking the lock: the upload can take a while and
		// nothing about it depends on the object's current state.
		try {
			[$stream, $md5] = $this->readUploadBody($bucketFolder);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}

		try {
			$this->prehashTarget($bucketFolder, $objectKey, $ifMatch, $ifNoneMatch);

			$write = fn(): Response => $this->writeObject(
				$bucketFolder,
				$objectKey,
				$resource,
				$stream,
				$md5,
				$ifMatch,
				$ifNoneMatch,
			);

			// Every writer holds the key through storage, read-back and the ETag
			// record. Otherwise a late writer can record the ETag of bytes that
			// are no longer current, and a reader can open new bytes under the
			// old record. Conditional writes additionally evaluate their
			// precondition in this same critical section.
			return $this->objectLock->withLock($bucketFolder, $objectKey, $write, fstat($stream)['size'] ?? 0);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		} catch (LockedException) {
			return $this->errorResponse('SlowDown', 'The object is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
		} finally {
			if (is_resource($stream)) {
				fclose($stream);
			}
		}
	}

	/**
	 * Record the target's ETag before a conditional write takes its lock.
	 *
	 * Comparing against a stored ETag hashes the object first if it has none
	 * recorded -- a read of the whole file. Doing that before taking the
	 * lock keeps the lock held for the lookup and the write, not for however
	 * long the hash takes; under the lock get() then finds the record,
	 * unless the file changed meanwhile.
	 */
	private function prehashTarget(Folder $bucketFolder, string $objectKey, string $ifMatch, string $ifNoneMatch, ?\Closure $tick = null): void {
		if ($ifMatch === '' && ($ifNoneMatch === '' || $ifNoneMatch === '*')) {
			return;
		}

		try {
			$current = $bucketFolder->get($objectKey);
			if ($current instanceof File) {
				if (!ContentAccess::canDownload($current)) {
					throw new S3AuthException('AccessDenied', 'The owner of this file does not allow evaluating a content ETag', Http::STATUS_FORBIDDEN);
				}
				$this->etagService->get($current, $tick);
			}
		} catch (NotFoundException) {
			// Nothing to compare against; the precondition decides.
		}
	}

	/**
	 * The file a key names now, or null when there is none.
	 *
	 * @throws S3AuthException when the key names a folder
	 */
	private function targetFile(Folder $bucketFolder, string $objectKey): ?File {
		try {
			$node = $bucketFolder->get($objectKey);
		} catch (NotFoundException) {
			return null;
		}

		if (!($node instanceof File)) {
			throw new S3AuthException('InvalidArgument', 'Target exists and is not a file', Http::STATUS_CONFLICT);
		}

		return $node;
	}

	/**
	 * Run every write under the object's lock through its ETag commit, and
	 * evaluate any precondition against the target in that same section.
	 *
	 * @template T
	 * @param \Closure(?File): T $write gets the current target
	 * @param int|float $writeBytes how much `$write` stores, so the lock is
	 *        held long enough for it (ObjectLockService::WRITE_RATE_FLOOR)
	 * @param \Closure(): void|null $tick for a target that changed since it
	 *        was hashed and is hashed again here, see S3HeartbeatResponse
	 * @return T
	 * @throws S3AuthException PreconditionFailed
	 */
	private function writeIfPreconditionsHold(Folder $bucketFolder, string $objectKey, string $ifMatch, string $ifNoneMatch, int|float $writeBytes, \Closure $write, ?\Closure $tick = null) {
		return $this->objectLock->withLock($bucketFolder, $objectKey, function () use ($bucketFolder, $objectKey, $ifMatch, $ifNoneMatch, $write, $tick) {
			$existing = $this->targetFile($bucketFolder, $objectKey);
			if ($this->writePreconditionFails($existing, $ifMatch, $ifNoneMatch, $tick)) {
				throw $this->preconditionFailed();
			}
			return $write($existing);
		}, $writeBytes);
	}

	private function preconditionFailed(): S3AuthException {
		return new S3AuthException('PreconditionFailed', 'At least one of the pre-conditions you specified did not hold', Http::STATUS_PRECONDITION_FAILED);
	}

	/**
	 * Read an upload body into a temp stream and check every integrity claim
	 * the request makes about it: a literal payload hash, `Content-MD5`,
	 * `x-amz-checksum-*` as header or trailer (see PayloadIntegrity). S3
	 * answers a mismatch with BadDigest, and clients rely on that: a checksum
	 * they signed is all that ties an `UNSIGNED-PAYLOAD` body to the request.
	 *
	 * Bounded three times before the body reaches the temp directory: by
	 * what one request may carry at all, by the free space where it is going
	 * to be stored, and by the free space in the temp directory itself.
	 * Nextcloud's quota only applies once the bytes are stored, which is
	 * after they have all been written to the temp directory -- shared by
	 * every user of the instance.
	 *
	 * The MD5 is always computed on the way in, whatever the request
	 * claims: what is stored is read back anyway, for the ETag, and
	 * compared against it (verifyStored()).
	 *
	 * @return array{0: resource, 1: string} the body, rewound and owned by
	 *         the caller, and its MD5 in hex
	 * @throws S3AuthException
	 */
	private function readUploadBody(Folder $target): array {
		$limit = self::MAX_OBJECT_BYTES;
		$boundBy = 'request';
		try {
			$free = $target->getFreeSpace();
		} catch (\Throwable) {
			$free = false;
		}
		// Negative values mean unknown or unlimited.
		if ((is_int($free) || is_float($free)) && $free >= 0 && $free < $limit) {
			$limit = (int)$free;
			$boundBy = 'quota';
		}
		$tempFree = $this->tempFiles->freeSpace();
		if ($tempFree !== null && $tempFree < $limit) {
			$limit = $tempFree;
			$boundBy = 'temp';
		}

		$hash = new BodyHash([...PayloadIntegrity::algorithms($this->request, true), 'md5']);
		$trailers = [];
		try {
			$stream = $this->requestBody->toStream($this->request, $hash, $this->chunkVerifier, $limit, $trailers);
		} catch (S3AuthException $e) {
			if ($e->getS3Code() === 'EntityTooLarge' && $boundBy === 'quota') {
				// The same answer a full quota gets from Nextcloud itself.
				throw new S3AuthException('AccessDenied', 'Not enough free space for this upload', Http::STATUS_FORBIDDEN);
			}
			if ($e->getS3Code() === 'EntityTooLarge' && $boundBy === 'temp') {
				$this->logger->warning('S3 upload refused: the temp directory is out of space', [
					'app' => 's3_api',
					'free' => $tempFree,
				]);
				throw new S3AuthException('EntityTooLarge', 'Not enough temporary space on the server for this upload', Http::STATUS_BAD_REQUEST);
			}
			throw $e;
		}

		$digests = $hash->digests();
		try {
			// Unlike DeleteObjects, S3 does not require any of these on an
			// upload, so whether one binds the body does not matter here.
			PayloadIntegrity::verify(
				$this->request,
				$digests,
				$trailers,
				$this->signedHeaders,
				$this->chunkVerifier !== null,
				true,
			);
		} catch (S3AuthException $e) {
			fclose($stream);
			throw $e;
		}

		return [$stream, bin2hex($digests['md5'])];
	}

	/**
	 * Read and parse the XML body of DeleteObjects or CompleteMultipartUpload.
	 *
	 * Through S3RequestBody like an upload, so an `aws-chunked` body is
	 * decoded and its chunk signatures checked, and bounded before anything
	 * is parsed. Then every integrity claim the request makes about the body
	 * is checked, see PayloadIntegrity. With `$mustBeBound`, as S3 requires
	 * Content-MD5 or a checksum for DeleteObjects, one of them also has to
	 * be covered by the signature: otherwise a captured request could be
	 * replayed with another body, naming other keys to delete.
	 *
	 * @param bool $checksumsDescribeBody see PayloadIntegrity::verify()
	 * @param int $maxBytes largest body accepted
	 * @return \SimpleXMLElement|null null when the body is not acceptable XML
	 * @throws S3AuthException
	 */
	private function readXmlBody(bool $mustBeBound, bool $checksumsDescribeBody, int $maxBytes = self::MAX_XML_BODY_BYTES): ?\SimpleXMLElement {
		$hash = new BodyHash(PayloadIntegrity::algorithms($this->request, $checksumsDescribeBody));
		$trailers = [];
		try {
			$body = $this->requestBody->toString($this->request, $maxBytes, $this->chunkVerifier, $hash, $trailers);
		} catch (S3AuthException $e) {
			if ($e->getS3Code() === 'EntityTooLarge') {
				throw new S3AuthException('MaxMessageLengthExceeded', 'Your request was too big', Http::STATUS_BAD_REQUEST);
			}
			throw $e;
		}

		$bound = PayloadIntegrity::verify(
			$this->request,
			$hash->digests(),
			$trailers,
			$this->signedHeaders,
			$this->chunkVerifier !== null,
			$checksumsDescribeBody,
		);

		if ($mustBeBound && !$bound) {
			throw new S3AuthException(
				'InvalidRequest',
				'Missing required header for this request: Content-MD5 or x-amz-checksum-*, signed, or a literal x-amz-content-sha256',
				Http::STATUS_BAD_REQUEST,
			);
		}

		return $this->parseXmlBody($body);
	}

	/**
	 * Evaluate the preconditions and store the body.
	 *
	 * Called with the object lock held for every write, so lookup, storage,
	 * read-back and the ETag commit are one critical section.
	 *
	 * @param resource $stream
	 * @param string $md5 of `$stream`, hex
	 */
	private function writeObject(
		Folder $bucketFolder,
		string $objectKey,
		string $resource,
		$stream,
		string $md5,
		string $ifMatch,
		string $ifNoneMatch,
	): Response {
		// Evaluate the condition before creating parent folders: a refused
		// create must leave no directories behind either.
		$existing = $this->targetFile($bucketFolder, $objectKey);
		$precondition = $this->checkWritePreconditions($existing, $resource, $ifMatch, $ifNoneMatch);
		if ($precondition !== null) {
			return $precondition;
		}

		$targetFolder = $this->ensureParentFolder($bucketFolder, $objectKey);
		$fileName = basename($objectKey);
		$size = fstat($stream)['size'] ?? null;

		// Again under the lock, now that the body is in: the space may have
		// gone meanwhile.
		$this->assertFits($targetFolder, (int)$size);

		$this->fence();

		// Hand the stream to Nextcloud rather than writing through fopen():
		// putContent() copies it under an exclusive lock and updates the file
		// cache, so size and ETag reflect the new content. Writing to the raw
		// handle leaves stale metadata behind, which breaks ETag-based
		// conditional requests.
		$file = $this->storeAndReread($targetFolder, $fileName, $existing, $stream, $guard);

		$response = new DataDisplayResponse('');
		$response->setStatus(Http::STATUS_OK);
		$response->addHeader('ETag', '"' . $this->verifyStored($file, $size, $md5, null, null, $guard) . '"');
		return $response;
	}

	/**
	 * Evaluate `If-None-Match` / `If-Match` on a write.
	 *
	 * This is what makes the store usable for compare-and-swap: `If-None-Match: *`
	 * means "create only", `If-Match: <etag>` means "replace exactly this
	 * version". Returning 200 regardless would make clients believe a lost
	 * update succeeded.
	 *
	 * @return Response|null a 412 response, or null when the write may proceed
	 */
	private function checkWritePreconditions(?File $existing, string $resource, string $ifMatch, string $ifNoneMatch): ?Response {
		if ($this->writePreconditionFails($existing, $ifMatch, $ifNoneMatch)) {
			return $this->errorResponse('PreconditionFailed', 'At least one of the pre-conditions you specified did not hold', $resource, Http::STATUS_PRECONDITION_FAILED);
		}

		return null;
	}

	/**
	 * @param \Closure(): void|null $tick called while a target without a
	 *        recorded ETag is hashed, see S3HeartbeatResponse
	 */
	private function writePreconditionFails(?File $existing, string $ifMatch, string $ifNoneMatch, ?\Closure $tick = null): bool {
		$needsContentEtag = $ifMatch !== '' || ($ifNoneMatch !== '' && $ifNoneMatch !== '*');
		if ($existing !== null && $needsContentEtag && !ContentAccess::canDownload($existing)) {
			throw new S3AuthException('AccessDenied', 'The owner of this file does not allow evaluating a content ETag', Http::STATUS_FORBIDDEN);
		}

		if ($ifMatch !== '') {
			if ($existing === null || !$this->etagMatches($ifMatch, $this->etagService->get($existing, $tick))) {
				return true;
			}
		}

		if ($ifNoneMatch !== '' && $existing !== null) {
			if ($ifNoneMatch === '*' || $this->etagMatches($ifNoneMatch, $this->etagService->get($existing, $tick))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `x-amz-copy-source-if-*`: whether the source is the one the copy is
	 * meant for. Evaluated as RFC 9110 has it, which gives S3's documented
	 * results for the combinations: a matching If-Match overrides
	 * If-Unmodified-Since, a present If-None-Match overrides
	 * If-Modified-Since. A date that does not parse is ignored.
	 */
	private function copySourcePreconditionsHold(File $source): bool {
		$ifMatch = $this->conditionHeader('x-amz-copy-source-if-match');
		$ifNoneMatch = $this->conditionHeader('x-amz-copy-source-if-none-match');
		$ifUnmodifiedSince = $this->httpDate((string)$this->request->getHeader('x-amz-copy-source-if-unmodified-since'));
		$ifModifiedSince = $this->httpDate((string)$this->request->getHeader('x-amz-copy-source-if-modified-since'));

		if ($ifMatch !== '') {
			if (!$this->etagMatches($ifMatch, $this->etagService->get($source))) {
				return false;
			}
		} elseif ($ifUnmodifiedSince !== null && $source->getMTime() > $ifUnmodifiedSince) {
			return false;
		}

		if ($ifNoneMatch !== '') {
			if ($this->etagMatches($ifNoneMatch, $this->etagService->get($source))) {
				return false;
			}
		} elseif ($ifModifiedSince !== null && $source->getMTime() <= $ifModifiedSince) {
			return false;
		}

		return true;
	}

	/**
	 * A conditional header, or 400 when it is present but has no value.
	 * getHeader() alone cannot distinguish an empty header from an absent one.
	 */
	private function conditionHeader(string $name): string {
		$value = trim((string)$this->request->getHeader($name));
		$serverName = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
		if ($value === '' && array_key_exists($serverName, $_SERVER)) {
			throw new S3AuthException('InvalidArgument', $name . ' must not be empty', Http::STATUS_BAD_REQUEST);
		}
		return $value;
	}

	private function httpDate(string $value): ?int {
		// Only the three date formats of RFC 9110, not whatever strtotime()
		// makes of `now` or `tomorrow`. An invalid date is ignored, as the
		// RFC has it.
		$value = trim($value);
		foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
			$date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
			if ($date !== false && \DateTimeImmutable::getLastErrors() === false) {
				return $date->getTimestamp();
			}
		}
		return null;
	}

	/**
	 * Check what a write stored against what it was given, and record the
	 * ETag; returns it.
	 *
	 * The size first, then -- with `$md5` -- the bytes: they are read back
	 * for the ETag anyway, so comparing the two costs nothing more. A write
	 * that did not store what it was given fails with 500, so the client
	 * retries instead of taking a torso for its object.
	 *
	 * What a failed check leaves behind: see afterFailedWrite() -- as a
	 * rule the file as it is, with an honest ETag.
	 *
	 * @param string|null $record the ETag to record once the check passed,
	 *        when it is not the content MD5 (a multipart object's)
	 * @param string|null $guard the ETag record as it was before this write
	 *        touched the file, see afterFailedWrite()
	 * @throws S3AuthException
	 */
	private function verifyStored(File $file, int|float|null $expectedSize, ?string $md5, ?\Closure $tick = null, ?string $record = null, ?string $guard = null): string {
		try {
			if ($expectedSize !== null) {
				$this->assertStoredSize($file, $expectedSize);
			}

			// A file that cannot be read back completely gets no ETag; the
			// next read hashes it again. Hashing fails on a short read and
			// logs it.
			$etag = $this->etagService->md5Of($file, $tick);

			if ($md5 !== null && !hash_equals($md5, $etag)) {
				$this->logger->error('S3 write: the stored bytes differ from the bytes received', [
					'app' => 's3_api',
					'path' => $file->getPath(),
				]);
				throw new S3AuthException('InternalError', 'The object was not stored intact, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
			}

			// Recorded only now, and once: a GET in between would otherwise
			// see the content MD5 of a multipart object before its compound
			// ETag replaced it. Fenced: a write that lost its lock records
			// nothing over a successor's ETag.
			$this->fence();
			$etag = $record ?? $etag;
			$this->etagService->set($file, $etag);
			return $etag;
		} catch (\Throwable $e) {
			// Whatever failed -- a check, the read-back (a file lock, the
			// storage), the fence, recording the ETag: the old record must
			// not stay on possibly new bytes. The original error is what the
			// client gets; the file itself is never removed automatically.
			try {
				$this->afterFailedWrite($file, $guard);
			} catch (\Throwable $cleanup) {
				$this->logger->error('S3 write: cleaning up after a failed write failed too', [
					'app' => 's3_api',
					'exception' => $cleanup,
				]);
			}
			throw $e;
		}
	}

	/**
	 * Invalidate the ETag after a failed write, never delete the file.
	 *
	 * Nextcloud writes in place, so the current bytes may be a torso of this
	 * write -- or a complete, already confirmed write by someone else. Neither
	 * a file id nor a held key lock proves which one it is. Only the ETag is
	 * safe to touch; the next read hashes what is actually there.
	 *
	 * @param string|null $guard the ETag generation as the caller saw it before
	 *        its write, used to persist an invalidation. A fresh compound ETag
	 *        recorded by a successful successor keeps its generation; plain
	 *        hashes can be computed again. Null for no previous record.
	 */
	private function afterFailedWrite(File $file, ?string $guard = null): void {
		// Persist an invalidation: what was read may be outdated already --
		// another writer may have stored and recorded its own since. The
		// tombstone also covers a reader that installed a plain hash after
		// this write's guard snapshot; the next read hashes what is there then.
		// A fresh compound record from a successful successor stays.
		try {
			$this->etagService->forgetIf($file->getId(), $guard);
		} catch (\Throwable) {
			// Hashed again on the next read, as far as the record allows.
		}
	}

	/**
	 * Write `$stream` over `$existing`, or as a new file, and return the
	 * file as it is now.
	 *
	 * Should Nextcloud fail half-way: the old file's recorded ETag goes, as
	 * a torso of the old size written in the same second would otherwise
	 * keep it -- dropped only then, not up front, since other requests
	 * compare against it until this one has written. The file is never removed
	 * on failure; only its ETag is invalidated (afterFailedWrite()).
	 *
	 * @param resource $stream
	 * @param string|null $guard set to the ETag record as it is before the
	 *        write, for afterFailedWrite()
	 * @throws S3AuthException
	 */
	private function storeAndReread(Folder $targetFolder, string $fileName, ?File $existing, $stream, ?string &$guard = null): File {
		if ($existing instanceof File && ($existing->getPermissions() & \OCP\Constants::PERMISSION_UPDATE) === 0) {
			// Nextcloud rejects this before file_put_contents() starts. Do not
			// invalidate an unchanged object's ETag for that pre-write 403.
			throw new NotPermittedException('The object cannot be updated');
		}

		$guard = $existing instanceof File ? $this->etagService->guard($existing->getId()) : null;
		try {
			if ($existing instanceof File) {
				$existing->putContent($stream);
			} else {
				$targetFolder->newFile($fileName, $stream);
			}
			$file = $targetFolder->get($fileName);
			if (!($file instanceof File)) {
				throw new S3AuthException('InternalError', 'Object vanished after write', Http::STATUS_INTERNAL_SERVER_ERROR);
			}
			return $file;
		} catch (\Throwable $e) {
			if ($existing instanceof File) {
				// Once putContent() has been called, the exception type cannot
				// distinguish a pre-write refusal from a post-write hook. Storage
				// may already hold new bytes even for LockedException, so every
				// exception invalidates the record conservatively.
				try {
					$this->etagService->forgetIf($existing->getId(), $guard);
				} catch (\Throwable) {
					// The original error matters more.
				}
				throw $e;
			}

			try {
				$left = $targetFolder->get($fileName);
				if ($left instanceof File) {
					$this->afterFailedWrite($left);
				}
			} catch (\Throwable) {
				// Nothing was left, or nothing can be done about it.
			}
			throw $e;
		}
	}

	/**
	 * Refuse a write that would not fit the quota: Nextcloud's quota stream
	 * would cut it short without a word, or fail it half-way.
	 *
	 * Against its whole size, also for an overwrite: Nextcloud opens the
	 * target for writing with the free space as it is, without counting
	 * the old content it is about to replace (which the versions app keeps
	 * anyway) -- through WebDAV just the same.
	 *
	 * @throws S3AuthException AccessDenied
	 */
	private function assertFits(Folder $folder, int|float $bytes): void {
		try {
			$free = $folder->getFreeSpace();
		} catch (\Throwable) {
			return;
		}
		if (!is_int($free) && !is_float($free) || $free < 0) {
			return;
		}
		if ($bytes > $free) {
			throw new S3AuthException('AccessDenied', 'Not enough free space for this upload', Http::STATUS_FORBIDDEN);
		}
	}

	/**
	 * The fence before a change or record a key lock protects: SlowDown if
	 * the lock was broken as stale meanwhile, see ObjectLockService::renew().
	 *
	 * @throws S3AuthException
	 */
	private function fence(): void {
		if (!$this->objectLock->renew()) {
			$this->logger->warning('S3: the key lock was broken as stale while this request held it; it changes nothing more', [
				'app' => 's3_api',
			]);
			throw new S3AuthException('SlowDown', 'The request took too long and lost its lock, please retry', Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	/**
	 * Fail a write that did not store what it was given.
	 *
	 * Every step on the way can lose bytes without saying so -- a short read
	 * from a storage, a short write to a full disk or quota -- and the client
	 * would get 200 for a truncated object. As in verifyStored(), the file
	 * is left as it is.
	 *
	 * @throws S3AuthException
	 */
	private function assertStoredSize(File $file, int|float $expected): void {
		$stored = $file->getSize();
		if ((int)$stored === (int)$expected) {
			return;
		}

		$this->logger->warning('S3 write: the stored file has a different size than this request wrote -- a short read or write, or a client outside S3 wrote the same key meanwhile; the object is left as it is', [
			'app' => 's3_api',
			'path' => $file->getPath(),
			'expected' => $expected,
			'stored' => $stored,
		]);
		throw new S3AuthException('InternalError', 'The object could not be confirmed as stored completely, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	/**
	 * Whether an `If-Match` / `If-None-Match` header value matches an ETag.
	 *
	 * Accepts `*`, comma-separated lists, quoted and unquoted forms, and the
	 * `W/` weak prefix.
	 */
	private function etagMatches(string $header, string $etag): bool {
		if (trim($header) === '*') {
			return true;
		}

		$etag = trim($etag, '"');
		foreach (explode(',', $header) as $candidate) {
			$candidate = trim($candidate);
			if (str_starts_with($candidate, 'W/')) {
				$candidate = substr($candidate, 2);
			}
			$candidate = trim($candidate, '"');
			if ($candidate !== '' && hash_equals($etag, $candidate)) {
				return true;
			}
		}

		return false;
	}

	private function deleteObject(Folder $bucketFolder, string $objectKey, string $bucketName, string $permission): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;
		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		// Conditional delete, as S3 has it: only the version the client
		// has seen. Used to be ignored, and the object deleted regardless.
		$ifMatch = $this->conditionHeader('If-Match');
		if ($ifMatch !== '') {
			try {
				$this->prehashTarget($bucketFolder, $objectKey, $ifMatch, '');
				$this->objectLock->withLock($bucketFolder, $objectKey, function () use ($bucketFolder, $objectKey, $ifMatch): void {
					$existing = $this->targetFile($bucketFolder, $objectKey);
					if ($existing === null) {
						throw new S3AuthException('NoSuchKey', 'The specified key does not exist', Http::STATUS_NOT_FOUND);
					}
					if (!ContentAccess::canDownload($existing)) {
						throw new S3AuthException('AccessDenied', 'The owner of this file does not allow evaluating a content ETag', Http::STATUS_FORBIDDEN);
					}
					if (!$this->etagMatches($ifMatch, $this->etagService->get($existing))) {
						throw $this->preconditionFailed();
					}
					$this->fence();
					$fileId = $existing->getId();
					$existing->delete();
					$this->etagService->forget($fileId);
				});
			} catch (S3AuthException $e) {
				return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
			} catch (LockedException) {
				return $this->errorResponse('SlowDown', 'The object is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
			}
			return new DataDisplayResponse('', Http::STATUS_NO_CONTENT);
		}

		try {
			$node = $bucketFolder->get($objectKey);
			// A folder is not an object: in S3, "a" does not exist just because
			// "a/b" does, so deleting it is a no-op. Calling delete() here would
			// move the whole tree to the trash.
			if ($node instanceof File) {
				$fileId = $node->getId();
				$node->delete();
				// Drop the recorded ETag: file ids are reused, so a stale row
				// would otherwise be served for a different object.
				$this->etagService->forget($fileId);
			}
		} catch (NotFoundException) {
			// S3 returns 204 even if object doesn't exist
		} catch (LockedException) {
			return $this->errorResponse('SlowDown', 'The object is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$response = new DataDisplayResponse('');
		$response->setStatus(Http::STATUS_NO_CONTENT);
		return $response;
	}

	// ---- multipart upload -------------------------------------------------

	private function createMultipartUpload(
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $permission,
	): Response {
		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', '/' . $bucketName . '/' . $objectKey, Http::STATUS_FORBIDDEN);
		}

		try {
			$uploadId = $this->multipartService->create(
				$bucketFolder,
				$bucket->getId(),
				$bucket->getUserId(),
				$objectKey,
			);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), '/' . $bucketName . '/' . $objectKey, $e->getHttpStatus());
		}

		return $this->xmlResponse(
			$this->responseBuilder->initiateMultipartUploadXml($bucketName, $objectKey, $uploadId),
		);
	}

	private function uploadPart(
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $uploadId,
		string $partNumber,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		if (!ctype_digit($partNumber)) {
			return $this->errorResponse('InvalidArgument', 'partNumber must be a number', $resource, Http::STATUS_BAD_REQUEST);
		}

		try {
			$upload = $this->multipartService->get($uploadId, $bucket->getId(), $objectKey);

			// Parts are stored in the bucket's scratch area, so the bucket's
			// free space is what bounds them.
			[$stream, $md5] = $this->readUploadBody($bucketFolder);

			try {
				$etag = $this->multipartService->putPart($bucketFolder, $upload, (int)$partNumber, $stream, (int)fstat($stream)['size'], $md5);
			} finally {
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		} catch (LockedException) {
			return $this->errorResponse('SlowDown', 'The upload is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
		}

		$response = new DataDisplayResponse('');
		$response->addHeader('ETag', '"' . $etag . '"');
		return $response;
	}

	private function completeMultipartUpload(
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $uploadId,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		// Conditional writes as on PutObject: S3 takes them here too, and a
		// client that relies on them must not get 200 for an update it lost.
		$ifMatch = $this->conditionHeader('If-Match');
		$ifNoneMatch = $this->conditionHeader('If-None-Match');

		// What is quick, and what may fail on the client's credentials --
		// the body's chunk signatures --, is done here, where an error still
		// gets its status and the brute force throttle.
		try {
			$upload = $this->multipartService->get($uploadId, $bucket->getId(), $objectKey);

			// S3 does not require a checksum here, and SDKs do not all send
			// one; whatever the request does claim about its body is checked.
			$requested = $this->parseCompleteBody($this->readXmlBody(false, false));
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}
		if ($requested === null) {
			return $this->errorResponse('MalformedXML', 'The XML you provided was not well-formed', $resource, Http::STATUS_BAD_REQUEST);
		}

		// Encoded per segment: a key with a space, `?` or `#` is no URL as
		// it stands.
		$location = $this->request->getServerProtocol() . '://' . $this->request->getServerHost()
			. '/apps/s3_api/s3/' . rawurlencode($bucketName) . '/'
			. implode('/', array_map('rawurlencode', explode('/', $objectKey)));

		// Assembling and storing a large object takes minutes, longer than
		// the read timeout of many a proxy. The response keeps the
		// connection busy meanwhile, see S3HeartbeatResponse.
		$assemble = function (\Closure $tick) use ($bucketFolder, $bucketName, $objectKey, $upload, $requested, $ifMatch, $ifNoneMatch, $location): string {
			// Hashing a large target takes as long as storing it, and
			// heartbeats along. Should that commit the 200, a failed
			// condition below goes into its body; the client's retry then
			// finds the hash recorded and gets a plain 412.
			$this->prehashTarget($bucketFolder, $objectKey, $ifMatch, $ifNoneMatch, $tick);

			// Checked once now, without the lock, so a request that is bound
			// to fail does not first copy the whole object into the temp
			// directory; and again under the lock once it is assembled, right
			// before it is stored, so the lock is not held for that copy. A
			// failed condition leaves the upload as it was, as on S3.
			if ($this->writePreconditionFails($this->targetFile($bucketFolder, $objectKey), $ifMatch, $ifNoneMatch, $tick)) {
				throw $this->preconditionFailed();
			}

			$result = $this->multipartService->complete(
				$bucketFolder,
				$upload,
				$requested,
				fn($assembled, int|float $size, string $etag, string $md5): File => $this->writeIfPreconditionsHold(
					$bucketFolder,
					$objectKey,
					$ifMatch,
					$ifNoneMatch,
					$size,
					function () use ($bucketFolder, $objectKey, $assembled, $size, $etag, $md5, $tick): File {
						$guard = null;
						// The quota last, right before the write, against the
						// target's own folder: assembling filled the temp
						// space meanwhile, and a mount inside the bucket has
						// a quota of its own.
						$file = $this->writeAssembledObject($bucketFolder, $objectKey, $assembled, $size, $guard);
						// The stored bytes against the assembled ones, as for
						// PutObject; the read-back costs what hashing a
						// plain object does, once. Then the compound ETag is
						// recorded, never the content MD5: otherwise the next
						// read would serve that and the value would change
						// without the object changing. A failure invalidates the
						// record but never removes the current file.
						$this->verifyStored($file, $size, $md5, $tick, $etag, $guard);
						return $file;
					},
					$tick,
				),
				$tick,
			);

			return $this->responseBuilder->completeMultipartUploadXml($location, $bucketName, $objectKey, $result['etag']);
		};

		// One completion per upload at a time. A second one -- a client
		// retrying after its proxy gave up on the first -- assembled the
		// same object again next to it, twice the temp space, and failed
		// half way once the first had deleted the parts. Now it waits a
		// moment and gets SlowDown, and its retry after the first is done
		// finds the upload gone.
		//
		// The lock is held for as long as the object takes to store at the
		// slowest rate allowed for, as an object lock is (see
		// ObjectLockService::WRITE_RATE_FLOOR), so a large completion does
		// not lose it half way to a waiter or to the cleanup job. The price,
		// after a crash mid-way: retries of that upload get SlowDown until
		// that time and STALE_AFTER_SECONDS are up.
		$work = function (\Closure $tick) use ($assemble, $bucketFolder, $uploadId, $bucket, $objectKey, $requested): string {
			$size = $this->multipartService->requestedSize($bucketFolder, $uploadId, $requested);
			return $this->objectLock->withNamedLock(
				'complete:' . $uploadId,
				function () use ($assemble, $tick, $uploadId, $bucket, $objectKey): string {
					// Gone if another completion got here first.
					$this->multipartService->get($uploadId, $bucket->getId(), $objectKey);
					return $assemble($tick);
				},
				self::COMPLETE_LOCK_STALE_SECONDS,
				$size,
			);
		};

		return new S3HeartbeatResponse(
			$work,
			fn(\Throwable $e): Response => $e instanceof LockedException
				? $this->errorResponse('SlowDown', 'The object is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE)
				: $this->exceptionResponse($e, $resource),
			$this->heartbeatInterval(),
		);
	}

	/**
	 * Seconds between heartbeats. 0 is kept, the tests need it; a negative
	 * value would act the same -- a flush per 8 KiB -- and is taken for the
	 * typo it is rather than slow every completion down.
	 */
	private function heartbeatInterval(): int {
		$interval = $this->config->getSystemValueInt('s3_api.heartbeat_interval', self::HEARTBEAT_INTERVAL);
		return $interval < 0 ? self::HEARTBEAT_INTERVAL : $interval;
	}

	private function abortMultipartUpload(
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $uploadId,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		try {
			$upload = $this->multipartService->get($uploadId, $bucket->getId(), $objectKey);
			$this->multipartService->discard($bucketFolder, $upload);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}

		return new DataDisplayResponse('', Http::STATUS_NO_CONTENT);
	}

	/**
	 * ListParts, a page at a time (`max-parts`, `part-number-marker`).
	 *
	 * Needs a readwrite key, like every other multipart operation: uploads
	 * in flight are the writers' business, and on S3 listing them is a
	 * permission of its own that a read-only policy does not grant.
	 *
	 * @param array<string, string> $query
	 */
	private function listParts(
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $uploadId,
		array $query,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Access Denied', $resource, Http::STATUS_FORBIDDEN);
		}

		$marker = $this->intParam($query, 'part-number-marker', 0);
		$maxParts = $this->pageSize($query, 'max-parts');

		try {
			$this->multipartService->get($uploadId, $bucket->getId(), $objectKey);
			// The page first, from the names alone; ETags then only for it.
			$numbers = array_values(array_filter(
				$this->multipartService->partNumbers($bucketFolder, $uploadId),
				static fn(int $n): bool => $n > $marker,
			));
			$truncated = count($numbers) > $maxParts;
			$numbers = array_slice($numbers, 0, $maxParts);
			$parts = array_values($this->multipartService->listParts($bucketFolder, $uploadId, $numbers));
			// The next page starts after the last number this one selected,
			// also if that part vanished between the two listings.
			$nextMarker = $numbers === [] ? null : $numbers[count($numbers) - 1];
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}

		return $this->xmlResponse(
			$this->responseBuilder->listPartsXml($bucketName, $objectKey, $uploadId, $parts, $marker, $maxParts, $truncated, $nextMarker),
		);
	}

	/**
	 * ListMultipartUploads, a page at a time (`max-uploads`, `key-marker`,
	 * `upload-id-marker`, `prefix`). Readwrite only, as ListParts.
	 *
	 * @param array<string, string> $query
	 */
	private function listMultipartUploads($bucket, string $bucketName, array $query, string $permission): Response {
		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Access Denied', '/' . $bucketName, Http::STATUS_FORBIDDEN);
		}

		$prefix = $query['prefix'] ?? '';
		$keyMarker = $query['key-marker'] ?? '';
		// Without a key marker S3 ignores the upload id marker.
		$uploadIdMarker = $keyMarker === '' ? '' : ($query['upload-id-marker'] ?? '');
		$maxUploads = $this->pageSize($query, 'max-uploads');

		$uploads = $this->multipartService->listUploads($bucket->getId(), $prefix, $keyMarker, $uploadIdMarker, $maxUploads);
		$truncated = count($uploads) > $maxUploads;
		$uploads = array_slice($uploads, 0, $maxUploads);

		return $this->xmlResponse(
			$this->responseBuilder->listMultipartUploadsXml($bucketName, $uploads, $prefix, $keyMarker, $uploadIdMarker, $maxUploads, $truncated),
		);
	}

	/**
	 * A non-negative integer query parameter, or `$default`.
	 *
	 * @param array<string, string> $query
	 */
	private function intParam(array $query, string $name, int $default): int {
		$raw = $query[$name] ?? '';
		return ctype_digit($raw) && strlen($raw) < 10 ? (int)$raw : $default;
	}

	/**
	 * A page size as S3 takes it: 1000 by default and at most.
	 *
	 * @param array<string, string> $query
	 */
	private function pageSize(array $query, string $name): int {
		$size = $this->intParam($query, $name, 1000);
		return $size < 1 ? 1000 : min($size, 1000);
	}

	/**
	 * Store `$assembled` under the key; the caller checks it (verifyStored()).
	 *
	 * @param resource $assembled
	 * @param int|float|null $mustFit bytes to check against the target
	 *        folder's free space first -- its own, which a mount inside the
	 *        bucket may have apart from the bucket's
	 * @param string|null $guard set to the ETag record as it is before the
	 *        write, for verifyStored()
	 */
	private function writeAssembledObject(Folder $bucketFolder, string $objectKey, $assembled, int|float|null $mustFit = null, ?string &$guard = null): File {
		$targetFolder = $this->ensureParentFolder($bucketFolder, $objectKey);
		$fileName = basename($objectKey);
		if ($mustFit !== null) {
			$this->assertFits($targetFolder, $mustFit);
		}

		// Resolve first, write second: wrapping the write in the same try as the
		// lookup would catch a NotFoundException raised by putContent() and
		// retry it as a create against a file that already exists.
		$existing = null;
		try {
			$existing = $targetFolder->get($fileName);
		} catch (NotFoundException) {
			// Creating a new object.
		}

		if ($existing !== null && !($existing instanceof File)) {
			throw new S3AuthException('InvalidArgument', 'Target exists and is not a file', Http::STATUS_CONFLICT);
		}

		$this->fence();
		return $this->storeAndReread($targetFolder, $fileName, $existing, $assembled, $guard);
	}

	/**
	 * Parse the part list from a CompleteMultipartUpload body.
	 *
	 * @param \SimpleXMLElement|null $doc the parsed body, null if it did not
	 *        parse
	 * @return array<int, array{number: int, etag: string}>|null null when the
	 *         XML cannot be parsed or names more parts than an upload can have
	 */
	private function parseCompleteBody(?\SimpleXMLElement $doc): ?array {
		if ($doc === null || count($doc->Part) > self::MAX_COMPLETE_PARTS) {
			return null;
		}

		$parts = [];
		foreach ($doc->Part as $part) {
			// Digits only: a cast would read `10abc` as part 10. Past five
			// significant digits it is no part number (10000 is the most).
			$raw = trim((string)$part->PartNumber);
			if (!ctype_digit($raw) || strlen(ltrim($raw, '0')) > 5) {
				return null;
			}
			$number = (int)$raw;
			if ($number < 1) {
				return null;
			}
			// Required, as on S3: a part is bound to the ETag its upload
			// returned. `""` is as empty as nothing.
			$etag = trim((string)$part->ETag);
			if (trim($etag, '"') === '') {
				return null;
			}
			$parts[] = [
				'number' => $number,
				'etag' => $etag,
			];
		}

		return $parts === [] ? null : $parts;
	}

	/**
	 * Parse an XML request body, or return null when it is malformed or
	 * declares a DTD.
	 *
	 * The body is untrusted. Entity substitution stays off — `LIBXML_NOENT`,
	 * despite its name, switches it *on*, and with it libxml loads external
	 * entities (`file://`, `php://filter`). Inside Nextcloud that is only
	 * stopped by the null entity loader core installs at startup; outside of
	 * it, those flags read local files into whatever the document says.
	 *
	 * Turning substitution off is not enough on its own: SimpleXML still
	 * expands *internal* entities when an element is cast to a string. So a
	 * document that declares a DTD at all is refused. No S3 request carries
	 * one, and without a DTD there is no entity to expand, internal or
	 * external, whatever libxml's or Nextcloud's defaults are.
	 *
	 * The DTD is looked up on the parsed tree rather than by searching the raw
	 * bytes for `<!DOCTYPE`, which a UTF-16 body would slip past. Parsing it
	 * first is harmless: without `LIBXML_NOENT` or `LIBXML_DTDLOAD` libxml
	 * fetches nothing, and nothing is expanded until a value is read.
	 */
	private function parseXmlBody(string $xml): ?\SimpleXMLElement {
		if (trim($xml) === '') {
			return null;
		}

		$previous = libxml_use_internal_errors(true);
		try {
			$doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		if ($doc === false) {
			return null;
		}

		if (dom_import_simplexml($doc)->ownerDocument?->doctype !== null) {
			return null;
		}

		return $doc;
	}

	// ---- copy -------------------------------------------------------------

	/**
	 * CopyObject: server-side copy from `x-amz-copy-source`.
	 */
	private function copyObject(
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $copySource,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		$sourceKey = $this->parseCopySource($copySource, $bucketName);
		if ($sourceKey === null) {
			return $this->errorResponse('InvalidArgument', 'Malformed or cross-bucket x-amz-copy-source', $resource, Http::STATUS_BAD_REQUEST);
		}

		// Conditions on the target, as on PutObject.
		$ifMatch = $this->conditionHeader('If-Match');
		$ifNoneMatch = $this->conditionHeader('If-None-Match');
		$handle = null;

		try {
			// Source conditions and open are one critical section. Its key lock
			// is released before the target lock is taken, so opposing copies do
			// not nest key locks and a self-copy cannot deadlock on its own row.
			[$source, $handle, $read] = $this->openConditionedCopySource($bucketFolder, $sourceKey, true);
			assert($read !== null);
			$this->prehashTarget($bucketFolder, $objectKey, $ifMatch, $ifNoneMatch);

			$result = $this->writeIfPreconditionsHold($bucketFolder, $objectKey, $ifMatch, $ifNoneMatch, $source->getSize(), function (?File $existing) use ($bucketFolder, $objectKey, $source, $handle, $read): array {
				// Same file by id, not by comparing the keys: two spellings
				// can reach one file -- on a case-insensitive storage such
				// as an SMB mount, `A` and `a` do. A self-copy writes nothing.
				if ($existing !== null && $existing->getId() === $source->getId()) {
					// The source lock was released before this target lock; the
					// same file id may already hold newer bytes. Use the fresh node.
					return [$this->etagService->get($existing), $existing->getMTime()];
				}

				// The quota is checked against the target's own folder. The copy
				// is held to the bytes actually read from the opened source, not
				// merely to its recorded ETag.
				$guard = null;
				$file = $this->writeAssembledObject($bucketFolder, $objectKey, $handle, $source->getSize(), $guard);

				if ($read->bytes() !== (int)$source->getSize()) {
					$this->logger->warning('S3 copy: the source could not be read completely', [
						'app' => 's3_api',
						'path' => $source->getPath(),
						'size' => $source->getSize(),
						'read' => $read->bytes(),
					]);
					$this->afterFailedWrite($file, $guard);
					throw new S3AuthException('InternalError', 'The copy source could not be read completely, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
				}

				return [$this->verifyStored($file, $read->bytes(), $read->md5(), null, null, $guard), $file->getMTime()];
			});
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		} catch (LockedException) {
			return $this->errorResponse('SlowDown', 'The object is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
		} finally {
			if (is_resource($handle)) {
				fclose($handle);
			}
		}

		return $this->xmlResponse($this->responseBuilder->copyObjectResultXml($result[0], $result[1]));
	}

	/**
	 * UploadPartCopy: a part whose bytes come from another object, optionally a
	 * byte range of it. This is how clients concatenate objects server-side.
	 */
	private function uploadPartCopy(
		$bucket,
		Folder $bucketFolder,
		string $bucketName,
		string $objectKey,
		string $uploadId,
		string $partNumber,
		string $copySource,
		string $permission,
	): Response {
		$resource = '/' . $bucketName . '/' . $objectKey;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		if (!ctype_digit($partNumber)) {
			return $this->errorResponse('InvalidArgument', 'partNumber must be a number', $resource, Http::STATUS_BAD_REQUEST);
		}

		$sourceKey = $this->parseCopySource($copySource, $bucketName);
		if ($sourceKey === null) {
			return $this->errorResponse('InvalidArgument', 'Malformed or cross-bucket x-amz-copy-source', $resource, Http::STATUS_BAD_REQUEST);
		}

		$handle = null;
		$slice = null;
		try {
			$upload = $this->multipartService->get($uploadId, $bucket->getId(), $objectKey);
			$rangeHeader = trim((string)$this->request->getHeader('x-amz-copy-source-range'));
			[$source, $handle, $read] = $this->openConditionedCopySource($bucketFolder, $sourceKey, $rangeHeader === '');

			$size = $source->getSize();
			$range = $this->parseCopySourceRange($rangeHeader, $size);
			if ($range === false) {
				return $this->errorResponse('InvalidArgument', 'The x-amz-copy-source-range is not satisfiable', $resource, Http::STATUS_BAD_REQUEST);
			}

			// The same bounds as a part sent in the body: 5 GiB, as on S3,
			// and the bucket's free space, where the part is stored. A range
			// is cut out into the temp directory first, so it has to fit
			// there as well.
			$length = $range === null ? $size : $range[1] - $range[0] + 1;
			if ($length > self::MAX_OBJECT_BYTES) {
				return $this->errorResponse('InvalidRequest', 'The specified copy source is larger than the maximum allowable size for a copy source: ' . self::MAX_OBJECT_BYTES, $resource, Http::STATUS_BAD_REQUEST);
			}
			$free = $bucketFolder->getFreeSpace();
			if ((is_int($free) || is_float($free)) && $free >= 0 && $length > $free) {
				return $this->errorResponse('AccessDenied', 'Not enough free space for this upload', $resource, Http::STATUS_FORBIDDEN);
			}
			if ($range !== null) {
				$this->tempFiles->assertRoomFor($length);
			}

			// The source key lock is already released; its open handle holds the
			// bytes while the range or the whole part is copied.
			[$slice, $md5, $length] = $this->sliceOf($source, $range, $handle, $read);
			$etag = $this->multipartService->putPart($bucketFolder, $upload, (int)$partNumber, $slice, $length, $md5);
		} catch (NotFoundException) {
			return $this->errorResponse('NoSuchKey', 'The specified copy source does not exist', $resource, Http::STATUS_NOT_FOUND);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		} catch (LockedException) {
			return $this->errorResponse('SlowDown', 'The upload is locked by another operation, please retry', $resource, Http::STATUS_SERVICE_UNAVAILABLE);
		} finally {
			if (is_resource($slice)) {
				fclose($slice);
			}
			if (is_resource($handle)) {
				fclose($handle);
			}
		}

		return $this->xmlResponse($this->responseBuilder->copyPartResultXml($etag, time()));
	}

	/**
	 * Extract the key from `x-amz-copy-source`.
	 *
	 * The value is `/bucket/key` or `bucket/key`, percent-encoded, and may
	 * carry a `?versionId=` suffix -- only `null`, as there are no other
	 * versions; anything else makes the source invalid rather than be
	 * ignored, which copied the current content in place of the version
	 * asked for. Only copies inside the authorised bucket are allowed,
	 * since credentials are scoped to one bucket.
	 *
	 * The source key gets the same validation as a key in the request line:
	 * it is resolved to a path just the same, where `a//b` and `a/./b` would
	 * read `a/b`, and `.s3-uploads/…` the parts of an upload in progress.
	 */
	private function parseCopySource(string $copySource, string $bucketName): ?string {
		$value = ltrim($copySource, '/');

		$question = strpos($value, '?');
		if ($question !== false) {
			// Every pair, not parse_str(): it keeps only the last of
			// repeated names, so `versionId=alt&versionId=null` would pass.
			foreach (explode('&', substr($value, $question + 1)) as $pair) {
				if ($pair !== 'versionId=null') {
					return null;
				}
			}
			$value = substr($value, 0, $question);
		}

		$slash = strpos($value, '/');
		if ($slash === false) {
			return null;
		}

		$sourceBucket = rawurldecode(substr($value, 0, $slash));
		if ($sourceBucket !== $bucketName) {
			return null;
		}

		$key = rawurldecode(substr($value, $slash + 1));

		return $this->isUsableKey($key) ? $key : null;
	}

	/**
	 * @return array{0: int, 1: int}|null|false null for the whole object, false
	 *         when the range cannot be satisfied
	 */
	private function parseCopySourceRange(string $header, int $size): array|null|false {
		if ($header === '') {
			return null;
		}

		if (!str_starts_with($header, 'bytes=')) {
			return false;
		}

		$spec = substr($header, 6);
		$dash = strpos($spec, '-');
		if ($dash === false) {
			return false;
		}

		$fromRaw = trim(substr($spec, 0, $dash));
		$toRaw = trim(substr($spec, $dash + 1));

		// Unlike Range, a copy-source range must be fully specified.
		if (!ctype_digit($fromRaw) || !ctype_digit($toRaw)) {
			return false;
		}

		$start = (int)$fromRaw;
		$end = (int)$toRaw;

		if ($start > $end || $start >= $size || $end >= $size) {
			return false;
		}

		return [$start, $end];
	}

	/**
	 * Resolve a copy source, evaluate its conditions and open it under the
	 * source key's lock. The caller releases that lock before taking another
	 * key's lock, but keeps the returned handle open until the copy is done.
	 *
	 * @return array{0: File, 1: resource, 2: ?ReadDigest}
	 */
	private function openConditionedCopySource(Folder $bucketFolder, string $sourceKey, bool $hash): array {
		return $this->objectLock->withLock($bucketFolder, $sourceKey, function () use ($bucketFolder, $sourceKey, $hash): array {
			try {
				$source = $bucketFolder->get($sourceKey);
			} catch (NotFoundException) {
				throw new S3AuthException('NoSuchKey', 'The specified copy source does not exist', Http::STATUS_NOT_FOUND);
			}
			if (!($source instanceof File)) {
				throw new S3AuthException('NoSuchKey', 'The copy source is not a file', Http::STATUS_NOT_FOUND);
			}
			if (!ContentAccess::canDownload($source)) {
				throw new S3AuthException('AccessDenied', 'The owner of this file does not allow downloading it', Http::STATUS_FORBIDDEN);
			}
			if (!$this->copySourcePreconditionsHold($source)) {
				throw $this->preconditionFailed();
			}

			[$handle, $read] = $this->openCopySource($bucketFolder, $sourceKey, $source, $hash);
			return [$source, $handle, $read];
		});
	}

	/**
	 * Open a copy source for reading, as it was when its conditions were
	 * checked.
	 *
	 * Once open, with Nextcloud's file locking on, the shared lock of the
	 * handle keeps writers out until it is closed. Between the check of
	 * `x-amz-copy-source-if-*` and the open, the source may have changed:
	 * then it would copy a version the client did not ask for. Looked up
	 * again after the open, like a GET (changedSince()); if it changed,
	 * 503 and the retry checks the conditions anew. Without file locking
	 * it can still change while it is read; the copy then holds the bytes
	 * read, checked as such.
	 *
	 * @param bool $hash whether to hash what is read; not for a range,
	 *        which hashes its slice itself and seeks, which a filtered
	 *        stream does not do reliably
	 * @return array{0: resource, 1: ?ReadDigest}
	 * @throws S3AuthException
	 */
	private function openCopySource(Folder $bucketFolder, string $sourceKey, File $source, bool $hash = true): array {
		$handle = $source->fopen('rb');
		if ($handle === false) {
			throw new S3AuthException('InternalError', 'Cannot read copy source', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		try {
			if ($this->changedSince($bucketFolder, $sourceKey, $source)) {
				throw new S3AuthException('SlowDown', 'The copy source changed while it was being read, please retry', Http::STATUS_SERVICE_UNAVAILABLE);
			}
			$read = $hash ? HashFilter::append($handle) : null;
		} catch (\Throwable $e) {
			fclose($handle);
			throw $e;
		}
		return [$handle, $read];
	}

	/**
	 * A stream over `$range` of `$file`, or the whole file when null.
	 *
	 * A range is copied out into a temp file, and every byte of it has to
	 * arrive: a source that ends early, or a temp directory that fills up,
	 * fails the request instead of storing a shorter part.
	 *
	 * @param array{0: int, 1: int}|null $range
	 * @param resource $handle source opened by openConditionedCopySource()
	 * @return array{0: resource, 1: string|\Closure(): string, 2: int} the
	 *         stream; the MD5 of the bytes read from it, hex: for a range at
	 *         once, for the whole file once the stream has been read; and
	 *         how many bytes the stream holds -- for the whole file what it
	 *         measured once open, see openCopySource()
	 * @throws S3AuthException
	 */
	private function sliceOf(File $file, ?array $range, $handle, ?ReadDigest $read): array {
		if ($read !== null) {
			return [$handle, static fn(): string => $read->md5(), (int)$file->getSize()];
		}

		$md5 = hash_init('md5');

		try {
			$out = $this->tempFiles->open();
		} catch (S3AuthException $e) {
			fclose($handle);
			throw $e;
		}

		$short = new S3AuthException('InternalError', 'The copy source ended before the requested range', Http::STATUS_INTERNAL_SERVER_ERROR);
		try {
			// Some storages only stream and cannot seek: skip forward by
			// reading, as S3ObjectResponse does. Copying from offset 0
			// instead would store the wrong bytes.
			if ($range[0] > 0 && fseek($handle, $range[0]) !== 0) {
				$skipped = 0;
				while ($skipped < $range[0]) {
					$buf = fread($handle, (int)min(1024 * 1024, $range[0] - $skipped));
					if ($buf === false || $buf === '') {
						throw $short;
					}
					$skipped += strlen($buf);
				}
			}

			$remaining = $range[1] - $range[0] + 1;
			while ($remaining > 0) {
				$buf = fread($handle, (int)min(1024 * 1024, $remaining));
				if ($buf === false || $buf === '') {
					throw $short;
				}
				hash_update($md5, $buf);
				TempFiles::writeAll($out, $buf);
				$remaining -= strlen($buf);
			}
		} catch (\Throwable $e) {
			fclose($out);
			throw $e;
		} finally {
			fclose($handle);
		}

		rewind($out);
		return [$out, hash_final($md5), $range[1] - $range[0] + 1];
	}

	// ---- bulk delete ------------------------------------------------------

	private function deleteObjects(Folder $bucketFolder, string $bucketName, string $permission): Response {
		$resource = '/' . $bucketName;

		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}

		try {
			$doc = $this->readXmlBody(true, true);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}
		if ($doc === null) {
			return $this->errorResponse('MalformedXML', 'The XML you provided was not well-formed', $resource, Http::STATUS_BAD_REQUEST);
		}

		// As on S3. Each key is a filesystem operation within one request, so
		// without a bound a single body could keep PHP busy indefinitely.
		if (count($doc->Object) > self::MAX_DELETE_KEYS) {
			return $this->errorResponse('MalformedXML', 'A delete request may name at most ' . self::MAX_DELETE_KEYS . ' keys', $resource, Http::STATUS_BAD_REQUEST);
		}

		$quiet = strtolower(trim((string)$doc->Quiet)) === 'true';

		$deleted = [];
		$errors = [];
		foreach ($doc->Object as $object) {
			$key = (string)$object->Key;
			if ($key === '') {
				continue;
			}

			// Keys arriving in the request body get the same validation as keys
			// in the request line. Nextcloud's file API is what actually stops a
			// traversal, but a rejected key belongs in the per-key error list
			// rather than as a caught exception.
			if (!$this->isUsableKey($key)) {
				$errors[] = ['key' => $key, 'code' => 'InvalidArgument', 'message' => 'The specified key is not valid'];
				continue;
			}

			$versionId = isset($object->VersionId) ? trim((string)$object->VersionId) : null;
			if ($versionId !== null && $versionId !== 'null') {
				$errors[] = ['key' => $key, 'code' => 'NoSuchVersion', 'message' => 'The specified version does not exist'];
				continue;
			}

			// Conditions S3 has and this store does not evaluate: refused
			// rather than ignored, which deleted regardless.
			if (isset($object->Size) || isset($object->LastModifiedTime)) {
				$errors[] = ['key' => $key, 'code' => 'NotImplemented', 'message' => 'Size and LastModifiedTime conditions are not supported'];
				continue;
			}

			// `<ETag>`: delete only that version, as If-Match on DeleteObject.
			// Presence and value are separate: an empty condition is malformed,
			// not an absent condition that would make the delete unconditional.
			$expectEtag = isset($object->ETag) ? trim((string)$object->ETag) : null;
			if ($expectEtag !== null && trim($expectEtag, '"') === '') {
				$errors[] = ['key' => $key, 'code' => 'InvalidArgument', 'message' => 'The ETag condition must not be empty'];
				continue;
			}
			if ($expectEtag !== null) {
				try {
					// Hash outside the key lock, as for DeleteObject; the locked
					// check below normally finds the record already current.
					$this->prehashTarget($bucketFolder, $key, $expectEtag, '');
					$this->objectLock->withLock($bucketFolder, $key, function () use ($bucketFolder, $key, $expectEtag): void {
						$existing = $this->targetFile($bucketFolder, $key);
						if ($existing === null) {
							throw new S3AuthException('NoSuchKey', 'The specified key does not exist', Http::STATUS_NOT_FOUND);
						}
						if (!ContentAccess::canDownload($existing)) {
							throw new S3AuthException('AccessDenied', 'The owner of this file does not allow evaluating a content ETag', Http::STATUS_FORBIDDEN);
						}
						if (!$this->etagMatches($expectEtag, $this->etagService->get($existing))) {
							throw $this->preconditionFailed();
						}
						$this->fence();
						$fileId = $existing->getId();
						$existing->delete();
						$this->etagService->forget($fileId);
					});
					$deleted[] = $key;
				} catch (S3AuthException $e) {
					$errors[] = ['key' => $key, 'code' => $e->getS3Code(), 'message' => $e->getMessage()];
				} catch (LockedException) {
					$errors[] = ['key' => $key, 'code' => 'SlowDown', 'message' => 'The object is locked, please retry'];
				} catch (\Throwable) {
					$errors[] = ['key' => $key, 'code' => 'InternalError', 'message' => 'Could not delete the object'];
				}
				continue;
			}

			try {
				$node = $bucketFolder->get($key);
				// Same as DeleteObject: a folder is not an object, so it is
				// reported as deleted without touching it.
				if ($node instanceof File) {
					$fileId = $node->getId();
					$node->delete();
					$this->etagService->forget($fileId);
				}
				$deleted[] = $key;
			} catch (NotFoundException) {
				// Deleting a missing key is a success in S3.
				$deleted[] = $key;
			} catch (LockedException) {
				$errors[] = ['key' => $key, 'code' => 'SlowDown', 'message' => 'The object is locked, please retry'];
			} catch (\Throwable) {
				$errors[] = ['key' => $key, 'code' => 'InternalError', 'message' => 'Could not delete the object'];
			}
		}

		// One request can take a thousand objects with it, so it leaves a
		// trace of its own beside the per-file entries Nextcloud's audit log
		// writes anyway.
		$this->logger->info('S3 DeleteObjects', [
			'app' => 's3_api',
			'bucket' => $bucketName,
			'accessKey' => $this->accessKey,
			'deleted' => count($deleted),
			'errors' => count($errors),
		]);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'S3 DeleteObjects in bucket "%s" with access key "%s": %s deleted, %s failed',
			[
				'bucket' => $bucketName,
				'accessKey' => $this->accessKey,
				'deleted' => (string)count($deleted),
				'errors' => (string)count($errors),
			],
		));

		return $this->xmlResponse(
			$this->responseBuilder->deleteResultXml($quiet ? [] : $deleted, $errors),
		);
	}

	// ---- bucket cors -------------------------------------------------------

	private const CORS_DISABLED_MESSAGE = 'CORS is disabled for this bucket in the Nextcloud settings';

	/**
	 * GetBucketCors. Any key of the bucket may read the rules: they are
	 * what every browser sees in the preflight anyway.
	 */
	private function getBucketCors(Bucket $bucket, string $resource): Response {
		$rules = $bucket->getCorsRuleList();
		if (!$bucket->isCorsEnabled() || $rules === null) {
			return $this->errorResponse('NoSuchCORSConfiguration', 'The CORS configuration does not exist', $resource, Http::STATUS_NOT_FOUND);
		}
		return $this->xmlResponse($this->responseBuilder->corsConfigurationXml($rules));
	}

	/**
	 * PutBucketCors. Only within the switch the owner flipped in the
	 * settings: a key can change the rules, never turn CORS on.
	 */
	private function putBucketCors(Bucket $bucket, string $resource, string $permission): Response {
		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}
		if (!$bucket->isCorsEnabled()) {
			return $this->errorResponse('AccessDenied', self::CORS_DISABLED_MESSAGE, $resource, Http::STATUS_FORBIDDEN);
		}

		try {
			// Content-MD5 or a checksum, signed, as for DeleteObjects: S3
			// requires one here too, and it keeps a captured request from
			// being replayed with other rules.
			$doc = $this->readXmlBody(true, true, CorsService::MAX_CONFIG_BYTES);
		} catch (S3AuthException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, $e->getHttpStatus());
		}
		if ($doc === null) {
			return $this->errorResponse('MalformedXML', 'The XML you provided was not well-formed', $resource, Http::STATUS_BAD_REQUEST);
		}

		try {
			$rules = CorsService::parseXml($doc);
		} catch (CorsConfigException $e) {
			return $this->errorResponse($e->getS3Code(), $e->getMessage(), $resource, Http::STATUS_BAD_REQUEST);
		}

		if (!$this->bucketService->saveCorsRulesIfEnabled($bucket, $rules)) {
			// The owner switched CORS off while this request was under way.
			return $this->errorResponse('AccessDenied', self::CORS_DISABLED_MESSAGE, $resource, Http::STATUS_FORBIDDEN);
		}
		$this->auditCors('S3 bucket "%s": CORS rules set with access key "%s"', $bucket);

		return new DataDisplayResponse('', Http::STATUS_OK);
	}

	/**
	 * DeleteBucketCors: drops the rules, leaves the owner's switch alone.
	 */
	private function deleteBucketCors(Bucket $bucket, string $resource, string $permission): Response {
		if ($permission !== 'readwrite') {
			return $this->errorResponse('AccessDenied', 'Write access denied', $resource, Http::STATUS_FORBIDDEN);
		}
		if (!$bucket->isCorsEnabled()) {
			return $this->errorResponse('AccessDenied', self::CORS_DISABLED_MESSAGE, $resource, Http::STATUS_FORBIDDEN);
		}

		if (!$this->bucketService->saveCorsRulesIfEnabled($bucket, null)) {
			return $this->errorResponse('AccessDenied', self::CORS_DISABLED_MESSAGE, $resource, Http::STATUS_FORBIDDEN);
		}
		$this->auditCors('S3 bucket "%s": CORS rules deleted with access key "%s"', $bucket);

		return new DataDisplayResponse('', Http::STATUS_NO_CONTENT);
	}

	private function auditCors(string $message, Bucket $bucket): void {
		$parameters = [
			'bucket' => $bucket->getBucketName(),
			'accessKey' => $this->accessKey,
		];
		$this->logger->info(vsprintf($message, array_values($parameters)), ['app' => 's3_api', 'userId' => $bucket->getUserId()] + $parameters);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters));
	}

	/**
	 * Create and return the folder holding `$objectKey`.
	 */
	private function ensureParentFolder(Folder $bucketFolder, string $objectKey): Folder {
		$dir = dirname($objectKey);
		if ($dir === '' || $dir === '.') {
			return $bucketFolder;
		}

		$folder = $bucketFolder;
		foreach (explode('/', $dir) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			try {
				$sub = $folder->get($part);
			} catch (NotFoundException) {
				// Different object keys can need the same missing parent. Lock
				// only its creation, not the uploads, and check again after waiting:
				// another request may now have created it and populated its cache.
				$sub = $this->objectLock->withLock($folder, $part, function () use ($folder, $part) {
					try {
						return $folder->get($part);
					} catch (NotFoundException) {
						return $folder->newFolder($part);
					}
				});
			}
			if (!($sub instanceof Folder)) {
				throw new S3AuthException('InvalidArgument', 'Path component is not a directory', Http::STATUS_CONFLICT);
			}
			$folder = $sub;
		}

		return $folder;
	}

	private function viewOnlyResponse(string $resource, bool $withBody = true): Response {
		return $this->errorResponse('AccessDenied', 'The owner of this file does not allow downloading it', $resource, Http::STATUS_FORBIDDEN, $withBody);
	}

	private function xmlResponse(string $xml, int $status = Http::STATUS_OK): Response {
		$response = new DataDisplayResponse($xml, $status);
		$response->addHeader('Content-Type', 'application/xml');
		return $response;
	}

	/**
	 * An S3 error response; throttled when it answers a wrong guess.
	 *
	 * A wrong key or signature is what an attack looks like, whether in the
	 * request's signature or in one of its chunks', which only fails once
	 * the handler reads the body. Throttling here catches both. They are
	 * logged where an admin sees them, and the brute force metadata keeps
	 * the key too: the throttle itself is per address.
	 *
	 * @param bool $withBody false to omit the XML body, which a response to
	 *        HEAD must do
	 */
	private function errorResponse(string $code, string $message, string $resource, int $httpStatus, bool $withBody = true): Response {
		if ($withBody) {
			$response = $this->xmlResponse($this->responseBuilder->errorXml($code, $message, $resource), $httpStatus);
		} else {
			$response = new DataDisplayResponse('', $httpStatus);
			$response->addHeader('Content-Type', 'application/xml');
		}

		if (in_array($code, self::THROTTLED_CODES, true)) {
			$this->logger->warning('S3 authentication failed', [
				'app' => 's3_api',
				'code' => $code,
				'accessKey' => $this->accessKey,
				'remoteAddress' => $this->request->getRemoteAddress(),
			]);
			$response->throttle(['accessKey' => $this->accessKey]);
		}

		return $response;
	}
}
