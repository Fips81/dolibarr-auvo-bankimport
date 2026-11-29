<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Upload a CAMT.052/053 statement. Business bookings are stored for review,
 * private ones only as fingerprint. The private ones are listed once on the
 * result page (not stored) so a misclassified booking can be taken over.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php')) $res = @include '../main.inc.php';
if (!$res && file_exists('../../main.inc.php')) $res = @include '../../main.inc.php';
if (!$res && file_exists('../../../main.inc.php')) $res = @include '../../../main.inc.php';
if (!$res) die('main.inc.php not found');

require_once __DIR__.'/core/lib/auvobankimport.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

$langs->loadLangs(array('auvobankimport@auvobankimport', 'banks', 'bills'));

if (!isModEnabled('auvobankimport') || !$user->hasRight('auvobankimport', 'statement', 'read')) accessforbidden();
$canWrite = $user->hasRight('auvobankimport', 'statement', 'write');
$action = GETPOST('action', 'aZ09');

$summary = null;
$privateShown = array();
$accountId = 0;

if ($action === 'upload' && $canWrite) {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	$file = $_FILES['statement'] ?? null;
	$error = '';
	if (!$file || !is_uploaded_file($file['tmp_name'] ?? '') || (int) ($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
		$error = 'AuvoBankimportErrNoFile';
	} else {
		// Read straight from the upload: the statement file itself is never stored.
		$statement = auvobankimport_parse_camt((string) file_get_contents($file['tmp_name']), $error);
		@unlink($file['tmp_name']);
	}
	if ($error === '') {
		$accountId = auvobankimport_account_by_iban($db, $statement['iban']);
		if ($accountId <= 0) $error = 'AuvoBankimportErrUnknownIban';
	}
	if ($error === '') {
		$account = new Account($db);
		$account->fetch($accountId);
		if ($statement['currency'] !== '' && $account->currency_code !== '' && strtoupper($statement['currency']) !== strtoupper($account->currency_code)) {
			$error = 'AuvoBankimportErrCurrency';
		}
	}
	if ($error !== '') {
		setEventMessages($langs->trans($error, isset($statement['iban']) ? $statement['iban'] : ''), null, 'errors');
	} else {
		$importKey = 'camt'.$statement['type'].':'.($statement['msg_id'] !== '' ? $statement['msg_id'] : dol_print_date(dol_now(), '%Y%m%d%H%M%S'));
		$hashes = auvobankimport_entry_hashes($statement['iban'], $statement['entries']);
		$known = auvobankimport_known_hashes($db, $accountId, $hashes);
		$ctx = auvobankimport_context($db);
		$summary = array('business' => 0, 'private' => 0, 'known' => 0, 'pending' => 0, 'errors' => 0, 'type' => $statement['type'], 'account' => $account->getNomUrl(1));
		$db->begin();
		foreach ($statement['entries'] as $i => $entry) {
			if ($entry['status'] !== 'BOOK') {
				// Pending (PDNG) or information entries come back booked in a later file.
				$summary['pending']++;
				continue;
			}
			$suggestion = null;
			if (isset($known[$hashes[$i]])) {
				// Hidden as private by classification earlier: Dolibarr may know it by now
				// (invoice entered, account remembered), so it is checked again.
				if ($known[$hashes[$i]] !== AUVOBANKIMPORT_STATUS_PRIVATE) {
					$summary['known']++;
					continue;
				}
				$suggestion = auvobankimport_classify($db, $accountId, $entry, $ctx);
				if ($suggestion['business'] && auvobankimport_promote_entry($db, $accountId, $hashes[$i], $entry, $suggestion)) {
					$known[$hashes[$i]] = AUVOBANKIMPORT_STATUS_OPEN;
					$summary['business']++;
				} else {
					$summary['private']++;
					$privateShown[$hashes[$i]] = $entry;
				}
				continue;
			}
			$suggestion = auvobankimport_classify($db, $accountId, $entry, $ctx);
			$stored = auvobankimport_store_entry($db, $user, $accountId, $hashes[$i], $entry, $suggestion['business'] ? $suggestion : null, $importKey);
			if ($stored < 0) {
				$summary['errors']++;
				continue;
			}
			$known[$hashes[$i]] = $suggestion['business'] ? AUVOBANKIMPORT_STATUS_OPEN : AUVOBANKIMPORT_STATUS_PRIVATE;
			if ($suggestion['business']) {
				$summary['business']++;
			} else {
				$summary['private']++;
				$privateShown[$hashes[$i]] = $entry;
			}
		}
		if ($summary['errors']) {
			$db->rollback();
			setEventMessages($langs->trans('AuvoBankimportErrStore', $db->lasterror()), null, 'errors');
			$summary = null;
			$privateShown = array();
		} else {
			$db->commit();
		}
	}
}

// Take over bookings that were hidden as private (payload signed on the result page).
if ($action === 'promote' && $canWrite) {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	$accountId = GETPOSTINT('account_id');
	$selected = GETPOST('promote', 'array');
	$remember = GETPOST('remember', 'array');
	$ctx = auvobankimport_context($db);
	$done = 0;
	foreach ((array) $selected as $hash) {
		$hash = preg_replace('/[^a-f0-9]/', '', (string) $hash);
		$payload = (string) GETPOST('payload_'.$hash, 'restricthtml');
		$signature = (string) GETPOST('sig_'.$hash, 'alphanohtml');
		$raw = base64_decode($payload, true);
		if ($raw === false || !auvobankimport_verify($accountId.'|'.$hash.'|'.$raw, $signature)) continue;
		$entry = json_decode($raw, true);
		if (!is_array($entry)) continue;
		$suggestion = auvobankimport_classify($db, $accountId, $entry, $ctx);
		$suggestion['business'] = true;
		$suggestion['reasons'][] = 'manual';
		if (auvobankimport_promote_entry($db, $accountId, $hash, $entry, $suggestion)) {
			$done++;
			if (in_array($hash, (array) $remember, true) && !empty($entry['counterparty_iban'])) {
				auvobankimport_add_rule($db, $user, 'iban', (string) $entry['counterparty_iban'], 'business', (int) $suggestion['fk_soc'], (string) $entry['counterparty_name']);
			}
		}
	}
	setEventMessages($langs->trans('AuvoBankimportPromoted', $done), null, $done ? 'mesgs' : 'warnings');
	header('Location: '.dol_buildpath('/auvobankimport/list.php', 1));
	exit;
}

/*
 * View
 */
llxHeader('', $langs->trans('AuvoBankimportTitle'), '', '', 0, 0, '', '', '', 'mod-auvobankimport page-index');
print load_fiche_titre($langs->trans('AuvoBankimportTitle'), '', 'fa-file-import');

if ($summary !== null) {
	// trans() takes at most five parameters: header and counts are two strings.
	print '<div class="info">'.$langs->trans('AuvoBankimportResult', 'CAMT.'.$summary['type'], $summary['account']).' '.$langs->trans('AuvoBankimportResultCounts', $summary['business'], $summary['private'], $summary['known'], $summary['pending']).'</div>';
	if ($summary['business']) {
		print '<p><a class="butAction" href="'.dol_buildpath('/auvobankimport/list.php', 1).'">'.$langs->trans('AuvoBankimportGoToOpen', $summary['business']).'</a></p>';
	}
	if ($privateShown) {
		print '<details class="marginbottomonly"><summary class="cursorpointer"><strong>'.$langs->trans('AuvoBankimportPrivateShown', count($privateShown)).'</strong> <span class="opacitymedium">'.$langs->trans('AuvoBankimportPrivateShownHelp').'</span></summary>';
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="promote"><input type="hidden" name="account_id" value="'.((int) $accountId).'">';
		print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>'.$langs->trans('AuvoBankimportTakeOver').'</td><td>'.$langs->trans('Date').'</td><td class="right">'.$langs->trans('Amount').'</td><td>'.$langs->trans('AuvoBankimportCounterparty').'</td><td>'.$langs->trans('AuvoBankimportRemittance').'</td><td>'.$langs->trans('AuvoBankimportRememberIban').'</td></tr>';
		foreach ($privateShown as $hash => $entry) {
			$raw = json_encode($entry, JSON_UNESCAPED_UNICODE);
			print '<tr class="oddeven">';
			print '<td><input type="checkbox" name="promote[]" value="'.dol_escape_htmltag($hash).'">';
			print '<input type="hidden" name="payload_'.dol_escape_htmltag($hash).'" value="'.dol_escape_htmltag(base64_encode($raw)).'">';
			print '<input type="hidden" name="sig_'.dol_escape_htmltag($hash).'" value="'.dol_escape_htmltag(auvobankimport_sign($accountId.'|'.$hash.'|'.$raw)).'"></td>';
			print '<td class="nowraponall">'.dol_print_date(dol_stringtotime($entry['booking_date'].' 12:00:00'), 'day').'</td>';
			print '<td class="right nowraponall">'.price($entry['amount'], 0, $langs, 1, -1, 2, $entry['currency'] ?: 'EUR').'</td>';
			print '<td>'.dol_escape_htmltag($entry['counterparty_name']).'</td>';
			print '<td class="small">'.dol_escape_htmltag(dol_trunc($entry['remittance'] !== '' ? $entry['remittance'] : $entry['info'], 140)).'</td>';
			print '<td>'.($entry['counterparty_iban'] !== '' ? '<input type="checkbox" name="remember[]" value="'.dol_escape_htmltag($hash).'">' : '').'</td>';
			print '</tr>';
		}
		print '</table></div>';
		print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('AuvoBankimportTakeOverSelected')).'"></div>';
		print '</form></details>';
	}
}

if ($canWrite) {
	print '<form method="POST" enctype="multipart/form-data" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="upload">';
	print '<table class="border centpercent tableforfield">';
	print '<tr><td class="titlefield">'.$langs->trans('AuvoBankimportFile').'</td><td><input type="file" name="statement" accept=".xml,application/xml,text/xml" required> ';
	print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('AuvoBankimportRead')).'"></td></tr>';
	print '</table></form>';
	print '<div class="opacitymedium margintoponly">'.$langs->trans('AuvoBankimportUploadHelp').'</div>';
}

llxFooter();
$db->close();
