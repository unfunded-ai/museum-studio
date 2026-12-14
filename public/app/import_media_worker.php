<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||$argc!==3||!ctype_digit($argv[1])||!ctype_digit($argv[2])){http_response_code(404);exit(1);}
require __DIR__.'/bootstrap.php';
try{migration_media_worker((int)$argv[1],(int)$argv[2]);echo json_encode(['completed'=>true],JSON_THROW_ON_ERROR);}
catch(Throwable){fwrite(STDERR,'Private image preparation incomplete.');exit(1);}
