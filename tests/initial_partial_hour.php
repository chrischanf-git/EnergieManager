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
$now = time();
$next = (int)(floor($now / 3600) + 1)*3600;
$hours=[];
for ($i=0; $i<24; $i++) {
    $hours[]=['start_ts'=>$next+$i*3600,'end_ts'=>$next+($i+1)*3600,'forecast_power_w'=>4000,'valid'=>true];
}
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>true,'hours'=>$hours]);
// Intentionally test the *no cached hour and no live PV* failure path.
$GLOBALS['__sem_attributes'][$m->InstanceID]['PvCurrentHourHistory']='';
$summary=json_decode($m->Recalculate(),true);
$diag=json_decode($m->GetDiagnostics(),true);
$forecast=json_decode($m->GetForecast('smartcharge-main'),true);
assert($diag['parsedPvSlots']===24);
assert($diag['initialPvGap']===true);
assert($diag['usableSlots']>0);
assert($forecast['slots'][0]['valid']===false);
assert($forecast['slots'][1]['valid']===true);
assert($forecast['slots'][1]['availableFlexibleW']!==null);
assert($summary['status']==='partial');
print("PASS: initial uncovered partial hour does not invalidate later storage planning\n");
