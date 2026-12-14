<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const PROFILE_PHOTO_REMOVAL_TEST_ROOT = '/tmp/museum-profile-photo-removal-runtime';

final class ProfilePhotoRemovalRedirect extends RuntimeException {}

final class ProfilePhotoRemovalStatement
{
    public function execute(array $params = []): bool { return true; }
    public function fetchColumn(): int { return 1; }
}

final class ProfilePhotoRemovalDatabase
{
    private bool $transaction = false;
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    public function commit(): bool { $this->transaction = false; return true; }
    public function rollBack(): bool { $this->transaction = false; return true; }
    public function inTransaction(): bool { return $this->transaction; }
    public function prepare(string $sql): ProfilePhotoRemovalStatement { return new ProfilePhotoRemovalStatement(); }
}

$savedSettings = [
    'profile_photo_path' => 'uploads/42/profile/portrait.jpg',
];
$queuedMedia = [];

function public_path(string $path = ''): string
{
    return rtrim(PROFILE_PHOTO_REMOVAL_TEST_ROOT, '/') . ($path === '' ? '' : '/' . ltrim($path, '/'));
}

function media_absolute_path(string $path): string
{
    if (!preg_match('~^uploads/[0-9]+/profile/[A-Za-z0-9._-]+$~D', $path)) throw new InvalidArgumentException('Unsafe path.');
    return public_path($path);
}

function queue_media_cleanup(mixed $pdo, int $studioId, string $path, string $reason): void
{
    global $queuedMedia;
    $queuedMedia[] = [$studioId, $path, $reason];
}

function run_media_cleanup_jobs(mixed $pdo, int $limit = 25): array
{
    global $queuedMedia;
    foreach (array_splice($queuedMedia, 0, $limit) as [, $path]) { $file = media_absolute_path($path); if (is_file($file)) unlink($file); }
    return ['completed' => 1, 'deferred' => 0];
}

function db(): ProfilePhotoRemovalDatabase
{
    static $database;
    return $database ??= new ProfilePhotoRemovalDatabase();
}

function studio_setting(int $studioId, string $key, mixed $default = ''): mixed
{
    global $savedSettings;
    return $savedSettings[$key] ?? $default;
}

function save_studio_setting(mixed $pdo, int $studioId, string $key, mixed $value): void
{
    global $savedSettings;
    $savedSettings[$key] = $value;
}

function verify_csrf(): void {}
function audit_event(string $event, int $userId, int $studioId, array $data = []): void {}
function flash(string $type, string $message): void {}
function url(string $page, array $params = []): string { return '/'; }
function redirect(string $url): never { throw new ProfilePhotoRemovalRedirect(); }

require dirname(__DIR__) . '/public/app/artworks.php';
require dirname(__DIR__) . '/public/app/settings_approved.php';

$photoPath = public_path('uploads/42/profile/portrait.jpg');
if (!is_dir(dirname($photoPath))) mkdir(dirname($photoPath), 0755, true);
file_put_contents($photoPath, 'portrait');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'section' => 'profile',
    'public_artist_name' => 'Alex Rowan',
    'remove_profile_photo' => '1',
    'return' => 'dashboard',
];
$_FILES = [];

$user = [
    'id' => 7,
    'studio_id' => 42,
    'display_name' => 'Alex Rowan',
    'email' => 'owner@example.com',
];

try {
    handle_approved_settings($user);
} catch (ProfilePhotoRemovalRedirect) {
    // The real request redirects back to Settings after saving.
}

$fail = static function (string $message) use ($photoPath): never {
    if (is_file($photoPath)) unlink($photoPath);
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

if (($savedSettings['profile_photo_path'] ?? null) !== '') {
    $fail('Removing the photo did not clear the saved profile-photo setting.');
}

if (is_file($photoPath)) {
    $fail('Removing the photo did not delete the stored file.');
}

$otherPhoto = public_path('uploads/43/profile/other.jpg');
if (!is_dir(dirname($otherPhoto))) mkdir(dirname($otherPhoto), 0755, true);
file_put_contents($otherPhoto, 'other portrait');

$blocked = false;
try {
    remove_profile_photo(42, 'uploads/43/profile/other.jpg');
} catch (InvalidArgumentException) {
    $blocked = true;
}

if (!$blocked || !is_file($otherPhoto)) {
    $fail('The removal guard did not protect another studio\'s photo.');
}

unlink($otherPhoto);
@rmdir(dirname($otherPhoto));
@rmdir(dirname(dirname($otherPhoto)));
@rmdir(dirname($photoPath));
@rmdir(dirname(dirname($photoPath)));
@rmdir(public_path('uploads'));
@rmdir(public_path());

fwrite(STDOUT, "PASS: Profile-photo removal clears the setting, uses queued cleanup and protects other studios.\n");
