<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/kreaimmodossierfields.class.php';
require_once __DIR__.'/../lib/kreaimmo_page.lib.php';

/** Internal owner register. The property and the entry must both belong to the selected company. */
final class KreaImmoDossier
{
	const PAGE_SIZE = 25;
	private $db;
	private $entity;
	private $prefix;

	public function __construct($db)
	{
		global $conf;
		$this->db = $db;
		$this->entity = (int) $conf->entity;
		$this->prefix = MAIN_DB_PREFIX.'kreaimmo_';
	}

	public static function allowed($write = false)
	{
		global $user;
		return isModEnabled('kreaimmo') && !empty($user->id) && empty($user->socid) && empty($user->societe_id)
			&& kreaimmoPageHasRight('property', 'read') && $user->hasRight('kreaimmo', 'dossier', 'read')
			&& (!$write || $user->hasRight('kreaimmo', 'dossier', 'write'));
	}

	private function authorize($write = false)
	{
		global $conf;
		if ($this->entity <= 0 || (int) $conf->entity !== $this->entity || !self::allowed($write)) {
			throw new DomainException('KiUnavailable');
		}
	}

	private function query($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RuntimeException('KiFailure');
		}
		return $result;
	}

	private function quote($value)
	{
		return $value === null ? 'NULL' : "'".$this->db->escape((string) $value)."'";
	}

	private function rows($sql)
	{
		$result = $this->query($sql);
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		return $rows;
	}

	private function scope()
	{
		return ' FROM '.$this->prefix.'dossier d INNER JOIN '.$this->prefix.'immoproperty p'
			.' ON p.rowid=d.fk_property AND p.entity=d.entity WHERE d.entity='.$this->entity;
	}

	public function properties()
	{
		$this->authorize();
		return $this->rows('SELECT rowid, ref, label FROM '.$this->prefix.'immoproperty WHERE entity='.$this->entity.' ORDER BY ref, rowid');
	}

	public function get($id, $lock = false)
	{
		$this->authorize($lock);
		$sql = 'SELECT d.rowid, d.fk_property, d.kind, d.category, d.title, d.reference_no, d.party, d.start_on, d.end_on,'
			.' d.due_on, d.review_on, d.next_on, d.amount_cents, d.paid_cents, d.paid_on, d.reserve_cents, d.capital_cents,'
			.' d.fire_unit, d.fire_common, d.notes, d.archived, d.revision, d.date_creation, d.fk_user_creat, d.tms, d.fk_user_modif,'
			.' p.ref AS property_ref, p.label AS property_label'.$this->scope().' AND d.rowid='.(int) $id;
		$row = $this->db->fetch_object($this->query($sql.($lock ? ' FOR UPDATE' : '')));
		if (!$row) {
			throw new DomainException('KiUnavailable');
		}
		return $row;
	}

	/** Same filters for the paged list and full selection totals. */
	public function search($property, $kind, $filter, $search, $page, $category = '', $year = 0)
	{
		$this->authorize();
		if (($kind !== '' && !isset(KreaImmoDossierFields::KINDS[$kind]))
			|| ($category !== '' && !in_array($category, KreaImmoDossierFields::CATEGORIES[$kind] ?? array(), true))
			|| ($year && ($year < 1000 || $year > 9999)) || dol_strlen($search) > 160
			|| !in_array($filter, array('active', 'archive', 'overdue', 'soon', 'missing', 'outstanding'), true)) {
			throw new DomainException('KiInvalid');
		}
		$where = $this->scope().' AND d.archived='.(int) ($filter === 'archive');
		if ($property) {
			$where .= ' AND p.rowid='.(int) $property;
		}
		if ($kind !== '') {
			$where .= ' AND d.kind='.$this->quote($kind);
		}
		if ($category !== '') {
			$where .= ' AND d.category='.$this->quote($category);
		}
		if ($year) {
			$where .= ' AND d.start_on BETWEEN '.$this->quote((int) $year.'-01-01').' AND '.$this->quote((int) $year.'-12-31');
		}
		$files = ' FROM '.$this->prefix.'dossier_file f WHERE f.fk_dossier=d.rowid';
		if ($search !== '') {
			$like = ' LIKE '.$this->quote('%'.$this->db->escapeforlike($search).'%');
			$where .= ' AND (p.ref'.$like.' OR p.label'.$like.' OR d.title'.$like.' OR d.reference_no'.$like
				.' OR d.party'.$like.' OR EXISTS (SELECT 1'.$files.' AND f.filename'.$like.'))';
		}
		$today = KreaImmoDossierFields::today();
		$late = 'd.archived=0 AND d.next_on < '.$this->quote($today->format('Y-m-d'));
		$soon = 'd.archived=0 AND d.next_on BETWEEN '.$this->quote($today->format('Y-m-d')).' AND '.$this->quote($today->modify('+30 days')->format('Y-m-d'));
		$conditions = array('overdue' => $late, 'soon' => $soon, 'missing' => 'NOT EXISTS (SELECT 1'.$files.')', 'outstanding' => 'd.amount_cents>d.paid_cents');
		if (isset($conditions[$filter])) {
			$where .= ' AND '.$conditions[$filter];
		}
		$sql = 'SELECT COUNT(*) AS total, SUM(CASE WHEN '.$late.' THEN 1 ELSE 0 END) AS overdue,'
			.' SUM(CASE WHEN '.$soon.' THEN 1 ELSE 0 END) AS upcoming, SUM(d.amount_cents-d.paid_cents) AS balance,'
			.' SUM(d.reserve_cents) AS reserve, SUM(d.paid_cents) AS paid, SUM(d.amount_cents) AS amount'.$where;
		$summary = $this->db->fetch_object($this->query($sql));
		$sql = 'SELECT d.rowid, d.kind, d.title, d.category, d.reference_no, d.next_on, d.due_on, d.review_on, d.end_on,'
			.' d.start_on, d.amount_cents, d.paid_cents, d.fire_unit, d.fire_common, d.archived, p.ref AS property_ref, p.label AS property_label,'
			.' (SELECT COUNT(*)'.$files.') AS attachments'.$where
			.' ORDER BY CASE WHEN d.next_on IS NULL THEN 1 ELSE 0 END, d.next_on, d.rowid DESC';
		return array($summary, $this->rows($sql.$this->db->plimit(self::PAGE_SIZE, max(0, (int) $page) * self::PAGE_SIZE)));
	}

	private function transaction(callable $work)
	{
		if (!$this->db->begin()) {
			throw new RuntimeException('KiFailure');
		}
		try {
			$result = $work();
			if (!$this->db->commit()) {
				throw new RuntimeException('KiFailure');
			}
			return $result;
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}

	public function create($property, $kind, array $input, $requestKey)
	{
		global $user;
		$this->authorize(true);
		if (!preg_match('/^[a-f0-9]{32}$/D', $requestKey)) {
			throw new DomainException('KiInvalid');
		}
		$data = KreaImmoDossierFields::normalize($kind, $input);
		$data += array('entity' => $this->entity, 'fk_property' => (int) $property, 'kind' => $kind, 'request_key' => $requestKey,
			'date_creation' => $this->db->idate(dol_now()), 'fk_user_creat' => (int) $user->id);

		return $this->transaction(function () use ($data) {
			$sql = 'SELECT rowid FROM '.$this->prefix.'immoproperty WHERE rowid='.$data['fk_property'].' AND entity='.$this->entity.' FOR UPDATE';
			if (!$this->db->fetch_object($this->query($sql))) {
				throw new DomainException('KiUnavailable');
			}
			$sql = 'SELECT rowid FROM '.$this->prefix.'dossier WHERE entity='.$this->entity.' AND request_key='.$this->quote($data['request_key']);
			if ($this->db->fetch_object($this->query($sql))) {
				throw new DomainException('KiConflict');
			}
			$table = $this->prefix.'dossier';
			$this->query('INSERT INTO '.$table.' ('.implode(',', array_keys($data)).') VALUES ('.implode(',', array_map(array($this, 'quote'), $data)).')');
			return (int) $this->db->last_insert_id($table);
		});
	}

	/** Property and kind are immutable. Retain the prior version on every transition. */
	public function change($id, $revision, $operation, array $input = array())
	{
		$this->authorize(true);
		$this->transaction(function () use ($id, $revision, $operation, $input) {
			global $user;
			$row = $this->get($id, true);
			if ((int) $revision !== (int) $row->revision || !in_array($operation, array('edit', 'archive', 'restore'), true)
				|| (bool) $row->archived !== ($operation === 'restore')) {
				throw new DomainException('KiConflict');
			}
			$data = $operation === 'edit' ? KreaImmoDossierFields::normalize($row->kind, $input) : array('archived' => (int) ($operation === 'archive'));
			unset($row->property_ref, $row->property_label);
			$sql = 'INSERT INTO '.$this->prefix.'dossier_history (fk_dossier, revision, previous_data, date_creation, fk_user_creat) VALUES ('
				.(int) $id.','.(int) $revision.','.$this->quote(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)).','
				.$this->quote($this->db->idate(dol_now())).','.(int) $user->id.')';
			$this->query($sql);
			$set = array('revision=revision+1', 'fk_user_modif='.(int) $user->id);
			foreach ($data as $key => $value) {
				$set[] = $key.'='.$this->quote($value);
			}
			$this->query('UPDATE '.$this->prefix.'dossier SET '.implode(',', $set).' WHERE rowid='.(int) $id.' AND entity='.$this->entity);
		});
	}

	public function history($id, $page)
	{
		$this->get($id);
		return $this->rows('SELECT revision, previous_data, date_creation, fk_user_creat FROM '.$this->prefix.'dossier_history WHERE fk_dossier='.(int) $id
			.' ORDER BY revision DESC'.$this->db->plimit(10, max(0, (int) $page) * 10));
	}

	public function files($id)
	{
		$this->get($id);
		return $this->rows('SELECT rowid, filename, bytes, date_creation, fk_user_creat FROM '.$this->prefix.'dossier_file WHERE fk_dossier='.(int) $id.' ORDER BY rowid DESC');
	}

	/** Outside generic module downloads and ECM. Never use a property reference or original filename as a path. */
	private function directory($id)
	{
		global $conf;
		$base = $conf->kreaimmo->multidir_output[$this->entity] ?? '';
		if ($base === '' || basename($base) !== 'kreaimmo') {
			throw new DomainException('KiUnavailable');
		}
		return dirname($base).'/kreaimmo-private/'.$this->entity.'/'.(int) $id;
	}

	public function attach($id, array $file)
	{
		$this->authorize(true);
		$entry = $this->get($id);
		if ($entry->archived) {
			throw new DomainException('KiConflict');
		}
		$source = $file['tmp_name'] ?? '';
		$name = $file['name'] ?? '';
		$limit = (int) getMaxFileSizeArray()['maxmin'] * 1024;
		if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source)
			|| !is_string($name) || !preg_match('/^[^\/\\\\\x00-\x1f<>"]+\.(pdf|jpg|jpeg|png)$/iD', $name, $match)
			|| dol_strlen($name) > 200 || filesize($source) < 1 || filesize($source) > $limit) {
			throw new DomainException('KiUploadFailed');
		}
		$extension = strtolower($match[1]);
		$types = array('pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg');
		$blocked = array_map('trim', explode(',', strtolower(getDolGlobalString('MAIN_FILE_EXTENSION_UPLOAD_RESTRICTION'))));
		if (in_array($extension, $blocked, true) || !class_exists('finfo') || (new finfo(FILEINFO_MIME_TYPE))->file($source) !== $types[$extension]) {
			throw new DomainException('KiUploadFailed');
		}
		$directory = $this->directory($id);
		$key = bin2hex(random_bytes(16));
		$path = $directory.'/'.$key.'.'.$extension;
		$digest = hash_file('sha256', $source);
		if (!$digest || (!is_dir($directory) && dol_mkdir($directory) < 0)
			|| dol_move_uploaded_file($source, $path, 0, 0, 0, 0, 'evidence', $directory) !== 1) {
			throw new DomainException('KiUploadFailed');
		}
		// A failed commit may already be durable. Preserve its file for reconciliation.
		$inserted = false;
		try {
			$this->transaction(function () use ($id, $name, $digest, $key, $path, &$inserted) {
				global $user;
				if ($this->get($id, true)->archived) {
					throw new DomainException('KiConflict');
				}
				$table = $this->prefix.'dossier_file';
				$sql = 'SELECT rowid FROM '.$table.' WHERE fk_dossier='.(int) $id.' AND digest='.$this->quote($digest);
				if ($this->db->fetch_object($this->query($sql))) {
					throw new DomainException('KiDuplicate');
				}
				$sql = 'INSERT INTO '.$table.' (fk_dossier, filename, storage_key, digest, bytes, date_creation, fk_user_creat) VALUES ('
					.(int) $id.','.$this->quote($name).','.$this->quote($key).','.$this->quote($digest).','.(int) filesize($path).','
					.$this->quote($this->db->idate(dol_now())).','.(int) $user->id.')';
				$this->query($sql);
				$inserted = true;
			});
		} finally {
			if (!$inserted && !dol_delete_file($path, 1, 0, 1, null, false, 0)) {
				dol_syslog('KreaImmo dossier upload cleanup failed for entry '.(int) $id, LOG_ERR);
			}
		}
	}

	public function download($id, $fileId)
	{
		$this->get($id);
		$sql = 'SELECT filename, storage_key, digest FROM '.$this->prefix.'dossier_file WHERE rowid='.(int) $fileId.' AND fk_dossier='.(int) $id;
		$file = $this->db->fetch_object($this->query($sql));
		if (!$file || !preg_match('/^[a-f0-9]{32}$/D', $file->storage_key) || !preg_match('/\.(pdf|jpg|jpeg|png)$/iD', $file->filename, $match)) {
			throw new DomainException('KiUnavailable');
		}
		$path = $this->directory($id).'/'.$file->storage_key.'.'.strtolower($match[1]);
		if (!is_file($path) || is_link($path) || !hash_equals($file->digest, hash_file('sha256', $path))) {
			throw new DomainException('KiUnavailable');
		}
		return array($file->filename, $path);
	}
}
