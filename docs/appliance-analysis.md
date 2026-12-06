# EnergyAnalyzer 0.2.4: Netzbezug, Waschmaschine und Trockner

Diese Erweiterung bleibt vollständig **lesend** und verändert keine Symcon-Archivdaten. Die prognostizierten Stundenbudgets in `SEM_GetForecast()` bleiben unverändert, solange die Geräteplanungsfunktion nicht entwickelt ist.

## Messpunkte zuordnen

| Analyzer-Rolle | Wofür | Was **nicht** auswählen |
|---|---|---|
| `HousePower` | **gesamte aktuelle elektrische Hausverbrauchsleistung**, historisch als W gespeichert (z. B. Kostal Gesamtverbrauch ID 25505) | PV-Erzeugung, Netzbezug allein, Zählerstand kWh |
| `GridPower` | **Netzbezug/Netzleistung in W**, optional negativ bei Einspeisung. Bei anderer Vorzeichenkonvention Faktor -1; bei kW Faktor 1000 | Netzenergie-Zähler in kWh, EcoFlow-System-Netzleistung ungeprüft parallel zu Kostal |
| `WasherPower` | elektrische **Wirkleistung der Waschmaschine** in W | Ein/Aus-Status, kWh-Zähler, Trocknerwert |
| `DryerPower` | elektrische **Wirkleistung des Trockners** in W | Ein/Aus-Status, kWh-Zähler, Waschmaschinenwert |

Alle vier Rollen unterstützen dieselbe archivierte Mehrquellen-Zuordnung (frühere Variable hinzufügen, Priorität, individueller Faktor, Ab-/Bis-Datum). Bei überschneidenden IDs zählt pro Zeitpunkt nur die gültige Quelle mit der höchsten Priorität.

**Keine Doppelzählung:** Waschmaschine und Trockner sind Teil des Gesamt-Hausverbrauchs, sofern sie am Hausmesspunkt erfasst werden. Ihre Lasten werden für statistische Auswertungen separat gezeigt, aber **nicht** auf `HousePower` addiert. `GridPower` ist ein unabhängiger Messwert und kein Ersatz für `HousePower`.

## 1. Historische Stundenanalyse

Im gewohnten Analyzer-Ablauf (`SEA_ProcessNext`) werden die neuen Rollen neben den bestehenden Quellen in Stundenmittelwerte überführt, auf Plausibilität geprüft und dem Profil **Monat × Wochengruppe × Stunde** hinzugefügt. Standardgrenzen: `GridPower` ±30 kW; `WasherPower` und `DryerPower` 0–5 kW. Individuelle Grenzen können in der Instanzkonfiguration angepasst werden. Bei erkennbaren Einzelspitzen erfolgt die schon vorhandene begrenzte Rohdatenkontrolle.

Wenn die Haupt- und Netzwerte vor längerer Zeit andere IDs hatten, zusätzliche IDs über **Weitere Archivvariablen** ergänzen. Nach Änderungen an Quellen oder Grenzwerten den allgemeinen Analyzer über **Analyse zurücksetzen** neu aufbauen (die Originaldaten bleiben unangetastet).

## 2. Geräteprogramme erkennen – separater, ressourcenschonender Ablauf

Programmstarts und -enden lassen sich aus einem Stundenmittelwert kaum verlässlich ableiten. Deshalb gibt es die getrennte Funktion `SEA_ProcessApplianceNext()`, die nur für `WasherPower` und `DryerPower` Roh-Leistungswerte aus **höchstens 24 Stunden pro Schritt** einliest. Pro Schritt werden standardmäßig **höchstens 8.000 Rohdatensätze insgesamt** akzeptiert. Wird das Limit erreicht, bleibt der Fortschritt unverändert und die Antwort nennt die Grenze. Das Stundenfenster kann dann auf 12, 6 oder 1 Stunde reduziert werden. Mehr als 10.000 Rohwerte liefert Symcon ohnehin nicht in einer Anfrage.

**Standard-Erkennung (einstellbar):** Mindestens 25 W über drei Minuten, Programmende nach 20 Minuten unter 25 W, mindestens 15 Minuten Dauer und 50 Wh Energie, maximal acht Stunden Laufzeit. Grundlage sind auf die Minute aufgelöste letzte gültige Messwerte. Fehlende, alte und physikalisch unplausible Werte lösen einen Datenlückenstatus aus; sie werden nicht zu null gemacht. Unvollständige Programme werden nicht gezählt. Bei kürzeren Unterbrechungen bleibt ein Programm zusammenhängend. Ein über Mitternacht/Analysefenster laufender Zyklus wird im Folgeschritt abgeschlossen, wenn genügend Daten vorhanden sind.

Die Grenzen sind **heuristisch**: Eine Waschmaschine kann Pausen innerhalb eines Programms haben; ein Trockner kann niedrige Leistung im Eco-Betrieb haben. Bei zu hoher Startschwelle werden ruhige Programmphasen nicht als aktiv erkannt, bei zu niedriger Schwelle kann Standby als Lauf gelten. Diese Werte nach ersten echten Analyseergebnissen abstimmen.

Die Auswertung speichert je Gerät nur kompakte Statistiken, keine vollständigen Rohzeitreihen: Anzahl erkannter Programme, mittlere kWh, mittlere Dauer, Startstunden an Werk-/Wochenenden, typische elektrische **15-Minuten-Lastform** (gemittelte W pro Programmintervall) sowie die letzten maximal 25 Programmbeispiele. Das ist die spätere Grundlage für Waschzeit-Empfehlungen und eine Energieplanung über die gesamte Programmdauer.

## 3. Bedienung und neue Funktionen

1. Im **EnergyManager** den Hausgesamtverbrauch, Netzbezug und optional die momentanen Geräte-Leistungsvariablen auswählen. In `CurrentPowerSnapshot` stehen diese **ungefilterten aktuellen Gesamt-/Einzelwerte** getrennt von den Prognosewerten. Kein Gerät wird geschaltet.
2. Im **EnergyAnalyzer** dieselben Leistungsvariablen für `GridPower`, `WasherPower`, `DryerPower` zuordnen; bei Historienwechseln alte IDs ergänzen. Archivierung sicherstellen (Standard, nicht Zähler). Bei einem kW-Messwert Faktor 1000 verwenden.
3. **Archivquellen prüfen**; die Quellen müssen echte Standard-Leistungsmesswerte mit historischen Daten sein.
4. **Analyse zurücksetzen** und **Nächsten Archivabschnitt analysieren** für die stündlichen Profile.
5. Für Start-/Endzeiten zusätzlich **Waschmaschine/Trockner: nächsten Rohdaten-Abschnitt analysieren** aufrufen; kurze Ausgabe mit neu erkannten Programmen beachten. Zur automatischen Fortsetzung (voreingestellt AUS) `AutoContinueAppliances` aktivieren und Intervall z. B. 60 Minuten wählen.
6. **Wasch-/Trockengänge: Kurzbericht anzeigen** liefert `washer`, `dryer`, `startHourBins`, `averagePowerShape15mW` und `recentCycles`. Nach Änderungen an Gerätevariablen/Schwellen nur **Wasch-/Trockengänge zurücksetzen** betätigen.

```php
// Beide Auswertungen laufen unabhängig.
echo SEA_ProcessApplianceNext($analyzerInstanceID);
echo SEA_GetApplianceProfile($analyzerInstanceID);
echo SEA_ResetApplianceAnalysis($analyzerInstanceID);
```

## Grenzen und Sicherheit

- Mit Stand v0.2.4 gibt es **keine** Waschzeit-Vorschläge, keine automatischen Schaltbefehle und keine Zeitreservierung im SmartCharge-Budget. Hier werden nur Verbrauchsprofile und einzelne Programme vorbereitet.
- Die Leistungsauswertung schätzt Energie aus gemessener W-Leistung und zeitlicher Gültigkeit. Ein geeichter Energiezähler wäre genauer; reine Energiezähler werden **noch nicht** als Quelle für die Zyklenerkennung unterstützt.
- Das Geräteprogramm muss anhand seiner elektrischen Messkurve überhaupt unterscheidbar sein; manche Smart-Steckdosen loggen zu selten. Niedrige Abdeckung führt zu weniger, nicht zu erfundenen Programmen.
- Der Analyzer wird nicht automatisch vom bestehenden EnergyManager-Prognosemodell gelesen. Die späteren Startempfehlungen kombinieren die gemittelte Lastform mit einer **validierten** PV-/Haus-/Speicher-Prognose und mit der geplanten SmartCharge-Ladung. Die tatsächliche Startfähigkeit muss der Nutzer später bestätigen.
- Automatische Fortsetzung des allgemeinen Archivimports und der Rohdaten-Geräteanalyse nicht gleichzeitig in sehr kurzen Intervallen starten. Für eine SymBox mit 4 GB RAM sind eine kleine stündliche Analyse und höchstens ein 24-h-Gerätedurchlauf pro Stunde ein vorsichtiger Einstieg; auf echten Systemen Laufzeit und Speichernutzung prüfen.
