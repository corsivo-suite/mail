<?php

define('ABSPATH', __DIR__ . '/');
define('MB_IN_BYTES', 1048576);

function apply_filters($name, $value) { return $value; }

require dirname(__DIR__) . '/includes/imap/client.php';

$client = new CorsivoMail\Imap\Client();
$parse = new ReflectionMethod($client, 'parse_fetch');
$parse->setAccessible(true);
$assertions = 0;

function assert_imap_parser($condition, $message) {
	global $assertions;
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$assertions++;
}

$headers = "Subject: UID 900 FLAGS (\\Deleted) INTERNALDATE \"forged\"\r\nFrom: sender@example.test\r\n\r\n";
$response = '* 1 FETCH (BODY[HEADER.FIELDS (FROM SUBJECT)] {' . strlen($headers) . "}\r\n"
	. $headers . " UID 5 FLAGS (\\Seen) INTERNALDATE \"22-Oct-2026 12:00:00 +0000\")\r\nA0001 OK completed\r\n";
$messages = $parse->invoke($client, $response);
assert_imap_parser(array_keys($messages) === [5], 'UID is read from FETCH metadata rather than sender-controlled header text.');
assert_imap_parser($messages[5]['flags'] === ['\\Seen'], 'Sender-controlled text cannot replace server flags.');
assert_imap_parser($messages[5]['internaldate'] === '22-Oct-2026 12:00:00 +0000', 'Internal date is read outside the literal.');
assert_imap_parser($messages[5]['raw'] === $headers, 'The full literal remains intact.');

$second = "Subject: second\r\n\r\n";
$response = "* 1 FETCH (UID 5 FLAGS (\\Seen))\r\n"
	. '* 2 FETCH (UID 6 FLAGS () INTERNALDATE "22-Oct-2026 13:00:00 +0000" BODY[HEADER] {' . strlen($second) . "}\r\n"
	. $second . ")\r\nA0002 OK completed\r\n";
$messages = $parse->invoke($client, $response);
assert_imap_parser(array_keys($messages) === [5, 6] && $messages[5]['has_literal'] === false && $messages[5]['raw'] === '', 'A flag-only unsolicited FETCH cannot steal the next message literal.');
assert_imap_parser(array_keys(array_filter($messages, static fn($message) => $message['has_literal'])) === [6], 'Only a FETCH record with a literal is eligible for message content.');
assert_imap_parser($messages[6]['raw'] === $second, 'A conventional metadata-first FETCH still parses correctly.');

$body = "Subject: body\r\n\r\n* 8 FETCH (UID 999 BODY[] {4}\r\nfake)\r\n";
$response = '* 1 FETCH (UID 5 BODY[] {' . strlen($body) . "}\r\n" . $body . ")\r\n"
	. '* 2 FETCH (BODY[] {' . strlen($second) . "}\r\n" . $second . " UID 6)\r\nA0003 OK completed\r\n";
$messages = $parse->invoke($client, $response);
assert_imap_parser(array_keys($messages) === [5, 6], 'FETCH-like text inside a literal never creates another indexed message.');
assert_imap_parser($messages[5]['raw'] === $body && $messages[6]['raw'] === $second, 'Adjacent message literals remain separate.');

echo "Corsivo Mail IMAP FETCH parser: {$assertions} assertions PASS\n";
