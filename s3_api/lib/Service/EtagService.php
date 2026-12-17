<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

use OCP\AppFramework\Http;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * ETags derived from an object's content.
 *
 * Nextcloud's etag is `md5(mtime + inode + dev + size)` and mtime only has
 * second resolution, so two writes of equally sized but different content
 * inside one second yield the same etag. S3 clients treat the ETag as the
 * object's version and use it for compare-and-swap, so such a collision makes a
 * lost update look like a success.
 *
 * The etag is therefore an MD5 of the bytes, stored per file id. That also
 * matches what clients expect from S3 for single-part objects. Multipart
 * objects keep S3's compound form (`<md5-of-part-md5s>-<n>`), which is why the
 * value is stored rather than always recomputed.
 *
 * A stored value is current while the file has the size, mtime and Nextcloud
 * etag it had when the value was recorded. Size and mtime alone miss a change
 * that keeps both -- a client that sets the mtime, a write within the same
 * second -- and then If-Match would match a version that is gone. Nextcloud
 * gives the file a new etag on every write it sees, so that one catches it.
 */
class EtagService {

	/**
	 * When another request may take over a hash that seems to have stalled.
	 *
	 * Short: a hasher that died -- php-fpm's timeout, the OOM killer, a
	 * restart -- would otherwise keep every read of the file at 503 until an
	 * object lock's fifteen minutes are up. Taking over from one that is
	 * merely slow costs a second hash of the file, nothing more.
	 */
	private const HASH_LOCK_STALE_SECONDS = 60;

	/** A persisted invalidation, never an ETag to report. */
	private const INVALIDATED_ETAG = '!invalid';

	public function __construct(
		private IDBConnection $db,
		private ObjectLockService $objectLock,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The ETag to report for a file, without surrounding quotes.
	 *
	 * Falls back to hashing the content when nothing is recorded yet -- the file
	 * may predate this app or have been written through the web UI, WebDAV or
	 * the sync client.
	 *
	 * Hashing reads the whole file before the request can answer, which for
	 * a large one takes longer than clients wait. Each retry used to start a
	 * hash of its own next to the ones still running. Now one request per
	 * file hashes; the others wait for it briefly and, if it takes longer,
	 * get 503 SlowDown and retry until the value is recorded.
	 *
	 * What a hash found is recorded only if the record is still the one
	 * seen before hashing (storeIfUnchanged()): a write that recorded its
	 * ETag meanwhile -- a completion's compound one, a conditional write's
	 * MD5 -- is never replaced by a hash of what was there before it.
	 *
	 * @param \Closure(): void|null $tick called while the content is read,
	 *        see S3HeartbeatResponse
	 * @param bool $logFailure false for a listing, which would log the same
	 *        unreadable file on every page; GET and HEAD of it log it
	 * @throws S3AuthException SlowDown while another request hashes the file
	 */
	public function get(File $file, ?\Closure $tick = null, bool $logFailure = true): string {
		$etag = $this->current($file, $this->lookup($file->getId()));
		if ($etag !== null) {
			return $etag;
		}

		return $this->objectLock->withNamedLock('etag:' . $file->getId(), function () use ($file, $tick, $logFailure): string {
			// Whoever held the lock before may have recorded it.
			$seen = $this->lookup($file->getId());
			$etag = $this->current($file, $seen);
			if ($etag !== null) {
				return $etag;
			}

			// A File is a metadata snapshot, while fopen() reads the current
			// path. Use fresh filecache metadata for the hash and verify it
			// afterwards, or v1 metadata could be recorded for v2 bytes.
			// The snapshot holds the file's storage and path too, and the
			// path fopen() opens must still be this file id: renamed away
			// before the snapshot, with another file in its place, it would
			// hash that one and record its MD5 for this id.
			$metadata = $this->fileMetadata($file->getId());
			if ($metadata === null || !$this->pathIsFile($file)) {
				throw $this->changedDuringHash();
			}
			$etag = $this->hashContent($file, $tick, $logFailure, $metadata['file_size']);
			if ($this->fileMetadata($file->getId()) !== $metadata) {
				throw $this->changedDuringHash();
			}
			$this->storeIfUnchanged($file, $etag, $seen, $metadata);

			// What the record says now: ours, or a write's that went in
			// between. It must also match fresh filecache metadata, never the
			// potentially stale File snapshot passed into this method.
			$after = $this->lookup($file->getId());
			$afterMetadata = $this->fileMetadata($file->getId());
			if ($after === null || $afterMetadata === null || !self::isCurrentMetadata($after, $afterMetadata)) {
				throw $this->changedDuringHash();
			}
			return $after['etag'];
		}, self::HASH_LOCK_STALE_SECONDS);
	}

	/**
	 * The recorded ETag, if it is still current.
	 *
	 * @param array{etag: string, file_size: int, file_mtime: int, nc_etag: ?string, guard: ?string}|null $stored
	 */
	private function current(File $file, ?array $stored): ?string {
		$metadata = $this->fileMetadata($file->getId());
		if ($stored === null || $metadata === null || !self::isCurrentMetadata($stored, $metadata)) {
			return null;
		}

		// Recorded before 1.7.3, without Nextcloud's etag: trust it this once,
		// as before, and add the etag -- only to that very record, never over
		// one a write put there since.
		if ($stored['nc_etag'] === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('s3api_etags')
				->set('nc_etag', $qb->createNamedParameter($metadata['nc_etag']))
				->where($qb->expr()->eq('file_id', $qb->createNamedParameter($file->getId(), IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->isNull('nc_etag'))
				->andWhere($qb->expr()->eq('etag', $qb->createNamedParameter($stored['etag'])))
				->andWhere($qb->expr()->eq('file_size', $qb->createNamedParameter($stored['file_size'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('file_mtime', $qb->createNamedParameter($stored['file_mtime'], IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}

		return $stored['etag'];
	}

	/**
	 * @param array{etag: string, file_size: int, file_mtime: int, nc_etag: ?string, guard: ?string} $stored
	 */
	private static function isCurrent(array $stored, File $file): bool {
		return self::isCurrentMetadata($stored, [
			'file_size' => (int)$file->getSize(),
			'file_mtime' => $file->getMTime(),
			'nc_etag' => $file->getEtag(),
		]);
	}

	/**
	 * @param array{etag: string, file_size: int, file_mtime: int, nc_etag: ?string, guard: ?string} $stored
	 * @param array{file_size: int, file_mtime: int, nc_etag: ?string} $metadata
	 */
	private static function isCurrentMetadata(array $stored, array $metadata): bool {
		return $stored['etag'] !== self::INVALIDATED_ETAG
			&& $stored['file_size'] === $metadata['file_size']
			&& $stored['file_mtime'] === $metadata['file_mtime']
			&& ($stored['nc_etag'] === null || $stored['nc_etag'] === $metadata['nc_etag']);
	}

	/**
	 * The record's generation, or null when there is no record: handed
	 * back to forgetIf() by a request that may have invalidated the record.
	 * A row from before 1.9.0 has none, and reads as the empty string.
	 */
	public function guard(int $fileId): ?string {
		$stored = $this->lookup($fileId);
		return $stored === null ? null : ($stored['guard'] ?? '');
	}

	/**
	 * Record an ETag a write knows for what it stored -- the content MD5 it
	 * checked, a completion's compound value. A write's record replaces
	 * whatever is there; only hashes taken by readers yield to it.
	 */
	public function set(File $file, string $etag): void {
		$this->store($file, $etag);
	}

	/**
	 * MD5 of the file's content, hex, without recording anything: for a
	 * write that checks what it stored before it records the ETag it
	 * means to give the object (a multipart one's is no MD5).
	 *
	 * @param \Closure(): void|null $tick as for get()
	 * @throws S3AuthException
	 */
	public function md5Of(File $file, ?\Closure $tick = null): string {
		return $this->hashContent($file, $tick);
	}

	/**
	 * Recorded ETags that are still current, for many files in one go.
	 *
	 * Unlike get() this never reads content: a file without a current record
	 * is simply missing from the result, and the caller decides whether it is
	 * worth hashing.
	 *
	 * @param File[] $files
	 * @return array<int, string> file id => ETag
	 */
	public function cachedMany(array $files): array {
		$byId = [];
		foreach ($files as $file) {
			$byId[$file->getId()] = $file;
		}

		$current = [];
		foreach (array_chunk(array_keys($byId), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('file_id', 'etag', 'file_size', 'file_mtime', 'nc_etag', 'guard')
				->from('s3api_etags')
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));

			$result = $qb->executeQuery();
			while (($row = $result->fetchAssociative()) !== false) {
				$file = $byId[(int)$row['file_id']] ?? null;
				if ($file !== null && self::isCurrent(self::fromRow($row), $file)) {
					$current[$file->getId()] = (string)$row['etag'];
				}
			}
			$result->closeCursor();
		}

		return $current;
	}

	public function forget(int $fileId): void {
		$this->forgetMany([$fileId]);
	}

	/**
	 * Persist an invalidation for a failed write.
	 *
	 * A reader may have replaced `$guard` with its own generation after the
	 * writer took the snapshot, so compare-and-delete is not enough: the
	 * reader's hash could then survive on bytes it never read. A tombstone
	 * gives late reader CAS operations and NULL-inserts something to lose
	 * against, and makes the next reader hash again.
	 *
	 * Plain-MD5 generations may be replaced even when their guard is newer:
	 * their value can be reconstructed by reading the file. A fresh compound
	 * generation is different -- its part-derived value cannot be rebuilt from
	 * the object -- so only the generation the failed writer actually saw may
	 * be invalidated. `$guard === null` means there was no row before the
	 * write, and therefore has no old compound generation to protect.
	 */
	public function forgetIf(int $fileId, ?string $guard): void {
		$newGuard = bin2hex(random_bytes(8));
		if ($this->invalidateRows($fileId, $guard, $newGuard) > 0) {
			return;
		}

		$insert = $this->db->getQueryBuilder();
		$insert->insert('s3api_etags')
			->values([
				'file_id' => $insert->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'etag' => $insert->createNamedParameter(self::INVALIDATED_ETAG),
				'file_size' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'file_mtime' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'nc_etag' => $insert->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
				'guard' => $insert->createNamedParameter($newGuard),
			]);
		try {
			$this->executeInvalidation($insert);
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
				&& $e->getReason() !== DbException::REASON_DEADLOCK) {
				throw $e;
			}

			// A reader can insert between the first update and this insert.
			// Retry the conditional update rather than leaving that plain hash
			// alive; a fresh compound row still wins and is left untouched.
			$this->invalidateRows($fileId, $guard, $newGuard);
		}
	}

	/**
	 * Replace plain records, and the one compound generation seen by the
	 * failed writer, with a tombstone. The guard is rotated on every call,
	 * including when the existing row is already a tombstone.
	 */
	private function invalidateRows(int $fileId, ?string $seenGuard, string $newGuard): int {
		$qb = $this->db->getQueryBuilder();
		$replaceable = $qb->expr()->notLike('etag', $qb->createNamedParameter('%-%'));
		if ($seenGuard !== null) {
			$sameGeneration = $seenGuard === ''
				? $qb->expr()->isNull('guard')
				: $qb->expr()->eq('guard', $qb->createNamedParameter($seenGuard));
			$replaceable = $qb->expr()->orX($replaceable, $sameGeneration);
		}

		$qb->update('s3api_etags')
			->set('etag', $qb->createNamedParameter(self::INVALIDATED_ETAG))
			->set('file_size', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('file_mtime', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('nc_etag', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('guard', $qb->createNamedParameter($newGuard))
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($replaceable);
		return $this->executeInvalidation($qb);
	}

	/**
	 * A transient database deadlock must not strand a valid old ETag on bytes
	 * that may already have changed. Retry briefly before the caller's
	 * best-effort fallback; constraint violations propagate immediately.
	 */
	private function executeInvalidation(IQueryBuilder $qb): int {
		for ($attempt = 0; ; $attempt++) {
			try {
				return $qb->executeStatement();
			} catch (DbException $e) {
				$retryable = $e->getReason() === DbException::REASON_DEADLOCK
					|| $e->getReason() === DbException::REASON_LOCK_WAIT_TIMEOUT;
				if (!$retryable || $attempt >= 2) {
					throw $e;
				}
				usleep(10_000 * (1 << $attempt));
			}
		}
	}

	/**
	 * @param int[] $fileIds
	 */
	public function forgetMany(array $fileIds): void {
		foreach (array_chunk(array_values(array_unique($fileIds)), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('s3api_etags')
				->where($qb->expr()->in('file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * MD5 of every byte of the file.
	 *
	 * A file that cannot be opened, or ends before its size, fails: up to
	 * 1.8 the first got Nextcloud's etag recorded as its content ETag, the
	 * second the MD5 of what was read -- both then served as the object's
	 * ETag for good, and compared against by If-Match and by the integrity
	 * checks after a write.
	 *
	 * @param \Closure(): void|null $tick
	 * @throws S3AuthException
	 */
	private function hashContent(File $file, ?\Closure $tick = null, bool $logFailure = true, ?int $expectedSize = null): string {
		$size = $expectedSize ?? $file->getSize();
		$handle = $file->fopen('rb');
		if ($handle === false) {
			if ($logFailure) {
				$this->logger->warning('S3: a file could not be opened to compute its ETag', [
					'app' => 's3_api',
					'path' => $file->getPath(),
				]);
			}
			throw new S3AuthException('InternalError', 'The object could not be read', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		if ($tick !== null) {
			TickFilter::append($handle, $tick);
		}

		try {
			$ctx = hash_init('md5');
			$read = hash_update_stream($ctx, $handle);
			$digest = hash_final($ctx);
		} finally {
			fclose($handle);
		}

		if ($read !== (int)$size) {
			// Most likely changed outside Nextcloud: the file cache has
			// another size than the disk. Every request for it fails the
			// same way until the cache is right again.
			if ($logFailure) {
				$this->logger->warning('S3: a file could not be read to the size Nextcloud has for it; if it was changed outside Nextcloud, run occ files:scan on it', [
					'app' => 's3_api',
					'path' => $file->getPath(),
					'size' => $size,
					'read' => $read,
				]);
			}
			throw new S3AuthException('InternalError', 'The object could not be read completely, please retry', Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return $digest;
	}

	/**
	 * @return array{etag: string, file_size: int, file_mtime: int, nc_etag: ?string, guard: ?string}|null
	 */
	private function lookup(int $fileId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('etag', 'file_size', 'file_mtime', 'nc_etag', 'guard')
			->from('s3api_etags')
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();

		return $row === false ? null : self::fromRow($row);
	}

	/**
	 * @return array{etag: string, file_size: int, file_mtime: int, nc_etag: ?string, guard: ?string}
	 */
	private static function fromRow(array $row): array {
		return [
			'etag' => (string)$row['etag'],
			'file_size' => (int)$row['file_size'],
			'file_mtime' => (int)$row['file_mtime'],
			'nc_etag' => $row['nc_etag'] === null ? null : (string)$row['nc_etag'],
			'guard' => $row['guard'] === null ? null : (string)$row['guard'],
		];
	}

	/**
	 * Record a reader's hash, unless the record changed since `$seen` was
	 * read (before hashing): then a write recorded its own meanwhile, and
	 * ours may be of the bytes before it. Nothing is recorded then; get()
	 * looks at the record and decides.
	 *
	 * Matched on the record's generation, not on what it holds: two writes
	 * within one second can leave an etag, size, mtime and Nextcloud etag
	 * that look exactly like the ones read before.
	 *
	 * @param array{etag: string, file_size: int, file_mtime: int, nc_etag: ?string, guard: ?string}|null $seen
	 * @param array{file_size: int, file_mtime: int, nc_etag: ?string} $metadata
	 */
	private function storeIfUnchanged(File $file, string $etag, ?array $seen, array $metadata): void {
		$fileId = $file->getId();
		$guard = bin2hex(random_bytes(8));

		if ($seen === null) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert('s3api_etags')
				->values([
					'file_id' => $insert->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
					'etag' => $insert->createNamedParameter($etag),
					'file_size' => $insert->createNamedParameter($metadata['file_size'], IQueryBuilder::PARAM_INT),
					'file_mtime' => $insert->createNamedParameter($metadata['file_mtime'], IQueryBuilder::PARAM_INT),
					'nc_etag' => $insert->createNamedParameter($metadata['nc_etag']),
					'guard' => $insert->createNamedParameter($guard),
				]);
			try {
				$insert->executeStatement();
			} catch (DbException $e) {
				// A write recorded first: its record stands.
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
					&& $e->getReason() !== DbException::REASON_DEADLOCK) {
					throw $e;
				}
			}
			return;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->update('s3api_etags')
			->set('etag', $qb->createNamedParameter($etag))
			->set('file_size', $qb->createNamedParameter($metadata['file_size'], IQueryBuilder::PARAM_INT))
			->set('file_mtime', $qb->createNamedParameter($metadata['file_mtime'], IQueryBuilder::PARAM_INT))
			->set('nc_etag', $qb->createNamedParameter($metadata['nc_etag']))
			->set('guard', $qb->createNamedParameter($guard))
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->andWhere($seen['guard'] === null
				? $qb->expr()->isNull('guard')
				: $qb->expr()->eq('guard', $qb->createNamedParameter($seen['guard'])));
		// No match: the record changed since, see above.
		$qb->executeStatement();
	}

	/**
	 * Whether the path the node opens is still the node's file id.
	 *
	 * Asked through the node's own storage cache rather than compared to the
	 * file cache row: on a share the node's internal path is relative to the
	 * share root, the row's to the source storage; the cache maps one onto
	 * the other.
	 */
	private function pathIsFile(File $file): bool {
		try {
			return $file->getStorage()->getCache()->getId($file->getInternalPath()) === $file->getId();
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Current filecache metadata, not the possibly stale File node's snapshot.
	 * Storage and path are only compared, between the snapshots in get().
	 *
	 * @return array{file_size: int, file_mtime: int, nc_etag: ?string, storage: int, path: string}|null
	 */
	private function fileMetadata(int $fileId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('size', 'mtime', 'etag', 'storage', 'path')
			->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		if ($row === false) {
			return null;
		}
		return [
			'file_size' => (int)$row['size'],
			'file_mtime' => (int)$row['mtime'],
			'nc_etag' => $row['etag'] === null ? null : (string)$row['etag'],
			'storage' => (int)$row['storage'],
			'path' => (string)$row['path'],
		];
	}

	private function changedDuringHash(): S3AuthException {
		return new S3AuthException(
			'SlowDown',
			'The object was written while its ETag was computed, please retry',
			Http::STATUS_SERVICE_UNAVAILABLE,
		);
	}

	private function store(File $file, string $etag): void {
		$fileId = $file->getId();
		$size = $file->getSize();
		$mtime = $file->getMTime();
		$ncEtag = $file->getEtag();
		// A new generation, also when nothing else changes: a reader that
		// hashed before this must not record over it.
		$guard = bin2hex(random_bytes(8));

		$qb = $this->db->getQueryBuilder();
		$qb->update('s3api_etags')
			->set('etag', $qb->createNamedParameter($etag))
			->set('file_size', $qb->createNamedParameter($size, IQueryBuilder::PARAM_INT))
			->set('file_mtime', $qb->createNamedParameter($mtime, IQueryBuilder::PARAM_INT))
			->set('nc_etag', $qb->createNamedParameter($ncEtag))
			->set('guard', $qb->createNamedParameter($guard))
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));

		if ($qb->executeStatement() > 0) {
			return;
		}

		$insert = $this->db->getQueryBuilder();
		$insert->insert('s3api_etags')
			->values([
				'file_id' => $insert->createNamedParameter($fileId, IQueryBuilder::PARAM_INT),
				'etag' => $insert->createNamedParameter($etag),
				'file_size' => $insert->createNamedParameter($size, IQueryBuilder::PARAM_INT),
				'file_mtime' => $insert->createNamedParameter($mtime, IQueryBuilder::PARAM_INT),
				'nc_etag' => $insert->createNamedParameter($ncEtag),
				'guard' => $insert->createNamedParameter($guard),
			]);

		try {
			$insert->executeStatement();
		} catch (DbException $e) {
			// Another request inserted the same row first; its value is as good
			// as ours only if it wrote the same content, so overwrite it. On
			// MariaDB that race can also end as a deadlock, which rolled the
			// insert back just the same.
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
				&& $e->getReason() !== DbException::REASON_DEADLOCK) {
				throw $e;
			}

			$retry = $this->db->getQueryBuilder();
			$retry->update('s3api_etags')
				->set('etag', $retry->createNamedParameter($etag))
				->set('file_size', $retry->createNamedParameter($size, IQueryBuilder::PARAM_INT))
				->set('file_mtime', $retry->createNamedParameter($mtime, IQueryBuilder::PARAM_INT))
				->set('nc_etag', $retry->createNamedParameter($ncEtag))
				->set('guard', $retry->createNamedParameter($guard))
				->where($retry->expr()->eq('file_id', $retry->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
			$retry->executeStatement();
		}
	}
}
