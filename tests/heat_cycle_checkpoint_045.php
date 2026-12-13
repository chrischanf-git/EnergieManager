<?php

declare(strict_types=1);
require_once __DIR__ . '/../EnergyAnalyzer/libs/ThermalCycles.php';
require_once __DIR__ . '/../EnergyAnalyzer/libs/HeatCycleShardState.php';

$base=SEMThermalCycles::begin(str_repeat('a',64),1700000000,1800000000,41293);
$base['chunks']=182;
$base['nextTs']=1774100000;
$base['heating']['count']=3750;
$base['dhw']['count']=885;
$base['counter']['runtimeHoursDelta']=1396.16;
// v0.3.13 had no runtime audit. Its old checkpoint must be readable as-is.
unset($base['runtimeAudit']);
$legacy=SEMArchiveStateCodec::encode($base);
$attrs=['HeatCycleCheckpointCurrent'=>$legacy,'HeatCycleCheckpointBackup'=>''];
$read=static fn(string $name):string=>$attrs[$name]??'';
// Rebind closure via variable capture; attributes are our persistent Symcon mock.
$read=static function(string $name) use (&$attrs):string {return $attrs[$name]??'';};
$write=static function(string $name,string $value) use (&$attrs):void {$attrs[$name]=$value;};
assert(SEMHeatCycleShardStore::load($read)===null);
$loadedLegacy=SEMArchiveStateCodec::decode($attrs['HeatCycleCheckpointCurrent']);
assert($loadedLegacy['nextTs']===$base['nextTs']);
$commit=SEMHeatCycleShardStore::save($loadedLegacy,$read,$write);
assert($commit['bank']==='A' && !$commit['hasShardedBackup']);
$sharded=SEMHeatCycleShardStore::load($read);
assert($sharded['state']['chunks']===182);
assert(!isset($sharded['state']['runtimeAudit']),'legacy no-audit profile must not fabricate retroactive stats');
assert($attrs['HeatCycleCheckpointCurrent']===$legacy,'legacy must stay intact after 1st generation');
$diag=SEMHeatCycleShardStore::diagnostics($read);
assert($diag['status']==='ok' && $diag['sharded']);

$next=$loadedLegacy;
$next['chunks']=183;
$next['nextTs']+=86400;
$next['runtimeAudit']=SEMThermalRuntimeAudit::begin();
$next['runtimeAudit']['days']['2026-03-20']=['counterHours'=>2.3];
$commit2=SEMHeatCycleShardStore::save($next,$read,$write);
assert($commit2['bank']==='B' && $commit2['hasShardedBackup']);
$loaded2=SEMHeatCycleShardStore::load($read);
assert($loaded2['state']['nextTs']===$next['nextTs']);
assert($loaded2['state']['runtimeAudit']['days']['2026-03-20']['counterHours']===2.3);

// A partially failed write must not touch the previous active B bank.
$third=$next;
$third['chunks']=184;$third['nextTs']+=86400;
$partial=static function(string $name,string $value) use (&$attrs):void {
    if ($name==='HeatShardA_Counter') {$attrs[$name]=substr($value,0,10);return;}
    $attrs[$name]=$value;
};
$failed=false;
try { SEMHeatCycleShardStore::save($third,$read,$partial); }
catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'nicht vollstaendig');}
assert($failed,'truncated attribute must fail closed');
assert(SEMHeatCycleShardStore::load($read)['state']['nextTs']===$next['nextTs']);

// Fresh commit repairs inactive A; corrupting the current manifest then
// recovers the *previous* verified B generation (never reset to zero).
$thirdCommit=SEMHeatCycleShardStore::save($third,$read,$write);
assert($thirdCommit['bank']==='A');
$attrs['HeatShardA_Heating']='corrupt';
$recovered=SEMHeatCycleShardStore::load($read);
assert($recovered['state']['nextTs']===$next['nextTs'], 'restore previous good bank B');
// Repair the corrupt inactive A bank by committing from recovered B.
$next['chunks']=185;$next['nextTs']+=3*86400;
$fourth=SEMHeatCycleShardStore::save($next,$read,$write);
assert($fourth['bank']==='A');
assert(SEMHeatCycleShardStore::load($read)['state']['nextTs']===$next['nextTs']);

// A larger synthetic checkpoint (much larger than the legacy 192KiB limit)
// must still fit in bounded sharded attributes. Synthetic opaque keys are
// deliberately incompressible to exercise real size limits.
$huge=SEMThermalCycles::begin(str_repeat('b',64),1700000000,1800000000,41293);
$huge['nextTs']=1790000000;
$huge['chunks']=300;
foreach (['heating','dhw','counter','electricalBySeasonDaypart',
          'electricalByOutsideBand','electricalByOutsideDaypart'] as $group) {
    for ($i=0;$i<760;$i++) {
        $huge[$group]['diag_'.$i]=hash('sha256',$group.'-'.(string)$i);
    }
}
$oldTooLarge=false;
try { SEMArchiveStateCodec::encode($huge); }
catch (RuntimeException $e) { $oldTooLarge=true; }
assert($oldTooLarge, 'synthetic input should exceed legacy single attribute size');
$largeParts=SEMHeatCycleShardState::split($huge);
assert(count($largeParts)===count(SEMHeatCycleShardState::names()));
foreach($largeParts as $name=>$value){assert(strlen($value)<=SEMHeatCycleShardState::PART_MAX_BYTES,$name);}
assert(SEMHeatCycleShardState::join($largeParts)['chunks']===300);
$largeAttrs=[];
$r=static function(string $k)use(&$largeAttrs):string{return $largeAttrs[$k]??'';};
$w=static function(string $k,string $v)use(&$largeAttrs):void{$largeAttrs[$k]=$v;};
SEMHeatCycleShardStore::save($huge,$r,$w);
assert(SEMHeatCycleShardStore::load($r)['state']['chunks']===300);
echo "PASS: v0.3.15 5-minute checkpoints migrate without reset, survive interruptions/corruption and store oversized legacy states in A/B parts\n";
