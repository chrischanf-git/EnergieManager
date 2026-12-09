<?php

declare(strict_types=1);
require __DIR__ . '/../EnergyAnalyzer/libs/ThermalCycles.php';

$cfg = ['heatingRiseK'=>8.0, 'dhwRiseK'=>16.0, 'dhwHysteresisK'=>4.0, 'maxCycleMinutes'=>180];
$start = intdiv(1800000000,300)*300;
$s = SEMThermalCycles::begin('temp-trace-not-runtime', $start, $start+9*3600, 41293);

// A fast ~20-minute heating rise followed by a VERY long 90-minute warm plateau.
// This models the real-world symptom: detected 100/160-minute *temperature traces*
// even though the actual heat-up is brief. Temperature readings here are fresh.
$flow = array_merge(
    array_fill(0,4,25.0),
    [27.0,30.0,33.0,36.0,36.5],
    array_fill(0,15,36.5),
    [36.0,35.0,33.0,32.0,29.0,26.0],
    array_fill(0,5,25.0)
);
foreach ($flow as $i=>$v) {
    SEMThermalCycles::addSample($s,$start+$i*300,$v,$v-3.0,46.5,47.0,$cfg,0);
}
$r = SEMThermalCycles::report($s);
assert($r['algorithmVersion'] === 3);
assert($r['schemaVersion'] === 1);
assert($r['heating']['cycles'] === 1, json_encode($r['heating']));
assert($r['heating']['meanTemperatureTraceMinutes'] >= 105.0,
    'The long cooling trace must not be hidden');
assert($r['heating']['meanRampMinutes'] >= 10.0 && $r['heating']['meanRampMinutes'] <= 30.0,
    'Ramp timing should be much closer to the observed 20-30 minute heat-up');
assert($r['heating']['confidence']['high'] === 1);
assert($r['recentCycles'][0]['compressorRuntimeMeasured'] === false);
assert($r['recentCycles'][0]['temperatureTraceMinutes'] >= 105);
assert($r['recentCycles'][0]['rampMinutes'] <= 30);
assert($r['flowFresh5minPercent'] === 100.0);

// A rapid 20K DHW rise must be distinguished from the subsequent temperature tail.
$waterStart = $start + 4*3600;
$ww = array_merge([24.0,24.0,24.0], [28.0,33.0,39.0,45.0],
    array_fill(0,9,45.0),[44.0,40.0,36.0,28.0,24.0]);
foreach ($ww as $i=>$v) {
    SEMThermalCycles::addSample($s,$waterStart+$i*300,$v,$v-4.0,41.0,46.0,$cfg,0);
}
$r = SEMThermalCycles::report($s);
assert($r['dhw']['cycles'] === 1, json_encode($r['dhw']));
assert($r['dhw']['meanRampMinutes'] <= 30.0);
assert($r['dhw']['meanTemperatureTraceMinutes'] > $r['dhw']['meanRampMinutes']);
assert($r['dhw']['dhwDemandAtStartCycles'] === 1);

// Sparse archive with carry-forward ages: 5-minute slots MUST NOT be counted
// as five-minute raw measurements. This is diagnostic, not an interpolation fix.
$sparse = SEMThermalCycles::begin('sparse',$start,$start+4*3600,0);
$vals = array_merge(array_fill(0,6,25.0),array_fill(0,6,34.0),
    array_fill(0,6,36.0),array_fill(0,6,31.0),array_fill(0,6,25.0));
foreach ($vals as $i=>$v) {
    $age = ($i%6)*300;
    SEMThermalCycles::addSample($sparse,$start+$i*300,$v,$v-3.0,46.0,47.0,$cfg,$age);
}
$sr=SEMThermalCycles::report($sparse);
assert($sr['flowFresh5minPercent'] < 25.0);
assert($sr['flowHeldOver15minSlots'] > 0);
assert($sr['flowHeldOver15minPercent'] > 25.0);
assert($sr['heating']['cycles'] === 1, json_encode($sr));
assert($sr['heating']['confidence']['low'] >= 1,
    'Sparse raw updates should be marked as uncertain');

// Counter: one reset is visible as an anomaly and NEVER summed as runtime.
SEMThermalCycles::addCounter($s,$start,1234.0);
SEMThermalCycles::addCounter($s,$start+1800,1234.5);
SEMThermalCycles::addCounter($s,$start+3600,0.0);
SEMThermalCycles::addCounter($s,$start+5400,0.2);
$r = SEMThermalCycles::report($s);
assert($r['operatingHoursCounter']['resetEvents'] === 1);
assert(abs($r['operatingHoursCounter']['measuredRuntimeHours']-0.7)<0.0001);
assert($r['operatingHoursCounter']['recentAnomalies'][0]['reason'] === 'counter_reset');

echo "PASS: thermal trace is not compressor runtime; rise-time, data freshness, DHW and counter anomalies\n";
