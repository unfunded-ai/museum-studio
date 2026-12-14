<?php
declare(strict_types=1);

/*
 * Shared by tests/sale_outcomes_test.php and tests/page_health_test.php (issue #718).
 *
 * A fresh local test database, the real application booted against it, and the
 * real front controller served by PHP's own web server, so every page is
 * fetched exactly as a buyer's browser fetches it: same routing, same status
 * codes, same PHP warnings. Nothing here decides what a page shows; the app does.
 *
 * Like the other database-backed page tests, it writes public/app/config.local.php
 * for the length of the run and refuses to start when one already exists.
 */

const OUTCOMES_DATE_PATTERN = '/\b(?:(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]* \d{1,2}(?:, \d{4})?|\d{1,2}\.? (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\.?(?: \d{4})?|\d{1,2}[\/.-]\d{1,2}(?:[\/.-]\d{2,4})?)\b/';

/** @return array{pdo:PDO,base:string,root:string,log:string} */
function outcomes_start(string $suffix, array $serverEnv = []): array
{
    $root = dirname(__DIR__);
    $configPath = $root . '/public/app/config.local.php';
    if (is_file($configPath)) throw new RuntimeException('A clean checkout is required: public/app/config.local.php already exists.');
    $host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
    if (!in_array($host, ['127.0.0.1', 'localhost'], true)) throw new RuntimeException('Local test database only.');
    $port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
    $user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
    $password = getenv('STUDIO_TEST_DB_PASSWORD');
    if ($password === false) $password = 'root';
    $database = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test') . '_' . $suffix;
    if (!str_ends_with($database, '_' . $suffix)) throw new RuntimeException('Refusing an unscoped test database.');
    $server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $server->exec("DROP DATABASE IF EXISTS `$database`");
    $server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $config = ['installed' => true, 'app_key' => bin2hex(random_bytes(32)), 'sample_data' => ['enabled' => false],
        'database' => ['host' => $host, 'port' => $port, 'name' => $database, 'user' => $user, 'password' => $password]];
    file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export($config, true) . ";\n");

    $log = tempnam(sys_get_temp_dir(), 'outcomes-php-');
    $webPort = random_int(30001, 39000);
    $env = array_replace(getenv(), $serverEnv);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-d', 'error_reporting=' . E_ALL,
        '-S', '127.0.0.1:' . $webPort, '-t', $root . '/public'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $root, $env);
    if (!is_resource($process)) throw new RuntimeException('The PHP web server could not start.');
    register_shutdown_function(static function () use ($configPath, $database, $process, $server, $log): void {
        @proc_terminate($process);
        if (is_file($configPath) && str_contains((string) file_get_contents($configPath), "'" . $database . "'")) @unlink($configPath);
        try { $server->exec("DROP DATABASE IF EXISTS `$database`"); } catch (Throwable) {}
        @unlink($log);
    });
    foreach ($serverEnv as $key => $value) putenv($key . '=' . $value);
    require_once $root . '/public/app/bootstrap.php';
    for ($i = 0; $i < 100; $i++) { $socket = @fsockopen('127.0.0.1', $webPort, $errno, $error, 0.1); if ($socket) { fclose($socket); break; } usleep(100000); }
    return ['pdo' => db(), 'base' => 'http://127.0.0.1:' . $webPort . '/', 'root' => $root, 'log' => $log];
}

/** A studio in its free trial, set up by the signup's own code and past its setup steps. */
function outcomes_make_trial(PDO $pdo, int $studioId, string $name, string $country, string $currency, int $startedAt): void
{
    signup_initialize($pdo, $studioId, signup_options(['terms_accepted' => '1', 'display_name' => $name, 'country_code' => $country, 'currency' => $currency, 'payment' => 'none', 'samples' => 'no']));
    $state = studio_setting($studioId, 'signup_state');
    $state['stage'] = 5;
    $state['trial_started_at'] = $startedAt;
    $state['completed_at'] = $startedAt + 600;
    save_studio_setting($pdo, $studioId, 'signup_state', $state);
}

/** One request, as a browser makes it. @return array{0:int,1:string,2:list<string>} status, body, PHP warnings it caused */
function outcomes_get(array $env, string $query, string &$cookie = '', string $method = 'GET', array $form = []): array
{
    $before = (int) @filesize($env['log']);
    $headers = ['Connection: close', 'Host: 127.0.0.1'];
    if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
    if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $method === 'POST' ? http_build_query($form) : '', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
    $body = @file_get_contents($env['base'] . 'studio/?' . ltrim($query, '?'), false, $context);
    $response = $http_response_header ?? [];
    foreach ($response as $header) if (preg_match('/^Set-Cookie:\s*(studio_ops_session=[^;]+)/i', $header, $m)) $cookie = $m[1];
    preg_match('/\s(\d{3})\s?/', $response[0] ?? '', $status);
    clearstatcache(true, $env['log']);
    $logged = (string) @file_get_contents($env['log'], false, null, $before);
    $warnings = [];
    foreach (preg_split('/\R/', $logged) ?: [] as $line) {
        if (preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error):\s*(.*?)(?: in \/.*)?$/', $line, $w)) {
            $warnings[] = $w[1] . ': ' . preg_replace('/\d{2,}/', 'N', $w[2]);
        }
    }
    if (is_string($body) && preg_match_all('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>:\s*([^<]*)/', $body, $shown, PREG_SET_ORDER)) {
        foreach ($shown as $w) $warnings[] = $w[1] . ' on the page: ' . preg_replace('/\d{2,}/', 'N', trim($w[2]));
    }
    return [(int) ($status[1] ?? 0), (string) $body, array_values(array_unique($warnings))];
}

/** The visible text of the first element carrying a class. '' when there is none. */
function outcomes_text(string $html, string $class): string
{
    if (!preg_match('/<(\w+)[^>]*class="[^"]*\b' . preg_quote($class, '/') . '\b[^"]*"[^>]*>(.*?)<\/\1>/s', $html, $m)) return '';
    $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', $m[2])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** Compare with a committed baseline, or write it. Returns the plain-words differences. */
function outcomes_compare(string $baselinePath, array $now, callable $label, bool $write): array
{
    if ($write) {
        ksort($now);
        if (!is_dir(dirname($baselinePath))) mkdir(dirname($baselinePath), 0777, true);
        file_put_contents($baselinePath, json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        return [];
    }
    if (!is_file($baselinePath)) return ['No baseline at ' . basename($baselinePath) . '. Generate it from main with --write-baseline.'];
    $then = json_decode((string) file_get_contents($baselinePath), true, 64, JSON_THROW_ON_ERROR);
    $differences = [];
    foreach ($then as $key => $old) {
        if (!isset($now[$key])) { $differences[] = $label($key) . ': no longer checked (missing from this run)'; continue; }
        foreach ($old as $field => $value) {
            $new = $now[$key][$field] ?? null;
            if ($new !== $value) $differences[] = $label($key) . ': ' . str_replace('_', ' ', $field) . ' ' . outcomes_show($value) . ' → ' . outcomes_show($new);
        }
        foreach (array_diff_key($now[$key], $old) as $field => $value) $differences[] = $label($key) . ': new field ' . $field . ' = ' . outcomes_show($value);
    }
    foreach (array_diff_key($now, $then) as $key => $ignored) $differences[] = $label($key) . ': new case, not in the baseline';
    return $differences;
}

function outcomes_show(mixed $value): string
{
    if ($value === null) return '(nothing)';
    if (is_bool($value)) return $value ? 'yes' : 'no';
    if (is_array($value)) return $value === [] ? '(none)' : implode('; ', array_map('strval', $value));
    return $value === '' ? '(empty)' : (string) $value;
}

/** Print the result, write it to the GitHub check summary, and exit. */
function outcomes_report(string $title, array $differences, int $cases, bool $wrote, string $baseline): never
{
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if ($wrote) {
        echo "$title: wrote the baseline for $cases cases to $baseline\n";
        exit(0);
    }
    if ($differences === []) {
        echo "$title: OK ($cases cases match $baseline)\n";
        if ($summary) file_put_contents($summary, "## $title\n\nAll $cases cases match the baseline.\n", FILE_APPEND);
        exit(0);
    }
    echo "$title: " . count($differences) . " difference(s) from $baseline\n";
    foreach ($differences as $line) {
        echo "  - $line\n";
        echo '::error title=' . $title . ' changed::' . str_replace(["%", "\r", "\n"], ['%25', '%0D', '%0A'], $line) . "\n";
    }
    echo "\nIf every change above is intended, run this test with --write-baseline, commit the new baseline,\n";
    echo "and list each changed line in plain words in the pull request. The baseline is under tests/, so the owner approves it.\n";
    if ($summary) {
        file_put_contents($summary, "## $title\n\n" . count($differences) . " difference(s) from the baseline:\n\n"
            . implode('', array_map(static fn (string $l): string => "- $l\n", $differences))
            . "\nIf intended: run with `--write-baseline`, commit it, and list every changed line in the pull request. the owner approves baseline changes.\n", FILE_APPEND);
    }
    exit(1);
}
