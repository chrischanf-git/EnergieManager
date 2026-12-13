<?php

declare(strict_types=1);
require_once __DIR__.'/../libs/HeatingOutlook.php';
$project=dirname(__DIR__);
$heat=file_get_contents($project.'/EnergyAnalyzer/libs/ThermalCycles.php');
$mod=file_get_contents($project.'/EnergyAnalyzer/module.php');
$dashboard=file_get_contents($project.'/libs/dashboard.html');
$manager=file_get_contents($project.'/EnergyManager/module.php');
assert(str_contains($heat,'SEMThermalRuntimeAudit::counterInterval'));
assert(str_contains($heat,'SEMThermalRuntimeAudit::electricCycle'));
assert(str_contains($heat,'\'runtimeValidation\'=>$audit'));
assert(str_contains($mod,"'runtimeComparableDays'"));
foreach (['Gegenprobe · Betriebsstundenzähler und elektrische Heizphasen','Kombinierte Gruppen: Außentemperatur und Tageszeit','counterCoveragePct','overlappingPulsesNotDoubleCounted'] as $name){
    assert(str_contains($dashboard,$name),$name);
}
assert(str_contains($manager,'SEMHeatingOutlook::build'));

// The read-only heating summary includes audit evidence WITHOUT changing
// the existing flexible budget or applying the electric reference as load.
$now=1796800000;
$hour=['startTs'=>$now,'endTs'=>$now+3600];
$forecast=['slots'=>[$hour+['houseW'=>1400,'availableFlexibleW'=>900]]];
$temps=[['startTs'=>$now,'tempC'=>-1]];
$context=['status'=>'completed','processedUntil'=>$now-300,'matchedGroups'=>[]];
$cycles=['status'=>'completed','algorithmVersion'=>3,'electricalPatterns'=>[],
    'runtimeValidation'=>['status'=>'comparison_available','comparableDays'=>11,
       'counterHoursComparable'=>20.5,'electricPulseHoursComparable'=>18.2,
       'meanAbsDifferenceMinutesPerDay'=>12.8,'totalRatio'=>0.89]];
$res=SEMHeatingOutlook::build($forecast,$temps,$context,$cycles,$now);
assert($res['runtimeValidation']['status']==='comparison_available');
assert($res['runtimeValidation']['comparableDays']===11);
assert($res['runtimeValidation']['totalRatio']===0.89);
assert($res['slots'][0]['electricalCycleReference']===null);
assert($res['appliedToHouseForecast']===false);
assert($res['appliedToSmartChargeBudget']===false);
assert($forecast['slots'][0]['houseW']===1400);
assert($forecast['slots'][0]['availableFlexibleW']===900);
echo "PASS: v0.3.14 dashboard audit, manager read-only outlook and unchanged SmartCharge budget\n";
