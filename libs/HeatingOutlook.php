<?php

declare(strict_types=1);

/**
 * Hourly, READ-ONLY heating evidence preview.
 *
 * Historic "heating" vs "idle" hourly categories are deliberately only a
 * conditional indicator ratio among hours which could be classified. It is
 * NOT a measured duty cycle, compressor probability, incremental kW demand or
 * a new term in SEM_GetForecast(). Cyclic electrical evidence is reported
 * separately, only where enough corroborated events are available.
 */
final class SEMHeatingOutlook
{
    public const SCHEMA_VERSION = 1;

    public static function build(array $forecast, array $temperatureHours,
        array $context, array $cycles, int $now, int $contextMinHours = 40,
        int $electricMinCycles = 8, int $maxAgeDays = 45,
        ?float $dhwNowC = null, ?float $dhwTargetC = null): array
    {
        $contextMinHours = max(20, min(500, $contextMinHours));
        $electricMinCycles = max(3, min(100, $electricMinCycles));
        $maxAgeDays = max(1, min(365, $maxAgeDays));
        $cutoff = $now - $maxAgeDays * 86400;
        $contextProcessed = (int)($context['processedUntil'] ?? 0);
        $contextUsable = ($context['status'] ?? '') === 'completed'
            && $contextProcessed >= $cutoff && $contextProcessed <= $now + 7200
            && is_array($context['matchedGroups'] ?? null);
        $cycleVersion = (int)($cycles['algorithmVersion'] ?? 0);
        $electricUsable = in_array($cycles['status'] ?? '', ['partial','completed'], true)
            && $cycleVersion >= 3 && is_array($cycles['electricalPatterns'] ?? null);
        $cycleCompleted = ($cycles['status'] ?? '') === 'completed';
        $contextGroups = [];
        foreach (($context['matchedGroups'] ?? []) as $group) {
            if (!is_array($group)) { continue; }
            $key = (string)($group['outsideAndDaypart'] ?? '');
            if (preg_match('/^(-?\d+)\|(night|morning|day|evening)$/', $key) !== 1) { continue; }
            $contextGroups[$key] = $group;
        }
        $electricByBand = [];
        $electricBySeason = [];
        foreach (['outsideBand'=>'electricByBand','seasonDaypart'=>'electricBySeason'] as $name=>$property) {
            foreach (($cycles['electricalPatterns'][$name] ?? []) as $row) {
                if (!is_array($row) || !is_string($row['group'] ?? null)) { continue; }
                ${$property}[(string)$row['group']] = $row;
            }
        }
        $temperatures = [];
        foreach ($temperatureHours as $row) {
            $start = (int)($row['startTs'] ?? 0);
            if ($start <= 0 || !is_numeric($row['tempC'] ?? null)
                || !is_finite((float)$row['tempC']) || (float)$row['tempC'] < -55.0
                || (float)$row['tempC'] > 65.0) { continue; }
            $temperatures[$start] = $row;
        }
        $dhwDemandNow = self::validTemperature($dhwNowC, 10.0, 90.0)
            && self::validTemperature($dhwTargetC, 25.0, 75.0)
            ? $dhwNowC <= $dhwTargetC - 4.0 : null;
        $slots = [];
        $supported = 0;
        $limited = 0;
        $weatherSlots = 0;
        $electricalSlots = 0;
        $full = array_slice(($forecast['slots'] ?? []), 0, 25);
        foreach ($full as $slotNo => $base) {
            if (!is_array($base)) { continue; }
            $start = (int)($base['startTs'] ?? 0);
            $end = (int)($base['endTs'] ?? 0);
            if ($start < $now - 3600 || $end <= $start) { continue; }
            $tempRow = $temperatures[$start] ?? null;
            $outside = is_array($tempRow) && is_numeric($tempRow['tempC'] ?? null)
                ? (float)$tempRow['tempC'] : null;
            if ($outside !== null) { ++$weatherSlots; }
            $result = [
                'startTs'=>$start, 'endTs'=>$end, 'outsideC'=>$outside,
                'temperatureSource'=> $tempRow['source'] ?? null,
                'status'=>'unavailable', 'calendarGroup'=>null,
                'classifiedHours'=>0, 'heatingSignalHours'=>0, 'idleSignalHours'=>0,
                'heatingIndicatorSharePct'=>null, 'houseContextDifferenceW'=>null,
                'electricalCycleReference'=>null,
                'dhwDemandMeasuredNow'=>$slotNo === 0 ? $dhwDemandNow : null,
                'note'=>null,
            ];
            if (!$contextUsable) {
                $result['status'] = 'context_not_ready';
            } elseif ($outside === null) {
                $result['status'] = 'weather_missing';
            } elseif ($outside > 15.0) {
                $result['status'] = 'outside_classification_range';
                $result['note'] = 'Der historische Heizindikator wurde nur bei <= 15 °C gebildet.';
            } else {
                $band = max(-40, min(40, (int)floor($outside / 5.0) * 5));
                $hour = (int)date('G', $start);
                $part = $hour < 6 ? 'night' : ($hour < 12 ? 'morning' : ($hour < 18 ? 'day' : 'evening'));
                $key = $band . '|' . $part;
                $result['calendarGroup'] = $key;
                $group = $contextGroups[$key] ?? null;
                if ($group === null) {
                    $result['status'] = 'no_exact_group';
                } else {
                    $h = max(0, (int)($group['heatingHours'] ?? 0));
                    $idle = max(0, (int)($group['idleHours'] ?? 0));
                    $n = $h + $idle;
                    $result['classifiedHours'] = $n;
                    $result['heatingSignalHours'] = $h;
                    $result['idleSignalHours'] = $idle;
                    if ($n >= 12 && $h >= 3 && $idle >= 3) {
                        $result['heatingIndicatorSharePct'] = round(100.0*$h/$n, 1);
                        $result['status'] = $n >= $contextMinHours && $h >= 10 && $idle >= 10
                            ? 'supported_indicator' : 'limited_indicator';
                        $difference = $group['differenceW'] ?? null;
                        if (is_numeric($difference) && is_finite((float)$difference)
                            && abs((float)$difference) <= 5000) {
                            $result['houseContextDifferenceW'] = round((float)$difference, 1);
                        }
                    } else {
                        $result['status'] = 'insufficient_classified_hours';
                    }
                }
                if ($result['status'] === 'supported_indicator') { ++$supported; }
                if ($result['status'] === 'limited_indicator') { ++$limited; }
                // The raw-cycle statistics are an independent source and may
                // be incomplete even when the hourly context is finished.
                if ($electricUsable && in_array($result['status'],
                    ['supported_indicator','limited_indicator'], true)) {
                    $season = self::season($start);
                    $ePart = $hour < 6 ? 'Nacht' : ($hour < 11 ? 'Morgen'
                        : ($hour < 17 ? 'Tag' : 'Abend'));
                    $seasonKey = 'heating|' . $season . '|' . $ePart;
                    $bandKey = 'heating|' . max(-20,min(35,$band));
                    // Prefer a season+daypart match only if it has enough
                    // corroborated electrical cycles, otherwise same 5K band.
                    $electric = $electricBySeason[$seasonKey] ?? null;
                    $usedGroup = $seasonKey;
                    if (!is_array($electric) || (int)($electric['cycles'] ?? 0) < $electricMinCycles) {
                        $electric = $electricByBand[$bandKey] ?? null;
                        $usedGroup = $bandKey;
                    }
                    if (is_array($electric) && (int)($electric['cycles'] ?? 0) >= $electricMinCycles
                        && is_numeric($electric['meanEstimatedKWh'] ?? null)
                        && (float)$electric['meanEstimatedKWh'] > 0.05
                        && (float)$electric['meanEstimatedKWh'] < 15) {
                        $result['electricalCycleReference'] = [
                            'group'=>$usedGroup, 'cycles'=>(int)$electric['cycles'],
                            'meanEstimatedKWh'=>round((float)$electric['meanEstimatedKWh'],3),
                            'meanEstimatedMinutes'=> is_numeric($electric['meanEstimatedMinutes'] ?? null)
                                ? round((float)$electric['meanEstimatedMinutes'],1) : null,
                            'meanEstimatedPowerW'=>is_numeric($electric['meanEstimatedPowerW'] ?? null)
                                ? round((float)$electric['meanEstimatedPowerW']) : null,
                            'cleanCorroboratedCycles'=>(int)($electric['cleanCorroboratedCycles'] ?? 0),
                            'provisional'=>!$cycleCompleted,
                        ];
                        ++$electricalSlots;
                    }
                }
            }
            $slots[] = $result;
        }
        $status = !$contextUsable ? 'context_unavailable' : ($supported > 0 ? 'indicators_available'
            : ($limited > 0 ? 'limited_evidence' : 'insufficient_evidence'));
        return [
            'schemaVersion'=>self::SCHEMA_VERSION, 'generatedAt'=>$now,
            'status'=>$status, 'source'=>'EnergyAnalyzer',
            'contextCompleted'=>$context['status'] ?? 'not_started',
            'contextProcessedUntil'=>$contextProcessed, 'cycleStatus'=>$cycles['status'] ?? 'not_started',
            'cycleAlgorithmVersion'=>$cycleVersion, 'electricCycleProfileComplete'=>$cycleCompleted,
            'configuredMinClassifiedHours'=>$contextMinHours, 'configuredMinElectricCycles'=>$electricMinCycles,
            'hoursWithWeather'=>$weatherSlots, 'supportedHours'=>$supported,
            'limitedHours'=>$limited, 'hoursWithElectricalReference'=>$electricalSlots,
            'dhwDemandMeasuredNow'=>$dhwDemandNow, 'slots'=>$slots,
            'runtimeValidation'=>[
                'status'=>$cycles['runtimeValidation']['status'] ?? 'not_collected_yet',
                'comparableDays'=>$cycles['runtimeValidation']['comparableDays'] ?? 0,
                'counterHoursComparable'=>$cycles['runtimeValidation']['counterHoursComparable'] ?? null,
                'electricPulseHoursComparable'=>$cycles['runtimeValidation']['electricPulseHoursComparable'] ?? null,
                'cleanElectricPulseHoursComparable'=>$cycles['runtimeValidation']['cleanElectricPulseHoursComparable'] ?? null,
                'meanAbsDifferenceMinutesPerDay'=>$cycles['runtimeValidation']['meanAbsDifferenceMinutesPerDay'] ?? null,
                'totalRatio'=>$cycles['runtimeValidation']['totalRatio'] ?? null,
            ],
            'appliedToHouseForecast'=>false, 'appliedToSmartChargeBudget'=>false,
            'note'=>'Nur Vergleich von historischen Vorlauf-/Ruecklauf-Indikatoren mit Wetter und Tageszeit. Der Prozentwert ist der Anteil der HEIZsignale unter eindeutig klassifizierten Stunden, NICHT die Verdichter-Einschaltwahrscheinlichkeit. Die elektrische Referenz ist ein geschätzter Verbrauch PRO erkanntem Ereignis, keine Stundenprognose. Keine Leistungsaddition, keine Steuerung, keine Aenderung an SEM_GetForecast. Erst mit zeitlich unabhaengigem Prognose-Ist-Vergleich fuer eine Korrektur kalibrieren.'
        ];
    }

    private static function validTemperature(?float $value, float $min, float $max): bool
    {
        return $value !== null && is_finite($value) && $value >= $min && $value <= $max;
    }

    private static function season(int $ts): string
    {
        $month = (int)date('n', $ts);
        if ($month <= 2 || $month === 12) { return 'Winter'; }
        if ($month <= 5) { return 'Fruehling'; }
        if ($month <= 8) { return 'Sommer'; }
        return 'Herbst';
    }
}
