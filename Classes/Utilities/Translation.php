<?php
namespace Vinou\Translations\Utilities;

use Vinou\Translations\Service\Cache;

/**
 * Translation
 *
 * Reads the dictionaries bundled with this package. After useService() it
 * reads the local copy of translate.vinou.de instead and keeps the bundled
 * files as fallback, see Service\Cache.
 */
class Translation {

	public $data = [];
	public $countryCode = 'de';
	public $llPath = null;
	public $extKey = 'vinou';

	private $dictionary = [];

	/**
	 * Where each loaded language came from: "service" or "bundled".
	 */
	private $sources = [];

	/**
	 * @var Cache|null shared by all instances, set once at bootstrap
	 */
	private static $service = null;

	/**
	 * Takes the translations from translate.vinou.de, see Cache::__construct()
	 * for the options. Call once at bootstrap; null switches back.
	 *
	 * @param array|null $options
	 */
	public static function useService($options) {
		self::$service = $options ? new Cache($options) : null;
	}

	/**
	 * @return Cache|null
	 */
	public static function getService() {
		return self::$service;
	}

	public function __construct($countryCode = null) {
		$this->llPath = __DIR__ . '/../../Resources/';
		if (!is_null($countryCode))
			$this->countryCode = $countryCode;
	}

	public function getRegion($id) {
		return $this->getValueByKey('regions', $id);
	}

	public function getType($type) {
		return $this->getValueByKey('winetypes', $type);
	}

	public function getTaste($id) {
		return $this->getValueByKey('tastes', $id);
	}

	public function getGrapeType($id) {
		return $this->getValueByKey('grapetypes', $id);
	}

	public function getValueByKey($key, $id) {
		$this->loadCountryCode($this->countryCode);
		return isset($this->data[$key][$id]) ? $this->data[$key][$id] : false;
	}

	// TODO switch $countryCode and $selector param order to match implementation in angular.
	public function get($countryCode = null, $selector = null, $args = null) {
		if (is_null($countryCode))
			$countryCode = $this->countryCode;
		$this->loadCountryCode($countryCode);
		$result = $this->dictionary[$countryCode];
		if (!is_null($selector)) {
			$result = self::getHierarchical($result, $selector);
			// Handle parameterized translations.
			if ($result && $args && is_string($result) && is_array($args)) {
				$result = preg_replace_callback('/\{([a-z][a-z0-9]*(?:\.[a-z][a-z0-9]*)*)\}/i', function($m) use ($args) {
					return self::getHierarchical($args, $m[1]);
				}, $result);
			}
		}
		return $result;
	}

	/**
	 *
	 * localize wine
	 *
	 * @param array $wine
	 * @return array
	 */
	public function localizeWine($wine = null) {

		if (isset($wine['language']) && $wine['language'] != $this->countryCode)
			$this->loadCountryCode($wine['language'], true);
		else
			$this->loadCountryCode($this->countryCode);

		foreach ($wine as $property => $value) {
			switch ($property) {
				case 'grapetypeIds':
					if (!empty($value)) {
						$grapetypes = [];
						foreach ($value as $id) {
							$grapetype = $this->getGrapeType($id);
							if ($grapetype !== false)
								$grapetypes[$id] = $grapetype;
						}
						$wine['grapetypes'] = $grapetypes;
					}
					break;
				case 'type':
					$value = $this->getType($value);
					if ($value !== false)
						$wine[$property] = $value;
					break;
				case 'tastes_id':
					$value = $this->getTaste($value);
					if ($value !== false)
						$wine[$property] = $value;
					break;
				case 'region':
					$value = $this->getRegion($value);
					if ($value !== false)
						$wine[$property] = $value;
					break;
				default:
					$wine[$property] = $value;
					break;
			}
		}
		return $wine;
	}

	/**
	 * Origin of the loaded languages, e.g. ['de' => 'service'].
	 *
	 * @return array
	 */
	public function getSources() {
		return $this->sources;
	}

	protected function loadCountryCode($code, $setDefault = false) {
		if (!isset($this->dictionary[$code])) {
			$dictionary = self::$service ? self::$service->load($code) : null;
			$source = 'service';
			if (!$dictionary) {
				$dictionary = json_decode(file_get_contents($this->llPath . $code . '.json'), true);
				$source = 'bundled';
			}
			if (!$dictionary)
				return false;

			$this->dictionary[$code] = $dictionary;
			$this->sources[$code] = $source;

			// Initialize lookups.
			if (($code == $this->countryCode) || $setDefault) {
				$this->data['regions'] = $dictionary['wineregions'];
				$this->data['winetypes'] = $dictionary['winetypes'];
				$this->data['tastes'] = $dictionary['tastes'];

				$grapetypes = [];
				foreach ($dictionary['grapetypes'] as $id => $grapetype) {
					$grapetypes[$id] = $grapetype['name'];
				}
				$this->data['grapetypes'] = $grapetypes;
			}
		}
		if ($setDefault)
			$this->countryCode = $code;

		return true;
	}

	/**
	 * @see Vinou Office services.helper.Localization::getHierarchical().
	 *
	 * Public so translate.vinou.de resolves paths with exactly this code.
	 */
	public static function getHierarchical(/*array*/ $o, $key) {
		$dict = $o;
		$keys = is_array($key) ? $key : explode('.', $key);
		$i = 0;
		$l = count($keys);
		while ($dict && $i < $l)
			$dict = $dict[$keys[$i++]] ?? null;

		// Fallback for keys containing dots.
		if (!$dict && !is_array($key)) {
			$dict = $o;
			while ($dict) {
				// Break on full match.
				$s = $dict[$key] ?? null;
				if ($s != null) {
					$dict = $s;
					break;
				}
				// Break if no further dots can be found.
				$pos = strpos($key, '.');
				if ($pos === false)
					$dict = null;
				else {
					$pre = substr($key, 0, $pos);
					$key = substr($key, $pos + 1);
					$dict = $dict[$pre] ?? null;
				}
			}
		}
		return $dict;
	}

}