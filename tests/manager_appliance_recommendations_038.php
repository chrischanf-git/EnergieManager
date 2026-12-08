<?php

declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=5151;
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
    protected function RegisterTimer(string $k,int $t,string $c):void{}
    protected function RegisterVariableString(string $k,string $v,string $p,int $o):void{}
    protected function RegisterAttributeString(string $k,string $v):void{}
    protected function RegisterAttributeInteger(string $k,int $v):void{}
    protected function SetBuffer(string $k,string $v):void{$this->buffers[$k]=$v;}
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetValue(string $k,mixed $v):void{$this->outputs[$k]=$v;}
    protected function GetValue(string $k):mixed{return $this->outputs[$k]??'';}
    public function setup(string $k,mixed $v):void{$this->p[$k]=$v;}
    public function seed(string $k,string $v):void{$this->buffers[$k]=$v;}
    public function value(string $k):string{return (string)($this->outputs[$k]??'');}
}
function IPS_InstanceExists(int $id):bool{return $id===31376;}
function SEA_GetApplianceProfile(int $id):string {
    return json_encode(['status'=>'completed','washer'=>['cycles'=>7,'meanEnergyKWh'=>1,
        'meanDurationMinutes'=>60,'averagePowerShape15mW'=>[1000,1000,1000,1000]],
        'dryer'=>['cycles'=>0]],JSON_THROW_ON_ERROR);
}
require_once __DIR__ . '/../EnergyManager/module.php';
$module=new EnergyManager(); $module->Create();
$module->setup('EnergyAnalyzerInstance',31376);
$now=time(); $start=intdiv($now,3600)*3600;
$slots=[];
for($i=0;$i<26;$i++){
    $slots[]=['startTs'=>$start+$i*3600,'endTs'=>$start+($i+1)*3600,
        'valid'=>true,'availableFlexibleW'=>($i>3 && $i<8?1800:0)];
}
$module->seed('Snapshot',json_encode(['status'=>'partial','forecastId'=>'integration',
    'validUntil'=>$now+1000,'slots'=>$slots],JSON_THROW_ON_ERROR));
$out=json_decode($module->UpdateApplianceRecommendations(),true,512,JSON_THROW_ON_ERROR);
assert($out['status']==='recommendations_available');
assert($out['analyzerInstanceId']===31376);
assert($out['devices']['washer']['status']==='ok');
assert($out['devices']['dryer']['status']==='insufficient_programmes');
assert(json_decode($module->value('ApplianceRecommendations'),true)['forecastId']==='integration');
$module->seed('Snapshot','');
$out=json_decode($module->UpdateApplianceRecommendations(),true);
assert($out['status']==='forecast_unavailable');
echo "PASS: v0.3.8 manager integrates read-only appliance proposals without archive queries\n";
