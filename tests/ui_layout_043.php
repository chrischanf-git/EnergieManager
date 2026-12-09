<?php

declare(strict_types=1);

// Reuse existing Symcon mock; its tests must keep passing after grouping.
require __DIR__.'/dashboard_analyzer.php';

$form = json_decode($m->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
assert(is_array($form));
assert(count($form['elements']) >= 9);
$captions = array_column($form['elements'], 'caption');
assert(count(array_filter($captions, static fn(string $title): bool => str_contains($title, 'Stunden'))) >= 1);
assert(count(array_filter($captions, static fn(string $title): bool => str_contains($title, '5 Minuten'))) >= 1);
// All existing settings stay writable and unique despite RowLayout / ExpansionPanel.
$sections = SEMVisualDashboard::fieldsFromForm($m->GetConfigurationForm(), 'analyzer');
$names=[];
foreach ($sections as $section) {
    foreach ($section['fields'] as $field) {
        $names[] = $field['name'];
    }
}
assert(count($names)===count(array_unique($names)));
assert(count(array_diff(array_keys($m->props()), $names))===0);
$progress=[];
$walk = static function (array $nodes) use (&$walk,&$progress): void {
    foreach ($nodes as $node) {
        if (($node['type']??'')==='RowLayout') {
            $hasProgress=false;$hasButton=false;
            foreach ($node['items']??[] as $child) {
                if (($child['type']??'')==='ProgressBar') {
                    $hasProgress=true;$progress[]=$child['name'];
                }
                if (($child['type']??'')==='Button' && str_contains((string)($child['onClick']??''),'SEA_Process')) {
                    $hasButton=true;
                    assert(str_contains((string)$child['onClick'],'SEA_RefreshProgressBars'));
                }
            }
            if ($hasProgress) { assert($hasButton); }
        }
        if (is_array($node['items']??null)) {$walk($node['items']);}
    }
};
$walk($form['actions']);
assert(count($progress)===5);
assert(count(array_unique($progress))===5);
assert($m->RefreshProgressBars());
$html=file_get_contents(__DIR__.'/../libs/dashboard.html');
assert(is_string($html));
foreach (['sem-page-select','sem-view-archive','sem-view-weather','sem-view-thermal',
    'sem-view-cycles','sem-view-appliances','sem-progress-inline',
    "'Heizungs-Stundenkontext':'thermal'"] as $marker) {
    assert(str_contains($html,$marker),$marker);
}
echo "PASS: v0.3.13 analyzer distinct sections, 5 progress+trigger controls, all historic settings\n";
