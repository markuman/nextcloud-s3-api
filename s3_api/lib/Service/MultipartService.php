<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

use OCA\Files_Trashbin\Events\MoveToTrashEvent;
use OCA\S3Api\Db\Upload;
use OCA\S3Api\Db\UploadMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Multipart uploads.
 *
 * Parts are kept as files under a scratch folder in the bucket
 * (`.s3-uploads/<uploadId>/<partNumber>`) and concatenated on completion.
 * Listings hide that folder, so it never shows up as an object, and it is
 * deleted past the trash bin, so it does not linger there either.
 */
class MultipartService {

	/** Scratch folder name inside a bucket. */
	public const SCRATCH_DIR = '.s3-uploads';

	/** Copy buffer for assembling parts. */
	private const CHUNK = 1024 * 1024;

	/**
	 * S3's minimum size for any part but the last.
	 */
	private const MIN_PART_SIZE = 5 * 1024 * 1024;

	/**
	 * Uploads one bucket may have in flight. S3 sets no such limit, but here
	 * every upload is a row and a folder, and an unfinished one is only
	 * reclaimed after a week: without a bound, a key could pile them up
	 * faster than cleanup takes them away. Real clients run a handful in
	 * parallel.
	 */
	public const MAX_UPLOADS_PER_BUCKET = 1000;

	/** Multipart uploads untouched for this long are abandoned. */
	public const UPLOAD_MAX_AGE_SECONDS = 7 * 24 * 3600;

	/**
	 * Abandoned uploads one CreateMultipartUpload clears away when the
	 * bucket is at its limit. Each is a folder delete, so a request does
	 * not take them all on, but every create that hits the limit makes room.
	 */
	private const REAP_ON_CREATE = 50;

	/** A part swap takes a moment; a lock left by a dead one goes soon. */
	private const PART_SWAP_STALE_SECONDS = 60;

	public function __construct(
		private UploadMapper $uploadMapper,
		private IEventDispatcher $eventDispatcher,
		private TempFiles $tempFiles,
		private EtagService $etagService,
		private ObjectLockService $objectLock,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Begin an upload and return its id.
	 *
	 * At the limit, uploads of this bucket that are past their age are
	 * discarded first, as the cleanup job would. That job only gets to them
	 * a batch every few hours, and a client that crashed through a thousand
	 * uploads should not keep the bucket from taking new ones once those
	 * have expired.
	 *
	 * @throws S3AuthException when the bucket has too many uploads in flight
	 */
	public function create(Folder $bucketFolder, int $bucketId, string $userId, string $objectKey): string {
		// Not atomic with the insert: concurrent creates can overshoot by a
		// few, which is fine for a bound that only has to stop a pile-up.
		if ($this->uploadMapper->countByBucket($bucketId) >= self::MAX_UPLOADS_PER_BUCKET) {
			$cutoff = new \DateTime('@' . (time() - self::UPLOAD_MAX_AGE_SECONDS));
			foreach ($this->uploadMapper->findOlderThanInBucket($bucketId, $cutoff, self::REAP_ON_CREATE) as $expired) {
				$this->discard($bucketFolder, $expired);
			}

			if ($this->uploadMapper->countByBucket($bucketId) >= self::MAX_UPLOADS_PER_BUCKET) {
				throw new S3AuthException(
					'InvalidRequest',
					'Too many multipart uploads in progress for this bucket; complete or abort some first',
					Http::STATUS_BAD_REQUEST,
				);
			}
		}

		$uploadId = bin2hex(random_bytes(16));

		$upload = new Upload();
		$upload->setUploadId($uploadId);
		$upload->setBucketId($bucketId);
		$upload->setObjectKey($objectKey);
		$upload->setUserId($userId);
		$upload->setCreatedAt(new \DateTime());
		$this->uploadMapper->insert($upload);

		// The upload's folder is made here, once, rather than by whichever
		// part arrives first: SDKs send the first parts in parallel, and
		// each of them found the folder missing and tried to create it.
		// Nextcloud lets the losers of that race wait 25 ms for the winner
		// and then refuses -- a 403 that no client retries.
		try {
			$this->partFolder($bucketFolder, $uploadId, $upload);
		} catch (\Throwable $e) {
			$this->uploadMapper->delete($upload);
			throw $e;
		}

		return $uploadId;
	}

	/**
	 * @throws S3AuthException when the id is unknown or targets another key
	 */
	public function get(string $uploadId, int $bucketId, ?string $expectKey = null): Upload {
		try {
			$upload = $this->uploadMapper->findByUploadId($uploadId, $bucketId);
		} catch (DoesNotExistException) {
			throw new S3AuthException(
				'NoSuchUpload',
				'The specified multipart upload does not exist',
				Http::STATUS_NOT_FOUND,
			);
		}

		if ($expectKey !== null && $upload->getObjectKey() !== $expectKey) {
			throw new S3AuthException(
				'NoSuchUpload',
				'The specified multipart upload does not exist for this key',
				Http::STATUS_NOT_FOUND,
			);
		}

		return $upload;
	}

	/**
	 * Store one part, returning its ETag.
	 *
	 * Written under a staging name first (`.00001.<random>`, which no
	 * listing takes for a part), checked, and only then moved to the part's
	 * name, replacing an earlier upload of the same part. A part that fails
	 * a check is removed -- it is this request's own staging file, nobody
	 * else's -- and the earlier part, if any, stays usable, also when the
	 * final move fails (swapInPart()). A part sent twice at once: the swaps
	 * take turns, the last wins, both are complete parts, and the ETag each
	 * request returns is checked again at completion.
	 *
	 * @param resource $stream decoded part content
	 * @param int $size bytes in `$stream`; a part stored with any other size
	 *        is refused
	 * @param string|\Closure(): string|null $md5 hex MD5 of `$stream`, or
	 *        what gives it once the stream has been read: a part whose
	 *        stored bytes hash to anything else is refused as well
	 */
	public function putPart(Folder $bucketFolder, Upload $upload, int $partNumber, $stream, int $size, string|\Closure|null $md5 = null): string {
		$uploadId = $upload->getUploadId();
		if ($partNumber < 1 || $partNumber > 10000) {
			throw new S3AuthException(
				'InvalidArgument',
				'Part number must be between 1 and 10000',
				Http::STATUS_BAD_REQUEST,
			);
		}

		$folder = $this->partFolder($bucketFolder, $uploadId, $upload);
		$name = $this->partName($partNumber);
		$stagingName = '.' . $name . '.' . bin2hex(random_bytes(6));
		try {
			$staging = $folder->newFile($stagingName, $stream);
		} catch (\Throwable $e) {
			// The storage may have left part of it behind; the name is this
			// request's own.
			try {
				$this->deleteForGood($folder->get($stagingName));
			} catch (\Throwable) {
				// Nothing was left.
			}
			throw $e;
		}

		try {
			if ($md5 instanceof \Closure) {
				$md5 = $md5();
			}

			// A short read or write on the way would otherwise be stored as
			// a part, and end up in the object, without anyone noticing.
			if ((int)$staging->getSize() !== $size) {
				$this->logger->warning('S3 part: the stored file has a different size than this request wrote', [
					'app' => 's3_api',
					'uploadId' => $uploadId,
					'part' => $partNumber,
					'expected' => $size,
					'stored' => $staging->getSize(),
				]);
				throw new S3AuthException('InternalError', 'The part was not stored completely, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
			}

			// The part ETag is the MD5 of its bytes, because
			// CompleteMultipartUpload derives the final ETag from the part
			// ETags. Same size, other bytes: the storage changed them on the
			// way; the read-back is done anyway, for the ETag.
			$etag = $this->etagService->md5Of($staging);
			if ($md5 !== null && !hash_equals($md5, $etag)) {
				$this->logger->error('S3 part: the stored bytes differ from the bytes received', [
					'app' => 's3_api',
					'uploadId' => $uploadId,
					'part' => $partNumber,
				]);
				throw new S3AuthException('InternalError', 'The part was not stored intact, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
			}
		} catch (\Throwable $e) {
			try {
				$this->deleteForGood($staging);
			} catch (\Throwable $cleanup) {
				// A staging leftover the upload's folder takes along; the
				// error the client gets is the one that matters.
				$this->logger->warning('S3 part: could not remove a staging file', ['app' => 's3_api', 'exception' => $cleanup]);
			}
			throw $e;
		}

		// The swap is short, and one per part number at a time: two at once
		// would take each other's backup for the earlier part.
		try {
			$this->objectLock->withNamedLock(
				'part:' . $uploadId . ':' . $partNumber,
				fn() => $this->swapInPart($folder, $name, $staging, $etag),
				self::PART_SWAP_STALE_SECONDS,
			);
		} catch (\Throwable $e) {
			try {
				// move() changes the node to its new path. Look up the original
				// name instead: after a successful swap it is gone, and the
				// canonical part must never be cleaned up through $staging.
				$this->deleteForGood($folder->get($stagingName));
			} catch (\Throwable) {
				// Moved already, or gone: nothing left to tidy up.
			}
			throw $e;
		}

		return $etag;
	}

	/**
	 * Move a checked staging file into a part's place and record its ETag.
	 *
	 * An earlier upload of the part is moved aside first, not deleted: if
	 * the move of the new one fails (storage, file lock), it is moved back
	 * and stays usable. Only once the new part is in place does it go, for
	 * good -- overwriting it by the move would make Nextcloud keep its
	 * bytes as a file version, which nothing reads and which outlives the
	 * upload.
	 *
	 * Both moves are fenced and both are recovered: a lock taken over by
	 * another request means this one stops with 503 and touches nothing --
	 * not the part, and not a part swapped in by the request that took over
	 * (a rename replaces a file that is there). A backup that cannot be put
	 * back stays as a hidden leftover, `.00001.old.<random>`.
	 */
	private function swapInPart(Folder $folder, string $name, File $staging, string $etag): void {
		$base = $folder->getPath() . '/';
		// Named before the move: should that fail after the rename went
		// through, the file is found by name again (move() runs hooks and
		// cache updates after it).
		$backupName = '.' . $name . '.old.' . bin2hex(random_bytes(6));

		try {
			$this->fencePart();
			try {
				$existing = $folder->get($name);
			} catch (NotFoundException) {
				$existing = null;
			}
			if ($existing instanceof File) {
				$existing->move($base . $backupName);
			}
		} catch (\Throwable $e) {
			$this->restoreBackup($folder, $name, $backupName);
			throw $e;
		}

		$part = null;
		try {
			$this->fencePart();
			$part = $staging->move($base . $name);
			if (!($part instanceof File)) {
				throw new S3AuthException('InternalError', 'Part path is not a file', Http::STATUS_INTERNAL_SERVER_ERROR);
			}
		} catch (\Throwable $e) {
			$this->restoreBackup($folder, $name, $backupName);
			throw $e;
		}

		// Recorded like an object's, so ListParts and Complete look it up
		// instead of reading every part again. The part is in place and
		// checked: a failed record does not fail the upload, it only costs
		// a hash later -- as long as no wrong record is left.
		try {
			$this->etagService->set($part, $etag);
		} catch (\Throwable $e) {
			$this->logger->warning('S3 part: could not record the ETag of a stored part', ['app' => 's3_api', 'exception' => $e]);
			try {
				$this->etagService->forget($part->getId());
			} catch (\Throwable) {
				// A moved file keeps its id; the staging file had no record.
			}
		}

		try {
			$backup = $folder->get($backupName);
		} catch (NotFoundException) {
			return;
		} catch (\Throwable $e) {
			// The new part is already committed. A storage or database error
			// while looking up the old one is only a hidden leftover, not a
			// failed upload; never send it through the outer staging cleanup.
			$this->logger->warning('S3 part: could not look up the replaced part', ['app' => 's3_api', 'exception' => $e]);
			return;
		}
		try {
			$backupId = $backup->getId();
			$this->deleteForGood($backup);
			$this->etagService->forget($backupId);
		} catch (\Throwable $e) {
			// A hidden leftover the upload's folder takes along.
			$this->logger->warning('S3 part: could not remove the replaced part', ['app' => 's3_api', 'exception' => $e]);
		}
	}

	/**
	 * Put an earlier part back, if the place is free and the lock is still
	 * held. Best effort: the caller rethrows its own error.
	 */
	private function restoreBackup(Folder $folder, string $name, string $backupName): void {
		try {
			try {
				$backup = $folder->get($backupName);
			} catch (NotFoundException) {
				// The move it belongs to did not happen.
				return;
			}
			if (!$backup instanceof File) {
				return;
			}

			// Only under a lock this request still holds: a request that
			// took the lock over may have swapped in its own part already,
			// and the rename below would replace it. A lost lock is what
			// this catches -- one that is still held cannot be broken
			// before the move right after it.
			if (!$this->objectLock->renew()) {
				$this->logger->warning('S3 part: an earlier part stays aside, this request lost its lock', [
					'app' => 's3_api',
					'path' => $backup->getPath(),
				]);
				return;
			}
			if ($folder->nodeExists($name)) {
				// Something newer is in place.
				return;
			}
			$backup->move($folder->getPath() . '/' . $name);
		} catch (\Throwable $e) {
			$this->logger->error('S3 part: could not put an earlier part back after a failed replacement', [
				'app' => 's3_api',
				'path' => $backupName,
				'exception' => $e,
			]);
		}
	}

	/**
	 * @throws S3AuthException SlowDown when the part's lock was taken over
	 */
	private function fencePart(): void {
		if (!$this->objectLock->renew()) {
			throw new S3AuthException('SlowDown', 'The part upload took too long and lost its lock, please retry', Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	/**
	 * Bytes the requested parts add up to, from the part folder's listing
	 * alone -- no ETag is looked up. Parts that are missing count as 0;
	 * complete() refuses them later.
	 *
	 * @param array<int, array{number: int, etag: string}> $requested
	 */
	public function requestedSize(Folder $bucketFolder, string $uploadId, array $requested): int|float {
		$folder = $this->partFolder($bucketFolder, $uploadId, null);
		if ($folder === null) {
			return 0;
		}

		$sizes = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File) {
				$sizes[$node->getName()] = $node->getSize();
			}
		}

		$total = 0;
		foreach ($requested as $part) {
			$total += $sizes[$this->partName($part['number'])] ?? 0;
		}
		return $total;
	}

	/**
	 * Numbers of the parts stored for an upload, ascending, without
	 * looking at their content.
	 *
	 * @return list<int>
	 */
	public function partNumbers(Folder $bucketFolder, string $uploadId): array {
		$folder = $this->partFolder($bucketFolder, $uploadId, null);
		if ($folder === null) {
			return [];
		}
		$numbers = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof File && preg_match('/^\d{5}$/D', $node->getName()) === 1 && (int)$node->getName() >= 1) {
				$numbers[] = (int)$node->getName();
			}
		}
		sort($numbers);
		return $numbers;
	}

	/**
	 * Parts currently stored for an upload, ordered by part number.
	 *
	 * @param list<int>|null $only part numbers to look at, or all; ETags are
	 *        only hashed for those, so a page of ListParts or a completion
	 *        naming three parts does not read every part there is
	 * @return array<int, array{number: int, size: int, etag: string, mtime: int}>
	 */
	public function listParts(Folder $bucketFolder, string $uploadId, ?array $only = null): array {
		$folder = $this->partFolder($bucketFolder, $uploadId, null);
		if ($folder === null) {
			return [];
		}

		$onlySet = $only === null ? null : array_fill_keys($only, true);
		$files = [];
		foreach ($folder->getDirectoryListing() as $node) {
			// Exactly what partName() writes: `00001` and nothing else is
			// part 1. A cast read `00001 (2)` -- a conflict copy, a sync
			// client's doing -- as part 1 too.
			if (!($node instanceof File) || preg_match('/^\d{5}$/D', $node->getName()) !== 1) {
				continue;
			}
			$number = (int)$node->getName();
			if ($number < 1) {
				continue;
			}
			if ($onlySet !== null && !isset($onlySet[$number])) {
				continue;
			}
			$files[$number] = $node;
		}

		// Recorded by putPart(), so one query for all of them; only a part
		// changed behind our back is hashed again.
		$cached = $this->etagService->cachedMany(array_values($files));

		$parts = [];
		foreach ($files as $number => $node) {
			if (!ContentAccess::canDownload($node)) {
				// A view-only share must not expose even a cached part MD5,
				// nor Nextcloud's etag, which can be the upstream MD5.
				$etag = S3ResponseBuilder::VIEW_ONLY_ETAG;
			} else {
				$etag = $cached[$node->getId()] ?? $this->partEtag($node);
			}
			$parts[$number] = [
				'number' => $number,
				'size' => $node->getSize(),
				'etag' => $etag,
				'mtime' => $node->getMTime(),
			];
		}

		ksort($parts);
		return $parts;
	}

	/**
	 * A part's ETag, hashed now. A part that cannot be read gets the `-0`
	 * placeholder a listing gives such an object -- no MD5, so complete()
	 * names it as unreadable instead of the whole ListParts failing.
	 */
	private function partEtag(File $node): string {
		try {
			return $this->etagService->get($node);
		} catch (S3AuthException $e) {
			if ($e->getS3Code() !== 'InternalError') {
				throw $e;
			}
			return trim((string)$node->getEtag(), '"') . '-0';
		}
	}

	/**
	 * Concatenate the requested parts into the target object.
	 *
	 * @param array<int, array{number: int, etag: string}> $requested parts in
	 *        the order the client specified
	 * @param \Closure(resource, int|float, string, string): File $resolveTarget
	 *        stores the assembled bytes, given their size, the object's ETag
	 *        and their MD5 (hex) to check what was stored against
	 * @param \Closure(): void $tick called while the parts are copied and
	 *        while the storage reads the assembled object, see
	 *        S3HeartbeatResponse
	 * @return array{file: File, etag: string}
	 * @throws S3AuthException on unknown, misordered or undersized parts
	 */
	public function complete(
		Folder $bucketFolder,
		Upload $upload,
		array $requested,
		\Closure $resolveTarget,
		\Closure $tick,
	): array {
		if ($requested === []) {
			throw new S3AuthException(
				'InvalidRequest',
				'You must specify at least one part',
				Http::STATUS_BAD_REQUEST,
			);
		}

		$available = $this->listParts($bucketFolder, $upload->getUploadId(), array_column($requested, 'number'));

		// Check the ordering over the whole list before looking at any single
		// part: a misordered list would otherwise be reported as whatever
		// happens to be wrong with the part that comes first, e.g. [2, 1] as
		// "part 2 is too small" because part 2 is no longer last.
		$lastNumber = 0;
		foreach ($requested as $part) {
			if ($part['number'] <= $lastNumber) {
				throw new S3AuthException(
					'InvalidPartOrder',
					'The list of parts was not in ascending order',
					Http::STATUS_BAD_REQUEST,
				);
			}
			$lastNumber = $part['number'];
		}

		foreach ($requested as $index => $part) {
			$number = $part['number'];

			if (!isset($available[$number])) {
				throw new S3AuthException(
					'InvalidPart',
					'One or more of the specified parts could not be found',
					Http::STATUS_BAD_REQUEST,
				);
			}

			// Always bound to the ETag the client got for the part: an empty
			// one would take whatever is stored under the number -- also a
			// part that failed its check and answered 500.
			$expectedEtag = trim($part['etag'], '"');
			if ($expectedEtag === '' || !hash_equals($available[$number]['etag'], $expectedEtag)) {
				throw new S3AuthException(
					'InvalidPart',
					'The ETag of part ' . $number . ' does not match',
					Http::STATUS_BAD_REQUEST,
				);
			}

			// Every part except the last must reach the minimum size.
			$isLast = $index === count($requested) - 1;
			if (!$isLast && $available[$number]['size'] < self::MIN_PART_SIZE) {
				throw new S3AuthException(
					'EntityTooSmall',
					'Part ' . $number . ' is smaller than the minimum allowed size',
					Http::STATUS_BAD_REQUEST,
				);
			}
		}

		$partFolder = $this->partFolder($bucketFolder, $upload->getUploadId(), null);
		if ($partFolder === null) {
			throw new S3AuthException('NoSuchUpload', 'Upload data is gone', Http::STATUS_NOT_FOUND);
		}

		// The object is assembled in the temp directory first and then stored
		// next to its parts, so it needs its full size in free space there
		// while they still take theirs, and in the temp directory too. Better
		// to say so now than after copying it all into a temp file only for
		// the quota to refuse it, or the temp directory to fill up for every
		// user of the instance.
		$total = 0;
		$binaryEtags = '';
		foreach ($requested as $part) {
			$total += $available[$part['number']]['size'];
			// A part's ETag is its MD5, unless it could not be read when it
			// was hashed: then it is Nextcloud's etag, which is no hex digest,
			// and hex2bin() would fail on it or take it for some other value.
			// The compound ETag would be wrong either way; the part is not
			// usable.
			$partEtag = $available[$part['number']]['etag'];
			if (preg_match('/^[0-9a-f]{32}$/D', $partEtag) !== 1) {
				throw new S3AuthException(
					'InvalidPart',
					'Part ' . $part['number'] . ' could not be read, please upload it again',
					Http::STATUS_BAD_REQUEST,
				);
			}
			$binaryEtags .= hex2bin($partEtag);
		}
		$free = $bucketFolder->getFreeSpace();
		if ((is_int($free) || is_float($free)) && $free >= 0 && $total > $free) {
			throw new S3AuthException(
				'EntityTooLarge',
				'Not enough free space to assemble the object',
				Http::STATUS_BAD_REQUEST,
			);
		}
		$this->tempFiles->assertRoomFor($total);

		// S3's multipart ETag: md5 of the concatenated part digests, suffixed
		// with the part count.
		$etag = md5($binaryEtags) . '-' . count($requested);

		// Assemble into a temp stream, then hand the finished bytes to the
		// storage in one call so the object never exists half-written.
		$assembled = $this->tempFiles->open();
		$objectHash = hash_init('md5');

		try {
			foreach ($requested as $part) {
				$node = $partFolder->get($this->partName($part['number']));
				if (!($node instanceof File)) {
					throw new S3AuthException('InvalidPart', 'Part vanished during completion', Http::STATUS_BAD_REQUEST);
				}

				$handle = $node->fopen('rb');
				if ($handle === false) {
					throw new S3AuthException('InternalError', 'Cannot read part', Http::STATUS_INTERNAL_SERVER_ERROR);
				}
				// Each part checked against its ETag, its MD5, on the way:
				// the bytes are read anyway, and a part that changed on the
				// disk since it was uploaded would otherwise go into the
				// object under the compound ETag of the old bytes.
				$partHash = hash_init('md5');
				$partBytes = 0;
				try {
					while (!feof($handle)) {
						$buf = fread($handle, self::CHUNK);
						if ($buf === false) {
							throw new S3AuthException('InternalError', 'Cannot read part', Http::STATUS_INTERNAL_SERVER_ERROR);
						}
						if ($buf === '') {
							// Nothing and no EOF would spin here; the size
							// check below reports a part that ended early.
							break;
						}
						hash_update($partHash, $buf);
						hash_update($objectHash, $buf);
						$partBytes += strlen($buf);
						TempFiles::writeAll($assembled, $buf);
						$tick();
					}
				} finally {
					fclose($handle);
				}
				// Short first: a part that could not be read to its end is a
				// read failure the client may retry (500), not a part that
				// changed (400, which SDKs do not retry).
				if ($partBytes !== (int)$available[$part['number']]['size']) {
					$this->logger->warning('S3 completion: a part could not be read completely', [
						'app' => 's3_api',
						'uploadId' => $upload->getUploadId(),
						'part' => $part['number'],
						'size' => $available[$part['number']]['size'],
						'read' => $partBytes,
					]);
					throw new S3AuthException('InternalError', 'Part ' . $part['number'] . ' could not be read completely, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
				}
				if (!hash_equals($available[$part['number']]['etag'], hash_final($partHash))) {
					throw new S3AuthException('InvalidPart', 'Part ' . $part['number'] . ' changed since it was uploaded, please upload it again', Http::STATUS_BAD_REQUEST);
				}
			}

			// Every byte of every part, or nothing: the parts are deleted
			// once the object is stored, so a short read here would leave a
			// truncated object and no way to assemble it again.
			if (ftell($assembled) !== (int)$total) {
				throw new S3AuthException('InternalError', 'The parts could not be read completely, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
			}

			rewind($assembled);
			// Storing it is one call, and for a large object the longer
			// half of the work: the heartbeat has to go on while it reads.
			TickFilter::append($assembled, $tick);

			/** @var File $file */
			$file = $resolveTarget($assembled, $total, $etag, hash_final($objectHash));
		} finally {
			if (is_resource($assembled)) {
				fclose($assembled);
			}
		}

		// The object is stored. A failure to tidy up must not turn that into
		// an error: the client would retry, and a retry with If-Match would
		// find the new ETag and fail. What is left, the cleanup job takes
		// once the upload is a week old.
		// A heartbeat in between, should storing have taken long after the
		// last read: that silence and the one of the delete do not add up.
		$tick();
		try {
			// Fenced: a completion that lost its upload's lock to a second
			// one must not take the parts from under it.
			if (!$this->objectLock->renew()) {
				throw new \RuntimeException('The completion lost its lock; the parts are left to the completion that took it');
			}
			$this->discard($bucketFolder, $upload);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not discard a completed multipart upload; the cleanup job will', [
				'app' => 's3_api',
				'uploadId' => $upload->getUploadId(),
				'exception' => $e,
			]);
		}

		return ['file' => $file, 'etag' => $etag];
	}

	/**
	 * Drop an upload's parts and its record.
	 *
	 * The folder goes first, then the record. A part being stored while
	 * this runs may make the upload's folder again after it was deleted
	 * here: partFolder() creates a missing one, under the scratch lock and
	 * only while the record exists. So once the record is gone, the folder
	 * is looked for once more under that lock: a part that got its folder
	 * in between is removed then, one that comes after finds no record and
	 * is refused. Otherwise the folder would stay, with nothing left that
	 * knows of it.
	 */
	public function discard(Folder $bucketFolder, Upload $upload): void {
		$this->deletePartFolder($bucketFolder, $upload->getUploadId());
		$this->uploadMapper->delete($upload);

		// Best effort: the upload is gone either way, and failing now would
		// tell the client otherwise. A part still being written into a folder
		// made meanwhile (LockedException) leaves that folder behind; it is
		// logged with its path.
		try {
			$this->objectLock->withLock($bucketFolder, self::SCRATCH_DIR, function () use ($bucketFolder, $upload): void {
				$this->deletePartFolder($bucketFolder, $upload->getUploadId());
				$this->pruneScratchRoot($bucketFolder);
			});
		} catch (S3AuthException) {
			// Busy: an empty root may stay until the next upload ends.
		} catch (\Throwable $e) {
			$this->logger->warning('Could not clean up after a multipart upload; its folder may be left behind', [
				'app' => 's3_api',
				'path' => $bucketFolder->getPath() . '/' . self::SCRATCH_DIR . '/' . $upload->getUploadId(),
				'exception' => $e,
			]);
		}
	}

	private function deletePartFolder(Folder $bucketFolder, string $uploadId): void {
		try {
			$folder = $this->partFolder($bucketFolder, $uploadId, null);
		} catch (S3AuthException) {
			// A scratch folder this app does not own (see scratchRoot()):
			// nothing in it is ours to delete.
			return;
		}
		if ($folder === null) {
			return;
		}

		// The parts' recorded ETags go with them: file ids are reused. In
		// one call with their folder, not part by part: that costs a hook
		// run and a propagation each, minutes for thousands of parts.
		$partIds = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$partIds[] = $node->getId();
		}
		$this->deleteForGood($folder);
		$this->etagService->forgetMany($partIds);
	}

	/**
	 * Drop every upload of a bucket that is being deleted, parts and
	 * records, so they do not outlive it: without the bucket nothing would
	 * know where its parts are any more.
	 *
	 * Upload by upload, not by deleting `.s3-uploads` as a whole: that
	 * folder belongs to the folder, not to the bucket, and another user may
	 * have a bucket on the same folder -- through a share, a group folder --
	 * with uploads of their own in it. Whatever fails for one upload -- a
	 * part being written, a read-only share -- is logged and does not stop
	 * the bucket from going: its keys are already gone by then. The records
	 * go in any case; the root folder only when it is empty, as always.
	 *
	 * @param Folder|null $bucketFolder null when the bucket's folder is
	 *        gone, and its parts with it
	 */
	public function discardAll(?Folder $bucketFolder, int $bucketId): void {
		if ($bucketFolder !== null) {
			foreach ($this->uploadMapper->findByBucket($bucketId) as $upload) {
				try {
					$this->discard($bucketFolder, $upload);
				} catch (\Throwable $e) {
					$this->logger->warning('Could not remove the parts of an upload of a deleted S3 bucket', [
						'app' => 's3_api',
						'uploadId' => $upload->getUploadId(),
						'path' => $bucketFolder->getPath() . '/' . self::SCRATCH_DIR . '/' . $upload->getUploadId(),
						'exception' => $e,
					]);
				}
			}
		}

		$this->uploadMapper->deleteByBucket($bucketId);
	}

	/**
	 * Delete scratch data without the detour through the trash bin.
	 *
	 * A plain delete() hands the node to the trash bin, so every completed or
	 * aborted upload left a full copy of its parts in the owner's trash —
	 * twice the space until the trash expired. The trash bin asks before it
	 * takes a node, through MoveToTrashEvent; answering no for exactly this
	 * node, and only while it is being deleted, leaves everything else the
	 * user deletes as recoverable as before.
	 *
	 * With the trash bin app disabled the event never fires, and delete() is
	 * final anyway.
	 */
	private function deleteForGood(Node $node): void {
		$id = $node->getId();
		$keepOutOfTrash = static function (Event $event) use ($id): void {
			if ($event instanceof MoveToTrashEvent && $event->getNode()->getId() === $id) {
				$event->disableTrashBin();
			}
		};

		$this->eventDispatcher->addListener(MoveToTrashEvent::class, $keepOutOfTrash);
		try {
			$node->delete();
		} finally {
			$this->eventDispatcher->removeListener(MoveToTrashEvent::class, $keepOutOfTrash);
		}
	}

	/**
	 * One page of a bucket's uploads, plus one more if there is a next page.
	 *
	 * @return Upload[]
	 */
	public function listUploads(int $bucketId, string $prefix, string $keyMarker, string $uploadIdMarker, int $maxUploads): array {
		return $this->uploadMapper->findByBucketPage($bucketId, $prefix, $keyMarker, $uploadIdMarker, $maxUploads + 1);
	}

	/**
	 * Remove the scratch root once the last upload is gone, so buckets do not
	 * keep an empty hidden folder around.
	 *
	 * Called under the scratch lock, or it could take the root away between
	 * partFolder() making it and making the upload's folder in it.
	 */
	private function pruneScratchRoot(Folder $bucketFolder): void {
		try {
			$root = $this->scratchRoot($bucketFolder);
		} catch (S3AuthException) {
			return;
		}
		if ($root !== null && $root->getDirectoryListing() === []) {
			$this->deleteForGood($root);
		}
	}

	/**
	 * The bucket's scratch root, or null when there is none yet.
	 *
	 * It has to be a folder on the bucket's own storage. When the bucket is
	 * the home folder, or any folder another user can share into, the name
	 * can be taken by a share, a group folder or an external mount: parts
	 * stored there would go to whoever owns it, and pruning would delete it.
	 * Such a folder is refused rather than used.
	 *
	 * @throws S3AuthException when the path is taken by something else
	 */
	private function scratchRoot(Folder $bucketFolder): ?Folder {
		try {
			$root = $bucketFolder->get(self::SCRATCH_DIR);
		} catch (NotFoundException) {
			return null;
		}

		if (!($root instanceof Folder)
			|| $root->getStorage()->getId() !== $bucketFolder->getStorage()->getId()) {
			$this->logger->warning('The multipart scratch folder of an S3 bucket is not a folder on the bucket\'s own storage; multipart uploads are refused until it is removed', [
				'app' => 's3_api',
				'path' => $root->getPath(),
			]);
			throw new S3AuthException(
				'AccessDenied',
				'The bucket\'s ' . self::SCRATCH_DIR . ' folder is not usable for multipart uploads',
				Http::STATUS_FORBIDDEN,
			);
		}

		return $root;
	}

	/**
	 * @param Upload|null $createFor create the folder when missing, for this
	 *        upload -- as long as its record still exists, see discard()
	 * @return ($createFor is null ? Folder|null : Folder)
	 */
	private function partFolder(Folder $bucketFolder, string $uploadId, ?Upload $createFor): ?Folder {
		// The id is generated by us and is pure hex, but treat it as untrusted
		// anyway: it arrives from the request.
		if (preg_match('/^[0-9a-f]{32}$/', $uploadId) !== 1) {
			throw new S3AuthException('NoSuchUpload', 'Malformed upload id', Http::STATUS_NOT_FOUND);
		}

		$folder = $this->uploadFolderIn($this->scratchRoot($bucketFolder), $uploadId);
		if ($folder !== null || $createFor === null) {
			return $folder;
		}

		// Creating is serialised per bucket: requests that both find a
		// folder missing would otherwise both create it, and Nextcloud
		// refuses the one that loses. The second one looks again under the
		// lock and finds what the first made.
		return $this->objectLock->withLock($bucketFolder, self::SCRATCH_DIR, function () use ($bucketFolder, $uploadId, $createFor): Folder {
			// Aborted meanwhile: making the folder now would leave it behind.
			$this->get($uploadId, $createFor->getBucketId());
			$root = $this->scratchRoot($bucketFolder) ?? $bucketFolder->newFolder(self::SCRATCH_DIR);
			return $this->uploadFolderIn($root, $uploadId) ?? $root->newFolder($uploadId);
		});
	}

	private function uploadFolderIn(?Folder $root, string $uploadId): ?Folder {
		if ($root === null) {
			return null;
		}

		try {
			$folder = $root->get($uploadId);
		} catch (NotFoundException) {
			return null;
		}

		if (!($folder instanceof Folder)) {
			throw new S3AuthException('InternalError', 'Upload path is not a folder', Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return $folder;
	}

	/**
	 * Zero-pad so a plain directory listing sorts numerically.
	 */
	private function partName(int $partNumber): string {
		return str_pad((string)$partNumber, 5, '0', STR_PAD_LEFT);
	}
}
