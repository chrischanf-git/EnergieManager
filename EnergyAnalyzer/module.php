<?php

declare(strict_types=1);

/**
 * EnergyAnalyzer 0.3.20 – persistent rolling house learning and thermal hourly context.
 * Processes small archive chunks, checks suspicious aggregates with bounded raw queries.
 * Does not control devices and does not change EnergyManager's established forecast contract.
 */
require_once __DIR__ . '/libs/Plausibility.php';
require_once __DIR__ . '/libs/ApplianceCycles.php';
require_once __DIR__ . '/libs/ArchiveStateCodec.php';
require_once __DIR__ . '/libs/ArchiveShardState.php';
require_once __DIR__ . '/libs/WallboxEpoch.php';
require_once __DIR__ . '/libs/ThermalContext.php';
require_once __DIR__ . '/libs/ThermalCycles.php';
require_once __DIR__ . '/libs/HeatCycleShardState.php';
require_once __DIR__ . '/../libs/VisualDashboard.php';
require_once __DIR__ . '/../libs/FormLayout.php';
require_once __DIR__ . '/../libs/ConsumptionModel.php';
require_once __DIR__ . '/../libs/RollingLearning.php';

class EnergyAnalyzer extends IPSModuleStrict
{
    private const PRIMARY_PRIORITY = 100;
    private const MAX_ADDITIONAL_SOURCES = 60;
    private const MAX_SOURCES_PER_ROLE = 9;
    private const ARCHIVE_MODULE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const ROLES = [
        'HousePower' => 'Hausleistung – gesamter Hausverbrauch W',
        'WallboxPower' => 'Wallbox-Ladeleistung W (für bereinigtes Hausprofil)',
        'GridPower' => 'Netzbezug / Netzleistung W',
        'WasherPower' => 'Waschmaschine – Leistung W',
        'DryerPower' => 'Trockner – Leistung W',
        'PvPower' => 'PV-Leistung W',
        'OutsideC' => 'Außentemperatur °C',
        'HotWaterC' => 'Warmwasser Ist °C',
        'HotWaterTargetC' => 'Warmwasser Soll °C',
        'FlowC' => 'Vorlauf °C',
        'ReturnC' => 'Rücklauf °C',
        'BydSoc' => 'BYD Ladezustand %',
        'BydPower' => 'BYD Batterieleistung W',
        'EcoSoc' => 'EcoFlow Gruppen-Ladezustand %',
        'EcoPower' => 'EcoFlow Batterieleistung W'
    ];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('ArchiveInstance', 0);
        $this->RegisterPropertyInteger('HistoryYears', 3);
        // Empty = time of first archived wallbox power; optional explicit local installation date.
        $this->RegisterPropertyString('WallboxInstalledAt', '');
        $this->RegisterPropertyInteger('ChunkDays', 14);
        $this->RegisterPropertyBoolean('AutoContinue', false);
        // Unlike the finite initial scan, this timer keeps an already trained
        // model up to date. Enabled by default for existing completed instances.
        $this->RegisterPropertyBoolean('ContinuousLearning', true);
        $this->RegisterPropertyInteger('LearningRefreshMinutes', 120);
        $this->RegisterPropertyInteger('LearningArchiveDelayMinutes', 120);
        $this->RegisterPropertyInteger('LearningMaxHoursPerStep', 24);
        $this->RegisterPropertyBoolean('ArchiveProgressLogging', true);
        $this->RegisterPropertyInteger('UpdateMinutes', 15);
        foreach (self::ROLES as $role => $_) {
            $this->RegisterPropertyInteger($role . 'Variable', 0);
            $this->RegisterPropertyFloat($role . 'Scale', in_array($role, ['HotWaterC', 'HotWaterTargetC', 'FlowC', 'ReturnC'], true) ? 0.1 : 1.0);
        }
        // Additional historical replacements, stored separately from the legacy single-ID settings.
        $this->RegisterPropertyString('AdditionalArchivedSources', '[]');
        $this->RegisterPropertyBoolean('EnableQualityFiltering', true);
        $this->RegisterPropertyBoolean('EnableRawCorrections', true);
        $this->RegisterPropertyInteger('MaxRawChecksPerStep', 16);
        $this->RegisterPropertyInteger('MinRawCoveragePercent', 80);
        $this->RegisterPropertyString('PlausibilityOverrides', '[]');
        // Independent, low-CPU event analysis on time-bounded raw archive samples.
        $this->RegisterPropertyInteger('WasherStartW', 25);
        $this->RegisterPropertyInteger('DryerStartW', 25);
        $this->RegisterPropertyInteger('ApplianceStartHoldMinutes', 3);
        $this->RegisterPropertyInteger('ApplianceIdleMinutes', 20);
        $this->RegisterPropertyInteger('ApplianceMinCycleMinutes', 15);
        $this->RegisterPropertyInteger('ApplianceMinCycleEnergyWh', 50);
        $this->RegisterPropertyInteger('ApplianceMaxCycleMinutes', 480);
        $this->RegisterPropertyInteger('ApplianceSampleMaxAgeMinutes', 60);
        $this->RegisterPropertyInteger('ApplianceRawCapPerStep', 8000);
        $this->RegisterPropertyInteger('ApplianceChunkHours', 24);
        $this->RegisterPropertyBoolean('AutoContinueThermal', false);
        $this->RegisterPropertyInteger('ThermalChunkDays', 14);
        $this->RegisterPropertyInteger('ThermalUpdateMinutes', 30);
        // Independent, low-cost refresh of the completed hourly heating context.
        // Does not start the first multi-year scan and does not modify the house model.
        $this->RegisterPropertyBoolean('ContinuousThermalLearning', true);
        $this->RegisterPropertyInteger('ThermalRefreshMinutes', 120);
        $this->RegisterPropertyInteger('ThermalArchiveDelayMinutes', 120);
        $this->RegisterPropertyInteger('ThermalMaxHoursPerStep', 24);
        // Independent, raw-temperature five-minute cycle detector. This deliberately
        // does NOT extend ROLES or the main archive-model fingerprint.
        $this->RegisterPropertyInteger('HeatPumpHoursVariable', 0);
        $this->RegisterPropertyFloat('HeatPumpHoursScale', 1.0); // counter units -> hours
        $this->RegisterPropertyFloat('HeatCycleHeatingRiseK', 8.0);
        $this->RegisterPropertyFloat('HeatCycleDhwRiseK', 16.0);
        $this->RegisterPropertyFloat('HeatCycleDhwHysteresisK', 4.0);
        $this->RegisterPropertyInteger('HeatCycleElectricRiseW', 900);
        $this->RegisterPropertyInteger('HeatCycleMaxCycleMinutes', 180);
        $this->RegisterPropertyInteger('HeatCycleChunkHours', 24);
        $this->RegisterPropertyInteger('HeatCycleRawCapPerStep', 8000);
        $this->RegisterPropertyInteger('HeatCycleSampleMaxAgeMinutes', 75);
        $this->RegisterPropertyBoolean('AutoContinueHeatCycles', false);
        $this->RegisterPropertyInteger('HeatCycleUpdateMinutes', 10);
        $this->RegisterPropertyBoolean('AutoContinueAppliances', false);
        $this->RegisterPropertyInteger('ApplianceUpdateMinutes', 60);
        $this->RegisterTimer('ContinueThermalAnalysis', 0, 'SEA_ProcessThermalNext($_IPS["TARGET"]);');
        $this->RegisterTimer('ContinueHeatCycles', 0, 'SEA_ProcessHeatCyclesNext($_IPS["TARGET"]);');
        $this->RegisterTimer('ContinueApplianceAnalysis', 0, 'SEA_ProcessApplianceNext($_IPS["TARGET"]);');
        $this->RegisterTimer('ContinueAnalysis', 0, 'SEA_ProcessNext($_IPS["TARGET"]);');
        $this->RegisterTimer('ContinueLearning', 0, 'SEA_RefreshLearning($_IPS["TARGET"]);');
        $this->RegisterTimer('ContinueThermalLearning', 0, 'SEA_RefreshThermalLearning($_IPS["TARGET"]);');
        $this->RegisterVariableString('AnalysisStatus', 'Archiv-Analyse Status', '', 10);
        $this->RegisterVariableString('AnalysisSummary', 'Archiv-Analyse Ergebnis (JSON)', '', 20);
        $this->RegisterVariableString('ApplianceStatus', 'Gerätezyklen – Status', '', 30);
        $this->RegisterVariableString('ApplianceSummary', 'Gerätezyklen – Übersicht (JSON)', '', 40);
        $this->RegisterVariableString('ThermalStatus', 'Wärmepumpen-Kontext – Status', '', 45);
        $this->RegisterVariableInteger('ThermalLastCheckTs', 'Heizungs-Stundenkontext – letzte Nachlernprüfung (Unix)', [], 91);
        $this->RegisterVariableString('ThermalLastResult', 'Heizungs-Stundenkontext – Ergebnis der Nachlernprüfung', '', 92);
        $this->RegisterVariableString('HeatCycleStatus', 'Wärmepumpen-Zyklen – Status', '', 46);
        // Unlike SetBuffer(), this is persisted by Symcon across service restarts.
        // Stores only a compressed statistical checkpoint, never raw archive rows.
        $this->RegisterVariableString('ArchiveCheckpoint', 'Archiv-Analyse Zwischenstand (intern, Altformat)', '', 95);
        // Small, separately logged progress indicators. Never place the full
        // multi-year statistics in the Archive Control variable history.
        $this->RegisterVariableInteger('ArchiveProgressTs', 'Archiv – letzter abgeschlossener Zeitpunkt (Unix)', [], 81);
        $this->RegisterVariableFloat('ArchiveProgressPercent', 'Archiv – Fortschritt in Prozent', [], 82);
        $this->RegisterVariableInteger('ArchiveProgressChunks', 'Archiv – verarbeitete Abschnitte', [], 83);
        $this->RegisterVariableInteger('LearningLastCheckTs', 'Lernmodell – letzte automatische Pruefung (Unix)', [], 89);
        $this->RegisterVariableString('LearningLastResult', 'Lernmodell – Ergebnis der letzten Pruefung', '', 90);
        $this->RegisterVariableInteger('ThermalProgressTs', 'Heizungsanalyse – letzter abgeschlossener Zeitpunkt', [], 85);
        $this->RegisterVariableFloat('ThermalProgressPercent', 'Heizungsanalyse – Fortschritt in Prozent', [], 86);
        $this->RegisterVariableInteger('HeatCycleProgressTs', 'Heizzyklen – zuletzt analysierter Zeitpunkt', [], 87);
        $this->RegisterVariableFloat('HeatCycleProgressPercent', 'Heizzyklen – Fortschritt in Prozent', [], 88);
        // Persistent A/B banks: each measurement receives a separate small
        // checkpoint component. The tiny manifest is committed last.
        $this->RegisterAttributeString('ThermalCheckpointCurrent', '');
        $this->RegisterAttributeString('ThermalCheckpointBackup', '');
        $this->RegisterAttributeString('HeatCycleCheckpointCurrent', '');
        $this->RegisterAttributeString('HeatCycleCheckpointBackup', '');
        // Independent, compressed A/B checkpoint for the multi-year 5-minute
        // analysis. The old single-attribute checkpoints are read-only during
        // migration and are kept until two sharded generations are verified.
        $this->RegisterAttributeString('HeatShardManifest', '');
        $this->RegisterAttributeString('HeatShardManifestBackup', '');
        foreach (['A','B'] as $bank) {
            foreach (SEMHeatCycleShardState::names() as $part) {
                $this->RegisterAttributeString('HeatShard' . $bank . '_' . $part, '');
            }
        }
        $this->RegisterAttributeString('ApplianceCheckpointCurrent', '');
        $this->RegisterAttributeString('ApplianceCheckpointBackup', '');
        $this->RegisterAttributeString('AnalysisShardManifest', '');
        $this->RegisterAttributeString('AnalysisShardManifestBackup', '');
        foreach (['A', 'B'] as $bank) {
            foreach (SEMArchiveShardState::names() as $part) {
                $this->RegisterAttributeString('AnalysisShard' . $bank . '_' . $part, '');
            }
        }
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        // Keep the checkpoint in Symcon's persistent object store, hidden from tiles.
        if (function_exists('IPS_SetHidden') && method_exists($this, 'GetIDForIdent')) {
            IPS_SetHidden($this->GetIDForIdent('ArchiveCheckpoint'), true);
        }
        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')
                ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1);
        }
        if ($this->ReadPropertyBoolean('ArchiveProgressLogging')) {
            $this->enableProgressArchiveLogging();
        }
        $this->SetTimerInterval('ContinueAnalysis', $this->ReadPropertyBoolean('AutoContinue') ?
            max(1, min(120, $this->ReadPropertyInteger('UpdateMinutes'))) * 60000 : 0);
        $this->SetTimerInterval('ContinueLearning', $this->ReadPropertyBoolean('ContinuousLearning') ?
            max(30, min(1440, $this->ReadPropertyInteger('LearningRefreshMinutes'))) * 60000 : 0);
        $this->SetTimerInterval('ContinueThermalAnalysis', $this->ReadPropertyBoolean('AutoContinueThermal') ?
            max(1, min(240, $this->ReadPropertyInteger('ThermalUpdateMinutes'))) * 60000 : 0);
        $this->SetTimerInterval('ContinueThermalLearning', $this->ReadPropertyBoolean('ContinuousThermalLearning') ?
            max(30, min(1440, $this->ReadPropertyInteger('ThermalRefreshMinutes'))) * 60000 : 0);
        $this->SetTimerInterval('ContinueApplianceAnalysis', $this->ReadPropertyBoolean('AutoContinueAppliances') ?
            max(1, min(240, $this->ReadPropertyInteger('ApplianceUpdateMinutes'))) * 60000 : 0);
        $this->SetTimerInterval('ContinueHeatCycles', $this->ReadPropertyBoolean('AutoContinueHeatCycles') ?
            max(1, min(240, $this->ReadPropertyInteger('HeatCycleUpdateMinutes'))) * 60000 : 0);
    }

    public function GetConfigurationForm(): string
    {
        $elements = [
            ['type' => 'Label', 'caption' => 'EnergyAnalyzer 0.3.20: Strom-, Wetter-, Heizungs- und Warmwasserdaten analysieren. Nur lesend: Archiv und Geraete werden NICHT veraendert.'],
            ['type' => 'SelectInstance', 'name' => 'ArchiveInstance', 'caption' => 'Symcon Archiv Control (leer = erste Archivinstanz automatisch)'],
            ['type' => 'NumberSpinner', 'name' => 'HistoryYears', 'caption' => 'Historischer Analysezeitraum (Jahre)', 'minimum' => 1, 'maximum' => 15],
            ['type' => 'NumberSpinner', 'name' => 'ChunkDays', 'caption' => 'Archivtage je Analyseschritt (1–90; ab 30 Tagen erhöhtes Speicher-Risiko)', 'minimum' => 1, 'maximum' => 90],
            ['type' => 'CheckBox', 'name' => 'AutoContinue', 'caption' => 'Archivabschnitte regelmäßig weiterverarbeiten (Standard AUS)'],
            ['type' => 'CheckBox', 'name' => 'ArchiveProgressLogging', 'caption' => 'Fortschrittsvariablen im Symcon-Archiv aufzeichnen (kleine Zahlenwerte)'],
            ['type' => 'Label', 'caption' => 'FORTSCHRITT: Die letzte bearbeitete Zeit, Prozent und Abschnittszahl werden als sichtbare Variablen geschrieben und bei Aktivierung archiviert. Die grossen statistischen Lernmodelle liegen dagegen in kleinen, dauerhaft gespeicherten Modul-Attributen. Ein Prozentwert alleine kann die Statistik NICHT wiederherstellen. Alt-Zwischenstaende werden beim naechsten Analyseschritt automatisch umgestellt – bitte NICHT zuruecksetzen.'],
            ['type' => 'Label', 'caption' => 'KONTINUIERLICH LERNEN: Nach der ersten abgeschlossenen Hauptanalyse wird automatisch nur die noch fehlende, vollstaendig archivierte Hausverbrauchshistorie in kleinen Portionen ergaenzt. Automatische Nachanalyse ist standardmaessig EIN, auch wenn "Archivabschnitte regelmaessig weiterverarbeiten" ausgeschaltet ist. Kein Neustart der Hauptanalyse, kein Verlust bestehender Lernwerte.'],
            ['type' => 'CheckBox', 'name' => 'ContinuousLearning', 'caption' => 'Fertiges Hausverbrauchsmodell dauerhaft automatisch nachlernen'],
            ['type' => 'NumberSpinner', 'name' => 'LearningRefreshMinutes', 'caption' => 'Automatisch nach neuen Stunden suchen (Minuten, 30–1440)', 'minimum' => 30, 'maximum' => 1440],
            ['type' => 'NumberSpinner', 'name' => 'LearningArchiveDelayMinutes', 'caption' => 'Nur Stunden vor dieser Sicherheitsverzoegerung auswerten (Minuten, 60–1440)', 'minimum' => 60, 'maximum' => 1440],
            ['type' => 'NumberSpinner', 'name' => 'LearningMaxHoursPerStep', 'caption' => 'Hoechstens neue Archivstunden je Nachlernschritt (1–72)', 'minimum' => 1, 'maximum' => 72],
            ['type' => 'NumberSpinner', 'name' => 'UpdateMinutes', 'caption' => 'Abstand zwischen zwei Analyseschritten (Minuten; ab 1 möglich)', 'minimum' => 1, 'maximum' => 120],
            ['type' => 'Label', 'caption' => 'AKTUELLE / BEVORZUGTE VARIABLE: Die bisherigen Felder bleiben bestehen, sind aber NICHT die einzige Datenquelle. Für frühere IDs im Bereich Zusatzquellen unten weitere Archivvariablen zuordnen. Gleiche Messgröße wird niemals addiert.'],
        ];
        foreach (self::ROLES as $role => $label) {
            if ($role === 'HousePower') {
                $elements[] = ['type' => 'Label', 'caption' => 'HAUSLEISTUNG = aktuelle GESAMTE elektrische Verbrauchsleistung des Hauses, inklusive erfasster Waschmaschine und Trockner; die Einzelgeräte werden hier NICHT zusätzlich addiert. Beispiel: Kostal / Aktueller Gesamtverbrauch / Gesamtverbrauch (ID 25505). Wert in W, keine kWh.'];
            }
            if ($role === 'GridPower') {
                $elements[] = ['type' => 'Label', 'caption' => 'NETZBEZUG getrennt von Hausleistung: aktuelle elektrische Netzbezugsleistung in W (z. B. Kostal / Aktuelle Netzentnahme). Wenn die Variable auch Einspeisung ausgibt: positive Werte = Bezug, negative = Einspeisung; bei umgekehrten Vorzeichen Faktor -1 eintragen. NICHT einen Energiezähler in kWh verwenden. Keine Addition zur Hausleistung.'];
            }
            if ($role === 'WasherPower') {
                $elements[] = ['type' => 'Label', 'caption' => 'WASCHMASCHINE und TROCKNER: jeweilige elektrische IST-Leistung in W, bevorzugt vom Zwischenstecker/Aktor mit Archivierung. Kein Ein/Aus-Status und kein kWh-Zähler. Jede Leistung nur einem Gerät zuordnen. Damit werden später Laufzeiten, Energie je Wasch-/Trockengang und typische Lastprofile erkannt.'];
            }
            $elements[] = ['type' => 'SelectVariable', 'name' => $role . 'Variable', 'caption' => $label . ' - bevorzugte Variable (Priorität 100)', 'validVariableTypes' => [1, 2]];
            $elements[] = ['type' => 'NumberSpinner', 'name' => $role . 'Scale', 'caption' => $label . ' - Rohwertfaktor: W=1, kW=1000, bereits °C=1, KNX ggf. 0,1', 'digits' => 3];
        }
        $roleOptions = [];
        foreach (self::ROLES as $role => $label) {
            $roleOptions[] = ['caption' => $label, 'value' => $role];
        }
        $elements[] = ['type' => 'Label', 'caption' => 'ZUSÄTZLICHE HISTORISCHE VARIABLEN: Über „Hinzufügen“ alte/neue IDs derselben Messgröße ergänzen (bis 60 insgesamt, maximal 8 Zusatzvariablen je Messgröße). Zeitraum leer = Archivabdeckung automatisch. Datum YYYY-MM-DD, Bis ist einschließlich. Pro Stunde wird genau EINE gültige Variable benutzt; höhere Priorität gewinnt (Hauptvariable = 100; Zusatz standardmaessig 50). Andere IDs fuellen zeitliche Lücken. Quelle nie für unterschiedliche Messpunkte verwenden.'];
        $elements[] = [
            'type' => 'List',
            'name' => 'AdditionalArchivedSources',
            'caption' => 'Weitere Archivvariablen je Messgröße (z. B. alte Variablen-ID vor einem Wechsel)',
            'rowCount' => 7,
            'add' => true,
            'delete' => true,
            'columns' => [
                ['name' => 'role', 'caption' => 'Messgröße', 'width' => '165px', 'add' => 'HousePower', 'edit' => ['type' => 'Select', 'options' => $roleOptions]],
                ['name' => 'variableId', 'caption' => 'Historische Variable', 'width' => 'auto', 'add' => 0, 'edit' => ['type' => 'SelectVariable', 'validVariableTypes' => [1, 2]]],
                ['name' => 'scale', 'caption' => 'Faktor', 'width' => '75px', 'add' => 1.0, 'edit' => ['type' => 'NumberSpinner', 'digits' => 3]],
                ['name' => 'priority', 'caption' => 'Priorität', 'width' => '88px', 'add' => 50, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 1, 'maximum' => 999]],
                ['name' => 'fromDate', 'caption' => 'Ab (inkl.)', 'width' => '115px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox', 'validate' => '^$|^[0-9]{4}-[0-9]{2}-[0-9]{2}$']],
                ['name' => 'toDate', 'caption' => 'Bis (inkl.)', 'width' => '115px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox', 'validate' => '^$|^[0-9]{4}-[0-9]{2}-[0-9]{2}$']]
            ]
        ];
        $elements[] = ['type' => 'Label', 'caption' => 'WALLBOX NEU HINZUGEKOMMEN: Bis zur Inbetriebnahme war der komplette Hausverbrauch ohne E-Auto. Diese vollen Stunden werden als Hausverbrauch ohne Wallbox gelernt. AB Inbetriebnahme wird die zeitgleich gemessene Wallbox-Istleistung abgezogen; fehlende Wallbox-Messwerte gelten danach NICHT als null. Leer = Zeitpunkt des ersten archivierten Wallbox-Leistungswerts automatisch verwenden. Bei abweichendem Einbaudatum den tatsächlichen Zeitpunkt manuell setzen.'];
        $elements[] = ['type' => 'ValidationTextBox', 'name' => 'WallboxInstalledAt', 'caption' => 'Wallbox eingebaut / erster moeglicher Ladevorgang (leer = erste Wallbox-Archivaufzeichnung; YYYY-MM-DD oder YYYY-MM-DD HH:MM)', 'validate' => '^$|^[0-9]{4}-[0-9]{2}-[0-9]{2}([ ]+[0-9]{2}:[0-9]{2})?$'];
        $elements[] = ['type' => 'Label', 'caption' => 'PLAUSIBILITAET: Messausreisser ausschliessen. Zuerst werden Stundenmittel sowie Archiv-Minimum und -Maximum geprueft. Verdächtige Stunden werden anhand einzelner archivierter Werte nachgerechnet; einzelne unplausible Werte zählen dabei nicht. Bei zu wenig verwertbaren Daten bleibt die Stunde leer. Normale Lastspruenge (z. B. Waermepumpe) sollen erhalten bleiben.'];
        $elements[] = ['type' => 'CheckBox', 'name' => 'EnableQualityFiltering', 'caption' => 'Plausibilitaetspruefung der Archivwerte aktivieren (empfohlen: AN)'];
        $elements[] = ['type' => 'CheckBox', 'name' => 'EnableRawCorrections', 'caption' => 'Verdaechtige Stunden aus Rohdaten neu berechnen (empfohlen: AN)'];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'MaxRawChecksPerStep', 'caption' => 'Maximal gepruefte Rohdaten-Stunden je Analyseschritt (SymBox-Schonung; Rest wird verworfen)', 'minimum' => 1, 'maximum' => 60];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'MinRawCoveragePercent', 'caption' => 'Mindestanteil gueltiger Rohdaten je gepruefter Stunde (%)', 'minimum' => 50, 'maximum' => 100];
        $elements[] = ['type' => 'Label', 'caption' => 'Standardgrenzen sind bewusst grosszuegig (z. B. Aussentemperatur -55...65 C, Warmwasser 10...90 C, SoC 0...100 %, Hausleistung 0...30000 W). Abweichende Grenzen oder Ausreisser-Schwellen optional unten eintragen. 0 bei Sprung/Spannweite deaktiviert die jeweilige Pruefung. ACHTUNG: zu enge Grenzen koennen reale Heiz- oder Ladeereignisse ausschliessen.'];
        $elements[] = [
            'type' => 'List',
            'name' => 'PlausibilityOverrides',
            'caption' => 'Optionale Grenzwerte pro Messgroesse (leer = konservative Standardwerte)',
            'rowCount' => 4, 'add' => true, 'delete' => true,
            'columns' => [
                ['name' => 'role', 'caption' => 'Messgroesse', 'width' => '165px', 'add' => 'OutsideC', 'edit' => ['type' => 'Select', 'options' => $roleOptions]],
                ['name' => 'min', 'caption' => 'Min', 'width' => '85px', 'add' => -50, 'edit' => ['type' => 'NumberSpinner', 'digits' => 2]],
                ['name' => 'max', 'caption' => 'Max', 'width' => '85px', 'add' => 60, 'edit' => ['type' => 'NumberSpinner', 'digits' => 2]],
                ['name' => 'hourSpike', 'caption' => 'Stunden-Sprung', 'width' => '105px', 'add' => 12, 'edit' => ['type' => 'NumberSpinner', 'digits' => 2]],
                ['name' => 'rawSpike', 'caption' => 'Rohwert-Sprung', 'width' => '108px', 'add' => 9, 'edit' => ['type' => 'NumberSpinner', 'digits' => 2]],
                ['name' => 'hourSpread', 'caption' => 'Stunden-Spannweite', 'width' => '120px', 'add' => 20, 'edit' => ['type' => 'NumberSpinner', 'digits' => 2]]
            ]
        ];
        $elements[] = ['type' => 'Label', 'caption' => 'THERMISCHE KONTEXTANALYSE v0.3.9: Eigenstaendiger, wiederaufnehmbarer Statistiklauf aus historischen Haus-, Wetter-, Vorlauf-, Ruecklauf- und Warmwasser-Stunden. Nur wenn zeitgleich Wallbox und Geraete gemessen sind, entsteht eine bereinigte Leistungs-Gegenueberstellung. Ergebnis ist KEINE gemessene Verdichterleistung. Das aktive Verbrauchsmodell wird nicht veraendert.'];
        $elements[] = ['type' => 'Label', 'caption' => 'STUNDENKONTEXT NACHLERNEN: Nach der abgeschlossenen Erst-Analyse werden neue, vollstaendig archivierte Stunden (Hausleistung + Aussentemperatur) automatisch nachgetragen. Der vorhandene statistische Zustand wird erweitert; kein Zuruecksetzen der alten rund 17.000 Stunden und keine Veraenderung der 5-Minuten-Zyklen. Standard EIN, eigenstaendiger Timer.'];
        $elements[] = ['type' => 'CheckBox', 'name' => 'ContinuousThermalLearning', 'caption' => 'Fertigen Heizungs-Stundenkontext dauerhaft automatisch nachlernen'];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ThermalRefreshMinutes', 'caption' => 'Nach neuen Heizkontext-Stunden suchen (Minuten, 30–1440)', 'minimum' => 30, 'maximum' => 1440];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ThermalArchiveDelayMinutes', 'caption' => 'Sicherheitsabstand zu aktuellen Heiz-/Wetterwerten (Minuten, 60–1440)', 'minimum' => 60, 'maximum' => 1440];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ThermalMaxHoursPerStep', 'caption' => 'Maximale neue Stunden je automatischem Schritt (1–72)', 'minimum' => 1, 'maximum' => 72];
        $elements[] = ['type' => 'CheckBox', 'name' => 'AutoContinueThermal', 'caption' => 'Erste noch unvollständige Heizungs-Kontextanalyse automatisch fortsetzen (Standard AUS)'];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ThermalChunkDays', 'caption' => 'Heizungs-/Wetter-Archiv je Schritt (Tage, maximal 90; Standard 14)', 'minimum' => 1, 'maximum' => 90];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ThermalUpdateMinutes', 'caption' => 'Abstand zwischen zwei Heizungs-Analyseschritten (Minuten; ab 1)', 'minimum' => 1, 'maximum' => 240];
        $elements[] = ['type' => 'Label', 'caption' => 'V0.3.11 – HEIZ-/WW-ZYKLEN: Zusaetzlicher Zusammenhang von Hausleistungs-Puls und Vorlaufanstieg; der kurze Vorlaufanstieg (Schwellenwert erreicht) und die oft ueber 100 Minuten dauernde Temperaturspur bis zur Abkuehlung werden GETRENNT ausgewiesen. Beides sind keine gemessenen Verdichter-Ein/Aus-Zeiten. Das 5-Minuten-Raster ist aus Rohdaten interpoliert; bei grossen Messabstaenden ist die Erkennung unsicher. WW-Hysterese 4 K ist nur Zusatzsignal. Betriebsstunden sind kumulative Zaehlerstandsdifferenzen. Beim Upgrade nur die Zyklenanalyse zuruecksetzen, NICHT das Haus-Lernmodell oder den fertigen Heizungs-Stundenkontext.'];
        $elements[] = ['type' => 'SelectVariable', 'name' => 'HeatPumpHoursVariable', 'caption' => 'Optional: Wärmepumpe kumulative Betriebsstunden (Float-Zähler, archiviert)', 'validVariableTypes' => [1, 2]];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatPumpHoursScale', 'caption' => 'Betriebsstunden-Faktor: Stunden = 1; Minuten = 0,016667', 'digits' => 6, 'minimum' => 0.000001, 'maximum' => 100];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleHeatingRiseK', 'caption' => 'Heizzyklus: schneller Vorlaufanstieg (K)', 'digits' => 1, 'minimum' => 4, 'maximum' => 18];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleDhwRiseK', 'caption' => 'Warmwasserzyklus: schneller Vorlaufanstieg (K)', 'digits' => 1, 'minimum' => 8, 'maximum' => 35];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleDhwHysteresisK', 'caption' => 'Warmwasser-Sollhysterese (K; Standard 4)', 'digits' => 1, 'minimum' => 1, 'maximum' => 15];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleElectricRiseW', 'caption' => 'Heizungs-Zyklen: elektrischer Anstieg über Grundlast (W, Standard 900; nur Diagnose)', 'minimum' => 400, 'maximum' => 3000];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleMaxCycleMinutes', 'caption' => 'Maximale Heiz-/WW-Zyklusdauer (Minuten; auch laengere Heizphasen)', 'minimum' => 60, 'maximum' => 480];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleSampleMaxAgeMinutes', 'caption' => 'Vorlauf-Rohwert fortschreiben (Minuten; 75 min kann 20-min-Zyklen verfälschen; Rohdatenabdeckung prüfen)', 'minimum' => 10, 'maximum' => 180];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleChunkHours', 'caption' => 'Maximales Rohdaten-Zeitfenster je Schritt (h; automatische Verkleinerung bei vielen Messwerten)', 'minimum' => 1, 'maximum' => 168];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleRawCapPerStep', 'caption' => 'Gesamtes Rohwertbudget je Heizzyklus-Schritt (Fenster wird bei Bedarf automatisch verkleinert)', 'minimum' => 100, 'maximum' => 9000];
        $elements[] = ['type' => 'CheckBox', 'name' => 'AutoContinueHeatCycles', 'caption' => 'Heizungs-Zyklenanalyse automatisch fortsetzen (Standard AUS)'];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'HeatCycleUpdateMinutes', 'caption' => 'Abstand der Heizzyklus-Durchläufe (Minuten; ab 1)', 'minimum' => 1, 'maximum' => 240];
        $elements[] = ['type' => 'Label', 'caption' => 'BETRIEBSSTUNDEN-GEGENPROBE: Seit 0.3.14 werden elektrisch bestätigte Heiz-/Warmwasserzyklen und plausible Zählerzuwächse je Kalendertag in Europa/Berlin verglichen. Dazu die optionale archivierte HeatPumpHoursVariable zuordnen. Verglichen werden nur Tage mit ausreichend Zählerabdeckung; der Zähler kann andere Betriebsstunden als die Verdichterlaufzeit erfassen. Bereits verarbeitete Analyseabschnitte werden nicht rückwirkend aufgefüllt. Fortschritt und vorhandene Heizzyklen bleiben beim Update erhalten. Keine Steuerung und kein Zuschlag zur Hausprognose.'];
        $elements[] = ['type' => 'Label', 'caption' => 'GERÄTEZYKLEN: Aus den archivierten ROH-Leistungswerten von Waschmaschine und Trockner werden zeitabhängige Laufzeiten, kWh und typische 15-Minuten-Lastverläufe geschätzt. Pro Schritt standardmaessig 24, optional bis 72 Stunden (unter Rohdatenlimit); dieser Scan ist getrennt von der stündlichen Archivprofil-Analyse. Bei fehlenden Rohdaten keine erfundenen Waschzyklen. Zunächst nur Analyse, keine Start- oder Schaltbefehle.'];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'WasherStartW', 'caption' => 'Waschmaschine: Mindestleistung zum Erkennen eines Programms (W)', 'minimum' => 5, 'maximum' => 1000];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'DryerStartW', 'caption' => 'Trockner: Mindestleistung zum Erkennen eines Programms (W)', 'minimum' => 5, 'maximum' => 1000];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceStartHoldMinutes', 'caption' => 'Start erst nach X Minuten über Mindestleistung', 'minimum' => 1, 'maximum' => 10];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceIdleMinutes', 'caption' => 'Programmende nach X Minuten unter Mindestleistung', 'minimum' => 5, 'maximum' => 90];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceMinCycleMinutes', 'caption' => 'Kürzere erkannte Programme verwerfen (Minuten)', 'minimum' => 1, 'maximum' => 120];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceMinCycleEnergyWh', 'caption' => 'Weniger Energie je Programm verwerfen (Wh)', 'minimum' => 0, 'maximum' => 500];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceMaxCycleMinutes', 'caption' => 'Maximale Programmdauer (Minuten; länger = unplausibel)', 'minimum' => 120, 'maximum' => 960];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceSampleMaxAgeMinutes', 'caption' => 'Messwert ohne neue Aufzeichnung maximal X Minuten fortschreiben', 'minimum' => 2, 'maximum' => 240];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceRawCapPerStep', 'caption' => 'Maximale Rohwerte pro Geräte-Analyseschritt (SymBox-Schutz)', 'minimum' => 100, 'maximum' => 9500];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceChunkHours', 'caption' => 'Geräte-Archiv je Schritt lesen (Stunden; max. 168; Rohdatenlimit beachten)', 'minimum' => 1, 'maximum' => 168];
        $elements[] = ['type' => 'CheckBox', 'name' => 'AutoContinueAppliances', 'caption' => 'Gerätezyklen automatisch weiter analysieren (Standard AUS)'];
        $elements[] = ['type' => 'NumberSpinner', 'name' => 'ApplianceUpdateMinutes', 'caption' => 'Abstand zwischen zwei Geräte-Analyseschritten (Minuten; ab 1)', 'minimum' => 1, 'maximum' => 240];
        $elements[] = ['type' => 'Label', 'caption' => 'Qualitaetsbericht: rejectedHours, correctedHours, rejectedRawSamples und rejectedExamples in SEA_GetProfile bzw. Analyseergebnis. Keine Originaldaten werden geloescht. Bei Parameterwechsel: Analyse zuruecksetzen und neu verarbeiten.'];
        $elements[] = ['type' => 'Label', 'caption' => 'ACHTUNG: Änderungen an Variablen, Skalierungen, Grenzwerten oder Zeiträumen erfordern „Analyse zurücksetzen“. Historische Daten bleiben unverändert. Archivkandidaten werden nur vorgeschlagen, nicht automatisch übernommen.'];
        $actions = [
            ['type' => 'Button', 'caption' => 'HTML-SDK-Dashboard: letzten Fehler anzeigen', 'onClick' => 'echo SEA_GetDashboardTransportDiagnostics($id);'],
            ['type' => 'Button', 'caption' => 'Archiv-Zwischenspeicher prüfen (Fortschritt / gesicherte Teilmodelle)', 'onClick' => 'echo SEA_GetArchiveStorageDiagnostics($id);'],
            ['type' => 'Button', 'caption' => 'Archivquellen prüfen (alle zugeordneten IDs)', 'onClick' => 'echo SEA_CheckSources($id);'],
            ['type' => 'Button', 'caption' => 'Wallbox-Installationsgrenze prüfen', 'onClick' => 'echo SEA_GetWallboxBoundary($id);'],
            ['type' => 'Button', 'caption' => 'Archiv-Kandidaten für fehlende Quellen suchen', 'onClick' => 'echo SEA_FindArchiveCandidates($id);'],
            ['type' => 'Button', 'caption' => 'Alternative Archiv-IDs für ALLE Messgrößen finden', 'onClick' => 'echo SEA_FindArchiveAlternatives($id);'],
            ['type' => 'Button', 'caption' => 'Nächsten Archivabschnitt analysieren', 'onClick' => 'echo SEA_ProcessNext($id);'],
            ['type' => 'Button', 'caption' => 'Hausmodell jetzt nachlernen (nur neue Stunden)', 'onClick' => 'echo SEA_RefreshLearning($id); SEA_RefreshProgressBars($id);'],
            ['type' => 'Button', 'caption' => 'Automatisches Nachlernen: Status anzeigen', 'onClick' => 'echo SEA_GetLearningRefreshStatus($id);'],
            ['type' => 'Button', 'caption' => 'Ergebnis anzeigen', 'onClick' => 'echo SEA_GetProfile($id);'],
            ['type' => 'Button', 'caption' => 'Verbrauchsprognose-Lernmodell anzeigen (nur Cache)', 'onClick' => 'echo SEA_GetForecastModel($id);'],
            ['type' => 'Button', 'caption' => 'Plausibilitaetsbericht anzeigen', 'onClick' => 'echo SEA_GetQualityReport($id);'],
            ['type' => 'Button', 'caption' => 'Wetter und Verbrauch: nächsten Zeitabschnitt verknüpfen', 'onClick' => 'echo SEA_ProcessLinkedNext($id);'],
            ['type' => 'Button', 'caption' => 'Temperaturabhängige Analyse anzeigen', 'onClick' => 'echo SEA_GetLinkedProfile($id);'],
            ['type' => 'Button', 'caption' => 'Temperaturanalyse zurücksetzen', 'confirm' => 'Nur Wetter-Verknüpfungsdaten zurücksetzen?', 'onClick' => 'echo SEA_ResetLinkedAnalysis($id);'],
            ['type' => 'Button', 'caption' => 'Wärmepumpen-Kontext: nächsten Archivabschnitt analysieren', 'onClick' => 'echo SEA_ProcessThermalNext($id);'],
            ['type' => 'Button', 'caption' => 'Heizungs-Stundenkontext jetzt nachlernen', 'onClick' => 'echo SEA_RefreshThermalLearning($id); SEA_RefreshProgressBars($id);'],
            ['type' => 'Button', 'caption' => 'Heizungs-Nachlernen: Status anzeigen', 'onClick' => 'echo SEA_GetThermalLearningRefreshStatus($id);'],
            ['type' => 'Button', 'caption' => 'Wärmepumpen-Kontext: Ergebnisse anzeigen', 'onClick' => 'echo SEA_GetThermalProfile($id);'],
            ['type' => 'Button', 'caption' => 'Wärmepumpen-Kontext zurücksetzen', 'confirm' => 'Nur thermische Kontextauswertung zurücksetzen?', 'onClick' => 'echo SEA_ResetThermalAnalysis($id);'],
            ['type' => 'Button', 'caption' => 'Neue Heiz- und Warmwasserzyklen (5 min) analysieren', 'onClick' => 'echo SEA_ProcessHeatCyclesNext($id);'],
            ['type' => 'Button', 'caption' => 'Heiz- und Warmwasserzyklen anzeigen', 'onClick' => 'echo SEA_GetHeatCyclesProfile($id);'],
            ['type' => 'Button', 'caption' => 'Heizzyklen: persistente Speicherung pruefen (A/B)', 'onClick' => 'echo SEA_GetHeatCycleStorageStatus($id);'],
            ['type' => 'Button', 'caption' => 'Nur Heiz-/Warmwasserzyklen zurücksetzen', 'confirm' => 'Nur die NEUE 5-Minuten-Zyklenanalyse zurücksetzen?', 'onClick' => 'echo SEA_ResetHeatCycles($id);'],
            ['type' => 'Button', 'caption' => 'Waschmaschine/Trockner: nächsten Rohdaten-Abschnitt analysieren', 'onClick' => 'echo SEA_ProcessApplianceNext($id);'],
            ['type' => 'Button', 'caption' => 'Wasch-/Trockengänge: Kurzbericht anzeigen', 'onClick' => 'echo SEA_GetApplianceProfile($id);'],
            ['type' => 'Button', 'caption' => 'Wasch-/Trockengänge zurücksetzen', 'confirm' => 'Nur erlernte Gerätezyklen zurücksetzen? Archiv bleibt erhalten.', 'onClick' => 'echo SEA_ResetApplianceAnalysis($id);'],
            ['type' => 'Button', 'caption' => 'Analyse zurücksetzen', 'confirm' => 'Bisherige gelernte Profile zurücksetzen? Die Archivdaten bleiben unberührt.', 'onClick' => 'echo SEA_ResetAnalysis($id);']
        ];
        return json_encode(SEMFormLayout::analyzer($elements, $actions, $this->FormProgressSnapshot()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Cached progress only: no archive scans while opening the configuration page. */
    public function FormProgressSnapshot(): array
    {
        $percent = static function (mixed $value): float {
            $number = is_numeric($value) ? (float)$value : 0.0;
            return is_finite($number) ? round(max(0.0, min(100.0, $number)), 1) : 0.0;
        };
        $fromProfile = static function (array $profile) use ($percent): float {
            if (($profile['status'] ?? '') === 'completed') { return 100.0; }
            $from = (int)($profile['rangeStart'] ?? 0);
            $until = (int)($profile['processedUntil'] ?? 0);
            $end = (int)($profile['targetEnd'] ?? 0);
            return $end > $from ? $percent(100.0 * ($until - $from) / ($end - $from)) : 0.0;
        };
        $read = function (string $getter) use ($fromProfile): float {
            try {
                $data = json_decode($this->$getter(), true);
                return is_array($data) ? $fromProfile($data) : 0.0;
            } catch (Throwable) { return 0.0; }
        };
        $archived = function (string $ident) use ($percent): float {
            try { return $percent($this->GetValue($ident)); }
            catch (Throwable) { return 0.0; }
        };
        return [
            'archive'=>$archived('ArchiveProgressPercent'),
            'linked'=>$read('GetLinkedProfile'),
            'thermal'=>$archived('ThermalProgressPercent'),
            'heat'=>$archived('HeatCycleProgressPercent'),
            'appliances'=>$read('GetApplianceProfile')
        ];
    }

    /** Called after a form action so the progress bar is updated without reopening the instance. */
    public function RefreshProgressBars(): bool
    {
        $progress = $this->FormProgressSnapshot();
        foreach ($progress as $key=>$pct) {
            $formName = 'FormProgress_'.ucfirst($key);
            if (!method_exists($this, 'UpdateFormField')) { continue; }
            try {
                $this->UpdateFormField($formName, 'current', $pct);
                $this->UpdateFormField($formName, 'caption', [
                    'archive'=>'Hauptarchiv', 'linked'=>'Wetter-Verknüpfung',
                    'thermal'=>'Heizungs-Stundenkontext', 'heat'=>'Heiz-/WW-Zyklen (5 Min.)',
                    'appliances'=>'Wasch-/Trocknerprogramme'
                ][$key].' · '.number_format($pct,1,',','.').' %');
            } catch (Throwable) {
                // The user may be viewing the HTML tile rather than the instance form.
            }
        }
        return true;
    }

    /** Fallback when the HTML-SDK transport itself fails. Callable from the instance form. */
    public function GetDashboardTransportDiagnostics(): string
    {
        return json_encode([
            'module' => 'EnergyAnalyzer',
            'instanceId' => $this->InstanceID,
            'serverTime' => time(),
            'lastUiError' => json_decode($this->GetBuffer('UiLastError'), true),
            'hint' => 'Falls Kachel-Buttons nur Fehler zeigen, in der Instanz unter Debug nach Dashboard-Fehler/Dashboard-Transport suchen.'
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** IP-Symcon 9.1 HTML SDK – the instance form remains fully available. */
    public function GetVisualizationTile(): string
    {
        return SEMVisualDashboard::render('analyzer', $this->DashboardState());
    }

    /** Compact overview; never reads historical archive records during rendering. */
    public function DashboardOverview(): array
    {
        $storageError = null;
        $stateError = null;
        try { $state = $this->loadAnalysisState() ?? []; }
        catch (Throwable $e) { $state = []; $stateError = $e->getMessage(); }
        try { $profile = $this->readArchiveBuffer('Profile') ?? []; }
        catch (Throwable $e) { $profile = []; $storageError = $e->getMessage(); }
        if ($profile === [] && $state !== []) {
            // Restore charts from the durable checkpoint after a reboot, or when
            // an older profile buffer has been truncated.
            $profile = $this->profileFromState($state);
        }
        if ($stateError !== null) {
            // Corrupt/truncated STATE is a visible error, never a silent reset.
            $storageError = $stateError;
        }
        $hourly = [];
        foreach (['HousePower','GridPower','PvPower','WasherPower','DryerPower'] as $role) {
            $totals = array_fill(0, 24, 0.0);
            $counts = array_fill(0, 24, 0);
            foreach (($profile['bins'][$role] ?? []) as $key => $stat) {
                $parts = explode('|', (string)$key);
                $hour = isset($parts[2]) ? (int)$parts[2] : -1;
                $count = (int)($stat['samples'] ?? 0);
                if ($hour < 0 || $hour > 23 || $count <= 0) { continue; }
                $totals[$hour] += (float)($stat['mean'] ?? 0) * $count;
                $counts[$hour] += $count;
            }
            $hourly[$role] = [];
            for ($h=0; $h<24; $h++) {
                $hourly[$role][] = $counts[$h] ? round($totals[$h] / $counts[$h], 2) : null;
            }
        }
        $history = [
            'status' => $stateError !== null ? 'error'
                : ($profile['status'] ?? ($state === [] ? 'not_started'
                    : ((int)($state['nextTs'] ?? 0) >= (int)($state['endTs'] ?? PHP_INT_MAX) ? 'completed' : 'partial'))),
            'rangeStart'=>$profile['rangeStart'] ?? $state['startTs'] ?? null,
            'processedUntil'=>$profile['processedUntil'] ?? $state['nextTs'] ?? null,
            'targetEnd'=>$profile['targetEnd'] ?? $state['endTs'] ?? null,
            'chunks'=>$profile['chunks'] ?? $state['chunks'] ?? 0,
            'samples'=>$profile['samples'] ?? $state['samples'] ?? [],
            'quality'=>$profile['quality'] ?? $state['quality'] ?? [],
            'storageError'=>$storageError,
            'hourly'=>$hourly,
            'continuousLearning'=>json_decode($this->GetLearningRefreshStatus(), true) ?: []
        ];
        $ap = json_decode($this->GetApplianceProfile(), true);
        $ap = is_array($ap) ? $ap : [];
        $linked = json_decode($this->GetLinkedProfile(), true);
        $linked = is_array($linked) ? $linked : [];
        $thermal = json_decode($this->GetThermalProfile(), true);
        $thermal = is_array($thermal) ? $thermal : [];
        $thermal['continuousLearning'] = json_decode($this->GetThermalLearningRefreshStatus(), true) ?: [];
        $heatCycles = json_decode($this->GetHeatCyclesProfile(), true);
        $heatCycles = is_array($heatCycles) ? $heatCycles : [];
        try {
            $model = $this->readArchiveBuffer('ForecastModel') ?? [];
            if ($model === [] && $state !== []) {
                $model = SEMConsumptionModel::compile($state, time());
                if (($state['wallboxNormalizationVersion'] ?? 0) < 2
                    && $this->ReadPropertyInteger('WallboxPowerVariable') > 0) {
                    $model['status'] = 'migration_required';
                }
            }
        } catch (Throwable $e) { $model = ['status'=>'error','storageError'=>$e->getMessage()]; }
        $modelSummary = [
            'status'=>$model['status'] ?? 'not_started',
            'generatedAt'=>$model['generatedAt'] ?? null,
            'processedUntil'=>$model['processedUntil'] ?? null,
            'analysisCompleted'=>$model['analysisCompleted'] ?? false,
            'houseSamples'=>$model['houseSamples'] ?? 0,
            'withoutWallboxSamples'=>$model['scopes']['houseWithoutWallbox']['pairedHours'] ?? 0,
            'beforeWallboxHours'=>$model['scopes']['houseWithoutWallbox']['preInstallationHours'] ?? 0,
            'measuredWallboxHours'=>$model['scopes']['houseWithoutWallbox']['measuredWallboxHours'] ?? 0,
            'thermalIndicators'=>$model['thermalIndicators'] ?? [],
            'storageError'=>$model['storageError'] ?? null,
        ];
        return ['forecastModel'=>$modelSummary, 'history'=>$history, 'appliances'=>$ap, 'linked'=>$linked, 'thermal'=>$thermal,
            'heatCycles'=>$heatCycles, 'uiLastError'=>json_decode($this->GetBuffer('UiLastError'), true)];
    }

    /** Current cached results only. The visualization timer MUST NOT read raw archive values. */
    public function DashboardState(): array
    {
        return SEMVisualDashboard::buildState('analyzer', $this->InstanceID,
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
            if (in_array($action, ['reset','resetAppliances','resetLinked','resetThermal','resetHeatCycles'], true)
                && ($request['confirmed'] ?? false) !== true) {
                throw new InvalidArgumentException('Zurücksetzen muss bestätigt werden');
            }
            $response = match ($action) {
                'refresh' => ['status'=>'ok'],
                'ping' => ['status'=>'ok', 'instanceId'=>$this->InstanceID,
                    'serverTime'=>time(), 'note'=>'HTML-SDK-Kommunikation erfolgreich'],
                'search' => SEMVisualDashboard::searchObjects('analyzer', $this->GetConfigurationForm(), $request),
                'save' => SEMVisualDashboard::saveConfiguration($this->InstanceID, 'analyzer',
                    $this->GetConfigurationForm(), $request),
                'storageDiagnostics' => json_decode($this->GetArchiveStorageDiagnostics(), true, 512, JSON_THROW_ON_ERROR),
                'checkSources' => json_decode($this->CheckSources(), true, 512, JSON_THROW_ON_ERROR),
                'wallboxBoundary' => json_decode($this->GetWallboxBoundary(), true, 512, JSON_THROW_ON_ERROR),
                'findCandidates' => json_decode($this->FindArchiveCandidates(), true, 512, JSON_THROW_ON_ERROR),
                'findAlternatives' => json_decode($this->FindArchiveAlternatives(), true, 512, JSON_THROW_ON_ERROR),
                'process' => json_decode($this->ProcessNext(), true, 512, JSON_THROW_ON_ERROR),
                'refreshLearning' => json_decode($this->RefreshLearning(), true, 512, JSON_THROW_ON_ERROR),
                'learningStatus' => json_decode($this->GetLearningRefreshStatus(), true, 512, JSON_THROW_ON_ERROR),
                'profile' => ['status'=>'ok','note'=>'Diagramme im Tab Diagramme & Ergebnisse aktualisiert'],
                'quality' => json_decode($this->GetQualityReport(), true, 512, JSON_THROW_ON_ERROR),
                'forecastModel' => json_decode($this->GetForecastModel(), true, 512, JSON_THROW_ON_ERROR),
                'linked' => json_decode($this->ProcessLinkedNext(), true, 512, JSON_THROW_ON_ERROR),
                'linkedProfile' => json_decode($this->GetLinkedProfile(), true, 512, JSON_THROW_ON_ERROR),
                'thermalNext' => json_decode($this->ProcessThermalNext(), true, 512, JSON_THROW_ON_ERROR),
                'refreshThermalLearning' => json_decode($this->RefreshThermalLearning(), true, 512, JSON_THROW_ON_ERROR),
                'thermalLearningStatus' => json_decode($this->GetThermalLearningRefreshStatus(), true, 512, JSON_THROW_ON_ERROR),
                'thermalProfile' => json_decode($this->GetThermalProfile(), true, 512, JSON_THROW_ON_ERROR),
                'resetThermal' => json_decode($this->ResetThermalAnalysis(), true, 512, JSON_THROW_ON_ERROR),
                'heatCyclesNext' => json_decode($this->ProcessHeatCyclesNext(), true, 512, JSON_THROW_ON_ERROR),
                'heatCyclesProfile' => json_decode($this->GetHeatCyclesProfile(), true, 512, JSON_THROW_ON_ERROR),
                'heatCycleStorage' => json_decode($this->GetHeatCycleStorageStatus(), true, 512, JSON_THROW_ON_ERROR),
                'resetHeatCycles' => json_decode($this->ResetHeatCycles(), true, 512, JSON_THROW_ON_ERROR),
                'processAppliances' => json_decode($this->ProcessApplianceNext(), true, 512, JSON_THROW_ON_ERROR),
                'applianceProfile' => json_decode($this->GetApplianceProfile(), true, 512, JSON_THROW_ON_ERROR),
                'reset' => json_decode($this->ResetAnalysis(), true, 512, JSON_THROW_ON_ERROR),
                'resetAppliances' => json_decode($this->ResetApplianceAnalysis(), true, 512, JSON_THROW_ON_ERROR),
                'resetLinked' => json_decode($this->ResetLinkedAnalysis(), true, 512, JSON_THROW_ON_ERROR),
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

    /**
     * Read-only, independent temperature/house-load alignment in a bounded window.
     * An hourly bin is used only if BOTH the house and outdoor measurements exist.
     * Older archive IDs fill missing hours; overlapping measurements are never added.
     */
    public function ProcessLinkedNext(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->json(['status'=>'unavailable','reason'=>'archive_missing']); }
        try { $groups = $this->configuredSources(); $rules = $this->plausibilityRules(); }
        catch (Throwable $e) { return $this->json(['status'=>'unavailable','reason'=>'invalid_source_configuration','message'=>$e->getMessage()]); }
        $sourceCheck = json_decode($this->CheckSources(), true);
        if (!is_array($sourceCheck) || !isset($sourceCheck['sources']['HousePower'], $sourceCheck['sources']['OutsideC'])) {
            return $this->json(['status'=>'unavailable','reason'=>'house_or_outside_archive_missing']);
        }
        $roles = ['HousePower','OutsideC','HotWaterC','FlowC','ReturnC','WasherPower','DryerPower','GridPower'];
        $available = [];
        foreach ($roles as $role) {
            $valid = [];
            foreach (($sourceCheck['sources'][$role]['selectedVariables'] ?? []) as $info) {
                if (($info['usable'] ?? false) === true) { $valid[(int)$info['id']] = $info; }
            }
            foreach (($groups[$role] ?? []) as $def) {
                if (isset($valid[(int)$def['id']])) {
                    $def['firstArchiveTs'] = (int)($valid[(int)$def['id']]['firstArchiveTs'] ?? 0);
                    $def['lastArchiveTs'] = (int)($valid[(int)$def['id']]['lastArchiveTs'] ?? 0);
                    $available[$role][] = $def;
                }
            }
        }
        if (empty($available['HousePower']) || empty($available['OutsideC'])) {
            return $this->json(['status'=>'unavailable','reason'=>'house_or_outside_archive_missing']);
        }
        $now = intdiv(time(), 3600) * 3600;
        $years = max(1,min(15,$this->ReadPropertyInteger('HistoryYears')));
        $from = strtotime('-'.$years.' years', $now);
        if ($from === false) { return $this->json(['status'=>'unavailable','reason'=>'invalid_window']); }
        $from = intdiv($from, 3600) * 3600;
        // Skip initial years without any overlapping house/outdoor history.
        $from = max($from, min(array_column($available['HousePower'],'firstArchiveTs')),
            min(array_column($available['OutsideC'],'firstArchiveTs')));
        $from = intdiv($from + 3599, 3600) * 3600;
        $fingerprint = hash('sha256', $this->json([
            'model'=>'weather-house-linked-v1','archive'=>$archive,'years'=>$years,
            'sources'=>$groups,'quality'=>$rules,
            'enabled'=>$this->ReadPropertyBoolean('EnableQualityFiltering')
        ]));
        $state = json_decode($this->GetBuffer('LinkedState'), true);
        if (!is_array($state)) {
            $state = ['fingerprint'=>$fingerprint,'rangeStart'=>$from,'nextTs'=>$from,
                'targetEnd'=>$now,'chunks'=>0,'pairs'=>0,'temperatureBins'=>[],
                'skipped'=>[],'warmWaterRises'=>0];
        }
        if (($state['fingerprint'] ?? '') !== $fingerprint) {
            return $this->json(['status'=>'unavailable','reason'=>'configuration_changed_reset_required',
                'note'=>'Wetter-Verknüpfung zurücksetzen, dann erneut verarbeiten.']);
        }
        if ($state['nextTs'] >= $state['targetEnd']) { return $this->GetLinkedProfile(); }
        $start = (int)$state['nextTs'];
        $end = min((int)$state['targetEnd'], $start + min(90,max(1,$this->ReadPropertyInteger('ChunkDays'))) * 86400);
        $hourly = [];
        foreach ($available as $role => $defs) {
            usort($defs, static fn(array $a,array $b): int => (int)$b['priority'] <=> (int)$a['priority']);
            $chosen = [];
            $rule = SEMArchivePlausibility::ruleFor($role, $rules);
            foreach ($defs as $def) {
                $queryStart = max($start,(int)$def['fromTs'],(int)$def['firstArchiveTs']);
                $queryEnd = min($end,(int)$def['toTs'],(int)$def['lastArchiveTs']+3600);
                if ($queryStart >= $queryEnd) { continue; }
                try {
                    $records = AC_GetAggregatedValues($archive, (int)$def['id'], 0, $queryStart, $queryEnd-1, 0);
                } catch (Throwable $e) {
                    return $this->json(['status'=>'unavailable','reason'=>'archive_read_failed',
                        'role'=>$role,'variableId'=>$def['id'],'message'=>$e->getMessage()]);
                }
                if (!is_array($records)) {
                    return $this->json(['status'=>'unavailable','reason'=>'invalid_archive_response','role'=>$role]);
                }
                foreach ($records as $record) {
                    $ts = (int)($record['TimeStamp'] ?? 0);
                    if ($ts < $start || $ts >= $end || $ts < $queryStart || $ts >= $queryEnd
                        || isset($chosen[$ts]) || !is_numeric($record['Avg'] ?? null)) { continue; }
                    $value = (float)$record['Avg'] * (float)$def['scale'];
                    if (!is_finite($value) ||
                        ($this->ReadPropertyBoolean('EnableQualityFiltering') &&
                        SEMArchivePlausibility::aggregateIssue($record,$value,(float)$def['scale'],$rule,null,null) !== null)) {
                        $state['skipped'][$role] = ($state['skipped'][$role] ?? 0)+1;
                        continue;
                    }
                    $chosen[$ts] = round($value, 4);
                }
            }
            $hourly[$role] = $chosen;
        }
        for ($ts=$start;$ts<$end;$ts+=3600) {
            if (!isset($hourly['HousePower'][$ts],$hourly['OutsideC'][$ts])) { continue; }
            $house = (float)$hourly['HousePower'][$ts];
            $outside = (float)$hourly['OutsideC'][$ts];
            if ($house < 0 || !is_finite($outside)) { continue; }
            $lower = max(-40,min(40,(int)floor($outside/5)*5));
            $key = (string)$lower;
            if (!isset($state['temperatureBins'][$key])) {
                $state['temperatureBins'][$key] = ['count'=>0,'houseTotalW'=>0.0,'baseTotalW'=>0.0,'baseCount'=>0];
            }
            $bin = &$state['temperatureBins'][$key];
            $bin['count']++;$bin['houseTotalW'] += $house;
            if (isset($hourly['WasherPower'][$ts],$hourly['DryerPower'][$ts])) {
                $bin['baseTotalW'] += max(0.0,$house-(float)$hourly['WasherPower'][$ts]-(float)$hourly['DryerPower'][$ts]);
                $bin['baseCount']++;
            }
            unset($bin);
            $state['pairs']++;
            if (isset($hourly['HotWaterC'][$ts],$hourly['HotWaterC'][$ts-3600]) &&
                $hourly['HotWaterC'][$ts] - $hourly['HotWaterC'][$ts-3600] >= 1.5) {
                $state['warmWaterRises']++;
            }
        }
        $state['nextTs']=$end;$state['chunks']++;
        $this->SetBuffer('LinkedState', $this->json($state));
        $this->pushDashboardState();
        return $this->json(['status'=>$end >= $state['targetEnd']?'completed':'partial',
            'processedUntil'=>$end,'targetEnd'=>$state['targetEnd'],
            'chunks'=>$state['chunks'],'pairedHours'=>$state['pairs'],
            'excludedAggregateSamples'=>$state['skipped']]);
    }

    public function GetLinkedProfile(): string
    {
        $state = json_decode($this->GetBuffer('LinkedState'), true);
        if (!is_array($state)) { return $this->json(['status'=>'not_started']); }
        $bins = [];
        ksort($state['temperatureBins'], SORT_NUMERIC);
        foreach ($state['temperatureBins'] as $key => $stat) {
            $n = (int)$stat['count'];
            if ($n <= 0) { continue; }
            $baseCount = (int)$stat['baseCount'];
            $bins[] = ['range'=>$key.' bis '.((int)$key+5).' °C','count'=>$n,
                'houseW'=>round((float)$stat['houseTotalW']/$n,1),
                'baseW'=>$baseCount>0?round((float)$stat['baseTotalW']/$baseCount,1):null];
        }
        return $this->json([
            'status'=>$state['nextTs'] >= $state['targetEnd']?'completed':'partial',
            'rangeStart'=>$state['rangeStart'],'processedUntil'=>$state['nextTs'],
            'targetEnd'=>$state['targetEnd'],'chunks'=>$state['chunks'],
            'pairedHours'=>$state['pairs'],'warmWaterRises'=>$state['warmWaterRises'],
            'temperatureBins'=>$bins,'skipped'=>$state['skipped'],
            'note'=>'Temperatur/Verbrauch-Korrelation, noch keine kausale Wärmepumpenerkennung. Bereinigung von Wasch-/Trocknerleistung nur bei vorhandener gemeinsamer Stundenmessung.']
        );
    }

    public function ResetLinkedAnalysis(): string
    {
        $this->SetBuffer('LinkedState','');
        $this->pushDashboardState();
        return $this->json(['status'=>'reset','note'=>'Wetter-Zusammenhänge gelöscht, Originalarchiv unverändert.']);
    }

    /**
     * An independent archive analysis that does NOT touch the fully trained
     * v0.3.6 consumption model. Only bounded hourly summaries are processed.
     * Optional semaphore avoids two dashboard/timer requests writing the same
     * persistent checkpoint at once.
     */
    public function ProcessThermalNext(): string
    {
        $locked = false;
        $key = 'SEM_Thermal_' . $this->InstanceID;
        if (function_exists('IPS_SemaphoreEnter')) {
            if (!IPS_SemaphoreEnter($key, 100)) {
                return $this->json(['status'=>'busy', 'note'=>'Thermische Archiv-Auswertung läuft bereits.']);
            }
            $locked = true;
        }
        try { return $this->processThermalNextUnlocked(); }
        finally { if ($locked) { IPS_SemaphoreLeave($key); } }
    }

    private function processThermalNextUnlocked(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->json(['status'=>'unavailable','reason'=>'archive_missing']); }
        try {
            $groups = $this->configuredSources();
            $rules = $this->plausibilityRules();
        } catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'source_configuration', 'message'=>$e->getMessage()]);
        }
        $checked = json_decode($this->CheckSources(), true);
        if (!is_array($checked) || isset($checked['sourceConfigurationError'])) {
            return $this->json(['status'=>'unavailable','reason'=>'source_check_failed']);
        }
        $roles = ['HousePower','OutsideC','WallboxPower','WasherPower','DryerPower',
            'HotWaterC','HotWaterTargetC','FlowC','ReturnC'];
        $sources = [];
        foreach ($roles as $role) {
            $sources[$role] = [];
            $usable = [];
            foreach (($checked['sources'][$role]['selectedVariables'] ?? []) as $info) {
                if (($info['usable'] ?? false) === true) {
                    $usable[(int)$info['id']] = $info;
                }
            }
            foreach (($groups[$role] ?? []) as $def) {
                $meta = $usable[(int)$def['id']] ?? null;
                if (!is_array($meta)) { continue; }
                $def['firstArchiveTs'] = (int)($meta['firstArchiveTs'] ?? 0);
                $def['lastArchiveTs'] = (int)($meta['lastArchiveTs'] ?? 0);
                $sources[$role][] = $def;
            }
            usort($sources[$role], static fn(array $a, array $b): int =>
                ((int)$b['priority'] <=> (int)$a['priority'])
                ?: ((int)$b['firstArchiveTs'] <=> (int)$a['firstArchiveTs'])
            );
        }
        if (($sources['HousePower'] ?? []) === [] || ($sources['OutsideC'] ?? []) === []) {
            return $this->json(['status'=>'unavailable','reason'=>'house_or_outside_archive_missing']);
        }
        try {
            $epoch = SEMWallboxEpoch::resolve($this->ReadPropertyString('WallboxInstalledAt'),
                $checked['sources']['WallboxPower']['selectedVariables'] ?? []);
        } catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'invalid_wallbox_installation', 'message'=>$e->getMessage()]);
        }
        $now = intdiv(time(), 3600) * 3600;
        $years = max(1, min(15, $this->ReadPropertyInteger('HistoryYears')));
        $from = strtotime('-' . $years . ' years', $now);
        if ($from === false) { return $this->json(['status'=>'error','reason'=>'analysis_start_invalid']); }
        $from = max((int)$from, min(array_column($sources['HousePower'], 'firstArchiveTs')),
            min(array_column($sources['OutsideC'], 'firstArchiveTs')));
        $from = intdiv($from + 3599, 3600) * 3600;
        if ($from >= $now) { return $this->json(['status'=>'unavailable','reason'=>'no_overlapping_complete_hour']); }
        $fingerprint = hash('sha256', $this->json([
            'kind'=>'thermal-context-v1','years'=>$years,'archive'=>$archive,
            'roles'=>array_intersect_key($groups, array_flip($roles)),
            'plausibility'=>$rules,
            'filter'=>$this->ReadPropertyBoolean('EnableQualityFiltering'),
            'installation'=>$epoch
        ]));
        try { $state = $this->readSmallCheckpoint('ThermalCheckpoint'); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'thermal_checkpoint_unreadable',
                'message'=>$e->getMessage(),'note'=>'Kein automatisches Zurücksetzen. Originalarchiv unverändert.']);
        }
        if ($state === null) { $state = SEMThermalContext::begin($fingerprint, $from, $now, $epoch['timestamp']); }
        if (($state['fingerprint'] ?? '') !== $fingerprint) {
            return $this->json(['status'=>'unavailable','reason'=>'thermal_configuration_changed_reset_required',
                'note'=>'Nur Wärmepumpen-Kontext zurücksetzen; das aktive Verbrauchs-Lernmodell bleibt erhalten.']);
        }
        if ((int)$state['nextTs'] >= (int)$state['endTs']) {
            // v0.3.20: a finished legacy checkpoint remains the starting point.
            // Never reopen old hours, never advance past either source's latest
            // fully archived UTC-hour boundary, and never query the current hour.
            $latest = ['HousePower'=>0, 'OutsideC'=>0];
            foreach (array_keys($latest) as $role) {
                foreach (($checked['sources'][$role]['selectedVariables'] ?? []) as $src) {
                    if (($src['usable'] ?? false) === true) {
                        $latest[$role] = max($latest[$role], (int)($src['lastArchiveTs'] ?? 0));
                    }
                }
            }
            $latestHouse = $latest['HousePower'];
            $latestOutside = $latest['OutsideC'];
            $latestPaired = ($latestHouse > 0 && $latestOutside > 0) ? min($latestHouse, $latestOutside) : 0;
            $newTarget = SEMRollingLearning::nextTarget(
                (int)$state['nextTs'], time(),
                $this->ReadPropertyInteger('ThermalArchiveDelayMinutes'),
                $this->ReadPropertyInteger('ThermalMaxHoursPerStep'), $latestPaired
            );
            if ($newTarget === null) {
                $safeHorizon = SEMRollingLearning::safeEnd(time(),
                    $this->ReadPropertyInteger('ThermalArchiveDelayMinutes'));
                $readyBoundary = intdiv($latestPaired, 3600) * 3600;
                $waiting = (int)$state['nextTs'] < $safeHorizon
                    && $readyBoundary <= (int)$state['nextTs'];
                return $this->json([
                    'status'=>$waiting ? 'waiting_for_thermal_archive' : 'up_to_date',
                    'processedUntil'=>(int)$state['nextTs'],
                    'targetEnd'=>(int)$state['endTs'],
                    'safeHorizon'=>$safeHorizon,
                    'latestHouseArchiveTs'=>$latestHouse ?: null,
                    'latestOutsideArchiveTs'=>$latestOutside ?: null,
                    'note'=>$waiting
                        ? 'Warte auf neue vollstaendige Haus- UND Aussentemperatur-Archivstunden; bestehende Analyse unveraendert.'
                        : 'Keine weiteren vollstaendigen Archivstunden; der bestehende Stundenkontext ist aktuell.'
                ]);
            }
            // Change the target only in memory until every source is read and
            // the complete increment is persisted as an A/B checkpoint.
            $state['endTs'] = $newTarget;
        }
        $start = (int)$state['nextTs'];
        $end = min((int)$state['endTs'], $start + max(1,min(90,$this->ReadPropertyInteger('ThermalChunkDays'))) * 86400);
        $pairedBefore = (int)($state['pairedHouseOutsideHours'] ?? 0);
        $hourly = [];
        foreach ($roles as $role) {
            $chosen = [];
            $rule = SEMArchivePlausibility::ruleFor($role, $rules);
            foreach ($sources[$role] as $def) {
                $lo = max($start, (int)$def['fromTs'], (int)$def['firstArchiveTs']);
                $hi = min($end, (int)$def['toTs'], (int)$def['lastArchiveTs'] + 3600);
                if ($lo >= $hi) { continue; }
                try {
                    $records = AC_GetAggregatedValues($archive, (int)$def['id'], 0, $lo, $hi - 1, 0);
                } catch (Throwable $e) {
                    return $this->json(['status'=>'error','reason'=>'thermal_archive_read_failed',
                        'role'=>$role,'variableId'=>$def['id'],'message'=>$e->getMessage(),
                        'note'=>'Zwischenstand wurde nicht überschrieben.']);
                }
                if (!is_array($records)) {
                    return $this->json(['status'=>'error','reason'=>'thermal_archive_response_invalid','role'=>$role]);
                }
                foreach ($records as $record) {
                    $ts = (int)($record['TimeStamp'] ?? 0);
                    if ($ts < $lo || $ts >= $hi || $ts < $start || $ts >= $end
                        || isset($chosen[$ts]) || !is_numeric($record['Avg'] ?? null)) { continue; }
                    $factor = (float)$def['scale'];
                    $value = (float)$record['Avg'] * $factor;
                    if (!is_finite($value)) { continue; }
                    if ($this->ReadPropertyBoolean('EnableQualityFiltering')
                        && SEMArchivePlausibility::aggregateIssue($record,$value,$factor,$rule,null,null) !== null) {
                        continue;
                    }
                    $chosen[$ts] = $value;
                }
            }
            $hourly[$role] = $chosen;
        }
        // Missing hours remain missing, never zero-filled. Retain the last
        // hot-water reading across chunk boundaries ONLY if exactly 1h apart.
        for ($ts=$start; $ts<$end; $ts+=3600) {
            $row = [];
            foreach ($roles as $role) {
                $row[$role] = $hourly[$role][$ts] ?? null;
            }
            SEMThermalContext::addHour($state, $ts, $row);
        }
        $state['nextTs'] = $end;
        ++$state['chunks'];
        try { $this->writeSmallCheckpoint('ThermalCheckpoint', $state); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'thermal_checkpoint_write_failed',
                'message'=>$e->getMessage(),'note'=>'Letzter gespeicherter Zwischenstand bleibt erhalten.']);
        }
        $result = SEMThermalContext::report($state);
        $this->SetValue('ThermalStatus', $result['status']);
        $this->SetValue('ThermalProgressTs', $end);
        $this->SetValue('ThermalProgressPercent', round(100.0 * ($end - $state['startTs']) /
            max(1, $state['endTs'] - $state['startTs']), 2));
        $this->pushDashboardState();
        return $this->json(['status'=>$result['status'],'processedUntil'=>$end,
            'targetEnd'=>$state['endTs'],'chunks'=>$state['chunks'],
            'scannedHours'=>intdiv($end-$start, 3600),
            'newPairedHours'=>max(0,(int)$result['pairedHouseOutsideHours']-$pairedBefore),
            'pairedHouseOutsideHours'=>$result['pairedHouseOutsideHours'],
            'normalizedHouseHours'=>$result['normalizedHouseHours'],
            'heatingSignalHours'=>$result['heatingSignalHours'],
            'dhwRiseHours'=>$result['dhwRiseHours'],
            'estimatedHeatingContextDifferenceW'=>$result['estimatedHeatingContextDifferenceW'],
            'note'=>'Nur Diagnostik, kein automatisch hinzuaddierter Waermepumpenstrom.']);
    }

    /**
     * Recurring refresh only for an already completed hourly heating context.
     * Incomplete initial multi-year scans stay under explicit user control.
     */
    public function RefreshThermalLearning(): string
    {
        $checkedAt = time();
        try {
            $state = $this->readSmallCheckpoint('ThermalCheckpoint');
            if ($state === null) {
                $result = ['status'=>'not_started',
                    'note'=>'Heizungs-Stundenkontext zuerst einmalig analysieren; danach automatische Nachanalyse.'];
            } elseif ((int)($state['nextTs'] ?? 0) < (int)($state['endTs'] ?? 0)) {
                $result = ['status'=>'initial_analysis_pending',
                    'processedUntil'=>$state['nextTs'] ?? null,
                    'targetEnd'=>$state['endTs'] ?? null,
                    'note'=>'Erste historische Kontextanalyse noch nicht fertig. Manuell fortsetzen oder AutoContinueThermal verwenden.'];
            } else {
                // ProcessThermalNext serializes manual and timer calls with the
                // existing Symcon semaphore and extends at most one small chunk.
                $result = json_decode($this->ProcessThermalNext(), true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (Throwable $e) {
            $result = ['status'=>'error','reason'=>'thermal_learning_refresh_failed',
                'message'=>$e->getMessage()];
        }
        if (!is_array($result)) { $result = ['status'=>'error','reason'=>'invalid_thermal_response']; }
        $this->SetValue('ThermalLastCheckTs', $checkedAt);
        $message = (string)($result['status'] ?? 'unknown') .
            (isset($result['reason']) ? ': ' . (string)$result['reason'] : '');
        if (isset($result['scannedHours'])) {
            $message .= ' | +' . (int)($result['newPairedHours'] ?? 0)
                . ' gemeinsame Stunden in ' . (int)$result['scannedHours'] . ' Stundenfenster';
        }
        if (isset($result['message'])) {
            $message .= ' (' . substr((string)$result['message'], 0, 170) . ')';
        }
        $this->SetValue('ThermalLastResult', $message);
        $this->pushDashboardState();
        return $this->json($result);
    }

    /** Read-only progress/status; does not requery years of archive on tile refresh. */
    public function GetThermalLearningRefreshStatus(): string
    {
        try { $state = $this->readSmallCheckpoint('ThermalCheckpoint'); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','message'=>$e->getMessage()]);
        }
        $last = is_array($state) ? (int)($state['nextTs'] ?? 0) : 0;
        $target = SEMRollingLearning::safeEnd(time(),
            $this->ReadPropertyInteger('ThermalArchiveDelayMinutes'));
        $lastCheck = 0;
        $lastResult = '';
        try {
            $lastCheck = (int)$this->GetValue('ThermalLastCheckTs');
            $lastResult = (string)$this->GetValue('ThermalLastResult');
        } catch (Throwable) { /* Fresh instance. */ }
        return $this->json([
            'status'=>$state === null ? 'not_started'
                : ($last < (int)($state['endTs'] ?? 0) ? 'initial_analysis_pending'
                    : ($last < $target ? 'catching_up_or_waiting_for_archive' : 'up_to_date')),
            'enabled'=>$this->ReadPropertyBoolean('ContinuousThermalLearning'),
            'intervalMinutes'=>max(30,min(1440,$this->ReadPropertyInteger('ThermalRefreshMinutes'))),
            'archiveDelayMinutes'=>max(60,min(1440,$this->ReadPropertyInteger('ThermalArchiveDelayMinutes'))),
            'maxHoursPerStep'=>max(1,min(72,$this->ReadPropertyInteger('ThermalMaxHoursPerStep'))),
            'processedUntil'=>$last ?: null,
            'safeHorizon'=>$target,
            'lastCheckTs'=>$lastCheck ?: null,
            'lastResult'=>$lastResult,
            'pendingHours'=>$last > 0 ? max(0, intdiv($target - $last, 3600)) : null,
            'note'=>'Der Stundenkontext wird nur bei neuen, archivierten Haus- und Aussentemperaturwerten ergaenzt. Bestehende Heiz-/Ruhe-Statistiken bleiben erhalten.'
        ]);
    }

    /** Independent 5-minute detector; does not mutate the existing hourly thermal model. */
    public function ProcessHeatCyclesNext(): string
    {
        $locked = false;
        $key = 'SEM_HeatCycles_' . $this->InstanceID;
        if (function_exists('IPS_SemaphoreEnter')) {
            if (!IPS_SemaphoreEnter($key, 100)) {
                return $this->json(['status'=>'busy', 'note'=>'Heizzyklus-Auswertung laeuft bereits.']);
            }
            $locked = true;
        }
        try { return $this->processHeatCyclesUnlocked(); }
        finally { if ($locked) { IPS_SemaphoreLeave($key); } }
    }

    private function processHeatCyclesUnlocked(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->json(['status'=>'unavailable','reason'=>'archive_missing']); }
        try { $groups = $this->configuredSources(); }
        catch (Throwable $e) { return $this->json(['status'=>'error','reason'=>'source_configuration',
            'message'=>$e->getMessage()]); }
        $check = json_decode($this->CheckSources(), true);
        if (!is_array($check) || isset($check['sourceConfigurationError'])) {
            return $this->json(['status'=>'unavailable','reason'=>'source_check_failed']);
        }
        // 5-minute thermal trigger + electrical corroboration, ALWAYS use the
        // actual whole-house load (not GridPower, which is PV/storage-dependent).
        $roles = ['FlowC','ReturnC','HotWaterC','HotWaterTargetC',
            'HousePower','WallboxPower','WasherPower','DryerPower','OutsideC'];
        $sources = [];
        foreach ($roles as $role) {
            $usable = [];
            foreach (($check['sources'][$role]['selectedVariables'] ?? []) as $info) {
                if (($info['usable'] ?? false) === true) { $usable[(int)$info['id']] = $info; }
            }
            $sources[$role] = [];
            foreach (($groups[$role] ?? []) as $definition) {
                $meta = $usable[(int)$definition['id']] ?? null;
                if ($meta === null) { continue; }
                $definition['firstArchiveTs'] = (int)($meta['firstArchiveTs'] ?? 0);
                $definition['lastArchiveTs'] = (int)($meta['lastArchiveTs'] ?? 0);
                $sources[$role][] = $definition;
            }
            usort($sources[$role], static fn(array $a, array $b): int =>
                ((int)$b['priority'] <=> (int)$a['priority'])
                ?: ((int)$b['firstArchiveTs'] <=> (int)$a['firstArchiveTs']));
        }
        if ($sources['FlowC'] === []) {
            return $this->json(['status'=>'unavailable','reason'=>'flow_raw_archive_missing',
                'note'=>'Bitte archivierte Vorlauftemperatur FlowC zuordnen. Stundenmittelwerte genuegen fuer 20-Minuten-Zyklen NICHT.']);
        }
        $counterId = $this->ReadPropertyInteger('HeatPumpHoursVariable');
        $counterScale = $this->ReadPropertyFloat('HeatPumpHoursScale');
        if (!is_finite($counterScale) || $counterScale <= 0 || $counterScale > 100) {
            return $this->json(['status'=>'error','reason'=>'invalid_counter_scale']);
        }
        $counterMeta = null;
        if ($counterId > 0) {
            $index = $this->archiveIndex($archive);
            $counterMeta = $index[$counterId] ?? null;
            if (!function_exists('IPS_VariableExists') || !IPS_VariableExists($counterId)) {
                return $this->json(['status'=>'unavailable','reason'=>'operating_hours_variable_missing',
                    'variableId'=>$counterId]);
            }
        }
        $cfg = [
            'heatingRiseK'=>$this->ReadPropertyFloat('HeatCycleHeatingRiseK'),
            'dhwRiseK'=>$this->ReadPropertyFloat('HeatCycleDhwRiseK'),
            'dhwHysteresisK'=>$this->ReadPropertyFloat('HeatCycleDhwHysteresisK'),
            'maxCycleMinutes'=>$this->ReadPropertyInteger('HeatCycleMaxCycleMinutes'),
            'electricRiseW'=>$this->ReadPropertyInteger('HeatCycleElectricRiseW'),
        ];
        if ($cfg['dhwRiseK'] <= $cfg['heatingRiseK'] + 1.0) {
            return $this->json(['status'=>'error','reason'=>'invalid_rise_thresholds',
                'note'=>'WW-Anstieg muss mind. 2 K groesser als Heizanstieg sein.']);
        }
        $years = max(1, min(15, $this->ReadPropertyInteger('HistoryYears')));
        $now = intdiv(time(), SEMThermalCycles::STEP_SECONDS) * SEMThermalCycles::STEP_SECONDS;
        $first = min(array_column($sources['FlowC'], 'firstArchiveTs'));
        $from = strtotime('-' . $years . ' years', $now);
        if ($from === false) { return $this->json(['status'=>'error','reason'=>'invalid_analysis_start']); }
        $from = max((int)$from, $first);
        $from = (int)(ceil($from / SEMThermalCycles::STEP_SECONDS) * SEMThermalCycles::STEP_SECONDS);
        if ($from >= $now) { return $this->json(['status'=>'unavailable','reason'=>'no_raw_flow_history_in_period']); }
        try {
            $wallboxEpoch = SEMWallboxEpoch::resolve($this->ReadPropertyString('WallboxInstalledAt'),
                $check['sources']['WallboxPower']['selectedVariables'] ?? []);
        } catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'wallbox_epoch_invalid','message'=>$e->getMessage()]);
        }
        $installedAt = $wallboxEpoch['timestamp'];
        $fingerprint = hash('sha256', $this->json([
            'kind'=>'heat-cycle-raw-v4','years'=>$years,'archive'=>$archive,
            'sources'=>array_intersect_key($groups, array_flip($roles)), 'runtimeId'=>$counterId, 'runtimeScale'=>$counterScale,
            'cfg'=>$cfg, 'flowMaxAge'=>$this->ReadPropertyInteger('HeatCycleSampleMaxAgeMinutes'),
            'wallboxEpoch'=>$installedAt
        ]));
        try { $state = $this->readHeatCycleCheckpoint(); }
        catch (Throwable $e) { return $this->json(['status'=>'error','reason'=>'heat_cycle_checkpoint_unreadable',
            'message'=>$e->getMessage(),'note'=>'Kein automatisches Zuruecksetzen.']); }
        if ($state === null) { $state = SEMThermalCycles::begin($fingerprint,$from,$now,$counterId); }
        if ((int)($state['version'] ?? 0) !== SEMThermalCycles::VERSION) {
            return $this->json(['status'=>'upgrade_required',
                'reason'=>'dhw_cycle_classification_updated',
                'oldAlgorithmVersion'=>(int)($state['version'] ?? 0),
                'newAlgorithmVersion'=>SEMThermalCycles::VERSION,
                'note'=>'Nur die 5-Minuten-Heiz-/Warmwasserzyklenanalyse zuruecksetzen. Hauptarchiv-Lernmodell, Heizungs-Stundenkontext und andere Analysen NICHT zuruecksetzen.']);
        }
        if (($state['fingerprint'] ?? '') !== $fingerprint) {
            return $this->json(['status'=>'unavailable','reason'=>'heat_cycle_settings_changed_reset_required',
                'note'=>'Erkennungsregeln wurden aktualisiert oder Einstellungen geaendert. Nur die 5-Minuten-Heizzyklusanalyse zuruecksetzen, NICHT den EnergyAnalyzer und NICHT den Heizungs-Stundenkontext.']);
        }
        if ((int)$state['nextTs'] >= (int)$state['endTs']) { return $this->GetHeatCyclesProfile(); }
        // Thresholds are part of the persisted diagnosis; never display defaults
        // when an instance has in fact configured a different sensitivity.
        $state['settings'] = $cfg;
        $state['settings']['sampleMaxAgeMinutes'] = $this->ReadPropertyInteger('HeatCycleSampleMaxAgeMinutes');
        $start = (int)$state['nextTs'];
        $limitHours = max(1, min(168, $this->ReadPropertyInteger('HeatCycleChunkHours')));
        $end = min((int)$state['endTs'], $start + $limitHours * 3600);
        $requestedEnd = $end;
        $step = SEMThermalCycles::STEP_SECONDS;
        $rawCap = max(100, min(9000, $this->ReadPropertyInteger('HeatCycleRawCapPerStep')));
        $maxFlowAge = max(10, min(180, $this->ReadPropertyInteger('HeatCycleSampleMaxAgeMinutes'))) * 60;
        $autoReadRetries = 0;
        $lastLimitReason = null;
        // A 72h window may be safe during winter and exceed the archive's raw
        // record budget during summer (fast-changing power/temperature values).
        // Shrink the requested window geometrically, down to ONE 5-min slot.
        // No counters or checkpoint fields are mutated before a complete read.
        while (true) {
        $count = intdiv($end - $start, $step);
        $remaining = $rawCap;
        $values = [];
        $flowAges = [];
        $hotWaterAges = [];
        $houseAges = [];
        $otherAges = [];
        try {
            foreach ($roles as $role) {
                $maxAge = match ($role) {
                    'FlowC','ReturnC' => $maxFlowAge,
                    'HotWaterC' => 6 * 3600,
                    'HotWaterTargetC' => 30 * 86400,
                    'HousePower' => 25 * 60,
                    'WallboxPower' => 60 * 60,
                    'WasherPower','DryerPower' => 3 * 3600,
                    'OutsideC' => 4 * 3600,
                    default => 3600
                };
                $range = match ($role) {
                    'FlowC','ReturnC' => [10.0,90.0],
                    'HotWaterC' => [10.0,90.0],
                    'HotWaterTargetC' => [25.0,75.0],
                    'HousePower' => [0.0,30000.0],
                    'WallboxPower' => [0.0,25000.0],
                    'WasherPower','DryerPower' => [0.0,5500.0],
                    'OutsideC' => [-40.0,55.0],
                    default => [-100.0,100.0]
                };
                if ($role === 'FlowC') {
                    $values[$role] = $this->readHeatCycleResampled($archive, $sources[$role],
                        $start,$end,$step,$maxAge,$range[0],$range[1],$remaining,$flowAges);
                } elseif ($role === 'HotWaterC') {
                    $values[$role] = $this->readHeatCycleResampled($archive, $sources[$role],
                        $start,$end,$step,$maxAge,$range[0],$range[1],$remaining,$hotWaterAges);
                } elseif ($role === 'HousePower') {
                    $values[$role] = $this->readHeatCycleResampled($archive, $sources[$role],
                        $start,$end,$step,$maxAge,$range[0],$range[1],$remaining,$houseAges);
                } elseif (in_array($role,['WallboxPower','WasherPower','DryerPower'],true)) {
                    $otherAges[$role] = [];
                    $values[$role] = $this->readHeatCycleResampled($archive, $sources[$role],
                        $start,$end,$step,$maxAge,$range[0],$range[1],$remaining,$otherAges[$role]);
                } else {
                    $values[$role] = $this->readHeatCycleResampled($archive, $sources[$role],
                        $start,$end,$step,$maxAge,$range[0],$range[1],$remaining);
                }
            }
            $counterRows = [];
            if ($counterId > 0 && is_array($counterMeta) && (int)($counterMeta['RecordCount'] ?? 0) > 0) {
                $pre = $state['counter']['lastTs'] === null;
                if ($pre) {
                    $prevFrom = max(1, $start - 48 * 3600);
                    $previous = AC_GetLoggedValues($archive,$counterId,$prevFrom,$start - 1,1);
                    if (!is_array($previous) || count($previous) > 1 || count($previous) > $remaining) {
                        throw new RuntimeException('counter_prior_raw_response_invalid_or_limit');
                    }
                    $remaining -= count($previous);
                    $counterRows = $previous;
                }
                $rows = $this->getBoundedHeatRaw($archive, $counterId, $start, $end, $remaining);
                $counterRows = array_merge($counterRows, $rows);
            }
        } catch (Throwable $e) {
            $reason = $e->getMessage();
            // Retry ONLY known archive quantity limits, never hide broken source
            // configurations, PHP exceptions or unrelated storage failures.
            $quantityLimit = str_starts_with($reason, 'too_many_raw_records_id_')
                || $reason === 'raw_step_budget_exhausted'
                || str_starts_with($reason, 'invalid_raw_prior_id_')
                || $reason === 'counter_prior_raw_response_invalid_or_limit';
            if ($quantityLimit && $count > 1 && $autoReadRetries < 14) {
                $autoReadRetries++;
                $lastLimitReason = $reason;
                $halfSlots = max(1, intdiv($count, 2));
                $end = $start + $halfSlots * $step;
                continue;
            }
            return $this->json(['status'=>'unavailable','reason'=>'heat_cycle_raw_archive_limit_or_error',
                'message'=>$reason,'fromTs'=>$start,'endTs'=>$end,
                'requestedEndTs'=>$requestedEnd,'autoReadRetries'=>$autoReadRetries,
                'smallestWindowReached'=>$quantityLimit && $count <= 1,
                'note'=>$quantityLimit
                    ? 'Auch das automatisch verkleinerte Zeitfenster konnte nicht vollstaendig gelesen werden. Vorheriger A/B-Checkpoint unveraendert. Rohwertbudget ggf. erhoehen und Archivquelle pruefen.'
                    : 'Archivabfrage fehlgeschlagen (kein Mengenlimit). Vorheriger A/B-Checkpoint unveraendert. Symcon-Fehlerdetails pruefen.']);
        }
        break;
        }
        // Only a fully read step is ever accumulated and committed.
        foreach ($counterRows as $record) {
            $raw = $record['Value'] ?? null;
            $val = is_numeric($raw) ? (float)$raw * $counterScale : null;
            SEMThermalCycles::addCounter($state,(int)($record['TimeStamp'] ?? 0),$val);
        }
        for ($i=0;$i<$count;++$i) {
            $ts = $start + $i * $step;
            $house = $values['HousePower'][$i] ?? null;
            $cleanHouse = null;
            $uncertainOtherLoads = false;
            if ($house !== null) {
                $house = (float)$house;
                $wallbox = null;
                if ($installedAt !== null && $ts < $installedAt) {
                    // Installation date is a *boundary*, not a zero-valued reading
                    // extending throughout the whole historical archive.
                    $wallbox = 0.0;
                } elseif (($values['WallboxPower'][$i] ?? null) !== null
                    && ($otherAges['WallboxPower'][$i] ?? PHP_INT_MAX) <= 30*60) {
                    $wallbox = (float)$values['WallboxPower'][$i];
                }
                if ($wallbox !== null && $wallbox >= 0.0 && $wallbox <= $house + 100.0) {
                    $cleanHouse = max(0.0, $house - $wallbox);
                    foreach (['WasherPower','DryerPower'] as $appliance) {
                        $v = $values[$appliance][$i] ?? null;
                        if ($v !== null && ($otherAges[$appliance][$i] ?? PHP_INT_MAX) <= 60*60) {
                            $cleanHouse = max(0.0, $cleanHouse - (float)$v);
                        } else { $uncertainOtherLoads = true; }
                    }
                }
            }
            SEMThermalCycles::addSample($state,$ts,
                $values['FlowC'][$i] ?? null,
                $values['ReturnC'][$i] ?? null,
                $values['HotWaterC'][$i] ?? null,
                $values['HotWaterTargetC'][$i] ?? null,$cfg,
                $flowAges[$i] ?? null,
                $cleanHouse, $houseAges[$i] ?? null,
                $values['OutsideC'][$i] ?? null,
                $uncertainOtherLoads, $hotWaterAges[$i] ?? null);
        }
        $state['nextTs'] = $end;
        ++$state['chunks'];
        $readRawSamples = $rawCap - $remaining;
        $state['rawSamples'] += $readRawSamples;
        // A small persistent trace for diagnosing adaptive windows; the
        // configured chunk size is NOT part of the analysis fingerprint.
        $state['rawWindow'] = [
            'requestedHours'=>round(($requestedEnd-$start)/3600.0,2),
            'effectiveHours'=>round(($end-$start)/3600.0,2),
            'retryCount'=>$autoReadRetries,
            'recordsRead'=>$readRawSamples,
            'budget'=>$rawCap,
            'lastLimitReason'=>$lastLimitReason,
        ];
        $state['autoReducedRawWindows'] = (int)($state['autoReducedRawWindows'] ?? 0)
            + (int)($autoReadRetries > 0);
        try { $this->writeHeatCycleCheckpoint($state); }
        catch (Throwable $e) { return $this->json(['status'=>'error','reason'=>'heat_cycle_checkpoint_write_failed',
            'message'=>$e->getMessage(),'note'=>'Vorheriger Checkpoint bleibt unveraendert.']); }
        $report = SEMThermalCycles::report($state);
        $this->SetValue('HeatCycleStatus', $report['status']);
        $this->SetValue('HeatCycleProgressTs', $end);
        $this->SetValue('HeatCycleProgressPercent', round(100.0 * ($end-$state['startTs']) /
            max(1,$state['endTs']-$state['startTs']),2));
        $this->pushDashboardState();
        return $this->json([
            'status'=>$report['status'],'processedUntil'=>$end,'targetEnd'=>$state['endTs'],
            'chunks'=>$state['chunks'],'heatingCycles'=>$report['heating']['cycles'],
            'dhwCycles'=>$report['dhw']['cycles'],
            'runtimeHoursDelta'=>$report['operatingHoursCounter']['measuredRuntimeHours'],
            'rawSamplesThisStep'=>$readRawSamples,
            'adaptiveWindow'=>$state['rawWindow'],
            'autoReducedRawWindows'=>$state['autoReducedRawWindows'],
            'counterAvailable'=>$counterId > 0 && is_array($counterMeta)
                && (int)($counterMeta['RecordCount'] ?? 0) > 0,
            'counterArchivedRecords'=>(int)($counterMeta['RecordCount'] ?? 0),
            'counterNote'=>$counterId <= 0 ? 'Optionaler Betriebsstunden-Zaehler noch nicht zugeordnet.'
                : (!is_array($counterMeta) || (int)($counterMeta['RecordCount'] ?? 0) <= 0
                    ? 'Keine archivierte Historie fuer den Betriebsstunden-Zaehler; Archivierung erst aktivieren.'
                    : 'Betriebsstunden nur als plausible Zaehlerstandsdifferenzen, kein direkter Status.'),
            'electricallyCorroboratedHeating'=>$report['heating']['electricallyCorroboratedCycles'],
            'electricallyCorroboratedDhw'=>$report['dhw']['electricallyCorroboratedCycles'],
            'electricCoveragePercent'=>$report['electricalCoverage']['validPercent'],
            'electricFirstCandidates'=>$report['electricalFirst']['candidates'] ?? 0,
            'electricFirstProbableHeating'=>$report['electricalFirst']['probableHeating'] ?? 0,
            'electricFirstProbableDhw'=>$report['electricalFirst']['probableDhw'] ?? 0,
            'electricFirstUnclassified'=>$report['electricalFirst']['unclassified'] ?? 0,
            'electricFirstCoverageIncomplete'=>$report['electricalFirst']['historicalCoverageIncomplete'] ?? false,
            'runtimeValidationStatus'=>$report['runtimeValidation']['status'] ?? 'not_collected_yet',
            'runtimeComparableDays'=>$report['runtimeValidation']['comparableDays'] ?? 0,
            'runtimeCounterHoursComparable'=>$report['runtimeValidation']['counterHoursComparable'] ?? null,
            'runtimeElectricPulseHoursComparable'=>$report['runtimeValidation']['electricPulseHoursComparable'] ?? null,
            'note'=>'5-min-Vorlauf + zeitgleiche Hausleistung (Wallbox/Geraete nur bei vorhandener Historie), optional Betriebsstunden-Zaehler. Kein gemessener Verdichterstrom.']);
    }

    /**
     * Raw archive query guard. IP-Symcon returns newest-first and has a HARD
     * cap of 10000 records even with limit=0. Always request cap+1 and fail
     * rather than accidentally consuming truncated newest records as complete.
     */
    private function getBoundedHeatRaw(int $archive, int $id, int $from, int $end,
        int &$remaining): array
    {
        if ($from >= $end) { return []; }
        if ($remaining < 1) { throw new RuntimeException('raw_step_budget_exhausted'); }
        $limit = min(9999, $remaining + 1);
        $rows = AC_GetLoggedValues($archive, $id, $from, $end - 1, $limit);
        if (!is_array($rows) || count($rows) > $remaining || count($rows) >= $limit) {
            throw new RuntimeException('too_many_raw_records_id_' . $id
                . '_remaining_' . $remaining . '_reduce_window');
        }
        $remaining -= count($rows);
        // Correct Symcon ordering: newest first -> oldest first.
        usort($rows, static fn(array $a, array $b): int =>
            ((int)($a['TimeStamp'] ?? 0)) <=> ((int)($b['TimeStamp'] ?? 0)));
        return $rows;
    }

    /** Bounded 5-min sampling, source priority and historical aliases. */
    private function readHeatCycleResampled(int $archive, array $definitions, int $from, int $until,
        int $step, int $maxAge, float $minValue, float $maxValue, int &$remaining,
        ?array &$sampleAgeSeconds = null): array
    {
        $samples = array_fill(0, intdiv($until-$from, $step), null);
        if ($sampleAgeSeconds !== null) {
            $sampleAgeSeconds = array_fill(0, count($samples), null);
        }
        foreach ($definitions as $def) {
            $sourceFrom = max($from, (int)$def['fromTs'], (int)$def['firstArchiveTs']);
            $sourceEnd = min($until, (int)$def['toTs'], (int)$def['lastArchiveTs'] + $maxAge);
            if ($sourceEnd <= $from || $sourceFrom >= $until) { continue; }
            $queryStart = max($from, (int)$def['fromTs'], (int)$def['firstArchiveTs']);
            $queryEnd = min($until, (int)$def['toTs'], (int)$def['lastArchiveTs'] + 1);
            $rows = $this->getBoundedHeatRaw($archive, (int)$def['id'], $queryStart,$queryEnd,$remaining);
            $prev = [];
            $prevFrom = max(1, $from-$maxAge, (int)$def['fromTs'], (int)$def['firstArchiveTs']);
            if ($prevFrom < $from) {
                $prev = AC_GetLoggedValues($archive, (int)$def['id'], $prevFrom, $from-1, 1);
                if (!is_array($prev) || count($prev) > 1 || count($prev) > $remaining) {
                    throw new RuntimeException('invalid_raw_prior_id_' . $def['id']);
                }
                $remaining -= count($prev);
            }
            $events = [];
            foreach (array_merge($prev,$rows) as $record) {
                $ts = (int)($record['TimeStamp'] ?? 0);
                $value = $record['Value'] ?? null;
                $numeric = is_numeric($value) ? (float)$value * (float)$def['scale'] : null;
                if ($numeric === null || !is_finite($numeric) || $numeric < $minValue || $numeric > $maxValue) {
                    // Invalid values must not resurrect the previous sample.
                    $events[$ts] = null;
                } else { $events[$ts] = $numeric; }
            }
            if ($events === []) { continue; }
            ksort($events,SORT_NUMERIC);
            $timestamps = array_keys($events);
            $j = 0;
            $lastTs = null;
            $lastValue = null;
            $sourceStart = max((int)$def['fromTs'],(int)$def['firstArchiveTs']);
            $sourceEnd = min((int)$def['toTs'],(int)$def['lastArchiveTs']+$maxAge);
            for ($i=0;$i<count($samples);++$i) {
                $ts = $from + $i*$step;
                if ($samples[$i] !== null || $ts < $sourceStart || $ts >= $sourceEnd) { continue; }
                while ($j < count($timestamps) && $timestamps[$j] <= $ts) {
                    $lastTs = (int)$timestamps[$j];
                    $lastValue = $events[$lastTs];
                    ++$j;
                }
                if ($lastTs !== null && $lastValue !== null && $ts - $lastTs <= $maxAge) {
                    $samples[$i] = $lastValue;
                    if ($sampleAgeSeconds !== null) {
                        $sampleAgeSeconds[$i] = $ts - $lastTs;
                    }
                }
            }
        }
        return $samples;
    }

    public function GetHeatCyclesProfile(): string
    {
        try { $state = $this->readHeatCycleCheckpoint(); }
        catch (Throwable $e) { return $this->json(['status'=>'error',
            'reason'=>'heat_cycle_checkpoint_unreadable', 'message'=>$e->getMessage()]); }
        if ($state === null) { return $this->json(['status'=>'not_started']); }
        if ((int)($state['version'] ?? 0) !== SEMThermalCycles::VERSION) {
            return $this->json([
                'status'=>'upgrade_required', 'reason'=>'heat_cycle_algorithm_updated',
                'oldAlgorithmVersion'=>(int)($state['version'] ?? 0),
                'newAlgorithmVersion'=>SEMThermalCycles::VERSION,
                'previousProcessedUntil'=>$state['nextTs'] ?? null,
                'note'=>'Nur diese 5-Minuten-Zyklenanalyse zuruecksetzen und neu berechnen. Die Hauptanalyse, das aktive Lernmodell und der fertige Stunden-Heizungskontext bleiben unberuehrt.'
            ]);
        }
        $report = SEMThermalCycles::report($state);
        $report['storageMode'] = $this->ReadAttributeString('HeatShardManifest') !== ''
            ? 'sharded_persistent_attributes' : 'legacy_single_attribute';
        return $this->json($report);
    }

    public function ResetHeatCycles(): string
    {
        $locked = false;
        $key = 'SEM_HeatCycles_' . $this->InstanceID;
        if (function_exists('IPS_SemaphoreEnter')) {
            if (!IPS_SemaphoreEnter($key, 100)) {
                return $this->json(['status'=>'busy','note'=>'Heizzyklus-Auswertung noch aktiv.']);
            }
            $locked = true;
        }
        try {
            $this->WriteAttributeString('HeatCycleCheckpointCurrent', '');
            $this->WriteAttributeString('HeatCycleCheckpointBackup', '');
            $this->WriteAttributeString('HeatShardManifest', '');
            $this->WriteAttributeString('HeatShardManifestBackup', '');
            foreach (['A','B'] as $bank) {
                foreach (SEMHeatCycleShardState::names() as $part) {
                    $this->WriteAttributeString('HeatShard' . $bank . '_' . $part, '');
                }
            }
            $this->SetValue('HeatCycleStatus', 'zurückgesetzt');
            $this->SetValue('HeatCycleProgressTs', 0);
            $this->SetValue('HeatCycleProgressPercent', 0.0);
            $this->pushDashboardState();
            return $this->json(['status'=>'reset',
                'note'=>'Nur die neue 5-Minuten-Heizzyklus-Analyse geloescht. Archiv, Verbrauchsmodell und Stundenkontext bleiben.']);
        } finally { if ($locked) { IPS_SemaphoreLeave($key); } }
    }

    public function GetThermalProfile(): string
    {
        try { $state = $this->readSmallCheckpoint('ThermalCheckpoint'); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'thermal_checkpoint_unreadable','message'=>$e->getMessage()]);
        }
        return $this->json($state === null ? ['status'=>'not_started'] : SEMThermalContext::report($state));
    }

    public function ResetThermalAnalysis(): string
    {
        $this->WriteAttributeString('ThermalCheckpointCurrent', '');
        $this->WriteAttributeString('ThermalCheckpointBackup', '');
        $this->SetValue('ThermalStatus', 'zurückgesetzt');
        $this->SetValue('ThermalLastCheckTs', 0);
        $this->SetValue('ThermalLastResult', '');
        $this->SetValue('ThermalProgressTs', 0);
        $this->SetValue('ThermalProgressPercent', 0.0);
        $this->pushDashboardState();
        return $this->json(['status'=>'reset',
            'note'=>'Nur thermische Kontextanalyse zurückgesetzt; vollständiges Verbrauchsmodell und Archiv bleiben erhalten.']);
    }

    /**
     * Existing v0.3.9-0.3.14 states remain readable without a reset.
     * Once a sharded manifest exists, NEVER silently use a stale legacy copy
     * if both sharded banks are corrupt. This protects the last valid progress.
     */
    private function readHeatCycleCheckpoint(): ?array
    {
        $read = fn(string $name): string => $this->ReadAttributeString($name);
        $loaded = SEMHeatCycleShardStore::load($read);
        if ($loaded !== null) { return $loaded['state']; }
        return $this->readSmallCheckpoint('HeatCycleCheckpoint');
    }

    private function writeHeatCycleCheckpoint(array $state): void
    {
        $read = fn(string $name): string => $this->ReadAttributeString($name);
        $write = function(string $name,string $value): void {
            $this->WriteAttributeString($name,$value);
        };
        $result = SEMHeatCycleShardStore::save($state,$read,$write);
        // Leave the legacy A/B attributes untouched during the first successful
        // migration. After the second generation we have two verified sharded
        // banks and can release their obsolete single-attribute copies.
        if ($result['hasShardedBackup']) {
            $this->WriteAttributeString('HeatCycleCheckpointCurrent', '');
            $this->WriteAttributeString('HeatCycleCheckpointBackup', '');
        }
    }

    /** Compact storage diagnostics without re-reading any archive rows. */
    public function GetHeatCycleStorageStatus(): string
    {
        $read = fn(string $name): string => $this->ReadAttributeString($name);
        $info = SEMHeatCycleShardStore::diagnostics($read);
        $info['legacyCurrentBytes'] = strlen($this->ReadAttributeString('HeatCycleCheckpointCurrent'));
        $info['legacyBackupBytes'] = strlen($this->ReadAttributeString('HeatCycleCheckpointBackup'));
        try {
            $state = $this->readHeatCycleCheckpoint();
            if ($state === null) {
                $info['status'] = 'not_started';
            } else {
                $info['status'] = $info['status'] ?? 'ok';
                $info['processedUntil'] = (int)$state['nextTs'];
                $info['targetEnd'] = (int)$state['endTs'];
                $info['chunks'] = (int)$state['chunks'];
                $info['progressPercent'] = round(100.0 * (
                    (int)$state['nextTs']-(int)$state['startTs']) /
                    max(1,(int)$state['endTs']-(int)$state['startTs']),2);
            }
        } catch (Throwable $e) {
            $info['status'] = 'error';
            $info['message'] = $e->getMessage();
        }
        $info['note'] = 'Der Prozentwert allein reicht nicht aus: auch die Statistiken sind in unabhaengigen persistenten Teilen gespeichert. Ein gueltiger alter Checkpoint wird automatisch uebernommen. Keinen Analyse-Reset durchfuehren.';
        return $this->json($info);
    }

    /**
     * Two persistent copies. The last confirmed state is retained before each
     * new write, and a corrupt latest checkpoint falls back by ONE step.
     * A nonempty but unreadable pair NEVER silently resets analysis.
     */
    private function readSmallCheckpoint(string $base): ?array
    {
        $latest = $this->ReadAttributeString($base . 'Current');
        $backup = $this->ReadAttributeString($base . 'Backup');
        if ($latest === '' && $backup === '') { return null; }
        $errors = [];
        foreach (['current'=>$latest,'backup'=>$backup] as $name=>$wire) {
            if ($wire === '') { continue; }
            try {
                $state = SEMArchiveStateCodec::decode($wire);
                if (is_array($state) && isset($state['fingerprint'],$state['nextTs'],$state['endTs'])
                    && (int)$state['nextTs'] <= (int)$state['endTs']) {
                    return $state;
                }
                $errors[] = $name . ': Zeitachsenfelder fehlen';
            } catch (Throwable $e) { $errors[] = $name . ': ' . $e->getMessage(); }
        }
        throw new RuntimeException('Kein intakter persistenter Zwischenstand: ' . implode('; ', $errors));
    }

    private function writeSmallCheckpoint(string $base, array $state): void
    {
        $wire = SEMArchiveStateCodec::encode($state);
        $old = $this->ReadAttributeString($base . 'Current');
        if ($old !== '') {
            // Do not destroy the valid backup after a restart recovered from
            // a corrupt latest checkpoint. Only back up VERIFIED state data.
            $oldValid = false;
            try {
                $previous = SEMArchiveStateCodec::decode($old);
                $oldValid = is_array($previous) && isset($previous['fingerprint'], $previous['nextTs']);
            } catch (Throwable $ignored) { $oldValid = false; }
            if ($oldValid) {
                $this->WriteAttributeString($base . 'Backup', $old);
                if ($this->ReadAttributeString($base . 'Backup') !== $old) {
                    throw new RuntimeException('Checkpoint-Sicherung ' . $base . ' fehlgeschlagen');
                }
            }
        }
        $this->WriteAttributeString($base . 'Current', $wire);
        if ($this->ReadAttributeString($base . 'Current') !== $wire) {
            throw new RuntimeException('Checkpoint ' . $base . ' nicht vollständig gespeichert');
        }
        $decoded = SEMArchiveStateCodec::decode($wire);
        if (!is_array($decoded) || (int)$decoded['nextTs'] !== (int)$state['nextTs']
            || (string)$decoded['fingerprint'] !== (string)$state['fingerprint']) {
            throw new RuntimeException('Checkpoint ' . $base . ' Verifikation fehlgeschlagen');
        }
    }

    /**
     * Multiple time-bounded archive sources can represent one physical measurement role.
     * A primary legacy field retains precedence (priority=100).  Additional rows may
     * override it via a higher explicit priority.  No archive record is ever modified.
     * @return array<string,array<int,array<string,mixed>>>
     */
    private function configuredSources(): array
    {
        $groups = [];
        foreach (self::ROLES as $role => $_) {
            $groups[$role] = [];
            $id = $this->ReadPropertyInteger($role . 'Variable');
            if ($id > 0) {
                $scale = $this->ReadPropertyFloat($role . 'Scale');
                $this->validateScale($scale, $role . ' - Hauptvariable');
                $groups[$role][] = [
                    'id' => $id, 'scale' => $scale, 'priority' => self::PRIMARY_PRIORITY,
                    'fromTs' => 0, 'toTs' => PHP_INT_MAX, 'fromDate' => '', 'toDate' => '',
                    'origin' => 'primary'
                ];
            }
        }
        $text = trim($this->ReadPropertyString('AdditionalArchivedSources'));
        if ($text === '') { return $groups; }
        $list = json_decode($text, true);
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidArgumentException('AdditionalArchivedSources muss eine JSON-Liste sein.');
        }
        if (count($list) > self::MAX_ADDITIONAL_SOURCES) {
            throw new InvalidArgumentException('Maximal ' . self::MAX_ADDITIONAL_SOURCES . ' Zusatzvariablen erlaubt.');
        }
        foreach ($list as $i => $entry) {
            if (!is_array($entry)) { throw new InvalidArgumentException('Zusätzliche Quelle #' . ($i + 1) . ': ungültige Zeile.'); }
            $role = (string)($entry['role'] ?? '');
            if (!array_key_exists($role, self::ROLES)) {
                throw new InvalidArgumentException('Zusätzliche Quelle #' . ($i + 1) . ': unbekannte Messgröße ' . $role);
            }
            $id = (int)($entry['variableId'] ?? 0);
            if ($id <= 0) { throw new InvalidArgumentException('Zusatzquelle #' . ($i + 1) . ': Variable auswaehlen.'); }
            $scale = $entry['scale'] ?? 1.0;
            if (!is_numeric($scale)) { throw new InvalidArgumentException('Zusatzquelle #' . ($i + 1) . ': Faktor ist keine Zahl.'); }
            $scale = (float)$scale;
            $this->validateScale($scale, 'Zusatzquelle #' . ($i + 1));
            $priority = (int)($entry['priority'] ?? 50);
            if ($priority < 1 || $priority > 999) { throw new InvalidArgumentException('Zusatzquelle #' . ($i + 1) . ': Priorität 1 bis 999.'); }
            $fromDate = trim((string)($entry['fromDate'] ?? ''));
            $toDate = trim((string)($entry['toDate'] ?? ''));
            $fromTs = $this->dateBoundary($fromDate, false);
            $toTs = $this->dateBoundary($toDate, true);
            if ($fromTs >= $toTs) { throw new InvalidArgumentException('Zusatzquelle #' . ($i + 1) . ': Bis muss nach Ab liegen.'); }
            foreach ($groups[$role] as $chosen) {
                if ($chosen['id'] === $id) {
                    throw new InvalidArgumentException('ID ' . $id . ' bei ' . $role . ' mehrfach zugeordnet. Jede ID pro Messgröße nur einmal eintragen.');
                }
            }
            if (count($groups[$role]) >= self::MAX_SOURCES_PER_ROLE) {
                throw new InvalidArgumentException($role . ': maximal ' . self::MAX_SOURCES_PER_ROLE . ' Quellen einschließlich Hauptvariable.');
            }
            $groups[$role][] = [
                'id' => $id, 'scale' => $scale, 'priority' => $priority,
                'fromTs' => $fromTs, 'toTs' => $toTs,
                'fromDate' => $fromDate, 'toDate' => $toDate,
                'origin' => 'additional'
            ];
        }
        return $groups;
    }

    /** @return array<string,array<string,float>> */
    private function plausibilityRules(): array
    {
        $text = trim($this->ReadPropertyString('PlausibilityOverrides'));
        if ($text === '') { return []; }
        $list = json_decode($text, true);
        if (!is_array($list) || !array_is_list($list) || count($list) > count(self::ROLES)) {
            throw new InvalidArgumentException('PlausibilityOverrides: Liste mit maximal einer Zeile pro Messgroesse erwartet.');
        }
        $rules = [];
        foreach ($list as $i => $entry) {
            if (!is_array($entry)) { throw new InvalidArgumentException('Plausibilitaetszeile #' . ($i + 1) . ' ungueltig.'); }
            $role = (string)($entry['role'] ?? '');
            if (!isset(self::ROLES[$role]) || isset($rules[$role])) {
                throw new InvalidArgumentException('Plausibilitaet: Messgroesse unbekannt oder mehrfach: ' . $role);
            }
            $rule = [];
            foreach (['min', 'max', 'hourSpike', 'rawSpike', 'hourSpread'] as $name) {
                $raw = $entry[$name] ?? null;
                if (!is_numeric($raw) || !is_finite((float)$raw)) {
                    throw new InvalidArgumentException('Plausibilitaet ' . $role . ': ' . $name . ' muss eine endliche Zahl sein.');
                }
                $rule[$name] = (float)$raw;
            }
            if ($rule['min'] >= $rule['max'] || $rule['hourSpike'] < 0 || $rule['rawSpike'] < 0 || $rule['hourSpread'] < 0) {
                throw new InvalidArgumentException('Plausibilitaet ' . $role . ': Max > Min und Schwellen >= 0 erforderlich.');
            }
            $rules[$role] = $rule;
        }
        return $rules;
    }

    /** Query only a single suspicious hour, never an entire historic raw archive. */
    private function verifyRawHour(int $archive, int $id, int $hourTs, float $scale, array $rule, int $minCoverage): array
    {
        if (!function_exists('AC_GetLoggedValues')) {
            return ['ok' => false, 'reason' => 'raw_api_unavailable', 'invalidRaw' => 0];
        }
        try {
            // Per-hour raw queries still have a 10,000 record hard limit in Symcon.
            $rows = AC_GetLoggedValues($archive, $id, $hourTs, $hourTs + 3599, 0);
            if (!is_array($rows)) { return ['ok' => false, 'reason' => 'raw_response_invalid', 'invalidRaw' => 0]; }
            if (count($rows) >= 10000) { return ['ok' => false, 'reason' => 'raw_truncated_10000', 'invalidRaw' => 0]; }
            $before = AC_GetLoggedValues($archive, $id, 0, $hourTs - 1, 1);
            if (!is_array($before)) { $before = []; }
            return SEMArchivePlausibility::rebuildHour($rows, $before, $hourTs, $scale, $rule, $minCoverage);
        } catch (Throwable $e) {
            return ['ok' => false, 'reason' => 'raw_archive_read_failed', 'invalidRaw' => 0];
        }
    }

    private function validateScale(float $scale, string $label): void
    {
        if (!is_finite($scale) || abs($scale) < 0.00000001 || abs($scale) > 1000000) {
            throw new InvalidArgumentException($label . ': Skalierungsfaktor muss ungleich 0 und endlich sein.');
        }
    }

    private function dateBoundary(string $date, bool $isEnd): int
    {
        if ($date === '') { return $isEnd ? PHP_INT_MAX : 0; }
        $result = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$result || $result->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Ungültiges Datum: ' . $date . ' (erwartet YYYY-MM-DD).');
        }
        return $isEnd ? $result->modify('+1 day')->getTimestamp() : $result->getTimestamp();
    }

    /** Detailed archive metadata for one selected ID. */
    private function inspectSource(int $archive, array $index, array $def, int $windowStart, int $now, string $roleName): array
    {
        $id = (int)$def['id'];
        $exists = IPS_VariableExists($id);
        $meta = $index[$id] ?? [];
        $first = (int)($meta['FirstTime'] ?? 0);
        $last = (int)($meta['LastTime'] ?? 0);
        $records = max(0, (int)($meta['RecordCount'] ?? 0));
        $hasHistory = $records > 0 || ($first > 0 && $last >= $first);
        $inWindow = $hasHistory && $first <= $now && $last >= $windowStart
            && $last >= (int)$def['fromTs'] && $first < (int)$def['toTs'];
        $info = [
            'id' => $id, 'role' => $roleName,
            'name' => $exists ? IPS_GetName($id) : null,
            'path' => $exists ? $this->objectPath($id) : null,
            'exists' => $exists, 'archiveLogged' => false,
            'aggregationType' => null,
            'historicalRecordCount' => $records,
            'firstArchiveTs' => $first > 0 ? $first : null,
            'lastArchiveTs' => $last > 0 ? $last : null,
            'hasHistory' => $hasHistory, 'historyInSelectedPeriod' => $inWindow,
            'usable' => false,
            'origin' => $def['origin'], 'scale' => $def['scale'],
            'priority' => $def['priority'], 'fromDate' => $def['fromDate'],
            'toDate' => $def['toDate']
        ];
        if ($archive <= 0 || !$exists) { return $info; }
        try {
            $logged = AC_GetLoggingStatus($archive, $id);
            $type = AC_GetAggregationType($archive, $id);
            $info['archiveLogged'] = $logged;
            $info['aggregationType'] = $type;
            $info['usable'] = ($type === 0) && ($logged || $inWindow);
            if ($type === 1) {
                $info['note'] = 'counter_not_standard_measurement';
            } elseif (!$logged && $inWindow) {
                $info['note'] = 'historical_data_available_but_no_new_logging';
            } elseif (!$logged && $hasHistory) {
                $info['note'] = 'history_outside_selected_period';
            } elseif (!$logged) {
                $info['note'] = 'no_historical_data_and_logging_off';
            } elseif (!$hasHistory) {
                $info['note'] = 'logging_on_but_no_history_confirmed';
            }
        } catch (Throwable $e) {
            $info['error'] = $e->getMessage();
        }
        return $info;
    }

    /** Read-only validation of all old and new IDs; preserves the familiar sources[role] keys. */
    /** Diagnostic only: reads archive metadata, not historic raw values. */
    public function GetWallboxBoundary(): string
    {
        $checked = json_decode($this->CheckSources(), true);
        try {
            $resolved = SEMWallboxEpoch::resolve(
                $this->ReadPropertyString('WallboxInstalledAt'),
                is_array($checked) ? ($checked['sources']['WallboxPower']['selectedVariables'] ?? []) : []
            );
            return $this->json(['status' => $resolved['timestamp'] === null ? 'unavailable' : 'ok'] + $resolved + [
                'rule' => 'Vollstaendige Stunden VOR dem Einbau: Wallbox = 0 W. Danach ausschliesslich gemessene Wallbox-Leistung.',
                'note' => 'Bei Installation vor der ersten Archivaufzeichnung den Zeitpunkt manuell einstellen.'
            ]);
        } catch (Throwable $e) {
            return $this->json(['status' => 'error', 'message' => $e->getMessage()]);
        }
    }

    public function CheckSources(): string
    {
        $archive = $this->archive();
        $index = [];
        $indexError = null;
        if ($archive > 0) {
            try { $index = $this->archiveIndex($archive); }
            catch (Throwable $e) { $indexError = $e->getMessage(); }
        }
        $now = time();
        $windowStart = strtotime('-' . max(1, min(15, $this->ReadPropertyInteger('HistoryYears'))) . ' years', $now);
        if ($windowStart === false) { $windowStart = $now - 365 * 86400; }
        try { $definitions = $this->configuredSources(); }
        catch (Throwable $e) {
            return $this->json([
                'archiveInstance' => $archive, 'analysisWindowStart' => $windowStart,
                'indexedArchiveVariables' => count($index),
                'sourceConfigurationError' => $e->getMessage(), 'sources' => []
            ]);
        }
        $out = [];
        foreach ($definitions as $role => $defs) {
            if ($defs === []) { continue; }
            $details = [];
            $firstDates = [];
            $lastDates = [];
            foreach ($defs as $def) {
                $info = $this->inspectSource($archive, $index, $def, $windowStart, $now, self::ROLES[$role]);
                $details[] = $info;
                if ($info['firstArchiveTs'] !== null) { $firstDates[] = $info['firstArchiveTs']; }
                if ($info['lastArchiveTs'] !== null) { $lastDates[] = $info['lastArchiveTs']; }
            }
            $summary = $details[0]; // primary if present, otherwise first additional entry
            $summary['usable'] = count(array_filter($details, static fn(array $d): bool => $d['usable'])) > 0;
            $summary['hasHistory'] = count($firstDates) > 0;
            $summary['historyInSelectedPeriod'] = count(array_filter($details, static fn(array $d): bool => $d['historyInSelectedPeriod'])) > 0;
            $summary['sourceCount'] = count($details);
            $summary['selectedVariables'] = $details;
            $summary['combinedFirstArchiveTs'] = $firstDates === [] ? null : min($firstDates);
            $summary['combinedLastArchiveTs'] = $lastDates === [] ? null : max($lastDates);
            $out[$role] = $summary;
        }
        $report = [
            'archiveInstance' => $archive, 'analysisWindowStart' => $windowStart,
            'indexedArchiveVariables' => count($index), 'sources' => $out,
            'additionalSourceCount' => array_sum(array_map(static fn(array $d): int => max(0, count($d) - (isset($d[0]) && $d[0]['origin'] === 'primary' ? 1 : 0)), $definitions))
        ];
        if ($indexError !== null) { $report['archiveIndexError'] = $indexError; }
        return $this->json($report);
    }

    public function FindArchiveCandidates(): string
    {
        return $this->findArchiveCandidatesInternal(false);
    }

    /** Show alternatives even for roles which already have a good current ID. */
    public function FindArchiveAlternatives(): string
    {
        return $this->findArchiveCandidatesInternal(true);
    }

    private function findArchiveCandidatesInternal(bool $includeAllRoles): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->json(['status' => 'unavailable', 'reason' => 'archive_missing']); }
        try { $index = $this->archiveIndex($archive); }
        catch (Throwable $e) {
            return $this->json(['status' => 'unavailable', 'reason' => 'archive_index_failed', 'message' => $e->getMessage()]);
        }
        $sourceCheck = json_decode($this->CheckSources(), true);
        if (isset($sourceCheck['sourceConfigurationError'])) {
            return $this->json(['status' => 'unavailable', 'reason' => 'invalid_source_configuration', 'message' => $sourceCheck['sourceConfigurationError']]);
        }
        $missingRoles = [];
        foreach (self::ROLES as $role => $name) {
            if (($sourceCheck['sources'][$role]['usable'] ?? false) !== true) { $missingRoles[$role] = $name; }
        }
        $roles = $includeAllRoles ? self::ROLES : $missingRoles;
        $candidates = array_fill_keys(array_keys($roles), []);
        $now = time();
        $windowStart = (int)($sourceCheck['analysisWindowStart'] ?? 0);
        $checked = 0;
        $maxScan = 20000;
        $configured = $this->configuredSources();
        foreach ($index as $id => $meta) {
            if (++$checked > $maxScan) { break; }
            if ((int)($meta['AggregationType'] ?? -1) !== 0 || !IPS_VariableExists($id)) { continue; }
            $first = (int)($meta['FirstTime'] ?? 0);
            $last = (int)($meta['LastTime'] ?? 0);
            $records = max(0, (int)($meta['RecordCount'] ?? 0));
            if ($records === 0 && ($first === 0 || $last < $first)) { continue; }
            $path = $this->objectPath($id);
            $inWindow = $first <= $now && $last >= $windowStart;
            foreach ($roles as $role => $_) {
                $score = $this->candidateScore($role, $path);
                if ($score <= 0) { continue; }
                $selectedIds = array_column($configured[$role], 'id');
                $chosen = in_array($id, $selectedIds, true);
                $candidates[$role][] = [
                    'id' => $id, 'path' => $path,
                    'currentSelection' => $chosen,
                    'activeLogging' => (bool)($meta['AggregationActive'] ?? false),
                    'historicalRecordCount' => $records,
                    'firstArchiveTs' => $first > 0 ? $first : null,
                    'lastArchiveTs' => $last > 0 ? $last : null,
                    'inSelectedPeriod' => $inWindow,
                    'rank' => $score + ($inWindow ? 30 : 0)
                        + ((bool)($meta['AggregationActive'] ?? false) ? 10 : 0)
                        + ($chosen ? 15 : 0)
                ];
            }
        }
        foreach ($candidates as &$choices) {
            usort($choices, static function (array $a, array $b): int {
                return ($b['rank'] <=> $a['rank'])
                    ?: (($b['lastArchiveTs'] ?? 0) <=> ($a['lastArchiveTs'] ?? 0))
                    ?: ($b['historicalRecordCount'] <=> $a['historicalRecordCount']);
            });
            $choices = array_slice($choices, 0, 10);
        }
        unset($choices);
        return $this->json([
            'status' => 'ok', 'archiveInstance' => $archive,
            'indexedArchiveVariables' => count($index), 'inspectedVariables' => min($checked, $maxScan),
            'scanLimited' => count($index) > $maxScan,
            'analysisWindowStart' => $windowStart,
            'mode' => $includeAllRoles ? 'all_roles' : 'missing_roles',
            'missingRoles' => $missingRoles,
            'candidates' => $candidates,
            'note' => 'Nur Vorschlaege; keine automatische Uebernahme oder Veraenderung im Archiv. Historische IDs im Zusatzquellen-Feld zuordnen.'
        ]);
    }

    private function archiveIndex(int $archive): array
    {
        if (!function_exists('AC_GetAggregationVariables')) {
            throw new RuntimeException('AC_GetAggregationVariables not available');
        }
        $entries = AC_GetAggregationVariables($archive, false);
        if (!is_array($entries)) { throw new RuntimeException('invalid_archive_index'); }
        $out = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) { continue; }
            $id = (int)($entry['VariableID'] ?? 0);
            if ($id > 0) { $out[$id] = $entry; }
        }
        return $out;
    }

    private function objectPath(int $id): string
    {
        $names = [];
        for ($depth=0; $depth<12 && $id>0; $depth++) {
            try {
                $names[] = IPS_GetName($id);
                $id = IPS_GetParent($id);
            } catch (Throwable $e) { break; }
        }
        return implode('\\', array_reverse($names));
    }

    private function candidateScore(string $role, string $path): int
    {
        $has = static fn(string $regex): bool => preg_match($regex, $path) === 1;
        switch ($role) {
            case 'HousePower':
                return $has('/hausverbrauch|hausleistung|haushaltsverbrauch|gesamtverbrauch/iu') && !$has('/ecoflow/iu') ? 80 : 0;
            case 'GridPower':
                return $has('/netzbezug|netzentnahme|netzleistung|grid.{0,12}power|netz.{0,20}bezug/iu') && !$has('/ecoflow/iu') ? 85 : 0;
            case 'WasherPower':
                return $has('/waschmaschine|washing.machine|\bwasher\b/iu') && $has('/leistung|power|watt|verbrauch/iu') ? 95 : 0;
            case 'DryerPower':
                return $has('/trockner|waeschetrockner|wäschetrockner|\bdryer\b/iu') && $has('/leistung|power|watt|verbrauch/iu') ? 95 : 0;
            case 'PvPower':
                return $has('/pv.{0,15}leistung|photovoltaik.{0,15}leistung|erzeugungsleistung/iu') ? 65 : 0;
            case 'OutsideC':
                return $has('/au(?:ß|ss)en.{0,20}temp|aussentemp|outside.{0,15}temp|au(?:ß|ss)enf(?:ü|ue)hler|openweathermap.{0,40}temperatur|wetter.{0,40}temperatur/iu') ? 90 : 0;
            case 'HotWaterC':
                return $has('/warmwasser|\bww\b/iu') && !$has('/soll|target/iu') ? ($has('/ist|actual/iu') ? 95 : 65) : 0;
            case 'HotWaterTargetC':
                return $has('/warmwasser|\bww\b/iu') && $has('/soll|target/iu') ? 95 : 0;
            case 'FlowC':
                return $has('/vorlauf|flow.{0,12}temp/iu') ? 90 : 0;
            case 'ReturnC':
                return $has('/r(?:ü|ue)cklauf|return.{0,12}temp/iu') ? 90 : 0;
            case 'BydSoc':
                return $has('/byd/iu') && $has('/soc|ladezustand|batteriestand/iu') ? 90 : 0;
            case 'BydPower':
                return $has('/byd/iu') && $has('/akku|batterie/iu') && $has('/leistung|power/iu') ? 90 : 0;
            case 'EcoSoc':
                return $has('/ecoflow/iu') && $has('/soc|ladezustand|batteriestand/iu') ? 90 : 0;
            case 'EcoPower':
                return $has('/ecoflow/iu') && $has('/batterie|akku/iu') && $has('/leistung|power/iu') ? 90 : 0;
        }
        return 0;
    }

    public function ResetAnalysis(): string
    {
        $locked = false;
        $lockName = 'SEM_Analyzer_' . $this->InstanceID;
        if (function_exists('IPS_SemaphoreEnter')) {
            if (!IPS_SemaphoreEnter($lockName, 100)) {
                return $this->json(['status'=>'busy',
                    'note'=>'Analyse laeuft noch; Zuruecksetzen erst nach Abschluss.']);
            }
            $locked = true;
        }
        try { return $this->resetAnalysisUnlocked(); }
        finally { if ($locked) { IPS_SemaphoreLeave($lockName); } }
    }

    private function resetAnalysisUnlocked(): string
    {
        // An intentional reset clears BOTH the volatile cache and the durable checkpoint.
        $this->SetBuffer('State', '');
        $this->SetBuffer('Profile', '');
        $this->SetBuffer('ForecastModel', '');
        $this->SetValue('ArchiveCheckpoint', '');
        // Invalidate the manifest FIRST, so a partially cleared bank can never
        // be mistaken for an active checkpoint. Only an explicit reset does this.
        $this->WriteAttributeString('AnalysisShardManifest', '');
        $this->WriteAttributeString('AnalysisShardManifestBackup', '');
        foreach (['A', 'B'] as $bank) {
            foreach (SEMArchiveShardState::names() as $part) {
                $this->WriteAttributeString('AnalysisShard' . $bank . '_' . $part, '');
            }
        }
        $this->SetValue('ArchiveProgressTs', 0);
        $this->SetValue('ArchiveProgressPercent', 0.0);
        $this->SetValue('ArchiveProgressChunks', 0);
        $this->SetValue('LearningLastCheckTs', 0);
        $this->SetValue('LearningLastResult', '');
        $this->SetValue('AnalysisStatus', 'zurückgesetzt');
        $this->SetValue('AnalysisSummary', '{}');
        return $this->json(['status'=>'reset', 'note'=>'Beim nächsten Analyseschritt beginnt ein neuer Durchlauf.']);
    }

    public function GetProfile(): string
    {
        try {
            $data = $this->readArchiveBuffer('Profile');
            if ($data !== null) { return $this->json($data); }
            $state = $this->loadAnalysisState();
            if (is_array($state)) { return $this->json($this->profileFromState($state)); }
        } catch (Throwable $e) {
            return $this->json(['status'=>'error', 'reason'=>'analysis_state_unreadable',
                'message'=>$e->getMessage()]);
        }
        return $this->json(['status'=>'not_started']);
    }

    /** Read-only, compact training data (no live archive query, no device control). */
    public function GetForecastModel(): string
    {
        try {
            $cached = $this->readArchiveBuffer('ForecastModel');
            if (is_array($cached)) { return $this->json($cached); }
            $state = $this->loadAnalysisState();
        } catch (Throwable $e) {
            return $this->json(['schemaVersion'=>SEMConsumptionModel::SCHEMA_VERSION,
                'status'=>'error', 'reason'=>'analysis_state_unreadable',
                'message'=>$e->getMessage(), 'scopes'=>[]]);
        }
        if (!is_array($state)) {
            return $this->json(['schemaVersion'=>SEMConsumptionModel::SCHEMA_VERSION,
                'status'=>'not_started', 'scopes'=>[]]);
        }
        // A 0.3.5 checkpoint cannot be upgraded by relabeling its paired bins:
        // all pre-installation unpaired house hours were previously discarded.
        // Force an explicit, safe rebuild instead of silently publishing an
        // incomplete learned profile. No reset happens automatically.
        if (($state['wallboxNormalizationVersion'] ?? 0) < 2
            && $this->ReadPropertyInteger('WallboxPowerVariable') > 0) {
            return $this->json(['schemaVersion'=>SEMConsumptionModel::SCHEMA_VERSION,
                'status'=>'migration_required',
                'reason'=>'wallbox_installation_history_requires_reanalysis',
                'note'=>'Einmal Analyse zuruecksetzen und nach Version 0.3.6 neu auswerten. Vor dem Einbau werden komplette Stunden als hausverbrauch-ohne-wallbox verarbeitet.',
                'processedUntil'=>$state['nextTs'] ?? null, 'scopes'=>[]]);
        }
        return $this->json(SEMConsumptionModel::compile($state, time()));
    }

    /** Small report suitable for the instance form, without thousands of profile bins. */
    public function GetQualityReport(): string
    {
        try { $state = $this->loadAnalysisState(); }
        catch (Throwable $e) { return $this->json(['status'=>'error',
            'reason'=>'analysis_state_unreadable','message'=>$e->getMessage()]); }
        if (!is_array($state)) { return $this->json(['status' => 'not_started']); }
        try { $custom = $this->plausibilityRules(); }
        catch (Throwable $e) { $custom = []; }
        $rules = [];
        foreach (self::ROLES as $role => $_) {
            $rules[$role] = SEMArchivePlausibility::ruleFor($role, $custom);
        }
        return $this->json([
            'status' => ($state['nextTs'] ?? 0) >= ($state['endTs'] ?? PHP_INT_MAX) ? 'completed' : 'partial',
            'processedUntil' => $state['nextTs'] ?? null,
            'chunks' => $state['chunks'] ?? 0,
            'samples' => $state['samples'] ?? [],
            'qualityEnabled' => $this->ReadPropertyBoolean('EnableQualityFiltering'),
            'rawCorrectionsEnabled' => $this->ReadPropertyBoolean('EnableRawCorrections'),
            'quality' => $state['quality'] ?? [],
            'limits' => $rules,
            'note' => 'Ausgeschlossene Werte nicht fuer Lernprofile verwendet; originale Archivdaten unveraendert.'
        ]);
    }

    /**
     * Separate archive workflow: one bounded RAW-data window per action.
     * The old hourly profiles and the SEM_GetForecast() JSON contract are untouched.
     * @return string JSON status and compact statistics for user inspection.
     */
    public function ProcessApplianceNext(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->json(['status' => 'unavailable', 'reason' => 'archive_missing']); }
        try { $groups = $this->configuredSources(); }
        catch (Throwable $e) { return $this->json(['status' => 'unavailable', 'reason' => 'invalid_source_configuration', 'message' => $e->getMessage()]); }
        $checked = json_decode($this->CheckSources(), true);
        if (!is_array($checked) || isset($checked['sourceConfigurationError'])) {
            return $this->json(['status' => 'unavailable', 'reason' => 'source_check_failed']);
        }
        $sources = [];
        $earliest = PHP_INT_MAX;
        foreach (['WasherPower', 'DryerPower'] as $role) {
            $sources[$role] = [];
            $valid = [];
            foreach (($checked['sources'][$role]['selectedVariables'] ?? []) as $info) {
                if (($info['usable'] ?? false) && !empty($info['firstArchiveTs']) && !empty($info['lastArchiveTs'])) {
                    $valid[(int)$info['id']] = $info;
                }
            }
            foreach ($groups[$role] as $def) {
                $meta = $valid[(int)$def['id']] ?? null;
                if ($meta === null) { continue; }
                $def['firstArchiveTs'] = (int)$meta['firstArchiveTs'];
                $def['lastArchiveTs'] = (int)$meta['lastArchiveTs'];
                $sources[$role][] = $def;
                $earliest = min($earliest, max((int)$def['fromTs'], (int)$meta['firstArchiveTs']));
            }
            usort($sources[$role], static function (array $a, array $b): int {
                return ((int)$b['priority'] <=> (int)$a['priority'])
                    ?: ((int)$b['firstArchiveTs'] <=> (int)$a['firstArchiveTs'])
                    ?: ((int)$b['id'] <=> (int)$a['id']);
            });
        }
        if ($earliest === PHP_INT_MAX) {
            return $this->json(['status' => 'unavailable', 'reason' => 'no_archived_washer_or_dryer_power',
                'note' => 'Wirkleistungsvariablen in W zuordnen und historische Aufzeichnung prüfen.']);
        }
        $config = [
            'WasherPower' => $this->applianceConfig('WasherPower'),
            'DryerPower' => $this->applianceConfig('DryerPower')
        ];
        $maxAgeSeconds = max(2, min(240, $this->ReadPropertyInteger('ApplianceSampleMaxAgeMinutes'))) * 60;
        $rawCap = max(100, min(9500, $this->ReadPropertyInteger('ApplianceRawCapPerStep')));
        $stepHours = max(1, min(168, $this->ReadPropertyInteger('ApplianceChunkHours')));
        $fingerprint = hash('sha256', $this->json([
            'model' => 'appliance-raw-v1', 'archive' => $archive,
            'years' => $this->ReadPropertyInteger('HistoryYears'),
            'sources' => array_intersect_key($groups, array_flip(['WasherPower', 'DryerPower'])),
            'parameters' => $config, 'sampleAge' => $maxAgeSeconds
        ]));
        $now = time();
        $windowStart = strtotime('-' . max(1, min(15, $this->ReadPropertyInteger('HistoryYears'))) . ' years', $now);
        if ($windowStart === false) { return $this->json(['status' => 'unavailable', 'reason' => 'invalid_start_date']); }
        try { $state = $this->readSmallCheckpoint('ApplianceCheckpoint'); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'appliance_checkpoint_unreadable',
                'message'=>$e->getMessage(), 'note'=>'Keine automatische Neuinitialisierung.']);
        }
        if ($state === null) {
            $legacy = json_decode($this->GetBuffer('ApplianceState'), true);
            if (is_array($legacy)) { $state = $legacy; }
        }
        if (!is_array($state)) {
            $firstTs = intdiv(max((int)$windowStart, $earliest), 3600) * 3600;
            $state = [
                'fingerprint' => $fingerprint, 'startTs' => $firstTs,
                'nextTs' => $firstTs, 'endTs' => intdiv($now, 3600) * 3600,
                'chunks' => 0, 'rawSamples' => 0,
                'detectors' => [
                    'WasherPower' => SEMApplianceCycles::emptyDetector(),
                    'DryerPower' => SEMApplianceCycles::emptyDetector()
                ],
                'stats' => [
                    'WasherPower' => SEMApplianceCycles::emptyStatistics(),
                    'DryerPower' => SEMApplianceCycles::emptyStatistics()
                ]
            ];
        }
        if (($state['fingerprint'] ?? '') !== $fingerprint) {
            return $this->json(['status' => 'unavailable', 'reason' => 'appliance_configuration_changed_reset_required',
                'note' => 'Nur Gerätezyklen zurücksetzen, dann erneut analysieren.']);
        }
        if ($state['nextTs'] >= $state['endTs']) {
            $this->SetValue('ApplianceStatus', 'fertig');
            return $this->GetApplianceProfile();
        }
        $from = (int)$state['nextTs'];
        $until = min((int)$state['endTs'], $from + 3600 * $stepHours);
        $remainingRaw = $rawCap;
        $newDetectors = $state['detectors'];
        $newStats = $state['stats'];
        $counts = ['WasherPower' => 0, 'DryerPower' => 0];
        foreach (['WasherPower', 'DryerPower'] as $role) {
            if ($sources[$role] === []) { continue; }
            try {
                $minuteValues = $this->readApplianceWindow($archive, $sources[$role], $from, $until,
                    $maxAgeSeconds, $config[$role]['absoluteMaxW'], $remainingRaw);
            } catch (Throwable $e) {
                return $this->json([
                    'status' => 'unavailable', 'reason' => 'appliance_archive_read_failed',
                    'device' => $role, 'message' => $e->getMessage(),
                    'fromTs' => $from, 'endTs' => $until,
                    'note' => 'Analysefortschritt blieb unverändert. Ggf. Rohdaten-Grenze anpassen oder kleineres Stundenfenster wählen.'
                ]);
            }
            foreach ($minuteValues as $i => $value) {
                $cycle = SEMApplianceCycles::advance(
                    $newDetectors[$role], $value, $from + $i * 60, $config[$role], $newStats[$role]
                );
                if ($cycle !== null) { ++$counts[$role]; }
            }
        }
        $state['nextTs'] = $until;
        ++$state['chunks'];
        $stepRaw = $rawCap - $remainingRaw;
        $state['rawSamples'] += $stepRaw;
        $state['detectors'] = $newDetectors;
        $state['stats'] = $newStats;
        try { $this->writeSmallCheckpoint('ApplianceCheckpoint', $state); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','reason'=>'appliance_checkpoint_write_failed',
                'message'=>$e->getMessage(),'note'=>'Vorheriger kompletter Analyseschritt bleibt vorhanden.']);
        }
        $this->SetBuffer('ApplianceState', '');
        $status = $until >= $state['endTs'] ? 'completed' : 'partial';
        $summary = [
            'status' => $status, 'processedUntil' => $until, 'targetEnd' => $state['endTs'],
            'chunks' => $state['chunks'], 'readRawSamplesThisStep' => $stepRaw,
            'readRawSamplesTotal' => $state['rawSamples'], 'newCycles' => $counts,
            'totalCycles' => [
                'WasherPower' => $newStats['WasherPower']['cycles'],
                'DryerPower' => $newStats['DryerPower']['cycles']
            ],
            'note' => 'Rohdaten, minutenweise; keine Steuerung. Abschätzung durch Leistungsgrenzwerte. Ergebnisse getrennt vom Gesamt-Hausverbrauch.'
        ];
        $this->SetValue('ApplianceStatus', $status);
        $this->SetValue('ApplianceSummary', $this->json($summary));
        return $this->json($summary);
    }

    /**
     * Per-minute stitch of historical device-power variables (never add them together).
     * Source limits and priority match the standard hourly archive analysis.
     * Fail the entire step when raw limits are reached; never trust truncated data.
     * @return array<int,?float>
     */
    private function readApplianceWindow(int $archive, array $definitions, int $from, int $until,
        int $maxAgeSeconds, float $absoluteMaxW, int &$remainingRaw): array
    {
        $minutes = intdiv($until - $from, 60);
        $chosen = array_fill(0, $minutes, null);
        $winningPriority = array_fill(0, $minutes, -1);
        foreach ($definitions as $def) {
            $sourceFrom = max($from, (int)$def['fromTs'], (int)$def['firstArchiveTs']);
            $sourceUntil = min($until, (int)$def['toTs'], (int)$def['lastArchiveTs'] + $maxAgeSeconds);
            if ($sourceFrom >= $sourceUntil) { continue; }
            $id = (int)$def['id'];
            $start = max($from, (int)$def['fromTs']);
            $rows = AC_GetLoggedValues($archive, $id, $start, $sourceUntil - 1, 0);
            if (!is_array($rows) || count($rows) >= 10000 || count($rows) > $remainingRaw) {
                throw new RuntimeException('raw_archive_limit_or_invalid_response_for_id_' . $id);
            }
            $remainingRaw -= count($rows);
            $pre = [];
            $preFrom = max(1, $sourceFrom - $maxAgeSeconds, (int)$def['fromTs']);
            if ($preFrom < $start) {
                $pre = AC_GetLoggedValues($archive, $id, $preFrom, $start - 1, 1);
                if (!is_array($pre) || count($pre) > 1 || count($pre) > $remainingRaw) {
                    throw new RuntimeException('previous_raw_archive_limit_or_invalid_response_for_id_' . $id);
                }
                $remainingRaw -= count($pre);
            }
            $events = [];
            foreach (array_merge($rows, $pre) as $record) {
                $ts = (int)($record['TimeStamp'] ?? 0);
                if ($ts < $preFrom || $ts >= $sourceUntil) { continue; }
                $raw = $record['Value'] ?? null;
                $w = is_numeric($raw) ? (float)$raw * (float)$def['scale'] : null;
                $events[$ts] = ($w !== null && is_finite($w) && $w >= 0.0 && $w <= $absoluteMaxW) ? $w : null;
            }
            if ($events === []) { continue; }
            ksort($events, SORT_NUMERIC);
            $timestamps = array_keys($events);
            $pos = 0;
            $lastTs = null;
            $lastPower = null;
            for ($minute = 0; $minute < $minutes; ++$minute) {
                $ts = $from + $minute * 60;
                if ($ts < $sourceFrom || $ts >= $sourceUntil) { continue; }
                while ($pos < count($timestamps) && $timestamps[$pos] <= $ts) {
                    $lastTs = (int)$timestamps[$pos];
                    $lastPower = $events[$lastTs];
                    ++$pos;
                }
                if ($lastTs === null || $lastPower === null || $ts - $lastTs > $maxAgeSeconds) {
                    continue;
                }
                if ((int)$def['priority'] > $winningPriority[$minute]) {
                    $chosen[$minute] = $lastPower;
                    $winningPriority[$minute] = (int)$def['priority'];
                }
            }
        }
        return $chosen;
    }

    private function applianceConfig(string $role): array
    {
        return [
            'startW' => max(5, min(1000, $this->ReadPropertyInteger($role === 'WasherPower' ? 'WasherStartW' : 'DryerStartW'))),
            'startHoldMinutes' => max(1, min(10, $this->ReadPropertyInteger('ApplianceStartHoldMinutes'))),
            'stopIdleMinutes' => max(5, min(90, $this->ReadPropertyInteger('ApplianceIdleMinutes'))),
            'minCycleMinutes' => max(1, min(120, $this->ReadPropertyInteger('ApplianceMinCycleMinutes'))),
            'minCycleEnergyWh' => max(0, min(500, $this->ReadPropertyInteger('ApplianceMinCycleEnergyWh'))),
            'maxCycleMinutes' => max(120, min(960, $this->ReadPropertyInteger('ApplianceMaxCycleMinutes'))),
            'absoluteMaxW' => SEMArchivePlausibility::ruleFor($role, [])['max']
        ];
    }

    public function GetApplianceProfile(): string
    {
        try { $state = $this->readSmallCheckpoint('ApplianceCheckpoint'); }
        catch (Throwable $e) { return $this->json(['status'=>'error', 'reason'=>'appliance_checkpoint_unreadable',
            'message'=>$e->getMessage()]); }
        if ($state === null) { $state = json_decode($this->GetBuffer('ApplianceState'), true); }
        if (!is_array($state)) { return $this->json(['status' => 'not_started']); }
        return $this->json([
            'schemaVersion' => 1,
            'status' => ($state['nextTs'] ?? 0) >= ($state['endTs'] ?? PHP_INT_MAX) ? 'completed' : 'partial',
            'rangeStart' => $state['startTs'], 'processedUntil' => $state['nextTs'],
            'targetEnd' => $state['endTs'], 'chunks' => $state['chunks'],
            'rawSamplesRead' => $state['rawSamples'],
            'washer' => SEMApplianceCycles::report($state['stats']['WasherPower']),
            'dryer' => SEMApplianceCycles::report($state['stats']['DryerPower']),
            'note' => 'Programmerkennung rein statistisch, mittlere kWh, Dauer und 15-Minuten-Lastform. Ergebnisse dauerhaft gesichert, noch keine automatische Lastverschiebung.'
        ]);
    }

    public function ResetApplianceAnalysis(): string
    {
        $this->SetBuffer('ApplianceState', '');
        $this->WriteAttributeString('ApplianceCheckpointCurrent', '');
        $this->WriteAttributeString('ApplianceCheckpointBackup', '');
        $this->SetValue('ApplianceStatus', 'zurückgesetzt');
        $this->SetValue('ApplianceSummary', '{}');
        return $this->json(['status' => 'reset', 'note' => 'Nur erlernte Wasch-/Trockengänge zurückgesetzt; Archiv und allgemeine Verbrauchsprofile unverändert.']);
    }

    /**
     * Low-cost timer entry: only continue an already finished main analysis.
     * Never start a multi-year first scan in the background. Every successful
     * update is persisted through the existing verified A/B archive checkpoint.
     */
    public function RefreshLearning(): string
    {
        $checkedAt = time();
        try {
            $state = $this->loadAnalysisState();
            if ($state === null) {
                $result = ['status'=>'not_started',
                    'note'=>'Einmalig die Hauptarchivanalyse starten; danach aktualisiert sie sich automatisch.'];
            } elseif ((int)($state['nextTs'] ?? 0) < (int)($state['endTs'] ?? 0)) {
                $result = ['status'=>'initial_analysis_pending',
                    'processedUntil'=>$state['nextTs'] ?? null,
                    'targetEnd'=>$state['endTs'] ?? null,
                    'note'=>'Die erste historische Analyse ist noch nicht fertig. Diese bei Bedarf mit AutoContinue oder manuell abschliessen.'];
            } else {
                // ProcessNext uses its own semaphore to protect concurrent timer,
                // manual dashboard and instance-form requests.
                $result = json_decode($this->ProcessNext(), true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (Throwable $e) {
            $result = ['status'=>'error','reason'=>'learning_refresh_failed',
                'message'=>$e->getMessage()];
        }
        if (!is_array($result)) {
            $result = ['status'=>'error','reason'=>'invalid_learning_response'];
        }
        $this->SetValue('LearningLastCheckTs', $checkedAt);
        $message = (string)($result['status'] ?? 'unknown') .
            (isset($result['reason']) ? ': ' . (string)$result['reason'] : '');
        if (isset($result['message'])) {
            $message .= ' (' . substr((string)$result['message'], 0, 170) . ')';
        }
        $this->SetValue('LearningLastResult', $message);
        return $this->json($result);
    }

    /** Cached diagnostic only, never queries raw/archive history. */
    public function GetLearningRefreshStatus(): string
    {
        try { $state = $this->loadAnalysisState(); }
        catch (Throwable $e) {
            return $this->json(['status'=>'error','message'=>$e->getMessage()]);
        }
        $last = is_array($state) ? (int)($state['nextTs'] ?? 0) : 0;
        $target = SEMRollingLearning::safeEnd(time(), $this->ReadPropertyInteger('LearningArchiveDelayMinutes'));
        $lastCheck = 0;
        $lastResult = '';
        try {
            $lastCheck = (int)$this->GetValue('LearningLastCheckTs');
            $lastResult = (string)$this->GetValue('LearningLastResult');
        } catch (Throwable) { /* Fresh instance, variables not initialized. */ }
        return $this->json([
            'status'=> $state === null ? 'not_started'
                : ($last < (int)($state['endTs'] ?? 0) ? 'initial_analysis_pending'
                    : ($last < $target ? 'catching_up_or_waiting_for_archive' : 'up_to_date')),
            'enabled'=>$this->ReadPropertyBoolean('ContinuousLearning'),
            'intervalMinutes'=>max(30,min(1440,$this->ReadPropertyInteger('LearningRefreshMinutes'))),
            'archiveDelayMinutes'=>max(60,min(1440,$this->ReadPropertyInteger('LearningArchiveDelayMinutes'))),
            'maxHoursPerStep'=>max(1,min(72,$this->ReadPropertyInteger('LearningMaxHoursPerStep'))),
            'processedUntil'=>$last ?: null,
            'safeHorizon'=>$target,
            'lastCheckTs'=>$lastCheck ?: null,
            'lastResult'=>$lastResult,
            'pendingHours'=>$last > 0 ? max(0, intdiv($target - $last, 3600)) : null,
            'note'=>'Fortschritt und Profilstatistik werden nur nach einem vollstaendig verarbeiteten Archivabschnitt dauerhaft aktualisiert. Fehlende Haus-Rohhistorie wird nicht als gelernt gebucht.'
        ]);
    }

    public function ProcessNext(): string
    {
        $locked = false;
        $lockName = 'SEM_Analyzer_' . $this->InstanceID;
        if (function_exists('IPS_SemaphoreEnter')) {
            if (!IPS_SemaphoreEnter($lockName, 100)) {
                return $this->json(['status'=>'busy', 'note'=>'Ein anderer Analyseschritt wird noch verarbeitet.']);
            }
            $locked = true;
        }
        try { return $this->processNextUnlocked(); }
        finally {
            if ($locked) { IPS_SemaphoreLeave($lockName); }
        }
    }

    private function processNextUnlocked(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->failure('archive_missing'); }
        try { $groups = $this->configuredSources(); }
        catch (Throwable $e) { return $this->failure('invalid_source_configuration', ['message' => $e->getMessage()]); }
        $sourceCheck = json_decode($this->CheckSources(), true);
        if (!is_array($sourceCheck) || isset($sourceCheck['sourceConfigurationError'])) {
            return $this->failure('invalid_source_configuration', ['message' => $sourceCheck['sourceConfigurationError'] ?? 'source_check_failed']);
        }
        $sources = [];
        foreach ($groups as $role => $defs) {
            $details = $sourceCheck['sources'][$role]['selectedVariables'] ?? [];
            $usableIds = [];
            foreach ($details as $info) {
                if (($info['usable'] ?? false) === true) { $usableIds[(int)$info['id']] = $info; }
            }
            foreach ($defs as $def) {
                if (isset($usableIds[(int)$def['id']])) {
                    $def['firstArchiveTs'] = $usableIds[(int)$def['id']]['firstArchiveTs'];
                    $def['lastArchiveTs'] = $usableIds[(int)$def['id']]['lastArchiveTs'];
                    $def['archiveLogged'] = $usableIds[(int)$def['id']]['archiveLogged'];
                    $sources[$role][] = $def;
                }
            }
        }
        if ($sources === []) { return $this->failure('no_usable_standard_archived_sources'); }
        try {
            $wallboxEpoch = SEMWallboxEpoch::resolve(
                $this->ReadPropertyString('WallboxInstalledAt'),
                $sourceCheck['sources']['WallboxPower']['selectedVariables'] ?? []
            );
        } catch (Throwable $e) {
            return $this->failure('invalid_wallbox_installation_date', ['message'=>$e->getMessage()]);
        }
        // Fingerprint includes all selected IDs, validity periods, priorities and scaling.
        // A changed definition cannot silently corrupt existing aggregate bins.
        try { $customRules = $this->plausibilityRules(); }
        catch (Throwable $e) { return $this->failure('invalid_plausibility_configuration', ['message' => $e->getMessage()]); }
        $qualityEnabled = $this->ReadPropertyBoolean('EnableQualityFiltering');
        $rawCorrectionsEnabled = $this->ReadPropertyBoolean('EnableRawCorrections');
        $rawCheckCap = max(1, min(60, $this->ReadPropertyInteger('MaxRawChecksPerStep')));
        $minRawCoverage = max(50, min(100, $this->ReadPropertyInteger('MinRawCoveragePercent')));
        $fingerprint = hash('sha256', $this->json([
            'model' => 'stitched-sources-wallbox-epoch-v3', 'archive' => $archive,
            'wallboxEpoch' => $wallboxEpoch,
            'years' => $this->ReadPropertyInteger('HistoryYears'), 'definitions' => $groups,
            'qualityFilter' => $qualityEnabled, 'rawCorrections' => $rawCorrectionsEnabled,
            'rawCheckCap' => $rawCheckCap, 'rawCoverage' => $minRawCoverage,
            'qualityRules' => $customRules
        ]));
        $now = time();
        try { $state = $this->loadAnalysisState(); }
        catch (Throwable $e) {
            return $this->failure('analysis_state_unreadable', [
                'message'=>$e->getMessage(),
                'hint'=>'Analyse wurde nicht automatisch auf 0 gesetzt. Speicherdiagnose pruefen; bei unrettbar altem Puffer einmal bewusst zuruecksetzen.'
            ]);
        }
        if ($state === null) {
            $years = max(1, min(15, $this->ReadPropertyInteger('HistoryYears')));
            $start = strtotime('-' . $years . ' years', $now);
            if ($start === false) { return $this->failure('invalid_analysis_start'); }
            $start = intdiv($start, 3600) * 3600;
            $state = [
                'fingerprint' => $fingerprint, 'startTs' => $start,
                'nextTs' => $start, 'endTs' => intdiv($now, 3600) * 3600,
                'chunks' => 0, 'bins' => [], 'samples' => [], 'skipped' => [],
                'sourceSamples' => [], 'overlapsDiscarded' => [], 'additionalSourceSamples' => [],
                'wallboxNormalizationVersion' => 2,
                'wallboxInstallation' => $wallboxEpoch,
                'quality' => ['suspiciousHours'=>[], 'correctedHours'=>[], 'rejectedHours'=>[],
                    'rejectedRawSamples'=>[], 'rawChecks'=>0, 'rawCheckCapHits'=>0,
                    'reasons'=>[], 'rejectedExamples'=>[]]
            ];
        }
        if (($state['fingerprint'] ?? '') !== $fingerprint) {
            return $this->failure('configuration_changed_reset_required', [
                'hint'=>'Ab Version 0.3.6 werden Stunden VOR Wallbox-Einbau als wallboxfrei eingelernt. Eine fruehere Analyse muss einmal bewusst zurueckgesetzt und neu erstellt werden. Originalarchiv bleibt erhalten.'
            ]);
        }
        if ((int)$state['nextTs'] >= (int)$state['endTs']) {
            $latestHouseTs = 0;
            foreach (($sourceCheck['sources']['HousePower']['selectedVariables'] ?? []) as $src) {
                if (($src['usable'] ?? false) === true) {
                    $latestHouseTs = max($latestHouseTs, (int)($src['lastArchiveTs'] ?? 0));
                }
            }
            $nextTarget = SEMRollingLearning::nextTarget(
                (int)$state['nextTs'], $now,
                $this->ReadPropertyInteger('LearningArchiveDelayMinutes'),
                $this->ReadPropertyInteger('LearningMaxHoursPerStep'),
                $latestHouseTs
            );
            if ($nextTarget === null) {
                $this->SetValue('AnalysisStatus', 'fertig');
                $safeHorizon = SEMRollingLearning::safeEnd($now,
                    $this->ReadPropertyInteger('LearningArchiveDelayMinutes'));
                $houseCompleteUntil = intdiv($latestHouseTs, 3600) * 3600;
                $waitingForArchive = (int)$state['nextTs'] < $safeHorizon
                    && $houseCompleteUntil <= (int)$state['nextTs'];
                return $this->json([
                    'status'=>$waitingForArchive ? 'waiting_for_house_archive' : 'up_to_date',
                    'processedUntil'=>(int)$state['nextTs'],
                    'targetEnd'=>(int)$state['endTs'],
                    'latestHouseArchiveTs'=>$latestHouseTs ?: null,
                    'safeHorizon'=>$safeHorizon,
                    'note'=>$waitingForArchive
                        ? 'Das Hausleistungsarchiv liefert noch keine neuen vollstaendigen Stunden. Bitte Archivierung und Variablen-ID pruefen; Lernmodell nicht zuruecksetzen.'
                        : 'Keine neuen vollstaendigen Hausverbrauchsstunden vorhanden. Lernmodell unveraendert; naechste automatische Pruefung folgt.'
                ]);
            }
            // Never mutate the saved state until this whole new interval has
            // passed source validation AND been durably committed.
            $state['endTs'] = $nextTarget;
        }
        $start = (int)$state['nextTs'];
        $end = min((int)$state['endTs'], $start + max(1, min(90, $this->ReadPropertyInteger('ChunkDays'))) * 86400);
        $newPairs = $state['pairedBins'] ?? [];
        $newPairedSamples = $state['pairedSamples'] ?? [];
        $newTemperature = $state['temperatureBins'] ?? [];
        $newThermal = $state['thermalIndicators'] ?? ['warmWaterRisingHours'=>0,'jointHours'=>0];
        $aligned = []; // Small time-aligned cache for current chunk, never persisted as raw values.
        $newBins = $state['bins'];
        $newSamples = $state['samples'];
        $newSkipped = $state['skipped'];
        $newSourceSamples = $state['sourceSamples'] ?? [];
        $newOverlap = $state['overlapsDiscarded'] ?? [];
        $newAdditional = $state['additionalSourceSamples'] ?? [];
        $quality = $state['quality'] ?? [
            'suspiciousHours'=>[], 'correctedHours'=>[], 'rejectedHours'=>[],
            'rejectedRawSamples'=>[], 'rawChecks'=>0, 'rawCheckCapHits'=>0,
            'reasons'=>[], 'rejectedExamples'=>[]
        ];
        $stepRawChecks = 0;

        foreach ($sources as $role => $definitions) {
            // Explicit priority first, then newest archive start; never sum/average two
            // parallel IDs for the same measurement and hour.
            usort($definitions, static function (array $a, array $b): int {
                return ((int)$b['priority'] <=> (int)$a['priority'])
                    ?: ((int)($b['firstArchiveTs'] ?? 0) <=> (int)($a['firstArchiveTs'] ?? 0))
                    ?: ((int)$b['id'] <=> (int)$a['id']);
            });
            $chosenHours = [];
            foreach ($definitions as $def) {
                $queryStart = max($start, (int)$def['fromTs']);
                $queryEnd = min($end, (int)$def['toTs']);
                if ($queryStart >= $queryEnd) { continue; }
                // Skip entire outside-of-history segments to protect the SymBox.
                $firstTs = (int)($def['firstArchiveTs'] ?? 0);
                $lastTs = (int)($def['lastArchiveTs'] ?? 0);
                if ($firstTs > 0 && $lastTs > 0 && ($firstTs >= $queryEnd || $lastTs < $queryStart)) {
                    continue;
                }
                $id = (int)$def['id'];
                try {
                    $records = AC_GetAggregatedValues($archive, $id, 0, $queryStart, $queryEnd - 1, 0);
                    if (!is_array($records)) { throw new RuntimeException('invalid_archive_response'); }
                } catch (Throwable $e) {
                    // The state remains unchanged if ANY source query fails.
                    return $this->failure('archive_read_failed', [
                        'role' => $role, 'variableId' => $id,
                        'message' => $e->getMessage(), 'start' => $queryStart
                    ]);
                }
                // Sorted hourly aggregates provide bounded local neighbors for isolated
                // anomaly detection. The costly raw API runs ONLY for suspect hours.
                $hourRows = [];
                foreach ($records as $row) {
                    $ts = (int)($row['TimeStamp'] ?? 0);
                    $avg = $row['Avg'] ?? null;
                    if ($ts < $start || $ts >= $end || $ts < $queryStart || $ts >= $queryEnd || !is_numeric($avg)) { continue; }
                    $hourRows[$ts] = ['row' => $row, 'value' => (float)$avg * (float)$def['scale']];
                }
                ksort($hourRows, SORT_NUMERIC);
                $hours = array_keys($hourRows);
                $rule = SEMArchivePlausibility::ruleFor($role, $customRules);
                $rule['kind'] = $role;
                foreach ($hours as $i => $ts) {
                    // A valid higher-priority source already supplies this hour.
                    // Do not spend raw-check budget on redundant lower-priority data.
                    if (isset($chosenHours[$ts])) {
                        $newOverlap[$role] = ($newOverlap[$role] ?? 0) + 1;
                        continue;
                    }
                    $record = $hourRows[$ts];
                    $value = $record['value'];
                    $bad = !is_finite($value) || abs($value) > 1000000.0 || ($role === 'HousePower' && $value < 0);
                    $issue = $bad ? 'invalid_numeric_value' : null;
                    if ($qualityEnabled && !$bad) {
                        $prev = $i > 0 && $ts - $hours[$i - 1] === 3600 ? $hourRows[$hours[$i - 1]]['value'] : null;
                        $next = $i + 1 < count($hours) && $hours[$i + 1] - $ts === 3600 ? $hourRows[$hours[$i + 1]]['value'] : null;
                        $issue = SEMArchivePlausibility::aggregateIssue($record['row'], $value, (float)$def['scale'], $rule, $prev, $next);
                    }
                    if ($issue !== null && $qualityEnabled) {
                        $quality['suspiciousHours'][$role] = ($quality['suspiciousHours'][$role] ?? 0) + 1;
                        if (!$rawCorrectionsEnabled) {
                            $result = ['ok' => false, 'reason' => 'raw_correction_disabled', 'invalidRaw' => 0];
                        } elseif ($stepRawChecks >= $rawCheckCap) {
                            ++$quality['rawCheckCapHits'];
                            $result = ['ok' => false, 'reason' => 'raw_check_cap_reached', 'invalidRaw' => 0];
                        } else {
                            ++$stepRawChecks;
                            ++$quality['rawChecks'];
                            $result = $this->verifyRawHour($archive, $id, $ts, (float)$def['scale'], $rule, $minRawCoverage);
                        }
                        $quality['rejectedRawSamples'][$role] = ($quality['rejectedRawSamples'][$role] ?? 0) + (int)($result['invalidRaw'] ?? 0);
                        if ($result['ok'] ?? false) {
                            $value = (float)$result['value'];
                            if (abs($value - $record['value']) > 0.001) {
                                $quality['correctedHours'][$role] = ($quality['correctedHours'][$role] ?? 0) + 1;
                            }
                        } else {
                            $quality['rejectedHours'][$role] = ($quality['rejectedHours'][$role] ?? 0) + 1;
                            $cause = (string)($result['reason'] ?? $issue);
                            $quality['reasons'][$cause] = ($quality['reasons'][$cause] ?? 0) + 1;
                            if (count($quality['rejectedExamples']) < 20) {
                                $quality['rejectedExamples'][] = ['role' => $role, 'variableId' => $id,
                                    'hourTs' => $ts, 'value' => is_finite($record['value']) ? round($record['value'], 3) : null,
                                    'issue' => $issue, 'reason' => $cause];
                            }
                            $newSkipped[$role] = ($newSkipped[$role] ?? 0) + 1;
                            continue; // Lower-priority historical source may fill this hour.
                        }
                    } elseif ($bad) {
                        $quality['rejectedHours'][$role] = ($quality['rejectedHours'][$role] ?? 0) + 1;
                        $newSkipped[$role] = ($newSkipped[$role] ?? 0) + 1;
                        continue;
                    }
                    $chosenHours[$ts] = ['value' => $value, 'id' => $id, 'origin' => $def['origin']];
                }
            }
            // Exactly one value per role and absolute hour, even in overlaps and DST.
            if (in_array($role, ['HousePower','WallboxPower','OutsideC','HotWaterC'], true)) {
                $aligned[$role] = array_map(static fn(array $item): float => (float)$item['value'], $chosenHours);
            }
            foreach ($chosenHours as $ts => $entry) {
                $value = $entry['value'];
                $month = (int)date('n', $ts);
                $weekdayGroup = (int)date('N', $ts) >= 6 ? 'weekend' : 'weekday';
                $hour = (int)date('G', $ts);
                $key = sprintf('%02d|%s|%02d', $month, $weekdayGroup, $hour);
                if (!isset($newBins[$role][$key])) {
                    $newBins[$role][$key] = ['n' => 0, 'sum' => 0.0, 'sumSquares' => 0.0];
                }
                $newBins[$role][$key]['n']++;
                $newBins[$role][$key]['sum'] += $value;
                $newBins[$role][$key]['sumSquares'] += $value * $value;
                $newSamples[$role] = ($newSamples[$role] ?? 0) + 1;
                $idKey = (string)$entry['id'];
                $newSourceSamples[$role][$idKey] = ($newSourceSamples[$role][$idKey] ?? 0) + 1;
                if ($entry['origin'] === 'additional') {
                    $newAdditional[$role] = ($newAdditional[$role] ?? 0) + 1;
                }
            }
        }
        // The only safe way to exclude wallbox energy from historical house totals
        // is to subtract measurements from the SAME absolute archive hour. Never
        // subtract independently averaged seasonal means or an unmatched sample.
        foreach (($aligned['HousePower'] ?? []) as $ts => $houseW) {
            $month = (int)date('n', (int)$ts);
            $group = (int)date('N', (int)$ts) >= 6 ? 'weekend' : 'weekday';
            $hour = (int)date('G', (int)$ts);
            $key = sprintf('%02d|%s|%02d', $month, $group, $hour);
            $wallboxW = $aligned['WallboxPower'][$ts] ?? null;
            $normalizedReading = SEMWallboxEpoch::normalize(
                (float)$houseW, $wallboxW === null ? null : (float)$wallboxW,
                (int)$ts, $wallboxEpoch['timestamp']
            );
            $normalized = $normalizedReading['value'];
            $origin = $normalizedReading['origin'];
            if ($normalized !== null) {
                if (!isset($newPairs['HouseNoWallbox'][$key])) {
                    $newPairs['HouseNoWallbox'][$key] = ['n'=>0,'sum'=>0.0,'sumSquares'=>0.0];
                }
                $bin = &$newPairs['HouseNoWallbox'][$key];
                ++$bin['n']; $bin['sum'] += $normalized;
                $bin['sumSquares'] += $normalized * $normalized;
                unset($bin);
                $newPairedSamples['HouseNoWallbox'] = ($newPairedSamples['HouseNoWallbox'] ?? 0) + 1;
                $counter = $origin === 'pre_installation' ? 'HouseBeforeWallbox' : 'HouseWithMeasuredWallbox';
                $newPairedSamples[$counter] = ($newPairedSamples[$counter] ?? 0) + 1;
            } else {
                $newPairedSamples['HouseMissingWallboxAfterInstall'] =
                    ($newPairedSamples['HouseMissingWallboxAfterInstall'] ?? 0) + 1;
            }
            $outside = $aligned['OutsideC'][$ts] ?? null;
            if ($outside !== null && is_finite($outside) && $outside >= -50 && $outside <= 60) {
                $bandKey = (string)max(-40, min(40, (int)floor($outside / 5.0) * 5));
                foreach (['houseTotal'=>$houseW, 'houseWithoutWallbox'=>$normalized] as $scope => $value) {
                    if ($value === null) { continue; }
                    if (!isset($newTemperature[$scope][$bandKey])) {
                        $newTemperature[$scope][$bandKey] = ['n'=>0,'sum'=>0.0];
                    }
                    $newTemperature[$scope][$bandKey]['n']++;
                    $newTemperature[$scope][$bandKey]['sum'] += $value;
                }
            }
            if (isset($aligned['HotWaterC'][$ts])) {
                $newThermal['jointHours'] = ($newThermal['jointHours'] ?? 0) + 1;
                if (isset($aligned['HotWaterC'][$ts - 3600]) &&
                    ($aligned['HotWaterC'][$ts] - $aligned['HotWaterC'][$ts - 3600]) >= 1.5) {
                    $newThermal['warmWaterRisingHours'] = ($newThermal['warmWaterRisingHours'] ?? 0) + 1;
                }
            }
        }
        $state['sourceIds'] = array_map(static fn(array $definitions): array =>
            array_values(array_map(static fn(array $def): int => (int)$def['id'], $definitions)), $sources);
        $state['pairedBins'] = $newPairs;
        $state['pairedSamples'] = $newPairedSamples;
        $state['wallboxNormalizationVersion'] = 2;
        $state['wallboxInstallation'] = $wallboxEpoch;
        $state['temperatureBins'] = $newTemperature;
        $state['thermalIndicators'] = $newThermal;
        $state['bins'] = $newBins;
        $state['samples'] = $newSamples;
        $state['skipped'] = $newSkipped;
        $state['sourceSamples'] = $newSourceSamples;
        $state['overlapsDiscarded'] = $newOverlap;
        $state['additionalSourceSamples'] = $newAdditional;
        $state['quality'] = $quality;
        $state['nextTs'] = $end;
        $state['chunks']++;
        // Only final, bounded statistics are persisted; the full forecast model
        // is rebuilt on demand from the stored role profiles.

        $profiles = [];
        foreach ($newBins as $role => $bins) {
            $profiles[$role] = [];
            foreach ($bins as $key => $bin) {
                $n = $bin['n'];
                $mean = $bin['sum'] / $n;
                $profiles[$role][$key] = [
                    'samples' => $n, 'mean' => round($mean, 3),
                    'stddev' => round(sqrt(max(0.0, $bin['sumSquares'] / $n - $mean * $mean)), 3)
                ];
            }
        }
        $report = [
            'schemaVersion' => 1,
            'status' => $end >= (int)$state['endTs'] ? 'completed' : 'partial',
            'rangeStart' => $state['startTs'], 'processedUntil' => $end,
            'targetEnd' => $state['endTs'], 'chunks' => $state['chunks'],
            'samples' => $state['samples'], 'skipped' => $state['skipped'],
            'wallboxNormalization' => ['installation' => $wallboxEpoch, 'counts' => $newPairedSamples],
            'sourceSamples' => $state['sourceSamples'],
            'overlapsDiscarded' => $state['overlapsDiscarded'],
            'additionalSourceSamples' => $state['additionalSourceSamples'],
            'quality' => $quality,
            'bins' => $profiles,
            'note' => 'Pro Messgroesse und Stunde eine Variable; unplausible Aggregate werden vor Profilbildung geprueft oder verworfen. Die Rohdaten bleiben unveraendert. Noch kein kausales Wetter-/Waermepumpenmodell.'
        ];
        // An entire compressed model eventually outgrew the Symcon module buffer
        // at ~82%. Write each statistical role to its own persistent attribute,
        // with A/B banks and a checksum manifest committed LAST. The previously
        // completed checkpoint remains valid if writing a new chunk fails.
        try {
            $this->persistAnalysisState($state);
            // Avoid hidden growth of three redundant monolithic buffers.
            $this->SetBuffer('State', '');
            $this->SetBuffer('Profile', '');
            $this->SetBuffer('ForecastModel', '');
            // The old single-variable checkpoint is only cleared after the new
            // durable copy has been re-read and verified.
            if ((string)$this->GetValue('ArchiveCheckpoint') !== '') {
                $this->SetValue('ArchiveCheckpoint', '');
            }
            $this->writeProgress($state);
        } catch (Throwable $e) {
            return $this->failure('archive_checkpoint_write_failed', ['message'=>$e->getMessage(),
                'hint'=>'Letzter bestaetigter Abschnitt bleibt erhalten. Archiv-Fortschritt pruefen.']);
        }
        $summary = [
            'status' => $report['status'], 'processedUntil' => $end,
            'targetEnd' => $state['endTs'], 'samples' => $state['samples'],
            'chunks' => $state['chunks'], 'wallboxNormalization' => ['installation' => $wallboxEpoch, 'counts' => $newPairedSamples],
            'sourceSamples' => $state['sourceSamples'],
            'overlapsDiscarded' => $state['overlapsDiscarded'],
            'additionalSourceSamples' => $state['additionalSourceSamples'],
            'quality' => $quality
        ];
        $this->SetValue('AnalysisSummary', $this->json($summary));
        $this->SetValue('AnalysisStatus', $report['status']);
        return $this->json($summary);
    }

    /** Rebuild UI profile on service restart, without touching archive records. */
    private function profileFromState(array $state): array
    {
        $bins = [];
        foreach (($state['bins'] ?? []) as $role => $entries) {
            if (!is_array($entries)) { continue; }
            foreach ($entries as $key => $stat) {
                $n = (int)($stat['n'] ?? 0);
                if ($n < 1) { continue; }
                $mean = (float)($stat['sum'] ?? 0.0) / $n;
                $spread = max(0.0, (float)($stat['sumSquares'] ?? 0.0) / $n - $mean * $mean);
                $bins[$role][$key] = ['samples'=>$n, 'mean'=>round($mean, 3),
                    'stddev'=>round(sqrt($spread), 3)];
            }
        }
        return [
            'schemaVersion'=>1,
            'status'=>(int)($state['nextTs'] ?? 0) >= (int)($state['endTs'] ?? PHP_INT_MAX)
                ? 'completed' : 'partial',
            'rangeStart'=>$state['startTs'] ?? null,
            'processedUntil'=>$state['nextTs'] ?? null,
            'targetEnd'=>$state['endTs'] ?? null,
            'chunks'=>$state['chunks'] ?? 0,
            'samples'=>$state['samples'] ?? [], 'skipped'=>$state['skipped'] ?? [],
            'quality'=>$state['quality'] ?? [],
            'wallboxNormalization'=>['installation'=>$state['wallboxInstallation'] ?? null, 'counts'=>$state['pairedSamples'] ?? []],
            'bins'=>$bins,
            'note'=>'Aus dem persistenten Analyse-Zwischenstand rekonstruiert (kein Archivzugriff).'
        ];
    }

    /** Decode compressed buffers and older v0.3.2 JSON snapshots. */
    private function readArchiveBuffer(string $name): ?array
    {
        return SEMArchiveStateCodec::decode($this->GetBuffer($name));
    }

    /**
     * Small archived scalar values show progress and its history. The complete
     * statistics always travel in the sharded A/B checkpoint, not in the archive.
     */
    private function enableProgressArchiveLogging(): void
    {
        $archive = $this->archive();
        if ($archive <= 0 || !function_exists('AC_SetLoggingStatus')) { return; }
        foreach (['ArchiveProgressTs', 'ArchiveProgressPercent', 'ArchiveProgressChunks', 'ThermalProgressTs', 'ThermalProgressPercent', 'HeatCycleProgressTs', 'HeatCycleProgressPercent'] as $ident) {
            try {
                $id = $this->GetIDForIdent($ident);
                if ($id > 0 && !AC_GetLoggingStatus($archive, $id)) {
                    AC_SetLoggingStatus($archive, $id, true);
                }
            } catch (Throwable $e) {
                if (method_exists($this, 'SendDebug')) {
                    $this->SendDebug('Archiv-Fortschritt Logging', $ident . ': ' . $e->getMessage(), 0);
                }
            }
        }
    }

    private function writeProgress(array $state): void
    {
        $start = (int)$state['startTs'];
        $end = (int)$state['endTs'];
        $next = (int)$state['nextTs'];
        $pct = $end > $start ? round(100.0 * max(0.0, min(1.0, ($next - $start) / ($end - $start))), 2) : 0.0;
        $this->SetValue('ArchiveProgressTs', $next);
        $this->SetValue('ArchiveProgressPercent', $pct);
        $this->SetValue('ArchiveProgressChunks', (int)$state['chunks']);
    }

    /** Safely commit a complete checkpoint in independent persistent attributes. */
    private function persistAnalysisState(array $state): void
    {
        $parts = SEMArchiveShardState::split($state);
        $oldText = $this->ReadAttributeString('AnalysisShardManifest');
        $old = $oldText !== '' ? json_decode($oldText, true) : null;
        if ($oldText !== '' && !is_array($old)) {
            throw new RuntimeException('Checkpoint-Manifest ungueltig; bisherige Daten werden nicht ueberschrieben.');
        }
        $lastBank = (string)($old['active']['bank'] ?? 'B');
        $newBank = $lastBank === 'A' ? 'B' : 'A';
        $hashes = [];
        foreach ($parts as $name => $wire) {
            $attribute = 'AnalysisShard' . $newBank . '_' . $name;
            $this->WriteAttributeString($attribute, $wire);
            if ($this->ReadAttributeString($attribute) !== $wire) {
                throw new RuntimeException('Unvollstaendig gespeicherter Teilcheckpoint: ' . $name);
            }
            $hashes[$name] = hash('sha256', $wire);
        }
        $record = [
            'bank'=>$newBank, 'hashes'=>$hashes,
            'nextTs'=>(int)$state['nextTs'], 'chunks'=>(int)$state['chunks'],
            'fingerprint'=>(string)$state['fingerprint']
        ];
        // On upgrades from 0.3.3 no old bank exists; its original checkpoint
        // remains available until the first new manifest has been verified.
        $manifest = ['version'=>1, 'active'=>$record,
            'previous'=>is_array($old['active'] ?? null) ? $old['active'] : null];
        $newText = $this->json($manifest);
        if ($oldText !== '') {
            $this->WriteAttributeString('AnalysisShardManifestBackup', $oldText);
            if ($this->ReadAttributeString('AnalysisShardManifestBackup') !== $oldText) {
                throw new RuntimeException('Manifest-Backup konnte nicht geschrieben werden.');
            }
        }
        $this->WriteAttributeString('AnalysisShardManifest', $newText);
        if ($this->ReadAttributeString('AnalysisShardManifest') !== $newText) {
            throw new RuntimeException('Checkpoint-Manifest konnte nicht geschrieben werden.');
        }
        $restored = $this->readShardedAnalysisState();
        if (!is_array($restored) || (int)$restored['nextTs'] !== (int)$state['nextTs']
            || (int)$restored['chunks'] !== (int)$state['chunks']
            || $restored['fingerprint'] !== $state['fingerprint']) {
            throw new RuntimeException('Verifikation des persistenten Checkpoints fehlgeschlagen.');
        }
    }

    /** @return array<string,mixed>|null */
    private function readShardedAnalysisState(): ?array
    {
        $raw = $this->ReadAttributeString('AnalysisShardManifest');
        if ($raw === '') { return null; }
        $manifest = json_decode($raw, true);
        if (!is_array($manifest)) {
            $oldRaw = $this->ReadAttributeString('AnalysisShardManifestBackup');
            $manifest = $oldRaw !== '' ? json_decode($oldRaw, true) : null;
            if (!is_array($manifest)) {
                throw new RuntimeException('Checkpoint-Manifest und Sicherung nicht lesbar.');
            }
        }
        $errors = [];
        foreach ([$manifest['active'] ?? null, $manifest['previous'] ?? null] as $entry) {
            if (!is_array($entry)) { continue; }
            try {
                $bank = $entry['bank'] ?? '';
                $hashes = $entry['hashes'] ?? null;
                if (!in_array($bank, ['A','B'], true) || !is_array($hashes)) {
                    throw new RuntimeException('ungueltiges Checkpointregister');
                }
                $parts = [];
                foreach (SEMArchiveShardState::names() as $name) {
                    $text = $this->ReadAttributeString('AnalysisShard' . $bank . '_' . $name);
                    if ($text === '' || !hash_equals((string)($hashes[$name] ?? ''), hash('sha256',$text))) {
                        throw new RuntimeException('Teilcheckpoint fehlt oder Pruefsumme ungueltig: ' . $name);
                    }
                    $parts[$name] = $text;
                }
                $state = SEMArchiveShardState::join($parts);
                if ((int)$state['nextTs'] !== (int)($entry['nextTs'] ?? -1)
                    || (int)$state['chunks'] !== (int)($entry['chunks'] ?? -1)
                    || (string)$state['fingerprint'] !== (string)($entry['fingerprint'] ?? '')) {
                    throw new RuntimeException('Checkpoint-Metadaten widersprechen sich.');
                }
                return $state;
            } catch (Throwable $e) { $errors[] = $e->getMessage(); }
        }
        throw new RuntimeException('Weder aktueller noch vorheriger Checkpoint ist lesbar: '
            . implode('; ', $errors));
    }

    /**
     * Prefer verified sharded attributes. On first update, decode the 0.3.3
     * string-variable checkpoint and migrate it WITHOUT resetting progress.
     * A missing model cannot be rebuilt from a bare percentage/timestamp.
     */
    private function loadAnalysisState(): ?array
    {
        $shards = $this->readShardedAnalysisState();
        if ($shards !== null) { return $shards; }
        $checkpoint = '';
        if (method_exists($this, 'GetValue')) {
            try { $checkpoint = (string)$this->GetValue('ArchiveCheckpoint'); }
            catch (Throwable $ignored) { $checkpoint = ''; }
        }
        $lastProblem = null;
        if ($checkpoint !== '') {
            try {
                $state = SEMArchiveStateCodec::decode($checkpoint);
                if (is_array($state) && isset($state['startTs'], $state['nextTs'], $state['endTs'])) {
                    return $state;
                }
                $lastProblem = 'Persistenter Zwischenstand ohne Zeitinformationen.';
            } catch (Throwable $e) { $lastProblem = $e->getMessage(); }
        }
        $buffer = $this->GetBuffer('State');
        if ($buffer !== '') {
            try {
                $state = SEMArchiveStateCodec::decode($buffer);
                if (is_array($state) && isset($state['startTs'], $state['nextTs'], $state['endTs'])) {
                    return $state;
                }
                $lastProblem = 'Alter Zwischenstand ohne Zeitinformationen.';
            } catch (Throwable $e) { $lastProblem = $e->getMessage(); }
        }
        if ($lastProblem !== null) {
            throw new RuntimeException('Vorhandener Analysezustand nicht lesbar: ' . $lastProblem);
        }
        if (method_exists($this, 'GetValue')) {
            try {
                $summary = json_decode((string)$this->GetValue('AnalysisSummary'), true);
                if (is_array($summary) && (int)($summary['chunks'] ?? 0) > 0) {
                    throw new RuntimeException('Analysefortschritt vorhanden, aber das zugehoerige Lernmodell fehlt. '
                        . 'Nur Prozent/Datum aus dem Archiv reicht nicht zum Fortsetzen. Bitte nicht unbeabsichtigt zuruecksetzen.');
                }
            } catch (RuntimeException $e) { throw $e; }
            catch (Throwable $ignored) { /* Fresh instance. */ }
        }
        return null;
    }

    /** Storage and recorded progress health without bulk archive queries. */
    public function GetArchiveStorageDiagnostics(): string
    {
        $checkpoint = '';
        if (method_exists($this, 'GetValue')) {
            try { $checkpoint = (string)$this->GetValue('ArchiveCheckpoint'); }
            catch (Throwable $ignored) { $checkpoint = ''; }
        }
        $sizes = [];
        foreach (['State', 'Profile', 'ForecastModel'] as $name) {
            $data = $this->GetBuffer($name);
            $sizes[$name] = ['bytes'=>strlen($data),
                'compressed'=>SEMArchiveStateCodec::isCompressed($data)];
        }
        $manifest = json_decode($this->ReadAttributeString('AnalysisShardManifest'), true);
        $bank = (string)($manifest['active']['bank'] ?? '');
        $partSizes = [];
        $total = 0;
        if (in_array($bank, ['A','B'], true)) {
            foreach (SEMArchiveShardState::names() as $part) {
                $bytes = strlen($this->ReadAttributeString('AnalysisShard' . $bank . '_' . $part));
                $partSizes[$part] = $bytes;
                $total += $bytes;
            }
        }
        $stateStatus = 'not_started';
        $progress = null;
        try {
            $state = $this->loadAnalysisState();
            if (is_array($state)) {
                $stateStatus = 'ok';
                $start = (int)$state['startTs'];
                $end = (int)$state['endTs'];
                $progress = ['startTs'=>$start,'processedUntil'=>(int)$state['nextTs'],
                    'targetEnd'=>$end,'chunks'=>(int)($state['chunks'] ?? 0),
                    'percent'=>$end>$start ? round(100.0 * max(0.0,
                        min(1.0, ((int)$state['nextTs']-$start)/($end-$start))), 2) : null];
            }
        } catch (Throwable $e) { $stateStatus='error: ' . $e->getMessage(); }
        $logging = [];
        $archive = $this->archive();
        foreach (['ArchiveProgressTs','ArchiveProgressPercent','ArchiveProgressChunks'] as $ident) {
            $value = null;
            $enabled = false;
            try {
                $value = $this->GetValue($ident);
                $id = $this->GetIDForIdent($ident);
                if ($archive > 0) { $enabled = AC_GetLoggingStatus($archive, $id); }
                $latest = null;
                if ($enabled && function_exists('AC_GetLoggedValues')) {
                    $rows = AC_GetLoggedValues($archive, $id, 0, 0, 1);
                    if (is_array($rows) && isset($rows[0]['TimeStamp'], $rows[0]['Value'])) {
                        $latest = ['recordedAt'=>(int)$rows[0]['TimeStamp'],
                            'value'=>$rows[0]['Value']];
                    }
                }
            } catch (Throwable $ignored) { $latest = null; /* Not yet installed */ }
            $logging[$ident] = ['value'=>$value,'archived'=>$enabled,'lastArchiveEntry'=>$latest];
        }
        return $this->json(['status'=>$stateStatus,
            'storageMode'=>$bank !== '' ? 'sharded_persistent_attributes' : 'legacy_checkpoint_before_migration',
            'legacyCheckpointBytes'=>strlen($checkpoint),
            'checkpointPersisted'=>($bank !== '' || $checkpoint !== ''),
            'checkpointPartsBytes'=>$partSizes, 'checkpointTotalBytes'=>$total,
            'buffers'=>$sizes, 'progress'=>$progress, 'archivedProgress'=>$logging,
            'note'=>'v0.3.4: Prozent/Zeitstempel/Zahl der Schritte werden als kleine Zahlenwerte archiviert. '
                . 'Die Statistik wird in vielen geprueften persistenten A/B-Attributen gespeichert; '
                . 'bei Update wird ein bestehender 0.3.3-Zwischenstand automatisch uebernommen.']);
    }

    private function archive(): int
    {
        $configured=$this->ReadPropertyInteger('ArchiveInstance');
        if ($configured>0 && IPS_InstanceExists($configured)) { return $configured; }
        $ids=IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE);
        return count($ids)>0 ? (int)$ids[0] : 0;
    }

    private function failure(string $reason, array $context=[]): string
    {
        $data=['status'=>'unavailable','reason'=>$reason]+$context;
        $this->SetValue('AnalysisStatus',$reason);
        return $this->json($data);
    }

    private function json(array $data): string
    {
        return json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
}
