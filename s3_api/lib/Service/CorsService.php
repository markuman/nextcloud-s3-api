<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

/**
 * Bucket CORS as S3 has it: parsing and checking a configuration, matching
 * a request against it, and the headers that go out when a rule matches.
 *
 * No state and no dependencies, so the entity and both controllers can use
 * it alike (and it is easy to reason about): static, like KeyRules.
 *
 * A rule, as stored (JSON) and as handed around:
 *
 *     ['id' => '…' (only when set), 'allowedOrigins' => [...],
 *      'allowedMethods' => [...], 'allowedHeaders' => [...],
 *      'exposeHeaders' => [...], 'maxAgeSeconds' => int|null]
 *
 * Nothing here grants access: every request past the preflight still has to
 * carry a valid signature. CORS only decides which origins may read the
 * answers. `Access-Control-Allow-Credentials` is never sent -- there are no
 * cookies to protect, SigV4 travels in a header.
 */
final class CorsService {

	/** S3's limits. */
	public const MAX_RULES = 100;
	public const MAX_CONFIG_BYTES = 64 * 1024;
	/**
	 * The rules as stored: below what a TEXT column holds on MySQL
	 * (65535 bytes).
	 */
	public const MAX_STORED_BYTES = 60 * 1024;
	private const MAX_ID_LENGTH = 255;
	private const MAX_AGE_LIMIT = 2147483647;

	public const METHODS = ['GET', 'PUT', 'POST', 'DELETE', 'HEAD'];

	/** What the settings page exposes: what an S3 client in a browser reads. */
	public const DEFAULT_EXPOSE_HEADERS = ['ETag', 'x-amz-request-id', 'x-amz-version-id', 'Content-Length', 'Content-Range', 'Last-Modified'];
	public const DEFAULT_MAX_AGE = 3600;

	public const VARY_PREFLIGHT = 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers';
	public const VARY_ACTUAL = 'Origin';

	/** An HTTP header name (RFC 9110 token); `*` is a token character. */
	private const TOKEN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

	/**
	 * `scheme://host[:port]`, nothing after it; `*` may stand in the host.
	 * Printable ASCII only: browsers send an IDN host as punycode
	 * (`xn--mnchen-3ya.de`), so `münchen.de` would never match.
	 */
	private const ORIGIN = '/^[A-Za-z][A-Za-z0-9+.-]*:\/\/[!-~]+$/';
	private const ORIGIN_FORBIDDEN = '/[\/?#@\\\\]/';

	/**
	 * Rules from a `CORSConfiguration` document (PutBucketCors).
	 *
	 * @return list<array<string, mixed>>
	 * @throws CorsConfigException
	 */
	public static function parseXml(\SimpleXMLElement $doc): array {
		if ($doc->getName() !== 'CORSConfiguration') {
			throw new CorsConfigException('MalformedXML', 'The XML you provided was not well-formed or did not validate against our published schema');
		}

		foreach ($doc->children() as $child) {
			if ($child->getName() !== 'CORSRule') {
				throw new CorsConfigException('MalformedXML', 'Unknown element ' . $child->getName() . ' in CORSConfiguration');
			}
		}

		$known = ['ID', 'AllowedOrigin', 'AllowedMethod', 'AllowedHeader', 'ExposeHeader', 'MaxAgeSeconds'];
		$rules = [];
		foreach ($doc->CORSRule as $rule) {
			foreach ($rule->children() as $child) {
				if (!in_array($child->getName(), $known, true)) {
					throw new CorsConfigException('MalformedXML', 'Unknown element ' . $child->getName() . ' in CORSRule');
				}
			}
			if (count($rule->ID) > 1 || count($rule->MaxAgeSeconds) > 1) {
				throw new CorsConfigException('MalformedXML', 'ID and MaxAgeSeconds may appear once per CORSRule');
			}
			if (count($rules) >= self::MAX_RULES) {
				throw new CorsConfigException('MalformedXML', 'A CORS configuration may contain at most ' . self::MAX_RULES . ' rules');
			}
			$raw = [
				'allowedOrigins' => self::texts($rule->AllowedOrigin),
				'allowedMethods' => self::texts($rule->AllowedMethod),
				'allowedHeaders' => self::texts($rule->AllowedHeader),
				'exposeHeaders' => self::texts($rule->ExposeHeader),
			];
			if (isset($rule->ID)) {
				$raw['id'] = trim((string)$rule->ID);
			}
			if (isset($rule->MaxAgeSeconds)) {
				$maxAge = trim((string)$rule->MaxAgeSeconds);
				if (!ctype_digit($maxAge) || strlen($maxAge) > 10 || (int)$maxAge > self::MAX_AGE_LIMIT) {
					throw new CorsConfigException('MalformedXML', 'MaxAgeSeconds must be a non-negative integer');
				}
				$raw['maxAgeSeconds'] = (int)$maxAge;
			}
			$rules[] = $raw;
		}

		return self::normalizeRules($rules);
	}

	/**
	 * Check and normalise a list of rules, from XML or from the settings API
	 * (JSON, so anything can be in there).
	 *
	 * @param mixed $rules
	 * @return list<array<string, mixed>>
	 * @throws CorsConfigException
	 */
	public static function normalizeRules(mixed $rules): array {
		if (!is_array($rules) || !array_is_list($rules)) {
			throw new CorsConfigException('MalformedXML', 'The CORS rules must be a list');
		}
		if ($rules === []) {
			throw new CorsConfigException('MalformedXML', 'A CORS configuration needs at least one rule');
		}
		if (count($rules) > self::MAX_RULES) {
			throw new CorsConfigException('MalformedXML', 'A CORS configuration may contain at most ' . self::MAX_RULES . ' rules');
		}

		$normalized = array_map(self::normalizeRule(...), $rules);

		if (strlen(self::encode($normalized)) > self::MAX_STORED_BYTES) {
			throw new CorsConfigException('InvalidRequest', 'The CORS configuration is too large');
		}

		return $normalized;
	}

	/**
	 * The rules as they are stored.
	 *
	 * @param list<array<string, mixed>> $rules
	 */
	public static function encode(array $rules): string {
		// Non-ASCII stays escaped: plain ASCII fits any column charset,
		// MySQL's utf8mb3 included, and strlen() is the stored size.
		return json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}

	/**
	 * @param mixed $rule
	 * @return array<string, mixed>
	 * @throws CorsConfigException
	 */
	private static function normalizeRule(mixed $rule): array {
		if (!is_array($rule)) {
			throw new CorsConfigException('MalformedXML', 'A CORS rule must be an object');
		}

		$origins = self::stringList($rule['allowedOrigins'] ?? [], 'AllowedOrigin');
		$methods = self::stringList($rule['allowedMethods'] ?? [], 'AllowedMethod');
		$headers = self::stringList($rule['allowedHeaders'] ?? [], 'AllowedHeader');
		$expose = self::stringList($rule['exposeHeaders'] ?? [], 'ExposeHeader');

		if ($origins === [] || $methods === []) {
			throw new CorsConfigException('MalformedXML', 'Each CORS rule needs at least one AllowedOrigin and one AllowedMethod');
		}

		foreach ($origins as $origin) {
			self::assertOrigin($origin);
		}
		foreach ($methods as $method) {
			if (!in_array($method, self::METHODS, true)) {
				throw new CorsConfigException('InvalidRequest', 'Found unsupported HTTP method in CORS config. Unsupported method is ' . $method);
			}
		}
		foreach ($headers as $header) {
			if (preg_match(self::TOKEN, $header) !== 1) {
				throw new CorsConfigException('InvalidRequest', 'AllowedHeader "' . $header . '" is not a valid header name');
			}
			if (substr_count($header, '*') > 1) {
				throw new CorsConfigException('InvalidRequest', 'AllowedHeader "' . $header . '" can not have more than one wildcard');
			}
		}
		foreach ($expose as $header) {
			if (preg_match(self::TOKEN, $header) !== 1) {
				throw new CorsConfigException('InvalidRequest', 'ExposeHeader "' . $header . '" is not a valid header name');
			}
		}

		$out = [];
		if (array_key_exists('id', $rule) && $rule['id'] !== null && $rule['id'] !== '') {
			if (!is_string($rule['id']) || mb_strlen($rule['id']) > self::MAX_ID_LENGTH) {
				throw new CorsConfigException('InvalidRequest', 'The ID of a CORS rule must be a string of at most ' . self::MAX_ID_LENGTH . ' characters');
			}
			$out['id'] = $rule['id'];
		}

		$maxAge = $rule['maxAgeSeconds'] ?? null;
		if ($maxAge !== null && (!is_int($maxAge) || $maxAge < 0 || $maxAge > self::MAX_AGE_LIMIT)) {
			throw new CorsConfigException('InvalidRequest', 'MaxAgeSeconds must be a non-negative integer');
		}

		return $out + [
			'allowedOrigins' => $origins,
			'allowedMethods' => $methods,
			'allowedHeaders' => $headers,
			'exposeHeaders' => $expose,
			'maxAgeSeconds' => $maxAge,
		];
	}

	/**
	 * @throws CorsConfigException
	 */
	public static function assertOrigin(string $origin): void {
		if ($origin === '*') {
			return;
		}
		$host = (string)substr($origin, (int)strpos($origin, '://') + 3);
		if (preg_match(self::ORIGIN, $origin) !== 1 || preg_match(self::ORIGIN_FORBIDDEN, $host) === 1 || substr_count($origin, '*') > 1) {
			throw new CorsConfigException('InvalidRequest', 'AllowedOrigin "' . $origin . '" must be * or scheme://host[:port] in ASCII (punycode for IDN), with at most one wildcard');
		}
	}

	/**
	 * The one rule the settings page writes for a list of origins, or null
	 * for an empty list.
	 *
	 * @param mixed $origins
	 * @return array<string, mixed>|null
	 * @throws CorsConfigException
	 */
	public static function defaultRuleForOrigins(mixed $origins): ?array {
		$origins = self::stringList($origins, 'origin');
		if ($origins === []) {
			return null;
		}

		return self::normalizeRule([
			'allowedOrigins' => $origins,
			'allowedMethods' => self::METHODS,
			'allowedHeaders' => ['*'],
			'exposeHeaders' => self::DEFAULT_EXPOSE_HEADERS,
			'maxAgeSeconds' => self::DEFAULT_MAX_AGE,
		]);
	}

	/**
	 * The origins, when `$rules` is what the settings page would write for
	 * them; [] for no rules; null when they were set to something else
	 * through the S3 API, which the page then shows read-only.
	 *
	 * @param list<array<string, mixed>>|null $rules
	 * @return list<string>|null
	 */
	public static function simpleOrigins(?array $rules): ?array {
		if ($rules === null) {
			return [];
		}
		if (count($rules) !== 1 || !is_array($rules[0]['allowedOrigins'] ?? null)) {
			return null;
		}
		try {
			$default = self::defaultRuleForOrigins($rules[0]['allowedOrigins']);
		} catch (CorsConfigException) {
			return null;
		}
		return $default === $rules[0] ? $default['allowedOrigins'] : null;
	}

	/**
	 * The first rule that allows the request, as on S3; null for none.
	 *
	 * @param list<array<string, mixed>> $rules
	 * @param list<string> $requestHeaders lower case, from
	 *        Access-Control-Request-Headers; [] for an actual request
	 * @return array<string, mixed>|null
	 */
	public static function match(array $rules, string $origin, string $method, array $requestHeaders): ?array {
		if ($origin === '' || $method === '') {
			return null;
		}

		foreach ($rules as $rule) {
			if (!in_array($method, $rule['allowedMethods'], true)) {
				continue;
			}
			if (self::matchingOrigin($rule, $origin) === null) {
				continue;
			}
			foreach ($requestHeaders as $header) {
				if (!self::headerAllowed($rule, $header)) {
					continue 2;
				}
			}
			return $rule;
		}

		return null;
	}

	/**
	 * Headers for a preflight that `$rule` matched. `Vary` is the caller's.
	 *
	 * @param array<string, mixed> $rule
	 * @param list<string> $requestHeaders
	 * @return array<string, string>
	 */
	public static function preflightHeaders(array $rule, string $origin, array $requestHeaders): array {
		$headers = [
			'Access-Control-Allow-Origin' => self::allowOrigin($rule, $origin),
			'Access-Control-Allow-Methods' => implode(', ', $rule['allowedMethods']),
		];
		if ($requestHeaders !== []) {
			$headers['Access-Control-Allow-Headers'] = implode(', ', $requestHeaders);
		}
		if ($rule['maxAgeSeconds'] !== null) {
			$headers['Access-Control-Max-Age'] = (string)$rule['maxAgeSeconds'];
		}
		return $headers;
	}

	/**
	 * Headers for an actual request that `$rule` matched. `Vary` is the
	 * caller's.
	 *
	 * @param array<string, mixed> $rule
	 * @return array<string, string>
	 */
	public static function responseHeaders(array $rule, string $origin): array {
		$headers = [
			'Access-Control-Allow-Origin' => self::allowOrigin($rule, $origin),
			'Access-Control-Allow-Methods' => implode(', ', $rule['allowedMethods']),
		];
		if ($rule['exposeHeaders'] !== []) {
			$headers['Access-Control-Expose-Headers'] = implode(', ', $rule['exposeHeaders']);
		}
		return $headers;
	}

	/**
	 * `Access-Control-Request-Headers` as a list: lower case, no blanks.
	 *
	 * @return list<string>
	 */
	public static function parseRequestHeaders(string $value): array {
		$headers = [];
		foreach (explode(',', $value) as $header) {
			$header = strtolower(trim($header));
			if ($header !== '' && !in_array($header, $headers, true)) {
				$headers[] = $header;
			}
		}
		return $headers;
	}

	/**
	 * `*` for a rule whose origin is the bare wildcard, otherwise the origin
	 * itself: a pattern like `https://*.example.de` is no header value.
	 *
	 * @param array<string, mixed> $rule
	 */
	private static function allowOrigin(array $rule, string $origin): string {
		return self::matchingOrigin($rule, $origin) === '*' ? '*' : $origin;
	}

	/**
	 * The first of the rule's origins that `$origin` matches. Case
	 * sensitive, scheme and port included, as on S3.
	 *
	 * @param array<string, mixed> $rule
	 */
	private static function matchingOrigin(array $rule, string $origin): ?string {
		foreach ($rule['allowedOrigins'] as $pattern) {
			if (self::glob($pattern, $origin)) {
				return $pattern;
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	private static function headerAllowed(array $rule, string $header): bool {
		foreach ($rule['allowedHeaders'] as $pattern) {
			if (self::glob(strtolower($pattern), $header)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether `$value` matches `$pattern`, in which one `*` stands for any
	 * run of characters, the empty one included.
	 */
	private static function glob(string $pattern, string $value): bool {
		$star = strpos($pattern, '*');
		if ($star === false) {
			return $pattern === $value;
		}
		$head = substr($pattern, 0, $star);
		$tail = substr($pattern, $star + 1);
		return strlen($value) >= strlen($head) + strlen($tail)
			&& str_starts_with($value, $head)
			&& str_ends_with($value, $tail);
	}

	/**
	 * @return list<string>
	 */
	private static function texts(\SimpleXMLElement $elements): array {
		$texts = [];
		foreach ($elements as $element) {
			$texts[] = (string)$element;
		}
		return $texts;
	}

	/**
	 * Trimmed, non-empty, distinct strings, in order.
	 *
	 * @param mixed $values
	 * @return list<string>
	 * @throws CorsConfigException
	 */
	private static function stringList(mixed $values, string $what): array {
		if (!is_array($values)) {
			throw new CorsConfigException('MalformedXML', $what . ' must be a list of strings');
		}
		$out = [];
		foreach ($values as $value) {
			if (!is_string($value)) {
				throw new CorsConfigException('MalformedXML', $what . ' must be a list of strings');
			}
			$value = trim($value);
			if ($value !== '' && !in_array($value, $out, true)) {
				$out[] = $value;
			}
		}
		return $out;
	}
}
