<?php

declare(strict_types=1);

require_once __DIR__ . '/ArchiveStateCodec.php';

/**
 * Split a thermal-cycle analysis checkpoint into bounded, independently
 * compressed pieces. The state contains *statistics*, not raw archive data.
 * Neither the 5-minute algorithm version nor its fingerprint is changed.
 */
final class SEMHeatCycleShardState
{
    public const PART_MAX_BYTES = 48 * 1024;
    private const PARTS = [
        'Core', 'Window', 'Heating', 'Dhw', 'Counter', 'Recent',
        'PatternSeason', 'PatternOutside', 'PatternOutsideDaypart',
        'RuntimeCore', 'RuntimeDays', 'RuntimeMonths'
    ];

    public static function names(): array
    {
        return self::PARTS;
    }

    /** @return array<string,string> */
    public static function split(array $state): array
    {
        self::validate($state);
        $core = $state;
        foreach (['history','active','powerHistory','heating','dhw','counter','recentCycles',
                  'electricalBySeasonDaypart','electricalByOutsideBand','electricalByOutsideDaypart',
                  'runtimeAudit'] as $name) {
            unset($core[$name]);
        }
        $audit = is_array($state['runtimeAudit'] ?? null) ? $state['runtimeAudit'] : null;
        $auditCore = $audit ?? [];
        unset($auditCore['days'], $auditCore['months']);
        $payloads = [
            'Core'=>$core,
            'Window'=>['history'=>$state['history'] ?? [], 'active'=>$state['active'] ?? null,
                'powerHistory'=>$state['powerHistory'] ?? []],
            'Heating'=>$state['heating'] ?? [],
            'Dhw'=>$state['dhw'] ?? [],
            'Counter'=>$state['counter'] ?? [],
            'Recent'=>$state['recentCycles'] ?? [],
            'PatternSeason'=>$state['electricalBySeasonDaypart'] ?? [],
            'PatternOutside'=>$state['electricalByOutsideBand'] ?? [],
            'PatternOutsideDaypart'=>$state['electricalByOutsideDaypart'] ?? [],
            'RuntimeCore'=>['present'=>$audit !== null,'value'=>$auditCore],
            'RuntimeDays'=>$audit['days'] ?? [],
            'RuntimeMonths'=>$audit['months'] ?? [],
        ];
        $parts = [];
        foreach (self::PARTS as $part) {
            $wire = SEMArchiveStateCodec::encode($payloads[$part]);
            if (strlen($wire) > self::PART_MAX_BYTES) {
                throw new RuntimeException('Heizzyklus-Checkpointteil ' . $part . ' zu gross ('
                    . strlen($wire) . ' Bytes). Bisheriger Checkpoint bleibt unveraendert.');
            }
            $parts[$part] = $wire;
        }
        return $parts;
    }

    /** @param array<string,string> $parts */
    public static function join(array $parts): array
    {
        $decoded = [];
        foreach (self::PARTS as $part) {
            if (!isset($parts[$part]) || !is_string($parts[$part]) || $parts[$part] === '') {
                throw new RuntimeException('Heizzyklus-Checkpointteil fehlt: ' . $part);
            }
            $value = SEMArchiveStateCodec::decode($parts[$part]);
            if (!is_array($value)) {
                throw new RuntimeException('Heizzyklus-Checkpointteil unlesbar: ' . $part);
            }
            $decoded[$part] = $value;
        }
        $state = $decoded['Core'];
        foreach (['Heating'=>'heating','Dhw'=>'dhw','Counter'=>'counter',
                  'Recent'=>'recentCycles','PatternSeason'=>'electricalBySeasonDaypart',
                  'PatternOutside'=>'electricalByOutsideBand',
                  'PatternOutsideDaypart'=>'electricalByOutsideDaypart'] as $part=>$field) {
            $state[$field] = $decoded[$part];
        }
        $window = $decoded['Window'];
        $state['history'] = $window['history'] ?? [];
        $state['active'] = $window['active'] ?? null;
        $state['powerHistory'] = $window['powerHistory'] ?? [];
        if (($decoded['RuntimeCore']['present'] ?? false) === true) {
            $audit = $decoded['RuntimeCore']['value'] ?? [];
            if (!is_array($audit)) { throw new RuntimeException('Heizzyklus-Runtime-Index ungueltig.'); }
            $audit['days'] = $decoded['RuntimeDays'];
            $audit['months'] = $decoded['RuntimeMonths'];
            $state['runtimeAudit'] = $audit;
        }
        self::validate($state);
        return $state;
    }

    public static function validate(array $state): void
    {
        foreach (['version','fingerprint','startTs','nextTs','endTs','chunks'] as $name) {
            if (!array_key_exists($name, $state)) {
                throw new RuntimeException('Heizzyklus-Checkpoint ohne Pflichtfeld: ' . $name);
            }
        }
        $start = (int)$state['startTs'];
        $next = (int)$state['nextTs'];
        $end = (int)$state['endTs'];
        if ($start <= 0 || $end <= $start || $next < $start || $next > $end
            || (int)$state['chunks'] < 0 || (string)$state['fingerprint'] === '') {
            throw new RuntimeException('Heizzyklus-Checkpoint-Zeitachse ungueltig.');
        }
    }
}

/**
 * Atomic A/B manifests: write and verify every part in the inactive bank,
 * then publish the tiny manifest last. The other bank is never touched until
 * a new completed checkpoint can replace it. A failed write never rewinds the
 * analysis or silently restarts from 0%.
 */
final class SEMHeatCycleShardStore
{
    private const MANIFEST = 'HeatShardManifest';
    private const BACKUP = 'HeatShardManifestBackup';
    private const FORMAT = 1;

    private static function readBank(string $manifestWire, callable $read): array
    {
        try { $manifest = json_decode($manifestWire, true, 512, JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { throw new RuntimeException('Heizzyklus-Manifest nicht lesbar: '.$e->getMessage(),0,$e); }
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT
            || !in_array($manifest['bank'] ?? '', ['A','B'], true)
            || !isset($manifest['parts']) || !is_array($manifest['parts'])) {
            throw new RuntimeException('Heizzyklus-Manifest-Format ungueltig.');
        }
        $parts = [];
        foreach (SEMHeatCycleShardState::names() as $name) {
            $expected = $manifest['parts'][$name] ?? null;
            if (!is_string($expected) || strlen($expected) !== 64) {
                throw new RuntimeException('Heizzyklus-Manifest ohne Teilpruefsumme: '.$name);
            }
            $wire = $read('HeatShard'.$manifest['bank'].'_'.$name);
            if (!is_string($wire) || !hash_equals($expected, hash('sha256',$wire))) {
                throw new RuntimeException('Heizzyklus-Checkpointteil fehlt oder ist beschaedigt: '.$name);
            }
            $parts[$name] = $wire;
        }
        $state = SEMHeatCycleShardState::join($parts);
        if ((int)$state['nextTs'] !== (int)($manifest['nextTs'] ?? -1)
            || (string)$state['fingerprint'] !== (string)($manifest['fingerprint'] ?? '')) {
            throw new RuntimeException('Heizzyklus-Manifest und Analysezeitpunkt passen nicht zusammen.');
        }
        return ['state'=>$state,'manifest'=>$manifest,'raw'=>$manifestWire];
    }

    /** @return array{state:array,manifest:array,raw:string}|null */
    public static function load(callable $read): ?array
    {
        $current = $read(self::MANIFEST);
        $backup = $read(self::BACKUP);
        if ($current === '' && $backup === '') { return null; }
        $errors = [];
        foreach (['aktuell'=>$current, 'Sicherung'=>$backup] as $label=>$wire) {
            if ($wire === '') { continue; }
            try { return self::readBank($wire,$read); }
            catch (Throwable $e) { $errors[] = $label . ': ' . $e->getMessage(); }
        }
        throw new RuntimeException('Kein gueltiger Heizzyklus-A/B-Checkpoint: '.implode('; ',$errors));
    }

    public static function save(array $state, callable $read, callable $write): array
    {
        // Split before changing a single persistent attribute. A too-large
        // part must stop BEFORE touching the last good bank or manifest.
        $parts = SEMHeatCycleShardState::split($state);
        $old = self::load($read);
        $bank = ($old['manifest']['bank'] ?? '') === 'A' ? 'B' : 'A';
        $checksums = [];
        $totalBytes = 0;
        foreach ($parts as $name=>$wire) {
            $attribute = 'HeatShard'.$bank.'_'.$name;
            $write($attribute,$wire);
            $stored = $read($attribute);
            if (!is_string($stored) || $stored !== $wire) {
                throw new RuntimeException('Heizzyklus-Checkpointteil '.$name.' nicht vollstaendig gespeichert. Bisheriger Stand bleibt erhalten.');
            }
            $checksums[$name] = hash('sha256',$wire);
            $totalBytes += strlen($wire);
        }
        // Re-decode what Symcon actually persisted, before publishing it.
        $check = self::readBank(json_encode([
            'format'=>self::FORMAT,'bank'=>$bank,'parts'=>$checksums,
            'nextTs'=>(int)$state['nextTs'],'fingerprint'=>$state['fingerprint']
        ], JSON_THROW_ON_ERROR),$read);
        if ((int)$check['state']['nextTs'] !== (int)$state['nextTs']) {
            throw new RuntimeException('Heizzyklus-Checkpoint-Pruefung fehlgeschlagen.');
        }
        $newManifest = json_encode([
            'format'=>self::FORMAT,'bank'=>$bank,
            'generation'=>(int)($old['manifest']['generation'] ?? 0)+1,
            'nextTs'=>(int)$state['nextTs'],'fingerprint'=>(string)$state['fingerprint'],
            'parts'=>$checksums, 'bytes'=>$totalBytes, 'writtenAt'=>time(),
        ], JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        // The previous manifest points at the untouched bank. Publish it as
        // backup, then switch the primary manifest in one short write.
        $write(self::BACKUP,$old['raw'] ?? '');
        if ($read(self::BACKUP) !== ($old['raw'] ?? '')) {
            throw new RuntimeException('Heizzyklus-Manifest-Sicherung nicht gespeichert.');
        }
        $write(self::MANIFEST,$newManifest);
        if ($read(self::MANIFEST) !== $newManifest) {
            throw new RuntimeException('Heizzyklus-Manifest nicht vollstaendig gespeichert.');
        }
        $verified = self::load($read);
        if ($verified === null || (int)$verified['state']['nextTs'] !== (int)$state['nextTs']
            || ($verified['manifest']['bank'] ?? '') !== $bank) {
            throw new RuntimeException('Heizzyklus-Checkpoint nicht verifizierbar. Kein automatischer Neustart.');
        }
        return ['bank'=>$bank, 'parts'=>count($parts), 'compressedBytes'=>$totalBytes,
            'hasShardedBackup'=>$old !== null];
    }

    /** Metadata only; does not decode the full multi-year state. */
    public static function diagnostics(callable $read): array
    {
        $current = $read(self::MANIFEST);
        $backup = $read(self::BACKUP);
        if ($current === '' && $backup === '') {
            return ['storageMode'=>'legacy_single_attribute','sharded'=>false];
        }
        try {
            $loaded = self::load($read);
            $data = $loaded['manifest'];
            $bytes = 0;
            $lengths = [];
            foreach (SEMHeatCycleShardState::names() as $name) {
                $lengths[$name] = strlen($read('HeatShard'.$data['bank'].'_'.$name));
                $bytes += $lengths[$name];
            }
            return ['status'=>'ok','storageMode'=>'sharded_persistent_attributes',
                'sharded'=>true,'activeBank'=>$data['bank'],'generation'=>$data['generation'] ?? null,
                'lastSavedTs'=>$data['nextTs'],'compressedBytes'=>$bytes,
                'parts'=>$lengths,'backupManifestPresent'=>$backup!=='',
                'backupRecoverable'=>self::backupRecoverable($backup,$read)];
        } catch (Throwable $e) {
            return ['status'=>'error','storageMode'=>'sharded_persistent_attributes',
                'sharded'=>true,'message'=>$e->getMessage()];
        }
    }

    private static function backupRecoverable(string $raw, callable $read): bool
    {
        if ($raw === '') { return false; }
        try { self::readBank($raw,$read); return true; }
        catch (Throwable) { return false; }
    }
}
