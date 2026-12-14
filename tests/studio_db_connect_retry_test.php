<?php
declare(strict_types=1);
// Dec 2026: the server's daily automatic update restarts the database for a few
// seconds, and a visitor in that moment got the crash page (PDOException at the
// connect line on Nov 20 and Dec 9). db() now waits and retries a brief outage,
// and still fails at once on any real fault.
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/public/app/bootstrap.php';

function db_retry_fail(string $why): never { fwrite(STDERR, "FAIL: $why\n"); exit(1); }

function db_retry_error(int $code, string $text): PDOException
{
    $error = new PDOException("SQLSTATE[HY000] [$code] $text", $code);
    $error->errorInfo = ['HY000', $code, $text];
    return $error;
}

// 1. A real refused connection from pdo_mysql is recognised as a brief outage.
try {
    new PDO('mysql:host=127.0.0.1;port=1;dbname=none', 'nobody', 'nothing');
    db_retry_fail('a connection to a closed port unexpectedly worked');
} catch (PDOException $real) {
    if (!studio_db_error_is_brief_outage($real)) db_retry_fail('a refused connection was not treated as a brief outage: ' . $real->getMessage());
}

// 2. Database restarting for two tries, then back: the visitor gets a connection, no error.
$sleeps = [];
$tries = 0;
$pdo = studio_db_connect_with_retry(static function () use (&$tries): PDO {
    $tries++;
    if ($tries <= 2) throw db_retry_error(2002, 'Connection refused');
    return new PDO('sqlite::memory:');
}, static function (int $us) use (&$sleeps): void { $sleeps[] = $us; });
if (!$pdo instanceof PDO) db_retry_fail('no connection after the database came back');
if ($tries !== 3) db_retry_fail("expected 3 tries, got $tries");
if ($sleeps !== [500000, 1000000]) db_retry_fail('unexpected waits: ' . json_encode($sleeps));

// 3. Each brief-outage code is retried.
foreach ([1053, 2002, 2003, 2006, 2013] as $code) {
    if (!studio_db_error_is_brief_outage(db_retry_error($code, 'brief'))) db_retry_fail("code $code is not retried");
}
// Code only in the message still counts (some drivers leave errorInfo empty).
$messageOnly = new PDOException('SQLSTATE[HY000] [2002] No such file or directory');
if (!studio_db_error_is_brief_outage($messageOnly)) db_retry_fail('a 2002 named only in the message was not retried');

// 4. A real fault (wrong password, missing database, too many connections) fails at once, with no waiting.
foreach ([1045 => 'Access denied', 1049 => 'Unknown database', 1040 => 'Too many connections'] as $code => $text) {
    $sleeps = [];
    $tries = 0;
    try {
        studio_db_connect_with_retry(static function () use (&$tries, $code, $text): PDO {
            $tries++;
            throw db_retry_error($code, $text);
        }, static function (int $us) use (&$sleeps): void { $sleeps[] = $us; });
        db_retry_fail("code $code did not throw");
    } catch (PDOException $error) {
        if ($error->errorInfo[1] !== $code) db_retry_fail("code $code came back as a different error");
    }
    if ($tries !== 1 || $sleeps !== []) db_retry_fail("code $code was retried ($tries tries)");
}

// 5. A database that stays down gives up after about 8 seconds and throws the original error,
// so the crash page, the owner alert and self-repair still work for a real outage.
$sleeps = [];
$tries = 0;
try {
    studio_db_connect_with_retry(static function () use (&$tries): PDO {
        $tries++;
        throw db_retry_error(2002, 'Connection refused');
    }, static function (int $us) use (&$sleeps): void { $sleeps[] = $us; });
    db_retry_fail('a database that stays down did not throw');
} catch (PDOException $error) {
    if ($error->errorInfo[1] !== 2002) db_retry_fail('the final error is not the database error');
}
if ($tries !== 6) db_retry_fail("expected 6 tries before giving up, got $tries");
if (array_sum($sleeps) !== 8000000) db_retry_fail('total wait is not 8 seconds: ' . array_sum($sleeps));

// 6. Slow tries (an unreachable host waiting out its connect timeout) stop within the 10-second budget.
$sleeps = [];
$tries = 0;
$now = 0.0;
try {
    studio_db_connect_with_retry(static function () use (&$tries, &$now): PDO {
        $tries++;
        $now += 3.0; // each try waits out a 3-second connect timeout
        throw db_retry_error(2003, "Can't connect to MySQL server");
    }, static function (int $us) use (&$sleeps, &$now): void { $sleeps[] = $us; $now += $us / 1000000; }, [500, 1000, 1500, 2000, 3000], static function () use (&$now): float { return $now; });
    db_retry_fail('slow tries did not give up');
} catch (PDOException) {}
// No new try starts past the budget, so the worst case is the budget plus one 3-second connect timeout.
if ($now > 13.0) db_retry_fail("slow tries ran past the budget plus one connect timeout ($now s)");
if ($tries !== 3) db_retry_fail("expected 3 slow tries inside the budget, got $tries");

// 7. The real connect sets a per-try connect timeout.
if (!str_contains((string) file_get_contents(dirname(__DIR__) . '/public/app/bootstrap.php'), 'PDO::ATTR_TIMEOUT => 3,')) db_retry_fail('db() has no per-try connect timeout');

// 8. Other exceptions are never swallowed or retried.
$tries = 0;
try {
    studio_db_connect_with_retry(static function () use (&$tries): PDO { $tries++; throw new RuntimeException('not a database error'); }, static function (int $us): void {});
    db_retry_fail('a non-database error did not throw');
} catch (RuntimeException) {}
if ($tries !== 1) db_retry_fail('a non-database error was retried');

echo "PASS: studio database connect retry\n";
