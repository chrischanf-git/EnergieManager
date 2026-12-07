<?php
declare(strict_types=1);
// Offline smoke test only: mock API; does not replace a Symcon 9.1 integration test.
class IPSModuleStrict {
    public int $InstanceID = 9000;
    protected array $properties = [];
    protected array $buffers = [];
    protected array $values = [];
    protected function SetValue(string $ident, mixed $value): void {$this->values[$ident]=$value;}
    public function testValue(string $ident): mixed {return $this->values[$ident]??null;}
    public function Create(): void {}
    public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $k,int $v): void {$this->properties[$k]=$v;}
    protected function RegisterPropertyFloat(string $k,float $v): void {$this->properties[$k]=$v;}
    protected function RegisterPropertyString(string $k,string $v): void {$this->properties[$k]=$v;}
    protected function RegisterPropertyBoolean(string $k,bool $v): void {$this->properties[$k]=$v;}
    protected function ReadPropertyInteger(string $k): int {return $this->properties[$k];}
    protected function ReadPropertyFloat(string $k): float {return $this->properties[$k];}
    protected function ReadPropertyString(string $k): string {return $this->properties[$k];}
    protected function ReadPropertyBoolean(string $k): bool {return $this->properties[$k];}
    protected function RegisterTimer(string $name,int $delay,string $script): void {}
    protected function SetTimerInterval(string $name,int $delay): void {}
    protected function RegisterVariableString(string $ident,string $name,string $profile,int $order): void {}
    protected function SetBuffer(string $key,string $value): void {$this->buffers[$key]=$value;}
    protected function GetBuffer(string $key): string {return $this->buffers[$key]??'';}
    protected function GetIDForIdent(string $ident): int {return match($ident){'ForecastStatus'=>991,'ForecastDiagnostic'=>992,'ForecastSnapshot'=>993};}
    public function testSet(string $key,mixed $value): void {$this->properties[$key]=$value;}

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function RegisterAttributeInteger(string $ident, int $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeInteger(string $ident): int {return (int)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? 0);}
    protected function WriteAttributeInteger(string $ident, int $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetValue(string $ident): mixed {return $GLOBALS['__sem_var_store'][$this->InstanceID][$ident] ?? '';}
}
$GLOBALS['mockValues']=[101=>json_encode(['slots'=>[]]),102=>true,103=>1200.0,104=>60.0,105=>300.0,106=>70.0,107=>100.0];
$GLOBALS['mockVariables']=[101=>3,102=>0,103=>2,104=>2,105=>2,106=>2,107=>2];
$GLOBALS['mockUpdates']=[101=>time(),102=>time(),103=>time(),104=>time(),105=>time(),106=>time(),107=>time()];
$GLOBALS['mockWritten']=[];
function IPS_VariableExists(int $id): bool {return isset($GLOBALS['mockVariables'][$id]);}
function IPS_GetVariable(int $id): array {return ['VariableType'=>$GLOBALS['mockVariables'][$id], 'VariableUpdated'=>$GLOBALS['mockUpdates'][$id]];}
function IPS_GetInstanceListByModuleID(string $guid): array {return [];}
function IPS_GetInstanceList(): array {return [];}
function IPS_GetVariableList(): array {return array_keys($GLOBALS['mockVariables']);}
function IPS_GetName(int $id): string {return 'mock-'.$id;}
function IPS_InstanceExists(int $id): bool {return false;}
function GetValue(int $id): mixed {return $GLOBALS['mockValues'][$id];}
function GetValueString(int $id): string {return (string)$GLOBALS['mockValues'][$id];}
function GetValueBoolean(int $id): bool {return (bool)$GLOBALS['mockValues'][$id];}
function SetValueString(int $id,string $val): void {$GLOBALS['mockWritten'][$id]=$val;}
require __DIR__.'/../EnergyManager/module.php';
$m = new EnergyManager();
$m->Create();
$m->ApplyChanges();
$m->testSet('PVForecastVariable',101);
$m->testSet('PVValidVariable',102);
$m->testSet('HousePowerVariable',103);
$m->testSet('GridPowerVariable',105);
$m->testSet('WasherPowerVariable',106);
$m->testSet('DryerPowerVariable',107);
$m->testSet('HouseMeasurementMode',1);
$m->testSet('NoStationaryStorage',true);
$now=time();
$start=$now-($now%3600);
$hours=[];
for($i=0;$i<25;$i++) $hours[]=['startTs'=>$start+$i*3600,'endTs'=>$start+($i+1)*3600,'pvW'=>4000.0];
$GLOBALS['mockValues'][101]=json_encode(['slots'=>$hours]);
$r=json_decode($m->Recalculate(),true);
assert(in_array($r['status'],['partial','ok'],true));
assert($m->testValue('ForecastStatus') === $r['status']);
$measured=json_decode($m->testValue('CurrentPowerSnapshot'), true);
assert(abs((float)$measured['houseTotalW'] - 1200.0) < .001);
assert(abs((float)$measured['gridPowerW'] - 300.0) < .001);
assert(abs((float)$measured['washerW'] - 70.0) < .001);
assert(abs((float)$measured['dryerW'] - 100.0) < .001);
$forecast=json_decode($m->GetForecast('smartcharge-main'),true);
file_put_contents(sys_get_temp_dir().'/sem_test_forecast.json', json_encode($forecast));
assert($forecast['schemaVersion']===1);
assert($forecast['isExample']===false);
assert(count($forecast['slots']) >= 24);
foreach($forecast['slots'] as $slot){
    assert($slot['valid']);
    assert(abs($slot['availableFlexibleW'] - 2500) < .01);
    assert(abs($slot['availableFlexibleWh'] - 2500*($slot['endTs']-$slot['startTs'])/3600)<.0011);
}
assert(json_decode($m->GetForecast('unknown'),true)['issues'][0]==='unknown_consumer');
$before=json_decode($m->GetForecast('smartcharge-main'),true)['forecastId'];
assert($before===json_decode($m->GetForecast('smartcharge-main'),true)['forecastId']);
$m->testSet('NoStationaryStorage',false);
$m->Recalculate();
assert(json_decode($m->GetForecast('smartcharge-main'),true)['status']==='unavailable');
print("PASS: registry, caching, no-storage guard, energy and hours\n");
