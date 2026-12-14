<?php
declare(strict_types=1);
// Run hourly from the host scheduler. Never callable over HTTP; never used for checkout.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('STUDIO_OPS', true);
require __DIR__.'/reference_rates_refresh.php';
try {
    $snapshot = studio_reference_rates_refresh(studio_reference_rates_file(), static function(): string {
        $context = stream_context_create(['http'=>['timeout'=>15,'follow_location'=>0,'header'=>"User-Agent: Museum-reference-rates/1.0\r\n"], 'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
        $xml = @file_get_contents('https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml', false, $context, 0, 32769);
        if (!is_string($xml)) throw new RuntimeException('ECB reference feed unavailable; previous cache retained.');
        return $xml;
    }, time());
    echo isset($snapshot['date']) ? 'ECB reference rates saved: '.$snapshot['date']."\n" : "ECB refresh already running.\n";
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage()."\n"); exit(1); }
