<?php

declare(strict_types=1);
require_once __DIR__ . '/../EnergyAnalyzer/libs/ThermalCycles.php';
require_once __DIR__ . '/../EnergyAnalyzer/libs/HeatCycleShardState.php';

$cfg=['heatingRiseK'=>8.0,'dhwRiseK'=>16.0,'dhwHysteresisK'=>4.0,
    'maxCycleMinutes'=>180,'electricRiseW'=>1699.0];
$start=intdiv(1800000000,300)*300;
$s=SEMThermalCycles::begin('dhw-independent',$start,$start+24*3600*21,41293);
$lastRawTs=null; $lastRawC=null;
for ($i=0; $i<21*24*12; ++$i) {
    $ts=$start+$i*300;
    $minuteInDay=($i%288)*5;
    $c=46.5;
    // One daily 35-minute DHW reheat. The supply is deliberately absent:
    // a strictly FlowC-based detector must miss all of these events.
    if ($minuteInDay>=1140 && $minuteInDay<1160) $c=41.0;
    if ($minuteInDay>=1160 && $minuteInDay<1170) $c=42.5;
    if ($minuteInDay>=1170 && $minuteInDay<1180) $c=44.5;
    if ($minuteInDay>=1180) $c=46.5;
    // Actual sensor reports only every ten minutes. Held 5-minute slots
    // must not be interpreted as additional raw measurements.
    if ($minuteInDay%10===0) {
        $lastRawTs=$ts; $lastRawC=$c;
    }
    $age=$ts-$lastRawTs;
    SEMThermalCycles::addSample($s,$ts,null,null,$lastRawC,47.0,$cfg,
        null,650.0,0,3.0,false,$age);
}
$r=SEMThermalCycles::report($s);
assert($r['dhw']['cycles']===0, 'Strict FlowC detector should not invent events without supply');
assert($r['dhwTemperatureEvents']['events']>=18 && $r['dhwTemperatureEvents']['events']<=22,
    'Independent hot-water detector should find daily WW-reheating events: '.json_encode($r['dhwTemperatureEvents']));
assert($r['dhwTemperatureEvents']['actualRawMeasurements']<21*24*12);
assert($r['dhwTemperatureEvents']['withTargetDemand']>=15);
assert($r['dhwTemperatureEvents']['electricMatched']===0);
$s['nextTs']=$start+21*24*3600;
$pieces=SEMHeatCycleShardState::split($s);
$reload=SEMHeatCycleShardState::join($pieces);
assert(SEMThermalCycles::report($reload)['dhwTemperatureEvents']['events']
    ===$r['dhwTemperatureEvents']['events'], 'independent detector survives sharded A/B checkpoint');

// A single implausible raw outlier must not count as a reheat.
$q=SEMDhwTemperatureEvents::begin($start);
for($i=0;$i<30;$i++){
    $c=$i===3?49.0:41.0;
    SEMDhwTemperatureEvents::addSample($q,$start+$i*300,$c,0,47.0,
        null,null,[],$cfg);
}
assert(SEMDhwTemperatureEvents::report($q,$start)['events']===0, 'single-sample spike rejected');

// Held readings, repeated across five-minute bins, do not become 12 fresh points.
$t=SEMDhwTemperatureEvents::begin($start);
for($i=0;$i<12;$i++){
    SEMDhwTemperatureEvents::addSample($t,$start+$i*300,41.0,$i*300,
        47.0,null,null,[],$cfg);
}
assert(SEMDhwTemperatureEvents::report($t,$start)['actualRawMeasurements']===1);

echo "PASS: independent DHW-temperature reheat events, distinct raw samples, no false FlowC cycles or one-point spikes\n";
