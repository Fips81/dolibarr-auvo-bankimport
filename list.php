<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Open business bookings with the proposed action, and the done ones.
 * Each open booking is settled by exactly one action: reconcile with an
 * existing bank line, pay an invoice, book a various payment, or private.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php')) $res = @include '../main.inc.php';
if (!$res && file_exists('../../main.inc.php')) $res = @include '../../main.inc.php';
if (!$res && file_exists('../../../main.inc.php')) $res = @include '../../../main.inc.php';
if (!$res) die('main.inc.php not found');

require_once __DIR__.'/core/lib/auvobankimport.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
if (isModEnabled('accounting')) require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';

$langs->loadLangs(array('auvobankimport@auvobankimport', 'banks', 'bills', 'compta', 'accountancy'));

if (!isModEnabled('auvobankimport') || !$user->hasRight('auvobankimport', 'statement', 'read')) accessforbidden();
$canWrite = $user->hasRight('auvobankimport', 'statement', 'write');
$mode = GETPOST('mode', 'aZ09') === 'done' ? 'done' : 'open';
$action = GETPOST('action', 'aZ09');

if ($action === 'settle' && $canWrite) {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	$lineId = GETPOSTINT('line_id');
	$line = auvobankimport_fetch_line($db, $lineId);
	$choice = GETPOST('choice_'.$lineId, 'alphanohtml');
	$errors = array();
	if (!$line || (int) $line->status !== AUVOBANKIMPORT_STATUS_OPEN) {
		$errors[] = $langs->trans('AuvoBankimportErrLineNotOpen');
	} elseif ($choice === 'ack') {
		if (auvobankimport_mark_done($db, $user, $lineId, 'ack', 0, 0)) setEventMessages($langs->trans('AuvoBankimportAcked'), null, 'mesgs');
	} elseif ($choice === 'private') {
		if (auvobankimport_make_private($db, $lineId)) setEventMessages($langs->trans('AuvoBankimportMadePrivate'), null, 'mesgs');
		if (GETPOSTINT('remember_private_'.$lineId) && !empty($line->counterparty_iban)) {
			auvobankimport_add_rule($db, $user, 'iban', (string) $line->counterparty_iban, 'private');
		}
	} elseif (preg_match('/^bankline_(\d+)$/', $choice, $m)) {
		if (!$user->hasRight('banque', 'consolidate')) accessforbidden();
		// The bank line must still be a candidate (same account, amount, date window, free).
		$valid = false;
		foreach (auvobankimport_bank_line_candidates($db, (int) $line->fk_account, (float) $line->amount, (string) $line->booking_date) as $candidate) {
			if ($candidate['id'] === (int) $m[1]) $valid = true;
		}
		$db->begin();
		if (!$valid) {
			$errors[] = $langs->trans('AuvoBankimportErrBankLine');
		} elseif (auvobankimport_reconcile($db, $user, (int) $m[1], (string) $line->booking_date) < 0 || !auvobankimport_mark_done($db, $user, $lineId, 'bankline', (int) $m[1], (int) $m[1])) {
			$errors[] = $langs->trans('AuvoBankimportErrReconcile');
		}
		if ($errors) $db->rollback(); else { $db->commit(); setEventMessages($langs->trans('AuvoBankimportReconciled'), null, 'mesgs'); }
	} elseif (preg_match('/^banklinenear_(\d+)$/', $choice, $m)) {
		// Bank line with a small difference: reconcile it and book the difference as a various payment,
		// so that Dolibarr's balance matches the statement.
		if (!$user->hasRight('banque', 'consolidate') || !$user->hasRight('banque', 'modifier')) accessforbidden();
		$near = null;
		foreach (auvobankimport_bank_line_candidates($db, (int) $line->fk_account, (float) $line->amount, (string) $line->booking_date, true) as $candidate) {
			if ($candidate['id'] === (int) $m[1]) $near = $candidate;
		}
		$diffLabel = GETPOST('difflabel_'.$lineId, 'alphanohtml');
		$diffCode = GETPOST('diffcode_'.$lineId, 'alphanohtml');
		if ($diffCode === '-1') $diffCode = '';
		$db->begin();
		if (!$near || abs($near['diff']) < 0.005) {
			$errors[] = $langs->trans('AuvoBankimportErrBankLine');
		} else {
			$various = auvobankimport_various_payment($db, $user, $line, $diffLabel, $diffCode, $errors, $near['diff']);
			if ($various && (auvobankimport_reconcile($db, $user, (int) $near['id'], (string) $line->booking_date) < 0
				|| !auvobankimport_mark_done($db, $user, $lineId, 'bankline', (int) $near['id'], (int) $near['id']))) {
				$errors[] = $langs->trans('AuvoBankimportErrReconcile');
			}
		}
		if ($errors) $db->rollback(); else { $db->commit(); setEventMessages($langs->trans('AuvoBankimportReconciledDiff', price($near['diff'], 0, $langs, 1, -1, 2, 'EUR')), null, 'mesgs'); }
	} elseif (preg_match('/^(customer|supplier)_(\d+)$/', $choice, $m)) {
		$kind = $m[1];
		$allowed = $kind === 'customer' ? $user->hasRight('facture', 'paiement') : ($user->hasRight('fournisseur', 'facture', 'creer') || $user->hasRight('supplier_invoice', 'creer'));
		if (!$allowed) accessforbidden();
		$db->begin();
		$result = auvobankimport_pay_invoice($db, $user, $line, $kind, (int) $m[2], (bool) GETPOSTINT('close_rest_'.$lineId), $errors);
		if ($result && !auvobankimport_mark_done($db, $user, $lineId, $kind === 'customer' ? 'payment' : 'payment_supplier', $result['payment'], $result['bank'])) {
			$errors[] = $langs->trans('AuvoBankimportErrLineNotOpen');
		}
		if ($errors) {
			$db->rollback();
		} else {
			$db->commit();
			setEventMessages($langs->trans('AuvoBankimportPaid'), null, 'mesgs');
			// Remember the counterparty account for this partner, so the next booking is found by IBAN.
			if (GETPOSTINT('remember_'.$lineId) && !empty($line->counterparty_iban)) {
				$table = $kind === 'customer' ? 'facture' : 'facture_fourn';
				$resql = $db->query("SELECT fk_soc FROM ".MAIN_DB_PREFIX.$table." WHERE rowid = ".((int) $m[2]));
				$obj = $resql ? $db->fetch_object($resql) : null;
				if ($obj) auvobankimport_add_rule($db, $user, 'iban', (string) $line->counterparty_iban, 'business', (int) $obj->fk_soc, (string) $line->counterparty_name);
			}
		}
	} elseif ($choice === 'various') {
		if (!$user->hasRight('banque', 'modifier')) accessforbidden();
		$label = GETPOST('label_'.$lineId, 'alphanohtml');
		$code = GETPOST('accountancy_code_'.$lineId, 'alphanohtml');
		if ($code === '-1') $code = '';
		$db->begin();
		$result = auvobankimport_various_payment($db, $user, $line, $label, $code, $errors);
		if ($result && !auvobankimport_mark_done($db, $user, $lineId, 'payment_various', $result['payment'], $result['bank'])) {
			$errors[] = $langs->trans('AuvoBankimportErrLineNotOpen');
		}
		if ($errors) {
			$db->rollback();
		} else {
			$db->commit();
			setEventMessages($langs->trans('AuvoBankimportVariousDone'), null, 'mesgs');
			if (GETPOSTINT('remember_various_'.$lineId) && !empty($line->counterparty_iban)) {
				auvobankimport_add_rule($db, $user, 'iban', (string) $line->counterparty_iban, 'business', 0, $label, $code);
			}
		}
	} else {
		$errors[] = $langs->trans('AuvoBankimportErrNoChoice');
	}
	if ($errors) setEventMessages(null, $errors, 'errors');
	header('Location: '.$_SERVER['PHP_SELF'].'#line'.$lineId);
	exit;
}

/*
 * View
 */
$form = new Form($db);
$formAccounting = isModEnabled('accounting') ? new FormAccounting($db) : null;
$title = $langs->trans($mode === 'done' ? 'AuvoBankimportMenuDone' : 'AuvoBankimportMenuOpen');
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-auvobankimport page-list');
$head = array(
	array(dol_buildpath('/auvobankimport/list.php', 1), $langs->trans('AuvoBankimportMenuOpen'), 'open'),
	array(dol_buildpath('/auvobankimport/list.php', 1).'?mode=done', $langs->trans('AuvoBankimportMenuDone'), 'done'),
);
print load_fiche_titre($langs->trans('AuvoBankimportTitle'), '<a class="butAction" href="'.dol_buildpath('/auvobankimport/index.php', 1).'">'.$langs->trans('AuvoBankimportRead').'</a>', 'fa-file-import');
print dol_get_fiche_head($head, $mode, '', -1);

$sql = "SELECT l.*, ba.label AS account_label FROM ".MAIN_DB_PREFIX."auvobankimport_line l";
$sql .= " JOIN ".MAIN_DB_PREFIX."bank_account ba ON ba.rowid = l.fk_account";
$sql .= " WHERE l.entity = ".((int) $conf->entity)." AND l.status = ".($mode === 'done' ? AUVOBANKIMPORT_STATUS_DONE : AUVOBANKIMPORT_STATUS_OPEN);
$sql .= " ORDER BY l.booking_date ".($mode === 'done' ? 'DESC' : 'ASC').", l.rowid".$db->plimit($mode === 'done' ? 200 : 500);
$resql = $db->query($sql);
$lines = array();
while ($resql && ($obj = $db->fetch_object($resql))) $lines[] = $obj;

if (!$lines) {
	print '<div class="opacitymedium">'.$langs->trans($mode === 'done' ? 'AuvoBankimportNoneDone' : 'AuvoBankimportNoneOpen').'</div>';
}

// Proposals are worked out again on every view: invoices entered or accounts
// remembered since the import count right away.
$ctx = $mode === 'open' && $lines ? auvobankimport_context($db) : null;

$reasonLabels = array('bankline' => 'AuvoBankimportReasonBankline', 'bankline_near' => 'AuvoBankimportReasonBanklineNear', 'name' => 'AuvoBankimportReasonName', 'invoice_ref' => 'AuvoBankimportReasonInvoiceRef', 'invoice_paid' => 'AuvoBankimportReasonInvoicePaid', 'iban' => 'AuvoBankimportReasonIban', 'rule_business' => 'AuvoBankimportReasonRule', 'manual' => 'AuvoBankimportReasonManual');
$resultUrls = array(
	'payment' => '/compta/paiement/card.php?id=',
	'payment_supplier' => '/fourn/paiement/card.php?id=',
	'payment_various' => '/compta/bank/various_payment/card.php?id=',
	'bankline' => '/compta/bank/line.php?rowid=',
);
$resultLabels = array('ack' => 'AuvoBankimportResultAck', 'payment' => 'AuvoBankimportResultPayment', 'payment_supplier' => 'AuvoBankimportResultPaymentSupplier', 'payment_various' => 'AuvoBankimportResultVarious', 'bankline' => 'AuvoBankimportResultBankline');

if ($lines) {
	print '<div class="div-table-responsive"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('Date').'</td><td class="right">'.$langs->trans('Amount').'</td><td>'.$langs->trans('AuvoBankimportCounterparty').'</td><td>'.$langs->trans('AuvoBankimportRemittance').'</td><td>'.$langs->trans($mode === 'done' ? 'AuvoBankimportResultColumn' : 'AuvoBankimportAction').'</td></tr>';
	foreach ($lines as $line) {
		$suggestion = json_decode((string) $line->suggestion, true) ?: array();
		if ($ctx !== null) {
			$stored = $suggestion;
			$suggestion = auvobankimport_classify($db, (int) $line->fk_account, auvobankimport_line_entry($line), $ctx);
			if (in_array('manual', (array) ($stored['reasons'] ?? array()), true)) $suggestion['reasons'][] = 'manual';
		}
		$amount = (float) $line->amount;
		print '<tr class="oddeven" id="line'.((int) $line->rowid).'">';
		print '<td class="nowraponall tdtop">'.dol_print_date($db->jdate($line->booking_date), 'day').'<br><span class="opacitymedium small">'.dol_escape_htmltag($line->account_label).'</span></td>';
		print '<td class="right nowraponall tdtop'.($amount < 0 ? ' error' : '').'"><strong>'.price($amount, 0, $langs, 1, -1, 2, $line->currency ?: 'EUR').'</strong></td>';
		print '<td class="tdtop">'.dol_escape_htmltag((string) $line->counterparty_name).($line->counterparty_iban ? '<br><span class="opacitymedium small">'.dol_escape_htmltag($line->counterparty_iban).'</span>' : '').'</td>';
		print '<td class="tdtop small">'.dol_escape_htmltag((string) $line->remittance).($line->info ? '<br><span class="opacitymedium">'.dol_escape_htmltag($line->info).'</span>' : '');
		$reasons = array();
		foreach ((array) ($suggestion['reasons'] ?? array()) as $reason) if (isset($reasonLabels[$reason])) $reasons[] = $langs->trans($reasonLabels[$reason]);
		if ($reasons) print '<br><span class="badge badge-secondary small">'.dol_escape_htmltag(implode(' · ', array_unique($reasons))).'</span>';
		print '</td>';

		if ($mode === 'done') {
			$type = (string) $line->result_type;
			$link = isset($resultUrls[$type]) ? '<a href="'.DOL_URL_ROOT.$resultUrls[$type].((int) $line->result_id).'">'.$langs->trans($resultLabels[$type]).'</a>' : (isset($resultLabels[$type]) ? $langs->trans($resultLabels[$type]) : '');
			print '<td class="tdtop">'.$link.'<br><span class="opacitymedium small">'.dol_print_date($db->jdate($line->date_done), 'dayhour').'</span></td></tr>';
			continue;
		}

		// One form per booking: the radio choice says what to do with it.
		$lineId = (int) $line->rowid;
		print '<td class="tdtop">';
		if ($canWrite) {
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="settle"><input type="hidden" name="line_id" value="'.$lineId.'">';
			// Only a sure proposal is preselected: an existing bank line, an invoice named in the
			// remittance, or an invoice of the partner with exactly the booked amount.
			$preselect = '';
			$radio = function ($value, $label, $help = '', $sure = false) use (&$preselect, $lineId) {
				$checked = $sure && $preselect === '';
				if ($checked) $preselect = $value;
				return '<label class="block paddingbottom"><input type="radio" name="choice_'.$lineId.'" value="'.dol_escape_htmltag($value).'"'.($checked ? ' checked' : '').'> '.$label.($help !== '' ? ' <span class="opacitymedium small">'.$help.'</span>' : '').'</label>';
			};
			// Bank lines that are still free (the list may have changed since the import).
			foreach (auvobankimport_bank_line_candidates($db, (int) $line->fk_account, $amount, (string) $line->booking_date) as $candidate) {
				print $radio('bankline_'.$candidate['id'], $langs->trans('AuvoBankimportChoiceBankline', dol_print_date(dol_stringtotime($candidate['date'].' 12:00:00'), 'day')), dol_escape_htmltag($langs->trans(preg_replace('/^\((.*)\)$/', '$1', $candidate['label']))), true);
			}
			// Bank lines with a small difference (e.g. entered by hand with 249.99 for 250.00): never preselected.
			$nearLines = (array) ($suggestion['near_bank_lines'] ?? array());
			foreach ($nearLines as $candidate) {
				print $radio('banklinenear_'.$candidate['id'], $langs->trans('AuvoBankimportChoiceBanklineNear', dol_print_date(dol_stringtotime($candidate['date'].' 12:00:00'), 'day'), price($candidate['amount'], 0, $langs, 1, -1, 2, 'EUR')),
					dol_escape_htmltag($langs->trans(preg_replace('/^\((.*)\)$/', '$1', $candidate['label']))).' – '.$langs->trans('AuvoBankimportDifference', price($candidate['diff'], 0, $langs, 1, -1, 2, 'EUR')));
			}
			if ($nearLines) {
				print '<div class="paddingleft small">'.$langs->trans('AuvoBankimportDiffBookedAs').' ';
				print '<input type="text" name="difflabel_'.$lineId.'" class="minwidth150" maxlength="255" value="'.dol_escape_htmltag($langs->trans('AuvoBankimportDiffLabel', (string) $line->counterparty_name)).'"> ';
				$diffAccount = getDolGlobalString('AUVOBANKIMPORT_DIFF_ACCOUNT');
				if ($formAccounting) {
					print $formAccounting->select_account($diffAccount, 'diffcode_'.$lineId, 1, array(), 1, 1, 'minwidth150 maxwidth250');
				} else {
					print '<input type="text" name="diffcode_'.$lineId.'" class="width100" value="'.dol_escape_htmltag($diffAccount).'" placeholder="'.dol_escape_htmltag($langs->trans('AccountAccounting')).'">';
				}
				print '</div>';
			}
			$hasInvoice = false;
			$remainBelow = false;
			foreach ((array) ($suggestion['invoices'] ?? array()) as $inv) {
				$kind = $inv['type'] === 'customer' ? 'customer' : 'supplier';
				$url = DOL_URL_ROOT.($kind === 'customer' ? '/compta/facture/card.php?facid=' : '/fourn/facture/card.php?facid=').((int) $inv['id']);
				$text = $langs->trans($kind === 'customer' ? 'AuvoBankimportChoicePayCustomer' : 'AuvoBankimportChoicePaySupplier', '<a href="'.$url.'" target="_blank" rel="noopener">'.dol_escape_htmltag($inv['ref'].($inv['ref_other'] !== '' && $inv['ref_other'] !== $inv['ref'] ? ' / '.$inv['ref_other'] : '')).'</a>', dol_escape_htmltag($inv['socname']));
				$exact = abs($inv['remain'] - abs($amount)) < 0.005;
				$help = $langs->trans('AuvoBankimportRemain', price($inv['remain'], 0, $langs, 1, -1, 2, 'EUR'));
				if (!$exact && ($inv['why'] ?? '') !== 'ref') $help .= ' – '.$langs->trans('AuvoBankimportAmountDiffers');
				// Found only by the counterparty's name: proposed, but never preselected.
				if (($inv['why'] ?? '') === 'name') $help .= ' – '.$langs->trans('AuvoBankimportFoundByName');
				print $radio($kind.'_'.((int) $inv['id']), $text, $help, ($inv['why'] ?? '') === 'ref' || ($exact && ($inv['why'] ?? '') === 'partner'));
				$hasInvoice = true;
				if ($inv['remain'] - abs($amount) > 0.005) $remainBelow = true;
			}
			if ($hasInvoice) {
				$discountHint = (bool) preg_match('/skonto|abzgl|abzüglich/i', (string) $line->remittance);
				print '<div class="paddingleft small">';
				if ($remainBelow) print '<label class="block"><input type="checkbox" name="close_rest_'.$lineId.'" value="1"'.($discountHint ? ' checked' : '').'> '.$langs->trans('AuvoBankimportCloseRest').'</label>';
				if (!empty($line->counterparty_iban) && !in_array('iban', (array) ($suggestion['reasons'] ?? array()), true)) {
					print '<label class="block"><input type="checkbox" name="remember_'.$lineId.'" value="1" checked> '.$langs->trans('AuvoBankimportRememberIbanPartner').'</label>';
				}
				print '</div>';
			}
			// Various payment with accounting account, prefilled from a business rule.
			$rule = $suggestion['rule'] ?? null;
			print $radio('various', $langs->trans('AuvoBankimportChoiceVarious'));
			print '<div class="paddingleft">';
			$defaultLabel = !empty($rule['label']) ? $rule['label'] : (string) $line->counterparty_name;
			print '<input type="text" name="label_'.$lineId.'" class="minwidth200" maxlength="255" value="'.dol_escape_htmltag($defaultLabel).'" placeholder="'.dol_escape_htmltag($langs->trans('Label')).'"> ';
			if ($formAccounting) {
				print $formAccounting->select_account((string) ($rule['accountancy_code'] ?? ''), 'accountancy_code_'.$lineId, 1, array(), 1, 1, 'minwidth200 maxwidth300');
			} else {
				print '<input type="text" name="accountancy_code_'.$lineId.'" class="width100" value="'.dol_escape_htmltag((string) ($rule['accountancy_code'] ?? '')).'" placeholder="'.dol_escape_htmltag($langs->trans('AccountAccounting')).'">';
			}
			if (!empty($line->counterparty_iban) && empty($rule)) {
				print '<label class="block small"><input type="checkbox" name="remember_various_'.$lineId.'" value="1"> '.$langs->trans('AuvoBankimportRememberIbanVarious').'</label>';
			}
			print '</div>';
			// Already in Dolibarr in another form (e.g. one payment for two transfers): only tick off.
			$knownText = array();
			foreach ((array) ($suggestion['known_invoices'] ?? array()) as $inv) $knownText[] = dol_escape_htmltag($inv['ref']);
			print $radio('ack', $langs->trans('AuvoBankimportChoiceAck'), $knownText ? $langs->trans('AuvoBankimportChoiceAckPaid', implode(', ', $knownText)) : $langs->trans('AuvoBankimportChoiceAckHelp'), (bool) $knownText);
			print $radio('private', $langs->trans('AuvoBankimportChoicePrivate'), $langs->trans('AuvoBankimportChoicePrivateHelp'));
			if (!empty($line->counterparty_iban)) {
				print '<div class="paddingleft small"><label><input type="checkbox" name="remember_private_'.$lineId.'" value="1"> '.$langs->trans('AuvoBankimportRememberIbanPrivate').'</label></div>';
			}
			print '<div class="margintoponly"><input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('AuvoBankimportExecute')).'"></div>';
			print '</form>';
		}
		print '</td></tr>';
	}
	print '</table></div>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
