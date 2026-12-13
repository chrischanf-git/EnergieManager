<?php

declare(strict_types=1);
$smoke = file_get_contents(__DIR__ . '/smoke.php');
$smoke = substr($smoke, 0, strpos($smoke, 'print("PASS:'));
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', $smoke));
$m->testSet('PvCurrentVariable', 106);
$m->testSet('PvCurrentScale', 1.0);
$m->testSet('NoStationaryStorage', true);
$m->testSet('BatteryPlanningEnabled', false);
$GLOBALS['mockValues'][106] = 4000.0;
$GLOBALS['mockUpdates'][106] = time();
$now=time();
$next=intdiv($now,3600)*3600+3600;
$hours=[];
for($i=0;$i<24;$i++){
    $hours[]=['start_ts'=>$next+$i*3600,'end_ts'=>$next+($i+1)*3600,
        'forecast_power_w'=>3600.0,'valid'=>true];
}
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>true,'hours'=>$hours],JSON_THROW_ON_ERROR);
$GLOBALS['__sem_attributes'][$m->InstanceID]['PvCurrentHourHistory']='';
$r=json_decode($m->Recalculate(),true,512,JSON_THROW_ON_ERROR);
$diag=json_decode($m->GetDiagnostics(),true,512,JSON_THROW_ON_ERROR);
$f=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
assert($r['status']!== 'error');
assert($diag['initialPvGap']===false, json_encode($diag['invalidSlotSamples']));
assert($diag['pvCurrentHour']['method']==='conservative_live_extrapolation');
assert($f['slots'][0]['valid']===true);
assert($f['slots'][0]['pvForecastMethod']==='conservative_live_extrapolation');
assert(abs($f['slots'][0]['pvW']-2800)<.01);
assert(($f['slots'][0]['availableFlexibleW']??0)>=0);
assert(($f['slots'][0]['availableFlexibleW']??0)<=2800);
assert($diag['forecastCoverage']['initialPartialHourUncovered']===false);
assert(isset($GLOBALS['__sem_attributes'][$m->InstanceID]['PvCurrentHourHistory']));
$pvOut=json_decode($m->testValue('PvCurrentHourEstimate'),true,512,JSON_THROW_ON_ERROR);
assert($pvOut['status']==='estimated');

// A stale live input with no cached prior current hour must not unlock an unforecasted interval.
$GLOBALS['mockUpdates'][106]=time()-3600;
$GLOBALS['__sem_attributes'][$m->InstanceID]['PvCurrentHourHistory']='';
$m->Recalculate();
$f=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
assert($f['slots'][0]['valid']===false);
assert($f['slots'][0]['availableFlexibleW']===null);

// PVWetter explicitly rejects the forecast; a fresh actual reading must never
// override the global safety interlock for SmartCharge.
$GLOBALS['mockUpdates'][106]=time();
$GLOBALS['mockValues'][102]=false;
$m->Recalculate();
$f=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
assert($f['status']==='unavailable' || $f['status']==='partial');
assert($f['slots']===[] || $f['slots'][0]['availableFlexibleW']===null);
echo "PASS: manager nowcasts first hour from live PV, fails closed when stale/invalid, preserves SmartCharge guard\n";
