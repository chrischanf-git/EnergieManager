<?php
/**
 * Continuous training: previously completed archives can be appended without
 * resetting any past statistics; no duplicate hours, no empty-date progress,
 * no full multi-year auto-scan. Bounded and restart-safe.
 */
declare(strict_types=1);

require_once __DIR__.'/../libs/RollingLearning.php';
$now = 1800000000;
$hour = intdiv($now, 3600) * 3600;
assert(SEMRollingLearning::safeEnd($now, 120) === intdiv($now-7200,3600)*3600);
assert(SEMRollingLearning::nextTarget($hour-5*86400, $now, 120, 24, $now) === $hour-4*86400);
assert(SEMRollingLearning::nextTarget($hour-5*86400, $now, 120, 72, $now) === $hour-2*86400);
assert(SEMRollingLearning::nextTarget($hour-5*86400, $now, 120, 72, $hour-4*86400+60) === $hour-4*86400);
assert(SEMRollingLearning::nextTarget($hour-5*86400, $now, 120, 24, $hour-6*86400) === null);
assert(SEMRollingLearning::nextTarget($hour-3600, $now, 120, 24, $now) === null);

// Contract: after completed historical run, a new full-hour target must be
// incorporated into the EXACT same A/B checkpoint with preserved bin counters.
$GLOBALS['attrs049']=[];
$GLOBALS['vals049']=[];
$GLOBALS['latestHouseTs049']=time();
$GLOBALS['archiveCalls049']=0;
class IPSModuleStrict {
    public int $InstanceID=9509;
    protected array $p=[],$buffers=[];
    public function Create(): void {} public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $k,int $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyBoolean(string $k,bool $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyFloat(string $k,float $v):void{$this->p[$k]=$v;}
    protected function RegisterPropertyString(string $k,string $v):void{$this->p[$k]=$v;}
    protected function ReadPropertyInteger(string $k):int{return $this->p[$k];}
    protected function ReadPropertyBoolean(string $k):bool{return $this->p[$k];}
    protected function ReadPropertyFloat(string $k):float{return $this->p[$k];}
    protected function ReadPropertyString(string $k):string{return $this->p[$k];}
    protected function RegisterTimer(string $k,int $v,string $code):void{$GLOBALS['timers049'][$k]=$code;}
    protected function SetTimerInterval(string $k,int $v):void{$GLOBALS['intervals049'][$k]=$v;}
    protected function RegisterVariableString(string $k,string $c,string $p,int $o):void{}
    protected function RegisterVariableInteger(string $k,string $c,mixed $p,int $o):void{}
    protected function RegisterVariableFloat(string $k,string $c,mixed $p,int $o):void{}
    protected function RegisterAttributeString(string $k,string $v):void{$GLOBALS['attrs049'][$this->InstanceID][$k]??=$v;}
    protected function ReadAttributeString(string $k):string{return $GLOBALS['attrs049'][$this->InstanceID][$k]??'';}
    protected function WriteAttributeString(string $k,string $v):void{$GLOBALS['attrs049'][$this->InstanceID][$k]=$v;}
    protected function SetValue(string $k,mixed $v):void{$GLOBALS['vals049'][$this->InstanceID][$k]=$v;}
    protected function GetValue(string $k):mixed{return $GLOBALS['vals049'][$this->InstanceID][$k]??'';}
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetBuffer(string $k,string $v):void{$this->buffers[$k]=$v;}
    protected function GetIDForIdent(string $k):int{return crc32($k)%45000+10000;}
    public function set(string $k,mixed $v):void{$this->p[$k]=$v;}
    public function forceState(array $s):void{$method=new ReflectionMethod($this,'persistAnalysisState');$method->invoke($this,$s);}
    public function readState():?array{$method=new ReflectionMethod($this,'loadAnalysisState');return $method->invoke($this);}
}
function IPS_GetInstanceListByModuleID(string $id):array{return [8000];}
function IPS_GetName(int $id):string{return 'Haus';}
function IPS_GetParent(int $id):int{return 0;}
function IPS_InstanceExists(int $id):bool{return $id===8000;}
function IPS_VariableExists(int $id):bool{return $id===100;}
function AC_GetLoggingStatus(int $archive,int $id):bool{return true;}
function AC_GetAggregationType(int $archive,int $id):int{return 0;}
function AC_GetAggregationVariables(int $archive,bool $includeDisabled):array {
    return [['VariableID'=>100,'FirstTime'=>time()-4*365*86400,
        'LastTime'=>$GLOBALS['latestHouseTs049'],'RecordCount'=>20000,'AggregationActive'=>true]];
}
function AC_GetLoggedValues(int $archive,int $id,int $start,int $end,int $limit):array {
    return [['TimeStamp'=>$GLOBALS['latestHouseTs049'],'Value'=>1550.0]];
}
function AC_GetAggregatedValues(int $archive,int $id,int $level,int $start,int $end,int $limit):array {
    ++$GLOBALS['archiveCalls049'];
    $arr=[];
    for ($ts=intdiv($start,3600)*3600;$ts<=$end;$ts+=3600) {
        $arr[]=['TimeStamp'=>$ts,'Avg'=>1550.0];
    }
    return $arr;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer();$m->Create();$m->set('HousePowerVariable',100);
$m->set('HistoryYears',1);$m->set('ChunkDays',7);$m->ApplyChanges();
assert($GLOBALS['intervals049']['ContinueLearning']===120*60000);
assert(str_contains($GLOBALS['timers049']['ContinueLearning'],'SEA_RefreshLearning'));
assert($m->readState()===null);
// This new timer must NOT begin scanning years of old data on an empty instance.
$startEmpty=json_decode($m->RefreshLearning(),true,512,JSON_THROW_ON_ERROR);
assert($startEmpty['status']==='not_started');
assert($GLOBALS['archiveCalls049']===0);

// Initial manual archive scan seeds source fingerprint, then mimic a completed
// previous checkpoint from six days ago with 17,309 trained hours.
$first=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
assert($first['status']==='partial');
$state=$m->readState();
$fullHour=intdiv(time(),3600)*3600;
$last=$fullHour-6*86400;
$state['startTs']=$last-365*86400;
$state['nextTs']=$last;
$state['endTs']=$last;
$state['samples']['HousePower']=17309;
$state['bins']['HousePower']['12|weekday|12']=['n'=>100,'sum'=>100*1500.0,'sumSquares'=>100*1500.0*1500.0];
$m->forceState($state);
$pre=$m->readState();
assert($pre['nextTs']===$last);
$prevChunks=$pre['chunks'];
$beforeStat=$pre['bins']['HousePower']['12|weekday|12'];

// A single automatic timer invocation appends at most 24 hours, no restart.
$updated=json_decode($m->RefreshLearning(),true,512,JSON_THROW_ON_ERROR);
assert($updated['status']==='completed',$updated['status'] ?? '?');
$post=$m->readState();
assert($post['startTs']===$pre['startTs']);
assert($post['nextTs']===$last+86400);
assert($post['endTs']===$post['nextTs']);
assert($post['chunks']===$prevChunks+1);
assert($post['samples']['HousePower']>17309);
assert($post['bins']['HousePower']['12|weekday|12']['n'] >= $beforeStat['n']);
assert($GLOBALS['vals049'][9509]['ArchiveProgressPercent']===100.0);
assert($GLOBALS['vals049'][9509]['LearningLastCheckTs']>0);

// A restart: no in-memory state, attributes persist and the next day appends.
$m2=new EnergyAnalyzer();$m2->Create();$m2->set('HousePowerVariable',100);
$m2->set('HistoryYears',1);$m2->set('ChunkDays',7);
assert($m2->readState()['nextTs']===$post['nextTs']);
$again=json_decode($m2->RefreshLearning(),true,512,JSON_THROW_ON_ERROR);
assert($again['status']==='completed');
assert($m2->readState()['nextTs']===$post['nextTs']+86400);

// The archive stops producing measurements: do not advance to future emptiness.
$GLOBALS['latestHouseTs049']=$m2->readState()['nextTs']-1;
$beforeStop=$m2->readState();
$stale=json_decode($m2->RefreshLearning(),true,512,JSON_THROW_ON_ERROR);
assert($stale['status']==='waiting_for_house_archive');
assert($m2->readState()['nextTs']===$beforeStop['nextTs']);
// Fingerprint guards still work; no silent mixing if source configuration changes.
$m2->set('HousePowerScale',2.0);
$bad=json_decode($m2->RefreshLearning(),true,512,JSON_THROW_ON_ERROR);
assert($bad['reason']==='configuration_changed_reset_required');

echo "PASS: v0.3.19 completed -> incremental 24h append; progress, archive cap, persistence, no-reset and timer\n";
