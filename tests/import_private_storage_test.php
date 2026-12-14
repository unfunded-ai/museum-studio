<?php
declare(strict_types=1);

function private_storage_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$module = __DIR__ . '/../public/app/import_private_storage.php';
private_storage_check(is_file($module), 'private import storage module must exist');
require_once $module;
require_once __DIR__ . '/../public/app/import_image_validator.php';

function private_png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function private_png(): string
{
    return "\x89PNG\r\n\x1a\n"
        . private_png_chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
        . private_png_chunk('IDAT', gzcompress("\x00\x00\x00\x00\xFF", 9))
        . private_png_chunk('IEND', '');
}

$sandbox = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'museum-private-' . bin2hex(random_bytes(8));
$publicRoot = $sandbox . DIRECTORY_SEPARATOR . 'public';
$privateRoot = $sandbox . DIRECTORY_SEPARATOR . 'private-imports';
$sourceRoot = $sandbox . DIRECTORY_SEPARATOR . 'source';
mkdir($publicRoot, 0700, true);
mkdir($privateRoot, 0700, true);
mkdir($sourceRoot, 0700, true);

$inspectedOwnerOnlyPaths = [];
$ownerOnly = static function (string $path) use (&$inspectedOwnerOnlyPaths): bool {
    $inspectedOwnerOnlyPaths[] = realpath($path) ?: $path;
    return file_exists($path);
};
try {
    private_storage_check(
        museum_import_validate_private_root($privateRoot, $publicRoot, $ownerOnly) === realpath($privateRoot),
        'sibling owner-only private root must validate'
    );

    foreach ([$publicRoot, $publicRoot . DIRECTORY_SEPARATOR . 'imports'] as $unsafeRoot) {
        if (!is_dir($unsafeRoot)) mkdir($unsafeRoot, 0700, true);
        $blocked = false;
        try {
            museum_import_validate_private_root($unsafeRoot, $publicRoot, $ownerOnly);
        } catch (RuntimeException $exception) {
            $blocked = str_contains($exception->getMessage(), 'web root');
        }
        private_storage_check($blocked, 'private storage must reject the public web root and descendants');
    }

    $unsupportedPermissions = false;
    try {
        museum_import_validate_private_root($privateRoot, $publicRoot, static fn (string $path): bool => false);
    } catch (RuntimeException $exception) {
        $unsupportedPermissions = str_contains($exception->getMessage(), 'permissions');
    }
    private_storage_check($unsupportedPermissions, 'private storage must fail closed when owner-only permissions cannot be proven');

    private_storage_check(museum_import_path_inside($privateRoot, $privateRoot . DIRECTORY_SEPARATOR . 'batch' . DIRECTORY_SEPARATOR . 'file'), 'generated child path must remain confined');
    private_storage_check(!museum_import_path_inside($privateRoot, $privateRoot . '-escape' . DIRECTORY_SEPARATOR . 'file'), 'prefix-confusable sibling path must not pass confinement');

    $name = museum_import_generated_media_name(str_repeat('a', 64), 3, 'image/png');
    private_storage_check($name === '0003-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png', 'generated media name must contain only order, bounded hash and MIME-derived extension');
    private_storage_check(str_starts_with(museum_import_generated_media_name(str_repeat('b', 64), 5000, 'image/jpeg'), '5000-'), 'generated media identity must support the full 5,000-image batch ceiling');

    $badMime = false;
    try {
        museum_import_generated_media_name(str_repeat('a', 64), 1, 'image/svg+xml');
    } catch (InvalidArgumentException) {
        $badMime = true;
    }
    private_storage_check($badMime, 'generated media names must reject unsupported MIME types');

    $source = $sourceRoot . DIRECTORY_SEPARATOR . 'provider-controlled-evil.png';
    file_put_contents($source, private_png());
    $batchToken = str_repeat('b', 48);
    $noFollowBlocked = false;
    try {
        museum_import_stage_local_image($source, basename($source), $privateRoot, $publicRoot, $batchToken, 2, $ownerOnly);
    } catch (RuntimeException $exception) {
        $noFollowBlocked = str_contains($exception->getMessage(), 'no-follow');
    }
    private_storage_check($noFollowBlocked, 'web staging must fail closed unless no-follow path mutation support is proven');
    $secureMutationCapability = static fn (): bool => true;
    $staged = museum_import_stage_local_image($source, basename($source), $privateRoot, $publicRoot, $batchToken, 2, $ownerOnly, null, $secureMutationCapability);
    private_storage_check(($staged['original'] ?? '') === basename($source), 'original source name may be retained only as untrusted metadata');
    private_storage_check(($staged['staged'] ?? '') === '0002-' . substr(hash('sha256', private_png()), 0, 32) . '.png', 'staged filename must be generated from order, validated hash and MIME');
    $stagedPath = $privateRoot . DIRECTORY_SEPARATOR . $batchToken . DIRECTORY_SEPARATOR . $staged['staged'];
    private_storage_check(is_file($stagedPath), 'validated image must be staged beneath the private batch root');
    private_storage_check(in_array(realpath($stagedPath), $inspectedOwnerOnlyPaths, true), 'owner-only permissions must be proven for the finalized staged file');
    private_storage_check(!str_contains($staged['staged'], 'provider-controlled'), 'provider filename must never control the stored path');
    if (DIRECTORY_SEPARATOR !== '\\') {
        private_storage_check(((fileperms($stagedPath) ?: 0) & 0077) === 0, 'staged file must be owner-only');
    }
    $expectedHandle = museum_import_open_expected_staged_image($stagedPath, $staged);
    private_storage_check(is_resource($expectedHandle), 'unchanged staged media must reopen through one verified handle');
    fclose($expectedHandle);
    file_put_contents($stagedPath, 'replacement', FILE_APPEND);
    $replacementBlocked = false;
    try {
        museum_import_open_expected_staged_image($stagedPath, $staged);
    } catch (RuntimeException $exception) {
        $replacementBlocked = str_contains($exception->getMessage(), 'identity')
            || str_contains($exception->getMessage(), 'changed');
    }
    private_storage_check($replacementBlocked, 'staged media replacement before commit must be rejected');
    file_put_contents($stagedPath, private_png());

    $slots = [];
    $slots[] = museum_import_acquire_decoder_slot($privateRoot, $ownerOnly);
    $slots[] = museum_import_acquire_decoder_slot($privateRoot, $ownerOnly);
    $thirdBlocked = false;
    try {
        museum_import_acquire_decoder_slot($privateRoot, $ownerOnly);
    } catch (RuntimeException $exception) {
        $thirdBlocked = str_contains($exception->getMessage(), 'two');
    }
    private_storage_check($thirdBlocked, 'global decoder semaphore must allow only two 256 MiB reservations');
    foreach ($slots as $slot) museum_import_release_decoder_slot($slot);

    $reservation = $privateRoot . DIRECTORY_SEPARATOR . $batchToken . DIRECTORY_SEPARATOR . 'existing-reservation.bin';
    $reservationHandle = fopen($reservation, 'w+b');
    private_storage_check(is_resource($reservationHandle) && ftruncate($reservationHandle, 512 * 1024 * 1024), 'sparse batch reservation fixture must be created');
    fclose($reservationHandle);
    $batchLimitBlocked = false;
    try {
        museum_import_stage_local_image($source, basename($source), $privateRoot, $publicRoot, $batchToken, 3, $ownerOnly, null, $secureMutationCapability);
    } catch (InvalidArgumentException $exception) {
        $batchLimitBlocked = str_contains($exception->getMessage(), '512 MiB');
    }
    private_storage_check($batchLimitBlocked, 'private staging must enforce the 512 MiB aggregate batch ceiling');
    @unlink($reservation);

    $swapSource = $sourceRoot . DIRECTORY_SEPARATOR . 'swap.png';
    file_put_contents($swapSource, private_png());
    $swapBlocked = false;
    try {
        museum_import_open_verified_regular_file($swapSource, static function (string $path): void {
            file_put_contents($path, 'replacement', FILE_APPEND);
        });
    } catch (RuntimeException $exception) {
        $swapBlocked = str_contains($exception->getMessage(), 'changed');
    }
    private_storage_check($swapBlocked, 'post-open source identity swap must be rejected');

    $linkPath = $sourceRoot . DIRECTORY_SEPARATOR . 'linked.png';
    if (@symlink($source, $linkPath)) {
        $linkBlocked = false;
        try {
            museum_import_open_verified_regular_file($linkPath);
        } catch (RuntimeException $exception) {
            $linkBlocked = str_contains($exception->getMessage(), 'link');
        }
        private_storage_check($linkBlocked, 'linked source images must be rejected');
        @unlink($linkPath);
    }

    $cleanupToken = str_repeat('c', 48);
    $cleanupDirectory = $privateRoot . DIRECTORY_SEPARATOR . $cleanupToken;
    mkdir($cleanupDirectory, 0700);
    file_put_contents($cleanupDirectory . DIRECTORY_SEPARATOR . '0001-' . str_repeat('a', 32) . '.png', private_png());
    museum_import_remove_private_batch($privateRoot, $publicRoot, $cleanupToken, $ownerOnly);
    private_storage_check(!file_exists($cleanupDirectory), 'confined cleanup must remove an expected private batch');
    $retiredBatches = glob($privateRoot . DIRECTORY_SEPARATOR . '.deleting-' . $cleanupToken . '-*') ?: [];
    private_storage_check(count($retiredBatches) === 1, 'web cleanup must atomically quarantine rather than path-delete private media');
    foreach (scandir($retiredBatches[0]) ?: [] as $name) if ($name !== '.' && $name !== '..') @unlink($retiredBatches[0] . DIRECTORY_SEPARATOR . $name);
    @rmdir($retiredBatches[0]);

    $unsafeCleanupToken = str_repeat('d', 48);
    $unsafeCleanupDirectory = $privateRoot . DIRECTORY_SEPARATOR . $unsafeCleanupToken;
    $outsideDirectory = $sandbox . DIRECTORY_SEPARATOR . 'outside-sentinel';
    mkdir($unsafeCleanupDirectory, 0700);
    mkdir($outsideDirectory, 0700);
    $sentinel = $outsideDirectory . DIRECTORY_SEPARATOR . 'never-delete.txt';
    file_put_contents($sentinel, 'preserve');
    $unsafeEntry = $unsafeCleanupDirectory . DIRECTORY_SEPARATOR . 'unexpected-directory';
    if (!@symlink($outsideDirectory, $unsafeEntry)) mkdir($unsafeEntry, 0700);
    $unsafeCleanupBlocked = false;
    try {
        museum_import_remove_private_batch($privateRoot, $publicRoot, $unsafeCleanupToken, $ownerOnly);
    } catch (RuntimeException $exception) {
        $unsafeCleanupBlocked = str_contains($exception->getMessage(), 'unexpected') || str_contains($exception->getMessage(), 'link');
    }
    private_storage_check($unsafeCleanupBlocked, 'cleanup must fail closed on a linked, junction-like, or unexpected directory entry');
    private_storage_check(file_get_contents($sentinel) === 'preserve', 'cleanup must preserve a sentinel outside the private import root');
    if (is_link($unsafeEntry)) @unlink($unsafeEntry); else @rmdir($unsafeEntry);
    @rmdir($unsafeCleanupDirectory);
    @unlink($sentinel);
    @rmdir($outsideDirectory);

    $raceToken = str_repeat('e', 48);
    $raceDirectory = $privateRoot . DIRECTORY_SEPARATOR . $raceToken;
    $raceBackup = $privateRoot . DIRECTORY_SEPARATOR . '.race-backup';
    mkdir($raceDirectory, 0700);
    file_put_contents($raceDirectory . DIRECTORY_SEPARATOR . '0001-' . str_repeat('e', 32) . '.png', private_png());
    $raceBlocked = false;
    try {
        museum_import_remove_private_batch($privateRoot, $publicRoot, $raceToken, $ownerOnly, static function (string $path) use ($raceBackup): void {
            rename($path, $raceBackup);
            mkdir($path, 0700);
            file_put_contents($path . DIRECTORY_SEPARATOR . '0002-' . str_repeat('f', 32) . '.png', 'external-sentinel');
        });
    } catch (RuntimeException $exception) {
        $raceBlocked = str_contains($exception->getMessage(), 'changed');
    }
    private_storage_check($raceBlocked, 'cleanup must detect a real parent-directory identity swap before unlink');
    $raceSentinels = glob($privateRoot . DIRECTORY_SEPARATOR . '.deleting-' . $raceToken . '-*' . DIRECTORY_SEPARATOR . '*.png') ?: [];
    private_storage_check(count($raceSentinels) === 1 && file_get_contents($raceSentinels[0]) === 'external-sentinel', 'cleanup race must preserve the swapped sentinel');
    foreach ($raceSentinels as $raceSentinel) @unlink($raceSentinel);
    foreach (glob($privateRoot . DIRECTORY_SEPARATOR . '.deleting-' . $raceToken . '-*') ?: [] as $quarantineDirectory) @rmdir($quarantineDirectory);
    foreach (scandir($raceBackup) ?: [] as $name) if ($name !== '.' && $name !== '..') @unlink($raceBackup . DIRECTORY_SEPARATOR . $name);
    @rmdir($raceBackup);
} finally {
    $batchDirectory = $privateRoot . DIRECTORY_SEPARATOR . str_repeat('b', 48);
    if (is_dir($batchDirectory)) {
        foreach (scandir($batchDirectory) ?: [] as $name) if ($name !== '.' && $name !== '..') @unlink($batchDirectory . DIRECTORY_SEPARATOR . $name);
        @rmdir($batchDirectory);
    }
    $slotDirectory = $privateRoot . DIRECTORY_SEPARATOR . '.decoder-slots';
    if (is_dir($slotDirectory)) {
        foreach (scandir($slotDirectory) ?: [] as $name) if ($name !== '.' && $name !== '..') @unlink($slotDirectory . DIRECTORY_SEPARATOR . $name);
        @rmdir($slotDirectory);
    }
    $batchLockDirectory = $privateRoot . DIRECTORY_SEPARATOR . '.batch-locks';
    if (is_dir($batchLockDirectory)) {
        foreach (scandir($batchLockDirectory) ?: [] as $name) if ($name !== '.' && $name !== '..') @unlink($batchLockDirectory . DIRECTORY_SEPARATOR . $name);
        @rmdir($batchLockDirectory);
    }
    foreach (scandir($sourceRoot) ?: [] as $name) if ($name !== '.' && $name !== '..') @unlink($sourceRoot . DIRECTORY_SEPARATOR . $name);
    @rmdir($publicRoot . DIRECTORY_SEPARATOR . 'imports');
    @rmdir($publicRoot);
    @rmdir($privateRoot);
    @rmdir($sourceRoot);
    @rmdir($sandbox);
}

fwrite(STDOUT, "Secure import private-storage boundary passed.\n");
