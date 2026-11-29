<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * CAMT reader tests, no Dolibarr needed:  php tests/camt-tests.php
 * The fixtures hold invented data only.
 */

if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__.'/../core/lib/auvobankimport_camt.php';

$checks = 0;
function check($condition, $label)
{
	global $checks;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $label\n");
		exit(1);
	}
	$checks++;
}

// CAMT.052 001.08, ISO-8859-1, name inside <Pty>
$err = '';
$r = auvobankimport_parse_camt(file_get_contents(__DIR__.'/fixtures/camt052-v08-latin1.xml'), $err);
check($r !== null && $err === '', 'camt.052 v08 is read');
check($r['type'] === '052' && $r['version'] === '08', 'type and version');
check($r['iban'] === 'DE02120300000000202051', 'account IBAN normalized');
check($r['currency'] === 'EUR' && $r['msg_id'] === 'TEST-052-1' && $r['sequence'] === '11', 'header fields');
check(count($r['entries']) === 5, 'five entries');
$e = $r['entries'][0];
check($e['amount'] === 335.25 && $e['booking_date'] === '2026-11-11' && $e['status'] === 'BOOK', 'credit amount, date, status');
check($e['counterparty_name'] === 'Autohaus Beispiel GmbH' && $e['counterparty_iban'] === 'DE89370400440532013000', 'credit: counterparty is the debtor');
check($e['remittance'] === 'RNr. R202600191 abzgl. Skonto', 'remittance lines joined');
check($e['end_to_end'] === 'E2E-1' && $e['info'] === 'GUTSCHRIFT', 'end-to-end and additional info');
$d = $r['entries'][1];
check($d['amount'] === -959.81, 'debit is negative');
check($d['counterparty_name'] === 'Sport Lieferant GmbH' && $d['counterparty_iban'] === 'DE75512108001245126199', 'debit: counterparty is the creditor');
check($d['end_to_end'] === '', 'NOTPROVIDED is no end-to-end reference');
check($r['entries'][2]['counterparty_name'] === 'Supermarkt Müller', 'ISO-8859-1 umlaut decoded to UTF-8');
check($r['entries'][4]['status'] === 'PDNG', 'pending entry keeps its status');

// Hashes: identical bookings stay two entries, and CAMT.053 gives the same hash as CAMT.052
$hashes = auvobankimport_entry_hashes($r['iban'], $r['entries']);
check(strlen($hashes[0]) === 64 && ctype_xdigit($hashes[0]), 'hash is sha256 hex');
check($hashes[2] !== $hashes[3], 'two identical card payments get different hashes');
check(count(array_unique($hashes)) === 5, 'all hashes distinct');
$err = '';
$s = auvobankimport_parse_camt(file_get_contents(__DIR__.'/fixtures/camt053-v02.xml'), $err);
check($s !== null && $s['type'] === '053' && $s['version'] === '02', 'camt.053 v02 is read');
check($s['entries'][0]['counterparty_name'] === 'Autohaus Beispiel GmbH', 'old schema: name directly in <Dbtr>');
check($s['entries'][0]['status'] === 'BOOK', 'old schema: <Sts> without <Cd>');
$sh = auvobankimport_entry_hashes($s['iban'], $s['entries']);
check($sh[0] === $hashes[0], 'same booking from 052 and 053 has the same hash (bank reference ignored)');
check($s['entries'][1]['amount'] === 50.0, 'reversal of a debit is a credit');

// Refused input
$err = '';
check(auvobankimport_parse_camt('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><Document/>', $err) === null && $err === 'AuvoBankimportErrNotCamt', 'DTD refused');
check(auvobankimport_parse_camt('<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03"/>', $err) === null, 'other ISO 20022 message refused');
check(auvobankimport_parse_camt('', $err) === null && $err === 'AuvoBankimportErrFileSize', 'empty file refused');
check(auvobankimport_parse_camt('not xml', $err) === null, 'garbage refused');

// Reference matching in remittance text
check(auvobankimport_text_names_ref('Rechnung 2.606.009 SecureGo plus', '2.606.009'), 'dotted number found');
check(auvobankimport_text_names_ref('Rechnung 2.606.009', '2606009'), 'dots ignored in text');
check(!auvobankimport_text_names_ref('Rechnung 12606009', '2606009'), 'not inside a longer number');
check(auvobankimport_text_names_ref('RNr. R202600193 RDat. 08.11.2026', 'R202600193'), 'customer ref found');
check(!auvobankimport_text_names_ref('RNr. R2026001930', 'R202600193'), 'not as prefix of a longer ref');
check(auvobankimport_text_names_ref('Beleg SI2610-0001 bezahlt', 'SI2610-0001'), 'dash inside ref');
check(auvobankimport_text_names_ref('380212R-2026 SecureGo plus', '380212R-2026'), 'ref with letter and dash');
check(!auvobankimport_text_names_ref('Miete 1234', '1234'), 'short refs never match');
check(!auvobankimport_text_names_ref('Rechnung ABCDEF', 'ABCDEF'), 'refs without digit never match');

echo "OK: $checks CAMT checks passed.\n";
