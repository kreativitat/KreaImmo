<?php
/* Copyright (C) 2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/** Annual charge allocation report and entry point for individual splits. */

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
$base = dol_buildpath('/kreaimmo/cost/immopreadcharges_card.php', 1);
$action = GETPOST('action', 'aZ09');
// Installed menus still point to the former create form. Keep this alias read-only.
if ($action === 'create' && ($_SERVER['REQUEST_METHOD'] === 'GET' || GETPOST('actionlogin', 'aZ09', 2) === 'login')
	&& kreaimmoPageHasRight('cost', 'read')) {
	header('Location: '.$base.'?mainmenu=kreaimmo&leftmenu=kreaimmo_immospreadcharge');
	exit;
}
kreaimmoRequirePageAccess('cost');
require_once __DIR__.'/../class/kreaimmochargelist.class.php';
require_once __DIR__.'/../class/kreaimmotenantallocation.class.php';
require_once __DIR__.'/../class/html.formkreaimmo.class.php';
$langs->loadLangs(array('kreaimmo@kreaimmo', 'spreadcharges@kreaimmo', 'tenantallocation@kreaimmo', 'other'));

if (GETPOST('cancel', 'alpha')) {
	header('Location: '.dol_buildpath('/kreaimmo/cost/immocost_list.php', 1));
	exit;
}

$report = new KreaImmoChargeList($db);
$showProperty = kreaimmoPageHasRight('property', 'read');
$limit = min(100, max(1, (int) $conf->liste_limit));
$page = max(0, GETPOSTINT('page'));
$requested = GETPOST('selectyearcost', 'none');
$submitted = GETPOSTISSET('selectyearcost') || $action === 'add' || $action === 'list';
$rows = array();
$total = 0;
$errorKey = '';
try {
	$counts = $report->countsByYear();
	// Keep the report usable in a new company before it has any costs.
	$years = array_keys($counts) ?: array((int) dol_print_date(dol_now(), '%Y'));
	$year = $years[0];
	if ($submitted) {
		if (!is_string($requested) || !preg_match('/^[1-9][0-9]{3}$/D', $requested)) {
			$errorKey = 'ChargeYearInvalid';
		} else {
			$year = (int) $requested;
			if (!in_array($year, $years, true)) {
				$years[] = $year;
				rsort($years);
			}
			$total = $counts[$year] ?? 0;
			$page = min($page, intdiv(max(0, $total - 1), $limit));
			if ($total) {
				$rows = $report->fetchPage($year, $limit, $page * $limit, $showProperty);
			}
		}
	}
} catch (DomainException | RuntimeException $error) {
	$errorKey = $error->getMessage();
}

$title = $langs->trans('MenuSpreadCharges');
$icon = 'fa-coins_fas';
llxHeader('', $title, '', '', 0, 0, array(), array('/kreaimmo/css/spreadcharges.css'), '', 'bodyforlist ki-charges');
if ($total && !$errorKey) {
	print_barre_liste($title, $page, $base, '&selectyearcost='.$year, '', '', '', $total - $page * $limit, $total, $icon, 0, '', '', $limit, -1);
} else {
	print load_fiche_titre($title, '', $icon);
}
if (isset($years)) {
	print '<form method="get" action="'.$base.'" class="ki-charge-filter">';
	print '<label for="selectyearcost">'.$langs->trans('YearOfCommonCostToAdjust').'</label> ';
	$formImmo = new FormKreaImmo($db);
	$formImmo->selectYearImmoCost($year, 'selectyearcost', $years);
	print ' <button class="button" type="submit">'.$langs->trans('ChargeListButton').'</button>';
	print ' <a href="'.dol_buildpath('/kreaimmo/cost/immocost_list.php', 1).'">'.$langs->trans('Cancel').'</a>';
	print '</form>';
}
if ($errorKey) {
	print '<div class="warning" role="alert">'.$langs->trans($errorKey);
	if ($errorKey === 'ChargeSetupRequired' && $user->admin && kreaimmoPageHasRight('dict', 'read')) {
		print ' <a href="'.dol_buildpath('/kreaimmo/admin/immoreceipt.php', 1).'">'.$langs->trans('Configuration').'</a>';
	}
	print '</div>';
} elseif (!$rows) {
	print '<p class="opacitymedium" role="status">'.($submitted ? $langs->trans('ChargeListEmpty', $year) : $langs->trans('ChargeListHint')).'</p>';
} else {
	$costCard = dol_buildpath('/kreaimmo/cost/immocost_card.php', 1);
	$splitCard = dol_buildpath('/kreaimmo/cost/tenant_allocation.php', 1);
	$canView = KreaImmoTenantAllocation::allowed();
	$canSplit = $canView && kreaimmoPageHasRight('cost', 'write');
	print '<div class="div-table-responsive"><table class="tagtable liste centpercent" id="charge-list">';
	print '<thead><tr class="liste_titre"><th scope="col">'.$langs->trans('ChargeItem').'</th>';
	if ($showProperty) {
		print '<th scope="col">'.$langs->trans('Property').'</th>';
	}
	print '<th scope="col">'.$langs->trans('ChargePeriod').'</th>';
	print '<th scope="col" class="right">'.$langs->trans('Amount').'</th>';
	print '<th scope="col" class="center">'.$langs->trans('ChargeAllocation').'</th></tr></thead><tbody>';
	foreach ($rows as $row) {
		print '<tr class="oddeven"><td><a href="'.$costCard.'?id='.((int) $row->rowid).'">'.dol_escape_htmltag($row->ref).'</a>';
		print ' '.dol_escape_htmltag($row->label ?? '').'<br><span class="opacitymedium">'.dol_escape_htmltag($row->type_label ?? '').'</span></td>';
		if ($showProperty) {
			print '<td>'.dol_escape_htmltag(trim(($row->property_ref ?? '').' '.($row->property_label ?? '')) ?: '—').'</td>';
		}
		print '<td>'.dol_print_date($db->jdate($row->date_start), 'day').' – '.dol_print_date($db->jdate($row->date_end), 'day').'</td>';
		print '<td class="right nowrap amount">'.($row->amount === null ? '—' : price($row->amount, 0, $langs, 1, -1, -1, $conf->currency)).'</td>';
		$allocated = $row->allocation_id || $row->has_detail || (int) $row->dispatch === 1;
		print '<td class="center">'.dolGetBadge($langs->trans($allocated ? 'ChargeAllocated' : 'ChargePending'), '', $allocated ? 'success' : 'secondary');
		if (($row->allocation_id && $canView) || (!$allocated && $canSplit && (int) $row->status === 1)) {
			print '<br><a href="'.$splitCard.'?id='.(int) $row->rowid.'&amp;page='.$page.'">'.$langs->trans($allocated ? 'SplitView' : 'SplitStart').'</a>';
		}
		print '</td></tr>';
	}
	print '</tbody></table></div>';
}
llxFooter();
$db->close();
