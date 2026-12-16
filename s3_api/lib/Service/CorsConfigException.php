<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

/**
 * A CORS configuration that is not acceptable, with the S3 error code it is
 * answered with: MalformedXML for a structure that is wrong, InvalidRequest
 * for a value that is. The settings API answers 400 with the message.
 */
class CorsConfigException extends \InvalidArgumentException {

	public function __construct(
		private string $s3Code,
		string $message,
	) {
		parent::__construct($message);
	}

	public function getS3Code(): string {
		return $this->s3Code;
	}
}
