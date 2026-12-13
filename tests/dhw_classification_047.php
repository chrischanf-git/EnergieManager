<?php

declare(strict_types=1);
require_once __DIR__ . '/../EnergyAnalyzer/libs/ThermalCycles.php';

$cfg=['heatingRiseK'=>8.0,'dhwRiseK'=>16.0,'dhwHysteresisK'=>4.0,
    'maxCycleMinutes'=>180,'electricRiseW'=>900];
$start=intdiv(1800000000,300)*300;
$s=SEMThermalCycles::begin('ww-prebaseline',$start,$start+2*3600,0);
// Source data: WW-Ist starts rising *before* late/sparse FlowC trigger.
// WW supply rises only 11.5K (below the strict DHW 16K threshold) but its
// peak is > 44.5C, and WW-Ist actually rises by 6K.
$flow=[35,35,35,35,35,35,35,39,45.5,46.5,46,42,39,35,35,35,35];
$ww=  [40,40,40,41,43,46,46,46,46,46,46,46,46,46,46,46,46];
foreach($flow as $i=>$v){
    SEMThermalCycles::addSample($s,$start+$i*300,(float)$v,$v-3.0,
        (float)$ww[$i],47.0,$cfg,0,650.0,0,4.0,false,0);
}
$r=SEMThermalCycles::report($s);
assert($r['heating']['cycles']===0,'Should not count this verified WW rise as space-heating');
assert($r['dhw']['cycles']===1,'DHW confirmed by pre-trigger WW-Ist rise: '.json_encode($r['recentCycles']));
assert($r['recentCycles'][0]['dhwClassificationMethod']==='archived_hot_water_rise');
assert($r['recentCycles'][0]['dhwTemperatureRiseK']>=5.0);
assert($r['algorithmVersion']===4);
echo "PASS: late FlowC triggers use earlier actual WW-Ist baseline for DHW classification\n";
