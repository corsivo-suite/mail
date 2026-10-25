<?php

// Run with WordPress loaded against a disposable test database.
if (!defined('ABSPATH')) {
	exit(1);
}

$ids = array();
$passes = 0;
$check = static function ($condition, $message) use (&$passes) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$passes++;
};
$enqueue = static function ($source, $retention) use (&$ids) {
	$id = \CorsivoMail\Queue\enqueue(array(
		'to' => 'lifecycle@example.invalid',
		'subject' => 'Lifecycle regression',
		'message' => 'Fixture only',
		'source_type' => $source,
		'source_id' => 1,
		'source_guard_required' => true,
		'retain_until' => $retention,
	));
	if (is_wp_error($id)) {
		throw new RuntimeException($id->get_error_message());
	}
	$ids[] = $id;
	return $id;
};

global $wpdb;
$table = \CorsivoMail\Queue\table_name();
$source = \CorsivoMail\Queue\guarded_source_types()[0];
try {
	$id = $enqueue($source, current_datetime()->modify('+9 days')->format('Y-m-d H:i:s'));
	$wpdb->update($table, array(
		'created_at' => current_datetime()->modify('-2 days')->format('Y-m-d H:i:s'),
		'retain_until' => current_datetime()->modify('+7 days')->format('Y-m-d H:i:s'),
	), array('id' => $id));
	$claimed = \CorsivoMail\Queue\claim_batch(1, $id);
	$check(is_array($claimed) && count($claimed) === 1, 'Cannot claim the guarded fixture.');
	$token = $claimed[0]['lock_token'];
	$check(\CorsivoMail\Queue\start_transport($id, $token) === true, 'Cannot start the fixture transport.');
	// No wp_mail call: only exercise the persisted lifecycle transition.
	$check(\CorsivoMail\Queue\mark_sent($id, $token) === 1, 'Cannot complete the guarded fixture.');
	$check(\CorsivoMail\Queue\guarded_sources_are_valid(), 'A later completion invalidates absolute enqueue retention.');
	$check(\CorsivoMail\Queue\lifecycle_is_valid(), 'A sent fixture fails lifecycle validation.');

	$fenced_id = $enqueue('lifecycle-fence-fixture', null);
	$fenced = \CorsivoMail\Queue\fence_queued_for_source($fenced_id, 'lifecycle-fence-fixture', 1);
	$check(!is_wp_error($fenced), 'Cannot fence the pending fixture.');
	$check(\CorsivoMail\Queue\lifecycle_is_valid(), 'A durable pending cancellation fence is incorrectly rejected.');
	$events = array();
	\CorsivoMail\Queue\requeue_stale(3, $events);
	$row = \CorsivoMail\Queue\get_row($fenced_id);
	$check($row['status'] === 'cancelled', 'A pending fenced row is not recovered as cancelled.');
	$wpdb->update($table, array('cancel_requested' => 2), array('id' => $fenced_id));
	$check(!\CorsivoMail\Queue\lifecycle_is_valid(), 'An invalid cancellation flag is accepted.');
	$wpdb->update($table, array('cancel_requested' => 1), array('id' => $fenced_id));

	$wpdb->update($table, array(
		'created_at' => current_datetime()->modify('-20 days')->format('Y-m-d H:i:s'),
		'retain_until' => current_datetime()->modify('-10 days')->format('Y-m-d H:i:s'),
		'sent_at' => current_datetime()->modify('-2 days')->format('Y-m-d H:i:s'),
		'completed_at' => current_datetime()->modify('-2 days')->format('Y-m-d H:i:s'),
	), array('id' => $id));
	\CorsivoMail\Queue\cleanup(1);
	$check(is_array(\CorsivoMail\Queue\get_row($id)), 'Cleanup removed a guarded source before eight days after completion.');
	$wpdb->update($table, array(
		'sent_at' => current_datetime()->modify('-9 days')->format('Y-m-d H:i:s'),
		'completed_at' => current_datetime()->modify('-9 days')->format('Y-m-d H:i:s'),
	), array('id' => $id));
	\CorsivoMail\Queue\cleanup(1);
	$check(\CorsivoMail\Queue\get_row($id) === null, 'Expired guarded fixtures are never cleaned up.');
} finally {
	foreach ($ids as $id) {
		$wpdb->delete($table, array('id' => $id), array('%d'));
	}
}
echo $passes . " lifecycle integrity checks passed.\n";
