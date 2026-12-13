<?php

declare(strict_types=1);

/**
 * Symcon EnergyManager 0.3.8 for IP-Symcon 9.1.
 * Read-only planning module. Dashboard actions affect only module settings and analysis.
 */
require_once __DIR__ . '/../libs/VisualDashboard.php';
require_once __DIR__ . '/../libs/CurrentHourPv.php';
require_once __DIR__ . '/../libs/FormLayout.php';
require_once __DIR__ . '/../libs/ConsumptionModel.php';
require_once __DIR__ . '/../libs/HeatingOutlook.php';
require_once __DIR__ . '/../libs/ForecastQuality.php';
require_once __DIR__ . '/../libs/ApplianceRecommendations.php';

class EnergyManager extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('PVWetterInstance', 0);
        $this->RegisterPropertyInteger('SmartChargeInstance', 0);
        $this->RegisterPropertyInteger('EnergyAnalyzerInstance', 0);
        $this->RegisterPropertyBoolean('UseAnalyzerForecast', false);
        $this->RegisterPropertyInteger('AnalyzerMinSamples', 6);
        $this->RegisterPropertyInteger('AnalyzerMaxAgeDays', 45);
        $this->RegisterPropertyInteger('AnalyzerBlendPercent', 65);
        // Independent, conservative diagnostics: does NOT change SmartCharge budget.
        $this->RegisterPropertyBoolean('HeatingOutlookEnabled', true);
        $this->RegisterPropertyInteger('HeatingOutlookMinContextHours', 40);
        $this->RegisterPropertyInteger('HeatingOutlookMinElectricCycles', 8);
        $this->RegisterPropertyInteger('HeatingOutlookMaxAgeDays', 45);
        // 0.3.5: bounded, restart-safe forecast verification. Archive is only read
        // on a scheduled evaluation, never by SmartCharge or the tile refresh.
        $this->RegisterPropertyBoolean('QualityTrackingEnabled', true);
        $this->RegisterPropertyInteger('QualityRetentionDays', 21);
        $this->RegisterPropertyInteger('QualityArchiveDelayMinutes', 20);
        $this->RegisterPropertyInteger('RecommendationMinCycles', 5);
        $this->RegisterPropertyFloat('RecommendationExtraReserveW', 100.0);
        foreach (SEMForecastQuality::LEADS as $lead) {
            $this->RegisterAttributeString('QualityHistory' . $lead . 'h', '');
        }
        $this->RegisterAttributeInteger('QualityLastEvaluationAt', 0);
        $this->RegisterPropertyInteger('PVForecastVariable', 0);
        $this->RegisterPropertyInteger('PvCurrentVariable', 0);
        $this->RegisterPropertyInteger('PvCurrentCaptureMinutes', 2);
        $this->RegisterAttributeString('PvCurrentHourHistory', '');
        $this->RegisterPropertyFloat('PvCurrentScale', 1.0);
        $this->RegisterPropertyInteger('PVValidVariable', 0);
        $this->RegisterPropertyInteger('HousePowerVariable', 0);
        $this->RegisterPropertyInteger('OutsideTemperatureVariable', 0);
        $this->RegisterPropertyInteger('WeatherForecastVariable', 0);
        $this->RegisterPropertyInteger('HotWaterTemperatureVariable', 0);
        $this->RegisterPropertyInteger('HotWaterTargetVariable', 0);
        $this->RegisterPropertyInteger('FlowTemperatureVariable', 0);
        $this->RegisterPropertyInteger('ReturnTemperatureVariable', 0);
        $this->RegisterPropertyInteger('HeatPumpRunVariable', 0);
        $this->RegisterPropertyInteger('BatterySocVariable', 0);
        $this->RegisterPropertyInteger('BatteryPowerVariable', 0);
        $this->RegisterPropertyInteger('GridPowerVariable', 0);
        $this->RegisterPropertyFloat('GridPowerScale', 1.0);
        $this->RegisterPropertyInteger('WasherPowerVariable', 0);
        $this->RegisterPropertyInteger('DryerPowerVariable', 0);
        $this->RegisterPropertyFloat('WasherPowerScale', 1.0);
        $this->RegisterPropertyFloat('DryerPowerScale', 1.0);
        $this->RegisterPropertyInteger('WallboxPowerVariable', 0);
        $this->RegisterPropertyFloat('HousePowerScale', 1.0);
        $this->RegisterPropertyInteger('HouseMeasurementMode', 0);
        $this->RegisterPropertyBoolean('NoStationaryStorage', false);
        $this->RegisterPropertyFloat('PvPowerScale', 1.0);
        $this->RegisterPropertyInteger('HeatingPowerW', 2000);
        $this->RegisterPropertyFloat('HotWaterTargetC', 50.0);
        // KNX raw temperatures in this installation are 10x the actual degrees C.
        // Configurable per variable for installations already supplying degrees C.
        $this->RegisterPropertyFloat('HotWaterTemperatureScale', 0.1);
        $this->RegisterPropertyFloat('HotWaterTargetScale', 0.1);
        $this->RegisterPropertyFloat('FlowTemperatureScale', 0.1);
        $this->RegisterPropertyFloat('ReturnTemperatureScale', 0.1);
        $this->RegisterPropertyInteger('HistoryDays', 21);
        $this->RegisterPropertyInteger('FallbackHouseW', -1);
        $this->RegisterPropertyInteger('SafetyMarginW', 300);
        $this->RegisterPropertyFloat('BatteryCapacityKWh', 0.0);
        $this->RegisterPropertyFloat('BatteryTargetSoc', 80.0);
        $this->RegisterPropertyInteger('BatteryMaxChargeW', 0);
        $this->RegisterPropertyBoolean('BatteryPlanningEnabled', false);
        // Two EcoFlow Stream 5000 AC units are exposed by Modbus as ONE aggregate group.
        $this->RegisterPropertyBoolean('EcoflowPlanningEnabled', false);
        $this->RegisterPropertyInteger('EcoflowSocVariable', 0);
        $this->RegisterPropertyInteger('EcoflowPowerVariable', 0);
        $this->RegisterPropertyFloat('EcoflowCapacityKWh', 0.0);
        $this->RegisterPropertyFloat('EcoflowTargetSoc', 80.0);
        $this->RegisterPropertyInteger('EcoflowMaxChargeW', 0);
        $this->RegisterPropertyInteger('EcoflowAcPowerVariable', 0);
        $this->RegisterPropertyInteger('EcoflowHousePowerVariable', 0);
        $this->RegisterPropertyInteger('EcoflowAcReactivePowerVariable', 0);
        $this->RegisterPropertyInteger('EcoflowGridPowerVariable', 0);
        $this->RegisterPropertyInteger('EcoflowPvPowerVariable', 0);
        $this->RegisterPropertyInteger('EcoflowBatteryChargeSignVariable', 0);
        $this->RegisterPropertyInteger('EcoflowErrorCountVariable', 0);
        $this->RegisterPropertyInteger('EcoflowDeviceCountVariable', 0);
        $this->RegisterPropertyInteger('EcoflowOnlineCountVariable', 0);
        $this->RegisterPropertyInteger('EcoflowGroupIdVariable', 0);
        $this->RegisterPropertyInteger('EcoflowFirmwareRawVariable', 0);
        $this->RegisterPropertyInteger('EcoflowFirmwareVersionVariable', 0);
        $this->RegisterPropertyInteger('EcoflowInputLimit1Variable', 0);
        $this->RegisterPropertyInteger('EcoflowInputLimit2Variable', 0);
        $this->RegisterPropertyInteger('EcoflowOutputLimit1Variable', 0);
        $this->RegisterPropertyInteger('EcoflowOutputLimit2Variable', 0);
        $this->RegisterPropertyInteger('EcoflowInputLimit3Variable', 0);
        $this->RegisterPropertyInteger('EcoflowInputLimit4Variable', 0);
        $this->RegisterPropertyInteger('EcoflowOutputLimit3Variable', 0);
        $this->RegisterPropertyInteger('EcoflowOutputLimit4Variable', 0);
        $this->RegisterPropertyInteger('EcoflowExternalControlVariable', 0);
        $this->RegisterPropertyInteger('EcoflowBatterySetpointVariable', 0);
        $this->RegisterPropertyInteger('EcoflowMeterSetpointVariable', 0);
        $this->RegisterPropertyInteger('EcoflowInverterSetpointVariable', 0);
        $this->RegisterPropertyInteger('EcoflowGridSetpointVariable', 0);
        $this->RegisterPropertyString('AllowedConsumers', 'smartcharge-main');
        $this->RegisterPropertyInteger('UpdateMinutes', 15);
        $this->RegisterPropertyInteger('ForecastHours', 24);
        $this->RegisterTimer('RecalculateTimer', 0, 'SEM_Recalculate($_IPS["TARGET"]);');
        $this->RegisterTimer('PvCurrentCaptureTimer', 0, 'SEM_CapturePvHour($_IPS["TARGET"]);');
        $this->RegisterVariableString('ForecastStatus', 'Prognosestatus', '', 10);
        $this->RegisterVariableString('ForecastDiagnostic', 'Prognosediagnose (JSON)', '', 20);
        $this->RegisterVariableString('ForecastSnapshot', 'Stundenprognose (JSON)', '', 30);
        $this->RegisterVariableString('CurrentPowerSnapshot', 'Aktuelle Haus-, Netz- und Geräteleistungen (JSON)', '', 40);
        $this->RegisterVariableString('ForecastQualityReport', 'Prognosequalität (JSON, archivierte Istwerte)', '', 50);
        $this->RegisterVariableString('ApplianceRecommendations', 'Wasch- und Trockner-PV-Startfenster (nur Empfehlung, JSON)', '', 60);
        $this->RegisterVariableString('HeatingOutlook', 'Heizungsindikatoren der kommenden Stunden (nur Diagnose, JSON)', '', 70);
        $this->RegisterVariableString('PvCurrentHourEstimate', 'PV-Reststunde: konservative Prognose (JSON)', '', 80);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')
                ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1);
        }
        $this->SetTimerInterval('RecalculateTimer', max(5, min(60, $this->ReadPropertyInteger('UpdateMinutes'))) * 60000);
        $this->SetTimerInterval('PvCurrentCaptureTimer',
            $this->ReadPropertyInteger('PvCurrentVariable') > 0
                ? max(1, min(10, $this->ReadPropertyInteger('PvCurrentCaptureMinutes'))) * 60000 : 0);
        // No synchronous archive scan from ApplyChanges: first calculation is explicit or on timer.
    }

    public function GetConfigurationForm(): string
    {
        $elements = [
            ['type' => 'Label', 'caption' => 'EnergyManager 0.3.21 – Auswertungen und Stundenprognose. Die aktuelle PV-Reststunde wird aus gespeichertem Forecast und konservativen PV-Istwerten geschätzt; keine Gerätesteuerung.'],
            ['type' => 'ExpansionPanel', 'caption' => '1. Vorhandene Module auswählen', 'items' => [
                ['type' => 'Label', 'caption' => 'Hier die MODULINSTANZEN auswählen, nicht einzelne Messvariablen. PVWetter liefert die Erzeugungsprognose; SmartCharge wird bislang nur als Referenz gespeichert und nicht aktiv aufgerufen.'],
                ['type' => 'SelectInstance', 'name' => 'PVWetterInstance', 'caption' => 'PVWetter: Instanz "DWD Wetter und PV"'],
                ['type' => 'SelectInstance', 'name' => 'SmartChargeInstance', 'caption' => 'SmartCharge: Instanz der Luna-Ladesteuerung (optional)']
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '2. PV-Erzeugung und Wetter', 'items' => [
                ['type' => 'Label', 'caption' => 'Die PV-Prognose ist eine STRING-Variable mit Stunden-JSON, NICHT die aktuelle Wechselrichterleistung. Für deine Anlage: "PV Leistungsprognose 24 Stunden JSON" unter DWD Wetter und PV.'],
                ['type' => 'SelectVariable', 'name' => 'PVForecastVariable', 'caption' => 'PVWetter: Stundenprognose als JSON (Pflicht)', 'validVariableTypes' => [3]],
                ['type' => 'SelectVariable', 'name' => 'PvCurrentVariable', 'caption' => 'Aktuelle PV-Erzeugungsleistung als W (optional, z. B. Kostal PV Leistung ID 26684)', 'validVariableTypes' => [1,2]],
                ['type' => 'NumberSpinner', 'name' => 'PvCurrentScale', 'caption' => 'Skalierungsfaktor PV-Istleistung: W=1, kW=1000', 'digits' => 3],
                ['type' => 'NumberSpinner', 'name' => 'PvCurrentCaptureMinutes', 'caption' => 'PV-Istwert für die laufende Stunde sichern (Minuten, 1 bis 10)', 'minimum' => 1, 'maximum' => 10],
                ['type' => 'Label', 'caption' => 'Gespeicherte vollständige PV-Prognosestunden werden in der folgenden laufenden Stunde wiederverwendet. Frische PV-Istwerte aus der konfigurierten Variable begrenzen die Schätzung konservativ. Ist beides nicht verfügbar, bleibt die Reststunde gesperrt. Kein zusätzlicher Archivscan.'],
                ['type' => 'Label', 'caption' => 'Die Freigabevariable ist BOOLEAN (true/false) und gehört zur gleichen PVWetter-Instanz. Keine Ist-Tagesertrag- oder Validitätsvariable anderer Ausgaben auswählen.'],
                ['type' => 'SelectVariable', 'name' => 'PVValidVariable', 'caption' => 'PVWetter: DWD_PV_LEISTUNG_24H_VALID (Pflicht)', 'validVariableTypes' => [0]],
                ['type' => 'Label', 'caption' => 'Aktuelle Außentemperatur: echter Messwert in °C (bei dir: Sammler\KNX\Skripte\Heizung\Temperatur Steuerung). Für wetterabhängiges Lernen nach Möglichkeit Archivierung einschalten.'],
                ['type' => 'SelectVariable', 'name' => 'OutsideTemperatureVariable', 'caption' => 'Aktuelle Außentemperatur, Messvariable (optional)', 'validVariableTypes' => [1, 2]],
                ['type' => 'Label', 'caption' => 'Wetter-Stundenwerte: nur eine STRING-Variable mit stündlicher Wetterprognose (z. B. Außentemperatur je Stunde) auswählen, NICHT PV-Leistungs-JSON oder SmartCharge-JSON. In 0.1 ist nicht jedes PVWetter-JSON-Format lesbar; 0 erkannte Wetterslots ist noch kein Konfigurationsfehler.'],
                ['type' => 'SelectVariable', 'name' => 'WeatherForecastVariable', 'caption' => 'Wetterprognose als Stunden-JSON (optional)', 'validVariableTypes' => [3]],
                ['type' => 'NumberSpinner', 'name' => 'PvPowerScale', 'caption' => 'PV-Prognose in W umrechnen: normal 1,0', 'digits' => 3],
                ['type' => 'Label', 'caption' => 'PV-Prognose hat bereits forecast_power_w in Watt: Faktor 1. Nur ändern, wenn die Quelle tatsächlich eine andere Einheit verwendet.']
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '3. Elektrische Hausleistung und Messpunkt', 'items' => [
                ['type' => 'Label', 'caption' => 'HAUSLEISTUNG bedeutet die aktuelle GESAMTE elektrische Leistung ALLER Hausverbraucher in W oder kW – einschliesslich Waschmaschine und Trockner. Diese Einzelgeräte werden separat analysiert, aber NICHT zur Hausleistung hinzuaddiert. Beispiel: Kostal / Aktueller Gesamtverbrauch (ID 25505). NICHT PV-Leistung oder Netzbezugsleistung wählen. Für die Prognose sollte der Gesamtverbrauch archiviert sein.'],
                ['type' => 'SelectVariable', 'name' => 'HousePowerVariable', 'caption' => 'HAUSLEISTUNG – aktuelle Gesamt-Verbrauchsleistung, W/kW (Pflicht)', 'validVariableTypes' => [1, 2]],
                ['type' => 'NumberSpinner', 'name' => 'HousePowerScale', 'caption' => 'Hausleistung umrechnen: W = 1, kW = 1000', 'digits' => 3],
                ['type' => 'Label', 'caption' => 'Die Messpunkt-Abgrenzung entscheidet, welche Lasten aus historischen Hauswerten herausgerechnet werden dürfen. Ungeprüft bedeutet aus Sicherheitsgründen KEIN freigegebenes PV-Budget. Modus 2 nur wählen, wenn die WALLBOX-LEISTUNG zusätzlich separat ARCHIVIERT wird und der Hauswert keine Speicherladung enthält.'],
                ['type' => 'Select', 'name' => 'HouseMeasurementMode', 'caption' => 'Welche Verbraucher enthält die Hausleistung? (Pflicht)', 'options' => [
                    ['caption' => 'Noch ungeprüft – kein freies Budget ausgeben', 'value' => 0],
                    ['caption' => 'Hauswert OHNE Wallbox, andere flexible Lasten und Akkuladung', 'value' => 1],
                    ['caption' => 'Hauswert MIT Wallbox, OHNE Akkuladung; Wallbox archiviert', 'value' => 2]
                ]],
                ['type' => 'NumberSpinner', 'name' => 'HistoryDays', 'caption' => 'Hausverbrauch aus den letzten ... Archivtagen lernen', 'minimum' => 2, 'maximum' => 90],
                ['type' => 'NumberSpinner', 'name' => 'FallbackHouseW', 'caption' => 'Ersatz-Grundlast nur ohne Archiv (W; -1 = gesperrt)', 'minimum' => -1],
                ['type' => 'Label', 'caption' => 'NETZBEZUG ist ein SEPARATER Messwert: aktuelle elektrische Netzbezugsleistung, nicht Gesamtverbrauch und nicht Netzenergie in kWh. Bei beidseitiger Netzleistung bedeutet + normalerweise Bezug und - Einspeisung (sonst Faktor -1). Waschmaschine und Trockner werden nur als separate Unterverbraucher erfasst. Wallbox-Istleistung ist ebenfalls getrennt (für Modus 2 archivieren).'],
                ['type' => 'SelectVariable', 'name' => 'GridPowerVariable', 'caption' => 'NETZBEZUG / Netzleistung aktuell in W (+ Bezug, - Einspeisung)', 'validVariableTypes' => [1, 2]],
                ['type' => 'NumberSpinner', 'name' => 'GridPowerScale', 'caption' => 'Netzleistung: Faktor auf Watt, ggf. -1 bei umgekehrtem Vorzeichen', 'digits' => 3],
                ['type' => 'Label', 'caption' => 'WASCHEN/TROCKNEN: Echte elektrische Leistungsvariablen in W auswählen, z. B. Zwischenstecker-Leistung. Keine Energiezähler in kWh und keine Bool-Ein/Aus-Variable. Für historische Programmauswertung dieselben IDs im EnergyAnalyzer zuordnen. Diese Einzelwerte werden NICHT zum gesamten Hausverbrauch addiert.'],
                ['type' => 'SelectVariable', 'name' => 'WasherPowerVariable', 'caption' => 'Waschmaschine – aktuelle elektrische IST-Leistung in W', 'validVariableTypes' => [1, 2]],
                ['type' => 'NumberSpinner', 'name' => 'WasherPowerScale', 'caption' => 'Waschmaschine – Faktor auf Watt (W=1; kW=1000)', 'digits' => 3],
                ['type' => 'SelectVariable', 'name' => 'DryerPowerVariable', 'caption' => 'Trockner – aktuelle elektrische IST-Leistung in W', 'validVariableTypes' => [1, 2]],
                ['type' => 'NumberSpinner', 'name' => 'DryerPowerScale', 'caption' => 'Trockner – Faktor auf Watt (W=1; kW=1000)', 'digits' => 3],
                ['type' => 'SelectVariable', 'name' => 'WallboxPowerVariable', 'caption' => 'Aktuelle Wallbox-Leistung in W (bei Modus 2 auch Archiv)', 'validVariableTypes' => [1, 2]]
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '4. Wärmepumpe, Warmwasser und Heizkreis', 'items' => [
                ['type' => 'Label', 'caption' => 'Bei dir bereitet EINE Wärmepumpe Heizung und Warmwasser. Die elektrische Aufnahme liegt geschätzt bei 2000 W; sie wird NICHT pauschal zur bereits gemessenen Hausleistung addiert. Temperaturvariablen helfen derzeit bei der Prognosegewichtung.'],
                ['type' => 'SelectVariable', 'name' => 'HotWaterTemperatureVariable', 'caption' => 'Warmwasser-IST: KNX > Wärmepumpe > WW Ist', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'HotWaterTargetVariable', 'caption' => 'Warmwasser-SOLL: KNX > Wärmepumpe > WW Soll', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'FlowTemperatureVariable', 'caption' => 'Vorlauf-IST: KNX > Wärmepumpe > HK1 Vorlauf Ist', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'ReturnTemperatureVariable', 'caption' => 'Rücklauf-IST: KNX > Wärmepumpe > HK1 Rücklauf Ist', 'validVariableTypes' => [1, 2]],
                ['type' => 'Label', 'caption' => 'Optional: BOOLEAN-Variable, die wirklich anzeigt, ob der VERDICHTER gerade läuft. Keine Freigabe-, Betriebsarten- oder Heizungs-Ein/Aus-Variable verwenden, falls diese etwas anderes bedeutet.'],
                ['type' => 'SelectVariable', 'name' => 'HeatPumpRunVariable', 'caption' => 'Verdichter läuft: true/false (optional)', 'validVariableTypes' => [0]],
                ['type' => 'NumberSpinner', 'name' => 'HeatingPowerW', 'caption' => 'Elektrische WP-Leistung bei Lauf (geschätzt: 2000 W)', 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'HotWaterTargetC', 'caption' => 'Ersatz-WW-Sollwert, falls keine Sollwertvariable (°C)', 'digits' => 1],
                ['type' => 'Label', 'caption' => 'KNX-Skalierung DEINER bisher gemessenen Rohwerte: WW Ist 428,8 -> 42,88 °C; WW Soll 469,76 -> 46,976 °C; Vorlauf 437,76 -> 43,776 °C; Rücklauf 412,8 -> 41,28 °C. Darum je Faktor 0,1. Zeigt eine Variable bereits echte °C, Faktor auf 1 ändern.'],
                ['type' => 'NumberSpinner', 'name' => 'HotWaterTemperatureScale', 'caption' => 'Umrechnung Warmwasser IST: Rohwert x Faktor', 'digits' => 3],
                ['type' => 'NumberSpinner', 'name' => 'HotWaterTargetScale', 'caption' => 'Umrechnung Warmwasser SOLL: Rohwert x Faktor', 'digits' => 3],
                ['type' => 'NumberSpinner', 'name' => 'FlowTemperatureScale', 'caption' => 'Umrechnung Vorlauf: Rohwert x Faktor', 'digits' => 3],
                ['type' => 'NumberSpinner', 'name' => 'ReturnTemperatureScale', 'caption' => 'Umrechnung Rücklauf: Rohwert x Faktor', 'digits' => 3],
                ['type' => 'Label', 'caption' => 'Für ein lernendes thermisches Profil die Archivierung von Außentemperatur, WW-Ist und Vorlauf aktivieren. Fehlende Historie ist kein Fehler beim ersten Start.']
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '5. Stationärer Batteriespeicher (BYD)', 'items' => [
                ['type' => 'Label', 'caption' => 'Da ein BYD-Akku vorhanden ist, die Option "KEIN Speicher" NICHT markieren. Der Ladestand ist eine Zahl in PROZENT (z. B. 14), keine Kapazität in kWh. Lade-/Entladeleistung ist in dieser Version nur Diagnose.'],
                ['type' => 'SelectVariable', 'name' => 'BatterySocVariable', 'caption' => 'BYD Ladezustand Batterie (SoC, 0 bis 100 %)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'BatteryPowerVariable', 'caption' => 'BYD Leistung Akku in W (nur Diagnose)', 'validVariableTypes' => [1, 2]],
                ['type' => 'CheckBox', 'name' => 'NoStationaryStorage', 'caption' => 'NUR bei Anlagen OHNE stationären Akku bestätigen'],
                ['type' => 'CheckBox', 'name' => 'BatteryPlanningEnabled', 'caption' => 'PV-Prioritätsladung des vorhandenen Akkus in Prognose einplanen'],
                ['type' => 'NumberSpinner', 'name' => 'BatteryCapacityKWh', 'caption' => 'NUTZBARE BYD-Akkukapazität in kWh (nicht Ladezustand!)', 'digits' => 2, 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'BatteryTargetSoc', 'caption' => 'Gewünschter Akku-Ladestand durch PV in %', 'digits' => 1, 'minimum' => 0, 'maximum' => 100],
                ['type' => 'NumberSpinner', 'name' => 'BatteryMaxChargeW', 'caption' => 'Maximale erlaubte Akku-Ladeleistung in W (nicht kW)', 'minimum' => 0],
                ['type' => 'Label', 'caption' => 'Kapazität und Ladeleistung nach realen Gerätewerten eintragen. Bis die Speicherplanung plausibel eingerichtet ist, gibt es aus Sicherheitsgründen kein freigegebenes Flex-Budget. Modell ist vereinfacht; kein verbindlicher Speicherladefahrplan.']
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '6. EcoFlow Stream 5000 AC (2 Geräte = EINE Gruppe)', 'items' => [
                ['type' => 'Label', 'caption' => 'Die beiden EcoFlow-Geräte werden über das Modbus-Gerät Stream 5000 AC 1 als SYSTEMWERTE zusammengefasst. Bitte KEINE beiden Einzelgeräte zusätzlich zu den Summenwerten eintragen. EcoFlow-Gruppe erst aktivieren, wenn nutzbare Gesamtkapazität und Ladegrenze bekannt sind.'],
                ['type' => 'SelectVariable', 'name' => 'EcoflowSocVariable', 'caption' => 'EcoFlow System-Batterieladezustand (%), Screenshot-ID 37117', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowPowerVariable', 'caption' => 'EcoFlow Batterieleistung (+ Entladen, - Laden), Screenshot-ID 33779; nur Diagnose', 'validVariableTypes' => [1, 2]],
                ['type' => 'Label', 'caption' => 'NEU: EcoFlow Systemwerte sind Summenwerte der gesamten Gruppe. WR-Wirkleistung und Batterieleistung haben unterschiedliche Vorzeichen. Alle nachfolgenden System-/Regelvariablen dienen nur der DIAGNOSE – sie werden niemals beschrieben und NICHT zur Hauslast addiert.'],
                ['type' => 'SelectVariable', 'name' => 'EcoflowBatteryChargeSignVariable', 'caption' => 'ID 46850 Batterieleistung (+ Laden, - Entladen) – Gegensignal zu ID 33779', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowAcPowerVariable', 'caption' => 'ID 31330 WR-Wirkleistung (+ Abgabe, - Bezug), W', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowHousePowerVariable', 'caption' => 'ID 33235 System-Hausverbrauch (Messpunkt erst prüfen), W', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowGridPowerVariable', 'caption' => 'ID 45106 System-Netzleistung (+ Bezug, - Einspeisung), W', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowPvPowerVariable', 'caption' => 'ID 39685 EcoFlow-interne PV-Leistung (nicht Kostal-Gesamt-PV), W', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowAcReactivePowerVariable', 'caption' => 'ID 12617 WR-Blindleistung, var (Diagnose)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowDeviceCountVariable', 'caption' => 'ID 50124 Anzahl Systemgeräte (z. B. 2)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowOnlineCountVariable', 'caption' => 'ID 49679 Anzahl Geräte online', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowErrorCountVariable', 'caption' => 'ID 12961 Anzahl Systemfehler', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowGroupIdVariable', 'caption' => 'ID 52865 Gruppenerkennung (Firmware-abhängig)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowFirmwareRawVariable', 'caption' => 'ID 54358 Firmware-Rohwert', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowFirmwareVersionVariable', 'caption' => 'ID 45167 Firmware-Version (String)', 'validVariableTypes' => [3]],
                ['type' => 'NumberSpinner', 'name' => 'EcoflowCapacityKWh', 'caption' => 'Nutzbare GESAMTKAPAZITÄT beider EcoFlow-Geräte in kWh', 'digits' => 2, 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'EcoflowTargetSoc', 'caption' => 'EcoFlow Ziel-SoC in %', 'digits' => 1, 'minimum' => 0, 'maximum' => 100],
                ['type' => 'NumberSpinner', 'name' => 'EcoflowMaxChargeW', 'caption' => 'Maximale GEMEINSAME Ladeleistung beider EcoFlow-Geräte in W', 'minimum' => 0],
                ['type' => 'CheckBox', 'name' => 'EcoflowPlanningEnabled', 'caption' => 'EcoFlow-Gruppe in PV-Prioritätsladeplanung berücksichtigen (erst nach vollständiger Konfiguration)'],
                ['type' => 'Label', 'caption' => 'Nur lesen: Modbus-Regel- und Leistungsgrenzwerte (bei dir bisher oft 0 / nie aktualisiert). NICHT für die Prognose als gemessene Istleistung verwenden. Die Auswahl verändert KEINE Einstellungen am EcoFlow-Gerät.'],
                ['type' => 'SelectVariable', 'name' => 'EcoflowExternalControlVariable', 'caption' => 'ID 32382 Aktiver externer Regelpunkt (Rohwert)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowBatterySetpointVariable', 'caption' => 'ID 20545 Batterie-Regelsollleistung (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowMeterSetpointVariable', 'caption' => 'ID 44317 Zähler-Regelsollleistung (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowInverterSetpointVariable', 'caption' => 'ID 15195 WR-Regelsollleistung (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowGridSetpointVariable', 'caption' => 'ID 10861 Netzanschluss-Regelsollleistung (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowInputLimit1Variable', 'caption' => 'ID 59905 Eingangsleistungsgrenze 1 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowOutputLimit1Variable', 'caption' => 'ID 38073 Ausgangsleistungsgrenze 1 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowInputLimit2Variable', 'caption' => 'ID 48992 Eingangsleistungsgrenze 2 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowOutputLimit2Variable', 'caption' => 'ID 29750 Ausgangsleistungsgrenze 2 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowInputLimit3Variable', 'caption' => 'ID 52961 Eingangsleistungsgrenze 3 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowOutputLimit3Variable', 'caption' => 'ID 21710 Ausgangsleistungsgrenze 3 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowInputLimit4Variable', 'caption' => 'ID 14419 Eingangsleistungsgrenze 4 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'EcoflowOutputLimit4Variable', 'caption' => 'ID 38330 Ausgangsleistungsgrenze 4 (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'Label', 'caption' => 'NICHT als Hausverbrauch oder separate PV-Quelle zuordnen: System-Hausverbrauch (ID 33235), System-Netzleistung (ID 45106), System-PV-Leistung (ID 39685) oder WR-Wirkleistung (ID 31330), solange ihre Messpunkt-Abgrenzung ungeklärt ist. Sie können Werte des Gesamtsystems duplizieren.']
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '7. EnergyAnalyzer – lernende Hausverbrauchsprognose', 'items' => [
                ['type' => 'Label', 'caption' => 'Die EnergyAnalyzer-Instanz bereitet historische Stundenprofile vor. Nur lesen, KEIN direktes Durchsuchen der mehrjaehrigen Archive bei der Prognose. Das Modell wird nur genutzt, wenn es mindestens 90 Tage umfasst, hoechstens X Tage alt ist und genuegend Vergleichsstunden vorhanden sind. Bei unzureichenden Daten bleibt automatisch das bisherige Kurzzeitmodell aktiv.'],
                ['type' => 'SelectInstance', 'name' => 'EnergyAnalyzerInstance', 'caption' => 'Instanz Symcon EnergyAnalyzer (gleiche GitHub-Modulbibliothek)'],
                ['type' => 'CheckBox', 'name' => 'UseAnalyzerForecast', 'caption' => 'Gelerntes Modell in Stundenprognose einbeziehen (erst nach Prüfung aktivieren)'],
                ['type' => 'NumberSpinner', 'name' => 'AnalyzerMinSamples', 'caption' => 'Mindestens passende Archivstunden je Kalenderprofil (bei Bedarf sichere Verbreiterung)', 'minimum' => 3, 'maximum' => 100],
                ['type' => 'NumberSpinner', 'name' => 'AnalyzerMaxAgeDays', 'caption' => 'Maximales Alter der bis zuletzt analysierten Archivdaten (Tage)', 'minimum' => 1, 'maximum' => 180],
                ['type' => 'NumberSpinner', 'name' => 'AnalyzerBlendPercent', 'caption' => 'Gewichtung Lernmodell gegenüber Kurzzeitprofil (%)', 'minimum' => 0, 'maximum' => 100],
                ['type' => 'Label', 'caption' => 'HAUSMODUS 1: Aus historischem Gesamt-Hausprofil. HAUSMODUS 2 (Haus inklusive Wallbox): EnergyAnalyzer muss die WALLBOX-Leistung ebenfalls archiviert haben. Für das Lernmodell wird pro historische Stunde dieselbe Wallboxleistung von der Hausleistung abgezogen; andernfalls bleibt die bisherige Prognose bestehen. Waschmaschine/Trockner sind im Hausprofil enthalten und werden NICHT nochmals addiert.'],
                ['type' => 'Label', 'caption' => 'V0.3.5: Bei zu wenigen gleichartigen Monatsstunden kann ein breiteres Kalenderprofil aus ausschließlich gemeinsamen Haus-/Wallbox-Stunden genutzt werden. Das Modell wird dann besonders vorsichtig gewichtet. In der Diagnose stehen gepaarte Archivstunden und verwendete Profile.'],
                ['type' => 'Label', 'caption' => 'Wetterkorrektur nur bei verlässlicher Prognose für die jeweilige Stunde. Temperaturwerte der Wärmepumpe sind aktuell Diagnose und dienen später dem genaueren WP-Modell; pauschal 2000 W auf die Hauslast aufschlagen ist falsch.'],
            ]],
            ['type' => 'ExpansionPanel', 'caption' => '8. Prognose, Sicherheit und SmartCharge', 'items' => [
                ['type' => 'NumberSpinner', 'name' => 'SafetyMarginW', 'caption' => 'Zusätzliche Sicherheitsreserve von der PV-Leistung (W)', 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'UpdateMinutes', 'caption' => 'Automatisch neu berechnen alle ... Minuten', 'minimum' => 5, 'maximum' => 60],
                ['type' => 'NumberSpinner', 'name' => 'ForecastHours', 'caption' => 'Prognosehorizont in Stunden (maximal 24)', 'minimum' => 1, 'maximum' => 24],
                ['type' => 'Label', 'caption' => 'SmartCharge fragt mit einer Verbraucherkennung an; Standard ist "smartcharge-main". Weitere IDs bei Bedarf mit Komma trennen. Das Modul schaltet selbst keine Wallbox.'],
                ['type' => 'ValidationTextBox', 'name' => 'AllowedConsumers', 'caption' => 'Erlaubte Verbraucher-IDs, z. B. smartcharge-main']
            ]]
        ];
        $elements[] = ['type' => 'ExpansionPanel', 'caption' => '9. Wärmepumpen-Stundenausblick (Simulation, v0.3.12)', 'items' => [
            ['type'=>'Label', 'caption'=>'Rein lesende Korrelation der abgeschlossenen Heizungs-Stundenanalyse mit zukünftiger DWD-Außentemperatur und Tageszeit. Der Anteil der Heizindikatoren ist KEINE gemessene Verdichter-Einschaltwahrscheinlichkeit. Nur bei genügend historischen Stunden wird eine Aussage angezeigt. Elektrische Referenzen stammen aus bestätigten Heizzyklen und sind als pro Ereignis, nicht pro Stunde, gekennzeichnet. KEIN Wärmepumpen-Aufschlag in der Haus-/PV-/SmartCharge-Prognose.'],
            ['type'=>'CheckBox','name'=>'HeatingOutlookEnabled','caption'=>'Stündliche Wärmekontext-Vorschau zusammen mit der normalen Prognose berechnen (nur lesen)'],
            ['type'=>'NumberSpinner','name'=>'HeatingOutlookMinContextHours','caption'=>'Mindestens eindeutig klassifizierte historische Heiz-/Ruhe-Stunden pro Temperatur-/Tageszeitgruppe','minimum'=>20,'maximum'=>500],
            ['type'=>'NumberSpinner','name'=>'HeatingOutlookMinElectricCycles','caption'=>'Mindestens elektrisch bestätigte Heizzyklen für eine Leistungs-/Energiereferenz','minimum'=>3,'maximum'=>100],
            ['type'=>'NumberSpinner','name'=>'HeatingOutlookMaxAgeDays','caption'=>'Maximales Alter der abgeschlossenen Heizungs-Stundenanalyse (Tage)','minimum'=>1,'maximum'=>365],
            ['type'=>'Label','caption'=>'Diese Diagnose vergleicht historische klare Heiz- und Ruheindikatoren; unklare Stunden werden NICHT als Ruhe gewertet. Für automatisches Korrigieren der Hausprognose ist erst ein separater Vorhersage-Ist-Qualitätsnachweis nötig.']
        ]];
        $elements[] = ['type' => 'ExpansionPanel', 'caption' => '8. Prognosequalität: Vorhersage gegen Archiv (NEU 0.3.5)', 'items' => [
            ['type' => 'Label', 'caption' => 'Stundenprognosen werden vor Stundenbeginn dauerhaft gespeichert und nach Stundenende mit dem Archiv verglichen. 1h, 6h und 24h Vorlauf; keine Rückrechnung mit später bekannten Messwerten. Bis die ersten Stunden abgelaufen sind, bleibt die Auswertung leer.'],
            ['type' => 'CheckBox', 'name' => 'QualityTrackingEnabled', 'caption' => 'Prognosequalität mitschreiben und abgeschlossene Stunden bewerten'],
            ['type' => 'NumberSpinner', 'name' => 'QualityRetentionDays', 'caption' => 'Historie behalten (Tage, 3 bis 60)', 'minimum' => 3, 'maximum' => 60],
            ['type' => 'NumberSpinner', 'name' => 'QualityArchiveDelayMinutes', 'caption' => 'Archiv nach Stundenende reifen lassen (Minuten, 5 bis 120)', 'minimum' => 5, 'maximum' => 120],
            ['type' => 'Label', 'caption' => 'PV-Istvergleich benötigt eine archivierte PV-Istleistungsvariable (optional bei dir ID 26684). Haus-Istvergleich bei Modus MIT Wallbox nur, wenn die tatsächliche Wallbox-Leistung ebenfalls passend archiviert ist. Fehlen Werte, wird keine fiktive Null angenommen. Die Prüfung verändert weder Archiv noch Wallbox.'],
            ['type' => 'Label', 'caption' => 'Unter Werkzeuge: Qualität anzeigen, Stunden jetzt vergleichen und NUR diese Qualitäts-Historie bewusst zurücksetzen. Der historische EnergyAnalyzer-Lernfortschritt bleibt dabei erhalten.']
        ]];
        $elements[] = ['type' => 'ExpansionPanel', 'caption' => '10. PV-Startzeitfenster fuer Waschmaschine und Trockner', 'items' => [
            ['type' => 'Label', 'caption' => 'Rein lesende Empfehlung: vergleicht vorhandene 15-Minuten-Programmprofile des EnergyAnalyzers mit bereits prognostiziertem freiem PV-Budget. Beide Geraete werden einzeln bewertet, NICHT gleichzeitig reserviert oder geschaltet. Verfuegbare PV kann ausserdem durch SmartCharge belegt werden. Eine fehlende Prognose ergibt KEINE erfundene Empfehlung.'],
            ['type' => 'NumberSpinner', 'name' => 'RecommendationMinCycles', 'caption' => 'Mindestens erkannte Programme je Geraet (3 bis 200)', 'minimum' => 3, 'maximum' => 200],
            ['type' => 'NumberSpinner', 'name' => 'RecommendationExtraReserveW', 'caption' => 'Zusaetzlicher Puffer gegenueber dem SEM-PV-Budget (W)', 'minimum' => 0, 'maximum' => 3000, 'digits' => 0],
            ['type' => 'Label', 'caption' => 'Die aus dem Hausprofil gelernte gelegentliche Wasch-/Trocknerlast ist bereits Teil des Haushaltsgrundverbrauchs; der Vergleich ist daher zunaechst konservativ. Das Ergebnis ist weder eine Stromkosten- noch eine Netzbezugszusage.']
        ]];
        $actions = [
            ['type' => 'Button', 'caption' => 'Quellenvorschläge anzeigen (ohne Änderungen)', 'onClick' => 'echo SEM_Discover($id);'],
            ['type' => 'Button', 'caption' => 'Gefundene Standardquellen JETZT übernehmen (Bestätigung)', 'onClick' => 'echo SEM_AdoptSuggestions($id);'],
            ['type' => 'Button', 'caption' => 'Prognose jetzt neu berechnen', 'onClick' => 'echo SEM_Recalculate($id);'],
            ['type' => 'Button', 'caption' => 'Diagnose anzeigen', 'onClick' => 'echo SEM_GetDiagnostics($id);'],
            ['type' => 'Button', 'caption' => 'Lernmodell-Status anzeigen', 'onClick' => 'echo SEM_GetAnalyzerStatus($id);'],
            ['type' => 'Button', 'caption' => 'Wärmepumpen-Stundenausblick anzeigen (nur Diagnose)', 'onClick' => 'echo SEM_GetHeatingOutlook($id);'],
            ['type' => 'Button', 'caption' => 'Prognosequalität anzeigen (ohne neue Archivabfrage)', 'onClick' => 'echo SEM_GetForecastQualityReport($id);'],
            ['type' => 'Button', 'caption' => 'Abgeschlossene Stunden jetzt vergleichen', 'onClick' => 'echo SEM_EvaluateForecastQuality($id);'],
            ['type' => 'Button', 'caption' => 'PV-Startzeitfenster fuer Waschmaschine und Trockner neu berechnen', 'onClick' => 'echo SEM_UpdateApplianceRecommendations($id);'],
            ['type' => 'Button', 'caption' => 'HTML-SDK-Dashboard: letzten Fehler anzeigen', 'onClick' => 'echo SEM_GetDashboardTransportDiagnostics($id);']
        ];
        return json_encode(SEMFormLayout::manager($elements, $actions), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Fallback when the HTML-SDK transport itself fails. Callable from the instance form. */
    public function GetDashboardTransportDiagnostics(): string
    {
        return json_encode([
            'module' => 'EnergyManager',
            'instanceId' => $this->InstanceID,
            'serverTime' => time(),
            'lastUiError' => json_decode($this->GetBuffer('UiLastError'), true),
            'hint' => 'Falls Kachel-Buttons nur Fehler zeigen, in der Instanz unter Debug nach Dashboard-Fehler/Dashboard-Transport suchen.'
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** Initial content of the IP-Symcon 9.1 HTML SDK tile. */
    public function GetVisualizationTile(): string
    {
        return SEMVisualDashboard::render('manager', $this->DashboardState());
    }

    /** Compact data for the tile, never triggers expensive archive requests. */
    public function DashboardOverview(): array
    {
        $diag = json_decode($this->GetBuffer('Diagnostics'), true);
        $forecast = json_decode($this->GetBuffer('Snapshot'), true);
        $diag = is_array($diag) ? $diag : [];
        $forecast = is_array($forecast) ? $forecast : ['status'=>'not_started', 'slots'=>[], 'issues'=>[]];
        // Fresh local variables only; no archive scan when a viewer refreshes the tile.
        $live = [
            'measuredAt' => time(),
            'pvPowerW' => $this->numberValue($this->ReadPropertyInteger('PvCurrentVariable'), $this->ReadPropertyFloat('PvCurrentScale')),
            'houseTotalW' => $this->numberValue($this->ReadPropertyInteger('HousePowerVariable'), $this->ReadPropertyFloat('HousePowerScale')),
            'gridPowerW' => $this->numberValue($this->ReadPropertyInteger('GridPowerVariable'), $this->ReadPropertyFloat('GridPowerScale')),
            'washerW' => $this->numberValue($this->ReadPropertyInteger('WasherPowerVariable'), $this->ReadPropertyFloat('WasherPowerScale')),
            'dryerW' => $this->numberValue($this->ReadPropertyInteger('DryerPowerVariable'), $this->ReadPropertyFloat('DryerPowerScale')),
            'batterySoc' => $this->numberValue($this->ReadPropertyInteger('BatterySocVariable')),
            'batteryPowerW' => $this->numberValue($this->ReadPropertyInteger('BatteryPowerVariable')),
            'ecoflowSoc' => $this->numberValue($this->ReadPropertyInteger('EcoflowSocVariable')),
            'ecoflowPowerW' => $this->numberValue($this->ReadPropertyInteger('EcoflowPowerVariable')),
            'wallboxW' => $this->numberValue($this->ReadPropertyInteger('WallboxPowerVariable'))
        ];
        return ['analyzer'=>$diag['analyzer'] ?? ['status'=>'not_checked'],
            'diagnostic'=>$diag, 'snapshot'=>$forecast, 'current'=>$live,
            'quality'=>$this->readQualityReportCached(),
            'applianceRecommendations'=>$this->cachedApplianceRecommendations(),
            'heatingOutlook'=>json_decode($this->GetHeatingOutlook(), true),
            'uiLastError'=>json_decode($this->GetBuffer('UiLastError'), true)];
    }

    /** Lightweight snapshot for 15-second UI refresh (never reads the archive or form). */
    public function DashboardState(): array
    {
        return SEMVisualDashboard::buildState('manager', $this->InstanceID,
            $this->GetConfigurationForm(), $this->DashboardOverview());
    }

    /** The HTML SDK allows mixed values; JSON text is used to make the wire format deterministic. */
    private function sendDashboardPacket(array $packet): void
    {
        $wire = json_encode($packet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $this->UpdateVisualizationValue($wire);
    }

    /** Called only by the authenticated Symcon HTML SDK, never by external web hooks. */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        $action = 'unknown';
        $requestId = '';
        try {
            if ($Ident !== 'SEM_Dashboard') {
                throw new InvalidArgumentException('Unbekannter Dashboard-Ident: ' . $Ident);
            }
            $request = SEMVisualDashboard::parseRequest($Value);
            $action = $request['action'];
            $requestId = SEMVisualDashboard::requestId($request);
            $response = match ($action) {
                'refresh' => ['status'=>'ok'],
                'ping' => ['status'=>'ok', 'instanceId'=>$this->InstanceID,
                    'serverTime'=>time(), 'note'=>'HTML-SDK-Kommunikation erfolgreich'],
                'search' => SEMVisualDashboard::searchObjects('manager', $this->GetConfigurationForm(), $request),
                'save' => SEMVisualDashboard::saveConfiguration($this->InstanceID, 'manager',
                    $this->GetConfigurationForm(), $request),
                'discover' => json_decode($this->Discover(), true, 512, JSON_THROW_ON_ERROR),
                'adopt' => ($request['confirmed'] ?? false) === true
                    ? json_decode($this->AdoptSuggestions(), true, 512, JSON_THROW_ON_ERROR)
                    : throw new InvalidArgumentException('Übernahme muss bestätigt werden'),
                'recalculate' => json_decode($this->Recalculate(), true, 512, JSON_THROW_ON_ERROR),
                'diagnostics' => json_decode($this->GetDiagnostics(), true, 512, JSON_THROW_ON_ERROR),
                'analyzerStatus' => json_decode($this->GetAnalyzerStatus(), true, 512, JSON_THROW_ON_ERROR),
                'heatingOutlook' => json_decode($this->GetHeatingOutlook(), true, 512, JSON_THROW_ON_ERROR),
                'qualityReport' => json_decode($this->GetForecastQualityReport(), true, 512, JSON_THROW_ON_ERROR),
                'evaluateQuality' => json_decode($this->EvaluateForecastQuality(), true, 512, JSON_THROW_ON_ERROR),
                'applianceRecommendations' => json_decode($this->UpdateApplianceRecommendations(), true, 512, JSON_THROW_ON_ERROR),
                'resetQuality' => ($request['confirmed'] ?? false) === true
                    ? json_decode($this->ResetForecastQuality(), true, 512, JSON_THROW_ON_ERROR)
                    : throw new InvalidArgumentException('Qualitätshistorie zurücksetzen muss bestätigt werden'),
                default => throw new InvalidArgumentException('Nicht zugelassener Befehl: ' . $action)
            };

            // Manual refresh and a successful settings change require the full form state.
            // Automatic polling ONLY sends cached results/current values, not the entire form.
            $full = ($action === 'save' || $action === 'adopt'
                || ($action === 'refresh' && ($request['full'] ?? false) === true));
            $packet = [
                'type' => $full ? 'state' : 'overview',
                'action' => $action,
                'requestId' => $requestId,
                'serverTime' => time(),
                'response' => $response,
                'message' => 'Aktion abgeschlossen: ' . $action
            ];
            $this->SetBuffer('UiLastError', '');
            if ($full) {
                $packet['state'] = $this->DashboardState();
            } else {
                $packet['overview'] = $this->DashboardOverview();
            }
            $this->SetBuffer('UiLastError', '');
            $this->sendDashboardPacket($packet);
        } catch (Throwable $e) {
            // Return details to the tile rather than showing only a generic Symcon error.
            $details = [
                'exception' => get_class($e),
                'location' => basename($e->getFile()) . ':' . $e->getLine(),
                'action' => $action,
                'instanceId' => $this->InstanceID
            ];
            $message = trim($e->getMessage()) ?: 'Unbekannter Modulfehler';
            $this->SetBuffer('UiLastError', json_encode(['message'=>$message,'details'=>$details],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            if (method_exists($this, 'SendDebug')) {
                $this->SendDebug('Dashboard-Fehler', $action . ': ' . $message
                    . ' (' . $details['location'] . ')', 0);
            }
            try {
                $this->sendDashboardPacket([
                    'type' => 'error', 'requestId' => $requestId,
                    'action' => $action, 'serverTime' => time(),
                    'message' => $message, 'details' => $details
                ]);
            } catch (Throwable $transportError) {
                if (method_exists($this, 'SendDebug')) {
                    $this->SendDebug('Dashboard-Transport', $transportError->getMessage(), 0);
                }
                if (function_exists('IPS_LogMessage')) {
                    IPS_LogMessage('EnergyManager UI', $action . ': ' . $message
                        . ' | Transport: ' . $transportError->getMessage());
                }
            }
        }
    }

    private function pushDashboardState(): void
    {
        if (!method_exists($this, 'UpdateVisualizationValue')) { return; }
        // A recalculation/analysis started in the instance configuration also refreshes
        // open tiles, without resetting their unsaved form inputs.
        try {
            $this->sendDashboardPacket([
                'type' => 'overview', 'action' => 'background',
                'serverTime' => time(), 'overview' => $this->DashboardOverview()
            ]);
        } catch (Throwable $e) {
            if (method_exists($this, 'SendDebug')) {
                $this->SendDebug('Dashboard-Aktualisierung', $e->getMessage(), 0);
            }
        }
    }

    /** Read only: never triggers calculation, archiving or calls to another module. */
    public function GetForecast(string $consumerId): string
    {
        $consumerId = trim($consumerId);
        $allowed = array_filter(array_map('trim', explode(',', $this->ReadPropertyString('AllowedConsumers'))));
        if ($consumerId === '' || !in_array($consumerId, $allowed, true)) {
            return $this->json($this->unavailable($consumerId !== '' ? $consumerId : 'unknown', 'unknown_consumer'));
        }
        $value = $this->GetBuffer('Snapshot');
        if ($value === '') {
            return $this->json($this->unavailable($consumerId, 'not_calculated'));
        }
        $snapshot = json_decode($value, true);
        if (!is_array($snapshot)) {
            return $this->json($this->unavailable($consumerId, 'invalid_cache'));
        }
        if (($snapshot['status'] ?? 'unavailable') === 'unavailable') {
            $snapshot['consumerId'] = $consumerId;
            return $this->json($snapshot);
        }
        if (time() >= (int) ($snapshot['validUntil'] ?? 0)) {
            return $this->json($this->unavailable($consumerId, 'forecast_expired', $snapshot));
        }
        $snapshot['consumerId'] = $consumerId;
        return $this->json($snapshot);
    }

    public function GetDiagnostics(): string
    {
        $raw = $this->GetBuffer('Diagnostics');
        return $raw !== '' ? $raw : $this->json(['status' => 'not_calculated', 'note' => 'Recalculate ausführen.']);
    }

    /** Last forecast's Analyzer use, no recomputation and no archive access. */
    public function GetAnalyzerStatus(): string
    {
        $diag = json_decode($this->GetBuffer('Diagnostics'), true);
        return $this->json(is_array($diag) ? ($diag['analyzer'] ?? ['status'=>'not_checked'])
            : ['status'=>'not_checked','note'=>'Zuerst Prognose neu berechnen.']);
    }

    /** Get a cached Analyzer model once per scheduled forecast, never during a UI refresh. */
    private function readAnalyzerModel(int $now): array
    {
        $id = $this->ReadPropertyInteger('EnergyAnalyzerInstance');
        $enabled = $this->ReadPropertyBoolean('UseAnalyzerForecast');
        $info = ['status'=>'disabled', 'enabled'=>$enabled, 'instanceId'=>$id,
            'usedSlots'=>0, 'weatherAdjustedSlots'=>0, 'modelAgeDays'=>null,
            'modelScope'=>null, 'rejectionReason'=>null];
        if (!$enabled) { return [null, $info]; }
        if ($id <= 0 || !function_exists('IPS_InstanceExists') || !IPS_InstanceExists($id)) {
            $info['status']='fallback'; $info['rejectionReason']='analyzer_instance_missing';
            return [null, $info];
        }
        if (!function_exists('SEA_GetForecastModel')) {
            $info['status']='fallback'; $info['rejectionReason']='analyzer_export_missing';
            return [null, $info];
        }
        try {
            $model = json_decode(SEA_GetForecastModel($id), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $info['status']='fallback'; $info['rejectionReason']='analyzer_read_failed';
            $info['error']=$e->getMessage();
            return [null, $info];
        }
        if (!is_array($model) || (int)($model['schemaVersion'] ?? 0) !== 1) {
            $info['status']='fallback'; $info['rejectionReason']='analyzer_schema_unknown';
            return [null, $info];
        }
        if (($model['status'] ?? '') === 'migration_required') {
            $info['status'] = 'fallback';
            $info['rejectionReason'] = 'analyzer_rebuild_required_wallbox_installation';
            $info['note'] = $model['note'] ?? null;
            return [null, $info];
        }
        $scope = match ($this->ReadPropertyInteger('HouseMeasurementMode')) {
            1 => 'houseTotal', 2 => 'houseWithoutWallbox', default => null
        };
        $info['modelScope']=$scope;
        $processedUntil = (int)($model['processedUntil'] ?? 0);
        $start = (int)($model['analysisStart'] ?? 0);
        $info['modelAgeDays']=$processedUntil>0?round(($now-$processedUntil)/86400,1):null;
        $info['trainedHouseHours']=(int)($model['houseSamples'] ?? 0);
        $cleanScope = $model['scopes']['houseWithoutWallbox'] ?? [];
        $info['normalizedHouseHours']=(int)($cleanScope['pairedHours'] ?? 0);
        $info['preWallboxHours']=(int)($cleanScope['preInstallationHours'] ?? 0);
        $info['pairedWallboxHours']=(int)($cleanScope['measuredWallboxHours'] ?? $cleanScope['pairedHours'] ?? 0);
        $info['missingWallboxHoursAfterInstallation']=(int)($cleanScope['missingAfterInstallationHours'] ?? 0);
        $info['wallboxInstallation'] = $cleanScope['installation'] ?? null;
        $info['normalizedCoveragePercent'] = $info['trainedHouseHours'] > 0
            ? round(100.0*$info['normalizedHouseHours'] / $info['trainedHouseHours'], 1) : 0.0;
        $info['pairedCoverageOfTotalPercent'] = $info['trainedHouseHours'] > 0
            ? round(100.0*$info['pairedWallboxHours'] / $info['trainedHouseHours'], 1) : 0.0;
        $info['pairedCoverageLimited'] = $scope === 'houseWithoutWallbox'
            && $info['normalizedHouseHours'] < 24*30; // <30 days of actual paired samples
        $info['fallbackProfilesUsed'] = [];
        // Report ALL known blockers, even if the primary rejection is stale history.
        $info['wallboxHistoryMissing'] = $scope === 'houseWithoutWallbox'
            && $info['normalizedHouseHours'] === 0;
        $info['wallboxCurrentVariableId'] = $this->ReadPropertyInteger('WallboxPowerVariable');
        $wallboxSourceIds = $model['sourceIds']['WallboxPower'] ?? [];
        $info['wallboxArchiveSourceIds'] = is_array($wallboxSourceIds)
            ? array_values(array_map('intval', $wallboxSourceIds)) : [];
        if ($scope === null) { $info['rejectionReason']='house_measurement_mode_not_confirmed'; }
        elseif ($processedUntil <= 0 || $processedUntil > $now+3600 || $start <= 0
            || $processedUntil - $start < 90*86400) {
            $info['rejectionReason']='not_enough_historical_period';
        } elseif ($now-$processedUntil > max(1,min(180,$this->ReadPropertyInteger('AnalyzerMaxAgeDays'))) * 86400) {
            $info['rejectionReason']='analyzer_history_outdated';
        } elseif (empty($model['scopes'][$scope]['calendar'])) {
            $info['rejectionReason']=$scope==='houseWithoutWallbox'
                ?'archived_wallbox_missing_or_not_aligned':'house_profile_missing';
        }
        // Only combine historical profiles with the CURRENT matching physical
        // measurement point. Historic replacement IDs are allowed by the Analyzer.
        $ids = $model['sourceIds'] ?? [];
        if ($info['rejectionReason'] === null && is_array($ids) && $ids !== []) {
            $houseIds = array_map('intval', is_array($ids['HousePower'] ?? null) ? $ids['HousePower'] : []);
            if (!in_array($this->ReadPropertyInteger('HousePowerVariable'), $houseIds, true)) {
                $info['rejectionReason']='analyzer_house_measurement_mismatch';
            }
            if ($scope === 'houseWithoutWallbox') {
                $wallboxIds = array_map('intval', is_array($ids['WallboxPower'] ?? null) ? $ids['WallboxPower'] : []);
                if (!in_array($this->ReadPropertyInteger('WallboxPowerVariable'), $wallboxIds, true)) {
                    $info['rejectionReason']='analyzer_wallbox_measurement_mismatch';
                }
            }
        }
        if ($info['rejectionReason'] !== null) {
            $info['status']='fallback'; return [null, $info];
        }
        $info['status']='ready';
        $info['modelGeneratedAt'] = (int)($model['generatedAt'] ?? 0);
        $info['analysisCompleted']=(bool)($model['analysisCompleted'] ?? false);
        return [$model, $info];
    }


    /** Cached indicator diagnostics; never triggers an archive scan or a new forecast. */
    public function GetHeatingOutlook(): string
    {
        $raw = $this->GetBuffer('HeatingOutlook');
        return $raw !== '' ? $raw : $this->json([
            'schemaVersion'=>SEMHeatingOutlook::SCHEMA_VERSION,
            'status'=>'not_calculated', 'appliedToHouseForecast'=>false,
            'appliedToSmartChargeBudget'=>false,
            'note'=>'Stundenprognose neu berechnen; keine automatische Heizstrom-Aufschlagsberechnung.'
        ]);
    }

    /** Read small completed Analyzer summaries ONCE per scheduled forecast. */
    private function computeHeatingOutlook(array $snapshot, array $diag, int $at): array
    {
        if (!$this->ReadPropertyBoolean('HeatingOutlookEnabled')) {
            return ['schemaVersion'=>1,'status'=>'disabled', 'slots'=>[],
                'appliedToHouseForecast'=>false,'appliedToSmartChargeBudget'=>false];
        }
        $id = $this->ReadPropertyInteger('EnergyAnalyzerInstance');
        if ($id <= 0 || !function_exists('IPS_InstanceExists') || !IPS_InstanceExists($id)) {
            return ['schemaVersion'=>1,'status'=>'analyzer_missing','slots'=>[],
                'appliedToHouseForecast'=>false,'appliedToSmartChargeBudget'=>false];
        }
        if (!function_exists('SEA_GetThermalProfile') || !function_exists('SEA_GetHeatCyclesProfile')) {
            return ['schemaVersion'=>1,'status'=>'analyzer_export_missing','slots'=>[],
                'appliedToHouseForecast'=>false,'appliedToSmartChargeBudget'=>false];
        }
        $thermal = json_decode(SEA_GetThermalProfile($id), true, 512, JSON_THROW_ON_ERROR);
        $cycles = json_decode(SEA_GetHeatCyclesProfile($id), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($thermal) || !is_array($cycles)) {
            throw new RuntimeException('Wärmeausblick: Analyseprofile sind keine JSON-Objekte');
        }
        $outlook = SEMHeatingOutlook::build($snapshot,
            (array)($diag['heatingOutlookTemperatures'] ?? []), $thermal, $cycles,
            $at, $this->ReadPropertyInteger('HeatingOutlookMinContextHours'),
            $this->ReadPropertyInteger('HeatingOutlookMinElectricCycles'),
            $this->ReadPropertyInteger('HeatingOutlookMaxAgeDays'),
            isset($diag['hotWaterMeasuredC']) && is_numeric($diag['hotWaterMeasuredC'])
                ? (float)$diag['hotWaterMeasuredC'] : null,
            isset($diag['hotWaterTargetC']) && is_numeric($diag['hotWaterTargetC'])
                ? (float)$diag['hotWaterTargetC'] : null);
        $outlook['analyzerInstanceId'] = $id;
        return $outlook;
    }

    /** Candidate scan is read-only. No implicit source selection. */
    public function Discover(): string
    {
        return $this->json($this->discoverCandidates());
    }

    /** Explicit confirmation button; only populates empty fields, never overwrites manual choices. */
    public function AdoptSuggestions(): string
    {
        $candidates = $this->discoverCandidates();
        $changes = [];
        foreach ($candidates['suggestions'] as $property => $candidate) {
            $id = (int) ($candidate['id'] ?? 0);
            if ($id > 0 && $this->ReadPropertyInteger($property) === 0) {
                IPS_SetProperty($this->InstanceID, $property, $id);
                $changes[$property] = $id;
            }
        }
        if ($changes !== []) {
            IPS_ApplyChanges($this->InstanceID);
        }
        return $this->json(['adopted' => $changes, 'note' => 'Nur leere Felder wurden übernommen. Konfiguration ggf. neu öffnen.']);
    }

    /**
     * Cheap periodic sampling: reads exactly one Symcon live variable, no archive.
     * The bounded history persists across restarts. Called from a 2-minute timer.
     */
    public function CapturePvHour(): string
    {
        $now = time();
        $id = $this->ReadPropertyInteger('PvCurrentVariable');
        if (!$this->isVariable($id)) {
            return $this->json(['status'=>'no_pv_live_variable']);
        }
        $value = $this->numberValue($id, $this->ReadPropertyFloat('PvCurrentScale'));
        $updatedAt = (int)(IPS_GetVariable($id)['VariableUpdated'] ?? 0);
        if ($value === null || $value < 0 || $value > 60000 || $updatedAt <= 0
            || $now - $updatedAt > 600 || $updatedAt > $now + 90) {
            return $this->json(['status'=>'stale_or_invalid_live_pv', 'updatedAt'=>$updatedAt]);
        }
        $state = $this->readPvCurrentHourState();
        $state = SEMCurrentHourPv::recordSample($state, $now, $value, $updatedAt);
        $this->WriteAttributeString('PvCurrentHourHistory', $this->json($state));
        return $this->json(['status'=>'ok', 'sampledAt'=>$now, 'powerW'=>$value]);
    }

    private function readPvCurrentHourState(): array
    {
        $sig = hash('sha256', $this->ReadPropertyInteger('PvCurrentVariable') . '|' .
            $this->ReadPropertyFloat('PvCurrentScale') . '|' .
            $this->ReadPropertyInteger('PVForecastVariable') . '|' .
            $this->ReadPropertyFloat('PvPowerScale'));
        return SEMCurrentHourPv::decode($this->ReadAttributeString('PvCurrentHourHistory'), $sig);
    }

    /** Scheduled/heavy operation; never called by GetForecast. */
    public function Recalculate(): string
    {
        $started = time();
        try {
            // Live capture is a one-variable read. No archive scans or extra weather fetches.
            $this->CapturePvHour();
            [$snapshot, $diag, $qualityBaseline] = $this->buildForecast($started);
            $payload = $this->json($snapshot);
            $this->SetBuffer('Snapshot', $payload);
            $this->SetBuffer('Diagnostics', $this->json($diag));
            $this->SetValue('ForecastSnapshot', $payload);
            $this->SetValue('CurrentPowerSnapshot', $this->json([
                'measuredAt' => $started,
                'pvPowerW' => $diag['pvCurrentW'] ?? null,
                'houseTotalW' => $diag['houseTotalCurrentW'] ?? null,
                'gridPowerW' => $diag['gridW'] ?? null,
                'washerW' => $diag['washerW'] ?? null,
                'dryerW' => $diag['dryerW'] ?? null,
                'note' => 'Hausleistung = gesamter aktueller Verbrauch; separate Geräte sind darin enthalten und werden nicht erneut addiert.'
            ]));
            $this->SetValue('ForecastDiagnostic', $this->json($diag));
            $this->SetValue('ForecastStatus', (string) $snapshot['status']);
            $this->SetValue('PvCurrentHourEstimate', $this->json($diag['pvCurrentHour'] ?? ['status'=>'unavailable']));
            // Outlook never modifies the SEM v1 snapshot and must never block SmartCharge.
            try {
                $outlook = $this->computeHeatingOutlook($snapshot, $diag, $started);
                // ForecastQuality stores the evidence percentage BEFORE the
                // hour starts. Later thermal classification uses fresh archive
                // aggregates; no look-ahead or retrofit of old predictions.
                foreach (($outlook['slots'] ?? []) as $thermalSlot) {
                    if (($thermalSlot['status'] ?? '') !== 'supported_indicator') { continue; }
                    $at = (int)($thermalSlot['startTs'] ?? 0);
                    if ($at > 0 && $at % 3600 === 0
                        && is_numeric($thermalSlot['heatingIndicatorSharePct'] ?? null)) {
                        $qualityBaseline[$at]['thermalSignalSharePct'] =
                            (float)$thermalSlot['heatingIndicatorSharePct'];
                        $qualityBaseline[$at]['thermalSourceSignature'] = $this->thermalQualitySignature();
                    }
                }
                $this->SetBuffer('HeatingOutlook', $this->json($outlook));
                $this->SetValue('HeatingOutlook', $this->json($outlook));
            } catch (Throwable $outlookError) {
                $outlook = ['schemaVersion'=>1,'status'=>'error','message'=>$outlookError->getMessage(),
                    'appliedToHouseForecast'=>false,'appliedToSmartChargeBudget'=>false];
                $this->SetBuffer('HeatingOutlook', $this->json($outlook));
                $this->SetValue('HeatingOutlook', $this->json($outlook));
                if (method_exists($this, 'SendDebug')) {
                    $this->SendDebug('Heizungs-Ausblick', $outlookError->getMessage(), 0);
                }
            }
            // Separately computed read-only programme guidance. Never block
            // SmartCharge's unchanged forecast if appliance data is invalid.
            try { $this->computeApplianceRecommendations($snapshot); }
            catch (Throwable $applianceError) {
                $report = ['status'=>'error','message'=>$applianceError->getMessage(),
                    'note'=>'Nur unverbindliche Geraeteempfehlung betroffen; SEM-Forecast bleibt gueltig.'];
                $this->SetBuffer('ApplianceRecommendations',$this->json($report));
                $this->SetValue('ApplianceRecommendations',$this->json($report));
                if (method_exists($this,'SendDebug')) {
                    $this->SendDebug('Geraeteempfehlung',$applianceError->getMessage(),0);
                }
            }
            // Quality data is supplementary: failure must NEVER invalidate the
            // forecast used by SmartCharge. A warning remains available in the UI.
            if ($this->ReadPropertyBoolean('QualityTrackingEnabled')) {
                try { $this->updateForecastQuality($snapshot, $qualityBaseline, $started, false); }
                catch (Throwable $qualityError) {
                    $this->SetBuffer('QualityLastError', $qualityError->getMessage());
                    if (method_exists($this, 'SendDebug')) {
                        $this->SendDebug('Prognosequalitaet', $qualityError->getMessage(), 0);
                    }
                }
            }
            $this->pushDashboardState();
            return $this->json(['status' => $snapshot['status'], 'slots' => count($snapshot['slots']), 'issues' => $snapshot['issues']]);
        } catch (Throwable $e) {
            $diag = ['status' => 'error', 'message' => $e->getMessage(), 'at' => time()];
            $this->SetBuffer('Diagnostics', $this->json($diag));
            // Never serve old cache after a failed new build.
            $this->SetBuffer('Snapshot', '');
            $this->SetValue('ForecastStatus', 'error');
            $this->SetValue('ForecastDiagnostic', $this->json($diag));
            $this->SetValue('PvCurrentHourEstimate', $this->json(['status'=>'unavailable','reason'=>'calculation_failed']));
            $this->SetValue('ForecastSnapshot', $this->json($this->unavailable('smartcharge-main', 'calculation_failed')));
            $this->SetBuffer('HeatingOutlook', $this->json(['status'=>'forecast_unavailable','appliedToHouseForecast'=>false]));
            $this->SetValue('HeatingOutlook', $this->json(['status'=>'forecast_unavailable','appliedToHouseForecast'=>false]));
            $this->SetBuffer('ApplianceRecommendations', $this->json(['status'=>'forecast_unavailable']));
            $this->SetValue('ApplianceRecommendations', $this->json(['status'=>'forecast_unavailable']));
            $this->SetValue('CurrentPowerSnapshot', $this->json(['measuredAt' => time(), 'status' => 'unavailable', 'reason' => 'calculation_failed']));
            $this->pushDashboardState();
            return $this->json($diag);
        }
    }

    /** Small report, built only after a forecast calculation or explicit button. */
    private function cachedApplianceRecommendations(): array
    {
        $raw = $this->GetBuffer('ApplianceRecommendations');
        if ($raw === '') {
            // Persisted user-visible module variable survives a Symcon restart.
            try { $raw = (string)$this->GetValue('ApplianceRecommendations'); }
            catch (Throwable $ignored) { $raw=''; }
        }
        $decoded = json_decode($raw,true);
        return is_array($decoded) ? $decoded : ['status'=>'not_calculated'];
    }

    /** Reads only analyzer's prepared cycle profile, NOT historical archive rows. */
    private function computeApplianceRecommendations(array $forecast): array
    {
        $id = $this->ReadPropertyInteger('EnergyAnalyzerInstance');
        $appliances = [];
        if ($id > 0 && function_exists('IPS_InstanceExists') && IPS_InstanceExists($id)
            && function_exists('SEA_GetApplianceProfile')) {
            $decoded = json_decode(SEA_GetApplianceProfile($id), true);
            if (is_array($decoded)) { $appliances = $decoded; }
        }
        $result = SEMApplianceRecommendations::build($forecast, $appliances, time(),
            $this->ReadPropertyInteger('RecommendationMinCycles'),
            $this->ReadPropertyFloat('RecommendationExtraReserveW'));
        $result['analyzerInstanceId'] = $id;
        $result['applianceAnalysisStatus'] = (string)($appliances['status'] ?? 'not_available');
        $json = $this->json($result);
        $this->SetBuffer('ApplianceRecommendations',$json);
        $this->SetValue('ApplianceRecommendations',$json);
        return $result;
    }

    public function UpdateApplianceRecommendations(): string
    {
        $raw = $this->GetBuffer('Snapshot');
        $forecast = json_decode($raw,true);
        if (!is_array($forecast)) {
            $result = ['status'=>'forecast_unavailable',
                'note'=>'Erst die Stundenprognose berechnen; keine Daten ausgedacht.'];
            $this->SetBuffer('ApplianceRecommendations',$this->json($result));
            $this->SetValue('ApplianceRecommendations',$this->json($result));
            $this->pushDashboardState();
            return $this->json($result);
        }
        $result = $this->computeApplianceRecommendations($forecast);
        $this->pushDashboardState();
        return $this->json($result);
    }

    /** Cached overview; never reads the archive or performs scoring. */
    private function readQualityReportCached(): array
    {
        $raw = $this->GetBuffer('QualityReport');
        $report = json_decode($raw, true);
        if (is_array($report)) {
            $error = $this->GetBuffer('QualityLastError');
            if ($error !== '') { $report['lastError'] = $error; }
            else { unset($report['lastError']); }
            if (!$this->ReadPropertyBoolean('QualityTrackingEnabled')) {
                $report['status'] = 'disabled';
            }
            return $report;
        }
        try {
            $report = $this->qualityReportFromState();
            // Cache restored persistent attributes after a Symcon restart.
            // A 15-second UI refresh must not re-decompress the entire history.
            $this->SetBuffer('QualityReport', $this->json($report));
            return $report;
        } catch (Throwable $e) {
            return ['status'=>'error','message'=>$e->getMessage()];
        }
    }

    public function GetForecastQualityReport(): string
    {
        return $this->json($this->readQualityReportCached());
    }

    public function EvaluateForecastQuality(): string
    {
        if (!$this->ReadPropertyBoolean('QualityTrackingEnabled')) {
            return $this->json(['status'=>'disabled', 'note'=>'Prognosequalitaet ist deaktiviert.']);
        }
        try {
            $report = $this->updateForecastQuality(null, [], time(), true);
            $this->pushDashboardState();
            return $this->json($report);
        } catch (Throwable $e) {
            $this->SetBuffer('QualityLastError', $e->getMessage());
            return $this->json(['status'=>'error', 'message'=>$e->getMessage()]);
        }
    }

    /** Explicit reset of ONLY the score history, never Analyzer history or archive. */
    public function ResetForecastQuality(): string
    {
        foreach (SEMForecastQuality::LEADS as $lead) {
            $this->WriteAttributeString('QualityHistory' . $lead . 'h', '');
        }
        $this->WriteAttributeInteger('QualityLastEvaluationAt', 0);
        $this->SetBuffer('QualityLastError', '');
        $this->SetBuffer('QualityReport', '');
        $this->SetValue('ForecastQualityReport', $this->json($this->readQualityReportCached()));
        $this->pushDashboardState();
        return $this->json(['status'=>'ok', 'note'=>'Nur Prognose-Vergleichshistorie geleert. Archiv und EnergyAnalyzer unverändert.']);
    }

    /** Separate source signature to avoid resetting older Haus/PV quality scores. */
    private function thermalQualitySignature(): string
    {
        return hash('sha256', $this->json([
            'flow' => $this->ReadPropertyInteger('FlowTemperatureVariable'),
            'flowScale' => $this->ReadPropertyFloat('FlowTemperatureScale'),
            'return' => $this->ReadPropertyInteger('ReturnTemperatureVariable'),
            'returnScale' => $this->ReadPropertyFloat('ReturnTemperatureScale'),
            'outside' => $this->ReadPropertyInteger('OutsideTemperatureVariable')
        ]));
    }

    private function qualitySignature(): string
    {
        return hash('sha256', $this->json([
            'mode' => $this->ReadPropertyInteger('HouseMeasurementMode'),
            'house' => $this->ReadPropertyInteger('HousePowerVariable'),
            'houseScale' => $this->ReadPropertyFloat('HousePowerScale'),
            'wallbox' => $this->ReadPropertyInteger('WallboxPowerVariable'),
            'pvActual' => $this->ReadPropertyInteger('PvCurrentVariable'),
            'pvScale' => $this->ReadPropertyFloat('PvCurrentScale')
        ]));
    }

    private function loadQualityLead(int $lead, string $signature): array
    {
        $raw = $this->ReadAttributeString('QualityHistory' . $lead . 'h');
        if ($raw === '') { return SEMForecastQuality::emptyState($lead, $signature); }
        $parts = explode('|', $raw, 3);
        if (count($parts) !== 3 || $parts[0] !== 'G1') {
            throw new RuntimeException('Prognosequalitaet: Unbekanntes Speicherformat fuer ' . $lead . 'h');
        }
        $zipped = base64_decode($parts[2], true);
        if ($zipped === false || hash('sha256', $zipped) !== $parts[1]) {
            throw new RuntimeException('Prognosequalitaet: Pruefsumme ungueltig (' . $lead . 'h)');
        }
        $json = gzdecode($zipped);
        if ($json === false) { throw new RuntimeException('Prognosequalitaet: Dekomprimierung fehlgeschlagen'); }
        $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($state) || ($state['schemaVersion'] ?? null) !== 1 ||
            (int)($state['leadHours'] ?? 0) !== $lead || !is_array($state['pending'] ?? null)
            || !is_array($state['results'] ?? null)) {
            throw new RuntimeException('Prognosequalitaet: Datenstruktur ungueltig (' . $lead . 'h)');
        }
        // Measurement-point changes invalidate old comparisons. Older history
        // is not silently compared against a different physical variable.
        if (($state['sourceSignature'] ?? '') !== $signature) {
            return SEMForecastQuality::emptyState($lead, $signature);
        }
        return $state;
    }

    private function saveQualityLead(int $lead, array $state): void
    {
        $json = $this->json($state);
        $zip = gzencode($json, 6);
        if ($zip === false) { throw new RuntimeException('Prognosequalitaet: Komprimierung fehlgeschlagen'); }
        $wire = 'G1|' . hash('sha256', $zip) . '|' . base64_encode($zip);
        if (strlen($wire) > 160000) {
            throw new RuntimeException('Prognosequalitaet: Dauerhafter Status trotz Begrenzung zu gross');
        }
        $name = 'QualityHistory' . $lead . 'h';
        $this->WriteAttributeString($name, $wire);
        if ($this->ReadAttributeString($name) !== $wire) {
            throw new RuntimeException('Prognosequalitaet: Attribut konnte nicht korrekt gespeichert werden');
        }
    }

    private function qualityReportFromState(): array
    {
        $now = time();
        $signature = $this->qualitySignature();
        $states = [];
        foreach (SEMForecastQuality::LEADS as $lead) {
            $states[$lead] = $this->loadQualityLead($lead, $signature);
        }
        $report = SEMForecastQuality::report($states, $now, $this->ReadPropertyInteger('QualityRetentionDays'));
        if (!$this->ReadPropertyBoolean('QualityTrackingEnabled')) { $report['status'] = 'disabled'; }
        $lastError = $this->GetBuffer('QualityLastError');
        if ($lastError !== '') { $report['lastError'] = $lastError; }
        $report['lastEvaluationAt'] = $this->ReadAttributeInteger('QualityLastEvaluationAt');
        $report['houseMode'] = $this->ReadPropertyInteger('HouseMeasurementMode');
        $report['measuredHouseScope'] = $report['houseMode'] === 2 ? 'houseWithoutWallbox' :
            ($report['houseMode'] === 1 ? 'houseTotal' : 'unconfirmed');
        $report['pvActualSourceId'] = $this->ReadPropertyInteger('PvCurrentVariable');
        $report['wallboxActualSourceId'] = $this->ReadPropertyInteger('WallboxPowerVariable');
        return $report;
    }

    /**
     * Per-hour archives are queried in bounded batches only after hours end.
     * Called on scheduled recalculation or explicit user action; never from
     * GetForecast(), an auto-refresh, or the EnergyAnalyzer background scan.
     */
    private function updateForecastQuality(?array $snapshot, array $baselines, int $now, bool $force): array
    {
        $lockName = 'SEM_Quality_' . $this->InstanceID;
        $locked = false;
        if (function_exists('IPS_SemaphoreEnter')) {
            if (!IPS_SemaphoreEnter($lockName, 200)) {
                throw new RuntimeException('Prognosequalitaet wird bereits aktualisiert');
            }
            $locked = true;
        }
        try {
            $signature = $this->qualitySignature();
            $days = max(3, min(60, $this->ReadPropertyInteger('QualityRetentionDays')));
            $lag = max(5, min(120, $this->ReadPropertyInteger('QualityArchiveDelayMinutes'))) * 60;
            $states = [];
            foreach (SEMForecastQuality::LEADS as $lead) {
                $states[$lead] = $this->loadQualityLead($lead, $signature);
                if ($snapshot !== null) {
                    $states[$lead] = SEMForecastQuality::capture($states[$lead], $snapshot, $baselines, $now, $days);
                }
            }
            $last = $this->ReadAttributeInteger('QualityLastEvaluationAt');
            if ($force || $now - $last >= 1800) {
                $due = [];
                foreach ($states as $state) {
                    foreach (SEMForecastQuality::dueHours($state, $now, $lag, 30) as $ts) {
                        $due[$ts] = $ts;
                    }
                }
                ksort($due, SORT_NUMERIC);
                // At most one 24-hour calendar-sized archive window each run;
                // otherwise sparse old pending hours could trigger a years-long
                // raw aggregate query for only a few targets.
                $due = array_values($due);
                if ($due !== []) {
                    $firstDue = $due[0];
                    $due = array_values(array_filter($due, static fn(int $ts): bool =>
                        $ts < $firstDue + 24 * 3600));
                }
                $due = array_slice($due, 0, 24);
                if ($due !== []) {
                    $actual = $this->readQualityArchiveHours($due);
                    $attempted = array_fill_keys($due, true);
                    foreach (SEMForecastQuality::LEADS as $lead) {
                        $states[$lead] = SEMForecastQuality::evaluate(
                            $states[$lead], $actual, $now, $lag, $days, $attempted);
                    }
                }
                $this->WriteAttributeInteger('QualityLastEvaluationAt', $now);
            }
            foreach (SEMForecastQuality::LEADS as $lead) {
                $this->saveQualityLead($lead, $states[$lead]);
            }
            $report = SEMForecastQuality::report($states, $now, $days);
            $report['lastEvaluationAt'] = $this->ReadAttributeInteger('QualityLastEvaluationAt');
            $report['houseMode'] = $this->ReadPropertyInteger('HouseMeasurementMode');
            $report['measuredHouseScope'] = $report['houseMode'] === 2 ? 'houseWithoutWallbox' :
                ($report['houseMode'] === 1 ? 'houseTotal' : 'unconfirmed');
            $report['pvActualSourceId'] = $this->ReadPropertyInteger('PvCurrentVariable');
            $report['wallboxActualSourceId'] = $this->ReadPropertyInteger('WallboxPowerVariable');
            $this->SetBuffer('QualityReport', $this->json($report));
            $this->SetBuffer('QualityLastError', '');
            $this->SetValue('ForecastQualityReport', $this->json($report));
            return $report;
        } finally {
            if ($locked) { IPS_SemaphoreLeave($lockName); }
        }
    }

    private function readQualityArchiveHours(array $hours): array
    {
        if ($hours === [] || !function_exists('AC_GetAggregatedValues')) { return []; }
        $archive = $this->archiveId();
        if ($archive <= 0) { return []; }
        $from = min($hours);
        $to = max($hours) + 3599;
        // Explicit whitelist: only raw W standard variables. Missing archive
        // series do not produce a fake zero or a success metric.
        $defs = [
            'houseW' => [$this->ReadPropertyInteger('HousePowerVariable'), $this->ReadPropertyFloat('HousePowerScale'), 0.0, 60000.0],
            'wallboxW' => [$this->ReadPropertyInteger('WallboxPowerVariable'), 1.0, 0.0, 25000.0],
            'pvW' => [$this->ReadPropertyInteger('PvCurrentVariable'), $this->ReadPropertyFloat('PvCurrentScale'), 0.0, 60000.0],
            'flowC' => [$this->ReadPropertyInteger('FlowTemperatureVariable'), $this->ReadPropertyFloat('FlowTemperatureScale'), 10.0, 90.0],
            'returnC' => [$this->ReadPropertyInteger('ReturnTemperatureVariable'), $this->ReadPropertyFloat('ReturnTemperatureScale'), 10.0, 90.0],
            'outsideC' => [$this->ReadPropertyInteger('OutsideTemperatureVariable'), 1.0, -55.0, 65.0]
        ];
        $wanted = array_fill_keys($hours, true);
        $actuals = [];
        foreach ($defs as $role => [$id, $scale, $minVal, $maxVal]) {
            if (!$this->isVariable($id) || !is_finite($scale) || $scale <= 0) { continue; }
            if (function_exists('AC_GetAggregationType')) {
                try { if (AC_GetAggregationType($archive, $id) !== 0) { continue; } }
                catch (Throwable $e) { continue; }
            }
            try {
                $rows = AC_GetAggregatedValues($archive, $id, 0, $from, $to, 0);
            } catch (Throwable $e) {
                // Inactive or absent archive variables may fail individually.
                // The other metrics can still be scored.
                if (method_exists($this, 'SendDebug')) {
                    $this->SendDebug('Prognosequalitaet Archiv', $role . ': ' . $e->getMessage(), 0);
                }
                continue;
            }
            if (!is_array($rows)) { continue; }
            foreach ($rows as $record) {
                $ts = (int)($record['TimeStamp'] ?? 0);
                if (!isset($wanted[$ts]) || !isset($record['Avg']) || !is_numeric($record['Avg'])) { continue; }
                $avg = (float)$record['Avg'] * $scale;
                $duration = (int)($record['Duration'] ?? 0);
                $min = isset($record['Min']) && is_numeric($record['Min']) ? (float)$record['Min'] * $scale : $avg;
                $max = isset($record['Max']) && is_numeric($record['Max']) ? (float)$record['Max'] * $scale : $avg;
                if ($duration < 1800 || !is_finite($avg) || !is_finite($min) || !is_finite($max) ||
                    $avg < $minVal || $avg > $maxVal || $min < $minVal || $max > $maxVal) { continue; }
                $actuals[$ts][$role] = $avg;
            }
        }
        $thermalSignature = $this->thermalQualitySignature();
        foreach ($actuals as &$hour) { $hour['thermalSourceSignature'] = $thermalSignature; }
        unset($hour);
        return $actuals;
    }

    private function buildForecast(int $now): array
    {
        $issues = [];
        $sources = [];
        $pvID = $this->source('PVForecastVariable', 'PVWetterInstance', 'DWD_PV_LEISTUNG_24H_JSON');
        $validID = $this->source('PVValidVariable', 'PVWetterInstance', 'DWD_PV_LEISTUNG_24H_VALID');
        if ($validID > 0 && GetValueBoolean($validID) !== true) {
            $issues[] = 'pv_forecast_invalid';
        }
        $pv = $this->readJsonVariable($pvID);
        if ($pvID > 0 && $this->isVariable($pvID)) {
            $pvUpdate = (int) (IPS_GetVariable($pvID)['VariableUpdated'] ?? 0);
            if ($pvUpdate <= 0 || $now - $pvUpdate > 7200) { $issues[] = 'pv_source_stale'; }
        }
        if (is_array($pv) && array_key_exists('valid_for_automation', $pv) && $pv['valid_for_automation'] !== true) {
            $issues[] = 'pv_forecast_not_approved_for_automation';
        }
        $pvSlots = is_array($pv) ? $this->extractPvSlots($pv) : [];
        if ($pvSlots === []) {
            $issues[] = 'pv_forecast_missing_or_unrecognized';
        }
        $pvTrusted = $pvSlots !== [] && !array_intersect($issues,
            ['pv_forecast_invalid','pv_forecast_not_approved_for_automation','pv_source_stale']);
        $pvState = $this->readPvCurrentHourState();
        $pvRestHour = SEMCurrentHourPv::estimate($pvState, $now);
        if ($pvTrusted) {
            $pvState = SEMCurrentHourPv::rememberForecast($pvState, $pvSlots, $now);
            $this->WriteAttributeString('PvCurrentHourHistory', $this->json($pvState));
            $pvRestHour = SEMCurrentHourPv::estimate($pvState, $now);
        }
        $sources[] = $this->sourceInfo('pv', $pvID, $pvTrusted);

        $houseId = $this->ReadPropertyInteger('HousePowerVariable');
        $history = $this->houseHourlyHistory($houseId, $now);
        $houseCurrent = $this->numberValue($houseId, $this->ReadPropertyFloat('HousePowerScale'));
        $houseMode = $this->ReadPropertyInteger('HouseMeasurementMode');
        if ($houseMode === 2) {
            $wallboxID = $this->ReadPropertyInteger('WallboxPowerVariable');
            $wallboxHistory = $this->houseHourlyHistory($wallboxID, $now, 1.0);
            $byTimestamp = [];
            foreach ($wallboxHistory as $entry) { $byTimestamp[$entry['ts']] = $entry['w']; }
            $normalized = [];
            foreach ($history as $entry) {
                if (isset($byTimestamp[$entry['ts']])) {
                    $entry['w'] = max(0, $entry['w'] - $byTimestamp[$entry['ts']]);
                    $normalized[] = $entry;
                }
            }
            $history = $normalized;
            $wallboxCurrent = $this->numberValue($wallboxID);
            $houseCurrent = ($houseCurrent !== null && $wallboxCurrent !== null) ? max(0, $houseCurrent - $wallboxCurrent) : null;
            if ($history === [] && $houseCurrent === null) { $issues[] = 'wallbox_separation_missing'; }
        }
        if ($houseMode !== 1 && $houseMode !== 2) { $issues[] = 'house_scope_unconfirmed'; }
        $sources[] = $this->sourceInfo('house', $houseId, $history !== [] || $houseCurrent !== null);
        $weatherID = $this->ReadPropertyInteger('WeatherForecastVariable');
        $weather = $this->readJsonVariable($weatherID);
        $weatherSlots = is_array($weather) ? $this->extractWeatherSlots($weather) : [];
        if ($weatherSlots === [] && is_array($pv)) {
            $weatherSlots = $this->extractWeatherSlots($pv);
        }
        $outdoorHistory = $this->temperatureHourlyHistory($this->ReadPropertyInteger('OutsideTemperatureVariable'), $now);
        $hotWaterHistory = $this->temperatureHourlyHistory($this->ReadPropertyInteger('HotWaterTemperatureVariable'), $now, $this->ReadPropertyFloat('HotWaterTemperatureScale'));
        $flowHistory = $this->temperatureHourlyHistory($this->ReadPropertyInteger('FlowTemperatureVariable'), $now, $this->ReadPropertyFloat('FlowTemperatureScale'));
        $outsideNow = $this->numberValue($this->ReadPropertyInteger('OutsideTemperatureVariable'));
        $hotWaterMeasured = $this->numberValue($this->ReadPropertyInteger('HotWaterTemperatureVariable'), $this->ReadPropertyFloat('HotWaterTemperatureScale'));
        // Suspect a wrong KNX/visualization scaling or a wrong variable selection.
        // Do not infer imminent DHW heating from an implausible sensor reading.
        $hotWaterPlausible = $hotWaterMeasured === null
            || ($hotWaterMeasured >= 20.0 && $hotWaterMeasured <= 90.0);
        $hotWaterNow = $hotWaterPlausible ? $hotWaterMeasured : null;
        if (!$hotWaterPlausible) {
            $issues[] = 'hot_water_temperature_implausible_check_variable_or_scale';
            $hotWaterHistory = [];
        }
        $hotWaterTarget = $this->numberValue($this->ReadPropertyInteger('HotWaterTargetVariable'), $this->ReadPropertyFloat('HotWaterTargetScale')) ?? $this->ReadPropertyFloat('HotWaterTargetC');
        $heatPumpRunning = $this->booleanValue($this->ReadPropertyInteger('HeatPumpRunVariable'));
        $batterySoc = $this->numberValue($this->ReadPropertyInteger('BatterySocVariable'));
        $storageEnabled = $this->ReadPropertyBoolean('BatteryPlanningEnabled');
        $capacity = $this->ReadPropertyFloat('BatteryCapacityKWh');
        $maxBatteryW = $this->ReadPropertyInteger('BatteryMaxChargeW');
        $ecoEnabled = $this->ReadPropertyBoolean('EcoflowPlanningEnabled');
        $ecoSoc = $this->numberValue($this->ReadPropertyInteger('EcoflowSocVariable'));
        $ecoCapacity = $this->ReadPropertyFloat('EcoflowCapacityKWh');
        $ecoMaxW = $this->ReadPropertyInteger('EcoflowMaxChargeW');
        $noStorage = $this->ReadPropertyBoolean('NoStationaryStorage');
        $ecoflowTelemetry = $this->ecoflowTelemetry();
        $ecoGroupOnline = $ecoflowTelemetry['groupOnline'] ?? null;
        $storageGroups = [
            ['id' => 'byd', 'enabled' => $storageEnabled, 'soc' => $batterySoc, 'capacityKWh' => $capacity,
                'targetSoc' => $this->ReadPropertyFloat('BatteryTargetSoc'), 'maxChargeW' => $maxBatteryW,
                'socVariable' => $this->ReadPropertyInteger('BatterySocVariable'),
                'powerW' => $this->numberValue($this->ReadPropertyInteger('BatteryPowerVariable'))],
            ['id' => 'ecoflow-group', 'enabled' => $ecoEnabled, 'soc' => $ecoSoc, 'capacityKWh' => $ecoCapacity,
                'targetSoc' => $this->ReadPropertyFloat('EcoflowTargetSoc'), 'maxChargeW' => $ecoMaxW,
                'socVariable' => $this->ReadPropertyInteger('EcoflowSocVariable'),
                'powerW' => $this->numberValue($this->ReadPropertyInteger('EcoflowPowerVariable'))]
        ];
        $storageNeedByGroup = [];
        $storageConfigured = true;
        $activeStorage = 0;
        foreach ($storageGroups as $group) {
            if (!$group['enabled']) {
                continue;
            }
            $activeStorage++;
            $soc = $group['soc'];
            $validGroup = $soc !== null && $soc >= 0 && $soc <= 100
                && $group['capacityKWh'] > 0 && $group['maxChargeW'] > 0
                && $group['targetSoc'] >= 0 && $group['targetSoc'] <= 100;
            if ($group['id'] === 'ecoflow-group' && $ecoGroupOnline === false) {
                $validGroup = false;
                $issues[] = 'ecoflow_group_not_fully_online';
            }
            if (!$validGroup) {
                $storageConfigured = false;
                $issues[] = $group['id'] . '_storage_configuration_incomplete';
            }
            $storageNeedByGroup[$group['id']] = $validGroup
                ? max(0.0, ($group['targetSoc'] - $soc) / 100.0 * $group['capacityKWh'] * 1000.0)
                : 0.0;
            $sources[] = $this->sourceInfo('storage_' . $group['id'], $group['socVariable'], $validGroup);
        }
        if ($activeStorage === 0 && !$noStorage) { $issues[] = 'storage_not_modeled'; }
        if ($activeStorage > 0 && $noStorage) { $issues[] = 'storage_configuration_conflict'; }
        $storageConfigured = $storageConfigured && $activeStorage > 0;
        $storageNeedWh = array_sum($storageNeedByGroup);
        $sources[] = ['role' => 'other_flexible', 'updatedAt' => $now, 'status' => 'degraded'];

        $horizonEnd = $now + max(1, min(24, $this->ReadPropertyInteger('ForecastHours'))) * 3600;
        $slots = [];
        $qualityBaselines = [];
        $storageUnknownAfterGap = false;
        $initialPvGap = false;
        $usable = 0;
        $invalid = 0;
        [$analyzerModel, $analyzerInfo] = $this->readAnalyzerModel($now);
        $sourceCounts = [];
        $heatingOutlookTemperatures = [];
        $safety = max(0, $this->ReadPropertyInteger('SafetyMarginW'));
        $firstEnd = (int) ((floor($now / 3600) + 1) * 3600);
        for ($start = $now, $end = $firstEnd; $start < $horizonEnd && count($slots) < 25; $start = $end, $end += 3600) {
            $end = min($end, $horizonEnd);
            $seconds = $end - $start;
            if ($seconds <= 0) {
                break;
            }
            $intervalIssues = [];
            $pvW = $this->lookupPower($pvSlots, $start, $end);
            $pvMethod = $pvW === null ? null : 'hourly_weather_forecast';
            if ($pvW === null && $start === $now && $pvTrusted
                && ($pvRestHour['status'] ?? '') === 'estimated') {
                $pvW = (float)$pvRestHour['remainingAverageW'];
                $pvMethod = (string)$pvRestHour['method'];
            }
            if ($pvW === null || in_array('pv_forecast_invalid', $issues, true) || in_array('pv_forecast_not_approved_for_automation', $issues, true) || in_array('pv_source_stale', $issues, true)) {
                $intervalIssues[] = 'pv_interval_missing';
                $pvW = null;
            }
            $futureWeather = $this->lookupTemperature($weatherSlots, $start, $end);
            $temp = $futureWeather ?? (($start-$now) < 3600 ? $outsideNow : null);
            $heatingOutlookTemperatures[] = [
                'startTs'=>$start,'endTs'=>$end,'tempC'=>$temp,
                'source'=>$futureWeather !== null ? 'hourly_weather_forecast'
                    : ($temp !== null ? 'current_outside_measurement' : null)
            ];
            $house = $this->estimateHouse($history, $start, $houseCurrent, $temp, $outdoorHistory, $hotWaterNow, $hotWaterHistory, $flowHistory);
            $baselineHouseW = $house['value'];
            // Deliberately no 24-hour extrapolation from the CURRENT outside temperature.
            // A learned model may apply a weather adjustment only with a real forecast
            // (or a recent measurement for the first, still-current hour).
            if ($analyzerModel !== null && $analyzerInfo['modelScope'] !== null) {
                $trainingTemp = $futureWeather;
                if ($trainingTemp === null && $start-$now < 3600 && $outsideNow !== null) {
                    $trainingTemp = $outsideNow;
                }
                $learned = SEMConsumptionModel::predict($analyzerModel, $start,
                    $analyzerInfo['modelScope'], $trainingTemp,
                    $this->ReadPropertyInteger('AnalyzerMinSamples'));
                if ($learned['value'] !== null) {
                    $recent = $house['value'];
                    $learnedValue = (float)$learned['value'];
                    if ($recent !== null && $recent > 0) {
                        $share = max(0.0, min(1.0, $this->ReadPropertyInteger('AnalyzerBlendPercent')/100.0));
                        // Calendar fallbacks only use truly paired house-wallbox
                        // samples, but they have much lower temporal specificity.
                        // Keep the short-term estimate dominant until the
                        // paired archive spans more relevant historical days.
                        if (($learned['method'] ?? 'exact_month_daytype_hour') !== 'exact_month_daytype_hour') {
                            $share = min($share, 0.30);
                        }
                        if ($analyzerInfo['modelScope'] === 'houseWithoutWallbox' &&
                            ($analyzerInfo['pairedCoverageLimited'] ?? false)) {
                            $share = min($share, 0.35);
                        }
                        $mixed = (1.0-$share)*(float)$recent + $share*$learnedValue;
                        // The learned model may reduce the recent house load by <= 10%:
                        // underestimating it would overstate the PV budget for SmartCharge.
                        $mixed = max(0.90*(float)$recent, min(1.40*(float)$recent, $mixed));
                    } else { $mixed = $learnedValue; }
                    $house['value'] = round($mixed, 3);
                    $house['source'] = 'analyzer_blend';
                    $house['trainingSamples'] = $learned['samples'];
                    $house['trainingMethod'] = $learned['method'] ?? 'exact_month_daytype_hour';
                    $method = $house['trainingMethod'];
                    $analyzerInfo['fallbackProfilesUsed'][$method] =
                        ($analyzerInfo['fallbackProfilesUsed'][$method] ?? 0)+1;
                    $analyzerInfo['usedSlots']++;
                    if ($learned['weatherApplied']) { $analyzerInfo['weatherAdjustedSlots']++; }
                } else {
                    $analyzerInfo['slotFallbacks'][$learned['reason']] =
                        ($analyzerInfo['slotFallbacks'][$learned['reason']] ?? 0)+1;
                }
            }
            $qualityBaselines[$start] = [
                'baselineW' => $baselineHouseW, 'houseMode' => $houseMode
            ];
            $sourceCounts[$house['source']] = ($sourceCounts[$house['source']] ?? 0)+1;
            if ($house['value'] === null) {
                $intervalIssues[] = 'house_forecast_missing';
            } elseif (!str_starts_with($house['source'], 'archive') && $house['source'] !== 'analyzer_blend') {
                $intervalIssues[] = 'house_fallback_estimate';
            }
                        if ($temp === null) {
                $intervalIssues[] = 'weather_unavailable';
            }
            if ($hotWaterNow !== null && ($hotWaterTarget - $hotWaterNow) >= 8.0) {
                $intervalIssues[] = 'hot_water_reheat_possible';
            }
            if ($heatPumpRunning === true) {
                $intervalIssues[] = 'heat_pump_running_now';
            }
            // The archive house baseline already includes heat pump cycles. Do not add 2000 W again.
            $houseW = $house['value'] === null ? null : round(max(0.0, (float) $house['value']), 3);
            // PVWetter often exports the next 24 *full* hours without the current
            // partial hour. Do not let a missing initial partial hour poison
            // the complete future storage forecast. Assume zero planned charging
            // for that uncovered initial interval, retain the measured SoC and
            // flag the assumption. A later internal gap remains blocking.
            if ($activeStorage > 0 && ($pvW === null || $houseW === null)) {
                if ($usable === 0 && $slots === []) {
                    $initialPvGap = true;
                    $intervalIssues[] = 'initial_partial_hour_uncovered';
                } else {
                    $storageUnknownAfterGap = true;
                }
            }
            if ($initialPvGap && $pvW !== null && $houseW !== null) {
                $intervalIssues[] = 'storage_initial_soc_assumed_constant_during_gap';
            }
            if ($storageUnknownAfterGap) {
                $intervalIssues[] = 'storage_future_state_unknown_after_gap';
            }
            $needAtStart = round($storageNeedWh, 3);
            $storageW = 0.0;
            $storagePerGroup = [];
            if ($pvW !== null && $houseW !== null && $storageConfigured && $storageNeedWh > 0) {
                $remainingSurplusW = max(0.0, $pvW - $houseW - $safety);
                // Stable priority BYD, then EcoFlow; conservative planning, no AC battery discharge.
                foreach ($storageGroups as $group) {
                    if (!$group['enabled']) { continue; }
                    $id = $group['id'];
                    $chargeW = min((float) $group['maxChargeW'], $remainingSurplusW,
                        $storageNeedByGroup[$id] * 3600.0 / $seconds);
                    $storageNeedByGroup[$id] = max(0.0, $storageNeedByGroup[$id] - $chargeW * $seconds / 3600.0);
                    $storagePerGroup[$id] = round($chargeW, 3);
                    $storageW += $chargeW;
                    $remainingSurplusW -= $chargeW;
                }
                $storageNeedWh = array_sum($storageNeedByGroup);
            }
            $valid = $pvW !== null && $houseW !== null && !in_array('pv_forecast_invalid', $issues, true)
                && !in_array('pv_forecast_not_approved_for_automation', $issues, true) && $houseMode > 0 && !in_array('wallbox_separation_missing', $issues, true) && !in_array('pv_source_stale', $issues, true)
                && !($activeStorage > 0 && !$storageConfigured) && !($activeStorage > 0 && $noStorage)
                && ($storageConfigured || $noStorage) && !$storageUnknownAfterGap;
            if ($valid) {
                $availW = round(max(0.0, $pvW - $houseW - $storageW - $safety), 3);
                $availWh = round($availW * $seconds / 3600.0, 3);
                $usable++;
            } else {
                $availW = null;
                $availWh = null;
                $invalid++;
                if ($intervalIssues === []) {
                    $intervalIssues[] = $issues[0] ?? 'required_component_unavailable';
                }
            }
            $isDegraded = $intervalIssues !== [] || $history === [] || $weatherSlots === [];
            $slots[] = [
                'startTs' => $start, 'endTs' => $end,
                'pvW' => $pvW, 'pvForecastMethod' => $pvMethod, 'houseW' => $houseW,
                'houseForecastSource' => $house['source'],
                'houseTrainingSamples' => $house['trainingSamples'] ?? null,
                'houseTrainingMethod' => $house['trainingMethod'] ?? null,
                'storageChargeW' => $valid ? round($storageW, 3) : null,
                'storageNeedWh' => $storageConfigured ? $needAtStart : null,
                'otherFlexibleW' => 0.0, 'safetyMarginW' => $safety,
                'availableFlexibleW' => $availW, 'availableFlexibleWh' => $availWh,
                'valid' => $valid, 'quality' => $valid ? ($isDegraded ? 'degraded' : 'estimated') : 'unavailable',
                'issues' => array_values(array_unique($intervalIssues))
            ];
        }
        if ($usable === 0) {
            $snapshot = $this->unavailable('smartcharge-main', $issues[0] ?? 'no_valid_slots');
            $snapshot['issues'] = array_values(array_unique(array_merge($snapshot['issues'], $issues)));
        } else {
            $status = ($invalid > 0 || $issues !== [] || count(array_filter($slots, static fn(array $s): bool => $s['quality'] === 'degraded')) > 0) ? 'partial' : 'ok';
            if ($status === 'partial' && $issues === []) { $issues[] = 'forecast_estimated_with_fallbacks'; }
            $snapshot = [
                'schemaVersion' => 1, 'producer' => 'SymconEnergyManager',
                'forecastId' => 'sem-' . $this->InstanceID . '-' . $now,
                'generatedAt' => $now, 'validUntil' => $now + max(5, min(60, $this->ReadPropertyInteger('UpdateMinutes'))) * 60,
                'timezone' => date_default_timezone_get(), 'consumerId' => 'smartcharge-main',
                'status' => $status, 'budgetKind' => 'advisory',
                'houseScope' => 'excluding_managed_flexible_and_storage',
                'storagePolicy' => 'pv_charge_priority_no_flex_discharge', 'isExample' => false,
                'horizonStart' => $now, 'horizonEnd' => $slots[count($slots) - 1]['endTs'],
                'issues' => array_values(array_unique($issues)), 'sources' => $sources, 'slots' => $slots
            ];
        }
        if ($analyzerInfo['status'] === 'ready') {
            $analyzerInfo['status'] = $analyzerInfo['usedSlots'] > 0 ? 'active' : 'fallback';
            if ($analyzerInfo['usedSlots'] === 0) {
                $analyzerInfo['rejectionReason'] = 'no_suitable_hour_in_learned_profile';
                $analyzerInfo['hint'] = 'Nur ' . (string)($analyzerInfo['normalizedHouseHours'] ?? 0) .
                    ' fuer die Hausprognose ohne Wallbox verwendbare Stunden; Kurzzeitprofil bleibt aktiv. ' .
                    'Wallbox wurde nur VOR der Inbetriebnahme mit 0 W angesetzt; danach nur bei gemessener Leistung.';
            }
        }
        $analyzerInfo['forecastSources'] = $sourceCounts;
        // Separately assess full clock-hours and the current/last fractional
        // intervals. A conservative, traceable nowcast can supply the initial
        // current hour. Truly uncovered or degraded periods remain partial.
        $fullHours = ['total'=>0,'usable'=>0,'unavailable'=>0,'degraded'=>0];
        $fractional = [];
        foreach ($slots as $slot) {
            $startTs = (int)$slot['startTs'];
            $endTs = (int)$slot['endTs'];
            if ($startTs % 3600 === 0 && $endTs % 3600 === 0
                && $endTs - $startTs === 3600) {
                ++$fullHours['total'];
                if ($slot['valid']) { ++$fullHours['usable']; }
                else { ++$fullHours['unavailable']; }
                if ($slot['quality'] === 'degraded') { ++$fullHours['degraded']; }
            } else {
                $fractional[] = [
                    'startTs'=>$startTs, 'endTs'=>$endTs,
                    'durationMinutes'=>round(($endTs-$startTs)/60.0,1),
                    'valid'=>$slot['valid'], 'issues'=>$slot['issues'],
                    'currentHour'=>$startTs === $now && $startTs % 3600 !== 0
                ];
            }
        }
        $fullHours['status'] = $fullHours['total'] === 0 ? 'not_available'
            : ($fullHours['usable'] === 0 ? 'unavailable'
                : ($fullHours['unavailable'] > 0 ? 'partial'
                    : ($fullHours['degraded'] > 0 ? 'valid_with_estimates' : 'valid')));
        $coverageDetail = [
            'fullHours'=>$fullHours,
            'fractionalIntervals'=>$fractional,
            'initialPartialHourUncovered'=>$initialPvGap,
            'currentHourPvMethod'=>$pvRestHour['method'],
            'currentHourPvEstimated'=>$pvRestHour['status'] === 'estimated',
            'overallStatus'=>$snapshot['status'],
            'note'=>'Die laufende Stunde kann mit gespeicherter Prognose und konservativen Livewerten abgedeckt werden. Geschätzte Werte werden als solche gekennzeichnet. Bei fehlenden Pflichtdaten oder unbrauchbaren PV-Quellen bleibt die Prognose teilweise gültig.'
        ];
        $diag = [
            'analyzer' => $analyzerInfo,
            'status' => $snapshot['status'], 'builtAt' => $now, 'issues' => $snapshot['issues'],
            'sourceIds' => ['pv' => $pvID, 'pvValid' => $validID, 'house' => $houseId, 'weather' => $weatherID],
            'historicalHouseHourlySamples' => count($history), 'houseMeasurementMode' => $houseMode, 'parsedPvSlots' => count($pvSlots),
            'pvJsonTopLevelKeys' => is_array($pv) ? array_slice(array_keys($pv), 0, 30) : [],
            'pvJsonFirstSlotKeys' => is_array($pv) && isset($this->findSlotList($pv)[0]) && is_array($this->findSlotList($pv)[0]) ? array_slice(array_keys($this->findSlotList($pv)[0]), 0, 30) : [],
            'parsedWeatherSlots' => count($weatherSlots), 'measuredOutsideC' => $outsideNow,
            'heatingOutlookTemperatures'=>$heatingOutlookTemperatures,
            'hotWaterC' => $hotWaterNow, 'hotWaterMeasuredC' => $hotWaterMeasured,
            'hotWaterTemperaturePlausible' => $hotWaterPlausible,
            'hotWaterTargetC' => $hotWaterTarget,
            'heatPumpRunning' => $heatPumpRunning, 'heatPumpAssumedW' => $this->ReadPropertyInteger('HeatingPowerW'),
            'note' => 'Archivstunden werden optional nach Wetter-/WW-/Vorlauftemperatur gewichtet; WP mit ca. 2000 W nur diagnostisch. Kein doppelter Wärmepumpenaufschlag.',
            'pvCoverageStart' => $pvSlots !== [] ? $pvSlots[0]['start'] : null,
            'pvCoverageEnd' => $pvSlots !== [] ? $pvSlots[count($pvSlots) - 1]['end'] : null,
            'forecastStart' => $now,
            'forecastEnd' => $horizonEnd,
            'usableSlots' => $usable,
            'invalidSlots' => $invalid,
            'initialPvGap' => $initialPvGap,
            'pvCurrentHour'=>$pvRestHour,
            'forecastCoverage' => $coverageDetail,
            'invalidSlotSamples' => array_slice(array_map(static fn(array $slot): array => [
                'startTs' => $slot['startTs'], 'endTs' => $slot['endTs'],
                'pvW' => $slot['pvW'], 'houseW' => $slot['houseW'], 'issues' => $slot['issues']
            ], array_values(array_filter($slots, static fn(array $slot): bool => !$slot['valid']))), 0, 5),
            'batteryCapacityKWh' => $capacity, 'batteryMaxChargeW' => $maxBatteryW,
            'storageConfigured' => $storageConfigured,
            'weatherTrainingSamples' => count($outdoorHistory), 'hotWaterTrainingSamples' => count($hotWaterHistory), 'flowTrainingSamples' => count($flowHistory),
            // Legacy "TrainingSamples" keys are ONLY the short-term fallback
            // window, not the multi-year Analyzer training size. Keep the keys
            // for existing dashboards and explain this separately.
            'shortTermFallbackHistoryDays' => max(2,min(90,$this->ReadPropertyInteger('HistoryDays'))),
            'shortTermFallbackNote' => 'Diese drei TrainingSamples-Zaehler betreffen nur den kurzfristigen Archiv-Fallback. Das mehrjaehrige Analyzer-Lernmodell ist separat unter analyzer.trainedHouseHours sichtbar.',
            'flowC' => $this->numberValue($this->ReadPropertyInteger('FlowTemperatureVariable'), $this->ReadPropertyFloat('FlowTemperatureScale')),
            'returnC' => $this->numberValue($this->ReadPropertyInteger('ReturnTemperatureVariable'), $this->ReadPropertyFloat('ReturnTemperatureScale')),
            'batterySoc' => $batterySoc, 'batteryPlanningEnabled' => $storageEnabled, 'noStationaryStorageConfirmed' => $noStorage,
            'ecoflowSoc' => $ecoSoc, 'ecoflowPlanningEnabled' => $ecoEnabled, 'ecoflowCapacityKWh' => $ecoCapacity,
            'ecoflowMaxChargeW' => $ecoMaxW, 'activeStorageGroups' => $activeStorage,
            'storageGroups' => array_map(static fn(array $g): array => [
                'id' => $g['id'], 'enabled' => $g['enabled'], 'soc' => $g['soc'],
                'powerW' => $g['powerW'], 'capacityKWh' => $g['capacityKWh'],
                'maxChargeW' => $g['maxChargeW']], $storageGroups),
            'pvCurrentW' => $this->numberValue($this->ReadPropertyInteger('PvCurrentVariable'), $this->ReadPropertyFloat('PvCurrentScale')),
            'houseTotalCurrentW' => $this->numberValue($this->ReadPropertyInteger('HousePowerVariable'), $this->ReadPropertyFloat('HousePowerScale')),
            'gridW' => $this->numberValue($this->ReadPropertyInteger('GridPowerVariable'), $this->ReadPropertyFloat('GridPowerScale')),
            'washerW' => $this->numberValue($this->ReadPropertyInteger('WasherPowerVariable'), $this->ReadPropertyFloat('WasherPowerScale')),
            'dryerW' => $this->numberValue($this->ReadPropertyInteger('DryerPowerVariable'), $this->ReadPropertyFloat('DryerPowerScale')),
            'wallboxW' => $this->numberValue($this->ReadPropertyInteger('WallboxPowerVariable')),
            'storagePowerW' => $this->numberValue($this->ReadPropertyInteger('BatteryPowerVariable')),
            'ecoflowTelemetry' => $ecoflowTelemetry
        ];
        return [$snapshot, $diag, $qualityBaselines];
    }

    /** Optional EcoFlow group telemetry, read-only. Missing/never-updated values are not interpreted as measurements. */
    private function ecoflowTelemetry(): array
    {
        $fields = [
            'acPowerW' => 'EcoflowAcPowerVariable', 'houseW' => 'EcoflowHousePowerVariable',
            'reactiveVar' => 'EcoflowAcReactivePowerVariable', 'gridW' => 'EcoflowGridPowerVariable',
            'pvW' => 'EcoflowPvPowerVariable', 'batteryChargePositiveW' => 'EcoflowBatteryChargeSignVariable',
            'deviceCount' => 'EcoflowDeviceCountVariable', 'onlineCount' => 'EcoflowOnlineCountVariable',
            'errorCount' => 'EcoflowErrorCountVariable', 'groupIdRaw' => 'EcoflowGroupIdVariable',
            'firmwareRaw' => 'EcoflowFirmwareRawVariable', 'firmwareVersion' => 'EcoflowFirmwareVersionVariable',
            'externalControlRaw' => 'EcoflowExternalControlVariable',
            'batterySetpointW' => 'EcoflowBatterySetpointVariable',
            'meterSetpointW' => 'EcoflowMeterSetpointVariable',
            'inverterSetpointW' => 'EcoflowInverterSetpointVariable',
            'gridSetpointW' => 'EcoflowGridSetpointVariable',
            'inputLimit1W' => 'EcoflowInputLimit1Variable', 'outputLimit1W' => 'EcoflowOutputLimit1Variable',
            'inputLimit2W' => 'EcoflowInputLimit2Variable', 'outputLimit2W' => 'EcoflowOutputLimit2Variable',
            'inputLimit3W' => 'EcoflowInputLimit3Variable', 'outputLimit3W' => 'EcoflowOutputLimit3Variable',
            'inputLimit4W' => 'EcoflowInputLimit4Variable', 'outputLimit4W' => 'EcoflowOutputLimit4Variable'
        ];
        $result = [];
        foreach ($fields as $key => $property) {
            $id = $this->ReadPropertyInteger($property);
            if (!$this->isVariable($id)) { continue; }
            $updated = (int) (IPS_GetVariable($id)['VariableUpdated'] ?? 0);
            $raw = GetValue($id);
            $result[$key] = [
                'id' => $id,
                'value' => is_scalar($raw) ? $raw : null,
                'updatedAt' => $updated > 0 ? $updated : null,
                'stale' => $updated === 0 || time() - $updated > 900
            ];
        }
        $mainPowerId = $this->ReadPropertyInteger('EcoflowPowerVariable');
        if ($this->isVariable($mainPowerId)) {
            $result['batteryDischargePositiveW'] = [
                'id' => $mainPowerId,
                'value' => $this->numberValue($mainPowerId),
                'updatedAt' => (int)(IPS_GetVariable($mainPowerId)['VariableUpdated'] ?? 0)
            ];
        }
        $a = $result['batteryChargePositiveW']['value'] ?? null;
        $b = $result['batteryDischargePositiveW']['value'] ?? null;
        if (is_numeric($a) && is_numeric($b)
            && !($result['batteryChargePositiveW']['stale'] ?? true)
            && abs((float)$a + (float)$b) > max(100.0, 0.1 * max(abs((float)$a), abs((float)$b)))) {
            $result['powerSignCheck'] = 'mismatch_check_timestamps_and_meaning';
        }
        $online = $result['onlineCount']['value'] ?? null;
        $devices = $result['deviceCount']['value'] ?? null;
        if (is_numeric($online) && is_numeric($devices) && $devices > 0
            && !($result['onlineCount']['stale'] ?? true) && !($result['deviceCount']['stale'] ?? true)) {
            $result['groupOnline'] = (int)$online >= (int)$devices;
        }
        return $result;
    }

    private function houseHourlyHistory(int $varId, int $now, ?float $factor = null): array
    {
        if (!$this->isVariable($varId) || !function_exists('AC_GetAggregatedValues')) {
            return [];
        }
        $archiveId = $this->archiveId();
        if ($archiveId <= 0 || !AC_GetLoggingStatus($archiveId, $varId)) {
            return [];
        }
        $start = $now - max(2, min(90, $this->ReadPropertyInteger('HistoryDays'))) * 86400;
        try {
            // aggregation level 0 = hour; per-hour averages are power (W), not energy (Wh).
            $values = AC_GetAggregatedValues($archiveId, $varId, 0, $start, $now - 3600, 0);
        } catch (Throwable $e) {
            return [];
        }
        if (!is_array($values)) {
            return [];
        }
        $out = [];
        $scale = $factor ?? $this->ReadPropertyFloat('HousePowerScale');
        foreach ($values as $record) {
            $ts = (int) ($record['TimeStamp'] ?? 0);
            $avg = $record['Avg'] ?? null;
            if ($ts > 0 && is_numeric($avg) && is_finite((float) $avg) && (float) $avg >= 0) {
                $out[] = ['ts' => $ts, 'w' => max(0.0, (float) $avg * $scale)];
            }
        }
        return $out;
    }

    private function temperatureHourlyHistory(int $varId, int $now, float $scale = 1.0): array
    {
        if (!$this->isVariable($varId)) { return []; }
        $archiveId = $this->archiveId();
        if ($archiveId <= 0 || !AC_GetLoggingStatus($archiveId, $varId)) { return []; }
        $start = $now - max(2, min(90, $this->ReadPropertyInteger('HistoryDays'))) * 86400;
        try {
            $records = AC_GetAggregatedValues($archiveId, $varId, 0, $start, $now - 3600, 0);
        } catch (Throwable $e) { return []; }
        if (!is_array($records)) { return []; }
        $out = [];
        foreach ($records as $record) {
            $ts = (int) ($record['TimeStamp'] ?? 0);
            $value = $record['Avg'] ?? null;
            if ($ts > 0 && is_numeric($value) && is_finite((float) $value)) {
                $out[$ts] = (float) $value * $scale;
            }
        }
        return $out;
    }

    private function estimateHouse(
        array $history, int $ts, ?float $current, ?float $futureTemp,
        array $outdoorHistory, ?float $hotWaterCurrent, array $hotWaterHistory,
        array $flowHistory
    ): array {
        $hour = (int) date('G', $ts);
        $weekend = (int) date('N', $ts) >= 6;
        $same = [];
        $hourOnly = [];
        $weighted = [];
        $weightSum = 0.0;
        $weightedTotal = 0.0;
        foreach ($history as $item) {
            if ((int) date('G', $item['ts']) !== $hour) { continue; }
            $hourOnly[] = $item['w'];
            if (((int) date('N', $item['ts']) >= 6) === $weekend) { $same[] = $item['w']; }
            $t = $item['ts'];
            if ($futureTemp === null || !isset($outdoorHistory[$t])) { continue; }
            // Similar-weather hours get more weight; all terms are learned from the measured house total.
            $weight = max(0.05, exp(-abs($outdoorHistory[$t] - $futureTemp) / 5.0));
            if (((int) date('N', $t) >= 6) !== $weekend) { $weight *= 0.5; }
            // Domestic hot water has short-lived relevance; do not assume this morning's WW temp all day.
            if ($hotWaterCurrent !== null && $ts <= time() + 7200 && isset($hotWaterHistory[$t])) {
                $weight *= max(0.2, exp(-abs($hotWaterHistory[$t] - $hotWaterCurrent) / 7.0));
            }
            // Flow is a model feature when archived; it does not create a fictitious 2000W load.
            if ($flowHistory !== [] && isset($flowHistory[$t])) {
                $nowFlow = $this->numberValue($this->ReadPropertyInteger('FlowTemperatureVariable'), $this->ReadPropertyFloat('FlowTemperatureScale'));
                if ($nowFlow !== null && $ts <= time() + 3600) {
                    $weight *= max(0.3, exp(-abs($flowHistory[$t] - $nowFlow) / 9.0));
                }
            }
            $weightSum += $weight;
            $weightedTotal += $weight * $item['w'];
            $weighted[] = $item['w'];
        }
        if (count($weighted) >= 8 && $weightSum >= 1.0) {
            return ['value' => round($weightedTotal / $weightSum, 3), 'source' => 'archive_weather_conditioned'];
        }
        if (count($same) >= 3) { return ['value' => $this->robustMean($same), 'source' => 'archive']; }
        if (count($hourOnly) >= 3) { return ['value' => $this->robustMean($hourOnly), 'source' => 'archive']; }
        if ($current !== null && $current >= 0) { return ['value' => $current, 'source' => 'current_value']; }
        $fallback = $this->ReadPropertyInteger('FallbackHouseW');
        return ['value' => $fallback >= 0 ? (float) $fallback : null, 'source' => 'configured_fallback'];
    }

    private function robustMean(array $numbers): float
    {
        sort($numbers, SORT_NUMERIC);
        $count = count($numbers);
        $trim = $count >= 8 ? (int) floor($count * 0.1) : 0;
        $usable = array_slice($numbers, $trim, $count - 2 * $trim);
        return round(array_sum($usable) / count($usable), 3);
    }

    private function extractPvSlots(array $data): array
    {
        $list = $this->findSlotList($data);
        $out = [];
        foreach ($list as $entry) {
            if (!is_array($entry) || (array_key_exists('valid', $entry) && $entry['valid'] !== true)) { continue; }
            [$start, $end] = $this->slotTime($entry);
            if ($start <= 0 || $end <= $start) { continue; }
            $power = $this->firstNumber($entry, ['forecast_power_w', 'pvW', 'powerW', 'meanW', 'averageW', 'forecastW', 'power_w', 'pvPowerW', 'leistungW', 'valueW']);
            if ($power === null) {
                $energy = $this->firstNumber($entry, ['forecast_energy_wh_full_hour', 'energyWh', 'yieldWh', 'ertragWh']);
                if ($energy !== null) { $power = $energy * 3600 / ($end - $start); }
            }
            if ($power === null) {
                $kwh = $this->firstNumber($entry, ['energyKWh', 'yieldKWh', 'kwh']);
                if ($kwh !== null) { $power = $kwh * 1000 * 3600 / ($end - $start); }
            }
            if ($power === null) { continue; }
            $out[] = ['start' => $start, 'end' => $end, 'power' => max(0.0, $power * $this->ReadPropertyFloat('PvPowerScale'))];
        }
        usort($out, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        return $out;
    }

    private function extractWeatherSlots(array $data): array
    {
        // Separately generated temperature forecasts may be used for planning,
        // but explicitly invalid/stale data is NOT treated as an actual outlook.
        if (($data['valid'] ?? true) === false || ($data['valid_for_automation'] ?? true) === false) {
            return [];
        }
        $until = $data['valid_until'] ?? $data['validUntil'] ?? null;
        if ($until !== null && is_numeric($until) && (int)$until < time()) {
            return [];
        }
        $list = $this->findSlotList($data);
        $out = [];
        $seen = [];
        foreach ($list as $entry) {
            if (!is_array($entry) || (array_key_exists('valid', $entry) && $entry['valid'] !== true)) { continue; }
            [$start, $end] = $this->slotTime($entry);
            $temperature = $this->firstNumber($entry, ['tempC', 'temperatureC', 'temperature', 't2m', 'temp', 'temp_c']);
            if ($start > 0 && $end > $start && $end - $start <= 7200 && $temperature !== null
                && $temperature >= -55.0 && $temperature <= 65.0 && !isset($seen[$start])) {
                $out[] = ['start' => $start, 'end' => $end, 'temp' => $temperature];
                $seen[$start] = true;
            }
        }
        usort($out, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        return $out;
    }

    private function findSlotList(array $data): array
    {
        if (array_is_list($data)) { return $data; }
        foreach (['slots', 'hours', 'hourly', 'intervals', 'forecast', 'data', 'points', 'values'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                if (array_is_list($data[$key])) { return $data[$key]; }
                foreach (['slots', 'hours', 'intervals', 'data', 'values'] as $nested) {
                    if (isset($data[$key][$nested]) && is_array($data[$key][$nested]) && array_is_list($data[$key][$nested])) {
                        return $data[$key][$nested];
                    }
                }
            }
        }
        return [];
    }

    private function slotTime(array $item): array
    {
        $start = $this->firstTime($item, ['start_ts', 'startTs', 'start', 'from', 'startTime', 'time', 'timestamp', 'ts', 'validFrom']);
        $end = $this->firstTime($item, ['end_ts', 'endTs', 'end', 'to', 'endTime', 'validUntil']);
        if ($end <= 0 && $start > 0) { $end = $start + 3600; }
        return [$start, $end];
    }

    private function firstTime(array $item, array $keys): int
    {
        foreach ($keys as $key) {
            if (!isset($item[$key])) { continue; }
            $value = $item[$key];
            if (is_numeric($value)) {
                $ts = (int) $value;
                return $ts > 100000000000 ? (int) floor($ts / 1000) : $ts;
            }
            if (is_string($value)) {
                $parsed = strtotime($value);
                if ($parsed !== false) { return $parsed; }
            }
        }
        return 0;
    }

    private function firstNumber(array $entry, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($entry[$key]) && is_numeric($entry[$key])) {
                $v = (float) $entry[$key];
                if (is_finite($v)) { return $v; }
            }
        }
        return null;
    }

    /** Overlap-weighted averages avoid treating 25-minute periods as full hours. */
    private function lookupPower(array $slots, int $start, int $end): ?float
    {
        $covered = 0;
        $sum = 0.0;
        foreach ($slots as $entry) {
            $overlap = max(0, min($end, $entry['end']) - max($start, $entry['start']));
            if ($overlap > 0) {
                $covered += $overlap;
                $sum += $entry['power'] * $overlap;
            }
        }
        return $covered >= ($end - $start) - 2 && $covered > 0 ? round($sum / $covered, 3) : null;
    }

    private function lookupTemperature(array $slots, int $start, int $end): ?float
    {
        $duration = 0;
        $sum = 0.0;
        foreach ($slots as $entry) {
            $overlap = max(0, min($end, $entry['end']) - max($start, $entry['start']));
            $duration += $overlap;
            $sum += $entry['temp'] * $overlap;
        }
        return $duration >= ($end - $start) - 2 && $duration > 0 ? round($sum / $duration, 2) : null;
    }

    private function discoverCandidates(): array
    {
        $results = [];
        foreach (IPS_GetInstanceList() as $id) {
            $name = IPS_GetName($id);
            if (stripos($name, 'PVWetter') !== false || stripos($name, 'DWD MOSMIX') !== false || stripos($name, 'DWD Wetter') !== false) {
                $pvID = $this->childByIdent((int) $id, 'DWD_PV_LEISTUNG_24H_JSON');
                if ($pvID > 0) { $results['PVWetterInstance'] = ['id' => $id, 'name' => $name]; break; }
            }
        }
        $pvInstance = (int) ($results['PVWetterInstance']['id'] ?? $this->ReadPropertyInteger('PVWetterInstance'));
        if ($pvInstance > 0) {
            foreach (['PVForecastVariable' => 'DWD_PV_LEISTUNG_24H_JSON', 'PVValidVariable' => 'DWD_PV_LEISTUNG_24H_VALID'] as $property => $ident) {
                $id = $this->childByIdent($pvInstance, $ident);
                if ($id > 0) { $results[$property] = ['id' => $id, 'name' => $ident]; }
            }
        }
        foreach (IPS_GetInstanceList() as $id) {
            if (stripos(IPS_GetName($id), 'SmartCharge') !== false || stripos(IPS_GetName($id), 'Luna SmartCharge') !== false) {
                $results['SmartChargeInstance'] = ['id' => $id, 'name' => IPS_GetName($id)];
                break;
            }
        }
        // Only suggest an unambiguous EnergyAnalyzer module instance; user must confirm.
        if (function_exists('IPS_GetInstanceListByModuleID')) {
            $analyzerIds = IPS_GetInstanceListByModuleID('{A17A9922-7467-46E4-8340-F9A6F85B2E43}');
            if (is_array($analyzerIds) && count($analyzerIds) === 1) {
                $aid = (int)$analyzerIds[0];
                $results['EnergyAnalyzerInstance'] = ['id'=>$aid,'name'=>IPS_GetName($aid)];
            }
        }
        // Suggestions for numeric sources are deliberately NOT auto-adopted: power scope / sign may differ.
        $keywords = [
            'PvCurrentVariable' => ['pv leistung', 'pv-leistung', 'pv erzeugung'],
            'HousePowerVariable' => ['hausverbrauch', 'house consumption', 'hausleistung', 'gesamtverbrauch'],
            'GridPowerVariable' => ['netzbezug', 'netzentnahme', 'netzleistung'],
            'WasherPowerVariable' => ['waschmaschine leistung', 'waschmaschine power'],
            'DryerPowerVariable' => ['trockner leistung', 'trockner power'],
            'BatterySocVariable' => ['speicher soc', 'battery soc', 'akku soc'],
            'OutsideTemperatureVariable' => ['außentemperatur', 'aussentemperatur'],
            'HotWaterTemperatureVariable' => ['warmwassertemperatur', 'warmwasser ist'],
        ];
        $manualSuggestions = [];
        foreach (IPS_GetVariableList() as $id) {
            $name = mb_strtolower(IPS_GetName($id));
            foreach ($keywords as $property => $patterns) {
                foreach ($patterns as $pattern) {
                    if (str_contains($name, mb_strtolower($pattern)) && !isset($manualSuggestions[$property])) {
                        $manualSuggestions[$property] = ['id' => $id, 'name' => IPS_GetName($id)];
                    }
                }
            }
        }
        return ['suggestions' => $results, 'manualReview' => $manualSuggestions,
            'note' => 'Nur eindeutig benannte Modulquellen sind automatisch übernehmbar. Andere Vorschläge bitte manuell nach Messpunkt, Vorzeichen und Einheit prüfen.'];
    }

    private function archiveId(): int
    {
        $ids = IPS_GetInstanceListByModuleID('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        return count($ids) > 0 ? (int) $ids[0] : 0;
    }

    private function source(string $property, string $instanceProperty, string $ident): int
    {
        $id = $this->ReadPropertyInteger($property);
        if ($this->isVariable($id)) { return $id; }
        return $this->childByIdent($this->ReadPropertyInteger($instanceProperty), $ident);
    }

    private function childByIdent(int $parent, string $ident): int
    {
        if ($parent <= 0 || !IPS_InstanceExists($parent)) { return 0; }
        foreach (IPS_GetChildrenIDs($parent) as $child) {
            if (IPS_GetObject($child)['ObjectIdent'] === $ident && $this->isVariable($child)) {
                return $child;
            }
        }
        return 0;
    }

    private function isVariable(int $id): bool
    {
        return $id > 0 && IPS_VariableExists($id);
    }

    private function numberValue(int $id, float $scale = 1.0): ?float
    {
        if (!$this->isVariable($id)) { return null; }
        $value = GetValue($id);
        if (!is_numeric($value)) { return null; }
        $result = (float) $value * $scale;
        return is_finite($result) ? $result : null;
    }

    private function booleanValue(int $id): ?bool
    {
        if (!$this->isVariable($id) || IPS_GetVariable($id)['VariableType'] !== 0) { return null; }
        return (bool) GetValueBoolean($id);
    }

    private function readJsonVariable(int $id): ?array
    {
        if (!$this->isVariable($id) || IPS_GetVariable($id)['VariableType'] !== 3) { return null; }
        $value = json_decode(GetValueString($id), true);
        return is_array($value) ? $value : null;
    }

    private function sourceInfo(string $role, int $id, bool $ok): array
    {
        $modified = $this->isVariable($id) ? (int) IPS_GetVariable($id)['VariableUpdated'] : null;
        return ['role' => $role, 'updatedAt' => $modified ?: null, 'status' => $ok ? 'ok' : 'unavailable'];
    }

    private function unavailable(string $consumerId, string $reason, ?array $old = null): array
    {
        return [
            'schemaVersion' => 1, 'producer' => 'SymconEnergyManager',
            'forecastId' => $old['forecastId'] ?? null, 'generatedAt' => $old['generatedAt'] ?? null,
            'validUntil' => $old['validUntil'] ?? null, 'timezone' => date_default_timezone_get(),
            'consumerId' => $consumerId, 'status' => 'unavailable', 'budgetKind' => 'advisory',
            'houseScope' => 'excluding_managed_flexible_and_storage',
            'storagePolicy' => 'pv_charge_priority_no_flex_discharge', 'isExample' => false,
            'horizonStart' => $old['horizonStart'] ?? null, 'horizonEnd' => $old['horizonEnd'] ?? null,
            'issues' => [$reason], 'slots' => []
        ];
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
