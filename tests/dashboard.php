<?php

declare(strict_types=1);

// Standalone UI/validation smoke test, no live IP-Symcon installation.
class IPSModuleStrict {
    public int $InstanceID = 7070;
    protected array $p=[],$buffers=[],$outputs=[];
    public function Create(): void {} public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $n,int $v):void{$this->p[$n]=$v;}
    protected function RegisterPropertyFloat(string $n,float $v):void{$this->p[$n]=$v;}
    protected function RegisterPropertyBoolean(string $n,bool $v):void{$this->p[$n]=$v;}
    protected function RegisterPropertyString(string $n,string $v):void{$this->p[$n]=$v;}
    protected function ReadPropertyInteger(string $n):int{return $this->p[$n];}
    protected function ReadPropertyFloat(string $n):float{return $this->p[$n];}
    protected function ReadPropertyBoolean(string $n):bool{return $this->p[$n];}
    protected function ReadPropertyString(string $n):string{return $this->p[$n];}
    protected function RegisterTimer(string $n,int $interval,string $s):void{}
    protected function RegisterVariableString(string $i,string $n,string $p,int $o):void{}
    protected function SetTimerInterval(string $n,int $v):void{}
    protected function SetValue(string $n,mixed $v):void{$this->outputs[$n]=$v;}
    protected function SetBuffer(string $n,string $v):void{$this->buffers[$n]=$v;}
    protected function GetBuffer(string $n):string{return $this->buffers[$n]??'';}
    public function getConfig():array{return $this->p;}
    public function setConfig(string $name,mixed $val):void{$this->p[$name]=$val;}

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
$GLOBALS['module']=null;
$GLOBALS['setCalls']=[];
function IPS_GetConfiguration(int $id):string{return json_encode($GLOBALS['module']->getConfig(),JSON_THROW_ON_ERROR);}
function IPS_SetProperty(int $id,string $key,mixed $value):bool{$GLOBALS['setCalls'][$key]=$value;$GLOBALS['module']->setConfig($key,$value);return true;}
function IPS_ApplyChanges(int $id):bool{return true;}
function IPS_HasChanges(int $id):bool{return false;}
function IPS_GetObject(int $id):array{return ['ParentID'=>0];}
function IPS_GetName(int $id):string{return 'Name-'.$id;}
function IPS_GetVariable(int $id):array{return ['VariableType'=>2];}
function IPS_VariableExists(int $id):bool{return $id===100 || $id===200;}
function IPS_InstanceExists(int $id):bool{return $id===19104;}
function IPS_GetVariableList():array{return [100,200];}
function IPS_GetInstanceList():array{return [19104];}
require __DIR__.'/../libs/VisualDashboard.php';
require __DIR__.'/../EnergyManager/module.php';
$m=new EnergyManager();$GLOBALS['module']=$m;$m->Create();
$sections=SEMVisualDashboard::fieldsFromForm($m->GetConfigurationForm(),'manager');
$names=[];foreach($sections as $section)foreach($section['fields'] as $field)$names[$field['name']]=true;
$props=array_keys($m->getConfig());assert(array_diff($props,array_keys($names))===[]);
$state=$m->DashboardState();assert($state['instanceId']===7070);
$html=$m->GetVisualizationTile();assert(str_contains($html,'sem-root'));
assert(str_contains($html,'"kind":"manager"'));
assert(!str_contains($html,'/*__SEM_BOOTSTRAP__*/null'));
$rev=$state['revision'];
$r=SEMVisualDashboard::saveConfiguration(7070,'manager',$m->GetConfigurationForm(),[
    'revision'=>$rev,'changes'=>['HousePowerVariable'=>100,'SafetyMarginW'=>500]
]);
assert($r['status']==='ok');assert($GLOBALS['setCalls']['SafetyMarginW']===500);
$invalid=false;
try{SEMVisualDashboard::saveConfiguration(7070,'manager',$m->GetConfigurationForm(),[
    'revision'=>$rev,'changes'=>['HousePowerVariable'=>200]]);}catch(Throwable){$invalid=true;}
assert($invalid); // collision of independent settings dialogs
$m2=new class extends IPSModuleStrict{};
$search=SEMVisualDashboard::searchObjects('manager',$m->GetConfigurationForm(),['field'=>'HousePowerVariable','query'=>'name-100']);
assert(count($search['matches'])===1);
$falseSettings=false;
try{SEMVisualDashboard::saveConfiguration(7070,'manager',$m->GetConfigurationForm(),[
    'revision'=>hash('sha256',IPS_GetConfiguration(7070)),'changes'=>['EvilVariable'=>2]]);}catch(Throwable){$falseSettings=true;}
assert($falseSettings);
echo "PASS: HTML bootstrap, complete manager fields, validation, revision guard, source search\n";
