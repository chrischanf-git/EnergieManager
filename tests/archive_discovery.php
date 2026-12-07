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
function IPS_GetInstanceListByModuleID(string $id):array{return [19104];}
function IPS_InstanceExists(int $id):bool{return $id===19104;}
$now = time();
$ids = [25505=>'Hausverbrauch',51839=>'Außentemperatur neu',35588=>'WW Ist neu',40000=>'Außentemperatur alt',40001=>'WW Ist',40002=>'WW Soll',40003=>'HK1 Vorlauf Ist',40004=>'HK1 Rücklauf Ist'];
function IPS_VariableExists(int $id):bool{global $ids;return isset($ids[$id]);}
function IPS_GetName(int $id):string{global $ids;return $ids[$id]??($id===60000?'KNX':'Root');}
function IPS_GetParent(int $id):int{return $id===60000?0:60000;}
function AC_GetAggregationVariables(int $a,bool $b):array{
    $now = time();
    $make = static fn(int $id,int $n,bool $on,int $first,int $last):array =>
       ['VariableID'=>$id,'AggregationType'=>0,'AggregationActive'=>$on,'RecordCount'=>$n,'FirstTime'=>$first,'LastTime'=>$last];
    return [
        $make(25505,290000,true,$now-3*365*86400,$now),
        $make(40000,100000,false,$now-4*365*86400,$now-15*86400),
        $make(40001,110000,true,$now-2*365*86400,$now),
        $make(40002,110000,true,$now-2*365*86400,$now),
        $make(40003,110000,true,$now-2*365*86400,$now),
        $make(40004,110000,true,$now-2*365*86400,$now),
    ];
}
function AC_GetLoggingStatus(int $a,int $id):bool{return in_array($id,[25505,40001,40002,40003,40004],true);}
function AC_GetAggregationType(int $a,int $id):int{return 0;}
function AC_GetAggregatedValues(int $a,int $id,int $level,int $start,int $end,int $limit):array{
    $rows=[];
    for($ts=$start;$ts<$end;$ts+=3600){$rows[]=['TimeStamp'=>$ts,'Avg'=> $id===40000 ? 5.2 : 43.0];}
    return $rows;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer();$m->Create();$m->set('HistoryYears',3);
$m->set('HousePowerVariable',25505);$m->set('OutsideCVariable',51839);$m->set('HotWaterCVariable',35588);
$check=json_decode($m->CheckSources(),true);
assert($check['sources']['HousePower']['usable']===true);
assert($check['sources']['OutsideC']['archiveLogged']===false);
assert($check['sources']['OutsideC']['usable']===false);
assert($check['sources']['HotWaterC']['usable']===false);
assert($check['sources']['OutsideC']['name']==='Außentemperatur neu');
$found=json_decode($m->FindArchiveCandidates(),true);
assert($found['status']==='ok');
assert($found['candidates']['OutsideC'][0]['id']===40000);
assert($found['candidates']['HotWaterC'][0]['id']===40001);
assert($found['candidates']['HotWaterTargetC'][0]['id']===40002);
assert($found['candidates']['FlowC'][0]['id']===40003);
assert($found['candidates']['ReturnC'][0]['id']===40004);
$m->set('OutsideCVariable',40000);
$check2=json_decode($m->CheckSources(),true);
assert($check2['sources']['OutsideC']['archiveLogged']===false);
assert($check2['sources']['OutsideC']['hasHistory']===true);
assert($check2['sources']['OutsideC']['usable']===true);
assert($check2['sources']['OutsideC']['note']==='historical_data_available_but_no_new_logging');
$m->set('ChunkDays',1);
$step=json_decode($m->ProcessNext(),true);
assert(($step['samples']['OutsideC']??0)>0);
echo "PASS: archive metadata, discovery of correct historical IDs, inactive history accepted, still no writes\n";
