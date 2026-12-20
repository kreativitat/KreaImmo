<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\Data\ValidationInfo;
use Luracast\Restler\Data\Validator;
use Luracast\Restler\RestException;
use Luracast\Restler\Routes;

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
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once dirname(__DIR__, 2).'/class/api_kreaimmo.class.php';
require_once dirname(__DIR__, 2).'/class/kreaimmodossierfields.class.php';

function checkDossierApi($condition, $message)
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function denyDossierApi($code, callable $call)
{
	try {
		$call();
	} catch (RestException $error) {
		if ($error->getCode() === $code) {
			return;
		}
		throw $error;
	}
	throw new RuntimeException('Expected HTTP '.$code);
}

function dossierCounts()
{
	global $db;
	$counts = array();
	foreach (array('dossier', 'dossier_history', 'dossier_file') as $table) {
		$counts[] = (int) $db->fetch_object(kreaimmoFixtureQuery('SELECT COUNT(*) AS n FROM '.MAIN_DB_PREFIX.'kreaimmo_'.$table))->n;
	}
	return $counts;
}

/** Match both projections and read back durable state within the outer synthetic transaction. */
function applyDossierApi($resource, $request)
{
	global $api;
	$before = isset($request['record_id']) ? $api->getDossier($resource, $request['record_id'])['record'] : null;
	$counts = dossierCounts();
	$preview = $api->manageDossier($resource, $request);
	checkDossierApi($preview['schema'] === 'kreaimmo_dossier_v1' && $preview['entity_id'] === 2 && $preview['resource'] === $resource
		&& $preview['operation'] === $request['operation'] && $preview['dry_run'] === true && $preview['before'] === $before
		&& preg_match('/^[0-9a-f]{64}$/D', $preview['expected_hash']), 'Unexpected preview contract');
	checkDossierApi($counts === dossierCounts() && (!$before || $api->getDossier($resource, $before['id'])['record'] === $before), 'Preview wrote data');
	$request['dry_run'] = false;
	denyDossierApi(400, fn () => $api->manageDossier($resource, $request));
	denyDossierApi(409, fn () => $api->manageDossier($resource, $request + array('expected_hash' => str_repeat('0', 64))));
	$request['expected_hash'] = $preview['expected_hash'];
	$applied = $api->manageDossier($resource, $request);
	$row = $applied['after'];
	$id = $row['id'];
	checkDossierApi($applied['dry_run'] === false && $applied['before'] === $before && $applied['expected_hash'] === $request['expected_hash']
		&& is_int($id) && $id > 0 && $preview['after']['id'] === ($before['id'] ?? 0)
		&& $row['revision'] === ($before['revision'] ?? 0) + 1 && $row['currency'] === 'EUR' && $row['entity'] === 2, 'Unexpected apply contract');
	$preview['after']['id'] = $id;
	$detail = $api->getDossier($resource, $id);
	checkDossierApi($detail['schema'] === 'kreaimmo_record_v1' && $detail['entity_id'] === 2 && $detail['resource'] === $resource
		&& $row === $preview['after'] && $detail['record'] === $row, 'Apply, preview and detail disagree');
	return $row;
}

// Exercise the installed router and its handling of typed, omitted and body parameters.
$restler = new Luracast\Restler\Restler(false);
$restler->responseFormat = new Luracast\Restler\Format\JsonFormat();
Routes::addAPIClass('KreaImmoApi', Luracast\Restler\Util::getResourcePath('KreaImmoApi', null), 1);
$explorer = new Luracast\Restler\Explorer();
$responses = new ReflectionMethod($explorer, 'responses');
$responses->setAccessible(true);
$body = array('operation' => 'archive', 'record_id' => 7, 'fields' => array(), 'confirm' => true, 'dry_run' => true);
foreach (array(
	array('GET', 'insurance', 'getDossiers', array(), array('insurance', 100, 0, null, null)),
	array('GET', 'condo_fees', 'getDossiers', array('limit' => '1', 'page' => '2', 'property_id' => '7', 'status' => 'missing'), array('condo_fees', 1, 2, 7, 'missing')),
	array('GET', 'condo_matters/7', 'getDossier', array(), array('condo_matters', 7)),
	array('POST', 'condo_matters', 'manageDossier', array('request_data' => $body), array('condo_matters', $body))
) as list($method, $path, $handler, $params, $expected)) {
	$route = Routes::find('kreaimmoapi/dossiers/'.$path, $method, 1, $params);
	checkDossierApi($route->className === 'KreaImmoApi' && $route->methodName === $handler && $route->accessLevel >= 2, 'Missing protected route');
	$arguments = array();
	foreach ($route->metadata['param'] as $i => $parameter) {
		$info = new ValidationInfo($parameter);
		$arguments[] = Validator::validate($route->parameters[$i], $info);
	}
	checkDossierApi($arguments === $expected, 'Restler parameter mismatch on '.$handler);
	$schema = $responses->invoke($explorer, array('metadata' => $route->metadata));
	checkDossierApi($schema['200']->schema->type === 'array' && json_encode($schema) !== false, 'Invalid Swagger response');
}

$api = new KreaImmoApi();
$user->admin = 0;
$user->rights->kreaimmo = (object) array('read' => 1, 'write' => 1);
DolibarrApiAccess::$user = null;
denyDossierApi(401, fn () => $api->getDossiers('insurance'));
DolibarrApiAccess::$user = $user;
denyDossierApi(403, fn () => $api->getDossiers('insurance'));
$user->rights->kreaimmo = (object) array('dossier' => (object) array('read' => 1, 'write' => 1));
denyDossierApi(403, fn () => $api->getDossiers('insurance'));
$user->rights->kreaimmo->property = (object) array('read' => 1);
$user->socid = 17;
denyDossierApi(403, fn () => $api->getDossiers('insurance'));
$user->socid = 0;
unset($conf->modules['kreaimmo']);
denyDossierApi(403, fn () => $api->getDossiers('insurance'));
$conf->modules['kreaimmo'] = 'kreaimmo';
denyDossierApi(400, fn () => $api->getDossiers('insurance', 201));
denyDossierApi(400, fn () => $api->getDossiers('insurance', 1, 1001));
denyDossierApi(400, fn () => $api->getDossiers('insurance', 1, 0, -1));
denyDossierApi(400, fn () => $api->getDossiers('insurance', 1, 0, null, 'invalid'));

$prefix = MAIN_DB_PREFIX.'kreaimmo_';
$baseline = dossierCounts();
$token = bin2hex(random_bytes(8));
checkDossierApi($db->begin(), 'Fixture transaction failed');
try {
	foreach (array(2, 3) as $company) {
		$ref = $token.'-'.$company;
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."immoowner (entity,ref,date_creation,fk_user_creat,status,firstname,lastname,email) VALUES (".$company.",'".$ref."',NOW(),1,1,'Synthetic','Owner','test@example.invalid')");
		$owner = (int) $db->last_insert_id($prefix.'immoowner');
		kreaimmoFixtureQuery("INSERT INTO ".MAIN_DB_PREFIX."c_kreaimmo_immoproperty_type (entity,code,label) VALUES (".$company.",'".$ref."','Synthetic')");
		$type = (int) $db->last_insert_id(MAIN_DB_PREFIX.'c_kreaimmo_immoproperty_type');
		kreaimmoFixtureQuery("INSERT INTO ".$prefix."immoproperty (entity,ref,label,fk_owner,property_type_id,status,date_creation,fk_user_creat) VALUES (".$company.",'".$ref."','Synthetic unit',".$owner.",".$type.",1,NOW(),1)");
		$properties[$company] = (int) $db->last_insert_id($prefix.'immoproperty');
	}
	$property = $properties[2];
	$preview = array('dry_run' => true, 'confirm' => true);
	$create = array('operation' => 'create') + $preview;
	$fee = array('fk_property' => $property, 'title' => 'Test fee', 'category' => 'quota', 'start_on' => '2024-01-01', 'end_on' => '2024-01-31',
		'due_on' => '2024-01-15', 'amount' => '101.05', 'paid' => '60.10', 'paid_on' => '2024-01-11', 'reserve' => '10.05', 'notes' => 'First instalment');
	$newFee = $create + array('fields' => $fee);
	$user->rights->kreaimmo->dossier->write = 0;
	denyDossierApi(403, fn () => $api->manageDossier('condo_fees', $newFee));
	$user->rights->kreaimmo->dossier->write = 1;
	denyDossierApi(403, fn () => $api->manageDossier('condo_fees', $create + array('fields' => array('fk_property' => $properties[3]) + $fee)));
	denyDossierApi(400, fn () => $api->manageDossier('condo_fees', array('confirm' => false) + $newFee));
	foreach (array('entity' => 3, 'amount_cents' => '1', 'amount' => '1.999', 'reserve' => '102.00', 'paid' => '102.05', 'due_on' => '2025-02-29') as $field => $invalid) {
		denyDossierApi(400, fn () => $api->manageDossier('condo_fees', $create + array('fields' => array($field => $invalid) + $fee)));
	}
	$hash = $api->manageDossier('condo_fees', $newFee)['expected_hash'];
	$apply = array('dry_run' => false, 'expected_hash' => $hash) + $newFee;
	denyDossierApi(409, fn () => $api->manageDossier('condo_fees', array('fields' => array('amount' => '102.00') + $fee) + $apply));
	$row = applyDossierApi('condo_fees', $newFee);
	$id = $row['id'];
	denyDossierApi(409, fn () => $api->manageDossier('condo_fees', $apply));
	checkDossierApi($row['amount'] === '101.05' && $row['paid'] === '60.10' && $row['reserve'] === '10.05'
		&& $row['next_on'] === $fee['due_on'] && $row['fk_property'] === $property && $row['archived'] === false, 'Partial payment mismatch');
	denyDossierApi(404, fn () => $api->getDossier('insurance', $id));
	foreach (array('active', 'missing', 'outstanding', 'overdue') as $status) {
		$list = $api->getDossiers('condo_fees', 1, 0, $property, $status);
		checkDossierApi($list['schema'] === 'kreaimmo_records_v1' && $list['entity_id'] === 2 && $list['resource'] === 'condo_fees'
			&& $list['items'] === array($row) && $list['has_more'] === false && $list['limit'] === 1 && $list['page'] === 0
			&& (array) $list['filters'] == array('property_id' => $property, 'status' => $status), 'Unexpected '.$status.' selection');
	}

	$edit = $preview + array('record_id' => $id, 'operation' => 'update', 'fields' => array('paid' => '101.05', 'notes' => null));
	denyDossierApi(400, fn () => $api->manageDossier('condo_fees', array('fields' => array('fk_property' => $properties[3])) + $edit));
	$stale = array('dry_run' => false, 'expected_hash' => $api->manageDossier('condo_fees', $edit)['expected_hash']) + $edit;
	$paid = applyDossierApi('condo_fees', $edit);
	denyDossierApi(409, fn () => $api->manageDossier('condo_fees', $stale));
	checkDossierApi($paid['paid'] === $paid['amount'] && $paid['notes'] === null && $paid['next_on'] === null
		&& $paid['reserve'] === $row['reserve'] && !$api->getDossiers('condo_fees', 1, 0, $property, 'outstanding')['items'], 'Sparse settlement mismatch');
	$transition = $preview + array('record_id' => $id, 'fields' => array());
	$archived = applyDossierApi('condo_fees', array('operation' => 'archive') + $transition);
	checkDossierApi($archived['archived'] === true && !$api->getDossiers('condo_fees', 1, 0, $property)['items']
		&& $api->getDossiers('condo_fees', 1, 0, $property, 'archive')['items'] === array($archived), 'Archive visibility mismatch');
	denyDossierApi(409, fn () => $api->manageDossier('condo_fees', $edit));
	$reopened = applyDossierApi('condo_fees', array('operation' => 'restore') + $transition);
	checkDossierApi(!$reopened['archived'] && $reopened['revision'] === 4 && dossierCounts()[1] === $baseline[1] + 3, 'History mismatch');

	$review = KreaImmoDossierFields::today()->modify('+7 days')->format('Y-m-d');
	$policy = array('fk_property' => $property, 'title' => 'Cover', 'reference_no' => $token, 'party' => 'Synthetic insurer',
		'category' => 'multi', 'fire_unit' => 'yes', 'fire_common' => 'unknown', 'capital' => '123456.78', 'review_on' => $review,
		'start_on' => '2024-01-01', 'end_on' => KreaImmoDossierFields::today()->modify('+1 year')->format('Y-m-d'));
	$insurance = applyDossierApi('insurance', $create + array('fields' => $policy));
	checkDossierApi($insurance['capital'] === '123456.78' && $insurance['next_on'] === $review && $insurance['fire_common'] === 'unknown'
		&& $api->getDossiers('insurance', 1, 0, $property, 'soon')['items'] === array($insurance), 'Insurance review mismatch');
	$matter = array('fk_property' => $property, 'category' => 'minutes', 'start_on' => '2024-01-01');
	$first = applyDossierApi('condo_matters', $create + array('fields' => array('title' => 'First minutes') + $matter));
	$second = applyDossierApi('condo_matters', $create + array('fields' => array('title' => 'Second minutes') + $matter));
	$page = $api->getDossiers('condo_matters', 1, 0, $property);
	$next = $api->getDossiers('condo_matters', 1, 1, $property);
	checkDossierApi($page['items'] === array($first) && $page['has_more'] === true && $next['items'] === array($second)
		&& $next['has_more'] === false && !array_key_exists('amount', $first), 'Matter pagination or projection mismatch');

	// Synthetic metadata exercises the API boundary without creating uploads.
	$files = array();
	for ($i = 1; $i <= 101; $i++) {
		$files[] = "(".$first['id'].",'minutes-".$i.".pdf','".bin2hex(random_bytes(16))."','".bin2hex(random_bytes(32))."',42,NOW(),1)";
	}
	kreaimmoFixtureQuery('INSERT INTO '.$prefix.'dossier_file (fk_dossier,filename,storage_key,digest,bytes,date_creation,fk_user_creat) VALUES '.implode(',', $files));
	$detail = $api->getDossier('condo_matters', $first['id']);
	checkDossierApi($detail['record']['attachments'] === 101 && count($detail['files']) === 100 && $detail['files_has_more'] === true
		&& $api->getDossiers('condo_matters', 2, 0, $property, 'missing')['items'] === array($second)
		&& !$api->getDossier('condo_matters', $second['id'])['files'], 'File scope or bound mismatch');
	foreach ($detail['files'] as $file) {
		checkDossierApi(count($file) === 3 && is_int($file['id']) && $file['bytes'] === 42 && preg_match('/^minutes-[0-9]+\.pdf$/D', $file['filename']), 'Unexpected private file metadata');
	}
	$conf->entity = 3;
	denyDossierApi(404, fn () => $api->getDossier('condo_matters', $first['id']));
	denyDossierApi(404, fn () => $api->manageDossier('condo_fees', $edit));
	checkDossierApi(!$api->getDossiers('condo_matters')['items'], 'Foreign matters exposed');
	$conf->entity = 2;
	kreaimmoFixtureQuery('UPDATE '.$prefix.'immoproperty SET entity=3 WHERE rowid='.$property);
	denyDossierApi(404, fn () => $api->getDossier('condo_matters', $first['id']));
	checkDossierApi(!$api->getDossiers('insurance')['items'], 'Mismatched property exposed');
} finally {
	while ($db->transaction_opened > 0) {
		$db->rollback();
	}
}
checkDossierApi(dossierCounts() === $baseline, 'Fixture rollback mismatch');
print "Native dossier API tests passed\n";
