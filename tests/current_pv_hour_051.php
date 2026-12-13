<?php

declare(strict_types=1);
require_once __DIR__ . '/../libs/CurrentHourPv.php';

$hour = 1797170400; // artificial UTC clock-hour start
$key='mock-pv-26684';
$state=SEMCurrentHourPv::decode('', $key);
assert(($state['sourceKey']??null)===$key);

// A fresh current-hour live reading conservatively extrapolates only into the future.
$now=$hour+1200;
$state=SEMCurrentHourPv::recordSample($state, $now-240, 2800.0, $now-240);
$state=SEMCurrentHourPv::recordSample($state, $now, 2000.0, $now);
$e=SEMCurrentHourPv::estimate($state,$now);
assert($e['status']==='estimated');
assert($e['method']==='conservative_live_extrapolation');
assert(abs($e['remainingAverageW']-1400)<.01);
assert(abs($e['remainingEnergyWh']-1400*(2400/3600))<.02);
assert($e['remainingEnergyWh'] < $e['remainingAverageW']); // no double-counted elapsed production

// Forecaster saved this exact whole hour while it was still future.
$earlier=$hour-900;
$past=SEMCurrentHourPv::decode('', $key);
$past=SEMCurrentHourPv::rememberForecast($past,[
    ['start'=>$hour,'end'=>$hour+3600,'power'=>1800.0],
    ['start'=>$hour+3600,'end'=>$hour+7200,'power'=>2400.0],
    ['start'=>$hour+10,'end'=>$hour+3600,'power'=>9999], // a fractional slot must not be cached
], $earlier);
$reloaded=SEMCurrentHourPv::decode(json_encode($past,JSON_THROW_ON_ERROR), $key);
assert(count($reloaded['forecastHours'])===2);
$covered=SEMCurrentHourPv::estimate($reloaded,$now);
assert($covered['method']==='cached_prior_hour_forecast');
assert(abs($covered['remainingAverageW']-1260)<.01);
$reloaded=SEMCurrentHourPv::recordSample($reloaded,$now,2000,$now);
$combined=SEMCurrentHourPv::estimate($reloaded,$now);
assert($combined['method']==='cached_forecast_capped_by_live');
assert(abs($combined['remainingAverageW']-1700)<.01);
assert($combined['remainingAverageW'] <= $covered['cachedHourlyForecastW']);

// No old measurement may silently turn into a live reading.
$stale=SEMCurrentHourPv::decode('',$key);
$stale=SEMCurrentHourPv::recordSample($stale,$now,4500,$now-1800);
assert(SEMCurrentHourPv::estimate($stale,$now)['status']==='unavailable');
assert(SEMCurrentHourPv::decode(json_encode($reloaded), 'different-variable')['samples']===[]);

// Never spill an old hour's live reading into the next hour.
$next=SEMCurrentHourPv::estimate($state,$hour+3600+40);
assert($next['status']==='unavailable');

// Clamp the memory footprint and reject nonsensical samples and timestamps.
for($i=0;$i<700;$i++){
    $at=$hour+$i*15;
    $state=SEMCurrentHourPv::recordSample($state,$at,2000,$at);
}
assert(count($state['samples'])<=160);
assert(strlen(json_encode($state,JSON_THROW_ON_ERROR))<19000);
$before=count($state['samples']);
$state=SEMCurrentHourPv::recordSample($state,$hour+11000,-50,$hour+11000);
assert(count($state['samples'])===$before);
echo "PASS: PV hour cache/reuse, conservative live estimate, reset, stale input, bounded memory\n";
