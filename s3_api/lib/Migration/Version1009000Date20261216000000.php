<?php

declare(strict_types=1);

namespace OCA\S3Api\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Per-bucket CORS: the switch the owner flips in the settings, and the rules
 * (JSON, see CorsService) a key may set within it.
 *
 * The boolean is nullable as Nextcloud requires (Oracle); null reads as off.
 * The rules stay below 64 KiB (CorsService::MAX_STORED_BYTES), so TEXT
 * holds them on MySQL too.
 */
class Version1009000Date20261216000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('s3api_buckets');
		$changed = false;

		if (!$table->hasColumn('cors_enabled')) {
			$table->addColumn('cors_enabled', Types::BOOLEAN, [
				'notnull' => false,
				'default' => false,
			]);
			$changed = true;
		}

		if (!$table->hasColumn('cors_rules')) {
			$table->addColumn('cors_rules', Types::TEXT, [
				'notnull' => false,
			]);
			$changed = true;
		}

		// The preflight looks buckets up by name alone, unauthenticated; the
		// unique index starts with user_id and does not help there.
		if (!$table->hasIndex('s3api_bkt_name')) {
			$table->addIndex(['bucket_name'], 's3api_bkt_name');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
