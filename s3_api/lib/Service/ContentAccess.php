<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;

/** Nextcloud's view-only share rule, shared by object reads and listings. */
class ContentAccess {

	public static function canDownload(Node $node): bool {
		try {
			$storage = $node->getStorage();
			if (!$storage->instanceOfStorage(ISharedStorage::class)) {
				return true;
			}
			/** @var ISharedStorage $storage */
			$share = $storage->getShare();
			// canDownload() came with 33.0.1. Before, use its ingredients.
			// @phpstan-ignore function.alreadyNarrowedType (older 33.0.x)
			if (method_exists($share, 'canDownload')) {
				return $share->canDownload();
			}
			if (($share->getPermissions() & \OCP\Constants::PERMISSION_READ) === 0) {
				return false;
			}
			$attributes = $share->getAttributes();
			return $attributes === null || $attributes->getAttribute('permissions', 'download') !== false;
		} catch (NotFoundException) {
			return false;
		}
	}
}
