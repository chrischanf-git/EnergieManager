<?php

declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=31376;
    protected array $p=[],$buffers=[],$out=[];
    public function Create():void{} public function ApplyChanges():void{}
    protected function RegisterPropertyInteger(string $n,int $v):void{$this->p[$n]=$v;}
    protected function RegisterPropertyFloat(string $n,float $v):void{$this->p[$n]=$v;}
    protected function RegisterPropertyBoolean(string $n,bool $v):void{$this->p[$n]=$v;}
    protected function RegisterPropertyString(string $n,string $v):void{$this->p[$n]=$v;}
    protected function ReadPropertyInteger(string $n):int{return $this->p[$n];}
    protected function ReadPropertyFloat(string $n):float{return $this->p[$n];}
    protected function ReadPropertyBoolean(string $n):bool{return $this->p[$n];}
    protected function ReadPropertyString(string $n):string{return $this->p[$n];}
    protected function RegisterTimer(string $n,int $v,string $code):void{}
    protected function SetTimerInterval(string $n,int $v):void{}
    protected function RegisterVariableString(string $n,string $name,string $profile,int $pos):void{}
    protected function RegisterVariableInteger(string $n,string $name,mixed $profile=[],int $pos=0):void{}
    protected function RegisterVariableFloat(string $n,string $name,mixed $profile=[],int $pos=0):void{}
    protected function RegisterAttributeString(string $n,string $v):void{ $GLOBALS['attributes'][$this->InstanceID][$n] ??=$v;}
    protected function ReadAttributeString(string $n):string{return $GLOBALS['attributes'][$this->InstanceID][$n]??'';}
    protected function WriteAttributeString(string $n,string $v):void{$GLOBALS['attributes'][$this->InstanceID][$n]=$v;}
    protected function SetValue(string $n,mixed $v):void{$this->out[$n]=$v;}
    protected function GetValue(string $n):mixed{return $this->out[$n]??'';}
    protected function SetBuffer(string $n,string $v):void{$this->buffers[$n]=$v;}
    protected function GetBuffer(string $n):string{return $this->buffers[$n]??'';}
    public function configure(string $n,mixed $v):void{$this->p[$n]=$v;}
}
$start=intdiv(time()-24*86400,3600)*3600;
$wallboxEpoch=$start+10*86400;
$ids=[101,102,103,104,105,106,107,108];
function IPS_GetInstanceListByModuleID(string $id):array{return [19104];}
function IPS_InstanceExists(int $id):bool{return $id===19104;}
function IPS_VariableExists(int $id):bool{return in_array($id,[101,102,103,104,105,106,107,108],true);}
function IPS_GetName(int $id):string{return 'variable_'.$id;}
function IPS_GetParent(int $id):int{return 0;}
function IPS_GetObject(int $id):array{return ['ParentID'=>0];}
function AC_GetAggregationVariables(int $arch,bool $all):array{
 global $start,$wallboxEpoch,$ids;
 return array_map(static fn(int $id):array => ['VariableID'=>$id,
     'FirstTime'=>$id===103?$wallboxEpoch:$start,
     'LastTime'=>time()-1800,'RecordCount'=>2000,'AggregationType'=>0], $ids);
}
function AC_GetLoggingStatus(int $arch,int $id):bool{return true;}
function AC_GetAggregationType(int $arch,int $id):int{return 0;}
function AC_GetAggregatedValues(int $arch,int $id,int $level,int $from,int $to,int $limit):array{
 global $start,$wallboxEpoch;
 $out=[];
 for($ts=intdiv($from+3599,3600)*3600; $ts<=$to;$ts+=3600){
    $i=intdiv($ts-$start,3600);
    $heat=(intdiv($i,24)+intdiv($i%24,6))%2===0;
    $wallbox=$ts >= $wallboxEpoch ? 400 : 0;
    $v=match($id){101=>($heat?2500:1200)+$wallbox,102=>-2.0,
        103=>400,104=>$heat?37.0:25.0,105=>$heat?30.0:25.0,
        106=>46.0+(($i%12)>=6?2:0),107=>80.0,108=>20.0,default=>0};
    $out[]=['TimeStamp'=>$ts,'Avg'=>$v,'Min'=>$v,'Max'=>$v,'Duration'=>3600];
 }
 return $out;
}
require __DIR__ . '/../EnergyAnalyzer/module.php';
function createConfigured():EnergyAnalyzer {
 $m=new EnergyAnalyzer();$m->Create();
 foreach(['HousePower'=>101,'OutsideC'=>102,'WallboxPower'=>103,
   'FlowC'=>104,'ReturnC'=>105,'HotWaterC'=>106,'WasherPower'=>107,'DryerPower'=>108] as $role=>$id){
    $m->configure($role.'Variable',$id);
    $m->configure($role.'Scale',1.0);
 }
 $m->configure('ArchiveInstance',19104);$m->configure('ChunkDays',7);
 return $m;
}
$m=createConfigured();
$first=json_decode($m->ProcessThermalNext(),true);
assert($first['status']==='partial' && $first['chunks']===1);
assert($first['pairedHouseOutsideHours']>0);
$state=json_decode($m->GetThermalProfile(),true);
assert($state['status']==='partial' && $state['chunks']===1);
assert($state['normalizedHouseHours']>0);
assert(strlen($GLOBALS['attributes'][31376]['ThermalCheckpointCurrent'])>0);
// Recreating the PHP instance simulates Symcon's volatile buffer loss.
$m=createConfigured();
$second=json_decode($m->ProcessThermalNext(),true);
assert($second['chunks']===2);
assert($second['processedUntil']>$first['processedUntil']);
assert(strlen($GLOBALS['attributes'][31376]['ThermalCheckpointBackup'])>0);
// Corrupt the latest state. The intact backup is still used; replay one chunk.
$last=$GLOBALS['attributes'][31376]['ThermalCheckpointCurrent'];
$GLOBALS['attributes'][31376]['ThermalCheckpointCurrent']='SEMZ1:corrupted';
$recovered=json_decode($m->GetThermalProfile(),true);
assert($recovered['chunks']===1);
$again=json_decode($m->ProcessThermalNext(),true);
assert($again['chunks']===2);
assert($again['processedUntil']===$second['processedUntil']);
$report=json_decode($m->GetThermalProfile(),true);
assert($report['normalizedHouseHours']>0);
// The v0.3.6 general model checkpoint is never reset as a side effect.
assert($GLOBALS['attributes'][31376]['AnalysisShardManifest']==='');
$methods=SEMVisualDashboard::fieldsFromForm($m->GetConfigurationForm(),'analyzer');
assert($methods!==[]);
assert(str_contains($m->GetConfigurationForm(),'SEA_ProcessThermalNext'));
$m->ResetThermalAnalysis();
assert(json_decode($m->GetThermalProfile(),true)['status']==='not_started');
echo "PASS: thermal analyzer bounded progress, persistent restart, backup recovery, UI integration and independent reset\n";
