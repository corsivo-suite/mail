<?php

// Standalone: php tests/queue-input-contract.php
namespace CorsivoMail\Options {
	function get($key) {
		return ['use_queue' => true, 'wrap_wp_mail' => false, 'queue_max_retries' => 3][$key] ?? false;
	}
}

namespace CorsivoMail\Accounts {
	function get_default() { return null; }
	function get($id) { return null; }
}

namespace CorsivoMail\Smtp {
	function current_account() { return null; }
}

namespace CorsivoMail\Queue {
	function runtime_ready() { return true; }
	function table_name() { return 'fixture_queue'; }
	function guarded_source_types() { return ['fixture-guarded']; }
}

namespace {
	define('ABSPATH', __DIR__);
	class WP_Error {
		public function __construct(private $code, private $message = '') {}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}
	function is_wp_error($value) { return $value instanceof WP_Error; }
	function add_filter(...$args) {}
	function apply_filters($hook, $value) { return $value; }
	function sanitize_text_field($value) { return trim((string) $value); }
	function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', $value)); }
	function wp_timezone() { return new DateTimeZone('Europe/Rome'); }
	function current_time($format) { return '2026-10-25 12:00:00'; }
	function wp_json_encode($value) { return json_encode($value); }

	$wpdb = new class {
		public $insert_id = 0;
		public $rows = [];
		public function insert($table, $row) {
			$this->rows[++$this->insert_id] = $row;
			return 1;
		}
	};
	require dirname(__DIR__) . '/includes/queue/queue.php';
	require dirname(__DIR__) . '/includes/template/wp-mail-hook.php';
	$passes = 0;
	function check($condition, $message) {
		if (!$condition) {
			throw new RuntimeException($message);
		}
		$GLOBALS['passes']++;
	}

	// Exercise the actual wp_mail filters with wrapping disabled: Core passes
	// the empty default headers as a string, not an array, at this point.
	$atts = \CorsivoMail\Template\prepare_mail([
		'to' => 'fixture@example.invalid', 'subject' => 'Fixture', 'message' => 'Body',
		'headers' => '', 'attachments' => [], 'embeds' => [],
	]);
	check(\CorsivoMail\Template\maybe_enqueue(null, $atts) === true, 'Default wp_mail arguments were rejected.');
	$row = $wpdb->rows[$wpdb->insert_id];
	check(\CorsivoMail\Queue\decode_payload($row['headers']) === [], 'Empty string headers did not round trip as an array.');
	check($row['body'] === 'Body', 'The plain message was changed.');

	$header_lines = ['Reply-To: reply@example.invalid', 'X-Custom: Value'];
	foreach (["\r\n", "\n", "\r"] as $separator) {
		$id = \CorsivoMail\Queue\enqueue(['headers' => implode($separator, $header_lines)]);
		check(is_int($id) && \CorsivoMail\Queue\decode_payload($wpdb->rows[$id]['headers']) === $header_lines, 'String header line separators were not preserved.');
	}
	$headers = ['Reply-To' => 'reply@example.invalid', 'X-Custom' => 'Value'];
	$id = \CorsivoMail\Queue\enqueue(['headers' => $headers, 'attachments' => "/tmp/a.txt\n/tmp/b.txt", 'embeds' => '']);
	check(\CorsivoMail\Queue\decode_payload($wpdb->rows[$id]['headers']) === $headers, 'Associative headers changed.');
	check(\CorsivoMail\Queue\decode_payload($wpdb->rows[$id]['attachments']) === ['/tmp/a.txt', '/tmp/b.txt'], 'String attachment paths failed to round trip.');
	check(\CorsivoMail\Queue\decode_payload($wpdb->rows[$id]['embeds']) === [], 'Empty embeds failed to round trip.');
	foreach (['headers', 'attachments', 'embeds'] as $field) {
		foreach ([42, new stdClass(), [['nested' => 'invalid']]] as $invalid) {
			$before = $wpdb->insert_id;
			$result = \CorsivoMail\Queue\enqueue([$field => $invalid]);
			check(is_wp_error($result) && $wpdb->insert_id === $before, 'An invalid payload reached storage: ' . $field);
		}
	}
	$guarded = ['source_type' => 'fixture-guarded', 'source_guard_required' => true];
	foreach (['', '2026-10-26 12:00:00', '2026-11-02 11:59:59'] as $retain_until) {
		$before = $wpdb->insert_id;
		$result = \CorsivoMail\Queue\enqueue($guarded + ['retain_until' => $retain_until]);
		check(is_wp_error($result) && $result->get_error_code() === 'corsivo_mail_queue_source_policy_invalid' && $wpdb->insert_id === $before, 'Insufficient source retention poisoned storage.');
	}
	$result = \CorsivoMail\Queue\enqueue($guarded + ['retain_until' => '2026-11-02 12:00:00']);
	check(is_int($result), 'The exact eight-day retention boundary was rejected.');
	echo "PASS: {$passes} queue input checks\n";
}
