<?php

declare(strict_types=1);
require_once __DIR__.'/../libs/ForecastQuality.php';
$now=1796600000;
$hour=intdiv($now,3600)*3600+2*3600;
$snap=['slots'=>[['startTs'=>$hour,'endTs'=>$hour+3600,
    'pvW'=>4000.0,'houseW'=>1500.0,'houseForecastSource'=>'analyzer_blend']]];
$signature='heating-measurement-config-v1';
$base=[$hour=>['houseMode'=>1,'thermalSignalSharePct'=>80.0,'thermalSourceSignature'=>$signature]];
$state=SEMForecastQuality::emptyState(1,'same-house-pv-source');
$state=SEMForecastQuality::capture($state,$snap,$base,$now,21);
assert(count($state['pending'])===1);
assert($state['pending'][(string)$hour]['thermalSignalSharePct']===80.0);
// Before the real hour ends, no results may appear.
$future=['houseW'=>1600.0,'pvW'=>3800.0,'flowC'=>34.0,'returnC'=>30.0,
    'outsideC'=>-3.0,'thermalSourceSignature'=>$signature];
$early=SEMForecastQuality::evaluate($state,[$hour=>$future],$hour+3600+400,1200,21);
assert(count($early['results'])===0);
// After hour finish, a clear observed thermal heating indicator is detected.
$done=SEMForecastQuality::evaluate($state,[$hour=>$future],$hour+3600+1400,1200,21);
$record=$done['results'][(string)$hour];
assert($record['thermal']['actualHeatSignal']===true);
assert($record['thermal']['predictedPct']===80.0);
$report=SEMForecastQuality::report([1=>$done],$hour+3600+1400,21);
$t=$report['horizons']['1']['thermalIndicator'];
assert($t['n']===1);
assert($t['observedHeatingSharePct']===100.0);
assert(abs($t['brierScore']-0.04)<0.00001);
assert($report['horizons']['1']['house']['n']===1);
// Unclassifiable middle temperature gradient is UNKNOWN, not a false idle.
$ambiguous=$future;
$ambiguous['flowC']=29.0;
$ambiguous['returnC']=28.0;
$test=SEMForecastQuality::evaluate($state,[$hour=>$ambiguous],$hour+3600+1400,1200,21);
assert(($test['results'][(string)$hour]['thermal']??null)===null);
// Source switch without a fresh capture cannot retrospectively score new IDs.
$changed=$future;
$changed['thermalSourceSignature']='now-another-variable';
$test=SEMForecastQuality::evaluate($state,[$hour=>$changed],$hour+3600+1400,1200,21);
assert(($test['results'][(string)$hour]['thermal']??null)===null);
// Missing outside temp and old saved forecasts must never fake a result.
$missing=$future;unset($missing['outsideC']);
$test=SEMForecastQuality::evaluate($state,[$hour=>$missing],$hour+3600+1400,1200,21);
assert(($test['results'][(string)$hour]['thermal']??null)===null);
$legacy=SEMForecastQuality::emptyState(1,'same-house-pv-source');
$legacy=SEMForecastQuality::capture($legacy,$snap,[$hour=>['houseMode'=>1]],$now,21);
$legacy=SEMForecastQuality::evaluate($legacy,[$hour=>$future],$hour+3600+1400,1200,21);
assert(($legacy['results'][(string)$hour]['thermal']??null)===null);
assert($legacy['results'][(string)$hour]['house']['actual']===1600.0);
echo "PASS: v0.3.12 prospective thermal score, clear vs unknown, source guard, legacy quality preservation\n";
