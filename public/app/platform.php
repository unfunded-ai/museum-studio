<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Return every active studio membership for an authenticated identity.
 * The active tenant is selected separately and is never inferred by sorting.
 */
function studio_emergency_owner_bypass():bool
{
    return isset($_SESSION['mm_owner_access']['operator_id'])&&hash_equals('owner',(string)$_SESSION['mm_owner_access']['operator_id']);
}

function studio_memberships_for_user(int $userId): array
{
    if ($userId < 1 || !installed()) {
        return [];
    }

    $statement = db()->prepare(
        "SELECT s.id AS studio_id, s.name AS studio_name, s.slug AS studio_slug,
                s.account_kind, s.country_code, s.currency_code,
                m.role AS studio_role, m.version AS membership_version
         FROM studio_memberships m
         INNER JOIN studios s ON s.id = m.studio_id
         WHERE m.user_id = :user_id
           AND m.status = 'active'
           AND s.status = 'active'
         ORDER BY s.name, s.id"
    );
    $statement->execute(['user_id' => $userId]);
    $memberships=$statement->fetchAll();
    if(studio_emergency_owner_bypass()||!function_exists('account_emergency_access_denied'))return $memberships;
    return array_values(array_filter($memberships,static fn(array $membership):bool=>!account_emergency_access_denied(db(),(int)$membership['studio_id'])));
}

function active_studio_id(): int
{
    return max(0, (int) ($_SESSION['active_studio_id'] ?? 0));
}

function select_active_studio(int $userId, int $studioId): bool
{
    if ($userId < 1 || $studioId < 1) {
        return false;
    }

    $statement = db()->prepare(
        "SELECT 1
         FROM studio_memberships m
         INNER JOIN studios s ON s.id = m.studio_id
         WHERE m.user_id = :user_id
           AND m.studio_id = :studio_id
           AND m.status = 'active'
           AND s.status = 'active'
         LIMIT 1"
    );
    $statement->execute(['user_id' => $userId, 'studio_id' => $studioId]);
    if (!$statement->fetchColumn()) {
        return false;
    }
    if(!studio_emergency_owner_bypass()&&function_exists('account_emergency_access_denied')&&account_emergency_access_denied(db(),$studioId))return false;

    $_SESSION['active_studio_id'] = $studioId;
    $_SESSION['studio_id'] = $studioId;
    return true;
}

function clear_active_studio(): void
{
    unset($_SESSION['active_studio_id'], $_SESSION['studio_id']);
}

function role_capabilities(string $role): array
{
    return match ($role) {
        'owner' => ['*'],
        'admin' => [
            'studio.view', 'studio.manage', 'artworks.view', 'artworks.manage',
            'people.view', 'people.manage', 'sales.view', 'sales.manage',
            'settlements.view', 'settlements.manage', 'settlements.approve',
            'private_prices.view', 'private_prices.manage', 'lookbooks.view', 'lookbooks.manage',
            'gallery.view', 'gallery.manage', 'activity.view', 'staff.view', 'staff.manage',
        ],
        'manager' => [
            'studio.view', 'artworks.view', 'artworks.manage', 'people.view', 'people.manage',
            'sales.view', 'sales.manage', 'private_prices.view', 'private_prices.manage',
            'settlements.view', 'settlements.manage', 'settlements.approve',
            'lookbooks.view', 'lookbooks.manage', 'gallery.view', 'gallery.manage', 'activity.view',
        ],
        'registrar' => [
            'studio.view', 'artworks.view', 'artworks.manage', 'people.view',
            'lookbooks.view', 'lookbooks.manage', 'gallery.view', 'gallery.manage', 'activity.view',
        ],
        'sales' => [
            'studio.view', 'artworks.view', 'people.view', 'people.manage', 'sales.view', 'sales.manage',
            'private_prices.view', 'private_prices.manage', 'lookbooks.view', 'lookbooks.manage',
            'gallery.view', 'activity.view',
        ],
        'viewer' => [
            'studio.view', 'artworks.view', 'people.view', 'sales.view',
            'private_prices.view', 'lookbooks.view', 'gallery.view', 'activity.view',
        ],
        default => [],
    };
}

function user_can(array $user, string $capability): bool
{
    $capabilities = role_capabilities(strtolower((string) ($user['studio_role'] ?? '')));
    return in_array('*', $capabilities, true) || in_array($capability, $capabilities, true);
}

function require_capability(array $user, string $capability): void
{
    if (user_can($user, $capability)) {
        return;
    }
    http_response_code(403);
    exit('You do not have permission to do that.');
}

function enforce_page_capability(array $user, string $page, string $method): void
{
    $write = strtoupper($method) === 'POST';
    $capability = match ($page) {
        'artworks', 'artwork', 'artwork-edit', 'artwork-new', 'migrations' => $write ? 'artworks.manage' : 'artworks.view',
        'contacts' => $write ? 'people.manage' : 'people.view',
        'private-prices' => $write ? 'private_prices.manage' : 'private_prices.view',
        'sales', 'getting-paid' => $write ? 'sales.manage' : 'sales.view',
        'lookbooks' => $write ? 'lookbooks.manage' : 'lookbooks.view',
        'settings', 'account' => $write ? 'studio.manage' : 'studio.view',
        'gallery-home', 'gallery-artists', 'gallery-inventory', 'gallery-artist', 'gallery-area' => $write ? 'gallery.manage' : 'gallery.view',
        'gallery-sales', 'gallery-rental-contract', 'gallery-rental-contract-action' => $write ? 'sales.manage' : 'sales.view',
        'gallery-settlements' => $write ? 'settlements.manage' : 'settlements.view',
        // Print fair kit only reads artwork records (issue #759).
        'fair-kit' => 'artworks.view',
        default => 'studio.view',
    };
    require_capability($user, $capability);
}

function activity_request_id(): string
{
    static $requestId = null;
    if ($requestId === null) {
        $requestId = bin2hex(random_bytes(12));
    }
    return $requestId;
}

function insert_activity_event(
    PDO $pdo,
    string $type,
    ?int $userId,
    ?int $studioId,
    array $data = [],
    ?string $entityType = null,
    ?int $entityId = null
): void {
    $statement = $pdo->prepare(
        'INSERT INTO audit_log (
            studio_id, user_id, event_type, event_data, entity_type, entity_id,
            request_id, ip_address, created_at
         ) VALUES (
            :studio_id, :user_id, :event_type, :event_data, :entity_type, :entity_id,
            :request_id, :ip_address, :created_at
         )'
    );
    $statement->execute([
        'studio_id' => $studioId,
        'user_id' => $userId,
        'event_type' => $type,
        'event_data' => $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR),
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'request_id' => activity_request_id(),
        'ip_address' => client_ip(),
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

/**
 * Critical writes and their Activity Log entry commit together. A failed log
 * insert rolls the business write back instead of leaving untraceable state.
 */
function critical_command(
    array $user,
    string $eventType,
    callable $command,
    ?string $entityType = null
): mixed {
    $pdo = db();
    if ($pdo->inTransaction()) {
        throw new RuntimeException('A critical command cannot start inside another transaction.');
    }

    $pdo->beginTransaction();
    try {
        $result = $command($pdo);
        $entityId = is_int($result) ? $result : null;
        insert_activity_event(
            $pdo,
            $eventType,
            (int) $user['id'],
            (int) $user['studio_id'],
            $entityId === null ? [] : ['entity_id' => $entityId],
            $entityType,
            $entityId
        );
        $pdo->commit();
        return $result;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function claim_idempotency_key(array $user, string $commandType, string $key, string $fingerprint): ?array
{
    $key = trim($key);
    if ($key === '') {
        throw new InvalidArgumentException('An idempotency key is required.');
    }

    $pdo = db();
    $lookup = $pdo->prepare(
        'SELECT request_fingerprint, result_reference
         FROM idempotency_keys
         WHERE studio_id = :studio_id AND command_type = :command_type AND idempotency_key = :idempotency_key
         LIMIT 1'
    );
    $lookup->execute([
        'studio_id' => (int) $user['studio_id'],
        'command_type' => $commandType,
        'idempotency_key' => $key,
    ]);
    $existing = $lookup->fetch();
    if ($existing) {
        if (!hash_equals((string) $existing['request_fingerprint'], $fingerprint)) {
            throw new RuntimeException('That request key was already used for different data.');
        }
        return $existing;
    }

    $insert = $pdo->prepare(
        'INSERT INTO idempotency_keys (
            studio_id, user_id, command_type, idempotency_key, request_fingerprint,
            result_reference, created_at, expires_at
         ) VALUES (
            :studio_id, :user_id, :command_type, :idempotency_key, :request_fingerprint,
            NULL, :created_at, :expires_at
         )'
    );
    $insert->execute([
        'studio_id' => (int) $user['studio_id'],
        'user_id' => (int) $user['id'],
        'command_type' => $commandType,
        'idempotency_key' => $key,
        'request_fingerprint' => $fingerprint,
        'created_at' => gmdate('Y-m-d H:i:s'),
        'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
    ]);
    return null;
}

function complete_idempotency_key(array $user, string $commandType, string $key, string $resultReference): void
{
    $statement = db()->prepare(
        'UPDATE idempotency_keys
         SET result_reference = :result_reference
         WHERE studio_id = :studio_id AND command_type = :command_type AND idempotency_key = :idempotency_key'
    );
    $statement->execute([
        'result_reference' => $resultReference,
        'studio_id' => (int) $user['studio_id'],
        'command_type' => $commandType,
        'idempotency_key' => $key,
    ]);
}
