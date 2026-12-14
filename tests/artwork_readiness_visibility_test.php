<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require __DIR__ . '/../public/app/record.php';

function readiness_visibility_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo "PASS {$message}\n";
}

readiness_visibility_check(
    record_readiness_should_render(['blocking' => ['price']]),
    'Incomplete artwork keeps the actionable missing-information warning'
);
readiness_visibility_check(
    !record_readiness_should_render(['blocking' => []]),
    'Complete artwork has no readiness container'
);
