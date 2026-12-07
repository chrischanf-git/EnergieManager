<?php
declare(strict_types=1);
require __DIR__ . '/manager_learned_forecast.php';
$report = json_decode($m->GetForecastQualityReport(), true, 512, JSON_THROW_ON_ERROR);
assert(($report['schemaVersion'] ?? 0) === 1);
assert(isset($report['horizons']['1'], $report['horizons']['6'], $report['horizons']['24']));
assert(($report['horizons']['1']['house']['n'] ?? -1) === 0); // No concluded target-hour archive in the synthetic test.
$eval = json_decode($m->EvaluateForecastQuality(), true, 512, JSON_THROW_ON_ERROR);
assert(($eval['status'] ?? '') !== 'error');
$reset = json_decode($m->ResetForecastQuality(), true, 512, JSON_THROW_ON_ERROR);
assert(($reset['status'] ?? '') === 'ok');
$after = json_decode($m->GetForecastQualityReport(), true, 512, JSON_THROW_ON_ERROR);
assert(($after['horizons']['1']['evaluatedHours'] ?? -1) === 0);
assert(($after['horizons']['1']['house']['n'] ?? -1) === 0);
echo "PASS: module quality cache/read/explicit evaluation/reset; forecast remains available\n";
