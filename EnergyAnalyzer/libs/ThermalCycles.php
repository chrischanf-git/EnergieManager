<?php

declare(strict_types=1);

/**
 * Fine-grained, read-only heat-pump temperature-cycle hypotheses.
 * Supply temperature ramps are NOT compressor on/off measurements.
 * The cumulative runtime meter is evaluated independently as a counter.
 * No forecast correction, device commands or archive writes occur here.
 */
final class SEMThermalCycles
{
    public const VERSION = 1;
    public const STEP_SECONDS = 300; // 5 minutes – hourly archive averages miss 20-minute events.

    public static function begin(string $fingerprint, int $from, int $end, int $counterId): array
    {
        return [
            'version' => self::VERSION, 'fingerprint' => $fingerprint,
            'startTs' => $from, 'nextTs' => $from, 'endTs' => $end, 'chunks' => 0,
            'rawSamples' => 0, 'validFlowPoints' => 0, 'missingFlowPoints' => 0,
            'heating' => self::emptyCycleStats(), 'dhw' => self::emptyCycleStats(),
            'incompleteCycles' => 0, 'recentCycles' => [],
            'history' => [], 'active' => null, 'lastSlotTs' => null,
            'dhwDemandSlots' => 0, 'dhwTargetPairs' => 0,
            'counter' => ['variableId' => $counterId, 'lastTs' => null,
                'lastHours' => null, 'runtimeHoursDelta' => 0.0,
                'validIntervals' => 0, 'resetEvents' => 0, 'implausibleIntervals' => 0,
                'longGaps' => 0],
        ];
    }

    private static function emptyCycleStats(): array
    {
        return ['count' => 0, 'durationMinutesTotal' => 0, 'riseKTotal' => 0.0,
            'demandAtStart' => 0, 'longerThan60Minutes' => 0];
    }

    /** Consume exactly one five-minute bin (valid or missing). */
    public static function addSample(array &$s, int $ts, ?float $flowC, ?float $returnC,
        ?float $dhwC, ?float $targetC, array $config): void
    {
        $heatingRise = max(4.0, min(18.0, (float)($config['heatingRiseK'] ?? 8.0)));
        $dhwRise = max($heatingRise + 2.0, min(35.0, (float)($config['dhwRiseK'] ?? 16.0)));
        $hysteresis = max(1.0, min(15.0, (float)($config['dhwHysteresisK'] ?? 4.0)));
        $maxMinutes = max(60, min(480, (int)($config['maxCycleMinutes'] ?? 180)));
        if (isset($s['lastSlotTs']) && $s['lastSlotTs'] !== null && $ts !== (int)$s['lastSlotTs'] + self::STEP_SECONDS) {
            self::finish($s, (int)$s['lastSlotTs'], true, $heatingRise, $dhwRise);
            $s['history'] = [];
        }
        $s['lastSlotTs'] = $ts;
        if ($flowC === null || !is_finite($flowC) || $flowC < 10 || $flowC > 90) {
            ++$s['missingFlowPoints'];
            self::finish($s, $ts, true, $heatingRise, $dhwRise);
            $s['history'] = [];
            return;
        }
        ++$s['validFlowPoints'];
        $demand = $dhwC !== null && $targetC !== null && is_finite($dhwC)
            && is_finite($targetC) && $dhwC >= 10 && $dhwC <= 90
            && $targetC >= 25 && $targetC <= 75;
        if ($demand) {
            ++$s['dhwTargetPairs'];
            if ($dhwC <= $targetC - $hysteresis) { ++$s['dhwDemandSlots']; }
        }
        $needsDhw = $demand && $dhwC <= $targetC - $hysteresis;
        $s['history'] = array_values(array_filter($s['history'],
            static fn(array $point): bool => (int)$point['ts'] >= $ts - 40 * 60));
        $prior = $s['history'];
        $s['history'][] = ['ts' => $ts, 'flowC' => $flowC, 'dhwDemand' => $needsDhw];

        if (!is_array($s['active']) && count($prior) >= 2) {
            $baseline = null;
            foreach ($prior as $point) {
                if ((int)$point['ts'] < $ts - 35 * 60) { continue; }
                if ($baseline === null || (float)$point['flowC'] < (float)$baseline['flowC']) {
                    $baseline = $point;
                }
            }
            if ($baseline !== null && $flowC - (float)$baseline['flowC'] >= $heatingRise) {
                $s['active'] = [
                    'startTs' => (int)$baseline['ts'], 'baselineC' => (float)$baseline['flowC'],
                    'peakTs' => $ts, 'peakC' => $flowC, 'lastTs' => $ts,
                    'coolBins' => 0, 'dhwDemandAtStart' => (bool)($baseline['dhwDemand'] ?? false) || $needsDhw,
                    'returnDifferenceAtPeakK' => $returnC !== null && is_finite($returnC)
                        ? round($flowC - $returnC, 2) : null,
                ];
            }
        }
        if (!is_array($s['active'])) { return; }
        $a = &$s['active'];
        $a['lastTs'] = $ts;
        if ($flowC > (float)$a['peakC']) {
            $a['peakC'] = $flowC;
            $a['peakTs'] = $ts;
            $a['returnDifferenceAtPeakK'] = $returnC !== null && is_finite($returnC)
                ? round($flowC - $returnC, 2) : null;
        }
        $a['coolBins'] = $flowC <= (float)$a['peakC'] - 3.5 ? (int)$a['coolBins'] + 1 : 0;
        $lengthMin = ($ts - (int)$a['startTs']) / 60;
        $finished = (int)$a['coolBins'] >= 2;
        $timeout = $lengthMin >= $maxMinutes;
        unset($a);
        if ($finished || $timeout) {
            self::finish($s, $ts, $timeout, $heatingRise, $dhwRise);
            // Do not immediately use the pre-cycle baseline to start a second event.
            $s['history'] = [['ts' => $ts, 'flowC' => $flowC, 'dhwDemand' => $needsDhw]];
        }
    }

    private static function finish(array &$s, int $endTs, bool $incomplete,
        float $heatingRise, float $dhwRise): void
    {
        $a = $s['active'];
        if (!is_array($a)) { return; }
        $s['active'] = null;
        $riseK = (float)$a['peakC'] - (float)$a['baselineC'];
        $rampMinutes = ((int)$a['peakTs'] - (int)$a['startTs']) / 60.0;
        // A 20-minute domestic hot water event typically rises ~20 K;
        // differentiate by the full rise within <=40min (not by the tank setpoint alone).
        $mode = $riseK >= $dhwRise && $rampMinutes <= 40.0 ? 'dhw' : 'heating';
        $duration = max(0.0, ($endTs - (int)$a['startTs']) / 60.0);
        if ($incomplete || $riseK < $heatingRise || $duration < 10) {
            ++$s['incompleteCycles'];
            return;
        }
        $stat = &$s[$mode];
        ++$stat['count'];
        $stat['durationMinutesTotal'] += (int)round($duration);
        $stat['riseKTotal'] += $riseK;
        if ($a['dhwDemandAtStart']) { ++$stat['demandAtStart']; }
        if ($duration > 60) { ++$stat['longerThan60Minutes']; }
        unset($stat);
        $s['recentCycles'][] = [
            'startTs' => $a['startTs'], 'endTs' => $endTs, 'mode' => $mode,
            'durationMinutes' => (int)round($duration),
            'riseK' => round($riseK, 1), 'peakSupplyC' => round((float)$a['peakC'], 1),
            'returnDifferenceAtPeakK' => $a['returnDifferenceAtPeakK'],
            'dhwDemandAtStart' => (bool)$a['dhwDemandAtStart'],
        ];
        if (count($s['recentCycles']) > 30) {
            $s['recentCycles'] = array_slice($s['recentCycles'], -30);
        }
    }

    /** Monotonic cumulative operating HOURS: delta per time interval, never sum the counter. */
    public static function addCounter(array &$s, int $ts, ?float $totalHours): void
    {
        $counter = &$s['counter'];
        if ($totalHours === null || !is_finite($totalHours) || $totalHours < 0 || $totalHours > 1e9) {
            ++$counter['implausibleIntervals'];
            return;
        }
        $lastTs = $counter['lastTs'];
        if ($lastTs !== null && $ts <= (int)$lastTs) { return; }
        if ($lastTs !== null && $counter['lastHours'] !== null) {
            $elapsedHours = ($ts - (int)$lastTs) / 3600.0;
            $delta = $totalHours - (float)$counter['lastHours'];
            if ($delta < -0.0001) {
                ++$counter['resetEvents'];
            } elseif ($elapsedHours > 48.0) {
                ++$counter['longGaps'];
            } elseif ($delta >= -0.0001 && $delta <= $elapsedHours + 0.15) {
                $counter['runtimeHoursDelta'] += max(0.0, $delta);
                ++$counter['validIntervals'];
            } else {
                ++$counter['implausibleIntervals'];
            }
        }
        $counter['lastTs'] = $ts;
        $counter['lastHours'] = $totalHours;
    }

    public static function report(array $s): array
    {
        $out = [];
        foreach (['heating', 'dhw'] as $type) {
            $c = $s[$type];
            $n = (int)$c['count'];
            $out[$type] = [
                'cycles' => $n, 'meanDurationMinutes' => $n ? round($c['durationMinutesTotal'] / $n, 1) : null,
                'meanRiseK' => $n ? round($c['riseKTotal'] / $n, 1) : null,
                'dhwDemandAtStartCycles' => $c['demandAtStart'],
                'longerThan60Minutes' => $c['longerThan60Minutes'],
            ];
        }
        $counter = $s['counter'];
        return [
            'schemaVersion' => self::VERSION,
            'status' => (int)$s['nextTs'] >= (int)$s['endTs'] ? 'completed' : 'partial',
            'rangeStart' => $s['startTs'], 'processedUntil' => $s['nextTs'],
            'targetEnd' => $s['endTs'], 'chunks' => $s['chunks'],
            'rawSamplesRead' => $s['rawSamples'],
            'validFlowPoints' => $s['validFlowPoints'], 'missingFlowPoints' => $s['missingFlowPoints'],
            'heating' => $out['heating'], 'dhw' => $out['dhw'],
            'incompleteCycles' => $s['incompleteCycles'],
            'dhwTargetPairs' => $s['dhwTargetPairs'], 'dhwDemandSlots' => $s['dhwDemandSlots'],
            'operatingHoursCounter' => [
                'variableId' => $counter['variableId'],
                'measuredRuntimeHours' => round((float)$counter['runtimeHoursDelta'], 3),
                'validIntervals' => $counter['validIntervals'],
                'resetEvents' => $counter['resetEvents'],
                'implausibleIntervals' => $counter['implausibleIntervals'],
                'longGaps' => $counter['longGaps'],
                'lastMeasurementTs' => $counter['lastTs'],
            ],
            'recentCycles' => array_reverse($s['recentCycles']),
            'note' => '5-Minuten-Auswertung archivierer Roh-Vorlauftemperaturen. Heizzyklen: schneller Vorlaufanstieg (ca. 10 K); WW: staerkerer Anstieg (ca. 20 K). 4-K-Warmwasserhysterese nur als optionales Bedarfssignal, keine alleinige Klassifikation. Zyklen sind Schaetzungen. Betriebsstundenzähler als Differenz zweier valider Stundenzaehlerstaende (keine direkte Ein/Aus-Variable). Keine ermittelte Verdichterleistung, kein Zuschlag zur Hausprognose.'
        ];
    }
}
