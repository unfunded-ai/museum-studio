<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$runtime = file_get_contents($root . '/public/app/record_tabs_runtime.php');
$js = file_get_contents($root . '/public/assets/record-email-protection.js');

foreach ([
    'record-email-protection.js' => $runtime,
    "document.addEventListener('studio:record-tab-loaded'" => $js,
    "querySelectorAll('[data-cfemail]')" => $js,
    "node.matches('a.__cf_email__')" => $js,
    'node.replaceWith(document.createTextNode(email))' => $js,
    'decodeCloudflareEmail' => $js,
] as $needle => $haystack) {
    if (!str_contains((string) $haystack, $needle)) {
        throw new RuntimeException('Partial-tab email restoration contract missing: ' . $needle);
    }
}

if (str_contains($js, "node.href = 'mailto:'")) {
    throw new RuntimeException('Contact email display must remain plain text; Email them is the explicit action.');
}


fwrite(STDOUT, "Partial artwork tab email rendering contract passed.\n");
