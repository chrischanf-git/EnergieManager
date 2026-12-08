<?php
/**
 * Sharded checkpoint: >192K combined packed payload, restart, A/B fallback,
 * interrupted commit and legacy migration. No live Symcon required.
 * Run: php -d zend.assertions=1 -d assert.exception=1 tests/sharded_checkpoint_034.php
 */
declare(strict_types=1);
$GLOBALS['attrs'] = [];
$GLOBALS['vals'] = [];
$GLOBALS['throwOnAttribute'] = '';
$GLOBALS['logging'] = [];
class IPSModuleStrict {
    public int $InstanceID=9501;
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
    protected function RegisterTimer(string $k,int $v,string $code):void{}
    protected function SetTimerInterval(string $k,int $v):void{}
    protected function RegisterVariableString(string $k,string $c,string $p,int $o):void{}
    protected function RegisterVariableInteger(string $k,string $c,mixed $p,int $o):void{}
    protected function RegisterVariableFloat(string $k,string $c,mixed $p,int $o):void{}
    protected function RegisterAttributeString(string $k,string $v):void{$GLOBALS['attrs'][$this->InstanceID][$k]??=$v;}
    protected function ReadAttributeString(string $k):string{return $GLOBALS['attrs'][$this->InstanceID][$k]??'';}
    protected function WriteAttributeString(string $k,string $v):void{
        if($GLOBALS['throwOnAttribute']===$k)throw new RuntimeException('SIMULATED DISK FAILURE');
        if(strlen($v)>65536)throw new RuntimeException('ATTRIBUTE TOO BIG');
        $GLOBALS['attrs'][$this->InstanceID][$k]=$v;
    }
    protected function SetBuffer(string $k,string $v):void{
        // 64K buffer limit, to prove nothing relies on a large SetBuffer.
        $this->buffers[$k]=substr($v,0,65536);
    }
    protected function GetBuffer(string $k):string{return $this->buffers[$k]??'';}
    protected function SetValue(string $k,mixed $v):void{$GLOBALS['vals'][$this->InstanceID][$k]=$v;}
    protected function GetValue(string $k):mixed{return $GLOBALS['vals'][$this->InstanceID][$k]??'';}
    protected function GetIDForIdent(string $k):int{return crc32($k)%45000+10000;}
    public function forceState(array $s):void{$ref=new ReflectionMethod($this,'persistAnalysisState');$ref->invoke($this,$s);}
    public function readState():?array{$ref=new ReflectionMethod($this,'loadAnalysisState');return $ref->invoke($this);}
    public function setProgress(array $s):void{$ref=new ReflectionMethod($this,'writeProgress');$ref->invoke($this,$s);}
}
function IPS_GetInstanceListByModuleID(string $id):array{return [8000];}
function IPS_InstanceExists(int $id):bool{return $id===8000;}
function AC_GetLoggingStatus(int $archive,int $id):bool{return $GLOBALS['logging'][$archive][$id]??false;}
function AC_SetLoggingStatus(int $archive,int $id,bool $on):bool{$GLOBALS['logging'][$archive][$id]=$on;return true;}
function AC_GetLoggedValues(int $archive,int $id,int $start,int $end,int $limit):array{
    return [['TimeStamp'=>1777000010,'Value'=>82]];
}
require __DIR__.'/../EnergyAnalyzer/module.php';
function generateState(int $next,int $chunks):array{
  $start=$next-1500*86400;
  $state=['startTs'=>$start,'nextTs'=>$next,'endTs'=>$next+3600*24*365,
          'chunks'=>$chunks,'fingerprint'=>'abcd1234',
          'samples'=>[],'sourceSamples'=>[],'skipped'=>[],'overlapsDiscarded'=>[],
          'additionalSourceSamples'=>[],'quality'=>['rejectedExamples'=>[]],
          'pairedBins'=>[],'temperatureBins'=>[],'sourceIds'=>[],'bins'=>[]];
  foreach(SEMArchiveShardState::ROLES as $roleIndex=>$role){
    $state['samples'][$role]=10000;
    for($i=0;$i<576;$i++){
      $m=intdiv($i,48)+1;$w=intdiv($i%48,24);$h=$i%24;
      $key=sprintf('%02d|%s|%02d',$m,$w?'weekend':'weekday',$h);
      // Unique strings force a substantial aggregate, mimicking noisy real data.
      $digest=hash('sha256',$role.$i);
      $state['bins'][$role][$key]=['n'=>hexdec(substr($digest,0,2))+10,
        'sum'=>hexdec(substr($digest,2,12))*0.0001,
        'sumSquares'=>hexdec(substr($digest,14,12))*0.0043];
    }
  }
  return $state;
}
$s=generateState(1777000000,70);
$parts=SEMArchiveShardState::split($s);
assert(count($parts)===20);
assert(max(array_map('strlen',$parts))<SEMArchiveShardState::PART_MAX_BYTES);
assert(array_sum(array_map('strlen',$parts))>SEMArchiveStateCodec::MAX_WIRE_BYTES,
  'A >192KB combined state is required to exercise the old limit');
$m=new EnergyAnalyzer();$m->Create();
$m->ApplyChanges();
assert(count($GLOBALS['logging'][8000]??[])===7,'three archive, two thermal and two new cycle progress variables should log');
$m->forceState($s);
$d=json_decode($m->GetArchiveStorageDiagnostics(),true,512,JSON_THROW_ON_ERROR);
assert($d['status']==='ok');
assert($d['storageMode']==='sharded_persistent_attributes');
assert($d['progress']['chunks']===70);
assert($d['checkpointTotalBytes']>SEMArchiveStateCodec::MAX_WIRE_BYTES);
assert($d['archivedProgress']['ArchiveProgressPercent']['archived']===true);
assert($d['archivedProgress']['ArchiveProgressPercent']['lastArchiveEntry']['value']===82);
assert(count($m->readState()['bins']['EcoPower'])===576);
assert(abs($m->readState()['bins']['EcoPower']['12|weekend|23']['sum'] - $s['bins']['EcoPower']['12|weekend|23']['sum']) < 0.0001);
$m->setProgress($s);
assert($GLOBALS['vals'][9501]['ArchiveProgressTs']===$s['nextTs']);
assert($GLOBALS['vals'][9501]['ArchiveProgressPercent']>0);
// Recover across a simulated restart (no PHP buffers at all).
unset($m); $m=new EnergyAnalyzer();$m->Create();
assert($m->readState()['nextTs']===$s['nextTs']);
$s2=$s;$s2['nextTs']+=86400;$s2['chunks']++;
$m->forceState($s2);
assert($m->readState()['nextTs']===$s2['nextTs']);
// Tamper the latest component: verified previous bank must still be readable.
$active=json_decode($GLOBALS['attrs'][9501]['AnalysisShardManifest'],true);
$corruptName='AnalysisShard'.$active['active']['bank'].'_Bin_HousePower';
$good=$GLOBALS['attrs'][9501][$corruptName];
$GLOBALS['attrs'][9501][$corruptName]='BROKEN';
assert($m->readState()['nextTs']===$s['nextTs']);
$GLOBALS['attrs'][9501][$corruptName]=$good;
// Simulate failure during new bank write: committed generation must remain intact.
$nextBank=$active['active']['bank']==='A'?'B':'A';
$GLOBALS['throwOnAttribute']='AnalysisShard'.$nextBank.'_Bin_HousePower';
try{$m->forceState($s2);throw new RuntimeException('expected failure');}
catch(RuntimeException $e){assert(str_contains($e->getMessage(),'SIMULATED'));}
$GLOBALS['throwOnAttribute']='';
assert($m->readState()['nextTs']===$s2['nextTs']);
// Legacy v0.3.3 checkpoint is accepted for migration without resetting.
$GLOBALS['attrs'][9502]=[];
$legacy=new EnergyAnalyzer();$legacy->InstanceID=9502;$legacy->Create();
$small=['fingerprint'=>'old','startTs'=>1000,'nextTs'=>2000,'endTs'=>3000,
  'chunks'=>1,'bins'=>['HousePower'=>['01|weekday|12'=>['n'=>1,'sum'=>1500.0,'sumSquares'=>2250000.0]]]];
$GLOBALS['vals'][9502]['ArchiveCheckpoint']=SEMArchiveStateCodec::encode($small);
assert($legacy->readState()['nextTs']===2000);
$legacy->forceState($small);
assert($legacy->readState()['nextTs']===2000);
$legacy->ResetAnalysis();
assert($GLOBALS['vals'][9502]['ArchiveProgressPercent']===0.0);
assert($legacy->readState()===null);
echo 'PASS: >192KB split stats, A/B atomicity, interrupted write, restart, progress, legacy migration and reset'.PHP_EOL;
