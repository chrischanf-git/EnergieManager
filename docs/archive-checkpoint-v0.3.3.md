# EnergyAnalyzer 0.3.3 – Fix fuer verschwindenden Archivfortschritt

## Ursache

Bis 0.3.2 speicherte der EnergyAnalyzer die immer groesseren statistischen
Zustandsdaten, das Profil und das Trainingsmodell gleichzeitig als grosse,
unkomprimierte JSON-Strings mit `SetBuffer()`.

Symcon begrenzt diese Puffer. Wird ein Puffer abgeschnitten, laesst sich der
JSON-Inhalt nicht mehr decodieren. Bis 0.3.2 interpretierte `ProcessNext()` den
kaputten Datensatz als fehlenden Zustand und startete eine neue Analyse mit
0 Prozent. Die gleiche Auswirkung war nach einem Symcon-Neustart moeglich,
weil Modulpuffer nicht dauerhaft gespeichert werden.

Dokumentation: https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/module/setbuffer/

## Umsetzung

- `State`, `Profile` und `ForecastModel` werden als **zlib-komprimierte, base64-kodierte** Daten mit Kennung `SEMZ1:` gespeichert. Sicheres Oberlimit: **192 KiB je Datenblock**; Grenzwerte werden VOR dem Schreiben geprueft.
- Zusaetzlich wird der Analyse-Zwischenstand in der **verborgenen, persistenten** Modul-Statusvariable `ArchiveCheckpoint` abgelegt. Das ist nur ein aggregiertes Modell, keine Kopie historischer Rohdaten.
- Nach einem Symcon-Dienstneustart kann `GetForecastModel()` die letzte abgeschlossene Portion erneut aus diesem Zwischenstand herstellen. Auch Verlaufsdiagramme werden ohne erneutes Archivlesen aus dem Zwischenstand rekonstruiert.
- Ein bereits vorhandener *gueltiger* unkomprimierter v0.3.2-Zustand wird beim naechsten Analyseschritt automatisch uebernommen.
- Ein bereits abgeschnittener oder verlorener Altzustand wird **nicht stillschweigend** als neue Analyse behandelt: Stattdessen erscheint `analysis_state_unreadable` mit konkreter Fehlermeldung. Ist die alte Historie nicht wiederherstellbar, muss die allgemeine Analyse **einmal bewusst zurueckgesetzt** werden. Originaldaten im Symcon-Archiv bleiben unberuehrt.
- Neue Funktion in der EnergyAnalyzer-Instanz und unter **Werkzeuge**: `SEA_GetArchiveStorageDiagnostics($id)` mit Pufferbelegung, Checkpoint-Groesse und echtem Fortschritt.

## Nach dem Update

1. Repository v0.3.3 hochladen und Modulbibliothek aktualisieren.
2. **Keine Analyse zuruecksetzen!** Im EnergyAnalyzer zuerst **Werkzeuge -> Archiv-Fortschritt pruefen** ausfuehren.
3. Wenn `status: ok`: Verarbeitung mit **Naechsten Archivabschnitt analysieren** fortsetzen. Bereits gueltige v0.3.2-Zwischenstaende werden uebernommen.
4. Wenn `status` einen Fehler meldet: Diagnose speichern. Nur wenn der alte JSON-Zwischenstand unrettbar ist, die **allgemeine Archiv-Analyse** bewusst zuruecksetzen und einmalig neu aufbauen. Wetter-Verknuepfung und Waschgeraete-Analyse sind separat.
5. Nach Fortschritt bis zur Gegenwart `SEM_GetForecast()` im Simulationsbetrieb testen.

## Weitere Befunde aus der gemeldeten Diagnose

- `modelAgeDays: 414` bedeutet, dass nur bis circa 414 Tage vor dem Diagnosezeitpunkt analysiert wurde. Der EnergyManager verwendet ein so altes Modell nicht (`analyzer_history_outdated`). Die Behebung des Fortschritt-Speicherfehlers ermoeglicht die Fortsetzung; sie schaltet das Lernmodell nicht ohne eine zeitnahe Historie frei.
- `pairedWallboxHours: 0` ist ein **separates Problem**: Der Hausmessmodus 2 (Haus inklusive Wallbox) verlangt tatsaechliche, archivierte Wallbox-Istleistungen in zeitgleichen Stunden. Im EnergyAnalyzer die Rolle **Wallbox-Ladeleistung** zuordnen und die Archivauswertung anschliessend nach Bedarf neu aufbauen; der Manager meldet jetzt zusaetzlich `wallboxHistoryMissing`, `wallboxCurrentVariableId` und `wallboxArchiveSourceIds`.
- Eine gemeldete Warmwassertemperatur um **10,1 °C** ist bei gleichzeitiger Solltemperatur um 47 °C verdaechtig. Der EnergyManager markiert Werte unter 20 bzw. ueber 90 °C als unplausibel und verwendet sie nicht als Beleg fuer einen unmittelbar bevorstehenden Warmwasser-Aufheizvorgang. Richtige KNX-Variable und Rohwert-Faktor in der Instanzkonfiguration pruefen.
- EcoFlow-Messwerte mit `stale: true` und deaktivierter EcoFlow-Planung bleiben unveraendert. Das Update greift nicht auf Steuerregister zu.

## Ressourcen/Tests

- Alle Archivzugriffe bleiben auf kleine Abschnitte begrenzt. Ein komprimierter Checkpoint wird nur nach einer erfolgreichen Portion aktualisiert; die UI liest keine Roharchive.
- 3-Jahres-Simulation mit **15 Archivrollen und 79 Analyseschritten**, inklusive simulierter 512-KiB-Puffergrenze und 32-MiB-PHP-Speicherlimit.
- Neustart simuliert: alle fluechtigen Puffer verloren, Checkpoint bleibt und Analyse laeuft weiter.
- Korrupter Alt-Puffer simuliert: explizite Fehlermeldung statt stummem Fortschritts-Reset.
- Tests sind Offline-Simulationen. Der Praxistest unter Symcon 9.1 auf der SymBox steht noch aus.
