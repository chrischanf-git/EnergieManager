<?php

declare(strict_types=1);

/**
 * Independent, bounded checkpoint components for large multi-year analyses.
 * No Symcon calls: the module persists each component in its own attribute.
 * Original archive rows are never copied. The progress/position alone would
 * NOT be sufficient to recover accumulated statistical models.
 */
final class SEMArchiveShardState
{
    public const ROLES = [
        'HousePower', 'WallboxPower', 'GridPower', 'WasherPower', 'DryerPower',
        'PvPower', 'OutsideC', 'HotWaterC', 'HotWaterTargetC',
        'FlowC', 'ReturnC', 'BydSoc', 'BydPower', 'EcoSoc', 'EcoPower'
    ];
    public const PART_MAX_BYTES = 64 * 1024;
    private const SPECIAL = ['Core', 'Pairs', 'Temperature', 'Quality', 'SourceIds'];

    /** @return string[] */
    public static function names(): array
    {
        return array_merge(self::SPECIAL, array_map(static fn(string $role): string => 'Bin_' . $role, self::ROLES));
    }

    /** @return array<string,string> */
    public static function split(array $state): array
    {
        foreach (['startTs', 'nextTs', 'endTs', 'chunks', 'fingerprint'] as $required) {
            if (!array_key_exists($required, $state)) {
                throw new RuntimeException('Checkpoint ohne Pflichtfeld: ' . $required);
            }
        }
        $core = $state;
        foreach (['bins', 'pairedBins', 'temperatureBins', 'quality', 'sourceIds'] as $field) {
            unset($core[$field]);
        }
        $data = [
            'Core' => $core,
            'Pairs' => $state['pairedBins'] ?? [],
            'Temperature' => $state['temperatureBins'] ?? [],
            'Quality' => $state['quality'] ?? [],
            'SourceIds' => $state['sourceIds'] ?? []
        ];
        foreach (self::ROLES as $role) {
            $data['Bin_' . $role] = $state['bins'][$role] ?? [];
        }
        $out = [];
        foreach ($data as $name => $payload) {
            if (!is_array($payload)) {
                throw new RuntimeException('Checkpointabschnitt nicht als Objekt: ' . $name);
            }
            $wire = SEMArchiveStateCodec::encode($payload);
            if (strlen($wire) > self::PART_MAX_BYTES) {
                throw new RuntimeException('Checkpointabschnitt ' . $name . ' zu gross (' . strlen($wire)
                    . ' Bytes); bisherige Analyse bleibt erhalten.');
            }
            $out[$name] = $wire;
        }
        return $out;
    }

    /** @param array<string,string> $parts */
    public static function join(array $parts): array
    {
        $decoded = [];
        foreach (self::names() as $name) {
            if (!isset($parts[$name])) {
                throw new RuntimeException('Checkpointabschnitt fehlt: ' . $name);
            }
            $decoded[$name] = SEMArchiveStateCodec::decode($parts[$name]);
            if (!is_array($decoded[$name])) {
                throw new RuntimeException('Checkpointabschnitt ist leer: ' . $name);
            }
        }
        $state = $decoded['Core'];
        $state['pairedBins'] = $decoded['Pairs'];
        $state['temperatureBins'] = $decoded['Temperature'];
        $state['quality'] = $decoded['Quality'];
        $state['sourceIds'] = $decoded['SourceIds'];
        $state['bins'] = [];
        foreach (self::ROLES as $role) {
            $state['bins'][$role] = $decoded['Bin_' . $role];
        }
        foreach (['startTs', 'nextTs', 'endTs', 'chunks', 'fingerprint'] as $required) {
            if (!array_key_exists($required, $state)) {
                throw new RuntimeException('Wiederhergestellter Checkpoint ohne ' . $required);
            }
        }
        $start = (int)$state['startTs'];
        $next = (int)$state['nextTs'];
        $end = (int)$state['endTs'];
        if ($start <= 0 || $start > $next || $next > $end || $end <= $start) {
            throw new RuntimeException('Checkpoint-Zeitachse ungueltig.');
        }
        return $state;
    }
}
