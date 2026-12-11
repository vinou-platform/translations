<?php
/**
 * Fake source for tests/run.php, started with php -S. Plays two sources:
 * /a/<lang> (the translation service) and /b/<lang> (the Vinou API).
 *
 * The test writes the wanted behaviour to <state>/mode-a and mode-b and counts
 * the requests in <state>/hits-a and hits-b. Modes: ok, changed, invalid,
 * incomplete, error, hang. Source b sends no ETag, like the Vinou API.
 */
$state = getenv('FAKE_STATE');
$source = strpos($_SERVER['REQUEST_URI'], '/b/') === 0 ? 'b' : 'a';
$mode = trim((string)@file_get_contents($state . '/mode-' . $source));
file_put_contents($state . '/hits-' . $source, ((int)@file_get_contents($state . '/hits-' . $source)) + 1);
file_put_contents($state . '/agent', isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');

$dictionary = json_decode(file_get_contents(__DIR__ . '/fixtures/de.json'), true);
$dictionary['yes'] = $source === 'b' ? 'Ja (API)' : ($mode === 'changed' ? 'Ja (geändert)' : 'Ja (Dienst)');

switch ($mode) {
	case 'hang':
		sleep(5);
		break;
	case 'error':
		http_response_code(503);
		echo '{"error":"maintenance"}';
		return;
	case 'invalid':
		echo '<html>Bad Gateway</html>';
		return;
	case 'incomplete':
		unset($dictionary['grapetypes']);
		break;
}

$body = json_encode($dictionary);
if ($source === 'a') {
	$etag = '"' . md5($body) . '"';
	header('ETag: ' . $etag);
	if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
		http_response_code(304);
		return;
	}
}
header('Content-Type: application/json; charset=utf-8');
echo $body;
