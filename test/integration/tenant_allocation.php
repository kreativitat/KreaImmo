<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Manual allocations on synthetic leases, inside the disposable native fixture. */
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
require_once __DIR__.'/../../class/kreaimmotenantallocation.class.php';
require_once __DIR__.'/../../class/kreaimmocost.class.php';

function allocationCheck($ok, $message)
{
	if (!$ok) {
		throw new RuntimeException($message);
	}
	print 'PASS '.$message.PHP_EOL;
}

function allocationDenied(callable $work)
{
	try {
		$work();
	} catch (DomainException $error) {
		return true;
	}
	return false;
}

function allocationValue($sql)
{
	global $db;
	return (int) $db->fetch_row(kreaimmoFixtureQuery($sql))[0];
}

$conf->kreaimmo->enabled = 1;
$user = new User($db);
$user->id = 1;
$user->entity = 2;
$user->rights->kreaimmo = (object) array('read' => 1, 'write' => 1);
$user->rights->societe = (object) array('client' => (object) array('voir' => 1));
$service = new KreaImmoTenantAllocation($db);
$p = MAIN_DB_PREFIX.'kreaimmo_';
$insert = function ($table, $columns, $values) use ($db, $p) {
	kreaimmoFixtureQuery("INSERT INTO ".$p.$table." (".$columns.") VALUES (".$values.")");
	return (int) $db->last_insert_id($p.$table);
};
$financialCounts = fn () => array_map(fn ($table) => allocationValue('SELECT COUNT(*) FROM '.MAIN_DB_PREFIX.$table),
	array('kreaimmo_immoreceipt', 'kreaimmo_immopayment', 'facture'));
$before = $financialCounts();
$token = bin2hex(random_bytes(6));
if (!$db->begin()) {
	throw new RuntimeException('Cannot start synthetic transaction');
}
try {
	$type = allocationValue("SELECT rowid FROM ".$p."immocost_type WHERE entity=2 AND active=1 ORDER BY rowid LIMIT 1");
	$conf->global->KREAIMMO_TYPECOST_ADJUST = (string) $type;
	kreaimmoFixtureQuery("INSERT INTO ".MAIN_DB_PREFIX."const (entity,name,value) VALUES (2,'KREAIMMO_TYPECOST_ADJUST','".$type."')");
	$owner = $insert('immoowner', 'entity,ref,firstname,lastname,email,date_creation,fk_user_creat,status', "2,'".$token."','Test','Owner','test@example.invalid',NOW(),1,1");
	kreaimmoFixtureQuery("INSERT INTO ".MAIN_DB_PREFIX."c_kreaimmo_immoproperty_type (entity,code,label) VALUES (2,'".$token."','Synthetic')");
	$kind = (int) $db->last_insert_id(MAIN_DB_PREFIX.'c_kreaimmo_immoproperty_type');
	$columns = 'entity,ref,label,fk_owner,property_type_id,date_creation,fk_user_creat,status,fk_property';
	$property = $insert('immoproperty', $columns, "2,'".$token."','Building',".$owner.",".$kind.",NOW(),1,1,NULL");
	$child = $insert('immoproperty', $columns, "2,'".$token."-unit','Unit',".$owner.",".$kind.",NOW(),1,1,".$property);
	$cost = $insert('immocost', 'entity,ref,fk_property,fk_owner,fk_cost_type,amount,date_start,date_end,date_creation,fk_user_creat,status',
		"2,'".$token."',".$property.",".$owner.",".$type.",100,'2026-03-01','2026-03-31',NOW(),1,1");
	foreach (array('First', 'Second', 'Past', 'Future', 'Unit', 'Draft', 'Foreign') as $name) {
		$tenants[$name] = $insert('immorenter', 'entity,ref,firstname,lastname,civility_id,date_creation,fk_user_creat,status',
			($name === 'Foreign' ? 3 : 2).",'".$token.$name."','".$name."','Same surname',1,NOW(),1,1");
	}
	$lease = function ($name, $start, $end = null, $status = 1) use ($insert, $tenants, $token, $owner, $property, $child) {
		return $insert('immorent', 'entity,ref,fk_property,fk_owner,fk_renter,date_start,date_end,fk_user_creat,status',
			"2,'".$token.$name.$start."',".($name === 'Unit' ? $child : $property).",".$owner.",".$tenants[$name].",'".$start."',".($end ? "'".$end."'" : 'NULL').",1,".$status);
	};
	$lease('First', '2026-01-01', '2026-03-01');
	$lease('Second', '2026-03-31');
	$lease('Past', '2026-01-01', '2026-02-28');
	$lease('Future', '2026-04-01');
	$lease('Unit', '2026-03-01');
	$lease('Draft', '2026-03-01', null, 0);
	$a = $tenants['First'];
	$b = $tenants['Second'];
	$amounts = array($a => '50,01', $b => '30.00');
	$state = $service->load($cost);
	allocationCheck(count($state['tenants']) === 2 && isset($state['tenants'][$a], $state['tenants'][$b])
		&& $state['total'] === 10000 && !$state['allocation'], 'only direct validated leases overlap, including both boundaries and an open end');
	$initial = $service->preview($cost, $amounts);
	$lease('First', '2026-03-03', '2026-03-15');
	allocationCheck(count($service->load($cost)['tenants']) === 2
		&& allocationDenied(fn () => $service->confirm($cost, $amounts, $initial['hash'])), 'additional lease invalidates the preview without duplicating a tenant');
	$user->socid = 5;
	allocationCheck(allocationDenied(fn () => $service->load($cost)), 'external account denied');
	$user->socid = 0;
	$user->rights->societe->client->voir = 0;
	allocationCheck(allocationDenied(fn () => $service->load($cost)), 'unassigned commercial reader denied');
	$user->rights->societe->client->voir = 1;
	$conf->entity = 3;
	allocationCheck(allocationDenied(fn () => $service->load($cost)), 'foreign company denied');
	$conf->entity = 2;
	$reject = fn ($values) => allocationDenied(fn () => $service->preview($cost, $values));
	kreaimmoFixtureQuery("UPDATE ".$p."immocost_type SET active=-1 WHERE rowid=".$type);
	allocationCheck($reject($amounts), 'cancelled cost type is ineligible');
	kreaimmoFixtureQuery("UPDATE ".$p."immocost_type SET active=1 WHERE rowid=".$type);
	kreaimmoFixtureQuery("UPDATE ".$p."immocost SET amount=100.001 WHERE rowid=".$cost);
	allocationCheck($reject($amounts), 'source fractions of a cent cannot be rounded silently');
	kreaimmoFixtureQuery("UPDATE ".$p."immocost SET amount=100 WHERE rowid=".$cost);
	foreach (array('-1', '1e1', '1.001', '70.01', '1,00.1', array('10')) as $bad) {
		if (!$reject(array($a => $bad, $b => '30'))) {
			throw new RuntimeException('Accepted an invalid or excessive amount');
		}
	}
	allocationCheck($reject(array($a => '', $b => '0')) && $reject(array($a => '10'))
		&& $reject(array($a => '10', $tenants['Foreign'] => '1')), 'empty, missing, foreign, malformed and excessive shares rejected');
	kreaimmoFixtureQuery("UPDATE ".$p."immocost SET dispatch=1 WHERE rowid=".$cost);
	allocationCheck($reject($amounts), 'legacy dispatch blocks a second allocation');
	kreaimmoFixtureQuery("UPDATE ".$p."immocost SET dispatch=0 WHERE rowid=".$cost);
	$detail = $insert('immocost_detail', 'fk_immocost,fk_property,fk_cost_type,amount', $cost.','.$property.','.$type.',1');
	allocationCheck($reject($amounts), 'legacy detail blocks allocation even without a dispatch flag');
	kreaimmoFixtureQuery("DELETE FROM ".$p."immocost_detail WHERE rowid=".$detail);
	$preview = $service->preview($cost, $amounts);
	$headers = "SELECT COUNT(*) FROM ".$p."tenant_allocation WHERE fk_cost=".$cost;
	allocationCheck($preview['owner'] === 1999 && allocationValue($headers) === 0, 'preview leaves 19.99 with the owner and writes nothing');
	$apply = fn () => $service->confirm($cost, $amounts, $preview['hash']);
	$user->rights->kreaimmo->write = 0;
	allocationCheck($reject($amounts) && allocationDenied($apply), 'read-only user cannot preview or confirm');
	$user->rights->kreaimmo->write = 1;
	allocationCheck(allocationDenied(fn () => $service->confirm($cost, array($a => '50', $b => '30'), $preview['hash'])), 'changed amounts invalidate confirmation');
	kreaimmoFixtureQuery("UPDATE ".$p."immocost SET amount=101 WHERE rowid=".$cost);
	allocationCheck(allocationDenied($apply) && !allocationValue($headers), 'stale charge rejected without saved data');
	kreaimmoFixtureQuery("UPDATE ".$p."immocost SET amount=100 WHERE rowid=".$cost);
	$preview = $service->preview($cost, $amounts);
	$id = $service->confirm($cost, $amounts, $preview['hash']);
	$saved = $service->load($cost);
	$lines = "SELECT COUNT(*) FROM ".$p."tenant_share WHERE fk_allocation=".$id;
	allocationCheck($id > 0 && $saved['allocation'] === $id && $saved['owner'] === 1999
		&& allocationValue($headers." AND entity=2 AND fk_owner=".$owner." AND fk_property=".$property." AND currency='EUR' AND amount_cents=10000 AND owner_cents=1999 AND active=1 AND fk_user_creat=1") === 1
		&& allocationValue($lines) === 2 && allocationValue($lines." AND fk_renter=".$a." AND amount_cents=5001") === 1
		&& allocationValue($lines." AND fk_renter=".$b." AND amount_cents=3000") === 1, 'one saved allocation, exact individual shares and owner balance');
	allocationCheck(allocationDenied(fn () => $service->confirm($cost, $amounts, $preview['hash'])) && allocationValue($headers) === 1, 'duplicate confirmation rejected');
	$monthly = $service->monthly(2026);
	allocationCheck(count($monthly) === 2 && $monthly[$a.'-EUR']['months'][3] === 5001 && $monthly[$b.'-EUR']['months'][3] === 3000,
		'monthly totals use distinct tenant IDs despite identical surnames and multiple leases');
	$conf->global->KREAIMMO_TYPECOST_RENTER_RENTER = (string) ($type + 1);
	allocationCheck(!$service->monthly(2026), 'monthly report honors its separate cost type filter');
	unset($conf->global->KREAIMMO_TYPECOST_RENTER_RENTER);
	$native = new KreaImmoCost($db);
	allocationCheck($native->fetch($cost) > 0 && (int) $native->dispatch === 1 && $native->setValueFrom('dispatch', 0) < 0, 'native dispatch cannot bypass a confirmed allocation');
	$conf->entity = 3;
	allocationCheck(allocationDenied(fn () => $service->load($cost)) && allocationDenied(fn () => $service->cancel($cost, $id)), 'saved details and cancellation remain company-scoped');
	$conf->entity = 2;
	$service->cancel($cost, $id);
	allocationCheck(!$service->monthly(2026) && $native->delete($user, true) === 0 && $native->error === 'ErrorRecordHasChildren',
		'cancelled allocations protect cost history and leave the monthly report');
	allocationCheck(allocationDenied($apply), 'a preview predating cancellation cannot be replayed');
	allocationCheck(allocationValue($headers.' AND active IS NULL AND fk_user_cancel=1 AND date_cancel IS NOT NULL') === 1 && allocationValue($lines) === 2
		&& $native->fetch($cost) > 0 && !(int) $native->dispatch && allocationDenied(fn () => $service->cancel($cost, $id)), 'cancellation preserves evidence, resets dispatch and rejects repeats');
	$exact = array($a => '', $b => '100');
	$next = $service->preview($cost, $exact);
	$newId = $service->confirm($cost, $exact, $next['hash']);
	allocationCheck($newId > $id && $service->load($cost)['owner'] === 0 && allocationValue($headers.' AND active=1') === 1
		&& allocationDenied(fn () => $service->cancel($cost, $id)), 'exact reallocation accepts a blank share and resists stale cancellation');
	allocationCheck($financialCounts() === $before, 'no receipts, payments or invoices created');
} finally {
	$db->rollback();
}
allocationCheck(!allocationValue($headers) && !allocationValue($lines), 'outer rollback removed synthetic allocations and lines');
