<?php

declare(strict_types=1);

/**
 * Independent, conservative electricity-first pulse detection.
 *
 * A house-power pulse is NOT proof of compressor operation. Pulses are always
 * called candidates; only a time-matched, actually observed temperature trace
 * can classify them as probable space-heating or DHW events.
 *
 * Maintains bounded rolling five-minute windows and aggregates; no raw archive
 * data is retained. A v0.3.15 heat-cycle checkpoint can acquire this state
 * lazily without resetting the existing thermal analysis.
 */
final class SEMElectricalFirst
{
    public const SCHEMA = 1;
    private const STEP = 300;

    public static function begin(int $ts): array
    {
        return [
            'schemaVersion'=>self::SCHEMA,
            'observedFromTs'=>$ts, 'observedUntilTs'=>$ts,
            'lastTs'=>null, 'validPowerSlots'=>0, 'missingPowerSlots'=>0,
            'candidates'=>0, 'probableHeating'=>0, 'probableDhw'=>0,
            'unclassified'=>0, 'uncertainApplianceCandidates'=>0,
            'rejectedIncomplete'=>0, 'withObservedFlow'=>0,
            'active'=>null, 'powerHistory'=>[], 'thermalHistory'=>[], 'pending'=>[],
            'recentCandidates'=>[], 'bySeasonDaypart'=>[], 'byOutsideBand'=>[]
        ];
    }

    public static function addSample(array &$s, int $ts, ?float $houseW, ?int $powerAgeSeconds,
        ?float $flowC, ?int $flowAgeSeconds, ?float $returnC,
        ?float $hotWaterC, ?int $hotWaterAgeSeconds, ?float $hotWaterTargetC,
        ?float $outsideC, bool $loadsUncertain, array $cfg): void
    {
        if (!isset($s['schemaVersion'])) { $s = self::begin($ts); }
        $minRise = max(400.0, min(3000.0, (float)($cfg['electricRiseW'] ?? 900)));
        $s['observedUntilTs'] = $ts;
        if ($s['lastTs'] !== null && $ts !== (int)$s['lastTs'] + self::STEP) {
            if ($s['active'] !== null) { ++$s['rejectedIncomplete']; }
            $s['active'] = null;
            $s['powerHistory'] = [];
            $s['thermalHistory'] = [];
            // Preserve pending events only if there are no gaps in their
            // following thermal window; otherwise mark them unclassified.
            foreach ($s['pending'] as $candidate) {
                self::complete($s, $candidate, $cfg, true);
            }
            $s['pending'] = [];
        }
        $s['lastTs'] = $ts;
        $power = ($houseW !== null && is_finite($houseW) && $houseW >= 0.0
            && $houseW <= 30000.0 && $powerAgeSeconds !== null
            && $powerAgeSeconds >= 0 && $powerAgeSeconds <= 900)
            ? $houseW : null;
        if ($power === null) { ++$s['missingPowerSlots']; }
        else { ++$s['validPowerSlots']; }

        // The observation timestamp, rather than a carried-forward five-minute
        // grid value, determines whether a thermally supported classification
        // is possible. Repeated held points do not create false observations.
        $validFlow = $flowC !== null && is_finite($flowC) && $flowC >= 10 && $flowC <= 90;
        $flowSourceTs = $validFlow && $flowAgeSeconds !== null && $flowAgeSeconds >= 0
            ? $ts - $flowAgeSeconds : null;
        $validDhw = $hotWaterC !== null && is_finite($hotWaterC)
            && $hotWaterC >= 10 && $hotWaterC <= 90;
        $dhwSourceTs = $validDhw && $hotWaterAgeSeconds !== null && $hotWaterAgeSeconds >= 0
            ? $ts - $hotWaterAgeSeconds : null;
        $s['thermalHistory'][] = [
            'ts'=>$ts, 'flow'=>$validFlow ? $flowC : null, 'flowSourceTs'=>$flowSourceTs,
            'return'=>$returnC !== null && is_finite($returnC) ? $returnC : null,
            'dhw'=>$validDhw ? $hotWaterC : null, 'dhwSourceTs'=>$dhwSourceTs,
            'target'=>$hotWaterTargetC
        ];
        $s['thermalHistory'] = array_values(array_filter($s['thermalHistory'],
            static fn(array $p): bool => (int)$p['ts'] >= $ts - 180 * 60));

        // Classify once the power pulse has ended and there has been time to
        // observe a possible delayed flow / hot-water temperature response.
        $waiting = [];
        foreach ($s['pending'] as $candidate) {
            if ($ts >= (int)$candidate['endTs'] + 15 * 60) {
                self::complete($s, $candidate, $cfg, false);
            } else { $waiting[] = $candidate; }
        }
        $s['pending'] = $waiting;

        $prior = array_values(array_filter($s['powerHistory'],
            static fn(array $p): bool => (int)$p['ts'] >= $ts - 55 * 60 && $p['w'] !== null));
        $s['powerHistory'][] = ['ts'=>$ts, 'w'=>$power];
        $s['powerHistory'] = array_values(array_filter($s['powerHistory'],
            static fn(array $p): bool => (int)$p['ts'] >= $ts - 60 * 60));

        if ($s['active'] === null) {
            if ($power === null || count($prior) < 3) { return; }
            $values = array_column($prior, 'w');
            sort($values, SORT_NUMERIC);
            $base = (float)$values[(int)floor((count($values)-1) * 0.25)];
            // Require at least one nearby non-high value. Otherwise a pulse
            // that started before the observation window is not a new start.
            $recentLow = false;
            foreach ($prior as $p) {
                if ($p['ts'] >= $ts - 15*60 && $p['w'] <= $base + $minRise * .45) {
                    $recentLow = true;
                }
            }
            if (!$recentLow || $power < $base + $minRise) { return; }
            $s['active'] = [
                'startTs'=>$ts, 'baselineW'=>$base, 'thresholdW'=>$minRise,
                'lastHighTs'=>$ts, 'highBins'=>1, 'lowBins'=>0, 'missingBins'=>0,
                'sumExcessWh'=>max(0.0, $power-$base) * self::STEP / 3600,
                'peakRiseW'=>max(0.0, $power-$base),
                'uncertain'=>$loadsUncertain,
                'outsideC'=>$outsideC, 'freshPowerBins'=>(int)($powerAgeSeconds < 300)
            ];
            return;
        }
        $a = &$s['active'];
        if ($ts - (int)$a['startTs'] > 120 * 60) {
            ++$s['rejectedIncomplete'];
            $s['active'] = null;
            return;
        }
        if ($power === null) {
            ++$a['missingBins'];
            if ($a['missingBins'] >= 2) {
                ++$s['rejectedIncomplete'];
                $s['active'] = null;
            }
            return;
        }
        $a['missingBins'] = 0;
        $a['uncertain'] = $a['uncertain'] || $loadsUncertain;
        if ($powerAgeSeconds < 300) { ++$a['freshPowerBins']; }
        $excess = max(0.0, $power - (float)$a['baselineW']);
        if ($excess >= $minRise * .48) {
            $a['lastHighTs'] = $ts;
            $a['lowBins'] = 0;
            if ($excess >= $minRise) { ++$a['highBins']; }
            $a['sumExcessWh'] += $excess * self::STEP / 3600;
            $a['peakRiseW'] = max($a['peakRiseW'], $excess);
            return;
        }
        ++$a['lowBins'];
        if ($a['lowBins'] < 2) { return; }
        $durationMin = ((int)$a['lastHighTs'] - (int)$a['startTs']) / 60 + 5;
        if ($durationMin >= 10 && $durationMin <= 120
            && $a['highBins'] >= 2 && $a['sumExcessWh'] >= 75
            && $a['freshPowerBins'] >= 1) {
            $candidate = [
                'startTs'=>$a['startTs'],
                'endTs'=>(int)$a['lastHighTs'] + self::STEP,
                'durationMinutes'=>round($durationMin,1),
                'baselineW'=>round((float)$a['baselineW'],1),
                'peakRiseW'=>round((float)$a['peakRiseW'],1),
                'energyKWh'=>round((float)$a['sumExcessWh']/1000,3),
                'estimatedMeanExcessW'=>round((float)$a['sumExcessWh'] * 60 / $durationMin,1),
                'outsideC'=>$a['outsideC'],
                'applianceCoverageUncertain'=>$a['uncertain'],
                'freshPowerBins'=>$a['freshPowerBins']
            ];
            $s['pending'][] = $candidate;
        } else { ++$s['rejectedIncomplete']; }
        unset($a);
        $s['active'] = null;
    }

    private static function complete(array &$s, array $candidate, array $cfg, bool $gap): void
    {
        ++$s['candidates'];
        if ($candidate['applianceCoverageUncertain']) { ++$s['uncertainApplianceCandidates']; }
        $start = (int)$candidate['startTs'];
        $end = (int)$candidate['endTs'];
        $flowPoints = [];
        $dhwPoints = [];
        $returnAtPeak = null;
        foreach ($s['thermalHistory'] as $p) {
            if ($p['ts'] < $start-40*60 || $p['ts'] > $end+20*60) { continue; }
            $sourceTs = $p['flowSourceTs'];
            if ($sourceTs !== null && $sourceTs >= $start-40*60
                && $sourceTs <= $end+20*60 && $p['flow'] !== null) {
                $flowPoints[$sourceTs] = $p['flow'];
            }
            $dhwSourceTs = $p['dhwSourceTs'];
            if ($dhwSourceTs !== null && $dhwSourceTs >= $start-40*60
                && $dhwSourceTs <= $end+20*60 && $p['dhw'] !== null) {
                $dhwPoints[$dhwSourceTs] = $p['dhw'];
            }
        }
        ksort($flowPoints, SORT_NUMERIC);
        ksort($dhwPoints, SORT_NUMERIC);
        $before = [];
        $during = [];
        foreach ($flowPoints as $t=>$v) {
            if ((int)$t <= $start+5*60) { $before[] = (float)$v; }
            if ((int)$t >= $start-5*60 && (int)$t <= $end+20*60) { $during[]=(float)$v; }
        }
        $baseFlow = $before ? min($before) : null;
        $peakFlow = $during ? max($during) : null;
        $flowRise = $baseFlow !== null && $peakFlow !== null
            ? max(0.0, $peakFlow-$baseFlow) : null;
        $dhwBefore = [];
        $dhwDuring = [];
        foreach ($dhwPoints as $t=>$v) {
            if ((int)$t <= $start+5*60) { $dhwBefore[] = (float)$v; }
            if ((int)$t >= $start && (int)$t <= $end+20*60) { $dhwDuring[] = (float)$v; }
        }
        $dhwRise = $dhwBefore && $dhwDuring
            ? max(0.0, max($dhwDuring)-min($dhwBefore)) : null;
        $flowEvidence = !$gap && $baseFlow !== null && $peakFlow !== null
            && count($flowPoints) >= 2;
        $heatingThreshold = max(3.0,min(9.0,(float)($cfg['heatingRiseK'] ?? 8)*0.55));
        $dhwThreshold = max(8.0,min(18.0,(float)($cfg['dhwRiseK'] ?? 16)*0.65));
        $mode = 'unclassified';
        $reason = $gap ? 'data_gap' : 'no_timely_thermal_support';
        if ($flowEvidence) {
            ++$s['withObservedFlow'];
            if ($flowRise !== null && $flowRise >= $dhwThreshold
                && $peakFlow >= 44.5 && $dhwRise !== null && $dhwRise >= 1.0) {
                $mode='probable_dhw'; $reason='supply_and_hot_water_rise';
                ++$s['probableDhw'];
            } elseif ($flowRise !== null && $flowRise >= $heatingThreshold && $peakFlow < 45.0) {
                $mode='probable_heating'; $reason='supply_rise_near_power_pulse';
                ++$s['probableHeating'];
            }
        }
        if ($mode === 'unclassified') { ++$s['unclassified']; }
        $candidate['mode'] = $mode;
        $candidate['classificationReason'] = $reason;
        $candidate['observedFlowPoints'] = count($flowPoints);
        $candidate['observedDhwPoints'] = count($dhwPoints);
        $candidate['supplyRiseK'] = $flowRise !== null ? round($flowRise,1) : null;
        $candidate['peakSupplyC'] = $peakFlow !== null ? round($peakFlow,1) : null;
        $candidate['dhwRiseK'] = $dhwRise !== null ? round($dhwRise,1) : null;
        $candidate['isCompressorMeasurement'] = false;
        $s['recentCandidates'][] = $candidate;
        if (count($s['recentCandidates']) > 24) {
            $s['recentCandidates']=array_slice($s['recentCandidates'],-24);
        }
        $bucket = SEMElectroThermal::bucket($start,
            is_numeric($candidate['outsideC']) ? (float)$candidate['outsideC'] : null);
        $groups = [
            'bySeasonDaypart' => $bucket['season'].'|'.$bucket['daypart'],
            'byOutsideBand' => $bucket['outsideBandStartC'] === null
                ? null : (string)$bucket['outsideBandStartC']
        ];
        foreach ($groups as $field=>$label) {
            if ($label === null) { continue; }
            $key = $mode.'|'.$label;
            $b = $s[$field][$key] ?? ['count'=>0,'energyKWh'=>0.0,'durationMinutes'=>0.0];
            ++$b['count'];
            $b['energyKWh'] += (float)$candidate['energyKWh'];
            $b['durationMinutes'] += (float)$candidate['durationMinutes'];
            $s[$field][$key] = $b;
        }
    }

    public static function report(array $s, int $analysisRangeStart): array
    {
        $first = (int)($s['observedFromTs'] ?? $analysisRangeStart);
        $last = (int)($s['observedUntilTs'] ?? $first);
        $patterns = [];
        foreach (['bySeasonDaypart','byOutsideBand'] as $name) {
            $patterns[$name] = [];
            foreach (($s[$name] ?? []) as $key=>$b) {
                $n = (int)($b['count'] ?? 0);
                if (!$n) { continue; }
                $patterns[$name][] = [
                    'group'=>$key, 'candidates'=>$n,
                    'meanEstimatedKWh'=>round((float)$b['energyKWh']/$n,3),
                    'meanEstimatedMinutes'=>round((float)$b['durationMinutes']/$n,1)
                ];
            }
            usort($patterns[$name], static fn(array $a,array $b):int=>
                $b['candidates']<=>$a['candidates']);
        }
        return [
            'status'=>'diagnostic_only',
            'observedFromTs'=>$first, 'observedUntilTs'=>$last,
            'historicalCoverageIncomplete'=>$first > $analysisRangeStart + self::STEP,
            'coverageNote'=>$first > $analysisRangeStart + self::STEP
                ? 'Strombasierte Erkennung wurde in eine laufende 5-Minuten-Analyse eingefuegt: aeltere Abschnitte wurden NICHT nachtraeglich analysiert. Fuer gesamte Historie optional NUR Zyklenanalyse neu starten.'
                : 'Strombasierte Kandidaten werden seit Beginn der 5-Minuten-Analyse erfasst.',
            'powerValid5minSlots'=>(int)($s['validPowerSlots'] ?? 0),
            'powerMissing5minSlots'=>(int)($s['missingPowerSlots'] ?? 0),
            'candidates'=>(int)($s['candidates'] ?? 0),
            'probableHeating'=>(int)($s['probableHeating'] ?? 0),
            'probableDhw'=>(int)($s['probableDhw'] ?? 0),
            'unclassified'=>(int)($s['unclassified'] ?? 0),
            'withObservedFlow'=>(int)($s['withObservedFlow'] ?? 0),
            'uncertainApplianceCandidates'=>(int)($s['uncertainApplianceCandidates'] ?? 0),
            'rejectedIncomplete'=>(int)($s['rejectedIncomplete'] ?? 0),
            'recentCandidates'=>array_reverse($s['recentCandidates'] ?? []),
            'patterns'=>$patterns,
            'note'=>'Nur elektrische Leistungsimpulse aus bereinigtem Hausverbrauch. Heizen/WW nur als wahrscheinlich bei passendem archivierten thermischen Verlauf; keine gemessenen Verdichterstarts, keine automatische Zuschaltung zur Hausprognose.'
        ];
    }
}
