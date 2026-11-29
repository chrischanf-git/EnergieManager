<?php
declare(strict_types=1);
// Reuse offline smoke scaffolding, but insert a second real-shape scenario before its final print.
$smoke = file_get_contents(__DIR__ . '/smoke.php');
$smoke = substr($smoke, 0, strpos($smoke, 'print("PASS:'));
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', $smoke));
$m->testSet('NoStationaryStorage', true);
$m->testSet('HotWaterTemperatureVariable', 105);
$m->testSet('HotWaterTargetVariable', 106);
$m->testSet('FlowTemperatureVariable', 107);
$m->testSet('ReturnTemperatureVariable', 108);
foreach ([105=>428.8,106=>469.76,107=>437.76,108=>412.8] as $id=>$val) {
    $GLOBALS['mockValues'][$id]=$val;
    $GLOBALS['mockVariables'][$id]=2;
    $GLOBALS['mockUpdates'][$id]=time();
}
$slots=[];
for ($i=0;$i<25;$i++) {
    $slots[]=['index'=>$i,'start_ts'=>$start+$i*3600,'end_ts'=>$start+($i+1)*3600,'forecast_power_w'=>4000, 'forecast_energy_wh_full_hour'=>4000,'valid'=>true];
}
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>true,'hours'=>$slots]);
$diag=json_decode($m->Recalculate(),true);
$d=json_decode($m->GetDiagnostics(),true);
assert($d['parsedPvSlots']===25);
assert(abs($d['hotWaterC'] - 42.88)<0.0001);
assert(abs($d['hotWaterTargetC'] - 46.976)<0.0001);
assert(abs($d['flowC'] - 43.776)<0.0001);
assert($diag['status']!=='unavailable');
$slots[2]['valid']=false;
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>true,'hours'=>$slots]);
$d2=json_decode($m->Recalculate(),true);
assert($d2['status']==='partial');
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>false,'hours'=>$slots]);
$d3=json_decode($m->Recalculate(),true);
assert($d3['status']==='unavailable');
print("PASS: PVWetter snake_case, validity, KNX scaling\n");
