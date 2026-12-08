<?php

declare(strict_types=1);
require __DIR__ . '/../EnergyAnalyzer/libs/WallboxEpoch.php';
require __DIR__ . '/../EnergyAnalyzer/libs/ThermalContext.php';

// 15 days of aligned hours; wallbox did not exist for the first 10 days.
$start = 1790006400;
$install = $start + 10 * 86400;
$end = $start + 15 * 86400;
$state = SEMThermalContext::begin('fingerprint1', $start, $end, $install);
for ($ts=$start; $ts<$end; $ts+=3600) {
    $i = intdiv($ts - $start,3600);
    $heating = (intdiv($i,24) + intdiv($i % 24,6)) % 2 === 0;
    $device = ($i % 24) === 2 ? 200 : 20;
    $wallbox = $ts >= $install ? 600 : null;
    SEMThermalContext::addHour($state, $ts, [
        'HousePower' => ($heating ? 2500 : 1200) + ($wallbox ?? 0),
        'OutsideC'=> -3.0, 'WallboxPower'=>$wallbox,
        'WasherPower'=>$device, 'DryerPower'=>10,
        'FlowC'=>$heating ? 37 : 25,
        'ReturnC'=>$heating ? 30 : 25,
        'HotWaterC' => 46.0 + ($i % 12 >= 6 ? 2 : 0)
    ]);
}
$state['nextTs'] = $end;
$report = SEMThermalContext::report($state);
assert($report['status'] === 'completed');
assert($report['normalizedHouseHours'] === 360);
assert($report['unpairedWallboxHours'] === 0);
assert($report['applianceExcludedHours'] === 360);
assert($report['heatingSignalHours'] > 120);
assert($report['idleSignalHours'] > 120);
assert($report['dhwRiseHours'] > 0);
assert($report['estimatedHeatingContextDifferenceW'] !== null);
assert($report['estimatedHeatingContextDifferenceW'] > 1100 && $report['estimatedHeatingContextDifferenceW'] < 1400);
assert(count($report['matchedGroups'])>=3);

// No invented wallbox zero once the car is present, and no fabricated
// heating power when temperature sensors or device power are absent.
$fail = SEMThermalContext::begin('fail', $start, $start+86400, $start);
for($i=0;$i<24;$i++){
    SEMThermalContext::addHour($fail, $start + $i*3600, [
        'HousePower'=>1300.0, 'OutsideC'=>0.0,'FlowC'=>33.0,'ReturnC'=>29.0,
        'HotWaterC'=>45.0,'WasherPower'=>null,'DryerPower'=>null,'WallboxPower'=>null
    ]);
}
$fail['nextTs']=$fail['endTs'];
$r=SEMThermalContext::report($fail);
assert($r['normalizedHouseHours']===0);
assert($r['unpairedWallboxHours']===24);
assert($r['estimatedHeatingContextDifferenceW']===null);

// DHW indicator must NOT infer a rise across a missing hour.
$gap = SEMThermalContext::begin('gap',$start,$start+4*3600,$start+6*3600);
foreach ([0=>44.0,1=>45.0,2=>null,3=>48.0] as $i=>$temp) {
    SEMThermalContext::addHour($gap,$start+$i*3600,['HousePower'=>1200.0,
        'OutsideC'=>0.0,'HotWaterC'=>$temp]);
}
assert($gap['dhwRiseHours']===0);
echo "PASS: thermal matched outdoor + time bands, wallbox boundary, DHW continuity and missing-data guards\n";
