<?php

declare(strict_types=1);

$schema = (string) file_get_contents(dirname(__DIR__) . '/public/app/schema.php');
$start = strpos($schema, 'function apply_platform_migrations(PDO $pdo): void');
$end = strpos($schema, 'function studio_security_schema_statements(): array');
if ($start === false || $end === false || $end <= $start) throw new RuntimeException('Could not isolate the platform migration body.');
$body = substr($schema, $start, $end - $start);
$rowVersion = strpos($body, "ALTER TABLE artworks ADD COLUMN IF NOT EXISTS row_version");
$security = strrpos($body, 'apply_studio_security_migration($pdo);');
if ($rowVersion === false || $security === false || $security <= $rowVersion) {
    throw new RuntimeException('The security migration must run after the migration that creates artworks.row_version.');
}
if (substr_count($body, 'apply_studio_security_migration($pdo);') !== 1) {
    throw new RuntimeException('The security migration must run exactly once.');
}

echo "Studio security migration ordering passed.\n";
