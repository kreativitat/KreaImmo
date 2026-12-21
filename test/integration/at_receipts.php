<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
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
require_once dirname(__DIR__, 2).'/class/kreaimmoatreceipt.class.php';

function atAssert($value)
{
	if (!$value) {
		throw new RuntimeException('AT assertion failed at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
	}
}

function atReject($callback)
{
	try {
		$callback();
	} catch (RuntimeException | InvalidArgumentException $e) {
		return;
	}
	throw new RuntimeException('AT operation should have been denied');
}

function atParent($table, $values)
{
	global $db;
	kreaimmoFixtureQuery('INSERT INTO llx_'.$table.' '.$values);
	return (int) $db->last_insert_id('llx_'.$table);
}

atAssert($db->database_name === 'kreaimmo_clean' && strpos(DOL_DATA_ROOT, '/tmp/kreaimmo-') === 0);
$db->begin();
try {
	$user->rights->kreaimmo = (object) array('read' => 1, 'write' => 1);
	$user->rights->societe = (object) array('client' => (object) array('voir' => 1));
	$ref = bin2hex(random_bytes(6));
	$o = atParent('kreaimmo_immoowner', "(entity,ref,date_creation,fk_user_creat,status,firstname,lastname,email) VALUES (2,'$ref',NOW(),1,1,'AT','Owner','test@example.invalid')");
	$t = atParent('c_kreaimmo_immoproperty_type', "(entity,code,label) VALUES (2,'$ref','Synthetic')");
	$p = atParent('kreaimmo_immoproperty', "(entity,ref,label,fk_owner,property_type_id,status,date_creation,fk_user_creat,matricial_article) VALUES (2,'$ref','Unit',$o,$t,1,NOW(),1,'111111-U-1-A')");
	$r = atParent('kreaimmo_immorenter', "(entity,ref,civility_id,status,date_creation,fk_user_creat,nif) VALUES (2,'$ref',1,1,NOW(),1,'222222222')");
	$l = atParent('kreaimmo_immorent', "(entity,ref,fk_property,fk_renter,fk_owner,status,date_creation,fk_user_creat,at_contract_number,date_start) VALUES (2,'$ref',$p,$r,$o,0,NOW(),1,'888','2020-01-01')");
	$folder = 'fixture_folder';
	$conf->global->KREAIMMO_AT_SOURCE = json_encode(array('entity' => 2, 'folder' => $folder, 'owners' => array('111111111' => $o)));
	$api = new KreaImmoAtReceipt($db);
	$row = array('contract' => '888', 'number' => '1', 'landlord' => '111111111', 'tenant' => '222222222',
		'article' => '111111-U-1-A', 'start' => '2025-01-01', 'end' => '2025-01-31', 'received' => '2025-01-02',
		'issued' => '2025-01-02', 'gross' => 10001, 'withheld' => 2500, 'net' => 7501, 'file' => 'fixture_file_a', 'sha' => hash('sha256', 'a'));
	$manifest = array('folder' => $folder, 'rows' => array($row, array('file' => 'fixture_file_b') + $row));
	atReject(fn () => $api->sync(array('folder' => 'other') + $manifest));
	atReject(fn () => $api->sync(array('folder' => $folder, 'rows' => array(array('net' => 1) + $row))));
	atAssert($api->sync($manifest) === 1 && $api->sync($manifest) === 0);
	$old = $api->preview();
	$id = array_key_first($old);
	atAssert(count($old) === 1 && $old[$id]['state'] === 'ready' && count($old[$id]['files']) === 2);
	$hash = $api->digest($old);
	$changed = $manifest;
	$changed['rows'][0]['sha'] = hash('sha256', 'different');
	atReject(fn () => $api->sync($changed));
	$conf->entity = 3;
	atReject(fn () => $api->preview());
	$conf->entity = 2;
	$user->socid = 100;
	atReject(fn () => $api->preview());
	$user->socid = 0;
	$user->rights->societe->client->voir = 0;
	atReject(fn () => $api->preview());
	$user->rights->societe->client->voir = 1;
	$user->rights->kreaimmo->write = 0;
	atReject(fn () => $api->confirm(array($id), $hash));
	$user->rights->kreaimmo->write = 1;
	kreaimmoFixtureQuery("UPDATE llx_kreaimmo_immorenter SET entity=3 WHERE rowid=$r");
	atAssert($api->preview()[$id]['state'] === 'unmatched');
	atReject(fn () => $api->confirm(array($id), $hash));
	kreaimmoFixtureQuery("UPDATE llx_kreaimmo_immorenter SET entity=2 WHERE rowid=$r");
	kreaimmoFixtureQuery("UPDATE llx_kreaimmo_immorent SET status=9 WHERE rowid=$l");
	atAssert($api->preview()[$id]['state'] === 'unmatched');
	kreaimmoFixtureQuery("UPDATE llx_kreaimmo_immorent SET status=0 WHERE rowid=$l");
	kreaimmoFixtureQuery('SAVEPOINT before_overlap');
	$both = $manifest;
	$both['rows'][] = array('file' => 'fixture_file_c', 'number' => '2') + $row;
	$api->sync($both);
	atAssert($api->preview()[$id]['state'] === 'overlap');
	atReject(fn () => $api->confirm(array($id), $hash));
	kreaimmoFixtureQuery('ROLLBACK TO SAVEPOINT before_overlap');
	$both['rows'][2]['start'] = '2025-02-01';
	$both['rows'][2]['end'] = '2025-02-28';
	$both['rows'][] = array('file' => 'fixture_file_d', 'contract' => '777') + $row;
	$api->sync($both);
	$plan = $api->preview();
	atReject(fn () => $api->confirm(array_keys($plan), $api->digest($plan)));
	atAssert($api->preview() === $plan);
	atAssert(!$db->num_rows(kreaimmoFixtureQuery("SELECT rowid FROM llx_kreaimmo_immoreceipt WHERE fk_rent=$l")));
	kreaimmoFixtureQuery('ROLLBACK TO SAVEPOINT before_overlap');
	atAssert($api->confirm(array($id), $hash) === 1);
	atReject(fn () => $api->confirm(array($id), $hash));
	$current = $api->preview()[$id];
	atAssert($current['state'] === 'created' && $api->sync($manifest) === 0);
	$receipt = new KreaImmoReceipt($db);
	atAssert($receipt->fetch($current['receipt']) > 0 && $receipt->ref === 'AT-888-1' && (int) $receipt->paye === 0
		&& (int) $receipt->status === 0 && (string) $receipt->total_amount === '100.01');
	atAssert($receipt->delete($user) === 0 && $receipt->error === 'ErrorRecordHasChildren');
	kreaimmoFixtureQuery("UPDATE llx_kreaimmo_immoreceipt SET total_amount=100 WHERE rowid=".(int) $receipt->id);
	atAssert($api->preview()[$id]['state'] === 'conflict');
	echo json_encode(array('AT' => 'passed', 'schema' => $kreaimmoIntegrationBootstrap))."\n";
} finally {
	$db->rollback();
}
