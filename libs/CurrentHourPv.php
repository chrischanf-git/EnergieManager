<?php

declare(strict_types=1);

/**
 * Bounded, persistent PV evidence for the *remaining* current clock hour.
 * Does not read the archive and never extrapolates energy already produced
 * into a future SmartCharge budget. All amounts are non-negative AC power W.
 */
final class SEMCurrentHourPv
{
    public static function decode(string $json, string $sourceKey): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['schemaVersion'] ?? null) !== 1
            || ($data['sourceKey'] ?? null) !== $sourceKey) {
            return ['schemaVersion'=>1, 'sourceKey'=>$sourceKey, 'samples'=>[], 'forecastHours'=>[]];
        }
        $data['samples'] = is_array($data['samples'] ?? null) ? $data['samples'] : [];
        $data['forecastHours'] = is_array($data['forecastHours'] ?? null) ? $data['forecastHours'] : [];
        return $data;
    }

    public static function recordSample(array $state, int $now, float $powerW, int $updatedAt): array
    {
        if ($now <= 0 || !is_finite($powerW) || $powerW < 0 || $powerW > 60000
            || $updatedAt <= 0 || $updatedAt > $now + 90 || $now - $updatedAt > 600) {
            return $state;
        }
        $samples=[];
        foreach ($state['samples'] ?? [] as $s) {
            $ts=(int)($s['ts'] ?? 0);
            if ($ts >= $now-7200 && $ts < $now && is_numeric($s['w'] ?? null)) {
                $samples[$ts]=['ts'=>$ts,'w'=>round((float)$s['w'],2)];
            }
        }
        $samples[$now]=['ts'=>$now,'w'=>round($powerW,2)];
        ksort($samples, SORT_NUMERIC);
        $state['samples']=array_slice(array_values($samples),-160);
        return $state;
    }

    /** Keep a bounded cache of genuinely forecasted whole clock hours. */
    public static function rememberForecast(array $state, array $slots, int $now): array
    {
        $old=[];
        foreach ($state['forecastHours'] ?? [] as $row) {
            if (!is_array($row)) { continue; }
            $hour=(int)($row['hourStart'] ?? 0);
            $at=(int)($row['capturedAt'] ?? 0);
            $power=$row['powerW'] ?? null;
            if ($hour >= intdiv($now,3600)*3600-3600 && $hour < $now+48*3600
                && $at > 0 && $at <= $now && is_numeric($power) && $power>=0 && $power<=60000) {
                $old[$hour]=['hourStart'=>$hour,'powerW'=>round((float)$power,2),'capturedAt'=>$at];
            }
        }
        foreach ($slots as $slot) {
            $start=(int)($slot['start'] ?? 0);
            $end=(int)($slot['end'] ?? 0);
            $power=$slot['power'] ?? null;
            if ($start%3600 !== 0 || $end-$start !== 3600 || $start < $now-3600
                || $start >= $now+48*3600 || !is_numeric($power)
                || $power<0 || $power>60000) { continue; }
            $old[$start]=['hourStart'=>$start,'powerW'=>round((float)$power,2),'capturedAt'=>$now];
        }
        ksort($old, SORT_NUMERIC);
        $state['forecastHours']=array_slice(array_values($old),-50);
        return $state;
    }

    /**
     * Conservative average production W for [now, next whole hour).
     * A forecast valid for the previous planning horizon can be re-used for
     * the now-current hour; fresh live readings can only REDUCE its estimate.
     * Without a cached hour forecast, only fresh current readings are used,
     * with a 30% deduction for uncertain weather/irradiance changes.
     */
    public static function estimate(array $state, int $now): array
    {
        $hour=intdiv($now,3600)*3600;
        $samples=[];
        foreach ($state['samples'] ?? [] as $row) {
            $ts=(int)($row['ts'] ?? 0);
            if ($ts >= $hour && $ts <= $now && $ts >= $now-900
                && is_numeric($row['w'] ?? null) && (float)$row['w']>=0
                && (float)$row['w']<=60000) {
                $samples[$ts]=['ts'=>$ts,'w'=>(float)$row['w']];
            }
        }
        ksort($samples, SORT_NUMERIC);
        $samples=array_values($samples);
        $latest=$samples!==[]?$samples[count($samples)-1]:null;
        $fresh=$latest!==null && $now-$latest['ts']<=600;
        $recentW=$fresh?array_sum(array_column($samples,'w'))/count($samples):null;
        $liveW=$fresh?$latest['w']:null;
        $previous=null;
        foreach ($state['forecastHours'] ?? [] as $row) {
            if ((int)($row['hourStart'] ?? 0)!==$hour) {continue;}
            $captured=(int)($row['capturedAt'] ?? 0);
            if ($captured<=0 || $captured>$now || $now-$captured>7200
                || !is_numeric($row['powerW'] ?? null)) {continue;}
            $previous=$row;
        }
        $forecastW=$previous!==null?(float)$previous['powerW']:null;
        $w=null;
        $method='unavailable';
        if ($forecastW!==null && $recentW!==null && $liveW!==null) {
            $w=min($forecastW*0.95, $recentW*0.85, $liveW*0.85);
            $method='cached_forecast_capped_by_live';
        } elseif ($forecastW!==null) {
            $w=$forecastW*0.70;  // A prior valid forecast, never a new unverified surplus.
            $method='cached_prior_hour_forecast';
        } elseif ($recentW!==null && $liveW!==null) {
            $w=min($recentW, $liveW)*0.70;
            $method='conservative_live_extrapolation';
        }
        return [
            'status'=>$w===null?'unavailable':'estimated',
            'method'=>$method,
            'hourStart'=>$hour,
            'remainingMinutes'=>round(max(0,$hour+3600-$now)/60,1),
            'remainingAverageW'=>$w===null?null:round(max(0.0,$w),2),
            'remainingEnergyWh'=>$w===null?null:round(max(0.0,$w)*max(0,$hour+3600-$now)/3600,2),
            'cachedHourlyForecastW'=>$forecastW,
            'lastLivePowerW'=>$liveW,
            'lastLiveSampleAt'=>$latest['ts'] ?? null,
            'recentLiveSamples'=>count($samples),
            'forecastCapturedAt'=>$previous['capturedAt'] ?? null,
            'note'=>$w===null?'Kein frischer PV-Istwert und keine noch brauchbare gespeicherte Stundenprognose. Kein freies PV-Budget.':
                'Konservative Schätzung nur für die Zukunft (Rest der aktuellen Stunde). Bereits erzeugte Energie wird nicht erneut als Überschuss eingeplant.'
        ];
    }
}
