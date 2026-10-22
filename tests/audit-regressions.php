<?php

namespace CorsivoMail\Options {
	function get($key) { return 0; }
}

namespace CorsivoMail\Accounts {
	function get_default() { return []; }
}

namespace CorsivoMail\Smtp {
	function with_account($account, $callback) { return $callback(); }
}

namespace CorsivoMail\Log {
	function audit(...$arguments) {}
}

namespace CorsivoMail\Queue {
	function runtime_ready() { return true; }
	function unserialize_recipient($recipient) { return $recipient; }
	function decode_payload($value) { return []; }
	function decode_body($value) { return $value; }
	function source_send_fence(...$arguments) { return ['source_guard_required' => false]; }
	function start_transport(...$arguments) { return true; }
	function mark_delivery_unknown(...$arguments) { $GLOBALS['delivery_status'] = 'unknown'; return 1; }
	function mark_failed(...$arguments) { $GLOBALS['delivery_status'] = 'retry'; return 1; }
	function mark_sent(...$arguments) { $GLOBALS['delivery_status'] = 'sent'; return 1; }
}

namespace {
	if (PHP_SAPI !== 'cli') { exit(1); }
	define('ABSPATH', dirname(__DIR__, 4) . '/');
	require ABSPATH . 'wp-includes/class-wp-error.php';
	require ABSPATH . 'wp-includes/plugin.php';
	require ABSPATH . 'wp-includes/PHPMailer/Exception.php';
	require ABSPATH . 'wp-includes/PHPMailer/SMTP.php';
	require ABSPATH . 'wp-includes/PHPMailer/PHPMailer.php';

	function is_wp_error($value) { return $value instanceof WP_Error; }
	function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
	function esc_html($value) { return esc_attr($value); }
	function sanitize_key($value) { return strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', $value)); }
	function get_bloginfo($key) { return ['version' => '7.1', 'name' => 'Site', 'language' => 'it', 'admin_email' => 'owner@example.test'][$key] ?? ''; }
	function get_option($key) { return 'Y-m-d'; }
	function home_url($path) { return 'https://example.test' . $path; }
	function date_i18n($format) { return date($format); }
	function wp_kses_post($value) { return strip_tags($value, '<p><b><table><tr><td>'); }
	function current_datetime() { return $GLOBALS['schedule_now']; }
	function wp_timezone() { return new DateTimeZone('Europe/Rome'); }

	class AuditSmtp extends \PHPMailer\PHPMailer\SMTP {
		public $accepted = [];
		public $data_calls = 0;
		public function connected() { return true; }
		public function mail($from) { return true; }
		public function recipient($address, $dsn = '') { return in_array($address, $this->accepted, true); }
		public function data($message) { $this->data_calls++; return true; }
		public function getError() { return ['error' => '', 'detail' => 'Rejected', 'smtp_code' => '550', 'smtp_code_ex' => '']; }
		public function getLastTransactionID() { return 'test-transaction'; }
		public function quit($close_on_error = true) { return true; }
		public function close() {}
	}

	function wp_mail($to, $subject, $body, $headers, ...$rest) {
		$mailer = $GLOBALS['test_mailer'];
		$mailer->clearAllRecipients();
		$mailer->Subject = $subject;
		$mailer->Body = $body;
		foreach ($to as $address) { $mailer->addAddress($address); }
		do_action('phpmailer_init', $mailer);
		try {
			$sent = $mailer->send();
			do_action('wp_mail_succeeded', ['headers' => $headers]);
			return $sent;
		} catch (\PHPMailer\PHPMailer\Exception $error) {
			do_action('wp_mail_failed', new WP_Error('wp_mail_failed', $error->getMessage()));
			return false;
		}
	}

	$assertions = 0;
	function audit_check($condition, $label) {
		if (!$condition) { throw new RuntimeException($label); }
		$GLOBALS['assertions']++;
	}

	require dirname(__DIR__) . '/includes/template/merge-tags.php';
	require dirname(__DIR__) . '/includes/template/compiler.php';
	require dirname(__DIR__) . '/includes/automation/schedule.php';
	require dirname(__DIR__) . '/includes/queue/worker.php';

	$content = str_repeat('{{content}}', 1000) . '{{admin_email}}';
	$document = \CorsivoMail\Template\compile_document($content, ['content' => $content]);
	audit_check(strlen($document) < strlen($content) + 3000, 'Body must not expand recursively.');
	audit_check(str_contains($document, '{{admin_email}}'), 'User body merge tags remain literal.');
	$merged = \CorsivoMail\Template\apply_merge_tags('{{name}} / {{content}}', ['name' => 'A & B', 'content' => '{{name}}']);
	audit_check($merged === 'A &amp; B / {{name}}', 'Template values expand exactly once.');
	audit_check(\CorsivoMail\Template\apply_merge_tags('{{name}}', ['name' => 'A & B'], 'text') === 'A & B', 'Subjects contain no HTML entities.');
	audit_check(\CorsivoMail\Template\apply_merge_tags('{{fields_html}}', ['fields_html' => '<table><tr><td>Value</td></tr></table>', '_html_keys' => ['fields_html']]) === '<table><tr><td>Value</td></tr></table>', 'Explicit HTML fields preserve safe markup.');
	audit_check(str_contains(\CorsivoMail\Template\apply_merge_tags('{{fields_html}}', ['fields_html' => '<b>Value</b>']), '&lt;b&gt;'), 'Ordinary fields remain escaped.');

	$config = ['schedule_freq' => 'monthly', 'schedule_day' => 31, 'schedule_time' => '09:00'];
	foreach (['2026-02-28', '2028-02-29', '2026-04-30', '2026-01-31'] as $date) {
		$GLOBALS['schedule_now'] = new DateTimeImmutable($date . ' 10:00', wp_timezone());
		audit_check(\CorsivoMail\Automation\is_due($config), 'Monthly end-of-month delivery: ' . $date);
	}
	$GLOBALS['schedule_now'] = new DateTimeImmutable('2026-02-27 10:00', wp_timezone());
	audit_check(!\CorsivoMail\Automation\is_due($config), 'Monthly delivery must not run early.');

	$mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
	$mailer->isSMTP();
	$mailer->SMTPAutoTLS = false;
	$mailer->setFrom('sender@example.test');
	$smtp = new AuditSmtp();
	$mailer->setSMTPInstance($smtp);
	$previous_callback_calls = 0;
	$callback = static function () use (&$previous_callback_calls) { $previous_callback_calls++; };
	$mailer->action_function = $callback;
	$GLOBALS['test_mailer'] = $mailer;
	$row = ['id' => 1, 'recipient' => ['valid@example.test', 'invalid@example.test'], 'account_id' => '', 'lock_token' => 'lock', 'attempts' => 1, 'max_attempts' => 3, 'subject' => 'Fixture', 'body' => 'Fixture body', 'headers' => '', 'attachments' => ''];
	$smtp->accepted = ['valid@example.test'];
	\CorsivoMail\Queue\send_row($row);
	audit_check($GLOBALS['delivery_status'] === 'unknown', 'Partially delivered SMTP message must not retry.');
	audit_check($smtp->data_calls === 1, 'Real PHPMailer sent DATA for the accepted recipient.');
	audit_check($mailer->action_function === $callback && $previous_callback_calls === 2, 'Existing delivery callback remains intact.');
	$smtp->accepted = [];
	\CorsivoMail\Queue\send_row($row);
	audit_check($GLOBALS['delivery_status'] === 'retry', 'All rejected recipients may retry.');
	$smtp->accepted = $row['recipient'];
	\CorsivoMail\Queue\send_row($row);
	audit_check($GLOBALS['delivery_status'] === 'sent', 'Complete delivery is marked sent.');
	echo "Mail audit regressions: {$assertions} assertions PASS\n";
}
