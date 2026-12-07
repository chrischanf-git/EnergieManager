<?php
/**
 * Simulates 3 years, many tracked roles, Symcon buffer truncation, and a restart.
 * Run: php -d zend.assertions=1 tests/analyzer_long_run_checkpoint.php
 */
declare(strict_types=1);
$GLOBALS['persistent'] = [];
$GLOBALS['archiveRoles'] = [
    'HousePower','WallboxPower','GridPower','WasherPower','DryerPower',
    'PvPower','OutsideC','HotWaterC','HotWaterTargetC',
    'FlowC','ReturnC','BydSoc','BydPower','EcoSoc','EcoPower'
];
class IPSModuleStrict {
    public int $InstanceID=9500; protected array $p=[],$buffers=[];
    public function Create(): void {} public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $k,int $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyBoolean(string $k,bool $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyFloat(string $k,float $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyString(string $k,string $v):void{$this->p[$k]=$v;}
    protected function ReadPropertyInteger(string $k):int{return $this->p[$k];}
    protected function ReadPropertyBoolean(string $k):bool{return $this->p[$k];}
    protected function ReadPropertyFloat(string $k):float{return $this->p[$k];}
    protected function ReadPropertyString(string $k):string{return $this->p[$k];}
    protected function RegisterTimer(string $k,int $v,string $code):void{}
    protected function RegisterVariableString(string $k,string $c,string $p,int $o):void{}
    protected function SetTimerInterval(string $k,int $v):void{}
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetBuffer(string $k,string $v):void{
        // Newer Symcon releases have finite per-buffer and per-instance quotas.
        $this->buffers[$k]=substr($v, 0, 512*1024);
        assert(array_sum(array_map('strlen',$this->buffers))<1024*1024);
    }
    protected function GetValue(string $k):mixed{return $GLOBALS['persistent'][$this->InstanceID][$k]??'';}
    protected function SetValue(string $k,mixed $v):void{$GLOBALS['persistent'][$this->InstanceID][$k]=$v;}
    public function set(string $k,mixed $v):void{$this->p[$k]=$v;}

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetIDForIdent(string $ident): int {return crc32($ident) % 45000 + 10000;}
}
function IPS_GetInstanceListByModuleID(string $id):array{return [8000];}
function IPS_InstanceExists(int $id):bool{return $id===8000;}
function IPS_VariableExists(int $id):bool{return $id>=100&&$id<115;}
function IPS_GetName(int $id):string{return 'variable-'.$id;}
function IPS_GetParent(int $id):int{return 0;}
function AC_GetLoggingStatus(int $arch,int $id):bool{return true;}
function AC_GetAggregationType(int $arch,int $id):int{return 0;}
function AC_GetAggregationVariables(int $arch,bool $ignored):array{
    $out=[]; foreach(range(100,114) as $id){$out[]=['VariableID'=>$id,
        'FirstTime'=>time()-86400*1300,'LastTime'=>time(),
        'RecordCount'=>200000,'AggregationType'=>0,'AggregationActive'=>true];}
    return $out;
}
function AC_GetAggregatedValues(int $arch,int $id,int $level,int $start,int $end,int $limit):array{
    $rows=[];
    $h=intdiv($start+3599,3600)*3600;
    for(;$h<=$end;$h+=3600){
        $val=match($id){100=>1900.0+($h%109),101=>300.0,102=>700.0,
            103=>0.0,104=>0.0,105=>800.0,106=>5.0,107=>42.0,108=>46.0,
            109=>32.0,110=>27.0,111=>60.0,112=>0.0,113=>50.0,114=>0.0};
        $rows[]=['TimeStamp'=>$h,'Avg'=>$val,'Min'=>$val,'Max'=>$val];
    }
    return $rows;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
function configured(): EnergyAnalyzer {
    $m = new EnergyAnalyzer(); $m->Create();
    foreach($GLOBALS['archiveRoles'] as $i=>$role){
        $m->set($role.'Variable', 100+$i);
        if(in_array($role,['HotWaterC','HotWaterTargetC','FlowC','ReturnC'],true))$m->set($role.'Scale',1.0);
    }
    $m->set('HistoryYears',3); $m->set('ChunkDays',14);
    return $m;
}
$m=configured();
$last=0; $checkpoint=0;
for($i=0;$i<95;$i++){
    $res=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
    assert(!in_array($res['status'],['unavailable','error'],true), json_encode($res));
    $progress=(int)$res['processedUntil'];
    assert($progress>=$last,'Progress went backwards at chunk '.$i);
    $last=$progress;
    $d=json_decode($m->GetArchiveStorageDiagnostics(),true,512,JSON_THROW_ON_ERROR);
    assert($d['status']==='ok');
    assert($d['checkpointPersisted']);
    foreach($d['buffers'] as $b){assert($b['bytes']<SEMArchiveStateCodec::MAX_WIRE_BYTES);}
    if($i==50){
        $checkpoint=$last;
        // Drop all transient buffers, retain the checkpoint string variable.
        $m=configured();
        $d=json_decode($m->GetArchiveStorageDiagnostics(),true,512,JSON_THROW_ON_ERROR);
        assert($d['progress']['processedUntil']===$checkpoint,'Restart did not restore checkpoint');
    }
    if($res['status']==='completed')break;
}
assert($res['status']==='completed','Long run did not finish');
assert($res['chunks']>75);
assert((int)$d['progress']['processedUntil']===(int)$d['progress']['targetEnd']);
$model=json_decode($m->GetForecastModel(),true,512,JSON_THROW_ON_ERROR);
assert($model['status']==='ready');
assert($model['scopes']['houseWithoutWallbox']['pairedHours']>10000);
// Corrupt legacy nonempty data must be reported, not silently reset.
// Isolate legacy corruption test from the verified sharded checkpoint.
unset($GLOBALS['__sem_attributes'][9500]);
$GLOBALS['persistent'][9500]['ArchiveCheckpoint']='';
$broken=configured();
$ref=new ReflectionProperty(IPSModuleStrict::class,'buffers');
$ref->setAccessible(true);
$ref->setValue($broken,['State'=>'{"truncated":']);
$failure=json_decode($broken->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
assert(($failure['reason']??'')==='analysis_state_unreadable');
$health=json_decode($broken->GetArchiveStorageDiagnostics(),true,512,JSON_THROW_ON_ERROR);
assert(str_starts_with($health['status'],'error:'));
echo 'PASS: long-run ('.$res['chunks'].' chunks), finite buffers, durable restart, invalid legacy guard'.PHP_EOL;
