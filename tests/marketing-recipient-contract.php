<?php

// Standalone: php tests/marketing-recipient-contract.php
namespace CorsivoMail\Options {
	function get($key) { return false; } // Internal subscriptions disabled; external audience owns consent.
}
namespace CorsivoMail\Queue {
	function dispatch_action($hook, $error) { $GLOBALS['failure_event'] = $error; }
}
namespace CorsivoMail\Log {
	function record(...$args) { return true; }
}
namespace {
	define('ABSPATH', __DIR__);
	class WP_Error {
		public function __construct(private $code, private $message = '') {}
		public function get_error_code() { return $this->code; }
		public function add_data(...$args) {}
	}
	function is_wp_error($value) { return $value instanceof WP_Error; }
	function add_action(...$args) {}
	function add_filter(...$args) {}
	function apply_filters($hook, $value) { return $value; }
	function sanitize_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : ''; }
	function sanitize_key($value) { return $value; }
	function sanitize_text_field($value) { return $value; }
	function get_user_by(...$args) { return false; }
	function corsivo_newsletter_get_subscriber_by_email($email) {
		return ['status' => $email === 'consenting@example.invalid' ? 'confirmed' : 'unsubscribed'];
	}
	require dirname(__DIR__) . '/includes/newsletter/unsubscribe.php';
	require dirname(__DIR__) . '/includes/template/wp-mail-hook.php';
	$passes = 0;
	function check($condition, $message) {
		if (!$condition) { throw new RuntimeException($message); }
		$GLOBALS['passes']++;
	}
	$to = 'consenting@example.invalid';
	check(\CorsivoMail\Newsletter\can_receive_marketing($to), 'Confirmed external subscriber was rejected.');
	check(!\CorsivoMail\Newsletter\can_receive_marketing('revoked@example.invalid'), 'Revoked external consent was ignored.');
	$copies = [
		['Cc: revoked@example.invalid'], ['bCc: revoked@example.invalid'], ['Bcc' => 'revoked@example.invalid'],
		"Reply-To: service@example.invalid\r\nBcc: revoked@example.invalid", [' Bcc : revoked@example.invalid'],
		["Bcc\0: revoked@example.invalid"],
	];
	foreach ($copies as $headers) {
		check(!\CorsivoMail\Newsletter\can_receive_marketing($to, $headers), 'A Cc/Bcc recipient bypassed external consent.');
		$preflight = \CorsivoMail\Newsletter\marketing_unsubscribe_preflight($to, $headers);
		check(is_wp_error($preflight) && $preflight->get_error_code() === 'corsivo_mail_marketing_copies_unsupported', 'The transport preflight accepted Cc/Bcc with the internal module disabled.');
		$result = \CorsivoMail\Template\send_rendered($to, 'Subject', 'Body', '', $headers, 'marketing');
		check($result === true && !empty($GLOBALS['corsivo_mail_last_send_suppressed']), 'Rendered marketing mail was not suppressed before transport.');
	}
	$GLOBALS['corsivo_mail_message_type'] = 'marketing';
	check(\CorsivoMail\Newsletter\block_marketing_without_unsubscribe(null, ['to' => $to, 'headers' => $copies[0]]) === false, 'wp_mail allowed marketing copies added after rendering.');
	check(\CorsivoMail\Newsletter\block_marketing_without_unsubscribe(null, ['to' => $to, 'headers' => []]) === null, 'External marketing mail wrongly required internal unsubscribe tokens.');
	check(\CorsivoMail\Newsletter\block_marketing_without_unsubscribe(true, ['to' => $to, 'headers' => $copies[0]]) === true, 'A previous wp_mail short circuit was replaced.');
	$GLOBALS['corsivo_mail_message_type'] = 'transactional';
	check(\CorsivoMail\Newsletter\block_marketing_without_unsubscribe(null, ['to' => $to, 'headers' => $copies[0]]) === null, 'Transactional copies were blocked.');
	echo "PASS: {$passes} marketing recipient checks\n";
}
