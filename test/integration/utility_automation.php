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
require_once dirname(__DIR__, 2).'/class/kreaimmoutilityautomation.class.php';
require_once dirname(__DIR__, 2).'/core/triggers/interface_99_modKreaImmo_KreaImmoTriggers.class.php';

function utilityAssert($ok, $what)
{
	if (!$ok) {
		throw new RuntimeException($what);
	}
}

function utilityInsert($table, $values)
{
	global $db;
	kreaimmoFixtureQuery("INSERT INTO ".MAIN_DB_PREFIX.$table." ".$values);
	return (int) $db->last_insert_id(MAIN_DB_PREFIX.$table);
}

function utilityInvoice($supplier, $products, $status = 1, $entity = 2, $type = 0)
{
	global $today;
	$ref = 'B'.bin2hex(random_bytes(5));
	$id = utilityInsert('facture_fourn', "(entity,ref,ref_supplier,fk_soc,datef,date_valid,fk_statut,type,total_ttc) VALUES (".$entity.",'".$ref."','Test',".$supplier.",'".$today."','".$today."',".$status.",".$type.",12.34)");
	foreach ($products as $product) {
		utilityInsert('facture_fourn_det', '(fk_facture_fourn,fk_product) VALUES ('.$id.','.$product.')');
	}
	return $id;
}

$conf->modules += array('categorie' => 'categorie', 'fournisseur' => 'fournisseur', 'cron' => 'cron');
$user->rights = (object) array(
	'kreaimmo' => (object) array('immocompteur' => (object) array('read' => 1, 'write' => 1)),
	'societe' => (object) array('client' => (object) array('voir' => 1)),
	'categorie' => (object) array('lire' => 1, 'creer' => 1),
	'cron' => (object) array('create' => 1, 'write' => 1),
	'fournisseur' => (object) array('facture' => (object) array('lire' => 1, 'creer' => 1))
);
$today = substr($db->idate(dol_now()), 0, 10);
$prefix = MAIN_DB_PREFIX;
$db->begin();
try {
	$products = $productIds = $categories = array();
	foreach (array('WATER', 'GAS', 'ELECTRICITY', 'ADJUSTMENT') as $service) {
		$p = utilityInsert('product', "(entity,ref,label,tobuy) VALUES (2,'P-".$service."','".$service."',1)");
		$products[$p] = array('service' => $service, 'ref' => 'P-'.$service, 'label' => $service);
		$productIds[$service] = $p;
		if ($service !== 'ADJUSTMENT') {
			$m = utilityInsert('c_kreaimmo_immocompteur_type', "(entity,ref,label,active) VALUES (2,'".$service."','".$service."',1)");
			$categories[$service] = utilityInsert('categorie', "(entity,label,type,ref_ext) VALUES (2,'".$service."',21,'kreaimmo:utility:".$m.":".$service."')");
		}
	}
	$water = $productIds['WATER'];
	$gas = $productIds['GAS'];
	$electric = $productIds['ELECTRICITY'];
	$soc = utilityInsert('societe', "(entity,nom) VALUES (2,'Utility')");
	$another = utilityInsert('societe', "(entity,nom) VALUES (2,'Other')");
	$hints = array($soc => array('WATER'));
	$line = (object) array('fk_product' => $gas, 'product_ref' => 'P-GAS', 'product_label' => 'GAS',
		'tobuy' => 1, 'description' => '', 'label' => '');
	$testRules = array('products' => $products, 'suppliers' => array());
	utilityAssert(KreaImmoUtilityMatcher::decide($testRules, $another, 'Águas', '', array($line), array())[0] === 'review', 'Supplier conflict');
	utilityAssert(KreaImmoUtilityMatcher::decide($testRules, $another, 'Vendor', 'A<br>Água', array($line), array())[0] === 'review', 'HTML conflict');
	$existing = utilityInvoice($soc, array($water));
	$draft = utilityInvoice($soc, array($water), 0);
	$worker = new KreaImmoUtilityAutomation($db);
	$job = $worker->enable($products, $hints, $categories);
	utilityAssert($job > 0 && $worker->enable($products, $hints, $categories) === $job, 'Idempotent job setup');
	$original = $user;
	utilityAssert($worker->run() === -1 && $user === $original, 'Scheduler must not inherit stale global rights');
	$grants = array('kreaimmo,immocompteur,read', 'kreaimmo,immocompteur,write', 'societe,client,voir',
		'categorie,lire,', 'categorie,creer,', 'fournisseur,facture,lire', 'fournisseur,facture,creer');
	foreach ($grants as $n => $rule) {
		list($moduleName, $perm, $sub) = explode(',', $rule);
		$right = 950000 + $n;
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."rights_def (id,entity,module,perms,subperms) VALUES (".$right.",2,'".$moduleName."','".$perm."','".$sub."')");
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."user_rights (entity,fk_user,fk_id) VALUES (2,1,".$right.")");
	}
	utilityAssert(!$worker->process()['linked'], 'Earlier same-day approvals and drafts excluded');
	kreaimmoFixtureQuery("UPDATE ".$prefix."facture_fourn SET fk_statut=1 WHERE rowid=".$draft);
	$paid = utilityInvoice($another, array($electric, $electric), 2);
	$supply = utilityInvoice($another, array($gas, $productIds['ADJUSTMENT']));
	$mixed = utilityInvoice($another, array($water, $gas));
	$generic = utilityInvoice($soc, array());
	utilityInvoice($soc, array($electric));
	utilityInvoice($another, array($water, 0));
	utilityInvoice($another, array());
	utilityInvoice($soc, array($water), 1, 3);
	utilityInvoice($soc, array($water), 3);
	utilityInvoice($soc, array($water), 1, 2, 2);
	$manual = utilityInvoice($soc, array($water));
	$conflict = utilityInvoice($soc, array($water));
	$otherTag = utilityInsert('categorie', "(entity,label,type) VALUES (2,'Other',21)");
	foreach (array($manual => $categories['WATER'], $conflict => $categories['GAS'], $draft => $otherTag) as $bill => $tag) {
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."categorie_supplier_invoice (fk_supplier_invoice,fk_categorie) VALUES (".$bill.",".$tag.")");
	}
	$preview = $worker->process();
	utilityAssert($preview === array('linked' => 3, 'review' => 5, 'manual' => 1, 'other' => 1, 'skipped' => 0, 'failed' => 0), 'Unexpected preview '.json_encode($preview));
	utilityAssert(!$worker->pending() && $worker->run() === 0 && json_decode($worker->output, true) === $preview && $user === $original, 'Preview or native write mismatch');
	utilityAssert(count($worker->pending()) === 5 && !array_sum($worker->process(false)), 'Review or retry mismatch');
	foreach (array($draft => 'WATER', $paid => 'ELECTRICITY', $supply => 'GAS') as $bill => $service) {
		$r = kreaimmoFixtureQuery('SELECT fk_categorie FROM '.$prefix.'categorie_supplier_invoice WHERE fk_supplier_invoice='.$bill.' AND fk_categorie='.$categories[$service]);
		utilityAssert($db->num_rows($r) === 1, 'Wrong native association');
	}
	$r = kreaimmoFixtureQuery('SELECT fk_categorie FROM '.$prefix.'categorie_supplier_invoice WHERE fk_supplier_invoice='.$draft);
	utilityAssert($db->num_rows($r) === 2, 'Unrelated category lost');
	kreaimmoFixtureQuery('DELETE FROM '.$prefix.'categorie_supplier_invoice WHERE fk_supplier_invoice='.$paid);
	utilityAssert(!array_sum($worker->process(false)) && count($worker->pending()) === 6, 'Removed tag must stay removed');
	$worker->markReviewed($worker->pending()[0]->rowid);
	utilityAssert(count($worker->pending()) === 5, 'Acknowledgement did not close review');
	$conf->kreaimmo->enabled = 1;
	$trigger = new InterfaceKreaImmoTriggers($db);
	$reset = new FactureFournisseur($db);
	utilityAssert($reset->fetch($draft) > 0, 'Supplier bill fetch failed');
	kreaimmoFixtureQuery("UPDATE ".$prefix."facture_fourn SET fk_statut=0 WHERE rowid=".$draft);
	$trigger->runTrigger('BILL_SUPPLIER_UNVALIDATE', $reset, $user, $langs, $conf);
	utilityAssert(count($worker->pending()) === 5, 'Draft returned to review prematurely');
	kreaimmoFixtureQuery("UPDATE ".$prefix."facture_fourn SET fk_statut=1 WHERE rowid=".$draft);
	utilityAssert(count($worker->pending()) === 6 && !array_sum($worker->process(false)), 'Revalidated bill must await review');
	kreaimmoFixtureQuery("UPDATE ".$prefix."product SET label='Changed' WHERE rowid=".$water);
	utilityInvoice($soc, array($water));
	utilityAssert($worker->process(false)['review'] === 1, 'Changed product must be reviewed');
	$user->admin = 0;
	$user->rights->societe->client->voir = 0;
	utilityAssert(!$worker->pending(), 'Commercially restricted invoice exposed');
	foreach (array('visibility', 'entity', 'access') as $case) {
		if ($case === 'entity') {
			$user->rights->societe->client->voir = 1;
			$worker->entity = 3;
		} elseif ($case === 'access') {
			$worker->entity = 2;
			$user->rights->categorie->creer = 0;
		}
		try {
			$worker->process(false);
			throw new LogicException('Missing denial for '.$case);
		} catch (RuntimeException $expected) {
			utilityAssert(strpos($expected->getMessage(), 'permissions') !== false, 'Unexpected denial');
		}
	}
	echo "Utility automation checks passed\n";
} finally {
	$db->rollback();
}
