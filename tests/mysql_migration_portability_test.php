<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
define('APP_VERSION', 'mysql-portability-test');

function check_mysql_portability(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAIL: '.$message);
    echo "PASS: $message\n";
}

$mode = $argv[1] ?? 'all';
if (!in_array($mode, ['all', 'invoices'], true)) throw new InvalidArgumentException('Use all or invoices.');
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3307);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, $options);
$database = 'studio_mysql_portability_'.bin2hex(random_bytes(6));
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($server, $database): void { $server->exec("DROP DATABASE `$database`"); });
$connect = static fn(): PDO => new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, $options);
$pdo = $connect();
echo 'Database: '.$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)."\n";

{
    require_once dirname(__DIR__).'/public/app/schema.php';
    require dirname(__DIR__).'/public/app/invoice_preparation.php';
    require dirname(__DIR__).'/public/app/invoice_details.php';
    $pdo->exec('CREATE TABLE studios (id BIGINT UNSIGNED PRIMARY KEY)');
    $pdo->exec('CREATE TABLE sales (studio_id BIGINT UNSIGNED NOT NULL, id BIGINT UNSIGNED NOT NULL, UNIQUE KEY sale_studio (studio_id,id))');
    $pdo->exec('INSERT INTO studios VALUES (1),(2)');
    foreach (invoice_preparation_schema() as $sql) execute_migration_statement($pdo, $sql);
    $pdo->exec("INSERT INTO invoice_number_sequences(studio_id,document_type,`last_value`) VALUES(1,'invoice',91)");
    foreach (invoice_preparation_schema() as $sql) execute_migration_statement($pdo, $sql);
    check_mysql_portability((int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=1 AND document_type='invoice'")->fetchColumn() === 91, 'repeated invoice schema creation preserves the saved sequence');
    $pdo->exec('CREATE TABLE sale_documents (studio_id BIGINT UNSIGNED NOT NULL,artwork_id BIGINT UNSIGNED NOT NULL,sale_id BIGINT UNSIGNED NOT NULL,contact_id BIGINT UNSIGNED NULL,document_type VARCHAR(40) NOT NULL,document_number VARCHAR(80) NOT NULL,snapshot_json LONGTEXT NOT NULL,created_at DATETIME NOT NULL,updated_at DATETIME NOT NULL,UNIQUE KEY issued_document(studio_id,sale_id,document_type))');
    $pdo->beginTransaction();
    $snapshot = ['document_type' => 'invoice', 'saved' => 'unchanged'];
    $issued = invoice_issue_document($pdo, 1, 10, ['id' => 100], 'invoice', '', $snapshot);
    $same = invoice_issue_document($pdo, 1, 10, ['id' => 100], 'invoice', '', ['saved' => 'must not replace']);
    check_mysql_portability($issued === ['number' => 'INV-00000092', 'snapshot' => $snapshot] && $same === $issued, 'invoice issuance increments the saved number once and keeps an issued snapshot');
    $other = invoice_issue_document($pdo, 2, 20, ['id' => 200], 'invoice', '', $snapshot);
    $receipt = invoice_issue_document($pdo, 1, 10, ['id' => 100], 'receipt', '', ['document_type' => 'receipt']);
    check_mysql_portability($other['number'] === 'INV-00000001' && $receipt['number'] === 'REC-00000001', 'new studios and document types keep independent number sequences');
    $pdo->commit();
    $pdo->beginTransaction();
    invoice_issue_document($pdo, 1, 10, ['id' => 101], 'invoice', '', $snapshot);
    $pdo->rollBack();
    check_mysql_portability((int)$pdo->query("SELECT `last_value` FROM invoice_number_sequences WHERE studio_id=1 AND document_type='invoice'")->fetchColumn() === 92 && invoice_read_document($pdo, 1, 101, 'invoice') === null, 'rollback restores both the invoice sequence and the issued document');
}
