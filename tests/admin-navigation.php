<?php

namespace CorsivoMail\Template {
	const TEMPLATE_TYPE = 'corsivo_mail_layout';
	const FOOTER_TYPE = 'corsivo_mail_footer';
}

namespace {
	define('ABSPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);

	$actions = [];
	$capabilities = [];
	$registered_menus = [];
	$registered_submenus = [];
	$removed_submenus = [];
	$submenu = [];
	$assertions = 0;
	function __($text, $domain = '') { return $text; }

	function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
		global $actions;
		$actions[$hook][] = [$callback, $priority, $accepted_args];
		return true;
	}

	function add_menu_page($page_title, $menu_title, $capability, $menu_slug, $callback, $icon_url = '', $position = null) {
		global $registered_menus;
		$registered_menus[$menu_slug] = compact('page_title', 'menu_title', 'capability', 'callback', 'icon_url', 'position');
		return 'toplevel_page_' . $menu_slug;
	}

	function add_submenu_page($parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback) {
		global $registered_submenus, $submenu;
		$registered_submenus[$parent_slug][$menu_slug] = compact('parent_slug', 'page_title', 'menu_title', 'capability', 'callback');
		$submenu[$parent_slug][] = [$menu_title, $capability, $menu_slug, $page_title];
		return $parent_slug . '_page_' . $menu_slug;
	}

	function remove_submenu_page($parent_slug, $menu_slug) {
		global $removed_submenus, $submenu;
		$removed = false;
		foreach ($submenu[$parent_slug] ?? [] as $index => $item) {
			if ($item[2] !== $menu_slug) {
				continue;
			}
			$removed = $item;
			unset($submenu[$parent_slug][$index]);
			$submenu[$parent_slug] = array_values($submenu[$parent_slug]);
			break;
		}
		$removed_submenus[] = [$parent_slug, $menu_slug];
		return $removed;
	}

	function current_user_can($capability) {
		global $capabilities;
		return !empty($capabilities[$capability]);
	}

	function corsivo_mail_navigation_assert($condition, $message) {
		global $assertions;
		$assertions++;
		if (!$condition) {
			fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
			exit(1);
		}
	}

	function corsivo_mail_seed_operational_submenus($with_inbox) {
		global $submenu;
		$operational = [
			['Email', 'manage_options', 'edit.php?post_type=corsivo_mail_email', 'Email'],
			['Layout', 'manage_options', 'edit.php?post_type=corsivo_mail_layout', 'Layout'],
			['Footer', 'manage_options', 'edit.php?post_type=corsivo_mail_footer', 'Footer'],
		];
		if ($with_inbox) {
			array_splice($operational, 1, 0, [[
				'Posta in arrivo',
				'manage_options',
				'corsivo-mail-inbox',
				'Posta in arrivo',
			]]);
		}
		$submenu['corsivo-mail'] = array_merge($submenu['corsivo-mail'] ?? [], $operational);
	}

	function corsivo_mail_visible_submenu_slugs() {
		global $submenu;
		return array_column($submenu['corsivo-mail'] ?? [], 2);
	}

	function corsivo_mail_reset_menu_state($with_inbox) {
		global $registered_menus, $registered_submenus, $removed_submenus, $submenu;
		$registered_menus = [];
		$registered_submenus = [];
		$removed_submenus = [];
		$submenu = [];
		\CorsivoMail\Settings\register_menu();
		corsivo_mail_seed_operational_submenus($with_inbox);
		\CorsivoMail\Settings\reorder_menu();
	}

	require ABSPATH . 'includes/settings/page.php';

	$visibility_actions = array_values(array_filter(
		$actions['admin_menu'] ?? [],
		static fn($action) => $action[0] === 'CorsivoMail\\Settings\\hide_developer_settings_menu'
	));
	corsivo_mail_navigation_assert(count($visibility_actions) === 1, 'The developer navigation callback is not registered exactly once.');
	corsivo_mail_navigation_assert($visibility_actions[0][1] === PHP_INT_MAX, 'The developer navigation callback does not run after every menu registration and reorder.');

	$reorder_actions = array_values(array_filter(
		$actions['admin_menu'] ?? [],
		static fn($action) => $action[0] === 'CorsivoMail\\Settings\\reorder_menu'
	));
	corsivo_mail_navigation_assert(count($reorder_actions) === 1 && $reorder_actions[0][1] === 999, 'The existing menu reorder priority changed.');

	$capabilities = ['manage_options' => true];
	corsivo_mail_reset_menu_state(true);
	corsivo_mail_navigation_assert($registered_menus['corsivo-mail']['menu_title'] === 'Email', 'The operational email menu is not named Email.');
	corsivo_mail_navigation_assert($registered_menus['corsivo-mail']['position'] === 31, 'The email menu is outside the operational group.');
	\CorsivoMail\Settings\hide_developer_settings_menu();
	$slugs = corsivo_mail_visible_submenu_slugs();
	corsivo_mail_navigation_assert(!in_array('corsivo-mail', $slugs, true), 'Settings remain visible to a non-developer.');
	corsivo_mail_navigation_assert($slugs[0] === 'edit.php?post_type=corsivo_mail_email', 'The Mail parent does not land on Email when Inbox is enabled.');
	corsivo_mail_navigation_assert(in_array('corsivo-mail-inbox', $slugs, true), 'Hiding Settings also removed the optional Inbox.');
	corsivo_mail_navigation_assert($removed_submenus === [['corsivo-mail', 'corsivo-mail']], 'The navigation gate removed more than the Settings submenu.');
	corsivo_mail_navigation_assert(isset($registered_submenus['corsivo-mail']['corsivo-mail']), 'Removing navigation also removed the Settings registration.');
	corsivo_mail_navigation_assert($registered_submenus['corsivo-mail']['corsivo-mail']['capability'] === 'manage_options', 'The Settings capability changed.');
	corsivo_mail_navigation_assert($registered_submenus['corsivo-mail']['corsivo-mail']['callback'] === 'CorsivoMail\\Settings\\render_page', 'The Settings callback changed.');
	corsivo_mail_navigation_assert(function_exists('CorsivoMail\\Settings\\render_page'), 'The direct Settings renderer is unavailable.');

	$capabilities = ['manage_options' => true, 'manage_corsivo_developer_tools' => true];
	corsivo_mail_reset_menu_state(true);
	\CorsivoMail\Settings\hide_developer_settings_menu();
	$slugs = corsivo_mail_visible_submenu_slugs();
	corsivo_mail_navigation_assert(in_array('corsivo-mail', $slugs, true), 'Settings are hidden from a developer.');
	corsivo_mail_navigation_assert($removed_submenus === [], 'The developer navigation path attempted to remove Settings.');

	$capabilities = [];
	corsivo_mail_reset_menu_state(false);
	\CorsivoMail\Settings\hide_developer_settings_menu();
	$slugs = corsivo_mail_visible_submenu_slugs();
	corsivo_mail_navigation_assert(!in_array('corsivo-mail', $slugs, true), 'Settings remain visible when the developer capability is absent.');
	corsivo_mail_navigation_assert($slugs[0] === 'edit.php?post_type=corsivo_mail_email', 'The Mail parent does not land on Email when Inbox is disabled.');
	corsivo_mail_navigation_assert($registered_menus['corsivo-mail']['capability'] === 'manage_options', 'The Mail parent capability changed.');
	corsivo_mail_navigation_assert($registered_menus['corsivo-mail']['callback'] === 'CorsivoMail\\Settings\\render_page', 'The direct top-level Settings callback changed.');

	echo 'Corsivo Mail admin navigation checks passed (' . $assertions . ' assertions).' . PHP_EOL;
}
