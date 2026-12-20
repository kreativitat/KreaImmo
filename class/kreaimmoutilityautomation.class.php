<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once __DIR__.'/kreaimmoutilitymatcher.class.php';
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

/** Company-local, post-validation classification of supplier bills. */
class KreaImmoUtilityAutomation
{
	const SETTING = 'KREAIMMO_UTILITY_AUTOMATION';
	public $entity;
	public $output = '';
	public $error = '';
	public $errors = array();
	private $db;

	public function __construct($db)
	{
		global $conf;
		$this->db = $db;
		$this->entity = (int) $conf->entity;
	}

	private function query($sql)
	{
		$result = $this->db->query($sql);
		if (!$result) {
			throw new RuntimeException('Utility automation database operation failed');
		}
		return $result;
	}

	private function rows($sql)
	{
		$result = $this->query($sql);
		$rows = array();
		while ($row = $this->db->fetch_object($result)) {
			$rows[] = $row;
		}
		$this->db->free($result);
		return $rows;
	}

	public static function allowed($write = false)
	{
		global $user;
		return !empty($user->id) && (int) $user->statut === 1 && empty($user->socid) && empty($user->societe_id)
			&& isModEnabled('kreaimmo') && isModEnabled('supplier_invoice') && isModEnabled('category')
			&& ($user->hasRight('kreaimmo', 'read') || $user->hasRight('kreaimmo', 'immocompteur', 'read'))
			&& $user->hasRight('fournisseur', 'facture', 'lire') && $user->hasRight('categorie', 'lire')
			&& (!$write || (($user->hasRight('kreaimmo', 'write') || $user->hasRight('kreaimmo', 'immocompteur', 'write'))
				&& $user->hasRight('fournisseur', 'facture', 'creer') && $user->hasRight('categorie', 'creer')));
	}

	private function requireWorker()
	{
		global $conf, $user;
		$this->entity = (int) $this->entity;
		if ($this->entity <= 0 || $this->entity !== (int) $conf->entity || !self::allowed(true)
			|| !$user->hasRight('societe', 'client', 'voir') || (!empty($user->entity) && (int) $user->entity !== $this->entity)
			|| !defined('Categorie::TYPE_SUPPLIER_INVOICE')
			|| !in_array($this->entity, array_map('intval', explode(',', getEntity('supplier_invoice'))), true)
			|| (isModEnabled('multicompany') && !$this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'entity WHERE active=1 AND rowid='.$this->entity))) {
			throw new RuntimeException('Check active company, internal scheduler user and native utility permissions');
		}
	}

	/** Refuse missing, duplicated, moved or re-purposed native category mappings. */
	private function checkRules(array $rules, $lock = false)
	{
		if (($rules['entity'] ?? null) !== $this->entity || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $rules['since'] ?? '')
			|| empty($rules['products']) || !is_array($rules['products']) || !is_array($rules['suppliers'] ?? null)
			|| !is_array($rules['categories'] ?? null) || count($rules['categories']) !== 3) {
			throw new RuntimeException('Invalid utility automation settings');
		}
		$services = KreaImmoUtilityMatcher::SERVICES;
		foreach ($rules['products'] as $id => $product) {
			if (!is_int($id) || $id < 1 || empty($product['ref']) || empty($product['label'])
				|| !in_array($product['service'] ?? '', array_merge($services, array('ADJUSTMENT')), true)) {
				throw new RuntimeException('Invalid utility product mapping');
			}
		}
		foreach ($rules['suppliers'] as $id => $codes) {
			if (!is_int($id) || $id < 1 || !is_array($codes) || !$codes || array_diff($codes, $services)) {
				throw new RuntimeException('Invalid supplier review hints');
			}
		}
		$category = new Categorie($this->db);
		$kind = (int) $category->MAP_ID[Categorie::TYPE_SUPPLIER_INVOICE];
		$sql = 'SELECT m.rowid, m.ref, c.rowid AS category_id, c.ref_ext FROM '.MAIN_DB_PREFIX.'c_kreaimmo_immocompteur_type m';
		$sql .= ' JOIN '.MAIN_DB_PREFIX.'categorie c ON c.entity=m.entity AND c.type='.$kind.' AND c.fk_parent=0';
		$sql .= " AND c.ref_ext=CONCAT('kreaimmo:utility:',m.rowid,':',m.ref)";
		$sql .= " WHERE m.active=1 AND m.entity=".$this->entity." AND m.ref IN ('WATER','ELECTRICITY','GAS')";
		$sql .= ' AND c.entity IN ('.getEntity('category').') ORDER BY c.rowid';
		$mapped = $this->rows($sql.($lock ? ' FOR UPDATE' : ''));
		if (count($mapped) !== 3 || array_diff($services, array_column($mapped, 'ref'))) {
			throw new RuntimeException('Expected exactly one company category for each active utility');
		}
		foreach ($mapped as $row) {
			if (($rules['categories'][$row->ref] ?? null) !== (int) $row->category_id
				|| $row->ref_ext !== 'kreaimmo:utility:'.$row->rowid.':'.$row->ref) {
				throw new RuntimeException('Company utility category changed');
			}
		}
	}

	/** Install once using an explicitly reviewed catalogue. Never move the original cutoff on a retry. */
	public function enable(array $products, array $suppliers, array $categories)
	{
		global $user;
		$this->requireWorker();
		if (PHP_SAPI !== 'cli' || empty($user->admin) || !isModEnabled('cron') || !$user->hasRight('cron', 'create')) {
			throw new RuntimeException('Internal administrator and native scheduler required');
		}
		require_once DOL_DOCUMENT_ROOT.'/cron/class/cronjob.class.php';
		$now = dol_now();
		$rules = array('entity' => $this->entity, 'since' => substr($this->db->idate($now), 0, 10),
			'products' => $products, 'suppliers' => $suppliers, 'categories' => $categories);
		$depth = (int) $this->db->transaction_opened;
		if (!$this->db->begin()) {
			throw new RuntimeException('Cannot start utility configuration');
		}
		try {
			$this->checkRules($rules, true);
			$sql = 'SELECT rowid,status,classesname FROM '.MAIN_DB_PREFIX.'cronjob WHERE entity='.$this->entity;
			$jobs = $this->rows($sql." AND objectname='KreaImmoUtilityAutomation' AND methodename='run' FOR UPDATE");
			$existing = dolibarr_get_const($this->db, self::SETTING, $this->entity);
			$path = '/kreaimmo/class/kreaimmoutilityautomation.class.php';
			if ($existing || $jobs) {
				$stored = json_decode($existing, true, 16, JSON_THROW_ON_ERROR);
				$rules['since'] = $stored['since'] ?? '';
				$this->checkRules($rules);
				if ($rules !== $stored || count($jobs) !== 1 || (int) $jobs[0]->status !== 1 || $jobs[0]->classesname !== $path) {
					throw new RuntimeException('Existing configuration or job differs. Review before changing');
				}
				$id = (int) $jobs[0]->rowid;
			} else {
				foreach ($products as $productId => $rule) {
					$rows = $this->rows('SELECT ref,label FROM '.MAIN_DB_PREFIX.'product WHERE tobuy=1 AND rowid='.$productId.' AND entity IN ('.getEntity('product').')');
					if (!$rows || $rows[0]->ref !== $rule['ref'] || $rows[0]->label !== $rule['label']) {
						throw new RuntimeException('Review product visibility and identity before enabling');
					}
				}
				if ($suppliers && count($this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'societe WHERE rowid IN ('.implode(',', array_keys($suppliers)).') AND entity IN ('.getEntity('societe').')')) !== count($suppliers)) {
					throw new RuntimeException('Supplier hint outside current company visibility');
				}
				// date_valid is a DATE. Exclude bills already validated today without excluding older drafts.
				$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'kreaimmo_utility_decision (entity,fk_invoice,outcome,reason,fk_user,date_creation)';
				$sql .= " SELECT entity,rowid,'baseline','Existing',".(int) $user->id.",'".$this->db->idate($now)."' FROM ".MAIN_DB_PREFIX.'facture_fourn';
				$sql .= " WHERE entity=".$this->entity." AND type=0 AND fk_statut IN (1,2) AND date_valid>='".$rules['since']."'";
				$this->query($sql);
				$json = json_encode($rules, JSON_THROW_ON_ERROR);
				if (dolibarr_set_const($this->db, self::SETTING, $json, 'chaine', 0, '', $this->entity) <= 0
					|| dolibarr_get_const($this->db, self::SETTING, $this->entity) !== $json) {
					throw new RuntimeException('Cannot verify company settings');
				}
				$job = new Cronjob($this->db);
				$job->entity = $this->entity;
				$job->label = 'KreaImmo supplier utility bills';
				$job->jobtype = 'method';
				$job->classesname = $path;
				$job->objectname = 'KreaImmoUtilityAutomation';
				$job->methodename = 'run';
				$job->module_name = 'kreaimmo';
				$job->frequency = 5;
				$job->unitfrequency = 60;
				$job->priority = 60;
				$job->status = 1;
				$job->test = '1';
				$job->datestart = $now;
				$job->datenextrun = $now;
				$id = $job->create($user);
				if ($id <= 0) {
					throw new RuntimeException('Cannot register native utility job');
				}
			}
			if (!$this->db->commit()) {
				throw new RuntimeException('Verify configuration before retrying');
			}
			return $id;
		} catch (Throwable $e) {
			$this->rollbackTo($depth);
			throw $e;
		}
	}

	/** A native trigger may throw with an additional DoliDB transaction still open. */
	private function rollbackTo($depth)
	{
		while ($this->db->transaction_opened > $depth) {
			$this->db->rollback();
		}
	}

	/** Return only pending cases visible to this internal supplier invoice reader. */
	public function pending($page = 0, $id = 0)
	{
		global $user, $conf;
		if (!self::allowed() || $this->entity !== (int) $conf->entity || $this->entity < 1) {
			throw new RuntimeException('Utility bill access denied');
		}
		$sql = 'SELECT d.rowid, d.fk_invoice, d.reason, d.outcome, f.ref, f.ref_supplier, f.datef, s.nom';
		$sql .= ' FROM '.MAIN_DB_PREFIX.'kreaimmo_utility_decision d JOIN '.MAIN_DB_PREFIX.'facture_fourn f ON f.rowid=d.fk_invoice AND f.entity=d.entity';
		$sql .= ' JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid=f.fk_soc AND s.entity IN ('.getEntity('societe').')';
		$sql .= ' WHERE d.entity='.$this->entity.' AND f.entity IN ('.getEntity('supplier_invoice').') AND f.fk_statut IN (1,2) AND f.type=0';
		$sql .= " AND d.date_review IS NULL AND (d.outcome='review' OR (d.outcome='linked' AND NOT EXISTS (SELECT 1 FROM ";
		$sql .= MAIN_DB_PREFIX.'categorie_supplier_invoice l WHERE l.fk_supplier_invoice=f.rowid AND l.fk_categorie=d.fk_category)))';
		if (!$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux a WHERE a.fk_soc=f.fk_soc AND a.fk_user='.(int) $user->id.')';
		}
		if ($id) {
			$sql .= ' AND d.rowid='.(int) $id;
		}
		$rows = $this->rows($sql.' ORDER BY d.rowid DESC'.$this->db->plimit(51, 50 * max(0, (int) $page)));
		foreach ($rows as $item) {
			if (!checkUserAccessToObject($user, array('fournisseur'), (int) $item->fk_invoice, 'facture_fourn', array('facture'), 'fk_soc', 'rowid')) {
				throw new RuntimeException('Supplier invoice access denied');
			}
		}
		return $rows;
	}

	/** Acknowledge the review only. Service corrections belong on the native bill. */
	public function markReviewed($id)
	{
		global $user;
		if (!self::allowed(true) || (int) $id <= 0 || !$this->pending(0, $id)) {
			throw new RuntimeException('Review unavailable');
		}
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'kreaimmo_utility_decision SET fk_reviewer='.(int) $user->id;
		$sql .= ", date_review='".$this->db->idate(dol_now())."' WHERE rowid=".(int) $id.' AND entity='.$this->entity.' AND date_review IS NULL';
		$this->query($sql);
	}

	/** Native Cronjob::run_jobs entry point. Reload rights in the selected company. */
	public function run()
	{
		global $user;
		$original = $user;
		try {
			// Cronjob switches company. Never merge its rights into the previous global actor.
			$actor = new User($this->db);
			if (empty($original->id) || $actor->fetch((int) $original->id) <= 0) {
				throw new RuntimeException('Missing scheduler user');
			}
			$user = $actor;
			$user->clearrights();
			$user->loadRights('', 1);
			$summary = $this->process(false);
			$this->output = json_encode($summary, JSON_THROW_ON_ERROR);
			if ($summary['failed']) {
				throw new RuntimeException('Some supplier bill decisions failed. Check native permissions and mappings');
			}
			return 0;
		} catch (Throwable $e) {
			$this->error = 'KreaImmo utility classification failed. Check company, permissions and settings.';
			$this->errors = array($this->error);
			return -1;
		} finally {
			$user = $original;
		}
	}

	/** Bounded catch-up after downtime, with the original validation cutoff. */
	public function process($preview = true)
	{
		$this->requireWorker();
		$rules = json_decode(dolibarr_get_const($this->db, self::SETTING, $this->entity), true, 16, JSON_THROW_ON_ERROR);
		$this->checkRules($rules);
		$summary = array('linked' => 0, 'review' => 0, 'manual' => 0, 'other' => 0, 'skipped' => 0, 'failed' => 0);
		$sql = 'SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture_fourn f JOIN '.MAIN_DB_PREFIX.'societe s';
		$sql .= ' ON s.rowid=f.fk_soc AND s.entity IN ('.getEntity('societe').') LEFT JOIN '.MAIN_DB_PREFIX.'kreaimmo_utility_decision d';
		$sql .= ' ON d.entity=f.entity AND d.fk_invoice=f.rowid WHERE f.entity='.$this->entity;
		$sql .= " AND f.type=0 AND f.fk_statut IN (1,2) AND f.date_valid>='".$rules['since']."' AND d.rowid IS NULL";
		foreach ($this->rows($sql.' ORDER BY f.rowid'.$this->db->plimit(100)) as $row) {
			try {
				$summary[$this->processOne((int) $row->rowid, $rules, $preview)]++;
			} catch (Throwable $e) {
				$summary['failed']++;
				dol_syslog('KreaImmo utility decision failed for company '.$this->entity.' invoice '.(int) $row->rowid, LOG_ERR);
			}
		}
		return $summary;
	}

	private function processOne($id, array $rules, $preview)
	{
		global $user;
		$depth = (int) $this->db->transaction_opened;
		if (!$this->db->begin()) {
			throw new RuntimeException('Cannot start invoice decision');
		}
		try {
			$this->checkRules($rules, !$preview);
			$sql = 'SELECT f.fk_soc,f.libelle,s.nom FROM '.MAIN_DB_PREFIX.'facture_fourn f';
			$sql .= ' JOIN '.MAIN_DB_PREFIX.'societe s ON s.rowid=f.fk_soc AND s.entity IN ('.getEntity('societe').')';
			$sql .= ' WHERE f.entity='.$this->entity.' AND f.rowid='.$id.' AND f.type=0 AND f.fk_statut IN (1,2)';
			$sql .= " AND f.date_valid>='".$rules['since']."'";
			$rows = $this->rows($sql.($preview ? '' : ' FOR UPDATE'));
			$seen = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaimmo_utility_decision WHERE entity='.$this->entity.' AND fk_invoice='.$id);
			$outcome = 'skipped';
			if ($rows && !$seen) {
				if (!checkUserAccessToObject($user, array('fournisseur'), $id, 'facture_fourn', array('facture'), 'fk_soc', 'rowid')) {
					throw new RuntimeException('Supplier invoice access denied');
				}
				$sql = 'SELECT d.fk_product,d.label,d.description,p.ref AS product_ref,p.label AS product_label,p.tobuy';
				$sql .= ' FROM '.MAIN_DB_PREFIX.'facture_fourn_det d LEFT JOIN '.MAIN_DB_PREFIX.'product p';
				$sql .= ' ON p.rowid=d.fk_product AND p.entity IN ('.getEntity('product').') WHERE d.fk_facture_fourn='.$id;
				$lines = $this->rows($sql.' ORDER BY d.rowid'.($preview ? '' : ' FOR UPDATE'));
				$sql = 'SELECT l.fk_categorie FROM '.MAIN_DB_PREFIX.'categorie_supplier_invoice l JOIN '.MAIN_DB_PREFIX.'categorie c ON c.rowid=l.fk_categorie';
				$sql .= " WHERE l.fk_supplier_invoice=".$id." AND c.ref_ext LIKE 'kreaimmo:utility:%' ORDER BY l.fk_categorie";
				$tags = array_map('intval', array_column($this->rows($sql.($preview ? '' : ' FOR UPDATE')), 'fk_categorie'));
				list($outcome, $reason, $service) = KreaImmoUtilityMatcher::decide($rules, (int) $rows[0]->fk_soc, $rows[0]->nom, $rows[0]->libelle, $lines, $tags);
				if (!$preview) {
					$category = $service ? $rules['categories'][$service] : null;
					if ($category) {
						$invoice = new FactureFournisseur($this->db);
						$tag = new Categorie($this->db);
						if ($invoice->fetch($id) <= 0 || (int) $invoice->entity !== $this->entity || $tag->fetch($category) <= 0
							|| (int) $tag->entity !== $this->entity || $tag->add_type($invoice, Categorie::TYPE_SUPPLIER_INVOICE) !== 1
							|| array_map('intval', array_column($this->rows($sql.' FOR UPDATE'), 'fk_categorie')) !== array($category)) {
							throw new RuntimeException('Native service link failed');
						}
					}
					$sql = 'INSERT INTO '.MAIN_DB_PREFIX.'kreaimmo_utility_decision (entity,fk_invoice,outcome,reason,fk_category,fk_user,date_creation)';
					$sql .= " VALUES (".$this->entity.",".$id.",'".$this->db->escape($outcome)."','".$this->db->escape($reason)."',";
					$sql .= ($category ?: 'NULL').",".(int) $user->id.",'".$this->db->idate(dol_now())."')";
					$this->query($sql);
				}
			}
			if (!$this->db->commit()) {
				throw new RuntimeException('Verify utility outcome before retrying');
			}
			return $outcome;
		} catch (Throwable $e) {
			$this->rollbackTo($depth);
			throw $e;
		}
	}
}
