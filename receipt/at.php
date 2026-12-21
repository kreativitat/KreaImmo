<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
require dirname(__DIR__, 3).'/main.inc.php';
require_once __DIR__.'/../class/kreaimmoatreceipt.class.php';
$langs->loadLangs(array('kreaimmo@kreaimmo', 'other'));
kreaimmoRequirePageAccess('receipt');
if (!KreaImmoAtReceipt::allowed()) {
	accessforbidden();
}

$url = dol_buildpath('/kreaimmo/receipt/at.php', 1);
$lease = (int) GETPOST('lease', 'int');
$native = (int) GETPOST('receipt', 'int');
$state = GETPOST('state', 'aZ09');
$action = GETPOST('action', 'aZ09');
$states = array('ready' => 'info', 'created' => 'success', 'overlap' => 'warning', 'unmatched' => 'warning', 'conflict' => 'danger');
$state = isset($states[$state]) ? $state : '';
$filter = array_filter(array('state' => $state, 'lease' => $lease, 'receipt' => $native));
$param = $filter ? '&'.http_build_query($filter) : '';
$page = max(0, (int) GETPOST('page', 'int'));
$limit = min(5000, max(1, (int) GETPOST('limit', 'int') ?: 25));
$register = new KreaImmoAtReceipt($db);
if ($action === 'confirm') {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !KreaImmoAtReceipt::allowed(true)
		|| !currentToken() || !hash_equals(currentToken(), (string) GETPOST('token', 'aZ09', 2))) {
		accessforbidden();
	}
	try {
		$register->confirm(array((int) GETPOST('source', 'int', 2)), (string) GETPOST('preview', 'aZ09', 2));
		setEventMessages($langs->trans('AtDraftSaved'), null, 'mesgs');
	} catch (Throwable $e) {
		setEventMessages($langs->trans('AtCheckFailed'), null, 'errors');
	}
	header('Location: '.$url.'?page='.$page.'&limit='.$limit.$param);
	exit;
}
try {
	$records = array_filter($register->preview(), static function ($row) use ($state, $lease, $native) {
		return (!$state || $row['state'] === $state)
			&& (!$lease || (int) ($row['lease']['rowid'] ?? 0) === $lease)
			&& (!$native || ($row['state'] === 'created' && $row['receipt'] === $native));
	});
} catch (Throwable $e) {
	llxHeader('', $langs->trans('AtRegister'));
	print '<div class="error">'.$langs->trans('AtCheckFailed').'</div>';
	llxFooter();
	$db->close();
	exit;
}
usort($records, static function ($a, $b) {
	return array($b['facts']['issued'], $b['id']) <=> array($a['facts']['issued'], $a['id']);
});
$count = count($records);
$page = min($page, max(0, (int) ceil($count / $limit) - 1));
// Dolibarr needs one extra row to enable the next page, even with a known total.
$rows = array_slice($records, $page * $limit, $limit + 1);
$title = $langs->trans('AtRegister');
$back = dol_buildpath('/kreaimmo/receipt/immoreceipt_list.php', 1);
llxHeader('', $title);
$button = dolGetButtonTitle($langs->trans('ImmoReceipts'), '', 'fa fa-list', $back);
print '<form method="get" action="'.$url.'" class="marginbottomonly">';
print_barre_liste($title, $page, $url, $param.'&limit='.$limit, '', '', '', count($rows), $count, 'bill', 0, $button, '', $limit);
foreach (array('lease' => $lease, 'receipt' => $native) as $key => $value) {
	if ($value) {
		print '<input type="hidden" name="'.$key.'" value="'.$value.'">';
	}
}
print '<label for="at-state">'.$langs->trans('Status').'</label> <select class="flat" name="state" id="at-state">';
print '<option value="">'.$langs->trans('All').'</option>';
foreach ($states as $key => $type) {
	print '<option value="'.$key.'"'.($state === $key ? ' selected' : '').'>'.$langs->trans('AtState'.ucfirst($key)).'</option>';
}
print '</select> <button type="submit" class="button small">'.$langs->trans('Filter').'</button>';
if ($filter) {
	print ' <a href="'.$url.'">'.$langs->trans('AtAll').'</a>';
}
print '</form>';
print '<p class="opacitymedium">'.$langs->trans('AtRegisterInfo').'</p>';
print '<div class="div-table-responsive"><table class="liste centpercent"><thead><tr class="liste_titre">';
foreach (array('AtNumber', 'AtLease', 'AtPeriod', 'AtGross', 'AtWithheld', 'AtNet', 'Status') as $key) {
	$align = in_array($key, array('AtGross', 'AtWithheld', 'AtNet'), true) ? 'right' : 'left';
	print '<th scope="col" class="'.$align.'">'.$langs->trans($key).'</th>';
}
print '</tr></thead><tbody>';
if (!$rows) {
	print '<tr class="oddeven"><td colspan="7" class="center opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
}
foreach (array_slice($rows, 0, $limit) as $record) {
	$f = $record['facts'];
	$leaseInfo = $record['lease'];
	$status = $record['state'];
	print '<tr class="oddeven"><td class="nowraponall">';
	$copy = 0;
	foreach (array_keys($record['files']) as $file) {
		$label = ++$copy === 1 ? $record['ref'] : 'PDF '.$copy;
		print '<a target="_blank" rel="noopener noreferrer" href="https://drive.google.com/file/d/'.rawurlencode((string) $file).'/view">'
			.img_picto('', 'pdf', 'class="pictofixedwidth"').dol_escape_htmltag($label).'</a> ';
	}
	print '<br><span class="opacitymedium">'.$langs->trans('AtIssued').' '.dol_print_date(dol_stringtotime($f['issued']), 'day').'</span></td><td>';
	if ($leaseInfo) {
		print '<a href="'.dol_buildpath('/kreaimmo/rent/immorent_card.php', 1).'?id='.(int) $leaseInfo['rowid'].'">'.dol_escape_htmltag($leaseInfo['ref']).'</a>';
	} else {
		print '—';
	}
	print '</td><td class="nowraponall">'.dol_print_date(dol_stringtotime($f['start']), 'day').' – '.dol_print_date(dol_stringtotime($f['end']), 'day')
		.'<br><span class="opacitymedium">'.$langs->trans('AtReceived').' '.dol_print_date(dol_stringtotime($f['received']), 'day').'</span></td>';
	foreach (array('gross', 'withheld', 'net') as $key) {
		print '<td class="right amount nowraponall">'.price(KreaImmoAtReceipt::decimal($f[$key]), 0, $langs, 1, 2, 2, 'EUR').'</td>';
	}
	$target = $status === 'created' ? dol_buildpath('/kreaimmo/receipt/immoreceipt_card.php', 1).'?id='.$record['receipt'] : '';
	print '<td>'.dolGetBadge($langs->trans('AtState'.ucfirst($status)), '', $states[$status], '', $target);
	if ($status === 'ready' && KreaImmoAtReceipt::allowed(true)) {
		print '<details><summary class="cursorpointer">'.$langs->trans('AtReview').'</summary>';
		print '<form method="post" action="'.$url.'?page='.$page.'&amp;limit='.$limit.dol_escape_htmltag($param).'">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="confirm">';
		print '<input type="hidden" name="source" value="'.$record['id'].'">';
		print '<input type="hidden" name="preview" value="'.$register->digest(array($record['id'] => $record)).'">';
		print '<p>'.$langs->trans('AtConfirmHelp', $record['ref'], price(KreaImmoAtReceipt::decimal($f['gross']), 0, $langs, 1, 2, 2, 'EUR')).'</p>';
		print '<button type="submit" class="button small">'.$langs->trans('AtConfirm').'</button></form></details>';
	}
	print '</td></tr>';
}
print '</tbody></table></div>';
llxFooter();
$db->close();
