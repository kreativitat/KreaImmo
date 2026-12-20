<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Luracast\Restler\RestException;

require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';

/** Additive service classification. Never update a bill or replace its other categories. */
class KreaImmoUtilityBills
{
	private $db;
	private $entity;
	private $type;
	private $actor;

	public function __construct($db, $type)
	{
		global $conf;
		$this->db = $db;
		$this->type = (int) $type;
		$this->entity = (int) $conf->entity;
		$this->actor = DolibarrApiAccess::$user;
		if (!defined('Categorie::TYPE_SUPPLIER_INVOICE') || !isModEnabled('category') || !isModEnabled('supplier_invoice')
			|| !$this->actor->hasRight('categorie', 'lire') || !$this->actor->hasRight('fournisseur', 'facture', 'lire')) {
			throw new RestException(403, 'Supplier invoice and category access required');
		}
	}

	private function rows($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RestException(500, 'Unable to verify utility bill evidence');
		}
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	private function service($lock)
	{
		$category = new Categorie($this->db);
		$kind = (int) $category->MAP_ID[Categorie::TYPE_SUPPLIER_INVOICE];
		// Native category sharing may be wider than the selected KreaImmo company.
		$sql = "SELECT m.ref, m.label, c.rowid, c.label AS category_label, c.ref_ext FROM ".MAIN_DB_PREFIX."c_kreaimmo_immocompteur_type m";
		$sql .= " JOIN ".MAIN_DB_PREFIX."categorie c ON c.entity=m.entity AND c.type=".$kind." AND c.fk_parent=0";
		$sql .= " AND c.ref_ext=CONCAT('kreaimmo:utility:',m.rowid,':',m.ref)";
		$sql .= " WHERE m.active=1 AND m.entity=".$this->entity." AND m.rowid=".$this->type." AND c.entity IN (".getEntity('category').")";
		$rows = $this->rows($sql.($lock ? ' FOR UPDATE' : ''));
		if (count($rows) !== 1 || $rows[0]->ref_ext !== 'kreaimmo:utility:'.$this->type.':'.$rows[0]->ref) {
			throw new RestException(409, 'Expected one active company utility and matching root supplier invoice category');
		}
		$row = $rows[0];
		return array('schema' => 'kreaimmo_utility_bills_v1', 'entity_id' => $this->entity, 'compteur_type_id' => $this->type,
			'code' => $row->ref, 'label' => $row->label, 'category_id' => (int) $row->rowid, 'category_label' => $row->category_label);
	}

	private function ids($ids)
	{
		if (!is_array($ids) || count($ids) < 1 || count($ids) > 100 || array_keys($ids) !== range(0, count($ids) - 1)) {
			throw new RestException(400, 'Expected 1 to 100 supplier invoice IDs');
		}
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1 || $id > 2147483647) {
				throw new RestException(400, 'Invalid supplier invoice ID');
			}
		}
		if (count(array_unique($ids)) !== count($ids)) {
			throw new RestException(400, 'Duplicate supplier invoice ID');
		}
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	private function bills($category, array $ids, $linked, $page, $lock)
	{
		global $conf;
		$sql = 'SELECT f.rowid, f.ref, f.ref_supplier, f.fk_soc, f.datef, f.fk_statut, f.type, f.total_ttc, l.fk_categorie';
		$sql .= ' FROM '.MAIN_DB_PREFIX.'facture_fourn f'.($linked ? ' INNER' : ' LEFT').' JOIN '.MAIN_DB_PREFIX.'categorie_supplier_invoice l';
		$sql .= ' ON l.fk_supplier_invoice=f.rowid AND l.fk_categorie='.(int) $category;
		$sql .= ' WHERE f.entity='.$this->entity.' AND f.entity IN ('.getEntity('supplier_invoice').')';
		if (!$this->actor->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux sc WHERE sc.fk_soc=f.fk_soc AND sc.fk_user='.(int) $this->actor->id.')';
		}
		if ($ids) {
			$sql .= ' AND f.rowid IN ('.implode(',', $ids).')';
		}
		$sql .= ' ORDER BY f.rowid'.$this->db->plimit(101, $page * 100);
		$rows = $this->rows($sql.($lock ? ' FOR UPDATE' : ''));
		if (!$linked && count($rows) !== count($ids)) {
			throw new RestException(403, 'Supplier bills must be visible in the selected company');
		}
		$bills = array();
		foreach ($rows as $row) {
			$id = (int) $row->rowid;
			if (!checkUserAccessToObject($this->actor, array('fournisseur'), $id, 'facture_fourn', array('facture'), 'fk_soc', 'rowid')) {
				throw new RestException(403, 'Supplier bill access denied');
			}
			if (!$linked && ((int) $row->type !== 0 || !in_array((int) $row->fk_statut, array(1, 2), true))) {
				throw new RestException(409, 'Link only validated standard supplier invoices');
			}
			$bills[$id] = array('id' => $id, 'entity' => $this->entity, 'ref' => $row->ref, 'ref_supplier' => $row->ref_supplier,
				'supplier_id' => (int) $row->fk_soc, 'date' => $row->datef, 'status' => (int) $row->fk_statut, 'type' => (int) $row->type,
				'total_ttc' => (string) $row->total_ttc, 'currency' => $conf->currency, 'linked' => $row->fk_categorie !== null, 'product_ids' => array());
		}
		if ($bills) {
			$sql = 'SELECT fk_facture_fourn, fk_product FROM '.MAIN_DB_PREFIX.'facture_fourn_det WHERE fk_facture_fourn IN ('.implode(',', array_keys($bills)).')';
			foreach ($this->rows($sql.' AND fk_product>0 ORDER BY fk_facture_fourn, fk_product'.($lock ? ' FOR UPDATE' : '')) as $line) {
				$bills[$line->fk_facture_fourn]['product_ids'][(int) $line->fk_product] = (int) $line->fk_product;
			}
			foreach ($bills as $id => $bill) {
				$bills[$id]['product_ids'] = array_values($bill['product_ids']);
			}
		}
		return array_values($bills);
	}

	public function linked($page, array $filter)
	{
		$service = $this->service(false);
		$bills = $this->bills($service['category_id'], $filter ? $this->ids($filter) : array(), true, $page, false);
		return $service + array('page' => $page, 'has_more' => count($bills) > 100, 'items' => array_slice($bills, 0, 100));
	}

	public function link($data)
	{
		if (!$this->actor->hasRight('categorie', 'creer') || !$this->actor->hasRight('fournisseur', 'facture', 'creer')
			|| (!$this->actor->hasRight('kreaimmo', 'write') && !$this->actor->hasRight('kreaimmo', 'immocompteur', 'write'))) {
			throw new RestException(403, 'Supplier invoice, category and meter write rights required');
		}
		if (!is_array($data) || array_diff(array_keys($data), array('supplier_invoice_ids', 'confirm', 'dry_run', 'expected_hash'))
			|| ($data['confirm'] ?? null) !== true || !is_bool($data['dry_run'] ?? null)) {
			throw new RestException(400, 'Expected explicit confirm, dry_run and supplier_invoice_ids');
		}
		$ids = $this->ids($data['supplier_invoice_ids'] ?? null);
		$apply = !$data['dry_run'];
		if ($apply && (!isset($data['expected_hash']) || !is_string($data['expected_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $data['expected_hash']))) {
			throw new RestException(400, 'Apply requires expected_hash');
		}
		if ($this->db->begin() <= 0) {
			throw new RestException(500, 'Cannot start utility bill transaction');
		}
		try {
			$service = $this->service($apply);
			$before = $this->bills($service['category_id'], $ids, false, 0, $apply);
			$hash = hash('sha256', json_encode(array($service, $before), JSON_THROW_ON_ERROR));
			$after = $before;
			foreach ($after as $key => $bill) {
				$after[$key]['linked'] = true;
			}
			if ($apply) {
				if (!hash_equals($hash, $data['expected_hash'])) {
					throw new RestException(409, 'Supplier bill preview changed');
				}
				$category = new Categorie($this->db);
				if ($category->fetch($service['category_id']) <= 0 || (int) $category->entity !== $this->entity) {
					throw new RestException(409, 'Supplier invoice category unavailable');
				}
				foreach ($before as $bill) {
					if (!$bill['linked']) {
						$invoice = new FactureFournisseur($this->db);
						if ($invoice->fetch($bill['id']) <= 0 || (int) $invoice->entity !== $this->entity
							|| $category->add_type($invoice, Categorie::TYPE_SUPPLIER_INVOICE) !== 1) {
							throw new RestException(409, 'Native supplier invoice category link failed');
						}
					}
				}
				if ($service !== $this->service(true) || $this->bills($service['category_id'], $ids, true, 0, true) !== $after) {
					throw new RestException(409, 'Supplier bill link verification failed');
				}
			}
			if ($this->db->commit() <= 0) {
				throw new RestException(500, 'Uncertain supplier bill outcome, verify before retrying');
			}
			return $service + array('status' => $apply ? 'confirmed' : 'dry_run', 'expected_hash' => $hash, 'before' => $before, 'after' => $after);
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}
}
