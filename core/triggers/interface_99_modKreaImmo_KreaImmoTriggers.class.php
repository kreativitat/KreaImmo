<?php
/* Copyright (C) 2018-2019 Philippe GRAND <philippe.grand@atoo-net.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * \file    core/triggers/interface_99_kreaimmo_kreaimmoTriggers.class.php
 * \ingroup kreaimmo
 * \brief   Example trigger.
 *
 * Put detailed description here.
 *
 * \remarks You can create other triggers by copying this one.
 * - File name should be either:
 *      - interface_99_modkreaimmo_MyTrigger.class.php
 *      - interface_99_all_MyTrigger.class.php
 * - The file must stay in core/triggers
 * - The class name must be InterfaceMytrigger
 * - The constructor method must be named InterfaceMytrigger
 * - The name property name must be MyTrigger
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';


/**
 *  Class of triggers for kreaimmo module
 */
class InterfaceKreaImmoTriggers extends DolibarrTriggers
{
	/**
	 * @var DoliDB Database handler
	 */
	protected $db;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = "demo";
		$this->description = "kreaimmo triggers.";
		// 'development', 'experimental', 'dolibarr' or version
		$this->version = 'development';
		$this->picto = 'kreaimmo@kreaimmo';
	}

	/**
	 * Trigger name
	 *
	 * @return string Name of trigger file
	 */
	public function getName()
	{
		return $this->name;
	}

	/**
	 * Trigger description
	 *
	 * @return string Description of trigger file
	 */
	public function getDesc()
	{
		return $this->description;
	}


	/**
	 * Function called when a Dolibarrr business event is done.
	 * All functions "runTrigger" are triggered if file
	 * is inside directory core/triggers
	 *
	 * @param string 		$action 	Event action code
	 * @param CommonObject 	$object 	Object
	 * @param User 			$user 		Object user
	 * @param Translate 	$langs 		Object langs
	 * @param Conf 			$conf 		Object conf
	 * @return int              		<0 if KO, 0 if no triggered ran, >0 if OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
        if (empty($conf->kreaimmo->enabled)) return 0;     // Module not active, we do nothing

		// Native draft resets retain categories. Queue a review on revalidation
		// without changing the invoice, its existing tags or its validation outcome.
		if ($action === 'BILL_SUPPLIER_UNVALIDATE' && getDolGlobalString('KREAIMMO_UTILITY_AUTOMATION')
			&& $object->element === 'invoice_supplier' && (int) $object->entity === (int) $conf->entity && (int) $conf->entity > 0) {
			$sql = 'UPDATE '.MAIN_DB_PREFIX.'kreaimmo_utility_decision';
			$sql .= " SET outcome='review', reason='Revalidated', date_review=NULL, fk_reviewer=NULL";
			$sql .= " WHERE outcome IN ('linked','manual','review') AND entity=".(int) $conf->entity.' AND fk_invoice='.(int) $object->id;
			if (!$this->db->query($sql)) {
				dol_syslog('KreaImmo could not reopen utility review for supplier bill '.(int) $object->id, LOG_ERR);
			}
			return 0;
		}

        if ($action == 'KREAIMMO_VALIDATE')
		{
			dol_syslog("Trigger '".$this->name."' for action '$action' launched by ".__FILE__.". id=".$object->id);

		}

		return 0;
	}
}
