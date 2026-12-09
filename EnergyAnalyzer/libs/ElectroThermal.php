<?php

declare(strict_types=1);

/**
 * Conservative electrical corroboration of an independently detected thermal ramp.
 * These are NOT submetered compressor readings. House power, optional appliance
 * subtraction and contemporaneous thermal evidence are needed. Never command loads.
 */
final class SEMElectroThermal
{
    public static function evaluate(array $points, int $thermalStart, int $thermalPeak,
        float $minimumRiseW = 900.0): array
    {
        $minimumRiseW = max(400.0, min(3000.0, $minimumRiseW));
        $seen = [];
        foreach ($points as $p) {
            $ts = (int)($p['ts'] ?? 0);
            $w = $p['w'] ?? null;
            $age = $p['age'] ?? null;
            if ($ts < $thermalStart - 75 * 60 || $ts > $thermalStart + 105 * 60
                || !is_numeric($w) || !is_numeric($age)
                || !is_finite((float)$w) || (float)$w < 0 || (float)$w > 30000
                || (int)$age > 15 * 60 || (int)$age < 0) {
                continue;
            }
            $seen[$ts] = ['ts'=>$ts, 'w'=>(float)$w,
                'age'=>(int)$age, 'outside'=>$p['outside'] ?? null,
                'uncertain'=>(bool)($p['uncertain'] ?? false)];
        }
        ksort($seen, SORT_NUMERIC);
        $points = array_values($seen);
        $prior = [];
        foreach ($points as $p) {
            if ($p['ts'] >= $thermalStart - 70 * 60 && $p['ts'] <= $thermalStart - 10 * 60) {
                $prior[] = $p['w'];
            }
        }
        if (count($prior) < 3) {
            return ['status'=>'insufficient_power_baseline', 'matched'=>false,
                'validPoints'=>count($points)];
        }
        sort($prior, SORT_NUMERIC);
        // Lower quartile excludes incidental background consumer spikes without
        // claiming that all the baseline load is known.
        $base = (float)$prior[(int)floor((count($prior) - 1) * 0.25)];
        $onLevel = $base + $minimumRiseW;
        $offLevel = $base + max(250.0, $minimumRiseW * 0.48);
        $firstLimit = $thermalStart + 25 * 60;
        $firstAllowed = $thermalStart - 25 * 60;
        $window = array_values(array_filter($points, static fn(array $p): bool =>
            $p['ts'] >= $thermalStart - 30 * 60 && $p['ts'] <= $thermalStart + 105 * 60));
        if (count($window) < 5) {
            return ['status'=>'insufficient_power_window','matched'=>false,
                'validPoints'=>count($window),'baselineW'=>round($base, 1)];
        }
        $segments = [];
        $active = null;
        $lastTs = null;
        foreach ($window as $point) {
            $ts = $point['ts'];
            if ($lastTs !== null && $ts - $lastTs > 10 * 60) {
                if ($active !== null) {
                    $active['endedByGap'] = true;
                    $segments[] = $active;
                    $active = null;
                }
            }
            $lastTs = $ts;
            $above = $point['w'] >= $onLevel;
            if ($active === null && $above && $ts <= $firstLimit && $ts >= $firstAllowed) {
                $active = ['startTs'=>$ts,'lastHighTs'=>$ts,'highBins'=>1,
                    'samples'=>[$point], 'lowBins'=>0,'endedByGap'=>false,
                    'complete'=>false];
            } elseif ($active !== null) {
                if ($above) {
                    $active['lastHighTs'] = $ts;
                    ++$active['highBins'];
                    $active['lowBins'] = 0;
                } elseif ($point['w'] <= $offLevel) {
                    ++$active['lowBins'];
                } else {
                    $active['lowBins'] = 0;
                }
                $active['samples'][] = $point;
                if ($active['lowBins'] >= 2) {
                    $active['complete'] = true;
                    $segments[] = $active;
                    $active = null;
                }
            }
        }
        if ($active !== null) { $segments[] = $active; }
        $matches = [];
        foreach ($segments as $seg) {
            $lengthM = (($seg['lastHighTs'] - $seg['startTs']) / 60) + 5.0;
            if ($seg['highBins'] < 2 || $lengthM < 10 || $lengthM > 120 || !$seg['complete'] || $seg['endedByGap']) {
                continue;
            }
            // Corroboration: electrical start must be near temperature ramp;
            // a large unrelated appliance pulse later in the trace is rejected.
            if ($seg['startTs'] < $thermalStart - 25*60 || $seg['startTs'] > $thermalStart + 25*60) {
                continue;
            }
            if ($seg['lastHighTs'] < $thermalStart - 5*60) { continue; }
            $energyWh = 0.0;
            $sumExcess = 0.0;
            $count = 0;
            $peakExcess = 0.0;
            $uncertain = false;
            foreach ($seg['samples'] as $point) {
                if ($point['ts'] > $seg['lastHighTs'] || $point['ts'] < $seg['startTs']) { continue; }
                $excess = max(0.0, $point['w'] - $base);
                $energyWh += $excess * (5.0 / 60.0);
                $sumExcess += $excess;
                $peakExcess = max($peakExcess, $excess);
                $uncertain = $uncertain || $point['uncertain'];
                ++$count;
            }
            if ($count < 2 || $energyWh < 75 || $energyWh > 14000) { continue; }
            $matches[] = [
                'status'=>'electrical_correlated', 'matched'=>true,
                'baselineW'=>round($base, 1),
                'startTs'=>$seg['startTs'],
                'endTs'=>$seg['lastHighTs'] + 300,
                'startLagMinutes'=>round(($seg['startTs'] - $thermalStart)/60.0, 1),
                'estimatedActiveMinutes'=>round($lengthM, 1),
                'estimatedEnergyKWh'=>round($energyWh / 1000.0, 3),
                'estimatedMeanExcessW'=>round($sumExcess/max(1,$count), 1),
                'estimatedPeakExcessW'=>round($peakExcess, 1),
                'applianceCoverageUncertain'=>$uncertain,
                'freshPowerBins'=>$count,
                'validPoints'=>count($points),
            ];
        }
        if ($matches === []) {
            return ['status'=>'no_correlated_power_pulse', 'matched'=>false,
                'baselineW'=>round($base, 1),'validPoints'=>count($points)];
        }
        // Prefer temporal alignment, rather than automatically taking the largest
        // power event (which might be a cooker or another unrelated consumer).
        usort($matches, static fn(array $a, array $b): int =>
            abs((float)$a['startLagMinutes']) <=> abs((float)$b['startLagMinutes']));
        return $matches[0];
    }

    public static function bucket(int $timestamp, ?float $outsideC): array
    {
        $month = (int)date('n', $timestamp);
        $hour = (int)date('G', $timestamp);
        $season = match (true) {
            $month === 12 || $month <= 2 => 'Winter',
            $month <= 5 => 'Fruehling',
            $month <= 8 => 'Sommer',
            default => 'Herbst'
        };
        $part = match (true) {
            $hour < 6 => 'Nacht', $hour < 11 => 'Morgen',
            $hour < 17 => 'Tag', default => 'Abend'
        };
        $band = $outsideC === null || !is_finite($outsideC) ? null
            : max(-20, min(35, (int)floor($outsideC / 5.0) * 5));
        return ['season'=>$season, 'daypart'=>$part, 'outsideBandStartC'=>$band];
    }
}
