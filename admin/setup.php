<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Setup page of AuVo Bankimport
 */

$res = 0;
if (!$res && file_exists('../../main.inc.php')) $res = @include '../../main.inc.php';
if (!$res && file_exists('../../../main.inc.php')) $res = @include '../../../main.inc.php';
if (!$res && file_exists('../../../../main.inc.php')) $res = @include '../../../../main.inc.php';
if (!$res) die('main.inc.php not found');

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
if (isModEnabled('accounting')) require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';

$langs->loadLangs(array('auvobankimport@auvobankimport', 'admin', 'accountancy'));
if (!$user->admin) accessforbidden();

if (GETPOST('action', 'aZ09') === 'update') {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	dolibarr_set_const($db, 'AUVOBANKIMPORT_DATE_TOLERANCE', (string) min(30, max(0, GETPOSTINT('AUVOBANKIMPORT_DATE_TOLERANCE'))), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'AUVOBANKIMPORT_RECONCILE', GETPOSTINT('AUVOBANKIMPORT_RECONCILE') ? '1' : '0', 'chaine', 0, '', $conf->entity);
	$amountTolerance = (float) price2num(GETPOST('AUVOBANKIMPORT_AMOUNT_TOLERANCE', 'alphanohtml'), 'MT');
	dolibarr_set_const($db, 'AUVOBANKIMPORT_AMOUNT_TOLERANCE', (string) min(100, max(0, $amountTolerance)), 'chaine', 0, '', $conf->entity);
	$diffAccount = GETPOST('AUVOBANKIMPORT_DIFF_ACCOUNT', 'alphanohtml');
	dolibarr_set_const($db, 'AUVOBANKIMPORT_DIFF_ACCOUNT', $diffAccount === '-1' ? '' : $diffAccount, 'chaine', 0, '', $conf->entity);
	setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

llxHeader('', $langs->trans('ModuleAuvoBankimportName'));
print load_fiche_titre($langs->trans('ModuleAuvoBankimportName'), '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>', 'title_setup');

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="update">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('AuvoBankimportSetupTolerance').'<br><span class="opacitymedium small">'.$langs->trans('AuvoBankimportSetupToleranceHelp').'</span></td>';
print '<td><input type="number" min="0" max="30" name="AUVOBANKIMPORT_DATE_TOLERANCE" class="width50" value="'.getDolGlobalInt('AUVOBANKIMPORT_DATE_TOLERANCE', 3).'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('AuvoBankimportSetupReconcile').'<br><span class="opacitymedium small">'.$langs->trans('AuvoBankimportSetupReconcileHelp').'</span></td>';
print '<td><input type="checkbox" name="AUVOBANKIMPORT_RECONCILE" value="1"'.(getDolGlobalInt('AUVOBANKIMPORT_RECONCILE', 1) ? ' checked' : '').'></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('AuvoBankimportSetupAmountTolerance').'<br><span class="opacitymedium small">'.$langs->trans('AuvoBankimportSetupAmountToleranceHelp').'</span></td>';
print '<td><input type="text" name="AUVOBANKIMPORT_AMOUNT_TOLERANCE" class="width50 right" value="'.dol_escape_htmltag(price(getDolGlobalString('AUVOBANKIMPORT_AMOUNT_TOLERANCE', '1'), 0, $langs, 0, -1, 2)).'"> €</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('AuvoBankimportSetupDiffAccount').'<br><span class="opacitymedium small">'.$langs->trans('AuvoBankimportSetupDiffAccountHelp').'</span></td><td>';
if (isModEnabled('accounting')) {
	print (new FormAccounting($db))->select_account(getDolGlobalString('AUVOBANKIMPORT_DIFF_ACCOUNT'), 'AUVOBANKIMPORT_DIFF_ACCOUNT', 1, array(), 1, 1, 'minwidth200 maxwidth300');
} else {
	print '<input type="text" name="AUVOBANKIMPORT_DIFF_ACCOUNT" class="width100" value="'.dol_escape_htmltag(getDolGlobalString('AUVOBANKIMPORT_DIFF_ACCOUNT')).'">';
}
print '</td></tr>';
print '</table></div>';
print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>';
print '</form>';

llxFooter();
$db->close();
