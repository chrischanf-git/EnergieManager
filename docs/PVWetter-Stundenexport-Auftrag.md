# Auftrag fuer den separaten Chat / GitHub-Projekt SymconPVWetter

Das Modul SymconEnergyManager verwendet bereits eine lesende Stunden-Wettervariable. Bitte in **SymconPVWetter** eine **zusaetzliche**, stabile, separat nutzbare Stundenprognose fuer den Energiemanager exportieren. Die bestehenden PV-JSON- und KNX-H01-H24-Ausgaben unveraendert lassen, damit SmartCharge und andere Nutzer kompatibel bleiben. Keine zusaetzlichen Downloads erzwingen: Vorhandene ICON-D2-/DWD-MOSMIX-/ECMWF-Daten wiederverwenden.

## Benötigte Symcon-Variablen

- String, Ident `DWD_SEM_WEATHER_HOURLY_JSON`: JSON mit **mindestens 24 aufeinanderfolgenden vollen Zukunftsstunden, ideal 48** (Zeitbezug anhand Unix-Timestamps).
- Optional Boolean, Ident `DWD_SEM_WEATHER_HOURLY_VALID`: Statusanzeige. Die alleinige Existenz dieser Bool-Variable reicht nicht; im JSON selbst sind `valid`, `generated_at` und `valid_until` enthalten.
- Variablen in der bestehenden PVWetter-Instanz; keine neue Modulinstanz notwendig.

## Gewuenschtes JSON-Format (vertraglich)

```json
{
  "schemaVersion": 1,
  "source": "SymconPVWetter",
  "timezone": "Europe/Berlin",
  "generated_at": 1796634000,
  "valid_until": 1796641200,
  "valid": true,
  "hours": [
    {
      "start_ts": 1796637600,
      "end_ts": 1796641200,
      "tempC": -1.8,
      "valid": true,
      "source": "DWD-MOSMIX"
    },
    {
      "start_ts": 1796641200,
      "end_ts": 1796644800,
      "tempC": -2.1,
      "valid": true,
      "source": "DWD-MOSMIX"
    }
  ]
}
```

Das Beispiel zeigt zwei Stunden; die reale Ausgabe soll 24-48 Stunden liefern. `start_ts` und `end_ts` sind Unix-Sekunden, **jede volle Stunde dauert 3600 Sekunden**. Die lokalen Uhrzeiten duerfen optional als Anzeige-Zeichenketten enthalten sein; sie bestimmen nicht die Zeitachsen. Die Zeitumstellung muss korrekt ueber Unix-Sekunden funktionieren. `tempC` muss eine numerische **Aussentemperatur in Grad Celsius** sein (kein Zehntelgrad, kein Text mit Einheit). Bei fehlendem Mess-/Prognosewert `valid:false`, `tempC:null`; niemals automatisch `0` oder die aktuelle Temperatur fuer alle Zukunftsstunden verwenden.

Optionale Zusatzfelder pro Stunde: `windMps`, `cloudCoverPct`, `precipitationMm`, `globalRadiationWm2` sowie `quality` (z.B. `ok`, `estimated`, `unavailable`). Diese Informationen erleichtern spaeter die Prognose von Heiz- und Warmwasserbedarf, sind fuer das erste Parsing aber nicht Pflicht.

## Update und Zuverlaessigkeit

- Nach erfolgreichen Wetterdaten-Updates automatisch aktualisieren, ohne eigene zweite Abfrage der Wetterdienste.
- Einzelne Stunden bei fehlenden Werten mit `valid:false` kennzeichnen. Globales `valid:false`, wenn die Stundenprognose insgesamt nicht belastbar ist; `valid_until` und `generated_at` korrekt setzen.
- Kein Demo-/Fantasiewetter. Quelle und ggf. verwendetes Modell pro Stunde offenlegen.
- Auf der PVWetter-Konfigurationsseite den Export und dessen Gültigkeit als Diagnose anzeigen.
- Im EnergyManager waehlt man `DWD_SEM_WEATHER_HOURLY_JSON` im Feld **„Wetterprognose als Stunden-JSON“**. Der EnergyManager verarbeitet bereits die Felder `hours`, `start_ts`, `end_ts` und `tempC`.
- Bitte mindestens je einen Test fuer reguläre Stunden, fehlende Stunden, ungueltige Prognosen und Sommer-/Winterzeit-Wechsel hinzufuegen und die Implementierung als aktualisierbares GitHub-Paket bereitstellen.
