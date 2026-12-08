<?php

declare(strict_types=1);
require_once __DIR__ . '/../libs/ApplianceRecommendations.php';

$now = 1796760000;
$hour = intdiv($now,3600)*3600;
$slots = [];
for ($i=0; $i<26; ++$i) {
    $slots[] = ['startTs'=>$hour + $i*3600, 'endTs'=>$hour+($i+1)*3600,
        'valid'=>true, 'availableFlexibleW'=>in_array($i,[7,8,9],true)?2200.0:0.0];
}
$forecast = ['status'=>'partial', 'forecastId'=>'sem-test', 'validUntil'=>$now+3600, 'slots'=>$slots];
$washer=['cycles'=>14,'meanEnergyKWh'=>1.000,'meanDurationMinutes'=>60,
    'averagePowerShape15mW'=>[0=>1000,1=>1000,2=>1000,3=>1000]];
$dryer=['cycles'=>10,'meanEnergyKWh'=>1.000,'meanDurationMinutes'=>120,
    'averagePowerShape15mW'=>array_fill(0,8,500)];
$r=SEMApplianceRecommendations::build($forecast,['washer'=>$washer,'dryer'=>$dryer],$now,5,100);
assert($r['schemaVersion']===1 && $r['status']==='recommendations_available');
assert($r['devices']['washer']['status']==='ok');
assert($r['devices']['washer']['recommendations'][0]['pvSharePct']===100.0);
assert($r['devices']['washer']['recommendations'][0]['startTs']>=$now+1800);
assert($r['devices']['dryer']['recommendations'][0]['pvSharePct']===100.0);
foreach ($r['devices'] as $device) {
    assert(count($device['recommendations'])<=3);
    foreach ($device['recommendations'] as $window) {
        assert($window['startTs']+$device['meanDurationMinutes']*60<=$hour+27*3600);
        assert($window['notCoveredByBudgetWh']>=0);
    }
}
// All valid forecast hours, but no available solar budget: do not suggest a random start.
$noSolar=$forecast;
foreach ($noSolar['slots'] as &$slot) { $slot['availableFlexibleW']=0.0; }
unset($slot);
$r=SEMApplianceRecommendations::build($noSolar,['washer'=>$washer,'dryer'=>$dryer],$now);
assert($r['status']==='no_recommendation');
assert($r['devices']['washer']['status']==='no_meaningful_pv_window');
assert($r['devices']['washer']['recommendations']===[]);
// Missing appliance archives must be distinguished from absent PV.
$r=SEMApplianceRecommendations::build($forecast,['washer'=>array_replace($washer,['cycles'=>2]),'dryer'=>[]],$now);
assert($r['devices']['washer']['status']==='insufficient_programmes');
assert($r['devices']['dryer']['status']==='insufficient_programmes');
// No full valid forecast interval: no phantom interpolate.
$broken=$forecast;
foreach ($broken['slots'] as &$slot) { $slot['valid']=false; }
unset($slot);
$r=SEMApplianceRecommendations::build($broken,['washer'=>$washer],$now);
assert($r['status']==='forecast_unavailable');
// Energy mismatch must not leak as false 100% PV coverage.
$r=SEMApplianceRecommendations::build($forecast,['washer'=>array_replace($washer,['meanEnergyKWh'=>3.0])],$now);
assert($r['devices']['washer']['status']==='programme_energy_mismatch');
// Invalid intervals in the middle cannot silently be treated as valid.
$broken=$forecast;
$broken['slots'][7]['valid']=false; $broken['slots'][8]['valid']=false; $broken['slots'][9]['valid']=false;
$r=SEMApplianceRecommendations::build($broken,['washer'=>$washer],$now);
assert($r['devices']['washer']['status']==='no_meaningful_pv_window');
echo "PASS: v0.3.8 read-only appliance planning, reserve, consistency, full-coverage and no-solar fallback\n";
