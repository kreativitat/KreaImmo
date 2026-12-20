<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

define('CSRFCHECK_WITH_TOKEN', 1);
// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME']; $tmp2 = realpath(__FILE__); $i = strlen($tmp) - 1; $j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--; $j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

dol_include_once('/kreaimmo/lib/kreaimmo_page.lib.php');
kreaimmoRequirePageAccess('cost');
require_once __DIR__.'/../class/kreaimmotenantallocation.class.php';
$langs->loadLangs(array('kreaimmo@kreaimmo', 'spreadcharges@kreaimmo', 'tenantallocation@kreaimmo', 'other'));

$id = GETPOSTINT('id');
$page = max(0, GETPOSTINT('page'));
$action = GETPOST('action', 'aZ09', 2);
$canWrite = KreaImmoTenantAllocation::allowed(true);
if (!KreaImmoTenantAllocation::allowed() || ($action && ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$canWrite))) {
	httponly_accessforbidden();
}

$base = dol_buildpath('/kreaimmo/cost/tenant_allocation.php', 1);
$back = dol_buildpath('/kreaimmo/cost/immopreadcharges_card.php', 1);
$sessionKey = 'ki_tenant_split_'.(int) $conf->entity.'_'.(int) $user->id.'_'.$id;
$service = new KreaImmoTenantAllocation($db);
$amounts = array();
$preview = false;
$state = null;
$errorKey = '';
try {
	$state = $service->load($id);
	$back .= '?selectyearcost='.(int) substr($state['cost']->date_start, 0, 4).'&page='.$page;
	if ($action === 'confirm' || $action === 'undo') {
		if ($action === 'confirm') {
			$review = $_SESSION[$sessionKey] ?? null;
			$hash = GETPOST('review', 'aZ09', 2);
			if (!$review || !is_string($hash) || !hash_equals($review['hash'], $hash)) {
				throw new DomainException('SplitChanged');
			}
			$service->confirm($id, $review['amounts'], $hash);
		} else {
			if (GETPOST('acknowledge', 'aZ09', 2) !== 'yes') {
				throw new DomainException('SplitConfirmUndo');
			}
			$service->cancel($id, GETPOSTINT('allocation', 2));
		}
		unset($_SESSION[$sessionKey]);
		setEventMessages($langs->transnoentities($action === 'undo' ? 'SplitUndone' : 'SplitSaved'), null, 'mesgs');
		header('Location: '.$base.'?id='.$id.'&page='.$page, true, 303);
		exit;
	}
	if ($action === 'preview') {
		unset($_SESSION[$sessionKey]);
		$amounts = GETPOST('amounts', 'array:none', 2);
		$state = $service->preview($id, $amounts);
		$_SESSION[$sessionKey] = array('hash' => $state['hash'], 'amounts' => $amounts);
		$preview = true;
	} elseif ($action === 'revise') {
		$amounts = $_SESSION[$sessionKey]['amounts'] ?? array();
		unset($_SESSION[$sessionKey]);
	}
} catch (DomainException | RuntimeException $error) {
	$errorKey = $error->getMessage();
}

$title = $langs->trans('SplitTitle');
// Dolibarr builds print URLs from POST fields, including manual amounts and the review hash.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$conf->global->MAIN_PRINT_DISABLELINK = 1;
}
llxHeader('', $title, '', '', 0, 0, array(), array('/kreaimmo/css/tenantallocation.css'), '', 'ki-tenant-allocation');
print '<div class="ki-split">';
print load_fiche_titre($title, '<a href="'.dol_escape_htmltag($back).'">'.$langs->trans('MenuSpreadCharges').'</a>', 'fa-coins_fas');
if ($errorKey) {
	print '<div class="warning" role="alert">'.$langs->trans($errorKey).'</div>';
}
if ($state) {
	$cost = $state['cost'];
	$saved = $state['allocation'] > 0;
	$editing = !$preview && !$saved && $canWrite && $state['tenants'];
	$money = static fn ($value) => KreaImmoTenantAllocation::displayAmount($value, $state['currency']);
	$day = static fn ($date) => dol_print_date($db->jdate($date), 'day');
	$step = $saved ? 'ChargeAllocated' : ($preview ? 'SplitReview' : 'ChargePending');
	print '<div class="ki-split-source">';
	print '<div><a href="'.dol_buildpath('/kreaimmo/cost/immocost_card.php', 1).'?id='.$id.'">'.dol_escape_htmltag($cost->ref).'</a> ';
	print dol_escape_htmltag($cost->label ?? '').' '.dolGetBadge($langs->trans($step), '', $saved ? 'success' : 'secondary');
	print '<div class="opacitymedium">'.dol_escape_htmltag($cost->type_label).' · '.$day($cost->date_start).' – '.$day($cost->date_end).'</div>';
	print '<div>'.dol_escape_htmltag(trim($cost->property_ref.' '.$cost->property_label)).'</div></div>';
	print '<div class="right">'.$langs->trans('SplitTotal').'<strong>'.$money($state['total']).'</strong></div></div>';
	if (!$state['tenants']) {
		print '<p role="status">'.$langs->trans('SplitNoTenants').'</p>';
	} elseif (!$canWrite && !$saved) {
		print '<p role="status">'.$langs->trans('ChargePending').'</p>';
	} else {
		print '<p id="split-help">'.($saved ? $langs->trans('SplitRecorded', dol_print_date($db->jdate($state['created']), 'dayhour'))
			: $langs->trans($preview ? 'SplitReviewHelp' : 'SplitHelp')).'</p>';
		print '<form method="post" action="'.$base.'">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="id" value="'.$id.'">';
		print '<input type="hidden" name="page" value="'.$page.'">';
		print '<table class="liste centpercent" id="ki-shares"><thead><tr class="liste_titre"><th scope="col">'.$langs->trans('SplitTenant').'</th>';
		print '<th scope="col">'.$langs->trans('SplitContracts').'</th><th class="right" scope="col">'.$langs->trans('Amount').' ('.dol_escape_htmltag($state['currency']).')</th></tr></thead><tbody>';
		foreach ($state['tenants'] as $renter => $tenant) {
			$label = dol_escape_htmltag(trim($tenant['ref'].' '.$tenant['name']));
			print '<tr class="oddeven"><th scope="row">'.($editing ? '<label for="amount-'.$renter.'">'.$label.'</label>' : $label).'</th><td>';
			foreach ($tenant['leases'] as $lease) {
				print '<div>'.dol_escape_htmltag($lease['ref']).' <span class="opacitymedium">'.$day($lease['start']).' – ';
				print ($lease['end'] ? $day($lease['end']) : $langs->trans('SplitOpen')).'</span></div>';
			}
			print '</td><td class="right">';
			if ($editing) {
				$value = is_string($amounts[$renter] ?? null) ? $amounts[$renter] : '';
				print '<input type="text" inputmode="decimal" maxlength="16" class="right" id="amount-'.$renter.'" name="amounts['.$renter.']"';
				print ' aria-describedby="split-help" value="'.dol_escape_htmltag($value).'" placeholder="0'.dol_escape_htmltag($langs->transnoentities('SeparatorDecimal')).'00">';
			} else {
				print $money($tenant['amount']);
			}
			print '</td></tr>';
		}
		print '</tbody></table>';
		if (!$editing) {
			print '<dl class="ki-split-totals"><dt>'.$langs->trans('SplitTenantsTotal').'</dt><dd>'.$money($state['total'] - $state['owner']).'</dd>';
			print '<dt>'.$langs->trans('SplitOwner').'</dt><dd>'.$money($state['owner']).'</dd>';
			print '<dt>'.$langs->trans('Total').'</dt><dd>'.$money($state['total']).'</dd></dl>';
		}
		print '<div class="ki-split-actions">';
		if ($editing) {
			print '<button class="button" type="submit" name="action" value="preview">'.$langs->trans('SplitPreview').'</button>';
		} elseif ($preview) {
			print '<input type="hidden" name="review" value="'.$state['hash'].'">';
			print '<button type="submit" name="action" value="revise" class="button button-cancel">'.$langs->trans('SplitRevise').'</button>';
			print '<button type="submit" name="action" value="confirm" class="button">'.$langs->trans('SplitConfirm').'</button>';
		} elseif ($canWrite) {
			print '<details><summary>'.$langs->trans('SplitUndo').'</summary>';
			print '<input type="hidden" name="allocation" value="'.$state['allocation'].'">';
			print '<label><input type="checkbox" name="acknowledge" value="yes" required> '.$langs->trans('SplitConfirmUndo').'</label> ';
			print '<button class="button button-delete" type="submit" name="action" value="undo">'.$langs->trans('SplitUndo').'</button></details>';
		}
		print '</div></form>';
	}
}
print '</div>';
llxFooter();
$db->close();
