<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

function payment_base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/** @param array{curl:bool,openssl_aead:bool,sodium_aead:bool} $capabilities */
function payment_security_runtime_is_usable(array $capabilities): bool
{
    return ($capabilities['curl'] ?? false) === true
        && (($capabilities['openssl_aead'] ?? false) === true || ($capabilities['sodium_aead'] ?? false) === true);
}

/** @return array{curl:bool,openssl_aead:bool,sodium_aead:bool} */
function payment_security_runtime_capabilities(): array
{
    $opensslAead = false;
    if (function_exists('openssl_encrypt') && function_exists('openssl_get_cipher_methods')) {
        $opensslAead = in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()), true);
    }
    return [
        'curl' => function_exists('curl_init'),
        'openssl_aead' => $opensslAead,
        'sodium_aead' => function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt'),
    ];
}

/**
 * The key that locks the stored PayPal codes. It comes from this install's own app_key
 * (set at setup), so nothing has to be configured on the web host.
 *
 * @return array{encoded_key:string,key_version:string,source:string}
 */
function payment_credential_key_material(string $applicationKey): array
{
    if (strlen($applicationKey) < 32 || str_contains(strtolower($applicationKey), 'replace-with')) {
        return ['encoded_key'=>'','key_version'=>'','source'=>''];
    }
    $derived = hash_hkdf('sha256', $applicationKey, 32, 'studio-payment-credential-v1');
    if (!is_string($derived) || strlen($derived) !== 32) {
        return ['encoded_key'=>'','key_version'=>'','source'=>''];
    }
    return ['encoded_key'=>base64_encode($derived),'key_version'=>'app-v1','source'=>'application_key'];
}

function payment_redact_sensitive(mixed $value, string $key = ''): mixed
{
    $normalizedKey = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
    $sensitiveKeys = [
        'accesstoken', 'refreshtoken', 'authorization', 'clientsecret', 'secret',
        'password', 'codeverifier', 'encryptedverifier', 'webhooksecret', 'apikey',
    ];
    if ($key !== '' && in_array($normalizedKey, $sensitiveKeys, true)) {
        return '[REDACTED]';
    }
    if (!is_array($value)) {
        return $value;
    }
    $redacted = [];
    foreach ($value as $nestedKey => $nestedValue) {
        $redacted[$nestedKey] = payment_redact_sensitive($nestedValue, (string) $nestedKey);
    }
    return $redacted;
}

interface PaymentCredentialCipher
{
    /** @return array{ciphertext:string,nonce:string,key_version:string} */
    public function encrypt(string $plaintext, string $associatedData): array;

    public function decrypt(string $ciphertext, string $nonce, string $keyVersion, string $associatedData): string;
}

final class RuntimePaymentCredentialCipher implements PaymentCredentialCipher
{
    private string $key;

    public function __construct(string $encodedKey, private readonly string $keyVersion = 'v1')
    {
        $key = base64_decode($encodedKey, true);
        if (!is_string($key) || strlen($key) !== 32 || !preg_match('/^[A-Za-z0-9._-]{1,40}$/', $this->keyVersion)) {
            throw new RuntimeException('Payment credential encryption is not configured safely.');
        }
        $capabilities = payment_security_runtime_capabilities();
        if (!$capabilities['openssl_aead'] && !$capabilities['sodium_aead']) {
            throw new RuntimeException('Authenticated payment credential encryption is unavailable.');
        }
        $this->key = $key;
    }

    public function encrypt(string $plaintext, string $associatedData): array
    {
        if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $associatedData, $nonce, $this->key);
        } else {
            $nonce = random_bytes(12);
            $tag = '';
            $encrypted = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $associatedData, 16);
            if (!is_string($encrypted) || strlen($tag) !== 16) throw new RuntimeException('Payment credential encryption failed.');
            $ciphertext = $tag . $encrypted;
        }
        return ['ciphertext'=>base64_encode($ciphertext),'nonce'=>base64_encode($nonce),'key_version'=>$this->keyVersion];
    }

    public function decrypt(string $ciphertext, string $nonce, string $keyVersion, string $associatedData): string
    {
        if (!hash_equals($this->keyVersion, $keyVersion)) throw new RuntimeException('Payment credential key version is unavailable.');
        $ciphertextBytes = base64_decode($ciphertext, true);
        $nonceBytes = base64_decode($nonce, true);
        if (!is_string($ciphertextBytes) || !is_string($nonceBytes)) throw new RuntimeException('Payment credential data is invalid.');
        if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertextBytes, $associatedData, $nonceBytes, $this->key);
        } else {
            if (strlen($ciphertextBytes) < 17 || strlen($nonceBytes) !== 12) throw new RuntimeException('Payment credential data is invalid.');
            $plaintext = openssl_decrypt(substr($ciphertextBytes, 16), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonceBytes, substr($ciphertextBytes, 0, 16), $associatedData);
        }
        if (!is_string($plaintext)) throw new RuntimeException('Payment credential authentication failed.');
        return $plaintext;
    }
}

/** @return array<string,string|null> */
function payment_encrypt_credential_bundle(PaymentCredentialCipher $cipher, array $tokens, string $associatedData): array
{
    $accessToken = trim((string) ($tokens['access_token'] ?? ''));
    if ($accessToken === '') {
        throw new InvalidArgumentException('An access token is required.');
    }
    $access = $cipher->encrypt($accessToken, $associatedData . ':access');
    $refreshToken = trim((string) ($tokens['refresh_token'] ?? ''));
    $refresh = $refreshToken === '' ? null : $cipher->encrypt($refreshToken, $associatedData . ':refresh');
    if ($refresh !== null && $refresh['key_version'] !== $access['key_version']) {
        throw new RuntimeException('Credential key versions do not match.');
    }
    return [
        'encrypted_access_token' => $access['ciphertext'],
        'access_token_nonce' => $access['nonce'],
        'encrypted_refresh_token' => $refresh['ciphertext'] ?? null,
        'refresh_token_nonce' => $refresh['nonce'] ?? null,
        'key_version' => $access['key_version'],
    ];
}

/** @return array{access_token:string,refresh_token:string} */
function payment_decrypt_credential_bundle(PaymentCredentialCipher $cipher, array $bundle, string $associatedData): array
{
    $keyVersion = (string) ($bundle['key_version'] ?? '');
    $access = $cipher->decrypt(
        (string) ($bundle['encrypted_access_token'] ?? ''),
        (string) ($bundle['access_token_nonce'] ?? ''),
        $keyVersion,
        $associatedData . ':access'
    );
    $refreshCiphertext = (string) ($bundle['encrypted_refresh_token'] ?? '');
    $refresh = $refreshCiphertext === '' ? '' : $cipher->decrypt(
        $refreshCiphertext,
        (string) ($bundle['refresh_token_nonce'] ?? ''),
        $keyVersion,
        $associatedData . ':refresh'
    );
    return ['access_token' => $access, 'refresh_token' => $refresh];
}
