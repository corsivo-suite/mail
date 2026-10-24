<?php

// Standalone regressions: no WordPress, IMAP server or outbound email required.
define('ABSPATH', __DIR__);
define('MB_IN_BYTES', 1024 * 1024);

function add_action() {}
function apply_filters($hook, $value) { return $value; }
function sanitize_file_name($value) { return $value; }

require dirname(__DIR__) . '/includes/imap/client.php';
require dirname(__DIR__) . '/includes/imap/inbox.php';
require dirname(__DIR__) . '/includes/imap/sync.php';
require dirname(__DIR__) . '/includes/imap/schema.php';

$checks = 0;
function corsivo_mail_imap_check($condition, $message) {
	global $checks;
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$checks++;
}

function corsivo_mail_imap_throws($callback, $message) {
	try {
		$callback();
	} catch (RuntimeException | InvalidArgumentException $error) {
		corsivo_mail_imap_check(true, $message);
		return;
	}
	corsivo_mail_imap_check(false, $message);
}

$client = new \CorsivoMail\Imap\Client();
$parse = new ReflectionMethod($client, 'parse_fetch');
$parse->setAccessible(true);
$first = "Subject: First\r\nX-Untrusted: UID 999 FLAGS (\\Deleted)\r\n\r\n* 25 FETCH (UID 888)\r\n";
$second = "Subject: Second\r\n\r\n";
$response = "* 1 FETCH (FLAGS (\\Seen))\r\n"
	. '* 2 FETCH (BODY[HEADER.FIELDS (SUBJECT)] {' . strlen($first) . "}\r\n" . $first . " UID 41 FLAGS (\\Seen))\r\n"
	. '* 3 FETCH (UID 42 BODY[HEADER.FIELDS (SUBJECT)] {' . strlen($second) . "}\r\n" . $second . ")\r\n"
	. "* 4 FETCH (UID 43 FLAGS (\\Answered))\r\nA0001 OK FETCH done\r\n";
$messages = $parse->invoke($client, $response);
corsivo_mail_imap_check(array_keys($messages) === [41, 42, 43], 'FETCH must not read UIDs from literals or adjacent responses.');
corsivo_mail_imap_check($messages[41]['raw'] === $first, 'FETCH must preserve the complete literal.');
corsivo_mail_imap_check($messages[42]['raw'] === $second && $messages[42]['flags'] === [], 'Missing FLAGS must not be taken from the next message.');
corsivo_mail_imap_check($messages[43]['has_literal'] === false, 'Unsolicited flag updates are not message bodies.');
corsivo_mail_imap_throws(fn() => $parse->invoke($client, "* 1 FETCH (UID 1 BODY[] {20}\r\nshort"), 'Truncated literals must fail.');
corsivo_mail_imap_throws(fn() => $parse->invoke($client, "* 1 FETCH (UID 1 FLAGS (\\Seen)\r\n"), 'Truncated FETCH records must fail.');
$quote = new ReflectionMethod($client, 'quote');
$quote->setAccessible(true);
corsivo_mail_imap_throws(fn() => $quote->invoke($client, "password\r\nA999 LOGOUT"), 'Credentials must not inject IMAP commands.');
corsivo_mail_imap_check($quote->invoke($client, 'quoted"\\secret') === '"quoted\\"\\\\secret"', 'Valid quote and backslash escaping must be preserved.');

class CorsivoMailImapFixtureStream {
	public $context;
	public static $response = '';
	public static $written = '';
	private $position = 0;
	public function stream_open($path, $mode, $options, &$opened_path) { return true; }
	public function stream_read($count) {
		$chunk = substr(self::$response, $this->position, $count);
		$this->position += strlen($chunk);
		return $chunk;
	}
	public function stream_write($data) {
		$chunk = substr($data, 0, 3);
		self::$written .= $chunk;
		return strlen($chunk);
	}
	public function stream_eof() { return $this->position >= strlen(self::$response); }
	public function stream_stat() { return []; }
}
stream_wrapper_register('corsivoimapfixture', CorsivoMailImapFixtureStream::class);
$socket = new ReflectionProperty($client, 'socket');
$socket->setAccessible(true);
$stream = fopen('corsivoimapfixture://body', 'r+');
$socket->setValue($client, $stream);
CorsivoMailImapFixtureStream::$response = "* 1 FETCH (UID 10 FLAGS (\\Seen))\r\n* 2 FETCH (UID 42 BODY[] {" . strlen($second) . "}\r\n" . $second . ")\r\nA0001 OK FETCH done\r\n";
corsivo_mail_imap_check($client->fetch_body(42) === $second, 'Body fetching must ignore unrelated flag updates.');
corsivo_mail_imap_check(CorsivoMailImapFixtureStream::$written === "A0001 UID FETCH 42 (UID BODY.PEEK[])\r\n", 'Partial writes must transmit the complete command.');
fclose($stream);
$stream = fopen('corsivoimapfixture://missing', 'r+');
$socket->setValue($client, $stream);
CorsivoMailImapFixtureStream::$response = "* 1 FETCH (UID 10 FLAGS (\\Seen))\r\nA0002 OK no messages\r\n";
corsivo_mail_imap_throws(fn() => $client->fetch_body(42), 'An expunged UID must not return a different message.');
fclose($stream);
$socket->setValue($client, null);

$read = new ReflectionMethod($client, 'read_response');
$read->setAccessible(true);
$maximum = new ReflectionProperty($client, 'max_response_bytes');
$maximum->setAccessible(true);
$maximum->setValue($client, 64);
$stream = fopen('php://temp', 'r+');
fwrite($stream, '* OK ' . str_repeat('x', 200) . "\r\n");
rewind($stream);
$socket->setValue($client, $stream);
corsivo_mail_imap_throws(fn() => $read->invoke($client), 'Oversized response lines must fail within the byte limit.');
corsivo_mail_imap_check(ftell($stream) === 64, 'The response size limit must apply before a complete oversized line is read.');
fclose($stream);
$socket->setValue($client, null);

$binary = "\x00first\r\nsecond\r\n--part-but-not-a-delimiter\r\n\xfflast\r\n";
$plain = 'Literal text --part stays in the body.';
$raw = "Content-Type: multipart/mixed; boundary=\"part\"\r\n\r\nIgnored preamble\r\n"
	. "--part\r\nContent-Type: text/plain\r\n\r\n" . $plain . "\r\n"
	. "--part\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=\"bytes.bin\"\r\nContent-Transfer-Encoding: binary\r\n\r\n" . $binary . "\r\n"
	. "--part\r\nContent-Type: text/plain; name=\"notes.txt\"\r\nContent-Disposition: inline; filename=\"notes.txt\"\r\n\r\nAttached text\r\n"
	. "--part--\r\nIgnored epilogue";
$result = ['html' => '', 'text' => '', 'attachments' => []];
\CorsivoMail\Imap\parse_part($raw, $result);
corsivo_mail_imap_check($result['text'] === $plain, 'Boundary text and preamble must not replace the actual body.');
corsivo_mail_imap_check(count($result['attachments']) === 2, 'Named text parts must be downloadable attachments.');
corsivo_mail_imap_check($result['attachments'][0]['data'] === $binary, 'Binary attachment bytes, including CRLF, must survive MIME parsing.');
corsivo_mail_imap_check($result['attachments'][0]['size'] === strlen($binary), 'Attachment size must match the original bytes.');
corsivo_mail_imap_check($result['attachments'][1]['data'] === 'Attached text', 'The final attachment must end before the closing delimiter.');

$nested = "Content-Type: multipart/mixed; boundary=outer\r\n\r\n--outer\r\n"
	. "Content-Type: multipart/alternative; boundary=inner\r\n\r\n--inner\r\nContent-Type: text/plain\r\n\r\nPlain\r\n"
	. "--inner\r\nContent-Type: text/html\r\n\r\n<p>HTML</p>\r\n--inner--\r\n--outer--\r\n";
$result = ['html' => '', 'text' => '', 'attachments' => []];
\CorsivoMail\Imap\parse_part($nested, $result);
corsivo_mail_imap_check($result['text'] === 'Plain' && $result['html'] === '<p>HTML</p>', 'Nested MIME boundaries must preserve both alternatives.');

corsivo_mail_imap_check(\CorsivoMail\Imap\sync_batch_uids(range(1, 200), 0, 80) === range(121, 200), 'Initial synchronization must keep recent messages.');
corsivo_mail_imap_check(\CorsivoMail\Imap\sync_batch_uids(range(200, 400), 200, 80) === range(201, 280), 'Incremental synchronization must not skip backlog beyond the batch size.');
corsivo_mail_imap_check(\CorsivoMail\Imap\sync_batch_uids([400, 399], 400, 80) === [], 'UID n:* may return the highest older UID and must not resync it.');
corsivo_mail_imap_check(\CorsivoMail\Imap\sync_batch_uids([205, 202, 201, 202, 204, 203], 200, 2) === [201, 202], 'Batch UIDs must be sorted and unique before advancing the cursor.');

$wpdb = new class {
	public $prefix = 'test_';
	public $validity = 100;
	public function prepare($sql, ...$args) { return $sql; }
	public function get_var($sql) { return $this->validity; }
};
\CorsivoMail\Imap\assert_message_identity('account', 1, 100, 100);
\CorsivoMail\Imap\assert_message_identity('account', 1, 100);
corsivo_mail_imap_check(true, 'Current and legacy clients may access the matching mailbox identity.');
corsivo_mail_imap_throws(fn() => \CorsivoMail\Imap\assert_message_identity('account', 1, 101, 100), 'A server UIDVALIDITY reset must block stale cached UIDs.');
corsivo_mail_imap_throws(fn() => \CorsivoMail\Imap\assert_message_identity('account', 1, 100, 99), 'A stale browser must not operate on reused UIDs after synchronization.');
$wpdb->validity = null;
corsivo_mail_imap_throws(fn() => \CorsivoMail\Imap\assert_message_identity('account', 1, 100), 'An absent cached message must fail closed.');

echo "IMAP protocol: {$checks} checks passed.\n";
