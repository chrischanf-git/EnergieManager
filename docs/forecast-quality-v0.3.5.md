# EnergyManager 0.3.5: Prognosequalität und begrenzte Kalender-Rückfallebenen

## Warum das Lernmodell bisher bei 0 verwendeten Stunden blieb

Beispiel aus der konkreten Anlagen-Diagnose (07.12.2026):

- `modelAgeDays=0.9`, `analysisCompleted=true`: aktueller, abgeschlossener Analyzer, **kein** altes Modell.
- `trainedHouseHours=17308`: historische Stunden des gesamten Hausverbrauchs.
- `pairedWallboxHours=335`: nur 335 Stunden mit **zeitlich deckungsgleicher** Haus- und Wallboxleistung; nur diese können für den bereinigten Hausverbrauch in `HouseMeasurementMode=2` genutzt werden.
- `slotFallbacks.not_enough_calendar_samples=25`: In keiner Prognosestunde waren die mindestens sechs Vergleichsstunden im **exakten** Kalenderraster (Monat × Werktag/Wochenende × Stunde) vorhanden.
- Darum `rejectionReason=no_suitable_hour_in_learned_profile`, obwohl der Analyzer vollständig durchgelaufen war.

### Sichere, automatische Profilverbreiterung

`SEMConsumptionModel::predict()` nutzt **ohne neue Archivanalyse** nur die bereits gespeicherten `houseWithoutWallbox.calendar`-Werte. Es versucht nacheinander:

1. Gleicher Monat, gleiche Tagesgruppe, gleiche Stunde (bisherige präziseste Form).
2. Gleicher Stundenwert und Tagesgruppe aus dem betreffenden sowie den beiden angrenzenden Monaten.
3. Gleicher Stundenwert und Tagesgruppe, alle Monate.
4. Gleicher Stundenwert, alle Monate und Tagesgruppen.
5. Ist auch das unzureichend, bleibt der bisherige Kurzzeit-Fallback aktiv.

Wichtig: **Es werden nie unbereinigte Hausstunden aus `houseTotal` als Ersatz eingesetzt und fehlende Wallbox-Messwerte niemals zu Null erklärt.** Die gröberen Profile werden in der Mischprognose auf höchstens 30 % Gewicht begrenzt; ein kleines, zeitgleich gemessenes Wallbox-Archiv begrenzt das Gewicht außerdem auf 35 %. Die bereits vorhandene untere Begrenzung auf 90 % der Kurzzeit-Hauslast bleibt bestehen, damit das für SmartCharge verfügbare PV-Budget nicht zu optimistisch wird.

Im Diagnose-JSON stehen `fallbackProfilesUsed`, `pairedCoverageLimited`, `pairedCoverageOfTotalPercent`, je Stunde `houseTrainingMethod`, `houseTrainingSamples`. So kann man prüfen, welche genaueren bzw. gröberen Profile tatsächlich verwendet wurden. Das ist zunächst eine **statistische Stützung**, kein vollständig gelernter mehrjähriger Haus-ohne-Wallbox-Verlauf.

## Neu: Prognosen gegen echte archivierte Stunden vergleichen

Die bisherige 0.3.4-Prognose wird weiter zur SmartCharge-Schnittstelle geliefert. Ergänzend führt der EnergyManager ein unabhängiges Qualitätsprotokoll:

- Bei jeder regulären Neuberechnung (standardmäßig alle 15 Minuten) werden die geplanten, **erst zukünftig beginnenden** vollen Stunden mit Vorlaufstufen von ungefähr **1, 6 und 24 Stunden** gesichert. Eine später erzeugte Prognose darf einen bereits aufgenommenen Sollwert ersetzen, wenn ihr Vorlauf näher am gewünschten Zeitpunkt liegt. Nach Abschluss der Stunde wird nicht rückwirkend prognostiziert.
- Nach dem Stundenende plus konfigurierter Archivwartezeit (standardmäßig 20 Minuten) werden die stündlichen Aggregate der echten PV- und Hausleistung gelesen. Standardleistung in W, keine Energiezähler; `Duration` und Plausibilitätsgrenzen werden geprüft.
- Bei Hausmesspunkt 2 (Haus inklusive Wallbox) wird **nur dann** ein Haus-Istwert bewertet, wenn in derselben Stunde eine gültige Wallbox-Istleistung archiviert ist. Aus nicht vorhandenen Aufzeichnungen wird kein Nullwert erzeugt.
- Ergebnisse: **MAE** (mittlerer absoluter Fehler), **Bias** (mittlere Über-/Unterschätzung) und **RMSE** je Vorlaufstufe, jeweils separat für Haus und PV. Für Stunden mit aktivem Analyzer wird auf **denselben** Messstunden zusätzlich das herkömmliche Kurzzeitmodell gegen die neue Mischprognose verglichen.
- Bis tatsächlich abgeschlossene Prognose- und Iststunden vorliegen, bleiben die Statistiken leer, ohne fiktive Rücktests.
- Standardmäßig 21 Tage dauerhafte, komprimierte Teilhistorie in getrennten Modul-Attributen (1/6/24 Stunden Vorlauf); Konfigurationswechsel der Messpunkte invalidieren alte Vergleiche. Nach dem Update wird **keine** vorherige Prognosehistorie erfunden.
- Archivabfrage höchstens ein 24-Stunden-Block pro Lauf, nur bei regulärer Neuberechnung (in der Regel 15 min) oder manuellem „Abgeschlossene Stunden auswerten“. **Keine** Archivabfragen durch `SEM_GetForecast()` oder die automatischen Dashboard-Refreshs.

### Bedienung

- EnergyManager-Instanz → **8. Prognosequalität**: Messungen aktivieren, Aufbewahrung (3–60 Tage), Wartezeit nach Stundenende (5–120 Minuten).
- EnergyManager-Kachel → **Diagramme & Ergebnisse**: Messwert-/Prognosekurve, Kennzahlen nach Vorlauf.
- **Werkzeuge → Prognosequalität anzeigen**: nur Cache ohne erneute Archivauswertung.
- **Werkzeuge → Abgeschlossene Stunden auswerten**: ausstehende abgeschlossene Stunden gegen Archiv prüfen.
- **Werkzeuge → Nur Qualitäts-Historie zurücksetzen**: löscht nur Qualitätsstatistiken, **nicht** das Archiv, die Analyzer-Daten oder die Prognose.
- Neu in der Instanzkonfiguration: `ForecastQualityReport` als lesbare JSON-Statusvariable.

### Einschränkungen

Bei seltenen Archivänderungen und fehlendem Ist-Wert bleiben Messstunden ohne Bewertung. Bei wenigen gepaarten Wallbox-Historienstunden ist die Bewertung des bereinigten Hausverbrauchs nur für die tatsächlich vorhandenen Stunden möglich. Der Haushaltsgrundverbrauch und die Wärmepumpenlast werden noch nicht getrennt gemessen.

**Keine Gerätesteuerung.** SmartCharge im Simulationsbetrieb belassen, bis Prognosequalität und Energiefluss-Messpunkte unter realen Bedingungen überprüft sind.

## Tests

- Alte Offline-Tests des EnergyManagers und EnergyAnalyzers.
- `tests/calendar_backoff_035.php`: Kalenderebenen; keine unbereinigte Hauslast.
- `tests/manager_paired_backoff_035.php`: Szenario mit 17.308 Hausstunden und 335 gepaarten Wallboxstunden.
- `tests/forecast_quality_035.php`: abgeschlossene Stunde, fehlende Istwerte, Qualität nur mit gepaarten Ist-Werten.
- `tests/quality_module_contract_035.php`: Qualitätsreport, explizite Auswertung, Rücksetzen, SEM v1 bleibt abrufbar.
- PHP-Syntaxprüfung aller Moduldateien und JS-Syntaxprüfung der HTML-SDK-Kachel.

Die Tests sind Offline-Tests mit synthetischen Daten. Ein erfolgreicher Einsatz mit deiner echten SymBox und deinen Archiv-Messpunkten muss noch bestätigt werden.
