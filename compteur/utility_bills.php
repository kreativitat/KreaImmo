<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

define('CSRFCHECK_WITH_TOKEN', 1);
$root = dirname(__DIR__, 3);
if (!is_file($root.'/main.inc.php')) {
	$root = !empty($_SERVER['CONTEXT_DOCUMENT_ROOT']) ? $_SERVER['CONTEXT_DOCUMENT_ROOT'] : dirname(__DIR__, 2);
}
require $root.'/main.inc.php';

require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
require_once __DIR__.'/../lib/kreaimmo_page.lib.php';
require_once __DIR__.'/../class/kreaimmoutilityautomation.class.php';

kreaimmoRequirePageAccess('immocompteur');
$langs->loadLangs(array('utilitybills@kreaimmo', 'bills', 'companies', 'other'));
$queue = new KreaImmoUtilityAutomation($db);
if (!KreaImmoUtilityAutomation::allowed() || !getDolGlobalString(KreaImmoUtilityAutomation::SETTING)) {
	httponly_accessforbidden($langs->trans('ErrorForbidden'));
}
$base = dol_buildpath('/kreaimmo/compteur/utility_bills.php', 1);
$back = dol_buildpath('/kreaimmo/compteur/immocompteur_list.php', 1);
$page = min(100000, max(0, GETPOSTINT('page')));
$write = KreaImmoUtilityAutomation::allowed(true);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && GETPOST('action', 'aZ09', 2) === 'reviewed') {
	if (!$write || GETPOSTINT('company', 2) !== (int) $conf->entity) {
		httponly_accessforbidden($langs->trans('ErrorForbidden'));
	}
	try {
		$queue->markReviewed(GETPOSTINT('decision', 2));
		setEventMessages($langs->trans('UtilityClosed'), null, 'mesgs');
	} catch (Throwable $e) {
		setEventMessages($langs->trans('UtilityUnavailable'), null, 'errors');
	}
	header('Location: '.$base.'?page='.$page);
	exit;
}

$title = $langs->trans('UtilityReview');
llxHeader('', $title, '', '', 0, 0, array(), array('/kreaimmo/css/utilitybills.css'), '', 'ki-utility-bills');
print load_fiche_titre($title, '<a href="'.$back.'">'.$langs->trans('BackToList').'</a>', 'bill');
print '<p class="opacitymedium">'.$langs->trans('UtilityInstructions').'</p>';
try {
	$rows = $queue->pending($page);
} catch (Throwable $e) {
	print '<div class="error" role="alert">'.$langs->trans('UtilityUnavailable').'</div>';
	llxFooter();
	$db->close();
	exit;
}
if (!$rows) {
	print '<div class="info" role="status">'.$langs->trans('UtilityClear').'</div>';
} else {
	print '<div class="div-table-responsive"><table id="ki-bill-review" class="liste centpercent"><thead><tr class="liste_titre">';
	foreach (array('SupplierInvoice', 'Supplier', 'Date', 'UtilityReason') as $key) {
		print '<th scope="col">'.$langs->trans($key).'</th>';
	}
	if ($write) {
		print '<th scope="col" class="right">'.$langs->trans('UtilityAction').'</th>';
	}
	print '</tr></thead><tbody>';
	foreach (array_slice($rows, 0, 50) as $row) {
		$reason = $row->outcome === 'linked' ? 'Removed' : $row->reason;
		$url = DOL_URL_ROOT.'/fourn/facture/card.php?facid='.(int) $row->fk_invoice;
		print '<tr class="oddeven"><td><a href="'.$url.'">'.dol_escape_htmltag($row->ref).'</a>';
		print '<br><span class="opacitymedium">'.dol_escape_htmltag($row->ref_supplier).'</span></td>';
		print '<td class="ki-supplier">'.dol_escape_htmltag($row->nom).'</td><td class="ki-date nowrap">'.dol_print_date($db->jdate($row->datef), 'day').'</td>';
		print '<td>'.$langs->trans('UtilityReason'.$reason).'</td>';
		if ($write) {
			print '<td class="right"><form method="post" action="'.$base.'?page='.$page.'">';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="reviewed">';
			print '<input type="hidden" name="company" value="'.(int) $conf->entity.'"><input type="hidden" name="decision" value="'.(int) $row->rowid.'">';
			print '<button type="submit" class="button smallpaddingimp">'.$langs->trans('UtilityReviewed').'</button></form></td>';
		}
		print '</tr>';
	}
	print '</tbody></table></div>';
}
if ($page) {
	print '<a class="butAction" href="'.$base.'?page='.($page - 1).'">'.$langs->trans('Previous').'</a>';
}
if (count($rows) > 50) {
	print '<a class="butAction" href="'.$base.'?page='.($page + 1).'">'.$langs->trans('Next').'</a>';
}
llxFooter();
$db->close();
