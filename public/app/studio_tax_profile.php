<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/** @return array<string,string> */
function studio_tax_us_states(): array
{
    return [
        'AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas','CA'=>'California',
        'CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware','DC'=>'District of Columbia',
        'FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii','ID'=>'Idaho','IL'=>'Illinois',
        'IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas','KY'=>'Kentucky','LA'=>'Louisiana',
        'ME'=>'Maine','MD'=>'Maryland','MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota',
        'MS'=>'Mississippi','MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada',
        'NH'=>'New Hampshire','NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York',
        'NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio','OK'=>'Oklahoma','OR'=>'Oregon',
        'PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina','SD'=>'South Dakota',
        'TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah','VT'=>'Vermont','VA'=>'Virginia',
        'WA'=>'Washington','WV'=>'West Virginia','WI'=>'Wisconsin','WY'=>'Wyoming',
    ];
}

function studio_tax_normalize_text(mixed $value): string
{
    $normalized = preg_replace('/[ \t]+/u', ' ', trim((string) $value));
    return is_string($normalized) ? $normalized : '';
}

/** @return array{legal_name:string,address_line1:string,address_line2:?string,city:string,state_code:string,postal_code:string,country_code:string} */
function studio_tax_normalize_address_input(array $input): array
{
    $line2 = studio_tax_normalize_text($input['address_line2'] ?? '');
    return [
        'legal_name' => studio_tax_normalize_text($input['legal_name'] ?? ''),
        'address_line1' => studio_tax_normalize_text($input['address_line1'] ?? ''),
        'address_line2' => $line2 === '' ? null : $line2,
        'city' => studio_tax_normalize_text($input['city'] ?? ''),
        'state_code' => strtoupper(studio_tax_normalize_text($input['state_code'] ?? '')),
        'postal_code' => strtoupper(studio_tax_normalize_text($input['postal_code'] ?? '')),
        'country_code' => strtoupper(studio_tax_normalize_text($input['country_code'] ?? 'US')),
    ];
}

function studio_tax_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function studio_tax_validate_address_input(array $address): void
{
    $limits = [
        'legal_name' => 255,
        'address_line1' => 255,
        'address_line2' => 255,
        'city' => 120,
    ];
    foreach ($limits as $field => $maximum) {
        $value = $address[$field] ?? null;
        if ($field === 'address_line2' && $value === null) {
            continue;
        }
        if (!is_string($value) || ($field !== 'address_line2' && trim($value) === '')) {
            throw new InvalidArgumentException('Complete the required business address fields.');
        }
        if (studio_tax_text_length($value) > $maximum || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            throw new InvalidArgumentException('The business address contains invalid text.');
        }
    }
    // Outside the United States the artist's own country decides: no US state,
    // a free-form postal code (blank where a country has none), and the tax or
    // VAT rate the artist types under Sales tax. The US rules below are unchanged.
    $country = (string) ($address['country_code'] ?? '');
    if ($country !== 'US') {
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new InvalidArgumentException('Choose your country under Settings, Selling.');
        }
        if ((string) ($address['state_code'] ?? '') !== '') {
            throw new InvalidArgumentException('A US state can only be used with a United States address.');
        }
        $postal = (string) ($address['postal_code'] ?? '');
        if ($postal !== '' && preg_match('/^[A-Z0-9][A-Z0-9 -]{1,9}$/', $postal) !== 1) {
            throw new InvalidArgumentException('Enter a valid postal code.');
        }
        return;
    }
    $state = (string) ($address['state_code'] ?? '');
    if (!isset(studio_tax_us_states()[$state])) {
        throw new InvalidArgumentException('Choose a valid US state.');
    }
    if ((string) ($address['country_code'] ?? '') !== 'US') {
        throw new InvalidArgumentException('Automatic sales tax currently requires a US business address.');
    }
    if (preg_match('/^\d{5}(?:-\d{4})?$/', (string) ($address['postal_code'] ?? '')) !== 1) {
        throw new InvalidArgumentException('Enter a valid ZIP or ZIP+4.');
    }
}

function studio_tax_address_fingerprint(array $address): string
{
    studio_tax_validate_address_input($address);
    $canonical = [];
    foreach (['legal_name','address_line1','address_line2','city','state_code','postal_code','country_code'] as $field) {
        $value = $address[$field] ?? null;
        if (is_string($value)) {
            $value = function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
        }
        $canonical[$field] = $value;
    }
    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** @return array<string,mixed>|null */
function studio_tax_load_profile(PDO $pdo, int $studioId, bool $forUpdate = false): ?array
{
    if ($studioId < 1) {
        throw new InvalidArgumentException('A valid studio is required.');
    }
    $sql = 'SELECT studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,
                   address_fingerprint,verification_state,verified_at,verified_source,verified_source_version,
                   created_at,updated_at
            FROM studio_tax_profiles WHERE studio_id=:studio_id';
    if ($forUpdate && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $sql .= ' FOR UPDATE';
    }
    $statement = $pdo->prepare($sql);
    $statement->execute(['studio_id' => $studioId]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

/** @return array<string,mixed> */
function studio_tax_save_profile(PDO $pdo, int $studioId, array $address, int $userId, DateTimeImmutable $now): array
{
    if ($studioId < 1 || $userId < 1) {
        throw new InvalidArgumentException('A valid Studio owner is required.');
    }
    $normalized = studio_tax_normalize_address_input($address);
    studio_tax_validate_address_input($normalized);
    $fingerprint = studio_tax_address_fingerprint($normalized);
    $ownsTransaction = !$pdo->inTransaction();
    $stamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $existing = studio_tax_load_profile($pdo, $studioId, true);
        $changed = !is_array($existing) || !hash_equals((string) $existing['address_fingerprint'], $fingerprint);
        $verificationState = $changed ? 'unverified' : (string) $existing['verification_state'];
        $verifiedAt = $changed ? null : $existing['verified_at'];
        $verifiedSource = $changed ? null : $existing['verified_source'];
        $verifiedSourceVersion = $changed ? null : $existing['verified_source_version'];
        if (is_array($existing)) {
            $statement = $pdo->prepare(
                'UPDATE studio_tax_profiles SET
                    legal_name=:legal_name,address_line1=:address_line1,address_line2=:address_line2,
                    city=:city,state_code=:state_code,postal_code=:postal_code,country_code=:country_code,
                    address_fingerprint=:address_fingerprint,verification_state=:verification_state,
                    verified_at=:verified_at,verified_source=:verified_source,
                    verified_source_version=:verified_source_version,updated_at=:updated_at
                 WHERE studio_id=:studio_id'
            );
        } else {
            $statement = $pdo->prepare(
                'INSERT INTO studio_tax_profiles
                    (studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,
                     address_fingerprint,verification_state,verified_at,verified_source,verified_source_version,
                     created_at,updated_at)
                 VALUES
                    (:studio_id,:legal_name,:address_line1,:address_line2,:city,:state_code,:postal_code,:country_code,
                     :address_fingerprint,:verification_state,:verified_at,:verified_source,:verified_source_version,
                     :created_at,:updated_at)'
            );
        }
        $parameters = $normalized + [
            'studio_id' => $studioId,
            'address_fingerprint' => $fingerprint,
            'verification_state' => $verificationState,
            'verified_at' => $verifiedAt,
            'verified_source' => $verifiedSource,
            'verified_source_version' => $verifiedSourceVersion,
            'updated_at' => $stamp,
        ];
        if (!is_array($existing)) {
            $parameters['created_at'] = $stamp;
        }
        $statement->execute($parameters);
        // A rate typed for one country never carries over to another.
        if (is_array($existing) && (string) $existing['country_code'] !== $normalized['country_code']) {
            studio_tax_save_international_rate($pdo, $studioId, null, $userId, $now);
        }
        if ($changed) {
            // Was checkout on? Then the artist is told why it paused (issue #736).
            $wasOn = $pdo->prepare('SELECT checkout_enabled FROM studio_payment_preferences WHERE studio_id=:studio_id');
            $wasOn->execute(['studio_id' => $studioId]);
            $checkoutWasOn = (int) $wasOn->fetchColumn() !== 0;
            $disable = $pdo->prepare(
                'UPDATE studio_payment_preferences
                 SET checkout_enabled=0,active_connection_id=NULL,row_version=row_version+1,updated_at=:updated_at
                 WHERE studio_id=:studio_id AND (checkout_enabled<>0 OR active_connection_id IS NOT NULL)'
            );
            $disable->execute(['updated_at' => $stamp, 'studio_id' => $studioId]);
            if ($checkoutWasOn && function_exists('checkout_pause_record')) {
                checkout_pause_record($pdo, $studioId, CHECKOUT_PAUSE_ADDRESS_CHANGED, $now);
            }
            if (!function_exists('insert_activity_event')) {
                throw new RuntimeException('Tax-profile activity recording is unavailable.');
            }
            insert_activity_event($pdo, 'studio_tax_profile.updated', $userId, $studioId, [
                'old_state' => is_array($existing) ? (string) $existing['state_code'] : null,
                'new_state' => $normalized['state_code'],
                'old_fingerprint' => is_array($existing) ? (string) $existing['address_fingerprint'] : null,
                'new_fingerprint' => $fingerprint,
                'readiness' => $normalized['country_code'] === 'US' ? 'address_verification_needed' : 'declared_tax_rate_needed',
            ], 'studio_tax_profile', $studioId);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    $saved = studio_tax_load_profile($pdo, $studioId);
    if (!is_array($saved)) {
        throw new RuntimeException('The tax profile could not be read after saving.');
    }
    return $saved;
}

function studio_tax_set_registration(PDO $pdo, int $studioId, string $stateCode, bool $registered, int $userId, DateTimeImmutable $now): void
{
    $stateCode = strtoupper(trim($stateCode));
    if ($studioId < 1 || $userId < 1 || !isset(studio_tax_us_states()[$stateCode])) {
        throw new InvalidArgumentException('A valid Studio tax registration is required.');
    }
    $ownsTransaction = !$pdo->inTransaction();
    $stamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        if (studio_tax_load_profile($pdo, $studioId, true) === null) {
            throw new InvalidArgumentException('Save the business address before its tax registration.');
        }
        $lookup = $pdo->prepare('SELECT studio_id FROM studio_tax_registrations WHERE studio_id=:studio_id AND state_code=:state_code');
        $lookup->execute(['studio_id' => $studioId, 'state_code' => $stateCode]);
        $state = $registered ? 'confirmed' : 'removed';
        if ($lookup->fetchColumn()) {
            $statement = $pdo->prepare(
                'UPDATE studio_tax_registrations
                 SET registration_state=:registration_state,confirmed_by_user_id=:user_id,
                     confirmed_at=:confirmed_at,updated_at=:updated_at
                 WHERE studio_id=:studio_id AND state_code=:state_code'
            );
        } else {
            $statement = $pdo->prepare(
                'INSERT INTO studio_tax_registrations
                    (studio_id,state_code,registration_state,registration_reference_last4,
                     confirmed_by_user_id,confirmed_at,updated_at)
                 VALUES (:studio_id,:state_code,:registration_state,NULL,:user_id,:confirmed_at,:updated_at)'
            );
        }
        $statement->execute([
            'studio_id' => $studioId,
            'state_code' => $stateCode,
            'registration_state' => $state,
            'user_id' => $userId,
            'confirmed_at' => $stamp,
            'updated_at' => $stamp,
        ]);
        if (!function_exists('insert_activity_event')) {
            throw new RuntimeException('Tax-registration activity recording is unavailable.');
        }
        insert_activity_event($pdo, 'studio_tax_registration.updated', $userId, $studioId, [
            'state_code' => $stateCode,
            'registration_state' => $state,
        ], 'studio_tax_registration', null);
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/** @return array{ready:bool,reason_code:string,seller_state:?string,verified_at:?string,source_version:?string} */
function studio_tax_readiness(PDO $pdo, int $studioId, DateTimeImmutable $now): array
{
    $profile = studio_tax_load_profile($pdo, $studioId);
    if (!is_array($profile)) {
        return ['ready'=>false,'reason_code'=>'business_address_needed','seller_state'=>null,'verified_at'=>null,'source_version'=>null];
    }
    if (studio_tax_profile_is_international($profile)) {
        $rate = studio_tax_international_rate($pdo, $studioId);
        if ($rate['rate'] !== null) {
            return ['ready'=>true,'reason_code'=>'ready','seller_state'=>null,'verified_at'=>$rate['set_at'],'source_version'=>'studio-declared-rate'];
        }
        return ['ready'=>false,'reason_code'=>'declared_tax_rate_needed','seller_state'=>null,'verified_at'=>null,'source_version'=>null];
    }
    // US with PayPal: the rate the artist typed makes checkout ready.
    $typedUs = studio_tax_uses_typed_us_rate($profile, studio_tax_selected_provider($studioId));
    if ($typedUs) {
        $rate = studio_tax_international_rate($pdo, $studioId);
        if ($rate['rate'] !== null) {
            return ['ready'=>true,'reason_code'=>'ready','seller_state'=>(string)$profile['state_code'],'verified_at'=>$rate['set_at'],'source_version'=>'studio-declared-rate'];
        }
    }
    $state = (string) $profile['verification_state'];
    $reason = match ($state) {
        'unverified' => 'address_verification_needed',
        'stale' => 'address_verification_stale',
        'failed' => 'address_verification_failed',
        'verified' => 'government_tax_data_needed',
        default => 'address_verification_failed',
    };
    $verifiedAt = is_string($profile['verified_at']) && $profile['verified_at'] !== '' ? $profile['verified_at'] : null;
    $sourceVersion = is_string($profile['verified_source_version']) && $profile['verified_source_version'] !== ''
        ? $profile['verified_source_version'] : null;
    $source = is_string($profile['verified_source']) ? trim($profile['verified_source']) : '';
    if ($state === 'verified' && $verifiedAt !== null && $source !== '' && $sourceVersion !== null) {
        try {
            $verifiedMoment = new DateTimeImmutable($verifiedAt, new DateTimeZone('UTC'));
            if ($verifiedMoment <= $now->setTimezone(new DateTimeZone('UTC'))->modify('+5 minutes')) {
                return ['ready'=>true,'reason_code'=>'ready','seller_state'=>(string)$profile['state_code'],'verified_at'=>$verifiedAt,'source_version'=>$sourceVersion];
            }
        } catch (Throwable) {
        }
    }
    return ['ready'=>false,'reason_code'=>$typedUs ? 'declared_tax_rate_needed' : $reason,'seller_state'=>(string)$profile['state_code'],'verified_at'=>$verifiedAt,'source_version'=>$sourceVersion];
}

/** The highest standard VAT rate in the world is 27 per cent. */
const STUDIO_TAX_INTERNATIONAL_RATE_CEILING_MILLIONTHS = 300000;

/** True for a saved business address outside the United States. */
function studio_tax_profile_is_international(?array $profile): bool
{
    $country = strtoupper(trim((string) ($profile['country_code'] ?? '')));
    return is_array($profile) && $country !== 'US' && preg_match('/^[A-Z]{2}$/', $country) === 1;
}

/** The payment company chosen under Payments: paypal, or '' before a choice. */
function studio_tax_selected_provider(int $studioId): string
{
    if ($studioId < 1 || !function_exists('studio_setting') || !function_exists('payment_provider_key_from_label')) {
        return '';
    }
    return payment_provider_key_from_label((string) studio_setting($studioId, 'payment_provider', ''));
}

/**
 * A US studio that sells through PayPal types its own sales tax rate
 * once, the way a studio abroad does. Buyers in the studio's state pay it on
 * the artwork; buyers elsewhere pay none. The rate is stored in the same column.
 */
function studio_tax_uses_typed_us_rate(?array $profile, string $provider): bool
{
    return is_array($profile)
        && strtoupper(trim((string) ($profile['country_code'] ?? ''))) === 'US'
        && in_array($provider, ['paypal'], true);
}

/**
 * The tax or VAT rate an artist outside the United States typed under Sales tax.
 * Read on its own so the address record keeps its original columns.
 *
 * @return array{rate:?int,set_at:?string}
 */
function studio_tax_international_rate(PDO $pdo, int $studioId): array
{
    $statement = $pdo->prepare('SELECT declared_rate_millionths,declared_rate_set_at FROM studio_tax_profiles WHERE studio_id=:studio_id');
    $statement->execute(['studio_id' => $studioId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || $row['declared_rate_millionths'] === null) {
        return ['rate' => null, 'set_at' => null];
    }
    $setAt = is_string($row['declared_rate_set_at']) && $row['declared_rate_set_at'] !== '' ? $row['declared_rate_set_at'] : null;
    return ['rate' => (int) $row['declared_rate_millionths'], 'set_at' => $setAt];
}

function studio_tax_save_international_rate(PDO $pdo, int $studioId, ?int $millionths, int $userId, DateTimeImmutable $now): void
{
    if ($millionths !== null && ($millionths < 0 || $millionths > STUDIO_TAX_INTERNATIONAL_RATE_CEILING_MILLIONTHS)) {
        throw new InvalidArgumentException('Enter a rate between 0% and 30%.');
    }
    $statement = $pdo->prepare(
        'UPDATE studio_tax_profiles
         SET declared_rate_millionths=:rate, declared_rate_set_at=:set_at, declared_rate_set_by_user_id=:user_id
         WHERE studio_id=:studio_id'
    );
    $statement->execute([
        'rate' => $millionths,
        'set_at' => $millionths === null ? null : $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'user_id' => $millionths === null ? null : $userId,
        'studio_id' => $studioId,
    ]);
}

/**
 * True when a save moves the business address to another country and the rate
 * sent with it is the old country's rate, still showing in the rate box. That
 * number is not saved back (issue #742); a different number typed in the same
 * click is the artist's new rate and is kept. Call it before the address save.
 */
function studio_tax_rate_carried_over(PDO $pdo, int $studioId, string $newCountry, mixed $submitted): bool
{
    $before = studio_tax_load_profile($pdo, $studioId);
    if (!is_array($before) || strtoupper((string) $before['country_code']) === strtoupper($newCountry)) {
        return false;
    }
    // Read the box as typed: 25, 25,0 and 25 % are the same number.
    $raw = str_replace(',', '.', trim(rtrim(trim((string) $submitted), '% ')));
    $typed = $raw === '' ? null : (is_numeric($raw) ? (int) round(((float) $raw) * 10000) : false);
    return $typed === studio_tax_international_rate($pdo, $studioId)['rate'];
}

/** The studio setting holding the state a US studio with a typed rate moved to. */
const STUDIO_TAX_RATE_MOVED_SETTING = 'tax_rate_moved_state';

/**
 * US with PayPal, moved to another state: the typed rate is kept,
 * and Selling asks the artist to check it until the rate is saved again
 * (issue #742). The state it moved to, or null when there is nothing to check.
 */
function studio_tax_rate_moved_state(int $studioId, ?array $profile): ?string
{
    if (!function_exists('studio_setting') || !studio_tax_uses_typed_us_rate($profile, studio_tax_selected_provider($studioId))) {
        return null;
    }
    $moved = strtoupper(trim((string) studio_setting($studioId, STUDIO_TAX_RATE_MOVED_SETTING, '')));
    return $moved !== '' && $moved === strtoupper((string) ($profile['state_code'] ?? '')) ? $moved : null;
}

/** Remember the state to check the rate for, or forget it with null. Writes only on a change. */
function studio_tax_rate_moved_remember(PDO $pdo, int $studioId, ?string $stateCode): void
{
    if (!function_exists('studio_setting') || !function_exists('save_studio_setting')) {
        return;
    }
    $value = $stateCode === null ? '' : strtoupper($stateCode);
    if ((string) studio_setting($studioId, STUDIO_TAX_RATE_MOVED_SETTING, '') !== $value) {
        save_studio_setting($pdo, $studioId, STUDIO_TAX_RATE_MOVED_SETTING, $value);
    }
}

/**
 * Every country an artist can work from, by its two-letter code, in English.
 *
 * @return array<string,string>
 */
function studio_country_names(): array
{
    return [
        'AF'=>'Afghanistan','AX'=>'Åland Islands','AL'=>'Albania','DZ'=>'Algeria','AS'=>'American Samoa',
        'AD'=>'Andorra','AO'=>'Angola','AI'=>'Anguilla','AQ'=>'Antarctica','AG'=>'Antigua & Barbuda',
        'AR'=>'Argentina','AM'=>'Armenia','AW'=>'Aruba','AU'=>'Australia','AT'=>'Austria','AZ'=>'Azerbaijan',
        'BS'=>'Bahamas','BH'=>'Bahrain','BD'=>'Bangladesh','BB'=>'Barbados','BY'=>'Belarus','BE'=>'Belgium',
        'BZ'=>'Belize','BJ'=>'Benin','BM'=>'Bermuda','BT'=>'Bhutan','BO'=>'Bolivia',
        'BA'=>'Bosnia & Herzegovina','BW'=>'Botswana','BV'=>'Bouvet Island','BR'=>'Brazil',
        'IO'=>'British Indian Ocean Territory','VG'=>'British Virgin Islands','BN'=>'Brunei','BG'=>'Bulgaria',
        'BF'=>'Burkina Faso','BI'=>'Burundi','KH'=>'Cambodia','CM'=>'Cameroon','CA'=>'Canada',
        'CV'=>'Cape Verde','BQ'=>'Caribbean Netherlands','KY'=>'Cayman Islands',
        'CF'=>'Central African Republic','TD'=>'Chad','CL'=>'Chile','CN'=>'China','CX'=>'Christmas Island',
        'CC'=>'Cocos (Keeling) Islands','CO'=>'Colombia','KM'=>'Comoros','CG'=>'Congo - Brazzaville',
        'CD'=>'Congo - Kinshasa','CK'=>'Cook Islands','CR'=>'Costa Rica','CI'=>'Côte d\'Ivoire',
        'HR'=>'Croatia','CU'=>'Cuba','CW'=>'Curaçao','CY'=>'Cyprus','CZ'=>'Czechia','DK'=>'Denmark',
        'DJ'=>'Djibouti','DM'=>'Dominica','DO'=>'Dominican Republic','EC'=>'Ecuador','EG'=>'Egypt',
        'SV'=>'El Salvador','GQ'=>'Equatorial Guinea','ER'=>'Eritrea','EE'=>'Estonia','SZ'=>'Eswatini',
        'ET'=>'Ethiopia','FK'=>'Falkland Islands','FO'=>'Faroe Islands','FJ'=>'Fiji','FI'=>'Finland',
        'FR'=>'France','GF'=>'French Guiana','PF'=>'French Polynesia','TF'=>'French Southern Territories',
        'GA'=>'Gabon','GM'=>'Gambia','GE'=>'Georgia','DE'=>'Germany','GH'=>'Ghana','GI'=>'Gibraltar',
        'GR'=>'Greece','GL'=>'Greenland','GD'=>'Grenada','GP'=>'Guadeloupe','GU'=>'Guam','GT'=>'Guatemala',
        'GG'=>'Guernsey','GN'=>'Guinea','GW'=>'Guinea-Bissau','GY'=>'Guyana','HT'=>'Haiti',
        'HM'=>'Heard & McDonald Islands','HN'=>'Honduras','HK'=>'Hong Kong','HU'=>'Hungary','IS'=>'Iceland',
        'IN'=>'India','ID'=>'Indonesia','IR'=>'Iran','IQ'=>'Iraq','IE'=>'Ireland','IM'=>'Isle of Man',
        'IL'=>'Israel','IT'=>'Italy','JM'=>'Jamaica','JP'=>'Japan','JE'=>'Jersey','JO'=>'Jordan',
        'KZ'=>'Kazakhstan','KE'=>'Kenya','KI'=>'Kiribati','KW'=>'Kuwait','KG'=>'Kyrgyzstan','LA'=>'Laos',
        'LV'=>'Latvia','LB'=>'Lebanon','LS'=>'Lesotho','LR'=>'Liberia','LY'=>'Libya','LI'=>'Liechtenstein',
        'LT'=>'Lithuania','LU'=>'Luxembourg','MO'=>'Macao','MG'=>'Madagascar','MW'=>'Malawi','MY'=>'Malaysia',
        'MV'=>'Maldives','ML'=>'Mali','MT'=>'Malta','MH'=>'Marshall Islands','MQ'=>'Martinique',
        'MR'=>'Mauritania','MU'=>'Mauritius','YT'=>'Mayotte','MX'=>'Mexico','FM'=>'Micronesia','MD'=>'Moldova',
        'MC'=>'Monaco','MN'=>'Mongolia','ME'=>'Montenegro','MS'=>'Montserrat','MA'=>'Morocco',
        'MZ'=>'Mozambique','MM'=>'Myanmar','NA'=>'Namibia','NR'=>'Nauru','NP'=>'Nepal','NL'=>'Netherlands',
        'NC'=>'New Caledonia','NZ'=>'New Zealand','NI'=>'Nicaragua','NE'=>'Niger','NG'=>'Nigeria','NU'=>'Niue',
        'NF'=>'Norfolk Island','KP'=>'North Korea','MK'=>'North Macedonia','MP'=>'Northern Mariana Islands',
        'NO'=>'Norway','OM'=>'Oman','PK'=>'Pakistan','PW'=>'Palau','PS'=>'Palestinian Territories',
        'PA'=>'Panama','PG'=>'Papua New Guinea','PY'=>'Paraguay','PE'=>'Peru','PH'=>'Philippines',
        'PN'=>'Pitcairn Islands','PL'=>'Poland','PT'=>'Portugal','PR'=>'Puerto Rico','QA'=>'Qatar',
        'RE'=>'Réunion','RO'=>'Romania','RU'=>'Russia','RW'=>'Rwanda','WS'=>'Samoa','SM'=>'San Marino',
        'ST'=>'São Tomé & Príncipe','SA'=>'Saudi Arabia','SN'=>'Senegal','RS'=>'Serbia','SC'=>'Seychelles',
        'SL'=>'Sierra Leone','SG'=>'Singapore','SX'=>'Sint Maarten','SK'=>'Slovakia','SI'=>'Slovenia',
        'SB'=>'Solomon Islands','SO'=>'Somalia','ZA'=>'South Africa',
        'GS'=>'South Georgia & South Sandwich Islands','KR'=>'South Korea','SS'=>'South Sudan','ES'=>'Spain',
        'LK'=>'Sri Lanka','BL'=>'St. Barthélemy','SH'=>'St. Helena','KN'=>'St. Kitts & Nevis',
        'LC'=>'St. Lucia','MF'=>'St. Martin','PM'=>'St. Pierre & Miquelon','VC'=>'St. Vincent & Grenadines',
        'SD'=>'Sudan','SR'=>'Suriname','SJ'=>'Svalbard & Jan Mayen','SE'=>'Sweden','CH'=>'Switzerland',
        'SY'=>'Syria','TW'=>'Taiwan','TJ'=>'Tajikistan','TZ'=>'Tanzania','TH'=>'Thailand','TL'=>'Timor-Leste',
        'TG'=>'Togo','TK'=>'Tokelau','TO'=>'Tonga','TT'=>'Trinidad & Tobago','TN'=>'Tunisia','TR'=>'Türkiye',
        'TM'=>'Turkmenistan','TC'=>'Turks & Caicos Islands','TV'=>'Tuvalu','UM'=>'U.S. Outlying Islands',
        'VI'=>'U.S. Virgin Islands','UG'=>'Uganda','UA'=>'Ukraine','AE'=>'United Arab Emirates',
        'GB'=>'United Kingdom','US'=>'United States','UY'=>'Uruguay','UZ'=>'Uzbekistan','VU'=>'Vanuatu',
        'VA'=>'Vatican City','VE'=>'Venezuela','VN'=>'Vietnam','WF'=>'Wallis & Futuna','EH'=>'Western Sahara',
        'YE'=>'Yemen','ZM'=>'Zambia','ZW'=>'Zimbabwe',
    ];
}
