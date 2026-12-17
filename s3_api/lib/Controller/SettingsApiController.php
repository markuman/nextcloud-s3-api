<?php

declare(strict_types=1);

namespace OCA\S3Api\Controller;

use OCA\S3Api\Service\ApiKeyService;
use OCA\S3Api\Service\BucketConflictException;
use OCA\S3Api\Service\BucketService;
use OCA\S3Api\Service\CorsConfigException;
use OCA\S3Api\Service\CorsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IProvider as ITokenProvider;
use OCP\Authentication\Token\IToken;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\Exception as DbException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;
use OCP\Security\Ip\IRemoteAddress;
use OCP\User\Backend\IPasswordConfirmationBackend;
use OCP\Lockdown\ILockdownManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

class SettingsApiController extends Controller {

	public function __construct(
		string $appName,
		IRequest $request,
		private BucketService $bucketService,
		private ApiKeyService $apiKeyService,
		private IEventDispatcher $eventDispatcher,
		private ILockdownManager $lockdownManager,
		private LoggerInterface $logger,
		private ISession $session,
		private IUserSession $userSession,
		private ITokenProvider $tokenProvider,
		private ITimeFactory $timeFactory,
		private IRemoteAddress $remoteAddress,
		private ?string $userId,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Refuse an app password that has no access to files.
	 *
	 * Such a token gets an empty filesystem from Nextcloud, but nothing here
	 * touches the filesystem on the way to a new key -- and the key then
	 * reaches the files without any token, so without the restriction. A
	 * bucket names a way into the files and a key opens it, so the whole
	 * API is off limits to such a token.
	 */
	private function refuseWithoutFilesystem(): ?JSONResponse {
		if ($this->lockdownManager->canAccessFilesystem()) {
			return null;
		}

		return new JSONResponse(['error' => 'This app password has no access to files'], Http::STATUS_FORBIDDEN);
	}

	/** As Nextcloud's own: 30 minutes, plus a little for the round trip. */
	private const PASSWORD_CONFIRM_SECONDS = 30 * 60 + 15;

	/**
	 * Refuse to issue a key to a browser session whose password was not
	 * confirmed in the last half hour, as Nextcloud does for app passwords:
	 * a key is a credential that outlives the session, so a hijacked
	 * session must not be able to mint one.
	 *
	 * Not Nextcloud's #[PasswordConfirmationRequired]: a client logged in
	 * with an app password -- the Ansible collection, scripts, what the
	 * README recommends -- has no session to confirm in, and the strict
	 * variant wants the account password with every call. An app password
	 * already is a credential the user created deliberately, so those pass,
	 * as do the cases Nextcloud itself exempts (SSO logins that cannot
	 * confirm, backends that cannot check a password, trusted addresses).
	 */
	private function refuseUnconfirmedPassword(): ?JSONResponse {
		try {
			$token = $this->tokenProvider->getToken($this->session->getId());
		} catch (InvalidTokenException|\OCP\Session\Exceptions\SessionNotAvailableException) {
			// allowsBypassPasswordConfirmation() came with 33.0.8 and
			// 34.0.3; before, there is no such exemption.
			// @phpstan-ignore function.alreadyNarrowedType (older 33.0.x, 34.0.x)
			if (method_exists($this->remoteAddress, 'allowsBypassPasswordConfirmation')
				&& $this->remoteAddress->allowsBypassPasswordConfirmation()) {
				return null;
			}
			$token = null;
		}

		if ($token !== null) {
			if ($token->getType() === IToken::PERMANENT_TOKEN) {
				// An app password, not a browser session.
				return null;
			}
			$scope = $token->getScopeAsArray();
			if (($scope[IToken::SCOPE_SKIP_PASSWORD_VALIDATION] ?? false) === true) {
				return null;
			}
		} elseif ($this->session->get('app_password') !== null) {
			// Basic auth with an app password, without a session token.
			return null;
		}

		$user = $this->userSession->getUser();
		// Nextcloud's PasswordConfirmationMiddleware exempts exactly these SSO
		// backends: their browser sessions have no local password to confirm.
		if ($user !== null && in_array($user->getBackendClassName(), ['user_saml', 'user_globalsiteselector'], true)) {
			return null;
		}

		$backend = $user?->getBackend();
		if ($user !== null && $backend instanceof IPasswordConfirmationBackend && !$backend->canConfirmPassword($user->getUID())) {
			return null;
		}

		$lastConfirm = (int)$this->session->get('last-password-confirm');
		if ($lastConfirm >= $this->timeFactory->getTime() - self::PASSWORD_CONFIRM_SECONDS) {
			return null;
		}

		return new JSONResponse(['message' => 'Password confirmation is required', 'error' => 'Password confirmation is required'], Http::STATUS_FORBIDDEN);
	}

	/**
	 * Record a change to buckets or keys: in nextcloud.log at info level, and
	 * in admin_audit's audit.log when that app is enabled.
	 *
	 * @param array<string, string> $parameters filled into `$message` in order
	 */
	private function audit(string $message, array $parameters): void {
		$this->logger->info(vsprintf($message, array_values($parameters)), [
			'app' => 's3_api',
			'userId' => $this->userId,
		] + $parameters);
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent($message, $parameters));
	}

	#[NoAdminRequired]
	public function listBuckets(): JSONResponse {
		$refused = $this->refuseWithoutFilesystem();
		if ($refused !== null) {
			return $refused;
		}

		$buckets = $this->bucketService->listBucketsWithCurrentPaths($this->userId);
		return new JSONResponse(array_map(fn($b) => $b->jsonSerialize(), $buckets));
	}

	#[NoAdminRequired]
	public function createBucket(): JSONResponse {
		$refused = $this->refuseWithoutFilesystem();
		if ($refused !== null) {
			return $refused;
		}

		$folderPath = $this->request->getParam('folderPath', '');
		$bucketName = $this->request->getParam('bucketName', '');

		// JSON can carry any type here; the service takes strings, and a
		// TypeError would end as a 500.
		if (!is_string($folderPath) || !is_string($bucketName) || $folderPath === '' || $bucketName === '') {
			return new JSONResponse(['error' => 'folderPath and bucketName are required'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$bucket = $this->bucketService->createBucket($this->userId, $folderPath, $bucketName);
			$this->audit('S3 bucket "%s" created on folder "%s" by user "%s"', [
				'bucket' => $bucket->getBucketName(),
				'folder' => $bucket->getFolderPath(),
				'user' => (string)$this->userId,
			]);
			return new JSONResponse($bucket->jsonSerialize(), Http::STATUS_CREATED);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (BucketConflictException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_CONFLICT);
		} catch (DbException $e) {
			// The service checks for a duplicate name first, so reaching the
			// index means two requests raced. Same conflict, same answer — and
			// notably not a 500 with the driver's message in it, which is what
			// this used to do for the far more common non-racing case.
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return new JSONResponse(
					['error' => 'A bucket named "' . $bucketName . '" already exists'],
					Http::STATUS_CONFLICT,
				);
			}

			$this->logger->error('Failed to create S3 bucket', ['app' => 's3_api', 'exception' => $e]);
			return new JSONResponse(['error' => 'Failed to create bucket'], Http::STATUS_INTERNAL_SERVER_ERROR);
		} catch (\Exception $e) {
			// Nothing here should reach the client: an unexpected failure could
			// carry a path or a driver detail in its message.
			$this->logger->error('Failed to create S3 bucket', ['app' => 's3_api', 'exception' => $e]);
			return new JSONResponse(['error' => 'Failed to create bucket'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	#[NoAdminRequired]
	public function deleteBucket(int $id): JSONResponse {
		$refused = $this->refuseWithoutFilesystem();
		if ($refused !== null) {
			return $refused;
		}

		try {
			$bucket = $this->bucketService->deleteBucket($id, $this->userId);
			$this->audit('S3 bucket "%s" and its keys deleted by user "%s"', [
				'bucket' => $bucket->getBucketName(),
				'user' => (string)$this->userId,
			]);
			return new JSONResponse(['status' => 'ok']);
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => 'Bucket not found'], Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * Switch CORS on or off for a bucket, and set its rules: either from a
	 * list of origins (`origins`, what the settings page sends) or as full
	 * rules (`rules`, as CorsService normalises them). Neither leaves the
	 * rules as they are, so switching off and on again loses nothing.
	 */
	#[NoAdminRequired]
	public function updateCors(int $id): JSONResponse {
		$refused = $this->refuseWithoutFilesystem();
		if ($refused !== null) {
			return $refused;
		}

		$enabled = $this->request->getParam('enabled');
		$origins = $this->request->getParam('origins');
		$rules = $this->request->getParam('rules');

		if (!is_bool($enabled)) {
			return new JSONResponse(['error' => 'enabled must be true or false'], Http::STATUS_BAD_REQUEST);
		}
		if ($origins !== null && $rules !== null) {
			return new JSONResponse(['error' => 'Send origins or rules, not both'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$bucket = $this->bucketService->getOwnedBucket($id, (string)$this->userId);
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => 'Bucket not found'], Http::STATUS_NOT_FOUND);
		}

		$before = $bucket->getCorsRuleList();
		$newRules = $before;
		$replaceRules = $origins !== null || $rules !== null;
		try {
			if ($origins !== null) {
				$rule = CorsService::defaultRuleForOrigins($origins);
				$newRules = $rule === null ? null : [$rule];
			} elseif ($rules !== null) {
				$newRules = $rules === [] ? null : CorsService::normalizeRules($rules);
			}
		} catch (CorsConfigException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}

		$wasEnabled = $bucket->isCorsEnabled();
		$bucket = $this->bucketService->saveCors($bucket, $enabled, $replaceRules, $newRules);

		$parameters = ['bucket' => $bucket->getBucketName(), 'user' => (string)$this->userId];
		if ($enabled !== $wasEnabled) {
			$this->audit($enabled ? 'S3 bucket "%s": CORS enabled by user "%s"' : 'S3 bucket "%s": CORS disabled by user "%s"', $parameters);
		}
		if ($replaceRules && $newRules !== $before) {
			$this->audit('S3 bucket "%s": CORS rules changed by user "%s"', $parameters);
		}

		return new JSONResponse($bucket->jsonSerialize());
	}

	#[NoAdminRequired]
	public function listKeys(int $bucketId): JSONResponse {
		$refused = $this->refuseWithoutFilesystem();
		if ($refused !== null) {
			return $refused;
		}

		try {
			$keys = $this->apiKeyService->listKeys($bucketId, $this->userId);
			return new JSONResponse(array_map(fn($k) => $k->jsonSerialize(), $keys));
		} catch (DoesNotExistException) {
			// Same answer whether the bucket belongs to someone else or does not
			// exist, so the response cannot be used to probe for bucket ids.
			return new JSONResponse(['error' => 'Bucket not found'], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function createKey(int $bucketId): JSONResponse {
		$refused = $this->refuseWithoutFilesystem() ?? $this->refuseUnconfirmedPassword();
		if ($refused !== null) {
			return $refused;
		}

		$permission = $this->request->getParam('permission', 'readonly');
		$label = $this->request->getParam('label', '') ?? '';

		if (!is_string($permission) || !is_string($label)) {
			return new JSONResponse(['error' => 'permission and label must be strings'], Http::STATUS_BAD_REQUEST);
		}
		// The column holds 255 characters; longer used to be a database error.
		if (mb_strlen($label) > 255) {
			return new JSONResponse(['error' => 'Label must be at most 255 characters'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$result = $this->apiKeyService->createKey(
				$this->userId,
				$bucketId,
				$permission,
				$label !== '' ? $label : null,
			);

			$data = $result['key']->jsonSerialize();
			$data['secretKey'] = $result['secretKey'];

			$this->audit('S3 access key "%s" (%s) created for bucket %s by user "%s"', [
				'accessKey' => $result['key']->getAccessKey(),
				'permission' => $result['key']->getPermission(),
				'bucketId' => (string)$bucketId,
				'user' => (string)$this->userId,
			]);

			return new JSONResponse($data, Http::STATUS_CREATED);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => 'Bucket not found'], Http::STATUS_NOT_FOUND);
		}
	}

	#[NoAdminRequired]
	public function deleteKey(int $bucketId, int $keyId): JSONResponse {
		$refused = $this->refuseWithoutFilesystem();
		if ($refused !== null) {
			return $refused;
		}

		try {
			$key = $this->apiKeyService->deleteKey($keyId, $bucketId, $this->userId);
			$this->audit('S3 access key "%s" of bucket %s deleted by user "%s"', [
				'accessKey' => $key->getAccessKey(),
				'bucketId' => (string)$bucketId,
				'user' => (string)$this->userId,
			]);
			return new JSONResponse(['status' => 'ok']);
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => 'Key not found'], Http::STATUS_NOT_FOUND);
		}
	}
}
