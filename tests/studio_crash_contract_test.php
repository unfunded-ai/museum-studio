<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
$root=dirname(__DIR__);
$index=(string)file_get_contents($root.'/public/studio/index.php');
if(strpos($index,'studio_crash_install();')>strpos($index,"require dirname(__DIR__) . '/app/bootstrap.php'"))throw new RuntimeException('Crash handler must precede bootstrap');
$probe='require '.var_export($root.'/public/app/crash_error.php',true).';studio_crash_install();throw new RuntimeException("SYNTHETIC_CLI_FAILURE");';
exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($probe).' 2>&1',$lines,$exit);
if($exit===0)throw new RuntimeException('HTTP handler masked a failing CLI process');
echo "PASS: crash handler precedes bootstrap and does not mask a failing CLI process\n";
