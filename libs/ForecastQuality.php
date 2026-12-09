<?php

declare(strict_types=1);

/**
 * Bounded, deterministic forecast-vs-archive comparison.
 * No Symcon calls. The caller supplies timestamp-aligned hourly archive averages.
 * Forecasts are captured BEFORE a target hour starts; no retrospective prediction.
 */
final class SEMForecastQuality
{
    public const LEADS = [1, 6, 24];

    public static function emptyState(int $leadHours, string $sourceSignature): array
    {
        return ['schemaVersion' => 1, 'leadHours' => $leadHours,
            'sourceSignature' => $sourceSignature, 'pending' => [], 'results' => []];
    }

    public static function capture(array $state, array $snapshot, array $baselines, int $now, int $retainDays): array
    {
        $lead = (int)($state['leadHours'] ?? 0);
        if (!in_array($lead, self::LEADS, true)) {
            throw new InvalidArgumentException('Ungültiger Prognosevorlauf');
        }
        $targetLead = $lead * 3600;
        $tolerance = match ($lead) {1 => 2700, 6 => 7200, 24 => 21600};
        foreach (($snapshot['slots'] ?? []) as $slot) {
            if (!is_array($slot)) { continue; }
            $start = (int)($slot['startTs'] ?? 0);
            $end = (int)($slot['endTs'] ?? 0);
            if ($start <= $now || $start % 3600 !== 0 || $end - $start !== 3600) { continue; }
            $distance = abs(($start - $now) - $targetLead);
            if ($distance > $tolerance || isset($state['results'][(string)$start])) { continue; }
            $old = $state['pending'][(string)$start] ?? null;
            if (is_array($old) && (int)($old['distance'] ?? PHP_INT_MAX) <= $distance) { continue; }
            $baseline = $baselines[$start] ?? [];
            $house = self::number($slot['houseW'] ?? null, 0, 60000);
            $pv = self::number($slot['pvW'] ?? null, 0, 60000);
            if ($house === null && $pv === null) { continue; }
            $state['pending'][(string)$start] = [
                'startTs' => $start, 'generatedAt' => $now, 'distance' => $distance,
                'houseW' => $house, 'pvW' => $pv,
                'baselineW' => self::number($baseline['baselineW'] ?? null, 0, 60000),
                'houseSource' => (string)($slot['houseForecastSource'] ?? 'unknown'),
                'houseMode' => (int)($baseline['houseMode'] ?? 0),
                // Optional shadow thermal classifier – captured BEFORE this hour.
                'thermalSignalSharePct' => self::number($baseline['thermalSignalSharePct'] ?? null, 0, 100),
                'thermalSourceSignature' => (string)($baseline['thermalSourceSignature'] ?? '')
            ];
        }
        return self::prune($state, $now, $retainDays);
    }

    /**
     * Add/merge completed-hour evaluations. A forecast without usable actuals is
     * kept briefly for delayed archive writes; it is never evaluated as zero.
     * $actuals is indexed by exact UTC Unix hour start, not formatted local time.
     */
    public static function evaluate(array $state, array $actuals, int $now, int $delaySec, int $retainDays, ?array $attemptedHours = null): array
    {
        $deadline = $now - max(300, $delaySec);
        foreach (($state['pending'] ?? []) as $key => $p) {
            $ts = (int)($p['startTs'] ?? 0);
            if ($ts <= 0 || $ts + 3600 > $deadline ||
                ($attemptedHours !== null && !isset($attemptedHours[$ts]))) { continue; }
            $actual = $actuals[$ts] ?? [];
            $old = $state['results'][$key] ?? [];
            $oldHouse = $old['house'] ?? null;
            $oldPv = $old['pv'] ?? null;
            $house = $oldHouse;
            $pv = $oldPv;
            $scope = (int)($p['houseMode'] ?? 0);
            $rawHouse = self::number($actual['houseW'] ?? null, 0, 60000);
            $rawWallbox = self::number($actual['wallboxW'] ?? null, 0, 25000);
            $houseActual = null;
            $houseReason = null;
            if ($scope === 1) {
                $houseActual = $rawHouse;
            } elseif ($scope === 2) {
                if ($rawHouse !== null && $rawWallbox !== null && $rawWallbox <= $rawHouse + 250.0) {
                    $houseActual = max(0.0, $rawHouse - $rawWallbox);
                } else {
                    $houseReason = $rawWallbox === null ? 'wallbox_history_missing' : 'wallbox_greater_than_house';
                }
            } else {
                $houseReason = 'house_measurement_mode_not_confirmed';
            }
            if ($house === null && $houseActual !== null && $p['houseW'] !== null) {
                $house = [
                    'predicted' => round((float)$p['houseW'], 2), 'actual' => round($houseActual, 2),
                    'baseline' => $p['houseSource'] === 'analyzer_blend' ? $p['baselineW'] : null,
                    'source' => $p['houseSource']
                ];
            }
            $pvActual = self::number($actual['pvW'] ?? null, 0, 60000);
            if ($pv === null && $pvActual !== null && $p['pvW'] !== null) {
                $pv = ['predicted' => round((float)$p['pvW'], 2), 'actual' => round($pvActual, 2)];
            }
            $thermal = $old['thermal'] ?? null;
            $pct = self::number($p['thermalSignalSharePct'] ?? null, 0, 100);
            if ($thermal === null && $pct !== null
                && ($p['thermalSourceSignature'] ?? '') !== ''
                && ($p['thermalSourceSignature'] ?? '') === ($actual['thermalSourceSignature'] ?? null)) {
                $flow = self::number($actual['flowC'] ?? null, 10, 90);
                $return = self::number($actual['returnC'] ?? null, 10, 90);
                $outside = self::number($actual['outsideC'] ?? null, -55, 65);
                if ($flow !== null && $return !== null && $outside !== null && $outside <= 15.0) {
                    $diff = $flow - $return;
                    $heating = $flow >= 27.0 && $diff >= 2.5;
                    $idle = abs($diff) <= 0.8;
                    if ($heating || $idle) {
                        $thermal = ['predictedPct'=>round($pct,1),
                            'actualHeatSignal'=>$heating, 'classification'=>'hourly_temperature_indicator'];
                    }
                }
            }
            if ($house !== null || $pv !== null || $thermal !== null) {
                $state['results'][$key] = [
                    'startTs' => $ts, 'generatedAt' => (int)$p['generatedAt'],
                    'house' => $house, 'pv' => $pv, 'thermal'=>$thermal,
                    'houseIssue' => $house === null ? ($houseReason ?? 'house_actual_missing') : null,
                    'pvIssue' => $pv === null ? 'pv_actual_missing' : null
                ];
            }
            // Retry unavailable measurements for up to 48 hours. Do not retain
            // failed hours indefinitely; the report explains why a metric is blank.
            $houseDone = ($p['houseW'] === null) || $house !== null;
            $pvDone = ($p['pvW'] === null) || $pv !== null;
            if (($houseDone && $pvDone) || $now - ($ts + 3600) >= 48 * 3600) {
                if (!isset($state['results'][$key])) {
                    $state['results'][$key] = [
                        'startTs' => $ts, 'generatedAt' => (int)$p['generatedAt'],
                        'house' => null, 'pv' => null,
                        'houseIssue' => $houseReason ?? 'house_actual_missing',
                        'pvIssue' => 'pv_actual_missing'
                    ];
                }
                unset($state['pending'][$key]);
            }
        }
        return self::prune($state, $now, $retainDays);
    }

    public static function dueHours(array $state, int $now, int $delaySec, int $maxHours = 30): array
    {
        $out = [];
        foreach (($state['pending'] ?? []) as $p) {
            $start = (int)($p['startTs'] ?? 0);
            if ($start > 0 && $start + 3600 <= $now - $delaySec) {
                $out[$start] = $start;
            }
        }
        ksort($out, SORT_NUMERIC);
        return array_slice(array_values($out), 0, max(1, min(48, $maxHours)));
    }

    public static function report(array $states, int $now, int $retainDays): array
    {
        $leads = [];
        $rows = [];
        $totalPending = 0;
        foreach (self::LEADS as $lead) {
            $state = self::prune($states[$lead] ?? self::emptyState($lead, ''), $now, $retainDays);
            $totalPending += count($state['pending']);
            $results = array_values($state['results']);
            usort($results, static fn(array $a, array $b): int => (int)$a['startTs'] <=> (int)$b['startTs']);
            $house = []; $pv = []; $baseline = []; $issues = []; $thermal = [];
            foreach ($results as $r) {
                if (is_array($r['thermal'] ?? null)) { $thermal[] = $r['thermal']; }
                foreach (['house','pv'] as $metric) {
                    $entry = $r[$metric] ?? null;
                    if ($entry !== null) {
                        if ($metric === 'house') { $house[] = $entry; }
                        else { $pv[] = $entry; }
                    } elseif (isset($r[$metric.'Issue'])) {
                        $issue = (string)$r[$metric.'Issue'];
                        $issues[$issue] = ($issues[$issue] ?? 0) + 1;
                    }
                }
                if (($r['house']['baseline'] ?? null) !== null) { $baseline[] = $r['house']; }
                if ($lead === 1) {
                    $rows[] = [
                        'startTs' => $r['startTs'],
                        'houseActualW' => $r['house']['actual'] ?? null,
                        'housePredictedW' => $r['house']['predicted'] ?? null,
                        'houseBaselineW' => $r['house']['baseline'] ?? null,
                        'pvActualW' => $r['pv']['actual'] ?? null,
                        'pvPredictedW' => $r['pv']['predicted'] ?? null
                    ];
                }
            }
            $baseMae = null; $learnedMae = null;
            if ($baseline !== []) {
                $baseMae = self::mae($baseline, 'baseline');
                $learnedMae = self::mae($baseline, 'predicted');
            }
            $leads[(string)$lead] = [
                'hoursAhead' => $lead, 'evaluatedHours' => count($results),
                'house' => self::metric($house), 'pv' => self::metric($pv),
                'pairedLearnedComparison' => [
                    'n' => count($baseline), 'analyzerBlendMAEW' => $learnedMae,
                    'baselineMAEW' => $baseMae,
                    'improvementPercent' => ($baseMae !== null && $baseMae > 0 && $learnedMae !== null)
                        ? round(100.0 * ($baseMae - $learnedMae) / $baseMae, 1) : null
                ],
                'missing' => $issues,
                'thermalIndicator' => self::thermalClassifierMetrics($thermal)
            ];
        }
        usort($rows, static fn(array $a, array $b): int => (int)$a['startTs'] <=> (int)$b['startTs']);
        $rows = array_slice($rows, -72);
        $count = array_sum(array_map(static fn(array $x): int => (int)$x['evaluatedHours'], $leads));
        return ['schemaVersion' => 1, 'status' => $count > 0 ? 'collecting_results' : 'collecting',
            'generatedAt' => $now, 'retentionDays' => $retainDays,
            'note' => 'Nur vorher gespeicherte Prognosen gegen abgeschlossene Archivstunden. Haus im Modus 2 ohne Wallbox; fehlende Istwerte werden nicht auf null gesetzt.',
            'horizons' => $leads, 'recent' => $rows, 'pendingHours' => $totalPending];
    }

    /** Brier error only among later, clearly classified heating or idle hours.
     * This is NOT a calibrated compressor startup probability. */
    private static function thermalClassifierMetrics(array $rows): array
    {
        $n = 0;
        $brier = 0.0;
        $heating = 0;
        $sumPred = 0.0;
        foreach ($rows as $r) {
            $pct = self::number($r['predictedPct'] ?? null, 0, 100);
            if ($pct === null || !is_bool($r['actualHeatSignal'] ?? null)) { continue; }
            $p = $pct / 100.0;
            $y = $r['actualHeatSignal'] ? 1.0 : 0.0;
            $brier += ($p-$y)*($p-$y);
            $sumPred += $pct;
            $heating += $r['actualHeatSignal'] ? 1 : 0;
            ++$n;
        }
        return ['n'=>$n, 'observedHeatingSignalHours'=>$heating,
            'observedHeatingSharePct'=>$n ? round(100.0*$heating/$n,1) : null,
            'averagePredictedIndicatorPct'=>$n ? round($sumPred/$n,1) : null,
            'brierScore'=>$n ? round($brier/$n,4) : null,
            'note'=>'Nur eindeutig klassifizierte Folgestunden mit archivierter Aussen-/Vor-/Ruecklauftemperatur; stundenweise geglaettete Signale. Keine Verdichterlaufzeit. Werte aus vorher gespeicherten Prognosen.'
        ];
    }

    private static function prune(array $state, int $now, int $days): array
    {
        $cutoff = $now - max(3, min(60, $days)) * 86400;
        foreach (['pending','results'] as $group) {
            foreach (($state[$group] ?? []) as $key => $row) {
                if ((int)($row['startTs'] ?? $key) < $cutoff) { unset($state[$group][$key]); }
            }
        }
        return $state;
    }

    private static function metric(array $entries): array
    {
        if ($entries === []) { return ['n' => 0, 'MAEW' => null, 'biasW' => null, 'RMSEW' => null]; }
        $abs = 0.0; $diff = 0.0; $squared = 0.0;
        foreach ($entries as $e) {
            $v = (float)$e['predicted'] - (float)$e['actual'];
            $diff += $v; $abs += abs($v); $squared += $v * $v;
        }
        $n = count($entries);
        return ['n' => $n, 'MAEW' => round($abs/$n, 1),
            'biasW' => round($diff/$n, 1), 'RMSEW' => round(sqrt($squared/$n), 1)];
    }

    private static function mae(array $entries, string $key): float
    {
        $sum = 0.0;
        foreach ($entries as $e) { $sum += abs((float)$e[$key] - (float)$e['actual']); }
        return round($sum / count($entries), 1);
    }

    private static function number(mixed $value, float $min, float $max): ?float
    {
        if (!is_int($value) && !is_float($value)) { return null; }
        $v = (float)$value;
        return is_finite($v) && $v >= $min && $v <= $max ? $v : null;
    }
}
