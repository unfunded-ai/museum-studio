<?php

declare(strict_types=1);

// No STUDIO_OPS guard on purpose: the crash page loads this before bootstrap.
// The file only defines functions and prints nothing.

/**
 * The one private data folder.
 *
 * Everything the app keeps out of public view (sign-in sessions, original
 * photos, website photos and logos, imports, crash reports, the page cache)
 * lives in ONE folder that sits next to the website folder, not inside it:
 *
 *   /home/you/public_html          <- the website folder (what you upload)
 *   /home/you/museum-studio-data   <- this private data folder
 *
 * The folder is created on first use and shielded with a ".htaccess" that
 * refuses all web requests and an empty "index.html", so even a host that
 * were to serve it would show nothing. To keep it somewhere else, set
 * 'storage' => ['private_root' => '/some/folder'] in config.local.php.
 */
function private_data_root(): string
{
    $configured = function_exists('config') ? trim((string) config('storage.private_root', '')) : '';
    if ($configured === '') {
        $site = function_exists('public_path') ? public_path() : dirname(__DIR__);
        $configured = dirname($site) . '/museum-studio-data';
    }
    return rtrim($configured, '/\\');
}

/** Write the shield files into the root. Never throws; a page must not break over this. */
function private_data_write_shield(string $root): void
{
    $htaccess = $root . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    $index = $root . '/index.html';
    if (!is_file($index)) {
        @file_put_contents($index, '');
    }
}

/**
 * The full path of something inside the private data folder. Creates the
 * folder (and shields it) the first time, and re-shields it on any request
 * where the shield files have gone missing.
 */
function private_data_path(string $sub = ''): string
{
    static $checked = [];
    $root = private_data_root();
    if (!isset($checked[$root])) {
        if (!is_dir($root)) {
            @mkdir($root, 0755, true);
        }
        if (is_dir($root)) {
            private_data_write_shield($root);
            $checked[$root] = true;
        }
    } elseif (!is_file($root . '/.htaccess') || !is_file($root . '/index.html')) {
        // Cheap re-check for long-running processes: two is_file calls.
        if (is_dir($root)) {
            private_data_write_shield($root);
        }
    }
    $sub = trim(str_replace('\\', '/', $sub), '/');
    return $sub === '' ? $root : $root . '/' . $sub;
}

/**
 * Where imported files are held while an import runs. A folder set in
 * config ('imports' => ['private_root' => ...]) still wins. Otherwise it is
 * the "imports" folder of the private data folder, made owner-only (0700).
 * Pass false to look without creating it.
 */
function private_data_imports_root(bool $create = true): string
{
    $configured = function_exists('config') ? trim((string) config('imports.private_root', '')) : '';
    if ($configured !== '') {
        return $configured;
    }
    $dir = private_data_path('imports');
    if ($create && !is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    // The import checks refuse a folder reached through a link, so give them the real path.
    $real = @realpath($dir);
    return is_string($real) ? $real : $dir;
}
