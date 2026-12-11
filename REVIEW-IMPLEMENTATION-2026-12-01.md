# Umsetzung des Reviews vom 01.12.2026

Releaseziel: 2026.12.1. Kein Release-Tag und keine produktive Veröffentlichung wurden durch diese Implementierung ausgelöst.

## Vorgehensweise

Ausgangsstand des main-Branches dokumentiert, vorhandene Prüfungen ausgeführt und den Originalbericht jeder Korrektur zugrunde gelegt. Änderungen erfolgen in einem eigenen Branch. Fachliche Schutzmechanismen werden serverseitig durchgesetzt.

## Finding-Zuordnung

| Finding | Umsetzung | Validierung |
| --- | --- | --- |
| RE-01 | Gemeinsamer Rollback für alle nicht abgeschlossenen Reservierungen, auch bei Throwable. Eigene Inventarzuordnungen werden unabhängig von fremden Callback-Fehlern storniert; Locks im äußeren finally freigegeben. | tests/test-review-20261201.php |
| RE-02 | Frische Daten vor Ablaufprüfung; Ablaufmarker erlaubt kontrollierte verspätete Zahlung. Verfügbarkeit wird neu geprüft. Bei zwischenzeitlich belegtem Bestand bleibt die bezahlte Bestellung mit Konflikthinweis auf on-hold. | tests/test-review-20261201.php; tests/test-plugin-family.php im Accounting-Repository |
| RE-03 | Reservierung, Kompensation, Statussynchronisation und Ablauf in RMWC_Reservation_Lifecycle ausgelagert. Die bestehenden öffentlichen Hooks und Aufrufmethoden bleiben erhalten. Weitere fachliche Aufteilungen können ohne großen Gesamtumbau folgen. | Bestehende Integrationssuites und neue Lifecycle-Regressionen |
| RE-04 | Google-Routes-Schlüssel mit AES-256-GCM und installationsgebundener Authentifizierung gespeichert; Klartextmigration und sichtbare Fehlermeldung. | Verschlüsselungslogik; unveränderte Routes-HTTP-Grenzen |
| RE-05 | Tagesbuttons besitzen vollständige lokale Datumslabels und aria-pressed. Neurendern stellt Tages-/Navigationsfokus wieder her; Auswahl wird angesagt, mobil ein Monat. | tests/test-calendar-a11y.cjs; JavaScript-Syntax |

## Gemeinsame Findings

- ALL-01: HPOS-/Block-Deklarationen vervollständigt; WC tested up to nach erfolgreicher Prüfung auf 11.3.1 aktualisiert. Das Produktionsprofil prüft WordPress 7.1.5/WooCommerce 11.3.1.
- ALL-02: Syntax-/Domänentests umfassen zusätzlich PHP 8.5/8.6. Die bisherigen Mindestversionen bleiben zunächst erhalten; eine Anhebung ist eine gesondert anzukündigende inkompatible Änderung.
- CI-01: Wöchentlicher Kompatibilitätslauf auf main, zusätzlich zu Pull Requests und manuellem Start.
- CI-02: Releaseprüfungen installieren das tatsächlich erzeugte versionierte Paket; Veröffentlichung hängt von bestandenen Prüfungen ab.
- CI-03: Festes Produktionsprofil, Minimum, aktuelles/neues PHP, Latest und WordPress-Vorabprofil. CPT und HPOS werden getrennt geprüft; ausgeführte Versionen stehen im Jobprotokoll.

## Sicherheit und Grenzen

Die Schlüsselverschlüsselung schützt einen isolierten Datenbankabzug, nicht die gleichzeitige Kompromittierung von Datenbank und WordPress-Salts. Nach Salt-Wechsel muss der Schlüssel neu eingegeben werden. Die Konstante RMWC_GOOGLE_ROUTES_API_KEY behält Vorrang. Google-Schlüssel zusätzlich auf die benötigte API und gegebenenfalls Server-IP beschränken. Quoten und Budgetbenachrichtigungen konfigurieren; Budgetmeldungen sind keine harte Kostensperre. Bei verspäteter Zahlung und fehlendem Bestand ist die bezahlte Bestellung auf on-hold manuell zu klären. Die Klassenteilung erfolgt schrittweise; die gesamte Plugin-Architektur wurde nicht ersetzt.

## Prüfnachweis

- Native PHP-Syntax PHP 8.2–8.6, JavaScript-/Kalender-DOM-Tests, frischer gettext-Abgleich und strikter Plugin Check bestanden.
- Echte WordPress-/MariaDB-Tests prüfen den Rollback inklusive Inventarzuordnung nach Finalisierungs-Exception, erneute Reservierung, parallele Zahlung im Ablaufpfad und verspätete Zahlung bei inzwischen belegtem Bestand.
- Bestehende Upgrade-, Zubehör-, Berechtigungs-, Google-Review- und Checkout-Synchronisationstests bleiben verpflichtend.

Die [vollständige Kompatibilitätsmatrix](https://github.com/patsch9/patsch9-rental-engine/actions/runs/46616128515) umfasst zwölf erfolgreiche native Integrationsjobs: sechs Profile jeweils in CPT und HPOS. Profile: deklariertes Minimum, Produktion (WP 7.1.5/WC 11.3.1/PHP 8.4), PHP 8.5, PHP 8.6, Latest sowie WP 7.2-RC3. Versionsstände stehen im jeweiligen Jobprotokoll. Pull Requests verwenden anschließend das kleinere verpflichtende Produktionsprofil; die vollständige Matrix läuft wöchentlich und manuell.

Die finalen PR-Prüfungen sind im Checks-Bereich des Pull Requests nachvollziehbar. Kein Release-Tag, WordPress.org-Upload oder produktiver Shoptest wurde ausgeführt. Releaseworkflows sind so verknüpft, dass das tatsächlich versionierte Paket vor Veröffentlichung installiert, in CPT/HPOS geprüft und dem strikten Plugin Check unterzogen wird.

CI-Werkzeuge: Jeder native WP-CLI-Prüfpfad kontrolliert die tatsächlich installierte Version. Falls setup-php den Tooldownload nicht erfolgreich abgeschlossen hat, wird ausschließlich WP-CLI 2.12.0 aus dem offiziellen Release mit festgelegter SHA-256-Prüfsumme geladen. Fehler beim Download, Hash oder Versionsabgleich bleiben verpflichtend fehlschlagend.
