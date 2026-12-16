<?php

declare(strict_types=1);

namespace OCA\S3Api\Db;

use OCA\S3Api\Service\CorsService;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getFolderPath()
 * @method void setFolderPath(string $folderPath)
 * @method int|null getFolderId()
 * @method void setFolderId(?int $folderId)
 * @method string getBucketName()
 * @method void setBucketName(string $bucketName)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method bool|null getCorsEnabled()
 * @method void setCorsEnabled(bool $corsEnabled)
 * @method string|null getCorsRules()
 * @method void setCorsRules(?string $corsRules)
 */
class Bucket extends Entity {
	protected $userId = '';
	/** Where the folder was last seen, relative to the user's home. For display. */
	protected $folderPath = '';
	/**
	 * The folder's file id: what the bucket actually is. A path names
	 * whatever sits there at the moment, which after a rename can be another
	 * folder altogether, a share from someone else included. Null only for a
	 * bucket from before 1.6.2 whose folder could not be found while
	 * migrating.
	 */
	protected $folderId = null;
	protected $bucketName = '';
	protected $createdAt = null;
	/** The owner's master switch for CORS; null (from before 1.9.0) is off. */
	protected $corsEnabled = null;
	/** CORS rules as JSON, normalised by CorsService; null for none. */
	protected $corsRules = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('userId', 'string');
		$this->addType('folderPath', 'string');
		$this->addType('folderId', 'integer');
		$this->addType('bucketName', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('corsEnabled', 'boolean');
		$this->addType('corsRules', 'string');
	}

	public function isCorsEnabled(): bool {
		return $this->corsEnabled === true;
	}

	/**
	 * The stored CORS rules, null when there are none.
	 *
	 * @return list<array<string, mixed>>|null
	 */
	public function getCorsRuleList(): ?array {
		if ($this->corsRules === null || $this->corsRules === '') {
			return null;
		}
		$rules = json_decode($this->corsRules, true);
		return is_array($rules) ? array_values($rules) : null;
	}

	public function jsonSerialize(): array {
		$rules = $this->getCorsRuleList();
		return [
			'id' => $this->id,
			'userId' => $this->userId,
			'folderPath' => $this->folderPath,
			'bucketName' => $this->bucketName,
			'createdAt' => $this->createdAt?->format('c'),
			'cors' => [
				'enabled' => $this->isCorsEnabled(),
				'rules' => $rules,
				// The origin list when the rules are the one the settings page
				// writes, null when a key set something it cannot show.
				'origins' => CorsService::simpleOrigins($rules),
			],
		];
	}
}
