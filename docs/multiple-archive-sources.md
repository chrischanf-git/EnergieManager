# EnergyAnalyzer 0.2.2 – Mehrere Archivvariablen je Messgröße

## Warum?

Bei einem Umbau oder einer neuen KNX-/Kostal-/Wetter-Instanz kann eine neue Symcon-Variable dieselbe physikalische Messgröße erfassen wie eine vorherige Variable. Eine mehrjährige Analyse soll beide Aufzeichnungszeiträume einbeziehen, ohne die Werte additiv zu verknüpfen.

## Konfiguration

Die bisherige Auswahl unter `…Variable` bleibt **bevorzugte Quelle** (Priorität 100); ihre Skalierung unter `…Scale` bleibt ebenfalls erhalten. Im neuen Feld **Weitere Archivvariablen je Messgröße** können zusätzliche IDs eingetragen werden.

| Feld | Bedeutung |
|---|---|
| Messgröße | Identische physikalische Messgröße, beispielsweise `HousePower` (Hausleistung) |
| Historische Variable | Alte oder weitere Variable im Symcon-Archiv; die ID wird über SelectVariable gewählt |
| Faktor | **Je ID**, z. B. `1,0` für Rohwerte in °C, `0,1` für manche KNX-Rohwerte, `1000` für kW → W |
| Priorität | Größere Zahl gewinnt bei überlappenden Archivstunden; Hauptvariable hat `100`, zusätzliche Variable standardmäßig `50` |
| Ab | Optional: Datum ab dem die Quelle genutzt werden soll, `YYYY-MM-DD` |
| Bis | Optional: letztes **einschließlich** gültiges Datum, `YYYY-MM-DD` |

Beispiel: Aktuelle Hausverbrauchsvariable `25505`; frühere Hausverbrauchsvariable mit **tatsächlich geprüfter** ID zusätzlich eintragen. Sind die Zeiträume nicht genau bekannt, Datumsfelder leer lassen – das Modul verwendet dann die vorhandenen Archivstunden. Bei Bedarf alte ID mit **Bis** begrenzen.

**Hinweis:** Die aktuelle Variable für Hausverbrauch `25505` beginnt laut letzter Diagnose erst am 25.01.2024. Eine ältere historische Hausverbrauchsvariable könnte die Lücke ab Dezember 2023 schließen, sofern sie im Archiv vorhanden ist. Die alte ID muss ermittelt und kontrolliert werden. Es werden **keine Werte erfunden**.

## Verknüpfungsregeln

- **Eine Messgröße, eine Stunde, ein Wert.** Es werden **keine** zwei gleichartigen Quellen addiert oder gemittelt.
- Zunächst gewinnt die **höhere Priorität**, bei Gleichstand die Quelle mit neuerem Archivbeginn; dann die höhere Variablen-ID als deterministischer Tie-Breaker.
- Bei fehlenden Daten in der bevorzugten Quelle wird die andere vorhandene Quelle genutzt (Fallback).
- Fehlt in allen Quellen ein Stundenwert, wird keine künstliche Null erzeugt.
- Zeitfenster `Ab`/`Bis` begrenzen je Quelle, unabhängig vom bloßen Existieren historischer Daten.
- Unterschiedliche Einheiten können pro ID normiert werden. Bei einem geänderten **Messpunktumfang** (beispielsweise Hausverbrauch mit/ohne Wallbox) darf man historische Daten nicht blind zusammenführen: erst Messpunktabgrenzung prüfen.
- Temperatur-Sollwerte werden als **separate** Messgrößen geführt. Ein Sollwert wird nicht als Istwert hinzugefügt.
- Die zwei EcoFlow Stream 5000 AC sind **eine** EcoFlow-Gesamtgruppe; ihre gemeinsame Leistung darf nicht nochmals als zwei Einzelquellen hinzuaddiert werden.

## Diagnose

- **Archivquellen prüfen**: `sources.<Rolle>.selectedVariables` zeigt sämtliche zugeordneten IDs mit Archivbeginn, Archivende, Faktor und Benutzungsstatus.
- **Alternative Archiv-IDs für ALLE Messgrößen finden**: auch für bereits versorgte Rollen mögliche alte IDs suchen; Vorschläge müssen manuell geprüft werden.
- **Nächsten Archivabschnitt analysieren** zeigt jetzt `sourceSamples` (wirklich gewählte Stunden pro ID), `overlapsDiscarded` (nicht doppelt gezählte Stunden) und `additionalSourceSamples`.
- Die Analyse bearbeitet weiterhin nur den konfigurierten Abschnitt (beispielsweise 14 Tage) pro Durchlauf; es ist **keine komplette Mehrjahres-Datenladung im RAM** erforderlich.

## Update von 0.2.1 auf 0.2.2

1. Repositorydateien austauschen und Symcon-Modulbibliothek aktualisieren; die bestehenden Einzelvariablen bleiben erhalten.
2. In **EnergyAnalyzer** zusätzliche historische Variablen auswählen und ihre Einheiten prüfen.
3. `Archivquellen prüfen` ausführen und die Zeitabdeckung aller IDs kontrollieren.
4. **Analyse zurücksetzen** (nur Profile/Statistiken, **nicht** das Archiv).
5. `Nächsten Archivabschnitt analysieren` ausführen und `sourceSamples` prüfen. Erst danach automatische Fortsetzung aktivieren.

`EnergyManager` und die Schnittstelle `SEM_GetForecast()` bleiben unverändert. Dieses Release verbessert zunächst die **historische Erfassung und Zusammenführung**, kein neues Wetter-/Wärmepumpenmodell.
