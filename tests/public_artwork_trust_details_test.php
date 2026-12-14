<?php

declare(strict_types=1);

/*
 * Trust details on the public artwork page (owner decision, 16 Oct 2026,
 * issue #658): Ready to hang, Framed, Certificate included and one credential,
 * under the price, only when true and filled in. Certificate included only when
 * the artist has switched certificates on for the work.
 */

$root = dirname(__DIR__);
$fail = static function (string $message): never { throw new RuntimeException($message); };

// The page itself.
$page = (string) file_get_contents($root . '/public/app/public_gallery.php');
$need = [
    "if(!empty(\$art['ready_to_hang']))\$trust[]=t('artwork.trust.ready_to_hang','Ready to hang');" => 'Ready to hang must come from the record and go through t().',
    "if(!empty(\$art['decorative_frame']))\$trust[]=t('artwork.trust.framed','Framed');" => 'Framed must come from the record and go through t().',
    '$certificateTrust=$certificate;' => 'Certificate included needs the artist switch.',
    "if(\$certificateTrust)\$trust[]=t('artwork.trust.certificate','Certificate included');" => 'Certificate included must go through t().',
    "foreach(['exhibition_history','provenance_text'] as \$credentialField)" => 'The credential must come from the exhibition, then provenance, on the record.',
    "if(empty(\$art['is_sample']))" => 'Sample disclaimers must never show as a credential.',
    '<?php if($trust): ?>' => 'Nothing must show when no trust detail is filled in.',
    'if($certificate&&!$certificateTrust)$assurances[]' => 'The certificate must not be promised twice on one page.',
];
foreach ($need as $needle => $message) if (!str_contains($page, $needle)) $fail($message);
$price = strpos($page, '<div class="store-priceline"><?php render_shipping_pricing_summary($art); ?></div>');
$trustBlock = strpos($page, '<div class="store-assurances store-trust">');
$action = strpos($page, '<?php if($publicDemo&&!$checkoutLive): ?>');
if ($price === false || $trustBlock === false || $action === false || !($price < $trustBlock && $trustBlock < $action)) $fail('Trust details must sit under the price block, before the buttons.');
if (preg_match('/\x{2014}/u', substr($page, $trustBlock - 2000, 2600))) $fail('No em dashes in the trust details.');

echo "Public artwork trust details: OK\n";
