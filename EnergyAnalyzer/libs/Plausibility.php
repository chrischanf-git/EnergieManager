<?php

declare(strict_types=1);

/**
 * Conservative quality check for standard archive samples (not counter variables).
 * All values passed to this helper are already converted to their real units.
 * No archive records are modified; suspect aggregates are verified using bounded raw queries.
 */
final class SEMArchivePlausibility
{
    /** [min, max, isolated hour delta, isolated raw delta, max within-hour spread]. */
    private const DEFAULTS = [
        'HousePower' => [0, 30000, 9500, 9500, 30000],
        'WallboxPower' => [0, 23000, 12000, 11000, 25000],
        // Grid can be signed (+ imported, - exported) or import-only.
        'GridPower' => [-30000, 30000, 18000, 15000, 60000],
        // Real heating intervals and intermittent motor load are normal for these devices.
        'WasherPower' => [0, 5000, 5000, 4500, 5500],
        'DryerPower' => [0, 5000, 5000, 4500, 5500],
        'PvPower' => [0, 40000, 18000, 15000, 40000],
        'OutsideC' => [-55, 65, 12, 9, 20],
        'HotWaterC' => [10, 90, 14, 8, 18],
        'HotWaterTargetC' => [10, 90, 18, 8, 12],
        'FlowC' => [0, 95, 20, 12, 27],
        'ReturnC' => [0, 95, 20, 12, 27],
        'BydSoc' => [0, 100, 75, 35, 101],
        'BydPower' => [-20000, 20000, 16000, 14000, 40001],
        'EcoSoc' => [0, 100, 75, 35, 101],
        'EcoPower' => [-20000, 20000, 16000, 14000, 40001]
    ];

    public static function defaults(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $role => $vals) {
            $out[$role] = self::makeRule($vals);
        }
        return $out;
    }

    public static function makeRule(array $values): array
    {
        return [
            'min' => (float)$values[0],
            'max' => (float)$values[1],
            'hourSpike' => (float)$values[2],
            'rawSpike' => (float)$values[3],
            'hourSpread' => (float)$values[4]
        ];
    }

    public static function ruleFor(string $role, array $custom): array
    {
        $defaults = self::defaults();
        return $custom[$role] ?? $defaults[$role];
    }

    public static function isInRange(float $v, array $rule): bool
    {
        return is_finite($v) && $v >= $rule['min'] && $v <= $rule['max'];
    }

    /**
     * Returns why an hourly aggregate deserves raw verification, otherwise null.
     * Extreme raw Min/Max trigger a check even if the hourly Avg is still reasonable.
     */
    public static function aggregateIssue(array $row, float $value, float $scale, array $rule, ?float $previous, ?float $next): ?string
    {
        if (!self::isInRange($value, $rule)) {
            return 'hour_average_out_of_range';
        }
        $min = $row['Min'] ?? null;
        $max = $row['Max'] ?? null;
        if (is_numeric($min) && is_numeric($max)) {
            $a = (float)$min * $scale;
            $b = (float)$max * $scale;
            $low = min($a, $b);
            $high = max($a, $b);
            if (!self::isInRange($low, $rule) || !self::isInRange($high, $rule)) {
                return 'hour_raw_extreme';
            }
            if ($high - $low > $rule['hourSpread']) {
                return 'hour_raw_spread';
            }
        }
        // Only flag isolated hour spikes; a sustained change is not an outlier.
        if ($previous !== null && $next !== null && $rule['hourSpike'] > 0
            && self::isInRange($previous, $rule) && self::isInRange($next, $rule)) {
            $reference = ($previous + $next) / 2.0;
            if (abs($previous - $next) < $rule['hourSpike'] * 0.5
                && abs($value - $reference) > $rule['hourSpike']) {
                return 'isolated_hour_jump';
            }
        }
        return null;
    }

    /**
     * Rebuild one hourly time-weighted average from raw value changes. Ignores
     * Symcon Duration metadata and derives intervals from adjacent timestamps.
     * A rejected point does NOT turn into zero or a carried-forward previous value.
     * When valid coverage is too short, the hour is discarded instead.
     *
     * @return array{ok:bool,reason:string,value:?float,invalidRaw:int,coveredSeconds:int,rawCount:int}
     */
    public static function rebuildHour(array $rows, array $previous, int $hourTs, float $scale, array $rule, int $minCoveragePercent): array
    {
        $hourEnd = $hourTs + 3600;
        $events = [];
        foreach ($previous as $r) {
            $ts = (int)($r['TimeStamp'] ?? 0);
            if ($ts > 0 && $ts < $hourTs && is_numeric($r['Value'] ?? null)) {
                $events[] = ['ts' => $hourTs, 'value' => (float)$r['Value'] * $scale, 'initial' => true];
                break;
            }
        }
        foreach ($rows as $r) {
            $ts = (int)($r['TimeStamp'] ?? 0);
            if ($ts >= $hourTs && $ts < $hourEnd) {
                $events[] = [
                    'ts' => $ts,
                    'value' => is_numeric($r['Value'] ?? null) ? (float)$r['Value'] * $scale : NAN,
                    'initial' => false
                ];
            }
        }
        if ($events === []) {
            return self::result(false, 'no_raw_values', null, 0, 0, 0);
        }
        usort($events, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
        $n = count($events);
        $invalid = array_fill(0, $n, false);
        for ($i = 0; $i < $n; ++$i) {
            $invalid[$i] = !self::isInRange($events[$i]['value'], $rule);
        }
        // A single short-lived spike returning immediately to baseline is likely
        // a measurement glitch. Legitimate sustained load increases remain intact.
        for ($i = 1; $i < $n - 1; ++$i) {
            if ($invalid[$i] || $invalid[$i - 1] || $invalid[$i + 1] || $rule['rawSpike'] <= 0) {
                continue;
            }
            $a = $events[$i - 1];
            $b = $events[$i];
            $c = $events[$i + 1];
            $maxGlitchSeconds = in_array($rule['kind'] ?? '', ['HousePower', 'GridPower', 'WallboxPower', 'WasherPower', 'DryerPower', 'PvPower', 'BydPower', 'EcoPower'], true) ? 120 : 600;
            if ($c['ts'] <= $b['ts'] || $c['ts'] - $b['ts'] > $maxGlitchSeconds || $b['ts'] - $a['ts'] > 3600) {
                continue;
            }
            if (abs($a['value'] - $c['value']) <= $rule['rawSpike'] * 0.35
                && abs($b['value'] - ($a['value'] + $c['value']) / 2.0) > $rule['rawSpike']) {
                $invalid[$i] = true;
            }
        }
        $sum = 0.0;
        $coverage = 0;
        $invalidCount = 0;
        for ($i = 0; $i < $n; ++$i) {
            $from = (int)$events[$i]['ts'];
            $to = $i + 1 < $n ? (int)$events[$i + 1]['ts'] : $hourEnd;
            $seconds = min($hourEnd, $to) - max($hourTs, $from);
            if ($invalid[$i] && !$events[$i]['initial']) { ++$invalidCount; }
            if ($seconds <= 0 || $invalid[$i]) { continue; }
            $coverage += $seconds;
            $sum += $events[$i]['value'] * $seconds;
        }
        if ($coverage * 100 < max(1, min(100, $minCoveragePercent)) * 3600) {
            return self::result(false, 'insufficient_raw_coverage', null, $invalidCount, $coverage, $n);
        }
        $avg = $sum / $coverage;
        if (!self::isInRange($avg, $rule)) {
            return self::result(false, 'clean_mean_out_of_range', null, $invalidCount, $coverage, $n);
        }
        return self::result(true, 'raw_confirmed', $avg, $invalidCount, $coverage, $n);
    }

    private static function result(bool $ok, string $reason, ?float $value, int $invalid, int $coverage, int $n): array
    {
        return [
            'ok' => $ok, 'reason' => $reason, 'value' => $value,
            'invalidRaw' => $invalid, 'coveredSeconds' => $coverage, 'rawCount' => $n
        ];
    }
}
