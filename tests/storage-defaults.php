<?php

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/storage/contract.php';

$cases = array(
	array(null, false, null),
	array('', false, ''),
	array('pending', false, 'pending'),
	array('NULL', false, 'NULL'),
	array("'pending'", false, "'pending'"),
	array(null, true, null),
	array('NULL', true, null),
	array("''", true, ''),
	array("'pending'", true, 'pending'),
	array("'transactional'", true, 'transactional'),
	array("'NULL'", true, 'NULL'),
	array("'it''s a literal'", true, "it's a literal"),
	array('0', true, '0'),
	array('current_timestamp()', true, 'current_timestamp()'),
);
foreach ($cases as [$input, $mariadb, $expected]) {
	$actual = \CorsivoMail\Queue\normalize_column_default($input, $mariadb);
	if ($actual !== $expected) {
		throw new RuntimeException('Incorrect default normalization: ' . var_export($input, true));
	}
}
echo count($cases) . " storage defaults checks passed.\n";
