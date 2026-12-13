<?php

declare(strict_types=1);
require_once __DIR__.'/../EnergyAnalyzer/libs/ThermalCycles.php';
require_once __DIR__.'/../EnergyAnalyzer/libs/HeatCycleShardState.php';

// Model three power pulses over eight hours; only two have observed temperature
// evidence. Thermal-only triggering is deliberately disabled by strict rises.
$start=1800000000;
$cfg=['heatingRiseK'=>18.0,'dhwRiseK'=>35.0,'dhwHysteresisK'=>4.0,
    'maxCycleMinutes'=>180,'electricRiseW'=>900];
$state=SEMThermalCycles::begin('unit-046', $start, $start+8*3600, 0);
$flow=28.0;
$dhw=43.0;
$rawFlowAt=-1;
$rawDhwAt=-1;
for($i=0;$i<8*12;$i++){
    $minutes=$i*5;
    $p=550.0;
    if($minutes>=60 && $minutes<90) {$p=2450.0;}
    if($minutes>=180 && $minutes<215) {$p=2880.0;}
    if($minutes>=300 && $minutes<330) {$p=2400.0;}
    // Sparse flow observation events; mid-trace values are carried forward.
    if(in_array($minutes, [0,45,65,75,85,110,165,185,195,205,225,270,285,310,330], true)){
        $rawFlowAt=$minutes;
        $flow=match($minutes){0,45=>28.0,65=>32.0,75=>37.0,85=>39.0,
            110=>29.0,165=>28.0,185=>40.0,195=>49.0,205=>51.0,
            225=>29.0,270,285,310,330=>29.0,default=>28.0};
    }
    if(in_array($minutes,[0,175,190,205,230],true)){
        $rawDhwAt=$minutes;
        $dhw=match($minutes){0,175=>41.0,190=>42.0,205=>46.0,230=>46.0,default=>41.0};
    }
    $flowAge=$minutes-$rawFlowAt;
    $dhwAge=$minutes-$rawDhwAt;
    $suppliedFlow=$flowAge<=20 ? $flow : null;
    SEMThermalCycles::addSample($state,$start+$i*300,
        $suppliedFlow, $suppliedFlow===null?null:$suppliedFlow-3,
        $dhw,47.0,$cfg,$suppliedFlow===null?null:$flowAge*60,
        $p,0,2.0,false,$dhwAge*60);
}
$state['nextTs']=$state['endTs'];
$r=SEMThermalCycles::report($state);
$ef=$r['electricalFirst'];
assert($r['heating']['cycles']===0, json_encode([$r['heating'],$r['dhw']]));
assert($ef['candidates']>=3, json_encode($ef));
assert($ef['probableHeating']>=1, json_encode($ef));
assert($ef['probableDhw']>=1, json_encode($ef));
assert($ef['unclassified']>=1, json_encode($ef));
assert($ef['historicalCoverageIncomplete']===false);
assert(count($ef['recentCandidates'])<=24);
assert($ef['candidates']===$ef['probableHeating']+$ef['probableDhw']+$ef['unclassified']);
// Missing FlowC completely must NOT turn off electricity-first detection. An
// uncorroborated household power pulse must, however, remain unclassified.
$noFlow=SEMThermalCycles::begin('unit-no-flow',$start,$start+3*3600,0);
for($i=0;$i<36;$i++){
    $min=$i*5;
    $w=($min>=60 && $min<90) ? 2500.0 : 500.0;
    SEMThermalCycles::addSample($noFlow,$start+$i*300,null,null,null,null,
        $cfg,null,$w,0,null,false,null);
}
$noFlow['nextTs']=$noFlow['endTs'];
$nf=SEMThermalCycles::report($noFlow);
assert($nf['heating']['cycles']===0 && $nf['dhw']['cycles']===0);
assert($nf['electricalFirst']['candidates']>=1);
assert($nf['electricalFirst']['probableHeating']===0 && $nf['electricalFirst']['probableDhw']===0);
assert($nf['electricalFirst']['unclassified'] === $nf['electricalFirst']['candidates']);
// v0.3.15 A/B compatibility: new state belongs to Core and stays bounded.
$shards=SEMHeatCycleShardState::split($state);
$joined=SEMHeatCycleShardState::join($shards);
assert(SEMThermalCycles::report($joined)['electricalFirst']['candidates']===$ef['candidates']);
// On migration the old thermal state survives; only new electrical evidence
// starts from the next processed timestep, clearly marked incomplete history.
$old=SEMThermalCycles::begin('older-fingerprint',$start,$start+8*3600,0);
$old['nextTs']=$start+5*3600;
$old['chunks']=15;
SEMThermalCycles::addSample($old,$start+5*3600, null,null,null,null,$cfg,null,550.0,0);
$migrated=SEMThermalCycles::report($old);
assert($migrated['electricalFirst']['historicalCoverageIncomplete']===true);
assert($old['chunks']===15 && $old['nextTs']===$start+5*3600);
echo "PASS: electricity-first catches candidates under strict thermal thresholds, classifies only observed thermal evidence, survives shards and migrates without wiping progress\n";
