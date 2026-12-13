<?php

declare(strict_types=1);
$smoke = file_get_contents(__DIR__ . '/smoke.php');
$smoke = substr($smoke, 0, strpos($smoke, 'print("PASS:'));
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', $smoke));
$m->testSet('NoStationaryStorage', false);
$m->testSet('BatteryPlanningEnabled', true);
$m->testSet('BatterySocVariable', 104);
$m->testSet('BatteryCapacityKWh', 10.0);
$m->testSet('BatteryMaxChargeW', 3000);
$m->testSet('BatteryTargetSoc', 80.0);
$now=time();
$next=(int)(floor($now/3600)+1)*3600;
$hours=[];
for($i=0;$i<24;$i++){
    $hours[]=['start_ts'=>$next+$i*3600,'end_ts'=>$next+($i+1)*3600,
        'forecast_power_w'=>4000,'valid'=>true];
}
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>true,'hours'=>$hours]);
// Intentionally test the *no cached hour and no live PV* failure path.
$GLOBALS['__sem_attributes'][$m->InstanceID]['PvCurrentHourHistory']='';
$m->Recalculate();
$diag=json_decode($m->GetDiagnostics(),true,512,JSON_THROW_ON_ERROR);
$forecast=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
$cov=$diag['forecastCoverage'];
assert($forecast['status']==='partial','public v1 status must remain conservative');
assert($cov['initialPartialHourUncovered']===true);
assert($cov['fullHours']['total']>=22 && $cov['fullHours']['unavailable']===0,json_encode($cov));
assert($cov['fullHours']['usable']===$cov['fullHours']['total']);
assert($cov['fractionalIntervals'][0]['currentHour']===true);
assert($cov['fractionalIntervals'][0]['valid']===false);
assert($forecast['slots'][0]['availableFlexibleW']===null,'uncovered partial interval must not release budget');
assert(!isset($forecast['coverage']),'v1 SmartCharge contract stays unmodified');
echo "PASS: distinct full-hour coverage diagnostics without optimistic SmartCharge budget or changed v1 schema\n";
