<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

/**
 * A read filter that passes bytes through unchanged and calls a closure on
 * every read.
 *
 * Nextcloud stores a stream in one call (`putContent()`, `newFile()`), and
 * for a large object that call is most of the time CompleteMultipartUpload
 * takes. With this on the stream it hands over, the response's heartbeat
 * keeps going while the storage reads from it.
 */
class TickFilter extends \php_user_filter {

	private const NAME = 's3api.tick';

	/**
	 * @param resource $stream
	 * @param \Closure(): void $tick
	 */
	public static function append($stream, \Closure $tick): void {
		if (!in_array(self::NAME, stream_get_filters(), true)) {
			stream_filter_register(self::NAME, self::class);
		}
		if (stream_filter_append($stream, self::NAME, STREAM_FILTER_READ, $tick) === false) {
			throw new \RuntimeException('Could not attach the heartbeat filter');
		}
	}

	public function filter($in, $out, &$consumed, bool $closing): int {
		while ($bucket = stream_bucket_make_writeable($in)) {
			$consumed += (int)$bucket->datalen;
			stream_bucket_append($out, $bucket);
		}
		($this->params)();
		return PSFS_PASS_ON;
	}
}
