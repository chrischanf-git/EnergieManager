<?php
declare(strict_types=1);
require __DIR__.'/manager_learned_forecast.php';
$now = time();
$month = (int)date('n',$now);
$previous = (($month+10)%12)+1;
$cals = [];
for ($h=0;$h<24;$h++) {
  foreach (['weekday','weekend'] as $group) {
    $cals[sprintf('%02d|%s|%02d',$month,$group,$h)] =
      ['n'=>2,'mean'=>1500.0,'stddev'=>100.0];
    $cals[sprintf('%02d|%s|%02d',$previous,$group,$h)] =
      ['n'=>4,'mean'=>1600.0,'stddev'=>100.0];
  }
}
$GLOBALS['mockModel'] = [
  'schemaVersion'=>1,'status'=>'ready','analysisStart'=>$now-400*86400,
  'processedUntil'=>$now-3600,'generatedAt'=>$now,'analysisCompleted'=>true,
  'houseSamples'=>17308,'sourceIds'=>['HousePower'=>[103], 'WallboxPower'=>[104]],
  'scopes'=>[ 'houseTotal'=>['calendar'=>[], 'temperatureBins'=>[], 'pairedHours'=>17308],
    'houseWithoutWallbox'=>['calendar'=>$cals,'temperatureBins'=>[],'pairedHours'=>335] ]
];
$m->set('HouseMeasurementMode', 2);
$m->set('WallboxPowerVariable', 104);
$r=json_decode($m->Recalculate(),true,512,JSON_THROW_ON_ERROR);
$d=json_decode($m->GetDiagnostics(),true,512,JSON_THROW_ON_ERROR);
assert($d['analyzer']['status']==='active');
assert($d['analyzer']['pairedWallboxHours']===335);
assert($d['analyzer']['pairedCoverageLimited']===true);
assert($d['analyzer']['usedSlots']>=23);
assert(($d['analyzer']['fallbackProfilesUsed']['adjacent_three_months']??0)>0);
$slots=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR)['slots'];
assert(count($slots)>=24);
assert(($slots[1]['houseTrainingSamples']??0)>=6);
assert(($slots[1]['houseTrainingMethod']??'')==='adjacent_three_months');
assert(($slots[1]['houseW']??0)>=0);
echo "PASS: real-like diagnostic with 17,308 house hours, 335 paired wallbox hours uses bounded broadened paired model, not full-house\n";
