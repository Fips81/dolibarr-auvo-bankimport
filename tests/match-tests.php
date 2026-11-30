<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Matching helper tests, no Dolibarr needed:  php tests/match-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__.'/../core/lib/auvobankimport_match.php';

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

check(auvobankimport_name_key('Erika Mustermann') === 'erika mustermann', 'name key: lower case, words');
check(auvobankimport_name_key('MUSTERMANN, ERIKA') === auvobankimport_name_key('Erika Mustermann'), 'name key: order and punctuation do not matter');
check(auvobankimport_name_key('Jürgen Müller') === auvobankimport_name_key('MUELLER JUERGEN'), 'name key: umlauts written out');
check(auvobankimport_name_key('Muster GmbH & Co. KG') === 'co gmbh kg muster', 'name key: company with legal form');
check(auvobankimport_name_key('AB') === '', 'name key: too short is no hint');
check(auvobankimport_name_key('') === '', 'name key: empty');
check(auvobankimport_name_key('Erika Mustermann') !== auvobankimport_name_key('Erika Musterman'), 'name key: different names differ');

check(auvobankimport_amount_difference(250.00, 249.99) === 0.01, 'difference: customer paid one cent more');
check(auvobankimport_amount_difference(-179.12, -180.00) === 0.88, 'difference: outgoing, bank line too high');
check(auvobankimport_amount_difference(-180.00, -179.12) === -0.88, 'difference: outgoing, bank line too low');
check(auvobankimport_amount_difference(250.00, -249.99) === 0.0, 'difference: directions differ');

echo "OK: $checks matching checks passed.\n";
