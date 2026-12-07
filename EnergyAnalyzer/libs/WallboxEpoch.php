<?php

declare(strict_types=1);

/**
 * Historical wallbox normalization. There was no wallbox before installation;
 * after installation its actual hourly power must be measured, never inferred
 * from a gap in the archive. Pure functions; no archive or Symcon calls.
 */
final class SEMWallboxEpoch
{
    /**
     * @param array<int,array<string,mixed>> $archiveSources
     * @return array{timestamp:?int,source:string,local:?string}
     */
    public static function resolve(string $manualDate, array $archiveSources): array
    {
        $manualDate = trim($manualDate);
        if ($manualDate !== '') {
            $pattern = strlen($manualDate) === 10 ? '!Y-m-d' : '!Y-m-d H:i';
            $parsed = DateTimeImmutable::createFromFormat($pattern, $manualDate);
            if (!$parsed || $parsed->format(strlen($manualDate) === 10 ? 'Y-m-d' : 'Y-m-d H:i') !== $manualDate) {
                throw new InvalidArgumentException(
                    'Wallbox-Inbetriebnahme erwartet YYYY-MM-DD oder YYYY-MM-DD HH:MM (Ortszeit).'
                );
            }
            $timestamp = $parsed->getTimestamp();
            if ($timestamp <= 0 || $timestamp > time() + 86400) {
                throw new InvalidArgumentException('Wallbox-Inbetriebnahme liegt ausserhalb des plausiblen Zeitraums.');
            }
            return ['timestamp' => $timestamp, 'source' => 'manual', 'local' => date('Y-m-d H:i', $timestamp)];
        }
        $earliest = null;
        foreach ($archiveSources as $source) {
            if (!is_array($source) || !($source['usable'] ?? false)) { continue; }
            // Round DOWN to the first full archive hour. This is conservative
            // at the boundary and avoids drift from imprecise metadata.
            $first = (int)($source['firstArchiveTs'] ?? 0);
            $first = $first > 0 ? intdiv($first, 3600) * 3600 : 0;
            if ($first <= 0 || $first > time() + 86400) { continue; }
            $earliest = $earliest === null ? $first : min($earliest, $first);
        }
        return [
            'timestamp' => $earliest,
            'source' => $earliest === null ? 'unavailable' : 'first_archived_wallbox_measurement',
            'local' => $earliest === null ? null : date('Y-m-d H:i', $earliest)
        ];
    }

    /**
     * @return array{value:?float,origin:string}
     */
    public static function normalize(float $houseW, ?float $wallboxW, int $startTs, ?int $installedAt): array
    {
        if (!is_finite($houseW) || $houseW < 0.0) {
            return ['value' => null, 'origin' => 'invalid_house_power'];
        }
        // Only FULL hours before wallbox installation can safely be assumed
        // to have no vehicle load. A boundary-spanning hour is excluded unless
        // the contemporaneous wallbox power is actually available.
        if ($installedAt !== null && $installedAt > 0 && $startTs + 3600 <= $installedAt) {
            return ['value' => $houseW, 'origin' => 'pre_installation'];
        }
        if ($wallboxW !== null && is_finite($wallboxW)
            && $wallboxW >= 0.0 && $wallboxW <= $houseW + 100.0) {
            return ['value' => max(0.0, $houseW - $wallboxW), 'origin' => 'measured_wallbox'];
        }
        return ['value' => null, 'origin' => $installedAt === null
            ? 'installation_date_unknown' : 'post_installation_measurement_missing'];
    }
}
