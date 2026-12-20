<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/commonobjectkreaimmo.class.php';

/** Serialize native cost and legacy property split edits with tenant confirmation. */
abstract class KreaImmoCostGuard extends CommonObjectKreaImmo
{
	public function checkKreaImmoWriteAccess($creating = false)
	{
		global $conf, $langs;
		if (!parent::checkKreaImmoWriteAccess($creating)) {
			return false;
		}
		if ($this->table_element === 'kreaimmo_immocost') {
			if ($creating) {
				return true;
			}
			$id = (int) $this->id;
		} else {
			$id = (int) $this->fk_immocost;
		}
		$sql = 'SELECT c.rowid, a.rowid AS allocation_id FROM '.MAIN_DB_PREFIX.'kreaimmo_immocost c'
			.' LEFT JOIN '.MAIN_DB_PREFIX.'kreaimmo_tenant_allocation a ON a.fk_cost=c.rowid AND a.active=1'
			.' WHERE c.rowid='.$id.' AND c.entity='.(int) $conf->entity;
		$result = $this->db->query($sql.($this->db->transaction_opened ? ' FOR UPDATE' : ''));
		if (!$result || !($row = $this->db->fetch_object($result))) {
			return $this->denyKreaImmoWrite();
		}
		if ($row->allocation_id) {
			$langs->load('tenantallocation@kreaimmo');
			$this->error = $langs->transnoentities('SplitLocked');
			$this->errors[] = $this->error;
			return false;
		}
		return true;
	}

	// CommonObject starts its own transaction after the access check. Hold the lock across both.
	private function guardedWrite(callable $write)
	{
		if ($this->db->transaction_opened) {
			return $write();
		}
		if (!$this->db->begin()) {
			return -1;
		}
		try {
			$result = $write();
			if ($result < 0 || !$this->db->commit()) {
				$this->db->rollback();
				return -1;
			}
			return $result;
		} catch (Throwable $error) {
			$this->db->rollback();
			throw $error;
		}
	}

	public function createCommon(User $user, $notrigger = 0)
	{
		return $this->guardedWrite(fn () => parent::createCommon($user, $notrigger));
	}

	public function updateCommon(User $user, $notrigger = 0)
	{
		return $this->guardedWrite(fn () => parent::updateCommon($user, $notrigger));
	}

	public function setStatusCommon($user, $status, $notrigger = 0, $triggercode = '')
	{
		return $this->guardedWrite(fn () => parent::setStatusCommon($user, $status, $notrigger, $triggercode));
	}

	public function setStatut($status, $elementId = null, $elementType = '', $trigkey = '', $fieldstatus = '')
	{
		return $this->guardedWrite(fn () => parent::setStatut($status, $elementId, $elementType, $trigkey, $fieldstatus));
	}

	public function setValueFrom($field, $value, $table = '', $id = null, $format = '', $id_field = '', $fuser = null, $trigkey = '', $fk_user_field = 'fk_user_modif')
	{
		return $this->guardedWrite(fn () => parent::setValueFrom($field, $value, $table, $id, $format, $id_field, $fuser, $trigkey, $fk_user_field));
	}
}
