<?php

declare(strict_types=1);
// Reuse the full Symcon 9.1 module mock and its fixture archives.
require __DIR__.'/thermal_cycle_module_039.php';

// A v0.3.13/0.3.14 old-format checkpoint is synthetically supplied to the
// upgraded module, without a new instance and without resetting the analysis.
$module=makeModule();
$first=json_decode($module->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($first['status']==='partial' && $first['chunks']===1);
$read=static function(string $name):string {
    return $GLOBALS['attrs'][31376][$name]??'';
};
$state=SEMHeatCycleShardStore::load($read)['state'];
$old=SEMArchiveStateCodec::encode($state);
foreach(['HeatShardManifest','HeatShardManifestBackup'] as $name){$GLOBALS['attrs'][31376][$name]='';}
foreach(['A','B'] as $bank){foreach(SEMHeatCycleShardState::names() as $part){
    $GLOBALS['attrs'][31376]['HeatShard'.$bank.'_'.$part]='';
}}
$GLOBALS['attrs'][31376]['HeatCycleCheckpointCurrent']=$old;
$GLOBALS['attrs'][31376]['HeatCycleCheckpointBackup']='';
$legacy=json_decode($module->GetHeatCycleStorageStatus(),true,512,JSON_THROW_ON_ERROR);
assert($legacy['status']==='ok' && $legacy['storageMode']==='legacy_single_attribute');
assert($legacy['chunks']===1);
$second=json_decode($module->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($second['status']==='partial' && $second['chunks']===2);
$diag=json_decode($module->GetHeatCycleStorageStatus(),true,512,JSON_THROW_ON_ERROR);
assert($diag['status']==='ok' && $diag['storageMode']==='sharded_persistent_attributes');
assert($diag['chunks']===2 && $diag['backupManifestPresent']===false);
assert($diag['legacyCurrentBytes']>0,'old checkpoint must be retained for first A/B write');
$third=json_decode($module->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($third['chunks']===3);
$diag3=json_decode($module->GetHeatCycleStorageStatus(),true,512,JSON_THROW_ON_ERROR);
assert($diag3['backupRecoverable']===true && $diag3['legacyCurrentBytes']===0);
assert($diag3['progressPercent']>$diag['progressPercent']);
echo "PASS: upgraded EnergyAnalyzer migrates live old-format heat-cycle checkpoint and frees it only after 2 verified A/B commits\n";
