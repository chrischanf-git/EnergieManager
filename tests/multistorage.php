<?php
declare(strict_types=1);
// Reuse smoke mocks, then test configuration guards and dual storage group distribution.
ob_start();
require __DIR__ . '/smoke.php';
ob_end_clean();
$m->testSet('NoStationaryStorage', false);
$m->testSet('BatteryPlanningEnabled', true);
$m->testSet('BatterySocVariable', 104);
$m->testSet('BatteryCapacityKWh', 5.0);
$m->testSet('BatteryTargetSoc', 80.0);
$m->testSet('BatteryMaxChargeW', 2000);
$GLOBALS['mockValues'][104] = 50;
$m->testSet('EcoflowPlanningEnabled', true);
$m->testSet('EcoflowSocVariable', 105);
$m->testSet('EcoflowPowerVariable', 106);
$GLOBALS['mockVariables'][105] = 1;
$GLOBALS['mockVariables'][106] = 2;
$GLOBALS['mockValues'][105] = 10;
$GLOBALS['mockValues'][106] = -2.0;
$GLOBALS['mockUpdates'][105] = time();
$GLOBALS['mockUpdates'][106] = time();
$m->testSet('EcoflowCapacityKWh', 0.0);
$m->testSet('EcoflowMaxChargeW', 2000);
$m->Recalculate();
$bad=json_decode($m->GetForecast('smartcharge-main'),true);
assert($bad['status']==='unavailable');
$m->testSet('EcoflowCapacityKWh', 10.0);
$m->testSet('EcoflowTargetSoc', 80.0);
$m->Recalculate();
$ok=json_decode($m->GetForecast('smartcharge-main'),true);
assert(in_array($ok['status'], ['partial','ok'], true));
$diag=json_decode($m->GetDiagnostics(),true);
assert($diag['activeStorageGroups']===2);
assert($diag['ecoflowSoc']==10.0);
foreach($ok['slots'] as $slot) {
 if(!$slot['valid']) continue;
 assert($slot['storageChargeW'] <= 2800.001); // 4000 PV - 1200 house - 300 margin = 2500 W; conservative.
 assert($slot['availableFlexibleW'] >= 0);
}
echo "PASS: two storage groups, invalid configuration guard, conservative budget\n";
