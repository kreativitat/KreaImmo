<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** HTML helpers for the property register. All URL parameters come from the current view. */
function kiDossierUrl(array $params)
{
	return dol_escape_htmltag(dol_buildpath('/kreaimmo/property/dossier.php', 1).'?'.http_build_query($params));
}

function kiDossierPost($operation, $revision = 0)
{
	return '<input type="hidden" name="token" value="'.newToken().'">'
		.'<input type="hidden" name="action" value="'.$operation.'"><input type="hidden" name="revision" value="'.(int) $revision.'">';
}

function kiDossierValue($value, $type)
{
	global $langs;
	if ($value === null || $value === '') {
		return '—';
	}
	if ($type === 'money') {
		return price(KreaImmoDossierFields::euros($value), 0, $langs, 1, 2, 2, 'EUR');
	}
	if ($type === 'date') {
		return dol_print_date(dol_stringtotime($value.' 12:00:00', 'gmt'), 'day', 'gmt');
	}
	if (is_array($type)) {
		return $langs->trans('Ki'.ucfirst($value));
	}
	return nl2br(dol_escape_htmltag($value));
}

function kiDossierStatus($row)
{
	global $langs;
	$today = KreaImmoDossierFields::today()->format('Y-m-d');
	$labels = array();
	if ($row->archived) {
		$labels['KiArchive'] = 'secondary';
	} elseif ($row->kind === 'policy') {
		if ($row->end_on < $today) {
			$labels['KiExpired'] = 'danger';
		} elseif ($row->start_on > $today) {
			$labels['KiFuture'] = 'info';
		}
		if ($row->fire_unit !== 'yes' || $row->fire_common !== 'yes') {
			$labels['KiReviewCover'] = 'warning';
		}
	}
	if ($row->amount_cents > 0) {
		if ($row->amount_cents == $row->paid_cents) {
			$labels['KiSettled'] = 'success';
		} else {
			$labels[$row->paid_cents > 0 ? 'KiPartial' : 'KiOutstanding'] = 'warning';
		}
	}
	if (!$row->archived && $row->next_on && $row->next_on < $today) {
		$labels['KiOverdue'] = 'danger';
	}
	if (!$labels) {
		$labels['KiOpen'] = 'info';
	}
	foreach ($labels as $key => $style) {
		print '<span class="badge badge-'.$style.'">'.$langs->trans($key).'</span> ';
	}
}

function kiDossierList($rows, $summary, $write, $params)
{
	global $langs;
	$kind = $params['kind'];
	$page = $params['page'];
	$filters = array('active' => 'KiActive', 'overdue' => 'KiOverdue', 'soon' => 'KiSoon', 'outstanding' => 'KiOutstanding', 'missing' => 'KiNoFiles', 'archive' => 'KiArchive');
	print '<nav class="ki-actions">';
	foreach (array('' => 'KiAll') + KreaImmoDossierFields::KINDS as $key => $label) {
		$selected = $key === $kind;
		print '<a class="tab'.($selected ? 'active' : '').'" '.($selected ? 'aria-current="page"' : '').' href="'.kiDossierUrl(array('kind' => $key, 'category_filter' => '', 'page' => 0) + $params).'">'.$langs->trans($label).'</a>';
	}
	print '</nav>';
	print '<form method="get" class="ki-filter">';
	print '<input type="hidden" name="kind" value="'.$kind.'"><input type="hidden" name="property_id" value="'.(int) $params['property_id'].'">';
	print '<input class="flat" type="search" name="q" maxlength="160" aria-label="'.$langs->trans('KiSearch').'" placeholder="'.$langs->trans('KiSearch').'" value="'.dol_escape_htmltag($params['q']).'">';
	if ($kind) {
		$options = array('' => $langs->trans('KiCategory'));
		foreach (KreaImmoDossierFields::CATEGORIES[$kind] as $choice) {
			$options[$choice] = $langs->trans('Ki'.ucfirst($choice));
		}
		print Form::selectarray('category_filter', $options, $params['category_filter'], 0, 0, 0, 'aria-label="'.$langs->trans('KiCategory').'"', 0, 0, 0, '', 'flat', 0);
	}
	print '<input class="flat ki-year" type="number" min="1000" max="9999" name="start_year" aria-label="'.$langs->trans('KiYear').'" placeholder="'.$langs->trans('KiYear').'" value="'.($params['start_year'] ?: '').'">';
	print Form::selectarray('status_filter', array_map(array($langs, 'trans'), $filters), $params['status_filter'], 0, 0, 0, 'aria-label="'.$langs->trans('Status').'"', 0, 0, 0, '', 'flat', 0);
	print '<button class="button" type="submit">'.$langs->trans('Search').'</button>';
	print '<a href="'.kiDossierUrl(array('kind' => $kind, 'property_id' => $params['property_id'])).'">'.$langs->trans('Reset').'</a></form>';

	$metrics = array('KiAll' => (int) $summary->total, 'KiOverdue' => (int) $summary->overdue, 'KiSoon' => (int) $summary->upcoming);
	if ($kind !== 'matter') {
		$metrics['KiOutstanding'] = kiDossierValue((int) $summary->balance, 'money');
	}
	print '<dl class="ki-metrics">';
	foreach ($metrics as $label => $value) {
		print '<div><dt>'.$langs->trans($label).'</dt><dd>'.$value.'</dd></div>';
	}
	print '</dl>';
	if ($kind === 'fee' || $kind === 'policy') {
		print '<p>'.$langs->trans('KiTotal').' '.kiDossierValue((int) $summary->amount, 'money').' · '.$langs->trans('KiPaid').' '.kiDossierValue((int) $summary->paid, 'money');
		if ($kind === 'fee') {
			print ' · '.$langs->trans('KiReserve').' '.kiDossierValue((int) $summary->reserve, 'money');
		}
		print '</p>';
	}
	if ($write) {
		print '<div class="ki-actions">';
		foreach (KreaImmoDossierFields::KINDS as $key => $label) {
			if ($kind === '' || $key === $kind) {
				print '<a class="butAction" href="'.kiDossierUrl(array('view' => 'new', 'kind' => $key) + $params).'">'.$langs->trans('KiNew'.ucfirst($key)).'</a>';
			}
		}
		print '</div>';
	}
	if (!$rows) {
		print '<p class="opacitymedium">'.$langs->trans('KiEmpty').'</p>';
	} else {
		print '<div class="div-table-responsive"><table class="liste centpercent ki-register"><thead><tr class="liste_titre">';
		foreach (array('KiTitle', 'KiCategory', 'KiNext', 'Status', 'KiOutstanding', 'Documents') as $column) {
			print '<th scope="col">'.$langs->trans($column).'</th>';
		}
		print '</tr></thead><tbody>';
		foreach ($rows as $row) {
			$url = kiDossierUrl(array('id' => $row->rowid) + $params);
			print '<tr class="oddeven"><td><a href="'.$url.'"><strong>'.dol_escape_htmltag($row->title).'</strong></a><br>';
			print '<span class="opacitymedium">'.dol_escape_htmltag($row->property_ref.' · '.$row->property_label).'</span></td>';
			print '<td>'.$langs->trans('Ki'.ucfirst($row->category)).'<br>'.dol_escape_htmltag($row->reference_no ?? '').'</td><td>';
			if ($row->next_on && !$row->archived) {
				$label = $row->kind === 'matter' ? 'KiFollow' : 'KiDue';
				if ($row->kind === 'policy' && $row->next_on === $row->end_on) {
					$label = 'KiEnd';
				} elseif ($row->next_on === $row->review_on) {
					$label = 'KiReview';
				}
				print kiDossierValue($row->next_on, 'date').'<br><span class="opacitymedium">'.$langs->trans($label).'</span>';
			} else {
				print '—';
			}
			print '</td><td>';
			kiDossierStatus($row);
			print '</td><td class="right ki-balance"><span class="ki-mobile">'.$langs->trans('KiOutstanding').' · </span>'.($row->kind === 'matter' ? '—' : kiDossierValue($row->amount_cents - $row->paid_cents, 'money')).'</td>';
			print '<td><a href="'.$url.'#evidence">'.($row->attachments ? img_picto($langs->trans('Documents'), 'file').' <span class="ki-mobile">'.$langs->trans('Documents').' · </span>'.(int) $row->attachments : $langs->trans('KiNoFiles')).'</a></td></tr>';
		}
		print '</tbody></table></div>';
	}
	kiDossierPages($page, $summary->total, KreaImmoDossier::PAGE_SIZE, $params, 'page');
	print '<p class="opacitymedium">'.$langs->trans('KiReminder').'</p>';
}

function kiDossierPages($page, $total, $limit, $params, $field)
{
	global $langs;
	print '<div class="ki-actions">';
	foreach (array(-1 => 'Previous', 1 => 'Next') as $step => $label) {
		if ($step === -1 ? $page > 0 : ($page + 1) * $limit < $total) {
			print '<a href="'.kiDossierUrl(array($field => $page + $step) + $params).'">'.$langs->trans($label).'</a>';
		}
	}
	print '</div>';
}

function kiDossierForm($entry, $kind, $fields, $values, $properties, $selected, $requestKey, $params)
{
	global $langs;
	if (!$entry && !$properties && !$params['property_id']) {
		print '<p>'.$langs->trans('KiNoProperty').'</p>';
		return;
	}
	$action = $entry ? 'edit' : 'create';
	$card = $entry ? array('id' => $entry->rowid) + $params : $params;
	print '<h2>'.($entry ? $langs->trans('Modify').' · '.$langs->trans(KreaImmoDossierFields::KINDS[$kind]) : $langs->trans('KiNew'.ucfirst($kind))).'</h2>';
	print '<p>'.$langs->trans('Ki'.ucfirst($kind).'Help').'</p>';
	if ($kind !== 'matter') {
		print '<p class="opacitymedium">'.$langs->trans('KiMoneyHelp').'</p>';
	}
	print '<form method="post" action="'.kiDossierUrl(array('view' => $entry ? 'edit' : 'new') + $card).'">';
	print kiDossierPost($action, $entry->revision ?? 0);
	print '<input type="hidden" name="request_key" value="'.dol_escape_htmltag($requestKey).'"><div class="ki-fields">';
	if (!$entry && !$params['property_id']) {
		$choices = array('' => $langs->trans('KiChoose'));
		foreach ($properties as $p) {
			$choices[$p->rowid] = $p->ref.' · '.$p->label;
		}
		print '<div class="ki-wide"><label class="fieldrequired" for="selected_property">'.$langs->trans('KiChoose').'</label>';
		print Form::selectarray('selected_property', $choices, $selected, 0, 0, 0, 'required', 0, 0, 0, '', 'flat', 0).'</div>';
	}
	foreach ($fields as $key => list($label, $type, $required)) {
		$name = 'ki_'.$key;
		$value = $values[$key] ?? '';
		$attrs = $required ? ' required' : '';
		print '<div'.($key === 'notes' ? ' class="ki-wide"' : '').'><label'.($required ? ' class="fieldrequired"' : '').' for="'.$name.'">'.$langs->trans($label).($type === 'money' ? ' (€)' : '').'</label>';
		if (is_array($type)) {
			$options = array();
			foreach ($type as $choice) {
				$options[$choice] = $langs->trans('Ki'.ucfirst($choice));
			}
			print Form::selectarray($name, $options, $value, 0, 0, 0, $attrs, 0, 0, 0, '', 'flat', 0);
		} elseif ($key === 'notes') {
			print '<textarea class="flat" rows="5" id="'.$name.'" name="'.$name.'" maxlength="'.$type.'">'.dol_escape_htmltag($value).'</textarea>';
		} else {
			$attrs .= $type === 'money' ? ' inputmode="decimal" maxlength="13"' : (is_int($type) ? ' maxlength="'.$type.'"' : '');
			print '<input class="flat" type="'.($type === 'date' ? 'date' : 'text').'" id="'.$name.'" name="'.$name.'" value="'.dol_escape_htmltag($value).'"'.$attrs.'>';
		}
		print '</div>';
	}
	print '</div><div class="ki-actions"><button type="submit" class="button">'.$langs->trans('Save').'</button><a href="'.kiDossierUrl($card).'">'.$langs->trans('Cancel').'</a></div></form>';
}

function kiDossierDetails($entry)
{
	global $langs;
	print '<dl class="ki-fields">';
	foreach (KreaImmoDossierFields::fields($entry->kind) as $key => list($label, $type)) {
		if (isset($entry->$key)) {
			print '<div'.($key === 'notes' ? ' class="ki-wide"' : '').'><dt>'.$langs->trans($label).'</dt><dd>'.kiDossierValue($entry->$key, $type).'</dd></div>';
		}
	}
	if ($entry->amount_cents > 0) {
		print '<div><dt>'.$langs->trans('KiOutstanding').'</dt><dd>'.kiDossierValue($entry->amount_cents - $entry->paid_cents, 'money').'</dd></div>';
	}
	print '</dl>';
}

function kiDossierCard($entry, $files, $history, $historyPage, $write, $params)
{
	global $db, $langs;
	$card = array('id' => $entry->rowid) + $params;
	$url = kiDossierUrl($card);
	print '<h2>'.dol_escape_htmltag($entry->title).'</h2>';
	kiDossierStatus($entry);
	$guidance = array('debt' => 'KiDebtHint', 'transfer' => 'KiTransferHint', 'fund' => 'KiReserveHint', 'quota' => 'KiReserveHint');
	if (isset($guidance[$entry->category])) {
		print '<p>'.img_picto('', 'info').' '.$langs->trans($guidance[$entry->category]).'</p>';
	}
	kiDossierDetails($entry);
	if ($write) {
		print '<form class="ki-actions" method="post" action="'.$url.'">';
		if (!$entry->archived) {
			print '<a class="butAction" href="'.kiDossierUrl(array('view' => 'edit') + $card).'">'.$langs->trans('Modify').'</a>';
		}
		print kiDossierPost($entry->archived ? 'restore' : 'archive', $entry->revision);
		print '<button type="submit" class="button">'.$langs->trans($entry->archived ? 'KiRestore' : 'KiArchiveAction').'</button>';
		if (!$entry->archived && $entry->amount_cents > $entry->paid_cents) {
			print '<span class="warning">'.$langs->trans('KiBalanceWarning').'</span>';
		}
		print '</form>';
	}
	print '<h3 id="evidence">'.$langs->trans('KiFiles').' <span class="badge">'.count($files).'</span></h3>';
	foreach ($files as $file) {
		print '<p><a href="'.kiDossierUrl(array('id' => $entry->rowid, 'file_id' => $file->rowid)).'">'.img_picto('', 'file').' '.dol_escape_htmltag($file->filename).'</a>';
		print ' · '.dol_print_date($db->jdate($file->date_creation), 'dayhour').' · '.(int) ceil($file->bytes / 1024).' KB</p>';
	}
	if ($write && !$entry->archived) {
		$limit = (int) getMaxFileSizeArray()['maxmin'];
		if ($limit > 0) {
			print '<form method="post" enctype="multipart/form-data" action="'.$url.'">'.kiDossierPost('upload');
			print '<label for="ki_file">'.$langs->trans('KiFileHelp', $limit).'</label><div class="ki-actions">';
			print '<input type="file" id="ki_file" name="evidence" accept=".pdf,.jpg,.jpeg,.png" required>';
			print '<button type="submit" class="button">'.$langs->trans('KiUpload').'</button></div></form>';
		} else {
			print '<p>'.$langs->trans('KiUploadOff').'</p>';
		}
	}
	if ($entry->revision > 1) {
		print '<h3>'.$langs->trans('KiHistory').'</h3>';
		foreach ($history as $item) {
			$old = json_decode($item->previous_data, false, 32, JSON_THROW_ON_ERROR);
			print '<details><summary>'.$langs->trans('KiVersion').' '.(int) $item->revision.' · '.dol_print_date($db->jdate($item->date_creation), 'dayhour').' · '.$langs->trans('KiChanges').' #'.(int) $item->fk_user_creat.'</summary>';
			if ($old->archived) {
				print '<span class="badge">'.$langs->trans('KiArchive').'</span>';
			}
			kiDossierDetails($old);
			print '</details>';
		}
		kiDossierPages($historyPage, $entry->revision - 1, 10, $card, 'history_page');
	}
}
