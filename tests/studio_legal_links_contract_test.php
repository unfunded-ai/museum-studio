<?php

declare(strict_types=1);

$index = (string) file_get_contents(dirname(__DIR__) . '/public/studio/index.php');

function legal_links_contract(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// The public version has no service terms: one license link replaces them (unfunded.ai).
legal_links_contract(substr_count($index, 'https://unfunded.ai/license') >= 2, 'The open-source link must be on sign in and inside the CMS shell.');
legal_links_contract(substr_count($index, '© 2026 <a href="https://unfunded.ai"') >= 2, 'The copyright line must be on sign in and inside the CMS shell.');
legal_links_contract(substr_count($index, "'opensource.free', 'Free for artists'") >= 2 && substr_count($index, "'opensource.license', 'License'") >= 2, 'The footer must say Free for artists and link License.');
legal_links_contract(!str_contains($index, 'MIT License'), 'The app is not MIT licensed.');
legal_links_contract(!str_contains($index, 'museum.studio/terms') && !str_contains($index, 'museum.studio/privacy'), 'No links to old terms or privacy pages.');
$license = (string) file_get_contents(dirname(__DIR__) . '/LICENSE');
legal_links_contract(str_starts_with($license, "Required Notice: Copyright (c) 2026 unfunded.ai (https://unfunded.ai)\n"), 'LICENSE must start with the unfunded.ai Required Notice.');
legal_links_contract(str_contains($license, 'Additional permission: artists may use Museum.Studio free of charge to show and sell their own artwork.'), 'LICENSE must carry the artists additional permission.');
legal_links_contract(str_contains($license, '# PolyForm Noncommercial License 1.0.0'), 'LICENSE must carry the PolyForm Noncommercial 1.0.0 text.');
legal_links_contract(str_contains($index, 'class="sidebar-legal"'), 'CMS legal links need a quiet sidebar-footer treatment.');
legal_links_contract(!str_contains($index, 'Data Processing Addendum'), 'The private DPA must not be added to the CMS navigation or footer.');
foreach (glob(dirname(__DIR__) . '/public/app/email_templates/*.html') as $mail) {
    legal_links_contract(!str_contains((string) file_get_contents($mail), 'museum.studio/terms'), basename($mail) . ' still links to the old terms.');
    legal_links_contract(str_contains((string) file_get_contents($mail), 'https://unfunded.ai/license'), basename($mail) . ' must carry the license link.');
}

echo "Studio legal-links contract tests passed.\n";
