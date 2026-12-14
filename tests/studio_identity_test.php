<?php
declare(strict_types=1);
define('STUDIO_OPS', true);

function db(): PDO
{
    return $GLOBALS['studio_identity_test_db'];
}

require dirname(__DIR__) . '/public/app/studio_identity.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['studio_identity_test_db'] = $pdo;
$pdo->exec('CREATE TABLE studio_settings (studio_id INTEGER, setting_key TEXT, setting_value TEXT)');
$pdo->prepare('INSERT INTO studio_settings VALUES (?,?,?)')->execute([7, 'public_artist_name', json_encode('Any Artist Name', JSON_THROW_ON_ERROR)]);

if (studio_scoped_display_name(7, 'Shared Owner') !== 'Any Artist Name') throw new RuntimeException('Artist Studio identity did not load independently.');
if (account_scoped_display_name(['studio_id' => 7, 'account_kind' => 'artist', 'display_name' => 'Shared Owner']) !== 'Any Artist Name') throw new RuntimeException('Artist account did not use its Studio identity.');
if (account_scoped_display_name(['studio_id' => 7, 'account_kind' => 'gallery', 'display_name' => 'Gallery Operator']) !== 'Gallery Operator') throw new RuntimeException('Gallery identity was changed by Studio identity handling.');

echo "Shared Studio identity checks passed.\n";
