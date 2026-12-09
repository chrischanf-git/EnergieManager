<?php

declare(strict_types=1);
require __DIR__.'/../EnergyAnalyzer/libs/ThermalCycles.php';

$t = intdiv(1800000000, 300) * 300;
$items = [];
for ($i=-16; $i<=29; ++$i) {
    $active = $i>=0 && $i<5;
    $items[] = ['ts'=>$t+$i*300, 'w'=>$active?2450.0:650.0,
        'age'=>0,'outside'=>-2.0,'uncertain'=>false];
}
$estimated = SEMElectroThermal::evaluate($items,$t,$t+20*60,900.0);
assert($estimated['matched'],json_encode($estimated));
assert($estimated['estimatedActiveMinutes']===25.0,json_encode($estimated));
assert(abs($estimated['estimatedMeanExcessW']-1800.0)<0.001);
assert(abs($estimated['estimatedEnergyKWh']-0.750)<0.005);
assert($estimated['startLagMinutes']===0.0);
// An isolated 5-minute kettle spike is not an electrical heat-pump event.
$kettle=[];
for($i=-16;$i<=20;$i++){
    $kettle[]=['ts'=>$t+$i*300,'w'=>($i===0?5500.0:650.0),'age'=>0];
}
$no=SEMElectroThermal::evaluate($kettle,$t,$t+20*60,900.0);
assert(!$no['matched'],json_encode($no));
// A long unchanging temperature trace must not redefine electrical runtime.
$start=$t-3600;
$s=SEMThermalCycles::begin('heat-elec',$start,$start+5*3600,41293);
$cfg=['heatingRiseK'=>8,'dhwRiseK'=>16,'dhwHysteresisK'=>4,
    'maxCycleMinutes'=>180,'electricRiseW'=>900];
for($i=0;$i<52;$i++){
    $v=26.0;
    if($i>=12 && $i<=16) $v=26.0+(min(4,$i-12)*2.8);
    elseif($i>=17 && $i<=30) $v=37.2;
    elseif($i>=31 && $i<=35) $v=37.2-($i-30)*2.5;
    $w=$i>=12 && $i<17 ? 2450.0 : 650.0;
    SEMThermalCycles::addSample($s,$start+$i*300,$v,$v-3.0,45.0,47.0,
        $cfg,0,$w,0,-2.0,false);
}
$r=SEMThermalCycles::report($s);
assert($r['algorithmVersion']===3);
assert($r['heating']['cycles']>=1,json_encode($r['heating']));
assert($r['heating']['electricallyCorroboratedCycles']>=1,json_encode($r['recentCycles']));
assert($r['heating']['meanEstimatedElectricalDurationMinutes']<=35);
assert($r['heating']['meanTemperatureTraceMinutes']>60);
assert(count($r['electricalPatterns']['seasonDaypart'])>=1);
assert($r['electricalCoverage']['validPercent']===100.0);
assert($r['recentCycles'][0]['compressorRuntimeMeasured']===false);

$winter=SEMElectroThermal::bucket(strtotime('2026-12-03 02:00:00'),-2.0);
assert($winter['season']==='Winter' && $winter['daypart']==='Nacht');
assert($winter['outsideBandStartC']===-5);

echo "PASS: correlated load + temperature, independent thermal trace, conservative spike rejection, seasonal buckets\n";
