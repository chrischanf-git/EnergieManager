<?php

declare(strict_types=1);
require_once __DIR__.'/../EnergyAnalyzer/libs/ThermalRuntimeAudit.php';

$zone=new DateTimeZone('Europe/Berlin');
$start=(new DateTimeImmutable('2026-03-28 00:00:00',$zone))->getTimestamp();
$state=['nextTs'=>$start,'runtimeAudit'=>SEMThermalRuntimeAudit::begin()];
$cursor=$start;
for ($d=0;$d<9;$d++) {
    $date=(new DateTimeImmutable('@'.$cursor))->setTimezone($zone);
    $end=$date->modify('tomorrow')->setTime(0,0)->getTimestamp();
    $hours=($end-$cursor)/3600;
    if ($d===1) { assert(abs($hours-23.0)<0.001, 'DST spring-forward day must last 23h'); }
    $t=$cursor;
    while ($t<$end) {
        $next=min($t+3600,$end);
        SEMThermalRuntimeAudit::counterInterval($state,$t,$next,0.25*($next-$t)/3600);
        $t=$next;
    }
    // 12 hourly spaced, half-hour heat events => 6h of corroborated pulses.
    for ($i=0;$i<12;$i++) {
        $a=$cursor+$i*3600;
        SEMThermalRuntimeAudit::electricCycle($state,'heating',[
            'matched'=>true,'startTs'=>$a,'endTs'=>$a+1800,'estimatedEnergyKWh'=>0.85
        ],true);
    }
    $cursor=$end;
    $state['nextTs']=$cursor;
}
$profile=SEMThermalRuntimeAudit::report($state);
assert($profile['status']==='comparison_available', json_encode($profile));
assert($profile['comparableDays']===9);
assert(abs($profile['totalRatio']-1.0)<0.02);
assert($profile['recentDays'][0]['period']==='2026-04-05');
$march29=array_values(array_filter($profile['recentDays'],static fn($r):bool=>$r['period']==='2026-03-29'));
assert($march29[0]['counterCoveragePct']===100.0);
assert($march29[0]['counterCoverageHours']===23.0);
assert($march29[0]['counterRuntimeHours']===5.75);
assert($march29[0]['comparable']===true);

// Duplicate corroborations must not inflate inferred compressor pulses.
$before=$profile['electricPulseHoursComparable'];
SEMThermalRuntimeAudit::electricCycle($state,'heating',[
    'matched'=>true,'startTs'=>$cursor-13*3600+300,'endTs'=>$cursor-13*3600+1500,'estimatedEnergyKWh'=>0.8
],false);
$duplicate=SEMThermalRuntimeAudit::report($state);
assert($duplicate['overlappingPulsesNotDoubleCounted']===1);
assert($duplicate['electricPulseHoursComparable']===$before);

// Very long periods between counter readings are intentionally not assigned
// to a specific day, even if the global counter increment looks plausible.
SEMThermalRuntimeAudit::counterInterval($state,$cursor,$cursor+9*3600,1.0);
$gap=SEMThermalRuntimeAudit::report($state);
assert($gap['skippedCounterIntervalsOver6h']===1);

// v0.3.13 checkpoint: may not have per-day audit state. No false backfill.
$old=['nextTs'=>$cursor,'startTs'=>$start, 'heating'=>['count'=>10]];
$noAudit=SEMThermalRuntimeAudit::report($old);
assert($noAudit['status']==='not_collected_yet');
SEMThermalRuntimeAudit::counterInterval($old,$cursor,$cursor+3600,0.5);
assert(is_array($old['runtimeAudit']??null));
assert(SEMThermalRuntimeAudit::report($old)['status']!=='not_collected_yet');

// Checkpoint growth bounded over a 15-year model, despite daily/monthly ledger.
$big=['nextTs'=>$cursor,'runtimeAudit'=>SEMThermalRuntimeAudit::begin()];
for($i=0;$i<700;$i++) {
    $ts=$start+$i*86400;
    SEMThermalRuntimeAudit::counterInterval($big,$ts,$ts+3600,0.2);
}
assert(count($big['runtimeAudit']['days'])<=SEMThermalRuntimeAudit::KEEP_DAYS);
assert(count($big['runtimeAudit']['months'])<=SEMThermalRuntimeAudit::KEEP_MONTHS);
assert(strlen(json_encode($big['runtimeAudit']))<50000);
echo "PASS: v0.3.14 counter vs electrical days, Berlin DST, overlap detection, legacy checkpoint, bounded memory\n";
