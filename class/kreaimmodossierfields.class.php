<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** Fixed request and display contract. Monetary input is EUR, persistence is cents. */
final class KreaImmoDossierFields
{
	const KINDS = array('policy' => 'KiPolicy', 'fee' => 'KiFee', 'matter' => 'KiMatter');

	const CATEGORIES = array(
		'policy' => array('fire', 'multi', 'collective', 'liability', 'other'),
		'fee' => array('quota', 'extra', 'works', 'fund', 'other'),
		'matter' => array('meeting', 'minutes', 'budget', 'rules', 'works', 'correspondence', 'claim', 'debt', 'transfer', 'other'),
	);

	/** Label, input type (or choices), required flag. Only these keys can be submitted. */
	public static function fields($kind)
	{
		if (!isset(self::KINDS[$kind])) {
			throw new DomainException('KiInvalid');
		}
		$policy = $kind === 'policy';
		$fields = array(
			'title' => array('KiTitle', 180, true),
			'category' => array('KiCategory', self::CATEGORIES[$kind], true),
			'reference_no' => array($policy ? 'KiPolicyNumber' : 'KiReference', 128, $policy),
			'party' => array($policy ? 'KiInsurer' : 'KiAdmin', 180, $policy),
		);
		if ($policy) {
			$coverage = array('unknown', 'yes', 'no');
			$fields += array(
				'start_on' => array('KiStart', 'date', true),
				'end_on' => array('KiEnd', 'date', true),
				'capital_cents' => array('KiCapital', 'money', false),
				'review_on' => array('KiReview', 'date', false),
				'fire_unit' => array('KiFireUnit', $coverage, true),
				'fire_common' => array('KiFireCommon', $coverage, true),
			);
		} elseif ($kind === 'fee') {
			$fields += array(
				'start_on' => array('KiPeriodStart', 'date', true),
				'end_on' => array('KiPeriodEnd', 'date', true),
				'reserve_cents' => array('KiReserve', 'money', false),
			);
		} else {
			$fields += array(
				'start_on' => array('KiEvent', 'date', true),
				'due_on' => array('KiFollow', 'date', false),
			);
		}
		if ($kind !== 'matter') {
			$fields += array(
				'amount_cents' => array($policy ? 'KiPremium' : 'KiTotal', 'money', !$policy),
				'due_on' => array('KiDue', 'date', !$policy),
				'paid_cents' => array('KiPaid', 'money', false),
				'paid_on' => array('KiPaymentDate', 'date', false),
			);
		}
		$fields['notes'] = array('KiNotes', 4000, false);
		return $fields;
	}

	public static function euros($cents)
	{
		return intdiv((int) $cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
	}

	public static function today()
	{
		return new DateTimeImmutable('today', new DateTimeZone('Europe/Lisbon'));
	}

	private static function parse($value, $type, $required)
	{
		if (!is_string($value)) {
			throw new DomainException('KiInvalid');
		}
		$value = trim($value);
		if ($value === '') {
			if ($required) {
				throw new DomainException('KiInvalid');
			}
			return null;
		}
		if ($type === 'money') {
			if (!preg_match('/^([0-9]{1,10})(?:[.,]([0-9]{1,2}))?$/D', $value, $parts)) {
				throw new DomainException('KiInvalidAmount');
			}
			return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
		}
		if ($type === 'date') {
			if (!preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $value, $parts) || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
				throw new DomainException('KiInvalidDate');
			}
		} elseif (is_array($type) ? !in_array($value, $type, true) : dol_strlen($value) > $type) {
			throw new DomainException('KiInvalid');
		}
		return $value;
	}

	public static function normalize($kind, array $input)
	{
		$data = array();
		foreach (self::fields($kind) as $key => list(, $type, $required)) {
			$data[$key] = self::parse($input[$key] ?? '', $type, $required);
		}
		if ($kind === 'matter') {
			$data['next_on'] = $data['due_on'];
			return $data;
		}
		if ($data['end_on'] < $data['start_on'] || ($data['paid_on'] && $data['paid_on'] > self::today()->format('Y-m-d'))) {
			throw new DomainException('KiInvalidDate');
		}
		$total = $data['amount_cents'] = $data['amount_cents'] ?? 0;
		$paid = $data['paid_cents'] = $data['paid_cents'] ?? 0;
		if ($kind === 'fee') {
			if (!$total) {
				throw new DomainException('KiInvalidAmount');
			}
			$data['reserve_cents'] = $data['reserve_cents'] ?? 0;
			if ($data['category'] === 'fund') {
				if ($data['reserve_cents'] && $data['reserve_cents'] !== $total) {
					throw new DomainException('KiInvalidPayment');
				}
				$data['reserve_cents'] = $total;
			}
		}
		if ($paid > $total || ($data['reserve_cents'] ?? 0) > $total || (bool) $paid !== (bool) $data['paid_on'] || ($paid < $total && !$data['due_on'])) {
			throw new DomainException('KiInvalidPayment');
		}
		// Paid premiums still need cover renewal and a capital review.
		$dates = $kind === 'policy' ? array_filter(array($data['end_on'], $data['review_on'])) : array();
		if ($paid < $total) {
			$dates[] = $data['due_on'];
		}
		$data['next_on'] = $dates ? min($dates) : null;
		return $data;
	}
}
