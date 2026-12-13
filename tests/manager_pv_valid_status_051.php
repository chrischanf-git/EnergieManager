<?php

declare(strict_types=1);
// End-to-end mock: the only formerly missing component is the current PV
// partial hour. All future PV, temperature, house archive and storage sources
// are valid, so the public v1 status may become 'ok' (with an estimated note).
$smoke = file_get_contents(__DIR__ . '/smoke.php');
$smoke = substr($smoke, 0, strpos($smoke, 'print("PASS:'));
$smoke = str_replace(
    'function IPS_GetInstanceListByModuleID(string $guid): array {return [];}',
    'function IPS_GetInstanceListByModuleID(string $guid): array {return $guid==="{43192F0B-135B-4CE7-A0A7-1475603F3060}" && ($GLOBALS["__archive_ready"] ?? false) ? [19104]:[];}',
    $smoke
);
function AC_GetLoggingStatus(int $archive, int $id): bool {return $archive===19104 && $id===103;}
function AC_GetAggregatedValues(int $archive, int $id, int $level, int $start, int $end, int $count): array {
    if ($id!==103) return [];
    $rows=[];
    $now=time();
    for($i=1;$i<=96;$i++){
        $ts=intdiv($now,3600)*3600-$i*3600;
        if($ts<$start||$ts>$end)continue;
        $rows[]=['TimeStamp'=>$ts,'Avg'=>1150,'Min'=>950,'Max'=>1400,'Duration'=>3600];
    }
    return $rows;
}
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', $smoke));
$GLOBALS['__archive_ready']=true;
$m->testSet('PvCurrentVariable', 106);
$m->testSet('UseAnalyzerForecast',false);
$m->testSet('NoStationaryStorage',true);
$m->testSet('HouseMeasurementMode',1);
$GLOBALS['mockValues'][106]=4000.0;
$GLOBALS['mockVariables'][108]=3;
$GLOBALS['mockValues'][108]='';
$GLOBALS['mockUpdates'][108]=time();
$m->testSet('WeatherForecastVariable',108);
$m->testSet('OutsideTemperatureVariable',104);
$GLOBALS['mockValues'][104]=2.0;
$now=time();$next=intdiv($now,3600)*3600+3600;
$pv=[];$weather=[];
for($i=0;$i<48;$i++){
    $t=$next+$i*3600;
    $weather[]=['start_ts'=>$t,'end_ts'=>$t+3600,'tempC'=>2.0,'valid'=>true];
    $pv[]=['start_ts'=>$t,'end_ts'=>$t+3600,'forecast_power_w'=>3600.0,'valid'=>true];
}
$GLOBALS['mockValues'][101]=json_encode(['valid_for_automation'=>true,'hours'=>$pv],JSON_THROW_ON_ERROR);
$GLOBALS['mockValues'][108]=json_encode(['valid'=>true,'hours'=>$weather],JSON_THROW_ON_ERROR);
$GLOBALS['mockUpdates'][106]=time();
$GLOBALS['__sem_attributes'][$m->InstanceID]['PvCurrentHourHistory']='';
$res=json_decode($m->Recalculate(),true,512,JSON_THROW_ON_ERROR);
$diag=json_decode($m->GetDiagnostics(),true,512,JSON_THROW_ON_ERROR);
$forecast=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
assert($res['status']==='ok',json_encode(['issues'=>$forecast['issues'],'diag'=>$diag['invalidSlotSamples']],JSON_UNESCAPED_UNICODE));
assert($forecast['status']==='ok');
assert($forecast['slots'][0]['valid']===true);
assert($forecast['slots'][0]['pvForecastMethod']==='conservative_live_extrapolation');
assert($forecast['slots'][0]['quality']==='estimated');
assert($forecast['slots'][0]['availableFlexibleW']<=2800);
assert($diag['forecastCoverage']['initialPartialHourUncovered']===false);
assert($diag['forecastCoverage']['fullHours']['unavailable']===0);
echo "PASS: complete sources + conservative current PV => ok, no false partial status\n";
