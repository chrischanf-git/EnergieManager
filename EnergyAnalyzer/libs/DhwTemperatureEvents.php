<?php

declare(strict_types=1);

require_once __DIR__ . '/ElectroThermal.php';
require_once __DIR__ . '/DhwSetpointMode.php';

/**
 * Independent, archive-source-timestamp based DHW reheating indicators.
 *
 * This counts temperature rises in the actual HOT-WATER sensor, separately
 * from supply-line temperature ramps. A temperature rise is not proof of a
 * compressor run. It is deliberately *not* merged into thermal cycle counts.
 * Only distinct archival samples are used: a value held over 5-minute slots
 * is NEVER treated as repeated fresh evidence. Checkpoint state is bounded.
 */
final class SEMDhwTemperatureEvents
{
    public const VERSION = 1;

    public static function begin(int $startTs): array
    {
        return [
            'version'=>self::VERSION, 'observedFromTs'=>$startTs, 'observedUntilTs'=>$startTs,
            'lastSlotTs'=>null, 'lastSourceTs'=>null,
            'observedRawPoints'=>0, 'missingOrOldSlots'=>0, 'heldSlots'=>0,
            'events'=>0, 'electricMatched'=>0, 'withFlowHigh'=>0,
            'withTargetDemand'=>0, 'lowConfidence'=>0, 'rejectedNoise'=>0,
            'incomplete'=>0, 'history'=>[], 'active'=>null,
            'cooldownPeak'=>null, 'cooldownUntil'=>0,
            'recentEvents'=>[], 'byMonth'=>[], 'setpointModes'=>[]
        ];
    }

    /**
     * @param array $powerHistory Recent 5-minute house-power readings, not GridPower.
     * @param array $cfg At least electricRiseW and dhwHysteresisK.
     */
    public static function addSample(array &$s, int $ts, ?float $dhwC,
        ?int $ageSeconds, ?float $targetC, ?float $flowC, ?int $flowAgeSeconds,
        array $powerHistory, array $cfg): void
    {
        if (($s['version'] ?? 0) !== self::VERSION) { $s = self::begin($ts); }
        if (($s['lastSlotTs'] ?? null) !== null && $ts - (int)$s['lastSlotTs'] !== 300) {
            if ($s['active'] !== null) { ++$s['incomplete']; }
            $s['history']=[];
            $s['active']=null;
            $s['cooldownPeak']=null;
        }
        $s['lastSlotTs']=$ts;
        $s['observedUntilTs']=$ts;
        if (!isset($s['setpointModes']) || !is_array($s['setpointModes'])) {
            $s['setpointModes'] = [];
        }
        SEMDhwSetpointMode::ensure($s['setpointModes'], $ts);
        // Target changes can happen between hot-water temperature recordings.
        // Observe them at each grid slot even when DHW-Ist is held over.
        if (is_array($s['active'])
            && $ts <= (int)$s['active']['peakTs'] + 10*60) {
            $s['active']['targetMaxDuringC'] = SEMDhwSetpointMode::maxTarget(
                $s['active']['targetMaxDuringC'] ?? null, $targetC);
        }

        // The power context is sampled every 5 minutes even when the hot-water
        // sensor has no fresh reading; otherwise power corroboration is biased.
        if ($s['active'] !== null) {
            $window = &$s['active']['powerWindow'];
            $last = $powerHistory[count($powerHistory)-1] ?? null;
            if (is_array($last) && ($window[count($window)-1]['ts'] ?? null) !== $last['ts']
                && (int)$last['ts'] <= (int)$s['active']['startTs'] + 105*60) {
                $window[] = $last;
            }
            unset($window);
            if ($ts - (int)$s['active']['peakTs'] >= 45*60) {
                self::finish($s, $cfg, true);
            }
        }

        if ($dhwC === null || !is_finite($dhwC) || $dhwC < 10 || $dhwC > 90
            || $ageSeconds === null || $ageSeconds < 0 || $ageSeconds > 45*60) {
            ++$s['missingOrOldSlots'];
            return;
        }
        $sourceTs=$ts-$ageSeconds;
        if (($s['lastSourceTs'] ?? null) !== null && $sourceTs <= (int)$s['lastSourceTs']) {
            ++$s['heldSlots'];
            return;
        }
        $s['lastSourceTs']=$sourceTs;
        ++$s['observedRawPoints'];
        $hist = &$s['history'];
        $hist = array_values(array_filter($hist,
            static fn(array $p): bool => (int)$p['ts'] >= $sourceTs - 90*60));
        $prior=$hist;
        $hist[]=['ts'=>$sourceTs,'c'=>$dhwC,'target'=>$targetC];
        unset($hist);

        if ($s['cooldownPeak'] !== null && ($dhwC <= (float)$s['cooldownPeak']-1.6
            || $sourceTs > (int)$s['cooldownUntil'])) {
            $s['cooldownPeak']=null;
        }
        if ($s['active'] !== null) {
            $a = &$s['active'];
            ++$a['distinctSamples'];
            if ($dhwC >= (float)$a['lastObservedC'] + 0.35) { ++$a['risingSamples']; }
            elseif (abs($dhwC - (float)$a['lastObservedC']) <= 0.35
                && (float)$a['peakC']-(float)$a['startC'] >= 3.0) {
                ++$a['stablePeakSamples'];
            }
            $a['lastObservedC']=$dhwC;
            if ($flowC !== null && is_finite($flowC)
                && $flowAgeSeconds !== null && $flowAgeSeconds >= 0
                && $flowAgeSeconds <= 30*60) {
                $a['peakFlowC'] = max($a['peakFlowC'] ?? $flowC,$flowC);
            }
            if ($dhwC > (float)$a['peakC'] + 0.1) {
                $a['peakC']=$dhwC;
                $a['peakTs']=$sourceTs;
            }
            $cooling=$dhwC <= (float)$a['peakC']-0.8;
            $plateau=$sourceTs - (int)$a['peakTs'] >= 25*60;
            $timeout=$sourceTs - (int)$a['startTs'] >= 110*60;
            unset($a);
            if ($cooling || $plateau || $timeout) {
                self::finish($s,$cfg,$timeout);
            }
            return;
        }
        if ($s['cooldownPeak'] !== null) { return; }
        $baseline=null;
        foreach ($prior as $p) {
            $age=$sourceTs-(int)$p['ts'];
            if ($age < 5*60 || $age > 55*60) { continue; }
            if ($baseline === null || $p['c'] < $baseline['c']) { $baseline=$p; }
        }
        if ($baseline === null || $dhwC-(float)$baseline['c'] < 1.5) { return; }
        $s['active']=[
            'startTs'=>(int)$baseline['ts'], 'startC'=>(float)$baseline['c'],
            'peakTs'=>$sourceTs,'peakC'=>$dhwC,'distinctSamples'=>2,
            'lastObservedC'=>$dhwC,'risingSamples'=>1,'stablePeakSamples'=>0,
            'targetC'=>SEMDhwSetpointMode::validTarget($baseline['target'] ?? null)
                ?? SEMDhwSetpointMode::validTarget($targetC),
            'targetMaxDuringC'=>SEMDhwSetpointMode::maxTarget(
                SEMDhwSetpointMode::validTarget($baseline['target'] ?? null), $targetC),
            'peakFlowC'=>$flowC !== null && is_finite($flowC)
                && $flowAgeSeconds !== null && $flowAgeSeconds <= 30*60 ? $flowC : null,
            'powerWindow'=>array_values(array_filter($powerHistory,
                static fn(array $p): bool => (int)$p['ts'] >= (int)$baseline['ts']-75*60)),
        ];
    }

    private static function finish(array &$s, array $cfg, bool $endedWithoutNewReading): void
    {
        $a=$s['active'];
        $s['active']=null;
        if (!is_array($a)) { return; }
        $delta=max(0.0, (float)$a['peakC']-(float)$a['startC']);
        $minutes=max(0, ((int)$a['peakTs']-(int)$a['startTs'])/60);
        if ($delta < 3.0 || $minutes < 5 || $minutes > 95
            || $a['distinctSamples'] < 3 || ($a['risingSamples'] < 2 && $a['stablePeakSamples'] < 1)) {
            ++$s['rejectedNoise'];
            return;
        }
        $lowConfidence=$a['distinctSamples'] < 3 || $endedWithoutNewReading;
        $electric=SEMElectroThermal::evaluate($a['powerWindow'],(int)$a['startTs'],
            (int)$a['peakTs'],(float)($cfg['electricRiseW'] ?? 900));
        $flowHigh=isset($a['peakFlowC']) && is_numeric($a['peakFlowC'])
            && (float)$a['peakFlowC']>=44.5;
        $hysteresis=max(1.0,min(15.0,(float)($cfg['dhwHysteresisK'] ?? 4)));
        $demand=is_numeric($a['targetC']) && (float)$a['startC'] <= (float)$a['targetC']-$hysteresis;
        ++$s['events'];
        if ($electric['matched'] ?? false) { ++$s['electricMatched']; }
        if ($flowHigh) { ++$s['withFlowHigh']; }
        if ($demand) { ++$s['withTargetDemand']; }
        if ($lowConfidence) { ++$s['lowConfidence']; }
        $setpointMode = SEMDhwSetpointMode::record($s['setpointModes'],
            (int)$a['startTs'], $a['targetMaxDuringC'] ?? null);
        $month=gmdate('Y-m',(int)$a['startTs']);
        $s['byMonth'][$month]=(int)($s['byMonth'][$month] ?? 0)+1;
        // Bounded: at most 18 month buckets for 15-year archives are kept, but
        // the lifetime total is never discarded.
        if (count($s['byMonth'])>18) {
            ksort($s['byMonth'],SORT_STRING);
            $s['byMonth']=array_slice($s['byMonth'],-18,null,true);
        }
        $s['recentEvents'][]=[
            'startTs'=>(int)$a['startTs'],'peakTs'=>(int)$a['peakTs'],
            'durationMinutes'=>round($minutes,1),'riseK'=>round($delta,1),
            'startC'=>round((float)$a['startC'],1),'peakC'=>round((float)$a['peakC'],1),
            'peakFlowC'=>isset($a['peakFlowC']) ? round((float)$a['peakFlowC'],1) : null,
            'electricCorrelated'=>(bool)($electric['matched'] ?? false),
            'hysteresisDemandAtStart'=>$demand,
            'setpointMode'=>$setpointMode,
            'targetMaxDuringC'=>$a['targetMaxDuringC'] ?? null,
            'distinctRawSamples'=>(int)$a['distinctSamples'],
            'confidence'=>$lowConfidence?'low':'medium',
            'note'=>'WW-Ist-Anstieg, nicht zwingend Verdichterstart'
        ];
        if (count($s['recentEvents'])>24) {
            $s['recentEvents']=array_slice($s['recentEvents'],-24);
        }
        $s['cooldownPeak']=(float)$a['peakC'];
        $s['cooldownUntil']=(int)$a['peakTs']+150*60;
    }

    public static function report(array $s, int $archiveStart): array
    {
        if (($s['version'] ?? 0) !== self::VERSION) {
            return ['status'=>'not_started','events'=>0];
        }
        $start=(int)($s['observedFromTs'] ?? $archiveStart);
        return [
            'status'=>'diagnostic_only',
            'observedFromTs'=>$start,
            'observedUntilTs'=>(int)$s['observedUntilTs'],
            'historicalCoverageIncomplete'=>$start>$archiveStart+300,
            'events'=>(int)$s['events'],
            'electricMatched'=>(int)$s['electricMatched'],
            'withFlowHigh'=>(int)$s['withFlowHigh'],
            'withTargetDemand'=>(int)$s['withTargetDemand'],
            'lowConfidence'=>(int)$s['lowConfidence'],
            'actualRawMeasurements'=>(int)$s['observedRawPoints'],
            'held5MinuteSlots'=>(int)$s['heldSlots'],
            'missingOrOldSlots'=>(int)$s['missingOrOldSlots'],
            'rejectedNoise'=>(int)$s['rejectedNoise'],
            'incomplete'=>(int)$s['incomplete'],
            'recentEvents'=>array_reverse($s['recentEvents']),
            'byMonth'=>$s['byMonth'],
            'setpointModes'=>SEMDhwSetpointMode::report($s['setpointModes'] ?? null),
            'note'=>'Nur von archivierten WW-Ist-Rohwerten abgeleitete Aufheizereignisse. Unabhaengig von FlowC. Keine gesicherten Verdichterstarts, nicht mit thermal.dhw.cycles addieren.'
        ];
    }
}
