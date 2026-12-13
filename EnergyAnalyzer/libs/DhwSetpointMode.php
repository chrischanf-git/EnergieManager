<?php

declare(strict_types=1);

/**
 * Historical SETPOINT context for DHW cycles. A near-60 C target is a
 * *requested PV-surplus boost* in this installation, not proof that PV or the
 * compressor actually delivered heat. It must not be inferred from DHW-Ist.
 * Existing checkpoints are initialized lazily so old cycle counts survive.
 */
final class SEMDhwSetpointMode
{
    public const BOOST_TARGET_C = 58.0;

    public static function validTarget(mixed $value): ?float
    {
        if (!is_numeric($value)) { return null; }
        $v = (float)$value;
        return is_finite($v) && $v >= 25.0 && $v <= 75.0 ? $v : null;
    }

    public static function maxTarget(?float $old, mixed $observed): ?float
    {
        $new = self::validTarget($observed);
        return $new === null ? $old : ($old === null ? $new : max($old, $new));
    }

    public static function classify(?float $highestTargetC): string
    {
        return $highestTargetC === null ? 'setpoint_unknown'
            : ($highestTargetC >= self::BOOST_TARGET_C ? 'pv_boost_requested' : 'regular_setpoint');
    }

    public static function ensure(array &$stats, int $startTs): void
    {
        if (isset($stats['observedFromTs'])) { return; }
        $stats = [
            'observedFromTs'=>$startTs, 'classifiedCycles'=>0,
            'pvBoostRequested'=>0, 'regularSetpoint'=>0, 'setpointUnknown'=>0,
        ];
    }

    public static function record(array &$stats, int $ts, ?float $highestTargetC): string
    {
        self::ensure($stats, $ts);
        $mode = self::classify($highestTargetC);
        ++$stats['classifiedCycles'];
        if ($mode === 'pv_boost_requested') { ++$stats['pvBoostRequested']; }
        elseif ($mode === 'regular_setpoint') { ++$stats['regularSetpoint']; }
        else { ++$stats['setpointUnknown']; }
        return $mode;
    }

    public static function report(?array $stats): array
    {
        if ($stats === null || !isset($stats['observedFromTs'])) {
            return ['status'=>'not_collected_yet','classifiedCycles'=>0,
                'pvBoostRequested'=>0,'regularSetpoint'=>0,'setpointUnknown'=>0];
        }
        return ['status'=>'partial_history','observedFromTs'=>(int)$stats['observedFromTs'],
            'classifiedCycles'=>(int)$stats['classifiedCycles'],
            'pvBoostRequested'=>(int)$stats['pvBoostRequested'],
            'regularSetpoint'=>(int)$stats['regularSetpoint'],
            'setpointUnknown'=>(int)$stats['setpointUnknown'],
            'boostThresholdC'=>self::BOOST_TARGET_C,
            'note'=>'Historische Warmwasser-Solltemperatur >= 58 C: Boost angefordert (z.B. PV-Ueberschuss), nicht gemessene PV-Nutzung. Nur ab beobachtetem Zeitraum klassifiziert.'];
    }
}
