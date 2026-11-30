<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Matching helpers without Dolibarr (loaded by tests/match-tests.php).
 */

/**
 * Comparable key of a person or company name: lower case, letters and digits only, words sorted, so that
 * "Erika Mustermann", "MUSTERMANN, ERIKA" and "Mustermann Erika" give the same key. Umlauts and ß are written out
 * (banks often send "Mueller" for "Müller").
 *
 * @param string $name
 * @return string '' when the name is too short to be a reliable hint
 */
function auvobankimport_name_key($name)
{
	$name = mb_strtolower(trim((string) $name), 'UTF-8');
	$name = strtr($name, array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a'));
	$words = preg_split('/[^a-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY);
	sort($words);
	$key = implode(' ', $words);
	// One short word (e.g. "Bar", "Amazon" is fine, "AB" is not) is too weak a hint.
	return strlen(str_replace(' ', '', $key)) >= 5 ? $key : '';
}

/**
 * Difference between the statement booking and an existing Dolibarr bank line, signed so that adding it to the
 * bank line gives the statement amount; 0.0 when the directions differ (an incoming payment never matches an
 * outgoing one).
 *
 * @param float $statementAmount Signed amount of the statement booking
 * @param float $bankLineAmount Signed amount of the Dolibarr bank line
 * @return float
 */
function auvobankimport_amount_difference($statementAmount, $bankLineAmount)
{
	if (($statementAmount > 0) !== ($bankLineAmount > 0)) return 0.0;
	return round((float) $statementAmount - (float) $bankLineAmount, 2);
}
