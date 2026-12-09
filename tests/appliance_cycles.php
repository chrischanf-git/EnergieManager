<?php

declare(strict_types=1);

// Standalone tests: synthetic appliance readings. No actual Symcon or hardware required.
require __DIR__ . '/../EnergyAnalyzer/libs/ApplianceCycles.php';

$cfg = ['startW' => 25, 'startHoldMinutes' => 3, 'stopIdleMinutes' => 20,
    'minCycleMinutes' => 15, 'minCycleEnergyWh' => 50,
    'maxCycleMinutes' => 480, 'absoluteMaxW' => 5000.0];
$det = SEMApplianceCycles::emptyDetector();
$stats = SEMApplianceCycles::emptyStatistics();
$cycle = null;
$zero = 1796000400;
for ($m = 0; $m < 75; $m++) {
    $w = ($m >= 5 && $m < 55) ? 120.0 : 0.0;
    $candidate = SEMApplianceCycles::advance($det, $w, $zero + $m * 60, $cfg, $stats);
    if ($candidate !== null) { $cycle = $candidate; }
}
assert($cycle !== null);
assert($cycle['durationMinutes'] === 50);
assert(abs($cycle['energyWh'] - 100.0) < .001);
assert($stats['cycles'] === 1);
assert(SEMApplianceCycles::report($stats)['meanEnergyKWh'] === 0.1);
assert(count(SEMApplianceCycles::report($stats)['averagePowerShape15mW']) === 4);

// Extreme raw spike / unsampled gap are not cycles and do not forge stops.
$det = SEMApplianceCycles::emptyDetector(); $stats = SEMApplianceCycles::emptyStatistics();
for ($m = 0; $m < 70; $m++) {
    $w = ($m === 12 ? 999999.0 : ($m >= 10 && $m < 20 ? 800.0 : 0.0));
    SEMApplianceCycles::advance($det, $w, $zero + $m * 60, $cfg, $stats);
}
assert($stats['cycles'] === 0);
assert($stats['missingMinutes'] >= 1);

class IPSModuleStrict
{
    public int $InstanceID=9500;
    protected array $p = [], $buffers = [], $values = [];
    public function Create(): void {} public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $k, int $v): void { $this->p[$k] = $v; }
    protected function RegisterPropertyBoolean(string $k, bool $v): void { $this->p[$k] = $v; }
    protected function RegisterPropertyFloat(string $k, float $v): void { $this->p[$k] = $v; }
    protected function RegisterPropertyString(string $k, string $v): void { $this->p[$k] = $v; }
    protected function ReadPropertyInteger(string $k): int { return $this->p[$k]; }
    protected function ReadPropertyBoolean(string $k): bool { return $this->p[$k]; }
    protected function ReadPropertyFloat(string $k): float { return $this->p[$k]; }
    protected function ReadPropertyString(string $k): string { return $this->p[$k]; }
    protected function RegisterTimer(string $k, int $v, string $script): void {}
    protected function SetTimerInterval(string $k, int $v): void {}
    protected function RegisterVariableString(string $k, string $label, string $profile, int $pos): void {}
    protected function SetValue(string $k, mixed $v): void { $this->values[$k] = $v; }
    protected function GetBuffer(string $k): string { return $this->buffers[$k] ?? ''; }
    protected function SetBuffer(string $k, string $v): void { $this->buffers[$k] = $v; }
    public function set(string $k, mixed $v): void { $this->p[$k] = $v; }

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetValue(string $ident): mixed {return $GLOBALS['__sem_var_store'][$this->InstanceID][$ident] ?? '';}
    protected function GetIDForIdent(string $ident): int {return crc32($ident) % 45000 + 10000;}
}
function IPS_GetInstanceListByModuleID(string $id): array { return [19104]; }
function IPS_InstanceExists(int $id): bool { return $id === 19104; }
function IPS_VariableExists(int $id): bool { return in_array($id, [101, 102, 201, 202, 303], true); }
function IPS_GetName(int $id): string { return 'Source #' . $id; }
function IPS_GetParent(int $id): int { return 0; }

$start = intdiv(time() - 3 * 86400, 3600) * 3600;
$GLOBALS['mockData'] = [101 => [], 102 => [], 201 => [], 202 => [], 303 => []];
// 3-day history with a washer source replacement; old and new overlap in second day.
for ($n = 0; $n < 3 * 24 * 60; $n++) {
    $ts = $start + $n * 60;
    $day = intdiv($n, 1440);
    $minute = $n % 1440;
    if ($day <= 1) {
        $w = ($day === 0 && $minute >= 150 && $minute < 250) ? 500 : 0;
        $GLOBALS['mockData'][101][] = ['TimeStamp' => $ts, 'Value' => $w];
    }
    if ($day >= 1) {
        $w = ($day === 1 && $minute >= 330 && $minute < 440) ? 350 : 0;
        $GLOBALS['mockData'][102][] = ['TimeStamp' => $ts, 'Value' => $w];
    }
    $dryer = ($n >= 2 * 1440 - 20 && $n < 2 * 1440 + 80) ? 440 : 0;
    $GLOBALS['mockData'][201][] = ['TimeStamp' => $ts, 'Value' => $dryer];
    $GLOBALS['mockData'][202][] = ['TimeStamp' => $ts, 'Value' => 0];
    $GLOBALS['mockData'][303][] = ['TimeStamp' => $ts, 'Value' => 1100];
}
function AC_GetAggregationVariables(int $id, bool $all): array {
    $rows = [];
    foreach ($GLOBALS['mockData'] as $id => $r) {
        $rows[] = ['VariableID'=>$id, 'AggregationType'=>0, 'AggregationActive'=>true,
            'RecordCount'=>count($r), 'FirstTime'=>$r[0]['TimeStamp'], 'LastTime'=>$r[count($r)-1]['TimeStamp']];
    }
    return $rows;
}
function AC_GetLoggingStatus(int $archive, int $id): bool { return true; }
function AC_GetAggregationType(int $archive, int $id): int { return 0; }
function AC_GetLoggedValues(int $archive, int $id, int $start, int $end, int $limit): array {
    $rows = array_values(array_filter($GLOBALS['mockData'][$id], static fn($r): bool => $r['TimeStamp'] >= $start && $r['TimeStamp'] <= $end));
    usort($rows, static fn($a, $b): int => $b['TimeStamp'] <=> $a['TimeStamp']);
    if ($limit > 0) { $rows = array_slice($rows, 0, $limit); }
    return array_slice($rows, 0, 10000);
}
function AC_GetAggregatedValues(int $archive, int $id, int $level, int $from, int $to, int $limit): array {
    $rows=[];
    for ($ts=intdiv($from+3599,3600)*3600; $ts <= $to; $ts+=3600) {
        $rows[]=['TimeStamp'=>$ts,'Avg'=> $id===303 ? 1100 : 250.0,'Min'=>0.0,'Max'=>1200.0,'Duration'=>3600];
    }
    return $rows;
}
require __DIR__ . '/../EnergyAnalyzer/module.php';
$m=new EnergyAnalyzer(); $m->Create();
$m->set('HistoryYears',1);
$m->set('WasherPowerVariable',102);
$m->set('DryerPowerVariable',201);
$m->set('GridPowerVariable',303);
$m->set('WasherStartW',25); $m->set('DryerStartW',25);
$m->set('AdditionalArchivedSources', json_encode([['role'=>'WasherPower', 'variableId'=>101, 'scale'=>1.0, 'priority'=>50]]));
$check = json_decode($m->CheckSources(), true);
assert($check['sources']['WasherPower']['sourceCount']===2);
assert($check['sources']['GridPower']['usable']===true);
$form=json_decode($m->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
$flatNames=[];
$collectFormNames = static function (array $nodes) use (&$collectFormNames, &$flatNames): void {
    foreach ($nodes as $node) {
        if (isset($node['name']) && in_array($node['type'] ?? '',
            ['SelectVariable','SelectInstance','NumberSpinner','CheckBox','ValidationTextBox','List','Select'], true)) {
            $flatNames[] = $node['name'];
        }
        if (isset($node['items']) && is_array($node['items'])) {
            $collectFormNames($node['items']);
        }
    }
};
$collectFormNames($form['elements']);

foreach (['GridPowerVariable', 'WasherPowerVariable', 'DryerPowerVariable', 'WasherStartW', 'DryerStartW'] as $key) {
    assert(count(array_filter($flatNames, static fn($name): bool=>$name===$key))===1);
}
$agg=[];
for ($i=0; $i < 35; $i++) {
    $agg=json_decode($m->ProcessNext(), true);
    if (($agg['samples']['GridPower'] ?? 0) > 0) { break; }
}
assert(($agg['samples']['GridPower'] ?? 0) > 0, json_encode($agg));
assert(($agg['samples']['WasherPower'] ?? 0) > 0);

// Includes one cross-boundary dryer cycle and washer cycles in two source generations.
$iterations=0;
do {
    $result=json_decode($m->ProcessApplianceNext(), true, 512, JSON_THROW_ON_ERROR);
    assert(in_array($result['status'], ['partial', 'completed'], true), json_encode($result));
    $iterations++;
} while ($result['status']==='partial' && $iterations < 6);
assert($result['status']==='completed');
$profile=json_decode($m->GetApplianceProfile(), true, 512, JSON_THROW_ON_ERROR);
assert($profile['washer']['cycles']===2, json_encode($profile['washer']));
assert($profile['dryer']['cycles']===1, json_encode($profile['dryer']));
assert($profile['washer']['meanEnergyKWh'] > 0.5);
assert($profile['dryer']['meanEnergyKWh'] > 0.5);
assert($profile['washer']['maxEnergyKWh'] > 0.6);
assert(!empty($profile['washer']['startHourBins']));
assert(strlen($GLOBALS['__sem_attributes'][9500]['ApplianceCheckpointCurrent'] ?? '') > 0);
// Re-created module instance has no runtime buffers but must still expose the
// completed cycles through persistent Symcon attributes (no reread necessary).
$afterRestart=new EnergyAnalyzer(); $afterRestart->Create();
$persisted=json_decode($afterRestart->GetApplianceProfile(), true, 512, JSON_THROW_ON_ERROR);
assert($persisted['washer']['cycles']===2 && $persisted['dryer']['cycles']===1);
// A changed threshold must block resume without erasing anything.
$m->set('WasherStartW', 40);
$guard=json_decode($m->ProcessApplianceNext(), true);
assert($guard['reason']==='appliance_configuration_changed_reset_required');
$reset=json_decode($m->ResetApplianceAnalysis(), true);
assert($reset['status']==='reset');
$after=json_decode($m->ProcessApplianceNext(), true);
assert($after['status']==='partial');
// If raw safety budget is hit, the cursor must not move.
$m->set('ApplianceRawCapPerStep',100);
$m->ResetApplianceAnalysis();
$cap=json_decode($m->ProcessApplianceNext(), true);
assert($cap['reason']==='appliance_archive_read_failed');
assert(json_decode($m->GetApplianceProfile(),true)['status']==='not_started');
print("PASS: GridPower and total HousePower roles, washer/dryer raw cycle detection, historical-ID priority, cross-day cycle, cap and reset guard\n");
