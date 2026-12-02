# AuVo Bankimport

[![Neueste Version](https://img.shields.io/github/v/release/auvo-erp/dolibarr-auvo-bankimport?label=version&sort=semver)](https://github.com/auvo-erp/dolibarr-auvo-bankimport/releases/latest)

**Kontoauszüge in Dolibarr einlesen, auch von einem gemischt genutzten Konto.**
Das Modul liest Kontoauszüge im Format CAMT.052 oder CAMT.053, erkennt die
geschäftlichen Buchungen, gleicht sie mit Rechnungen und vorhandenen
Bankbuchungen ab und legt nach Prüfung die passenden Zahlungen an. Private
Buchungen werden nicht gespeichert.

- **Nur was Dolibarr kennt, ist geschäftlich:** eine vorhandene Bankbuchung
  mit gleichem (oder fast gleichem) Betrag und Datum, eine offene Rechnung im
  Verwendungszweck, das Konto oder der Name eines Geschäftspartners oder eine
  eigene Regel. Alles andere gilt als privat.
- **Private Buchungen bleiben privat:** Von ihnen wird nur eine Prüfsumme
  gespeichert, damit sie beim nächsten Einlesen nicht wieder auftauchen. Die
  Auszugsdatei selbst wird nicht abgelegt.
- **Ein Klick je Buchung:** Kunden- oder Lieferantenrechnung bezahlen,
  vorhandene Bankbuchung abgleichen, sonstige Zahlung mit Buchhaltungskonto
  buchen oder als privat markieren. Die entstehende Bankbuchung wird als
  abgestimmt markiert.
- **Lernt mit:** Gegenkonten lassen sich einem Geschäftspartner, einer
  sonstigen Zahlung oder „privat“ zuordnen und werden beim nächsten Auszug
  wiedererkannt.

Passt zu [AuVo Rechnungsimport](https://github.com/auvo-erp/dolibarr-auvo-rechnungsimport)
(Eingangsrechnungen erfassen) und einer EÜR nach Zahlungen: Erst wenn die
Zahlung in Dolibarr steht, zählt sie dort.

> [!WARNING]
> **Beta-Version – keine Gewähr, keine Haftung.**
> Dieses Modul kann Fehler enthalten. Es wird **ohne jede Gewährleistung für die Korrektheit und
> Vollständigkeit** der Zuordnungen und Buchungen bereitgestellt. Eine **Haftung für Schäden** aus der Nutzung –
> insbesondere für falsch angelegte Zahlungen, fehlende Buchungen oder daraus folgende Fehler in Buchhaltung und
> Steuererklärung – ist **ausgeschlossen, soweit gesetzlich zulässig**; es gelten die Gewährleistungs- und
> Haftungsausschlüsse der GPL-3.0 (Abschnitte 15 und 16).
>
> Angelegte Zahlungen mit dem Kontoauszug abgleichen; die Verantwortung für die Buchhaltung liegt beim Nutzer.

> AuVo Bankimport ist ein unabhängiges Modul für Dolibarr und kein offizielles
> Produkt der Dolibarr Foundation. Es ersetzt keine Steuerberatung.

## Voraussetzungen

- **Dolibarr** ab 19.0, entwickelt und im Einsatz mit 24.0
- **PHP** 8.1 oder neuer mit `dom`
- Dolibarr-Module **Banken**, **Rechnungen** und **Lieferanten**; für die
  Auswahl eines Buchhaltungskontos bei sonstigen Zahlungen die **Buchhaltung**

## Installation

1. `module_auvobankimport-X.Y.Z.zip` aus den
   [Releases](https://github.com/auvo-erp/dolibarr-auvo-bankimport/releases)
   herunterladen.
2. Entpacken und den Ordner `auvobankimport/` nach `htdocs/custom/` kopieren
   (Besitzer: Webserver-Benutzer, z. B. `www-data`). Alternativ in Dolibarr
   unter *Einstellungen → Module → Externes Modul hochladen*.
3. Unter *Einstellungen → Module* **AuVo Bankimport** aktivieren und den
   Benutzern die Rechte geben.
4. Beim Bankkonto in Dolibarr die **IBAN** eintragen. Über sie wird die Datei
   dem Konto zugeordnet.

Danach gibt es unter *Bank* den Eintrag **AuVo Bankimport** mit „Offene
Buchungen“, „Erledigte Buchungen“ und „Regeln“.

**Update:** Ordner ersetzen, dann das Modul einmal deaktivieren und wieder
aktivieren.

## Ablauf

1. Im Online-Banking die Umsätze als **CAMT.052** oder **CAMT.053** (XML)
   exportieren und unter *Bank → AuVo Bankimport* hochladen.
2. Die Ergebnisseite zeigt, wie viele Buchungen geschäftlich, privat oder
   schon bekannt waren. Die als privat ausgeblendeten sind dort **einmalig**
   aufgelistet; eine falsch eingeordnete Buchung lässt sich anhaken und als
   geschäftlich übernehmen, auf Wunsch mit Gegenkonto als Regel.
3. Unter *Offene Buchungen* je Buchung wählen:
   - **Mit vorhandener Bankbuchung abgleichen:** Die Zahlung steht schon in
     Dolibarr (gleicher Betrag, Datum ± Toleranz, noch nicht abgestimmt).
     Weicht der Betrag nur wenig ab (Standard bis 1 €, z. B. von Hand mit
     249,99 € erfasst, überwiesen wurden 250,00 €), wird die Bankbuchung
     ebenfalls angeboten, aber nicht vorausgewählt; die Abweichung wird als
     sonstige Zahlung mit Buchhaltungskonto gebucht, damit der Kontostand
     stimmt.
   - **Rechnung bezahlen:** Eingänge bezahlen Kundenrechnungen, Ausgänge
     Lieferantenrechnungen, mit Datum und Betrag der Buchung. Zahlt die
     Buchung weniger als offen ist (Skonto), kann der Rest ausgebucht werden;
     steht im Verwendungszweck „Skonto“ oder „abzgl.“, ist das vorbelegt. Ein
     Überschuss durch Rundung (1 Cent) schließt die Rechnung ebenfalls.
   - **Sonstige Zahlung:** für Buchungen ohne Rechnung, mit Bezeichnung und
     Buchhaltungskonto.
   - **Privat:** Der Inhalt wird gelöscht, die Prüfsumme bleibt.
4. Vorgemerkte Umsätze (Status PDNG im CAMT.052) werden übersprungen und
   kommen mit dem nächsten Auszug als gebucht.

Dieselbe Buchung hat in CAMT.052 und CAMT.053 dieselbe Prüfsumme
(Konto, Buchungsdatum, Betrag, Gegenkonto, Ende-zu-Ende-Referenz und
Verwendungszweck). Überlappende Zeiträume sind deshalb kein Problem.

### Regeln

Unter *Bank → AuVo Bankimport → Regeln*: ein Gegenkonto (IBAN) oder ein Text
(gesucht in Gegenseite, Verwendungszweck und Buchungsart) wird als
geschäftlich oder privat eingeordnet. Eine geschäftliche IBAN-Regel kann einem
Geschäftspartner gehören (dann werden dessen offene Rechnungen vorgeschlagen)
oder Bezeichnung und Buchhaltungskonto für eine sonstige Zahlung vorgeben.
Eine private Regel gewinnt gegen Rechnungs- und Kontotreffer, aber nicht
gegen eine vorhandene Bankbuchung.

Heißt die Gegenseite genau wie ein Kunde oder Lieferant (Reihenfolge,
Groß-/Kleinschreibung und Satzzeichen egal, z. B. „MUSTERMANN, ERIKA“), gilt die
Buchung als geschäftlich und dessen offene Rechnungen werden angeboten, aber
nicht vorausgewählt: Bei einem gemischt genutzten Konto kann dieselbe Person
auch privat überweisen. Haben mehrere Geschäftspartner denselben Namen, zählt
der Name nicht.

### Einstellungen

- **Datumsabweichung** beim Abgleich mit vorhandenen Bankbuchungen
  (Standard 3 Tage)
- **Als abgestimmt markieren** (Standard an): Bankbuchungen bekommen die
  Auszugsnummer JJJJMM.
- **Betragsabweichung für ähnliche Bankbuchungen** (Standard 1 €, 0 = aus)
  und **Buchungskonto für Abweichungen** (Vorbelegung, je Buchung änderbar).

## Datenschutz

Die Auszugsdatei wird direkt aus dem Upload gelesen und nicht gespeichert.
In der Datenbank landen nur geschäftliche Buchungen mit Datum, Betrag,
Gegenseite und Verwendungszweck. Von privaten Buchungen bleibt nur eine
SHA-256-Prüfsumme ohne Datum oder Betrag. Die Liste der ausgeblendeten
Buchungen auf der Ergebnisseite wird nur im Browser angezeigt; für das
Übernehmen geht jede Buchung signiert (HMAC) an den Server zurück.

## Entwicklung und Releases

Bei jedem Push prüft die GitHub-CI die PHP-Syntax, ob die deutsche und
englische Sprachdatei dieselben Schlüssel haben, und führt die Tests des
CAMT-Lesers und der Abgleich-Hilfen aus (`php tests/camt-tests.php`,
`php tests/match-tests.php`, ohne Dolibarr; die Testdateien enthalten nur
erfundene Daten). Das Release-ZIP entsteht automatisch, sobald
ein Tag `vX.Y.Z` gepusht wird; der Tag muss zur Modulversion passen.

## Changelog

### 0.2.0 — Erste öffentliche Version (November 2026)

- Neu: Vorhandene Bankbuchungen mit kleiner Betragsabweichung werden zum
  Abgleich angeboten (nicht vorausgewählt); die Abweichung wird als sonstige
  Zahlung gebucht. Einstellungen „Betragsabweichung“ und „Buchungskonto für
  Abweichungen“.
- Neu: Der Name der Gegenseite gilt als Hinweis auf einen Kunden oder
  Lieferanten (dessen Rechnungen werden angeboten, nicht vorausgewählt).
- Geändert: Rechnungen eines Geschäftspartners mit genau passendem Betrag
  werden nur noch vorausgewählt, wenn der Partner über sein Konto erkannt
  wurde, nicht über den Namen.

### 0.1.0 (November 2026)

- Erste Version: CAMT.052 und CAMT.053 (alle Schema-Versionen), Einordnung
  geschäftlich/privat, Abgleich mit Bankbuchungen, Kunden- und
  Lieferantenzahlungen, sonstige Zahlungen, Regeln.

## Lizenz

GPL v3 oder später, siehe [COPYING](COPYING).

## Über dieses Projekt

AuVo Bankimport wird von auvo-design gepflegt und steht allen Dolibarr-Nutzern
frei zur Verfügung. Fehler und Wünsche bitte als
[GitHub-Issue](https://github.com/auvo-erp/dolibarr-auvo-bankimport/issues)
melden. Sicherheitslücken bitte nicht als Issue, sondern an
r.vogel@auvo-design.de.
