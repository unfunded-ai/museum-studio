<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/**
 * This install's own address, and the one place that knows it.
 *
 * Setup records the address the owner installed on (for example https://mariapaints.example)
 * as app.public_origin in config.local.php. Every link that goes into an email, and every
 * security decision about the address, uses that stored value.
 *
 * The request's own Host header is used ONLY when nothing is stored (a copy installed
 * before the address was recorded), and then only after strict checking. Once an address
 * is stored, a forged Host header cannot change a single link.
 *
 * No other host name is ever built in. studio_support_origin() is only the public help site.
 */

function studio_hosts_config(string $key, mixed $default): mixed
{
    return function_exists('config') ? config($key, $default) : $default;
}

/**
 * A strictly valid address: scheme://host or scheme://host:port, nothing else
 * (no user name, path, query or spaces). Returns it in its plain lower-case form,
 * or '' when it is not valid.
 */
function studio_clean_origin(string $value): string
{
    $value = trim($value);
    $label = '[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?';
    if (preg_match('~\A(https?)://(' . $label . '(?:\.' . $label . ')*)(?::([0-9]{1,5}))?/?\z~Di', $value, $m) !== 1) return '';
    $scheme = strtolower($m[1]);
    $host = strtolower($m[2]);
    if (strlen($host) > 253) return '';
    $port = (string) ($m[3] ?? '');
    if ($port !== '') {
        $number = (int) $port;
        if ($number < 1 || $number > 65535) return '';
        if (($scheme === 'https' && $number === 443) || ($scheme === 'http' && $number === 80)) $port = '';
        else $port = ':' . $number;
    }
    return $scheme . '://' . $host . $port;
}

/** The address recorded at setup, or '' when none is recorded. */
function studio_stored_origin(): string
{
    return studio_clean_origin((string) studio_hosts_config('app.public_origin', ''));
}

/**
 * The address of the request itself, checked strictly. Used at setup (to record the
 * address) and as the fallback for a copy with nothing recorded. Never for a copy that has one.
 */
function studio_request_origin(?array $server = null, ?bool $https = null): string
{
    $server ??= $_SERVER;
    $host = trim((string) ($server['HTTP_HOST'] ?? ''));
    if ($host === '') return '';
    $https ??= function_exists('is_https') ? is_https() : false;
    return studio_clean_origin(($https ? 'https' : 'http') . '://' . $host);
}

/**
 * Which address to use, given the recorded one and this request's own.
 * The recorded address wins. One exception, and it never changes the host: a copy recorded
 * on plain http that is now reached on https at the very same host uses https, because the
 * web host switched its certificate on after setup.
 */
function studio_origin_choice(string $stored, string $request): string
{
    if ($stored === '') return $request;
    if (str_starts_with($stored, 'http://') && $request === 'https://' . substr($stored, 7)) return $request;
    return $stored;
}

/** This install's own address: the recorded one, else (older copies only) the request's own checked host, else ''. */
function studio_canonical_origin(): string
{
    return studio_origin_choice(studio_stored_origin(), studio_request_origin());
}

function studio_support_origin(): string
{
    $origin = trim((string) studio_hosts_config('support.base_url', 'https://support.museum.studio'));
    return rtrim($origin === '' ? 'https://support.museum.studio' : $origin, '/');
}
