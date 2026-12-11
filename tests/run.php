<?php
/**
 * Tests for the local copy of the translations. No dependencies:
 *
 *   php tests/run.php
 *
 * Starts a fake server that plays both sources (translation service and Vinou
 * API) and runs the cases an installation must survive: first source
 * reachable, unchanged, changed, broken, down, hanging, second source taking
 * over, no source at all, seed directory, cache directory not writable.
 */
require __DIR__ . '/../Classes/Service/Cache.php';
require __DIR__ . '/../Classes/Utilities/Translation.php';

use Vinou\Translations\Service\Cache;
use Vinou\Translations\Utilities\Translation;

$failures = 0;
function check($label, $condition) {
	global $failures;
	echo ($condition ? '  ok    ' : '  FAIL  ') . $label . "\n";
	if (!$condition)
		$failures++;
}

$state = sys_get_temp_dir() . '/vinou-translations-test-' . getmypid();
$cacheDir = $state . '/cache';
@mkdir($state, 0777, true);
$port = 18000 + getmypid() % 1000;
$a = 'http://127.0.0.1:' . $port . '/a';
$b = 'http://127.0.0.1:' . $port . '/b';
$dead = 'http://127.0.0.1:1';

function mode($source, $mode) {
	global $state;
	file_put_contents($state . '/mode-' . $source, $mode);
}
function hits($source) {
	global $state;
	return (int)@file_get_contents($state . '/hits-' . $source);
}
function rewindChecked($lang, $seconds) {
	global $cacheDir;
	$file = $cacheDir . '/' . $lang . '.meta.json';
	$meta = json_decode(file_get_contents($file), true);
	$meta['checked'] -= $seconds;
	file_put_contents($file, json_encode($meta));
}
/** @return array [text of "yes", origin of the dictionary] */
function yes(array $options = null) {
	Translation::useService($options);
	$translation = new Translation('de');
	$text = $translation->get('de', 'yes');
	$sources = $translation->getSources();
	return [$text, isset($sources['de']) ? $sources['de'] : null];
}
function rrmdir($dir) {
	foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file)
		is_dir($file) ? rrmdir($file) : unlink($file);
	@rmdir($dir);
}

mode('a', 'ok');
mode('b', 'ok');
$server = proc_open(
	// Several workers, a hanging source must not block the other one.
	'PHP_CLI_SERVER_WORKERS=4 FAKE_STATE=' . escapeshellarg($state) . ' exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/server.php'),
	[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
	$pipes
);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++)
	usleep(100000);

// Both transports must pass: TRANSPORT=stream php tests/run.php
$transport = getenv('TRANSPORT') ?: 'curl';
echo 'Transport: ' . $transport . "\n";
$options = ['transport' => $transport, 'sources' => [$a, $b], 'cacheDir' => $cacheDir, 'ttl' => 900, 'retryAfter' => 300, 'retryWithoutCopy' => 30, 'timeout' => 1, 'client' => 'test'];

echo "Not configured\n";
$translation = (function () { Translation::useService(null); return new Translation('de'); })();
check('text is null, no error', $translation->get('de', 'yes') === null);
check('lookups are false', $translation->getGrapeType(1) === false);
check('localizeWine survives', is_array($translation->localizeWine(['grapetypeIds' => [1], 'type' => 'red'])));

echo "First source reachable\n";
check('takes the first source', yes($options) === ['Ja (Dienst)', $a]);
check('one request, second source not asked', hits('a') === 1 && hits('b') === 0);
check('copy written', is_file($cacheDir . '/de.php'));
check('sends client as user agent', strpos(file_get_contents($state . '/agent'), '(test)') !== false);
check('lookups built from the copy', (new Translation('de'))->getGrapeType(1) === 'Riesling');
check('parameters are replaced', (new Translation('de'))->get('de', 'wine.hint', ['wine' => ['name' => 'X']]) === 'Wein X');

echo "Within ttl\n";
check('served from the copy', yes($options) === ['Ja (Dienst)', $a]);
check('no request', hits('a') === 1);

echo "Ttl over, unchanged\n";
rewindChecked('de', 1000);
check('still the copy', yes($options) === ['Ja (Dienst)', $a]);
check('asked once more (304), second source not asked', hits('a') === 2 && hits('b') === 0);

echo "Ttl over, changed\n";
mode('a', 'changed');
rewindChecked('de', 1000);
check('new text', yes($options) === ['Ja (geändert)', $a]);

echo "First source fails, second takes over\n";
foreach (['error', 'invalid', 'incomplete'] as $mode) {
	mode('a', $mode);
	rewindChecked('de', 1000);
	check($mode . ': text of the second source', yes($options) === ['Ja (API)', $b]);
}
$status = (new Cache($options))->status(['de']);
check('no error reported when a source delivered', $status['languages']['de']['error'] === null);
check('status names the source', $status['languages']['de']['source'] === $b);

echo "First source back\n";
mode('a', 'ok');
rewindChecked('de', 1000);
check('first source wins again', yes($options) === ['Ja (Dienst)', $a]);

echo "All sources fail\n";
mode('a', 'error');
mode('b', 'error');
rewindChecked('de', 1000);
check('keeps the copy', yes($options) === ['Ja (Dienst)', $a]);
$status = (new Cache($options))->status(['de']);
check('status lists both errors', substr_count((string)$status['languages']['de']['error'], 'HTTP 503') === 2);
$before = hits('a');
yes($options);
check('waits retryAfter before asking again', hits('a') === $before);
check('copy survives dead sources', yes(['sources' => [$dead]] + $options) === ['Ja (Dienst)', $a]);

echo "No copy and no source\n";
rrmdir($cacheDir);
check('text is null, no error', yes($options) === [null, null]);
$before = hits('a');
yes($options);
check('does not ask on every request', hits('a') === $before);
rewindChecked('de', 31);
mode('b', 'ok');
check('asks again after retryWithoutCopy', yes($options) === ['Ja (API)', $b]);

echo "Seed directory\n";
rrmdir($cacheDir);
mode('b', 'error');
$seeded = ['seedDir' => __DIR__ . '/fixtures'] + $options;
check('start copy from the seed', yes($seeded) === ['Ja', 'seed']);
mode('a', 'ok');
rewindChecked('de', 1000);
check('replaced by the first source', yes($seeded) === ['Ja (Dienst)', $a]);
mode('a', 'error');
rewindChecked('de', 1000);
check('seed never overwrites a copy', yes($seeded) === ['Ja (Dienst)', $a]);

echo "Forced fetch (deployment)\n";
mode('a', 'changed');
$data = (new Cache($options))->load('de', true);
check('ignores the ttl', $data['yes'] === 'Ja (geändert)');

echo "Options\n";
check('baseUrl still accepted', yes(['baseUrl' => $a, 'sources' => null] + $options)[0] === 'Ja (geändert)');
$thrown = false;
try { new Cache(['cacheDir' => $cacheDir]); } catch (\InvalidArgumentException $e) { $thrown = true; }
check('no source is a configuration error', $thrown);

echo "Cache directory not writable\n";
$readonly = $state . '/readonly';
mkdir($readonly, 0555);
$before = hits('a');
mode('a', 'ok');
if (function_exists('posix_getuid') && posix_getuid() === 0)
	echo "  skip  running as root, permissions are not enforced\n";
else {
	check('text is null, no error', yes(['cacheDir' => $readonly . '/sub'] + $options) === [null, null]);
	check('does not hammer the sources', hits('a') === $before);
	check('status says not writable', (new Cache(['cacheDir' => $readonly . '/sub'] + $options))->status(['de'])['writable'] === false);
}
chmod($readonly, 0755);

echo "Path resolution\n";
check('getHierarchical is public', Translation::getHierarchical(['a' => ['b' => 'c']], 'a.b') === 'c');
check('unknown language: no request', (new Cache($options))->load('../x') === null);

echo "Source hangs\n";
mode('a', 'hang');
mode('b', 'ok');
rrmdir($cacheDir);
$start = microtime(true);
$result = yes($options);
$took = microtime(true) - $start;
check('second source after the timeout', $result === ['Ja (API)', $b]);
check(sprintf('gives up after the timeout (%.1fs)', $took), $took < 2.5);

proc_terminate($server);
rrmdir($state);

echo $failures ? "\n$failures FAILED\n" : "\nAll tests passed.\n";
exit($failures ? 1 : 0);
