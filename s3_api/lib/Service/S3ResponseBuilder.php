<?php

declare(strict_types=1);

namespace OCA\S3Api\Service;

use OCA\S3Api\Db\Upload;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

class S3ResponseBuilder {

	/**
	 * The ETag of an object on a view-only share: fixed, derived from
	 * nothing on the storage, so it confirms no guess about the content.
	 */
	public const VIEW_ONLY_ETAG = '0-0';

	/** S3 never returns more than this, whatever the client asks for. */
	private const MAX_KEYS_LIMIT = 1000;

	/**
	 * Bytes one listing page may read to compute missing ETags. See
	 * withEtags().
	 */
	private const LISTING_HASH_BUDGET_BYTES = 256 * 1024 * 1024;

	/**
	 * Folder listings one page may spend telling empty folders from common
	 * prefixes. See hasObject().
	 */
	private const HAS_OBJECT_BUDGET = 1000;

	private int $hasObjectBudget = self::HAS_OBJECT_BUDGET;

	public function __construct(
		private EtagService $etagService,
	) {
	}

	public function listBucketsXml(string $userId, array $buckets): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<ListAllMyBucketsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Owner>';
		$xml .= '<ID>' . $this->escape($userId) . '</ID>';
		$xml .= '<DisplayName>' . $this->escape($userId) . '</DisplayName>';
		$xml .= '</Owner>';
		$xml .= '<Buckets>';
		foreach ($buckets as $bucket) {
			$xml .= '<Bucket>';
			$xml .= '<Name>' . $this->escape($bucket->getBucketName()) . '</Name>';
			$xml .= '<CreationDate>' . $bucket->getCreatedAt()->format('Y-m-d\TH:i:s.000\Z') . '</CreationDate>';
			$xml .= '</Bucket>';
		}
		$xml .= '</Buckets>';
		$xml .= '</ListAllMyBucketsResult>';
		return $xml;
	}

	public function listObjectsXml(
		string $bucketName,
		Folder $bucketFolder,
		string $prefix,
		string $delimiter,
		string $marker,
		int $maxKeys,
	): string {
		$maxKeys = $this->clampMaxKeys($maxKeys);
		$listing = $this->collect($bucketFolder, $prefix, $delimiter, $marker, $maxKeys);

		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Name>' . $this->escape($bucketName) . '</Name>';
		$xml .= '<Prefix>' . $this->escape($prefix) . '</Prefix>';
		$xml .= '<Marker>' . $this->escape($marker) . '</Marker>';
		$xml .= '<MaxKeys>' . $maxKeys . '</MaxKeys>';
		$xml .= '<Delimiter>' . $this->escape($delimiter) . '</Delimiter>';
		$xml .= '<IsTruncated>' . ($listing['truncated'] ? 'true' : 'false') . '</IsTruncated>';

		if ($listing['truncated'] && $listing['next'] !== null) {
			$xml .= '<NextMarker>' . $this->escape($listing['next']) . '</NextMarker>';
		}

		$xml .= $this->contentsXml($listing['objects']);
		$xml .= $this->commonPrefixesXml($listing['commonPrefixes']);
		$xml .= '</ListBucketResult>';

		return $xml;
	}

	public function listObjectsV2Xml(
		string $bucketName,
		Folder $bucketFolder,
		string $prefix,
		string $delimiter,
		string $startAfter,
		string $continuationToken,
		int $maxKeys,
	): string {
		$maxKeys = $this->clampMaxKeys($maxKeys);

		// A continuation token supersedes start-after. It is opaque to clients,
		// so it is base64 of the last key we returned.
		$after = $startAfter;
		if ($continuationToken !== '') {
			$decoded = base64_decode($continuationToken, true);
			$after = $decoded === false ? $continuationToken : $decoded;
		}

		$listing = $this->collect($bucketFolder, $prefix, $delimiter, $after, $maxKeys);

		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Name>' . $this->escape($bucketName) . '</Name>';
		$xml .= '<Prefix>' . $this->escape($prefix) . '</Prefix>';
		$xml .= '<MaxKeys>' . $maxKeys . '</MaxKeys>';
		$xml .= '<Delimiter>' . $this->escape($delimiter) . '</Delimiter>';
		$xml .= '<KeyCount>' . (count($listing['objects']) + count($listing['commonPrefixes'])) . '</KeyCount>';
		$xml .= '<IsTruncated>' . ($listing['truncated'] ? 'true' : 'false') . '</IsTruncated>';

		if ($continuationToken !== '') {
			$xml .= '<ContinuationToken>' . $this->escape($continuationToken) . '</ContinuationToken>';
		}
		if ($listing['truncated'] && $listing['next'] !== null) {
			$xml .= '<NextContinuationToken>' . $this->escape(base64_encode($listing['next'])) . '</NextContinuationToken>';
		}
		if ($startAfter !== '') {
			$xml .= '<StartAfter>' . $this->escape($startAfter) . '</StartAfter>';
		}

		$xml .= $this->contentsXml($listing['objects']);
		$xml .= $this->commonPrefixesXml($listing['commonPrefixes']);
		$xml .= '</ListBucketResult>';

		return $xml;
	}

	public function initiateMultipartUploadXml(string $bucketName, string $key, string $uploadId): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Bucket>' . $this->escape($bucketName) . '</Bucket>';
		$xml .= '<Key>' . $this->escape($key) . '</Key>';
		$xml .= '<UploadId>' . $this->escape($uploadId) . '</UploadId>';
		$xml .= '</InitiateMultipartUploadResult>';
		return $xml;
	}

	public function completeMultipartUploadXml(string $location, string $bucketName, string $key, string $etag): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<CompleteMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Location>' . $this->escape($location) . '</Location>';
		$xml .= '<Bucket>' . $this->escape($bucketName) . '</Bucket>';
		$xml .= '<Key>' . $this->escape($key) . '</Key>';
		$xml .= '<ETag>"' . $this->escape($etag) . '"</ETag>';
		$xml .= '</CompleteMultipartUploadResult>';
		return $xml;
	}

	/**
	 * One page of ListParts.
	 *
	 * @param array<int, array{number: int, size: int, etag: string, mtime: int}> $parts
	 *        the parts on this page, in order
	 */
	public function listPartsXml(
		string $bucketName,
		string $key,
		string $uploadId,
		array $parts,
		int $partNumberMarker,
		int $maxParts,
		bool $truncated,
		?int $nextMarker = null,
	): string {
		$nextMarker ??= $parts === [] ? null : $parts[array_key_last($parts)]['number'];
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<ListPartsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Bucket>' . $this->escape($bucketName) . '</Bucket>';
		$xml .= '<Key>' . $this->escape($key) . '</Key>';
		$xml .= '<UploadId>' . $this->escape($uploadId) . '</UploadId>';
		$xml .= '<StorageClass>STANDARD</StorageClass>';
		$xml .= '<PartNumberMarker>' . $partNumberMarker . '</PartNumberMarker>';
		if ($truncated && $nextMarker !== null) {
			$xml .= '<NextPartNumberMarker>' . $nextMarker . '</NextPartNumberMarker>';
		}
		$xml .= '<MaxParts>' . $maxParts . '</MaxParts>';
		$xml .= '<IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>';

		foreach ($parts as $part) {
			$xml .= '<Part>';
			$xml .= '<PartNumber>' . $part['number'] . '</PartNumber>';
			$xml .= '<LastModified>' . gmdate('Y-m-d\TH:i:s.000\Z', $part['mtime']) . '</LastModified>';
			$xml .= '<ETag>"' . $this->escape($part['etag']) . '"</ETag>';
			$xml .= '<Size>' . $part['size'] . '</Size>';
			$xml .= '</Part>';
		}

		$xml .= '</ListPartsResult>';
		return $xml;
	}

	/**
	 * One page of ListMultipartUploads.
	 *
	 * @param Upload[] $uploads the uploads on this page, in order
	 */
	public function listMultipartUploadsXml(
		string $bucketName,
		array $uploads,
		string $prefix,
		string $keyMarker,
		string $uploadIdMarker,
		int $maxUploads,
		bool $truncated,
	): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<ListMultipartUploadsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<Bucket>' . $this->escape($bucketName) . '</Bucket>';
		$xml .= '<KeyMarker>' . $this->escape($keyMarker) . '</KeyMarker>';
		$xml .= '<UploadIdMarker>' . $this->escape($uploadIdMarker) . '</UploadIdMarker>';
		if ($truncated && $uploads !== []) {
			$last = $uploads[array_key_last($uploads)];
			$xml .= '<NextKeyMarker>' . $this->escape($last->getObjectKey()) . '</NextKeyMarker>';
			$xml .= '<NextUploadIdMarker>' . $this->escape($last->getUploadId()) . '</NextUploadIdMarker>';
		}
		if ($prefix !== '') {
			$xml .= '<Prefix>' . $this->escape($prefix) . '</Prefix>';
		}
		$xml .= '<MaxUploads>' . $maxUploads . '</MaxUploads>';
		$xml .= '<IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>';

		foreach ($uploads as $upload) {
			$xml .= '<Upload>';
			$xml .= '<Key>' . $this->escape($upload->getObjectKey()) . '</Key>';
			$xml .= '<UploadId>' . $this->escape($upload->getUploadId()) . '</UploadId>';
			$xml .= '<StorageClass>STANDARD</StorageClass>';
			$xml .= '<Initiated>' . $upload->getCreatedAt()->format('Y-m-d\TH:i:s.000\Z') . '</Initiated>';
			$xml .= '</Upload>';
		}

		$xml .= '</ListMultipartUploadsResult>';
		return $xml;
	}

	/**
	 * @param string[] $deleted
	 * @param array<int, array{key: string, code: string, message: string}> $errors
	 */
	public function deleteResultXml(array $deleted, array $errors): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';

		foreach ($deleted as $key) {
			$xml .= '<Deleted><Key>' . $this->escape($key) . '</Key></Deleted>';
		}
		foreach ($errors as $error) {
			$xml .= '<Error>';
			$xml .= '<Key>' . $this->escape($error['key']) . '</Key>';
			$xml .= '<Code>' . $this->escape($error['code']) . '</Code>';
			$xml .= '<Message>' . $this->escape($error['message']) . '</Message>';
			$xml .= '</Error>';
		}

		$xml .= '</DeleteResult>';
		return $xml;
	}

	public function copyObjectResultXml(string $etag, int $mtime): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<CopyObjectResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<LastModified>' . gmdate('Y-m-d\TH:i:s.000\Z', $mtime) . '</LastModified>';
		$xml .= '<ETag>"' . $this->escape($etag) . '"</ETag>';
		$xml .= '</CopyObjectResult>';
		return $xml;
	}

	public function copyPartResultXml(string $etag, int $mtime): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<CopyPartResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		$xml .= '<LastModified>' . gmdate('Y-m-d\TH:i:s.000\Z', $mtime) . '</LastModified>';
		$xml .= '<ETag>"' . $this->escape($etag) . '"</ETag>';
		$xml .= '</CopyPartResult>';
		return $xml;
	}

	public function locationXml(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<LocationConstraint xmlns="http://s3.amazonaws.com/doc/2006-03-01/">us-east-1</LocationConstraint>';
	}

	public function versioningXml(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<VersioningConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"></VersioningConfiguration>';
	}

	/**
	 * GetBucketCors.
	 *
	 * @param list<array<string, mixed>> $rules as CorsService normalises them
	 */
	public function corsConfigurationXml(array $rules): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<CORSConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
		foreach ($rules as $rule) {
			$xml .= '<CORSRule>';
			if (isset($rule['id'])) {
				$xml .= '<ID>' . $this->escape($rule['id']) . '</ID>';
			}
			foreach (['allowedHeaders' => 'AllowedHeader', 'allowedMethods' => 'AllowedMethod', 'allowedOrigins' => 'AllowedOrigin', 'exposeHeaders' => 'ExposeHeader'] as $field => $element) {
				foreach ($rule[$field] as $value) {
					$xml .= '<' . $element . '>' . $this->escape($value) . '</' . $element . '>';
				}
			}
			if ($rule['maxAgeSeconds'] !== null) {
				$xml .= '<MaxAgeSeconds>' . (int)$rule['maxAgeSeconds'] . '</MaxAgeSeconds>';
			}
			$xml .= '</CORSRule>';
		}
		$xml .= '</CORSConfiguration>';
		return $xml;
	}

	public function errorXml(string $code, string $message, string $resource = '', string $requestId = ''): string {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>';
		$xml .= '<Error>';
		$xml .= '<Code>' . $this->escape($code) . '</Code>';
		$xml .= '<Message>' . $this->escape($message) . '</Message>';
		if ($resource !== '') {
			$xml .= '<Resource>' . $this->escape($resource) . '</Resource>';
		}
		$xml .= '<RequestId>' . $this->escape($requestId ?: bin2hex(random_bytes(8))) . '</RequestId>';
		$xml .= '</Error>';
		return $xml;
	}

	// ---- listing ----------------------------------------------------------

	/**
	 * Walk the bucket and collect one page of keys.
	 *
	 * Descent is prefix-aware: only folders on the prefix path are entered, and
	 * with a delimiter the walk stops at the first level below the prefix and
	 * reports the rest as common prefixes. Enumeration halts once a full page
	 * plus one entry -- key or common prefix -- has been seen, so listing a
	 * small prefix in a large bucket does not traverse the whole tree. The
	 * walk meets entries in key order, a common prefix before every key it
	 * covers, so the first max-keys of them are the page.
	 *
	 * @return array{objects: list<array{key: string, lastModified: string, etag: string, size: int|float}>, commonPrefixes: list<string>, truncated: bool, next: ?string}
	 */
	private function collect(
		Folder $bucketFolder,
		string $prefix,
		string $delimiter,
		string $after,
		int $maxKeys,
	): array {
		$objects = [];
		$commonPrefixes = [];
		$this->hasObjectBudget = self::HAS_OBJECT_BUDGET;
		if ($maxKeys === 0) {
			return ['objects' => [], 'commonPrefixes' => [], 'truncated' => false, 'next' => null];
		}

		// Jump straight to the deepest folder the prefix pins down, so a prefix
		// like "repos/acme/" does not walk every sibling. A prefix with no
		// slash pins nothing down and must start at the bucket root -- note
		// that strrpos() returns false there, which must not be read as 0.
		$lastSlash = strrpos($prefix, '/');
		$literal = $lastSlash === false ? '' : substr($prefix, 0, $lastSlash + 1);
		$start = $bucketFolder;
		if ($literal !== '') {
			// The literal part is resolved as a path, so it has to be one that
			// names exactly the keys it spells. Nextcloud refuses `..` itself,
			// but folds `./`, `//` and `\` into some other folder, whose
			// contents would then be listed under keys that do not exist -- and
			// under `./` the scratch area, which walk() only hides at the top
			// level. No stored key has such a segment, so nothing can match.
			// Jumping into the scratch area by name is refused the same way.
			// $literal always ends in the slash strrpos() found; without it,
			// a plain path has no empty segment left.
			$folderPath = substr($literal, 0, -1);
			if (!KeyRules::isPlainPath($folderPath) || KeyRules::isInScratchArea($folderPath)) {
				return ['objects' => [], 'commonPrefixes' => [], 'truncated' => false, 'next' => null];
			}
			$resolved = $this->resolveFolder($bucketFolder, $folderPath);
			if ($resolved === null) {
				return ['objects' => [], 'commonPrefixes' => [], 'truncated' => false, 'next' => null];
			}
			$start = $resolved;
		}

		$this->walk($start, $literal, $prefix, $delimiter, $after, $maxKeys, $objects, $commonPrefixes);

		// Objects and common prefixes share the page, as on S3: max-keys
		// counts both. Counting objects alone let a folder with a hundred
		// thousand subfolders answer `?delimiter=/` with all of them in one
		// response, built in memory.
		$entries = [];
		foreach ($objects as $object) {
			$entries[] = ['key' => $object['key'], 'object' => $object];
		}
		foreach (array_keys($commonPrefixes) as $cp) {
			$entries[] = ['key' => (string)$cp, 'object' => null];
		}
		usort($entries, static fn(array $a, array $b): int => strcmp($a['key'], $b['key']));

		$truncated = count($entries) > $maxKeys;
		if ($truncated) {
			$entries = array_slice($entries, 0, $maxKeys);
		}

		$objects = [];
		$prefixes = [];
		foreach ($entries as $entry) {
			if ($entry['object'] === null) {
				$prefixes[] = $entry['key'];
			} else {
				$objects[] = $entry['object'];
			}
		}

		// The last entry may be a common prefix: continuing after it skips
		// every key under it, see rollUp().
		$next = null;
		if ($truncated && $entries !== []) {
			$next = $entries[count($entries) - 1]['key'];
		}

		return [
			'objects' => $this->withEtags($objects),
			'commonPrefixes' => $prefixes,
			'truncated' => $truncated,
			'next' => $next,
		];
	}

	/**
	 * @param list<array{key: string, lastModified: string, size: int|float, file: File}> $objects
	 * @param array<string, true> $commonPrefixes as a set, so a prefix many
	 *        keys roll up into counts once against the page
	 */
	private function walk(
		Folder $folder,
		string $folderKey,
		string $prefix,
		string $delimiter,
		string $after,
		int $maxKeys,
		array &$objects,
		array &$commonPrefixes,
	): void {
		// One extra entry is enough to know the page is truncated.
		if (count($objects) + count($commonPrefixes) > $maxKeys) {
			return;
		}

		try {
			$children = $folder->getDirectoryListing();
		} catch (NotFoundException) {
			// Gone since its parent was listed.
			return;
		}
		// Anything else -- a folder this user may not list, an access
		// control rule -- fails the request: an empty answer would claim a
		// complete listing without the objects in that folder.

		// Drop what this page cannot contain before sorting: entries outside
		// the prefix, and everything a previous page already returned. A
		// folder is dropped as a whole when every key it can hold sorts at or
		// before `$after` -- it does unless `$after` lies inside it or before
		// it -- so a continuation does not walk again every subtree the pages
		// before it went through. Without that, paging through a tree cost
		// O(n²) in folder listings.
		$children = array_values(array_filter($children, function ($node) use ($folderKey, $prefix, $after): bool {
			$key = $folderKey . $node->getName();
			if ($node instanceof Folder) {
				$key .= '/';
				if ($after !== '' && strcmp($key, $after) < 0 && !str_starts_with($after, $key)) {
					return false;
				}
				return $this->pathMayContainPrefix($key, $prefix);
			}
			return ($prefix === '' || str_starts_with($key, $prefix))
				&& ($after === '' || strcmp($key, $after) > 0);
		}));

		// Visit entries in key order, not in whatever order the storage
		// returns. Enumeration stops as soon as a page is full, so if the walk
		// were unordered it would stop having missed keys that sort earlier and
		// they would never appear on any page. A folder sorts as if it carried
		// its trailing slash, because that is what its keys look like.
		usort($children, static function ($a, $b): int {
			$ka = $a->getName() . ($a instanceof Folder ? '/' : '');
			$kb = $b->getName() . ($b instanceof Folder ? '/' : '');
			return strcmp($ka, $kb);
		});

		foreach ($children as $node) {
			$name = $node->getName();

			// The multipart scratch area is internal and must never be listed.
			if ($folderKey === '' && $name === MultipartService::SCRATCH_DIR) {
				continue;
			}

			// A name no key can spell -- not NFC, a control character, a
			// backslash, put there through WebDAV or straight on the disk --
			// is an object nobody could GET. Listing it anyway would at best
			// hand out a key that 400s, and a control character would make
			// the whole page unparseable for every client.
			if (!KeyRules::isPlainSegment($name)) {
				continue;
			}

			$key = $folderKey . $name;

			if ($node instanceof Folder) {
				$folderPrefix = $key . '/';

				// Skip subtrees that cannot contain the prefix.
				if (!$this->pathMayContainPrefix($folderPrefix, $prefix)) {
					continue;
				}

				if ($delimiter !== '' && str_starts_with($folderPrefix, $prefix)
					&& $folderPrefix !== $prefix) {
					$rest = substr($folderPrefix, strlen($prefix));
					$cut = strpos($rest, $delimiter);
					if ($cut !== false) {
						// Roll the whole subtree up into a single common prefix
						// -- if it holds an object at all: S3 has no folders,
						// and an empty one is no prefix of any key. Asked only
						// for a prefix this page would report, so a prefix a
						// previous page ended on spends none of the budget.
						$cp = $prefix . substr($rest, 0, $cut + strlen($delimiter));
						if (isset($commonPrefixes[$cp]) || !$this->wouldRollUp($cp, $after)) {
							continue;
						}
						// A marker inside the prefix (`start-after=a/z` for
						// `a/`): only keys after it count.
						if (!$this->hasObject($node, $folderPrefix, $after)) {
							continue;
						}
						if ($this->rollUp($prefix . substr($rest, 0, $cut + strlen($delimiter)), $after, $maxKeys, $objects, $commonPrefixes)) {
							return;
						}
						continue;
					}
				}

				$this->walk($node, $folderPrefix, $prefix, $delimiter, $after, $maxKeys, $objects, $commonPrefixes);

				if (count($objects) + count($commonPrefixes) > $maxKeys) {
					return;
				}
				continue;
			}

			if (!($node instanceof File)) {
				continue;
			}

			if ($prefix !== '' && !str_starts_with($key, $prefix)) {
				continue;
			}

			if ($after !== '' && strcmp($key, $after) <= 0) {
				continue;
			}

			if ($delimiter !== '') {
				$rest = substr($key, strlen($prefix));
				$cut = strpos($rest, $delimiter);
				if ($cut !== false) {
					if ($this->rollUp($prefix . substr($rest, 0, $cut + strlen($delimiter)), $after, $maxKeys, $objects, $commonPrefixes)) {
						return;
					}
					continue;
				}
			}

			// The ETag is filled in once the page is cut to size, see
			// withEtags(): the walk overshoots by one key, and that one need
			// not be hashed.
			$objects[] = [
				'key' => $key,
				'lastModified' => gmdate('Y-m-d\TH:i:s.000\Z', $node->getMTime()),
				'size' => $node->getSize(),
				'file' => $node,
			];

			if (count($objects) + count($commonPrefixes) > $maxKeys) {
				return;
			}
		}
	}

	/**
	 * Whether a folder holds, at any depth, a file a key can name.
	 *
	 * Asked once per common prefix, so it has to be cheap: a folder whose
	 * size is above 0 holds bytes, and is taken as holding an object without
	 * a listing -- so is one the walk below runs out of budget on. Only
	 * folders of size 0 or unknown (-1, not scanned) are looked into,
	 * breadth first, files before subfolders, at most HAS_OBJECT_BUDGET
	 * folder listings per page (see collect()). Wrong in the rare case of a
	 * folder whose only files no key can name, which then shows as a
	 * prefix with nothing under it, as up to 1.8.
	 *
	 * With a marker inside the folder (`$after` starts with `$folderKey`),
	 * only keys after it count: the size says nothing then, and folders
	 * wholly before the marker are skipped. Out of budget the answer is the
	 * same as without: yes.
	 *
	 * @param string $folderKey the folder's key, with its trailing slash
	 */
	private function hasObject(Folder $folder, string $folderKey = '', string $after = ''): bool {
		if ($after !== '' && !str_starts_with($after, $folderKey)) {
			// Wholly before the marker -- a delimiter other than `/` can
			// make the prefix shorter than the folder -- or wholly after.
			if (strcmp($folderKey, $after) < 0) {
				return false;
			}
			$after = '';
		}
		if ($after === '') {
			try {
				if ($folder->getSize() > 0) {
					return true;
				}
			} catch (\Throwable) {
				// Unknown: look.
			}
		}

		$queue = new \SplQueue();
		$queue->enqueue([$folder, $folderKey]);
		while (!$queue->isEmpty()) {
			// Out of budget: taken for holding objects. A prefix too many
			// rather than a prefix missing.
			if ($this->hasObjectBudget <= 0) {
				return true;
			}
			$this->hasObjectBudget--;

			/** @var array{Folder, string} $entry */
			$entry = $queue->dequeue();
			[$current, $currentKey] = $entry;
			try {
				$children = $current->getDirectoryListing();
			} catch (NotFoundException) {
				continue;
			}
			// Anything else fails the listing, as in walk(): a folder this
			// user may not list is no empty one.

			foreach ($children as $node) {
				if (!KeyRules::isPlainSegment($node->getName())) {
					continue;
				}
				$key = $currentKey . $node->getName();
				if ($node instanceof File) {
					if ($after === '' || strcmp($key, $after) > 0) {
						return true;
					}
					continue;
				}
				if ($node instanceof Folder) {
					$key .= '/';
					// Wholly before the marker: nothing in it counts.
					if ($after !== '' && strcmp($key, $after) < 0 && !str_starts_with($after, $key)) {
						continue;
					}
					// Never more queued than could still be listed; more
					// would end out of budget, so that answer is now.
					if ($queue->count() >= $this->hasObjectBudget) {
						return true;
					}
					$queue->enqueue([$node, $key]);
				}
			}
		}
		return false;
	}

	/**
	 * Whether rollUp() would record `$cp` after `$after`.
	 */
	private function wouldRollUp(string $cp, string $after): bool {
		return $after === '' || strcmp($cp, $after) > 0 || ($after !== $cp && str_starts_with($after, $cp));
	}

	/**
	 * Record a common prefix, unless a previous page ended on it or past
	 * it: a page that ends on a prefix continues after it, and every key
	 * below it rolls up into that same prefix. A start-after or marker the
	 * client set inside a prefix (`a/x` for `a/`) is no such page end: keys
	 * after it still roll up into the prefix, and S3 reports it.
	 *
	 * @param array<string, true> $commonPrefixes
	 * @return bool whether the page is full, plus the one that shows it is
	 *         truncated
	 */
	private function rollUp(string $cp, string $after, int $maxKeys, array $objects, array &$commonPrefixes): bool {
		if ($this->wouldRollUp($cp, $after)) {
			$commonPrefixes[$cp] = true;
		}
		return count($objects) + count($commonPrefixes) > $maxKeys;
	}

	/**
	 * Attach an ETag to every object on a listing page.
	 *
	 * Recorded ETags are looked up for the whole page in one query. A file
	 * without one -- written through WebDAV, the web UI or the sync client,
	 * or changed there since -- needs its content hashed, and that is a read
	 * of the whole file: a page of a thousand large files written outside
	 * this API would be terabytes of I/O for one GET, a readonly key enough
	 * to ask for it in a loop. So hashing is capped per page at
	 * LISTING_HASH_BUDGET_BYTES; files past the cap get their content ETag on
	 * a later listing or on the first GET or HEAD. Reads and conditional
	 * writes always hash: they need the exact value.
	 *
	 * Until then they are listed with Nextcloud's own etag plus `-0`. The
	 * suffix matters: on some storages -- object storage as primary, for one
	 * -- Nextcloud's etag is 32 hex digits, which a client would take for the
	 * content MD5 and find wrong, and re-upload. A dash marks an S3 ETag as
	 * not an MD5 (it is how multipart ETags look), so tools skip comparing
	 * it, and zero parts is a count no real multipart object has.
	 *
	 * @param list<array{key: string, lastModified: string, size: int|float, file: File}> $objects
	 * @return list<array{key: string, lastModified: string, etag: string, size: int|float}>
	 */
	private function withEtags(array $objects): array {
		$cached = $this->etagService->cachedMany(array_column($objects, 'file'));
		$budget = self::LISTING_HASH_BUDGET_BYTES;
		// Separate from the budget: a budget of 0 would still let a file of
		// unknown size (-1) through.
		$stop = false;

		$out = [];
		foreach ($objects as $obj) {
			$file = $obj['file'];
			$canDownload = ContentAccess::canDownload($file);
			$etag = $canDownload ? ($cached[$file->getId()] ?? null) : self::VIEW_ONLY_ETAG;
			// View-only shares get no content hash, not even from the cache,
			// and not Nextcloud's etag, which external S3 storage takes from
			// upstream -- the content MD5 for a single-part object: a known
			// MD5 would confirm a guess about the forbidden bytes.
			// Unknown size is not hashed at all: it cannot be budgeted.
			if ($canDownload && !$stop && $etag === null && $obj['size'] >= 0 && $obj['size'] <= $budget) {
				$budget -= $obj['size'];
				try {
					$etag = $this->etagService->get($file, null, false);
				} catch (S3AuthException $e) {
					// Locked by a writer, unreadable: one object's ETag is
					// not worth the whole page, it is listed like one past
					// the budget. Hashed by another request: so is the rest,
					// each such wait costs seconds.
					$etag = null;
					if ($e->getS3Code() === 'SlowDown') {
						$stop = true;
					}
				} catch (\Throwable) {
					$etag = null;
				}
			}
			if ($etag === null) {
				$ncEtag = trim((string)$file->getEtag(), '"');
				$etag = ($ncEtag !== '' ? $ncEtag : (string)$file->getId()) . '-0';
			}

			$out[] = [
				'key' => $obj['key'],
				'lastModified' => $obj['lastModified'],
				'etag' => $etag,
				'size' => $obj['size'],
			];
		}

		return $out;
	}

	/**
	 * Whether a folder could hold keys under `$prefix`.
	 *
	 * True when the folder sits inside the prefix, or when the prefix reaches
	 * into the folder.
	 */
	private function pathMayContainPrefix(string $folderPrefix, string $prefix): bool {
		if ($prefix === '') {
			return true;
		}

		return str_starts_with($folderPrefix, $prefix) || str_starts_with($prefix, $folderPrefix);
	}

	private function resolveFolder(Folder $bucketFolder, string $relativePath): ?Folder {
		if ($relativePath === '') {
			return $bucketFolder;
		}

		// A name Nextcloud will not look up -- forbidden by the admin, reserved
		// like `.htaccess`, a character the storage cannot hold -- holds no
		// keys either. For a prefix that is an empty listing, not a failure.
		// A folder this user may not read is something else: that fails the
		// request (403), as an empty listing would claim it holds nothing.
		try {
			$node = $bucketFolder->get($relativePath);
		} catch (NotFoundException | InvalidPathException) {
			return null;
		}

		return $node instanceof Folder ? $node : null;
	}

	/**
	 * @param list<array{key: string, lastModified: string, etag: string, size: int|float}> $objects
	 */
	private function contentsXml(array $objects): string {
		$xml = '';
		foreach ($objects as $obj) {
			$xml .= '<Contents>';
			$xml .= '<Key>' . $this->escape($obj['key']) . '</Key>';
			$xml .= '<LastModified>' . $obj['lastModified'] . '</LastModified>';
			$xml .= '<ETag>"' . $this->escape($obj['etag']) . '"</ETag>';
			$xml .= '<Size>' . $obj['size'] . '</Size>';
			$xml .= '<StorageClass>STANDARD</StorageClass>';
			$xml .= '</Contents>';
		}
		return $xml;
	}

	/**
	 * @param list<string> $commonPrefixes
	 */
	private function commonPrefixesXml(array $commonPrefixes): string {
		$xml = '';
		foreach ($commonPrefixes as $cp) {
			$xml .= '<CommonPrefixes><Prefix>' . $this->escape($cp) . '</Prefix></CommonPrefixes>';
		}
		return $xml;
	}

	private function clampMaxKeys(int $maxKeys): int {
		if ($maxKeys < 0) {
			return self::MAX_KEYS_LIMIT;
		}
		return min($maxKeys, self::MAX_KEYS_LIMIT);
	}

	/**
	 * Escape a value for an XML text node or attribute.
	 *
	 * Whatever the value holds, the document has to stay parseable: one bad
	 * byte breaks the response for every client, not just the value it is
	 * in. Invalid UTF-8 is replaced rather than turned into an empty string,
	 * which htmlspecialchars() does without ENT_SUBSTITUTE, and characters
	 * XML 1.0 cannot carry at all -- control characters echoed from a
	 * request, say, in an error's `<Resource>` -- become U+FFFD as well.
	 */
	private function escape(string $value): string {
		$escaped = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return preg_replace(
			'/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
			"\u{FFFD}",
			$escaped,
		) ?? '';
	}
}
