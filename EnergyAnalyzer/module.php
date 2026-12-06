<?php

declare(strict_types=1);

/**
 * EnergyAnalyzer 0.2.1 – archive source discovery and historical profiler.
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
            ['type' => 'Label', 'caption' => 'EnergyAnalyzer 0.2.1: Archivdaten und historische Quellen finden; rein LESEND. Speichert nur kompakte Monats-/Wochentags-/Stundenprofile. Noch kein Wärmepumpen-Laufzeitmodell.'],
            ['type' => 'SelectInstance', 'name' => 'ArchiveInstance', 'caption' => 'Symcon Archiv Control (leer = erste Archivinstanz automatisch)'],
            ['type' => 'NumberSpinner', 'name' => 'HistoryYears', 'caption' => 'Historischer Analysezeitraum (Jahre)', 'minimum' => 1, 'maximum' => 10],
            ['type' => 'NumberSpinner', 'name' => 'ChunkDays', 'caption' => 'Archivtage je Analyseschritt (schrittweise, ressourcenschonend)', 'minimum' => 1, 'maximum' => 31],
            ['type' => 'CheckBox', 'name' => 'AutoContinue', 'caption' => 'Analyse regelmäßig im Hintergrund fortsetzen (Standard AUS)'],
            ['type' => 'NumberSpinner', 'name' => 'UpdateMinutes', 'caption' => 'Abstand zwischen zwei Analyseschritten (Minuten)', 'minimum' => 5, 'maximum' => 120],
            ['type' => 'Label', 'caption' => 'Quellen: Messwerte mit Aggregation STANDARD (nicht ZÄHLER). Der aktuelle Logging-Status AUS bedeutet nicht, dass alte Archivdaten fehlen. Mit Archiv-Kandidaten suchen die historisch verwendeten Variablen-IDs finden; Vorschläge manuell prüfen und auswählen. Nach einer Änderung der Zuordnung/Skalierung Analyse zurücksetzen.'],
        ];
        foreach (self::ROLES as $role => $label) {
            $elements[] = ['type' => 'SelectVariable', 'name' => $role . 'Variable', 'caption' => $label . ' – Messvariable', 'validVariableTypes' => [1,2]];
            $elements[] = ['type' => 'NumberSpinner', 'name' => $role . 'Scale', 'caption' => $label . ' – Rohwertfaktor (z. B. KNX 0,1; kW 1000)', 'digits' => 3];
        }
        $actions = [
            ['type' => 'Button', 'caption' => 'Archivquellen prüfen (inkl. historischer Daten)', 'onClick' => 'echo SEA_CheckSources($id);'],
            ['type' => 'Button', 'caption' => 'Archiv-Kandidaten für fehlende Quellen suchen', 'onClick' => 'echo SEA_FindArchiveCandidates($id);'],
            ['type' => 'Button', 'caption' => 'Nächsten Archivabschnitt analysieren', 'onClick' => 'echo SEA_ProcessNext($id);'],
            ['type' => 'Button', 'caption' => 'Ergebnis anzeigen', 'onClick' => 'echo SEA_GetProfile($id);'],
            ['type' => 'Button', 'caption' => 'Analyse zurücksetzen (Bestätigung durch Klick)', 'onClick' => 'echo SEA_ResetAnalysis($id);']
        ];
        return json_encode(['elements'=>$elements,'actions'=>$actions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Read-only source validation. LoggingStatus tells whether NEW values are recorded,
     * not whether historical values exist. An inactive source may be usable for training.
     * We never change archive logging settings or source assignments automatically.
     */
    public function CheckSources(): string
    {
        $archive = $this->archive();
        $index = [];
        $indexError = null;
        if ($archive > 0) {
            try {
                $index = $this->archiveIndex($archive);
            } catch (Throwable $e) {
                $indexError = $e->getMessage();
            }
        }
        $now = time();
        $windowStart = strtotime('-' . max(1, min(10, $this->ReadPropertyInteger('HistoryYears'))) . ' years', $now);
        if ($windowStart === false) { $windowStart = $now - 365 * 86400; }
        $out = [];
        foreach (self::ROLES as $role => $roleName) {
            $id = $this->ReadPropertyInteger($role . 'Variable');
            if ($id === 0) { continue; }
            $exists = IPS_VariableExists($id);
            $meta = $index[$id] ?? [];
            $first = (int)($meta['FirstTime'] ?? 0);
            $last = (int)($meta['LastTime'] ?? 0);
            $records = max(0, (int)($meta['RecordCount'] ?? 0));
            $hasHistory = $records > 0 || ($first > 0 && $last >= $first);
            $inWindow = $hasHistory && $first <= $now && $last >= $windowStart;
            $info = [
                'id' => $id,
                'role' => $roleName,
                'name' => $exists ? IPS_GetName($id) : null,
                'path' => $exists ? $this->objectPath($id) : null,
                'exists' => $exists,
                'archiveLogged' => false, // preserved for compatibility: currently active!
                'aggregationType' => null,
                'historicalRecordCount' => $records,
                'firstArchiveTs' => $first > 0 ? $first : null,
                'lastArchiveTs' => $last > 0 ? $last : null,
                'hasHistory' => $hasHistory,
                'historyInSelectedPeriod' => $inWindow,
                'usable' => false
            ];
            if ($archive <= 0 || !$exists) { $out[$role] = $info; continue; }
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
            $out[$role] = $info;
        }
        $report = ['archiveInstance' => $archive, 'analysisWindowStart' => $windowStart,
            'indexedArchiveVariables' => count($index), 'sources' => $out];
        if ($indexError !== null) { $report['archiveIndexError'] = $indexError; }
        return $this->json($report);
    }

    /**
     * Find archived source candidates from the archive index ONLY (no large history reads).
     * Matches are suggestions, never automatically adopted. Includes archived inactive IDs.
     */
    public function FindArchiveCandidates(): string
    {
        $archive = $this->archive();
        if ($archive <= 0) { return $this->json(['status'=>'unavailable','reason'=>'archive_missing']); }
        try {
            $index = $this->archiveIndex($archive);
        } catch (Throwable $e) {
            return $this->json(['status'=>'unavailable','reason'=>'archive_index_failed','message'=>$e->getMessage()]);
        }
        $sourceCheck = json_decode($this->CheckSources(), true);
        $missingRoles = [];
        foreach (self::ROLES as $role => $name) {
            if (!(($sourceCheck['sources'][$role]['usable'] ?? false) === true)) {
                $missingRoles[$role] = $name;
            }
        }
        $candidates = array_fill_keys(array_keys($missingRoles), []);
        $now = time();
        $windowStart = (int)($sourceCheck['analysisWindowStart'] ?? 0);
        $checked = 0;
        $maxScan = 20000; // bounded object traversal on a small SymBox
        foreach ($index as $id => $meta) {
            if (++$checked > $maxScan) { break; }
            if ((int)($meta['AggregationType'] ?? -1) !== 0 || !IPS_VariableExists($id)) { continue; }
            $first = (int)($meta['FirstTime'] ?? 0);
            $last = (int)($meta['LastTime'] ?? 0);
            $records = max(0, (int)($meta['RecordCount'] ?? 0));
            if ($records === 0 && ($first === 0 || $last < $first)) { continue; }
            $path = $this->objectPath($id);
            $inWindow = $first <= $now && $last >= $windowStart;
            foreach ($missingRoles as $role => $_) {
                $score = $this->candidateScore($role, $path);
                if ($score <= 0) { continue; }
                $chosen = $this->ReadPropertyInteger($role . 'Variable');
                $candidates[$role][] = [
                    'id'=>$id, 'path'=>$path,
                    'currentSelection'=>$id === $chosen,
                    'activeLogging'=>(bool)($meta['AggregationActive'] ?? false),
                    'historicalRecordCount'=>$records,
                    'firstArchiveTs'=>$first > 0 ? $first : null,
                    'lastArchiveTs'=>$last > 0 ? $last : null,
                    'inSelectedPeriod'=>$inWindow,
                    'rank'=>$score + ($inWindow ? 30 : 0)
                        + ((bool)($meta['AggregationActive'] ?? false) ? 10 : 0)
                        + ($id === $chosen ? 15 : 0)
                ];
            }
        }
        foreach ($candidates as $role => &$choices) {
            usort($choices, static function (array $a, array $b): int {
                return ($b['rank'] <=> $a['rank'])
                    ?: (($b['lastArchiveTs'] ?? 0) <=> ($a['lastArchiveTs'] ?? 0))
                    ?: ($b['historicalRecordCount'] <=> $a['historicalRecordCount']);
            });
            $choices = array_slice($choices, 0, 7);
        }
        unset($choices);
        return $this->json([
            'status'=>'ok', 'archiveInstance'=>$archive,
            'indexedArchiveVariables'=>count($index), 'inspectedVariables'=>min($checked, $maxScan),
            'scanLimited'=>count($index)>$maxScan,
            'analysisWindowStart'=>$windowStart,
            'missingRoles'=>$missingRoles,
            'candidates'=>$candidates,
            'note'=>'Nur Hinweise: keine automatische Zuordnung oder Aktivierung der Archivierung. Unbedingt Messpunkt, Einheit und richtige Variablen-ID pruefen.'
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
                return $has('/hausverbrauch|hausleistung|haushaltsverbrauch/iu') && !$has('/ecoflow/iu') ? 80 : 0;
            case 'PvPower':
                return $has('/pv.{0,15}leistung|photovoltaik.{0,15}leistung|erzeugungsleistung/iu') ? 65 : 0;
            case 'OutsideC':
                return $has('/au(?:ß|ss)en.{0,20}temp|aussentemp|outside.{0,15}temp|au(?:ß|ss)enf(?:ü|ue)hler/iu') ? 90 : 0;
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
