<?php

namespace CorsivoMail\Options {
	function get($key) {
		return $key === 'user_meta_keys' ? ['company'] : 0;
	}
}

namespace CorsivoMail\Template {
	function resolve_post_id($id, $type, $context) {
		return (int) $id;
	}
	function render_email_post($id, $context) {
		return '<p>' . esc_html($context['subject']) . '</p>';
	}
}

namespace CorsivoMail\Automation {
	const TYPE = 'corsivo_mail_email';
	function config($id) {
		return ['subject' => '{{display_name}} — {{meta:company}}'];
	}
	function find_active_post_for_core_email($id) {
		return get_post(1);
	}
}

namespace {
	define('ABSPATH', __DIR__ . '/');
	$assertions = 0;
	function add_action() {}
	function add_filter() {}
	function apply_filters($name, $value) { return $value; }
	function get_bloginfo($name) { return $name === 'charset' ? 'UTF-8' : 'Example'; }
	function home_url($path) { return 'https://example.test' . $path; }
	function get_option($name) { return 'Y-m-d'; }
	function date_i18n($format) { return date($format); }
	function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8', false); }
	function esc_attr($text) { return esc_html($text); }
	function sanitize_key($key) { return strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', $key)); }
	function get_user_meta($id, $key, $single) { return 'R&D <Italia>'; }
	function get_user_locale($user) { return 'it_IT'; }
	function get_post($id) { return (object) ['ID' => (int) $id, 'post_title' => 'Title']; }
	function check_template_content($condition, $message) {
		global $assertions;
		if (!$condition) {
			fwrite(STDERR, "FAIL: {$message}\n");
			exit(1);
		}
		$assertions++;
	}

	require dirname(__DIR__) . '/includes/template/merge-tags.php';
	require dirname(__DIR__) . '/includes/template/compiler.php';
	require dirname(__DIR__) . '/includes/automation/payload.php';
	require dirname(__DIR__) . '/includes/automation/core-emails.php';

	$context = ['display_name' => "L'azienda & soci", '_user_id' => 1];
	$rendered = \CorsivoMail\Automation\render_automation_email(get_post(1), \CorsivoMail\Automation\config(1), $context);
	check_template_content(\CorsivoMail\Template\apply_merge_tags('{{display_name}} - {{meta:company}}', $context, false) === "L'azienda & soci - R&D <Italia>", 'Boolean plain text mode remains compatible with string text mode.');
	check_template_content($rendered['subject'] === "L'azienda & soci — R&D <Italia>", 'SMTP subjects preserve text and allowed meta values without HTML entities.');
	check_template_content($rendered['html'] === '<p>L&#039;azienda &amp; soci — R&amp;D &lt;Italia&gt;</p>', 'The same subject is escaped when used in HTML.');
	$user = (object) ['ID' => 1, 'display_name' => $context['display_name'], 'user_email' => 'user@example.test', 'user_login' => 'user', 'first_name' => '', 'last_name' => ''];
	check_template_content(\CorsivoMail\Automation\password_reset_title('Original', 'user', $user) === $rendered['subject'], 'Password reset subjects use the same plain text merge contract.');
	check_template_content(\CorsivoMail\Template\apply_merge_tags('{{display_name}}', $context) === 'L&#039;azienda &amp; soci', 'HTML merge tags retain their default escaping.');
	check_template_content(\CorsivoMail\Template\apply_merge_tags('{{content}}', ['content' => '<strong>Trusted</strong>']) === '<strong>Trusted</strong>', 'Trusted content slots keep their HTML.');

	// This is the parse_blocks shape of modern Gutenberg list/list-item blocks.
	$child = ['blockName' => 'core/list-item', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '<li>Nested item</li>', 'innerContent' => ['<li>Nested item</li>']];
	$nested = ['blockName' => 'core/list', 'attrs' => [], 'innerBlocks' => [$child], 'innerHTML' => '<ul></ul>', 'innerContent' => ['<ul>', null, '</ul>']];
	$item = ['blockName' => 'core/list-item', 'attrs' => [], 'innerBlocks' => [$nested], 'innerHTML' => '<li>BeforeAfter</li>', 'innerContent' => ['<li>Before', null, 'After</li>']];
	$list = ['blockName' => 'core/list', 'attrs' => ['ordered' => true, 'start' => 3, 'reversed' => true], 'innerBlocks' => [$item], 'innerHTML' => '<ol start="3" reversed></ol>', 'innerContent' => ['<ol start="3" reversed>', null, '</ol>']];
	$html = \CorsivoMail\Template\compile_blocks([$list]);
	check_template_content(strpos($html, '<ol start="3" reversed ') === 0, 'Ordered lists preserve numbering and reverse order.');
	check_template_content(strpos($html, '<li>Before<ul ') !== false, 'List items and their nested list remain at the correct position.');
	check_template_content(strpos($html, '<li>Nested item</li></ul>After</li>') !== false, 'Nested items and trailing parent text survive compilation.');
	check_template_content(substr_count($html, '<li>') === 2, 'Each list item appears exactly once.');
	$legacy = ['blockName' => 'core/list', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '<ul><li>Legacy item</li></ul>'];
	check_template_content(strpos(\CorsivoMail\Template\compile_blocks([$legacy]), '<li>Legacy item</li>') !== false, 'Legacy lists without child blocks still render.');
	echo "Corsivo Mail template content: {$assertions} assertions PASS\n";
}
