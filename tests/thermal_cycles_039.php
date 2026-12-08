<?php

declare(strict_types=1);
require __DIR__ . '/../EnergyAnalyzer/libs/ThermalCycles.php';

$cfg = ['heatingRiseK'=>8.0,'dhwRiseK'=>16.0,'dhwHysteresisK'=>4.0,'maxCycleMinutes'=>180];
$start = 1800000000; // 5-minute aligned UTC timestamp
$start = intdiv($start, 300) * 300;
$s = SEMThermalCycles::begin('hello',$start,$start+3*3600,111);
// An ordinary 20-30 minute heating ramp, then coolant flow cool-down.
$heat = [25,25,27,30,33,36,36,35,32,28,25];
foreach ($heat as $i=>$flow) {
    SEMThermalCycles::addSample($s,$start+$i*300,(float)$flow,$flow-4.0,46.0,46.0,$cfg);
}
$r=SEMThermalCycles::report($s);
assert($r['heating']['cycles']===1, 'Expected one heat cycle');
assert($r['dhw']['cycles']===0);
assert($r['heating']['meanRiseK']===11.0);
assert($r['heating']['meanDurationMinutes']>=30 && $r['heating']['meanDurationMinutes']<=60);
// A 20 K supply rise with a 4-K DHW hysteresis demand signal.
$water = [25,25,29,34,40,45,45,39,35,28];
foreach ($water as $i=>$flow) {
    SEMThermalCycles::addSample($s,$start+3600+$i*300,(float)$flow,$flow-6.0,41.0,46.0,$cfg);
}
$r=SEMThermalCycles::report($s);
assert($r['heating']['cycles']===1);
assert($r['dhw']['cycles']===1);
assert($r['dhw']['dhwDemandAtStartCycles']===1);
assert($r['dhw']['meanRiseK']===20.0);
assert($r['dhwDemandSlots']>0);
// Missing sensor data must not fabricate a completed cycle.
foreach ([25,25,28,31,34,37,null,null,null] as $i=>$v) {
    SEMThermalCycles::addSample($s,$start+7200+$i*300,$v===null?null:(float)$v,null,null,null,$cfg);
}
$r=SEMThermalCycles::report($s);
assert($r['incompleteCycles']>=1);
assert($r['heating']['cycles']===1);
// Runtime counter: monotonically increasing hours, no summing of absolute readings.
SEMThermalCycles::addCounter($s,$start,100.0);
SEMThermalCycles::addCounter($s,$start+1800,100.5);
SEMThermalCycles::addCounter($s,$start+3600,101.0);
SEMThermalCycles::addCounter($s,$start+5400,2.0);      // device counter reset
SEMThermalCycles::addCounter($s,$start+7200,2.5);
SEMThermalCycles::addCounter($s,$start+7500,30.0);     // impossible +27.5h in 5min
$r=SEMThermalCycles::report($s);
assert(abs($r['operatingHoursCounter']['measuredRuntimeHours']-1.5)<1e-8);
assert($r['operatingHoursCounter']['resetEvents']===1);
assert($r['operatingHoursCounter']['implausibleIntervals']===1);
assert(count($r['recentCycles'])===2);
echo "PASS: raw 5-min heat/DHW ramps, 4-K hysteresis, missing-data rejection, and cumulative-hours delta/reset guards\n";
