<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = file_get_contents($root . '/public/assets/app.js');
if ($loader === false) {
    throw new RuntimeException('Application loader could not be read.');
}

// Each desktop Sales card must reserve the same amount lane. If the final
// column is allowed to size itself from the dollar text, the 200px action rail
// shifts left and right between cards such as $19.34 and $7,428.50.
foreach ([
    '@media(min-width:761px){',
    '.app-page .workspace-main.sales-page .sale-card-body{',
    'grid-template-columns:56px minmax(0,1fr) 200px 120px;',
] as $rule) {
    if (!str_contains($loader, $rule)) {
        throw new RuntimeException('Studio Sales action-column alignment regression: ' . $rule);
    }
}

echo "Studio Sales action alignment contract passed.\n";
