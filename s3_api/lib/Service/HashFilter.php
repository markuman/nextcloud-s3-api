<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

/**
 * A read filter that feeds every byte passing through into an MD5 and
 * counts them.
 *
 * For copies: what is checked against the stored target are the bytes
 * that were actually read from the source -- their number and their
 * hash --, not what the source's metadata said before it was read: the
 * source can change in between, and a multipart source's ETag is no MD5
 * at all.
 */
class HashFilter extends \php_user_filter {

	private const NAME = 's3api.hash';

	/**
	 * @param resource $stream
	 * @return ReadDigest filled in as the stream is read
	 */
	public static function append($stream): ReadDigest {
		if (!in_array(self::NAME, stream_get_filters(), true)) {
			stream_filter_register(self::NAME, self::class);
		}
		$digest = new ReadDigest();
		if (stream_filter_append($stream, self::NAME, STREAM_FILTER_READ, $digest) === false) {
			throw new \RuntimeException('Could not attach the hash filter');
		}
		return $digest;
	}

	/**
	 * @param resource $in
	 * @param resource $out
	 * @param int $consumed
	 */
	public function filter($in, $out, &$consumed, bool $closing): int {
		/** @var ReadDigest $digest */
		$digest = $this->params;
		while ($bucket = stream_bucket_make_writeable($in)) {
			$digest->update($bucket->data);
			$consumed += (int)$bucket->datalen;
			stream_bucket_append($out, $bucket);
		}
		return PSFS_PASS_ON;
	}
}
