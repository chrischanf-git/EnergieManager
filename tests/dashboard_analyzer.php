<?php

declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=9500;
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
    protected function RegisterTimer(string $n,int $m,string $s):void{}
    protected function SetTimerInterval(string $n,int $m):void{}
    protected function RegisterVariableString(string $n,string $caption,string $prof,int $order):void{}
    protected function SetBuffer(string $n,string $v):void{$this->buffers[$n]=$v;}
    protected function GetBuffer(string $n):string{return $this->buffers[$n]??'';}
    protected function SetValue(string $n,mixed $v):void{$this->out[$n]=$v;}
    public function props():array{return $this->p;}
    public function set(string $n,mixed $v):void{$this->p[$n]=$v;}

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetValue(string $ident): mixed {return $GLOBALS['__sem_var_store'][$this->InstanceID][$ident] ?? '';}
    protected function GetIDForIdent(string $ident): int {return crc32($ident) % 45000 + 10000;}
}
$GLOBALS['module']=null;
function IPS_GetConfiguration(int $id):string{return json_encode($GLOBALS['module']->props(),JSON_THROW_ON_ERROR);}
function IPS_HasChanges(int $id):bool{return false;}
function IPS_SetProperty(int $id,string $key,mixed $value):bool{$GLOBALS['module']->set($key,$value);return true;}
function IPS_ApplyChanges(int $id):bool{return true;}
function IPS_GetInstanceListByModuleID(string $id):array{return [19104];}
function IPS_InstanceExists(int $id):bool{return $id===19104;}
function IPS_VariableExists(int $id):bool{return in_array($id,[101,102,103,104,105,106],true);}
function IPS_GetVariable(int $id):array{return ['VariableType'=>2];}
function IPS_GetVariableList():array{return [101,102,103,104,105,106];}
function IPS_GetInstanceList():array{return [19104];}
function IPS_GetName(int $id):string{return (string)$id;}
function IPS_GetParent(int $id):int{return 0;}
function IPS_GetObject(int $id):array{return ['ParentID'=>0];}
function AC_GetAggregationVariables(int $arch,bool $includeDisabled):array{
    $start=time()-35*86400;
    return array_map(static fn(int $id)=>['VariableID'=>$id,'FirstTime'=>$start,'LastTime'=>time(),'RecordCount'=>40000], [101,102,103,104,105,106]);
}
function AC_GetLoggingStatus(int $arch,int $id):bool{return true;}
function AC_GetAggregationType(int $arch,int $id):int{return 0;}
function AC_GetAggregatedValues(int $arch,int $id,int $level,int $start,int $end,int $limit):array{
    $rows=[];
    $first=intdiv($start+3599,3600)*3600;
    for($ts=$first;$ts<=$end;$ts+=3600){
        $cold=(intdiv($ts,3600)%2)===0;
        $value=match($id){101=>$cold?2600.0:1200.0,102=>$cold?-4.0:6.0,
            103=>200.0,104=>100.0,105=>$cold?45.0:46.5,106=>9000.0,default=>0.0};
        $rows[]=['TimeStamp'=>$ts,'Avg'=>$value,'Min'=>$value,'Max'=>$value,'Duration'=>3600];
    }
    return $rows;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer();$GLOBALS['module']=$m;$m->Create();
$fields=SEMVisualDashboard::fieldsFromForm($m->GetConfigurationForm(),'analyzer');
$names=[];foreach($fields as $section){foreach($section['fields'] as $field)$names[$field['name']]=true;}
assert(array_diff(array_keys($m->props()),array_keys($names))===[]);
$m->set('HousePowerVariable',101);$m->set('OutsideCVariable',102);
$m->set('WasherPowerVariable',103);$m->set('DryerPowerVariable',104);$m->set('HotWaterCVariable',105);
$m->set('HotWaterCScale',1.0);$m->set('HistoryYears',1);$m->set('ChunkDays',7);
// An older house variable exists but lower priority; MUST NOT be added to HousePower.
$m->set('AdditionalArchivedSources',json_encode([['role'=>'HousePower','variableId'=>106,'scale'=>1.0,'priority'=>50,'fromDate'=>'','toDate'=>'']]));
$ui=$m->GetVisualizationTile();assert(str_contains($ui,'"kind":"analyzer"'));
$r=json_decode($m->ProcessLinkedNext(),true);assert($r['status']==='partial');assert($r['pairedHours']>0);
$p=json_decode($m->GetLinkedProfile(),true);assert(count($p['temperatureBins'])===2);
$cold=$p['temperatureBins'][0];$warm=$p['temperatureBins'][1];
assert(abs($cold['houseW']-2600.0)<0.001);assert(abs($warm['houseW']-1200.0)<0.001);
assert(abs($cold['baseW']-2300.0)<0.001);assert(abs($warm['baseW']-900.0)<0.001);
assert($p['warmWaterRises']>0);
$settingsRev=hash('sha256',IPS_GetConfiguration(9500));
$extra=[['role'=>'OutsideC','variableId'=>106,'scale'=>1.0,'priority'=>40,'fromDate'=>'2023-01-01','toDate'=>'2024-01-01']];
$settings=SEMVisualDashboard::saveConfiguration(9500,'analyzer',$m->GetConfigurationForm(),[
    'revision'=>$settingsRev,'changes'=>['AdditionalArchivedSources'=>$extra]
]);
assert($settings['needsReset']===true);
// v0.3.9: larger archive chunks and shorter intervals may NOT suggest a reset
// of a successfully completed, persistent multi-year learning model.
$nextRevision=hash('sha256',IPS_GetConfiguration(9500));
$schedule=SEMVisualDashboard::saveConfiguration(9500,'analyzer',$m->GetConfigurationForm(),[
    'revision'=>$nextRevision,'changes'=>['ChunkDays'=>60,'ThermalChunkDays'=>60,
        'ApplianceChunkHours'=>168,'HeatCycleChunkHours'=>168,'UpdateMinutes'=>1,
        'ThermalUpdateMinutes'=>1,'ApplianceUpdateMinutes'=>1,'HeatCycleUpdateMinutes'=>1]
]);
assert($schedule['status']==='ok' && $schedule['needsReset']===false);
assert($m->props()['ChunkDays']===60 && $m->props()['HeatCycleChunkHours']===168);
$counterSettings=SEMVisualDashboard::saveConfiguration(9500,'analyzer',$m->GetConfigurationForm(),[
    'revision'=>hash('sha256',IPS_GetConfiguration(9500)),
    'changes'=>['HeatPumpHoursScale'=>0.016667]
]);
assert($counterSettings['needsReset']===true);
assert(str_contains($counterSettings['note'],'5-Minuten-Heizzyklusanalyse'));
$m->ResetLinkedAnalysis();assert(json_decode($m->GetLinkedProfile(),true)['status']==='not_started');
echo "PASS: complete analyzer fields, linked weather/house history, secondary priority, UI list/save/reset\n";
