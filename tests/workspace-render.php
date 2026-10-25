<?php
namespace CorsivoMail\Options {
	function all() {
		return array_fill_keys(['default_wrapper_id', 'disable_sending', 'wrap_wp_mail', 'use_queue', 'queue_batch_size', 'queue_max_retries', 'queue_sleep_ms', 'queue_lock_minutes', 'queue_cleanup_days', 'log_retention_days'], 3);
	}
}
namespace CorsivoMail\Template {
	const TEMPLATE_TYPE = 'corsivo_mail_layout';
	const FOOTER_TYPE = 'corsivo_mail_footer';
	function template_options() { return []; }
}
namespace CorsivoMail\Queue {
	function cron_endpoint_key() { return 'fixture'; }
}
namespace {
	define('ABSPATH', __DIR__ . '/');
	function add_action() {}
	function sanitize_key($value) { return $value; }
	function admin_url($value) { return 'https://example.test/wp-admin/' . $value; }
	function home_url($value) { return 'https://example.test' . $value; }
	function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
	function esc_attr($value) { return esc_html($value); }
	function esc_url($value) { return esc_html($value); }
	function checked($value, $expected = true) { if ($value == $expected) echo ' checked'; }
	function selected($value, $expected = true) { if ($value == $expected) echo ' selected'; }
	function wp_nonce_field() { echo '<input type="hidden" name="_wpnonce" value="fixture">'; }
	function submit_button($label) { echo '<button type="submit">' . esc_html($label) . '</button>'; }
	require dirname(__DIR__) . '/includes/settings/page.php';
	$_GET = ['tab' => 'general'];
	ob_start();
	\CorsivoMail\Settings\render_page();
	$html = ob_get_clean();
	$document = new DOMDocument();
	libxml_use_internal_errors(true);
	$document->loadHTML('<?xml encoding="utf-8">' . $html);
	$xpath = new DOMXPath($document);
	$assertions = 0;
	$assert = static function ($condition, $message) use (&$assertions) {
		$assertions++;
		if (!$condition) throw new RuntimeException($message);
	};
	$assert($xpath->query('//nav[contains(@class,"__groups")]/a')->length === 3, 'Three functional areas remain visible.');
	$assert($xpath->query('//form[.//input[@value="save_general"]]//*[@data-workspace-panel]')->length === 2, 'Both settings panels must belong to the same saving form.');
	foreach (array_keys(\CorsivoMail\Options\all()) as $key) {
		$assert($xpath->query('//form[.//input[@value="save_general"]]//*[@name="options[' . $key . ']" and not(@disabled)]')->length === 1, 'Settings field is missing or disabled: ' . $key);
	}
	$assert($xpath->query('//*[@id="sending" or @id="queue-settings"]')->length === 0, 'Logical hashes must not scroll to matching DOM IDs.');
	$assert($xpath->query('//form[.//input[@value="corsivo_mail_rotate_cron_key"]]')->length === 1, 'Cron rotation must stay outside the saving form.');
	echo "Mail workspace render: $assertions assertions passed.\n";
}
