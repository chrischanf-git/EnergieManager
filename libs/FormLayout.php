<?php

declare(strict_types=1);

/**
 * Presentation-only organization of the existing Symcon forms.
 * Does not create, rename, delete, or change any property or archive state.
 */
final class SEMFormLayout
{
    private static function panel(string $caption, array $items, bool $expanded = false): array
    {
        return ['type'=>'ExpansionPanel', 'caption'=>$caption, 'expanded'=>$expanded, 'items'=>$items];
    }

    /** Keep one, authoritative form field per property; place pairs together. */
    public static function analyzer(array $elements, array $actions, array $progress): array
    {
        $byName = [];
        foreach ($elements as $item) {
            if (isset($item['name']) && is_string($item['name'])) {
                $byName[$item['name']] = $item;
            }
        }
        $use = static function (array $names) use ($byName): array {
            $items = [];
            foreach ($names as $name) {
                if (isset($byName[$name])) { $items[] = $byName[$name]; }
            }
            return $items;
        };
        $pairs = static function (array $roles) use ($byName): array {
            $items = [];
            foreach ($roles as $role) {
                $row = [];
                foreach ([$role.'Variable', $role.'Scale'] as $name) {
                    if (isset($byName[$name])) {
                        $node = $byName[$name];
                        // Compact without losing the underlying field semantics.
                        if (str_ends_with($name,'Variable')) {
                            $node['caption'] = preg_replace('/ - bevorzugte Variable.*$/u', '', (string)$node['caption']);
                        } else {
                            $node['caption'] = 'Faktor';
                            $node['width'] = '120px';
                        }
                        $row[] = $node;
                    }
                }
                if ($row !== []) { $items[] = ['type'=>'RowLayout','items'=>$row]; }
            }
            return $items;
        };
        $label = static fn(string $text): array => ['type'=>'Label', 'caption'=>$text];
        $groups = [
            self::panel('01 · Archiv und automatische Analyse', array_merge([
                $label('Historische Hauptanalyse. Fortschritt und Startknopf stehen im Bereich „Analyse starten“ direkt nebeneinander.')
            ], $use(['ArchiveInstance','HistoryYears','ChunkDays','UpdateMinutes','AutoContinue','ContinuousLearning','LearningRefreshMinutes','LearningArchiveDelayMinutes','LearningMaxHoursPerStep','ArchiveProgressLogging'])), true),
            self::panel('02 · Elektrische Messwerte', array_merge([
                $label('Hausleistung = Gesamtverbrauch. Wallbox, Waschmaschine und Trockner nicht nochmals addieren. Variablen in W, Faktor normalerweise 1.')
            ], $pairs(['HousePower','GridPower','PvPower','WallboxPower','WasherPower','DryerPower']))),
            self::panel('03 · Wetter, Warmwasser und Heizkreis', array_merge([
                $label('Temperaturen möglichst bereits in °C zuordnen. Bei umgerechneten KNX-Rohwerten richtigen Faktor beachten.')
            ], $pairs(['OutsideC','HotWaterC','HotWaterTargetC','FlowC','ReturnC']))),
            self::panel('04 · Speicher: BYD und EcoFlow', array_merge([
                $label('Batteriesignale sind historische Messquellen, keine Steuerwerte. EcoFlow als eine zusammengefasste Gruppe.')
            ], $pairs(['BydSoc','BydPower','EcoSoc','EcoPower']))),
            self::panel('05 · Historische Ersatzquellen und Wallbox', array_merge([
                $label('Frühere IDs ergänzen, nicht addieren. Vor dem Wallbox-Einbau gelten Hausstunden ohne Wallbox. Nach dem Einbau nur mit echter Wallboxmessung bereinigen.')
            ], $use(['AdditionalArchivedSources','WallboxInstalledAt']))),
            self::panel('06 · Plausibilitätsfilter (Erweitert)', array_merge([
                $label('Archiv-Ausreißer prüfen. Bereits erlernte Profile bei geänderten Schwellen nur nach gezielter Prüfung neu analysieren.')
            ], $use(['EnableQualityFiltering','EnableRawCorrections','MaxRawChecksPerStep','MinRawCoveragePercent','PlausibilityOverrides']))),
            self::panel('07 · Heizungs- und Warmwasserkontext (Stunden)', array_merge([
                $label('Weiterhin benötigt: liefert die nach Außentemperatur und Tageszeit klassifizierten Heiz-/Ruhe-Stunden für den Wärmepumpen-Stundenausblick. Andere Aufgabe als die 5-Minuten-Zyklen. Keine zusätzliche Heizleistung auf die Hauslast rechnen.')
            ], $use(['ContinuousThermalLearning','ThermalRefreshMinutes','ThermalArchiveDelayMinutes','ThermalMaxHoursPerStep','AutoContinueThermal','ThermalChunkDays','ThermalUpdateMinutes']))),
            self::panel('08 · Heiz-/Warmwasserzyklen (5 Minuten)', array_merge([
                $label('Erkennt kurze Temperaturanstiege und zeitgleiche elektrische Mehrleistung. Betriebsstundenwert ist ein Zähler; die Temperatur-Nachlaufzeit ist keine Verdichterlaufzeit.')
            ], $use(['HeatPumpHoursVariable','HeatPumpHoursScale','HeatCycleHeatingRiseK','HeatCycleDhwRiseK','HeatCycleDhwHysteresisK','HeatCycleElectricRiseW','HeatCycleMaxCycleMinutes','HeatCycleSampleMaxAgeMinutes','HeatCycleChunkHours','HeatCycleRawCapPerStep','AutoContinueHeatCycles','HeatCycleUpdateMinutes']))),
            self::panel('09 · Waschmaschine und Trockner', array_merge([
                $label('Analysiert archivierte Leistungskurven und Programme; keine automatische Gerätesteuerung.')
            ], $use(['WasherStartW','DryerStartW','ApplianceStartHoldMinutes','ApplianceIdleMinutes','ApplianceMinCycleMinutes','ApplianceMinCycleEnergyWh','ApplianceMaxCycleMinutes','ApplianceSampleMaxAgeMinutes','ApplianceRawCapPerStep','ApplianceChunkHours','AutoContinueAppliances','ApplianceUpdateMinutes'])))
        ];
        $present=[];
        foreach ($groups as $g) { self::collectNames($g['items'], $present); }
        $missing=array_diff(array_keys($byName),array_keys($present));
        if ($missing !== []) {
            // Forward-compatible: never hide an input newly added in a later version.
            $groups[] = self::panel('Weitere Einstellungen', $use(array_values($missing)));
        }

        $index=[];
        foreach ($actions as $action) {
            if (preg_match('/\b(SEA_[A-Za-z0-9_]+)\(\$id\)/', (string)($action['onClick']??''), $m)) {
                $index[$m[1]]=$action;
            }
        }
        $get = static fn(string $fn): array => $index[$fn]??[];
        $stepSpec = [
            ['archive','Hauptarchiv','SEA_ProcessNext'],
            ['linked','Wetter-Verknüpfung','SEA_ProcessLinkedNext'],
            ['thermal','Heizungs-Stundenkontext','SEA_ProcessThermalNext'],
            ['heat','Heiz-/WW-Zyklen (5 Min.)','SEA_ProcessHeatCyclesNext'],
            ['appliances','Wasch-/Trocknerprogramme','SEA_ProcessApplianceNext']
        ];
        $startItems=[ $label('Der jeweilige Analyseschritt startet direkt am Fortschrittsbalken. Die bestehenden Archiv- und Lernmodelle bleiben beim Start erhalten.') ];
        foreach ($stepSpec as [$key,$title,$method]) {
            $pct=max(0.0,min(100.0,(float)($progress[$key]??0)));
            $button=$get($method);
            if (!$button) { continue; }
            $button['caption']='▶ Nächsten Abschnitt';
            $button['onClick']='echo '.$method.'($id); SEA_RefreshProgressBars($id);';
            $startItems[]=['type'=>'RowLayout','items'=>[
                ['type'=>'ProgressBar','name'=>'FormProgress_'.ucfirst($key),'caption'=>$title.' · '.number_format($pct,1,',','.').' %', 'minimum'=>0,'maximum'=>100,'current'=>$pct,'width'=>'65%'],
                $button
            ]];
        }
        $startItems[] = $get('SEA_RefreshLearning');
        $startItems[] = $get('SEA_RefreshThermalLearning');
        $actionList=[self::panel('Analyse starten · Fortschritt', $startItems, true)];
        $actionGroups=[
            'Ergebnisse und Lernmodell'=>['SEA_GetLearningRefreshStatus','SEA_GetThermalLearningRefreshStatus','SEA_GetProfile','SEA_GetForecastModel','SEA_GetLinkedProfile','SEA_GetThermalProfile','SEA_GetHeatCyclesProfile','SEA_GetHeatCycleStorageStatus','SEA_GetApplianceProfile'],
            'Datenquellen und Plausibilität'=>['SEA_CheckSources','SEA_GetWallboxBoundary','SEA_FindArchiveCandidates','SEA_FindArchiveAlternatives','SEA_GetQualityReport','SEA_GetArchiveStorageDiagnostics'],
            'Analyse gezielt zurücksetzen (Vorsicht)'=>['SEA_ResetLinkedAnalysis','SEA_ResetThermalAnalysis','SEA_ResetHeatCycles','SEA_ResetApplianceAnalysis','SEA_ResetAnalysis'],
            'Fehlerdiagnose'=>['SEA_GetDashboardTransportDiagnostics']
        ];
        foreach ($actionGroups as $caption=>$funcs) {
            $items=[];
            foreach ($funcs as $fn) {
                if (isset($index[$fn])) { $items[]=$index[$fn]; }
            }
            if ($items!==[]) { $actionList[]=self::panel($caption,$items); }
        }
        return ['elements'=>$groups,'actions'=>$actionList];
    }

    /** Retain all EnergyManager properties while moving detailed EcoFlow-only diagnostics out of the main path. */
    public static function manager(array $elements, array $actions): array
    {
        $panels=[];
        foreach ($elements as $item) {
            if (($item['type']??'')==='ExpansionPanel') { $panels[]=$item; }
        }
        $rename = [
            '01 · Verbundene Module', '02 · PV und Wetterdaten', '03 · Haus, Netz und Geräte',
            '04 · Wärmepumpe und Temperaturen', '05 · Speicher · BYD', '06 · Speicher · EcoFlow',
            '07 · Lernmodell', '08 · Prognose und SmartCharge', '09 · Wärmepumpen-Ausblick',
            '10 · Prognosequalität', '11 · Wasch- und Trocknerzeiten'
        ];
        $byTopic=[];
        foreach ($panels as $p) {
            $title=(string)$p['caption'];
            if (str_contains($title,'Vorhandene Module')){$byTopic['module']=$p;}
            elseif (str_contains($title,'PV-Erzeugung')){$byTopic['pv']=$p;}
            elseif (str_contains($title,'Elektrische Hausleistung')){$byTopic['house']=$p;}
            elseif (str_contains($title,'Wärmepumpe, Warmwasser')){$byTopic['heat']=$p;}
            elseif (str_contains($title,'Stationärer Batteriespeicher')){$byTopic['byd']=$p;}
            elseif (str_contains($title,'EcoFlow Stream')){$byTopic['eco']=$p;}
            elseif (str_contains($title,'Gelerntes Modell') || str_contains($title,'Lernmodell') || str_contains($title,'EnergyAnalyzer')){$byTopic['learning']=$p;}
            elseif (str_contains($title,'Prognose, Sicherheit')){$byTopic['forecast']=$p;}
            elseif (str_contains($title,'Wärmepumpen-Stundenausblick')){$byTopic['outlook']=$p;}
            elseif (str_contains($title,'Prognosequalität')){$byTopic['quality']=$p;}
            elseif (str_contains($title,'PV-Startzeitfenster')){$byTopic['wash']=$p;}
            else { $byTopic['other'.count($byTopic)]=$p; }
        }
        $ordered=[];
        $order=['module','pv','house','heat','byd','eco','learning','forecast','outlook','quality','wash'];
        foreach ($order as $i=>$key) {
            if (!isset($byTopic[$key])) { continue; }
            $p=$byTopic[$key];unset($byTopic[$key]);
            $p['caption']=$rename[$i];$p['expanded']=$i===0;
            if ($key==='eco') {
                $core=[];$diagnostics=[];
                foreach ($p['items'] as $item) {
                    $name=(string)($item['name']??'');
                    if ($name==='' || in_array($name,['EcoflowSocVariable','EcoflowPowerVariable','EcoflowBatteryChargeSignVariable','EcoflowAcPowerVariable','EcoflowCapacityKWh','EcoflowTargetSoc','EcoflowMaxChargeW','EcoflowPlanningEnabled'],true)) {
                        $core[]=$item;
                    } else { $diagnostics[]=$item; }
                }
                $p['items']=self::compactLabels($core);
                $ordered[]=$p;
                $ordered[]=self::panel('07 · EcoFlow Diagnose / Modbus (optional)', self::compactLabels($diagnostics));
                continue;
            }
            $p['items']=self::compactLabels($p['items']);
            $ordered[]=$p;
        }
        foreach ($byTopic as $p) { $ordered[]=$p; }
        $ordered=array_map(static function (array $p): array {
            if (str_contains($p['caption'],'Lernmodell')) {
                array_unshift($p['items'], ['type'=>'Label','caption'=>'Historisches Hausprofil und Quellenabdeckung. Bestehende Daten werden nicht zurückgesetzt.']);
            }
            return $p;
        }, $ordered);
        // Correct numbering even after splitting the EcoFlow diagnosis.
        foreach ($ordered as $i=>&$p) {
            $p['caption']=sprintf('%02d', $i+1).preg_replace('/^\d{2}/', '', $p['caption']);
        } unset($p);
        $actionsGrouped=[self::panel('Schnellaktionen', array_values(array_filter($actions,static fn(array $a):bool =>
            str_contains((string)($a['onClick']??''),'SEM_Recalculate') || str_contains((string)($a['onClick']??''),'SEM_GetDiagnostics'))),true)];
        $extra=array_values(array_filter($actions,static fn(array $a):bool =>
            !str_contains((string)($a['onClick']??''),'SEM_Recalculate') && !str_contains((string)($a['onClick']??''),'SEM_GetDiagnostics')));
        $actionsGrouped[]=self::panel('Weitere Werkzeuge und Diagnosen', $extra);
        return ['elements'=>array_merge([
            ['type'=>'Label','caption'=>'EnergyManager · Prognose und Speicher. Einstellungen thematisch aufklappen. Es werden keine Geräte geschaltet.']
        ],$ordered), 'actions'=>$actionsGrouped];
    }

    private static function compactLabels(array $nodes): array
    {
        $result=[];$notes=0;
        foreach ($nodes as $node) {
            if (($node['type']??'')==='Label') {
                // Long, repetitive explanatory paragraphs belong in docs; keep
                // one high-level hint per section, never the essential input fields.
                if (++$notes>1) { continue; }
                if (strlen((string)($node['caption']??''))>280) {
                    // Keep the original warning in full when multibyte support is absent.
                    if (function_exists('mb_substr')) {
                        $node['caption']=mb_substr((string)$node['caption'],0,225).' …';
                    }
                }
            }
            $result[]=$node;
        }
        return $result;
    }

    private static function collectNames(array $nodes, array &$names): void
    {
        foreach ($nodes as $node) {
            if (isset($node['name']) && !in_array($node['type']??'', ['ProgressBar','Button','Label'],true)) {
                $names[(string)$node['name']]=true;
            }
            if (isset($node['items']) && is_array($node['items'])) { self::collectNames($node['items'],$names); }
        }
    }
}
