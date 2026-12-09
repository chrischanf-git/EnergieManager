<?php

declare(strict_types=1);

require __DIR__.'/dashboard.php';
$form=json_decode($m->GetConfigurationForm(),true,512,JSON_THROW_ON_ERROR);
assert(is_array($form));
$groups=array_filter($form['elements'],static fn(array $a):bool=>($a['type']??'')==='ExpansionPanel');
assert(count($groups)>=10);
assert(count(array_filter($groups,static fn(array $g):bool=>str_contains($g['caption'],'EcoFlow Diagnose')))==1);
$sections=SEMVisualDashboard::fieldsFromForm($m->GetConfigurationForm(),'manager');
$found=[];
foreach($sections as $section){foreach($section['fields'] as $f){$found[]=$f['name'];}}
assert(count(array_unique($found))===count($found));
assert(count(array_diff(array_keys($m->getConfig()),$found))===0);
$html=file_get_contents(__DIR__.'/../libs/dashboard.html');
foreach (['sem-view-forecast','sem-view-outlook','sem-view-recommendations',
    'sem-view-quality','sem-page-select'] as $marker){assert(str_contains($html,$marker));}
echo "PASS: v0.3.13 manager pages and all saved configuration properties preserved\n";
