<?php
/**
 * Tests for the translate.vinou.de cache. No dependencies, PHP 7.2:
 *
 *   php tests/run.php
 *
 * Starts a fake service with the built-in web server and plays through the
 * cases the shops must survive: service reachable, unchanged, changed,
 * broken, down, hanging, cache directory not writable.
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
$baseUrl = 'http://127.0.0.1:' . $port;

function mode($mode) {
	global $state;
	file_put_contents($state . '/mode', $mode);
}
function hits() {
	global $state;
	return (int)@file_get_contents($state . '/hits');
}
function rewindChecked($lang, $seconds) {
	global $cacheDir;
	$file = $cacheDir . '/' . $lang . '.meta.json';
	$meta = json_decode(file_get_contents($file), true);
	$meta['checked'] -= $seconds;
	file_put_contents($file, json_encode($meta));
}
function yes(array $options = null) {
	Translation::useService($options);
	$translation = new Translation('de');
	return [$translation->get('de', 'yes'), $translation->getSources()['de']];
}
function rrmdir($dir) {
	foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file)
		is_dir($file) ? rrmdir($file) : unlink($file);
	@rmdir($dir);
}

mode('ok');
// Command string, proc_open() takes an array only from PHP 7.4 on.
$server = proc_open(
	'FAKE_STATE=' . escapeshellarg($state) . ' exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/server.php'),
	[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
	$pipes
);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++)
	usleep(100000);

$options = ['baseUrl' => $baseUrl, 'cacheDir' => $cacheDir, 'ttl' => 900, 'retryAfter' => 300, 'timeout' => 1, 'client' => 'test'];
$bundledYes = json_decode(file_get_contents(__DIR__ . '/../Resources/de.json'), true)['yes'];

echo "Without service\n";
check('bundled file as before', yes(null) === [$bundledYes, 'bundled']);

echo "Service reachable\n";
check('takes the service', yes($options) === ['Ja (Dienst)', 'service']);
check('one request', hits() === 1);
check('cache file written', is_file($cacheDir . '/de.php'));
check('sends client as user agent', strpos(file_get_contents($state . '/agent'), '(test)') !== false);
check('lookups built from service data', (new Translation('de'))->getGrapeType(1) !== false);

echo "Within ttl\n";
check('served from cache', yes($options) === ['Ja (Dienst)', 'service']);
check('no request', hits() === 1);

echo "Ttl over, unchanged\n";
rewindChecked('de', 1000);
check('still the copy', yes($options) === ['Ja (Dienst)', 'service']);
check('asked once more (304)', hits() === 2);

echo "Ttl over, changed\n";
mode('changed');
rewindChecked('de', 1000);
check('new text', yes($options) === ['Ja (geändert)', 'service']);

echo "Service answers with an error\n";
mode('error');
rewindChecked('de', 1000);
check('keeps the copy', yes($options) === ['Ja (geändert)', 'service']);
$status = (new Cache($options))->status(['de']);
check('status shows the error', $status['languages']['de']['error'] === 'HTTP 503');
$before = hits();
yes($options);
check('waits retryAfter before asking again', hits() === $before);

echo "Service answers with garbage\n";
foreach (['invalid', 'incomplete'] as $mode) {
	mode($mode);
	rewindChecked('de', 1000);
	check($mode . ': keeps the copy', yes($options) === ['Ja (geändert)', 'service']);
}

echo "Service down\n";
check('copy survives', yes(['baseUrl' => 'http://127.0.0.1:1'] + $options) === ['Ja (geändert)', 'service']);
rrmdir($cacheDir);
check('no copy: bundled file', yes(['baseUrl' => 'http://127.0.0.1:1'] + $options) === [$bundledYes, 'bundled']);

echo "Cache directory not writable\n";
$readonly = $state . '/readonly';
mkdir($readonly, 0555);
$before = hits();
mode('ok');
if (function_exists('posix_getuid') && posix_getuid() === 0)
	echo "  skip  running as root, permissions are not enforced\n";
else {
	check('bundled file', yes(['cacheDir' => $readonly . '/sub'] + $options) === [$bundledYes, 'bundled']);
	check('does not hammer the service', hits() === $before);
	check('status says not writable', (new Cache(['cacheDir' => $readonly . '/sub'] + $options))->status(['de'])['writable'] === false);
}
chmod($readonly, 0755);

echo "Path resolution\n";
check('getHierarchical is public', Translation::getHierarchical(['a' => ['b' => 'c']], 'a.b') === 'c');
check('unknown language: no request', (new Cache($options))->load('../x') === null);

echo "Service hangs\n";
mode('hang');
rrmdir($cacheDir);
$start = microtime(true);
$result = yes($options);
$took = microtime(true) - $start;
check('bundled file', $result === [$bundledYes, 'bundled']);
check(sprintf('gives up after the timeout (%.1fs)', $took), $took < 2.5);

proc_terminate($server);
rrmdir($state);

echo $failures ? "\n$failures FAILED\n" : "\nAll tests passed.\n";
exit($failures ? 1 : 0);
