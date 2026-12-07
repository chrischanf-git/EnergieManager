<?php
declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=9500; protected array $p=[],$buffers=[];
    public function Create():void{} public function ApplyChanges():void{}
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
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetBuffer(string $k,string $v):void{$this->buffers[$k]=$v;}
    protected function SetValue(string $k,mixed $v):void{}
    public function set(string $k,mixed $v):void{$this->p[$k]=$v;}

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetValue(string $ident): mixed {return $GLOBALS['__sem_var_store'][$this->InstanceID][$ident] ?? '';}
    protected function GetIDForIdent(string $ident): int {return crc32($ident) % 45000 + 10000;}
}
function IPS_GetInstanceListByModuleID(string $id):array{return [8000];}
function IPS_InstanceExists(int $id):bool{return $id===8000;}
function IPS_VariableExists(int $id):bool{return in_array($id,[100,101,102,103],true);}
function IPS_GetName(int $id):string{return 'variable-'.$id;}
function IPS_GetParent(int $id):int{return 0;}
function AC_GetLoggingStatus(int $arch,int $id):bool{return true;}
function AC_GetAggregationType(int $arch,int $id):int{return 0;}
function AC_GetAggregationVariables(int $arch,bool $ignored):array{
    $out=[];foreach([100,101,102,103] as $id){$out[]=['VariableID'=>$id,'FirstTime'=>time()-86400*400,'LastTime'=>time()-100,'Count'=>30000];}
    return $out;
}
function AC_GetAggregatedValues(int $arch,int $id,int $level,int $start,int $end,int $limit):array{
    $rows=[];
    $h=intdiv($start+3599,3600)*3600;
    for(;$h<=$end;$h+=3600){
        $val=match($id){100=>1900.0,101=>500.0,102=>5.0,103=>42.0};
        $rows[]=['TimeStamp'=>$h,'Avg'=>$val,'Min'=>$val,'Max'=>$val];
    }
    return $rows;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer();$m->Create();
foreach(['HousePowerVariable'=>100,'WallboxPowerVariable'=>101,'OutsideCVariable'=>102,'HotWaterCVariable'=>103] as $name=>$value)$m->set($name,$value);
$m->set('HotWaterCScale',1.0);$m->set('HistoryYears',1);
$report=json_decode($m->ProcessNext(),true);assert($report['status']==='partial');
$model=json_decode($m->GetForecastModel(),true);
assert($model['schemaVersion']===1);
assert(($model['scopes']['houseWithoutWallbox']['pairedHours']??0)>100);
foreach($model['scopes']['houseWithoutWallbox']['calendar'] as $entry){assert(abs($entry['mean']-1400.0)<0.0001);}
assert(count($model['scopes']['houseWithoutWallbox']['temperatureBins'])>=1);
$m->ResetAnalysis();$reset=json_decode($m->GetForecastModel(),true);assert($reset['status']==='not_started');
echo "PASS: Analyzer aligned house/wallbox/temperature, cache export and reset\n";
