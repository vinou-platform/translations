<?php
namespace Vinou\Translations\Service;

/**
 * Local copy of the translations served by translate.vinou.de.
 *
 * A request never depends on the service: the dictionary is read from the
 * local cache file, and only when the copy is older than the ttl one process
 * asks the service whether something has changed (If-None-Match, hard
 * timeout). Every failure keeps the previous copy; without any copy the
 * caller falls back to the files bundled with this package.
 *
 * Must stay PHP 7.2 compatible, it runs in api.vinou.de and in the shops.
 */
class Cache {

	/**
	 * Namespaces Translation::loadCountryCode() builds its lookups from. A
	 * dictionary without them is rejected instead of breaking getRegion() & co.
	 */
	const REQUIRED_NAMESPACES = ['wineregions', 'winetypes', 'tastes', 'grapetypes'];

	private $baseUrl;
	private $cacheDir;
	private $ttl;
	private $retryAfter;
	private $timeout;
	private $userAgent;

	/**
	 * @param array $options
	 *   baseUrl    (required) e.g. https://translate.vinou.de
	 *   cacheDir   (required) writable directory for the local copy
	 *   ttl        seconds a copy is used without asking the service (900)
	 *   retryAfter seconds to wait after a failed check (300)
	 *   timeout    seconds for one request to the service (2)
	 *   client     name of the consuming application, sent as user agent
	 */
	public function __construct(array $options) {
		if (empty($options['baseUrl']) || empty($options['cacheDir']))
			throw new \InvalidArgumentException('Translation service needs baseUrl and cacheDir.');

		$this->baseUrl = rtrim($options['baseUrl'], '/');
		$this->cacheDir = rtrim($options['cacheDir'], '/');
		$this->ttl = isset($options['ttl']) ? (int)$options['ttl'] : 900;
		$this->retryAfter = isset($options['retryAfter']) ? (int)$options['retryAfter'] : 300;
		$this->timeout = isset($options['timeout']) ? (float)$options['timeout'] : 2;
		$this->userAgent = 'vinou-translations'
			. (empty($options['client']) ? '' : ' (' . $options['client'] . ')');
	}

	/**
	 * Dictionary of a language, refreshed from the service when due.
	 *
	 * @param string $lang
	 * @param bool $force check the service regardless of ttl
	 * @return array|null null when neither cache nor service can deliver
	 */
	public function load($lang, $force = false) {
		if (!self::isLanguage($lang) || !$this->ensureCacheDir())
			return null;

		$data = $this->readData($lang);
		$meta = $this->readMeta($lang);

		if ($force || $this->isDue($data, $meta)) {
			$lock = $this->lock($lang);
			// Another process is already asking the service; use what is there.
			if ($lock) {
				$fresh = $this->refresh($lang, $data ? $meta : [], $meta);
				$this->unlock($lock);
				if ($fresh !== null)
					$data = $fresh;
			}
		}

		return $data;
	}

	/**
	 * State of the local copy per language, for status pages.
	 *
	 * @param array $languages
	 * @return array
	 */
	public function status(array $languages) {
		$status = [
			'service' => $this->baseUrl,
			'cacheDir' => $this->cacheDir,
			'writable' => is_dir($this->cacheDir) && is_writable($this->cacheDir),
			'languages' => [],
		];
		foreach ($languages as $lang) {
			if (!self::isLanguage($lang))
				continue;
			$meta = $this->readMeta($lang);
			$status['languages'][$lang] = [
				'cached' => is_file($this->dataFile($lang)),
				'etag' => isset($meta['etag']) ? $meta['etag'] : null,
				'fetched' => self::date($meta, 'fetched'),
				'checked' => self::date($meta, 'checked'),
				'error' => isset($meta['error']) ? $meta['error'] : null,
			];
		}
		return $status;
	}

	private function isDue($data, array $meta) {
		if (!$data || empty($meta['checked']))
			return true;
		$wait = empty($meta['error']) ? $this->ttl : $this->retryAfter;
		return time() - (int)$meta['checked'] >= $wait;
	}

	/**
	 * Asks the service and stores a changed dictionary.
	 *
	 * @param string $lang
	 * @param array $cached meta of a usable local copy (sends its etag)
	 * @param array $meta
	 * @return array|null the new dictionary, null if unchanged or failed
	 */
	private function refresh($lang, array $cached, array $meta) {
		$meta['checked'] = time();
		$meta['error'] = null;

		$headers = ['Accept: application/json', 'User-Agent: ' . $this->userAgent];
		if (!empty($cached['etag']))
			$headers[] = 'If-None-Match: ' . $cached['etag'];

		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'header' => implode("\r\n", $headers),
				'timeout' => $this->timeout,
				'ignore_errors' => true,
				'follow_location' => 1,
			],
		]);

		$body = @file_get_contents($this->baseUrl . '/' . $lang, false, $context);
		$responseHeaders = isset($http_response_header) ? $http_response_header : [];
		$code = self::statusCode($responseHeaders);
		$result = null;

		if ($code === 304) {
			// Unchanged, keep the copy.
		}
		elseif ($code === 200 && $body !== false) {
			$dictionary = json_decode($body, true);
			$problem = self::validate($dictionary);
			if ($problem)
				$meta['error'] = $problem;
			elseif (!$this->writeData($lang, $dictionary))
				$meta['error'] = 'cache not writable';
			else {
				$meta['etag'] = self::header($responseHeaders, 'etag');
				$meta['fetched'] = time();
				$result = $dictionary;
			}
		}
		else {
			$error = error_get_last();
			$meta['error'] = $code ? 'HTTP ' . $code : ($error ? $error['message'] : 'no response');
		}

		$this->writeMeta($lang, $meta);
		return $result;
	}

	/**
	 * @return string|null reason why the dictionary is not usable
	 */
	private static function validate($dictionary) {
		if (!is_array($dictionary) || empty($dictionary))
			return 'invalid response';
		foreach (self::REQUIRED_NAMESPACES as $namespace) {
			if (!isset($dictionary[$namespace]) || !is_array($dictionary[$namespace]))
				return 'namespace ' . $namespace . ' missing';
		}
		return null;
	}

	private function readData($lang) {
		$file = $this->dataFile($lang);
		if (!is_file($file))
			return null;
		$data = @include $file;
		return is_array($data) && !self::validate($data) ? $data : null;
	}

	/**
	 * Stored as PHP so the opcache keeps it, no json_decode per request.
	 */
	private function writeData($lang, array $dictionary) {
		$file = $this->dataFile($lang);
		$code = "<?php\n// Generated from " . $this->baseUrl . '/' . $lang . ", do not edit.\nreturn "
			. var_export($dictionary, true) . ";\n";
		if (!$this->writeAtomic($file, $code))
			return false;
		if (function_exists('opcache_invalidate'))
			@opcache_invalidate($file, true);
		return true;
	}

	private function readMeta($lang) {
		$file = $this->cacheDir . '/' . $lang . '.meta.json';
		if (!is_file($file))
			return [];
		$meta = json_decode((string)@file_get_contents($file), true);
		return is_array($meta) ? $meta : [];
	}

	private function writeMeta($lang, array $meta) {
		return $this->writeAtomic($this->cacheDir . '/' . $lang . '.meta.json', json_encode($meta));
	}

	/**
	 * Writes next to the target and renames, readers never see half a file.
	 */
	private function writeAtomic($file, $content) {
		$tmp = @tempnam($this->cacheDir, '.tmp');
		if ($tmp === false)
			return false;
		if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $file)) {
			@unlink($tmp);
			return false;
		}
		@chmod($file, 0664);
		return true;
	}

	private function ensureCacheDir() {
		if (!is_dir($this->cacheDir))
			@mkdir($this->cacheDir, 0775, true);
		return is_dir($this->cacheDir) && is_writable($this->cacheDir);
	}

	private function lock($lang) {
		$handle = @fopen($this->cacheDir . '/' . $lang . '.lock', 'c');
		if (!$handle)
			return null;
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			return null;
		}
		return $handle;
	}

	private function unlock($handle) {
		flock($handle, LOCK_UN);
		fclose($handle);
	}

	private function dataFile($lang) {
		return $this->cacheDir . '/' . $lang . '.php';
	}

	private static function isLanguage($lang) {
		return is_string($lang) && preg_match('/^[a-z]{2}$/', $lang);
	}

	/**
	 * Status of the last response; redirects leave several status lines.
	 */
	private static function statusCode(array $headers) {
		$code = 0;
		foreach ($headers as $line) {
			if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match))
				$code = (int)$match[1];
		}
		return $code;
	}

	private static function header(array $headers, $name) {
		$value = null;
		foreach ($headers as $line) {
			$pos = strpos($line, ':');
			if ($pos !== false && strtolower(trim(substr($line, 0, $pos))) === $name)
				$value = trim(substr($line, $pos + 1));
		}
		return $value;
	}

	private static function date(array $meta, $key) {
		return empty($meta[$key]) ? null : date('c', (int)$meta[$key]);
	}
}
