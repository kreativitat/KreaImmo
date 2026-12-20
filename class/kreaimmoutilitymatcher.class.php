<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Only verified catalogue products can select a service. Text can only trigger review. */
class KreaImmoUtilityMatcher
{
	const SERVICES = array('WATER', 'ELECTRICITY', 'GAS');
	const HINTS = array(
		'WATER' => '/\b(?:[aá]guas?|water|saneamento|abastecimento de [aá]gua|agere|inframoura)\b/iu',
		'ELECTRICITY' => '/\b(?:electricity|elec?tricidade|el[eé]c?tric[ao]|elec?tric|energia ativa)\b/iu',
		'GAS' => '/\b(?:g[aá]s|gascan|propano|butano|natural gas)\b/iu',
	);

	/** @return array{0:string,1:string,2:?string} Outcome, reason and optional service */
	public static function decide(array $rules, $supplier, $supplierName, $title, array $lines, array $tags)
	{
		$signals = array();
		$matches = array();
		$unknown = false;
		$changed = false;
		$text = (string) $title;
		foreach ($lines as $line) {
			$id = (int) $line->fk_product;
			$text .= ' '.$line->label.' '.$line->description.' '.$line->product_label;
			if (!isset($rules['products'][$id])) {
				$unknown = true;
				continue;
			}
			$item = $rules['products'][$id];
			if ($line->product_ref !== $item['ref'] || $line->product_label !== $item['label'] || (int) $line->tobuy !== 1) {
				$changed = true;
			} elseif ($item['service'] !== 'ADJUSTMENT') {
				$matches[$item['service']] = true;
			}
		}
		$text = strip_tags(str_replace('<', ' <', html_entity_decode($text, ENT_QUOTES, 'UTF-8')));
		foreach (self::HINTS as $service => $pattern) {
			if (preg_match($pattern, $text)) {
				$signals[$service] = true;
			}
		}
		$known = $rules['suppliers'][$supplier] ?? array();
		if ($changed) {
			return array('review', 'ProductChanged', null);
		}
		if (count($matches) > 1 || ($matches && array_diff_key($signals, $matches))) {
			return array('review', 'MixedServices', null);
		}
		if (!$matches) {
			if ($tags) {
				return array(count($tags) > 1 ? 'review' : 'manual', 'ExistingTag', null);
			}
			if ($signals || $known || preg_match('/\b(?:[aá]guas?|water|edp|energ[iy]a?|goldenergy|endesa|iberdrola|agere|inframoura|gascan|g[aá]s|kwh|elec?tricidade|electricity)\b/iu', $supplierName.' '.$text)) {
				return array('review', 'NoProduct', null);
			}
			return array('other', 'NoSignal', null);
		}
		$service = key($matches);
		$vendorSignals = array_keys(array_filter(self::HINTS, static function ($pattern) use ($supplierName) {
			return preg_match($pattern, (string) $supplierName);
		}));
		if (($known && !in_array($service, $known, true)) || (!$known && array_diff($vendorSignals, array($service)))) {
			return array('review', 'SupplierConflict', null);
		}
		if ($unknown) {
			return array('review', 'OtherLines', null);
		}
		if ($tags) {
			return array($tags === array($rules['categories'][$service]) ? 'manual' : 'review', 'ExistingTag', null);
		}
		return array('linked', 'ProductMatch', $service);
	}
}
