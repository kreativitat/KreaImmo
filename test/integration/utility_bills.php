<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (PHP_SAPI !== 'cli' || getenv('KREAIMMO_TEST_ALLOW_WRITES') !== '1') {
	exit(2);
}
require __DIR__.'/bootstrap.php';
if ($db->database_name !== 'kreaimmo_clean' || strpos(DOL_DATA_ROOT, '/tmp/kreaimmo-') !== 0) {
	exit(2);
}
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once dirname(__DIR__, 2).'/class/api_kreaimmo.class.php';

function checkUtility($ok)
{
	if (!$ok) {
		throw new RuntimeException('Unexpected utility evidence');
	}
}

function denyUtility($status, $fn)
{
	try {
		$fn();
	} catch (Luracast\Restler\RestException $e) {
		checkUtility($status === $e->getCode());
		return;
	}
	throw new RuntimeException('Missing utility rejection');
}

$conf->modules['categorie'] = 'categorie';
$conf->modules['fournisseur'] = 'fournisseur';
$user->admin = 0;
$user->rights = (object) array(
	'kreaimmo' => (object) array('immocompteur' => (object) array('read' => 1, 'write' => 1)),
	'societe' => (object) array('client' => (object) array('voir' => 1)),
	'categorie' => (object) array('lire' => 1, 'creer' => 1),
	'fournisseur' => (object) array('facture' => (object) array('lire' => 1, 'creer' => 1))
);
DolibarrApiAccess::$user = $user;
$api = new KreaImmoApi();
$prefix = MAIN_DB_PREFIX;
$db->begin();
try {
	kreaimmoFixtureQuery("INSERT INTO ".$prefix."c_kreaimmo_immocompteur_type (ref,entity,label,active) VALUES ('TEST',2,'Test',1)");
	$type = (int) $db->last_insert_id($prefix.'c_kreaimmo_immocompteur_type');
	kreaimmoFixtureQuery("INSERT INTO ".$prefix."categorie (entity,label,type,ref_ext) VALUES (2,'Service',21,'kreaimmo:utility:".$type.":TEST')");
	$category = (int) $db->last_insert_id($prefix.'categorie');
	kreaimmoFixtureQuery("INSERT INTO ".$prefix."societe (nom,entity) VALUES ('Synthetic supplier',2)");
	$soc = (int) $db->last_insert_id($prefix.'societe');
	$ids = array();
	foreach (array(2, 2, 3, 2) as $key => $entity) {
		$status = $key === 3 ? 0 : 1;
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."facture_fourn (ref,ref_supplier,entity,fk_soc,datef,total_ttc,fk_statut) VALUES ('Q".$key."','B".$key."',".$entity.",".$soc.",'2026-01-03',10.50,".$status.")");
		$ids[] = (int) $db->last_insert_id($prefix.'facture_fourn');
	}
	$data = array('dry_run' => true, 'confirm' => true, 'supplier_invoice_ids' => array($ids[1], $ids[0]));
	denyUtility(403, fn() => $api->linkUtilityBills($type, array('supplier_invoice_ids' => array($ids[2])) + $data));
	denyUtility(409, fn() => $api->linkUtilityBills($type, array('supplier_invoice_ids' => array($ids[3])) + $data));
	denyUtility(400, fn() => $api->linkUtilityBills($type, array('supplier_invoice_ids' => array($ids[0], $ids[0])) + $data));
	$user->rights->fournisseur->facture->creer = 0;
	denyUtility(403, fn() => $api->linkUtilityBills($type, $data));
	$user->rights->fournisseur->facture->creer = 1;
	$user->rights->societe->client->voir = 0;
	denyUtility(403, fn() => $api->linkUtilityBills($type, $data));
	$user->rights->societe->client->voir = 1;
	$preview = $api->linkUtilityBills($type, $data);
	checkUtility($preview['category_id'] === $category && $api->getUtilityBills($type)['items'] === array());
	$data['dry_run'] = false;
	denyUtility(400, fn() => $api->linkUtilityBills($type, $data));
	$data['expected_hash'] = $preview['expected_hash'];
	kreaimmoFixtureQuery("UPDATE ".$prefix."facture_fourn SET total_ttc=11 WHERE rowid=".$ids[1]);
	denyUtility(409, fn() => $api->linkUtilityBills($type, $data));
	checkUtility(!$api->getUtilityBills($type)['items']);
	kreaimmoFixtureQuery("UPDATE ".$prefix."facture_fourn SET total_ttc=10.50 WHERE rowid=".$ids[1]);
	$applied = $api->linkUtilityBills($type, $data);
	checkUtility($applied['after'] === $preview['after'] && $applied['status'] === 'confirmed');
	checkUtility($api->getUtilityBills($type, 0, implode(',', $data['supplier_invoice_ids']))['items'] === $preview['after']);
	denyUtility(409, fn() => $api->linkUtilityBills($type, $data));
	checkUtility(count($api->getUtilityBills($type)['items']) === 2);
	$user->rights->fournisseur->facture->lire = 0;
	denyUtility(403, fn() => $api->getUtilityBills($type));
	echo "Native utility bill tests passed\n";
} finally {
	$db->rollback();
}
