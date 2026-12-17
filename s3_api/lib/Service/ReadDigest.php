<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

/**
 * MD5 and length of the bytes read through a HashFilter.
 */
class ReadDigest {

	private \HashContext $ctx;
	private int $bytes = 0;
	private ?string $md5 = null;

	public function __construct() {
		$this->ctx = hash_init('md5');
	}

	public function update(string $data): void {
		hash_update($this->ctx, $data);
		$this->bytes += strlen($data);
	}

	public function bytes(): int {
		return $this->bytes;
	}

	/** Hex; ends the hash, so read it once the stream is done. */
	public function md5(): string {
		return $this->md5 ??= hash_final($this->ctx);
	}
}
