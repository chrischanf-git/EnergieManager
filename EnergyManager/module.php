<?php

declare(strict_types=1);

/**
 * Symcon EnergyManager 0.1.1 for IP-Symcon 9.1.
 * Read-only planning module. No RequestAction / SetValue of foreign variables.
 */
class EnergyManager extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('PVWetterInstance', 0);
        $this->RegisterPropertyInteger('SmartChargeInstance', 0);
        $this->RegisterPropertyInteger('PVForecastVariable', 0);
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
        $this->RegisterPropertyInteger('WallboxPowerVariable', 0);
        $this->RegisterPropertyFloat('HousePowerScale', 1.0);
        $this->RegisterPropertyInteger('HouseMeasurementMode', 0);
        $this->RegisterPropertyBoolean('NoStationaryStorage', false);
        $this->RegisterPropertyFloat('PvPowerScale', 1.0);
        $this->RegisterPropertyInteger('HeatingPowerW', 2000);
        $this->RegisterPropertyFloat('HotWaterTargetC', 50.0);
        $this->RegisterPropertyInteger('HistoryDays', 21);
        $this->RegisterPropertyInteger('FallbackHouseW', -1);
        $this->RegisterPropertyInteger('SafetyMarginW', 300);
        $this->RegisterPropertyFloat('BatteryCapacityKWh', 0.0);
        $this->RegisterPropertyFloat('BatteryTargetSoc', 80.0);
        $this->RegisterPropertyInteger('BatteryMaxChargeW', 0);
        $this->RegisterPropertyBoolean('BatteryPlanningEnabled', false);
        $this->RegisterPropertyString('AllowedConsumers', 'smartcharge-main');
        $this->RegisterPropertyInteger('UpdateMinutes', 15);
        $this->RegisterPropertyInteger('ForecastHours', 24);
        $this->RegisterTimer('RecalculateTimer', 0, 'SEM_Recalculate($_IPS["TARGET"]);');
        $this->RegisterVariableString('ForecastStatus', 'Prognosestatus', '', 10);
        $this->RegisterVariableString('ForecastDiagnostic', 'Prognosediagnose (JSON)', '', 20);
        $this->RegisterVariableString('ForecastSnapshot', 'Stundenprognose (JSON)', '', 30);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('RecalculateTimer', max(5, min(60, $this->ReadPropertyInteger('UpdateMinutes'))) * 60000);
        // No synchronous archive scan from ApplyChanges: first calculation is explicit or on timer.
    }

    public function GetConfigurationForm(): string
    {
        $elements = [
            ['type' => 'Label', 'caption' => 'Version 0.1: Nur lesende Prognose und Diagnose; keine Steuerung.'],
            ['type' => 'ExpansionPanel', 'caption' => 'Vorhandene Module', 'items' => [
                ['type' => 'SelectInstance', 'name' => 'PVWetterInstance', 'caption' => 'PVWetter-Instanz'],
                ['type' => 'SelectInstance', 'name' => 'SmartChargeInstance', 'caption' => 'SmartCharge-Instanz (nur Referenz)']
            ]],
            ['type' => 'ExpansionPanel', 'caption' => 'Mess- und Prognosevariablen', 'items' => [
                ['type' => 'SelectVariable', 'name' => 'PVForecastVariable', 'caption' => 'PVWetter: DWD_PV_LEISTUNG_24H_JSON', 'validVariableTypes' => [3]],
                ['type' => 'SelectVariable', 'name' => 'PVValidVariable', 'caption' => 'PVWetter: DWD_PV_LEISTUNG_24H_VALID', 'validVariableTypes' => [0]],
                ['type' => 'SelectVariable', 'name' => 'HousePowerVariable', 'caption' => 'Hausverbrauch (W)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'OutsideTemperatureVariable', 'caption' => 'Außentemperatur (°C)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'WeatherForecastVariable', 'caption' => 'Wetter-Stundenwerte (JSON, optional)', 'validVariableTypes' => [3]],
                ['type' => 'SelectVariable', 'name' => 'HotWaterTemperatureVariable', 'caption' => 'Warmwassertemperatur (°C)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'HotWaterTargetVariable', 'caption' => 'Warmwasser-Solltemperatur (°C)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'FlowTemperatureVariable', 'caption' => 'Heizungs-Vorlauftemperatur (°C)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'ReturnTemperatureVariable', 'caption' => 'Heizungs-Rücklauftemperatur (°C)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'HeatPumpRunVariable', 'caption' => 'Verdichter läuft (Boolean)', 'validVariableTypes' => [0]],
                ['type' => 'SelectVariable', 'name' => 'BatterySocVariable', 'caption' => 'Hausspeicher SoC (%)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'BatteryPowerVariable', 'caption' => 'Hausspeicher Leistung (nur Diagnose)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'GridPowerVariable', 'caption' => 'Netzleistung (nur Diagnose)', 'validVariableTypes' => [1, 2]],
                ['type' => 'SelectVariable', 'name' => 'WallboxPowerVariable', 'caption' => 'Wallbox Leistung (nur Diagnose)', 'validVariableTypes' => [1, 2]]
            ]],
            ['type' => 'ExpansionPanel', 'caption' => 'Prognose und Speicher', 'items' => [
                ['type' => 'NumberSpinner', 'name' => 'PvPowerScale', 'caption' => 'PV-JSON Leistungsfaktor (normal: 1)', 'digits' => 3],
                ['type' => 'Select', 'name' => 'HouseMeasurementMode', 'caption' => 'Messpunkt-Abgrenzung Hausverbrauch (Pflicht)', 'options' => [
                    ['caption' => 'Ungeprüft (kein Budget)', 'value' => 0],
                    ['caption' => 'Hauswert enthält KEINE Wallbox / andere flexible Lasten / Speicherladung', 'value' => 1],
                    ['caption' => 'Hauswert enthält Wallbox (aber KEINE Speicherladung): Wallboxmessung aus Archiv abziehen', 'value' => 2]
                ]],
                ['type' => 'CheckBox', 'name' => 'NoStationaryStorage', 'caption' => 'Bestätigt: KEIN stationärer Batteriespeicher vorhanden'],
                ['type' => 'NumberSpinner', 'name' => 'HousePowerScale', 'caption' => 'Hausleistung zu W (kW: 1000)', 'digits' => 3],
                ['type' => 'NumberSpinner', 'name' => 'HistoryDays', 'caption' => 'Archivtage (Stundenaggregate)', 'minimum' => 2, 'maximum' => 90],
                ['type' => 'NumberSpinner', 'name' => 'FallbackHouseW', 'caption' => 'Haus-Grundlast ohne Archiv (W; -1 = aus)', 'minimum' => -1],
                ['type' => 'NumberSpinner', 'name' => 'HeatingPowerW', 'caption' => 'Geschätzte Wärmepumpe bei Lauf (W)', 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'HotWaterTargetC', 'caption' => 'WW-Sollwert Ersatz (°C)', 'digits' => 1],
                ['type' => 'NumberSpinner', 'name' => 'SafetyMarginW', 'caption' => 'Planungspuffer (W)', 'minimum' => 0],
                ['type' => 'CheckBox', 'name' => 'BatteryPlanningEnabled', 'caption' => 'Geschätzte PV-Prioritätsladung für Speicher aktivieren'],
                ['type' => 'NumberSpinner', 'name' => 'BatteryCapacityKWh', 'caption' => 'Nutzbare Speichergröße (kWh)', 'digits' => 2, 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'BatteryTargetSoc', 'caption' => 'Speicher-Soll (%)', 'digits' => 1, 'minimum' => 0, 'maximum' => 100],
                ['type' => 'NumberSpinner', 'name' => 'BatteryMaxChargeW', 'caption' => 'Geschätzte maximale Ladeleistung (W)', 'minimum' => 0],
                ['type' => 'NumberSpinner', 'name' => 'UpdateMinutes', 'caption' => 'Neuberechnung (Minuten)', 'minimum' => 5, 'maximum' => 60],
                ['type' => 'NumberSpinner', 'name' => 'ForecastHours', 'caption' => 'Prognosezeitraum (Stunden)', 'minimum' => 1, 'maximum' => 24],
                ['type' => 'ValidationTextBox', 'name' => 'AllowedConsumers', 'caption' => 'Registrierte Verbraucherkennungen (Komma-getrennt)']
            ]]
        ];
        $actions = [
            ['type' => 'Button', 'caption' => 'Quellenvorschläge anzeigen (ohne Änderungen)', 'onClick' => 'echo SEM_Discover($id);'],
            ['type' => 'Button', 'caption' => 'Gefundene Standardquellen JETZT übernehmen (Bestätigung)', 'onClick' => 'echo SEM_AdoptSuggestions($id);'],
            ['type' => 'Button', 'caption' => 'Prognose jetzt neu berechnen', 'onClick' => 'echo SEM_Recalculate($id);'],
            ['type' => 'Button', 'caption' => 'Diagnose anzeigen', 'onClick' => 'echo SEM_GetDiagnostics($id);']
        ];
        return json_encode(['elements' => $elements, 'actions' => $actions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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

    /** Scheduled/heavy operation; never called by GetForecast. */
    public function Recalculate(): string
    {
        $started = time();
        try {
            [$snapshot, $diag] = $this->buildForecast($started);
            $payload = $this->json($snapshot);
            $this->SetBuffer('Snapshot', $payload);
            $this->SetBuffer('Diagnostics', $this->json($diag));
            $this->SetValue('ForecastSnapshot', $payload);
            $this->SetValue('ForecastDiagnostic', $this->json($diag));
            $this->SetValue('ForecastStatus', (string) $snapshot['status']);
            return $this->json(['status' => $snapshot['status'], 'slots' => count($snapshot['slots']), 'issues' => $snapshot['issues']]);
        } catch (Throwable $e) {
            $diag = ['status' => 'error', 'message' => $e->getMessage(), 'at' => time()];
            $this->SetBuffer('Diagnostics', $this->json($diag));
            // Never serve old cache after a failed new build.
            $this->SetBuffer('Snapshot', '');
            $this->SetValue('ForecastStatus', 'error');
            $this->SetValue('ForecastDiagnostic', $this->json($diag));
            $this->SetValue('ForecastSnapshot', $this->json($this->unavailable('smartcharge-main', 'calculation_failed')));
            return $this->json($diag);
        }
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
        $pvSlots = is_array($pv) ? $this->extractPvSlots($pv) : [];
        if ($pvSlots === []) {
            $issues[] = 'pv_forecast_missing_or_unrecognized';
        }
        $sources[] = $this->sourceInfo('pv', $pvID, $pvSlots !== [] && !in_array('pv_forecast_invalid', $issues, true));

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
        $hotWaterHistory = $this->temperatureHourlyHistory($this->ReadPropertyInteger('HotWaterTemperatureVariable'), $now);
        $flowHistory = $this->temperatureHourlyHistory($this->ReadPropertyInteger('FlowTemperatureVariable'), $now);
        $outsideNow = $this->numberValue($this->ReadPropertyInteger('OutsideTemperatureVariable'));
        $hotWaterNow = $this->numberValue($this->ReadPropertyInteger('HotWaterTemperatureVariable'));
        $hotWaterTarget = $this->numberValue($this->ReadPropertyInteger('HotWaterTargetVariable')) ?? $this->ReadPropertyFloat('HotWaterTargetC');
        $heatPumpRunning = $this->booleanValue($this->ReadPropertyInteger('HeatPumpRunVariable'));
        $batterySoc = $this->numberValue($this->ReadPropertyInteger('BatterySocVariable'));
        $storageEnabled = $this->ReadPropertyBoolean('BatteryPlanningEnabled');
        $capacity = $this->ReadPropertyFloat('BatteryCapacityKWh');
        $maxBatteryW = $this->ReadPropertyInteger('BatteryMaxChargeW');
        $storageConfigured = $storageEnabled && $batterySoc !== null && $capacity > 0 && $maxBatteryW > 0;
        if ($storageEnabled && !$storageConfigured) {
            $issues[] = 'storage_configuration_incomplete';
        }
        $noStorage = $this->ReadPropertyBoolean('NoStationaryStorage');
        if (!$storageEnabled && !$noStorage) { $issues[] = 'storage_not_modeled'; }
        if ($storageEnabled && $noStorage) { $issues[] = 'storage_configuration_conflict'; }
        $storageNeedWh = $storageConfigured ? max(0.0, ($this->ReadPropertyFloat('BatteryTargetSoc') - $batterySoc) / 100.0 * $capacity * 1000.0) : 0.0;
        $sources[] = $this->sourceInfo('storage', $this->ReadPropertyInteger('BatterySocVariable'), $storageConfigured);
        $sources[] = ['role' => 'other_flexible', 'updatedAt' => $now, 'status' => 'degraded'];

        $horizonEnd = $now + max(1, min(24, $this->ReadPropertyInteger('ForecastHours'))) * 3600;
        $slots = [];
        $storageUnknownAfterGap = false;
        $usable = 0;
        $invalid = 0;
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
            if ($pvW === null || in_array('pv_forecast_invalid', $issues, true) || in_array('pv_source_stale', $issues, true)) {
                $intervalIssues[] = 'pv_interval_missing';
                $pvW = null;
            }
            $temp = $this->lookupTemperature($weatherSlots, $start, $end) ?? $outsideNow;
            $house = $this->estimateHouse($history, $start, $houseCurrent, $temp, $outdoorHistory, $hotWaterNow, $hotWaterHistory, $flowHistory);
            if ($house['value'] === null) {
                $intervalIssues[] = 'house_forecast_missing';
            } elseif (!str_starts_with($house['source'], 'archive')) {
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
            if ($storageConfigured && ($pvW === null || $houseW === null)) {
                $storageUnknownAfterGap = true;
            }
            if ($storageUnknownAfterGap) {
                $intervalIssues[] = 'storage_future_state_unknown_after_gap';
            }
            $needAtStart = round($storageNeedWh, 3);
            $storageW = 0.0;
            if ($pvW !== null && $houseW !== null && $storageConfigured && $storageNeedWh > 0) {
                $preStorageSurplusW = max(0.0, $pvW - $houseW - $safety);
                $storageW = min((float) $maxBatteryW, $preStorageSurplusW, $storageNeedWh * 3600.0 / $seconds);
                $storageNeedWh = max(0, $storageNeedWh - $storageW * $seconds / 3600.0);
            }
            $valid = $pvW !== null && $houseW !== null && !in_array('pv_forecast_invalid', $issues, true)
                && $houseMode > 0 && !in_array('wallbox_separation_missing', $issues, true) && !in_array('pv_source_stale', $issues, true)
                && !($storageEnabled && !$storageConfigured) && !($storageEnabled && $noStorage)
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
                'pvW' => $pvW, 'houseW' => $houseW,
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
        $diag = [
            'status' => $snapshot['status'], 'builtAt' => $now, 'issues' => $snapshot['issues'],
            'sourceIds' => ['pv' => $pvID, 'pvValid' => $validID, 'house' => $houseId, 'weather' => $weatherID],
            'historicalHouseHourlySamples' => count($history), 'houseMeasurementMode' => $houseMode, 'parsedPvSlots' => count($pvSlots),
            'pvJsonTopLevelKeys' => is_array($pv) ? array_slice(array_keys($pv), 0, 30) : [],
            'pvJsonFirstSlotKeys' => is_array($pv) && isset($this->findSlotList($pv)[0]) && is_array($this->findSlotList($pv)[0]) ? array_slice(array_keys($this->findSlotList($pv)[0]), 0, 30) : [],
            'parsedWeatherSlots' => count($weatherSlots), 'measuredOutsideC' => $outsideNow,
            'hotWaterC' => $hotWaterNow, 'hotWaterTargetC' => $hotWaterTarget,
            'heatPumpRunning' => $heatPumpRunning, 'heatPumpAssumedW' => $this->ReadPropertyInteger('HeatingPowerW'),
            'note' => 'Archivstunden werden optional nach Wetter-/WW-/Vorlauftemperatur gewichtet; WP mit ca. 2000 W nur diagnostisch. Kein doppelter Wärmepumpenaufschlag.',
            'weatherTrainingSamples' => count($outdoorHistory), 'hotWaterTrainingSamples' => count($hotWaterHistory), 'flowTrainingSamples' => count($flowHistory),
            'flowC' => $this->numberValue($this->ReadPropertyInteger('FlowTemperatureVariable')),
            'returnC' => $this->numberValue($this->ReadPropertyInteger('ReturnTemperatureVariable')),
            'batterySoc' => $batterySoc, 'batteryPlanningEnabled' => $storageEnabled, 'noStationaryStorageConfirmed' => $noStorage,
            'gridW' => $this->numberValue($this->ReadPropertyInteger('GridPowerVariable')),
            'wallboxW' => $this->numberValue($this->ReadPropertyInteger('WallboxPowerVariable')),
            'storagePowerW' => $this->numberValue($this->ReadPropertyInteger('BatteryPowerVariable'))
        ];
        return [$snapshot, $diag];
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

    private function temperatureHourlyHistory(int $varId, int $now): array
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
                $out[$ts] = (float) $value;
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
                $nowFlow = $this->numberValue($this->ReadPropertyInteger('FlowTemperatureVariable'));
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
            if (!is_array($entry)) { continue; }
            [$start, $end] = $this->slotTime($entry);
            if ($start <= 0 || $end <= $start) { continue; }
            $power = $this->firstNumber($entry, ['pvW', 'powerW', 'meanW', 'averageW', 'forecastW', 'power_w', 'pvPowerW', 'leistungW', 'valueW']);
            if ($power === null) {
                $energy = $this->firstNumber($entry, ['energyWh', 'yieldWh', 'ertragWh']);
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
        $list = $this->findSlotList($data);
        $out = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) { continue; }
            [$start, $end] = $this->slotTime($entry);
            $temperature = $this->firstNumber($entry, ['tempC', 'temperatureC', 'temperature', 't2m', 'temp', 'temp_c']);
            if ($start > 0 && $end > $start && $temperature !== null) {
                $out[] = ['start' => $start, 'end' => $end, 'temp' => $temperature];
            }
        }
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
        $start = $this->firstTime($item, ['startTs', 'start', 'from', 'startTime', 'time', 'timestamp', 'ts', 'validFrom']);
        $end = $this->firstTime($item, ['endTs', 'end', 'to', 'endTime', 'validUntil']);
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
        // Suggestions for numeric sources are deliberately NOT auto-adopted: power scope / sign may differ.
        $keywords = [
            'HousePowerVariable' => ['hausverbrauch', 'house consumption', 'hausleistung'],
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
