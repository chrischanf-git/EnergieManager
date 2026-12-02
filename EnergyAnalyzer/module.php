<?php

declare(strict_types=1);

/**
 * EnergyAnalyzer 0.2.0 – read-only historical archive profiler.
 * Processes one calendar-independent chunk per call, stores aggregates only.
 * Does not control devices and does not change EnergyManager's established forecast contract.
 */
class EnergyAnalyzer extends IPSModuleStrict
{
    private const ARCHIVE_MODULE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const ROLES = [
        'HousePower' => 'Hausleistung W',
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
        $this->RegisterPropertyInteger('ChunkDays', 14);
        $this->RegisterPropertyBoolean('AutoContinue', false);
        $this->RegisterPropertyInteger('UpdateMinutes', 15);
        foreach (self::ROLES as $role => $_) {
            $this->RegisterPropertyInteger($role . 'Variable', 0);
            $this->RegisterPropertyFloat($role . 'Scale', in_array($role, ['HotWaterC', 'HotWaterTargetC', 'FlowC', 'ReturnC'], true) ? 0.1 : 1.0);
        }
        $this->RegisterTimer('ContinueAnalysis', 0, 'SEA_ProcessNext($_IPS["TARGET"]);');
        $this->RegisterVariableString('AnalysisStatus', 'Archiv-Analyse Status', '', 10);
        $this->RegisterVariableString('AnalysisSummary', 'Archiv-Analyse Ergebnis (JSON)', '', 20);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('ContinueAnalysis', $this->ReadPropertyBoolean('AutoContinue') ?
            max(5, min(120, $this->ReadPropertyInteger('UpdateMinutes'))) * 60000 : 0);
    }

    public function GetConfigurationForm(): string
    {
        $elements = [
            ['type' => 'Label', 'caption' => 'EnergyAnalyzer 0.2.0: historische Muster, rein LESEND. Speichert nur kompakte Monats-/Wochentags-/Stundenprofile. Keine Ermittlung von Wärmepumpenlaufzeiten in dieser Basisversion.'],
            ['type' => 'SelectInstance', 'name' => 'ArchiveInstance', 'caption' => 'Symcon Archiv Control (leer = erste Archivinstanz automatisch)'],
            ['type' => 'NumberSpinner', 'name' => 'HistoryYears', 'caption' => 'Historischer Analysezeitraum (Jahre)', 'minimum' => 1, 'maximum' => 10],
            ['type' => 'NumberSpinner', 'name' => 'ChunkDays', 'caption' => 'Archivtage je Analyseschritt (schrittweise, ressourcenschonend)', 'minimum' => 1, 'maximum' => 31],
            ['type' => 'CheckBox', 'name' => 'AutoContinue', 'caption' => 'Analyse regelmäßig im Hintergrund fortsetzen (Standard AUS)'],
            ['type' => 'NumberSpinner', 'name' => 'UpdateMinutes', 'caption' => 'Abstand zwischen zwei Analyseschritten (Minuten)', 'minimum' => 5, 'maximum' => 120],
            ['type' => 'Label', 'caption' => 'WICHTIG: Nur echte Messvariablen auswählen, die im Archiv als STANDARD (nicht ZÄHLER) geloggt werden. Leistung W ist kein Energiezähler in kWh. Nach jeder Änderung an Zeitraum/Quellen/Skalierung Analyse zurücksetzen.'],
        ];
        foreach (self::ROLES as $role => $label) {
            $elements[] = ['type' => 'SelectVariable', 'name' => $role . 'Variable', 'caption' => $label . ' – Messvariable', 'validVariableTypes' => [1,2]];
            $elements[] = ['type' => 'NumberSpinner', 'name' => $role . 'Scale', 'caption' => $label . ' – Rohwertfaktor (z. B. KNX 0,1; kW 1000)', 'digits' => 3];
        }
        $actions = [
            ['type' => 'Button', 'caption' => 'Archivquellen prüfen (nur lesen)', 'onClick' => 'echo SEA_CheckSources($id);'],
            ['type' => 'Button', 'caption' => 'Nächsten Archivabschnitt analysieren', 'onClick' => 'echo SEA_ProcessNext($id);'],
            ['type' => 'Button', 'caption' => 'Ergebnis anzeigen', 'onClick' => 'echo SEA_GetProfile($id);'],
            ['type' => 'Button', 'caption' => 'Analyse zurücksetzen (Bestätigung durch Klick)', 'onClick' => 'echo SEA_ResetAnalysis($id);']
        ];
        return json_encode(['elements'=>$elements,'actions'=>$actions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** Read-only source validation; never autoselects potentially wrong measurement scopes. */
    public function CheckSources(): string
    {
        $archive = $this->archive();
        $out = [];
        foreach (self::ROLES as $role => $name) {
            $id = $this->ReadPropertyInteger($role . 'Variable');
            if ($id === 0) { continue; }
            $out[$role] = ['id'=>$id, 'name'=>$name, 'exists'=>IPS_VariableExists($id),
                'archiveLogged'=>false, 'aggregationType'=>null, 'usable'=>false];
            if ($archive <= 0 || !IPS_VariableExists($id)) { continue; }
            try {
                $logged = AC_GetLoggingStatus($archive, $id);
                $type = function_exists('AC_GetAggregationType') ? AC_GetAggregationType($archive, $id) : null;
                $out[$role]['archiveLogged'] = $logged;
                $out[$role]['aggregationType'] = $type;
                $out[$role]['usable'] = $logged && $type === 0;
                if ($type === null) { $out[$role]['note'] = 'aggregation_type_unverified'; }
                if ($type === 1) { $out[$role]['note'] = 'counter_not_power'; }
            } catch (Throwable $e) { $out[$role]['error'] = $e->getMessage(); }
        }
        return $this->json(['archiveInstance'=>$archive, 'sources'=>$out]);
    }

    public function ResetAnalysis(): string
    {
        $this->SetBuffer('State', '');
        $this->SetBuffer('Profile', '');
        $this->SetValue('AnalysisStatus', 'zurückgesetzt');
        $this->SetValue('AnalysisSummary', '{}');
        return $this->json(['status'=>'reset', 'note'=>'Beim nächsten Analyseschritt beginnt ein neuer Durchlauf.']);
    }

    public function GetProfile(): string
    {
        $value = $this->GetBuffer('Profile');
        return $value !== '' ? $value : $this->json(['status'=>'not_started']);
    }

    public function ProcessNext(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->failure('archive_missing'); }
        $sourceCheck = json_decode($this->CheckSources(), true);
        $sources = [];
        foreach (($sourceCheck['sources'] ?? []) as $role=>$info) {
            if (($info['usable'] ?? false) === true) { $sources[$role]=(int)$info['id']; }
        }
        if ($sources === []) { return $this->failure('no_usable_standard_archived_sources'); }
        $fingerprint = hash('sha256', $this->json([
            'archive'=>$archive,'years'=>$this->ReadPropertyInteger('HistoryYears'),
            'sources'=>array_map(fn($id, $role) => [$id, $this->ReadPropertyFloat($role.'Scale')], array_values($sources), array_keys($sources))
        ]));
        $now = time();
        $state = json_decode($this->GetBuffer('State'), true);
        if (!is_array($state)) {
            $years = max(1,min(10,$this->ReadPropertyInteger('HistoryYears')));
            $start = strtotime('-'.$years.' years', $now);
            $start = intdiv($start, 3600) * 3600;
            $state = ['fingerprint'=>$fingerprint,'startTs'=>$start,'nextTs'=>$start,'endTs'=>intdiv($now,3600)*3600,
                'chunks'=>0,'bins'=>[],'samples'=>[],'skipped'=>[]];
        }
        if ($state['fingerprint'] !== $fingerprint) { return $this->failure('configuration_changed_reset_required'); }
        if ($state['nextTs'] >= $state['endTs']) {
            $this->SetValue('AnalysisStatus', 'fertig');
            return $this->GetProfile();
        }
        $start = (int)$state['nextTs'];
        $end = min((int)$state['endTs'], $start + max(1,min(31,$this->ReadPropertyInteger('ChunkDays')))*86400);
        $newBins = $state['bins'];
        $newSamples = $state['samples'];
        $newSkipped = $state['skipped'];
        foreach ($sources as $role=>$id) {
            $scale = $this->ReadPropertyFloat($role.'Scale');
            try {
                // Hourly aggregates: Avg is averaged measurement, not accumulated Wh.
                $records = AC_GetAggregatedValues($archive, $id, 0, $start, $end - 1, 0);
                if (!is_array($records)) { throw new RuntimeException('invalid_archive_response'); }
            } catch (Throwable $e) {
                // Do not advance or partially commit on archive/API failure.
                return $this->failure('archive_read_failed', ['role'=>$role,'message'=>$e->getMessage(),'start'=>$start]);
            }
            foreach ($records as $row) {
                $ts = (int)($row['TimeStamp'] ?? 0);
                $avg = $row['Avg'] ?? null;
                if ($ts < $start || $ts >= $end || !is_numeric($avg) || !is_finite((float)$avg)) { continue; }
                $value = (float)$avg*$scale;
                // Physical plausibility only; cannot filter out negative net/battery powers.
                if (abs($value)>1000000.0 || ($role==='HousePower' && $value < 0)) {
                    $newSkipped[$role] = ($newSkipped[$role] ?? 0) + 1; continue;
                }
                $month = (int)date('n',$ts);
                $weekdayGroup = (int)date('N',$ts) >= 6 ? 'weekend':'weekday';
                $hour=(int)date('G',$ts);
                $key=sprintf('%02d|%s|%02d',$month,$weekdayGroup,$hour);
                if (!isset($newBins[$role][$key])) { $newBins[$role][$key]=['n'=>0,'sum'=>0.0,'sumSquares'=>0.0]; }
                $newBins[$role][$key]['n']++;
                $newBins[$role][$key]['sum']+=$value;
                $newBins[$role][$key]['sumSquares']+=$value*$value;
                $newSamples[$role]=($newSamples[$role] ?? 0)+1;
            }
        }
        $state['bins']=$newBins;$state['samples']=$newSamples;$state['skipped']=$newSkipped;
        $state['nextTs']=$end;$state['chunks']++;
        $this->SetBuffer('State',$this->json($state));
        $profiles=[];
        foreach ($newBins as $role=>$bins) {
            $profiles[$role]=[];
            foreach ($bins as $key=>$bin) {
                $n=$bin['n'];
                $mean=$bin['sum']/$n;
                $profiles[$role][$key]=['samples'=>$n,'mean'=>round($mean,3),
                    'stddev'=>round(sqrt(max(0.0,$bin['sumSquares']/$n-$mean*$mean)),3)];
            }
        }
        $report=['schemaVersion'=>1, 'status'=>$end>=(int)$state['endTs'] ? 'completed':'partial',
            'rangeStart'=>$state['startTs'],'processedUntil'=>$end,'targetEnd'=>$state['endTs'],
            'chunks'=>$state['chunks'],'samples'=>$state['samples'],'skipped'=>$state['skipped'],
            'bins'=>$profiles,'note'=>'Monat|Werktag/Wochenende|Stunde; Mittelwerte und Streuung. Kein Wärmepumpen- oder Wetter-Kausalmodell.'];
        $this->SetBuffer('Profile',$this->json($report));
        $this->SetValue('AnalysisSummary',$this->json(['status'=>$report['status'],'processedUntil'=>$end,
            'targetEnd'=>$state['endTs'],'samples'=>$state['samples'],'chunks'=>$state['chunks']]));
        $this->SetValue('AnalysisStatus',$report['status']);
        return $this->json(['status'=>$report['status'],'processedUntil'=>$end,'targetEnd'=>$state['endTs'],
            'samples'=>$state['samples'],'chunks'=>$state['chunks']]);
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
