<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/../lib/kreaimmo_page.lib.php';
require_once __DIR__.'/kreaimmocost.class.php';

/** Manual allocation of a single charge. A confirmed split is evidence, never a receivable. */
class KreaImmoTenantAllocation
{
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
			&& kreaimmoPageHasRight('cost', 'read') && kreaimmoPageHasRight('property', 'read')
			&& kreaimmoPageHasRight('rent', 'read') && kreaimmoPageHasRight('renter', 'read')
			&& (!$write || kreaimmoPageHasRight('cost', 'write'));
	}

	private function authorize($write)
	{
		global $conf;
		if ($this->entity < 1 || (int) $conf->entity !== $this->entity || !self::allowed($write)) {
			throw new DomainException('SplitUnavailable');
		}
	}

	private function query($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RuntimeException('SplitFailed');
		}
		return $result;
	}

	private function row($sql)
	{
		$result = $this->query($sql);
		$row = $this->db->fetch_object($result);
		$this->db->free($result);
		return $row;
	}

	private function visibleTenant()
	{
		global $user;
		return $user->hasRight('societe', 'client', 'voir') ? '1' :
			'EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux sc WHERE sc.fk_soc=t.fk_soc AND sc.fk_user='.(int) $user->id.')';
	}

	/** One input per person, including all validated leases overlapping either boundary. */
	private function tenants($cost, $allocation, $lock)
	{
		$sql = 'SELECT t.rowid, t.ref, t.firstname, t.lastname, t.societe, '.$this->visibleTenant().' AS can_view';
		if ($allocation) {
			$sql .= ', s.amount_cents, s.lease_evidence FROM '.$this->prefix.'tenant_share s'
				.' LEFT JOIN '.$this->prefix.'immorenter t ON t.rowid=s.fk_renter AND t.entity='.$this->entity
				.' WHERE s.fk_allocation='.(int) $allocation.' ORDER BY t.rowid';
		} else {
			$sql .= ', r.rowid AS lease_id, r.ref AS lease_ref, r.date_start, r.date_end FROM '.$this->prefix.'immorent r'
				.' INNER JOIN '.$this->prefix.'immorenter t ON t.rowid=r.fk_renter AND t.entity=r.entity AND t.status=1'
				.' WHERE r.entity='.$this->entity.' AND r.status=1 AND r.fk_property='.(int) $cost->fk_property
				." AND r.date_start >= '1000-01-01' AND r.date_start <= '".$this->db->escape($cost->date_end)."'"
				." AND (r.date_end IS NULL OR (r.date_end >= r.date_start AND r.date_end >= '".$this->db->escape($cost->date_start)."'))"
				.' ORDER BY t.rowid, r.rowid';
		}
		$result = $this->query($sql.$lock);
		$tenants = array();
		while ($row = $this->db->fetch_object($result)) {
			// A partial list would silently move hidden shares to the owner.
			if (!$row->rowid || !$row->can_view) {
				throw new DomainException('SplitUnavailable');
			}
			$id = (int) $row->rowid;
			if (!isset($tenants[$id])) {
				$tenants[$id] = array('ref' => $row->ref, 'name' => trim($row->firstname.' '.$row->lastname) ?: $row->societe,
					'amount' => (int) ($row->amount_cents ?? 0), 'leases' => array());
			}
			if ($allocation) {
				$tenants[$id]['leases'] = json_decode($row->lease_evidence, true);
				if (empty($tenants[$id]['leases'])) {
					throw new RuntimeException('SplitFailed');
				}
			} else {
				$tenants[$id]['leases'][] = array('id' => (int) $row->lease_id, 'ref' => $row->lease_ref,
					'start' => $row->date_start, 'end' => $row->date_end);
			}
		}
		$this->db->free($result);
		return $tenants;
	}

	public function load($costId)
	{
		return $this->read($costId, false);
	}

	private function read($costId, $locking)
	{
		global $conf;
		$this->authorize($locking);
		$lock = $locking ? ' FOR UPDATE' : '';
		$cost = $this->row('SELECT c.rowid, c.entity, c.ref, c.label, c.fk_property, c.fk_cost_type, c.date_start, c.date_end,'
			.' CAST(c.amount AS DECIMAL(24,8)) AS amount, c.dispatch, c.status, p.ref AS property_ref, p.label AS property_label,'
			.' o.rowid AS fk_owner, ct.active AS type_active, ct.label AS type_label FROM '.$this->prefix.'immocost c'
			.' INNER JOIN '.$this->prefix.'immoproperty p ON p.rowid=c.fk_property AND p.entity=c.entity'
			.' INNER JOIN '.$this->prefix.'immoowner o ON o.rowid=COALESCE(NULLIF(c.fk_owner,0),p.fk_owner) AND o.entity=c.entity'
			.' INNER JOIN '.$this->prefix.'immocost_type ct ON ct.rowid=c.fk_cost_type AND ct.entity=c.entity'
			.' WHERE c.entity='.$this->entity.' AND c.rowid='.(int) $costId.$lock);
		if (!$cost) {
			throw new DomainException('SplitUnavailable');
		}
		$last = $this->row('SELECT rowid, active, amount_cents, owner_cents, currency, fk_owner, date_creation FROM '.$this->prefix
			.'tenant_allocation WHERE entity='.$this->entity.' AND fk_cost='.(int) $costId.' ORDER BY rowid DESC'.$this->db->plimit(1).$lock);
		$allocation = !empty($last->active) ? (int) $last->rowid : 0;
		if ($allocation) {
			$total = (int) $last->amount_cents;
			$cost->fk_owner = $last->fk_owner;
		} else {
			if ($cost->dispatch || $this->row('SELECT rowid FROM '.$this->prefix.'immocost_detail WHERE fk_immocost='.(int) $costId.$this->db->plimit(1).$lock)) {
				throw new DomainException('SplitLegacy');
			}
			$types = trim(getDolGlobalString('KREAIMMO_TYPECOST_ADJUST'));
			if ((int) $cost->status !== 1 || (int) $cost->type_active !== 1 || !preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', $types)
				|| !in_array((string) $cost->fk_cost_type, explode(',', $types), true)
				|| $cost->date_start < '1000-01-01' || $cost->date_end < $cost->date_start) {
				throw new DomainException('SplitIneligible');
			}
			// Never round a source with fractions of a cent into a different obligation.
			if (!preg_match('/^([0-9]{1,13})\.([0-9]{2})0{6}$/D', (string) $cost->amount, $parts)
				|| (int) $parts[1] * 100 + (int) $parts[2] <= 0 || !preg_match('/^[A-Z]{3}$/D', (string) $conf->currency)) {
				throw new DomainException('SplitSourceAmount');
			}
			$total = (int) $parts[1] * 100 + (int) $parts[2];
		}
		$tenants = $this->tenants($cost, $allocation, $lock);
		$owner = $allocation ? (int) $last->owner_cents : $total;
		if ($allocation && (!$tenants || array_sum(array_column($tenants, 'amount')) + $owner !== $total)) {
			throw new RuntimeException('SplitFailed');
		}
		return array('cost' => $cost, 'allocation' => $allocation, 'version' => (int) ($last->rowid ?? 0),
			'currency' => $allocation ? $last->currency : $conf->currency, 'total' => $total, 'owner' => $owner,
			'created' => $allocation ? $last->date_creation : null, 'tenants' => $tenants);
	}

	public function preview($costId, array $amounts)
	{
		return $this->plan($costId, $amounts, false);
	}

	private function plan($costId, array $amounts, $locking)
	{
		global $user;
		$this->authorize(true);
		$plan = $this->read($costId, $locking);
		if ($plan['allocation'] || !$plan['tenants'] || count($amounts) !== count($plan['tenants'])) {
			throw new DomainException('SplitChanged');
		}
		foreach ($plan['tenants'] as $id => $tenant) {
			if (!isset($amounts[$id]) || !is_string($amounts[$id])) {
				throw new DomainException('SplitChanged');
			}
			$value = trim($amounts[$id]);
			if ($value === '') {
				continue;
			}
			if (!preg_match('/^([0-9]{1,13})(?:[.,]([0-9]{1,2}))?$/D', $value, $parts)) {
				throw new DomainException('SplitInvalid');
			}
			$cents = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
			if ($cents > $plan['owner']) {
				throw new DomainException('SplitExcess');
			}
			$plan['tenants'][$id]['amount'] = $cents;
			$plan['owner'] -= $cents;
		}
		if ($plan['total'] === $plan['owner']) {
			throw new DomainException('SplitEmpty');
		}
		$plan['hash'] = hash('sha256', serialize(array((int) $user->id, $plan)));
		return $plan;
	}

	/** DoliDB nesting counts levels only. Isolate an allocation inside a caller's transaction too. */
	private function transaction(callable $work)
	{
		$nested = $this->db->transaction_opened > 0;
		if ($nested) {
			$this->query('SAVEPOINT ki_tenant_allocation');
		} elseif (!$this->db->begin()) {
			throw new RuntimeException('SplitFailed');
		}
		try {
			$result = $work();
			if ($nested) {
				$this->query('RELEASE SAVEPOINT ki_tenant_allocation');
			} elseif (!$this->db->commit()) {
				throw new RuntimeException('SplitFailed');
			}
			return $result;
		} catch (Throwable $error) {
			if ($nested) {
				$this->query('ROLLBACK TO SAVEPOINT ki_tenant_allocation');
				$this->query('RELEASE SAVEPOINT ki_tenant_allocation');
			} else {
				$this->db->rollback();
			}
			throw $error;
		}
	}

	private function dispatch($costId, $value)
	{
		global $user;
		$cost = new KreaImmoCost($this->db);
		if ($cost->fetch((int) $costId) <= 0 || $cost->setValueFrom('dispatch', $value, '', null, 'int', '', $user) <= 0) {
			throw new RuntimeException('SplitFailed');
		}
	}

	public function confirm($costId, array $amounts, $hash)
	{
		global $user;
		$this->authorize(true);
		return $this->transaction(function () use ($costId, $amounts, $hash, $user) {
			$plan = $this->plan($costId, $amounts, true);
			$cost = $plan['cost'];
			$config = $this->row("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE name='KREAIMMO_TYPECOST_ADJUST' AND entity=".$this->entity.' FOR UPDATE');
			if (!$config || trim($config->value) !== trim(getDolGlobalString('KREAIMMO_TYPECOST_ADJUST'))
				|| !is_string($hash) || !hash_equals($plan['hash'], $hash)) {
				throw new DomainException('SplitChanged');
			}
			$this->dispatch($costId, 1);
			$this->query('INSERT INTO '.$this->prefix.'tenant_allocation'
				.' (entity,fk_cost,fk_property,fk_owner,fk_cost_type,date_start,date_end,currency,amount_cents,owner_cents,date_creation,fk_user_creat)'
				.' VALUES ('.$this->entity.','.(int) $costId.','.(int) $cost->fk_property.','.(int) $cost->fk_owner.','.(int) $cost->fk_cost_type
				.",'".$this->db->escape($cost->date_start)."','".$this->db->escape($cost->date_end)."','".$plan['currency']."',"
				.$plan['total'].','.$plan['owner'].",'".$this->db->idate(dol_now())."',".(int) $user->id.')');
			$id = (int) $this->db->last_insert_id($this->prefix.'tenant_allocation');
			if ($id < 1) {
				throw new RuntimeException('SplitFailed');
			}
			foreach ($plan['tenants'] as $renter => $tenant) {
				if (!$tenant['amount']) {
					continue;
				}
				$evidence = json_encode($tenant['leases']);
				if ($evidence === false || strlen($evidence) > 65535) {
					throw new RuntimeException('SplitFailed');
				}
				$this->query('INSERT INTO '.$this->prefix.'tenant_share (fk_allocation,fk_renter,amount_cents,lease_evidence)'
					.' VALUES ('.$id.','.$renter.','.$tenant['amount'].",'".$this->db->escape($evidence)."')");
			}
			return $id;
		});
	}

	public function cancel($costId, $allocationId)
	{
		global $user;
		$this->authorize(true);
		$this->transaction(function () use ($costId, $allocationId, $user) {
			$plan = $this->read($costId, true);
			if (!$plan['allocation'] || $plan['allocation'] !== (int) $allocationId) {
				throw new DomainException('SplitChanged');
			}
			$result = $this->query('UPDATE '.$this->prefix.'tenant_allocation SET active=NULL, fk_user_cancel='.(int) $user->id
				.", date_cancel='".$this->db->idate(dol_now())."' WHERE rowid=".(int) $allocationId
				.' AND entity='.$this->entity.' AND fk_cost='.(int) $costId.' AND active=1');
			if ($this->db->affected_rows($result) !== 1) {
				throw new DomainException('SplitChanged');
			}
			$this->dispatch($costId, 0);
		});
	}

	/** Localized display only. All calculations and stored values are in integer cents. */
	public static function displayAmount($cents, $currency)
	{
		global $langs;
		$decimal = intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
		return price($decimal, 0, $langs, 0, 2, 2, $currency);
	}

	/** Aggregate the saved shares once per renter and month, independently of later lease changes. */
	public function monthly($year)
	{
		$this->authorize(false);
		$year = (int) $year;
		if ($year < 1000 || $year > 9999) {
			throw new DomainException('ChargeYearInvalid');
		}
		$types = trim(getDolGlobalString('KREAIMMO_TYPECOST_RENTER_RENTER'));
		if ($types !== '' && !preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', $types)) {
			throw new DomainException('SplitUnavailable');
		}
		$sql = 'SELECT t.rowid, t.ref, t.firstname, t.lastname, t.societe, a.currency, MONTH(a.date_start) AS month_no, SUM(s.amount_cents) AS cents'
			.' FROM '.$this->prefix.'tenant_allocation a INNER JOIN '.$this->prefix.'tenant_share s ON s.fk_allocation=a.rowid'
			.' INNER JOIN '.$this->prefix.'immorenter t ON t.rowid=s.fk_renter AND t.entity=a.entity'
			.' WHERE a.entity='.$this->entity." AND a.active=1 AND a.date_start BETWEEN '".$year."-01-01' AND '".$year."-12-31'"
			.($types === '' ? '' : ' AND a.fk_cost_type IN ('.$types.')')
			.' AND '.$this->visibleTenant().' GROUP BY t.rowid, t.ref, t.firstname, t.lastname, t.societe, a.currency, MONTH(a.date_start)'
			.' ORDER BY t.ref, t.rowid, a.currency, month_no';
		$result = $this->query($sql);
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$key = $row->rowid.'-'.$row->currency;
			$rows[$key]['label'] = $row->ref.' '.(trim($row->firstname.' '.$row->lastname) ?: $row->societe);
			$rows[$key]['currency'] = $row->currency;
			$rows[$key]['months'][(int) $row->month_no] = (int) $row->cents;
		}
		$this->db->free($result);
		return $rows;
	}
}
