<?php
declare(strict_types=1);
// Run the real CLI entry point against a copied, isolated private config. The occupied cache lock
// makes a correct worker exit before fetching anything; an incorrect worker is killed promptly.
$fixture=sys_get_temp_dir().'/secondary-worker-'.bin2hex(random_bytes(6));
mkdir($fixture,0700);$app=$fixture.'/public/app';mkdir($app,0700,true);
$source=dirname(__DIR__).'/public/app';
foreach(['private_data.php','secondary_currency.php','reference_rates_refresh.php','refresh_reference_rates.php','currency_catalog.json'] as $file)copy($source.'/'.$file,$app.'/'.$file);
$cache=$fixture.'/custom-reference-cache.json';
file_put_contents($app.'/config.local.php',"<?php\ndefined('STUDIO_OPS') || exit;\nreturn ".var_export(['reference_rates'=>['cache_file'=>$cache]],true).";\n");
$lock=fopen($cache.'.lock','c');flock($lock,LOCK_EX);
$log=$fixture.'/worker.log';
$process=proc_open([PHP_BINARY,$app.'/refresh_reference_rates.php'],[0=>['pipe','r'],1=>['file',$log,'w'],2=>['file',$log,'a']],$pipes,$fixture);
try{
    if(!is_resource($process))throw new RuntimeException('Cannot start worker fixture');
    $deadline=microtime(true)+3;
    do{$state=proc_get_status($process);if(!$state['running'])break;usleep(20000);}while(microtime(true)<$deadline);
    if($state['running']){proc_terminate($process);throw new RuntimeException('Worker ignored custom cache lock');}
    if($state['exitcode']!==0||file_get_contents($log)!=="ECB refresh already running.\n")throw new RuntimeException('Worker did not use configured cache: '.file_get_contents($log));
    $webScript=$fixture.'/reader.php';
    file_put_contents($webScript,"<?php\ndefine('STUDIO_OPS',true);\n\$settings=require ".var_export($app.'/config.local.php',true).";\nfunction config(string \$key,mixed \$default=null):mixed{return \$GLOBALS['settings']['reference_rates']['cache_file']??\$default;}\nrequire ".var_export($app.'/secondary_currency.php',true).";\necho studio_reference_rates_file();\n");
    $reader=proc_open([PHP_BINARY,$webScript],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$readerPipes,$fixture);
    $resolved=stream_get_contents($readerPipes[1]);$error=stream_get_contents($readerPipes[2]);foreach($readerPipes as $pipe)fclose($pipe);$exit=proc_close($reader);
    if($exit!==0||$resolved!==$cache)throw new RuntimeException('Public reader cache mismatch: '.$error);
    if(is_file($cache)||is_dir($fixture.'/museum-studio-data'))throw new RuntimeException('Fixture worker wrote unexpected cache data');
    echo "PASS actual CLI and public reader honor identical private cache configuration; lock prevents every network call.\n";
}finally{
    if(is_resource($process)){foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($process);}
    flock($lock,LOCK_UN);fclose($lock);
    foreach(glob($app.'/*') as $file)unlink($file);
    rmdir($app);rmdir(dirname($app));
    foreach(glob($fixture.'/*') as $file)if(is_file($file))unlink($file);rmdir($fixture);
}
