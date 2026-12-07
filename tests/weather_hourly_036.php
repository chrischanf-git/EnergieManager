<?php
declare(strict_types=1);
// Reuse existing mock SDK without its final print call.
$smoke = file_get_contents(__DIR__ . '/smoke.php');
$smoke = substr($smoke, 0, strpos($smoke, 'print("PASS:'));
eval(preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', $smoke));
$method=new ReflectionMethod(EnergyManager::class, 'extractWeatherSlots');
$start=intdiv(time()+3599,3600)*3600;
$hour=['start_ts'=>$start,'end_ts'=>$start+3600,'tempC'=>-4.1,'valid'=>true];
$data=['schemaVersion'=>1,'generated_at'=>time(),'valid_until'=>time()+1800,'valid'=>true,
    'hours'=>[$hour,['start_ts'=>$start+3600,'end_ts'=>$start+7200,'tempC'=>-4.8,'valid'=>true]]];
$out=$method->invoke($m,$data);
assert(count($out)===2 && $out[0]['temp']===-4.1);
assert($method->invoke($m,$data+[]) === $out);
$bad=$data;$bad['valid']=false;
assert($method->invoke($m,$bad)===[]);
$bad=$data;$bad['valid_until']=time()-1;
assert($method->invoke($m,$bad)===[]);
$bad=$data;$bad['hours'][1]['valid']=false;
assert(count($method->invoke($m,$bad))===1);
$bad=$data;$bad['hours'][1]['tempC']=null;
assert(count($method->invoke($m,$bad))===1);
$bad=$data;$bad['hours'][1]['tempC']=290.0;
assert(count($method->invoke($m,$bad))===1);
echo "PASS: weather export schema v1, valid flags, freshness, and temperature bounds\n";
