# Dashboard 0.3.1 – Bedienaktionen und automatische Aktualisierung

Diese Version behebt den HTML-SDK-Kommunikationspfad der Visualisierung und verbessert die Fehlersuche. **Die Energieregelung und das Schema von `SEM_GetForecast()` werden nicht geändert.** Vorhandene Instanzen, Archivprofile und Konfigurationen bleiben bestehen.

## Bedienung nach dem Update

1. Repository-Inhalt ersetzen, in Symcon die Modulbibliothek aktualisieren und die vorhandenen Kacheln neu öffnen.
2. In **EnergyManager** oder **EnergyAnalyzer** die Ansicht **Werkzeuge** öffnen und zunächst **Verbindung testen** betätigen.
3. Unter Werkzeuge die bisherigen Aktionen verwenden. Antworten und Diagnosen werden im unteren Antwortbereich angezeigt.
4. Unter **Einstellungen** Felder ändern und ausdrücklich **Änderungen übernehmen**; manuelles **Aktualisieren** lädt auch das vollständige Konfigurationsformular neu. Eine automatische Datenaktualisierung überschreibt keine ungespeicherten Eingaben.

## Datenaktualisierung

- **EnergyManager:** Bei sichtbarer Kachel alle 15 Sekunden eine *lesende, schlanke* Aktualisierung der Momentanwerte und des gespeicherten Prognoseergebnisses.
- **EnergyAnalyzer:** Bei sichtbarer Kachel alle 60 Sekunden aktualisierte, bereits berechnete Archiv- und Geräteprofile.
- Im Hintergrund oder bei einer noch laufenden Anfrage wird das automatische Polling ausgesetzt. Nach erneutem Sichtbarwerden erfolgt eine Aktualisierung.
- Die Prognose selbst wird weiterhin ausschließlich über den bisherigen Symcon-Timer (`UpdateMinutes`, Standard 15 Minuten) oder die ausdrückliche Aktion **Prognose berechnen** erstellt.
- Während einer aus der Instanzkonfiguration gestarteten Prognose-/Analyseaktion werden offene Kacheln zusätzlich durch ein HTML-SDK-`UpdateVisualizationValue`-Ereignis benachrichtigt.
- **Keine** vollständigen Archivabfragen durch das Polling. Der Analyzer verarbeitet Archivdaten weiterhin nur bei seinen bisher vorgesehenen Analyseaktionen und Timern.

## HTML-SDK-Nachrichten

Der globale JavaScript-Einstiegspunkt ist jetzt `handleMessage(message)` gemäß Symcon HTML-SDK. Jeder an den Server gesendete Bedienaufruf verwendet `requestAction('SEM_Dashboard', JSON.stringify(...))` und eine eindeutige `requestId`. Der Server ruft `RequestAction()` auf und antwortet über `UpdateVisualizationValue()` mit einem JSON-String. Diese eindeutige Kennung verhindert, dass die Ergebnisse einer gleichzeitigen Suche oder eines Konfigurationsvorgangs in einer anderen geöffneten Visualisierung erscheinen.

Es gibt zwei Antworttypen:

- `overview` für automatische Refreshes und Diagnose-/Analyseaktionen; transportiert **nur** aktuelle Daten und bereits gespeicherte Berechnungsergebnisse.
- `state` für manuelles vollständiges Aktualisieren oder Konfigurationsänderungen; enthält auch das Konfigurationsformular.

Backend-Fehler werden mit Klartext, Ausnahmeklasse, Moduldatei/Zeilennummer und betroffener Aktion zurückgemeldet. Bei fehlender Antwort zeigt die Kachel nach einem Zeitlimit einen technischen Hinweis, anstatt dauerhaft „Wird ausgeführt“ zu melden.

## Falls weiterhin „Fehler“ erscheint

1. Die Kachel aktualisieren und unter **Werkzeuge → Verbindung testen** starten.
2. Die vollständige Fehlermeldung unterhalb der Schaltflächen ausklappen.
3. Wenn der HTML-SDK-Kanal gar keine Rückmeldung liefert, die **Instanzkonfiguration** öffnen und **„HTML-SDK-Dashboard: letzten Fehler anzeigen“** betätigen.
4. Im Debugfenster der betreffenden Modulinstanz nach **Dashboard-Fehler**, **Dashboard-Transport** oder **Dashboard-Aktualisierung** suchen.
5. Den Fehlermeldungstext sowie den jeweiligen Modulnamen hier mitteilen. Keine sensiblen Zugangs- oder API-Daten übermitteln.

## Verifikation und Grenzen

Offline-Prüfung: `php -l` für alle PHP-Dateien, `node --check` für JavaScript und bestehende PHP-Funktionstests mit aktivierten Assertions. Der neue Test `tests/dashboard_transport.php` prüft beide Modulinstanzen, die `requestId`-Zuordnung, schlanke Aktualisierung, vollständiges Formular und konkret sichtbare Fehlermeldungen.

Die reale Interaktion mit dem IP-Symcon-9.1-Frontend kann hier nicht geprüft werden. Der ursprüngliche visuelle Fehler hat daher **keine nachgewiesene Einzelursache**; die Transport- und Fehlerbehandlung wurde vorsorglich deutlich robuster gemacht. SmartCharge bleibt im Simulationsbetrieb, bis die Stundenbilanz freigegeben ist.
