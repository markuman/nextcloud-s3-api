<?php

declare(strict_types=1);

namespace OCA\S3Api\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;

/**
 * Streams an object's bytes, optionally a byte range, without loading it into
 * memory.
 *
 * Implemented as an ICallbackResponse for two reasons:
 *
 * 1. The app framework replaces `Content-Length` with `strlen($output)` for
 *    ordinary responses. A HEAD reply carries no body, so the header would be
 *    forced to 0 and clients would believe every object is empty. Callback
 *    responses are exempt from that rewrite.
 * 2. Reading a multi-gigabyte object into a string to hand it to the framework
 *    is not viable; here the bytes are copied straight to the output stream.
 */
class S3ObjectResponse extends Response implements ICallbackResponse {

	private const CHUNK = 1024 * 1024;

	/** The Content-Length announced; never more is sent. */
	private int|float $length;

	/** For the log, taken while the file is known to exist. */
	private string $path;

	/**
	 * @param File $file the object to serve
	 * @param resource|null $handle the file, opened for reading by the
	 *        caller; null for HEAD. Opened up front, not in callback(): by
	 *        then the headers are out, and a file another request holds
	 *        locked -- a PUT to the same key -- would fail with the status
	 *        and the object's Content-Length and ETag already sent, and
	 *        Nextcloud's HTML error page as the body.
	 * @param bool $includeBody false for HEAD, where only headers are sent
	 * @param int|null $rangeStart first byte to send, or null for the whole object
	 * @param int|null $rangeEnd last byte to send (inclusive)
	 */
	public function __construct(
		private File $file,
		private $handle,
		string $etag,
		private bool $includeBody = true,
		private ?int $rangeStart = null,
		private ?int $rangeEnd = null,
	) {
		parent::__construct();

		$this->path = $file->getPath();
		$size = $file->getSize();
		$isRange = $rangeStart !== null && $rangeEnd !== null;

		$this->setStatus($isRange ? Http::STATUS_PARTIAL_CONTENT : Http::STATUS_OK);

		$length = $isRange ? ($rangeEnd - $rangeStart + 1) : $size;
		$this->length = $length;

		$mimeType = $file->getMimeType();
		$this->addHeader('Content-Type', $mimeType);
		$this->addHeader('X-Content-Type-Options', 'nosniff');
		if (self::isActiveContent($mimeType)) {
			// A presigned URL opens in a browser, on the Nextcloud origin. The
			// CSP keeps scripts from running, but an HTML or SVG object could
			// still render a convincing login form there. As a download it
			// cannot; S3 clients ignore the header.
			$this->addHeader('Content-Disposition', 'attachment');
		}
		$this->addHeader('Content-Length', (string)$length);
		$this->addHeader('ETag', '"' . $etag . '"');
		$this->addHeader('Last-Modified', gmdate('D, d M Y H:i:s \G\M\T', $file->getMTime()));
		$this->addHeader('Accept-Ranges', 'bytes');

		if ($isRange) {
			$this->addHeader('Content-Range', 'bytes ' . $rangeStart . '-' . $rangeEnd . '/' . $size);
		}
	}

	/**
	 * Whether a browser would render the type as a document of its own, with
	 * markup, forms or script, rather than display it passively.
	 *
	 * Every `+xml` type counts: a browser renders RSS, GPX, KML and the like
	 * as an XML document, and one whose root is in the XHTML namespace is a
	 * page with working forms.
	 */
	private static function isActiveContent(string $mimeType): bool {
		$type = strtolower(trim(explode(';', $mimeType)[0]));

		return str_ends_with($type, '+xml') || in_array($type, [
			'text/html',
			'text/xml',
			'application/xml',
			'text/javascript',
			'application/javascript',
			'application/x-javascript',
		], true);
	}

	public function callback(IOutput $output): void {
		$handle = $this->handle;
		if (!is_resource($handle)) {
			return;
		}
		if (!$this->includeBody) {
			fclose($handle);
			return;
		}

		try {
			$sent = $this->copy($handle, $this->rangeStart ?? 0, $this->length);
		} finally {
			fclose($handle);
		}

		// Content-Length has gone out and cannot be taken back. Bytes past
		// it, from a file that grew meanwhile -- it is not locked while it
		// is read --, used to go out too and were read as the start of the
		// next response on the connection; they are not sent any more.
		// Fewer -- the file shrank, a read or the skip to the range failed
		// -- the client sees as a body cut short. Logged, since nothing
		// else tells.
		if ($sent < $this->length) {
			\OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning('S3 object response ended short of its Content-Length', [
				'app' => 's3_api',
				'path' => $this->path,
				'announced' => $this->length,
				'sent' => $sent,
			]);
		}
	}

	/**
	 * Emit `$length` bytes from `$start` on, or fewer if the file ends first.
	 *
	 * @param resource $handle
	 * @return int bytes sent
	 */
	private function copy($handle, int $start, int|float $length): int {
		if ($start > 0 && fseek($handle, $start) !== 0) {
			// Seeking failed (some storages only stream): skip forward.
			$skipped = 0;
			while ($skipped < $start) {
				$buf = fread($handle, (int)min(self::CHUNK, $start - $skipped));
				if ($buf === false || $buf === '') {
					return 0;
				}
				$skipped += strlen($buf);
			}
		}

		$sent = 0;
		while ($sent < $length) {
			$buf = fread($handle, (int)min(self::CHUNK, $length - $sent));
			if ($buf === false || $buf === '') {
				break;
			}
			echo $buf;
			flush();
			$sent += strlen($buf);
		}
		return $sent;
	}
}
