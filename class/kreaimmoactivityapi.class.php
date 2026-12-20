<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

/** Append-only communication history and external document references. No delivery or URL fetching. */
final class KreaImmoActivityApi
{
	// Native table suffix, restrictive activity foreign key and native permission family.
	private const PARENTS = array(
		'owners' => array('immoowner', 'fk_owner', 'owner'),
		'buildings' => array('building', 'fk_building', 'property'),
		'properties' => array('immoproperty', 'fk_property', 'property'),
		'renters' => array('immorenter', 'fk_renter', 'renter'),
		'leases' => array('immorent', 'fk_rent', 'rent'),
		'receipts' => array('immoreceipt', 'fk_receipt', 'receipt'),
		'payments' => array('immopayment', 'fk_payment', 'payment'),
		'costs' => array('immocost', 'fk_cost', 'cost'),
		'meters' => array('immocompteur', 'fk_immocompteur', 'immocompteur'),
		'insurance' => array('dossier', 'fk_dossier', 'dossier'),
		'condo_fees' => array('dossier', 'fk_dossier', 'dossier'),
		'condo_matters' => array('dossier', 'fk_dossier', 'dossier'),
	);
	private const COMMUNICATIONS = array('owners', 'properties', 'renters', 'leases');
	private $db;
	private $api;
	private $resource;
	private $id;
	private $entity;
	private $table;
	private $foreignKey;
	private $permission;

	public function __construct($db, $api, $resource, $id)
	{
		global $conf;
		if (!is_string($resource) || !isset(self::PARENTS[$resource])) {
			throw new RestException(400, 'Unknown activity resource');
		}
		$this->db = $db;
		$this->api = $api;
		$this->resource = $resource;
		$this->id = $this->integer($id);
		$this->entity = (int) $conf->entity;
		list($this->table, $this->foreignKey, $this->permission) = self::PARENTS[$resource];
	}

	private function integer($value, $min = 1, $max = 2147483647)
	{
		if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value)
			|| (int) $value < $min || (int) $value > $max) {
			throw new RestException(400, 'Invalid activity identifier or pagination value');
		}
		return (int) $value;
	}

	private function rows($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RestException(500, 'Unable to read activity state');
		}
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	/** Reuse the native API's company, dossier kind, property and commercial visibility checks. */
	private function parentRecord($write = false, $lock = false)
	{
		global $conf, $user;
		$dossier = $this->permission === 'dossier';
		$response = $dossier ? $this->api->getDossier($this->resource, $this->id) : $this->api->getRecord($this->resource, $this->id);
		$record = $response['record'];
		if ($this->entity < 1 || (int) $conf->entity !== $this->entity || $user !== DolibarrApiAccess::$user
			|| $record['entity'] !== $this->entity || $record['id'] !== $this->id || $response['resource'] !== $this->resource) {
			throw new RestException(403, 'Invalid activity context');
		}
		if ($write && !$user->hasRight('kreaimmo', $this->permission, 'write') && ($dossier || !$user->hasRight('kreaimmo', 'write'))) {
			throw new RestException(403, 'Parent record write permission required');
		}
		if ($write && $dossier && $record['archived']) {
			throw new RestException(409, 'Restore the dossier before adding a document reference');
		}
		$property = (int) ($record['fk_property'] ?? $record['fk_immoproperty'] ?? 0);
		if ($property && !$this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaimmo_immoproperty'
			.' WHERE rowid='.$property.' AND entity='.$this->entity.($lock ? ' FOR UPDATE' : ''))) {
			throw new RestException(404, 'Activity parent property not found');
		}
		return $record;
	}

	/** Serialize appends on the actual parent, even before its first activity exists. */
	private function parentVersion($lock)
	{
		$prefix = MAIN_DB_PREFIX.'kreaimmo_';
		$sql = 'SELECT t.rowid'.($this->resource === 'buildings' ? '' : ', t.date_creation, t.tms').' FROM '.$prefix.$this->table.' t';
		$owner = 't';
		if ($this->resource === 'buildings' || $this->resource === 'meters') {
			$field = $this->resource === 'buildings' ? 'fk_property' : 'fk_immoproperty';
			$sql .= ' INNER JOIN '.$prefix.'immoproperty p ON p.rowid=t.'.$field;
			$owner = 'p';
		}
		$actor = DolibarrApiAccess::$user;
		if ($this->resource === 'renters' && !$actor->hasRight('societe', 'client', 'voir')) {
			$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'societe_commerciaux sc ON sc.fk_soc=t.fk_soc AND sc.fk_user='.(int) $actor->id;
		}
		$rows = $this->rows($sql.' WHERE t.rowid='.$this->id.' AND '.$owner.'.entity='.$this->entity.($lock ? ' FOR UPDATE' : ''));
		if (!$rows) {
			throw new RestException(404, 'Activity parent not found');
		}
		return $rows[0];
	}

	private function envelope()
	{
		return array('schema' => 'kreaimmo_activity_v1', 'entity_id' => $this->entity, 'resource' => $this->resource, 'record_id' => $this->id);
	}

	private function scope()
	{
		return ' FROM '.MAIN_DB_PREFIX.'kreaimmo_activity WHERE entity='.$this->entity
			." AND resource='".$this->db->escape($this->resource)."' AND ".$this->foreignKey.'='.$this->id;
	}

	private function items($suffix)
	{
		$sql = 'SELECT rowid, kind, title, body, occurred_on, url, fk_communication'.$this->scope().$suffix;
		$items = array();
		foreach ($this->rows($sql) as $row) {
			$items[] = array('id' => (int) $row->rowid, 'entity' => $this->entity, 'resource' => $this->resource, 'record_id' => $this->id,
				'kind' => $row->kind, 'title' => $row->title, 'body' => $row->body, 'occurred_on' => $row->occurred_on,
				'url' => $row->url, 'communication_id' => $row->fk_communication === null ? null : (int) $row->fk_communication);
		}
		return $items;
	}

	public function listing($limit, $page)
	{
		$this->parentRecord();
		$limit = $this->integer($limit, 1, 200);
		$page = $this->integer($page, 0, 1000);
		$items = $this->items(' ORDER BY rowid ASC'.$this->db->plimit($limit + 1, $page * $limit));
		return $this->envelope() + array('items' => array_slice($items, 0, $limit), 'limit' => $limit,
			'page' => $page, 'has_more' => count($items) > $limit);
	}

	public function detail($activityId)
	{
		$this->parentRecord();
		$items = $this->items(' AND rowid='.$this->integer($activityId));
		if (!$items) {
			throw new RestException(404, 'Activity not found');
		}
		return $this->envelope() + array('item' => $items[0]);
	}

	private function plainText($value, $body = false)
	{
		$pattern = $body ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f<>]/' : '/[\x00-\x1f\x7f<>]/';
		if (!is_string($value) || !preg_match('//u', $value) || preg_match($pattern, $value)
			|| dol_strlen(trim($value)) > ($body ? 4000 : 180) || (!$body && trim($value) === '')) {
			throw new RestException(400, 'Invalid activity text or length');
		}
		return trim($value) === '' ? null : trim($value);
	}

	/** Accept only direct file links. Reconstruct the URL using a fixed host, path and optional resource key. */
	private function driveUrl($url)
	{
		if (!is_string($url) || strlen($url) > 512) {
			throw new RestException(400, 'Invalid Drive link');
		}
		if (preg_match('~^https://drive\.google\.com/(?:file/d/([A-Za-z0-9_-]{10,200})/view(?:\?(.+))?|open\?id=([A-Za-z0-9_-]{10,200})(?:&(.+))?)$~D', $url, $parts)) {
			$base = 'https://drive.google.com/file/d/'.($parts[1] !== '' ? $parts[1] : $parts[3]).'/view';
			$query = $parts[4] ?? $parts[2] ?? '';
		} elseif (preg_match('~^https://docs\.google\.com/(document|spreadsheets|presentation)/d/([A-Za-z0-9_-]{10,200})/edit(?:\?(.+))?$~D', $url, $parts)) {
			$base = 'https://docs.google.com/'.$parts[1].'/d/'.$parts[2].'/edit';
			$query = $parts[3] ?? '';
		} else {
			throw new RestException(400, 'Expected a direct Google Drive or Docs file link');
		}
		$key = '';
		$sharing = false;
		foreach ($query === '' ? array() : explode('&', $query) as $parameter) {
			if (!$sharing && in_array($parameter, array('usp=sharing', 'usp=drive_link'), true)) {
				$sharing = true;
			} elseif ($key === '' && preg_match('/^resourcekey=[A-Za-z0-9_-]{1,200}$/D', $parameter)) {
				$key = '?'.$parameter;
			} else {
				throw new RestException(400, 'Unsupported or duplicate Drive link parameter');
			}
		}
		return $base.$key;
	}

	private function validate($data)
	{
		if (!is_array($data) || array_diff(array_keys($data), array('fields', 'confirm', 'dry_run', 'expected_hash'))
			|| ($data['confirm'] ?? null) !== true || !is_bool($data['dry_run'] ?? null)) {
			throw new RestException(400, 'Expected activity fields with confirm=true and boolean dry_run');
		}
		$hash = $data['expected_hash'] ?? null;
		if ($data['dry_run'] ? array_key_exists('expected_hash', $data) : (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D', $hash))) {
			throw new RestException(400, 'Supply expected_hash only when applying a matching preview');
		}
		$fields = $data['fields'] ?? null;
		if ($fields instanceof stdClass) {
			$fields = (array) $fields;
		}
		if (!is_array($fields) || !in_array($fields['kind'] ?? null, array('email', 'note', 'event', 'drive'), true)) {
			throw new RestException(400, 'Unknown activity kind');
		}
		$drive = $fields['kind'] === 'drive';
		$allowed = $drive ? array('kind', 'title', 'body', 'url', 'communication_id') : array('kind', 'title', 'body', 'occurred_on');
		if (array_diff(array_keys($fields), $allowed) || (!$drive && !in_array($this->resource, self::COMMUNICATIONS, true))) {
			throw new RestException(400, 'Unsupported activity fields or parent');
		}
		$item = array('id' => 0, 'entity' => $this->entity, 'resource' => $this->resource, 'record_id' => $this->id,
			'kind' => $fields['kind'], 'title' => $this->plainText($fields['title'] ?? null),
			'body' => isset($fields['body']) ? $this->plainText($fields['body'], true) : null,
			'occurred_on' => null, 'url' => null, 'communication_id' => null);
		if ($drive) {
			$item['url'] = $this->driveUrl($fields['url'] ?? null);
			if (array_key_exists('communication_id', $fields)) {
				if (!is_int($fields['communication_id'])) {
					throw new RestException(400, 'Expected an integer communication_id');
				}
				$item['communication_id'] = $this->integer($fields['communication_id']);
			}
		} else {
			$date = $fields['occurred_on'] ?? null;
			if (!is_string($date) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
				|| !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
				throw new RestException(400, 'A valid communication date is required');
			}
			$item['occurred_on'] = $date;
		}
		ksort($fields, SORT_STRING);
		return array($fields, $item);
	}

	private function quote($value)
	{
		return $value === null ? 'NULL' : "'".$this->db->escape((string) $value)."'";
	}

	private function append($item, $hash)
	{
		global $dolibarr_main_db_readonly;
		if (!empty($dolibarr_main_db_readonly)) {
			throw new RestException(403, 'The application is read-only');
		}
		$table = MAIN_DB_PREFIX.'kreaimmo_activity';
		$values = array($this->entity, $this->resource, $this->id, $item['kind'], $item['title'], $item['body'], $item['occurred_on'],
			$item['url'], $item['communication_id'], $hash, $this->db->idate(dol_now()), (int) DolibarrApiAccess::$user->id);
		$sql = 'INSERT INTO '.$table.' (entity, resource, '.$this->foreignKey.', kind, title, body, occurred_on, url,'
			.' fk_communication, request_key, date_creation, fk_user_creat) VALUES ';
		if ($this->db->type === 'mysqli' && method_exists($this->db, 'prepare')) {
			// Bind private text and link keys separately from the SQL seen by Dolibarr's query logger.
			$statement = $this->db->prepare($sql.'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
			if (!$statement) {
				throw new RestException(500, 'Unable to prepare activity');
			}
			try {
				$success = $statement->bind_param('isisssssissi', ...$values) && $statement->execute();
				$duplicate = (int) $statement->errno === 1062;
				$item['id'] = (int) $statement->insert_id;
			} catch (mysqli_sql_exception $error) {
				$success = false;
				$duplicate = (int) $error->getCode() === 1062;
			} finally {
				$statement->close();
			}
		} else {
			// Older supported Dolibarr drivers provide only the escaped query interface.
			$success = $this->db->query($sql.'('.implode(', ', array_map(array($this, 'quote'), $values)).')');
			$duplicate = !$success && $this->db->lasterrno() === 'DB_ERROR_RECORD_ALREADY_EXISTS';
			$item['id'] = $success ? (int) $this->db->last_insert_id($table) : 0;
		}
		if (!$success) {
			if ($duplicate) {
				throw new RestException(409, 'Activity preview already applied');
			}
			throw new RestException(500, 'Unable to append activity');
		}
		if ($item['id'] < 1 || $this->items(' AND rowid='.$item['id'].' FOR UPDATE') !== array($item)) {
			throw new RestException(409, 'Activity readback differs from the preview');
		}
		return $item;
	}

	public function manage($data)
	{
		$record = $this->parentRecord(true);
		list($fields, $item) = $this->validate($data);
		$apply = !$data['dry_run'];
		$level = $this->db->transaction_opened;
		if (!$this->db->begin()) {
			throw new RestException(500, 'Unable to begin activity transaction');
		}
		try {
			if ($level && !$this->db->query('SAVEPOINT kreaimmo_activity_api')) {
				throw new RestException(500, 'Unable to begin nested activity operation');
			}
			$version = $this->parentVersion($apply);
			if ($apply) {
				// Read the projection again after acquiring the lock, before the first consistent read.
				$record = $this->parentRecord(true, true);
			}
			$lock = $apply ? ' FOR UPDATE' : '';
			if ($item['communication_id'] !== null && !$this->rows('SELECT rowid'.$this->scope()
				.' AND rowid='.$item['communication_id']." AND kind IN ('email','note','event')".$lock)) {
				throw new RestException(404, 'Communication not found on this parent');
			}
			// Each successful append advances the tail. A consumed preview cannot be replayed.
			$tail = $this->rows('SELECT rowid'.$this->scope().' ORDER BY rowid DESC'.$this->db->plimit(1).$lock);
			$envelope = $this->envelope();
			$hash = hash('sha256', json_encode(array($envelope, (int) DolibarrApiAccess::$user->id, $version, $record,
				(int) ($tail[0]->rowid ?? 0), $fields, $item), JSON_THROW_ON_ERROR));
			if ($apply) {
				if (!hash_equals($hash, $data['expected_hash'])) {
					throw new RestException(409, 'stale_preview: preview the exact activity again');
				}
				$item = $this->append($item, $hash);
			}
			if (($level && !$this->db->query('RELEASE SAVEPOINT kreaimmo_activity_api')) || !$this->db->commit()) {
				throw new RestException(503, 'Activity outcome uncertain, check history before retrying');
			}
			return $envelope + array('dry_run' => !$apply, 'expected_hash' => $hash, 'item' => $item);
		} catch (Throwable $error) {
			if ($level) {
				$this->db->query('ROLLBACK TO SAVEPOINT kreaimmo_activity_api');
			}
			while ($this->db->transaction_opened > $level) {
				$this->db->rollback();
			}
			if ($error instanceof RestException) {
				throw $error;
			}
			throw new RestException(500, 'Unable to process activity');
		}
	}
}
