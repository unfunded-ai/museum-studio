<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/ui_text.php';

/**
 * Connecting PayPal with the artist's own Client ID and Secret.
 *
 * The artist copies two codes from developer.paypal.com. The app asks PayPal's live service for an access token
 * with them. If PayPal gives one, both codes are stored locked (key made from this install's app_key) and PayPal
 * counts as connected. Nothing here reads a server environment variable, and the Secret is never logged, echoed,
 * flashed, audited or put in a page.
 */

/** The words shown to the artist. Each ends in what to do. Never PayPal's own text, never a code. */
function payment_paypal_message(string $code): string
{
    return match ($code) {
        'connected' => t('payments.paypal.connected', 'PayPal is connected. Check the Client ID shown below, then turn on the Buy button in step 3.'),
        'refused' => t('payments.paypal.refused', 'PayPal did not accept these codes. Copy the Client ID and the Secret again from the Live tab in PayPal.'),
        'unreachable' => t('payments.paypal.unreachable', 'PayPal could not be reached from your web host. Try again in a minute.'),
        'sandbox' => t('payments.paypal.sandbox', 'These are PayPal test codes. In PayPal, switch from Sandbox to Live and copy the Live codes.'),
        'missing' => t('payments.paypal.missing', 'Enter both the Client ID and the Secret, then select Connect PayPal.'),
        'not_chosen' => t('payments.paypal.not_chosen', 'Choose PayPal in step 1 and select Save and continue, then connect it here.'),
        'demo' => t('payments.paypal.demo', 'A demo studio does not take real payments.'),
        'no_lock' => t('payments.paypal.no_lock', 'This web host cannot lock your PayPal codes safely, so nothing was saved. Ask your web host to turn on the PHP sodium or openssl extension.'),
        'needs_https' => t('payments.paypal.needs_https', 'PayPal needs your website to have the padlock (https). Ask your web host to turn on the free SSL certificate for your site, then connect PayPal again.'),
        'not_owner' => t('payments.paypal.not_owner', 'Only the studio owner can connect PayPal.'),
        'codes_gone' => t('payments.paypal.codes_gone', 'PayPal no longer accepts these codes, so checkout is off. Enter the Client ID and the Secret again.'),
        'checked' => t('payments.paypal.checked', 'PayPal accepted the codes. Your connection is working.'),
        'reconnect' => t('payments.paypal.reconnect', 'Connect PayPal again before checking it.'),
        'disconnected' => t('payments.paypal.disconnected', 'PayPal is disconnected and the codes were removed from this site. Checkout is off.'),
        default => t('payments.paypal.failed', 'PayPal could not be connected. Nothing was saved. Try again in a minute.'),
    };
}

/** The first six characters of the Client ID, then dots. The Secret is never shown. */
function payment_paypal_client_id_hint(string $clientId): string
{
    return substr($clientId, 0, 6);
}

function payment_paypal_client_id_shown(string $hint): string
{
    return $hint === '' ? '' : $hint . '••••••';
}

/** The key that locks the stored codes comes from this install's own app_key. */
function payment_credential_cipher(): PaymentCredentialCipher
{
    $material = payment_credential_key_material((string) config('app_key', ''));
    return new RuntimePaymentCredentialCipher($material['encoded_key'], $material['key_version']);
}

/**
 * Asks PayPal about these codes: 'live' when the live service accepts them, 'sandbox' when only the test
 * service does, 'refused' when neither does, 'unreachable' when PayPal could not be reached. The sandbox host
 * is asked at most once, and only after live said no.
 */
function payment_paypal_probe_codes(PaymentHttpTransport $transport, string $clientId, string $secret): string
{
    $ask = static function (string $environment) use ($transport, $clientId, $secret): string {
        try {
            (new PayPalPaymentAdapter($transport, $clientId, $secret, $environment))->checkCodes();
            return 'ok';
        } catch (PaymentProviderRequestException $fault) {
            // 400, 401 and 403 mean PayPal heard us and said no. Anything else is a connection problem.
            return preg_match('/^provider_http_(400|401|403)/', $fault->providerCode()) === 1 ? 'refused' : 'unreachable';
        } catch (Throwable) {
            return 'unreachable';
        }
    };
    $live = $ask('live');
    if ($live === 'ok') return 'live';
    if ($live === 'unreachable') return 'unreachable';
    return $ask('sandbox') === 'ok' ? 'sandbox' : 'refused';
}

/**
 * Loads the stored codes into a saved connection (in memory only, as paypal_client_id and paypal_secret).
 *
 * @return array<string,mixed>
 */
function payment_recovery_hydrate_connection(PdoPaymentDepartmentStore $store, array $connection, bool $allowQuarantined = true): array
{
    if ((string) ($connection['provider'] ?? '') !== 'paypal') return $connection;
    $bundle = $store->loadCredentialBundle((int) $connection['studio_id'], (int) $connection['id']);
    if (!is_array($bundle) || (!$allowQuarantined && !empty($bundle['quarantined_at']))) {
        throw new RuntimeException('The PayPal codes are no longer available. Connect PayPal again.');
    }
    $aad = 'payment-credential:' . (int) $connection['studio_id'] . ':paypal:' . (string) $connection['environment'] . ':' . (int) $connection['id'];
    $codes = payment_decrypt_credential_bundle(payment_credential_cipher(), $bundle, $aad);
    return array_replace($connection, ['paypal_client_id' => $codes['access_token'], 'paypal_secret' => $codes['refresh_token']]);
}

/**
 * @return array{ok:bool,code:string,message:string,connection:?array<string,mixed>}
 */
function payment_paypal_result(bool $ok, string $code, ?array $connection = null): array
{
    return ['ok' => $ok, 'code' => $code, 'message' => payment_paypal_message($code), 'connection' => $connection];
}

/** Connect with two codes. Stores nothing unless PayPal's live service accepts them. */
function payment_paypal_connect(PDO $pdo, PaymentCredentialCipher $cipher, PaymentHttpTransport $transport, array $user, string $clientId, string $secret, DateTimeImmutable $now): array
{
    if (!payment_user_can_manage_connections($user)) return payment_paypal_result(false, 'not_owner');
    $studioId = (int) $user['studio_id'];
    if (payment_environment_for_studio($studioId) !== 'live') return payment_paypal_result(false, 'demo');
    if (!payment_provider_public_origin_usable()) return payment_paypal_result(false, 'needs_https');
    $clientId = trim($clientId);
    $secret = trim($secret);
    if ($clientId === '' || $secret === '') return payment_paypal_result(false, 'missing');
    $store = new PdoPaymentDepartmentStore($pdo);
    $stamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $context = payment_department_initialize_legacy_context($store, $user, 'live', $stamp);
    if ((string) ($context['preference']['selected_provider'] ?? '') !== 'paypal' || !studio_setting($studioId, payment_provider_choice_setting_key(), false)) {
        return payment_paypal_result(false, 'not_chosen');
    }
    // Codes with odd characters cannot be real PayPal codes (and ':' would break the sign-in header). No call is made.
    if (preg_match('/^[^\s:]{8,256}$/', $clientId) !== 1 || preg_match('/^[^\s]{8,512}$/', $secret) !== 1) return payment_paypal_result(false, 'refused');

    $probe = payment_paypal_probe_codes($transport, $clientId, $secret);
    if ($probe !== 'live') return payment_paypal_result(false, $probe);

    $hint = payment_paypal_client_id_hint($clientId);
    $currency = strtoupper((string) ($context['preference']['currency_code'] ?? 'USD'));
    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT studio_id FROM studio_payment_preferences WHERE studio_id=? FOR UPDATE');
        $lock->execute([$studioId]);
        // A new set of codes starts with checkout off. The artist confirms the account and turns it on again.
        payment_department_set_checkout($store, $studioId, (int) $user['id'], 'live', false, $now);
        $connection = [
            'studio_id' => $studioId, 'provider' => 'paypal', 'environment' => 'live', 'lifecycle_state' => 'enabled',
            'provider_account_reference' => 'own-' . substr(hash('sha256', $clientId), 0, 16),
            'display_label' => 'PayPal ' . payment_paypal_client_id_shown($hint),
            'country_code' => null, 'currencies' => [$currency], 'granted_scopes' => null,
            'capabilities' => ['authorization_path' => 'own_codes', 'production_authorized' => true, 'readiness_source' => 'paypal_token_check', 'client_id_hint' => $hint],
            'restriction_code' => null, 'restriction_message' => null,
            'authorized_at' => $stamp, 'connected_at' => $stamp, 'last_checked_at' => $stamp,
            'evidence_expires_at' => null, 'token_expires_at' => null, 'evidence_hash' => null, 'created_at' => $stamp, 'updated_at' => $stamp,
        ];
        $connection['evidence_hash'] = payment_connection_readiness_fingerprint($connection);
        $saved = $store->upsertConnection($connection);
        $connectionId = (int) ($saved['id'] ?? 0);
        if ($connectionId < 1) throw new RuntimeException('The PayPal connection was not saved.');
        $aad = 'payment-credential:' . $studioId . ':paypal:live:' . $connectionId;
        $store->saveCredentialBundle($studioId, $connectionId, payment_encrypt_credential_bundle($cipher, ['access_token' => $clientId, 'refresh_token' => $secret], $aad), $stamp);
        $store->appendEvent(['studio_id' => $studioId, 'connection_id' => $connectionId, 'actor_type' => 'user', 'actor_id' => (int) $user['id'], 'from_state' => (string) ($context['connections']['paypal']['lifecycle_state'] ?? 'selected'), 'to_state' => 'enabled', 'reason_code' => 'paypal_codes_accepted', 'evidence_at' => $stamp, 'evidence_hash' => $connection['evidence_hash'], 'correlation_id' => bin2hex(random_bytes(16)), 'created_at' => $stamp]);
        $saved = $store->loadConnections($studioId, 'live')['paypal'];
        foreach (payment_project_legacy_settings((array) $store->loadPreference($studioId), $saved) as $key => $value) save_studio_setting($pdo, $studioId, $key, $value);
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('PayPal connect could not save for studio ' . $studioId . ': ' . get_class($fault));
        return payment_paypal_result(false, 'failed');
    }
    return payment_paypal_result(true, 'connected', $saved);
}

/** Asks PayPal again whether the stored codes work. If PayPal refuses them, checkout goes off. Also settles buyers who paid and never came back. */
function payment_paypal_recheck(PDO $pdo, PaymentHttpTransport $transport, array $user, DateTimeImmutable $now): array
{
    if (!payment_user_can_manage_connections($user)) return payment_paypal_result(false, 'not_owner');
    $studioId = (int) $user['studio_id'];
    $store = new PdoPaymentDepartmentStore($pdo);
    $preference = $store->loadPreference($studioId);
    $connection = $store->loadConnections($studioId, 'live')['paypal'] ?? null;
    if (!is_array($preference) || (string) $preference['selected_provider'] !== 'paypal' || !is_array($connection) || (string) $connection['lifecycle_state'] !== 'enabled') {
        return payment_paypal_result(false, 'reconnect');
    }
    try {
        $hydrated = payment_recovery_hydrate_connection($store, $connection, false);
        payment_adapter_for_saved_connection($hydrated, $transport)->refreshReadiness($hydrated);
    } catch (PaymentProviderRequestException $fault) {
        if (preg_match('/^provider_http_(400|401|403)/', $fault->providerCode()) === 1) {
            $pdo->beginTransaction();
            try {
                $restricted = payment_department_restrict_connection($store, $studioId, (int) $connection['id'], 'paypal', 'live', 'paypal_codes_refused', payment_paypal_message('codes_gone'), 'provider', null, $now);
                foreach (payment_project_legacy_settings((array) $store->loadPreference($studioId), $restricted) as $key => $value) save_studio_setting($pdo, $studioId, $key, $value);
                $pdo->commit();
            } catch (Throwable $persist) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $persist;
            }
            return payment_paypal_result(false, 'codes_gone', $restricted);
        }
        return payment_paypal_result(false, 'unreachable', $connection);
    } catch (Throwable $fault) {
        error_log('PayPal check failed for studio ' . $studioId . ': ' . get_class($fault));
        return payment_paypal_result(false, 'unreachable', $connection);
    }
    $stamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $updated = $connection;
    $updated['last_checked_at'] = $updated['updated_at'] = $stamp;
    $store->saveConnectionReadinessState($updated, (int) $connection['row_version']);
    payment_checkout_recover_pending($store, $studioId, null, $now, 10, $transport);
    return payment_paypal_result(true, 'checked', $updated);
}

/** Removes the stored codes and returns the card to "not connected". Checkout goes off. */
function payment_paypal_disconnect(PDO $pdo, array $user, DateTimeImmutable $now): array
{
    if (!payment_user_can_manage_connections($user)) return payment_paypal_result(false, 'not_owner');
    $studioId = (int) $user['studio_id'];
    $store = new PdoPaymentDepartmentStore($pdo);
    $pdo->beginTransaction();
    try {
        $pending = payment_department_begin_disconnect($store, $studioId, (int) $user['id'], 'paypal', 'live', $now);
        $finished = (string) $pending['lifecycle_state'] === 'disconnected' ? $pending : payment_department_finish_disconnect($store, $pending, ['remote_revoked' => true], (int) $user['id'], $now);
        foreach (payment_project_legacy_settings((array) $store->loadPreference($studioId), $finished) as $key => $value) save_studio_setting($pdo, $studioId, $key, $value);
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $fault;
    }
    return payment_paypal_result(true, 'disconnected', $finished);
}

function handle_payment_connect_route(array $user): never
{
    payment_require_connection_owner($user);
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') redirect(url('getting-paid'));
        verify_csrf();
        try { $cipher = payment_credential_cipher(); } catch (Throwable) { $cipher = null; }
        if ($cipher === null || !payment_security_runtime_is_usable(payment_security_runtime_capabilities())) {
            flash('error', payment_paypal_message('no_lock'));
            redirect(url('getting-paid'));
        }
        $result = payment_paypal_connect(db(), $cipher, new CurlPaymentHttpTransport(), $user, (string) ($_POST['paypal_client_id'] ?? ''), (string) ($_POST['paypal_secret'] ?? ''), new DateTimeImmutable('now', new DateTimeZone('UTC')));
        if ($result['ok']) audit_event('payment_connection.connected', (int) $user['id'], (int) $user['studio_id'], ['provider' => 'PayPal']);
        flash($result['ok'] ? 'success' : 'error', $result['message']);
    } catch (Throwable $fault) {
        error_log('PayPal connect failed for studio ' . (int) ($user['studio_id'] ?? 0) . ': ' . get_class($fault));
        flash('error', payment_paypal_message('failed'));
    }
    redirect(url('getting-paid'));
}
