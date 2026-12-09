<?php

declare(strict_types=1);

// Standalone Symcon mock: tests the filtered hourly analysis end to end.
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
function IPS_VariableExists(int $id): bool { return in_array($id, [301, 302, 401, 501], true); }
function IPS_GetName(int $id): string { return 'Variable ' . $id; }
function IPS_GetParent(int $id): int { return 0; }

$testStart = intdiv((int)strtotime('-1 years', time()), 3600) * 3600;
$hour0 = $testStart + 10 * 3600;
$badHouseMinMax = $hour0 + 26 * 3600;
$badHouseAll = $hour0 + 27 * 3600;
$goodHousePeak = $hour0 + 51 * 3600;
$badHotWater = $hour0 + 29 * 3600;
$badOutside = $hour0 + 30 * 3600;
$GLOBALS['archivedIds'] = [301, 302, 401, 501];
function AC_GetAggregationVariables(int $id, bool $all): array {
    global $testStart;
    return array_map(static fn(int $id): array => [
        'VariableID' => $id, 'AggregationType' => 0, 'AggregationActive' => true,
        'RecordCount' => 2000, 'FirstTime' => $testStart, 'LastTime' => $testStart + 6 * 86400
    ], $GLOBALS['archivedIds']);
}
function AC_GetLoggingStatus(int $archive, int $id): bool { return true; }
function AC_GetAggregationType(int $archive, int $id): int { return 0; }
function AC_GetAggregatedValues(int $archive, int $id, int $level, int $start, int $end, int $limit): array {
    global $testStart, $badHouseMinMax, $badHouseAll, $goodHousePeak, $badHotWater, $badOutside;
    $from = max($testStart, (int)ceil($start / 3600) * 3600);
    $until = min($testStart + 7 * 86400, $end + 1);
    $out = [];
    for ($ts = $from; $ts < $until; $ts += 3600) {
        $baseline = match ($id) {301=>1400.0,302=>1450.0,401=>48.0,501=>2.0};
        $v = $baseline; $min=$v; $max=$v;
        if ($id === 301 && $ts === $badHouseMinMax) { $v=1900; $max=100000; }
        if ($id === 301 && $ts === $badHouseAll) { $v=50000; $min=50000; $max=50000; }
        if ($id === 301 && $ts === $goodHousePeak) { $v=15000; $min=15000; $max=15000; }
        if ($id === 401 && $ts === $badHotWater) { $v=48.2; $min=48; $max=75; }
        if ($id === 501 && $ts === $badOutside) { $v=1.5; $min=-80; $max=2; }
        $out[] = ['TimeStamp'=>$ts,'Avg'=>$v,'Min'=>$min,'Max'=>$max,'Duration'=>3600];
    }
    return $out;
}
function AC_GetLoggedValues(int $archive, int $id, int $start, int $end, int $limit): array {
    global $badHouseMinMax, $badHouseAll, $goodHousePeak, $badHotWater, $badOutside;
    $hour = $start;
    $normal = match ($id) {301=>1400,302=>1450,401=>48,501=>2};
    if ($start===0 && $limit===1) {
        return [['TimeStamp'=>$end-3600, 'Value'=>$normal, 'Duration'=>987654321]]; // Duration must be ignored!
    }
    if ($id===301 && $hour===$badHouseMinMax) {
        return [
            ['TimeStamp'=>$hour+900, 'Value'=>1400],
            ['TimeStamp'=>$hour+301, 'Value'=>1400],
            ['TimeStamp'=>$hour+300, 'Value'=>100000]
        ];
    }
    if ($id===301 && $hour===$badHouseAll) {
        return [['TimeStamp'=>$hour, 'Value'=>50000]];
    }
    if ($id===301 && $hour===$goodHousePeak) {
        return [['TimeStamp'=>$hour, 'Value'=>15000]];
    }
    if ($id===401 && $hour===$badHotWater) {
        return [
            ['TimeStamp'=>$hour+605, 'Value'=>48],
            ['TimeStamp'=>$hour+600, 'Value'=>75],
            ['TimeStamp'=>$hour+300, 'Value'=>48]
        ];
    }
    if ($id===501 && $hour===$badOutside) {
        return [
            ['TimeStamp'=>$hour+690, 'Value'=>2],
            ['TimeStamp'=>$hour+600, 'Value'=>-80]
        ];
    }
    return [['TimeStamp'=>$hour, 'Value'=>$normal]];
}
require __DIR__ . '/../EnergyAnalyzer/module.php';

// Test a raw point known to be physically invalid and one short raw spike within range.
$rule = SEMArchivePlausibility::ruleFor('HotWaterC', []); $rule['kind'] = 'HotWaterC';
$clean = SEMArchivePlausibility::rebuildHour(
    [['TimeStamp'=>1000,'Value'=>48],['TimeStamp'=>1300,'Value'=>75],['TimeStamp'=>1304,'Value'=>48]],
    [['TimeStamp'=>1,'Value'=>48]], 900, 1, $rule, 80
);
assert($clean['ok']===true);
assert($clean['invalidRaw']===1);
assert(abs($clean['value']-48.0)<0.001);

$m=new EnergyAnalyzer(); $m->Create(); $m->set('HistoryYears',1); $m->set('ChunkDays',7);
$m->set('HousePowerVariable',301);
$m->set('HotWaterCVariable',401); $m->set('HotWaterCScale',1.0);
$m->set('OutsideCVariable',501);
$m->set('AdditionalArchivedSources',json_encode([['role'=>'HousePower','variableId'=>302,'priority'=>50,'scale'=>1.0]]));
$m->set('MaxRawChecksPerStep',16);
$form=json_decode($m->GetConfigurationForm(),true,512,JSON_THROW_ON_ERROR);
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

assert(count(array_filter($flatNames, static fn($name):bool=>$name==='EnableQualityFiltering'))===1);
assert(count(array_filter($flatNames, static fn($name):bool=>$name==='PlausibilityOverrides'))===1);
$summary=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
$q=$summary['quality'];
assert($summary['status']==='partial');
assert(($q['suspiciousHours']['HousePower']??0)>=3);
assert(($q['correctedHours']['HousePower']??0)>=1);
assert(($q['rejectedHours']['HousePower']??0)===1);
assert(($q['rejectedRawSamples']['HousePower']??0)>=1);
assert(($q['rejectedRawSamples']['HotWaterC']??0)>=1);
assert(($q['rawChecks']??0)>=5);
assert(($summary['sourceSamples']['HousePower']['302']??0)===1); // fallback fills bad primary
assert(($summary['samples']['HousePower']??0)===168);
$profile=json_decode($m->GetProfile(),true,512,JSON_THROW_ON_ERROR);
// House load peak was real, so it remains in the historical profile.
$houseMean=0; $n=0;
foreach ($profile['bins']['HousePower'] as $bin) { $houseMean += $bin['samples']*$bin['mean']; $n+=$bin['samples']; }
assert($n===168);
assert($houseMean/$n > 1400 && $houseMean/$n < 1600);
// A threshold change must invalidate old aggregates and require reprocessing.
$m->set('PlausibilityOverrides',json_encode([['role'=>'HotWaterC','min'=>20,'max'=>85,'hourSpike'=>15,'rawSpike'=>8,'hourSpread'=>19]]));
$changed=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
assert($changed['reason']==='configuration_changed_reset_required');
$m->ResetAnalysis();
$again=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
assert(($again['samples']['HousePower']??0)===168);
// Check per-chunk resource cap: suspect hours above the limit must NOT be accepted unchecked.
$m->set('PlausibilityOverrides','[]'); $m->set('MaxRawChecksPerStep',1);
$m->ResetAnalysis();
$limited=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
assert(($limited['quality']['rawCheckCapHits']??0)>=1);
assert(($limited['quality']['rejectedHours']['HousePower']??0)>=1);
assert($limited['quality']['rawChecks']===1);
// An invalid override is rejected before archive analysis.
$m->set('PlausibilityOverrides',json_encode([['role'=>'HotWaterC','min'=>100,'max'=>20,'hourSpike'=>10,'rawSpike'=>8,'hourSpread'=>15]]));
$invalid=json_decode($m->ProcessNext(),true,512,JSON_THROW_ON_ERROR);
assert($invalid['reason']==='invalid_plausibility_configuration');
echo "PASS: raw-point spikes rejected, time-weighted repair, real peak kept, secondary-source fallback, diagnostics, cap, reset guards\n";
