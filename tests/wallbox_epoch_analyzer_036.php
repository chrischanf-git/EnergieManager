<?php
/** End-to-end hourly archive replay: 1 year without vehicle + 14 days with. */
declare(strict_types=1);
$GLOBALS['__sem_attributes'] = [];
$GLOBALS['__sem_var_store'] = [];
$GLOBALS['epochInstalled'] = intdiv(time()-14*86400,3600)*3600;
$GLOBALS['houseStart'] = intdiv(time()-410*86400,3600)*3600;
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
    protected function SetTimerInterval(string $k,int $v):void{}
    protected function RegisterVariableString(string $k,string $l,string $p,int $o):void{}
    protected function RegisterVariableInteger(string $k,string $l,mixed $p='',int $o=0):void{}
    protected function RegisterVariableFloat(string $k,string $l,mixed $p='',int $o=0):void{}
    protected function RegisterAttributeString(string $k,string $v):void{$GLOBALS['__sem_attributes'][$this->InstanceID][$k]??=$v;}
    protected function ReadAttributeString(string $k):string{return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$k]??'');}
    protected function WriteAttributeString(string $k,string $v):void{$GLOBALS['__sem_attributes'][$this->InstanceID][$k]=$v;}
    protected function GetValue(string $k):mixed{return $GLOBALS['__sem_var_store'][$this->InstanceID][$k]??'';}
    protected function SetValue(string $k,mixed $v):void{$GLOBALS['__sem_var_store'][$this->InstanceID][$k]=$v;}
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetBuffer(string $k,string $v):void{$this->buffers[$k]=$v;}
    protected function GetIDForIdent(string $k):int{return crc32($k)%45000+10000;}
    public function set(string $k,mixed $v):void{$this->p[$k]=$v;}
}
function IPS_GetInstanceListByModuleID(string $id):array{return [8000];}
function IPS_InstanceExists(int $id):bool{return $id===8000;}
function IPS_VariableExists(int $id):bool{return in_array($id,[100,101],true);}
function IPS_GetName(int $id):string{return $id===100?'Haus-Gesamtverbrauch':'Wallbox-Istleistung';}
function IPS_GetParent(int $id):int{return 0;}
function AC_GetLoggingStatus(int $arch,int $id):bool{return $arch===8000 && in_array($id,[100,101],true);}
function AC_GetAggregationType(int $arch,int $id):int{return 0;}
function AC_GetAggregationVariables(int $arch,bool $ignored):array{
    return [['VariableID'=>100,'FirstTime'=>$GLOBALS['houseStart'],'LastTime'=>time(),'RecordCount'=>200000],
        ['VariableID'=>101,'FirstTime'=>$GLOBALS['epochInstalled']+100,'LastTime'=>time(),'RecordCount'=>500]];
}
function AC_GetAggregatedValues(int $arch,int $id,int $level,int $start,int $end,int $limit):array{
    $out=[];
    for($t=intdiv($start+3599,3600)*3600; $t<=$end; $t+=3600){
        $after=$t>=$GLOBALS['epochInstalled'];
        if($id===101 && !$after)continue;
        // Missing actual wallbox records for one later day: must NOT be assumed 0.
        $gap = ($t >= $GLOBALS['epochInstalled']+2*86400 && $t<$GLOBALS['epochInstalled']+3*86400);
        if($id===101 && $gap)continue;
        $v = $id===100 ? ($after ? 2400.0 : 1600.0) : 800.0;
        $out[]=['TimeStamp'=>$t,'Avg'=>$v,'Min'=>$v,'Max'=>$v];
    }
    return $out;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer();$m->Create();$m->set('HousePowerVariable',100);
$m->set('WallboxPowerVariable',101);$m->set('HistoryYears',1);$m->set('ChunkDays',31);
$boundary=json_decode($m->GetWallboxBoundary(),true,512,JSON_THROW_ON_ERROR);
assert($boundary['status']==='ok');
assert($boundary['timestamp']===$GLOBALS['epochInstalled']);
$rounds=0;
do {
    $result=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
    assert(!isset($result['reason']),json_encode($result));
    ++$rounds;
    assert($rounds<16,'too many chunks');
} while($result['status']==='partial');
assert($result['status']==='completed');
$model=json_decode($m->GetForecastModel(),true,512,JSON_THROW_ON_ERROR);
assert($model['status']==='ready');
$clean=$model['scopes']['houseWithoutWallbox'];
assert($clean['preInstallationHours']>8000,'all pre-installation house hours must contribute');
assert($clean['measuredWallboxHours']>100,'post-installation hours must contribute');
assert($clean['missingAfterInstallationHours']>=24,'post-installation missing data must be skipped');
assert($clean['pairedHours']===$clean['preInstallationHours']+$clean['measuredWallboxHours']);
foreach($clean['calendar'] as $entry){assert(abs($entry['mean']-1600)<0.001,'clean profile did not preserve base consumption');}
echo "PASS: archive replay: " . $clean['preInstallationHours'] . " old wallbox-free hours + "
    . $clean['measuredWallboxHours'] . " measured new hours, "
    . $clean['missingAfterInstallationHours'] . " missing later hours excluded (".$rounds." chunks)\n";
