<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Reader for ISO 20022 bank statements: CAMT.052 (account report) and
 * CAMT.053 (statement), any schema version (001.02 ... 001.13). Pure PHP,
 * no Dolibarr functions, so it is tested without a Dolibarr instance.
 */

/** Largest statement file accepted (bytes). */
const AUVOBANKIMPORT_CAMT_MAX_BYTES = 10485760;

/**
 * Parse a CAMT.052 or CAMT.053 document.
 *
 * Every <Ntry> becomes one entry. For a batch entry with several <TxDtls>, the
 * counterparty of the first transaction is used and all remittance lines are
 * joined. Amounts are signed: credit positive, debit negative.
 *
 * @param string $xml Raw file content (any declared encoding)
 * @param string $error Receives a message key when the file cannot be read
 * @return array{type:string,version:string,iban:string,currency:string,owner:string,msg_id:string,report_id:string,sequence:string,entries:array<int,array<string,mixed>>}|null
 */
function auvobankimport_parse_camt($xml, &$error = '')
{
	$error = '';
	$xml = (string) $xml;
	if ($xml === '' || strlen($xml) > AUVOBANKIMPORT_CAMT_MAX_BYTES) {
		$error = 'AuvoBankimportErrFileSize';
		return null;
	}
	// A bank statement never needs a DTD; refusing it rules out XXE and entity expansion.
	if (strpos($xml, "\0") !== false || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
		$error = 'AuvoBankimportErrNotCamt';
		return null;
	}
	$dom = new DOMDocument();
	$previous = libxml_use_internal_errors(true);
	$loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
	libxml_clear_errors();
	libxml_use_internal_errors($previous);
	if (!$loaded || !$dom->documentElement) {
		$error = 'AuvoBankimportErrNotCamt';
		return null;
	}
	$ns = (string) $dom->documentElement->namespaceURI;
	if (!preg_match('/camt\.(052|053)\.001\.(\d+)/', $ns, $m)) {
		$error = 'AuvoBankimportErrNotCamt';
		return null;
	}
	$type = $m[1];
	$version = $m[2];
	$xp = new DOMXPath($dom);
	// local-name() keeps the paths independent of the schema version namespace.
	$path = function ($steps) {
		$out = array();
		foreach (explode('/', $steps) as $step) {
			if ($step === '' || $step === '.') {
				$out[] = $step;
				continue;
			}
			$out[] = "*[local-name()='".$step."']";
		}
		return implode('/', $out);
	};
	$str = function ($steps, $context = null) use ($xp, $path) {
		$nodes = $context ? $xp->query($path($steps), $context) : $xp->query($path($steps));
		return ($nodes && $nodes->length) ? trim(preg_replace('/\s+/u', ' ', $nodes->item(0)->textContent)) : '';
	};
	$all = function ($steps, $context) use ($xp, $path) {
		$values = array();
		$nodes = $xp->query($path($steps), $context);
		if ($nodes) {
			foreach ($nodes as $node) {
				$value = trim(preg_replace('/\s+/u', ' ', $node->textContent));
				if ($value !== '') $values[] = $value;
			}
		}
		return $values;
	};

	$rootSteps = $type === '052' ? '/Document/BkToCstmrAcctRpt' : '/Document/BkToCstmrStmt';
	$reportSteps = $rootSteps.($type === '052' ? '/Rpt' : '/Stmt');
	$reports = $xp->query($path($reportSteps));
	if (!$reports || !$reports->length) {
		$error = 'AuvoBankimportErrNotCamt';
		return null;
	}
	$result = array(
		'type' => $type,
		'version' => $version,
		'iban' => '',
		'currency' => '',
		'owner' => '',
		'msg_id' => $str($rootSteps.'/GrpHdr/MsgId'),
		'report_id' => '',
		'sequence' => '',
		'entries' => array(),
	);
	foreach ($reports as $report) {
		$iban = auvobankimport_normalize_iban($str('./Acct/Id/IBAN', $report));
		if ($result['iban'] === '') {
			$result['iban'] = $iban;
			$result['currency'] = $str('./Acct/Ccy', $report);
			$result['owner'] = $str('./Acct/Ownr/Nm', $report);
			$result['report_id'] = $str('./Id', $report);
			$result['sequence'] = $str('./ElctrncSeqNb', $report);
		} elseif ($iban !== $result['iban']) {
			// One file, one account: several accounts would need several Dolibarr accounts.
			$error = 'AuvoBankimportErrSeveralAccounts';
			return null;
		}
		foreach ($xp->query($path('./Ntry'), $report) as $ntry) {
			$amount = auvobankimport_camt_amount($str('./Amt', $ntry));
			if ($amount === null) continue;
			$debit = strtoupper($str('./CdtDbtInd', $ntry)) === 'DBIT';
			// Reversal flips the direction of the original booking.
			if (strtolower($str('./RvslInd', $ntry)) === 'true') $debit = !$debit;
			$status = strtoupper($str('./Sts/Cd', $ntry));
			if ($status === '') $status = strtoupper($str('./Sts', $ntry));
			$amtNodes = $xp->query($path('./Amt'), $ntry);
			$currency = ($amtNodes && $amtNodes->length) ? (string) $amtNodes->item(0)->getAttribute('Ccy') : '';

			$tx = $xp->query($path('./NtryDtls/TxDtls'), $ntry);
			$first = ($tx && $tx->length) ? $tx->item(0) : null;
			$remittance = array();
			if ($tx) {
				foreach ($tx as $txNode) {
					$remittance = array_merge($remittance, $all('./RmtInf/Ustrd', $txNode));
					$structured = $str('./RmtInf/Strd/CdtrRefInf/Ref', $txNode);
					if ($structured !== '') $remittance[] = $structured;
				}
			}
			// The counterparty is the creditor of a debit and the debtor of a credit.
			$party = $debit ? 'Cdtr' : 'Dbtr';
			$name = '';
			$counterIban = '';
			$endToEnd = '';
			$mandate = '';
			if ($first) {
				// Since 001.08 the name sits in <Pty>; older versions have it directly.
				$name = $str('./RltdPties/'.$party.'/Pty/Nm', $first);
				if ($name === '') $name = $str('./RltdPties/'.$party.'/Nm', $first);
				$ultimate = $str('./RltdPties/Ultmt'.$party.'/Pty/Nm', $first);
				if ($ultimate === '') $ultimate = $str('./RltdPties/Ultmt'.$party.'/Nm', $first);
				if ($name === '' && $ultimate !== '') $name = $ultimate;
				$counterIban = auvobankimport_normalize_iban($str('./RltdPties/'.$party.'Acct/Id/IBAN', $first));
				$endToEnd = $str('./Refs/EndToEndId', $first);
				if (strtoupper($endToEnd) === 'NOTPROVIDED') $endToEnd = '';
				$mandate = $str('./Refs/MndtId', $first);
			}
			$result['entries'][] = array(
				'booking_date' => auvobankimport_camt_date($str('./BookgDt/Dt', $ntry) ?: $str('./BookgDt/DtTm', $ntry)),
				'value_date' => auvobankimport_camt_date($str('./ValDt/Dt', $ntry) ?: $str('./ValDt/DtTm', $ntry)),
				'amount' => $debit ? -$amount : $amount,
				'currency' => $currency !== '' ? $currency : $result['currency'],
				'status' => $status !== '' ? $status : 'BOOK',
				'acct_svcr_ref' => $str('./AcctSvcrRef', $ntry),
				'end_to_end' => $endToEnd,
				'mandate_id' => $mandate,
				'counterparty_name' => $name,
				'counterparty_iban' => $counterIban,
				'remittance' => trim(implode(' ', $remittance)),
				'info' => $str('./AddtlNtryInf', $ntry),
			);
		}
	}
	return $result;
}

/**
 * @param string $value e.g. "1234.56"
 * @return ?float
 */
function auvobankimport_camt_amount($value)
{
	$value = trim((string) $value);
	return preg_match('/^\d+(?:\.\d+)?$/', $value) ? round((float) $value, 2) : null;
}

/**
 * @param string $value ISO date or date-time
 * @return string Y-m-d or ''
 */
function auvobankimport_camt_date($value)
{
	return preg_match('/^(\d{4}-\d{2}-\d{2})/', trim((string) $value), $m) ? $m[1] : '';
}

/**
 * @param string $iban
 * @return string Upper case, without spaces
 */
function auvobankimport_normalize_iban($iban)
{
	return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $iban));
}

/**
 * Stable fingerprint of a booking, the same in a CAMT.052 and a CAMT.053 export
 * of the same day: account, booking date, amount, counterparty account,
 * end-to-end reference and remittance text. Bank-internal references are left
 * out because they may differ between the two report types.
 *
 * @param string $accountIban
 * @param array<string,mixed> $entry
 * @param int $occurrence 0 for the first identical booking in a file, 1 for the next ...
 * @return string 64 hex characters
 */
function auvobankimport_entry_hash($accountIban, array $entry, $occurrence = 0)
{
	$text = strtolower(preg_replace('/\s+/u', ' ', trim((string) ($entry['remittance'] ?? ''))));
	$parts = array(
		auvobankimport_normalize_iban($accountIban),
		(string) ($entry['booking_date'] ?? ''),
		sprintf('%.2f', (float) ($entry['amount'] ?? 0)),
		auvobankimport_normalize_iban((string) ($entry['counterparty_iban'] ?? '')),
		(string) ($entry['end_to_end'] ?? ''),
		$text,
	);
	if ($occurrence > 0) $parts[] = '#'.$occurrence;
	return hash('sha256', implode('|', $parts));
}

/**
 * Hashes for all entries of a file, numbering identical bookings so two equal
 * card payments on the same day stay two entries.
 *
 * @param string $accountIban
 * @param array<int,array<string,mixed>> $entries
 * @return array<int,string> Same keys as $entries
 */
function auvobankimport_entry_hashes($accountIban, array $entries)
{
	$seen = array();
	$hashes = array();
	foreach ($entries as $i => $entry) {
		$base = auvobankimport_entry_hash($accountIban, $entry);
		$occurrence = $seen[$base] ?? 0;
		$seen[$base] = $occurrence + 1;
		$hashes[$i] = $occurrence ? auvobankimport_entry_hash($accountIban, $entry, $occurrence) : $base;
	}
	return $hashes;
}

/**
 * Reference for matching against remittance text: upper case, letters and digits only.
 *
 * @param string $ref
 * @return string
 */
function auvobankimport_normalize_ref($ref)
{
	return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $ref));
}

/**
 * Whether the remittance text names this invoice reference. Dots and dashes between
 * digits are ignored on both sides ("Rechnung 2.606.009" names 2606009, "SI2610-0001"
 * names SI26100001), but the reference has to stand on its own: no letter or digit may
 * touch it, so 2606009 is not found in 12606009 and R2026001 not in R20260019.
 * References under 5 characters or without a digit are never matched.
 *
 * @param string $remittance
 * @param string $ref
 * @return bool
 */
function auvobankimport_text_names_ref($remittance, $ref)
{
	$ref = auvobankimport_normalize_ref($ref);
	if (strlen($ref) < 5 || !preg_match('/\d/', $ref)) return false;
	$text = strtoupper((string) $remittance);
	$text = preg_replace('/(?<=[0-9])[.\-](?=[0-9])/', '', $text);
	// Remaining separators inside a reference ("SI2610-0001" after a letter) go as well.
	$text = preg_replace('/(?<=[A-Z0-9])[.\-\/](?=[A-Z0-9])/', '', $text);
	return (bool) preg_match('/(?<![A-Z0-9])'.preg_quote($ref, '/').'(?![A-Z0-9])/', $text);
}
