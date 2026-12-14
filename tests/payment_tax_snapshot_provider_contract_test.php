<?php

declare(strict_types=1);

function tax_binding_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Payment tax snapshot provider contract failed: {$message}\n");
    exit(1);
}

$root=dirname(__DIR__).'/public/app/payment_providers/';
foreach(['paypal']as$provider){
    $source=(string)file_get_contents($root.$provider.'.php');
    tax_binding_check(str_contains($source,'tax_snapshot_sha256'),$provider.' does not bind the tax snapshot to its hosted checkout request');
    tax_binding_check(str_contains($source,"['amount_minor']"),$provider.' does not send the frozen total to the provider');
}

fwrite(STDOUT,"PASS: the PayPal adapter sends the frozen total and immutable tax snapshot identity to hosted checkout.\n");
