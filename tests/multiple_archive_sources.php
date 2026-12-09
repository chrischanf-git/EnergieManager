<?php
declare(strict_types=1);

// Standalone offline test for concatenated historical variables with overlapping IDs.
// Does not write into a real Symcon installation.
class IPSModuleStrict
{
    public int $InstanceID=9500;
    protected array $p = [], $buffers = [], $values = [];
    public function Create(): void {}
    public function ApplyChanges(): void {}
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
    protected function SetBuffer(string $k, string $v): void { $this->buffers[$k] = $v; }
    protected function GetBuffer(string $k): string { return $this->buffers[$k] ?? ''; }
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
function IPS_VariableExists(int $id): bool { return in_array($id, [101, 102, 201, 202, 999], true); }
function IPS_GetName(int $id): string { return match($id) {101=>'Hausverbrauch Alt',102=>'Hausverbrauch Neu',201=>'Warmwasser Altes System',202=>'Warmwasser Neu',default=>'Test'}; }
function IPS_GetParent(int $id): int { return 0; }

$testStart = intdiv((int)strtotime('-1 years', time()), 3600) * 3600;
$hour = 3600;
$day = 86400;
$window = [
    101 => [$testStart, $testStart + 5 * $day, 900.0],
    102 => [$testStart + 3 * $day, $testStart + 7 * $day, 1300.0],
    201 => [$testStart, $testStart + 3 * $day, 47.0],
    202 => [$testStart + 3 * $day, $testStart + 7 * $day, 480.0]
];
function AC_GetAggregationVariables(int $id, bool $all): array {
    global $window;
    return array_map(static function (int $id) use ($window): array {
        return ['VariableID'=>$id, 'AggregationType'=>0, 'AggregationActive'=>$id===102||$id===202,
            'RecordCount'=>200, 'FirstTime'=>$window[$id][0], 'LastTime'=>$window[$id][1]-3600];
    }, array_keys($window));
}
function AC_GetLoggingStatus(int $archive, int $id): bool { return $id===102||$id===202; }
function AC_GetAggregationType(int $archive, int $id): int { return 0; }
function AC_GetAggregatedValues(int $archive, int $id, int $level, int $start, int $end, int $limit): array {
    global $window, $hour;
    if (!isset($window[$id])) { throw new RuntimeException('Unexpected archive source'); }
    $w=$window[$id];
    $from=max($start, $w[0]);
    $to=min($end+1, $w[1]);
    $from=(int)(ceil($from/$hour)*$hour);
    $result=[];
    for ($ts=$from; $ts<$to; $ts+=$hour) { $result[]=['TimeStamp'=>$ts,'Avg'=>$w[2]]; }
    return $result;
}
require __DIR__ . '/../EnergyAnalyzer/module.php';

$m = new EnergyAnalyzer();
$m->Create();
$m->set('HistoryYears', 1);
$m->set('ChunkDays', 7);
$m->set('HousePowerVariable', 102); // Current preferred ID
$m->set('HotWaterCVariable', 202); // Raw value 480 with factor 0.1
$m->set('HotWaterCScale', 0.1);
$m->set('AdditionalArchivedSources', json_encode([
    ['role'=>'HousePower','variableId'=>101,'scale'=>1.0,'priority'=>50,'fromDate'=>'','toDate'=>''],
    ['role'=>'HotWaterC','variableId'=>201,'scale'=>1.0,'priority'=>50,'fromDate'=>'','toDate'=>'']
]));
$form = json_decode($m->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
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

assert(count(array_filter($flatNames, static fn($name) => $name==='AdditionalArchivedSources'))===1);
$check = json_decode($m->CheckSources(), true, 512, JSON_THROW_ON_ERROR);
assert($check['sources']['HousePower']['sourceCount']===2);
assert($check['sources']['HousePower']['usable']===true);
assert($check['sources']['HotWaterC']['sourceCount']===2);
$first = json_decode($m->ProcessNext(), true, 512, JSON_THROW_ON_ERROR);
assert($first['status']==='partial');
assert($first['samples']['HousePower']===168); // Not 216 (overlap 48 h)
assert($first['sourceSamples']['HousePower']['101']===72);
assert($first['sourceSamples']['HousePower']['102']===96);
assert($first['overlapsDiscarded']['HousePower']===48);
assert($first['additionalSourceSamples']['HousePower']===72);
assert($first['samples']['HotWaterC']===168);
$profile = json_decode($m->GetProfile(),true,512,JSON_THROW_ON_ERROR);
$sum=0; $weighted=0.0;
foreach ($profile['bins']['HotWaterC'] as $entry) { $sum += $entry['samples']; $weighted += $entry['samples'] * $entry['mean']; }
assert($sum===168);
assert(abs($weighted / $sum - (47*72+48*96)/168) < 0.05);
// Configuration changes require reset rather than mixing incompatible models.
$m->set('AdditionalArchivedSources', json_encode([
    ['role'=>'HousePower','variableId'=>101,'scale'=>1.0,'priority'=>150,'fromDate'=>'','toDate'=>''],
    ['role'=>'HotWaterC','variableId'=>201,'scale'=>1.0,'priority'=>50,'fromDate'=>'','toDate'=>'']
]));
$changed = json_decode($m->ProcessNext(), true);
assert($changed['reason']==='configuration_changed_reset_required');
$m->ResetAnalysis();
$second=json_decode($m->ProcessNext(),true);
assert($second['samples']['HousePower']===168);
assert($second['sourceSamples']['HousePower']['101']===120); // Higher priority old ID wins overlaps
assert($second['sourceSamples']['HousePower']['102']===48);
// Date limits exclude an old source from hours after the configured end date.
$endOld = date('Y-m-d', $testStart + $day);
$m->set('AdditionalArchivedSources', json_encode([
    ['role'=>'HousePower','variableId'=>101,'scale'=>1.0,'priority'=>50,'fromDate'=>'','toDate'=>$endOld]
]));
$m->ResetAnalysis();
$limited = json_decode($m->ProcessNext(), true);
assert($limited['samples']['HousePower'] > 96 && $limited['samples']['HousePower'] < 168);
// An additional archived source works even if no preferred/current source is selected.
$m->set('HousePowerVariable', 0);
$m->set('AdditionalArchivedSources', json_encode([
    ['role'=>'HousePower','variableId'=>101,'scale'=>1.0,'priority'=>50,'fromDate'=>'','toDate'=>'']
]));
$m->ResetAnalysis();
$extraOnly = json_decode($m->ProcessNext(), true);
assert($extraOnly['samples']['HousePower']===120);
$m->set('HousePowerVariable', 102);
// Duplicate role/ID is rejected, not counted twice.
$m->set('AdditionalArchivedSources', json_encode([['role'=>'HousePower','variableId'=>102,'scale'=>1,'priority'=>50]]));
$duplicate=json_decode($m->ProcessNext(),true);
assert($duplicate['reason']==='invalid_source_configuration');
// Date is checked before any read.
$m->set('AdditionalArchivedSources', json_encode([['role'=>'HousePower','variableId'=>101,'scale'=>1,'priority'=>50,'fromDate'=>'2026-02-31']]));
$invalid=json_decode($m->ProcessNext(),true);
assert($invalid['reason']==='invalid_source_configuration');
// Legacy configuration works with an empty list and keeps the existing property.
$m->set('AdditionalArchivedSources', '[]');
$m->ResetAnalysis();
$legacy=json_decode($m->ProcessNext(),true);
assert($legacy['samples']['HousePower']===96);
echo "PASS: joined history, overlap priority, per-ID scaling, extra source metrics, reset, invalid config, backwards compatibility\n";
