<?php
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');
require __DIR__.'/../libs/ConsumptionModel.php';
$now = strtotime('2026-12-07 20:30:00 Europe/Berlin');
// One real paired 14-day window: 10 weekdays and 4 weekend days.
// A full-house archive may contain 17,308 hours but MUST NOT be substituted
// for a 335-hour houseWithoutWallbox history.
$calendar = [];
for ($h=0; $h<24; $h++) {
  $calendar[sprintf('11|weekday|%02d',$h)] = ['n'=>5,'mean'=>2000.0,'stddev'=>100.0];
  $calendar[sprintf('11|weekend|%02d',$h)] = ['n'=>3,'mean'=>1900.0,'stddev'=>80.0];
  $calendar[sprintf('12|weekday|%02d',$h)] = ['n'=>4,'mean'=>2100.0,'stddev'=>90.0];
  $calendar[sprintf('12|weekend|%02d',$h)] = ['n'=>1,'mean'=>2200.0,'stddev'=>200.0];
}
$model=['schemaVersion'=>1, 'scopes'=>['houseWithoutWallbox'=>['calendar'=>$calendar,'temperatureBins'=>[]],
  'houseTotal'=>['calendar'=>['12|weekday|20'=>['n'=>1000,'mean'=>9000.0]]]],
  'outsideCalendar'=>[]];
$weekday = strtotime('2026-12-08 13:00 Europe/Berlin');
$w=SEMConsumptionModel::predict($model,$weekday,'houseWithoutWallbox',null,6);
assert($w['value']!==null);
assert($w['method']==='adjacent_three_months');
assert($w['samples']===9);
assert($w['value'] < 5000 && $w['value'] > 1700);
$weekend = strtotime('2026-12-12 13:00 Europe/Berlin');
$e=SEMConsumptionModel::predict($model,$weekend,'houseWithoutWallbox',null,6);
assert($e['value']!==null);
assert($e['method']==='all_months_same_hour');
assert($e['samples']===13);
// Never fall back to houseTotal just because the paired scope has no data.
$empty=['schemaVersion'=>1, 'scopes'=>['houseWithoutWallbox'=>['calendar'=>[]],
 'houseTotal'=>['calendar'=>['12|weekday|13'=>['n'=>120,'mean'=>9000]]]]];
assert(SEMConsumptionModel::predict($empty,$weekday,'houseWithoutWallbox',null)['value']===null);
// Larger evidence wins: do not replace exact month by a global pattern.
$model['scopes']['houseWithoutWallbox']['calendar']['12|weekday|13']=['n'=>8,'mean'=>1234];
$exact=SEMConsumptionModel::predict($model,$weekday,'houseWithoutWallbox',null,6);
assert($exact['value']===1234.0 && $exact['method']==='exact_month_daytype_hour');
// Hard stop if no paired group reaches the configured sample minimum.
assert(SEMConsumptionModel::predict($model,$weekend,'houseWithoutWallbox',null,100)['value']===null);
echo "PASS: calendar fallback stays within paired scope; season -> daytype -> global, exact preferred\n";
