<?php

declare(strict_types=1);

/**
 * Temperature-ramp indicators with corroborating HOUSE-POWER pulses, NOT
 * heat-pump compressor submeter readings or on/off times.
 * v2 distinguishes the fast heat-up period from the often much longer
 * hydraulic cooling/plateau trace. Each resampled five-minute value carries
 * its source observation age to prevent interpolation from looking like
 * genuine five-minute raw telemetry.
 */
require_once __DIR__ . '/ElectroThermal.php';
require_once __DIR__ . '/ElectricalFirst.php';
require_once __DIR__ . '/DhwTemperatureEvents.php';
require_once __DIR__ . '/DhwSetpointMode.php';
require_once __DIR__ . '/ThermalRuntimeAudit.php';

final class SEMThermalCycles
{
    public const VERSION = 4;
    public const STEP_SECONDS = 300;

    public static function begin(string $fingerprint, int $from, int $end, int $counterId): array
    {
        return [
            'version' => self::VERSION, 'fingerprint' => $fingerprint,
            'startTs' => $from, 'nextTs' => $from, 'endTs' => $end, 'chunks' => 0,
            'rawSamples' => 0, 'validFlowPoints' => 0, 'missingFlowPoints' => 0,
            'flowFresh5minSlots' => 0, 'flowHeldOver15minSlots' => 0,
            'maxFlowHoldMinutes' => 0.0,
            'heating' => self::emptyCycleStats(), 'dhw' => self::emptyCycleStats(),
            'powerHistory'=>[], 'validPowerPoints'=>0, 'unpairedPowerPoints'=>0,
            'electricalBySeasonDaypart'=>[], 'electricalByOutsideBand'=>[],
            'electricalByOutsideDaypart'=>[],
            'runtimeAudit'=>SEMThermalRuntimeAudit::begin(),
            'incompleteCycles' => 0, 'recentCycles' => [],
            'history' => [], 'active' => null, 'lastSlotTs' => null,
            'dhwPrehistory'=>[], 'dhwReference'=>SEMDhwTemperatureEvents::begin($from),
            'dhwSetpointModes'=>[],
            'dhwDemandSlots' => 0, 'dhwTargetPairs' => 0,
            'settings' => [],
            'counter' => ['variableId' => $counterId, 'lastTs' => null,
                'lastHours' => null, 'runtimeHoursDelta' => 0.0,
                'validIntervals' => 0, 'resetEvents' => 0,
                'implausibleIntervals' => 0, 'longGaps' => 0,
                'recentAnomalies' => []],
        ];
    }

    private static function emptyCycleStats(): array
    {
        return [
            'count' => 0, 'durationMinutesTotal' => 0, 'riseKTotal' => 0.0,
            'rapidRiseKTotal' => 0.0, 'rampMinutesTotal' => 0.0,
            'peakMinutesTotal' => 0.0, 'tailMinutesTotal' => 0.0,
            'confidenceHigh' => 0, 'confidenceMedium' => 0, 'confidenceLow' => 0,
            'demandAtStart' => 0, 'longerThan60Minutes' => 0,
            'electricCorroborated'=>0, 'electricUnmatched'=>0, 'electricUncertain'=>0,
            'electricDurationTotal'=>0.0, 'electricEnergyTotal'=>0.0,
            'electricPowerTotal'=>0.0,
        ];
    }

    /**
     * Consume one five-minute bin. $flowAgeSeconds is the age of the ACTUAL
     * archived FlowC observation; 0 means the bin is backed by a fresh value.
     * The optional argument keeps existing test/helper calls source-compatible.
     */
    public static function addSample(array &$s, int $ts, ?float $flowC, ?float $returnC,
        ?float $dhwC, ?float $targetC, array $config, ?int $flowAgeSeconds = 0,
        ?float $cleanHouseW = null, ?int $powerAgeSeconds = null,
        ?float $outsideC = null, bool $applianceUncertain = false,
        ?int $hotWaterAgeSeconds = null): void
    {
        if (!isset($s['dhwSetpointModes']) || !is_array($s['dhwSetpointModes'])) {
            $s['dhwSetpointModes'] = [];
        }
        SEMDhwSetpointMode::ensure($s['dhwSetpointModes'], $ts);
        $heatingRise = max(4.0, min(18.0, (float)($config['heatingRiseK'] ?? 8.0)));
        $dhwRise = max($heatingRise + 2.0, min(35.0, (float)($config['dhwRiseK'] ?? 16.0)));
        $hysteresis = max(1.0, min(15.0, (float)($config['dhwHysteresisK'] ?? 4.0)));
        $maxMinutes = max(60, min(480, (int)($config['maxCycleMinutes'] ?? 180)));
        // A short, bounded history precedes a thermal rise. The active event
        // only carries its own first 105 minutes of power context; cooldown
        // can take longer and must never be treated as compressor runtime.
        $power = $cleanHouseW !== null && is_finite($cleanHouseW)
            && $cleanHouseW >= 0.0 && $cleanHouseW <= 30000.0
            && $powerAgeSeconds !== null && $powerAgeSeconds >= 0
            && $powerAgeSeconds <= 15*60 ? $cleanHouseW : null;
        if ($power === null) { ++$s['unpairedPowerPoints']; }
        else { ++$s['validPowerPoints']; }
        $s['powerHistory'] = array_values(array_filter($s['powerHistory'],
            static fn(array $p): bool => (int)$p['ts'] >= $ts - 130*60));
        $powerPoint = ['ts'=>$ts,'w'=>$power,'age'=>$powerAgeSeconds,
            'outside'=>$outsideC,'uncertain'=>$applianceUncertain];
        $s['powerHistory'][] = $powerPoint;
        // Independent electric-first detector runs BEFORE any FlowC validity
        // check: missing or old temperatures must not suppress all candidates.
        if (!isset($s['electricalFirst']) || !is_array($s['electricalFirst'])) {
            $s['electricalFirst'] = SEMElectricalFirst::begin($ts);
        }
        SEMElectricalFirst::addSample($s['electricalFirst'], $ts, $power,
            $powerAgeSeconds, $flowC, $flowAgeSeconds, $returnC,
            $dhwC, $hotWaterAgeSeconds, $targetC, $outsideC,
            $applianceUncertain, $config);
        // Independent source-based hot-water reheating detector. Unlike the
        // FlowC ramp detector, it still works with sparse/absent supply data.
        SEMDhwTemperatureEvents::addSample($s['dhwReference'], $ts,
            $dhwC, $hotWaterAgeSeconds, $targetC,
            $flowC, $flowAgeSeconds, $s['powerHistory'], $config);
        if ($dhwC !== null && is_finite($dhwC) && $dhwC >= 10 && $dhwC <= 90
            && $hotWaterAgeSeconds !== null && $hotWaterAgeSeconds >= 0
            && $hotWaterAgeSeconds <= 45*60) {
            $sourceTs=$ts-$hotWaterAgeSeconds;
            if (($s['dhwPrehistory'][count($s['dhwPrehistory'])-1]['ts'] ?? null) !== $sourceTs) {
                $s['dhwPrehistory'][]=['ts'=>$sourceTs,'c'=>$dhwC];
            }
        }
        $s['dhwPrehistory']=array_values(array_filter($s['dhwPrehistory'],
            static fn(array $p): bool => (int)$p['ts'] >= $ts-120*60));
        if (($s['lastSlotTs'] ?? null) !== null && $ts !== (int)$s['lastSlotTs'] + self::STEP_SECONDS) {
            self::finish($s, (int)$s['lastSlotTs'], true, $heatingRise);
            $s['history'] = [];
        }
        $s['lastSlotTs'] = $ts;
        if ($flowC === null || !is_finite($flowC) || $flowC < 10 || $flowC > 90) {
            ++$s['missingFlowPoints'];
            self::finish($s, $ts, true, $heatingRise);
            $s['history'] = [];
            return;
        }
        ++$s['validFlowPoints'];
        $age = max(0, (int)($flowAgeSeconds ?? 0));
        $fresh = $age < self::STEP_SECONDS;
        if ($fresh) { ++$s['flowFresh5minSlots']; }
        if ($age > 15 * 60) { ++$s['flowHeldOver15minSlots']; }
        $s['maxFlowHoldMinutes'] = max($s['maxFlowHoldMinutes'], round($age / 60.0, 1));

        $hasDhwPair = $dhwC !== null && $targetC !== null && is_finite($dhwC)
            && is_finite($targetC) && $dhwC >= 10 && $dhwC <= 90
            && $targetC >= 25 && $targetC <= 75;
        if ($hasDhwPair) {
            ++$s['dhwTargetPairs'];
            if ($dhwC <= $targetC - $hysteresis) { ++$s['dhwDemandSlots']; }
        }
        $needsDhw = $hasDhwPair && $dhwC <= $targetC - $hysteresis;
        $s['history'] = array_values(array_filter($s['history'],
            static fn(array $point): bool => (int)$point['ts'] >= $ts - 40 * 60));
        $prior = $s['history'];
        $s['history'][] = [
            'ts' => $ts, 'flowC' => $flowC, 'dhwDemand' => $needsDhw, 'fresh' => $fresh
        ];

        if (!is_array($s['active']) && count($prior) >= 2) {
            $baseline = null;
            foreach ($prior as $point) {
                if ((int)$point['ts'] < $ts - 35 * 60) { continue; }
                if ($baseline === null || (float)$point['flowC'] < (float)$baseline['flowC']) {
                    $baseline = $point;
                }
            }
            if ($baseline !== null && $flowC - (float)$baseline['flowC'] >= $heatingRise) {
                // A long constant pre-ramp plateau is not heat-pump running time.
                // Use the last observed low point immediately before the rise.
                $onsetTs = (int)$baseline['ts'];
                $sequence = array_values(array_filter($s['history'],
                    static fn(array $p): bool => (int)$p['ts'] >= (int)$baseline['ts']));
                for ($i = 1; $i < count($sequence); ++$i) {
                    if ((float)$sequence[$i]['flowC'] - (float)$sequence[$i-1]['flowC'] >= 0.8
                        && (float)$sequence[$i]['flowC'] >= (float)$baseline['flowC'] + 1.0) {
                        $onsetTs = (int)$sequence[$i-1]['ts'];
                        break;
                    }
                }
                $rampSamples = [];
                foreach ($sequence as $point) {
                    if ((int)$point['ts'] >= $onsetTs && ($point['fresh'] ?? false)) {
                        $rampSamples[(int)$point['ts']] = true;
                    }
                }
                // WW-Ist can already have risen before a sparse FlowC signal
                // crosses the heating threshold. The old implementation used
                // the *late trigger instant* as the WW baseline and therefore
                // misclassified real DHW reheats as space-heating cycles.
                $waterBaseline=null;
                foreach ($s['dhwPrehistory'] as $point) {
                    if ((int)$point['ts'] < $onsetTs-45*60
                        || (int)$point['ts'] > $onsetTs+5*60) { continue; }
                    $waterBaseline=$waterBaseline === null
                        ? (float)$point['c'] : min($waterBaseline,(float)$point['c']);
                }
                $s['active'] = [
                    'startTs' => $onsetTs, 'baselineC' => (float)$baseline['flowC'],
                    'heatingThresholdTs' => $ts,
                    'dhwThresholdTs' => $flowC - (float)$baseline['flowC'] >= $dhwRise
                        && $ts - $onsetTs <= 40 * 60 ? $ts : null,
                    'earlyPeakC' => $flowC,
                    'peakTs' => $ts, 'peakC' => $flowC, 'lastTs' => $ts,
                    'coolBins' => 0, 'dhwDemandAtStart' => (bool)($baseline['dhwDemand'] ?? false) || $needsDhw,
                    'returnDifferenceAtPeakK' => $returnC !== null && is_finite($returnC)
                        ? round($flowC - $returnC, 2) : null,
                    'rampSampleTs' => array_keys($rampSamples),
                    'powerWindow' => array_values(array_filter($s['powerHistory'],
                        static fn(array $p): bool => (int)$p['ts'] >= $onsetTs-75*60)),
                    'electricRiseW' => (float)($config['electricRiseW'] ?? 900.0),
                    'outsideCAtStart' => $outsideC,
                    'hotWaterAtStart' => $waterBaseline ?? ($dhwC !== null && is_finite($dhwC) ? $dhwC : null),
                    'hotWaterMaxFirstHour' => $dhwC !== null && is_finite($dhwC) ? $dhwC : null,
                    'hotWaterLastSourceTs'=>null,
                    'hotWaterRawPoints'=>0,
                    'targetMaxDuringC'=>SEMDhwSetpointMode::validTarget($targetC),
                ];
            }
        }
        if (!is_array($s['active'])) { return; }
        $a = &$s['active'];
        if ($ts <= (int)$a['peakTs'] + 10*60) {
            $a['targetMaxDuringC'] = SEMDhwSetpointMode::maxTarget(
                $a['targetMaxDuringC'] ?? null, $targetC);
        }
        $a['lastTs'] = $ts;
        $rampElapsed = $ts - (int)$a['startTs'];
        if ($rampElapsed <= 105*60 && (($a['powerWindow'][count($a['powerWindow'])-1]['ts'] ?? null) !== $ts)) {
            $a['powerWindow'][] = $powerPoint;
        }
        if ($rampElapsed <= 60*60 && $dhwC !== null && is_finite($dhwC)
            && $dhwC >= 10 && $dhwC <= 90 && $hotWaterAgeSeconds !== null
            && $hotWaterAgeSeconds >= 0 && $hotWaterAgeSeconds <= 45*60) {
            $waterSourceTs=$ts-$hotWaterAgeSeconds;
            if ($waterSourceTs >= (int)$a['startTs']-5*60
                && $waterSourceTs !== ($a['hotWaterLastSourceTs'] ?? null)) {
                $a['hotWaterLastSourceTs']=$waterSourceTs;
                ++$a['hotWaterRawPoints'];
                $a['hotWaterMaxFirstHour'] = max((float)($a['hotWaterMaxFirstHour'] ?? $dhwC), $dhwC);
            }
        }

        if ($rampElapsed <= 40 * 60) {
            $a['earlyPeakC'] = max((float)$a['earlyPeakC'], $flowC);
            if ($a['dhwThresholdTs'] === null && $flowC - (float)$a['baselineC'] >= $dhwRise) {
                $a['dhwThresholdTs'] = $ts;
            }
            if ($fresh && !in_array($ts, $a['rampSampleTs'], true)) {
                $a['rampSampleTs'][] = $ts;
            }
        }
        if ($flowC > (float)$a['peakC']) {
            $a['peakC'] = $flowC;
            $a['peakTs'] = $ts;
            $a['returnDifferenceAtPeakK'] = $returnC !== null && is_finite($returnC)
                ? round($flowC - $returnC, 2) : null;
        }
        $a['coolBins'] = $flowC <= (float)$a['peakC'] - 3.5
            ? (int)$a['coolBins'] + 1 : 0;
        $thermalTraceMinutes = ($ts - (int)$a['startTs']) / 60;
        $finished = (int)$a['coolBins'] >= 2;
        $timeout = $thermalTraceMinutes >= $maxMinutes;
        unset($a);
        if ($finished || $timeout) {
            self::finish($s, $ts, $timeout, $heatingRise);
            $s['history'] = [[
                'ts' => $ts, 'flowC' => $flowC,
                'dhwDemand' => $needsDhw, 'fresh' => $fresh
            ]];
        }
    }

    private static function finish(array &$s, int $endTs, bool $incomplete,
        float $heatingRise): void
    {
        $a = $s['active'];
        if (!is_array($a)) { return; }
        $s['active'] = null;
        $riseK = (float)$a['peakC'] - (float)$a['baselineC'];
        $rapidRise = (float)$a['earlyPeakC'] - (float)$a['baselineC'];
        $dhwTempRiseK = ($a['hotWaterAtStart'] ?? null) !== null
            && ($a['hotWaterMaxFirstHour'] ?? null) !== null
            ? max(0.0, (float)$a['hotWaterMaxFirstHour']-(float)$a['hotWaterAtStart']) : null;
        // Secondary corroboration: a high supply temperature PLUS a real
        // DHW-temperature increase (not simply a nominal setpoint) can confirm
        // water heating despite a smoothed/missing 16K flow transition.
        $dhwCorroborated = (float)$a['peakC'] >= 43.5 && $riseK >= 9.0
            && $dhwTempRiseK !== null && $dhwTempRiseK >= 2.0
            && (int)($a['hotWaterRawPoints'] ?? 0) >= 1;
        $mode = $a['dhwThresholdTs'] !== null || $dhwCorroborated ? 'dhw' : 'heating';
        $setpointMode = $mode === 'dhw'
            ? SEMDhwSetpointMode::classify($a['targetMaxDuringC'] ?? null) : null;
        $rampEndTs = $mode === 'dhw' && $a['dhwThresholdTs'] !== null
            ? (int)$a['dhwThresholdTs'] : (int)$a['heatingThresholdTs'];
        $rampMinutes = max(0.0, ($rampEndTs - (int)$a['startTs']) / 60.0);
        $toPeak = max(0.0, ((int)$a['peakTs'] - (int)$a['startTs']) / 60.0);
        $trace = max(0.0, ($endTs - (int)$a['startTs']) / 60.0);
        $tail = max(0.0, ($endTs - (int)$a['peakTs']) / 60.0);
        if ($incomplete || $riseK < $heatingRise || $trace < 10) {
            ++$s['incompleteCycles'];
            return;
        }
        if ($mode === 'dhw') {
            SEMDhwSetpointMode::record($s['dhwSetpointModes'],
                (int)$a['startTs'], $a['targetMaxDuringC'] ?? null);
        }
        $rampSamples = array_values(array_unique(array_filter(
            array_map('intval', $a['rampSampleTs'] ?? []),
            static fn(int $t): bool => $t >= (int)$a['startTs'] && $t <= $rampEndTs
        )));
        sort($rampSamples, SORT_NUMERIC);
        $largestGap = 0;
        for ($i = 1; $i < count($rampSamples); ++$i) {
            $largestGap = max($largestGap, $rampSamples[$i] - $rampSamples[$i-1]);
        }
        $confidence = count($rampSamples) >= 3 && $largestGap <= 20 * 60
            ? 'high' : (count($rampSamples) >= 2 && $largestGap <= 30 * 60 ? 'medium' : 'low');
        $electric = SEMElectroThermal::evaluate($a['powerWindow'] ?? [],
            (int)$a['startTs'], (int)$a['peakTs'], (float)($a['electricRiseW'] ?? 900.0));
        $stat = &$s[$mode];
        if ($electric['matched'] ?? false) {
            ++$stat['electricCorroborated'];
            $stat['electricDurationTotal'] += (float)$electric['estimatedActiveMinutes'];
            $stat['electricEnergyTotal'] += (float)$electric['estimatedEnergyKWh'];
            $stat['electricPowerTotal'] += (float)$electric['estimatedMeanExcessW'];
            if ($electric['applianceCoverageUncertain']) { ++$stat['electricUncertain']; }
        } else { ++$stat['electricUnmatched']; }
        ++$stat['count'];
        $stat['durationMinutesTotal'] += (int)round($trace);
        $stat['riseKTotal'] += $riseK;
        $stat['rapidRiseKTotal'] += $rapidRise;
        $stat['rampMinutesTotal'] += $rampMinutes;
        $stat['peakMinutesTotal'] += $toPeak;
        $stat['tailMinutesTotal'] += $tail;
        ++$stat['confidence' . ucfirst($confidence)];
        if ($a['dhwDemandAtStart']) { ++$stat['demandAtStart']; }
        if ($trace > 60) { ++$stat['longerThan60Minutes']; }
        unset($stat);
        if (($electric['matched'] ?? false) === true) {
            // v0.3.14: day-aligned counter/house-power comparison is maintained
            // independently from the legacy cycle statistics. Old checkpoints
            // lazily acquire this ledger without forcing a history reset.
            SEMThermalRuntimeAudit::electricCycle($s, $mode, $electric,
                $confidence !== 'low' && !$electric['applianceCoverageUncertain']);
            $buckets = SEMElectroThermal::bucket((int)$a['startTs'], $a['outsideCAtStart'] ?? null);
            foreach (['electricalBySeasonDaypart'=>$buckets['season'].'|'.$buckets['daypart'],
                      'electricalByOutsideBand'=>$buckets['outsideBandStartC'] === null ? null : (string)$buckets['outsideBandStartC'],
                      'electricalByOutsideDaypart'=>$buckets['outsideBandStartC'] === null ? null
                          : $buckets['outsideBandStartC'].'|'.$buckets['daypart']] as $group=>$key) {
                if ($key === null) { continue; }
                $bucketKey = $mode.'|'.$key;
                $b = $s[$group][$bucketKey] ?? ['cycles'=>0, 'totalKWh'=>0.0,'totalMinutes'=>0.0];
                ++$b['cycles'];
                $b['totalKWh'] += (float)$electric['estimatedEnergyKWh'];
                $b['totalMinutes'] += (float)$electric['estimatedActiveMinutes'];
                $b['powerSamples'] = (int)($b['powerSamples'] ?? 0) + 1;
                $b['totalPowerW'] = (float)($b['totalPowerW'] ?? 0.0)
                    + (float)$electric['estimatedMeanExcessW'];
                if ($confidence !== 'low' && !$electric['applianceCoverageUncertain']) {
                    $b['cleanCycles'] = (int)($b['cleanCycles'] ?? 0) + 1;
                    $b['cleanMinutes'] = (float)($b['cleanMinutes'] ?? 0.0)
                        + (float)$electric['estimatedActiveMinutes'];
                    $b['cleanKWh'] = (float)($b['cleanKWh'] ?? 0.0)
                        + (float)$electric['estimatedEnergyKWh'];
                }
                $s[$group][$bucketKey] = $b;
            }
        }
        $s['recentCycles'][] = [
            'startTs' => $a['startTs'], 'endTs' => $endTs, 'mode' => $mode,
            // Legacy field retained, but is a *temperature trace*, NOT runtime.
            'durationMinutes' => (int)round($trace),
            'temperatureTraceMinutes' => (int)round($trace),
            'rampMinutes' => (int)round($rampMinutes),
            'rampToPeakMinutes' => (int)round($toPeak),
            'cooldownAfterPeakMinutes' => (int)round($tail),
            'riseK' => round($riseK, 1),
            'rapidRiseK' => round($rapidRise, 1),
            'peakSupplyC' => round((float)$a['peakC'], 1),
            'returnDifferenceAtPeakK' => $a['returnDifferenceAtPeakK'],
            'dhwDemandAtStart' => (bool)$a['dhwDemandAtStart'],
            'freshRawReadingsOnRamp' => count($rampSamples),
            'confidence' => $confidence,
            'compressorRuntimeMeasured' => false,
            'electricEvidence' => $electric['status'],
            'estimatedElectricalStartTs' => $electric['startTs'] ?? null,
            'estimatedElectricalEndTs' => $electric['endTs'] ?? null,
            'estimatedElectricalDurationMinutes' => $electric['estimatedActiveMinutes'] ?? null,
            'estimatedElectricalEnergyKWh' => $electric['estimatedEnergyKWh'] ?? null,
            'estimatedElectricalPowerW' => $electric['estimatedMeanExcessW'] ?? null,
            'electricalOnsetLagMinutes' => $electric['startLagMinutes'] ?? null,
            'electricApplianceCoverageUncertain' => $electric['applianceCoverageUncertain'] ?? true,
            'estimatedPowerBaselineW' => $electric['baselineW'] ?? null,
            'outsideCAtStart' => $a['outsideCAtStart'] ?? null,
            'dhwTemperatureRiseK' => $dhwTempRiseK,
            'dhwConfirmedByHotWaterRise' => $dhwCorroborated,
            'dhwClassificationMethod'=>$a['dhwThresholdTs'] !== null
                ? 'flow_rise_threshold' : ($dhwCorroborated ? 'archived_hot_water_rise' : 'no_dhw_evidence'),
            'dhwSetpointMode'=>$setpointMode,
            'dhwTargetMaxDuringC'=>$a['targetMaxDuringC'] ?? null,

        ];
        if (count($s['recentCycles']) > 30) {
            $s['recentCycles'] = array_slice($s['recentCycles'], -30);
        }
    }

    private static function appendCounterAnomaly(array &$counter, string $reason,
        int $ts, ?float $last, float $current, ?float $elapsedHours): void
    {
        $counter['recentAnomalies'][] = [
            'atTs' => $ts, 'reason' => $reason,
            'previousHours' => $last === null ? null : round($last, 3),
            'observedHours' => round($current, 3),
            'elapsedHours' => $elapsedHours === null ? null : round($elapsedHours, 3),
        ];
        if (count($counter['recentAnomalies']) > 8) {
            $counter['recentAnomalies'] = array_slice($counter['recentAnomalies'], -8);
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
                self::appendCounterAnomaly($counter,'counter_reset',$ts,(float)$counter['lastHours'],$totalHours,$elapsedHours);
            } elseif ($elapsedHours > 48.0) {
                ++$counter['longGaps'];
                self::appendCounterAnomaly($counter,'gap_over_48_hours',$ts,(float)$counter['lastHours'],$totalHours,$elapsedHours);
            } elseif ($delta >= -0.0001 && $delta <= $elapsedHours + 0.15) {
                $counter['runtimeHoursDelta'] += max(0.0, $delta);
                ++$counter['validIntervals'];
                SEMThermalRuntimeAudit::counterInterval($s, (int)$lastTs, $ts, max(0.0, $delta));
            } else {
                ++$counter['implausibleIntervals'];
                self::appendCounterAnomaly($counter,'implausible_increment',$ts,(float)$counter['lastHours'],$totalHours,$elapsedHours);
            }
        }
        $counter['lastTs'] = $ts;
        $counter['lastHours'] = $totalHours;
    }

    public static function report(array $s): array
    {
        $out = [];
        foreach (['heating','dhw'] as $type) {
            $c = $s[$type];
            $n = (int)$c['count'];
            $out[$type] = [
                'cycles' => $n,
                // Legacy meanDurationMinutes is retained with explicit semantics.
                'meanDurationMinutes' => $n ? round($c['durationMinutesTotal'] / $n, 1) : null,
                'meanTemperatureTraceMinutes' => $n ? round($c['durationMinutesTotal'] / $n, 1) : null,
                'meanRampMinutes' => $n ? round($c['rampMinutesTotal'] / $n, 1) : null,
                'meanRiseToPeakMinutes' => $n ? round($c['peakMinutesTotal'] / $n, 1) : null,
                'meanCooldownAfterPeakMinutes' => $n ? round($c['tailMinutesTotal'] / $n, 1) : null,
                'meanRiseK' => $n ? round($c['riseKTotal'] / $n, 1) : null,
                'meanRapidRiseK' => $n ? round($c['rapidRiseKTotal'] / $n, 1) : null,
                'electricallyCorroboratedCycles' => $c['electricCorroborated'],
                'electricalUnmatchedCycles' => $c['electricUnmatched'],
                'electricalApplianceCoverageUncertainCycles' => $c['electricUncertain'],
                'meanEstimatedElectricalDurationMinutes' => $c['electricCorroborated']
                    ? round($c['electricDurationTotal']/$c['electricCorroborated'],1) : null,
                'meanEstimatedElectricalEnergyKWh' => $c['electricCorroborated']
                    ? round($c['electricEnergyTotal']/$c['electricCorroborated'],3) : null,
                'meanEstimatedElectricalPowerW' => $c['electricCorroborated']
                    ? round($c['electricPowerTotal']/$c['electricCorroborated'],0) : null,
                'totalEstimatedElectricalEnergyKWh' => round($c['electricEnergyTotal'],2),
                'dhwDemandAtStartCycles' => $c['demandAtStart'],
                'longerThan60Minutes' => $c['longerThan60Minutes'],
                'confidence' => [
                    'high' => $c['confidenceHigh'],
                    'medium' => $c['confidenceMedium'],
                    'low' => $c['confidenceLow']
                ],
            ];
        }
        $context = [];
        foreach (['electricalBySeasonDaypart'=>'seasonDaypart',
                  'electricalByOutsideBand'=>'outsideBand',
                  'electricalByOutsideDaypart'=>'outsideDaypart'] as $group=>$label) {
            $context[$label] = [];
            foreach (($s[$group] ?? []) as $key=>$b) {
                $n = (int)($b['cycles'] ?? 0);
                if ($n < 1) { continue; }
                $context[$label][] = ['group'=>$key, 'cycles'=>$n,
                    'meanEstimatedKWh'=>round((float)$b['totalKWh']/$n,3),
                    'meanEstimatedMinutes'=>round((float)$b['totalMinutes']/$n,1),
                    'meanEstimatedPowerW'=>!empty($b['powerSamples'])
                        ? round((float)($b['totalPowerW'] ?? 0) / (int)$b['powerSamples'],0) : null,
                    'cleanCorroboratedCycles'=>(int)($b['cleanCycles'] ?? 0),
                    'meanCleanEstimatedKWh'=>!empty($b['cleanCycles'])
                        ? round((float)($b['cleanKWh'] ?? 0) / (int)$b['cleanCycles'],3) : null,
                    'meanCleanEstimatedMinutes'=>!empty($b['cleanCycles'])
                        ? round((float)($b['cleanMinutes'] ?? 0) / (int)$b['cleanCycles'],1) : null,
                    'evidenceLevel'=>$n>=20 && (int)($b['cleanCycles']??0)>=12
                        ? 'good_sample' : ($n>=8 ? 'limited_sample' : 'few_cycles')];
            }
            usort($context[$label], static fn(array $a, array $b): int =>
                $b['cycles'] <=> $a['cycles']);
        }
        $counter = $s['counter'];
        $audit=SEMThermalRuntimeAudit::report($s);
        $totalFlow = max(1, (int)$s['validFlowPoints']);
        return [
            'schemaVersion' => 1, 'algorithmVersion' => self::VERSION,
            'status' => (int)$s['nextTs'] >= (int)$s['endTs'] ? 'completed' : 'partial',
            'rangeStart' => $s['startTs'], 'processedUntil' => $s['nextTs'],
            'targetEnd' => $s['endTs'], 'chunks' => $s['chunks'],
            'rawSamplesRead' => $s['rawSamples'],
            'validFlowPoints' => $s['validFlowPoints'], 'missingFlowPoints' => $s['missingFlowPoints'],
            'flowFresh5minSlots' => $s['flowFresh5minSlots'],
            'flowFresh5minPercent' => round(100.0*$s['flowFresh5minSlots']/$totalFlow,1),
            'flowHeldOver15minSlots' => $s['flowHeldOver15minSlots'],
            'flowHeldOver15minPercent' => round(100.0*$s['flowHeldOver15minSlots']/$totalFlow,1),
            'maxFlowHoldMinutes' => $s['maxFlowHoldMinutes'],
            'heating' => $out['heating'], 'dhw' => $out['dhw'],
            'electricalCoverage'=>['valid5minSlots'=>$s['validPowerPoints'],
                'missingOrStale5minSlots'=>$s['unpairedPowerPoints'],
                'validPercent'=>round(100.0*$s['validPowerPoints'] / max(1,$s['validPowerPoints']+$s['unpairedPowerPoints']),1)],
            'electricalPatterns'=>$context,
            'electricalFirst' => isset($s['electricalFirst']) && is_array($s['electricalFirst'])
                ? SEMElectricalFirst::report($s['electricalFirst'], (int)$s['startTs'])
                : ['status'=>'not_started', 'candidates'=>0,
                    'coverageNote'=>'Strombasierte Kandidaten werden erst ab dem naechsten neuen Analyseschritt gesammelt.'],
            'dhwSetpointModes'=>SEMDhwSetpointMode::report($s['dhwSetpointModes'] ?? null),
            'rawWindow'=>$s['rawWindow'] ?? null,
            'autoReducedRawWindows'=>(int)($s['autoReducedRawWindows'] ?? 0),
            'dhwTemperatureEvents'=>isset($s['dhwReference']) && is_array($s['dhwReference'])
                ? SEMDhwTemperatureEvents::report($s['dhwReference'],(int)$s['startTs'])
                : ['status'=>'not_started','events'=>0],
            'runtimeValidation'=>$audit,
            'incompleteCycles' => $s['incompleteCycles'],
            'dhwTargetPairs' => $s['dhwTargetPairs'], 'dhwDemandSlots' => $s['dhwDemandSlots'],
            'settings' => $s['settings'] ?? [],
            'operatingHoursCounter' => [
                'variableId' => $counter['variableId'],
                'measuredRuntimeHours' => round((float)$counter['runtimeHoursDelta'], 3),
                'validIntervals' => $counter['validIntervals'],
                'resetEvents' => $counter['resetEvents'],
                'implausibleIntervals' => $counter['implausibleIntervals'],
                'longGaps' => $counter['longGaps'],
                'lastMeasurementTs' => $counter['lastTs'],
                'recentAnomalies' => $counter['recentAnomalies'] ?? [],
            ],
            'recentCycles' => array_reverse($s['recentCycles']),
            'note' => 'v0.3.14: Zusaetzlicher kalendertagbezogener Betriebsstunden-Vergleich (nur Diagnose). Elektrische Evidenz: groessere Hausleistungs-Aenderung in zeitlichem Zusammenhang mit dem Vorlaufanstieg, bereits vorhandene Verbraucher werden falls messbar abgezogen. Das ist KEINE getrennt gemessene Verdichterleistung und kann durch andere Geraete beeinflusst werden. Temperaturen, Jahreszeit und Tageszeit werden nur fuer diagnostische Muster verglichen. Vorlaufanstieg bis zum Erkennungsschwellenwert (meanRampMinutes) ist ein Temperaturindikator, NICHT eine gemessene Verdichterlaufzeit. meanDurationMinutes ist nur die laengere Temperaturspur bis zur Abkuehlung, die oft 100+ min dauert. Reale Rohdatenfrequenz durch flowFresh5minPercent / flowHeldOver15minPercent erkennbar. Betriebsstundensumme nur als Zaehlerstandsdifferenzen. Kein automatischer Zuschlag zur Hausprognose.'
        ];
    }
}
