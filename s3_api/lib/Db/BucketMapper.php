<?php

declare(strict_types=1);

namespace OCA\S3Api\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Bucket>
 */
class BucketMapper extends QBMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 's3api_buckets', Bucket::class);
	}

	/**
	 * @return Bucket[]
	 */
	public function findByUserId(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntities($qb);
	}

	/**
	 * Buckets not yet bound to a folder id: from before 1.6.2.
	 *
	 * @return Bucket[]
	 */
	public function findUnbound(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->isNull('folder_id'));
		return $this->findEntities($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByUserAndName(string $userId, string $bucketName): Bucket {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('bucket_name', $qb->createNamedParameter($bucketName)));
		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByIdAndUser(int $id, string $userId): Bucket {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntity($qb);
	}

	/**
	 * Replace a bucket's CORS rules, but only while its owner has CORS
	 * switched on -- checked in the same statement, so a key cannot write
	 * after the owner switched off, and the switch itself is never touched.
	 *
	 * @return bool false when CORS is off (or the bucket is gone)
	 */
	public function updateCorsRulesIfEnabled(int $id, ?string $rules): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('cors_rules', $qb->createNamedParameter($rules, $rules === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('cors_enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
		if ($qb->executeStatement() > 0) {
			return true;
		}

		// MySQL and MariaDB count changed rows, not matched ones, unless
		// the connection asks for FOUND_ROWS. Nextcloud does by default,
		// but `dbdriveroptions` in config.php replaces its options. Then
		// writing the rules that are already there counts 0: still a
		// success, as long as CORS is on.
		$qb = $this->db->getQueryBuilder();
		$qb->select('cors_rules')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('cors_enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();

		return $row !== false && $row['cors_rules'] === $rules;
	}

	/**
	 * Every user's buckets by this name that have CORS switched on, oldest
	 * first. Bucket names are unique per user only; see the preflight in
	 * S3Controller for why all of them are asked.
	 *
	 * @return Bucket[]
	 */
	public function findCorsEnabledByName(string $bucketName): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('bucket_name', $qb->createNamedParameter($bucketName)))
			->andWhere($qb->expr()->eq('cors_enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
