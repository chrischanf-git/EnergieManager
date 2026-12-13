<?php

declare(strict_types=1);

/**
 * v0.3.20: Heating-hour context extends from the saved 100% checkpoint,
 * preserves 17k historical statistics, waits for BOTH real data sources,
 * and recovers after a simulated Symcon restart. No previous hours are read.
 */
$GLOBALS['attrs050'] = [];
$GLOBALS['vals050'] = [];
$GLOBALS['timers050'] = [];
$GLOBALS['intervals050'] = [];
$GLOBALS['aggregatedQueries050'] = [];
$GLOBALS['firstTs050'] = intdiv(time() - 3 * 365 * 86400, 3600) * 3600;
$GLOBALS['latestHouse050'] = time() - 300;
$GLOBALS['latestOutside050'] = time() - 300;

class IPSModuleStrict
{
    public int $InstanceID = 55050;
    protected array $p = [], $buffers = [];
    public function Create(): void {}
    public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $n, int $v): void { $this->p[$n] = $v; }
    protected function RegisterPropertyBoolean(string $n, bool $v): void { $this->p[$n] = $v; }
    protected function RegisterPropertyFloat(string $n, float $v): void { $this->p[$n] = $v; }
    protected function RegisterPropertyString(string $n, string $v): void { $this->p[$n] = $v; }
    protected function ReadPropertyInteger(string $n): int { return $this->p[$n]; }
    protected function ReadPropertyBoolean(string $n): bool { return $this->p[$n]; }
    protected function ReadPropertyFloat(string $n): float { return $this->p[$n]; }
    protected function ReadPropertyString(string $n): string { return $this->p[$n]; }
    protected function RegisterTimer(string $n, int $v, string $code): void { $GLOBALS['timers050'][$n] = $code; }
    protected function SetTimerInterval(string $n, int $v): void { $GLOBALS['intervals050'][$n] = $v; }
    protected function RegisterVariableString(string $n, string $caption, string $profile, int $pos): void {}
    protected function RegisterVariableInteger(string $n, string $caption, mixed $profile = [], int $pos = 0): void {}
    protected function RegisterVariableFloat(string $n, string $caption, mixed $profile = [], int $pos = 0): void {}
    protected function RegisterAttributeString(string $n, string $v): void { $GLOBALS['attrs050'][$this->InstanceID][$n] ??= $v; }
    protected function ReadAttributeString(string $n): string { return $GLOBALS['attrs050'][$this->InstanceID][$n] ?? ''; }
    protected function WriteAttributeString(string $n, string $v): void { $GLOBALS['attrs050'][$this->InstanceID][$n] = $v; }
    protected function SetValue(string $n, mixed $v): void { $GLOBALS['vals050'][$this->InstanceID][$n] = $v; }
    protected function GetValue(string $n): mixed { return $GLOBALS['vals050'][$this->InstanceID][$n] ?? ''; }
    protected function SetBuffer(string $n, string $v): void { $this->buffers[$n] = $v; }
    protected function GetBuffer(string $n): string { return $this->buffers[$n] ?? ''; }
    protected function GetIDForIdent(string $n): int { return crc32($n) % 40000 + 10000; }
    public function set(string $n, mixed $v): void { $this->p[$n] = $v; }
    public function readThermal(): ?array { return (new ReflectionMethod($this, 'readSmallCheckpoint'))->invoke($this, 'ThermalCheckpoint'); }
    public function writeThermal(array $state): void { (new ReflectionMethod($this, 'writeSmallCheckpoint'))->invoke($this, 'ThermalCheckpoint', $state); }
}
function IPS_GetInstanceListByModuleID(string $id): array { return [19104]; }
function IPS_InstanceExists(int $id): bool { return $id === 19104; }
function IPS_VariableExists(int $id): bool { return in_array($id, [101,102,103,104,105,106,107,108], true); }
function IPS_GetName(int $id): string { return 'Source_' . $id; }
function IPS_GetParent(int $id): int { return 0; }
function AC_GetAggregationVariables(int $archive, bool $all): array {
    $arr = [];
    foreach ([101,102,103,104,105,106,107,108] as $id) {
        $latest = $id === 102 ? $GLOBALS['latestOutside050'] : $GLOBALS['latestHouse050'];
        $arr[] = ['VariableID'=>$id, 'FirstTime'=>$GLOBALS['firstTs050'],
            'LastTime'=>$latest, 'RecordCount'=>200000, 'AggregationType'=>0];
    }
    return $arr;
}
function AC_GetLoggingStatus(int $archive, int $id): bool { return true; }
function AC_GetAggregationType(int $archive, int $id): int { return 0; }
function AC_GetAggregatedValues(int $archive, int $id, int $level, int $from, int $to, int $limit): array {
    $GLOBALS['aggregatedQueries050'][] = [$id, $from, $to];
    $out=[];
    $last = $id === 102 ? $GLOBALS['latestOutside050'] : $GLOBALS['latestHouse050'];
    for ($ts=intdiv($from+3599,3600)*3600; $ts <= $to; $ts += 3600) {
        if ($ts > $last) { continue; }
        $value = match ($id) {
            101=>2000.0, 102=>2.0, 103=>0.0, 104=>36.0,
            105=>31.0, 106=>47.0, 107=>0.0, 108=>0.0,
            default=>0.0
        };
        $out[] = ['TimeStamp'=>$ts,'Avg'=>$value,'Min'=>$value,'Max'=>$value,'Duration'=>3600];
    }
    return $out;
}
require __DIR__.'/../EnergyAnalyzer/module.php';
function configured050(): EnergyAnalyzer {
    $m = new EnergyAnalyzer(); $m->Create();
    $m->set('ArchiveInstance', 19104);
    $m->set('ThermalChunkDays', 1);
    foreach (['HousePower'=>101,'OutsideC'=>102,'WallboxPower'=>103,
        'FlowC'=>104,'ReturnC'=>105,'HotWaterC'=>106,'WasherPower'=>107,'DryerPower'=>108] as $role=>$id) {
        $m->set($role.'Variable', $id);
        $m->set($role.'Scale', 1.0);
    }
    return $m;
}
$m = configured050(); $m->ApplyChanges();
assert(($GLOBALS['intervals050']['ContinueThermalLearning'] ?? 0) === 120*60000);
assert(str_contains($GLOBALS['timers050']['ContinueThermalLearning'] ?? '', 'SEA_RefreshThermalLearning'));
$form=json_decode($m->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
assert(is_array($form));
assert(str_contains($m->GetConfigurationForm(), 'ContinuousThermalLearning'));
assert(str_contains(file_get_contents(__DIR__.'/../libs/dashboard.html'), 'thermal.continuousLearning'));
$blank=json_decode($m->RefreshThermalLearning(),true,512,JSON_THROW_ON_ERROR);
assert($blank['status']==='not_started');
assert(count($GLOBALS['aggregatedQueries050'])===0);

// First analysis starts only on user command, and an unfinished initial scan
// is not silently continued by the newly enabled timer.
$first=json_decode($m->ProcessThermalNext(),true,512,JSON_THROW_ON_ERROR);
assert($first['status']==='partial' && $first['chunks']===1);
$countAfterFirst=count($GLOBALS['aggregatedQueries050']);
$pending=json_decode($m->RefreshThermalLearning(),true,512,JSON_THROW_ON_ERROR);
assert($pending['status']==='initial_analysis_pending');
assert(count($GLOBALS['aggregatedQueries050'])===$countAfterFirst);

// A v0.3.19 completed checkpoint from six days ago: retain older statistics.
$state=$m->readThermal();
$fullHour=intdiv(time(),3600)*3600;
$last=$fullHour-6*86400;
$state['startTs']=$last-17309*3600;
$state['nextTs']=$last;
$state['endTs']=$last;
$state['chunks']=53;
$state['pairedHouseOutsideHours']=17293;
$state['normalizedHouseHours']=17250;
$state['heatingSignalHours']=2316;
$state['dhwRiseHours']=2020;
$state['outsideBands']['0']=['n'=>1000,'sum'=>1300000,'sumSq'=>1700000000];
$m->writeThermal($state);
$before=$m->readThermal();
assert($before['pairedHouseOutsideHours']===17293);
$GLOBALS['aggregatedQueries050']=[];

$updated=json_decode($m->RefreshThermalLearning(),true,512,JSON_THROW_ON_ERROR);
assert($updated['status']==='completed', json_encode($updated));
$after=$m->readThermal();
assert($after['startTs']===$before['startTs']);
assert($after['nextTs']===$last+86400);
assert($after['endTs']===$after['nextTs']);
assert($after['chunks']===54);
assert($after['pairedHouseOutsideHours']===17293+24);
assert($after['heatingSignalHours'] > 2316);
assert($after['dhwRiseHours'] >= 2020);
assert($after['outsideBands']['0']['n']>=1024);
assert($GLOBALS['vals050'][55050]['ThermalProgressPercent']===100.0);
assert($GLOBALS['vals050'][55050]['ThermalLastCheckTs']>0);
assert(count($GLOBALS['aggregatedQueries050'])>0);
foreach ($GLOBALS['aggregatedQueries050'] as [$id,$from,$to]) {
    assert($from >= $last, "Old historical hours queried anew");
    assert($to <= $last+86400);
}
assert($GLOBALS['attrs050'][55050]['ThermalCheckpointCurrent']!=='');
assert($GLOBALS['attrs050'][55050]['ThermalCheckpointBackup']!=='');

// A second 24-hour append after a simulated process restart.
$m2=configured050();
assert($m2->readThermal()['nextTs']===$after['nextTs']);
$next=json_decode($m2->RefreshThermalLearning(),true,512,JSON_THROW_ON_ERROR);
assert($next['status']==='completed');
assert($m2->readThermal()['nextTs']===$after['nextTs']+86400);
$status=json_decode($m2->GetThermalLearningRefreshStatus(),true,512,JSON_THROW_ON_ERROR);
assert($status['enabled']===true);
assert($status['processedUntil']===$after['nextTs']+86400);
assert($status['lastCheckTs']>0);

// If the temperature sensor/archive stalls, do not advance with fake zeroes.
$GLOBALS['latestOutside050']=$m2->readThermal()['nextTs']-1;
$beforeStall=$m2->readThermal();
$queriesBeforeStall=count($GLOBALS['aggregatedQueries050']);
$waiting=json_decode($m2->RefreshThermalLearning(),true,512,JSON_THROW_ON_ERROR);
assert($waiting['status']==='waiting_for_thermal_archive', json_encode($waiting));
assert($m2->readThermal()['nextTs']===$beforeStall['nextTs']);
assert(count($GLOBALS['aggregatedQueries050'])===$queriesBeforeStall);

// Explicit disable affects the new recurring timer, not the manual button.
$m2->set('ContinuousThermalLearning',false);
$m2->ApplyChanges();
assert($GLOBALS['intervals050']['ContinueThermalLearning']===0);
// Fingerprint guards still reject changing the historical sensor scale.
$m2->set('FlowCScale', 0.1);
$configMismatch=json_decode($m2->ProcessThermalNext(),true,512,JSON_THROW_ON_ERROR);
assert($configMismatch['reason']==='thermal_configuration_changed_reset_required');

echo "PASS: v0.3.20 continuous thermal model: no auto initial scan, 24h append, persistent checkpoints, source stall and UI\n";
