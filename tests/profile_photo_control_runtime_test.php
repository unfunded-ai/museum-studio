<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

final class ProfilePhotoTestStatement
{
    public function execute(array $params = []): bool { return true; }
    public function fetchColumn(): int { return 0; }
}

final class ProfilePhotoTestDatabase
{
    public function prepare(string $sql): ProfilePhotoTestStatement { return new ProfilePhotoTestStatement(); }
}

function db(): ProfilePhotoTestDatabase
{
    static $database;
    return $database ??= new ProfilePhotoTestDatabase();
}

function studio_setting(int $studioId, string $key, mixed $default = ''): mixed
{
    $values = [
        'public_artist_name' => 'Alex Rowan',
        'profile_city' => 'Los Angeles',
        'profile_country' => 'USA',
        'profile_photo_path' => 'uploads/42/profile/portrait.jpg',
    ];
    return $values[$key] ?? $default;
}

function drawer_return_current(): string { return 'dashboard'; }
function drawer_current_url(array $params = []): string { return '/?' . http_build_query($params); }
function is_https(): bool { return true; }
function public_studio_link(string $page, array $params = []): string { return '/?' . http_build_query(['page' => $page] + $params); }
function url(string $page, array $params = []): string { return '/?' . http_build_query(['page' => $page] + $params); }
function csrf_field(): string { return '<input type="hidden" name="_token" value="test">'; }
function icon(string $name): string { return ''; }
function field_help(string $body, string $label = ''): string { return ''; }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'studio.example.com';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require dirname(__DIR__) . '/public/app/settings_approved.php';

$user = [
    'id' => 7,
    'studio_id' => 42,
    'display_name' => 'Alex Rowan',
    'studio_name' => 'John Smith Studio',
    'email' => 'owner@example.com',
];

ob_start();
render_settings_drawer($user, 'profile');
$html = (string) ob_get_clean();

$fail = static function (string $message): never {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
};

if (!str_contains($html, 'enctype="multipart/form-data"')) {
    $fail('Settings form cannot transmit a selected profile photo.');
}

if (!preg_match('~<input[^>]+data-profile-photo-input[^>]+type="file"[^>]+name="profile_photo"[^>]*>~', $html)) {
    $fail('The profile photo control is not a real file input.');
}

if (!preg_match('~<label[^>]+set-photo-action[^>]*>.*?Change photo.*?</label>~s', $html, $control)) {
    $fail('A saved profile photo has no Change photo action.');
}

if (str_contains($control[0], 'disabled')) {
    $fail('The Change photo action is still disabled.');
}

if (!str_contains($html, 'src="/uploads/42/profile/portrait.jpg"') || !str_contains($html, 'alt="Alex Rowan"')) {
    $fail('The saved profile photo is not rendered back to the artist.');
}

if (!str_contains($html, 'then Save changes')) {
    $fail('The upload control does not explain how to keep the selected photo.');
}

if (!preg_match('~<button[^>]+name="remove_profile_photo"[^>]+value="1"[^>]*>\s*Remove photo\s*</button>~s', $html)) {
    $fail('A saved profile photo has no Remove photo action.');
}

if (!str_contains($html, 'It is not shown publicly unless you choose to add it to a Website page.')) {
    $fail('The profile screen does not explain whether or where the photo is published.');
}

fwrite(STDOUT, "PASS: Settings renders clear add, change and remove profile-photo controls.\n");
