<?php
namespace Vinou\Translations\Service;

/**
 * Local copy of the translations.
 *
 * The texts are maintained in translate.vinou.de; this package holds no texts
 * itself. A request reads the dictionary from the local copy. Only when the
 * copy is older than the ttl one process asks the sources in the given order
 * (If-None-Match, hard timeout) and takes the first usable answer:
 *
 *   1. local copy, never expires, only gets refreshed
 *   2. first source, usually https://translate.vinou.de
 *   3. further sources, for the shops https://api.vinou.de/localization
 *   4. optional seed directory with <lang>.json files, only without any copy
 *
 * Every failure keeps the previous copy. The sources are plain base urls that
 * answer GET <base>/<lang> with the dictionary as JSON; the library does not
 * know which application is behind them, so the Vinou API can use it with
 * the service as its only source.
 */
class Cache {

	/**
	 * Namespaces Translation::loadCountryCode() builds its lookups from. A
	 * dictionary without them is rejected instead of breaking getRegion() & co.
	 */
	const REQUIRED_NAMESPACES = ['wineregions', 'winetypes', 'tastes', 'grapetypes'];

	/**
	 * Sources of installations outside the Vinou API: the translation service,
	 * then the Vinou API, which keeps a copy of the service.
	 */
	const DEFAULT_SOURCES = ['https://translate.vinou.de', 'https://api.vinou.de/localization'];

	private $sources;
	private $cacheDir;
	private $seedDir;
	private $ttl;
	private $retryAfter;
	private $retryWithoutCopy;
	private $timeout;
	private $userAgent;
	private $transport;

	/**
	 * @param array $options
	 *   sources    (required) base urls in the order they are asked, e.g.
	 *              ['https://translate.vinou.de', 'https://api.vinou.de/localization'];
	 *              baseUrl with a single url is accepted as well
	 *   cacheDir   (required) writable directory for the local copy
	 *   seedDir    directory with <lang>.json files, used once if there is no
	 *              copy and no source answers
	 *   ttl        seconds a copy is used without asking the sources (900)
	 *   retryAfter seconds to wait after a failed check (300)
	 *   retryWithoutCopy seconds to wait after a failed check while there is
	 *              no copy at all (30)
	 *   timeout    seconds for one request to a source (2)
	 *   client     name of the consuming application, sent as user agent
	 *   transport  "curl" or "stream"; default: curl if the extension is
	 *              loaded, otherwise PHP streams (need allow_url_fopen)
	 */
	public function __construct(array $options) {
		$sources = isset($options['sources']) ? (array)$options['sources'] : [];
		if (!$sources && !empty($options['baseUrl']))
			$sources = [$options['baseUrl']];
		$sources = array_values(array_filter(array_map(function ($url) {
			return is_string($url) ? rtrim(trim($url), '/') : '';
		}, $sources)));

		if (!$sources || empty($options['cacheDir']))
			throw new \InvalidArgumentException('Translations need at least one source and a cacheDir.');

		$this->sources = $sources;
		$this->cacheDir = rtrim($options['cacheDir'], '/');
		$this->seedDir = empty($options['seedDir']) ? null : rtrim($options['seedDir'], '/');
		$this->ttl = isset($options['ttl']) ? (int)$options['ttl'] : 900;
		$this->retryAfter = isset($options['retryAfter']) ? (int)$options['retryAfter'] : 300;
		$this->retryWithoutCopy = isset($options['retryWithoutCopy']) ? (int)$options['retryWithoutCopy'] : 30;
		$this->timeout = isset($options['timeout']) ? (float)$options['timeout'] : 2;
		$this->transport = isset($options['transport']) ? $options['transport']
			: (function_exists('curl_init') ? 'curl' : 'stream');
		$this->userAgent = 'vinou-translations'
			. (empty($options['client']) ? '' : ' (' . $options['client'] . ')');
	}

	/**
	 * Dictionary of a language, refreshed from the sources when due.
	 *
	 * @param string $lang
	 * @param bool $force ask the sources regardless of ttl
	 * @return array|null null when neither copy, sources nor seed can deliver
	 */
	public function load($lang, $force = false) {
		if (!self::isLanguage($lang) || !$this->ensureCacheDir())
			return null;

		$data = $this->readData($lang);
		$meta = $this->readMeta($lang);

		if ($force || $this->isDue($data, $meta)) {
			$lock = $this->lock($lang);
			// Another process is already asking the sources; use what is there.
			if ($lock) {
				$fresh = $this->refresh($lang, $data ? $meta : [], $meta);
				if ($fresh === null && !$data)
					$fresh = $this->seed($lang);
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
			'sources' => $this->sources,
			'transport' => $this->transport,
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
				'source' => isset($meta['source']) ? $meta['source'] : null,
				'etag' => isset($meta['etag']) ? $meta['etag'] : null,
				'fetched' => self::date($meta, 'fetched'),
				'checked' => self::date($meta, 'checked'),
				'error' => isset($meta['error']) ? $meta['error'] : null,
			];
		}
		return $status;
	}

	private function isDue($data, array $meta) {
		if (!$data)
			return $this->isDueWithoutCopy($meta);
		if (empty($meta['checked']))
			return true;
		$wait = empty($meta['error']) ? $this->ttl : $this->retryAfter;
		return time() - (int)$meta['checked'] >= $wait;
	}

	/**
	 * Without a copy the check is repeated sooner, but not on every request.
	 */
	private function isDueWithoutCopy(array $meta) {
		return empty($meta['checked']) || time() - (int)$meta['checked'] >= $this->retryWithoutCopy;
	}

	/**
	 * Asks the sources in order and stores a changed dictionary. A source that
	 * fails is skipped; the errors of all sources are kept if none delivers.
	 *
	 * @param string $lang
	 * @param array $cached meta of a usable local copy (its etag is sent to the source it came from)
	 * @param array $meta
	 * @return array|null the new dictionary, null if unchanged or failed
	 */
	private function refresh($lang, array $cached, array $meta) {
		$meta['checked'] = time();
		$meta['error'] = null;
		$errors = [];
		$result = null;

		foreach ($this->sources as $source) {
			$etag = !empty($cached['etag']) && isset($cached['source']) && $cached['source'] === $source
				? $cached['etag'] : null;

			list($code, $body, $responseHeaders, $problem) = $this->request($source . '/' . $lang, $etag);

			// Unchanged, keep the copy.
			if ($code === 304) {
				$errors = [];
				break;
			}

			if ($code === 200 && $body !== false) {
				$dictionary = json_decode($body, true);
				$problem = self::validate($dictionary);
				if (!$problem && !$this->writeData($lang, $dictionary, $source))
					$problem = 'cache not writable';
				if (!$problem) {
					$meta['etag'] = self::header($responseHeaders, 'etag');
					$meta['source'] = $source;
					$meta['fetched'] = time();
					$result = $dictionary;
					$errors = [];
					break;
				}
			}

			$errors[] = $source . ': ' . $problem;
		}

		if ($errors)
			$meta['error'] = implode('; ', $errors);

		$this->writeMeta($lang, $meta);
		return $result;
	}

	/**
	 * One GET with a hard timeout.
	 *
	 * Uses curl where available: many hosters switch off allow_url_fopen, at
	 * least for the command line, and PHP streams cannot open urls then.
	 *
	 * @return array [status code, body|false, response headers, problem]
	 */
	private function request($url, $etag) {
		$headers = ['Accept: application/json', 'User-Agent: ' . $this->userAgent];
		if ($etag)
			$headers[] = 'If-None-Match: ' . $etag;

		if ($this->transport === 'curl' && function_exists('curl_init'))
			return $this->requestCurl($url, $headers);

		if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN))
			return [0, false, [], 'no http client: curl extension missing and allow_url_fopen is off'];

		return $this->requestStream($url, $headers);
	}

	private function requestCurl($url, array $headers) {
		$responseHeaders = [];
		$handle = curl_init($url);
		curl_setopt_array($handle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_ENCODING => '',
			CURLOPT_NOSIGNAL => true,
			CURLOPT_CONNECTTIMEOUT_MS => (int)($this->timeout * 1000),
			CURLOPT_TIMEOUT_MS => (int)($this->timeout * 1000),
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_HEADERFUNCTION => function ($handle, $line) use (&$responseHeaders) {
				// A redirect starts a new header block; keep the last one only.
				if (strpos($line, 'HTTP/') === 0)
					$responseHeaders = [];
				if (trim($line) !== '')
					$responseHeaders[] = trim($line);
				return strlen($line);
			},
		]);
		$body = curl_exec($handle);
		$code = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		$error = curl_error($handle);
		if (PHP_VERSION_ID < 80000)
			curl_close($handle);

		if ($body === false)
			return [0, false, [], $error ?: 'no response'];

		return [$code, $body, $responseHeaders, 'HTTP ' . $code];
	}

	private function requestStream($url, array $headers) {
		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'header' => implode("\r\n", $headers),
				'timeout' => $this->timeout,
				'ignore_errors' => true,
				'follow_location' => 1,
			],
		]);

		$body = @file_get_contents($url, false, $context);
		$responseHeaders = isset($http_response_header) ? $http_response_header : [];
		$code = self::statusCode($responseHeaders);

		$error = error_get_last();
		$problem = $code ? 'HTTP ' . $code : ($error ? $error['message'] : 'no response');

		return [$code, $body, $responseHeaders, $problem];
	}

	/**
	 * Start copy from the seed directory, for applications that must never be
	 * without texts (the Vinou API). Only used while there is no copy.
	 *
	 * @return array|null
	 */
	private function seed($lang) {
		if (!$this->seedDir)
			return null;

		$file = $this->seedDir . '/' . $lang . '.json';
		if (!is_file($file))
			return null;

		$dictionary = json_decode((string)@file_get_contents($file), true);
		if (self::validate($dictionary) || !$this->writeData($lang, $dictionary, 'seed'))
			return null;

		$meta = $this->readMeta($lang);
		$meta['source'] = 'seed';
		$meta['etag'] = null;
		$meta['fetched'] = time();
		$this->writeMeta($lang, $meta);
		return $dictionary;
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
	private function writeData($lang, array $dictionary, $source) {
		$file = $this->dataFile($lang);
		$code = "<?php\n// Generated from " . $source . ", do not edit.\nreturn "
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
