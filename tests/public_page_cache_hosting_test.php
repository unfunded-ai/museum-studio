<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/public_page_cache.php';
$server=['REQUEST_METHOD'=>'GET','HTTP_HOST'=>'artist.example.com','REQUEST_URI'=>'/'];
$anonymous=public_page_cache_request_key($server,[],[]);
foreach(['HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION'] as $field){
    if(public_page_cache_request_key($server+[$field=>''],[],[])!==$anonymous)throw new RuntimeException('Empty Apache authorization forwarding must remain anonymous');
    foreach(['Bearer fixture','Basic Zml4dHVyZQ==','0'] as $credential){
        if(public_page_cache_request_key($server+[$field=>$credential],[],[])!==null)throw new RuntimeException('Any nonempty authorization must bypass');
    }
}
if(public_page_cache_request_key($server+['PHP_AUTH_USER'=>''],[],[])!==null)throw new RuntimeException('Parsed Basic authentication must bypass even with an empty user name');
if(public_page_cache_request_key($server+['HTTP_AUTHORIZATION'=>''],[],['user_id'=>7])!==null)throw new RuntimeException('An authenticated session must still bypass');
echo "PASS: empty Apache authorization is anonymous; real and redirected credentials and signed-in sessions bypass\n";
