# Update 0.1.5 – Zwei logische Speichergruppen (BYD + EcoFlow)

- BYD bleibt mit allen bisherigen Property-Namen und Zuordnungen erhalten.
- Zwei EcoFlow Stream 5000 AC werden als **eine** Modbus-Gesamtgruppe behandelt. Die System-Summenwerte dürfen nicht ein zweites Mal je Einzelgerät addiert werden.
- Neue optionale Felder: `EcoflowSocVariable`, `EcoflowPowerVariable`, `EcoflowCapacityKWh`, `EcoflowTargetSoc`, `EcoflowMaxChargeW`, `EcoflowPlanningEnabled`.
- Screenshot-Referenzen: EcoFlow SoC `37117` (System-Batterieladezustand, %), Gruppen-Batterieleistung `33779` (W: plus Entladen, minus Laden). Andere EcoFlow-Systemmesswerte sind keine automatisch gültige zusätzliche Haus-, Netz- oder PV-Quelle.
- Die EcoFlow-Gruppe bleibt nach Aktualisierung **deaktiviert**, bis Kapazität und Ladegrenze zuverlässig konfiguriert sind. Erst dann das Häkchen setzen. Bei aktivierter, unvollständiger Gruppe wird **kein** freies Flex-Budget freigegeben.
- Mit beiden aktiven Gruppen reserviert die vereinfachte Prognose PV-Überschuss zunächst für BYD, danach für die EcoFlow-Gruppe. Eine Prognose über tatsächliche Entladung, dynamische Eigenregelung, AC-Verluste und EcoFlow-Ladefahrpläne ist noch nicht implementiert.
- Speicher-SoC/Leistung werden aktuell als Momentaufnahme und Diagnose genutzt. Historische Speicheranalyse erfolgt in der nächsten Entwicklungsstufe mit eigener Analyzer-Instanz.
- `SEM_GetForecast()` bleibt im Schema v1; `storageChargeW` und `storageNeedWh` beziehen sich auf die **Summe** der aktiven Speichergruppen.
- **Messpunktprüfung notwendig**: Bei AC-gekoppelten EcoFlow-Speichern kann die vorhandene Hausmessung Speicherladung enthalten. Bis die Messpunktabgrenzung geklärt und die Werte plausibilisiert sind, SmartCharge im Simulationsbetrieb halten. Das Modul verändert keine Fremdvariablen und steuert weder Speicher noch Wallbox.
- PHP-Syntax und Mocktests geprüft, noch kein echter Symcon-9.1-Integrationstest.

## Update 0.1.4

- Korrigiert: Fehlende PV-Werte in der angebrochenen ersten Stunde machen bei aktiver Speicherplanung nicht mehr automatisch alle späteren Stunden ungültig. In diesem Fall wird der gemessene Batterie-SoC als konstante Ausgangsbasis für die erste vollständige Stunde verwendet und die Schätzung ausdrücklich gekennzeichnet.
- Fehlende Stunden **nach** Beginn der verwertbaren Prognose sperren weiterhin die Speicher-Folgeprognose.
- Diagnose ergänzt um Zeitabdeckung und Begründung der ersten fünf ungültigen Stunden.
- Wetterprognose-ID `1` ist kein Stunden-JSON; das Feld leer lassen, bis eine echte Wetter-JSON-Variable gefunden ist.
- Modul ist nur zur Auswertung; keine automatische Steuerung. SmartCharge vorerst im Simulationsmodus belassen.

# Version 0.1.3 – ausführliche Instanzkonfiguration

Alle Auswahlfelder wurden in sechs thematische Bereiche gegliedert und um konkrete Hinweise erweitert.

**Unveränderte Prognoselogik gegenüber Version 0.1.2.** Einstellungen und Objekt-Identifikatoren sind unverändert, vorhandene Zuordnungen bleiben erhalten.

Wichtige Zuordnung: PV-Prognose = DWD Stunden-JSON; PV-Valid = zugehöriges Boolean; Hausverbrauch = echte Leistungsvariable in W (nicht PV oder Netzbezug); Batterie = BYD SoC und reale Kapazität/Ladeleistung; KNX-Warmwasser-/Vorlauf-/Rücklauf-Rohwerte hier jeweils mit Faktor 0,1.

> **Version 0.1.1:** Fehlerbehebung für IPSModuleStrict: Statusvariablen werden ausschließlich über `$this->SetValue(Ident, Wert)` gesetzt. Die Diagnose zeigt zusätzlich die Struktur-Schlüssel der PV-JSON-Daten an.

# Symcon EnergyManager – Version 0.1.0 (Entwicklungsstand)

Eigenständiges **IP-Symcon-9.1-Modul** mit lesender Stundenprognose für SmartCharge, ohne Steuerungsbefehle. Die Architektur ist für GitHub-Installation per Symcon Module Control vorbereitet. **Nicht an einer laufenden Symcon-9.1-Installation getestet; nur PHP-/Offline-Schema- und Mocktests.**

## Installation über GitHub

1. Neues GitHub-Repository anlegen, zum Beispiel `SymconEnergyManager`.
2. Den **INHALT** dieses Paketordners ins Root des Repositorys kopieren: `library.json`, `EnergyManager/module.json`, `EnergyManager/module.php` usw. (Nicht das ZIP als einzelne Datei in GitHub hochladen.)
3. Änderungen nach `main` committen; anschließend in Symcon **Kern-Instanzen > Module > +** die HTTPS-Repositoryadresse eintragen.
4. Neue Instanz **Symcon EnergyManager** erstellen. Nach Updates im Modul-Control aktualisieren.
5. In der Instanz die Standardquellen suchen lassen und die Treffer prüfen. Auf Wunsch den Übernahme-Button betätigen, ansonsten Variablen manuell auswählen und **Übernehmen** klicken.
6. Hausmesspunkt-Abgrenzung **explizit bestätigen**; bei vorhandenen Speichern Speicherplanung mit Kapazität, Ziel-SoC und Ladeleistung konfigurieren. Ohne diese Angaben wird kein scheinbar freies PV-Budget ausgewiesen.
7. **Prognose jetzt neu berechnen** klicken, danach `ForecastDiagnostic` und `ForecastSnapshot` prüfen.
8. Schnittstellenaufruf (zunächst Test/SIMULATION):

```php
$json = SEM_GetForecast(12345, 'smartcharge-main'); // 12345 durch EnergyManager-Instanz ersetzen
$data = json_decode($json, true);
IPS_LogMessage('EnergyManager Test', json_encode([
    'status' => $data['status'] ?? '?',
    'issues' => $data['issues'] ?? [],
    'slots' => count($data['slots'] ?? [])
]));
```

## Wichtige Eingaben

- **PVWetter-Instanz** (manuell auswählbar) und deren `DWD_PV_LEISTUNG_24H_JSON`, `DWD_PV_LEISTUNG_24H_VALID`. Autoerkennung sucht die Ident-Kennungen; **das genaue JSON-Format muss anhand deiner realen Daten gegengeprüft werden**. Die aktuelle Fassung versteht die Container `slots`, `hours`, `hourly`, `intervals`, `forecast`, `data`, `points`, `values` und mehrere gebräuchliche Feldnamen. Wenn die Diagnose `pv_forecast_missing_or_unrecognized` meldet, einen anonymisierten JSON-Ausschnitt bereitstellen; keine fiktiven Daten als gültige Prognose übernehmen.
- **Hausleistung**: Ganzzahlig/Float, in W; bei kW `HousePowerScale=1000`. Archiv verwendet stündliche Mittelwerte (AC-Aggregate, nicht Zählerstände!).
- **Messpunkt-Abgrenzung**: `Hauswert enthält KEINE ...` nur wählen, wenn wirklich auch Speicherladung und separat geplante flexible Lasten ausgeschlossen sind. Alternativ Hauswert inklusive Wallbox auswählen, sofern die Wallboxleistung **separat archiviert** ist und der Hauswert KEINE Speicherladung enthält. Fehlende Abgrenzung sperrt die Budgetprognose. Andere flexible Lasten werden v0.1 noch nicht geplant.
- **Stationärer Speicher**: Bei Batterie die geschätzte Speicher-PV-Ladeplanung aktivieren, SoC-Variable, nutzbare Kapazität in kWh, Ladeziel in % und max. Ladeleistung in W angeben. Bei einer Anlage ohne Hausspeicher die ausdrückliche Bestätigung „KEIN ... Speicher“ verwenden. Eine Batterie darf nicht als 0 W verschwiegen werden. V0.1 bildet einfache PV-Ladung ab, keine Batterieentladung und keine Prognose des zukünftigen Haus-Akkubedarfs.
- **Wetter / Heizung / Warmwasser**: Optional Außentemperatur und separate stündliche Wetter-JSON-Reihe hinterlegen. Bei historisch geloggter Außentemperatur werden ähnliche Wetterstunden im Archiv höher gewichtet. Warmwasser- und Vorlauftemperatur können die Gewichtung naher Stunden beeinflussen; Rücklauf- und geschätzte 2000-W-Verdichterleistung erscheinen zunächst in der Diagnose. Eine ungemessene WP wird nicht pauschal zusätzlich auf die Hausleistung aufgeschlagen.
- **Verbraucherkennung**: `AllowedConsumers` enthält `smartcharge-main` und kann als kommaseparierte Liste erweitert werden. Eine **nicht registrierte** Kennung liefert `status=unavailable` mit `unknown_consumer`.

## Öffentliche Schnittstellen

```php
SEM_GetForecast($instanceID, 'smartcharge-main'); // Cache lesen, KEINE Neuberechnung
SEM_Recalculate($instanceID);                      // einmalige neue Berechnung
SEM_GetDiagnostics($instanceID);                   // Diagnose JSON
SEM_Discover($instanceID);                         // Quellenvorschläge JSON
SEM_AdoptSuggestions($instanceID);                 // NUR auf ausdrücklichen Aufruf: leere Standardfelder füllen
```

Der Getter ist **read-only** und liefert `schemaVersion=1` gemäß `docs/forecast-v1.schema.json`. `isExample=false`. `generatedAt`, `forecastId` und `validUntil` ändern sich nur bei neuem Snapshot. Abgelaufene Snapshots werden als `unavailable` mit leeren `slots` ausgegeben. Bei fehlenden Messwerten werden `null`/`unavailable` statt erfundener positiver Leistungsbudgets geliefert. Beim Slot gilt die tatsächliche Dauer in Sekunden; 25 Datensätze können zusammen 24 Stunden abdecken.

### Grenzen von 0.1

- Keine grafische Energiefluss-Visualisierung, keine Verbraucherempfehlungen und keine lernende Wärmepumpensteuerung; folgen in weiteren Versionen.
- Noch **keine** vollständige automatisierte Datenübernahme aus SmartCharge (die Referenzinstanz wird entdeckt, aber das Dashboard nicht für die Prognose ausgelesen). Dadurch keine Aufrufschleife.
- Keine Prognose anderer gleichzeitig geplanter flexibler Verbraucher (`otherFlexibleW=0` bedeutet hier: Noch keine vom Energiemanager eingeplanten Lasten; es darf kein exklusives Budget für mehrere Regler daraus abgeleitet werden).
- Energieprofile nur für **Leistungsvariablen**. Zählerstände mit kWh dürfen nicht als Hausleistung verwendet werden.
- Unbekannte PVWetter-Feldnamen und spezielle Messpunkt-Abgrenzungen brauchen nach der ersten Diagnose einen Adapter. Die Quellen dürfen sich in ihren jeweiligen GitHub-Repositories weiterentwickeln.
- `budgetKind=advisory`, keine Garantien, keine Strompreis-/Netzoptimierung, keine Schreibzugriffe auf Wallbox, Akku oder Wärmepumpe.

## Test

```sh
php -l EnergyManager/module.php
php -d zend.assertions=1 -d assert.exception=1 tests/smoke.php
```

Der Mocktest prüft 24h-Slots, partielle Stunde, Bilanz, Caching, unbekannte Verbraucherkennung und fehlende Speicherkonfiguration. Zusätzlich ist die Mock-Ausgabe gegen das JSON-Schema v1 geprüft worden. Integrationstest auf Symcon mit echten PVWetter-/SmartCharge-Variablen steht aus.


### Version 0.1.2 – PVWetter/KNX-Korrektur
- PVWetter-Stundenexport (`hours`, `start_ts`, `end_ts`, `forecast_power_w`) wird gelesen.
- Ungültige Stunden (`valid=false`) werden nicht als Ertrag eingerechnet; `valid_for_automation=false` sperrt verfügbare Budgets.
- KNX-Temperaturen besitzen getrennte, editierbare Skalierungsfaktoren (Vorgabe 0.1 für WW/Vorlauf/Rücklauf). Bei Datenquellen direkt in °C auf 1.0 ändern.
- Die vorausschauende Budget-Freigabe bleibt bei nicht geplanter Hausbatterie gesperrt; Kapazität und Ladeleistung müssen konfiguriert werden.
- `parsedWeatherSlots=0` ist weiterhin möglich, wenn das Wetter-JSON kein unterstütztes flaches Stundenformat hat; dann wird die Außentemperatur als schwächerer Ersatz verwendet.
