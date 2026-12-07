<?php
/** Regression: pre-installation house hours are clean; after installation never fabricate 0W. */
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');
require_once __DIR__ . '/../EnergyAnalyzer/libs/WallboxEpoch.php';
require_once __DIR__ . '/../libs/ConsumptionModel.php';

$installed = strtotime('2026-11-20 13:15:00');
$firstRecorded = $installed;
$meta = [['id'=>12345,'usable'=>true,'firstArchiveTs'=>$firstRecorded]];
$epoch = SEMWallboxEpoch::resolve('', $meta);
assert($epoch['source'] === 'first_archived_wallbox_measurement');
assert($epoch['timestamp'] === intdiv($firstRecorded, 3600)*3600);
$manual = SEMWallboxEpoch::resolve('2026-11-20 13:15', []);
assert($manual['timestamp'] === $installed);
assert($manual['source'] === 'manual');
assert(SEMWallboxEpoch::resolve('', [])['timestamp'] === null);
try { SEMWallboxEpoch::resolve('2026-02-31', []); assert(false); }
catch (InvalidArgumentException $expected) {}
$before = strtotime('2026-11-19 10:00');
$boundary = strtotime('2026-11-20 13:00');
$after = strtotime('2026-11-21 10:00');
$a = SEMWallboxEpoch::normalize(1200, null, $before, $manual['timestamp']);
assert($a === ['value'=>1200.0, 'origin'=>'pre_installation']);
$b = SEMWallboxEpoch::normalize(1200, null, $boundary, $manual['timestamp']);
assert($b['value']===null && $b['origin']==='post_installation_measurement_missing');
$c = SEMWallboxEpoch::normalize(2600, 1300, $after, $manual['timestamp']);
assert($c['value']===1300.0 && $c['origin']==='measured_wallbox');
$d = SEMWallboxEpoch::normalize(1600, 0, $after, $manual['timestamp']);
assert($d['value']===1600.0);
$e = SEMWallboxEpoch::normalize(1600, null, $after, $manual['timestamp']);
assert($e['value']===null);
$f = SEMWallboxEpoch::normalize(1600, null, $before, null);
assert($f['value']===null);
$g = SEMWallboxEpoch::normalize(1600, 1900, $after, $manual['timestamp']);
assert($g['value']===null);

$key = sprintf('%02d|%s|%02d',(int)date('n',$after),(int)date('N',$after)>=6?'weekend':'weekday',(int)date('G',$after));
$state = ['bins'=>['HousePower'=>[$key=>['n'=>15,'sum'=>1500*15,'sumSquares'=>1500*1500*15]]],
    'pairedBins'=>['HouseNoWallbox'=>[$key=>['n'=>12,'sum'=>1200*12,'sumSquares'=>1200*1200*12]]],
    'pairedSamples'=>['HouseNoWallbox'=>12,'HouseBeforeWallbox'=>10,'HouseWithMeasuredWallbox'=>2,'HouseMissingWallboxAfterInstall'=>3],
    'wallboxInstallation'=>$manual,'startTs'=>$after-86400*365,'nextTs'=>$after,'endTs'=>$after,
    'samples'=>['HousePower'=>15], 'sourceIds'=>['HousePower'=>[111], 'WallboxPower'=>[222]]];
$model=SEMConsumptionModel::compile($state,time());
$scope=$model['scopes']['houseWithoutWallbox'];
assert($scope['pairedHours']===12);
assert($scope['preInstallationHours']===10);
assert($scope['measuredWallboxHours']===2);
assert($scope['missingAfterInstallationHours']===3);
$estimate=SEMConsumptionModel::predict($model,$after,'houseWithoutWallbox',null);
assert($estimate['value']===1200.0);
echo "PASS: wallbox boundary automatic/manual, full pre-install hours, strict later measurement, normalized export and prediction\n";
