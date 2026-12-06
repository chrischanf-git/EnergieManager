# EnergyManager / EnergyAnalyzer 0.3.2 – Lernende Stundenprognose

## Ziel und Grenzen

Die bisherige, funktionierende HTML-SDK-Oberfläche von 0.3.1 bleibt bestehen. Der EnergyAnalyzer erstellt jetzt aus den plausibilitätsgeprüften Archiv-Stundenwerten ein kompaktes Modell, das der EnergyManager **optional** für seine Stundenprognose verwendet. Beide Module steuern weiterhin keine externen Geräte. Die Schnittstelle `SEM_GetForecast($id, 'smartcharge-main')` bleibt `schemaVersion: 1` und verwendet nur das zuletzt berechnete Ergebnis.

Die Berechnung verwendet weiterhin PVWetter als PV-Prognose, die bestehenden Messwerte für Haus, Netz und Speicher und die bisherige Speicher-Ladepriorität. **Kein** separates oder zusätzliches Wärmepumpen-Strommodell ist hier implementiert; die Wärmepumpe ist schon in der Hausgesamtlast enthalten. Die historischen Warmwasser-Istwerte liefern momentan nur einen gekennzeichneten Indikator für mögliche Aufheizzyklen. Konkrete Wasch-/Trockner-Startempfehlungen und Backtesting sind Folgeschritte, nicht Teil dieses Releases.

## Neue Einstellungen im EnergyAnalyzer

- **Wallbox-Ladeleistung W** (`WallboxPowerVariable` + `WallboxPowerScale`) wird nur dann benötigt, wenn der EnergyManager mit Hausmessmodus **2 (Haus inklusive Wallbox)** arbeitet. Als Variable die echte, archivierte Ladeleistung der Wallbox auswählen, keine berechnete Sollleistung in Ampere und keinen kWh-Zähler. Sollte die historische Wallbox-Leistung mehrfach unter anderen IDs gespeichert sein, wie gewohnt weitere Archivquellen mit individuellen Gültigkeitszeiträumen ergänzen.
- Alle bisherigen Datenquellen, Plausibilitätsregeln, Quellenprioritäten und Gerätezyklus-Funktionen bleiben erhalten.
- Im Dialog **Werkzeuge → Gelerntes Modell anzeigen** wird ein read-only JSON-Datensatz aus dem Cache gezeigt. API: `SEA_GetForecastModel($analyzerInstanceId)`. Sie greift **nie direkt auf das Archiv zu** und startet keine Analyse.
- Nach erstmaliger Zuordnung der Wallbox im Analyzer muss **Analyse zurücksetzen** ausgeführt werden, damit die alten Profile nicht mit der neuen Messpunktdefinition vermischt werden. Das löscht nur die **statistischen Analyzer-Profile**, nicht die eigentlichen Symcon-Archivdaten und nicht den separaten Wasch-/Trocknerzyklus-Cache. Anschließend die Archivabschnitte wie bisher schrittweise neu analysieren.

### Wie der Analyzer die Daten aufbereitet

- Je Messgröße wird für eine reale Stunde genau ein gültiger Wert aus den hinterlegten Archiv-IDs gewählt (Priorität/Archivzeitraum), niemals mehrere addiert.
- Die vorhandene Plausibilitätsprüfung und gegebenenfalls Rohwertkorrektur werden **vor** der Statistik angewendet.
- Die Monats-/Werktag-/Uhrzeitprofile werden aus den standardmäßig stündlich aggregierten Archivdaten berechnet.
- Bei Hausmodus 2 wird zusätzlich für exakt **dieselben** historischen Stunden die Wallbox-Leistung von der Hausgesamtleistung abgezogen. Aufaddierte oder nicht zeitlich passende Mittelwerte dürfen keine Wallbox-Korrektur begründen. Das Ergebnis heißt intern `houseWithoutWallbox`. Negative oder offenkundig widersprüchliche Paarungen werden nicht verwendet.
- Für Haus + Außentemperatur werden 5-Grad-Klassen gebildet. Bei Warmwasser-Ist wird das Merkmal „Temperatur steigt um mindestens 1,5 °C innerhalb einer Stunde“ als **Hinweis** gezählt. Es ist kein echter Verdichterstatus.
- Der Analyzer speichert nur Statistik, Zähler und Zeitabdeckung, keine zweite Kopie der Rohdaten. Pro Schritt werden weiterhin höchstens die eingestellten Archivtage gelesen (Standard 14 Tage).

## Neue Einstellungen im EnergyManager

| Einstellung | Zweck | Vorgabe |
|---|---|---|
| `EnergyAnalyzerInstance` | Vorhandene Symcon-EnergyAnalyzer-Instanz auswählen. Kann durch die vorhandene Vorschlagssuche vorgeschlagen und erst nach Bestätigung übernommen werden. | 0 = nicht zugeordnet |
| `UseAnalyzerForecast` | Nach der Modellprüfung lernende Prognose **ausdrücklich aktivieren** | AUS |
| `AnalyzerMinSamples` | Mindestens so viele historische vergleichbare Stunden je Monat/Wochengruppe/Uhrzeit | 6 |
| `AnalyzerMaxAgeDays` | Wenn zuletzt analysierter Archivzeitraum zu weit zurückliegt, ausschließlich bisherige Kurzzeitprognose nutzen | 45 Tage |
| `AnalyzerBlendPercent` | Beim Vorliegen beider Modelle: Anteil des gelernten Verbrauchsprofils gegenüber dem bisherigen Kurzzeitmodell | 65 % |

Die Prognose verwendet das Gelernte erst, wenn die historische Datenabdeckung **mindestens 90 Tage** umfasst und der letzte analysierte Zeitpunkt nicht älter ist als der eingestellte Grenzwert. Daher genügt die erste 14-Tage-Portion ausdrücklich noch nicht: die vorhandene Prognose läuft unverändert weiter. Nach vollständiger Analyse steht das Modell zur Verfügung, sofern die Messpunkte zueinander passen. Ein genügend großes Profil muss zudem für **die konkrete künftige Stunde** vorliegen.

**Hausmodus 1** verwendet das gesamte, bereits vom Anwender als von der Wallbox bereinigt bestätigte Hausprofil. **Hausmodus 2** verwendet ausschließlich das zeitgleich berechnete Hausprofil **ohne Wallbox**. Fehlen passende Archivwerte für die Wallbox oder stimmen die im Analyzer verwendeten Messpunkte nicht mit den aktuellen Zuordnungen überein, bleibt die bisherige Prognose aktiv. Waschmaschine und Trockner bleiben im Hausprofil enthalten und werden nicht erneut addiert; sie werden noch nicht separat als geplante flexible Lasten reserviert.

Das Prognosemodell wird **einmal je planmäßiger Neuberechnung** über `SEA_GetForecastModel` gelesen. Ein normaler 15-Sekunden-Refresh der Visualisierung und der SmartCharge-Getter rufen das Modell **nicht** erneut ab. So wird die SymBox geschont.

## Konservative Fehlerbehandlung

- Fehlende oder beschädigte Modell-JSONs, unbekannte Versionsnummern, fehlende historische Stunden, alte Analysen, nicht passende Messpunkte und fehlende Instanzen **blockieren nicht** die laufende Kurzzeitprognose. Im Diagnosefeld `analyzer` steht dann `status: fallback` mit einem `rejectionReason`.
- Die Prognose ist weiterhin beratend; die vorhandenen Regeln für unbekannte PV-, Batterie- oder Hausdaten bleiben bestehen.
- Für jede Stunde wird bei passendem Kalenderprofil ein gewichteter Mittelwert aus historischem Langzeit- und Kurzzeitprofil verwendet. Die gelernte Prognose darf bei vorhandener Kurzzeitbasis den angenommenen Hausverbrauch **höchstens 10 % reduzieren**, damit das PV-Budget nicht durch optimistische Lernwerte überhöht wird. Nach oben wird die Änderung begrenzt; Trainingsstunden und verwendete Methode werden in der Diagnose genannt.
- Eine wetterabhängige Anpassung wird nur vorgenommen, wenn die **prognostizierte Außentemperatur für genau diese Stunde** verfügbar ist (für die nahe aktuelle Stunde alternativ der gemessene Istwert). Die Temperatur-Korrektur ist klein und begrenzt. Die aktuell gemessene Temperatur wird **nicht fälschlich als 24-Stunden-Wetterprognose** behandelt. Sind die stündlichen Wetterdaten von PVWetter noch nicht eingebunden, bleibt der saisonale Monats-/Stundenwert ohne Wetterkorrektur aktiv.
- Die Ladeplanung von BYD + zusammengefasster EcoFlow-Gruppe sowie `SEM_GetForecast` sind weiterhin getrennte, unveränderte Verantwortlichkeiten. **Keine Steuerbefehle** werden vom EnergyManager ausgelöst.

## Oberfläche / Diagnose

- EnergyManager: **Übersicht → Lernmodell** zeigt aktiv/aus/Fallback und die Anzahl verwendeter Stunden; unter **Diagramme & Ergebnisse** wird je Prognosestunde die verwendete Haus-Methode angezeigt.
- EnergyAnalyzer: **Übersicht → Lernmodell / Ohne Wallbox gelernt** zeigt den Fortschritt; im Diagramm-Tab werden verfügbare gekoppelte Haus-/Wallbox-Stunden und historische Aufheizindikatoren angezeigt.
- EnergyManager-Werkzeug **Lernmodell-Status** zeigt ohne neue Archiveinlesung den letzten `status`, `modelScope`, `usedSlots`, `modelAgeDays`, `rejectionReason` und ggf. `slotFallbacks`.

## Inbetriebnahme

1. Wie bei früheren Updates die Dateien in **dasselbe** GitHub-Repository hochladen und in Symcon die Modulbibliothek aktualisieren. Bestehende Instanzen/Kacheln bleiben erhalten.
2. In **EnergyAnalyzer** bei Hausmodus 2 die archivierte Wallbox-Istleistung auswählen, Quellen prüfen und **allgemeine Analyse zurücksetzen**; anschließend historische Archivabschnitte abarbeiten. Bei Hausmodus 1 ist die Wallbox-Quelle optional; mit alten Profilen kann zunächst ein Modell aus dem Cache erstellt werden, aber für gekoppelte Daten ist eine erneute Analyse sinnvoll.
3. In **EnergyManager** den EnergyAnalyzer zuordnen. In den Einstellungen `UseAnalyzerForecast` erst aktivieren, wenn die Modelle und Messpunkt-Abgrenzung geprüft sind.
4. **Prognose neu berechnen**. Unter **Lernmodell-Status** zunächst auf `active` mit `usedSlots > 0` achten. Bei `fallback` den `rejectionReason` lesen.
5. Die resultierenden `houseW`, `houseForecastSource`, die Netz- und Speicherbudgets gegen die realen Werte prüfen. SmartCharge während dieser Prüfung im **Simulationsmodus** belassen.

## Offline-Tests

Tests unter `tests/`: `consumption_model.php`, `analyzer_joint.php` und `manager_learned_forecast.php` prüfen das Lernmodell, zeitgleiche Haus-/Wallbox-Aggregate, Wettergrenzen, konservative Kurzzeitmischung, fehlende Daten, falsche Messpunkte und Fallback. Die bisherigen Tests prüfen weiterhin die IP-Symcon-SDK-Aktionen, die PVWetter-Datenstruktur, die Mehrspeicherlogik, die Archivquellen und die Gerätescans.

Die Implementierung wurde **offline** geprüft; ein echter Integrationstest mit den laufenden Instanzen in Symcon 9.1 ist weiterhin notwendig.
