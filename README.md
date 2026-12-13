# Symcon EnergyManager / EnergyAnalyzer 0.3.21

**Neue Ergebnisdarstellung:** Die HTML-SDK-Kacheln besitzen eine ruhigere, klar gegliederte Oberfläche. Jede Analyse hat eine eigene Seite, eine kurze Interpretation und gut lesbare Hauptkennzahlen. Der Fortschrittsbalken samt Analysieren-Schaltfläche steht oben. Detaillierte Prüfdaten, zusätzliche Warmwasser-Klassifikationen und die Langtabellen sind einklappbar. Die automatische UI-Aktualisierung und alle vorhandenen Aktionen bleiben erhalten.

**PV-Reststunde nicht mehr grundlos unvollständig:** Der EnergyManager merkt sich die **gültigen vollständigen Stundenwerte aus SymconPVWetter** über einen Neustart hinweg. Eine Stunde, die zuvor in der Zukunft lag und jetzt die angebrochene Stunde ist, kann dadurch wiederverwendet werden. Optional sichert ein leichtgewichtiger Timer die tatsächliche PV-Leistung alle **2 Minuten** (1 bis 10 Min. einstellbar). Frische Messwerte begrenzen den gespeicherten Wert nach unten. Fehlt eine frühere Prognose, wird die aktuelle PV-Leistung mit deutlichem Abschlag ausschließlich für **den noch bevorstehenden Teil** der Stunde hochgerechnet. **Bereits erzeugte Energie zählt nicht noch einmal zum verfügbaren Budget.**

Die Konfiguration bleibt erhalten. Das neue Attribut `PvCurrentHourHistory` enthält nur eine begrenzte Menge historischer Live-Messpunkte und gespeicherter Prognosestunden; das Modul erfordert keine zusätzliche Archivabfrage. Das neue Variablen-Ident `PvCurrentHourEstimate` und die Diagnose `SEM_GetDiagnostics()` → `pvCurrentHour` zeigen die Schätzmethode, zugrunde liegende Istleistung, frühere Prognose und erwartete Reststundenenergie. Die SmartCharge-v1-Struktur bleibt rückwärtskompatibel; im Prognose-Slot wird die optionale Quelle `pvForecastMethod` ergänzt.

**Wichtig zur Gültigkeit:** Wenn die bisherigen vollständigen Stunden zulässig sind und die **einzige** Lücke die angebrochene Stunde war, kann `status` jetzt `ok` statt `partial` sein. Es handelt sich weiterhin um eine **konservative Schätzung**, keine garantierte PV-Leistung. Bei tatsächlich fehlenden, ungültigen oder veralteten Quellen bleiben die bisherigen Sicherheitsregeln und gegebenenfalls `partial`/`unavailable` erhalten. Kein Gerät wird vom EnergyManager geschaltet.

**Update ohne Datenverlust:** GitHub-Dateien aktualisieren, Modulbibliothek aktualisieren; vorhandene Instanzen und alle Analyse-Checkpoints behalten. Im EnergyManager `PvCurrentVariable` (für diese Anlage **26684**) und `PvCurrentScale = 1` kontrollieren; neue Erfassung alle 2 Minuten aktivieren. Dann **Prognose neu berechnen**. `SEM_GetDiagnostics()` zeigt `pvCurrentHour.status`, `method`, `remainingAverageW` und `forecastCoverage`. Direkt nach dem Update steht noch kein früherer Stunden-Forecast im Cache; bei fehlender frischer PV-Messung kann der erste begonnene Stundenabschnitt daher weiterhin unbedeckt bleiben. Spätestens nach einer vollständigen Stundenverschiebung liegt bei gültiger PVWetter-Ausgabe ein zurückliegender Forecast vor.

Technische Details und Testfälle: [`docs/v0.3.21-ui-and-current-pv-hour.md`](docs/v0.3.21-ui-and-current-pv-hour.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.20

**Neu: Der Heizungs-Stundenkontext lernt wie das Hausverbrauchsmodell dauerhaft weiter.** Bisher blieb der eigenständige Heizungs- und Warmwasser-Kontext nach Abschluss bei 100 % und einem festen `targetEnd` stehen. Version 0.3.20 hängt alle **120 Minuten** (einstellbar) maximal **24 neue, vollständig archivierte Stunden** an den bestehenden statistischen A/B-Zwischenstand an; mit **120 Minuten Sicherheitsabstand** und Datenfreigabe erst, wenn sowohl Hausverbrauch als auch Außentemperatur im Archiv vorhanden sind. Das über 17.000 Stunden umfassende historische Modell, die Heiz-/Ruhegruppen und Warmwasserindikatoren bleiben erhalten; keine erneute mehrjährige Analyse und keine doppelte Anrechnung.

In der EnergyAnalyzer-Kachel **Heizkontext** werden jetzt **letzter Archivstand, letzte automatische Prüfung und Prüfstatus** angezeigt. Der vorhandene Knopf am Fortschrittsbalken kann nach 100 % neue Stunden übernehmen. In der Instanzkonfiguration findet sich ein eigener aktivierter Timer **„Fertigen Heizungs-Stundenkontext dauerhaft automatisch nachlernen“** sowie ein manueller Knopf „Heizungs-Stundenkontext jetzt nachlernen“ und die neue Diagnose `SEA_GetThermalLearningRefreshStatus(31376)`.

**Update ohne Reset**: ZIP-Inhalt im Repository aktualisieren, Modulbibliothek aktualisieren, Einstellung unter Heizungs-Kontext prüfen und einmal manuell nachlernen. Der Balken bleibt normalerweise bei 100 %, der Zeitpunkt `processedUntil` wandert weiter. Das Hausverbrauchsmodell, die getrennte 5-Minuten-Heizzyklusanalyse und der SmartCharge-JSON-Vertrag sind unverändert; keine Gerätesteuerung.

Technik und Testnachweise: [`docs/v0.3.20-continuous-heating-context.md`](docs/v0.3.20-continuous-heating-context.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.19

**Neu: Das fertige Hausverbrauchs-Lernmodell lernt laufend weiter.** Bis 0.3.18 blieb das Archiv-Enddatum nach Erreichen von 100 % eingefroren; der Status `ready` bedeutete nur, dass die damalige Analyse vollständig war. Ab 0.3.19 prüft ein eigener Timer auf neue, **vollständig archivierte** Hausleistungsstunden und erweitert das vorhandene Lernmodell ohne Neustart. Standard: alle **120 Minuten**, **120 Minuten Sicherheitsabstand**, höchstens **24 Stunden** pro Durchlauf (bei Rückstand über mehrere Durchläufe). Neue Statistik wird im bewährten dauerhaften A/B-Checkpoint gesichert; keine doppelt gelernten Stunden. Letzter Datenstand und letzter Nachlern-Check stehen separat in der Visualisierung und den Diagnosevariablen.

**Installation:** Repository/Modulbibliothek aktualisieren; vorhandene EnergyAnalyzer-Instanz und **alle Analysen behalten, nichts zurücksetzen**. In der Analyzer-Konfiguration **„Fertiges Hausverbrauchsmodell dauerhaft automatisch nachlernen“** (standardmäßig EIN) kontrollieren. Für die ca. sechs Tage seit dem letzten Scan am 07.12.2026 kann „Hausmodell jetzt nachlernen“ mehrfach einen je 24 Stunden großen Abschnitt aufholen; weitere Abschnitte erledigt der Timer. Wenn neue Hausarchivwerte fehlen, wird der Fortschritt ausdrücklich **nicht** erhöht. Die anderen Heiz-, Wetter- und Geräteanalysen haben weiterhin eigene Timer.

Details und Testergebnisse: [`docs/v0.3.19-continuous-house-learning.md`](docs/v0.3.19-continuous-house-learning.md). Der SmartCharge-v1-Vertrag bleibt unverändert; keine Gerätsteuerung.

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.18

**Behoben: Rohdatenlimit stoppt 5-Minuten-Heizzyklusanalyse bei ca. 73,6 %.** Die Screenshot-Meldung stammte von der Rohdaten-Archivabfrage (gemeinsames Rohwertbudget / 10.000er-Archivgrenze), nicht vom dauerhaften A/B-Checkpoint. Das Modul reduziert zu große Zeitfenster nun selbstständig in Schritten bis minimal fünf Minuten und speichert nur vollständig verarbeitete Intervalle. Die Kachel zeigt die letzte Fensteranpassung (`rawWindow`) und deren Häufigkeit (`autoReducedRawWindows`). **Kein Reset erforderlich.**

**Neu: PV-Überschuss-Warmwasser von normalen Aufheizungen unterscheiden.** Laut Betreiber wird bei vollem Akku und PV-Überschuss der WW-Sollwert auf **60 °C** erhöht. Neu verarbeitete WW-Verdachtszyklen und echte WW-Ist-Anstiegsereignisse werden anhand des **historisch aufgezeichneten Sollwerts** getrennt in normale Solltemperatur, hohe Sollwertanforderung (>= 58 °C, **PV-Boost angefordert**) und unbekannten Sollwert gezählt. Hohe **Ist**temperatur allein genügt nicht. Keine rückwirkende Rekonstruktion aus alten Summen, ab Update gekennzeichneter Abdeckungsbeginn, unveränderte Algorithmusversion 4 / Checkpoint / SmartCharge-Vertrag.

**Installation:** Repository + Modulbibliothek aktualisieren, vorhandene Analyzer-Instanz behalten, unter Heizzyklen einen weiteren Analyseschritt ausführen. **Weder Hauptanalyse noch 5-Minuten-Analyse zurücksetzen.**

Technische Details: [`docs/v0.3.18-adaptive-raw-and-dhw-pv-boost.md`](docs/v0.3.18-adaptive-raw-and-dhw-pv-boost.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.17

## Warmwasser-Aufheizungen waren bei spärlichen Vorlaufdaten untererfasst

- **Neue unabhängige Gegenprobe `dhwTemperatureEvents`**: erkennt mehrfach belegte echte Warmwasser-**Ist**-Temperaturanstiege aus den Archivzeitstempeln von `HotWaterC`, selbst wenn die Vorlaufkurve wegen zu seltener Rohmessungen keinen 16-K-Anstieg zeigt. Die 5-Minuten-Fortschreibung selbst erzeugt keine neuen Ereignisse. Misst **keine** Verdichterstarts.
- Prüft separat **Stromimpuls, hohen Vorlauf, Hysterese-Bedarf, Rohwertanzahl und Unsicherheit**. In der Visualisierung auf der Seite **Heizzyklen** eine neue Gegenprobe mit den zuletzt gefundenen Ereignissen und Warnung bei deutlich abweichenden Zahlen.
- **Klassifikation korrigiert**: Bei einem späten Vorlauftrigger wird der tatsächliche WW-Ist-Anstieg nun auch aus älteren, echten Rohwerten vor dem Trigger berücksichtigt, statt erst ab der Schwellenüberschreitung zu zählen.
- Die alte Thermik-Klassifikation ändert sich, daher **Algorithmusversion 4**. Um **keine gemischten Alt-/Neu-Statistiken** zu speichern, bitte nach Update **ausschließlich die 5-Minuten-Heiz-/Warmwasserzyklenanalyse bewusst zurücksetzen und neu starten**. Die Hauptanalyse, Heizungs-Stundenkontext, das aktive Hausverbrauchsmodell, Waschprofile und SmartCharge müssen **nicht** zurückgesetzt werden.
- `SEM_GetForecast()` und die Prognosequalität bleiben unverändert; **keine automatische Gerätesteuerung** oder Addition von vermutetem Heizstrom.

Details und Schritt-für-Schritt-Anleitung: [`docs/v0.3.17-dhw-countercheck.md`](docs/v0.3.17-dhw-countercheck.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.16

## Neue unabhängige strombasierte Wärmepumpen-Kandidaten

- **EnergyAnalyzer / Heizzyklen** erkennt zusätzlich eigenständige **elektrische Leistungsimpulse** im um bekannte Verbraucher bereinigten Hausverbrauch. Das funktioniert auch bei lückenhaften Vorlauf-Rohwerten. Nur wenn tatsächlich archivierte Vorlauf- und ggf. Warmwassertemperaturen dazu passen, wird ein Ereignis als *wahrscheinliches* Heizen oder Warmwasser eingeordnet. Sonst bleibt es ein **unbekannter Stromimpuls**; keine vermeintlich gemessenen Verdichterstarts.
- Neue getrennte Ergebnisse `electricalFirst` unter `SEA_GetHeatCyclesProfile(...)` und auf der Heizzyklen-Seite (Kandidaten, mögliche Heiz-/WW-Phasen, unklare Impulse, Belegdichte, Erfassungsbeginn und saisonale Verteilung).
- **Abwärtskompatibel**: Die bestehende 5-Minuten-Zyklenerkennung bleibt erhalten und ihre A/B-Analyse-Checkpoints bleiben lesbar. Stromkandidaten werden erst ab dem **nächsten noch nicht analysierten Zeitraum** erfasst; Teilabdeckung wird ehrlich angegeben. Kein automatischer Reset.
- **EnergyManager / Stundenprognose**: Zusatzdiagnose `forecastCoverage` trennt volle zukünftige Stunden und angebrochene Stunden. Ein nicht abgedeckter aktueller Stundenrest bleibt ungültig und der v1-Gesamtstatus bleibt konservativ `partial`. SmartCharge erhält **kein künstlich freigegebenes PV-Budget** und keine Schemaänderung.
- **Keine neuen Instanzen oder Variablen nötig.** Hauptverbrauchsmodell, Heizkontext, Wasch-/Trocknerprofile und Speicherplanung werden nicht verändert.

Ausführliche Diagnose und Updatehinweise: [`docs/v0.3.16-electrical-first-and-hour-coverage.md`](docs/v0.3.16-electrical-first-and-hour-coverage.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.15

## Behoben: 5-Minuten-Heizzyklusanalyse bleibt bei 74,1 % stehen

- Die gesamte Heizzyklusanalyse wird nicht mehr in einem einzelnen wachsenden
  Attribut (`HeatCycleCheckpointCurrent`) gespeichert. **12 getrennte, persistente
  und komprimierte Komponenten in A/B-Bänken** mit Prüfsummen und atomar
  veröffentlichtem Manifest vermeiden das 192-KiB-Limit des bisherigen Codecs.
- **Automatische Migration ohne Reset**: Vorhandene v0.3.13/0.3.14-Checkpoints
  werden beim nächsten Analyseschritt gelesen und übernommen. Erst nach zwei
  erfolgreich gesicherten A/B-Generationen werden die alten großen Attribute
  freigegeben. Bei Fehlern bleibt der letzte gültige Stand erhalten.
- Neue Aktion **„Heizzyklen: persistente Speicherung prüfen (A/B)“** in
  Instanzkonfiguration und Visualisierung; zeigt Speichermodus, Prüfsummen,
  Teilgrößen und tatsächlichen Fortschritt.
- Die Heizzyklen-Seite weist deutlicher auf schwache elektrische Bestätigung
  von Warmwasserzyklen und fortgeschriebene alte Vorlaufwerte hin.
- **Kein Zurücksetzen** von Heizzyklen, Verbrauchslernmodell, Wärmekontext,
  Waschprofilen oder SmartCharge nötig; keine Änderung von `SEM_GetForecast()`.

**Installationsreihenfolge und Bewertung der 74,1-%-Diagnose:**
[`docs/v0.3.15-heat-cycle-storage.md`](docs/v0.3.15-heat-cycle-storage.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.14

## Neu – Tagesabgleich Heizzyklen mit Betriebsstundenzähler

- **EnergyAnalyzer → Heizzyklen**: neu ausgewertete elektrische Heiz-/Warmwasserphasen werden mit dem **archivierten Betriebsstundenzähler** nach Kalendertag verglichen. Berücksichtigt werden Zählerabdeckung, Sommer-/Winterzeit, unplausible Sprünge, lange Zählerpausen und doppelt zugeordnete elektrische Impulse. Ein Vergleich wird erst ab ausreichender Zahl vergleichbarer Tage angeboten.
- **Mehr Wetter-/Tageszeitstatistik**: elektrisch geschätzte Laufzeit, kWh und Mehrleistung in W je Temperaturgruppe sowie neue kombinierte Temperatur-/Tageszeitgruppen; kennzeichnet unsichere Fremdverbraucherabdeckung und geringe Fallzahlen.
- **Neue Oberfläche**: Die Zähler-Gegenprobe steht auf der Seite **Heizzyklen** direkt unter dem Fortschritt; ausführliche Monats- und Tageswerte sind eingeklappt. Der EnergyManager zeigt im unabhängigen Wärmepumpenausblick eine kurze Zusammenfassung.
- **Schonende Speicherung**: maximal 45 Tages- und 190 Monatsbuckets im persistenten kleinen Checkpoint. Verarbeitete historische Stunden werden beim Update **nicht** zurückgesetzt oder nachträglich erfunden.
- **Unverändert**: abgeschlossene Archiv-/Heizkontextanalyse, Lernmodell, Wallbox-Zeitgrenze, 48h Wetterexport, SmartCharge-Schnittstelle `SEM_GetForecast()` und Simulationsbetrieb. Die Erkenntnisse dienen zunächst ausschließlich als Diagnose und verändern keine Hausprognose.

**Besonders wichtig:** Die Betriebsstundenvariable kann eine andere Bedeutung als reine Verdichterlaufzeit haben. Alle elektrischen Leistungen sind indirekte Schätzungen aus der **Hausgesamtleistung**, nicht aus einem eigenen Wärmepumpenzähler. Bei vollständiger alter 5-Minuten-Analyse kann für einen historischen Rückblick *optional ausschließlich diese Analyse* neu gerechnet werden – nie das aktive Hausverbrauchs-Lernmodell.

Weitere Details: `docs/v0.3.14-runtime-validation.md`.

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.13

## Neu – getrennte Seiten und kompakte Instanzkonfiguration

Die HTML-SDK-Kacheln besitzen jetzt thematische Einzelseiten statt einer einzigen
lange Ergebnisseite. Fortschrittsbalken und passende Analysieren-Schaltflächen
stehen auf den jeweiligen Analyse-Seiten nebeneinander; auch das klassische
Symcon-Konfigurationsformular kombiniert fünf ProgressBars mit Startknöpfen.
Einstellungen lassen sich bereichsweise bearbeiten, ohne vorhandene
Eigenschaftsnamen, Quellenzuordnungen oder Analyse-Checkpoints zu ändern.

Der alte stündliche Heizungs-/Warmwasserkontext bleibt als **Referenz für den
Wärmepumpen-Stundenausblick** erhalten; die neuere 5-Minuten-Zyklenerkennung
übernimmt die detaillierte Ereigniserkennung. Grobe Warmwasser-Zählwerte aus
der Stundenanalyse sind nur noch diagnostisch.

Einordnung und Installationshinweise: `docs/v0.3.13-ui-and-thermal-context.md`.

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.12

**Neu: Heizungs-Wetter-Kontext als eigener 24-Stunden-Ausblick in der EnergyManager-Kachel** – baut auf den bereits abgeschlossenen 17.000+ historischen Hausstunden und der Wärme-Kontextanalyse auf. Vergleicht vorausgesagte Außentemperatur + Tageszeit mit historischen eindeutig klassifizierbaren Heiz-/Ruhe-Stunden und zeigt eine **gesonderte** elektrische Energie-Referenz je bestätigtem Heizereignis (sofern ausreichend 5-Minuten-Zyklen vorhanden). Eine Heizung läuft nicht mit fixer W-Leistung; die prozentuale Klassifikationsquote ist **keine gemessene Einschaltwahrscheinlichkeit**. Die bestehende Prognosequalitätsprüfung führt nun einen **prospektiven Vergleich** des vorher gespeicherten Heizindikators mit den später archivierten Vor-/Rücklauf- und Außentemperaturmitteln durch (Brier-Fehler je 1/6/24h Vorlauf); für die meisten neuen Tage liegen diese Werte zunächst noch nicht vor. Das Projekt nutzt diese Information erstmals für einen stundenweisen Diagnoseausblick, jedoch **noch nicht zum Addieren von Heizstrom** zum bereits wetteradjustierten Hausmodell: Erst ein fairer Prognose/Ist-Vergleich erlaubt eine belastbare Kalibrierung.

**Update ohne Analyse-Reset:** Bestehende EnergyAnalyzer- und EnergyManager-Instanzen erhalten. Hauptanalyse, Wärmekontext, 5-Minuten-Zyklen, Waschprofile NICHT zurücksetzen. Im EnergyManager einmal Prognose neu berechnen, dann unter „Diagramme & Ergebnisse → Wärmepumpen-Stundenausblick“ ansehen oder `SEM_GetHeatingOutlook(instanzId)` aufrufen. Neuer Cache `HeatingOutlook` (Stringvariable); normaler `SEM_GetForecast(..., 'smartcharge-main')` und das Flex-Budget bleiben unverändert. Historische Dateien werden nicht noch einmal gescannt; **kein Gerätebefehl**. Mehr: [`docs/v0.3.12-heating-outlook.md`](docs/v0.3.12-heating-outlook.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.11

**Neu: Hausleistung und Wärmeverlauf zeitlich verbinden.** Die separate, fortsetzbare
5-Minuten-Heizzyklusanalyse verarbeitet zur vorhandenen Vorlauf-/Rücklauf- und
Warmwasserauswertung jetzt zusätzlich den **gesamten Hausverbrauch** (NICHT den
Netzbezug). Bekannte Verbraucher (Wallbox mit korrekter Installationsgrenze,
Waschmaschine, Trockner) werden nur bei verfügbarer, zeitgleicher Historie abgezogen.
Für jede Temperaturphase wird ein zeitnaher elektrischer Puls gesucht; in der
Visualisierung werden geschätzte aktive Minuten, Zusatzleistung und kWh ausgegeben.
Es entstehen getrennte Gruppen nach **Jahreszeit, Tageszeit und Außentemperatur**.
Fehlende/zu alte Werte und weitere Fremdverbraucher sind ausdrücklich
Unsicherheiten; Gesamtleistung ist KEIN Wärmepumpen-Unterzähler.

**Update-Hinweis:** Ausschließlich die 5-Minuten-Heiz-/Warmwasser-**Zyklenanalyse**
zurücksetzen, da die elektrische Statistik neue Checkpoint-Daten benötigt.
**Hauptverbrauchsanalyse, 17.000+ gelernte Stunden, Heizungs-Stundenkontext,
Wettermodelle, Batterie-/Geräteprofile und SmartCharge unverändert behalten.**
Keine Änderung an `SEM_GetForecast()`, keine Gerätesteuerung, kein pauschaler
Heizstromzuschlag. Die Rohdatenverarbeitung bleibt begrenzt (anfangs 24 h je
Schritt empfohlen). Detaillierte Dokumentation:
[`docs/v0.3.11-electro-thermal-analysis.md`](docs/v0.3.11-electro-thermal-analysis.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.10

**Korrektur der Heiz-/WW-Zyklendiagnose nach realen Auswertungen:** Die Version 0.3.9 meldete für alle 201 bisherigen Heiz-/WW-Ereignisse Dauern über 60 Minuten, oft exakt 100 bzw. 160 Minuten. Diese Dauer war die **Temperaturspur bis zur Abkühlung**, nicht die wirkliche Verdichterlaufzeit. Version 0.3.10 trennt jetzt **Zeit bis zum schnellen Anstieg**, **thermische Spur bis zum Abkühlen** und **Qualität/Frequenz der echten Rohmessungen**. Der Betriebsstunden-Zähler zeigt eventuelle Rücksetzungen mit Zeitpunkt an. Die HTML-Kachel beschriftet die Werte eindeutig und zeigt die verwendeten Schwellenwerte.

**Nach dem Upgrade:** Zur Vermeidung inkompatibler Statistikmischung muss **einmal ausschließlich die 5-Minuten-Heizzyklus-Auswertung** zurückgesetzt und neu gestartet werden. Die Hauptanalyse (17.000+ Verbrauchsstunden), die abgeschlossene Heizungs-Stundenanalyse, SmartCharge, Wallbox-Historie, Speicher- und Wasch-/Trocknerstatistiken bleiben **unverändert**. Die älteren Zyklusdaten werden bis dahin als `upgrade_required` angezeigt, nicht stillschweigend neu berechnet. `SEM_GetForecast()` wird nicht geändert. **Anleitung:** [`docs/v0.3.10-heat-cycle-quality.md`](docs/v0.3.10-heat-cycle-quality.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.9

**Neu: Kurze Heiz- und Warmwasserzyklen erkennen.** Der EnergyAnalyzer bietet eine **separate, persistente 5-Minuten-Rohdatenanalyse** von Vorlauf-/Rücklauf- und Warmwassertemperaturen. Sie berücksichtigt die beobachteten etwa +10 K Vorlaufanstieg bei Heizen, etwa +20 K bei Warmwasser sowie die 4-K-Warmwasser-Hysterese als unterstützendes Signal. Ein optionaler Float-**Betriebsstunden-ZÄHLER** wird nur per **Zählerstandsdifferenz** ausgewertet, nicht als Ein/Aus-Status. Unsichere Ereignisse bleiben ausdrücklich als Indikatoren gekennzeichnet. Die bestehenden historischen Haus- und Stundenkontextmodelle werden **nicht** verändert; kein Heizungsstrom-Aufschlag und keine Gerätesteuerung.

**Größere Analysefenster und kürzere Abstände:** Hauptarchiv bis 90 Tage/Schritt, Heizungs-Stundenkontext bis 90 Tage/Schritt, Wasch-/Trockner-Rohdaten bis 168 Stunden/Schritt und neue Heizzyklen bis 168 Stunden/Schritt. Autoanalyse ab 1 Minute (empfohlen für SymBox zunächst mindestens 5 Minuten). Historischer Gesamtzeitraum bis 15 Jahre. **Alle Standardwerte und deaktivierten Automatik-Schalter bleiben unverändert**, um ältere Installationen nicht zu überlasten. Rohdaten-Schrittlimit verhindert unbemerkte Archivkappung. Änderungen nur der Schrittgröße/des Timers erfordern **keinen** Reset.

**Update von v0.3.8:** Repo aktualisieren, vorhandene Analyzer- und Manager-Instanzen unverändert lassen. **Keine** Hauptanalyse und **keine** abgeschlossene Heizungs-Stundenanalyse zurücksetzen. Die neue 5-Minuten-Analyse unter EnergyAnalyzer → Werkzeuge starten, dann unter „Diagramme & Ergebnisse“ ihre eigenen Werte und ihren Fortschritt ansehen. Die Betriebsstundenvariable zunächst als `HeatPumpHoursVariable` unter Einstellungen zuordnen, nur wenn sie archiviert wird. Die `SEM_GetForecast()`-Schnittstelle (SmartCharge v1) bleibt unverändert. **Ausführliche Hinweise:** [`docs/v0.3.9-heat-cycles.md`](docs/v0.3.9-heat-cycles.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.8

**Neu: Erste unverbindliche PV-Startzeitfenster fuer Waschmaschine und Trockner.** Die bereits aus dem Archiv gelernten 15-Minuten-Lastformen werden mit der **vorhandenen**, bereits um Haushalt/Speicher/Sicherheitsmarge bereinigten SEM-Flexibilitaetsprognose verglichen. Empfohlen werden nur komplett durch gueltige Prognosestunden abgedeckte, mindestens 30 Minuten in der Zukunft liegende Zeitfenster und nur nach genuegend erkannten Geraeteprogrammen. Jede Maschine wird separat bewertet; keine doppelte Verbrauchsaddition, keine Steuerbefehle und keine verbindliche Netzbezugs-/Kostenschätzung.

Die Heizungs-Kontextdiagnose aus 0.3.7 wurde nach deiner abgeschlossenen Analyse klarer beschriftet: `applianceExcludedHours` bedeutet **Stunden mit gleichzeitig vorhandenen beiden Geraetemesswerten**, nicht so viele Wasch- oder Trockengänge. Neues Alias `applianceSeparatedHours` und `applianceCoveragePercent` koennen aus dem vorhandenen Checkpoint berechnet werden. **Kein Reset erforderlich!** Der statistische Heiz-Kontextunterschied von rund 923 W ist keine Verdichterleistungsmessung und wird **nicht** einfach zum Forecast addiert.

**Update von 0.3.7:** GitHub-Paket an Repository-Root uebernehmen, Modulbibliothek aktualisieren, vorhandene Instanzen beibehalten, **keine Analyse zuruecksetzen**. Wenn die Wasch-/Trockner-Rohdatenanalyse noch keine mindestens fuenf Programme je Geraet erkannt hat, unter EnergyAnalyzer / Werkzeuge stueckweise fortsetzen. EnergyManager / Werkzeuge / "PV-Startzeitfenster ... neu berechnen" aufrufen. In der Kachel "Diagramme & Ergebnisse" findest du danach bis zu drei Vorschlaege pro Geraet. `SEM_GetForecast()` (SmartCharge v1) und die regulaere Haus-/Wetterprognose bleiben unveraendert. Mehr: [`docs/v0.3.8-appliance-start-times.md`](docs/v0.3.8-appliance-start-times.md).

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.7

**Neu:** Getrennte, dauerhafte Analyse von Wärmepumpen-/Warmwasser-**Indikatoren** anhand zeitgleicher Haus-, Wetter-, Vor-/Rücklauf- und WW-Archivstunden. Eigene HTML-Kachel-Anzeige mit Wärme-Statistiken und Fortschritt; wahlweise 14-Tage-Schritte und optionales automatisches Fortsetzen. Wasch-/Trockner-**Programmprofile** überleben dank persistenter Checkpoints Symcon-Neustarts; 15-Minuten-Lastformen und letzte Programme werden grafisch angezeigt. Das EnergyManager-Dashboard zeigt zusätzlich Prognose-RMSE, PV-Prognose gegen PV-Ist sowie die Lernmodell-Gegenprobe je 1/6/24 Stunden Vorlauf.

**Beim Update von 0.3.6 NICHT die Hauptanalyse zurücksetzen.** Die erlernten **17.309** Hausstunden und die aktive, wetterabhängige Prognose bleiben unverändert. Die neue Heizungs-/Warmwasseranalyse beginnt separat bei 0 % und verändert **nicht** `SEM_GetForecast()`; SmartCharge bleibt im Simulationsbetrieb. Die bisherigen drei `...TrainingSamples`-Diagnosewerte des EnergyManagers zählen nur den Kurzzeit-Fallback und sind **nicht** die komplette mehrjährige Trainingsbasis.

Anleitung und Grenzen (keine echte Verdichterleistungsmessung): **[`docs/v0.3.7-thermal-context.md`](docs/v0.3.7-thermal-context.md)**.

---

# Symcon EnergyManager / EnergyAnalyzer 0.3.6

Neu: Bestaetigte Wallbox-Inbetriebnahme als historische Zeitgrenze. Auswertbare komplette Hausleistungsstunden vor dem ersten Wallbox-Archivwert (oder eingestelltem Datum) sind von Natur aus wallboxfrei; ab Einbau wird nur bei gemessener zeitgleicher Wallbox-Leistung korrigiert. Aktuelle Checkpoints werden NICHT automatisch geloescht; fuer das korrigierte Modell muss die alte statistische Analyse einmal manuell neu berechnet werden. Siehe `docs/v0.3.6-wallbox-installation.md`.

Neu: Der optionale Wetter-Stundenexport wird auf globale/per-Stunde-Gueltigkeit und Zeitablauf geprueft. Der zugehoerige Auftrag an SymconPVWetter steht in `docs/PVWetter-Stundenexport-Auftrag.md`.

---

# EnergyManager / EnergyAnalyzer 0.3.5 – Lernprofil jetzt mit sicheren Kalender-Rückfällen + Prognosequalität

**Behoben:** Ein vollständig analysiertes Archiv konnte trotz `trainedHouseHours=17308` und `pairedWallboxHours=335` zu `no_suitable_hour_in_learned_profile` führen. Der EnergyManager verwendet für Hausmessmodus **mit** Wallbox weiterhin **nur tatsächlich zeitgleich gemessene** Haus- und Wallbox-Stunden. Sind je exakt gleichem Monat / Tagestyp / Stunde weniger als die nötigen sechs Beispiele vorhanden, werden vorsichtig breitere Kalendergruppen aus genau diesen gepaarten Stunden geprüft. Weder unbereinigte Hausdaten noch eine erfundene Wallbox-Null werden übernommen. Grobe Modelle erhalten maximal 30 % Gewicht, der bisherige Schutz gegen zu niedrigen prognostizierten Hausverbrauch bleibt erhalten. Bestehende Analyzer-Daten und -Checkpoints müssen **nicht** zurückgesetzt werden.

**Neu:** Im EnergyManager werden zukünftige Stundenprognosen für etwa 1 / 6 / 24 Stunden Vorlauf dauerhaft festgehalten und später mit den echten, archivierten stündlichen PV- und Hausleistungen verglichen. Ergebnisanzeige mit Prognose-/Istkurve, MAE, Bias und RMSE. Die Auswertung ist auf kleine Archivabfragen begrenzt, das Dashboard bleibt ressourcenschonend. Für den Hausvergleich im Modus „mit Wallbox“ sind **zeitgleiche** Wallbox-Archivstunden erforderlich; ohne Istwert gibt es keinen scheinbar guten Fehlerwert. Die Qualitätshistorie kann getrennt zurückgesetzt werden.

**Bestehendes:** EnergyAnalyzer-A/B-Checkpoints (0.3.4), archivierte Fortschrittsvariablen, BYD/EcoFlow-Gruppe, Quellenauswahl, Dashboards und `SEM_GetForecast()` (Schema 1) bleiben unverändert. **Keine Aktorsteuerung.**

**Einzelheiten/Tests:** [`docs/forecast-quality-v0.3.5.md`](docs/forecast-quality-v0.3.5.md).

---

# EnergyManager / EnergyAnalyzer 0.3.4 – Archivierter Fortschritt ohne Pufferlimit

**Neu:** Die allgemeine Analyse speichert ihren Fortschritt als drei numerische Symcon-Variablen (Zeitstempel, Prozent und Anzahl Schritte). Auf Wunsch werden sie automatisch im Symcon-Archiv aufgezeichnet (Standard: aktiv). Die mehrjährigen **Lernprofile** liegen nun in getrennten, dauerhaft gespeicherten **A/B-Teilcheckpoints mit Prüfsummen** statt in einem zu großen Modul-Puffer. Nur die Fortschrittszahlen zu archivieren wäre zur Wiederaufnahme nicht ausreichend.

**Update von v0.3.3 bei etwa 82 %:** Bestehende Instanzen **nicht zurücksetzen**. GitHub-Paket aktualisieren, unter EnergyAnalyzer / Werkzeuge zunächst **Archiv-Zwischenspeicher prüfen**, bei `status: ok` **einen** neuen Archivabschnitt starten. Der letzte intakte v0.3.3-Zwischenstand wird dabei automatisch in die neue Speicherung überführt. Nach dem Schritt sollte `storageMode=sharded_persistent_attributes` erscheinen und die Fortschrittsanzeige erhalten bleiben. Falls der Altzustand bereits beschädigt ist, meldet das Modul dies ausdrücklich; ein archivierter Prozentwert allein ersetzt keine Statistik.

**Unverändert:** Grafische Oberflächen, historische Quellen-Zuordnung, `SEA_GetForecastModel()`, `SEM_GetForecast()` und alle bisherigen Einstellungen. Der EnergyManager steuert keine Geräte und verändert keine Original-Archivdaten.

**Details und Tests:** [`docs/archive-progress-v0.3.4.md`](docs/archive-progress-v0.3.4.md).

---

# EnergyManager / EnergyAnalyzer 0.3.3 – Archivfortschritt dauerhaft sichern

**Behoben:** Die historische Analyse kann bei grossen Lernprofilen nicht mehr wegen eines abgeschnittenen Modul-Puffers heimlich bei 0 % anfangen. Die grossen Profil- und Zustandsdaten werden komprimiert; der Fortschritt wird zusaetzlich in einem **versteckten, dauerhaft gespeicherten Checkpoint** gehalten. Nach einem Symcon-Neustart werden die Diagramme aus dem Checkpoint wiederhergestellt – ohne alte Archive erneut einzulesen.

**Update ohne pauschales Zuruecksetzen:** Die bestehende EnergyAnalyzer-Instanz beibehalten, das Repository aktualisieren und zuerst **Werkzeuge → Archiv-Fortschritt pruefen**. Gueltige Zustandsdaten aus 0.3.2 werden beim naechsten Analyseschritt uebernommen. Wurde ein alter Puffer bereits zerstoert, meldet das Modul einen *konkreten* Fehler anstatt einen stillen Neustart. Dann kann nach der Diagnose ein einmaliger bewusster Neustart noetig sein. Die Originaldaten im Symcon-Archiv bleiben erhalten.

**Zusaetzliche Diagnose:** EnergyManager meldet getrennt, wenn historische Wallbox-Leistung fehlt (in der vorliegenden Diagnose `pairedWallboxHours=0`), auch wenn wegen veralteter Daten bereits ein Fallback aktiv ist. Zweifelhafte Warmwasser-Istwerte werden fuer Warmwasser-Nachladeindikatoren nicht verwendet; bitte Rohwert und Skalierungsfaktor kontrollieren.

**Unveraendert:** Automatische Dashboard-Aktualisierung, vorhandene Konfiguration, BYD/EcoFlow-Messungen und die lesende Schnittstelle `SEM_GetForecast()` (JSON Schema 1). Keine Geraetesteuerung. SmartCharge weiterhin im Simulationsbetrieb pruefen.

**Einzelheiten und Tests:** [`docs/archive-checkpoint-v0.3.3.md`](docs/archive-checkpoint-v0.3.3.md).

---

# EnergyManager / EnergyAnalyzer 0.3.2 – Lernende Hausverbrauchsprognose

**Neu:** Der EnergyAnalyzer stellt mit `SEA_GetForecastModel($id)` ein kompaktes Prognosemodell aus den bestehenden, plausibilitätsgeprüften Archivstunden bereit. Der EnergyManager kann es nach **expliziter Freigabe** in die Stundenprognose einbeziehen – ohne mehrjährige Roharchive bei jeder Berechnung zu lesen. Für Hausmessmodus 2 wird die archivierte Wallbox-Istleistung je **identischem Stundenzeitpunkt** abgezogen, bevor die Lernwerte gebildet werden. Fehlende/alte Daten führen immer zum bisherigen Kurzzeit-Fallback.

**Vor dem ersten Einsatz:** Im EnergyAnalyzer die neue Quelle **Wallbox-Ladeleistung** zuordnen (für Hausmodus 2 notwendig), die allgemeine Analyse zurücksetzen und zeitlich bis in die Gegenwart aufbauen. Im EnergyManager die Analyzer-Instanz auswählen, das Lernmodell bewusst aktivieren und auf **Werkzeuge → Lernmodell-Status** prüfen. Erst danach die Budgets in der SmartCharge-Simulation vergleichen.

**Unverändert:** Bestehende HTML-Kacheln, Live-Aktualisierung, PVWetter-Prognose, BYD/EcoFlow-Zusammenfassung und `SEM_GetForecast()`-JSON-Schema v1. Keine Geräteansteuerung. Noch keine automatischen Waschzeit-Empfehlungen und keine zuverlässige separate Wärmepumpen-Strommessung.

Ausführliche Hinweise, Modellqualität, sichere Fallbacks und neue Einstellungen: **[`docs/learning-forecast-v0.3.2.md`](docs/learning-forecast-v0.3.2.md)**.

---

# EnergyManager / EnergyAnalyzer 0.3.1 – HTML-SDK-Reparatur und Live-Aktualisierung

**Behoben und erweitert:** Dashboard-Aktionen laufen über einen robusteren, eindeutig zugeordneten HTML-SDK-Kommunikationskanal. Backend-Fehler werden mit Aktion, Fehlertext, Exception-Typ und Modulzeile angezeigt; bei fehlender Rückmeldung gibt es eine verständliche Timeout-Meldung. Beide Instanzen haben **Werkzeuge → Verbindung testen**. In der Instanzkonfiguration gibt es die Rückfall-Diagnose **„HTML-SDK-Dashboard: letzten Fehler anzeigen“**.

Die Anzeige aktualisiert sich bei sichtbarer Kachel **alle 15 Sekunden im EnergyManager** und **alle 60 Sekunden im EnergyAnalyzer**, mit nur lesenden Abfragen bereits vorbereiteter Ergebnisse. Analysen und Prognoseberechnungen werden dadurch **nicht** häufiger ausgeführt. Änderungen aus der Instanzkonfiguration werden zusätzlich automatisch an offene Kacheln gesendet. Ungespeicherte Einstellungen bleiben beim Polling unangetastet.

**Update:** Repository-Inhalt ersetzen, Modulbibliothek aktualisieren, vorhandene Kachel neu öffnen. **Kein Zurücksetzen** von Archiven oder Analyseprofilen erforderlich. Version 0.3.1 ändert weder Prognose-Schema v1 noch Geräte-/Wallboxsteuerung. Offline-Tests bestanden; echte Symcon-9.1-Integration muss vor Ort geprüft werden.

**Details und Fehlersuche:** [`docs/dashboard-v0.3.1.md`](docs/dashboard-v0.3.1.md).

---

# EnergyManager / EnergyAnalyzer 0.3.0 – HTML-Kacheln und erste Wetter-Verbrauchsverknüpfung

**NEU:** Beide bestehenden Modulinstanzen erhalten eine eigene Symcon-9.1-HTML-SDK-Kachel mit vier Ansichten: Übersicht, Diagramme & Ergebnisse, Einstellungen (sämtliche bestehenden Felder), Werkzeuge (sämtliche bisherigen Aktionen). Keine separaten Webserver oder WebHooks nötig. In der Kachel werden Symcon-Einstellungen erst nach bestätigtem Speichern übernommen.

- EnergyManager: Live-Messwerte, Prognosediagramm/-tabelle, Speicherdiagnose, Quellenübernahme, Prognoseaktionen; neue optionale PV-Istleistung `PvCurrentVariable`/`PvCurrentScale`.
- EnergyAnalyzer: Archivfortschritt, Verbrauchsprofil, Plausibilitätskontrolle, Wasch-/Trocknungsprofile, Quellensuche, weitere historische Quellen samt Prioritäten, Konfigurationseditor.
- Neu im Analyzer: `SEA_ProcessLinkedNext` / `SEA_GetLinkedProfile` / `SEA_ResetLinkedAnalysis` für begrenzte gemeinsame Stunden von Hausverbrauch und Außentemperatur. Korrelationsprofil nach 5-Grad-Stufen; noch **kein** kausales WP-Modell. Keine Änderung an SmartCharge-Prognoseformat oder Steuerung.
- Alle bisher gespeicherten Konfigurationen bleiben beim Update erhalten. Keine automatische Geräte- oder Speichersteuerung. SmartCharge weiterhin im Simulationsbetrieb.

**Installation/Bedienung/Sicherheit/Testgrenzen:** [`docs/dashboard-v0.3.0.md`](docs/dashboard-v0.3.0.md).

---

# EnergyManager / EnergyAnalyzer 0.2.4 – Netzbezug, Hausgesamtleistung und Wasch-/Trockneranalyse

**Neu:** Im EnergyAnalyzer können neben der als **gesamter aktueller Hausverbrauch** definierten Hausleistung jetzt die historische **Netzbezugs-/Netzleistung** sowie separate elektrische **Wirkleistungen für Waschmaschine und Trockner** zugeordnet werden. Die neuen Quellen unterstützen alle bisherigen Funktionen für Quellenwechsel, Mehrfach-IDs und Plausibilitätskontrolle. **Geräte werden nicht zur Hausleistung addiert.**

Für die beiden Hausgeräte gibt es zusätzlich eine **separate, begrenzte Rohdatenanalyse**, die abgeschlossene Wasch-/Trocknerprogramme, typische kWh, Dauer, Tageszeiten und ein 15-Minuten-Leistungsprofil erlernt. Die getrennte Verarbeitung lässt den stündlichen Archiv-Analyzer und die SmartCharge-Prognose unberührt. Es werden noch keine Startzeiten vorgeschlagen und keine Geräte geschaltet.

- **EnergyManager:** `GridPowerVariable` war bereits vorhanden und ist jetzt klar als Netzbezug beschriftet; `GridPowerScale` kommt hinzu. `WasherPowerVariable`, `DryerPowerVariable` und deren Skalierungen sind zusätzliche *optionale* Livewerte. Das neue `CurrentPowerSnapshot` zeigt die aktuelle **Haus-Gesamtleistung** und die drei anderen Messwerte (JSON) nebeneinander; der bisherige `SEM_GetForecast()`-Vertrag bleibt unverändert.
- **EnergyAnalyzer:** Neue Rollen `GridPower`, `WasherPower`, `DryerPower` für die stündliche Archiv-Profilbildung; neue Funktion `SEA_ProcessApplianceNext()` für Rohdaten-Programme, `SEA_GetApplianceProfile()` für den Kurzbericht und `SEA_ResetApplianceAnalysis()` nur für diesen Teil.
- Alle Archive werden ausschließlich **gelesen**. Die beiden automatisch fortlaufenden Analyse-Timer bleiben standardmäßig **AUS**. Der Geräte-Rohdatenscan ist auf höchstens 24 Stunden und standardmäßig 8.000 archivierte Rohwerte pro Schritt begrenzt.
- **Update:** GitHub-Paket hochladen, Module aktualisieren, vorhandene Konfiguration öffnen und zusätzliche Variablen manuell zuordnen. Die bisherigen Werte bleiben bestehen. Für die neu ausgewählten Historienrollen **„Analyse zurücksetzen“** und neu starten; der Geräte-Rohdatenscan beginnt eigenständig mit dem ersten Aufruf. Der EnergyManager-Prognosecache wird beim nächsten Recalculate neu gefüllt.
- **Noch nicht live getestet** unter IP-Symcon 9.1; Syntax und die beigelegten Offline-Tests bilden den bisherigen Prüfstand. SmartCharge bis zur abgestimmten Bilanz im Simulationsbetrieb halten.

**Vollständige Konfiguration und Grenzen:** [`docs/appliance-analysis.md`](docs/appliance-analysis.md).

# Version 0.2.3 – Plausibilitätsfilter für Archivdaten

**Neu: Ausreißer werden vor dem Aufbau der Lernprofile kontrolliert.** Die bisherigen mehreren historischen IDs pro Messgröße bleiben erhalten. Eine Stunde mit unplausiblen Rohwerten wird nur übernommen, wenn sich aus den plausiblen Zeitanteilen ein belastbarer Mittelwert rekonstruieren lässt; andernfalls wird sie übersprungen bzw. aus einer geeigneten anderen historischen ID übernommen.

- Grobe Plausibilitätsgrenzen für Leistung, Außentemperatur, Warmwasser, Vor-/Rücklauf und SoC.
- Prüfung auf verdächtige Min-/Max-Werte in Stundenaggregaten sowie kurze isolierte Stundensprünge. Nur auffällige Stunden werden im Roharchiv nachkontrolliert.
- Unplausible einzelne Rohwerte und kurze Messspitzen fließen nicht in neu berechnete Stundenwerte ein; es wird **nicht** auf null gesetzt. Wenn weniger als 80 % der Stunde mit gültigen Rohwerten abgedeckt sind, wird die Stunde verworfen.
- Schonung der SymBox: standardmäßig höchstens 16 Rohdaten-Stundenprüfungen pro 14-Tage-Analyseschritt. Wenn die Grenze erreicht ist, werden verbleibende verdächtige Stunden **nicht ungeprüft** übernommen.
- Einstellbare Grenzen je Messgröße, ein kompakter Plausibilitätsbericht, Zähler für verworfene/korrigierte Stunden und Beispielzeiten.
- Das Symcon-Archiv wird nie verändert. Der EnergyManager und `SEM_GetForecast()` bleiben gegenüber 0.2.2 unverändert. **Nach dem Update im EnergyAnalyzer unbedingt „Analyse zurücksetzen“ und neu starten**, da die vorhandenen Profile noch ungeprüfte Werte enthalten können.

Technische Details, Standardgrenzen, Schwächen und Testfälle: [`docs/plausibility-filter.md`](docs/plausibility-filter.md).

# Version 0.2.2 – Mehrere archivierte Variablen für eine Messgröße

- **EnergyAnalyzer:** Eine Messgröße kann mehrere historische Symcon-IDs umfassen. Neue Liste in der Instanzkonfiguration: `Weitere Archivvariablen je Messgroesse`. Vorhandene Einzelzuordnungen bleiben erhalten.
- Bei Überlappungen **niemals addieren**: pro Stunde nur die bevorzugte valide Quelle; andere Quellen füllen Lücken. Priorität und optionale Von-/Bis-Zeitfenster lassen sich einstellen, Skalierung je ID.
- Diagnose um `selectedVariables`, `sourceSamples`, `overlapsDiscarded` und `additionalSourceSamples` erweitert. Suchfunktion `SEA_FindArchiveAlternatives()` liefert Archivvorschläge **für alle** Messgrößen, nicht nur für unversorgte Rollen.
- **Nach dem Update und insbesondere nach Quellenänderungen die Analyse zurücksetzen und neu starten**. Archivdaten bleiben unberührt.
- `SEM_GetForecast()` und EnergyManager sind unverändert. Wetterabhängiges Lernmodell ist weiterhin ein Folgeschritt.
- Details und Beispiel: [`docs/multiple-archive-sources.md`](docs/multiple-archive-sources.md).

# Version 0.2.1 – Archivdatenquellen anhand vorhandener Historie finden

- Aus der Diagnose 0.2.0: `archiveLogged` beschreibt nur, ob eine Quelle **jetzt** aufzeichnet. Früher gespeicherte Werte können trotzdem existieren. 0.2.1 prüft zusätzlich `AC_GetAggregationVariables()` (FirstTime, LastTime, RecordCount, AggregationActive).
- `Archivquellen prüfen` zeigt jetzt zusätzlich den **echten Variablennamen und Objektpfad**, RecordCount, Start-/Endzeit der Archivdaten und ob die Historie im gewählten Zeitraum liegt. In 0.2.0 war `name` nur eine Bezeichnung der Rolle.
- `Archiv-Kandidaten für fehlende Quellen suchen` zeigt anhand des Archivindexes passende Archivvariablen (auch wenn die Aufzeichnung derzeit deaktiviert ist), max. 7 pro Rolle. Kein vollständiger Rohdatenabruf; kein automatisches Umstellen. Ob ein Kandidat den korrekten Messpunkt beschreibt, muss manuell bestätigt werden.
- Historische Quellen mit ausgeschalteter **aktueller** Protokollierung können jetzt analysiert werden, wenn Standardaggregation und Daten im eingestellten Zeitfenster vorhanden sind. Veraltete/in der gewählten Periode nicht vorhandene Quellen bleiben gesperrt.
- Bei einer geänderten Variablenzuordnung muss die laufende Analyse zurückgesetzt werden, bevor die neuen Quellen eingelernt werden. Bisherige laufende EnergyManager-Instanz/`SEM_GetForecast()` unverändert.
- Das Update ändert **keine Archiveinstellungen, keine Messwerte, keine Variablen oder Geräte**, sondern liest nur.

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

## Version 0.2.0 – EcoFlow-Modbus erweitert + EnergyAnalyzer (erster Analyseschritt)

### EcoFlow als **eine Speichergruppe**, zwei Geräte

Die bisherige BYD-Konfiguration und die EcoFlow-Hauptzuordnungen bleiben beim Update erhalten. In den EcoFlow-Einstellungen sind jetzt weitere optionale Diagnosedaten aus dem gemeinsamen Modbus-System verfügbar. **Diese Variablen werden niemals geschrieben oder als zusätzliche Haus- bzw. PV-Leistung summiert.**

| Symcon-ID | Quelle | Funktion | Nutzung |
|---:|---|---|---|
| 37117 | System-Batterieladezustand | SoC % | Planung |
| 33779 | Batterieleistung | **+ Entladen / − Laden** | Diagnose |
| 46850 | Batterieleistung | **+ Laden / − Entladen** | Gegenprüfung |
| 31330 | WR-Wirkleistung | + Abgabe / − Bezug | Diagnose |
| 33235 | System-Hausverbrauch | Hauswert, Messpunkt ungeprüft | Nur Diagnose |
| 45106 | System-Netzleistung | + Bezug / − Einspeisung | Nur Diagnose |
| 39685 | System-PV-Leistung | Nur EcoFlow-PV | Nur Diagnose |
| 12617 | WR-Blindleistung | var | Nur Diagnose |
| 50124 | System: Geräte insgesamt | Anzahl | Gruppenüberwachung |
| 49679 | System: Geräte online | Anzahl | Gruppenüberwachung |
| 12961 | Systemfehler | Anzahl | Diagnose |
| 52865 | Gruppenerkennung | Firmware-abhängig | Diagnose |
| 54358 | Firmware-Rohwert | Integer | Diagnose |
| 45167 | Firmware-Version | String | Diagnose |
| 32382 | Aktiver externer Regelpunkt | Rohwert | Nur lesen |
| 20545 | Batterie-Regelsollleistung | W | Nur lesen |
| 44317 | Zähler-Regelsollleistung | W | Nur lesen |
| 15195 | WR-Regelsollleistung | W | Nur lesen |
| 10861 | Netzanschluss-Regelsollleistung | W | Nur lesen |
| 59905 / 38073 | Eingang / Ausgang 1 | W | Nur lesen |
| 48992 / 29750 | Eingang / Ausgang 2 | W | Nur lesen |
| 52961 / 21710 | Eingang / Ausgang 3 | W | Nur lesen |
| 14419 / 38330 | Eingang / Ausgang 4 | W | Nur lesen |

Die optionale Diagnose `ecoflowTelemetry` zeigt Wert, Zeitstempel und bei ausstehenden/alten Werten `stale=true`. Bei aktueller, aber unvollständiger Online-Anzahl wird das **geplante** flexible Budget gesperrt, solange die EcoFlow-Planung aktiviert ist. Die SoC- und Kapazitätswerte müssen weiterhin manuell geprüft werden; die EcoFlow-Ladeleistung lässt sich nicht zuverlässig aus Leistungsgrenzwerten ableiten.

### Neue Instanz „EnergyAnalyzer“

Im selben Repository ist nun ein zweiter Modultyp **EnergyAnalyzer** enthalten. Die Instanz arbeitet mit den Symcon-Archivwerten; die vorhandene EnergyManager-Prognose wird dadurch **noch nicht automatisch verändert**.

1. Nach dem GitHub-Update eine zweite Instanz **Symcon EnergyAnalyzer** anlegen.
2. Archivinstanz wählen oder leer lassen, um die erste Archivinstanz automatisch zu nutzen.
3. Archivierte **Standardmessvariablen** für Hausleistung, PV, Außentemperatur, Warmwasser, Vor-/Rücklauf, BYD und EcoFlow manuell zuordnen. Archivierte **Zähler** sind für dieses erste Stundenmittelwert-Modell nicht geeignet; sie werden abgelehnt.
4. KNX-Temperaturen bei den beobachteten Rohwerten zunächst mit Faktor `0,1` konfigurieren; bei bereits in Grad Celsius vorliegenden Werten Faktor `1` einstellen.
5. „Archivquellen prüfen“ betätigen. Der Status `usable=true` zeigt eine unterstützte, archivierte Standardvariable.
6. „Nächsten Archivabschnitt analysieren“ einmal ausführen. Die Analyse arbeitet standardmäßig jeweils **14 Tage** ab; mit dem optionalen Timer setzt sie die Archivdurchläufe fort (Vorgabe **aus**).
7. Über `SEA_GetProfile($instanceID)` können die berechneten **Monat × Werktag/Wochenende × Stunde**-Profile als JSON eingesehen werden. Die Ausgabe enthält Anzahl, Mittelwert und Standardabweichung je Zeitklasse.

**Noch nicht implementiert:** Verknüpfung der Jahresprofile mit dem EnergyManager-Forecast, Kausalmodell der Wärmepumpe, automatische Erkennung der Umbauzeitpunkte und Darstellung als HTML-Kachel. Das sind die nächsten Arbeitspakete. Die Originaldaten bleiben im Archiv; die Instanz speichert nur statistische Aggregate.

**Achtung:** Bei Änderungen von Datenquelle, Skalierung oder Analysezeitraum muss zunächst „Analyse zurücksetzen“ ausgeführt werden. Die gespeicherten Aggregate werden sonst bewusst nicht mit anders definierten Quellen vermischt.

### Neue Schnittstellen

```php
SEA_CheckSources($analyzerInstanceID); // Bestandsprüfung, nur lesen
SEA_ProcessNext($analyzerInstanceID); // einen Archivabschnitt verarbeiten
SEA_GetProfile($analyzerInstanceID);  // gespeicherte statistische Profile
SEA_ResetAnalysis($analyzerInstanceID); // Aggregate zurücksetzen
```

Symcon-9.1-Integrationstest steht aus. Die beigelegten `tests/` sind nur Offline-Mocktests und keine Garantie, dass fremde Modbus-Variablen oder Archive bereits richtig zugeordnet sind. SmartCharge weiterhin im Simulationsbetrieb lassen.

## 0.3.6 – Haushaltsprofil vor Inbetriebnahme der Wallbox richtig lernen

**Anlageninformation bestaetigt:** Wallbox und E-Auto sind erst seit Beginn der Wallbox-Variablenaufzeichnung vorhanden. Alle frueheren Hausleistungswerte enthaelten **keine Wallboxlast**. Die Archiv-Analyse behandelt ab 0.3.6 alle VOLLEN Stunden vor dem fruehesten dokumentierten Wallbox-Istwert als bereits bereinigte Hausleistung; danach werden nur zeitgleich gemessene Wallbox-Leistungen abgezogen. Fehlende Messwerte NACH der Installation werden keinesfalls als 0 W interpretiert.

- EnergyAnalyzer-Einstellung `WallboxInstalledAt`: Leer = erste archivierte Wallbox-Leistung, optional echter Installationstermin (`YYYY-MM-DD HH:MM` lokal) bei Abweichung. Button „Wallbox-Installationsgrenze prüfen“.
- Lernmodell-Status zeigt `preWallboxHours`, `pairedWallboxHours`, `normalizedHouseHours`, `normalizedCoveragePercent`, `missingWallboxHoursAfterInstallation`.
- Die vorige vollständig verarbeitete Analyse aus 0.3.5 muss **einmal** bewusst zurückgesetzt und erneut erstellt werden, weil die bisherigen Statistikaggregate den Zeitraum vor Einbau nicht getrennt vorhalten. Das Originalarchiv bleibt unverändert. Kein automatischer Reset im Update.
- `SEM_GetForecast()` JSON Schema 1, UI-Transport, Checkpoint A/B und SmartCharge-Anbindung bleiben kompatibel. Kein Schaltbetrieb.
- Eine kopierfertige Anforderung an das parallel entwickelte Wettermodul steht in `docs/PVWetter-Stundenexport-Auftrag.md`.
