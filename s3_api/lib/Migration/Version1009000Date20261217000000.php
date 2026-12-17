<?php

declare(strict_types=1);

namespace OCA\S3Api\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * A generation per ETag record, new on every change of the row.
 *
 * A reader that hashed a file's content records the result only over the
 * record it read before hashing. Comparing what the record holds is not
 * enough: two writes within one second can leave an ETag, size, mtime and
 * Nextcloud etag that look exactly like the ones read before, and the
 * reader's hash of the version in between would then replace the current
 * one for good.
 *
 * Rows written before this have a NULL guard. Readers match that legacy
 * generation explicitly until the row is replaced; new rows rotate the guard
 * on every write.
 */
class Version1009000Date20261217000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$table = $schema->getTable('s3api_etags');
		if ($table->hasColumn('guard')) {
			return null;
		}

		$table->addColumn('guard', Types::STRING, [
			'notnull' => false,
			'length' => 32,
		]);

		return $schema;
	}
}
