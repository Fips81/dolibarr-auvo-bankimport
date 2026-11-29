<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Classification rules: counterparty IBAN or text -> business or private.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php')) $res = @include '../main.inc.php';
if (!$res && file_exists('../../main.inc.php')) $res = @include '../../main.inc.php';
if (!$res && file_exists('../../../main.inc.php')) $res = @include '../../../main.inc.php';
if (!$res) die('main.inc.php not found');

require_once __DIR__.'/core/lib/auvobankimport.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
if (isModEnabled('accounting')) require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';

$langs->loadLangs(array('auvobankimport@auvobankimport', 'banks', 'companies', 'accountancy'));

if (!isModEnabled('auvobankimport') || !$user->hasRight('auvobankimport', 'statement', 'write')) accessforbidden();
$action = GETPOST('action', 'aZ09');

if ($action === 'add') {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	$code = GETPOST('accountancy_code', 'alphanohtml');
	if ($code === '-1') $code = '';
	$result = auvobankimport_add_rule($db, $user, GETPOST('kind', 'aZ09'), GETPOST('pattern', 'alphanohtml'), GETPOST('classification', 'aZ09'), max(0, GETPOSTINT('fk_soc')), GETPOST('label', 'alphanohtml'), $code);
	setEventMessages($langs->trans($result > 0 ? 'AuvoBankimportRuleAdded' : 'AuvoBankimportErrRule'), null, $result > 0 ? 'mesgs' : 'errors');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'delete') {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."auvobankimport_rule WHERE rowid = ".GETPOSTINT('id')." AND entity = ".((int) $conf->entity));
	setEventMessages($langs->trans('AuvoBankimportRuleDeleted'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

$form = new Form($db);
$formAccounting = isModEnabled('accounting') ? new FormAccounting($db) : null;
llxHeader('', $langs->trans('AuvoBankimportMenuRules'), '', '', 0, 0, '', '', '', 'mod-auvobankimport page-rules');
print load_fiche_titre($langs->trans('AuvoBankimportMenuRules'), '', 'fa-file-import');
print '<div class="opacitymedium marginbottomonly">'.$langs->trans('AuvoBankimportRulesHelp').'</div>';

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Type').'</td><td>'.$langs->trans('AuvoBankimportPattern').'</td><td>'.$langs->trans('AuvoBankimportClassification').'</td><td>'.$langs->trans('ThirdParty').'</td><td>'.$langs->trans('AuvoBankimportDefaultLabel').'</td><td>'.$langs->trans('AccountAccounting').'</td><td></td></tr>';
print '<tr class="oddeven">';
print '<td><select name="kind" class="flat"><option value="iban">IBAN</option><option value="text">'.$langs->trans('AuvoBankimportKindText').'</option></select></td>';
print '<td><input type="text" name="pattern" class="minwidth200" maxlength="255" required></td>';
print '<td><select name="classification" class="flat"><option value="business">'.$langs->trans('AuvoBankimportBusiness').'</option><option value="private">'.$langs->trans('AuvoBankimportPrivate').'</option></select></td>';
print '<td>'.$form->select_company(0, 'fk_soc', '', 1, 0, 0, array(), 0, 'minwidth150 maxwidth200').'</td>';
print '<td><input type="text" name="label" class="minwidth150" maxlength="255"></td>';
print '<td>'.($formAccounting ? $formAccounting->select_account('', 'accountancy_code', 1, array(), 1, 1, 'minwidth150 maxwidth250') : '<input type="text" name="accountancy_code" class="width100">').'</td>';
print '<td><input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('Add')).'"></td>';
print '</tr>';

$socCache = array();
foreach (auvobankimport_rules($db) as $rule) {
	$soc = '';
	if ($rule['fk_soc'] > 0) {
		if (!isset($socCache[$rule['fk_soc']])) {
			$company = new Societe($db);
			$socCache[$rule['fk_soc']] = $company->fetch($rule['fk_soc']) > 0 ? $company->getNomUrl(1) : '';
		}
		$soc = $socCache[$rule['fk_soc']];
	}
	print '<tr class="oddeven">';
	print '<td>'.($rule['kind'] === 'iban' ? 'IBAN' : $langs->trans('AuvoBankimportKindText')).'</td>';
	print '<td>'.dol_escape_htmltag($rule['pattern']).'</td>';
	print '<td>'.$langs->trans($rule['classification'] === 'private' ? 'AuvoBankimportPrivate' : 'AuvoBankimportBusiness').'</td>';
	print '<td>'.$soc.'</td>';
	print '<td>'.dol_escape_htmltag($rule['label']).'</td>';
	print '<td>'.dol_escape_htmltag($rule['accountancy_code']).'</td>';
	print '<td class="right"><a href="'.$_SERVER['PHP_SELF'].'?action=delete&id='.((int) $rule['id']).'&token='.newToken().'">'.img_delete().'</a></td>';
	print '</tr>';
}
print '</table></div></form>';

llxFooter();
$db->close();
