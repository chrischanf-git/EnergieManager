<?php
declare(strict_types=1);
class IPSModuleStrict {
    public int $InstanceID=9500;
    protected array $p=[],$buffers=[],$output=[];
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
    protected function SetTimerInterval(string $k,int $v):void{}
    protected function RegisterVariableString(string $k,string $label,string $profile,int $pos):void{}
    protected function SetValue(string $k,mixed $v):void{$this->output[$k]=$v;}
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetBuffer(string $k,string $v):void{$this->buffers[$k]=$v;}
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
function IPS_GetName(int $id):string{return $id===100 ? 'Hausleistung' : 'Test';}
function IPS_GetParent(int $id):int{return 0;}
function IPS_InstanceExists(int $id):bool{return $id===8000;}
function IPS_VariableExists(int $id):bool{return $id===100;}
function AC_GetLoggingStatus(int $archive,int $id):bool{return $archive===8000 && $id===100;}
function AC_GetAggregationType(int $archive,int $id):int{return 0;}
function AC_GetAggregatedValues(int $archive,int $id,int $level,int $start,int $end,int $limit):array {
    if ($start >= $end) return [];
    $records=[];
    for($t=$start;$t<=$end;$t+=3600) $records[]=['TimeStamp'=>$t,'Avg'=>1400.0];
    return $records;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer();$m->Create();$m->set('HousePowerVariable',100);$m->set('HistoryYears',1);$m->set('ChunkDays',7);
$source=json_decode($m->CheckSources(),true);assert($source['sources']['HousePower']['usable']===true);
$a=json_decode($m->ProcessNext(),true);assert($a['status']==='partial');assert($a['samples']['HousePower']>0);
$b=json_decode($m->ProcessNext(),true);assert($b['samples']['HousePower'] > $a['samples']['HousePower']);
$full=json_decode($m->GetProfile(),true);assert(count($full['bins']['HousePower'])>0);
$first=$full['bins']['HousePower'][array_key_first($full['bins']['HousePower'])];assert(abs($first['mean']-1400.0)<0.001);
$m->set('HousePowerScale',2.0);$bad=json_decode($m->ProcessNext(),true);assert($bad['reason']==='configuration_changed_reset_required');
$m->ResetAnalysis();$new=json_decode($m->ProcessNext(),true);assert($new['status']==='partial');
echo "PASS: analyzer archive validation, incremental chunks, profiles, config-change guard, reset\n";
