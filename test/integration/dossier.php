<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Standalone, synthetic ownership and lifecycle regression for the internal register. */
if (PHP_SAPI !== 'cli' || getenv('KREAIMMO_TEST_ALLOW_WRITES') !== '1') {
	exit(2);
}
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_error_handler(function ($severity, $message, $file, $line) {
	if (error_reporting() & $severity) {
		throw new ErrorException($message, 0, $severity, $file, $line);
	}
	return false;
});
require __DIR__.'/bootstrap.php';
if ($db->database_name !== 'kreaimmo_clean' || strpos(DOL_DATA_ROOT, '/tmp/kreaimmo-') !== 0) {
	throw new RuntimeException('Unexpected fixture');
}
require_once __DIR__.'/../../class/kreaimmodossier.class.php';
require_once __DIR__.'/../../class/kreaimmoproperty.class.php';

function dossierCheck($condition, $message)
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
	print 'PASS '.$message.PHP_EOL;
}

function dossierReject($key, callable $work)
{
	try {
		$work();
	} catch (DomainException $error) {
		if ($error->getMessage() === $key) {
			return true;
		}
		throw $error;
	}
	return false;
}

$conf->modules['kreaimmo'] = 'kreaimmo';
$conf->kreaimmo->enabled = 1;
$user = new User($db);
$user->id = 1;
$user->rights->kreaimmo = (object) array('read' => 1, 'write' => 1);
$register = new KreaImmoDossier($db);
dossierCheck(dossierReject('KiUnavailable', fn () => $register->properties()), 'global rights do not grant archive access');
$user->rights->kreaimmo->dossier = (object) array('read' => 1, 'write' => 1);
$user->socid = 1;
dossierCheck(!KreaImmoDossier::allowed(), 'external user denied');
$user->socid = 0;
$token = bin2hex(random_bytes(16));
$prefix = MAIN_DB_PREFIX.'kreaimmo_';
$before = $db->fetch_object(kreaimmoFixtureQuery("SELECT COUNT(*) AS n FROM ".$prefix."dossier"))->n;
$db->begin();
try {
	foreach (array(2, 3) as $company) {
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."immoowner (entity,ref,date_creation,fk_user_creat,status,firstname,lastname,email) VALUES (".$company.",'".$token."-".$company."',NOW(),1,1,'Synthetic','Owner','test@example.invalid')");
		$owner = (int) $db->last_insert_id($prefix.'immoowner');
		kreaimmoFixtureQuery("INSERT INTO ".MAIN_DB_PREFIX."c_kreaimmo_immoproperty_type (entity,code,label) VALUES (".$company.",'".$token."-".$company."','Synthetic')");
		$type = (int) $db->last_insert_id(MAIN_DB_PREFIX.'c_kreaimmo_immoproperty_type');
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."immoproperty (entity,ref,label,fk_owner,property_type_id,status,date_creation,fk_user_creat) VALUES (".$company.",'".$token."-".$company."','Synthetic unit',".$owner.",".$type.",1,NOW(),1)");
		$ids[$company] = (int) $db->last_insert_id($prefix.'immoproperty');
	}
	$fee = array('title' => 'Quota '.$token, 'category' => 'quota', 'start_on' => '2025-01-01', 'end_on' => '2025-01-31',
		'due_on' => '2025-01-10', 'amount_cents' => '100,05', 'paid_cents' => '40.10', 'paid_on' => '2025-01-02', 'reserve_cents' => '10,02');
	$user->rights->kreaimmo->dossier->write = 0;
	dossierCheck(dossierReject('KiUnavailable', fn () => $register->create($ids[2], 'fee', $fee, $token)), 'read-only creation denied');
	$user->rights->kreaimmo->dossier->write = 1;
	dossierCheck(dossierReject('KiUnavailable', fn () => $register->create($ids[3], 'fee', $fee, $token)), 'foreign property denied');
	$id = $register->create($ids[2], 'fee', $fee, $token);
	$row = $register->get($id);
	dossierCheck((int) $row->amount_cents === 10005 && (int) $row->reserve_cents === 1002 && $row->next_on === $fee['due_on'], 'exact cents, included reserve and next due date');
	dossierCheck(dossierReject('KiConflict', fn () => $register->create($ids[2], 'fee', $fee, $token)), 'repeated submission rejected');
	$property = new KreaImmoProperty($db);
	dossierCheck($property->fetch($ids[2]) > 0 && $property->checkKreaImmoWriteAccess(), 'native property is otherwise writable');
	dossierCheck($property->delete($user, true) === 0 && $property->error === 'ErrorRecordHasChildren' && $property->fetch($ids[2]) > 0, 'native property deletion blocked by dossier');
	list($summary, $rows) = $register->search($ids[2], 'fee', 'overdue', $token, 0);
	dossierCheck((int) $summary->balance === 5995 && count($rows) === 1 && (int) $summary->overdue === 1, 'outstanding totals do not double count reserves');
	dossierCheck(count($register->search($ids[2], 'fee', 'active', '', 0, 'quota', 2025)[1]) === 1
		&& !$register->search($ids[2], 'fee', 'active', '', 0, 'fund', 2025)[1]
		&& !$register->search($ids[2], 'fee', 'active', '', 0, 'quota', 2024)[1], 'category and start year narrow the same selection');
	$fund = array('category' => 'fund', 'reserve_cents' => '') + $fee;
	dossierCheck(KreaImmoDossierFields::normalize('fee', $fund)['reserve_cents'] === 10005, 'separate reserve equals the full contribution');
	dossierCheck(dossierReject('KiInvalidPayment', fn () => KreaImmoDossierFields::normalize('fee', array('reserve_cents' => '20') + $fund)), 'contradictory separate reserve denied');
	foreach (array('amount_cents' => array('0', '1.999', '-20', '1e3'), 'paid_cents' => array('100,06'), 'reserve_cents' => array('100,06'), 'end_on' => array('2024-12-31', '2025-02-29')) as $key => $values) {
		foreach ($values as $bad) {
			$expected = $key === 'amount_cents' ? 'KiInvalidAmount' : ($key === 'end_on' ? 'KiInvalidDate' : 'KiInvalidPayment');
			dossierCheck(dossierReject($expected, fn () => $register->change($id, 1, 'edit', array($key => $bad) + $fee)), 'invalid '.$key.' rejected ('.$bad.')');
		}
	}
	$register->change($id, 1, 'edit', array('paid_cents' => '100.05', 'fk_property' => $ids[3]) + $fee);
	$row = $register->get($id);
	$old = json_decode($register->history($id, 0)[0]->previous_data);
	dossierCheck(!$row->next_on && (int) $row->fk_property === $ids[2] && (int) $old->paid_cents === 4010, 'settlement, immutable parent and prior payment evidence');
	dossierCheck(dossierReject('KiConflict', fn () => $register->change($id, 1, 'archive')), 'stale revision rejected');
	$register->change($id, 2, 'archive');
	dossierCheck(!$register->search($ids[2], '', 'active', '', 0)[1] && count($register->search($ids[2], '', 'archive', '', 0)[1]) === 1, 'archives excluded from current totals');
	dossierCheck(dossierReject('KiConflict', fn () => $register->change($id, 3, 'edit', $fee)), 'archived record is read-only');
	$register->change($id, 3, 'restore');
	dossierCheck((int) $register->get($id)->revision === 4, 'reopened record keeps history');

	$policy = array('title' => 'Insurance', 'category' => 'multi', 'party' => 'Synthetic', 'reference_no' => $token,
		'fire_unit' => 'yes', 'fire_common' => 'unknown', 'review_on' => '2026-12-01', 'end_on' => '2027-01-01', 'paid_cents' => '100,05') + $fee;
	$policyId = $register->create($ids[2], 'policy', $policy, bin2hex(random_bytes(16)));
	$row = $register->get($policyId);
	dossierCheck($row->next_on === '2026-12-01' && $row->fire_common === 'unknown', 'capital review remains due after premium payment');
	$matter = array('title' => 'Minutes', 'category' => 'minutes', 'start_on' => '2025-01-01', 'amount_cents' => '500');
	for ($i = 0; $i <= KreaImmoDossier::PAGE_SIZE; $i++) {
		$register->create($ids[2], 'matter', $matter, bin2hex(random_bytes(16)));
	}
	list($summary, $rows) = $register->search($ids[2], 'matter', 'missing', '', 1);
	dossierCheck(count($rows) === 1 && (int) $summary->total === KreaImmoDossier::PAGE_SIZE + 1 && (int) $summary->amount === 0, 'bounded pagination, attachments filter and nonfinancial matters');
	$closed = $register->create($ids[2], 'matter', array('due_on' => '2025-01-02') + $matter, bin2hex(random_bytes(16)));
	$register->change($closed, 1, 'archive');
	dossierCheck((int) $register->search($ids[2], 'matter', 'archive', '', 0)[0]->overdue === 0, 'archived deadlines are inactive');
	$conf->entity = 3;
	$foreign = new KreaImmoDossier($db);
	dossierCheck(dossierReject('KiUnavailable', fn () => $register->get($id)) && !$foreign->search(0, '', 'active', $token, 0)[1], 'company switching does not leak rows');
	dossierCheck(dossierReject('KiUnavailable', fn () => $foreign->download($id, 1)) && dossierReject('KiUnavailable', fn () => $foreign->history($id, 0))
		&& dossierReject('KiUnavailable', fn () => $foreign->change($id, 4, 'archive')), 'foreign file, history and write denied');
	$conf->entity = 2;
	kreaimmoFixtureQuery('UPDATE '.$prefix.'immoproperty SET entity=3 WHERE rowid='.$ids[2]);
	dossierCheck(dossierReject('KiUnavailable', fn () => $register->get($id)), 'mismatched parent company denied');
} finally {
	$db->rollback();
}
dossierCheck($db->fetch_object(kreaimmoFixtureQuery("SELECT COUNT(*) AS n FROM ".$prefix."dossier"))->n === $before, 'rollback preserved original register');
