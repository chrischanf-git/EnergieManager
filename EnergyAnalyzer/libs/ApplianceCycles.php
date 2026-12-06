<?php

declare(strict_types=1);

/**
 * Read-only, 1-minute-resolution state machine for washer / dryer electricity profiles.
 * This is a statistical detector, not a program-finished signal and not a controller.
 * The caller persists only bounded state and summary data between small archive scans.
 */
final class SEMApplianceCycles
{
    public static function emptyDetector(): array
    {
        return ['pending' => [], 'active' => null];
    }

    public static function emptyStatistics(): array
    {
        return [
            'cycles' => 0, 'energyWh' => 0.0, 'durationMinutes' => 0.0,
            'maxEnergyWh' => 0.0, 'maxDurationMinutes' => 0, 'peakPowerW' => 0.0,
            'startHourBins' => [], 'phaseEnergyWh' => [], 'examples' => [],
            'discardedTooShort' => 0, 'discardedIncomplete' => 0, 'discardedTooLong' => 0,
            'missingMinutes' => 0, 'validMinutes' => 0,
        ];
    }

    /**
     * Advance exactly one minute. Data gaps cancel incomplete runs, never conclude them.
     * @return array|null Completed cycle, including start/end, energy and 15-minute load shape.
     */
    public static function advance(array &$state, ?float $powerW, int $minuteTs, array $config, array &$stats): ?array
    {
        if (!isset($state['pending']) || !array_key_exists('active', $state)) {
            $state = self::emptyDetector();
        }
        if ($powerW === null || !is_finite($powerW) || $powerW < 0.0 || $powerW > $config['absoluteMaxW']) {
            $stats['missingMinutes']++;
            if ($state['active'] !== null) {
                $stats['discardedIncomplete']++;
            }
            $state = self::emptyDetector();
            return null;
        }
        ++$stats['validMinutes'];
        $activeThresholdW = (float)$config['startW'];
        $startHold = (int)$config['startHoldMinutes'];
        if ($state['active'] === null) {
            if ($powerW < $activeThresholdW) {
                $state['pending'] = [];
                return null;
            }
            $state['pending'][] = ['ts' => $minuteTs, 'w' => $powerW];
            if (count($state['pending']) < $startHold) {
                return null;
            }
            $first = $state['pending'][0];
            $state['active'] = [
                'startTs' => (int)$first['ts'], 'lastActiveEndTs' => 0,
                'energyWh' => 0.0, 'lastActiveEnergyWh' => 0.0,
                'peakW' => 0.0, 'idleMinutes' => 0, 'phaseEnergyWh' => [],
                'lastActivePhaseWh' => []
            ];
            foreach ($state['pending'] as $entry) {
                self::accumulate($state['active'], (int)$entry['ts'], (float)$entry['w'], $activeThresholdW);
            }
            $state['pending'] = [];
            return null;
        }
        $active = &$state['active'];
        self::accumulate($active, $minuteTs, $powerW, $activeThresholdW);
        $elapsed = (int)($minuteTs - $active['startTs']);
        if ($elapsed > ((int)$config['maxCycleMinutes'] + (int)$config['stopIdleMinutes']) * 60) {
            ++$stats['discardedTooLong'];
            unset($active);
            $state = self::emptyDetector();
            return null;
        }
        if ((int)$active['idleMinutes'] < (int)$config['stopIdleMinutes']) {
            unset($active);
            return null;
        }
        $end = (int)$active['lastActiveEndTs'];
        $durationMin = max(0, (int)round(($end - (int)$active['startTs']) / 60));
        $energyWh = (float)$active['lastActiveEnergyWh'];
        $result = [
            'startTs' => (int)$active['startTs'], 'endTs' => $end,
            'durationMinutes' => $durationMin, 'energyWh' => round($energyWh, 3),
            'peakW' => (float)$active['peakW'],
            'phaseEnergyWh' => $active['lastActivePhaseWh'],
        ];
        unset($active);
        $state = self::emptyDetector();
        if ($durationMin > (int)$config['maxCycleMinutes']) {
            ++$stats['discardedTooLong'];
            return null;
        }
        if ($durationMin < (int)$config['minCycleMinutes'] || $energyWh < (float)$config['minCycleEnergyWh']) {
            ++$stats['discardedTooShort'];
            return null;
        }
        self::addCycle($stats, $result);
        return $result;
    }

    private static function accumulate(array &$active, int $ts, float $w, float $threshold): void
    {
        $active['energyWh'] += $w / 60.0;
        $active['peakW'] = max($active['peakW'], $w);
        $phase = (string) min(63, intdiv(max(0, $ts - (int)$active['startTs']), 900));
        $active['phaseEnergyWh'][$phase] = ($active['phaseEnergyWh'][$phase] ?? 0.0) + $w / 60.0;
        if ($w >= $threshold) {
            $active['idleMinutes'] = 0;
            $active['lastActiveEndTs'] = $ts + 60;
            $active['lastActiveEnergyWh'] = $active['energyWh'];
            $active['lastActivePhaseWh'] = $active['phaseEnergyWh'];
        } else {
            ++$active['idleMinutes'];
        }
    }

    private static function addCycle(array &$stats, array $cycle): void
    {
        ++$stats['cycles'];
        $stats['energyWh'] += $cycle['energyWh'];
        $stats['durationMinutes'] += $cycle['durationMinutes'];
        $stats['maxEnergyWh'] = max($stats['maxEnergyWh'], $cycle['energyWh']);
        $stats['maxDurationMinutes'] = max($stats['maxDurationMinutes'], $cycle['durationMinutes']);
        $stats['peakPowerW'] = max($stats['peakPowerW'], $cycle['peakW']);
        $weekdayGroup = (int)date('N', $cycle['startTs']) >= 6 ? 'weekend' : 'weekday';
        $key = $weekdayGroup . '|' . sprintf('%02d', (int)date('G', $cycle['startTs']));
        if (!isset($stats['startHourBins'][$key])) {
            $stats['startHourBins'][$key] = ['count' => 0, 'energyWh' => 0.0, 'durationMinutes' => 0.0];
        }
        ++$stats['startHourBins'][$key]['count'];
        $stats['startHourBins'][$key]['energyWh'] += $cycle['energyWh'];
        $stats['startHourBins'][$key]['durationMinutes'] += $cycle['durationMinutes'];
        foreach ($cycle['phaseEnergyWh'] as $slot => $wh) {
            $stats['phaseEnergyWh'][(string)$slot] = ($stats['phaseEnergyWh'][(string)$slot] ?? 0.0) + $wh;
        }
        $stats['examples'][] = [
            'startTs' => $cycle['startTs'], 'endTs' => $cycle['endTs'],
            'durationMinutes' => $cycle['durationMinutes'], 'energyKWh' => round($cycle['energyWh'] / 1000.0, 3)
        ];
        if (count($stats['examples']) > 25) {
            $stats['examples'] = array_slice($stats['examples'], -25);
        }
    }

    public static function report(array $stats): array
    {
        $n = (int)$stats['cycles'];
        $bins = [];
        foreach ($stats['startHourBins'] as $key => $bucket) {
            $bins[$key] = [
                'cycles' => $bucket['count'],
                'meanEnergyKWh' => round($bucket['energyWh'] / max(1, $bucket['count']) / 1000.0, 3),
                'meanDurationMinutes' => round($bucket['durationMinutes'] / max(1, $bucket['count']), 1)
            ];
        }
        ksort($bins);
        $shape = [];
        foreach ($stats['phaseEnergyWh'] as $slot => $energyWh) {
            $shape[$slot] = round($energyWh / max(1, $n) * 4.0, 1); // W mean over a 15-minute phase, including absent tail as zero
        }
        ksort($shape, SORT_NUMERIC);
        return [
            'cycles' => $n, 'meanEnergyKWh' => $n > 0 ? round($stats['energyWh'] / $n / 1000.0, 3) : null,
            'meanDurationMinutes' => $n > 0 ? round($stats['durationMinutes'] / $n, 1) : null,
            'maxEnergyKWh' => round($stats['maxEnergyWh'] / 1000.0, 3),
            'peakPowerW' => round($stats['peakPowerW'], 1),
            'startHourBins' => $bins, 'averagePowerShape15mW' => $shape,
            'recentCycles' => $stats['examples'],
            'discardedTooShort' => $stats['discardedTooShort'],
            'discardedIncomplete' => $stats['discardedIncomplete'],
            'discardedTooLong' => $stats['discardedTooLong'],
            'validMinutes' => $stats['validMinutes'], 'missingMinutes' => $stats['missingMinutes']
        ];
    }
}
