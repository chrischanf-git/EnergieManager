<?php

declare(strict_types=1);

/**
 * Read-only, bounded and explicitly non-causal heat-pump/DHW context statistics.
 * No compressor metering is available. Heating and hot-water indicators are
 * hypotheses derived from aligned flow/return and DHW temperatures, never
 * equivalent to a measured compressor state or its electrical power.
 */
final class SEMThermalContext
{
    public const VERSION = 1;

    public static function begin(string $fingerprint, int $from, int $to, ?int $installation): array
    {
        return [
            'version' => self::VERSION, 'fingerprint' => $fingerprint,
            'startTs' => $from, 'nextTs' => $from, 'endTs' => $to,
            'installation' => $installation, 'chunks' => 0,
            'pairedHouseOutsideHours' => 0, 'normalizedHouseHours' => 0,
            'applianceExcludedHours' => 0, 'unpairedWallboxHours' => 0,
            'heatingSignalHours' => 0, 'idleSignalHours' => 0,
            'dhwRiseHours' => 0, 'dhwComparisonHours' => 0,
            'dhwTargetPairedHours' => 0, 'dhwDemandPossibleHours' => 0,
            'flowReturnHours' => 0, 'outsideBands' => [],
            'matched' => [], 'lastHotWater' => null,
            'unreliableSensorHours' => 0
        ];
    }

    /** All values are averages for EXACTLY the same UTC archive hour. */
    public static function addHour(array &$s, int $ts, array $row): void
    {
        $ww = self::number($row['HotWaterC'] ?? null, 20, 85);
        $wwTarget = self::number($row['HotWaterTargetC'] ?? null, 25, 75);
        if ($ww !== null && $wwTarget !== null) {
            ++$s['dhwTargetPairedHours'];
            if ($wwTarget - $ww >= 3.0) { ++$s['dhwDemandPossibleHours']; }
        }
        $wwPrev = $s['lastHotWater'] ?? null;
        $wwRise = $ww !== null && is_array($wwPrev)
            && (int)($wwPrev['ts'] ?? 0) === $ts - 3600
            && $ww - (float)$wwPrev['value'] >= 1.5;
        if ($ww !== null) {
            if (is_array($wwPrev) && (int)($wwPrev['ts'] ?? 0) === $ts - 3600) {
                ++$s['dhwComparisonHours'];
            }
            $s['lastHotWater'] = ['ts' => $ts, 'value' => $ww];
        } else {
            $s['lastHotWater'] = null;
        }

        $house = self::number($row['HousePower'] ?? null, 0, 30000);
        $outside = self::number($row['OutsideC'] ?? null, -55, 65);
        if ($house === null || $outside === null) { return; }
        ++$s['pairedHouseOutsideHours'];
        $normalized = SEMWallboxEpoch::normalize(
            $house, self::number($row['WallboxPower'] ?? null, 0, 23000),
            $ts, $s['installation']
        );
        if ($normalized['value'] === null) {
            ++$s['unpairedWallboxHours'];
            return;
        }
        ++$s['normalizedHouseHours'];
        $base = (float)$normalized['value'];
        $band = (string)max(-40, min(40, (int)floor($outside / 5.0) * 5));
        self::collect($s['outsideBands'], $band, $base);

        $washer = self::number($row['WasherPower'] ?? null, 0, 5000);
        $dryer = self::number($row['DryerPower'] ?? null, 0, 5000);
        $baseWithoutAppliances = null;
        if ($washer !== null && $dryer !== null && $washer + $dryer <= $base + 100) {
            $baseWithoutAppliances = max(0.0, $base - $washer - $dryer);
            ++$s['applianceExcludedHours'];
        }

        $flow = self::number($row['FlowC'] ?? null, 10, 90);
        $return = self::number($row['ReturnC'] ?? null, 10, 90);
        $thermalSignal = 'unknown';
        if ($flow !== null && $return !== null) {
            ++$s['flowReturnHours'];
            $difference = $flow - $return;
            if ($outside <= 15 && $flow >= 27 && $difference >= 2.5) {
                $thermalSignal = 'heating';
                ++$s['heatingSignalHours'];
            } elseif ($outside <= 15 && abs($difference) <= 0.8) {
                $thermalSignal = 'idle';
                ++$s['idleSignalHours'];
            }
        }
        if ($wwRise) { ++$s['dhwRiseHours']; }

        // The estimate uses appliance-separated house power ONLY when both
        // devices are simultaneously measured. Otherwise other activities could
        // be falsely attributed to heating; no estimate is reported for them.
        if ($baseWithoutAppliances !== null && !$wwRise && $thermalSignal !== 'unknown') {
            $hour = (int)date('G', $ts);
            $part = $hour < 6 ? 'night' : ($hour < 12 ? 'morning' : ($hour < 18 ? 'day' : 'evening'));
            self::collect($s['matched'], $band . '|' . $part . '|' . $thermalSignal, $baseWithoutAppliances);
        }
    }

    private static function collect(array &$target, string $key, float $w): void
    {
        if (!isset($target[$key])) { $target[$key] = ['n' => 0, 'sum' => 0.0, 'sumSq' => 0.0]; }
        $target[$key]['n']++;
        $target[$key]['sum'] += $w;
        $target[$key]['sumSq'] += $w * $w;
    }

    private static function number(mixed $value, float $min, float $max): ?float
    {
        if (!is_int($value) && !is_float($value)) { return null; }
        $v = (float)$value;
        return is_finite($v) && $v >= $min && $v <= $max ? $v : null;
    }

    public static function report(array $s): array
    {
        $bands = [];
        foreach ($s['outsideBands'] ?? [] as $key => $stat) {
            $n = (int)$stat['n'];
            if ($n < 1) { continue; }
            $bands[] = ['range' => $key . ' bis ' . ((int)$key + 5) . ' °C',
                'hours' => $n, 'houseWithoutWallboxW' => round((float)$stat['sum'] / $n, 1)];
        }
        usort($bands, static fn(array $a, array $b): int => (int)$a['range'] <=> (int)$b['range']);
        $matched = [];
        foreach ($s['matched'] ?? [] as $key => $stat) {
            $parts = explode('|', (string)$key);
            if (count($parts) !== 3) { continue; }
            [$band, $part, $kind] = $parts;
            $group = $band . '|' . $part;
            $n = (int)$stat['n'];
            if ($n < 1) { continue; }
            $matched[$group][$kind] = ['n' => $n, 'mean' => (float)$stat['sum'] / $n];
        }
        // Same outdoor temperature BAND and same six-hour day part. Never
        // compare all cold days against all warm days to infer compressor W.
        $weightedDelta = 0.0;
        $weightedCount = 0;
        $nGroups = 0;
        $details = [];
        foreach ($matched as $key => $group) {
            $heat = $group['heating'] ?? null;
            $idle = $group['idle'] ?? null;
            if ($heat === null || $idle === null || $heat['n'] < 6 || $idle['n'] < 6) { continue; }
            $delta = $heat['mean'] - $idle['mean'];
            $weight = min((int)$heat['n'], (int)$idle['n']);
            $weightedDelta += $delta * $weight;
            $weightedCount += $weight;
            ++$nGroups;
            $details[] = ['outsideAndDaypart' => $key,
                'heatingHours' => $heat['n'], 'idleHours' => $idle['n'],
                'differenceW' => round($delta, 1)];
        }
        usort($details, static fn(array $a, array $b): int => strcmp($a['outsideAndDaypart'], $b['outsideAndDaypart']));
        $contrast = $weightedCount >= 30 && $nGroups >= 3
            ? round($weightedDelta / $weightedCount, 1) : null;
        return [
            'schemaVersion' => self::VERSION,
            'status' => (int)($s['nextTs'] ?? 0) >= (int)($s['endTs'] ?? PHP_INT_MAX) ? 'completed' : 'partial',
            'rangeStart' => $s['startTs'], 'processedUntil' => $s['nextTs'],
            'targetEnd' => $s['endTs'], 'chunks' => $s['chunks'],
            'pairedHouseOutsideHours' => $s['pairedHouseOutsideHours'],
            'normalizedHouseHours' => $s['normalizedHouseHours'],
            'applianceExcludedHours' => $s['applianceExcludedHours'], // Legacy alias (NOT cycles or hours excluded)
            'applianceSeparatedHours' => $s['applianceExcludedHours'], // Both powers available, subtracted from hour
            'applianceCoveragePercent' => ($s['normalizedHouseHours'] ?? 0) > 0
                ? round(100.0 * $s['applianceExcludedHours'] / $s['normalizedHouseHours'], 1) : 0.0,
            'unpairedWallboxHours' => $s['unpairedWallboxHours'],
            'flowReturnHours' => $s['flowReturnHours'],
            'heatingSignalHours' => $s['heatingSignalHours'],
            'idleSignalHours' => $s['idleSignalHours'],
            'dhwRiseHours' => $s['dhwRiseHours'],
            'dhwComparisonHours' => $s['dhwComparisonHours'],
            'dhwTargetPairedHours' => $s['dhwTargetPairedHours'] ?? 0,
            'dhwDemandPossibleHours' => $s['dhwDemandPossibleHours'] ?? 0,
            'matchedTemperatureDaypartGroups' => $nGroups,
            'estimatedHeatingContextDifferenceW' => $contrast,
            'estimatedContextSign' => $contrast === null ? 'unavailable' : ($contrast >= 0 ? 'positive' : 'negative'),
            'outsideBands' => $bands, 'matchedGroups' => array_slice($details, 0, 64),
            'note' => 'applianceExcludedHours ist historisch missverstaendlich benannt: es sind Stunden mit BEIDEN verfuegbaren Geraetemessungen (Bereinigung moeglich), nicht Stunden mit laufenden Programmen und nicht verworfene Stunden. Statistischer Unterschied bei vergleichbarer Aussentemperatur/Tageszeit, KEINE gemessene Waermepumpenleistung. Heizsignal: Vorlauf >= 27 C und Vorlauf-Ruecklauf >= 2.5 K, bei <= 15 C aussen. Kein Signal: Differenz <= 0.8 K. WW-Signal: Anstieg >= 1.5 K je aufeinanderfolgender Stunde. Optionaler Bedarf: Ist >= 3 K unter gleichzeitig aufgezeichnetem Soll. Nur wenn Wallbox getrennt UND beide Geraeteleistungen vorhanden sind, wird ein Strom-Kontrast berechnet. Noch KEIN automatischer Zuschlag in SEM_GetForecast().'
        ];
    }
}
