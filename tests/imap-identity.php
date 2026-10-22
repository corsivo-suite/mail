<?php

namespace CorsivoMail\Accounts {
	function get($id) {
		return $id === 'test' ? ['imap_host' => 'example.test', 'imap_port' => 993, 'imap_secure' => 'ssl'] : null;
	}
	function has_imap($account) { return $account !== null; }
	function imap_username($account) { return 'test'; }
	function imap_password($account) { return 'fixture'; }
}

namespace CorsivoMail\Log {
	function audit() {}
}

namespace CorsivoMail\Security {
	function sanitize_remote_email_html($html) { return $html; }
}

namespace CorsivoMail\Imap {
	function messages_table() { return 'test_messages'; }

	class Client {
		public static $uids = [];
		public static $validity = 7;
		public static $operations = [];
		public function connect(...$args) {}
		public function login(...$args) {}
		public function logout() {}
		public function select($mailbox) { return ['uidvalidity' => self::$validity]; }
		public function uid_search($criteria) {
			if (preg_match('/UID (\d+):/', $criteria, $matches)) {
				return array_values(array_filter(self::$uids, static fn($uid) => $uid >= (int) $matches[1]));
			}
			return self::$uids;
		}
		public function fetch_headers($uids) {
			return array_map(static fn($uid) => ['uid' => $uid, 'headers' => [], 'flags' => []], $uids);
		}
		public function fetch_body($uid) {
			self::$operations[] = ['fetch', $uid];
			return "Content-Type: text/plain\r\n\r\nHello";
		}
		public function uid_store($uid, $flag) { self::$operations[] = ['store', $uid]; }
		public function delete_uid($uid) { self::$operations[] = ['delete', $uid]; }
	}
}

namespace {
	define('ABSPATH', __DIR__ . '/');
	define('MB_IN_BYTES', 1048576);
	function add_action(...$args) {}
	function current_time($format) { return '2026-10-22 12:00:00'; }
	function get_option($key) { return 0; }
	function sanitize_text_field($text) { return (string) $text; }
	function rest_ensure_response($response) { return $response; }
	function current_user_can($capability) { return true; }
	function wp_verify_nonce(...$args) { return true; }
	function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
	function wp_die($message, $title = '', $args = []) { throw new RuntimeException($message, $args['response'] ?? 500); }

	class WP_Error {
		public function __construct(public $code, public $message, public $data = []) {}
	}

	$wpdb = new class {
		public $rows = [];
		public $last_error = '';
		public $updates = [];
		public function prepare($sql, ...$params) { return [$sql, $params]; }
		public function get_var($query) {
			[$sql, $params] = $query;
			if (str_contains($sql, 'MAX(uid)')) {
				return $this->rows ? max(array_keys($this->rows)) : null;
			}
			if (str_contains($sql, 'AND uid = %d')) {
				return $this->rows[$params[1]]['uidvalidity'] ?? null;
			}
			return $this->rows ? end($this->rows)['uidvalidity'] : null;
		}
		public function get_col($query) { return array_keys($this->rows); }
		public function query($query) {
			if (is_array($query)) {
				$this->rows = array_filter($this->rows, static fn($row) => $row['uidvalidity'] === $query[1][1]);
			}
			return 1;
		}
		public function replace($table, $row) {
			$this->rows[$row['uid']] = $row;
			return 1;
		}
		public function delete($table, $where) {
			if (($this->rows[$where['uid']]['uidvalidity'] ?? null) === $where['uidvalidity']) {
				unset($this->rows[$where['uid']]);
				return 1;
			}
			return 0;
		}
		public function update($table, $values, $where) {
			$this->updates[] = $where;
			return 1;
		}
	};

	$assertions = 0;
	function assert_imap_identity($condition, $message) {
		global $assertions;
		if (!$condition) {
			throw new RuntimeException($message);
		}
		$assertions++;
	}

	require dirname(__DIR__) . '/includes/imap/sync.php';
	require dirname(__DIR__) . '/includes/imap/inbox.php';

	$wpdb->rows = [100 => ['uid' => 100, 'uidvalidity' => 7]];
	\CorsivoMail\Imap\Client::$uids = array_reverse(range(101, 300));
	assert_imap_identity(\CorsivoMail\Imap\sync_account('test') === 80, 'The first incremental batch imports 80 messages.');
	assert_imap_identity(max(array_keys($wpdb->rows)) === 180, 'Incremental sync imports the oldest unseen UIDs before advancing the cursor.');
	assert_imap_identity(\CorsivoMail\Imap\sync_account('test') === 80, 'The second batch imports the next 80 messages.');
	assert_imap_identity(\CorsivoMail\Imap\sync_account('test') === 40, 'The last batch imports the remaining 40 messages.');
	assert_imap_identity(array_keys($wpdb->rows) === range(100, 300), 'No message is skipped when the backlog exceeds the batch size.');
	assert_imap_identity(\CorsivoMail\Imap\sync_account('test') === 0, 'A caught-up mailbox does not duplicate messages.');

	$wpdb->rows = [];
	assert_imap_identity(\CorsivoMail\Imap\sync_account('test') === 80 && min(array_keys($wpdb->rows)) === 221, 'Initial sync retains the existing latest-message window.');
	\CorsivoMail\Imap\Client::$validity = 8;
	\CorsivoMail\Imap\Client::$uids = [5];
	assert_imap_identity(\CorsivoMail\Imap\sync_account('test') === 1 && array_keys($wpdb->rows) === [5], 'A new UIDVALIDITY replaces the old message index.');

	foreach (['rest_body', 'rest_delete'] as $callback) {
		\CorsivoMail\Imap\Client::$operations = [];
		$wpdb->rows = [5 => ['uid' => 5, 'uidvalidity' => 7]];
		$result = ('CorsivoMail\\Imap\\' . $callback)(['account' => 'test', 'uid' => 5, 'uidvalidity' => 7]);
		assert_imap_identity($result instanceof WP_Error && $result->data['status'] === 409, $callback . ' rejects a mailbox whose UIDVALIDITY changed.');
		assert_imap_identity(\CorsivoMail\Imap\Client::$operations === [] && isset($wpdb->rows[5]), $callback . ' does not access or delete the replacement message.');

		$wpdb->rows[5]['uidvalidity'] = 8;
		$result = ('CorsivoMail\\Imap\\' . $callback)(['account' => 'test', 'uid' => 5, 'uidvalidity' => 7]);
		assert_imap_identity($result instanceof WP_Error && $result->data['status'] === 409, $callback . ' rejects stale browser state even after another request synchronizes the cache.');
		$result = ('CorsivoMail\\Imap\\' . $callback)(['account' => 'test', 'uid' => 5]);
		assert_imap_identity($result instanceof WP_Error && $result->data['status'] === 409, $callback . ' requires the message UIDVALIDITY.');
		assert_imap_identity(\CorsivoMail\Imap\Client::$operations === [], $callback . ' performs no message operation for stale or missing identities.');
	}

	$_GET = ['account' => 'test', 'uid' => 5, 'uidvalidity' => 7, 'index' => 0, '_wpnonce' => 'fixture'];
	try {
		\CorsivoMail\Imap\download_attachment();
		throw new RuntimeException('An attachment with stale UIDVALIDITY must fail.');
	} catch (RuntimeException $error) {
		assert_imap_identity($error->getCode() === 409, 'Attachment downloads reject stale browser identities.');
	}
	assert_imap_identity(\CorsivoMail\Imap\Client::$operations === [], 'A stale attachment request never fetches the replacement message.');

	$result = \CorsivoMail\Imap\rest_body(['account' => 'test', 'uid' => 5, 'uidvalidity' => 8]);
	assert_imap_identity(is_array($result) && $result['text'] === 'Hello', 'A matching message identity can be read.');
	assert_imap_identity($wpdb->updates[0]['uidvalidity'] === 8, 'The seen update is fenced by UIDVALIDITY.');
	$result = \CorsivoMail\Imap\rest_delete(['account' => 'test', 'uid' => 5, 'uidvalidity' => 8]);
	assert_imap_identity($result === ['deleted' => true] && $wpdb->rows === [], 'A matching message identity can be deleted.');

	echo "Corsivo Mail IMAP identity: {$assertions} assertions PASS\n";
}
