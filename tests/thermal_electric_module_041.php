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
    protected function SetTimerInterval(string $n,int $v):void{$GLOBALS['timers'][$n]=$v;}
    protected function RegisterVariableString(string $n,string $name,string $profile,int $pos):void{}
    protected function RegisterVariableInteger(string $n,string $name,mixed $profile=[],int $pos=0):void{}
    protected function RegisterVariableFloat(string $n,string $name,mixed $profile=[],int $pos=0):void{}
    protected function RegisterAttributeString(string $n,string $v):void{$GLOBALS['attrs'][$this->InstanceID][$n]??=$v;}
    protected function ReadAttributeString(string $n):string{return $GLOBALS['attrs'][$this->InstanceID][$n]??'';}
    protected function WriteAttributeString(string $n,string $v):void{$GLOBALS['attrs'][$this->InstanceID][$n]=$v;}
    protected function SetValue(string $n,mixed $v):void{$this->out[$n]=$v;}
    protected function GetValue(string $n):mixed{return $this->out[$n]??'';}
    protected function SetBuffer(string $n,string $v):void{$this->buffers[$n]=$v;}
    protected function GetBuffer(string $n):string{return $this->buffers[$n]??'';}
    public function configure(string $n,mixed $v):void{$this->p[$n]=$v;}
}
$begin = intdiv(time()-4*86400,300)*300;
$runtimeId=105;
$data=[];
$GLOBALS['lastArchiveBump']=0;
for($i=0;$i<4*24*12;$i++){
    $ts=$begin+$i*300;
    $min=$i%24; // cycle repeats every 2 hours
    $flow=25.0;
    if($min>=3 && $min<=8){$flow=25+min($min-3,4)*2.8;}
    if($min>=9 && $min<=11){$flow=36.2;}
    if($min>=12 && $min<=16){$flow=36.2-($min-11)*2.0;}
    $data[101][]=['TimeStamp'=>$ts,'Value'=>$flow];
    $data[102][]=['TimeStamp'=>$ts,'Value'=>$flow-4.0];
    $data[103][]=['TimeStamp'=>$ts,'Value'=>41.5];
    $data[104][]=['TimeStamp'=>$ts,'Value'=>46.0];
    if($i%6===0){$data[105][]=['TimeStamp'=>$ts,'Value'=>1000.0+$i/12*0.25];}
    $active=($min>=3 && $min<=8);
    $data[106][]=['TimeStamp'=>$ts,'Value'=>$active?2600.0:600.0];
    $data[107][]=['TimeStamp'=>$ts,'Value'=>0.0];
    $data[108][]=['TimeStamp'=>$ts,'Value'=>0.0];
    $data[109][]=['TimeStamp'=>$ts,'Value'=>-2.0];
    $data[110][]=['TimeStamp'=>$ts,'Value'=>0.0];
}
function IPS_GetInstanceListByModuleID(string $id):array{return [19104];}
function IPS_InstanceExists(int $id):bool{return $id===19104;}
function IPS_VariableExists(int $id):bool{return in_array($id,[101,102,103,104,105,106,107,108,109,110],true);}
function IPS_GetName(int $id):string{return 'variable_'.$id;}
function IPS_GetParent(int $id):int{return 0;}
function IPS_GetObject(int $id):array{return ['ParentID'=>0];}
function AC_GetAggregationVariables(int $arch,bool $all):array{
 global $begin,$data;
 return array_map(static fn(int $id):array=>['VariableID'=>$id,'FirstTime'=>$begin,
   'LastTime'=>$data[$id][count($data[$id])-1]['TimeStamp'] + $GLOBALS['lastArchiveBump'], 'RecordCount'=>count($data[$id]),
   'AggregationType'=>0],array_keys($data));
}
function AC_GetLoggingStatus(int $arch,int $id):bool{return true;}
function AC_GetAggregationType(int $arch,int $id):int{return 0;}
function AC_GetLoggedValues(int $arch,int $id,int $from,int $to,int $limit):array{
 global $data;
 $rows=array_values(array_filter($data[$id]??[],static fn(array $r)=>$r['TimeStamp']>=$from && $r['TimeStamp']<=$to));
 usort($rows,static fn(array $a,array $b)=>$b['TimeStamp']<=>$a['TimeStamp']);
 return $limit>0 ? array_slice($rows,0,$limit) : array_slice($rows,0,10000);
}
require __DIR__.'/../EnergyAnalyzer/module.php';
function makeModule():EnergyAnalyzer {
 $m=new EnergyAnalyzer();$m->Create();
 foreach(['FlowC'=>101,'ReturnC'=>102,'HotWaterC'=>103,'HotWaterTargetC'=>104,'HousePower'=>106,'WasherPower'=>107,'DryerPower'=>108,'OutsideC'=>109,'WallboxPower'=>110] as $role=>$id){
    $m->configure($role.'Variable',$id);$m->configure($role.'Scale',1.0);
 }
 $m->configure('ArchiveInstance',19104);$m->configure('HistoryYears',1);
 $m->configure('HeatPumpHoursVariable',105);$m->configure('HeatCycleChunkHours',24);
 $m->configure('HeatCycleRawCapPerStep',7000);
 return $m;
}
$m=makeModule();$m->configure('AutoContinueHeatCycles',true);$m->configure('HeatCycleUpdateMinutes',1);
$m->ApplyChanges();assert($GLOBALS['timers']['ContinueHeatCycles']===60000);
$ui=SEMVisualDashboard::fieldsFromForm($m->GetConfigurationForm(),'analyzer');
$fields=[];foreach($ui as $sec)foreach($sec['fields'] as $f)$fields[$f['name']]=true;
assert($fields['HeatPumpHoursVariable'] && $fields['HeatCycleChunkHours'] && $fields['HeatCycleUpdateMinutes']);
$r=json_decode($m->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert(isset($r['electricCoveragePercent']),json_encode($r));
assert($r['status']==='partial' && $r['chunks']===1, json_encode($r));
assert($r['heatingCycles']>0, json_encode($r));
assert($r['runtimeHoursDelta']>0.0);
assert(!empty($GLOBALS['attrs'][31376]['HeatShardManifest']));
assert(empty($GLOBALS['attrs'][31376]['AnalysisShardManifest']), 'main model was not touched');
$one=$r['processedUntil'];
$GLOBALS['lastArchiveBump']=600; // live archive index timestamp changes on each run; not a settings change
// A new module object sees old persistent state without any volatile buffer.
$m=makeModule();
$r2=json_decode($m->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($r2['chunks']===2 && $r2['processedUntil']>$one);
$state=json_decode($m->GetHeatCyclesProfile(),true,512,JSON_THROW_ON_ERROR);
assert($state['heating']['cycles']>$r['heatingCycles']);
assert(count($state['recentCycles'])>0);
assert($state['electricalCoverage']['validPercent']>=90.0,json_encode($state['electricalCoverage']));
assert($state['heating']['electricallyCorroboratedCycles']>0,json_encode($state['heating']));
assert(count($state['electricalPatterns']['seasonDaypart'])>0);
// v0.3.18: A too-large raw archive window must be shortened automatically,
// fully read and persisted (not falsely reported as a full checkpoint).
$m->configure('HeatCycleChunkHours',168);$m->configure('HeatCycleRawCapPerStep',100);
$reduced=json_decode($m->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($reduced['status']==='partial' && $reduced['chunks']===3,json_encode($reduced));
assert($reduced['processedUntil']>$r2['processedUntil']);
assert($reduced['adaptiveWindow']['retryCount']>=1 && $reduced['adaptiveWindow']['effectiveHours']<$reduced['adaptiveWindow']['requestedHours']);
assert($reduced['adaptiveWindow']['recordsRead']<=100);
assert(json_decode($m->GetHeatCyclesProfile(),true)['processedUntil']===$reduced['processedUntil']);
// Non-data settings may change without a reset or invalidating the model.
$m->configure('HeatCycleChunkHours',24);$m->configure('HeatCycleRawCapPerStep',7000);
$r3=json_decode($m->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($r3['chunks']===4);
// Changing counter scale DOES require only new-cycle reset.
$m->configure('HeatPumpHoursScale',0.016667);
$change=json_decode($m->ProcessHeatCyclesNext(),true,512,JSON_THROW_ON_ERROR);
assert($change['reason']==='heat_cycle_settings_changed_reset_required');
$m->ResetHeatCycles();
assert(json_decode($m->GetHeatCyclesProfile(),true)['status']==='not_started');
assert($GLOBALS['attrs'][31376]['AnalysisShardManifest']==='');
echo "PASS: full module raw electric + thermal integration, wallbox/appliance correction, persistent scan, bounded queries\n";
