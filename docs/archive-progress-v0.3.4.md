# EnergyAnalyzer 0.3.4: archivierter Fortschritt + verteilte Checkpoints

## Warum sich die Analyse bei ~82 % aufhaengte

Auch das komprimierte, persistente Zwischenstands-JSON der Version 0.3.3 wurde
mit wachsender Zahl historischer Stunden zu gross (Sicherheitslimit je
Analyseblock: 192 KiB). Das Archiv ist dabei nicht defekt: Die Rohdaten bleiben
in Symcon; nur die Speicherung des aufsummierten Lernmodells wurde begrenzt.

## Zwei unterschiedliche Datenarten

### Kleine Fortschrittsvariablen (optional automatisch archiviert)

- `ArchiveProgressTs` (Integer): Letzte **vollstaendig analysierte** Unix-Sekunde.
- `ArchiveProgressPercent` (Float): Fortschritt in Prozent (0..100).
- `ArchiveProgressChunks` (Integer): Zahl der erfolgreich abgeschlossenen Schritte.

Die neue Instanzeinstellung `ArchiveProgressLogging` ist standardmaessig aktiv.
Der Analyzer aktiviert ausschliesslich fuer diese eigenen drei Variablen die
Archiv-Aufzeichnung. Die Einstellungen anderer Archivvariablen werden nicht
veraendert. Ein Logeintrag entsteht erst bei einer Wertaenderung und kann
asynchron gespeichert werden; er ist nicht als transaktionaler Checkpoint
geeignet. Der letzte Archivwert ist in der Diagnose sichtbar.

### Vollstaendiger, wiederaufnehmbarer Analysezustand

Fortschritt in Prozent oder Datum reicht **nicht** zum Wiederherstellen der
statistischen Summen, Streuungen und Zuordnungen je Messgroesse. Der
vollstaendige Checkpoint liegt deshalb ab 0.3.4 in **20 kleinen, unabhaengigen
persistenten Attributen** pro A/B-Bank (Meta, je 15 Archivrollen, Korrelationen,
Temperaturmodell, Qualitaet, Quell-IDs). Die einzelnen Teile sind komprimiert
und haben eine Obergrenze von 64 KiB. Ein kleines Manifest enthaelt
Pruefsummen; die neue Bank wird erst nach vollstaendiger Speicherung aktiviert.
Die vorangegangene Bank bleibt als Sicherung erhalten.

- Kein monolithischer Statistik-Puffer mehr; die bisherigen drei grossen
  `SetBuffer()`-Caches werden nach erfolgreichem Commit geleert.
- Archivdaten werden nicht als Rohdaten dupliziert.
- Fuer Anzeige und `SEA_GetForecastModel()` wird das Modell aus dem
  verifizierten Checkpoint **bei Bedarf** wieder berechnet, ohne Archivzugriff.
- Wenn ein Teil der neuen Bank kaputt ist, wird der vorherige vollstaendige
  Checkpoint versucht. Ein reiner Zeitstempel dient NICHT als Abkuerzung.
- Durch eine Semaphore wird eine parallele Doppelanalyse derselben Instanz
  verhindert (z. B. Timer und manueller Aufruf).

## Update von 0.3.3 bei 82 %

1. **Nicht** die Analyse zuruecksetzen und die bestehende Instanz behalten.
2. GitHub-Repository mit 0.3.4 aktualisieren, Symcon-Bibliothek aktualisieren.
3. Unter EnergyAnalyzer / Werkzeuge: **Archiv-Zwischenspeicher pruefen**.
   Wenn `status` = `ok`, kann `storageMode` zunaechst noch
   `legacy_checkpoint_before_migration` sein. `progress.percent` sollte den
   zuletzt bestaetigten Wert (z. B. ~82 %) enthalten.
4. **Naechsten Archivabschnitt analysieren** genau einmal ausfuehren.
   Der vorhandene Checkpoint wird eingelesen und in die A/B-Teilmodelle
   uebertragen; `storageMode` soll danach
   `sharded_persistent_attributes` melden.
5. Einmal die Kachel neu oeffnen bzw. die Diagnose erneut abfragen und prüfen,
   dass Fortschritt und Datensatzanzahl konsistent bleiben. Erst danach die
   automatische Fortsetzung einschalten.

Falls die Diagnose den bisherigen Checkpoint bereits als beschaedigt meldet,
kann ein ausschliesslich archivierter Prozentwert keine fehlenden Summen
rekonstruieren. Nicht unbemerkt bei 82 % weitermachen: Die Analyse muss dann
neu berechnet werden. Die Originaldaten bleiben dabei immer unveraendert.

## Neue Diagnosefelder

Die bisherige Funktion `SEA_GetArchiveStorageDiagnostics($id)` liefert
weiterhin `status`, `progress`, `buffers`, `checkpointPersisted` und jetzt
zusaetzlich:

- `storageMode`: Alter oder neuer Checkpoint-Speicher.
- `checkpointTotalBytes`: Groesse aller aktiven Checkpoint-Teile.
- `checkpointPartsBytes`: Groessen je Teilmodell.
- `archivedProgress`: aktuelle Zaehlervariablen, Logging-Status und
  bei verfuegbaren Eintraegen der letzte **tatsaechlich archivierte** Wert.

## Auswirkungen

- Keine Aenderung an `SEA_GetForecastModel()`, `SEM_GetForecast()` oder
  dem Forecast-JSON-Schema v1.
- Keine Wandlung oder Loeschung der urspruenglichen Symcon-Archivwerte.
- BYD, EcoFlow, PVWetter und SmartCharge werden weiter ausschliesslich gelesen;
  keine Geraetesteuerung.
- Bei einer Aenderung der Datenquellen/Skalierung bleibt ein bewusster
  Neustart der Modellauswertung erforderlich; die neuen Checkpoints aendern
  diese Sicherheitsregel nicht.
- Getestet ueber CLI-Tests mit synthetischen Modellen >192 KiB,
  A/B-Bank, Neustart, Korruption, unterbrochenem Commit und
  Migration eines Alt-Checkpoints. Kein realer SymBox-Integrationstest.
