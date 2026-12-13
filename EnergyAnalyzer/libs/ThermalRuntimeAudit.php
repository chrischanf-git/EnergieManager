<?php

declare(strict_types=1);

/**
 * Conservative comparison of counter deltas and electrically corroborated
 * temperature events. Neither source is an actual compressor submeter.
 *
 * Calendar dates are explicitly Europe/Berlin; DST days may have 23/25 hours.
 * To keep the SymBox checkpoint bounded, only the most recent 45 days and at
 * most 190 monthly summaries are retained. Earlier measurements are NOT
 * retrospectively synthesized when upgrading a v0.3.13 checkpoint.
 */
final class SEMThermalRuntimeAudit
{
    public const VERSION = 1;
    public const KEEP_DAYS = 45;
    public const KEEP_MONTHS = 190;
    private const MAX_COUNTER_GAP = 6 * 3600;

    public static function begin(): array
    {
        return [
            'version'=>self::VERSION, 'firstObservedTs'=>null, 'lastObservedTs'=>null,
            'days'=>[], 'months'=>[], 'skippedCounterLongIntervals'=>0,
            'counterCrossMidnightIntervals'=>0, 'counterSpansOverTwoHours'=>0,
            'electricalOverlapSuppressed'=>0, 'lastElectricEndTs'=>null,
            'totalCyclesConsidered'=>0, 'totalCorroboratedCycles'=>0,
        ];
    }

    private static function &audit(array &$s): array
    {
        if (!isset($s['runtimeAudit']) || !is_array($s['runtimeAudit'])) {
            $s['runtimeAudit'] = self::begin();
        }
        return $s['runtimeAudit'];
    }

    private static function localDate(int $ts): string
    {
        return (new DateTimeImmutable('@'.$ts))
            ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    }

    private static function dayEndTs(string $key): int
    {
        return (new DateTimeImmutable($key.' 00:00:00',new DateTimeZone('Europe/Berlin')))
            ->modify('+1 day')->getTimestamp();
    }

    private static function emptyRow(): array
    {
        return [
            'counterHours'=>0.0, 'counterCoverageHours'=>0.0,
            'counterCoverageLongHours'=>0.0, 'counterIntervals'=>0,
            'electricHours'=>0.0, 'electricKWh'=>0.0,
            'cleanElectricHours'=>0.0, 'cleanElectricKWh'=>0.0,
            'heatingCycles'=>0, 'dhwCycles'=>0, 'cleanCycles'=>0,
        ];
    }

    private static function noteTime(array &$audit, int $ts): void
    {
        $audit['firstObservedTs'] = $audit['firstObservedTs'] === null
            ? $ts : min((int)$audit['firstObservedTs'],$ts);
        $audit['lastObservedTs'] = $audit['lastObservedTs'] === null
            ? $ts : max((int)$audit['lastObservedTs'],$ts);
    }

    /** Add one counter interval after the original monotonicity checks passed. */
    public static function counterInterval(array &$s, int $previousTs, int $ts, float $deltaH): void
    {
        $audit = &self::audit($s);
        $span = $ts-$previousTs;
        if ($span <= 0 || !is_finite($deltaH) || $deltaH < 0.0) { return; }
        if ($span > self::MAX_COUNTER_GAP) {
            ++$audit['skippedCounterLongIntervals'];
            return;
        }
        if ($span > 2*3600) { ++$audit['counterSpansOverTwoHours']; }
        self::noteTime($audit,$previousTs);
        self::noteTime($audit,$ts);
        if (self::localDate($previousTs)!==self::localDate($ts-1)) {
            ++$audit['counterCrossMidnightIntervals'];
        }
        $pointer = $previousTs;
        while ($pointer < $ts) {
            $day = self::localDate($pointer);
            $next = min($ts,self::dayEndTs($day));
            if ($next <= $pointer) { break; }
            $portion = ($next-$pointer)/$span;
            $hours = ($next-$pointer)/3600.0;
            foreach ([['days',$day],['months',substr($day,0,7)]] as [$kind,$key]) {
                $row = $audit[$kind][$key] ?? self::emptyRow();
                $row['counterHours'] += $deltaH*$portion;
                $row['counterCoverageHours'] += $hours;
                if ($span>2*3600) { $row['counterCoverageLongHours'] += $hours; }
                ++$row['counterIntervals'];
                $audit[$kind][$key] = $row;
            }
            $pointer = $next;
        }
        self::trim($audit);
    }

    /** Record a matched power pulse, not the full hydraulic temperature trace. */
    public static function electricCycle(array &$s, string $mode, array $electric,
        bool $clean): void
    {
        if (!(bool)($electric['matched'] ?? false)) { return; }
        $audit = &self::audit($s);
        $start = (int)($electric['startTs'] ?? 0);
        $end = (int)($electric['endTs'] ?? 0);
        $kWh = (float)($electric['estimatedEnergyKWh'] ?? 0);
        if ($start<=0 || $end<=$start || $end-$start>120*60
            || !is_finite($kWh) || $kWh < 0.05 || $kWh > 14) { return; }
        ++$audit['totalCyclesConsidered'];
        if ($audit['lastElectricEndTs'] !== null
            && $start < (int)$audit['lastElectricEndTs']) {
            // Two thermal triggers can match the SAME electrical pulse.
            // Never count that pulse twice in counter comparison.
            ++$audit['electricalOverlapSuppressed'];
            $audit['lastElectricEndTs'] = max($end,(int)$audit['lastElectricEndTs']);
            return;
        }
        $audit['lastElectricEndTs'] = $end;
        ++$audit['totalCorroboratedCycles'];
        self::noteTime($audit,$start);
        self::noteTime($audit,$end);
        $cursor=$start;
        while ($cursor<$end) {
            $day=self::localDate($cursor);
            $next=min($end,self::dayEndTs($day));
            if ($next<=$cursor) { break; }
            $fraction=($next-$cursor)/($end-$start);
            foreach ([['days',$day],['months',substr($day,0,7)]] as [$kind,$key]) {
                $row=$audit[$kind][$key]??self::emptyRow();
                $row['electricHours'] += ($next-$cursor)/3600.0;
                $row['electricKWh'] += $kWh*$fraction;
                if ($clean) {
                    $row['cleanElectricHours'] += ($next-$cursor)/3600.0;
                    $row['cleanElectricKWh'] += $kWh*$fraction;
                }
                if ($cursor===$start) {
                    ++$row[$mode==='dhw'?'dhwCycles':'heatingCycles'];
                    if ($clean) { ++$row['cleanCycles']; }
                }
                $audit[$kind][$key]=$row;
            }
            $cursor=$next;
        }
        self::trim($audit);
    }

    private static function trim(array &$audit): void
    {
        foreach (['days'=>self::KEEP_DAYS,'months'=>self::KEEP_MONTHS] as $kind=>$max) {
            if (count($audit[$kind]) <= $max) { continue; }
            ksort($audit[$kind],SORT_STRING);
            $audit[$kind]=array_slice($audit[$kind],-$max,null,true);
        }
    }

    private static function periodHours(string $period, bool $month): float
    {
        $tz=new DateTimeZone('Europe/Berlin');
        $d=new DateTimeImmutable($period.($month?'-01':'').' 00:00:00',$tz);
        $end=$d->modify($month?'+1 month':'+1 day');
        return ($end->getTimestamp()-$d->getTimestamp())/3600.0;
    }

    private static function rowReport(string $period, array $row, bool $month): array
    {
        $possible=self::periodHours($period,$month);
        $cover=min($possible,max(0.0,(float)$row['counterCoverageHours']));
        $counter=max(0.0,(float)$row['counterHours']);
        $electric=max(0.0,(float)$row['electricHours']);
        $rate=$possible>0?100.0*$cover/$possible:0.0;
        // 70% coverage for a month or 75% of a day. Because counter
        // increments are interpolated between observations, this comparison
        // is an indicator, not minute-accurate compressor verification.
        $comparable=$rate>=($month?70.0:75.0) && $counter>=0.1;
        return [
            'period'=>$period,
            'counterCoveragePct'=>round($rate,1),
            'counterCoverageHours'=>round($cover,2),
            'counterRuntimeHours'=>round($counter,2),
            'electricalPulseHours'=>round($electric,2),
            'electricalEnergyKWh'=>round((float)$row['electricKWh'],2),
            'cleanPulseHours'=>round((float)$row['cleanElectricHours'],2),
            'heatingCycles'=>(int)$row['heatingCycles'],
            'dhwCycles'=>(int)$row['dhwCycles'],
            'cleanCycles'=>(int)$row['cleanCycles'],
            'differenceMinutes'=>$comparable ? round(60.0*($electric-$counter),1):null,
            'ratioElectricToCounter'=>$comparable && $counter>=0.25
                ? round($electric/$counter,2):null,
            'comparable'=>$comparable,
            'interpolatedLongCounterHours'=>round((float)$row['counterCoverageLongHours'],2),
        ];
    }

    public static function report(array $s): array
    {
        $a=is_array($s['runtimeAudit']??null)?$s['runtimeAudit']:null;
        if ($a===null) {
            return ['status'=>'not_collected_yet','available'=>false,
                'note'=>'Ab Version 0.3.14 werden Vergleichstage schrittweise erfasst. Alte gespeicherte Zyklusstatistiken bleiben gueltig, koennen aber nicht rueckwirkend in einzelne Vergleichstage aufgeteilt werden.'];
        }
        $until=(int)($s['nextTs']??0);
        $days=[];
        $months=[];
        foreach (($a['days']??[]) as $day=>$row) {
            if (self::dayEndTs($day)>$until) { continue; } // no partial future day
            $days[]=self::rowReport($day,$row,false);
        }
        foreach (($a['months']??[]) as $month=>$row) {
            $months[]=self::rowReport($month,$row,true);
        }
        usort($days, static fn(array $x,array $y):int => strcmp($y['period'],$x['period']));
        usort($months, static fn(array $x,array $y):int => strcmp($y['period'],$x['period']));
        $comparable=array_values(array_filter($days, static fn(array $d):bool=>$d['comparable']));
        $counterSum=array_sum(array_column($comparable,'counterRuntimeHours'));
        $electricSum=array_sum(array_column($comparable,'electricalPulseHours'));
        $cleanElectricSum=array_sum(array_column($comparable,'cleanPulseHours'));
        $cleanCyclesSum=array_sum(array_column($comparable,'cleanCycles'));
        $sumAbs=0.0;
        foreach ($comparable as $day) { $sumAbs+=abs($day['differenceMinutes']); }
        $covered=count($comparable);
        $status=count($days)===0 ? 'awaiting_full_days'
            : ($covered<7 || $counterSum<5.0 ? 'insufficient_coverage'
                : ($electricSum<2.0 || (int)($a['totalCorroboratedCycles']??0)<8
                    ? 'insufficient_electrical_evidence'
                    : ($cleanElectricSum<2.0 || $cleanCyclesSum<8
                        ? 'insufficient_clean_evidence' : 'comparison_available')));
        return [
            'status'=>$status, 'available'=>$status==='comparison_available',
            'firstObservedTs'=>$a['firstObservedTs']??null,
            'lastObservedTs'=>$a['lastObservedTs']??null,
            'comparableDays'=>$covered,
            'counterHoursComparable'=>round($counterSum,2),
            'electricPulseHoursComparable'=>round($electricSum,2),
            'cleanElectricPulseHoursComparable'=>round($cleanElectricSum,2),
            'cleanCorroboratedCyclesComparable'=>(int)$cleanCyclesSum,
            'meanAbsDifferenceMinutesPerDay'=>$covered ? round($sumAbs/$covered,1):null,
            'totalRatio'=>$counterSum>=0.25 ? round($electricSum/$counterSum,2):null,
            'recentDays'=>array_slice($days,0,21),
            'monthly'=>array_slice($months,0,12),
            'skippedCounterIntervalsOver6h'=>$a['skippedCounterLongIntervals']??0,
            'counterIntervalsOver2h'=>$a['counterSpansOverTwoHours']??0,
            'counterIntervalsCrossingMidnight'=>$a['counterCrossMidnightIntervals']??0,
            'overlappingPulsesNotDoubleCounted'=>$a['electricalOverlapSuppressed']??0,
            'note'=>'Vergleich zwischen Betriebsstundenzuwachs und zeitlich passenden elektrischen Hauslast-Spitzen. Zaehlertyp (Verdichter/Pumpe/Gesamtbetrieb) muss bekannt sein. Gegenprobe nur bei genuegender Zaehler-Abdeckung und abgeschlossenen Kalendertagen; Intervalle bis 6h werden zeitanteilig zugeordnet, laengere verworfen. Ratio ist KEIN Kalibrierfaktor. Kein automatischer Heizstromaufschlag und keine Eingriffe in die Wallboxsteuerung.'
        ];
    }
}
