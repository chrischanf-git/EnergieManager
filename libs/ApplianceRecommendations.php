<?php

declare(strict_types=1);

/**
 * Read-only start-time proposals for washing machines and tumble dryers.
 * Uses ONLY the cached, conservative SEM flexible surplus budget and the
 * learned 15-minute programme shape. Does not read the archive or switch any
 * device. Never alters the SmartCharge/SEM_GetForecast contract.
 */
final class SEMApplianceRecommendations
{
    public const SCHEMA_VERSION = 1;

    public static function build(array $forecast, array $appliances, int $now, int $minimumCycles = 5,
        float $extraReserveW = 100.0): array
    {
        $minimumCycles = max(3, min(200, $minimumCycles));
        $extraReserveW = max(0.0, min(3000.0, $extraReserveW));
        // Never create a seemingly current suggestion from an expired SEM plan.
        $validUntil = (int)($forecast['validUntil'] ?? 0);
        $available = $validUntil > $now ? self::usableSlots($forecast) : [];
        $common = [
            'schemaVersion' => self::SCHEMA_VERSION,
            'generatedAt' => $now,
            'forecastId' => (string)($forecast['forecastId'] ?? ''),
            'forecastValidUntil' => (int)($forecast['validUntil'] ?? 0),
            'minimumCycles' => $minimumCycles,
            'extraReserveW' => $extraReserveW,
            'usableForecastSlots' => count($available),
            'advisoryOnly' => true,
            'note' => 'Unverbindliche, voneinander unabhaengige Startzeitvorschlaege; kein Schaltbefehl. ' .
                'Das SEM-PV-Budget enthaelt bereits Hauslast, geplante Speicherladung und Sicherheitsmarge. ' .
                'Eine laufende/geplante Wallboxladung oder andere flexible Verbraucher sind nicht exklusiv reserviert. ' .
                'Wasch-/Trockner-Nutzung steckt teilweise im gelernten Hausprofil; die Rechnung ist eine konservative Schaetzung, keine garantierte Netzbezugsprognose.'
        ];
        $devices = [];
        foreach (['washer' => 'Waschmaschine', 'dryer' => 'Trockner'] as $key => $label) {
            $profile = is_array($appliances[$key] ?? null) ? $appliances[$key] : [];
            $devices[$key] = self::recommend($profile, $label, $available, $now, $minimumCycles, $extraReserveW);
        }
        $common['devices'] = $devices;
        $common['status'] = count($available) === 0 ? 'forecast_unavailable'
            : (count(array_filter($devices, static fn(array $x): bool => $x['status'] === 'ok')) > 0
                ? 'recommendations_available' : 'no_recommendation');
        return $common;
    }

    private static function usableSlots(array $forecast): array
    {
        $slots = [];
        if (($forecast['status'] ?? '') === 'unavailable') { return []; }
        $input = is_array($forecast['slots'] ?? null) ? $forecast['slots'] : [];
        foreach (array_slice($input, 0, 60) as $slot) {
            if (!is_array($slot) || ($slot['valid'] ?? false) !== true) { continue; }
            $start = (int)($slot['startTs'] ?? 0);
            $end = (int)($slot['endTs'] ?? 0);
            $free = $slot['availableFlexibleW'] ?? null;
            if ($start <= 0 || $end <= $start || $end-$start > 3600 || !is_numeric($free)) { continue; }
            $free = (float)$free;
            if (!is_finite($free) || $free < 0 || $free > 50000) { continue; }
            $slots[] = ['startTs'=>$start,'endTs'=>$end,'freeW'=>$free];
        }
        usort($slots, static fn(array $a, array $b): int => $a['startTs'] <=> $b['startTs']);
        return $slots;
    }

    private static function recommend(array $profile, string $label, array $slots,
        int $now, int $minimumCycles, float $reserve): array
    {
        $cycles = (int)($profile['cycles'] ?? 0);
        $out = ['name'=>$label, 'status'=>'not_ready', 'cycles'=>$cycles, 'meanEnergyKWh'=>null,
            'meanDurationMinutes'=>null, 'recommendations'=>[]];
        if ($cycles < $minimumCycles) {
            $out['status']='insufficient_programmes';
            $out['reason']='Erst ' . $cycles . ' erkannte Programme; mindestens ' . $minimumCycles . ' benoetigt.';
            return $out;
        }
        $duration = $profile['meanDurationMinutes'] ?? null;
        $energy = $profile['meanEnergyKWh'] ?? null;
        if (!is_numeric($duration) || !is_numeric($energy)) {
            $out['status']='invalid_programme_profile'; return $out;
        }
        $duration = (float)$duration; $energy = (float)$energy;
        if (!is_finite($duration) || !is_finite($energy) || $duration < 15 || $duration > 480
            || $energy <= 0.02 || $energy > 15) {
            $out['status']='invalid_programme_profile'; return $out;
        }
        $out['meanEnergyKWh']=round($energy,3);
        $out['meanDurationMinutes']=round($duration,1);
        $raw = is_array($profile['averagePowerShape15mW'] ?? null) ? $profile['averagePowerShape15mW'] : [];
        $shape = [];
        foreach ($raw as $index => $w) {
            if (!preg_match('/^(0|[1-9][0-9]*)$/D', (string)$index) || (int)$index >= 64
                || !is_numeric($w) || !is_finite((float)$w) || (float)$w < 0 || (float)$w > 8000) {
                $out['status']='invalid_programme_profile'; return $out;
            }
            $shape[(int)$index] = (float)$w;
        }
        if ($shape === []) { $out['status']='programme_load_shape_missing'; return $out; }
        $phaseCount = max((int)ceil($duration/15.0), max(array_keys($shape))+1);
        if ($phaseCount <= 0 || $phaseCount > 64) { $out['status']='invalid_programme_profile'; return $out; }
        $phases = array_fill(0, $phaseCount, 0.0);
        foreach ($shape as $index => $w) { $phases[$index] = $w; }
        $loadWh = array_sum($phases) / 4.0;
        if ($loadWh < 20.0) { $out['status']='invalid_programme_profile'; return $out; }
        // Independent reconstruction: the 15-min profile must be consistent
        // with recorded per-cycle energy (no absurd suggestions on corruption).
        if (abs($loadWh - 1000.0*$energy) > max(120.0, $energy*1000.0*0.25)) {
            $out['status']='programme_energy_mismatch';
            $out['reason']='Energie aus 15-Minuten-Lastform und gemittelte ProgrammkWh weichen stark ab.';
            return $out;
        }
        if ($slots === []) { $out['status']='forecast_unavailable'; return $out; }
        $lastEnd = max(array_column($slots,'endTs'));
        $windowSeconds = $phaseCount*900;
        $firstStart = intdiv($now + 1800 + 899, 900)*900; // >= 30 min lead; complete quarters only
        if ($firstStart > $lastEnd-$windowSeconds) {
            $out['status']='forecast_too_short'; return $out;
        }
        $candidates = [];
        $tested = 0;
        for ($start=$firstStart; $start <= $lastEnd-$windowSeconds && $tested<192; $start+=900,$tested++) {
            $matchedWh=0.0; $valid=true;
            foreach ($phases as $i=>$w) {
                $ts = $start+$i*900;
                $slot = self::slotFor($slots, $ts, $ts+900);
                if ($slot === null) { $valid=false; break; }
                $budget = max(0.0, $slot['freeW']-$reserve);
                $matchedWh += min($w,$budget)/4.0;
            }
            if (!$valid) { continue; }
            $share = round(min(100.0, 100.0*$matchedWh/$loadWh),1);
            $candidates[] = [
                'startTs'=>$start, 'endTs'=>$start+$windowSeconds,
                'pvBudgetCoveredWh'=>round($matchedWh,0),
                'notCoveredByBudgetWh'=>round(max(0.0,$loadWh-$matchedWh),0),
                'pvSharePct'=>$share,
                'expectedProgrammeWh'=>round($loadWh,0)
            ];
        }
        if ($candidates === []) { $out['status']='no_complete_forecast_window'; return $out; }
        usort($candidates, static fn(array $a,array $b): int =>
            ($b['pvBudgetCoveredWh'] <=> $a['pvBudgetCoveredWh']) ?: ($a['startTs'] <=> $b['startTs']));
        $best = $candidates[0];
        // Avoid recommending a random time during an unproductive winter day.
        if ($best['pvBudgetCoveredWh'] < max(50.0, 0.1*$loadWh)) {
            $out['status']='no_meaningful_pv_window';
            $out['reason']='Im aktuellen Vorhersagezeitraum ist kein ausreichend grosser freier PV-Anteil erkennbar.';
            return $out;
        }
        $out['status']='ok';
        $out['recommendations']=array_slice($candidates,0,3);
        return $out;
    }

    private static function slotFor(array $slots, int $from, int $to): ?array
    {
        foreach ($slots as $slot) {
            if ($from >= $slot['startTs'] && $to <= $slot['endTs']) { return $slot; }
            if ($slot['startTs'] > $from) { break; }
        }
        return null;
    }
}
