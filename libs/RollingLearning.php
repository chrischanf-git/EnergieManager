<?php

declare(strict_types=1);

/**
 * Pure, bounded planning for automatic incremental learning.
 * Every timestamp is a Unix instant; hour boundaries are UTC-safe, even at DST.
 * This class never reads or writes an archive or a checkpoint.
 */
final class SEMRollingLearning
{
    public static function safeEnd(int $now, int $delayMinutes): int
    {
        $delay = max(60, min(1440, $delayMinutes));
        return intdiv(max(0, $now - $delay * 60), 3600) * 3600;
    }

    /**
     * Return a strictly later, full-hour target or null when nothing is ready.
     * The last known raw house timestamp caps the scan: no learning on empty
     * future hours just because the wall clock advanced.
     */
    public static function nextTarget(
        int $processedUntil,
        int $now,
        int $delayMinutes,
        int $stepHours,
        int $latestHouseRawTs
    ): ?int {
        if ($processedUntil <= 0 || $latestHouseRawTs <= 0) {
            return null;
        }
        $archiveReadyEnd = intdiv($latestHouseRawTs, 3600) * 3600;
        $safe = min(self::safeEnd($now, $delayMinutes), $archiveReadyEnd);
        $hours = max(1, min(72, $stepHours));
        $to = min($safe, $processedUntil + $hours * 3600);
        return $to > $processedUntil ? $to : null;
    }
}
