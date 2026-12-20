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

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
require_once __DIR__.'/../class/kreaimmodossier.class.php';
require_once __DIR__.'/../class/kreaimmoproperty.class.php';
require_once __DIR__.'/../lib/immoproperty.lib.php';
require_once __DIR__.'/../lib/dossier.lib.php';

$langs->loadLangs(array('kreaimmo@kreaimmo', 'other', 'errors'));
$write = KreaImmoDossier::allowed(true);
$post = $_SERVER['REQUEST_METHOD'] === 'POST' && !GETPOST('actionlogin', 'aZ09', 2);
$view = GETPOST('view', 'aZ09');
$action = GETPOST('action', 'aZ09', 2);
$id = GETPOSTINT('id');
$fileId = GETPOSTINT('file_id');
$propertyId = GETPOSTINT('property_id');
$kind = GETPOST('kind', 'aZ09');
$filter = GETPOST('status_filter', 'aZ09') ?: 'active';
$search = trim(GETPOST('q', 'alphanohtml'));
$category = GETPOST('category_filter', 'aZ09');
$year = GETPOSTINT('start_year');
$page = min(100000, max(0, GETPOSTINT('page')));
$base = dol_buildpath('/kreaimmo/property/dossier.php', 1);

if (!KreaImmoDossier::allowed() || (($post || $view) && !$write) || !in_array($view, array('', 'new', 'edit'), true)
	|| ($view === 'edit' && !$id) || ($view === 'new' && $id) || ($post && !in_array($action, array('create', 'edit', 'archive', 'restore', 'upload'), true))) {
	httponly_accessforbidden($langs->trans('ErrorForbidden'));
}

$register = new KreaImmoDossier($db);
$entry = null;
$object = new KreaImmoProperty($db);
$fields = array();
$values = array();
$requestKey = $post ? GETPOST('request_key', 'aZ09', 2) : bin2hex(random_bytes(16));
$return = array('kind' => $kind, 'property_id' => $propertyId, 'status_filter' => $filter, 'q' => $search, 'page' => $page,
	'category_filter' => $category, 'start_year' => $year);
try {
	if ($id) {
		$entry = $register->get($id);
		if ($propertyId && $propertyId !== (int) $entry->fk_property) {
			throw new DomainException('KiUnavailable');
		}
		$propertyId = (int) $entry->fk_property;
		$kind = $entry->kind;
	}
	if ($propertyId && $object->fetch($propertyId) <= 0) {
		throw new DomainException('KiUnavailable');
	}
	if ($fileId && !$post) {
		list($name, $path) = $register->download($id, $fileId);
		header('Content-Type: application/octet-stream');
		header('Cache-Control: private, no-store');
		header('X-Content-Type-Options: nosniff');
		header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($name));
		readfile($path);
		exit;
	}
	if ($view) {
		if ($entry && $entry->archived) {
			throw new DomainException('KiConflict');
		}
		$fields = KreaImmoDossierFields::fields($kind);
		$properties = $propertyId ? array() : $register->properties();
		$values['category'] = $category;
		foreach ($fields as $key => list(, $type)) {
			if ($post) {
				$values[$key] = GETPOST('ki_'.$key, 'alphanohtml', 2);
			} elseif ($entry && isset($entry->$key)) {
				$values[$key] = $type === 'money' ? KreaImmoDossierFields::euros($entry->$key) : $entry->$key;
			}
		}
	}
	if ($post) {
		try {
			if ($action === 'create' && $view === 'new') {
				$id = $register->create($propertyId ?: GETPOSTINT('selected_property', 2), $kind, $values, $requestKey);
			} elseif ($action === 'upload' && $entry && !$view) {
				$register->attach($id, $_FILES['evidence'] ?? array());
			} elseif ($entry && (($view === 'edit' && $action === 'edit') || (!$view && in_array($action, array('archive', 'restore'), true)))) {
				$register->change($id, GETPOSTINT('revision', 2), $action, $values);
			} else {
				throw new DomainException('KiInvalid');
			}
			setEventMessages($langs->trans($action === 'upload' ? 'KiAttached' : 'KiSaved'), null, 'mesgs');
			header('Location: '.$base.'?'.http_build_query(array('id' => $id) + $return), true, 303);
			exit;
		} catch (DomainException $error) {
			if (in_array($error->getMessage(), array('KiUnavailable', 'KiConflict'), true)) {
				throw $error;
			}
			setEventMessages($langs->trans($error->getMessage()), null, 'errors');
		}
	}
	if ($entry && !$view) {
		$files = $register->files($id);
		$historyPage = max(0, min(100000, GETPOSTINT('history_page')));
		$history = $register->history($id, $historyPage);
	} elseif (!$view) {
		list($summary, $rows) = $register->search($propertyId, $kind, $filter, $search, $page, $category, $year);
	}
} catch (Throwable $error) {
	$key = $error instanceof DomainException ? $error->getMessage() : 'KiFailure';
	if ($key === 'KiUnavailable') {
		httponly_accessforbidden($langs->trans($key));
	}
	http_response_code($key === 'KiFailure' ? 500 : 409);
	llxHeader('', $langs->trans('KiDossier'));
	print '<div class="error">'.$langs->trans($key).'</div><a href="'.$base.'">'.$langs->trans('KiDossier').'</a>';
	llxFooter();
	$db->close();
	exit;
}

$title = $langs->trans('KiDossier');
llxHeader('', $title, '', '', 0, 0, array(), array('/kreaimmo/css/dossier.css'), '', 'kreaimmo-page');
$back = $entry || $view ? '<a href="'.kiDossierUrl($return).'">'.$langs->trans('BackToList').'</a>' : '';
print load_fiche_titre($title, $back, 'object_immoproperty@kreaimmo');
if ($propertyId) {
	print dol_get_fiche_head(kreaimmo_immopropertyPrepareHead($object), 'dossier', '', -1);
	print '<p><a href="'.dol_buildpath('/kreaimmo/property/immoproperty_card.php', 1).'?id='.$propertyId.'">'.dol_escape_htmltag($object->ref.' · '.$object->label).'</a></p>';
}
print '<div class="ki-dossier">';
if ($view) {
	$selected = $post ? GETPOSTINT('selected_property', 2) : $propertyId;
	kiDossierForm($entry, $kind, $fields, $values, $properties, $selected, $requestKey, $return);
} elseif ($entry) {
	kiDossierCard($entry, $files, $history, $historyPage, $write, $return);
} else {
	kiDossierList($rows, $summary, $write, $return);
}
print '</div>';
if ($propertyId) {
	print dol_get_fiche_end(-1);
}
llxFooter();
$db->close();
