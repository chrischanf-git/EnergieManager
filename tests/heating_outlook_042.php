<?php

declare(strict_types=1);
require_once __DIR__.'/../libs/HeatingOutlook.php';
date_default_timezone_set('Europe/Berlin');
$now=(new DateTimeImmutable('2026-12-10 08:00:00',new DateTimeZone('Europe/Berlin')))->getTimestamp();
$slots=[];
$temps=[];
for($i=0;$i<4;$i++){
    $ts=$now+$i*3600;
    $slots[]=['startTs'=>$ts,'endTs'=>$ts+3600,'houseW'=>1500,'pvW'=>2500,
        'availableFlexibleW'=>1000];
    if($i!==2){$temps[]=['startTs'=>$ts,'tempC'=>($i===3?18:2),
        'source'=>'hourly_weather_forecast'];}
}
$forecast=['slots'=>$slots];
$context=['status'=>'completed','processedUntil'=>$now-600,
    'matchedGroups'=>[
        ['outsideAndDaypart'=>'0|morning','heatingHours'=>80,'idleHours'=>50,'differenceW'=>923.3],
        ['outsideAndDaypart'=>'-5|night','heatingHours'=>40,'idleHours'=>30,'differenceW'=>700.0],
    ]];
$cycle=['status'=>'completed','algorithmVersion'=>3,'electricalPatterns'=>[
    'seasonDaypart'=>[['group'=>'heating|Winter|Morgen','cycles'=>14,
        'meanEstimatedKWh'=>0.66,'meanEstimatedMinutes'=>25.0]],
    'outsideBand'=>[['group'=>'heating|0','cycles'=>20,
        'meanEstimatedKWh'=>0.55,'meanEstimatedMinutes'=>24.0]]
]];
$report=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now,
    40,8,45,41.0,46.0);
assert($report['schemaVersion']===1);
assert($report['status']==='indicators_available');
assert($report['supportedHours']===2);
assert($report['hoursWithElectricalReference']===2);
assert($report['slots'][0]['heatingIndicatorSharePct']===61.5);
assert($report['slots'][0]['electricalCycleReference']['meanEstimatedKWh']===0.66);
assert($report['slots'][0]['dhwDemandMeasuredNow']===true);
assert($report['slots'][1]['dhwDemandMeasuredNow']===null);
assert($report['slots'][2]['status']==='weather_missing');
assert($report['slots'][3]['status']==='outside_classification_range');
assert($report['appliedToHouseForecast']===false);
assert($report['appliedToSmartChargeBudget']===false);
assert($forecast['slots'][0]['houseW']===1500);
assert($forecast['slots'][0]['availableFlexibleW']===1000);
// Limited / ambiguous groups must never become a fabricated probability.
$context['matchedGroups'][0]['heatingHours']=6;
$context['matchedGroups'][0]['idleHours']=6;
$low=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now);
assert($low['slots'][0]['status']==='limited_indicator');
assert($low['slots'][0]['heatingIndicatorSharePct']===50.0);
$context['matchedGroups'][0]['idleHours']=0;
$unknown=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now);
assert($unknown['slots'][0]['heatingIndicatorSharePct']===null);
assert($unknown['slots'][0]['status']==='insufficient_classified_hours');
// Stale, incomplete context is not silently accepted as a fresh model.
$context['status']='partial';
$bad=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now);
assert($bad['status']==='context_unavailable');
assert($bad['slots'][0]['status']==='context_not_ready');
$context['status']='completed'; $context['processedUntil']=$now-46*86400;
$stale=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now);
assert($stale['status']==='context_unavailable');
// Lack of electrical evidence never fabricates 0 kWh or 0 W.
$context['processedUntil']=$now-300; $context['matchedGroups'][0]['heatingHours']=80; $context['matchedGroups'][0]['idleHours']=50;
$cycle['status']='not_started';
$none=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now);
assert($none['slots'][0]['status']==='supported_indicator');
assert($none['slots'][0]['electricalCycleReference']===null);
$cycle['status']='partial';
$provisional=SEMHeatingOutlook::build($forecast,$temps,$context,$cycle,$now);
assert($provisional['slots'][0]['electricalCycleReference']['provisional']===true);
// Negative temperatures use floor buckets (-1 => -5), not rounding to 0.
$negTs=(new DateTimeImmutable('2026-12-10 02:00:00',new DateTimeZone('Europe/Berlin')))->getTimestamp();
$context['processedUntil']=$negTs-300;
$negative=SEMHeatingOutlook::build(['slots'=>[['startTs'=>$negTs,'endTs'=>$negTs+3600]]],
    [['startTs'=>$negTs,'tempC'=>-1]],$context,$cycle,$negTs);
assert($negative['slots'][0]['calendarGroup']==='-5|night');
echo "PASS: v0.3.12 heating preview, corroborated energy only, gaps/staleness/low samples, no double count\n";
