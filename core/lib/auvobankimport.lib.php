<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * AuVo Bankimport: classification of bookings and the actions that turn a
 * business booking into Dolibarr payments.
 *
 * A booking is business only when Dolibarr knows it (see auvobankimport_classify()).
 * Everything else is private: only its fingerprint is stored.
 */

require_once __DIR__.'/auvobankimport_camt.php';
require_once __DIR__.'/auvobankimport_match.php';

const AUVOBANKIMPORT_STATUS_OPEN = 0;
const AUVOBANKIMPORT_STATUS_DONE = 1;
/** Private by classification: checked again when the booking comes in a later file. */
const AUVOBANKIMPORT_STATUS_PRIVATE = 2;
/** Private by the user's decision: stays private. */
const AUVOBANKIMPORT_STATUS_PRIVATE_MANUAL = 3;

/**
 * Dolibarr bank account whose IBAN is the statement's account.
 *
 * @param DoliDB $db
 * @param string $iban
 * @return int Account id, 0 if none
 */
function auvobankimport_account_by_iban($db, $iban)
{
	$iban = auvobankimport_normalize_iban($iban);
	if ($iban === '') return 0;
	$sql = "SELECT rowid, iban_prefix FROM ".MAIN_DB_PREFIX."bank_account";
	$sql .= " WHERE entity IN (".getEntity('bank_account').") AND clos = 0";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		if (auvobankimport_normalize_iban((string) $obj->iban_prefix) === $iban) return (int) $obj->rowid;
	}
	return 0;
}

/**
 * Everything the classification needs, loaded once per import: bank accounts of
 * third parties, rules and open invoices.
 *
 * @param DoliDB $db
 * @return array<string,mixed>
 */
function auvobankimport_context($db)
{
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';

	$ctx = array('soc_ibans' => array(), 'rules' => array(), 'customer' => array(), 'supplier' => array(), 'socnames' => array(), 'known' => array(), 'socs_by_name' => array());

	// Customers and suppliers by name (a weak hint: nothing is preselected for it). A name shared by several
	// partners is no hint at all (-1).
	$sql = "SELECT rowid, nom FROM ".MAIN_DB_PREFIX."societe WHERE entity IN (".getEntity('societe').") AND status = 1 AND (client IN (1, 3) OR fournisseur = 1)";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$key = auvobankimport_name_key((string) $obj->nom);
		if ($key === '') continue;
		$ctx['socs_by_name'][$key] = isset($ctx['socs_by_name'][$key]) && $ctx['socs_by_name'][$key] !== (int) $obj->rowid ? -1 : (int) $obj->rowid;
	}

	// Third-party bank accounts; the IBAN is stored encrypted.
	$sql = "SELECT sr.fk_soc, sr.iban_prefix FROM ".MAIN_DB_PREFIX."societe_rib sr";
	$sql .= " JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = sr.fk_soc";
	$sql .= " WHERE s.entity IN (".getEntity('societe').") AND (sr.type = 'ban' OR sr.type IS NULL)";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$iban = auvobankimport_normalize_iban(dolDecrypt((string) $obj->iban_prefix));
		if ($iban !== '') $ctx['soc_ibans'][$iban] = (int) $obj->fk_soc;
	}

	$ctx['rules'] = auvobankimport_rules($db);
	foreach ($ctx['rules'] as $rule) {
		if ($rule['kind'] === 'iban' && $rule['classification'] === 'business' && $rule['fk_soc'] > 0) {
			$ctx['soc_ibans'][auvobankimport_normalize_iban($rule['pattern'])] = $rule['fk_soc'];
		}
	}

	// Open (validated, unpaid) invoices with what is left to pay.
	foreach (array('customer' => 'facture', 'supplier' => 'facture_fourn') as $kind => $table) {
		$refs = $kind === 'customer' ? 'f.ref, f.ref_client AS ref_other' : 'f.ref, f.ref_supplier AS ref_other';
		$sql = "SELECT f.rowid, ".$refs.", f.fk_soc, s.nom AS socname FROM ".MAIN_DB_PREFIX.$table." f";
		$sql .= " JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity($kind === 'customer' ? 'invoice' : 'supplier_invoice').") AND f.fk_statut = 1 AND f.paye = 0";
		$sql .= " ORDER BY f.rowid DESC".$db->plimit(500);
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$invoice = $kind === 'customer' ? new Facture($db) : new FactureFournisseur($db);
			if ($invoice->fetch((int) $obj->rowid) <= 0) continue;
			$remain = (float) price2num($invoice->getRemainToPay(0), 'MT');
			if ($remain <= 0) continue;
			$ctx[$kind][(int) $obj->rowid] = array(
				'id' => (int) $obj->rowid,
				'ref' => (string) $obj->ref,
				'ref_other' => (string) $obj->ref_other,
				'fk_soc' => (int) $obj->fk_soc,
				'socname' => (string) $obj->socname,
				'remain' => $remain,
			);
			$ctx['socnames'][(int) $obj->fk_soc] = (string) $obj->socname;
		}
		// Paid or closed invoices of the last 18 months (status 2 includes "paid partially",
		// closed with a cash discount, where paye stays 0): a booking naming one of them is
		// business too (e.g. one payment in Dolibarr, two transfers on the statement).
		$sql = "SELECT f.rowid, ".$refs.", f.fk_soc, s.nom AS socname FROM ".MAIN_DB_PREFIX.$table." f";
		$sql .= " JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity($kind === 'customer' ? 'invoice' : 'supplier_invoice').") AND (f.paye = 1 OR f.fk_statut = 2)";
		$sql .= " AND f.datef >= '".$db->idate(dol_time_plus_duree(dol_now(), -18, 'm'))."'";
		$sql .= " ORDER BY f.rowid DESC".$db->plimit(2000);
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ctx['known'][$kind][(int) $obj->rowid] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref, 'ref_other' => (string) $obj->ref_other, 'fk_soc' => (int) $obj->fk_soc, 'socname' => (string) $obj->socname, 'type' => $kind);
		}
	}
	return $ctx;
}

/**
 * @param DoliDB $db
 * @return array<int,array<string,mixed>>
 */
function auvobankimport_rules($db)
{
	$rules = array();
	$sql = "SELECT rowid, kind, pattern, classification, fk_soc, label, accountancy_code FROM ".MAIN_DB_PREFIX."auvobankimport_rule";
	$sql .= " WHERE entity = ".((int) $GLOBALS['conf']->entity)." ORDER BY rowid";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$rules[(int) $obj->rowid] = array(
			'id' => (int) $obj->rowid,
			'kind' => (string) $obj->kind,
			'pattern' => (string) $obj->pattern,
			'classification' => (string) $obj->classification,
			'fk_soc' => (int) $obj->fk_soc,
			'label' => (string) $obj->label,
			'accountancy_code' => (string) $obj->accountancy_code,
		);
	}
	return $rules;
}

/**
 * First rule that applies to the booking: IBAN rules compare the counterparty
 * account, text rules search name, remittance and additional info (case-insensitive).
 *
 * @param array<int,array<string,mixed>> $rules
 * @param array<string,mixed> $entry
 * @return ?array<string,mixed>
 */
function auvobankimport_matching_rule(array $rules, array $entry)
{
	$iban = auvobankimport_normalize_iban((string) ($entry['counterparty_iban'] ?? ''));
	$haystack = mb_strtolower(implode(' ', array((string) ($entry['counterparty_name'] ?? ''), (string) ($entry['remittance'] ?? ''), (string) ($entry['info'] ?? ''))));
	foreach ($rules as $rule) {
		if ($rule['kind'] === 'iban' && $iban !== '' && auvobankimport_normalize_iban($rule['pattern']) === $iban) return $rule;
		if ($rule['kind'] === 'text' && $rule['pattern'] !== '' && mb_strpos($haystack, mb_strtolower($rule['pattern'])) !== false) return $rule;
	}
	return null;
}

/**
 * Unreconciled Dolibarr bank lines of the account with this amount, booked within
 * the date tolerance, and not taken by another imported booking.
 * With $near the lines whose amount differs by up to AUVOBANKIMPORT_AMOUNT_TOLERANCE instead
 * (same direction, not equal), e.g. a payment entered by hand with 249.99 for a transfer of 250.00.
 *
 * @param DoliDB $db
 * @param int $accountId
 * @param float $amount Signed
 * @param string $date Y-m-d
 * @param bool $near Lines with a small difference instead of equal ones
 * @return array<int,array{id:int,date:string,label:string,amount:float,diff:float}>
 */
function auvobankimport_bank_line_candidates($db, $accountId, $amount, $date, $near = false)
{
	$amount = (float) price2num($amount, 'MT');
	$maxDiff = (float) price2num(getDolGlobalString('AUVOBANKIMPORT_AMOUNT_TOLERANCE', '1'), 'MT');
	if ($near && $maxDiff <= 0) return array();
	$tolerance = max(0, getDolGlobalInt('AUVOBANKIMPORT_DATE_TOLERANCE', 3));
	$ts = dol_stringtotime($date.' 12:00:00');
	$from = dol_print_date($ts - $tolerance * 86400, '%Y-%m-%d');
	$to = dol_print_date($ts + $tolerance * 86400, '%Y-%m-%d');
	$sql = "SELECT b.rowid, b.dateo, b.label, b.amount FROM ".MAIN_DB_PREFIX."bank b";
	$sql .= " WHERE b.fk_account = ".((int) $accountId)." AND b.rappro = 0";
	if ($near) {
		$sql .= " AND ABS(ROUND(b.amount, 2) - ".$amount.") > 0.005 AND ABS(ROUND(b.amount, 2) - ".$amount.") <= ".($maxDiff + 0.005);
		$sql .= " AND b.amount ".($amount > 0 ? '> 0' : '< 0');
	} else {
		$sql .= " AND ROUND(b.amount, 2) = ".$amount;
	}
	$sql .= " AND b.dateo BETWEEN '".$db->escape($from)."' AND '".$db->escape($to)."'";
	$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."auvobankimport_line l WHERE l.fk_bank = b.rowid)";
	$sql .= " ORDER BY ABS(DATEDIFF(b.dateo, '".$db->escape($date)."')), b.rowid";
	$out = array();
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$out[] = array('id' => (int) $obj->rowid, 'date' => (string) $obj->dateo, 'label' => (string) $obj->label, 'amount' => (float) $obj->amount,
			'diff' => auvobankimport_amount_difference($amount, (float) $obj->amount));
	}
	return $out;
}

/**
 * Decide whether a booking is business and what to propose.
 *
 * Business, in this order:
 *  1. a Dolibarr bank line with the same amount and date exists (already recorded), or one whose amount
 *     differs slightly (entered by hand with a small difference),
 *  2. a private rule matches: private (wins over 3 and 4),
 *  3. the remittance names an open invoice of the right direction,
 *  4. the counterparty account belongs to a third party (bank details or IBAN rule),
 *  5. a business rule matches,
 *  6. the counterparty has the name of a customer or supplier (weak hint, nothing preselected).
 * Otherwise the booking is private.
 *
 * @param DoliDB $db
 * @param int $accountId
 * @param array<string,mixed> $entry
 * @param array<string,mixed> $ctx auvobankimport_context()
 * @return array{business:bool,reasons:array<int,string>,bank_lines:array<int,array<string,mixed>>,invoices:array<int,array<string,mixed>>,known_invoices?:array<int,array<string,mixed>>,fk_soc:int,rule:?array<string,mixed>}
 */
function auvobankimport_classify($db, $accountId, array $entry, array $ctx)
{
	$amount = (float) $entry['amount'];
	$result = array('business' => false, 'reasons' => array(), 'bank_lines' => array(), 'near_bank_lines' => array(), 'invoices' => array(), 'known_invoices' => array(), 'fk_soc' => 0, 'rule' => null);

	$result['bank_lines'] = auvobankimport_bank_line_candidates($db, $accountId, $amount, (string) $entry['booking_date']);
	if ($result['bank_lines']) {
		$result['business'] = true;
		$result['reasons'][] = 'bankline';
	} else {
		$result['near_bank_lines'] = auvobankimport_bank_line_candidates($db, $accountId, $amount, (string) $entry['booking_date'], true);
		if ($result['near_bank_lines']) {
			$result['business'] = true;
			$result['reasons'][] = 'bankline_near';
		}
	}

	$rule = auvobankimport_matching_rule($ctx['rules'], $entry);
	if ($rule && $rule['classification'] === 'private' && !$result['business']) {
		$result['rule'] = $rule;
		$result['reasons'][] = 'rule_private';
		return $result;
	}

	$kind = $amount > 0 ? 'customer' : 'supplier';
	$abs = abs($amount);
	$found = array();
	foreach ($ctx[$kind] as $invoice) {
		if (auvobankimport_text_names_ref((string) $entry['remittance'], $invoice['ref'])
			|| ($invoice['ref_other'] !== '' && auvobankimport_text_names_ref((string) $entry['remittance'], $invoice['ref_other']))) {
			$found[$invoice['id']] = $invoice + array('type' => $kind, 'why' => 'ref');
		}
	}
	if ($found) $result['reasons'][] = 'invoice_ref';
	// Named invoice already paid: business, nothing left to pay (settled as "already recorded").
	$result['known_invoices'] = array();
	if (!$found) {
		foreach ($ctx['known'][$kind] ?? array() as $invoice) {
			if (auvobankimport_text_names_ref((string) $entry['remittance'], $invoice['ref'])
				|| ($invoice['ref_other'] !== '' && auvobankimport_text_names_ref((string) $entry['remittance'], $invoice['ref_other']))) {
				$result['known_invoices'][] = $invoice;
			}
		}
		if ($result['known_invoices']) {
			$result['business'] = true;
			$result['reasons'][] = 'invoice_paid';
			if (!$result['fk_soc']) $result['fk_soc'] = $result['known_invoices'][0]['fk_soc'];
		}
	}

	$iban = auvobankimport_normalize_iban((string) $entry['counterparty_iban']);
	$fkSoc = $ctx['soc_ibans'][$iban] ?? 0;
	if (!$fkSoc && count($found) === 1) $fkSoc = reset($found)['fk_soc'];
	// Counterparty named like exactly one customer or supplier: a weak hint (a private transfer can come from the
	// same person), so its invoices are proposed but not preselected.
	$byName = false;
	if (!$fkSoc) {
		$nameKey = auvobankimport_name_key((string) ($entry['counterparty_name'] ?? ''));
		if ($nameKey !== '' && ($ctx['socs_by_name'][$nameKey] ?? 0) > 0) {
			$fkSoc = (int) $ctx['socs_by_name'][$nameKey];
			$byName = true;
			$result['reasons'][] = 'name';
		}
	}
	if ($fkSoc > 0) {
		$result['fk_soc'] = (int) $fkSoc;
		if (isset($ctx['soc_ibans'][$iban])) $result['reasons'][] = 'iban';
		// Open invoices of that partner: the one with the exact amount first.
		foreach ($ctx[$kind] as $invoice) {
			if ($invoice['fk_soc'] === (int) $fkSoc && !isset($found[$invoice['id']])) {
				$found[$invoice['id']] = $invoice + array('type' => $kind, 'why' => $byName ? 'name' : 'partner');
			}
		}
	}
	if ($found) {
		uasort($found, function ($a, $b) use ($abs) {
			$rank = function ($i) use ($abs) {
				return ($i['why'] === 'ref' ? 0 : 2) + (abs($i['remain'] - $abs) < 0.005 ? 0 : 1);
			};
			return $rank($a) <=> $rank($b);
		});
		$result['invoices'] = array_values($found);
	}
	if ($found || $fkSoc > 0) $result['business'] = true;

	if ($rule && $rule['classification'] === 'business') {
		$result['rule'] = $rule;
		$result['business'] = true;
		$result['reasons'][] = 'rule_business';
	}
	return $result;
}

/**
 * The booking of a stored row, in the shape auvobankimport_parse_camt() returns.
 *
 * @param object $line Row of llx_auvobankimport_line
 * @return array<string,mixed>
 */
function auvobankimport_line_entry($line)
{
	return array(
		'booking_date' => (string) $line->booking_date,
		'value_date' => (string) $line->value_date,
		'amount' => (float) $line->amount,
		'currency' => (string) $line->currency,
		'counterparty_name' => (string) $line->counterparty_name,
		'counterparty_iban' => (string) $line->counterparty_iban,
		'remittance' => (string) $line->remittance,
		'info' => (string) $line->info,
		'end_to_end' => (string) $line->end_to_end,
		'mandate_id' => (string) $line->mandate_id,
	);
}

/**
 * Store a booking: business ones with their content, private ones as fingerprint only.
 *
 * @param DoliDB $db
 * @param User $user
 * @param int $accountId
 * @param string $hash
 * @param array<string,mixed> $entry
 * @param ?array<string,mixed> $suggestion null = private
 * @param string $importKey
 * @return int Row id, <0 on error
 */
function auvobankimport_store_entry($db, $user, $accountId, $hash, array $entry, $suggestion, $importKey)
{
	global $conf;
	$private = $suggestion === null;
	$cols = array(
		'entity' => (int) $conf->entity,
		'fk_account' => (int) $accountId,
		'entry_hash' => "'".$db->escape($hash)."'",
		'status' => $private ? AUVOBANKIMPORT_STATUS_PRIVATE : AUVOBANKIMPORT_STATUS_OPEN,
		'import_key' => "'".$db->escape(dol_trunc($importKey, 64, 'right', 'UTF-8', 1))."'",
		'date_creation' => "'".$db->idate(dol_now())."'",
		'fk_user_creat' => (int) $user->id,
	);
	if (!$private) {
		$cols += auvobankimport_content_columns($db, $entry, $suggestion);
	}
	$sql = "INSERT INTO ".MAIN_DB_PREFIX."auvobankimport_line (".implode(', ', array_keys($cols)).") VALUES (".implode(', ', $cols).")";
	if (!$db->query($sql)) return -1;
	return (int) $db->last_insert_id(MAIN_DB_PREFIX.'auvobankimport_line');
}

/**
 * SQL values of the content columns of a business booking.
 *
 * @param DoliDB $db
 * @param array<string,mixed> $entry
 * @param array<string,mixed> $suggestion
 * @return array<string,string>
 */
function auvobankimport_content_columns($db, array $entry, array $suggestion)
{
	$text = function ($value, $max) use ($db) {
		$value = trim((string) $value);
		return $value === '' ? 'NULL' : "'".$db->escape(dol_trunc($value, $max, 'right', 'UTF-8', 1))."'";
	};
	return array(
		'booking_date' => $entry['booking_date'] !== '' ? "'".$db->escape($entry['booking_date'])."'" : 'NULL',
		'value_date' => ($entry['value_date'] ?? '') !== '' ? "'".$db->escape($entry['value_date'])."'" : 'NULL',
		'amount' => (float) $entry['amount'],
		'currency' => $text($entry['currency'] ?? '', 3),
		'counterparty_name' => $text($entry['counterparty_name'] ?? '', 255),
		'counterparty_iban' => $text(auvobankimport_normalize_iban((string) ($entry['counterparty_iban'] ?? '')), 34),
		'remittance' => $text($entry['remittance'] ?? '', 2000),
		'info' => $text($entry['info'] ?? '', 255),
		'end_to_end' => $text($entry['end_to_end'] ?? '', 64),
		'mandate_id' => $text($entry['mandate_id'] ?? '', 64),
		'suggestion' => "'".$db->escape(json_encode($suggestion, JSON_UNESCAPED_UNICODE))."'",
	);
}

/**
 * Turn a private fingerprint back into an open business booking (the user said
 * "this one is business" on the import result page).
 *
 * @param DoliDB $db
 * @param int $accountId
 * @param string $hash
 * @param array<string,mixed> $entry
 * @param array<string,mixed> $suggestion
 * @return bool
 */
function auvobankimport_promote_entry($db, $accountId, $hash, array $entry, array $suggestion)
{
	global $conf;
	$set = array('status = '.AUVOBANKIMPORT_STATUS_OPEN);
	foreach (auvobankimport_content_columns($db, $entry, $suggestion) as $col => $value) $set[] = $col.' = '.$value;
	$sql = "UPDATE ".MAIN_DB_PREFIX."auvobankimport_line SET ".implode(', ', $set);
	$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_account = ".((int) $accountId);
	$sql .= " AND entry_hash = '".$db->escape($hash)."' AND status = ".AUVOBANKIMPORT_STATUS_PRIVATE;
	$resql = $db->query($sql);
	return $resql && $db->affected_rows($resql) > 0;
}

/**
 * Fingerprints already stored for the account.
 *
 * @param DoliDB $db
 * @param int $accountId
 * @param array<int,string> $hashes
 * @return array<string,int> hash => status
 */
function auvobankimport_known_hashes($db, $accountId, array $hashes)
{
	global $conf;
	$known = array();
	if (!$hashes) return $known;
	$quoted = array_map(function ($h) use ($db) {
		return "'".$db->escape($h)."'";
	}, array_values(array_unique($hashes)));
	$sql = "SELECT entry_hash, status FROM ".MAIN_DB_PREFIX."auvobankimport_line";
	$sql .= " WHERE entity = ".((int) $conf->entity)." AND fk_account = ".((int) $accountId)." AND entry_hash IN (".implode(',', $quoted).")";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) $known[(string) $obj->entry_hash] = (int) $obj->status;
	return $known;
}

/**
 * HMAC over data that travels through the browser (bookings shown once as private
 * and not stored), so a returned payload cannot be forged.
 *
 * @param string $payload
 * @return string
 */
function auvobankimport_sign($payload)
{
	global $dolibarr_main_instance_unique_id;
	$key = (string) ($dolibarr_main_instance_unique_id ?? '');
	if ($key === '') $key = (string) getDolGlobalString('MAIN_INFO_SOCIETE_NOM').DOL_DATA_ROOT;
	return hash_hmac('sha256', 'auvobankimport|'.$payload, $key);
}

/**
 * @param string $payload
 * @param string $signature
 * @return bool
 */
function auvobankimport_verify($payload, $signature)
{
	return hash_equals(auvobankimport_sign($payload), (string) $signature);
}

/**
 * Payment mode id for the booking: direct debit when a mandate is given, else transfer.
 *
 * @param DoliDB $db
 * @param string $mandateId
 * @return int
 */
function auvobankimport_payment_type_id($db, $mandateId)
{
	$code = trim((string) $mandateId) !== '' ? 'PRE' : 'VIR';
	$sql = "SELECT id FROM ".MAIN_DB_PREFIX."c_paiement WHERE code = '".$db->escape($code)."' AND entity IN (".getEntity('c_paiement').") AND active = 1";
	$resql = $db->query($sql.$db->plimit(1));
	$obj = $resql ? $db->fetch_object($resql) : null;
	if ($obj) return (int) $obj->id;
	if ($code !== 'VIR') return auvobankimport_payment_type_id($db, '');
	return 0;
}

/**
 * @param DoliDB $db
 * @param int $lineId
 * @return ?object
 */
function auvobankimport_fetch_line($db, $lineId)
{
	global $conf;
	$sql = "SELECT * FROM ".MAIN_DB_PREFIX."auvobankimport_line WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity);
	$resql = $db->query($sql);
	return $resql ? ($db->fetch_object($resql) ?: null) : null;
}

/**
 * Statement number for Dolibarr's reconciliation: year and month of the booking.
 *
 * @param string $date Y-m-d
 * @return string e.g. 202611
 */
function auvobankimport_statement_number($date)
{
	return preg_match('/^(\d{4})-(\d{2})/', (string) $date, $m) ? $m[1].$m[2] : dol_print_date(dol_now(), '%Y%m');
}

/**
 * Mark a Dolibarr bank line as reconciled with the statement.
 *
 * @param DoliDB $db
 * @param User $user
 * @param int $bankLineId
 * @param string $date Booking date
 * @return int >0 ok, 0 skipped by setting, <0 error
 */
function auvobankimport_reconcile($db, $user, $bankLineId, $date)
{
	if (!getDolGlobalInt('AUVOBANKIMPORT_RECONCILE', 1)) return 0;
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	$line = new AccountLine($db);
	if ($line->fetch((int) $bankLineId) <= 0) return -1;
	$line->num_releve = auvobankimport_statement_number($date);
	return $line->update_conciliation($user, 0, 1) > 0 ? 1 : -1;
}

/**
 * Close the line as done.
 *
 * @param DoliDB $db
 * @param User $user
 * @param int $lineId
 * @param string $resultType bankline, payment, payment_supplier, payment_various
 * @param int $resultId
 * @param int $bankLineId
 * @return bool
 */
function auvobankimport_mark_done($db, $user, $lineId, $resultType, $resultId, $bankLineId)
{
	$sql = "UPDATE ".MAIN_DB_PREFIX."auvobankimport_line SET status = ".AUVOBANKIMPORT_STATUS_DONE;
	$sql .= ", result_type = '".$db->escape($resultType)."', result_id = ".((int) $resultId).", fk_bank = ".((int) $bankLineId);
	$sql .= ", date_done = '".$db->idate(dol_now())."', fk_user_done = ".((int) $user->id);
	$sql .= " WHERE rowid = ".((int) $lineId)." AND status = ".AUVOBANKIMPORT_STATUS_OPEN;
	$resql = $db->query($sql);
	return $resql && $db->affected_rows($resql) > 0;
}

/**
 * Add a classification rule (replacing one with the same pattern).
 *
 * @param DoliDB $db
 * @param User $user
 * @param string $kind iban or text
 * @param string $pattern Counterparty IBAN or text to search
 * @param string $classification business or private
 * @param int $fkSoc Third party of an IBAN rule
 * @param string $label Default label of a various payment
 * @param string $accountancyCode Default accounting account of a various payment
 * @return int 1 added, 0 pattern unusable, -1 error
 */
function auvobankimport_add_rule($db, $user, $kind, $pattern, $classification, $fkSoc = 0, $label = '', $accountancyCode = '')
{
	global $conf;
	$kind = $kind === 'iban' ? 'iban' : 'text';
	$pattern = $kind === 'iban' ? auvobankimport_normalize_iban($pattern) : trim((string) $pattern);
	if ($pattern === '' || ($kind === 'text' && mb_strlen($pattern) < 3)) return 0;
	$classification = $classification === 'private' ? 'private' : 'business';
	// One rule per pattern: replace an older one.
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."auvobankimport_rule WHERE entity = ".((int) $conf->entity)." AND kind = '".$db->escape($kind)."' AND pattern = '".$db->escape($pattern)."'");
	$sql = "INSERT INTO ".MAIN_DB_PREFIX."auvobankimport_rule (entity, kind, pattern, classification, fk_soc, label, accountancy_code, date_creation, fk_user_creat) VALUES (";
	$sql .= ((int) $conf->entity).", '".$db->escape($kind)."', '".$db->escape(dol_trunc($pattern, 255, 'right', 'UTF-8', 1))."', '".$db->escape($classification)."', ";
	$sql .= ($fkSoc > 0 ? (int) $fkSoc : 'NULL').", ".($label !== '' ? "'".$db->escape(dol_trunc($label, 255, 'right', 'UTF-8', 1))."'" : 'NULL').", ";
	$sql .= ($accountancyCode !== '' ? "'".$db->escape(dol_trunc($accountancyCode, 32, 'right', 'UTF-8', 1))."'" : 'NULL').", '".$db->idate(dol_now())."', ".((int) $user->id).")";
	return $db->query($sql) ? 1 : -1;
}

/**
 * Pay an invoice from a booking: customer payment for a credit, supplier payment
 * for a debit, with the booking's date and amount, written to the bank account
 * and reconciled. Optionally the rest is written off (cash discount/rounding).
 *
 * @param DoliDB $db
 * @param User $user
 * @param object $line Row of llx_auvobankimport_line
 * @param string $kind customer or supplier
 * @param int $invoiceId
 * @param bool $closeRest Close the invoice when the booking pays less than the rest
 * @param array<int,string> $errors
 * @return array{payment:int,bank:int}|null
 */
function auvobankimport_pay_invoice($db, $user, $line, $kind, $invoiceId, $closeRest, &$errors)
{
	global $langs;
	$amount = (float) $line->amount;
	if (($kind === 'customer') !== ($amount > 0)) {
		$errors[] = $langs->trans('AuvoBankimportErrDirection');
		return null;
	}
	if ($kind === 'customer') {
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		$invoice = new Facture($db);
		$payment = new Paiement($db);
		$mode = 'payment';
		$bankLabel = '(CustomerInvoicePayment)';
	} else {
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
		$invoice = new FactureFournisseur($db);
		$payment = new PaiementFourn($db);
		$mode = 'payment_supplier';
		$bankLabel = '(SupplierInvoicePayment)';
	}
	if ($invoice->fetch((int) $invoiceId) <= 0 || (int) $invoice->status !== 1 || !empty($invoice->paye)) {
		$errors[] = $langs->trans('AuvoBankimportErrInvoiceNotOpen');
		return null;
	}
	$abs = abs($amount);
	$payment->datepaye = dol_stringtotime($line->booking_date.' 12:00:00');
	$payment->amounts = array((int) $invoice->id => price2num($abs, 'MT'));
	$payment->multicurrency_amounts = array();
	$payment->paiementid = auvobankimport_payment_type_id($db, (string) $line->mandate_id);
	$payment->num_payment = dol_trunc((string) $line->end_to_end, 50, 'right', 'UTF-8', 1);
	$payment->note_private = $langs->transnoentities('AuvoBankimportPaymentNote', dol_trunc((string) $line->remittance, 200, 'right', 'UTF-8', 1));

	if ($payment->create($user, 1, $invoice->thirdparty ?? null) <= 0) {
		$errors[] = $payment->error ?: $langs->trans('Error');
		$errors = array_merge($errors, (array) $payment->errors);
		return null;
	}
	$bankId = $payment->addPaymentToBank($user, $mode, $bankLabel, (int) $line->fk_account, (string) $line->counterparty_name, '');
	if ($bankId <= 0) {
		$errors[] = $payment->error ?: $langs->trans('Error');
		return null;
	}
	if (auvobankimport_reconcile($db, $user, $bankId, (string) $line->booking_date) < 0) {
		$errors[] = $langs->trans('AuvoBankimportErrReconcile');
		return null;
	}
	// Overpaid by rounding (e.g. 1 cent) or rest written off on request: close the invoice.
	$invoice->fetch((int) $invoice->id);
	$remain = (float) price2num($invoice->getRemainToPay(0), 'MT');
	if (empty($invoice->paye) && ($remain <= 0 || $closeRest)) {
		$closeCode = $remain > 0 ? 'discount_vat' : '';
		if ($invoice->setPaid($user, $closeCode, $remain > 0 ? $langs->transnoentities('AuvoBankimportCloseNote') : '') < 0) {
			$errors[] = $invoice->error ?: $langs->trans('Error');
			return null;
		}
	}
	return array('payment' => (int) $payment->id, 'bank' => (int) $bankId);
}

/**
 * Book a booking without invoice as a various payment with an accounting account.
 *
 * @param DoliDB $db
 * @param User $user
 * @param object $line
 * @param string $label
 * @param string $accountancyCode
 * @param array<int,string> $errors
 * @param ?float $amountOverride Signed amount to book instead of the whole booking
 * @return array{payment:int,bank:int}|null
 */
function auvobankimport_various_payment($db, $user, $line, $label, $accountancyCode, &$errors, $amountOverride = null)
{
	global $langs;
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
	$label = trim((string) $label);
	if ($label === '') {
		$errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('Label'));
		return null;
	}
	if (isModEnabled('accounting') && trim((string) $accountancyCode) === '') {
		$errors[] = $langs->trans('ErrorFieldRequired', $langs->transnoentities('AccountAccounting'));
		return null;
	}
	// A different amount (signed) books only part of the booking, e.g. the difference to an existing bank line.
	$amount = $amountOverride !== null ? (float) $amountOverride : (float) $line->amount;
	$date = dol_stringtotime($line->booking_date.' 12:00:00');
	$various = new PaymentVarious($db);
	$various->datep = $date;
	$various->datev = $line->value_date ? dol_stringtotime($line->value_date.' 12:00:00') : $date;
	$various->amount = price2num(abs($amount), 'MT');
	$various->sens = $amount > 0 ? 1 : 0;
	$various->label = dol_trunc($label, 255, 'right', 'UTF-8', 1);
	$various->note = $langs->transnoentities('AuvoBankimportPaymentNote', dol_trunc((string) $line->remittance, 200, 'right', 'UTF-8', 1));
	$various->fk_account = (int) $line->fk_account;
	$various->accountid = (int) $line->fk_account;
	$various->type_payment = auvobankimport_payment_type_id($db, (string) $line->mandate_id);
	$various->num_payment = dol_trunc((string) $line->end_to_end, 50, 'right', 'UTF-8', 1);
	$various->accountancy_code = trim((string) $accountancyCode);
	$various->subledger_account = '';
	$various->category_transaction = 0;
	$various->fk_project = 0;
	$id = $various->create($user);
	if ($id <= 0) {
		$errors[] = $various->error ?: $langs->trans('Error');
		$errors = array_merge($errors, (array) $various->errors);
		return null;
	}
	$various->fetch($id);
	$bankId = (int) $various->fk_bank;
	if ($bankId > 0 && auvobankimport_reconcile($db, $user, $bankId, (string) $line->booking_date) < 0) {
		$errors[] = $langs->trans('AuvoBankimportErrReconcile');
		return null;
	}
	return array('payment' => (int) $id, 'bank' => $bankId);
}

/**
 * Drop the content of a booking and keep only its fingerprint.
 *
 * @param DoliDB $db
 * @param int $lineId
 * @return bool
 */
function auvobankimport_make_private($db, $lineId)
{
	$cols = array('booking_date', 'value_date', 'amount', 'currency', 'counterparty_name', 'counterparty_iban', 'remittance', 'info', 'end_to_end', 'mandate_id', 'suggestion');
	$set = array('status = '.AUVOBANKIMPORT_STATUS_PRIVATE_MANUAL);
	foreach ($cols as $col) $set[] = $col.' = NULL';
	$sql = "UPDATE ".MAIN_DB_PREFIX."auvobankimport_line SET ".implode(', ', $set)." WHERE rowid = ".((int) $lineId)." AND status = ".AUVOBANKIMPORT_STATUS_OPEN;
	$resql = $db->query($sql);
	return $resql && $db->affected_rows($resql) > 0;
}
