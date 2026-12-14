<?php
declare(strict_types=1);

require_once __DIR__ . '/import_image_validator.php';

function museum_import_normalized_path(string $path): string
{
    $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    return rtrim($normalized, DIRECTORY_SEPARATOR);
}

function museum_import_path_inside(string $root, string $candidate): bool
{
    $root = museum_import_normalized_path($root);
    $candidate = museum_import_normalized_path($candidate);
    $segments = preg_split('~[\\\\/]~', $candidate) ?: [];
    if (in_array('..', $segments, true)) return false;
    $comparisonRoot = DIRECTORY_SEPARATOR === '\\' ? strtolower($root) : $root;
    $comparisonCandidate = DIRECTORY_SEPARATOR === '\\' ? strtolower($candidate) : $candidate;
    return $comparisonCandidate === $comparisonRoot
        || str_starts_with($comparisonCandidate, $comparisonRoot . DIRECTORY_SEPARATOR);
}

/**
 * @param null|callable(string):bool $ownerOnlyInspector
 */
function museum_import_validate_private_root(string $configuredRoot, string $publicRoot, ?callable $ownerOnlyInspector = null): string
{
    if ($configuredRoot === '' || !is_dir($configuredRoot)) {
        throw new RuntimeException('The private import root is missing.');
    }
    $resolvedRoot = realpath($configuredRoot);
    $resolvedPublic = realpath($publicRoot);
    if (!is_string($resolvedRoot) || !is_string($resolvedPublic)) {
        throw new RuntimeException('The private import root could not be resolved.');
    }
    if (is_link($configuredRoot) || is_link($resolvedRoot)) {
        throw new RuntimeException('The private import root cannot be a link or reparse point.');
    }
    $configuredAbsolute = museum_import_normalized_path($configuredRoot);
    $resolvedNormalized = museum_import_normalized_path($resolvedRoot);
    $samePath = DIRECTORY_SEPARATOR === '\\'
        ? strcasecmp($configuredAbsolute, $resolvedNormalized) === 0
        : $configuredAbsolute === $resolvedNormalized;
    if (!$samePath) {
        throw new RuntimeException('The private import root cannot traverse a link or reparse point.');
    }
    if (museum_import_path_inside($resolvedPublic, $resolvedRoot)) {
        throw new RuntimeException('The private import root must remain outside the public web root.');
    }

    museum_import_assert_owner_only($resolvedRoot, $ownerOnlyInspector);
    return $resolvedRoot;
}

/** @param null|callable(string):bool $ownerOnlyInspector */
function museum_import_assert_owner_only(string $path, ?callable $ownerOnlyInspector = null): void
{
    if ($ownerOnlyInspector !== null) {
        $ownerOnly = $ownerOnlyInspector($path);
    } elseif (DIRECTORY_SEPARATOR === '\\') {
        $ownerOnly = false;
    } else {
        $permissions = fileperms($path);
        $ownerOnly = is_int($permissions) && (($permissions & 0077) === 0);
    }
    if (!$ownerOnly) throw new RuntimeException('Owner-only private import permissions could not be proven.');
}

/**
 * @param null|callable(string):void $afterOpenHook Test-only race injection hook.
 * @return array{handle:resource,stat:array<string|int,mixed>,resolved_path:string}
 */
function museum_import_open_verified_regular_file(string $path, ?callable $afterOpenHook = null): array
{
    if ($path === '' || is_link($path)) {
        throw new RuntimeException('Import source cannot be a link or reparse point.');
    }
    $before = @lstat($path);
    $resolved = @realpath($path);
    if (!is_array($before) || !is_string($resolved) || (($before['mode'] ?? 0) & 0170000) !== 0100000) {
        throw new RuntimeException('Import source must be a regular file.');
    }
    $normalizedInput = museum_import_normalized_path($path);
    $normalizedResolved = museum_import_normalized_path($resolved);
    $samePath = DIRECTORY_SEPARATOR === '\\'
        ? strcasecmp($normalizedInput, $normalizedResolved) === 0
        : $normalizedInput === $normalizedResolved;
    if (!$samePath) {
        throw new RuntimeException('Import source cannot traverse a link or reparse point.');
    }
    $handle = @fopen($resolved, 'rb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Import source could not be opened.');
    }
    try {
        if ($afterOpenHook !== null) $afterOpenHook($path);
        $opened = fstat($handle);
        clearstatcache(true, $path);
        $after = @lstat($path);
        if (!is_array($opened) || !is_array($after) || !museum_import_same_file_identity($before, $opened) || !museum_import_same_file_identity($opened, $after)) {
            throw new RuntimeException('Import source changed while it was being opened.');
        }
        return ['handle' => $handle, 'stat' => $opened, 'resolved_path' => $resolved];
    } catch (Throwable $exception) {
        fclose($handle);
        throw $exception;
    }
}

/** @param array<string|int,mixed> $left @param array<string|int,mixed> $right */
function museum_import_same_file_identity(array $left, array $right): bool
{
    foreach (['dev', 'ino', 'mode', 'size'] as $key) {
        if (!array_key_exists($key, $left) || !array_key_exists($key, $right) || (int) $left[$key] !== (int) $right[$key]) return false;
    }
    return true;
}

function museum_import_generated_media_name(string $sha256, int $sourceOrder, string $mimeType): string
{
    if (preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1 || $sourceOrder < 1 || $sourceOrder > 5000) {
        throw new InvalidArgumentException('Invalid staged media identity.');
    }
    $extension = match ($mimeType) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        default => throw new InvalidArgumentException('Unsupported staged media MIME type.'),
    };
    return sprintf('%04d-%s.%s', $sourceOrder, substr($sha256, 0, 32), $extension);
}

/**
 * @param null|callable(string):bool $ownerOnlyInspector
 * @param null|callable(string):void $afterOpenHook Test-only race injection hook.
 * @param null|callable():bool $secureMutationCapability
 * @return array{original:string,staged:string,mime:string,size:int,width:int,height:int,sha256:string,source_order:int}
 */
function museum_import_stage_local_image(
    string $sourcePath,
    string $originalName,
    string $configuredRoot,
    string $publicRoot,
    string $batchToken,
    int $sourceOrder,
    ?callable $ownerOnlyInspector = null,
    ?callable $afterOpenHook = null,
    ?callable $secureMutationCapability = null
): array {
    if (preg_match('/^[a-f0-9]{48,64}$/D', $batchToken) !== 1 || $sourceOrder < 1 || $sourceOrder > 5000) {
        throw new InvalidArgumentException('Invalid private staging identity.');
    }
    $root = museum_import_validate_private_root($configuredRoot, $publicRoot, $ownerOnlyInspector);
    if ($secureMutationCapability === null || $secureMutationCapability() !== true) {
        throw new RuntimeException('Secure no-follow path mutation support is not available; staging is closed.');
    }
    $batchDirectory = $root . DIRECTORY_SEPARATOR . $batchToken;
    museum_import_ensure_private_directory($root, $batchDirectory, $ownerOnlyInspector);
    museum_import_validate_private_subdirectory($root, $batchDirectory, $ownerOnlyInspector);

    $batchLock = museum_import_acquire_batch_lock($root, $batchToken, $ownerOnlyInspector);
    $source = null;
    $temporary = $batchDirectory . DIRECTORY_SEPARATOR . '.incoming-' . bin2hex(random_bytes(16));
    $destination = null;
    try {
        $opened = museum_import_open_verified_regular_file($sourcePath, $afterOpenHook);
        $source = $opened['handle'];
        if (museum_import_private_batch_bytes($batchDirectory) + (int)$opened['stat']['size'] > 512 * 1024 * 1024) {
            throw new InvalidArgumentException('Private import media exceeds the 512 MiB aggregate batch limit.');
        }
        $previousMask = umask(0077);
        try {$target = @fopen($temporary, 'xb');} finally {umask($previousMask);}
        if (!is_resource($target)) throw new RuntimeException('Private staging file could not be created.');
        museum_import_assert_owner_only($temporary, $ownerOnlyInspector);
        $copied = 0;
        $validationBytes = '';
        try {
            while (!feof($source)) {
                $chunk = fread($source, 1024 * 1024);
                if (!is_string($chunk)) throw new RuntimeException('Import source could not be read.');
                if ($chunk === '') continue;
                $copied += strlen($chunk);
                if ($copied > MUSEUM_IMPORT_IMAGE_MAX_BYTES) throw new InvalidArgumentException('Import image exceeds the 20 MB limit.');
                if (fwrite($target, $chunk) !== strlen($chunk)) throw new RuntimeException('Private staging write was incomplete.');
                $validationBytes .= $chunk;
            }
            if (!fflush($target)) throw new RuntimeException('Private staging file could not be flushed.');
            if (function_exists('fsync') && !fsync($target)) throw new RuntimeException('Private staging file could not be synchronized.');
        } finally {
            fclose($target);
        }
        fclose($source);
        $source = null;

        $slot = museum_import_acquire_decoder_slot($root, $ownerOnlyInspector);
        try {
            $validated = museum_import_validate_image_bytes($validationBytes);
        } finally {
            unset($validationBytes);
            museum_import_release_decoder_slot($slot);
        }
        $destinationName = museum_import_generated_media_name($validated['sha256'], $sourceOrder, $validated['mime_type']);
        $destination = $batchDirectory . DIRECTORY_SEPARATOR . $destinationName;
        if (file_exists($destination) || !rename($temporary, $destination)) {
            throw new RuntimeException('Validated private image could not be finalized atomically.');
        }
        museum_import_assert_owner_only($destination, $ownerOnlyInspector);
        $verified = museum_import_open_verified_regular_file($destination);
        $verifiedHash = museum_import_hash_open_handle($verified['handle']);
        fclose($verified['handle']);
        if ((int) $verified['stat']['size'] !== $validated['size'] || $verifiedHash !== $validated['sha256']) {
            throw new RuntimeException('Final staged image identity did not match validation.');
        }
        $safeOriginal = basename(str_replace("\0", '', $originalName));
        if (strlen($safeOriginal) > 255) $safeOriginal = substr($safeOriginal, 0, 255);
        return [
            'original' => $safeOriginal,
            'staged' => $destinationName,
            'mime' => $validated['mime_type'],
            'size' => $validated['size'],
            'width' => $validated['width'],
            'height' => $validated['height'],
            'sha256' => $validated['sha256'],
            'source_order' => $sourceOrder,
        ];
    } catch (Throwable $exception) {
        if (is_resource($source)) fclose($source);
        // Never pathname-delete from the web process. Any partial artifact stays
        // private for the privileged, handle-relative recovery worker.
        throw $exception;
    } finally {
        museum_import_release_decoder_slot($batchLock);
    }
}

/** @param array{size:mixed,sha256:mixed,mime:mixed,width:mixed,height:mixed} $expected @return resource */
function museum_import_open_expected_staged_image(string $path, array $expected)
{
    $size = (int)($expected['size'] ?? 0);
    $sha256 = (string)($expected['sha256'] ?? '');
    if ($size < 1 || $size > MUSEUM_IMPORT_IMAGE_MAX_BYTES || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
        throw new RuntimeException('Recorded staged media identity is invalid.');
    }
    $opened = museum_import_open_verified_regular_file($path);
    $handle = $opened['handle'];
    try {
        if ((int)$opened['stat']['size'] !== $size || museum_import_hash_open_handle($handle) !== $sha256) {
            throw new RuntimeException('Staged media identity changed after validation.');
        }
        rewind($handle);
        return $handle;
    } catch (Throwable $exception) {
        fclose($handle);
        throw $exception;
    }
}

/** @param resource $handle */
function museum_import_hash_open_handle($handle): string
{
    if (!is_resource($handle) || !rewind($handle)) throw new RuntimeException('Staged media handle could not be rewound.');
    $context = hash_init('sha256');
    $hashed = hash_update_stream($context, $handle);
    if (!is_int($hashed)) throw new RuntimeException('Staged media handle could not be hashed.');
    $digest = hash_final($context);
    if (!rewind($handle)) throw new RuntimeException('Staged media handle could not be rewound after hashing.');
    return $digest;
}

/** @return array{handle:resource,path:string} */
function museum_import_acquire_batch_lock(string $privateRoot, string $batchToken, ?callable $ownerOnlyInspector = null): array
{
    $lockDirectory = museum_import_normalized_path($privateRoot) . DIRECTORY_SEPARATOR . '.batch-locks';
    museum_import_ensure_private_directory($privateRoot, $lockDirectory, $ownerOnlyInspector);
    $path = $lockDirectory . DIRECTORY_SEPARATOR . $batchToken . '.lock';
    $handle = museum_import_open_verified_lock_file($path, $ownerOnlyInspector);
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new RuntimeException('Private import batch could not be locked.');
    }
    @chmod($path, 0600);
    return ['handle' => $handle, 'path' => $path];
}

function museum_import_private_batch_bytes(string $batchDirectory): int
{
    $total = 0;
    foreach (scandir($batchDirectory) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $batchDirectory . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Private import batch contains an unexpected entry.');
        }
        $size = filesize($path);
        if (!is_int($size) || $size < 0) throw new RuntimeException('Private import batch size could not be proven.');
        $total += $size;
        if ($total > 512 * 1024 * 1024) return $total;
    }
    return $total;
}

/** @param null|callable(string):bool $ownerOnlyInspector */
function museum_import_remove_private_batch(
    string $configuredRoot,
    string $publicRoot,
    string $batchToken,
    ?callable $ownerOnlyInspector = null,
    ?callable $afterValidationHook = null
): void {
    if (preg_match('/^[a-f0-9]{48,64}$/D', $batchToken) !== 1) {
        throw new InvalidArgumentException('Invalid private batch cleanup identity.');
    }
    $root = museum_import_validate_private_root($configuredRoot, $publicRoot, $ownerOnlyInspector);
    $batchDirectory = $root . DIRECTORY_SEPARATOR . $batchToken;
    if (!file_exists($batchDirectory)) return;
    $lock = museum_import_acquire_batch_lock($root, $batchToken, $ownerOnlyInspector);
    try {
        $before = museum_import_validate_cleanup_directory($root, $batchDirectory);
        museum_import_validate_cleanup_entries($batchDirectory);
        if ($afterValidationHook !== null) $afterValidationHook($batchDirectory);
        $quarantine = $root . DIRECTORY_SEPARATOR . '.deleting-' . $batchToken . '-' . bin2hex(random_bytes(8));
        if (!rename($batchDirectory, $quarantine)) {
            throw new RuntimeException('Private batch could not be atomically claimed for cleanup.');
        }
        $after = museum_import_validate_cleanup_directory($root, $quarantine);
        if (!museum_import_same_file_identity($before, $after)) {
            throw new RuntimeException('Private batch directory changed during cleanup.');
        }
        museum_import_validate_cleanup_entries($quarantine);
        // PHP lacks portable handle-relative no-follow deletion. The web process
        // therefore only atomically quarantines here; the bounded recovery worker
        // owns final deletion once it can provide stronger platform primitives.
    } finally {
        museum_import_release_decoder_slot($lock);
    }
}

/** @return array<string|int,mixed> */
function museum_import_validate_cleanup_directory(string $root, string $directory): array
{
    if (is_link($directory) || !is_dir($directory)) {
        throw new RuntimeException('Private batch cleanup refuses a link or non-directory.');
    }
    $resolved = realpath($directory);
    $lexical = museum_import_normalized_path($directory);
    if (!is_string($resolved) || !museum_import_path_inside($root, $resolved)) {
        throw new RuntimeException('Private batch cleanup escaped its configured root.');
    }
    $samePath = DIRECTORY_SEPARATOR === '\\' ? strcasecmp($lexical, museum_import_normalized_path($resolved)) === 0 : $lexical === museum_import_normalized_path($resolved);
    if (!$samePath) throw new RuntimeException('Private batch cleanup refuses a link or reparse point.');
    $identity = lstat($directory);
    if (!is_array($identity) || (($identity['mode'] ?? 0) & 0170000) !== 0040000) {
        throw new RuntimeException('Private batch cleanup identity could not be proven.');
    }
    return $identity;
}

function museum_import_validate_cleanup_entries(string $directory): void
{
    foreach (scandir($directory) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (preg_match('/^\d{4}-[a-f0-9]{32}\.(?:jpg|png|webp)$/D', $name) !== 1 || is_link($path) || !is_file($path)) {
            throw new RuntimeException('Private batch cleanup found an unexpected or linked entry.');
        }
    }
}

/** @param null|callable(string):bool $ownerOnlyInspector */
function museum_import_validate_private_subdirectory(string $root, string $directory, ?callable $ownerOnlyInspector = null): string
{
    if (is_link($directory) || !is_dir($directory)) throw new RuntimeException('Private import directory cannot be a link or reparse point.');
    $resolvedRoot = realpath($root);
    $resolved = realpath($directory);
    if (!is_string($resolvedRoot) || !is_string($resolved) || !museum_import_path_inside($resolvedRoot, $resolved)) {
        throw new RuntimeException('Private import directory escaped its configured root.');
    }
    $lexical = museum_import_normalized_path($directory);
    $canonical = museum_import_normalized_path($resolved);
    $samePath = DIRECTORY_SEPARATOR === '\\' ? strcasecmp($lexical, $canonical) === 0 : $lexical === $canonical;
    if (!$samePath) throw new RuntimeException('Private import directory cannot traverse a link or reparse point.');
    museum_import_assert_owner_only($resolved, $ownerOnlyInspector);
    return $resolved;
}

/** @param null|callable(string):bool $ownerOnlyInspector */
function museum_import_ensure_private_directory(string $root, string $directory, ?callable $ownerOnlyInspector = null): string
{
    if (!is_dir($directory)) {
        $previousMask = umask(0077);
        try {$created = mkdir($directory, 0700, false);} finally {umask($previousMask);}
        if (!$created && !is_dir($directory)) throw new RuntimeException('Private import directory could not be created.');
    }
    return museum_import_validate_private_subdirectory($root, $directory, $ownerOnlyInspector);
}

/** @param null|callable(string):bool $ownerOnlyInspector @return resource */
function museum_import_open_verified_lock_file(string $path, ?callable $ownerOnlyInspector = null)
{
    if (is_link($path)) throw new RuntimeException('Private import lock cannot be a link or reparse point.');
    if (file_exists($path)) {
        $before = lstat($path);
        $handle = @fopen($path, 'r+b');
    } else {
        $before = null;
        $previousMask = umask(0077);
        try {$handle = @fopen($path, 'x+b');} finally {umask($previousMask);}
    }
    if (!is_resource($handle)) throw new RuntimeException('Private import lock could not be opened.');
    $opened = fstat($handle);
    $after = lstat($path);
    if (!is_array($opened) || !is_array($after) || (($after['mode'] ?? 0) & 0170000) !== 0100000 || !museum_import_same_file_identity($opened, $after) || (is_array($before) && !museum_import_same_file_identity($before, $opened))) {
        fclose($handle);
        throw new RuntimeException('Private import lock identity could not be proven.');
    }
    museum_import_assert_owner_only($path, $ownerOnlyInspector);
    $final = lstat($path);
    if (!is_array($final) || !museum_import_same_file_identity($opened, $final)) {
        fclose($handle);
        throw new RuntimeException('Private import lock changed during permission verification.');
    }
    return $handle;
}

/** @return array{handle:resource,path:string} */
function museum_import_acquire_decoder_slot(string $privateRoot, ?callable $ownerOnlyInspector = null): array
{
    $slotDirectory = museum_import_normalized_path($privateRoot) . DIRECTORY_SEPARATOR . '.decoder-slots';
    museum_import_ensure_private_directory($privateRoot, $slotDirectory, $ownerOnlyInspector);
    for ($slot = 1; $slot <= 2; $slot++) {
        $path = $slotDirectory . DIRECTORY_SEPARATOR . "slot-{$slot}.lock";
        try {$handle = museum_import_open_verified_lock_file($path, $ownerOnlyInspector);} catch (RuntimeException) {continue;}
        if (flock($handle, LOCK_EX | LOCK_NB)) return ['handle' => $handle, 'path' => $path];
        fclose($handle);
    }
    throw new RuntimeException('Only two 256 MiB image decoder reservations may run concurrently (512 MiB aggregate).');
}

/** @param array{handle:resource,path:string} $slot */
function museum_import_release_decoder_slot(array $slot): void
{
    if (isset($slot['handle']) && is_resource($slot['handle'])) {
        flock($slot['handle'], LOCK_UN);
        fclose($slot['handle']);
    }
}
