<?php
declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=9400; protected array $p=[],$buffers=[],$outputs=[];
    public function Create():void{} public function ApplyChanges():void{}
    protected function RegisterPropertyInteger(string $k,int $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyFloat(string $k,float $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyBoolean(string $k,bool $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyString(string $k,string $v):void{$this->p[$k]=$v;}
    protected function ReadPropertyInteger(string $k):int{return $this->p[$k];}
    protected function ReadPropertyFloat(string $k):float{return $this->p[$k];}
    protected function ReadPropertyBoolean(string $k):bool{return $this->p[$k];}
    protected function ReadPropertyString(string $k):string{return $this->p[$k];}
    protected function RegisterTimer(string $k,int $v,string $code):void{}
    protected function RegisterVariableString(string $k,string $c,string $p,int $o):void{}
    protected function SetBuffer(string $k,string $v):void{$this->buffers[$k]=$v;}
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetValue(string $k,mixed $v):void{$this->outputs[$k]=$v;}
    public function set(string $k,mixed $v):void{$this->p[$k]=$v;}

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function RegisterAttributeInteger(string $ident, int $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeInteger(string $ident): int {return (int)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? 0);}
    protected function WriteAttributeInteger(string $ident, int $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetValue(string $ident): mixed {return $GLOBALS['__sem_var_store'][$this->InstanceID][$ident] ?? '';}
    protected function GetIDForIdent(string $ident): int {return crc32($ident) % 45000 + 10000;}
}
$GLOBALS['values']=[101=>'',102=>true,103=>1400.0,104=>200.0];
$GLOBALS['mockModel']=[];
function IPS_GetInstanceListByModuleID(string $id):array{return [];}
function IPS_InstanceExists(int $id):bool{return $id===818;}
function IPS_GetVariableList():array{return [];}function IPS_GetInstanceList():array{return [];}
function IPS_VariableExists(int $id):bool{return isset($GLOBALS['values'][$id]);}
function IPS_GetVariable(int $id):array{return ['VariableType'=>($id===101?3:2),'VariableUpdated'=>time()];}
function GetValue(int $id):mixed{return $GLOBALS['values'][$id];}
function GetValueString(int $id):string{return (string)$GLOBALS['values'][$id];}
function GetValueBoolean(int $id):bool{return (bool)$GLOBALS['values'][$id];}
function SEA_GetForecastModel(int $id):string{return json_encode($GLOBALS['mockModel'],JSON_THROW_ON_ERROR);}
require __DIR__.'/../EnergyManager/module.php';
$m=new EnergyManager();$m->Create();
foreach(['PVForecastVariable'=>101,'PVValidVariable'=>102,'HousePowerVariable'=>103,
    'HouseMeasurementMode'=>1,'NoStationaryStorage'=>true,'EnergyAnalyzerInstance'=>818,
    'UseAnalyzerForecast'=>true] as $n=>$v)$m->set($n,$v);
$now=time();$start=intdiv($now,3600)*3600;
$hours=[];$cal=[];
for($i=0;$i<26;$i++){
    $ts=$start+$i*3600;
    $hours[]=['startTs'=>$ts,'endTs'=>$ts+3600,'pvW'=>4000];
    $key=sprintf('%02d|%s|%02d',(int)date('n',$ts),((int)date('N',$ts)>=6?'weekend':'weekday'),(int)date('G',$ts));
    $cal[$key]=['n'=>100,'mean'=>2000,'stddev'=>100];
}
$GLOBALS['values'][101]=json_encode(['slots'=>$hours],JSON_THROW_ON_ERROR);
$GLOBALS['mockModel']=['schemaVersion'=>1,'status'=>'partial','analysisStart'=>$now-400*86400,
    'processedUntil'=>$now-3600,'houseSamples'=>20000,'generatedAt'=>$now,'scopes'=>[
    'houseTotal'=>['calendar'=>$cal, 'temperatureBins'=>[]],
    'houseWithoutWallbox'=>['calendar'=>$cal,'temperatureBins'=>[],'pairedHours'=>15000]
]];
$r=json_decode($m->Recalculate(),true);assert(in_array($r['status'],['ok','partial']));
$forecast=json_decode($m->GetForecast('smartcharge-main'),true);
$good=array_values(array_filter($forecast['slots'],static fn($slot)=>$slot['valid']));
assert(count($good)>=22);
assert($good[0]['houseForecastSource']==='analyzer_blend');
// 65% of 2000, 35% of 1400 = 1790W, no extra flexible loads.
assert(abs($good[0]['houseW']-1790)<1.0);
$diag=json_decode($m->GetDiagnostics(),true);
assert($diag['analyzer']['status']==='active');
assert($diag['analyzer']['usedSlots']>=23);
// House mode 2 requires paired Wallbox history; only that normalized scope is used.
$m->set('HouseMeasurementMode',2);$m->set('WallboxPowerVariable',104);
foreach($GLOBALS['mockModel']['scopes']['houseWithoutWallbox']['calendar'] as &$row)$row['mean']=1600;
unset($row);
$m->Recalculate();$good=array_values(array_filter(json_decode($m->GetForecast('smartcharge-main'),true)['slots'],static fn($slot)=>$slot['valid']));
assert(abs($good[0]['houseW']-1460)<1.0);
// Deleting paired records must cause fallback, never accidentally using gross load.
$GLOBALS['mockModel']['scopes']['houseWithoutWallbox']['calendar']=[];
$m->Recalculate();$diag=json_decode($m->GetDiagnostics(),true);
assert($diag['analyzer']['status']==='fallback');
assert($diag['analyzer']['rejectionReason']==='archived_wallbox_missing_or_not_aligned');
// Stale models must also fall back without invalidating the existing PV forecast.
$m->set('HouseMeasurementMode',1);
$GLOBALS['mockModel']['processedUntil']=$now-100*86400;
$m->Recalculate();$diag=json_decode($m->GetDiagnostics(),true);
assert($diag['analyzer']['status']==='fallback');
assert($diag['analyzer']['rejectionReason']==='analyzer_history_outdated');
assert(in_array($diag['status'],['partial','ok']));
echo "PASS: manager safely blends Analyzer, avoids duplicate wallbox load, stale/missing fallback, preserves SEM v1\n";
