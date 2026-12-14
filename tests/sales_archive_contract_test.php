<?php

declare(strict_types=1);

/**
 * Archiving a cancelled or refunded sale tidies the everyday Sales list. It must
 * never destroy the transaction, the person on it, or its history: the owner keeps
 * failed sales deliberately, as documentation of buyers who did not pay.
 */

$root = dirname(__DIR__);
$modules = file_get_contents($root . '/public/app/modules.php');
$schema = file_get_contents($root . '/public/app/schema.php');
$css = file_get_contents($root . '/public/assets/app.css');

foreach (['modules' => $modules, 'schema' => $schema, 'css' => $css] as $name => $content) {
    if ($content === false) {
        throw new RuntimeException("Sales archive {$name} source could not be read.");
    }
}

// The columns arrive through an additive, idempotent migration.
if (strpos($schema, '0016_sales_archive') === false) {
    throw new RuntimeException('The sales archive migration is missing.');
}
foreach (['archived_at', 'archive_note'] as $column) {
    if (strpos($schema, "ALTER TABLE sales ADD COLUMN IF NOT EXISTS {$column}") === false) {
        throw new RuntimeException("The sales archive migration does not add {$column} idempotently.");
    }
}

// Archive and restore both exist, and archiving is reachable from the Sales page.
if (strpos($modules, "elseif (\$action === 'archive' || \$action === 'unarchive')") === false) {
    throw new RuntimeException('The Sales archive and restore actions are not handled.');
}
if (strpos($modules, "name=\"module_action\" value=\"archive\"") === false) {
    throw new RuntimeException('No control in Sales submits the archive action.');
}
if (strpos($modules, "name=\"module_action\" value=\"unarchive\"") === false) {
    throw new RuntimeException('An archived sale cannot be put back into Active.');
}

// Only a closed sale may be archived.
if (strpos($modules, "Only a canceled or refunded sale can be archived.") === false) {
    throw new RuntimeException('Archiving does not refuse sales that are still live.');
}

// Archiving must never delete. No DELETE may appear in the archive handler.
$start = strpos($modules, "elseif (\$action === 'archive' || \$action === 'unarchive')");
$end = strpos($modules, "elseif (\$action === 'fulfillment')", $start);
if ($start === false || $end === false || $end <= $start) {
    throw new RuntimeException('The Sales archive handler could not be isolated for inspection.');
}
$handler = substr($modules, $start, $end - $start);
if (stripos($handler, 'DELETE') !== false || stripos($handler, 'DROP') !== false) {
    throw new RuntimeException('The Sales archive handler destroys data. Archiving must never delete.');
}
if (strpos($handler, "UPDATE sales SET archived_at") === false) {
    throw new RuntimeException('Archiving does not record archived_at.');
}

// Both actions are written to the Activity Log.
foreach (['sale.archived', 'sale.unarchived'] as $event) {
    if (strpos($handler, "audit_event('{$event}'") === false) {
        throw new RuntimeException("Archiving does not record {$event} in the Activity Log.");
    }
}

// The private note is internal. It must never reach buyer-facing paperwork.
if (strpos($modules, "name=\"archive_note\"") === false) {
    throw new RuntimeException('There is no internal note field on the archive dialog.');
}
$documents = file_get_contents($root . '/public/app/documents.php');
if ($documents !== false && strpos($documents, 'archive_note') !== false) {
    throw new RuntimeException('The internal archive note appears in buyer paperwork.');
}

// Sales separates the two lists without inventing a new screen.
if (strpos($modules, "\$view=(\$_GET['view']??'')==='archived'?'archived':'active'") === false) {
    throw new RuntimeException('The Sales page does not separate Active from Archived.');
}
if (strpos($modules, 'AND s.archived_at IS NULL') === false || strpos($modules, 'AND s.archived_at IS NOT NULL') === false) {
    throw new RuntimeException('The Sales list does not filter on the archived state.');
}
if (strpos($modules, 'record-tabs sales-view-tabs') === false) {
    throw new RuntimeException('The Active and Archived switch does not use the approved Studio tab pattern.');
}
if (strpos($css, '.sale-action--archive') === false) {
    throw new RuntimeException('The archive action has no styling in the Studio design system.');
}

echo "Sales archive contract holds.\n";
