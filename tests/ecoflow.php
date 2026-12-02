<?php
declare(strict_types=1);
ob_start();require __DIR__.'/smoke.php';ob_end_clean();
$m->testSet('NoStationaryStorage',false);
$m->testSet('EcoflowPlanningEnabled',true);
$m->testSet('EcoflowSocVariable',105);
$m->testSet('EcoflowPowerVariable',106);
$m->testSet('EcoflowBatteryChargeSignVariable',107);
$m->testSet('EcoflowDeviceCountVariable',108);
$m->testSet('EcoflowOnlineCountVariable',109);
$m->testSet('EcoflowCapacityKWh',10.0);
$m->testSet('EcoflowMaxChargeW',2500);
foreach ([105=>10,106=>1000.0,107=>-1000.0,108=>2,109=>2] as $id=>$v) {
  $GLOBALS['mockVariables'][$id]=2;$GLOBALS['mockUpdates'][$id]=time();$GLOBALS['mockValues'][$id]=$v;
}
$m->Recalculate();$d=json_decode($m->GetDiagnostics(),true);
assert($d['ecoflowTelemetry']['groupOnline'] === true);
assert(!isset($d['ecoflowTelemetry']['powerSignCheck']));
assert((float)$d['ecoflowTelemetry']['batteryChargePositiveW']['value'] === -1000.0);
$GLOBALS['mockValues'][109]=1;
$m->Recalculate();$d=json_decode($m->GetDiagnostics(),true);
assert($d['ecoflowTelemetry']['groupOnline'] === false);
assert(in_array('ecoflow_group_not_fully_online',$d['issues'],true));
$forecast=json_decode($m->GetForecast('smartcharge-main'),true);
assert($forecast['status']==='unavailable');
echo "PASS: EcoFlow telemetry polarity and offline group budget guard\n";
