<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

interface PaymentDepartmentStore
{
    public function loadPreference(int $studioId): ?array;

    /** @return array<string,array<string,mixed>> */
    public function loadConnections(int $studioId, string $environment): array;

    public function savePreference(array $preference, int $expectedVersion): void;

    public function appendEvent(array $event): void;
}

interface PaymentRecoveryStore extends PaymentDepartmentStore
{
    public function saveConnectionRecoveryState(array $connection,int $expectedVersion):void;
    public function saveConnectionReadinessState(array $connection,int $expectedVersion):void;
    public function quarantineCredentialBundle(int $studioId,int $connectionId,string $now):void;
    public function deleteCredentialBundle(int $studioId,int $connectionId):void;
}

/** @return array<string,mixed> */
function payment_department_begin_disconnect(PaymentRecoveryStore $store,int $studioId,int $actorId,string $provider,string $environment,DateTimeImmutable $now):array
{
    if($studioId<1||$actorId<1||$provider==='no_checkout'||!isset(payment_provider_registry()[$provider])||!in_array($environment,['test','live'],true))throw new InvalidArgumentException('Invalid payment disconnect context.');
    $preference=$store->loadPreference($studioId);$connections=$store->loadConnections($studioId,$environment);$connection=$connections[$provider]??null;
    if(!is_array($preference)||!is_array($connection)||(string)($preference['selected_provider']??'')!==$provider)throw new InvalidArgumentException('Select the connected provider before disconnecting it.');
    if((string)($connection['lifecycle_state']??'')==='disconnected')return$connection;
    $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$preferenceVersion=max(1,(int)($preference['row_version']??1));
    if(!empty($preference['checkout_enabled'])||(int)($preference['active_connection_id']??0)>0){$preference['checkout_enabled']=false;$preference['active_connection_id']=null;$preference['row_version']=$preferenceVersion+1;$preference['updated_at']=$stamp;$store->savePreference($preference,$preferenceVersion);}
    $from=(string)($connection['lifecycle_state']??'selected');$version=max(1,(int)($connection['row_version']??1));$connection['lifecycle_state']='disconnect_pending';$connection['restriction_code']='disconnect_requested';$connection['restriction_message']='Checkout is off. Provider revocation is still pending.';$connection['evidence_expires_at']=null;$connection['updated_at']=$stamp;$store->saveConnectionRecoveryState($connection,$version);$connection['row_version']=$version+1;$store->quarantineCredentialBundle($studioId,(int)$connection['id'],$stamp);
    $store->appendEvent(['studio_id'=>$studioId,'connection_id'=>(int)$connection['id'],'actor_type'=>'user','actor_id'=>$actorId,'from_state'=>$from,'to_state'=>'disconnect_pending','reason_code'=>'disconnect_requested','correlation_id'=>bin2hex(random_bytes(16)),'created_at'=>$stamp]);return$connection;
}

/** @return array<string,mixed> */
function payment_department_finish_disconnect(PaymentRecoveryStore $store,array $connection,array $result,int $actorId,DateTimeImmutable $now):array
{
    if($actorId<1||(int)($connection['studio_id']??0)<1||(int)($connection['id']??0)<1||(string)($connection['lifecycle_state']??'')!=='disconnect_pending')throw new InvalidArgumentException('Invalid payment disconnect completion.');
    if(empty($result['remote_revoked']))return$connection;
    $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$version=max(1,(int)($connection['row_version']??1));$connection['lifecycle_state']='disconnected';$connection['restriction_code']=null;$connection['restriction_message']=null;$connection['disconnected_at']=$stamp;$connection['updated_at']=$stamp;$store->saveConnectionRecoveryState($connection,$version);$connection['row_version']=$version+1;$store->deleteCredentialBundle((int)$connection['studio_id'],(int)$connection['id']);$store->appendEvent(['studio_id'=>(int)$connection['studio_id'],'connection_id'=>(int)$connection['id'],'actor_type'=>'user','actor_id'=>$actorId,'from_state'=>'disconnect_pending','to_state'=>'disconnected','reason_code'=>'remote_revocation_confirmed','correlation_id'=>bin2hex(random_bytes(16)),'created_at'=>$stamp]);return$connection;
}

/** @return array<string,mixed> */
function payment_department_restrict_connection(PaymentRecoveryStore $store,int $studioId,int $connectionId,string $provider,string $environment,string $reason,string $message,string $actorType,?int $actorId,DateTimeImmutable $now):array
{
    if($studioId<1||$connectionId<1||!in_array($actorType,['provider','system','user'],true)||preg_match('/^[a-z0-9_]{3,80}$/',$reason)!==1)throw new InvalidArgumentException('Invalid payment restriction context.');
    $preference=$store->loadPreference($studioId);$connections=$store->loadConnections($studioId,$environment);$connection=$connections[$provider]??null;if(!is_array($preference)||!is_array($connection)||(int)$connection['id']!==$connectionId)throw new RuntimeException('The payment connection is unavailable.');
    $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$affectsActive=(int)($preference['active_connection_id']??0)===$connectionId||((string)($preference['selected_provider']??'')===$provider&&!empty($preference['checkout_enabled']));if($affectsActive){$version=max(1,(int)$preference['row_version']);$preference['active_connection_id']=null;$preference['checkout_enabled']=false;$preference['row_version']=$version+1;$preference['updated_at']=$stamp;$store->savePreference($preference,$version);}
    $from=(string)$connection['lifecycle_state'];$version=max(1,(int)($connection['row_version']??1));$connection['lifecycle_state']='restricted';$connection['restriction_code']=$reason;$connection['restriction_message']=function_exists('mb_substr')?mb_substr($message,0,1000):substr($message,0,1000);$connection['restricted_at']=$stamp;$connection['evidence_expires_at']=null;$connection['updated_at']=$stamp;$store->saveConnectionRecoveryState($connection,$version);$connection['row_version']=$version+1;$store->quarantineCredentialBundle($studioId,$connectionId,$stamp);$store->appendEvent(['studio_id'=>$studioId,'connection_id'=>$connectionId,'actor_type'=>$actorType,'actor_id'=>$actorId,'from_state'=>$from,'to_state'=>'restricted','reason_code'=>$reason,'correlation_id'=>bin2hex(random_bytes(16)),'created_at'=>$stamp]);return$connection;
}

function payment_connection_readiness_fingerprint(array $connection):string
{
    $canonicalize=function(mixed$value)use(&$canonicalize):mixed{if(!is_array($value))return$value;if(!array_is_list($value))ksort($value);foreach($value as$key=>$item)$value[$key]=$canonicalize($item);return$value;};$evidence=[];foreach(['provider','environment','provider_account_reference','display_label','country_code','currencies','granted_scopes','capabilities']as$key)$evidence[$key]=$canonicalize($connection[$key]??null);return hash('sha256',json_encode($evidence,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}

function payment_user_can_manage_connections(array $user): bool
{
    return (int) ($user['id'] ?? 0) > 0
        && (int) ($user['studio_id'] ?? 0) > 0
        && strtolower(trim((string) ($user['studio_role'] ?? ''))) === 'owner';
}

function payment_require_connection_owner(array $user): void
{
    if (payment_user_can_manage_connections($user)) {
        return;
    }
    http_response_code(403);
    exit('Only the Studio owner can manage payment connections.');
}

/** @return array<string,array<string,mixed>> */
function payment_provider_registry(): array
{
    return [
        'paypal' => ['label' => 'PayPal', 'authorization' => 'own_codes', 'connection_available' => true],
        'no_checkout' => ['label' => 'No checkout', 'authorization' => 'none', 'connection_available' => true],
    ];
}

/** @return list<string> */
function payment_customer_provider_keys(): array
{
    return ['paypal', 'no_checkout'];
}

function payment_customer_provider_is_supported(string $provider): bool
{
    return in_array($provider, payment_customer_provider_keys(), true);
}

function payment_provider_choice_setting_key(): string
{
    return 'payment_provider_choice_v2_answered';
}

function payment_provider_key_from_label(string $label): string
{
    return match (trim($label)) {
        'PayPal' => 'paypal',
        'No checkout', 'No checkout at all', '' => 'no_checkout',
        default => 'no_checkout',
    };
}

function payment_provider_label_from_key(string $provider): string
{
    if ($provider === 'no_checkout') {
        return '';
    }
    $registry = payment_provider_registry();
    if (!isset($registry[$provider])) {
        throw new InvalidArgumentException('Unsupported payment provider.');
    }
    return (string) $registry[$provider]['label'];
}

function payment_connection_can_transition(string $from, string $to): bool
{
    // 'enabled' means the artist's own PayPal codes were accepted by PayPal. Turning checkout on is a separate switch.
    $transitions = [
        'selected' => ['started', 'enabled', 'disconnected'],
        'started' => ['enabled', 'restricted', 'disconnected'],
        'enabled' => ['restricted', 'disconnect_pending'],
        'restricted' => ['started', 'enabled', 'disconnect_pending'],
        'disconnect_pending' => ['disconnected', 'restricted'],
        'disconnected' => ['started', 'enabled'],
    ];
    return in_array($to, $transitions[$from] ?? [], true);
}

/** @return array{tax_profile_ready:bool,tax_profile_reason:string} */
function payment_department_tax_view_model(array $readiness): array
{
    $allowedReasons = [
        'ready',
        'business_address_needed',
        'address_verification_needed',
        'address_verification_stale',
        'address_verification_failed',
        'government_tax_data_needed',
        'declared_tax_rate_needed',
    ];
    $reason = trim((string) ($readiness['reason_code'] ?? ''));
    if (!in_array($reason, $allowedReasons, true)) {
        $reason = 'government_tax_data_needed';
    }
    $ready = !empty($readiness['ready']) && $reason === 'ready';
    return ['tax_profile_ready'=>$ready,'tax_profile_reason'=>$ready?'ready':$reason];
}

function payment_connection_can_enable(array $preference, array $connection, DateTimeImmutable $now, array $taxReadiness = []): bool
{
    // Tax and selling readiness are the artist's own settings and still apply. The connection only has to be
    // one whose PayPal codes PayPal accepted (production_authorized) and that has not been restricted.
    if(empty($connection['capabilities']['production_authorized']))return false;
    $selectedProvider=(string)($preference['selected_provider']??'');$providerDefinition=payment_provider_registry()[$selectedProvider]??null;
    return is_array($providerDefinition)&&!empty($providerDefinition['connection_available'])
        && payment_department_tax_view_model($taxReadiness)['tax_profile_ready']
        && (int) ($preference['studio_id'] ?? 0) >= 1
        && (int) ($preference['studio_id'] ?? 0) === (int) ($connection['studio_id'] ?? -1)
        && (string) ($preference['selected_provider'] ?? '') === (string) ($connection['provider'] ?? '')
        && (string) ($preference['selected_provider'] ?? '') !== 'no_checkout'
        && (string) ($preference['environment'] ?? '') === 'live'
        && (string) ($connection['environment'] ?? '') === 'live'
        && (string) ($connection['lifecycle_state'] ?? '') === 'enabled'
        && trim((string) ($connection['restriction_code'] ?? '')) === '';
}

function payment_preference_after_selection(array $preference, string $provider): array
{
    $registry=payment_provider_registry();
    if (!array_key_exists($provider, $registry)) {
        throw new InvalidArgumentException('Unsupported payment provider.');
    }
    if($provider!=='no_checkout'&&empty($registry[$provider]['connection_available']))throw new InvalidArgumentException((string)($registry[$provider]['availability_reason']??'This payment provider is unavailable.'));
    $preference['selected_provider'] = $provider;
    $preference['active_connection_id'] = null;
    $preference['checkout_enabled'] = false;
    $preference['row_version'] = max(1, (int) ($preference['row_version'] ?? 0) + 1);
    return $preference;
}

/** @return array<string,mixed> */
function payment_project_legacy_settings(array $preference, ?array $connection): array
{
    $provider = (string) ($preference['selected_provider'] ?? 'no_checkout');
    if ($provider === 'no_checkout') {
        return [
            'payment_provider' => '',
            'checkout_intent' => 'inquiry_only',
            'payment_connection_state' => 'no_checkout',
            'payment_connected' => false,
            'payment_test_passed' => false,
            'payments_enabled' => false,
        ];
    }

    $registry = payment_provider_registry();
    if (!isset($registry[$provider])) {
        throw new InvalidArgumentException('Unsupported payment provider.');
    }
    $matches = is_array($connection)
        && (int) ($connection['studio_id'] ?? 0) === (int) ($preference['studio_id'] ?? -1)
        && (string) ($connection['provider'] ?? '') === $provider;
    $activeId = (int) ($preference['active_connection_id'] ?? 0);
    if ($activeId > 0) {
        $matches = $matches && (int) ($connection['id'] ?? 0) === $activeId;
    }
    $state = $matches ? (string) ($connection['lifecycle_state'] ?? 'selected') : 'selected';
    $connected = $matches && $state === 'enabled';
    $enabled = $matches
        && $state === 'enabled'
        && $activeId > 0
        && (bool) ($preference['checkout_enabled'] ?? false);

    return [
        'payment_provider' => (string) $registry[$provider]['label'],
        'checkout_intent' => 'provider',
        'payment_connection_state' => $state,
        'payment_connected' => $connected,
        'payment_test_passed' => false,
        'payments_enabled' => $enabled,
    ];
}

/** @return array<string,array<string,mixed>> */
function payment_provider_card_models(array $preference, array $connections, bool $choiceMade = false): array
{
    $selectedProvider = (string) ($preference['selected_provider'] ?? 'no_checkout');
    $registry = payment_provider_registry();
    $cards = [];
    foreach (payment_customer_provider_keys() as $key) {
        $provider = $registry[$key];
        $selected = $choiceMade && $key === $selectedProvider;
        $connection = is_array($connections[$key] ?? null) ? $connections[$key] : null;
        if($connection!==null && ((int)($connection['studio_id']??0)!==(int)($preference['studio_id']??-1) || ($connection['provider']??'')!==$key))$connection=null;
        $label = $key === 'no_checkout' ? 'No checkout at all' : (string) $provider['label'];
        $cards[$key] = [
            'key' => $key,
            'label' => $label,
            'selected' => $selected,
            'state' => $selected ? 'selected' : 'unselected',
            'badge' => $selected ? 'Selected' : 'Choose',
            'connection_state' => $connection === null ? null : ($connection['lifecycle_state'] ?? null),
            'connection_label' => $connection === null ? null : ($connection['display_label'] ?? null),
            'last_checked_at' => $connection === null ? null : ($connection['last_checked_at'] ?? null),
            'action' => $selected ? 'Selected' : 'Choose ' . $label,
            'action_enabled' => true,
        ];
    }
    return $cards;
}

function payment_account_confirmation_matches(array $preference,array $connection,string $confirmation):bool
{
    return (int)($preference['studio_id']??0)>0
        && (int)($preference['studio_id']??0)===(int)($connection['studio_id']??-1)
        && ($preference['selected_provider']??'')===($connection['provider']??null)
        && !empty($connection['provider_account_reference'])
        && hash_equals(hash('sha256',$connection['provider'].':'.($connection['environment']??'').':'.$connection['provider_account_reference']),$confirmation);
}

/** @return array<string,mixed> */
function payment_department_select_provider(
    PaymentDepartmentStore $store,
    int $studioId,
    int $actorId,
    string $provider,
    string $environment,
    DateTimeImmutable $now
): array {
    if ($studioId < 1 || $actorId < 1 || !in_array($environment, ['test', 'live'], true)) {
        throw new InvalidArgumentException('Invalid payment selection context.');
    }
    $current = $store->loadPreference($studioId);
    if (!is_array($current)) {
        throw new RuntimeException('Payment preferences are not initialized.');
    }
    $expectedVersion = max(1, (int) ($current['row_version'] ?? 1));
    $connections = $store->loadConnections($studioId, $environment);
    $oldProvider = (string) ($current['selected_provider'] ?? 'no_checkout');
    $oldConnection = is_array($connections[$oldProvider] ?? null) ? $connections[$oldProvider] : null;
    $fromState = $oldProvider === 'no_checkout'
        ? 'no_checkout'
        : (string) ($oldConnection['lifecycle_state'] ?? 'selected');
    $updated = payment_preference_after_selection($current, $provider);
    $store->savePreference($updated, $expectedVersion);
    $store->appendEvent([
        'studio_id' => $studioId,
        'connection_id' => $oldConnection['id'] ?? null,
        'actor_type' => 'user',
        'actor_id' => $actorId,
        'from_state' => $fromState,
        'to_state' => $provider === 'no_checkout' ? 'no_checkout' : 'selected',
        'reason_code' => 'provider_selected',
        'correlation_id' => bin2hex(random_bytes(16)),
        'created_at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    ]);
    return $updated;
}

/** @return array<string,mixed> */
function payment_department_set_checkout(
    PaymentDepartmentStore $store,
    int $studioId,
    int $actorId,
    string $environment,
    bool $enabled,
    DateTimeImmutable $now,
    array $taxReadiness = []
): array {
    if ($studioId < 1 || $actorId < 1 || !in_array($environment, ['test', 'live'], true)) {
        throw new InvalidArgumentException('Invalid checkout context.');
    }
    $current = $store->loadPreference($studioId);
    if (!is_array($current)) {
        throw new RuntimeException('Payment preferences are not initialized.');
    }
    $taxModel = payment_department_tax_view_model($taxReadiness);
    $taxBlocked = $enabled && !$taxModel['tax_profile_ready'];
    if ($taxBlocked) {
        $enabled = false;
    }
    if ((bool) ($current['checkout_enabled'] ?? false) === $enabled) {
        return $current;
    }

    $connections = $store->loadConnections($studioId, $environment);
    $provider = (string) ($current['selected_provider'] ?? 'no_checkout');
    $connection = is_array($connections[$provider] ?? null) ? $connections[$provider] : null;
    if ($enabled) {
        if (!is_array($connection)) {
            throw new RuntimeException('Connect PayPal first.');
        }
        $eligibilityPreference = $current;
        $eligibilityPreference['environment'] = $environment;
        if (!payment_connection_can_enable($eligibilityPreference, $connection, $now, $taxReadiness)) {
            throw new RuntimeException('PayPal must be connected and working before checkout can be turned on.');
        }
    }

    $expectedVersion = max(1, (int) ($current['row_version'] ?? 1));
    $updated = $current;
    $updated['active_connection_id'] = $enabled ? (int) $connection['id'] : ($current['active_connection_id'] ?? null);
    $updated['checkout_enabled'] = $enabled;
    $updated['row_version'] = $expectedVersion + 1;
    $updated['updated_at'] = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $store->savePreference($updated, $expectedVersion);
    $store->appendEvent([
        'studio_id' => $studioId,
        'connection_id' => $connection['id'] ?? ($current['active_connection_id'] ?? null),
        'actor_type' => 'user',
        'actor_id' => $actorId,
        'from_state' => (string) ($connection['lifecycle_state'] ?? 'selected'),
        'to_state' => (string) ($connection['lifecycle_state'] ?? 'selected'),
        'reason_code' => $taxBlocked ? 'tax_profile_blocked' : ($enabled ? 'checkout_enabled' : 'checkout_disabled'),
        'correlation_id' => bin2hex(random_bytes(16)),
        'created_at' => $updated['updated_at'],
    ]);
    return $updated;
}
