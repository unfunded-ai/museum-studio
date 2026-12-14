<?php

declare(strict_types=1);

/**
 * One studio must never see another studio's people (#555).
 *
 * On 14 October 2026 an audit proved that an artist could type another
 * studio's contact number into the People form, link that person to their own
 * artwork, and then read the other studio's collector name and email on the
 * artwork's Interest tab.
 *
 * Two guards close it, and this test keeps both in place:
 *  1. Every save that takes a contact number from a form checks that the
 *     person belongs to the signed-in studio before writing anything.
 *  2. Every database lookup that joins the contacts table also matches the
 *     studio, so a stray link can never print another studio's person.
 */

$root = dirname(__DIR__);

function cross_studio_contract(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Cross-studio contact contract failed: ' . $message);
    }
}

$artworks = (string) file_get_contents($root . '/public/app/artworks.php');
cross_studio_contract(
    (bool) preg_match('/function studio_owns_contact\(int \$studioId, int \$contactId\): bool/', $artworks)
        && str_contains($artworks, 'FROM contacts WHERE id=:id AND studio_id=:studio_id'),
    'studio_owns_contact() must exist and check both the contact and the studio.'
);

$modules = (string) file_get_contents($root . '/public/app/modules.php');

// People save: the ownership check must come before the contact is updated
// and before any artwork interest is written.
$peopleStart = strpos($modules, "} elseif (\$module === 'contacts') {");
cross_studio_contract($peopleStart !== false, 'the People save block was not found.');
$peopleBlock = substr($modules, (int) $peopleStart, 6000);
$guard = strpos($peopleBlock, 'studio_owns_contact($studioId, $id)');
$update = strpos($peopleBlock, 'UPDATE contacts SET');
$interest = strpos($peopleBlock, 'INSERT INTO artwork_interests');
cross_studio_contract($guard !== false, 'the People save must call studio_owns_contact on the submitted contact number.');
cross_studio_contract($update !== false && $guard < $update, 'the ownership check must run before the contact is updated.');
cross_studio_contract($interest !== false && $guard < $interest, 'the ownership check must run before an artwork interest is linked.');

// Recording a sale: a submitted collector must belong to this studio.
$saleGuard = strpos($modules, 'studio_owns_contact($studioId, $contactId)');
$saleInsert = strpos($modules, 'INSERT INTO sales (studio_id,artwork_id,contact_id,private_price_id');
cross_studio_contract($saleGuard !== false, 'recording a sale must check the submitted collector belongs to this studio.');
cross_studio_contract($saleInsert !== false && $saleGuard < $saleInsert, 'the collector check must run before the sale is written.');

// Every join to contacts, anywhere in the app, must also match the studio.
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS));
$unscoped = [];
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') continue;
    $source = (string) file_get_contents($file->getPathname());
    if (!preg_match_all('/JOIN\s+contacts\s+(?:AS\s+)?(\w+)\s+ON\s+(.*?)(?=\s(?:WHERE|LEFT|INNER|JOIN|ORDER|GROUP|LIMIT)\b|[\'"])/s', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
    foreach ($matches as $match) {
        $alias = $match[1][0];
        if (!str_contains($match[2][0], $alias . '.studio_id')) {
            $line = substr_count(substr($source, 0, $match[0][1]), "\n") + 1;
            $unscoped[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $line;
        }
    }
}
cross_studio_contract($unscoped === [], 'these contact lookups do not match the studio: ' . implode(', ', $unscoped));

echo "Cross-studio contact contract passed.\n";
