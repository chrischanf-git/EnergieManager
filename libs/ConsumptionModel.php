<?php

declare(strict_types=1);

/**
 * Compact, read-only exchange model between EnergyAnalyzer and EnergyManager.
 * The class contains no IP-Symcon calls and never opens an archive.
 * Model v1: month x weekday/weekend x local hour, plus optional paired temperature bins.
 */
final class SEMConsumptionModel
{
    public const SCHEMA_VERSION = 1;

    public static function compile(array $state, int $createdAt): array
    {
        if (!isset($state['bins']) || !is_array($state['bins'])) {
            return ['schemaVersion' => self::SCHEMA_VERSION, 'status' => 'not_started',
                'generatedAt' => $createdAt, 'scopes' => []];
        }
        $total = self::calendar($state['bins']['HousePower'] ?? []);
        $withoutWallbox = self::calendar($state['pairedBins']['HouseNoWallbox'] ?? []);
        $outdoor = self::calendar($state['bins']['OutsideC'] ?? []);
        $temperature = $state['temperatureBins'] ?? [];
        $completed = (int)($state['nextTs'] ?? 0) >= (int)($state['endTs'] ?? PHP_INT_MAX);
        $scopes = [
            'houseTotal' => [
                'calendar' => $total,
                'temperatureBins' => self::temperatureBands($temperature['houseTotal'] ?? []),
                'pairedHours' => (int)($state['samples']['HousePower'] ?? 0)
            ],
            'houseWithoutWallbox' => [
                'calendar' => $withoutWallbox,
                'temperatureBins' => self::temperatureBands($temperature['houseWithoutWallbox'] ?? []),
                'pairedHours' => (int)($state['pairedSamples']['HouseNoWallbox'] ?? 0),
                'preInstallationHours' => (int)($state['pairedSamples']['HouseBeforeWallbox'] ?? 0),
                'measuredWallboxHours' => (int)($state['pairedSamples']['HouseWithMeasuredWallbox'] ?? 0),
                'missingAfterInstallationHours' => (int)($state['pairedSamples']['HouseMissingWallboxAfterInstall'] ?? 0),
                'installation' => $state['wallboxInstallation'] ?? null
            ]
        ];
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'status' => $total === [] ? 'no_house_history' : ($completed ? 'ready' : 'partial'),
            'generatedAt' => $createdAt,
            'analysisStart' => (int)($state['startTs'] ?? 0),
            'processedUntil' => (int)($state['nextTs'] ?? 0),
            'targetEnd' => (int)($state['endTs'] ?? 0),
            'analysisCompleted' => $completed,
            'sourceIds' => $state['sourceIds'] ?? [],
            'chunks' => (int)($state['chunks'] ?? 0),
            'houseSamples' => (int)($state['samples']['HousePower'] ?? 0),
            'outsideSamples' => (int)($state['samples']['OutsideC'] ?? 0),
            'qualityRejectedHouseHours' => (int)($state['quality']['rejectedHours']['HousePower'] ?? 0),
            'scopes' => $scopes,
            'outsideCalendar' => $outdoor,
            'thermalIndicators' => [
                'warmWaterRisingHours' => (int)($state['thermalIndicators']['warmWaterRisingHours'] ?? 0),
                'jointHours' => (int)($state['thermalIndicators']['jointHours'] ?? 0),
                'note' => 'Temperaturanstieg ist ein Hinweis, kein gemessener Verdichterstatus.'
            ],
            'notes' => [
                'Nur echte, nach Plausibilitaetspruefung aggregierte Stunden.',
                'Keine doppelte Hauslast: Hausleistung enthaelt Waschmaschine und Trockner.',
                'houseWithoutWallbox: volle Stunden vor Einbau ohne Wallbox, danach nur zeitgleiche Haus- und Wallbox-Istleistung.',
                'Kein Archivzugriff bei Abfrage durch den EnergyManager.'
            ]
        ];
    }

    /** @param array<string,array{n?:int,sum?:float,sumSquares?:float}> $bins */
    private static function calendar(array $bins): array
    {
        $out = [];
        foreach ($bins as $key => $stat) {
            if (!preg_match('/^\d{2}\|(weekday|weekend)\|\d{2}$/D', (string)$key)) { continue; }
            $n = (int)($stat['n'] ?? 0);
            if ($n < 1) { continue; }
            $mean = (float)($stat['sum'] ?? 0.0) / $n;
            if (!is_finite($mean)) { continue; }
            $variance = max(0.0, (float)($stat['sumSquares'] ?? 0) / $n - $mean * $mean);
            $out[$key] = ['n' => $n, 'mean' => round($mean, 3), 'stddev' => round(sqrt($variance), 3)];
        }
        ksort($out);
        return $out;
    }

    private static function temperatureBands(array $raw): array
    {
        $out = [];
        foreach ($raw as $band => $stats) {
            $n = (int)($stats['n'] ?? 0);
            if ($n < 1) { continue; }
            $mean = (float)($stats['sum'] ?? 0.0) / $n;
            if (!is_finite($mean)) { continue; }
            $out[(string)$band] = ['n' => $n, 'mean' => round($mean, 2)];
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    /**
     * @return array{value:?float,source:string,samples:int,weatherApplied:bool,reason:string}
     */
    public static function predict(array $model, int $time, string $scope, ?float $forecastOutsideC,
        int $minimumSamples = 6, float $weatherWeight = 0.25): array
    {
        $none = static fn(string $why): array => [
            'value'=>null, 'source'=>'none', 'samples'=>0, 'weatherApplied'=>false, 'reason'=>$why];
        if ((int)($model['schemaVersion'] ?? 0) !== self::SCHEMA_VERSION) {
            return $none('unsupported_model_schema');
        }
        $calendar = $model['scopes'][$scope]['calendar'] ?? null;
        if (!is_array($calendar) || $calendar === []) { return $none('scope_not_trained'); }
        $key = self::hourKey($time);
        $entry = $calendar[$key] ?? null;
        $n = (int)($entry['n'] ?? 0);
        $minimumSamples = max(3, min(100, $minimumSamples));
        $method = 'exact_month_daytype_hour';
        if ($n < $minimumSamples || !is_numeric($entry['mean'] ?? null)) {
            // Some homes have several years of total-house readings but a much
            // shorter archive of concurrent wallbox measurements. Do NOT fall
            // back to houseTotal: it may include old vehicle charges. Instead
            // pool only true, contemporaneously paired house-minus-wallbox
            // bins; widen the calendar dimension in a documented order.
            $candidate = self::broaderCalendar($calendar, $time, $minimumSamples);
            if ($candidate === null) {
                return $none('not_enough_calendar_samples');
            }
            $entry = $candidate['entry'];
            $n = (int)$entry['n'];
            $method = $candidate['method'];
        }
        $baseline = (float)$entry['mean'];
        if (!is_finite($baseline) || $baseline < 0 || $baseline > 30000) {
            return $none('invalid_calendar_mean');
        }
        $value = $baseline;
        $applied = false;
        // A small weather correction, not an independently added heat-pump load.
        // Requires contemporaneous weather/house training and reference weather
        // for the SAME calendar hour. Missing future weather never uses today's
        // outside temperature as if it were the entire 24h forecast.
        $climate = $model['outsideCalendar'][$key] ?? null;
        $bands = $model['scopes'][$scope]['temperatureBins'] ?? [];
        if ($method === 'exact_month_daytype_hour'
            && $forecastOutsideC !== null && is_finite($forecastOutsideC)
            && $forecastOutsideC >= -50 && $forecastOutsideC <= 60
            && is_numeric($climate['mean'] ?? null) && (int)($climate['n'] ?? 0) >= $minimumSamples) {
            $currentBand = self::bandKey($forecastOutsideC);
            $normalBand = self::bandKey((float)$climate['mean']);
            $a = $bands[$currentBand] ?? null;
            $b = $bands[$normalBand] ?? null;
            // Avoid learning from single exceptional hours, and limit weather
            // corrections when the archive mixes seasons and usage patterns.
            if ((int)($a['n'] ?? 0) >= 24 && (int)($b['n'] ?? 0) >= 24
                && is_numeric($a['mean'] ?? null) && is_numeric($b['mean'] ?? null)) {
                $delta = ((float)$a['mean'] - (float)$b['mean']) * max(0.0, min(0.4, $weatherWeight));
                $delta = max(-0.12 * $baseline, min(0.25 * $baseline, $delta));
                $value += $delta;
                $applied = abs($delta) > 0.01;
            }
        }
        return ['value'=>round(max(0.0, $value), 3), 'source'=>'analyzer_calendar',
            'samples'=>$n, 'weatherApplied'=>$applied,
            'method'=>$method, 'reason'=>$applied?'calendar_and_weather':$method];
    }

    /**
     * Find a wider calendar group without ever using unpaired houseTotal data.
     * Day type/week hour is preferable to treating a few samples from one
     * calendar month as representative of an entire season.
     * This is a conservative fallback, not proof of multi-year learning.
     */
    private static function broaderCalendar(array $calendar, int $timestamp, int $minimum): ?array
    {
        $month = (int)date('n', $timestamp);
        $daytype = (int)date('N', $timestamp) >= 6 ? 'weekend' : 'weekday';
        $hour = (int)date('G', $timestamp);
        $season = [$month, ($month % 12) + 1, (($month + 10) % 12) + 1];
        $groups = [
            ['method' => 'adjacent_three_months', 'match' => static fn(int $m, string $d, int $h): bool => in_array($m, $season, true) && $d === $daytype && $h === $hour],
            ['method' => 'all_months_same_daytype', 'match' => static fn(int $m, string $d, int $h): bool => $d === $daytype && $h === $hour],
            ['method' => 'all_months_same_hour', 'match' => static fn(int $m, string $d, int $h): bool => $h === $hour],
        ];
        foreach ($groups as $g) {
            $sum = 0.0; $n = 0;
            foreach ($calendar as $key => $stat) {
                if (!preg_match('/^(\d{2})\|(weekday|weekend)\|(\d{2})$/D', (string)$key, $matches)) { continue; }
                if (!$g['match']((int)$matches[1], $matches[2], (int)$matches[3])) { continue; }
                $count = (int)($stat['n'] ?? 0);
                $mean = $stat['mean'] ?? null;
                if ($count <= 0 || !is_numeric($mean) || !is_finite((float)$mean)) { continue; }
                $n += $count;
                $sum += (float)$mean * $count;
            }
            if ($n >= $minimum) {
                return ['entry' => ['n' => $n, 'mean' => $sum / $n], 'method' => $g['method']];
            }
        }
        return null;
    }

    private static function hourKey(int $timestamp): string
    {
        return sprintf('%02d|%s|%02d', (int)date('n', $timestamp),
            (int)date('N', $timestamp) >= 6 ? 'weekend' : 'weekday', (int)date('G', $timestamp));
    }

    private static function bandKey(float $c): string
    {
        return (string)max(-40, min(40, (int)floor($c / 5.0) * 5));
    }
}
