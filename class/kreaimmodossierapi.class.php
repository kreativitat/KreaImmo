<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

require_once __DIR__.'/kreaimmodossier.class.php';

/** Project the private owner register for the authenticated Dolibarr API actor. */
final class KreaImmoDossierApi
{
	private const KINDS = array('insurance' => 'policy', 'condo_fees' => 'fee', 'condo_matters' => 'matter');
	private const FILE_LIMIT = 100;
	private $db;
	private $register;
	private $entity;
	private $resource;
	private $kind;
	private $fields;

	public function __construct($db, $resource)
	{
		global $conf;
		if (!is_string($resource) || !isset(self::KINDS[$resource])) {
			throw new RestException(400, 'Unknown dossier resource');
		}
		$this->db = $db;
		$this->register = new KreaImmoDossier($db);
		$this->entity = (int) $conf->entity;
		$this->resource = $resource;
		$this->kind = self::KINDS[$resource];
		$this->fields = array();
		foreach (KreaImmoDossierFields::fields($this->kind) as $column => list(, $type)) {
			$this->fields[$type === 'money' ? substr($column, 0, -6) : $column] = $column;
		}
	}

	private function authorize($write = false)
	{
		global $conf, $user;
		// Native dossier history attributes changes to the runtime's global user.
		if ($this->entity < 1 || (int) $conf->entity !== $this->entity || $user !== DolibarrApiAccess::$user || !KreaImmoDossier::allowed($write)) {
			throw new RestException(403, 'Property and dossier permissions required');
		}
	}

	private function rows($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RestException(500, 'Unable to read dossier state');
		}
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	private function envelope($schema)
	{
		return array('schema' => $schema, 'entity_id' => $this->entity, 'resource' => $this->resource);
	}

	private function project($row)
	{
		$record = array('id' => (int) $row->rowid, 'entity' => $this->entity, 'fk_property' => (int) $row->fk_property,
			'revision' => (int) $row->revision, 'attachments' => (int) $row->attachments,
			'drive_links' => (int) $row->drive_links, 'archived' => (bool) $row->archived,
			'currency' => 'EUR', 'next_on' => $row->next_on);
		foreach ($this->fields as $field => $column) {
			$value = $row->$column;
			$record[$field] = $column !== $field && $value !== null ? KreaImmoDossierFields::euros($value) : $value;
		}
		return $record;
	}

	/** Same ownership and deadlines as the property register, with stable API ordering. */
	public function listing($limit, $page, $property, $status)
	{
		$this->authorize();
		$filters = array();
		$files = ' FROM '.MAIN_DB_PREFIX.'kreaimmo_dossier_file f WHERE f.fk_dossier=d.rowid';
		$links = ' FROM '.MAIN_DB_PREFIX."kreaimmo_activity a WHERE a.entity=d.entity AND a.fk_dossier=d.rowid"
			." AND a.kind='drive' AND a.resource='".$this->db->escape($this->resource)."'";
		$sql = 'SELECT d.rowid, d.fk_property, d.revision, d.archived, d.next_on, d.'.implode(', d.', $this->fields)
			.', (SELECT COUNT(*)'.$files.') AS attachments, (SELECT COUNT(*)'.$links.') AS drive_links FROM '.MAIN_DB_PREFIX.'kreaimmo_dossier d'
			.' INNER JOIN '.MAIN_DB_PREFIX.'kreaimmo_immoproperty p ON p.rowid=d.fk_property AND p.entity=d.entity'
			." WHERE d.entity=".$this->entity." AND d.kind='".$this->db->escape($this->kind)."' AND d.archived=".(int) ($status === 'archive');
		if ($property !== null) {
			$filters['property_id'] = $property;
			$sql .= ' AND d.fk_property='.(int) $property;
		}
		if ($status !== null) {
			$today = KreaImmoDossierFields::today();
			$conditions = array(
				'active' => '', 'archive' => '',
				'overdue' => " AND d.next_on < '".$today->format('Y-m-d')."'",
				'soon' => " AND d.next_on BETWEEN '".$today->format('Y-m-d')."' AND '".$today->modify('+30 days')->format('Y-m-d')."'",
				'missing' => ' AND NOT EXISTS (SELECT 1'.$files.') AND NOT EXISTS (SELECT 1'.$links.')',
				'outstanding' => ' AND d.amount_cents>d.paid_cents',
			);
			if (!is_string($status) || !isset($conditions[$status])) {
				throw new RestException(400, 'Unsupported dossier status filter');
			}
			$filters['status'] = $status;
			$sql .= $conditions[$status];
		}
		$rows = $this->rows($sql.' ORDER BY d.rowid ASC'.$this->db->plimit($limit + 1, $page * $limit));
		return $this->envelope('kreaimmo_records_v1') + array(
			'items' => array_map(array($this, 'project'), array_slice($rows, 0, $limit)),
			'limit' => $limit, 'page' => $page, 'has_more' => count($rows) > $limit, 'filters' => (object) $filters,
		);
	}

	private function record($id, $lock = false)
	{
		try {
			$row = $this->register->get($id, $lock);
		} catch (DomainException $error) {
			throw new RestException(404, 'Dossier record not found');
		} catch (Throwable $error) {
			throw new RestException(500, 'Unable to read dossier record');
		}
		if ($row->kind !== $this->kind) {
			throw new RestException(404, 'Dossier record not found');
		}
		// Attachment writes lock the same entry before inserting an immutable file.
		$sql = 'SELECT COUNT(*) AS total FROM '.MAIN_DB_PREFIX.'kreaimmo_dossier_file WHERE fk_dossier='.(int) $id;
		$row->attachments = $this->rows($sql.($lock ? ' FOR UPDATE' : ''))[0]->total;
		$sql = 'SELECT COUNT(*) AS total FROM '.MAIN_DB_PREFIX.'kreaimmo_activity WHERE entity='.$this->entity
			.' AND fk_dossier='.(int) $id." AND kind='drive' AND resource='".$this->db->escape($this->resource)."'";
		$row->drive_links = $this->rows($sql.($lock ? ' FOR UPDATE' : ''))[0]->total;
		return $this->project($row);
	}

	public function detail($id)
	{
		$this->authorize();
		$record = $this->record($id);
		$files = array();
		if ($record['attachments']) {
			$sql = 'SELECT rowid, filename, bytes FROM '.MAIN_DB_PREFIX.'kreaimmo_dossier_file WHERE fk_dossier='.(int) $id
				.' ORDER BY rowid ASC'.$this->db->plimit(min($record['attachments'], self::FILE_LIMIT));
			foreach ($this->rows($sql) as $row) {
				$files[] = array('id' => (int) $row->rowid, 'filename' => $row->filename, 'bytes' => (int) $row->bytes);
			}
		}
		return $this->envelope('kreaimmo_record_v1') + array('record' => $record, 'files' => $files, 'files_has_more' => $record['attachments'] > self::FILE_LIMIT);
	}

	private function identifier($value)
	{
		if (!is_int($value) || $value < 1 || $value > 2147483647) {
			throw new RestException(400, 'Expected a positive integer ID');
		}
		return $value;
	}

	private function validate($data)
	{
		if (!is_array($data) || array_diff(array_keys($data), array('operation', 'record_id', 'fields', 'confirm', 'dry_run', 'expected_hash'))
			|| ($data['confirm'] ?? null) !== true || !is_bool($data['dry_run'] ?? null)
			|| !in_array($data['operation'] ?? null, array('create', 'update', 'archive', 'restore'), true)) {
			throw new RestException(400, 'Expected a dossier operation with confirm=true and boolean dry_run');
		}
		$hash = $data['expected_hash'] ?? null;
		if ($data['dry_run'] ? array_key_exists('expected_hash', $data) : (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D', $hash))) {
			throw new RestException(400, 'Supply expected_hash only when applying a matching preview');
		}
		$create = $data['operation'] === 'create';
		$fields = $data['fields'] ?? null;
		if ($fields instanceof stdClass) {
			$fields = (array) $fields;
		}
		if (!is_array($fields) || $create === array_key_exists('record_id', $data)
			|| $create !== array_key_exists('fk_property', $fields)
			|| (bool) $fields !== in_array($data['operation'], array('create', 'update'), true)) {
			throw new RestException(400, 'Invalid record_id or fields for the dossier operation');
		}
		$id = $this->identifier($create ? $fields['fk_property'] : $data['record_id']);
		unset($fields['fk_property']);
		foreach ($fields as $name => $value) {
			if (!isset($this->fields[$name]) || ($value !== null && (!is_string($value)
				|| preg_match($name === 'notes' ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f<>]/' : '/[\x00-\x1f\x7f<>]/', $value)))) {
				throw new RestException(400, 'Unknown or invalid dossier field');
			}
		}
		ksort($fields, SORT_STRING);
		return array($id, $fields);
	}

	/** Serialize creates on the same property as native create(). A new row or revision invalidates the preview. */
	private function createState($property, $lock)
	{
		$suffix = $lock ? ' FOR UPDATE' : '';
		$sql = 'SELECT ref, label, fk_owner, status, tms FROM '.MAIN_DB_PREFIX.'kreaimmo_immoproperty'
			.' WHERE rowid='.(int) $property.' AND entity='.$this->entity;
		$parents = $this->rows($sql.$suffix);
		if (!$parents) {
			throw new RestException(403, 'Property unavailable in the selected company');
		}
		$sql = 'SELECT MAX(rowid) AS last_id, SUM(revision) AS revisions FROM '.MAIN_DB_PREFIX.'kreaimmo_dossier'
			.' WHERE fk_property='.(int) $property.' AND entity='.$this->entity." AND kind='".$this->db->escape($this->kind)."'";
		return array($parents[0], $this->rows($sql.$suffix)[0]);
	}

	private function plan($operation, $id, $before, $fields)
	{
		if ($before && $before['archived'] !== ($operation === 'restore')) {
			throw new RestException(409, 'Incompatible dossier archive state');
		}
		if ($operation === 'archive' || $operation === 'restore') {
			$after = $before;
			$after['archived'] = $operation === 'archive';
			$after['revision']++;
			return array($after, array());
		}
		$input = array();
		foreach ($this->fields as $field => $column) {
			$input[$column] = array_key_exists($field, $fields) ? $fields[$field] : ($before[$field] ?? null);
		}
		if ($this->kind === 'fee' && $input['category'] === 'fund' && !array_key_exists('reserve', $fields)) {
			// A standalone reserve contribution always allocates the full revised amount.
			$input['reserve_cents'] = null;
		}
		$row = (object) KreaImmoDossierFields::normalize($this->kind, $input);
		$row->rowid = $before['id'] ?? 0;
		$row->fk_property = $before['fk_property'] ?? $id;
		$row->revision = ($before['revision'] ?? 0) + 1;
		$row->drive_links = $before['drive_links'] ?? 0;
		$row->attachments = $before['attachments'] ?? 0;
		$row->archived = false;
		return array($this->project($row), $input);
	}

	public function manage($data)
	{
		$this->authorize(true);
		list($id, $fields) = $this->validate($data);
		$operation = $data['operation'];
		$apply = !$data['dry_run'];
		$create = $operation === 'create';
		$level = $this->db->transaction_opened;
		if (!$this->db->begin()) {
			throw new RestException(500, 'Cannot begin dossier transaction');
		}
		try {
			if ($level && !$this->db->query('SAVEPOINT kreaimmo_dossier_api')) {
				throw new RestException(500, 'Cannot start nested dossier operation');
			}
			$state = $create ? $this->createState($id, $apply) : null;
			$before = $create ? null : $this->record($id, $apply);
			list($after, $input) = $this->plan($operation, $id, $before, $fields);
			$envelope = $this->envelope('kreaimmo_dossier_v1') + array('operation' => $operation);
			$hash = hash('sha256', json_encode(array($envelope, (int) DolibarrApiAccess::$user->id, $fields, $state, $before, $after), JSON_THROW_ON_ERROR));
			if ($apply) {
				if (!hash_equals($hash, $data['expected_hash'])) {
					throw new RestException(409, 'stale_preview: preview the exact dossier change again');
				}
				if ($create) {
					$id = $this->register->create($id, $this->kind, $input, substr($hash, 0, 32));
					$after['id'] = $id;
				} else {
					$this->register->change($id, $before['revision'], $operation === 'update' ? 'edit' : $operation, $input);
				}
				if ($after !== $this->record($id, true)) {
					throw new RestException(409, 'Dossier readback differs from the preview');
				}
			}
			if (($level && !$this->db->query('RELEASE SAVEPOINT kreaimmo_dossier_api')) || !$this->db->commit()) {
				throw new RestException(503, 'Dossier outcome uncertain, check the record before retrying');
			}
			return $envelope + array('dry_run' => !$apply, 'expected_hash' => $hash, 'before' => $before, 'after' => $after);
		} catch (Throwable $error) {
			if ($level) {
				$this->db->query('ROLLBACK TO SAVEPOINT kreaimmo_dossier_api');
			}
			while ($this->db->transaction_opened > $level) {
				$this->db->rollback();
			}
			if ($error instanceof RestException) {
				throw $error;
			}
			if ($error instanceof DomainException) {
				if ($error->getMessage() === 'KiConflict') {
					throw new RestException(409, 'Dossier changed, request a new preview');
				}
				throw new RestException(400, 'Invalid dossier values, dates or payment totals');
			}
			throw new RestException(500, 'Unable to process dossier change');
		}
	}
}
