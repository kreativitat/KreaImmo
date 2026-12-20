<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Read-only projection of common charges, grouped by the start of the cost period. */
class KreaImmoChargeList
{
	/** @var DoliDB */
	private $db;

	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Use the same company and active adjustment types for both queries.
	 * A left join keeps a configured type visible even before the first cost.
	 */
	private function source($includeEmptyTypes, $showProperty = false)
	{
		global $conf;

		$types = trim(getDolGlobalString('KREAIMMO_TYPECOST_ADJUST'));
		$ids = array_map('intval', explode(',', $types));
		if ((int) $conf->entity <= 0 || min($ids) < 1 || implode(',', $ids) !== $types) {
			throw new DomainException('ChargeSetupRequired');
		}
		$sql = ' FROM '.MAIN_DB_PREFIX.'kreaimmo_immocost_type t';
		$sql .= ($includeEmptyTypes ? ' LEFT JOIN ' : ' INNER JOIN ').MAIN_DB_PREFIX.'kreaimmo_immocost c';
		$sql .= ' ON c.fk_cost_type = t.rowid AND c.entity = t.entity';
		if (!$includeEmptyTypes) {
			$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'kreaimmo_tenant_allocation a ON a.fk_cost=c.rowid AND a.entity=c.entity AND a.active=1';
		}
		if ($showProperty) {
			$sql .= ' LEFT JOIN '.MAIN_DB_PREFIX.'kreaimmo_immoproperty p ON p.rowid = c.fk_property AND p.entity = c.entity';
		}
		$sql .= ' WHERE t.entity = '.((int) $conf->entity).' AND t.active = 1 AND t.rowid IN ('.implode(',', $ids).')';
		return $sql;
	}

	private function query($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			throw new RuntimeException('ChargeListFailed');
		}
		return $result;
	}

	/** @return array<int,int> Number of eligible charges by start year, newest first. */
	public function countsByYear()
	{
		$sql = 'SELECT EXTRACT(YEAR FROM c.date_start) AS cost_year, COUNT(c.rowid) AS nb';
		$sql .= $this->source(true).' GROUP BY EXTRACT(YEAR FROM c.date_start) ORDER BY cost_year DESC';
		$result = $this->query($sql);
		if (!$this->db->num_rows($result)) {
			$this->db->free($result);
			throw new DomainException('ChargeSetupRequired');
		}
		$years = array();
		while ($row = $this->db->fetch_object($result)) {
			if ((int) $row->cost_year >= 1000) {
				$years[(int) $row->cost_year] = (int) $row->nb;
			}
		}
		$this->db->free($result);
		return $years;
	}

	/** @return object[] One row per charge, regardless of the number of allocation lines. */
	public function fetchPage($year, $limit, $offset, $showProperty)
	{
		if (!is_int($year) || $year < 1000 || $year > 9999 || $limit < 1 || $limit > 100 || $offset < 0) {
			throw new InvalidArgumentException('Invalid charge list range');
		}
		$sql = 'SELECT c.rowid, c.ref, c.label, c.date_start, c.date_end, c.amount, c.dispatch, c.status, t.label AS type_label, a.rowid AS allocation_id';
		$sql .= ', EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'kreaimmo_immocost_detail d WHERE d.fk_immocost=c.rowid) AS has_detail';
		if ($showProperty) {
			$sql .= ', p.ref AS property_ref, p.label AS property_label';
		}
		$sql .= $this->source(false, $showProperty);
		$sql .= " AND c.date_start BETWEEN '".$year."-01-01' AND '".$year."-12-31'";
		$sql .= ' ORDER BY c.date_start DESC, c.rowid DESC'.$this->db->plimit((int) $limit, (int) $offset);
		$result = $this->query($sql);
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}
}
