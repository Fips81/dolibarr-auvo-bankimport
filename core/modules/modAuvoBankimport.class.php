<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Module descriptor for AuVo Bankimport
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modAuvoBankimport extends DolibarrModules
{
	/** @param DoliDB $db Dolibarr's active database handler */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;
		$this->numero = 194206; // ID block 194202-194211 reserved for AuVo Design (wiki.dolibarr.org, List of modules id).
		$this->rights_class = 'auvobankimport';
		$this->family = 'financial';
		$this->module_position = 91;
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'Kontoauszüge (CAMT.052/053) einlesen: geschäftliche Buchungen erkennen, mit Rechnungen abgleichen und als Zahlungen buchen; private Buchungen werden nicht gespeichert';
		$this->descriptionlong = 'Liest Kontoauszüge im Format CAMT.052 oder CAMT.053. Als geschäftlich gilt eine Buchung, die Dolibarr kennt: eine vorhandene Bankbuchung, eine offene Rechnung im Verwendungszweck, das Konto eines Geschäftspartners oder eine eigene Regel. Daraus werden nach Prüfung Kunden- und Lieferantenzahlungen oder sonstige Zahlungen mit Buchhaltungskonto angelegt. Alle übrigen Buchungen gelten als privat; von ihnen wird nur eine Prüfsumme gespeichert, damit sie beim nächsten Import nicht wieder erscheinen. Gedacht auch für ein gemischt genutztes Konto.';
		$this->version = '0.2.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-file-import';
		$this->editor_name = 'auvo-design';
		$this->editor_url = 'https://auvo-design.de';

		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(19, 0);

		$this->module_parts = array();
		$this->dirs = array();
		$this->config_page_url = array('setup.php@auvobankimport');

		$this->depends = array('modBanque', 'modFacture', 'modFournisseur');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('auvobankimport@auvobankimport');

		$this->const = array(
			array('AUVOBANKIMPORT_DATE_TOLERANCE', 'int', '3', 'Tage Abweichung beim Abgleich mit vorhandenen Bankbuchungen', 1, 'current', 0),
			array('AUVOBANKIMPORT_RECONCILE', 'int', '1', 'Angelegte und abgeglichene Bankbuchungen als abgestimmt markieren (Kontoauszugsnummer)', 1, 'current', 0),
			array('AUVOBANKIMPORT_AMOUNT_TOLERANCE', 'chaine', '1', 'Betragsabweichung (EUR), bis zu der eine vorhandene Bankbuchung als ähnlich vorgeschlagen wird', 1, 'current', 0),
		);

		if (!isset($conf->auvobankimport) || !isset($conf->auvobankimport->enabled)) {
			$conf->auvobankimport = new stdClass();
			$conf->auvobankimport->enabled = 0;
		}

		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.sprintf('%02d', $r * 10 + 1);
		$this->rights[$r][1] = 'Importierte Kontoauszüge und offene Buchungen ansehen';
		$this->rights[$r][4] = 'statement';
		$this->rights[$r][5] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf('%02d', $r * 10 + 1);
		$this->rights[$r][1] = 'Kontoauszüge einlesen, Buchungen zuordnen und Regeln pflegen';
		$this->rights[$r][4] = 'statement';
		$this->rights[$r][5] = 'write';

		// Left menu under Bank: import, open bookings, rules.
		$this->menu = array();
		$entries = array(
			'auvobankimport' => array('AuvoBankimportMenu', '/auvobankimport/index.php', 'read', 1),
			'auvobankimport_open' => array('AuvoBankimportMenuOpen', '/auvobankimport/list.php', 'read', 0),
			'auvobankimport_done' => array('AuvoBankimportMenuDone', '/auvobankimport/list.php?mode=done', 'read', 0),
			'auvobankimport_rules' => array('AuvoBankimportMenuRules', '/auvobankimport/rules.php', 'write', 0),
		);
		$position = 600;
		foreach ($entries as $leftmenu => list($label, $url, $right, $isParent)) {
			$this->menu[] = array(
				'fk_menu' => $isParent ? 'fk_mainmenu=bank' : 'fk_mainmenu=bank,fk_leftmenu=auvobankimport',
				'type' => 'left',
				'titre' => $label,
				'prefix' => $isParent ? img_picto('', $this->picto, 'class="pictofixedwidth"') : '',
				'mainmenu' => 'bank',
				'leftmenu' => $leftmenu,
				'url' => $url,
				'langs' => 'auvobankimport@auvobankimport',
				'position' => $position++,
				'enabled' => "isModEnabled('auvobankimport')",
				'perms' => '$user->hasRight("auvobankimport", "statement", "'.$right.'")',
				'target' => '',
				'user' => 0,
			);
		}
	}

	/**
	 * @param string $options
	 * @return int
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/auvobankimport/sql/');
		if ($result < 0) {
			return -1;
		}
		$this->remove($options);
		return $this->_init(array(), $options);
	}

	/**
	 * @param string $options
	 * @return int
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
