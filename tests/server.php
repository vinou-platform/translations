<?php
/**
 * Fake translate.vinou.de for tests/run.php, started with php -S.
 *
 * The test writes the wanted behaviour to <state>/mode and counts the
 * requests in <state>/hits. Modes: ok, changed, invalid, incomplete, error, hang.
 */
$state = getenv('FAKE_STATE');
$mode = trim((string)@file_get_contents($state . '/mode'));
file_put_contents($state . '/hits', ((int)@file_get_contents($state . '/hits')) + 1);
file_put_contents($state . '/agent', isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');

$dictionary = json_decode(file_get_contents(__DIR__ . '/../Resources/de.json'), true);
$dictionary['yes'] = $mode === 'changed' ? 'Ja (geändert)' : 'Ja (Dienst)';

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
$etag = '"' . md5($body) . '"';
header('ETag: ' . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
	http_response_code(304);
	return;
}
header('Content-Type: application/json; charset=utf-8');
echo $body;
