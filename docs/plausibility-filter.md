# EnergyAnalyzer 0.2.3 – Plausibilitätsfilter für das Symcon-Archiv

## Ziel

Fehlerhafte Einzelwerte dürfen die lernenden Profile nicht verfälschen. **Das Symcon-Archiv selbst wird nie geändert.** Dieselbe Messgröße darf weiterhin aus mehreren historischen IDs stammen; pro Stunde wird höchstens **eine** ID verwendet.

## Ablauf für einen 14-Tage-Analyseschritt

1. Der Analyzer lädt primär die Symcon-Stundenaggregate via `AC_GetAggregatedValues()` (Aggregationstyp **Standard**, nicht Zähler). Diese Methode ist für lange Zeiträume sparsamer als Rohdatenscans.
2. Jede Stunde wird nach Skalierung gegen konservative physikalische Grenzen geprüft. Auch `Min` und `Max` des Aggregats werden untersucht – ein einzelner falscher Rohwert kann sonst den Stundenmittelwert verunreinigen. Ausgeprägte kurzzeitige Spannweiten und isolierte Stundensprünge werden ebenfalls zur Kontrolle markiert.
3. **Nur für verdächtige Stunden** liest der Analyzer das Roharchiv über `AC_GetLoggedValues()` und den letzten Wert davor. Die Rohwerte werden nach Zeitstempel sortiert. Werte außerhalb plausibler Grenzen und kurze isolierte Messspitzen werden verworfen. Der Stundenmittelwert wird zeitgewichtet **nur aus gültig abgedeckten Zeitanteilen** neu berechnet. Ungültige Zeitabschnitte werden weder als `0` noch als fortgeschriebener vorheriger Wert eingerechnet.
4. Sind weniger als die konfigurierte Mindestabdeckung (Standard 80 %) vorhanden, das Archiv zu groß/trunkiert, der Abruf nicht möglich oder das Rohdatenbudget ausgeschöpft, wird **die betreffende Stunde verworfen**. Eine zweite, niedrig priorisierte historische Variable darf diese Stunde übernehmen, sofern ihr Wert plausibel ist.
5. Erst danach wird der gewählte Stundenwert in die statistischen Profile übernommen.

**Hinweis:** Symcon archiviert vorrangig Wertänderungen. Deshalb erfolgt die Rekonstruktion aus den **Zeitstempeln** statt aus dem von `AC_GetLoggedValues()` zurückgegebenen Feld `Duration`. Das Feld kann bei Abfragen historischer Zeiträume unzutreffend sein.

## Standardgrenzen (nach der individuellen Skalierung)

| Messgröße | Min | Max | Auffälliger Einzelstunden-Sprung | Auffälliger Rohwertsprung | Auffällige Spannweite innerhalb einer Stunde |
|---|---:|---:|---:|---:|---:|
| Hausleistung | 0 W | 30.000 W | 9.500 W | 9.500 W | 30.000 W |
| PV-Leistung | 0 W | 40.000 W | 18.000 W | 15.000 W | 40.000 W |
| Außentemperatur | −55 °C | 65 °C | 12 °C | 9 °C | 20 °C |
| Warmwasser Ist | 10 °C | 90 °C | 14 °C | 8 °C | 18 °C |
| Warmwasser Soll | 10 °C | 90 °C | 18 °C | 8 °C | 12 °C |
| Vorlauf / Rücklauf | 0 °C | 95 °C | 20 °C | 12 °C | 27 °C |
| Ladezustand BYD / EcoFlow | 0 % | 100 % | 75 %-Pkt. | 35 %-Pkt. | 101 %-Pkt. |
| Batterie-Leistung BYD / EcoFlow | −20.000 W | 20.000 W | 16.000 W | 14.000 W | 40.001 W |

Die Grenzen sind absichtlich großzügig. Die absolute physikalische Grenze ist ein **harte Plausibilitätsgrenze**, kein Sollwert. Große Lastwechsel, z. B. Wärmepumpe, Auto oder echte PV-Änderungen, werden nicht aufgrund eines Sprungs allein endgültig ausgeschlossen, sondern vorab über archivierte Rohdaten geprüft. Änderbare Ausnahmen sind in der Instanzkonfiguration unter **Optionale Grenzwerte pro Messgröße** möglich. Zahlenwerte beziehen sich auf die **realen Einheiten**, nicht auf unskalierte KNX-Rohwerte.

## Begrenzung für SymBox 4 GB

Standardmäßig höchstens **16 nachprüfende Stunden** pro Analyseschritt. Für jede dieser Stunden werden nur die Rohdaten der einzelnen Stunde (plus ein letzter Vorgängerwert) abgefragt. Symcon begrenzt eine Rohdatenabfrage auf 10.000 Datensätze; wird diese Grenze erreicht, gilt die Stunde als unsicher und wird verworfen. Jeder Analyseschritt behält den konfigurierten 14-Tage-Abschnitt bei. Die Beispiele verworfener Stunden werden auf 20 begrenzt.

## Konfiguration

- **Plausibilitätsprüfung aktivieren:** Standard AN.
- **Verdächtige Stunden aus Rohdaten neu berechnen:** Standard AN. Falls AUS, werden verdächtige Stunden vollständig verworfen.
- **Maximal geprüfte Rohdaten-Stunden je Schritt:** Standard 16 (1–60); weitere verdächtige Stunden werden **nicht** ungeprüft übernommen.
- **Mindestanteil gültiger Rohdaten:** Standard 80 % (50–100 %).
- **Optionale Grenzwerte pro Messgröße:** Rolle, Minimum/Maximum, Stundensprung, Rohwertsprung und Stundenspannweite. Sprung-/Spannweitenschwelle `0` schaltet die jeweilige Zusatzprüfung ab; Minimum/Maximum bleiben aktiv.

**Pflicht:** Nach dem Update oder Änderung der Filterparameter „Analyse zurücksetzen“ und anschließend neu analysieren. Der Fingerabdruck des Modells blockiert das stillschweigende Mischen verschieden berechneter Statistiken.

## Diagnose

- `quality.suspiciousHours`: Anzahl als verdächtig eingestufter Aggregate.
- `quality.correctedHours`: Stunden, deren Mittelwert anhand geprüfter Rohwerte korrigiert wurde.
- `quality.rejectedHours`: Stunden, die für eine bestimmte Quellen-ID verworfen wurden. Eine alternative Quelle kann die Lücke füllen.
- `quality.rejectedRawSamples`: Anzahl erkannter unplausibler **Rohwert-Einträge** in geprüften Stunden.
- `quality.rawChecks`, `quality.rawCheckCapHits`: Prüfaufwand und erreichte Ressourcenbegrenzung.
- `quality.reasons`, `quality.rejectedExamples`: Ursachen und maximal 20 Beispiele (Quelle, Stunde, ursprüngliches Mittel).

Mit der neuen Schaltfläche **„Plausibilitätsbericht anzeigen“** wird nur diese kompakte Diagnose geladen. Alternativ: `SEA_GetQualityReport($analyzerInstanceID)`.

## Bekannte Grenzen

- **Keine Garantie, jeden Fehler zu finden:** Ein einzelner zwar falscher, aber noch plausibel wirkender Wert kann bei reinem Stundenaggregat unerkannt bleiben. Eine flächendeckende Rohdaten-Prüfung aller historischen Werte wäre auf der SymBox deutlich teurer. Für auffällige Messgrößen kann später eine eigene tiefergehende Plausibilitätsstufe ergänzt werden.
- Ein über längere Zeit falscher, aber innerhalb der plausiblen Grenzwerte liegender Sensor kann ebenfalls unentdeckt bleiben. Dafür ist später eine quellenübergreifende Konsistenzprüfung vorgesehen.
- Die Rekonstruktion nutzt Zeitgewichte; die Größe des ursprünglichen aggregierten Stundenmittelwerts kann wegen Erhebungs- und Verdichtungsdetails von einem aus Rohdaten rekonstruierten Mittelwert abweichen. Eine Korrektur heißt nicht automatisch, dass der gesamte Zeitraum ungültig war.
- Die Variante verarbeitet **Standardvariablen**. Ein kWh-Zählerstand muss in einem separaten, passenden Berechnungsweg behandelt werden.

## Tests

```sh
php -l EnergyAnalyzer/module.php
php -l EnergyAnalyzer/libs/Plausibility.php
php -d zend.assertions=1 -d assert.exception=1 tests/plausibility_filter.php
php -d zend.assertions=1 -d assert.exception=1 tests/multiple_archive_sources.php
```

Getestet sind Einzelspitzen, Rohwert-Ausreißer, reale anhaltende Lastspitzen, Fallback zur historischen Zweit-ID, Ressourcenlimit und notwendiger Reset nach Regeländerung. **Echttest mit Symcon 9.1 und dem konkreten Datenbestand steht noch aus.**
