<?php

declare(strict_types=1);

namespace OCA\S3Api\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;

/**
 * An XML response for work that can outlast a proxy's read timeout, as S3
 * does it for CompleteMultipartUpload: once the work has run for a while, a
 * `200 OK` and the XML declaration go out, then a space every few seconds,
 * so every hop in between sees traffic. The result follows at the end --
 * `<CompleteMultipartUploadResult>`, or an `<Error>` that the SDKs look for
 * in a 200 of exactly this call.
 *
 * Work that ends before the first heartbeat is answered as usual, a failure
 * with its own status: nothing has been sent at that point, headers included.
 *
 * The work runs in callback(), after the framework has handed over the
 * output: an ordinary Response is rendered in one piece, long after any
 * proxy has given up.
 */
class S3HeartbeatResponse extends Response implements ICallbackResponse {

	private const DECLARATION = '<?xml version="1.0" encoding="UTF-8"?>';

	private bool $started = false;

	private float $last = 0.0;

	/**
	 * @param \Closure(\Closure(): void): string $work does the work and
	 *        returns the XML to answer with; calls the closure it is given
	 *        often, which sends a heartbeat when one is due
	 * @param \Closure(\Throwable): Response $onError the error response for
	 *        whatever `$work` throws
	 * @param int $interval seconds between heartbeats, the first one
	 *        included. 0 sends one at every chance -- a flush per 8 KiB
	 *        read --, which is for tests only
	 */
	public function __construct(
		private \Closure $work,
		private \Closure $onError,
		private int $interval,
	) {
		parent::__construct();
		$this->setStatus(Http::STATUS_OK);
		$this->addHeader('Content-Type', 'application/xml');
		// nginx buffers responses from PHP (fastcgi_buffering, proxy_buffering)
		// and would hold the heartbeats back; this switches that off for this
		// response. Other proxies need to be told by their admin.
		$this->addHeader('X-Accel-Buffering', 'no');
	}

	public function callback(IOutput $output): void {
		// The work has to finish once it has begun, whether or not anyone
		// is still listening: a client gone mid-way would otherwise end the
		// process at the next heartbeat, half through storing the object.
		ignore_user_abort(true);
		// Nor may PHP's time limit end it: Nextcloud sets one at startup,
		// and running into it after the 200 has gone out leaves a body cut
		// short, the client none the wiser. php-fpm's
		// request_terminate_timeout is beyond reach from here.
		@set_time_limit(0);
		// PHP's own compression is an output buffer that cannot be removed
		// while it is on, and holds the heartbeats back.
		@ini_set('zlib.output_compression', '0');
		// Anything buffered would keep the heartbeats from going out. What
		// is in there is stray output -- a notice, a BOM in config.php --
		// and is dropped: sent, it would go out ahead of the XML
		// declaration, and take the headers with it before a late status
		// could be set.
		while (ob_get_level() > 0 && @ob_end_clean()) {
		}
		// mod_deflate holds small writes back to compress them.
		if (function_exists('apache_setenv')) {
			@apache_setenv('no-gzip', '1');
		}

		$this->last = microtime(true);
		try {
			$xml = ($this->work)($this->tick(...));
			$status = Http::STATUS_OK;
		} catch (\Throwable $e) {
			$error = ($this->onError)($e);
			$xml = $error->render();
			$status = $error->getStatus();
		}

		if (!$this->started) {
			// The framework has sent its status line as a header of its own
			// already, which http_response_code() cannot override; another
			// one replaces it.
			if ($status !== Http::STATUS_OK) {
				$output->setHeader(($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' ' . $status . ' ' . self::reason($status));
			}
			$output->setHeader('Content-Length: ' . strlen($xml));
			echo $xml;
		} elseif (str_starts_with($xml, self::DECLARATION)) {
			echo substr($xml, strlen(self::DECLARATION));
		} else {
			echo $xml;
		}
		flush();
	}

	/**
	 * Reason phrase for the statuses an S3 error can have.
	 */
	private static function reason(int $status): string {
		return match ($status) {
			400 => 'Bad Request',
			403 => 'Forbidden',
			404 => 'Not Found',
			405 => 'Method Not Allowed',
			409 => 'Conflict',
			412 => 'Precondition Failed',
			500 => 'Internal Server Error',
			501 => 'Not Implemented',
			503 => 'Service Unavailable',
			default => 'Error',
		};
	}

	/**
	 * Send a heartbeat if the last output is `$interval` seconds old. The
	 * first one commits the response to 200 and opens the document; no
	 * whitespace may precede the declaration, any may follow it.
	 */
	private function tick(): void {
		$now = microtime(true);
		if ($now - $this->last < $this->interval) {
			return;
		}
		if (!$this->started) {
			$this->started = true;
			echo self::DECLARATION . "\n";
		}
		echo ' ';
		flush();
		$this->last = $now;
	}
}
