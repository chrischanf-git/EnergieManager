<?php

declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=9400;
    protected array $p=[],$buffers=[],$outputs=[];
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
    protected function RegisterVariableInteger(string $i,string $c,mixed $p='',int $o=0):void{}
    protected function RegisterVariableFloat(string $i,string $c,mixed $p='',int $o=0):void{}
    protected function RegisterAttributeString(string $i,string $v):void{}
    protected function RegisterAttributeInteger(string $i,int $v):void{}
    protected function ReadAttributeString(string $i):string{return '';}
    protected function ReadAttributeInteger(string $i):int{return 0;}
    protected function WriteAttributeString(string $i,string $v):void{}
    protected function WriteAttributeInteger(string $i,int $v):void{}
    protected function GetIDForIdent(string $i):int{return 12345;}
    public function set(string $k,mixed $v):void{$this->p[$k]=$v;}
    public function value(string $k):mixed{return $this->outputs[$k]??null;}
}
$GLOBALS['values']=[101=>'',102=>true,103=>1500.0,104=>0.0,105=>45.0,106=>40.0];
function IPS_GetInstanceListByModuleID(string $id):array{return [];}
function IPS_InstanceExists(int $id):bool{return $id===31376;}
function IPS_GetVariableList():array{return [];}function IPS_GetInstanceList():array{return [];}
function IPS_VariableExists(int $id):bool{return isset($GLOBALS['values'][$id]);}
function IPS_GetVariable(int $id):array{return ['VariableType'=>($id===101?3:2),'VariableUpdated'=>time()];}
function GetValue(int $id):mixed{return $GLOBALS['values'][$id];}
function GetValueString(int $id):string{return (string)$GLOBALS['values'][$id];}
function GetValueBoolean(int $id):bool{return (bool)$GLOBALS['values'][$id];}
function SEA_GetThermalProfile(int $id):string{return json_encode($GLOBALS['thermal'],JSON_THROW_ON_ERROR);}
function SEA_GetHeatCyclesProfile(int $id):string{return json_encode($GLOBALS['cycles'],JSON_THROW_ON_ERROR);}
require_once __DIR__ . '/../EnergyManager/module.php';
$m=new EnergyManager();$m->Create();
foreach(['PVForecastVariable'=>101,'PVValidVariable'=>102,'HousePowerVariable'=>103,
    'HouseMeasurementMode'=>1,'NoStationaryStorage'=>true,'EnergyAnalyzerInstance'=>31376,
    'HotWaterTemperatureVariable'=>106,'HotWaterTargetVariable'=>105,
    'HotWaterTemperatureScale'=>1.0,'HotWaterTargetScale'=>1.0] as $n=>$v)$m->set($n,$v);
$now=time();$hour=intdiv($now,3600)*3600;
$pv=[];
for($i=0;$i<26;$i++){
    $start=$hour+$i*3600;
    $pv[]=['startTs'=>$start,'endTs'=>$start+3600,'pvW'=>4000];
}
$GLOBALS['values'][101]=json_encode(['slots'=>$pv],JSON_THROW_ON_ERROR);
// The production controller permits no green budget before its forecast and
// storage guards; only compare outputs of two identical controller runs.
$GLOBALS['thermal']=['status'=>'completed','processedUntil'=>$now-600,'matchedGroups'=>[]];
$GLOBALS['cycles']=['status'=>'partial','algorithmVersion'=>3,'electricalPatterns'=>[]];
$m->set('HeatingOutlookEnabled',false);
$a=json_decode($m->Recalculate(),true,512,JSON_THROW_ON_ERROR);
$baseline=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
assert(($a['status']??'')!=='error');
$m->set('HeatingOutlookEnabled',true);
$b=json_decode($m->Recalculate(),true,512,JSON_THROW_ON_ERROR);
$actual=json_decode($m->GetForecast('smartcharge-main'),true,512,JSON_THROW_ON_ERROR);
assert(($b['status']??'')!=='error');
assert(count($baseline['slots'])===count($actual['slots']));
foreach ($baseline['slots'] as $i=>$slot) {
    assert($slot['houseW']===$actual['slots'][$i]['houseW']);
    assert($slot['availableFlexibleW']===$actual['slots'][$i]['availableFlexibleW']);
    assert($slot['storageChargeW']===$actual['slots'][$i]['storageChargeW']);
}
$out=json_decode($m->GetHeatingOutlook(),true,512,JSON_THROW_ON_ERROR);
assert($out['status']==='insufficient_evidence');
assert(count($out['slots'])===count($actual['slots']));
assert($out['appliedToSmartChargeBudget']===false);
assert($out['dhwDemandMeasuredNow']===true);
assert(is_string($m->value('HeatingOutlook')));
assert(str_contains($m->GetConfigurationForm(),'HeatingOutlookEnabled'));
$dash=$m->DashboardOverview();
assert(($dash['heatingOutlook']['status']??'')==='insufficient_evidence');
// Analyzer API failure must NOT degrade the underlying forecast.
$GLOBALS['thermal']=['status'=>'error','message'=>'checkpoint_failure'];
$m->Recalculate();
assert(json_decode($m->GetHeatingOutlook(),true)['status']==='context_unavailable');
assert(json_decode($m->GetForecast('smartcharge-main'),true)['status']!=='unavailable');
echo "PASS: v0.3.12 manager thermal outlook is separate, robust and never alters SEM v1 budget\n";
