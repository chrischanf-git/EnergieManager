<?php
declare(strict_types=1);
require __DIR__.'/../libs/ConsumptionModel.php';
function semStat(int $n, float $mean): array {return ['n'=>$n,'sum'=>$n*$mean,'sumSquares'=>$n*$mean*$mean];}
$day=mktime(12,0,0,12,8,2026); // Tuesday
$key='12|weekday|12';
$state=[
    'bins'=>['HousePower'=>[$key=>semStat(100,2000)],'OutsideC'=>[$key=>semStat(100,2)]],
    'pairedBins'=>['HouseNoWallbox'=>[$key=>semStat(100,1500)]],
    'pairedSamples'=>['HouseNoWallbox'=>100],
    'temperatureBins'=>[
        'houseTotal'=>['0'=>['n'=>50,'sum'=>100000],'-10'=>['n'=>50,'sum'=>130000]],
        'houseWithoutWallbox'=>['0'=>['n'=>50,'sum'=>75000],'-10'=>['n'=>50,'sum'=>100000]],
    ],
    'samples'=>['HousePower'=>100,'OutsideC'=>100],
    'thermalIndicators'=>['warmWaterRisingHours'=>3,'jointHours'=>100],
    'startTs'=>time()-86400*400,'nextTs'=>time()-3600,'endTs'=>time()+1000,'chunks'=>29,
];
$model=SEMConsumptionModel::compile($state,time());
assert($model['schemaVersion']===1);
assert($model['scopes']['houseWithoutWallbox']['pairedHours']===100);
assert($model['thermalIndicators']['warmWaterRisingHours']===3);
$full=SEMConsumptionModel::predict($model,$day,'houseTotal',null);
assert($full['value']===2000.0 && !$full['weatherApplied']);
$net=SEMConsumptionModel::predict($model,$day,'houseWithoutWallbox',null);
assert($net['value']===1500.0);
$cold=SEMConsumptionModel::predict($model,$day,'houseWithoutWallbox',-7.5);
assert($cold['weatherApplied'] && $cold['value']>1500);
assert($cold['value']<=1500*1.25);
assert(SEMConsumptionModel::predict($model,$day,'unknown',null)['value']===null);
assert(SEMConsumptionModel::predict($model,$day,'houseTotal',null,100)['value']!==null);
assert(SEMConsumptionModel::predict($model,mktime(12,0,0,1,1,2027),'houseTotal',null)['value']===2000.0); // broader paired-safe fallback
assert(SEMConsumptionModel::predict(['schemaVersion'=>2],$day,'houseTotal',null)['value']===null);
echo "PASS: calendar forecast, paired wallbox removal, weather bounds, cold days, missing sample fallback\n";
