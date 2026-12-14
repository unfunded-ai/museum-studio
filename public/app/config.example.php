<?php

defined('STUDIO_OPS') || exit;

return [
    'installed' => true,
    'app_key' => 'replace-with-a-random-64-character-value',
    'app' => [
        // This copy's own web address. The setup screen fills it in for you.
        'public_origin' => 'https://example.com',
        'allowed_public_origins' => ['https://example.com'],
    ],
    'security' => [
        // Defaults to Cloudflare's published proxy ranges when omitted. Set an
        // explicit list only when Studio is placed behind another trusted proxy.
        'trusted_proxy_cidrs' => null,
        // Sign-in sessions are kept in the private data folder (see 'storage'
        // below) in a folder called "sessions". Only set this to keep them
        // somewhere else. It must be outside the website folder.
        // 'session_path' => '/home/you/somewhere-else/sessions',
    ],
    // Everything private lives in ONE folder that sits next to your website
    // folder, never inside it: photos of your work, website photos, logos,
    // sessions, imports, crash reports and the page cache. It is called
    // "museum-studio-data" and is created for you the first time it is needed,
    // for example /home/you/museum-studio-data next to /home/you/public_html.
    // It is shielded so the web cannot open it. Only set this to keep it
    // somewhere else, outside the website folder.
    // 'storage' => ['private_root' => '/home/you/museum-studio-data'],
    //
    // The settings below are not needed. Each one moves just one part out of
    // the private data folder. Leave them out unless you must.
    // 'media' => ['storage_path' => '/home/you/elsewhere/studio-media'],
    // Imports are held in the "imports" folder of the private data folder
    // (owner-only: 0700 folders, 0600 files). Set private_root only to move it.
    'imports' => [
        // 'private_root' => '/home/you/elsewhere/imports',
        // Separate 32-byte AEAD key encoded as exactly 64 lowercase hex digits.
        // Keep empty to fail closed for exports containing remote URLs.
        'url_queue_key_hex' => '',
        // Existing POSIX interpreter used for no-follow private image storage.
        'storage_python' => '/usr/bin/python3',
    ],
    // Email needs no setup. Leave api_key empty and email goes out through the
    // web server's own mail, from noreply@ this site's own host name. Every
    // attempt is recorded in email_log. Add a Resend or Postmark key only if you
    // want that service to send instead, and then set from_address to an
    // address that service has verified.
    'mail' => [
        'provider' => 'resend',
        'api_key' => '',
        'from_address' => '',
        'reply_to' => '',
        // Signing secret for delivery reports (?page=message-webhook). Prefer the
        // environment variable STUDIO_RESEND_WEBHOOK_SECRET; keep the value only
        // in config.local.php or the environment, never in this file.
        'webhook_secret' => '',
    ],
    // PayPal needs nothing here. The artist pastes their own PayPal Client ID and Secret
    // under Payments; they are stored locked with a key made from app_key above.
    // Optional AI artwork writing. Credentials remain environment-only:
    // STUDIO_ARTWORK_AI_API_KEY (or OPENAI_API_KEY). Enable only after controlled-test approval.
    // An empty allowlist includes all artist studios. Limits apply across all their members.
    'artwork_ai' => [
        'enabled' => false,
        'allowed_studios' => '',
        'monthly_limit' => 0,
        'monthly_budget_usd' => 0,
        'total_budget_usd' => 0,
    ],
    'database' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'database_name',
        'user' => 'database_user',
        'password' => 'database_password',
    ],
];

