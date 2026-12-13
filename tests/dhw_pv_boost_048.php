<?php

declare(strict_types=1);
require_once __DIR__ . '/../EnergyAnalyzer/libs/ThermalCycles.php';
require_once __DIR__ . '/../EnergyAnalyzer/libs/HeatCycleShardState.php';

// A historical 60 C target is a requested boost even if the actual tank
// reaches only 55 C. A 55 C peak ALONE is not proof of PV-boost operation.
assert(SEMDhwSetpointMode::classify(60.0)==='pv_boost_requested');
assert(SEMDhwSetpointMode::classify(47.0)==='regular_setpoint');
assert(SEMDhwSetpointMode::classify(null)==='setpoint_unknown');
assert(SEMDhwSetpointMode::classify(55.0)==='regular_setpoint');

$cfg=['heatingRiseK'=>8.0,'dhwRiseK'=>16.0,'dhwHysteresisK'=>4.0,
    'maxCycleMinutes'=>180,'electricRiseW'=>900];
$start=intdiv(1800000000,300)*300;
$s=SEMDhwTemperatureEvents::begin($start);
for($i=0;$i<110;$i++){
    $tank=47.0; $target=47.0;
    if($i>=10 && $i<30){
        $shape=[42,44,46,49,53,55,55,54,53,52,51,50,49,48,47,47,47,47,47,47];
        $tank=(float)$shape[$i-10];
        // 60 C raised DURING the independent observed reheat.
        if($i>=12 && $i<=20){$target=60.0;}
    }
    if($i>=65 && $i<80){
        $shape=[42,44,46,47,48,48,47,47,47,47,47,47,47,47,47];
        $tank=(float)$shape[$i-65];
    }
    SEMDhwTemperatureEvents::addSample($s,$start+$i*300,$tank,0,$target,
        null,null,[],$cfg);
}
$report=SEMDhwTemperatureEvents::report($s,$start);
$modes=$report['setpointModes'];
assert($report['events']===2,json_encode($report));
assert($modes['classifiedCycles']===2,json_encode($modes));
assert($modes['pvBoostRequested']===1 && $modes['regularSetpoint']===1,json_encode($modes));
assert($report['events']===$modes['classifiedCycles']);
assert($report['recentEvents'][0]['setpointMode']==='regular_setpoint');
assert($report['recentEvents'][1]['setpointMode']==='pv_boost_requested');

// Current sharded A/B checkpoint contains the new diagnosis AND works with
// old checkpoint states that lacked the newly introduced counters.
$heat=SEMThermalCycles::begin(str_repeat('b',64),$start,$start+7200,41293);
$heat['nextTs']=$start+3600;
$heat['dhwReference']=$s;
$packed=SEMHeatCycleShardState::split($heat);
$restored=SEMHeatCycleShardState::join($packed);
assert(SEMThermalCycles::report($restored)['dhwTemperatureEvents']['setpointModes']['pvBoostRequested']===1);
unset($restored['dhwSetpointModes'],$restored['dhwReference']['setpointModes']);
SEMThermalCycles::addSample($restored,$start+3600,null,null,45.0,47.0,$cfg,
    null,null,null,10.0,false,0);
assert(SEMThermalCycles::report($restored)['dhwSetpointModes']['status']==='partial_history');
assert(SEMThermalCycles::report($restored)['dhwTemperatureEvents']['setpointModes']['status']==='partial_history');

// v4 thermal flow classification remains compatible, but now tags any NEW
// DHW cycle with its max archived target without resetting prior counters.
$flow=[35,35,35,35,35,35,35,39,45.5,46.5,46,42,39,35,35,35,35];
$ww=  [40,40,40,41,43,46,46,46,46,46,46,46,46,46,46,46,46];
$therm=SEMThermalCycles::begin('heat-boost',$start,$start+3600,0);
foreach($flow as $i=>$v){
    $target=$i>=8 ? 60.0 : 47.0;
    SEMThermalCycles::addSample($therm,$start+$i*300,(float)$v,$v-3.0,
        (float)$ww[$i],$target,$cfg,0,650.0,0,4.0,false,0);
}
$thermReport=SEMThermalCycles::report($therm);
assert($thermReport['dhw']['cycles']===1,json_encode($thermReport['recentCycles']));
assert($thermReport['dhwSetpointModes']['pvBoostRequested']===1,json_encode($thermReport['dhwSetpointModes']));
assert($thermReport['recentCycles'][0]['dhwSetpointMode']==='pv_boost_requested');
assert($thermReport['algorithmVersion']===4, 'does not force full heat cycle reset');
echo "PASS: 60C PV setpoint classified without equating actual tank peak, non-boost separately, existing checkpoint compatible\n";
