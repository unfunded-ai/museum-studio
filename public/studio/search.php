<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/search.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Search only accepts GET requests.'], JSON_UNESCAPED_SLASHES);
    exit;
}

$user = current_user();
if ($user === null) {
    http_response_code(401);
    echo json_encode(['error' => 'Your session has ended. Sign in again to search.'], JSON_UNESCAPED_SLASHES);
    exit;
}

$query = trim((string) ($_GET['q'] ?? ''));
$scope = trim((string) ($_GET['scope'] ?? 'everything'));
$contextType = trim((string) ($_GET['context_type'] ?? ''));
$contextId = max(0, (int) ($_GET['context_id'] ?? 0));

if (strlen($query) > 240) {
    $query = substr($query, 0, 240);
}

$context = [];
if ($contextType === 'artwork' && $contextId > 0) {
    // Context is only a ranking hint. Prove ownership before the hint is used.
    $owned = get_artwork((int) $user['studio_id'], $contextId);
    if ($owned) {
        $context = ['type' => 'artwork', 'id' => $contextId];
    }
}

try {
    // MySQL JSON text uses utf8mb4_bin. The artwork search deliberately folds
    // the JSON keywords field into the same LIKE expression as normal text.
    // Native prepared statements otherwise send the pattern/ESCAPE literals in
    // the connection's default collation, which can make every lexical search
    // fail with an illegal-mix-of-collations error. Keep this endpoint-local
    // connection aligned with the JSON text before preparing Search queries.
    db()->exec("SET collation_connection = 'utf8mb4_bin'");

    $result = studio_search($user, $query, $scope, $context);
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    error_log('Museum.Studio search error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Search could not finish. Try again.'], JSON_UNESCAPED_SLASHES);
}
