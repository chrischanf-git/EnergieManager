# EnergyManager / EnergyAnalyzer 0.3.0 – HTML-Dashboard und verknüpfte Analyse

## Übersicht

Ab IP-Symcon **9.1** haben **beide** bestehenden Instanzen eine eigene, gleich gestaltete **HTML-SDK-Kachel**. Die beiden Kacheln können in derselben Symcon-Visualisierungsseite eingefügt werden. Die klassische Instanzkonfiguration bleibt verfügbar. Die HTML-SDK-Kachel ist **keine separate Webseite, kein WebHook und keine HTML-Box**; die Bedienaktionen laufen über den authentifizierten Visualisierungskanal.

### Bedienfelder

| Kachel | Übersicht | Diagramme & Ergebnisse | Einstellungen | Werkzeuge |
|---|---|---|---|---|
| EnergyManager | Gemessene PV-, Haus-, Netz-, Wasch-/Trocknerleistung, BYD/EcoFlow-SoC, schematisches Energieflussbild ohne unbelegte Flussrichtung, Prognosestatus | Stündliche PV-, Haus- und flexible Leistung, Stundenwerte, Prognosediagnose | Alle Eigenschaften aus dem vorhandenen `GetConfigurationForm()` inklusive Speichergruppen- und Sicherheitsparametern | Quellen suchen, ausdrücklich übernehmen, Prognose neu berechnen, Diagnose |
| EnergyAnalyzer | Fortschritt der Archiv- und Geräteanalyse, Anzahl ausgewerteter Stunden, kurze Ergebnisse | Durchschnittlicher historischer Tagesverlauf, Temperaturstufen des Hausverbrauchs, Gerätezyklen, Qualitätsbericht | Alle bisherigen Messquellen, historische Ersatzvariablen, skalierbare Plausibilitätsgrenzen, Schwellen für Programme, Automatikintervalle | Sämtliche bisherigen Archivsuchen, Fortschritts- und Geräteaktionen sowie neue Temperaturverknüpfung und gezielte Rücksetzungen |

Änderungen an Variablen werden in der Kachel **erst nach „Änderungen übernehmen“** wirksam. Die Serverkomponente akzeptiert nur registrierte Eigenschaften aus dem bestehenden Instanzformular, prüft Eingaben/Variablentypen und erkennt zwischenzeitliche Konfigurationsänderungen. Eine Objektsuche nach Name/Pfad/ID ist integriert; die Suche wird erst auf Benutzeraktion ausgeführt, maximal 45 Treffer.

**Zusatzquellen-Listen** werden zeilenweise bearbeitet. Bei mehreren IDs für dieselbe Messgröße gilt weiterhin Priorität statt Addition. Bei Änderungen an historischen Messquellen oder Plausibilitätsregeln ist eine erneute Berechnung der betroffenen Analyzer-Profile notwendig. Rücksetzen benötigt Bestätigung und verändert **niemals Archivdaten**.

## Neue Verknüpfung „Wetter-Zusammenhänge analysieren“

Getrennt vom bisherigen Analysefortschritt führt `SEA_ProcessLinkedNext($instanceId)` stündliche Standard-Archivaggregate aus dem gemeinsamen Zeitraum von `HousePower` und `OutsideC` zusammen. Pro Messgröße wird je Stunde **eine einzige gültige Quelle** entsprechend der eingestellten Priorität übernommen; ältere IDs ergänzen Lücken. Ein einzelner Schritt verarbeitet maximal **14 Tage**, auch wenn der allgemeine Analyzer ein größeres Intervall eingestellt hat.

Ergebnis: `SEA_GetLinkedProfile($instanceId)` enthält die mittlere Hausleistung pro Außentemperaturstufe (5 °C), die Anzahl gemeinsam verfügbarer Stunden und – nur bei **gleichzeitig vorhandener** Waschmaschinen- **und** Trocknerstundenmessung – den Mittelwert nach Abzug dieser beiden bereits im Hausverbrauch enthaltenen Teilverbräuche. Optional werden deutliche Warmwassertemperaturanstiege gezählt. Diese statistische Beziehung beweist **keinen** Wärmepumpenbetrieb; Verdichterstatus und genaue WP-Leistung bleiben unbekannt.

Offensichtlich unplausible Stunden werden nach den vorhandenen konfigurierbaren Grenzen **ausgelassen**, nicht als Null übernommen. Die Verknüpfung löst *keine zusätzlichen Rohdaten-Rekonstruktionen* aus. Die ausführliche Rohwertkorrektur verbleibt in der bisherigen Profilanalyse, um die SymBox nicht zusätzlich zu belasten.

Eine Änderung der historischen Zuordnungen erfordert **„Wetteranalyse zurücksetzen“**, wenn die Verarbeitung fortgesetzt werden soll. `SEA_ResetLinkedAnalysis($instanceId)` löscht nur das abgeleitete Wetterprofil. Die übrigen Analyzer-Profile und Originalarchive bleiben unverändert.

## Unverändert

- `SEM_GetForecast($id, 'smartcharge-main')`: **Schema v1**, zunächst vorbereitete PV-/Haus-/Speicherprognose. Der EnergyAnalyzer wird dadurch noch **nicht** automatisch zum Prognosealgorithmus.
- Keine Wallbox-, Wechselrichter-, KNX-, Modbus- oder EcoFlow-Schreibbefehle. SmartCharge während der Daten-/Bilanzprüfung weiter in **Simulation** betreiben.
- Zwei **logische** Speichersysteme (BYD, beide EcoFlow als **eine** Systemgruppe); kein Doppelzählen der EcoFlow-Gesamtwerte.
- Einzelgeräte Waschmaschine/Trockner sind bereits im Gesamtverbrauch. Neue Startzeitempfehlungen sind noch nicht implementiert.

## Neues optionales Feld

`PvCurrentVariable` (typisch `26684`, Kostal PV Leistung) sowie `PvCurrentScale` zeigen die **wirklich gemessene** PV-Istleistung getrennt von der Wetterprognose. Die Variablen bleiben nach Update zunächst unbesetzt, sodass keine Annahme über den PV-Messpunkt getroffen wird.

## Erste Inbetriebnahme

1. GitHub-Repository mit allen Paketdateien im **Repository-Hauptverzeichnis** aktualisieren; in Symcon die Modulbibliothek aktualisieren.
2. In der Symcon **Kachel-Visualisierung** die Instanzen **EnergyManager** und **EnergyAnalyzer** als Kacheln hinzufügen (oder in der bereits vorhandenen Seite aktualisieren).
3. Unter **Einstellungen** Variablen-IDs prüfen (Netzvorzeichen und vor allem die BYD-Leistungsquelle: Strom in Ampere ist **keine** Leistung in Watt). Falls vorhanden, die optionale `PvCurrentVariable` zuordnen.
4. EnergyManager → **Werkzeuge → Prognose berechnen**, danach **Diagramme & Ergebnisse** kontrollieren.
5. EnergyAnalyzer → **Werkzeuge → Archivquellen prüfen**, dann **Wetter-Zusammenhänge analysieren** (mehrfach oder schrittweise). Die bestehende klassische Archiv-/Geräteanalyse kann daneben unverändert weiterlaufen.

## Tests / Grenzen

Die PHP-Dateien und der JavaScript-Code werden syntaktisch überprüft. Die bestehenden Offline-Tests sowie neue Tests für vollständige Konfigurationsabdeckung, Validierung, Ersatzquellen-Priorität, Wetter-/Haus-Stundenverknüpfung und Reset müssen bestehen. Eine **visuelle Integration in einer realen Symcon-9.1-Kachel** kann nur in der Nutzerinstallation geprüft werden.
