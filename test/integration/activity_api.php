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
require_once dirname(__DIR__, 2).'/class/kreaimmodossier.class.php';

function activityCheck($condition, $message)
{
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function activityDenied($code, callable $call)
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

function activityInsert($table, $values)
{
	global $db;
	kreaimmoFixtureQuery('INSERT INTO '.MAIN_DB_PREFIX.$table.' '.$values);
	return (int) $db->last_insert_id(MAIN_DB_PREFIX.$table);
}

/** Synthetic parents exercise direct, inherited and dossier-specific ownership. */
function activityParents()
{
	global $db;
	$ref = bin2hex(random_bytes(8));
	$owner = activityInsert('kreaimmo_immoowner', "(entity,ref,date_creation,fk_user_creat,status,firstname,lastname,email) VALUES (2,'".$ref."',NOW(),1,1,'Synthetic','Owner','test@example.invalid')");
	$type = activityInsert('c_kreaimmo_immoproperty_type', "(entity,code,label) VALUES (2,'".$ref."','Synthetic')");
	$property = activityInsert('kreaimmo_immoproperty', "(entity,ref,label,fk_owner,property_type_id,status,date_creation,fk_user_creat) VALUES (2,'".$ref."','Synthetic unit',".$owner.",".$type.",1,NOW(),1)");
	$renter = activityInsert('kreaimmo_immorenter', "(entity,ref,civility_id,status,date_creation,fk_user_creat) VALUES (2,'".$ref."',1,1,NOW(),1)");
	$lease = activityInsert('kreaimmo_immorent', "(entity,ref,fk_property,fk_renter,fk_owner,status,date_creation,fk_user_creat) VALUES (2,'".$ref."',".$property.",".$renter.",".$owner.",1,NOW(),1)");
	$receipt = activityInsert('kreaimmo_immoreceipt', "(entity,ref,fk_rent,fk_property,fk_renter,date_creation,fk_user_creat) VALUES (2,'".$ref."',".$lease.",".$property.",".$renter.",NOW(),1)");
	$payment = activityInsert('kreaimmo_immopayment', "(entity,ref,fk_receipt,fk_payment,status,date_payment,date_creation,fk_user_creat) VALUES (2,'".$ref."',".$receipt.",1,1,NOW(),NOW(),1)");
	$cost = activityInsert('kreaimmo_immocost', "(entity,ref,fk_property,status,date_start,date_end,date_creation,fk_user_creat) VALUES (2,'".$ref."',".$property.",1,CURDATE(),CURDATE(),NOW(),1)");
	$building = activityInsert('kreaimmo_building', "(label,fk_property) VALUES ('Synthetic',".$property.")");
	$meter = activityInsert('kreaimmo_immocompteur', "(ref,fk_immoproperty,date_relever,date_creation,fk_user_creat) VALUES ('".$ref."',".$property.",CURDATE(),NOW(),1)");
	$register = new KreaImmoDossier($db);
	$base = array('title' => 'Synthetic', 'start_on' => '2025-01-01', 'end_on' => '2025-12-31');
	$policy = $register->create($property, 'policy', $base + array('category' => 'multi', 'party' => 'Test', 'reference_no' => $ref,
		'fire_unit' => 'yes', 'fire_common' => 'unknown'), bin2hex(random_bytes(16)));
	$fee = $register->create($property, 'fee', $base + array('category' => 'quota', 'amount_cents' => '10.05', 'due_on' => '2025-03-01'), bin2hex(random_bytes(16)));
	$matter = $register->create($property, 'matter', $base + array('category' => 'minutes'), bin2hex(random_bytes(16)));
	return array('owners' => $owner, 'properties' => $property, 'renters' => $renter, 'leases' => $lease, 'receipts' => $receipt,
		'payments' => $payment, 'costs' => $cost, 'buildings' => $building, 'meters' => $meter, 'insurance' => $policy,
		'condo_fees' => $fee, 'condo_matters' => $matter);
}

function activityEnvelope($result, $resource, $id)
{
	activityCheck($result['schema'] === 'kreaimmo_activity_v1' && $result['entity_id'] === 2
		&& $result['resource'] === $resource && $result['record_id'] === $id, 'Unexpected activity identity');
}

function activityCount()
{
	global $db;
	return (int) $db->fetch_object(kreaimmoFixtureQuery('SELECT COUNT(*) AS n FROM '.MAIN_DB_PREFIX.'kreaimmo_activity'))->n;
}

/** Match the fixed projection through preview, append and independent detail read. */
function activityAppend($resource, $id, $fields, $canonicalUrl = null)
{
	global $api;
	$count = activityCount();
	$request = array('fields' => $fields, 'dry_run' => true, 'confirm' => true);
	$preview = $api->logActivity($resource, $id, $request);
	activityEnvelope($preview, $resource, $id);
	$expected = array('id' => 0, 'entity' => 2, 'resource' => $resource, 'record_id' => $id,
		'kind' => $fields['kind'], 'title' => $fields['title'], 'body' => $fields['body'] ?? null,
		'occurred_on' => $fields['occurred_on'] ?? null, 'url' => $canonicalUrl ?? $fields['url'] ?? null,
		'communication_id' => $fields['communication_id'] ?? null);
	$projected = $preview['item'];
	ksort($expected);
	ksort($projected);
	activityCheck($preview['dry_run'] === true && $projected === $expected && preg_match('/^[0-9a-f]{64}$/D', $preview['expected_hash'])
		&& activityCount() === $count, 'Invalid activity preview for '.$resource);
	$request['dry_run'] = false;
	activityDenied(400, fn () => $api->logActivity($resource, $id, $request));
	activityDenied(409, fn () => $api->logActivity($resource, $id, $request + array('expected_hash' => str_repeat('0', 64))));
	$request['expected_hash'] = $preview['expected_hash'];
	$applied = $api->logActivity($resource, $id, $request);
	activityEnvelope($applied, $resource, $id);
	$item = $applied['item'];
	$preview['item']['id'] = $item['id'];
	$detail = $api->getActivity($resource, $id, $item['id']);
	activityEnvelope($detail, $resource, $id);
	activityCheck($applied['dry_run'] === false && $applied['expected_hash'] === $request['expected_hash']
		&& is_int($item['id']) && $item['id'] > 0 && $item === $preview['item'] && $item === $detail['item'], 'Activity readback mismatch for '.$resource);
	activityDenied(409, fn () => $api->logActivity($resource, $id, $request));
	activityCheck(activityCount() === $count + 1, 'Unexpected activity count after replay');
	return $item;
}

$restler = new Luracast\Restler\Restler(false);
$restler->responseFormat = new Luracast\Restler\Format\JsonFormat();
Routes::addAPIClass('KreaImmoApi', Luracast\Restler\Util::getResourcePath('KreaImmoApi', null), 1);
$explorer = new Luracast\Restler\Explorer();
$responses = new ReflectionMethod($explorer, 'responses');
$responses->setAccessible(true);
$note = array('kind' => 'note', 'title' => 'Inspection', 'occurred_on' => '2025-01-05', 'body' => 'Access confirmed');
$body = array('fields' => $note, 'dry_run' => true, 'confirm' => true);
foreach (array(
	array('GET', 'owners/3', 'getActivities', array(), array('owners', 3, 100, 0)),
	array('GET', 'condo_matters/5', 'getActivities', array('limit' => '2', 'page' => '1'), array('condo_matters', 5, 2, 1)),
	array('GET', 'condo_fees/5/7', 'getActivity', array(), array('condo_fees', 5, 7)),
	array('POST', 'properties/3', 'logActivity', array('request_data' => $body), array('properties', 3, $body))
) as list($method, $path, $handler, $params, $expected)) {
	$route = Routes::find('kreaimmoapi/activities/'.$path, $method, 1, $params);
	activityCheck($route->className === 'KreaImmoApi' && $route->methodName === $handler && $route->accessLevel >= 2, 'Missing protected route');
	$arguments = array();
	foreach ($route->metadata['param'] as $i => $parameter) {
		$info = new ValidationInfo($parameter);
		$arguments[] = Validator::validate($route->parameters[$i], $info);
	}
	activityCheck($arguments === $expected, 'Restler parameter mismatch on '.$handler);
	$schema = $responses->invoke($explorer, array('metadata' => $route->metadata));
	activityCheck($schema['200']->schema->type === 'array' && json_encode($schema) !== false, 'Invalid Swagger response');
}

$api = new KreaImmoApi();
$user->admin = 0;
$user->rights->kreaimmo = new stdClass();
foreach (array('owner', 'property', 'renter', 'rent', 'receipt', 'payment', 'cost', 'immocompteur', 'dossier') as $domain) {
	$user->rights->kreaimmo->$domain = (object) array('read' => 1, 'write' => 1);
}
$user->rights->societe = (object) array('client' => (object) array('voir' => 1));
DolibarrApiAccess::$user = $user;
$baseline = activityCount();
$table = MAIN_DB_PREFIX.'kreaimmo_activity';
$keys = $db->query("SELECT COUNT(*) AS n FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE constraint_schema=DATABASE() AND table_name='".$table."'");
activityCheck($keys && (int) $db->fetch_object($keys)->n === 11, 'Expected all restrictive activity keys after replay');
$keys = $db->query("SHOW INDEX FROM ".$table." WHERE Key_name='uk_ki_activity_request' AND Non_unique=0");
activityCheck($keys && $db->num_rows($keys) === 2, 'Expected the activity replay index');
activityCheck($db->begin(), 'Fixture transaction failed');
try {
	$ids = activityParents();
	$property = $ids['properties'];
	$other = activityInsert('kreaimmo_immoowner', "(entity,ref,date_creation,fk_user_creat,status,firstname,lastname,email) VALUES (2,'".bin2hex(random_bytes(8))."',NOW(),1,1,'Second','Owner','test2@example.invalid')");
	$preview = array('dry_run' => true, 'confirm' => true);
	$drive = array('kind' => 'drive', 'title' => 'Evidence', 'url' => 'https://drive.google.com/file/d/abcDEF_123456/view');
	$link = $preview + array('fields' => $drive);
	DolibarrApiAccess::$user = null;
	activityDenied(401, fn () => $api->getActivities('properties', $property));
	DolibarrApiAccess::$user = clone $user;
	DolibarrApiAccess::$user->id = 2;
	activityDenied(403, fn () => $api->logActivity('properties', $property, $body));
	DolibarrApiAccess::$user = $user;
	$user->socid = 17;
	activityDenied(403, fn () => $api->getActivities('properties', $property));
	$user->socid = 0;
	$user->rights->kreaimmo->property->read = 0;
	activityDenied(403, fn () => $api->getActivities('properties', $property));
	activityDenied(403, fn () => $api->getActivities('insurance', $ids['insurance']));
	$user->rights->kreaimmo->property->read = 1;
	$user->rights->kreaimmo->property->write = 0;
	activityDenied(403, fn () => $api->logActivity('properties', $property, $body));
	$user->rights->kreaimmo->property->write = 1;
	$user->rights->kreaimmo->read = 1;
	$user->rights->kreaimmo->dossier->read = 0;
	activityDenied(403, fn () => $api->getActivities('condo_fees', $ids['condo_fees']));
	$user->rights->kreaimmo->dossier->read = 1;
	unset($user->rights->kreaimmo->read);
	$user->rights->kreaimmo->write = 1;
	$user->rights->kreaimmo->dossier->write = 0;
	activityDenied(403, fn () => $api->logActivity('insurance', $ids['insurance'], $link));
	$user->rights->kreaimmo->dossier->write = 1;
	unset($user->rights->kreaimmo->write);
	$user->rights->societe->client->voir = 0;
	activityDenied(404, fn () => $api->getActivities('renters', $ids['renters']));
	$user->rights->societe->client->voir = 1;
	activityDenied(400, fn () => $api->getActivities('owners', $ids['owners'], 201));
	activityDenied(400, fn () => $api->getActivities('owners', $ids['owners'], 1, 1001));
	activityDenied(400, fn () => $api->getActivity('owners', $ids['owners'], 0));
	activityDenied(400, fn () => $api->logActivity('properties', $property, array('confirm' => false) + $body));
	activityDenied(400, fn () => $api->logActivity('properties', $property, array('dry_run' => 'false') + $body));
	foreach (array('entity' => 3, 'kind' => 'send', 'title' => ' ', 'body' => '<b>HTML</b>', 'occurred_on' => '2025-02-29',
		'url' => $drive['url'], 'communication_id' => 9) as $key => $value) {
		$invalid = $preview + array('fields' => array($key => $value) + $note);
		activityDenied(400, fn () => $api->logActivity('properties', $property, $invalid));
	}
	foreach (array('http://drive.google.com/file/d/abcDEF_123456/view', 'https://drive.google.com.invalid/file/d/abcDEF_123456/view',
		'https://user@drive.google.com/file/d/abcDEF_123456/view', 'https://docs.google.com/document/d/short/edit',
		'https://drive.google.com/drive/folders/abcDEF_123456', $drive['url'].'?usp=sharing&usp=sharing',
		$drive['url'].'?unknown=yes', $drive['url'].'#fragment', $drive['url'].'/../view') as $invalidUrl) {
		$invalid = $preview + array('fields' => array('url' => $invalidUrl) + $drive);
		activityDenied(400, fn () => $api->logActivity('properties', $property, $invalid));
	}
	activityCheck(activityCount() === $baseline, 'A denied request persisted evidence');

	// Logging never invokes an email provider or opens the submitted URL.
	$pending = $api->logActivity('properties', $property, $body);
	$stale = array('dry_run' => false, 'expected_hash' => $pending['expected_hash']) + $body;
	$changed = array('fields' => array('title' => 'Unreviewed change') + $note) + $stale;
	activityDenied(409, fn () => $api->logActivity('properties', $property, $changed));
	$email = activityAppend('properties', $property, array('kind' => 'email', 'title' => 'Inspection correspondence') + $note);
	activityDenied(409, fn () => $api->logActivity('properties', $property, $stale));
	$ownerNote = activityAppend('owners', $ids['owners'], $note);
	activityAppend('renters', $ids['renters'], array('kind' => 'event') + $note);
	activityAppend('leases', $ids['leases'], $note);
	$attached = array('communication_id' => $email['id'], 'url' => 'https://drive.google.com/open?id=abcDEF_123456&usp=sharing&resourcekey=0-xyz') + $drive;
	$file = activityAppend('properties', $property, $attached, $drive['url'].'?resourcekey=0-xyz');
	$first = $api->getActivities('properties', $property, 1, 0);
	$next = $api->getActivities('properties', $property, 1, 1);
	activityEnvelope($first, 'properties', $property);
	activityCheck($first['limit'] === 1 && $first['page'] === 0 && $first['items'] === array($email) && $first['has_more'] === true
		&& $next['page'] === 1 && $next['items'] === array($file) && $next['has_more'] === false, 'Activity pagination mismatch');
	activityDenied(404, fn () => $api->getActivity('owners', $other, $ownerNote['id']));
	activityDenied(404, fn () => $api->getActivity('owners', $ids['owners'], $file['id']));
	foreach (array($ownerNote['id'], $file['id']) as $reference) {
		$invalid = $preview + array('fields' => array('communication_id' => $reference) + $drive);
		activityDenied(404, fn () => $api->logActivity('properties', $property, $invalid));
	}
	$wrongOwner = $preview + array('fields' => array('communication_id' => $ownerNote['id']) + $drive);
	activityDenied(404, fn () => $api->logActivity('owners', $other, $wrongOwner));

	foreach ($ids as $resource => $id) {
		if (!in_array($resource, array('properties', 'owners', 'renters', 'leases'), true)) {
			activityDenied(400, fn () => $api->logActivity($resource, $id, $body));
		}
		$url = 'https://docs.google.com/document/d/abcDEF_123456_'.$resource.'/edit';
		$item = activityAppend($resource, $id, array('url' => $url.'?usp=drive_link') + $drive, $url);
		$page = $api->getActivities($resource, $id);
		activityCheck(end($page['items']) === $item, 'Missing Drive link for '.$resource);
	}
	$building = new KreaImmoBuilding($db);
	activityCheck($building->fetch($ids['buildings']) > 0, 'Unable to load activity parent');
	activityCheck($building->delete($user) === 0 && $building->error === 'ErrorRecordHasChildren', 'Activity deletion guard failed');
	activityCheck($api->getActivities('buildings', $ids['buildings'])['items'], 'Blocked delete lost history');
	activityDenied(404, fn () => $api->getActivities('insurance', $ids['condo_fees']));
	foreach (array('insurance', 'condo_fees', 'condo_matters') as $resource) {
		$detail = $api->getDossier($resource, $ids[$resource]);
		activityCheck($detail['record']['drive_links'] === 1 && !$detail['files'], 'Drive references must remain external');
		activityCheck(!$api->getDossiers($resource, 100, 0, $property, 'missing')['items'], 'Drive evidence missing from filter');
	}
	$register = new KreaImmoDossier($db);
	$register->change($ids['condo_matters'], 1, 'archive');
	activityDenied(409, fn () => $api->logActivity('condo_matters', $ids['condo_matters'], $link));
	$conf->entity = 3;
	foreach ($ids as $resource => $id) {
		activityDenied(404, fn () => $api->getActivities($resource, $id));
		activityDenied(404, fn () => $api->logActivity($resource, $id, $link));
	}
	activityDenied(404, fn () => $api->getActivity('properties', $property, $file['id']));
	$conf->entity = 2;
	kreaimmoFixtureQuery('UPDATE '.MAIN_DB_PREFIX.'kreaimmo_immoproperty SET entity=3 WHERE rowid='.$property);
	foreach (array('insurance', 'buildings', 'meters') as $resource) {
		activityDenied(404, fn () => $api->getActivities($resource, $ids[$resource]));
	}
} finally {
	while ($db->transaction_opened > 0) {
		$db->rollback();
	}
}
activityCheck(activityCount() === $baseline, 'Activity rollback mismatch');
print "Native activity API tests passed\n";
