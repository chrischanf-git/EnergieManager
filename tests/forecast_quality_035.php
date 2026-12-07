<?php
declare(strict_types=1);
require __DIR__.'/../libs/ForecastQuality.php';
$now = 1796600000;
$hour = intdiv($now,3600)*3600 + 2*3600;
$snap=['slots'=>[['startTs'=>$hour,'endTs'=>$hour+3600, 'pvW'=>4000.0,
    'houseW'=>1600.0,'houseForecastSource'=>'analyzer_blend'],
    ['startTs'=>$hour+3600,'endTs'=>$hour+7200, 'pvW'=>3500.0,
    'houseW'=>1700.0,'houseForecastSource'=>'archive']]];
$lead=1;
$s=SEMForecastQuality::emptyState($lead,'test-source');
$s=SEMForecastQuality::capture($s,$snap,[$hour=>['baselineW'=>1400,'houseMode'=>2]],$now,21);
assert(count($s['pending'])===1);
assert(count($s['results'])===0);
$s=SEMForecastQuality::evaluate($s,[$hour=>['houseW'=>1450,'wallboxW'=>150,'pvW'=>3200]],$hour+3600+500,1200,21);
assert(count($s['results'])===0);
$s=SEMForecastQuality::evaluate($s,[$hour=>['houseW'=>1450,'wallboxW'=>150,'pvW'=>3200]],$hour+3600+1200,1200,21);
assert(count($s['results'])===1 && count($s['pending'])===0);
$res=$s['results'][(string)$hour];
assert($res['house']['actual']===1300.0);
assert($res['house']['predicted']===1600.0);
assert($res['house']['baseline']===1400.0);
assert($res['pv']['actual']===3200.0);
$report=SEMForecastQuality::report([1=>$s],$hour+3600+1200,21);
assert($report['horizons']['1']['house']['MAEW']===300.0);
assert($report['horizons']['1']['pairedLearnedComparison']['analyzerBlendMAEW']===300.0);
assert($report['horizons']['1']['pairedLearnedComparison']['baselineMAEW']===100.0);
// No imaginary 0 W for absent wallbox archive.
$missing=SEMForecastQuality::emptyState(1,'same');
$missing=SEMForecastQuality::capture($missing,$snap,[$hour=>['houseMode'=>2]],$now,21);
$missing=SEMForecastQuality::evaluate($missing,[$hour=>['houseW'=>1450,'pvW'=>3200]],$hour+7200,1200,21);
assert(count($missing['pending'])===1);
assert(($missing['results'][(string)$hour]['house']??null)===null);
assert(($missing['results'][(string)$hour]['pv']['actual']??null)===3200.0);
// Missing past 48h expires without producing false score.
$missing=SEMForecastQuality::evaluate($missing,[], $hour+3600+49*3600, 1200,21);
assert(count($missing['pending'])===0);
assert(($missing['results'][(string)$hour]['house']??null)===null);
// Peak outliers are not scored as nonnegative valid numbers.
assert(SEMForecastQuality::report([1=>$missing],$hour+3600+49*3600,21)['horizons']['1']['house']['n']===0);
echo "PASS: forecast captured before actual; late archive, no invented zero, scope correction and MAE\n";
