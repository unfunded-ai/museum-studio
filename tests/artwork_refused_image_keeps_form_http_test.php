<?php
declare(strict_types=1);

// Add an artwork: when one picture is refused, the artist comes back to the form
// with everything typed still in place, the message names the refused file, and
// nothing was saved (no artwork row, no inventory number used).
// Runs the real pages on a real PHP server against a disposable local database.
define('STUDIO_OPS', true);
const APP_VERSION = 'artwork-refused-image-keeps-form-test';
require dirname(__DIR__) . '/public/app/schema.php';

function keep_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3307);
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) throw new RuntimeException('Local fixture only.');
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$dbPassword = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_ops_keep_form_' . bin2hex(random_bytes(4));
$serverDb = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$configPath = $root . '/public/app/config.local.php';
if (is_file($configPath)) throw new RuntimeException('A clean checkout is required.');
$serverLog = tempnam(sys_get_temp_dir(), 'studio-keep-form-');
$sessions = sys_get_temp_dir() . '/studio-keep-form-sessions-' . bin2hex(random_bytes(4));
$phpServer = null;
$pipes = [];
$temp = [];
try {
    $serverDb->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $dbUser, $dbPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    migrate($pdo);
    $now = gmdate('Y-m-d H:i:s');
    $email = 'keepform@example.test';
    $password = 'Keep-form-2026!';
    $pdo->prepare("INSERT INTO users(email,password_hash,display_name,status,created_at,updated_at) VALUES(?,?,'Keep Form','active',?,?)")
        ->execute([$email, password_hash($password, PASSWORD_DEFAULT), $now, $now]);
    $userId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios(owner_user_id,name,slug,account_kind,country_code,currency_code,status,created_at,updated_at) VALUES(?,'Keep Form Studio','keep-form','artist','US','USD','active',?,?)")
        ->execute([$userId, $now, $now]);
    $studioId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships(studio_id,user_id,role,status,version,created_at) VALUES(?,?,'owner','active',1,?)")
        ->execute([$studioId, $userId, $now]);

    $config = ['installed' => true, 'app_key' => bin2hex(random_bytes(32)),
        'security' => ['session_path' => $sessions],
        'media' => ['storage_path' => sys_get_temp_dir() . '/studio-keep-form-media-' . bin2hex(random_bytes(4))],
        'database' => ['host' => $host, 'port' => $port, 'name' => $database, 'user' => $dbUser, 'password' => $dbPassword]];
    file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export($config, true) . ";\n");
    $webPort = random_int(30001, 34000);
    $phpServer = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $webPort, '-t', $root . '/public'],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']], $pipes, $root);
    keep_check(is_resource($phpServer), 'local server starts');
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $webPort, $errorNo, $errorText, 0.1);
        if ($socket) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    keep_check($ready, 'local server answers');

    $jar = tempnam(sys_get_temp_dir(), 'studio-keep-form-jar-');
    $temp[] = $jar;
    $request = static function (string $page, string $method = 'GET', array $fields = []) use ($webPort, $jar): array {
        $curl = curl_init('http://127.0.0.1:' . $webPort . '/studio/?page=' . $page);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') { curl_setopt($curl, CURLOPT_POST, true); curl_setopt($curl, CURLOPT_POSTFIELDS, $fields); }
        $raw = (string)curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $size = (int)curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);
        return [$status, substr($raw, $size)];
    };
    $token = static function (string $body): string {
        if (!preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match)) throw new RuntimeException('CSRF token missing.');
        return $match[1];
    };

    [$status, $body] = $request('login');
    [$status] = $request('login', 'POST', ['csrf_token' => $token($body), 'email' => $email, 'password' => $password]);
    keep_check($status === 303, 'artist signs in');
    [$status, $body] = $request('artwork-new');
    keep_check($status === 200 && str_contains($body, 'Add an artwork'), 'Add an artwork opens');

    $sample = $root . '/public/assets/signup-samples/painting-01-main.webp';
    $sampleName = 'z-signature.webp';
    $note = 'A bronze figure facing a control panel, made after my father died.';
    $submit = static function (array $files) use ($request, $token, $note): array {
        [, $form] = $request('artwork-new');
        preg_match('/name="intake_key" value="([a-f0-9]{32})"/', $form, $key);
        $fields = ['csrf_token' => $token($form), 'intake_key' => $key[1] ?? '', 'category' => 'Sculpture',
            'title' => 'Control Figure Nine', 'year_created' => '2024', 'dimension_unit' => 'cm', 'height' => '61.5',
            'width' => '30', 'depth' => '22.5', 'medium_materials' => 'Bronze and steel', 'price' => '4800',
            'weight' => '12', 'weight_unit' => 'kg', 'concept_note' => $note, 'completion_mode' => 'manual', 'ai_consent' => '1'];
        $status = $request('artwork-new', 'POST', $fields + $files)[0];
        [$pageStatus, $page] = $request('artwork-new');
        return [$status, $pageStatus, $page];
    };
    $count = static fn(): int => (int)$GLOBALS['pdo']->query('SELECT COUNT(*) FROM artworks')->fetchColumn();
    $sequence = static fn(): int => (int)$GLOBALS['pdo']->query('SELECT COALESCE(MAX(`last_value`),0) FROM inventory_sequences')->fetchColumn();

    // 1. One of the app's sample pictures is refused.
    [$status, $pageStatus, $page] = $submit(['primary_image' => new CURLFile($sample, 'image/webp', $sampleName)]);
    keep_check($status === 303 && $pageStatus === 200, 'a refused sample picture returns to the form');
    keep_check(str_contains($page, 'z-signature.webp is one of the app') && str_contains($page, 'sample pictures. Remove it and add your pictures again.'), 'the message names the refused file');
    keep_check(str_contains($page, 'value="Control Figure Nine"'), 'title is kept');
    keep_check(str_contains($page, 'value="4800"'), 'price is kept');
    keep_check(str_contains($page, 'name="height" inputmode="decimal" value="61.5"') && str_contains($page, 'name="width" inputmode="decimal" value="30"') && str_contains($page, 'name="depth" inputmode="decimal" value="22.5"'), 'sizes are kept');
    keep_check(preg_match('/value="cm"[^>]*selected|selected[^>]*value="cm"/', $page) === 1, 'unit choice is kept');
    keep_check(preg_match('/value="Sculpture" checked/', $page) === 1, 'kind of work is kept');
    keep_check(str_contains($page, 'value="Bronze and steel"') && str_contains($page, 'name="weight" inputmode="decimal" value="12"'), 'materials and weight are kept');
    keep_check(str_contains($page, $note), 'the private note is kept');
    keep_check(!preg_match('/name="primary_image"[^>]*value=/', $page), 'the picture boxes stay empty');
    keep_check($count() === 0 && $sequence() === 0, 'nothing was saved and no inventory number was used');

    // 2. A second picture that is refused is named, even when the first one is fine.
    $own = imagecreatetruecolor(8, 8);
    imagefill($own, 0, 0, imagecolorallocate($own, 71, 93, 115));
    $ownPath = tempnam(sys_get_temp_dir(), 'studio-keep-form-own-') . '.png';
    $temp[] = $ownPath;
    imagepng($own, $ownPath);
    imagedestroy($own);
    $textPath = tempnam(sys_get_temp_dir(), 'studio-keep-form-text-');
    $temp[] = $textPath;
    file_put_contents($textPath, 'not a picture');
    [$status, $pageStatus, $page] = $submit([
        'primary_image' => new CURLFile($ownPath, 'image/png', 'front.png'),
        'additional_images[0]' => new CURLFile($textPath, 'application/pdf', 'invoice.pdf'),
    ]);
    keep_check($status === 303 && str_contains($page, 'invoice.pdf') && str_contains($page, 'value="Control Figure Nine"') && str_contains($page, $note), 'a wrong file type is named and the form is kept');
    keep_check($count() === 0 && $sequence() === 0, 'a wrong file type saves nothing');

    // 3. The same form still saves when the pictures are the artist\'s own.
    $status = $submit(['primary_image' => new CURLFile($ownPath, 'image/png', 'front.png')])[0];
    keep_check($status === 303 && $count() === 1 && $sequence() === 1, 'the artist\'s own picture saves as before');
    echo "Refused picture keeps the Add an artwork form test passed.\n";
} finally {
    if (is_resource($phpServer)) { proc_terminate($phpServer); foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe); proc_close($phpServer); }
    @unlink($configPath);
    foreach ($temp as $file) @unlink($file);
    @unlink($serverLog);
    if (is_dir($sessions)) { foreach (glob($sessions . '/*') ?: [] as $file) @unlink($file); @rmdir($sessions); }
    $serverDb->exec("DROP DATABASE IF EXISTS `{$database}`");
}
