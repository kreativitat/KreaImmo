#!/usr/bin/env php
<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}
$options = getopt('', array('entity:', 'login:', 'sync', 'confirm:'));
$entity = filter_var($options['entity'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
if (!$entity || empty($options['login']) || isset($options['sync'], $options['confirm'])) {
	fwrite(STDERR, "Usage: at_receipts.php --entity=ID --login=ADMIN [--sync | --confirm=PREVIEW_HASH]\n");
	exit(2);
}
define('NOLOGIN', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
require dirname(__DIR__, 3).'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once dirname(__DIR__).'/class/kreaimmoatreceipt.class.php';

try {
	$user = new User($db);
	if ($user->fetch('', $options['login']) <= 0 || empty($user->admin) || !empty($user->entity) || (int) $user->statut !== 1) {
		throw new RuntimeException('An active installation administrator is required');
	}
	$conf->setEntityValues($db, $entity);
	$user->loadRights('', 1);
	if ((int) $conf->entity !== $entity || !KreaImmoAtReceipt::allowed(true)) {
		throw new RuntimeException('AT import disabled or unauthorized');
	}
	$register = new KreaImmoAtReceipt($db);
	$result = array('entity' => $entity);
	if (isset($options['sync'])) {
		$data = json_decode(stream_get_contents(STDIN, 4194305), true, 16, JSON_THROW_ON_ERROR);
		$result['added'] = $register->sync($data);
	}
	$plan = $register->preview();
	$ready = array_filter($plan, static function ($record) {
		return $record['state'] === 'ready';
	});
	$result['states'] = array_count_values(array_column($plan, 'state'));
	$result['files'] = array_sum(array_map('count', array_column($plan, 'files')));
	foreach (array('gross', 'withheld', 'net') as $key) {
		$result[$key] = KreaImmoAtReceipt::decimal(array_sum(array_column(array_column($ready, 'facts'), $key)));
	}
	if (isset($options['confirm'])) {
		$result['drafts'] = $register->confirm(array_keys($ready), $options['confirm']);
	} elseif ($ready) {
		$result['preview_hash'] = $register->digest($ready);
	}
	echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) {
	fwrite(STDERR, (get_class($e) === RuntimeException::class || $e instanceof InvalidArgumentException
		? $e->getMessage() : 'AT operation failed. Check source, schema and permissions.')."\n");
	exit(1);
}
