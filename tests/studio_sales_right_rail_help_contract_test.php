<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$css = file_get_contents($root . '/public/assets/search.css');
if ($css === false) {
    throw new RuntimeException('Studio shell stylesheet could not be read.');
}

$marker = '/* Studio Sales right rail + global help-card correction, 2026-08-26.';
$start = strpos($css, $marker);
if ($start === false) {
    throw new RuntimeException('Studio Sales right-rail/help correction is missing.');
}
$rules = substr($css, $start);

foreach ([
    'grid-template-columns:64px minmax(0,1fr) 150px!important;',
    '"thumb text amount" "thumb actions actions" "thumb details details"',
    '.workspace-main.sales-page .sale-thumb{grid-area:thumb;width:64px;height:64px',
    '.workspace-main.sales-page .sale-actions-row{grid-area:actions;display:flex;flex-direction:row;flex-wrap:wrap',
    '.workspace-main.sales-page .sale-action{display:inline-flex',
    '.sale-thumb img{object-fit:contain}',
    '.workspace-main.sales-page .sale-breakdown-panel{grid-area:details;display:none',
    '.sale-card-body:has(.sale-breakdown-toggle:checked) .sale-breakdown-panel{display:block}',
    '@media(max-width:760px)',
    'body.app-page:not(.gallery-office-page) .help-bubble{',
    'max-height:none!important;',
    'overflow:visible!important;',
    'body.app-page:not(.gallery-office-page) .helpmark-pop.help-bubble{',
    'bottom:auto!important;',
    'right:auto!important;',
] as $rule) {
    if (!str_contains($rules, $rule)) {
        throw new RuntimeException('Studio Sales/help regression rule is missing: ' . $rule);
    }
}


if (str_contains($rules, 'overflow-y:auto') || str_contains($rules, 'overflow-y:scroll')) {
    throw new RuntimeException('Studio help cards must not regain an internal scrollbar.');
}

echo "Studio Sales right rail and help-card contract passed.\n";

$salesSource=(string)file_get_contents($root.'/public/app/modules.php');
foreach (['aria-expanded="false"','aria-controls="sale-details-','id="sale-details-'] as $disclosureRule) {
    if(!str_contains($salesSource,$disclosureRule))throw new RuntimeException('Accessible Sales details control missing: '.$disclosureRule);
}
$cspActions=(string)file_get_contents($root.'/public/assets/csp-actions.js');
foreach (["button.classList.contains('sale-action')",'toggle.checked = !toggle.checked;',"button.setAttribute('aria-expanded', String(toggle.checked));"] as $disclosureRule) {
    if(!str_contains($cspActions,$disclosureRule))throw new RuntimeException('CSP-safe Sales details control missing: '.$disclosureRule);
}
if(str_contains($rules,'aspect-ratio:5 / 7'))throw new RuntimeException('Sales cards must stay compact: no tall portrait thumbnail');
echo "Sales compact cards and details contract passed.\n";
