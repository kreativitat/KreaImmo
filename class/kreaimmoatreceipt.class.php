<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once __DIR__.'/../lib/kreaimmo_page.lib.php';
require_once __DIR__.'/kreaimmoreceipt.class.php';

/** The Drive index is independent of native balances. Only a reviewed plan may create drafts. */
final class KreaImmoAtReceipt
{
	private $db;
	private $entity;
	private $source;

	public static function allowed($write = false)
	{
		global $user, $conf, $dolibarr_main_db_readonly;
		return !empty($conf->global->KREAIMMO_AT_SOURCE) && isModEnabled('kreaimmo')
			&& !empty($user->id) && empty($user->socid) && empty($user->societe_id)
			&& $user->hasRight('societe', 'client', 'voir')
			&& kreaimmoPageHasRight('receipt', 'read') && kreaimmoPageHasRight('rent', 'read')
			&& kreaimmoPageHasRight('renter', 'read') && kreaimmoPageHasRight('property', 'read')
			&& (!$write || (empty($dolibarr_main_db_readonly) && kreaimmoPageHasRight('receipt', 'write')));
	}

	public function __construct($db)
	{
		global $conf;
		$this->db = $db;
		$this->entity = (int) $conf->entity;
		$this->source = json_decode($conf->global->KREAIMMO_AT_SOURCE ?? '', true);
		$this->guard(false);
	}

	private function guard($write)
	{
		global $conf;
		if (!self::allowed($write) || $this->entity < 1 || $this->entity !== (int) $conf->entity
			|| $conf->currency !== 'EUR' || ($this->source['entity'] ?? null) !== $this->entity
			|| $this->source !== json_decode($conf->global->KREAIMMO_AT_SOURCE, true)
			|| empty($this->source['folder']) || empty($this->source['owners'])) {
			throw new RuntimeException('Invalid AT company, currency or access');
		}
	}

	private function query($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RuntimeException('AT database operation failed');
		}
		return $result;
	}

	private function rows($sql)
	{
		$result = $this->query($sql);
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = (array) $row;
		}
		return $rows;
	}

	private function transaction(callable $work)
	{
		$this->guard(true);
		$level = (int) $this->db->transaction_opened;
		if (!$this->db->begin()) {
			throw new RuntimeException('Cannot start AT transaction');
		}
		try {
			if ($level) {
				$this->query('SAVEPOINT kreaimmo_at_receipt');
			}
			$result = $work();
			if ($level) {
				$this->query('RELEASE SAVEPOINT kreaimmo_at_receipt');
			}
			if (!$this->db->commit()) {
				throw new RuntimeException('AT commit outcome unknown');
			}
			return $result;
		} catch (Throwable $e) {
			if ($level) {
				$this->db->query('ROLLBACK TO SAVEPOINT kreaimmo_at_receipt');
			}
			while ($this->db->transaction_opened > $level) {
				$this->db->rollback();
			}
			throw $e;
		}
	}

	private function validate(array $row)
	{
		$patterns = array('contract' => '[1-9][0-9]{0,19}', 'number' => '[1-9][0-9]{0,19}',
			'landlord' => '[0-9]{9}', 'tenant' => '[0-9]{9}', 'article' => '[0-9]{6}-U-[0-9]{1,12}(-[A-Z0-9-]{1,24})?',
			'file' => '[a-zA-Z0-9_-]{10,128}', 'sha' => '[a-f0-9]{64}');
		foreach ($patterns as $key => $pattern) {
			if (!is_string($row[$key] ?? null) || !preg_match('/^'.$pattern.'$/D', $row[$key])) {
				throw new InvalidArgumentException('Invalid AT identifier');
			}
		}
		foreach (array('issued', 'received', 'start', 'end') as $key) {
			if (!is_string($row[$key] ?? null) || !preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/D', $row[$key], $m)
				|| !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
				throw new InvalidArgumentException('Invalid AT date');
			}
		}
		foreach (array('gross', 'withheld', 'net') as $key) {
			if (!is_int($row[$key] ?? null) || $row[$key] < 0 || $row[$key] > 99999999999) {
				throw new InvalidArgumentException('Invalid AT amount');
			}
		}
		if (count($row) !== 14 || $row['gross'] !== $row['net'] + $row['withheld'] || !$row['gross']
			|| $row['end'] < $row['start'] || $row['received'] > $row['issued']
			|| empty($this->source['owners'][$row['landlord']])) {
			throw new InvalidArgumentException('Review AT totals, dates or landlord');
		}
		ksort($row);
		return $row;
	}

	/** One fiscal identity can have several identical re-downloads. Never replace prior evidence. */
	public function sync(array $input)
	{
		global $user;
		$this->guard(true);
		if (PHP_SAPI !== 'cli' || empty($user->admin) || ($input['folder'] ?? null) !== $this->source['folder']
			|| empty($input['rows']) || !is_array($input['rows']) || count($input['rows']) > 5000) {
			throw new InvalidArgumentException('Invalid AT source');
		}
		$incoming = $files = array();
		foreach ($input['rows'] as $entry) {
			$row = $this->validate($entry);
			$ref = $row['contract'].'/'.$row['number'];
			$file = $row['file'];
			$sha = $row['sha'];
			unset($row['file'], $row['sha']);
			if (isset($files[$file]) || (isset($incoming[$ref]) && $incoming[$ref]['facts'] !== $row)) {
				throw new RuntimeException('Conflicting Drive evidence');
			}
			$files[$file] = true;
			$incoming[$ref]['facts'] = $row;
			$incoming[$ref]['files'][$file] = $sha;
		}
		return $this->transaction(function () use ($incoming, $user) {
			$table = MAIN_DB_PREFIX.'kreaimmo_at_receipt';
			$existing = $this->index(true);
			foreach ($existing as $ref => $old) {
				if (!isset($incoming[$ref]) || $old['facts'] !== $incoming[$ref]['facts']
					|| array_diff_assoc($old['files'], $incoming[$ref]['files'])) {
					throw new RuntimeException('Missing or changed AT evidence. Review Drive before syncing.');
				}
			}
			$added = 0;
			foreach ($incoming as $ref => $record) {
				ksort($record['files']);
				if (isset($existing[$ref]) && $record['files'] === $existing[$ref]['files']) {
					continue;
				}
				$json = json_encode($record, JSON_THROW_ON_ERROR);
				if (strlen($json) > 60000) {
					throw new RuntimeException('AT evidence exceeds storage limit');
				}
				// Bind NIFs and Drive identifiers away from the query logger.
				if (!isset($existing[$ref])) {
					$stmt = $this->db->prepare("INSERT INTO ".$table." (entity,at_ref,source_data,date_creation,fk_user_creat) VALUES (?,?,?,NOW(),?)");
					$ok = $stmt && $stmt->bind_param('issi', $this->entity, $ref, $json, $user->id);
					$added++;
				} else {
					$stmt = $this->db->prepare("UPDATE ".$table." SET source_data=? WHERE entity=? AND at_ref=?");
					$ok = $stmt && $stmt->bind_param('sis', $json, $this->entity, $ref);
				}
				if (!$ok || !$stmt->execute() || $stmt->affected_rows !== 1) {
					throw new RuntimeException('Cannot store AT evidence');
				}
				$stmt->close();
			}
			return $added;
		});
	}

	private function index($lock)
	{
		$rows = $this->rows('SELECT rowid,at_ref,source_data,fk_receipt FROM '.MAIN_DB_PREFIX.'kreaimmo_at_receipt'
			.' WHERE entity='.$this->entity.' ORDER BY rowid'.($lock ? ' FOR UPDATE' : ''));
		$index = array();
		foreach ($rows as $row) {
			$index[$row['at_ref']] = json_decode($row['source_data'], true, 16, JSON_THROW_ON_ERROR)
				+ array('id' => (int) $row['rowid'], 'receipt' => (int) $row['fk_receipt']);
		}
		return $index;
	}

	public function preview()
	{
		$this->guard(false);
		return $this->plan(false);
	}

	private function plan($lock)
	{
		$p = MAIN_DB_PREFIX.'kreaimmo_';
		$tail = $lock ? ' FOR UPDATE' : '';
		$index = $this->index($lock);
		$leases = $existing = $periods = array();
		$sql = "SELECT l.rowid,l.ref,l.fk_property,l.fk_renter,l.fk_owner,l.fk_soc,l.date_start,l.date_end,l.at_contract_number,"
			." t.nif,p.matricial_article FROM ".$p."immorent l"
			." JOIN ".$p."immorenter t ON t.rowid=l.fk_renter AND t.entity=l.entity"
			." JOIN ".$p."immoproperty p ON p.rowid=l.fk_property AND p.entity=l.entity AND p.fk_owner=l.fk_owner"
			." JOIN ".$p."immoowner o ON o.rowid=l.fk_owner AND o.entity=l.entity"
			." WHERE l.entity=".$this->entity." AND l.at_contract_number IS NOT NULL AND l.status IN (0,1) ORDER BY l.rowid";
		foreach ($this->rows($sql.$tail) as $lease) {
			$leases[$lease['at_contract_number']][] = $lease;
		}
		foreach ($this->rows('SELECT rowid,ref,fk_rent,fk_owner,fk_property,fk_renter,ROUND(total_amount*100) as gross_cents,'
			.' DATE(date_start) as start_on,DATE(date_end) as end_on FROM '.$p.'immoreceipt WHERE entity='.$this->entity.$tail) as $receipt) {
			$existing[$receipt['rowid']] = $receipt;
		}
		foreach ($index as $ref => $record) {
			$periods[$record['facts']['contract']][$ref] = $record['facts'];
		}
		$result = array();
		foreach ($index as $ref => $record) {
			$f = $record['facts'];
			$matches = $leases[$f['contract']] ?? array();
			$l = count($matches) === 1 ? $matches[0] : null;
			$state = 'ready';
			if (!$l || $l['nif'] !== $f['tenant'] || $l['matricial_article'] !== $f['article']
				|| (int) $l['fk_owner'] !== (int) ($this->source['owners'][$f['landlord']] ?? 0)
				|| !$l['date_start'] || $f['start'] < $l['date_start'] || ($l['date_end'] && $f['end'] > $l['date_end'])) {
				$state = 'unmatched';
				$l = null;
			} elseif ($record['receipt']) {
				$native = $existing[$record['receipt']] ?? null;
				$state = $native && $native['fk_rent'] === $l['rowid'] && $native['fk_property'] === $l['fk_property']
					&& $native['fk_owner'] === $l['fk_owner'] && $native['fk_renter'] === $l['fk_renter']
					&& (int) $native['gross_cents'] === $f['gross'] && $native['start_on'] === $f['start']
					&& $native['end_on'] === $f['end'] ? 'created' : 'conflict';
			} else {
				foreach ($periods[$f['contract']] as $otherRef => $period) {
					if ($otherRef !== $ref && $period['start'] <= $f['end'] && $period['end'] >= $f['start']) {
						$state = 'overlap';
						break;
					}
				}
				foreach ($existing as $native) {
					if ($native['ref'] === 'AT-'.str_replace('/', '-', $ref) || ($native['fk_rent'] === $l['rowid']
						&& (!$native['start_on'] || !$native['end_on'] || ($native['start_on'] <= $f['end'] && $native['end_on'] >= $f['start'])))) {
						$state = 'conflict';
						break;
					}
				}
			}
			$result[$record['id']] = $record + array('ref' => $ref, 'lease' => $l, 'state' => $state);
		}
		return $result;
	}

	public static function decimal($cents)
	{
		return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
	}

	public function digest(array $selection)
	{
		global $user;
		return hash('sha256', json_encode(array($this->entity, $user->id, $selection), JSON_THROW_ON_ERROR));
	}

	/** Rebuild the preview under locks. Only explicit selected ready rows may be applied. */
	public function confirm(array $ids, $hash)
	{
		global $user;
		return $this->transaction(function () use ($ids, $hash, $user) {
			$plan = $this->plan(true);
			$selected = array_intersect_key($plan, array_flip($ids));
			if (!$selected || count($ids) !== count($selected) || !hash_equals($this->digest($selected), $hash)) {
				throw new RuntimeException('Stale AT preview');
			}
			foreach ($selected as $record) {
				if ($record['state'] !== 'ready' || $record['receipt']) {
					throw new RuntimeException('AT receipt requires review');
				}
				$f = $record['facts'];
				$object = new KreaImmoReceipt($this->db);
				$object->ref = 'AT-'.str_replace('/', '-', $record['ref']);
				$object->label = 'AT '.$record['ref'];
				foreach (array('fk_property', 'fk_renter', 'fk_owner', 'fk_soc') as $field) {
					$object->$field = $record['lease'][$field];
				}
				$object->fk_rent = (int) $record['lease']['rowid'];
				$object->date_start = dol_stringtotime($f['start'].' 12:00:00');
				$object->date_end = dol_stringtotime($f['end'].' 12:00:00');
				$object->rentamount = self::decimal($f['gross']);
				$object->balance = $object->rentamount;
				$object->chargesamount = '0.00';
				$object->partial_payment = '0.00';
				// The receipt descriptor otherwise maps a zero status to SQL NULL.
				$object->fields['status']['notnull'] = 1;
				$object->paye = $object->status = 0;
				$id = $object->create($user);
				if ($id <= 0) {
					throw new RuntimeException('Unable to create AT draft');
				}
				$table = MAIN_DB_PREFIX.'kreaimmo_at_receipt';
				$result = $this->query('UPDATE '.$table.' SET fk_receipt='.(int) $id.', date_confirm=NOW(),fk_user_confirm='.(int) $user->id
					.' WHERE entity='.$this->entity.' AND rowid='.$record['id'].' AND fk_receipt IS NULL');
				if ($this->db->affected_rows($result) !== 1) {
					throw new RuntimeException('AT link already claimed');
				}
				$receipt = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaimmo_immoreceipt WHERE entity='.$this->entity.' AND rowid='.(int) $id
					.' AND fk_rent='.$object->fk_rent.' AND status=0 AND paye=0 AND ROUND(total_amount,2)='.self::decimal($f['gross'])
					.' AND ROUND(balance,2)='.self::decimal($f['gross'])." AND DATE(date_start)='".$f['start']."' AND DATE(date_end)='".$f['end']."'");
				if (!$receipt) {
					throw new RuntimeException('AT draft readback mismatch');
				}
			}
			return count($selected);
		});
	}
}
