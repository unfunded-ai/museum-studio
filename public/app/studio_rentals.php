<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/ui_text.php';

/*
 * Rentals: lending works for a fee to a film or TV set, a restaurant, an
 * office or another gallery (owner decision, 14 October 2026). Studio and
 * Studio Plus only, like commissions, because a rental bills money.
 *
 * Lifecycle: agreed, out, returned, with a condition
 * record going out and coming back, a printed custody receipt, and the shared
 * locations and artwork_movements tables for "Where it is". The artist sets
 * the dates, the fee, how much is paid up front and when the rest is due.
 */

const STUDIO_RENTAL_STATUSES = ['agreed', 'out', 'returned', 'cancelled'];
const STUDIO_RENTAL_FEE_BASES = ['whole', 'week', 'month'];
const STUDIO_RENTAL_REST_DUE = ['return', 'monthly', 'date'];
const STUDIO_RENTAL_INSURANCE = ['renter', 'artist', 'none'];
const STUDIO_RENTAL_PAYMENT_METHODS = ['bank_transfer', 'card', 'check', 'zelle', 'venmo', 'paypal', 'cash', 'other'];
const STUDIO_PLACE_KINDS = ['studio', 'storage', 'gallery', 'fair', 'other'];
const STUDIO_RENTAL_FORM_FIELDS = ['rental_contact_id', 'rental_new_name', 'rental_new_email', 'rental_production', 'rental_on_camera', 'rental_works', 'rental_start_on', 'rental_end_on',
    'rental_fee', 'rental_fee_basis', 'rental_upfront_percent', 'rental_rest_due', 'rental_rest_due_on', 'rental_deposit', 'rental_delivery', 'rental_insurance_by', 'rental_payment_terms', 'rental_note'];

/* The three rental tables are created by apply_studio_rentals_migration() in schema.php. */

/* ---------- Words ---------- */

function studio_place_label(string $kind): string
{
    return match ($kind) {
        'storage' => t('rentals.place.storage', 'In storage'),
        'gallery' => t('rentals.place.gallery', 'At a gallery'),
        'fair' => t('rentals.place.fair', 'At an art fair'),
        'other' => t('rentals.place.other', 'Somewhere else'),
        'rental_client' => t('rentals.place.rental', 'Out on rental'),
        default => t('rentals.place.studio', 'In my studio'),
    };
}

function studio_rental_method_label(string $method): string
{
    return match ($method) {
        'bank_transfer' => t('rentals.method.bank_transfer', 'Bank transfer'),
        'card' => t('rentals.method.card', 'Card'),
        'check' => t('rentals.method.check', 'Check'),
        'zelle' => t('rentals.method.zelle', 'Zelle'),
        'venmo' => t('rentals.method.venmo', 'Venmo'),
        'paypal' => t('rentals.method.paypal', 'PayPal'),
        'cash' => t('rentals.method.cash', 'Cash'),
        default => t('rentals.method.other', 'Other'),
    };
}

function studio_rental_date(string $date, int $studioId): string
{
    return $date === '' ? '' : studio_format_date('M j, Y', $date, $studioId);
}

/** "Ivory Hour", "Ivory Hour and Night Signal", "Ivory Hour and 2 more". */
function studio_rental_titles(array $items): string
{
    $titles = array_values(array_map(static fn (array $item): string => (string) $item['title'], $items));
    if ($titles === []) return t('rentals.titles.none', 'No works');
    if (count($titles) === 1) return $titles[0];
    if (count($titles) === 2) return t('rentals.titles.two', '{first} and {second}', ['first' => $titles[0], 'second' => $titles[1]]);
    return t('rentals.titles.more', '{first} and {count} more', ['first' => $titles[0], 'count' => count($titles) - 1]);
}

function studio_rental_fee_phrase(array $rental): string
{
    $fee = format_money((int) $rental['fee_minor'], (string) $rental['currency_code']);
    return match ((string) $rental['fee_basis']) {
        'week' => t('rentals.fee.week', '{fee} a week', ['fee' => $fee]),
        'month' => t('rentals.fee.month', '{fee} a month', ['fee' => $fee]),
        default => t('rentals.fee.whole', '{fee} for the whole rental', ['fee' => $fee]),
    };
}

/* ---------- Arithmetic ---------- */

/** Rental months, a started month counted as a whole one. Oct 1 to Dec 14 is 3. */
function studio_rental_months(string $start, string $end): int
{
    $diff = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end));
    $months = $diff->y * 12 + $diff->m + ($diff->d > 0 ? 1 : 0);
    return max(1, $months);
}

/** Rental weeks, a started week counted as a whole one. */
function studio_rental_weeks(string $start, string $end): int
{
    $days = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days;
    return max(1, (int) ceil($days / 7));
}

function studio_rental_total_fee(int $feeMinor, string $basis, string $start, string $end): int
{
    return match ($basis) {
        'week' => $feeMinor * studio_rental_weeks($start, $end),
        'month' => $feeMinor * studio_rental_months($start, $end),
        default => $feeMinor,
    };
}

/**
 * Every amount the renter owes and when. Up front is due the day the works go
 * out. The rest is due when they come back, on a chosen date, or month by month
 * (from the start when nothing is paid up front, otherwise from the second month).
 * Delivery travels with the first payment. The deposit is held and given back.
 *
 * @return list<array{kind:string,amount:int,due_on:string,sequence_number:int,sequence_total:int}>
 */
function studio_rental_schedule(array $rental): array
{
    $start = (string) $rental['start_on'];
    $end = (string) $rental['end_on'];
    $total = (int) $rental['total_fee_minor'];
    $percent = max(0.0, min(100.0, (float) $rental['upfront_percent']));
    $upfront = (int) round($total * $percent / 100);
    $rest = max(0, $total - $upfront);
    $lines = [];
    if ($upfront > 0) $lines[] = ['kind' => 'upfront', 'amount' => $upfront, 'due_on' => $start, 'sequence_number' => 1, 'sequence_total' => 1];
    if ($rest > 0) {
        $restDue = (string) $rental['rest_due'];
        if ($restDue === 'monthly') {
            $months = studio_rental_months($start, $end);
            $count = $upfront > 0 ? max(1, $months - 1) : $months;
            $offset = $upfront > 0 ? 1 : 0;
            $base = intdiv($rest, $count);
            for ($i = 0; $i < $count; $i++) {
                $due = (new DateTimeImmutable($start))->modify('+' . ($i + $offset) . ' month')->format('Y-m-d');
                if ($due > $end) $due = $end;
                $amount = $i === $count - 1 ? $rest - $base * ($count - 1) : $base;
                $lines[] = ['kind' => 'installment', 'amount' => $amount, 'due_on' => $due, 'sequence_number' => $i + 1, 'sequence_total' => $count];
            }
        } else {
            $due = $restDue === 'date' && !empty($rental['rest_due_on']) ? (string) $rental['rest_due_on'] : $end;
            $lines[] = ['kind' => 'balance', 'amount' => $rest, 'due_on' => $due, 'sequence_number' => 1, 'sequence_total' => 1];
        }
    }
    $delivery = (int) $rental['delivery_minor'];
    if ($delivery > 0) {
        $first = $lines === [] ? $start : min(array_column($lines, 'due_on'));
        $lines[] = ['kind' => 'delivery', 'amount' => $delivery, 'due_on' => $first, 'sequence_number' => 1, 'sequence_total' => 1];
    }
    $deposit = (int) $rental['deposit_minor'];
    if ($deposit > 0) $lines[] = ['kind' => 'deposit', 'amount' => $deposit, 'due_on' => $start, 'sequence_number' => 1, 'sequence_total' => 1];
    return $lines;
}

/* ---------- Reading ---------- */

function studio_rental_find(int $studioId, int $rentalId): ?array
{
    $q = db()->prepare('SELECT r.*,c.name contact_name,c.email contact_email,c.address_line1,c.address_line2,c.city,c.region,c.postal_code,c.country_code
        FROM studio_rentals r JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id WHERE r.id=:id AND r.studio_id=:studio_id');
    $q->execute(['id' => $rentalId, 'studio_id' => $studioId]);
    $row = $q->fetch();
    return $row ?: null;
}

function studio_rental_items(int $studioId, int $rentalId): array
{
    $q = db()->prepare('SELECT ri.*,a.title,a.inventory_id,a.height,a.width,a.depth,a.dimension_unit,a.price_minor,a.currency_code,a.year_created,a.medium_materials,a.updated_at artwork_updated_at,i.storage_path primary_image,l.location_type place_kind
        FROM studio_rental_items ri JOIN artworks a ON a.id=ri.artwork_id AND a.studio_id=ri.studio_id
        LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0
        LEFT JOIN locations l ON l.id=a.current_location_id AND l.studio_id=a.studio_id
        WHERE ri.rental_id=:rental_id AND ri.studio_id=:studio_id ORDER BY ri.id');
    $q->execute(['rental_id' => $rentalId, 'studio_id' => $studioId]);
    return $q->fetchAll();
}

function studio_rental_payments(int $studioId, int $rentalId): array
{
    $q = db()->prepare("SELECT * FROM studio_rental_payments WHERE rental_id=:rental_id AND studio_id=:studio_id ORDER BY due_on, FIELD(kind,'upfront','installment','balance','delivery','extension','deposit'), sequence_number, id");
    $q->execute(['rental_id' => $rentalId, 'studio_id' => $studioId]);
    return $q->fetchAll();
}

/** Money summary: everything the renter owes (deposit apart), what arrived, what is still to come. */
function studio_rental_money(array $payments): array
{
    $owed = 0; $received = 0;
    foreach ($payments as $line) {
        if ((string) $line['kind'] === 'deposit' || (string) $line['status'] === 'cancelled') continue;
        $owed += (int) $line['amount_minor'];
        $received += (int) $line['paid_minor'];
    }
    return ['owed' => $owed, 'received' => $received, 'due' => max(0, $owed - $received)];
}

/** The open rental (agreed or out) holding this work, if any. */
function studio_artwork_open_rental(int $studioId, int $artworkId): ?array
{
    try {
        $q = db()->prepare("SELECT r.id,r.rental_number,r.status,r.start_on,r.end_on,c.name contact_name FROM studio_rental_items ri
            JOIN studio_rentals r ON r.id=ri.rental_id AND r.studio_id=ri.studio_id JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id
            WHERE ri.studio_id=:studio_id AND ri.artwork_id=:artwork_id AND r.status IN ('agreed','out') ORDER BY FIELD(r.status,'out','agreed'), r.start_on LIMIT 1");
        $q->execute(['studio_id' => $studioId, 'artwork_id' => $artworkId]);
        $row = $q->fetch();
        return $row ?: null;
    } catch (Throwable) {
        return null; // Before the migration runs, nothing is on rental.
    }
}

/** Where the work is, in plain words, for the artwork summary. */
function studio_artwork_place_text(array $artwork, int $studioId): string
{
    $rental = studio_artwork_open_rental($studioId, (int) $artwork['id']);
    if ($rental && (string) $rental['status'] === 'out') {
        return t('rentals.place.out_to', 'On rental to {renter}, back {date}', ['renter' => (string) $rental['contact_name'], 'date' => studio_format_date('M j', (string) $rental['end_on'], $studioId)]);
    }
    $place = studio_artwork_place($studioId, $artwork);
    return studio_place_words($place['kind'], $place['name']);
}

/** "In my studio", "At Reyes Gallery", "In storage, Unit 4". */
function studio_place_words(string $kind, string $name): string
{
    if ($name === '' || $kind === 'studio') return studio_place_label($kind);
    return match ($kind) {
        'gallery', 'fair' => t('rentals.place.at_named', 'At {name}', ['name' => $name]),
        'storage' => t('rentals.place.storage_named', 'In storage, {name}', ['name' => $name]),
        'rental_client' => t('rentals.place.rental_named', 'On rental to {name}', ['name' => $name]),
        default => $name,
    };
}

/** The work's place: a kind code and the name the artist typed. Nothing saved means the studio. */
function studio_artwork_place(int $studioId, array $artwork): array
{
    $locationId = (int) ($artwork['current_location_id'] ?? 0);
    if ($locationId < 1) return ['kind' => 'studio', 'name' => ''];
    $q = db()->prepare('SELECT name,location_type FROM locations WHERE id=:id AND studio_id=:studio_id');
    $q->execute(['id' => $locationId, 'studio_id' => $studioId]);
    $row = $q->fetch();
    if (!$row) return ['kind' => 'studio', 'name' => ''];
    $kind = (string) $row['location_type'];
    if (!in_array($kind, STUDIO_PLACE_KINDS, true) && $kind !== 'rental_client') $kind = 'other';
    return ['kind' => $kind, 'name' => trim((string) $row['name'])];
}

/* ---------- Places ---------- */

function studio_place_location_id(PDO $pdo, int $studioId, string $kind, string $name, string $now): int
{
    $name = mb_substr(trim($name), 0, 180);
    $find = $pdo->prepare("SELECT id FROM locations WHERE studio_id=:studio_id AND location_type=:type AND name=:name AND status='active' ORDER BY id LIMIT 1");
    $find->execute(['studio_id' => $studioId, 'type' => $kind, 'name' => $name]);
    $id = (int) $find->fetchColumn();
    if ($id > 0) return $id;
    $pdo->prepare("INSERT INTO locations (studio_id,name,location_type,status,created_at,updated_at) VALUES (:studio_id,:name,:type,'active',:created_at,:updated_at)")
        ->execute(['studio_id' => $studioId, 'name' => $name, 'type' => $kind, 'created_at' => $now, 'updated_at' => $now]);
    return (int) $pdo->lastInsertId();
}

/** Move one work to a place and remember the move. Returns true when it actually moved. */
function studio_artwork_move(PDO $pdo, array $user, int $artworkId, int $toLocationId, string $type, string $note, string $now): bool
{
    $studioId = (int) $user['studio_id'];
    $q = $pdo->prepare('SELECT current_location_id FROM artworks WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
    $q->execute(['id' => $artworkId, 'studio_id' => $studioId]);
    $from = $q->fetchColumn();
    if ($from === false) throw new InvalidArgumentException(t('rentals.error.work_missing', 'One of the works could not be found.'));
    $fromId = $from === null ? null : (int) $from;
    if ($fromId === $toLocationId) return false;
    $pdo->prepare('INSERT INTO artwork_movements (studio_id,artwork_id,from_location_id,to_location_id,movement_type,note,moved_by_user_id,moved_at) VALUES (:studio_id,:artwork_id,:from_id,:to_id,:type,:note,:user_id,:moved_at)')
        ->execute(['studio_id' => $studioId, 'artwork_id' => $artworkId, 'from_id' => $fromId, 'to_id' => $toLocationId, 'type' => $type, 'note' => mb_substr($note, 0, 2000), 'user_id' => (int) $user['id'], 'moved_at' => $now]);
    $pdo->prepare('UPDATE artworks SET current_location_id=:location_id,row_version=row_version+1,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')
        ->execute(['location_id' => $toLocationId, 'updated_at' => $now, 'id' => $artworkId, 'studio_id' => $studioId]);
    return true;
}

/** Saved from the artwork's Price tab, on the plans with Where each work is. A work out on rental stays where the rental put it. */
function studio_artwork_save_place(array $user, int $artworkId, array $input): void
{
    if (!array_key_exists('where_kind', $input)) return;
    $studioId = (int) $user['studio_id'];
    $rental = studio_artwork_open_rental($studioId, $artworkId);
    if ($rental && (string) $rental['status'] === 'out') return;
    $kind = in_array($input['where_kind'] ?? '', STUDIO_PLACE_KINDS, true) ? (string) $input['where_kind'] : 'studio';
    $name = $kind === 'studio' ? '' : mb_substr(trim((string) ($input['where_name'] ?? '')), 0, 180);
    $now = gmdate('Y-m-d H:i:s');
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $current = $pdo->prepare('SELECT current_location_id FROM artworks WHERE id=:id AND studio_id=:studio_id');
        $current->execute(['id' => $artworkId, 'studio_id' => $studioId]);
        $place = studio_artwork_place($studioId, ['current_location_id' => $current->fetchColumn()]);
        if ($place['kind'] !== $kind || $place['name'] !== $name) {
            $locationId = studio_place_location_id($pdo, $studioId, $kind, $name, $now);
            if (studio_artwork_move($pdo, $user, $artworkId, $locationId, 'moved', $name !== '' ? $name : studio_place_label($kind), $now) && function_exists('record_history_add')) {
                record_history_add($user, $artworkId, 'place_changed', t('rentals.history.moved', 'Where it is changed to {place}.', ['place' => $name !== '' ? $name : studio_place_label($kind)]));
            }
        }
        if ($own) $pdo->commit();
    } catch (Throwable $fault) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $fault;
    }
}

/* ---------- Today ---------- */

/** Works coming back soon or late, and rental money that is due. */
function studio_rental_attention_items(int $studioId, string $today): array
{
    try {
        $soon = (new DateTimeImmutable($today))->modify('+3 days')->format('Y-m-d');
        $q = db()->prepare("SELECT r.id,r.end_on,c.name contact_name FROM studio_rentals r JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id WHERE r.studio_id=:studio_id AND r.status='out' AND r.end_on<=:soon ORDER BY r.end_on LIMIT 3");
        $q->execute(['studio_id' => $studioId, 'soon' => $soon]);
        $items = [];
        foreach ($q->fetchAll() as $row) {
            $works = studio_rental_titles(studio_rental_items($studioId, (int) $row['id']));
            $late = (string) $row['end_on'] < $today;
            $items[] = [
                'tone' => $late ? 'rust' : 'ochre', 'icon' => 'truck',
                'title' => t('rentals.today.back_title', '{works} comes back from {renter}', ['works' => $works, 'renter' => (string) $row['contact_name']]),
                'note' => $late
                    ? t('rentals.today.back_late', 'It was due back on {date}. Record the return when it is home.', ['date' => studio_rental_date((string) $row['end_on'], $studioId)])
                    : t('rentals.today.back_soon', 'Due back on {date}. Check its condition when it arrives.', ['date' => studio_rental_date((string) $row['end_on'], $studioId)]),
                'action' => t('rentals.today.open', 'Open rental'),
                'href' => url('rental', ['id' => (int) $row['id']]),
            ];
        }
        $q = db()->prepare("SELECT r.id,r.start_on,c.name contact_name FROM studio_rentals r JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id WHERE r.studio_id=:studio_id AND r.status='agreed' AND r.start_on<=:today ORDER BY r.start_on LIMIT 3");
        $q->execute(['studio_id' => $studioId, 'today' => $today]);
        foreach ($q->fetchAll() as $row) {
            $items[] = [
                'tone' => 'ochre', 'icon' => 'truck',
                'title' => t('rentals.today.out_title', '{works} goes out to {renter}', ['works' => studio_rental_titles(studio_rental_items($studioId, (int) $row['id'])), 'renter' => (string) $row['contact_name']]),
                'note' => t('rentals.today.out_note', 'The rental starts {date}. Record the condition and mark it out on rental when it leaves.', ['date' => studio_rental_date((string) $row['start_on'], $studioId)]),
                'action' => t('rentals.today.open', 'Open rental'),
                'href' => url('rental', ['id' => (int) $row['id']]),
            ];
        }
        $q = db()->prepare("SELECT r.id,c.name contact_name,r.currency_code,MIN(p.due_on) first_due,SUM(p.amount_minor-p.paid_minor) owed FROM studio_rental_payments p
            JOIN studio_rentals r ON r.id=p.rental_id AND r.studio_id=p.studio_id JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id
            WHERE p.studio_id=:studio_id AND p.status IN ('due','partial') AND p.kind<>'deposit' AND p.due_on<=:today AND r.status IN ('agreed','out','returned')
            GROUP BY r.id,c.name,r.currency_code ORDER BY first_due LIMIT 3");
        $q->execute(['studio_id' => $studioId, 'today' => $today]);
        foreach ($q->fetchAll() as $row) {
            $items[] = [
                'tone' => (string) $row['first_due'] < $today ? 'rust' : 'ochre', 'icon' => 'receipt',
                'title' => t('rentals.today.owes_title', '{renter} owes {amount} for a rental', ['renter' => (string) $row['contact_name'], 'amount' => format_money((int) $row['owed'], (string) $row['currency_code'])]),
                'note' => t('rentals.today.owes_note', 'Due since {date}. Record the payment when it arrives.', ['date' => studio_rental_date((string) $row['first_due'], $studioId)]),
                'action' => t('rentals.today.open', 'Open rental'),
                'href' => url('rental', ['id' => (int) $row['id']]),
            ];
        }
        return $items;
    } catch (Throwable) {
        return [];
    }
}

/* ---------- Saving ---------- */

function studio_rental_next_number(PDO $pdo, int $studioId): string
{
    $q = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(rental_number,3) AS UNSIGNED)),0) FROM studio_rentals WHERE studio_id=:studio_id AND rental_number LIKE 'R-%'");
    $q->execute(['studio_id' => $studioId]);
    return 'R-' . str_pad((string) ((int) $q->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
}

function studio_rental_money_input(string $field, string $label): int
{
    $raw = trim((string) ($_POST[$field] ?? ''));
    if ($raw === '') return 0;
    try {
        return money_to_minor($raw);
    } catch (InvalidArgumentException) {
        throw new InvalidArgumentException(t('rentals.error.money', 'Enter {label} as an amount, for example 1,000, or leave it blank.', ['label' => $label]));
    }
}

/** Read and check the Rent out a work form. */
function studio_rental_input(int $studioId, ?int $editingId = null): array
{
    $contactId = (int) ($_POST['rental_contact_id'] ?? 0);
    $newName = trim((string) ($_POST['rental_new_name'] ?? ''));
    $newEmail = trim((string) ($_POST['rental_new_email'] ?? ''));
    if ($contactId < 1 && $newName === '') throw new InvalidArgumentException(t('rentals.error.renter', 'Choose the renter, or type the name of someone new.'));
    if ($newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException(t('rentals.error.email', 'Enter a valid email for the renter, or leave it blank.'));
    $works = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['rental_works'] ?? [])), static fn (int $id): bool => $id > 0)));
    if ($works === []) throw new InvalidArgumentException(t('rentals.error.works', 'Choose at least one work to rent out.'));
    if (count($works) > 60) throw new InvalidArgumentException(t('rentals.error.too_many', 'Choose up to 60 works for one rental.'));
    $start = module_date($_POST['rental_start_on'] ?? '');
    $end = module_date($_POST['rental_end_on'] ?? '');
    if ($start === null) throw new InvalidArgumentException(t('rentals.error.start', 'Choose the day the works go out.'));
    if ($end === null) throw new InvalidArgumentException(t('rentals.error.end', 'Choose the day the works come back.'));
    if ($end < $start) throw new InvalidArgumentException(t('rentals.error.order', 'The works must come back on or after the day they go out.'));
    $basis = in_array($_POST['rental_fee_basis'] ?? '', STUDIO_RENTAL_FEE_BASES, true) ? (string) $_POST['rental_fee_basis'] : 'whole';
    $fee = studio_rental_money_input('rental_fee', t('rentals.label.fee', 'the fee'));
    $percentRaw = trim((string) ($_POST['rental_upfront_percent'] ?? '0'));
    if ($percentRaw === '') $percentRaw = '0';
    if (!is_numeric($percentRaw) || (float) $percentRaw < 0 || (float) $percentRaw > 100) throw new InvalidArgumentException(t('rentals.error.percent', 'Enter how much is paid up front as a percentage from 0 to 100.'));
    $restDue = in_array($_POST['rental_rest_due'] ?? '', STUDIO_RENTAL_REST_DUE, true) ? (string) $_POST['rental_rest_due'] : 'return';
    $restDueOn = null;
    if ($restDue === 'date') {
        $restDueOn = module_date($_POST['rental_rest_due_on'] ?? '');
        if ($restDueOn === null) throw new InvalidArgumentException(t('rentals.error.rest_date', 'Choose the date the rest is due.'));
        if ($restDueOn < $start) throw new InvalidArgumentException(t('rentals.error.rest_order', 'The rest cannot be due before the works go out.'));
    }
    $insurance = in_array($_POST['rental_insurance_by'] ?? '', STUDIO_RENTAL_INSURANCE, true) ? (string) $_POST['rental_insurance_by'] : 'renter';
    $values = [
        'contact_id' => $contactId, 'new_name' => mb_substr($newName, 0, 255), 'new_email' => $newEmail,
        'production_text' => nullable_text(mb_substr((string) ($_POST['rental_production'] ?? ''), 0, 255)),
        'on_camera' => ($_POST['rental_on_camera'] ?? '') === 'yes' ? 1 : 0,
        'works' => $works, 'start_on' => $start, 'end_on' => $end, 'fee_minor' => $fee, 'fee_basis' => $basis,
        'total_fee_minor' => studio_rental_total_fee($fee, $basis, $start, $end), 'upfront_percent' => round((float) $percentRaw, 2),
        'rest_due' => $restDue, 'rest_due_on' => $restDueOn,
        'deposit_minor' => studio_rental_money_input('rental_deposit', t('rentals.label.deposit', 'the deposit')),
        'delivery_minor' => studio_rental_money_input('rental_delivery', t('rentals.label.delivery', 'delivery and pickup')),
        'insurance_by' => $insurance,
        'payment_terms' => nullable_text(mb_substr((string) ($_POST['rental_payment_terms'] ?? ''), 0, 240)),
        'private_note' => nullable_text($_POST['rental_note'] ?? null),
    ];
    // The works must be this studio's, not sold or removed, and not already in another open rental.
    $placeholders = implode(',', array_fill(0, count($works), '?'));
    $q = db()->prepare("SELECT id,title,availability_status FROM artworks WHERE studio_id=? AND deleted_at IS NULL AND id IN ($placeholders)");
    $q->execute(array_merge([$studioId], $works));
    $found = $q->fetchAll();
    if (count($found) !== count($works)) throw new InvalidArgumentException(t('rentals.error.work_missing', 'One of the works could not be found.'));
    foreach ($found as $work) {
        if ((string) $work['availability_status'] === 'sold') throw new InvalidArgumentException(t('rentals.error.sold', '{title} is sold, so it cannot be rented out.', ['title' => (string) $work['title']]));
        if ((string) $work['availability_status'] === 'reserved') throw new InvalidArgumentException(t('rentals.error.held', '{title} is being held for someone, so it cannot be rented out.', ['title' => (string) $work['title']]));
    }
    $busy = db()->prepare("SELECT a.title FROM studio_rental_items ri JOIN studio_rentals r ON r.id=ri.rental_id AND r.studio_id=ri.studio_id JOIN artworks a ON a.id=ri.artwork_id AND a.studio_id=ri.studio_id
        WHERE ri.studio_id=? AND r.status IN ('agreed','out') AND r.id<>? AND ri.artwork_id IN ($placeholders) LIMIT 1");
    $busy->execute(array_merge([$studioId, (int) $editingId], $works));
    $taken = $busy->fetchColumn();
    if ($taken !== false) throw new InvalidArgumentException(t('rentals.error.busy', '{title} is already in another rental. Finish or cancel that one first.', ['title' => (string) $taken]));
    return $values;
}

function studio_rental_write_schedule(PDO $pdo, int $studioId, int $rentalId, array $rental, string $now): void
{
    $insert = $pdo->prepare("INSERT INTO studio_rental_payments (studio_id,rental_id,kind,sequence_number,sequence_total,amount_minor,due_on,status,created_at,updated_at) VALUES (:studio_id,:rental_id,:kind,:number,:total,:amount,:due_on,'due',:created_at,:updated_at)");
    foreach (studio_rental_schedule($rental) as $line) {
        $insert->execute(['studio_id' => $studioId, 'rental_id' => $rentalId, 'kind' => $line['kind'], 'number' => $line['sequence_number'], 'total' => $line['sequence_total'],
            'amount' => $line['amount'], 'due_on' => $line['due_on'], 'created_at' => $now, 'updated_at' => $now]);
    }
}

/** Create a rental, or change one that has not gone out and has no money recorded yet. */
function studio_rental_save(array $user): int
{
    $studioId = (int) $user['studio_id'];
    $rentalId = max(0, (int) ($_POST['rental_id'] ?? 0));
    $existing = $rentalId > 0 ? studio_rental_find($studioId, $rentalId) : null;
    if ($rentalId > 0 && !$existing) throw new InvalidArgumentException(t('rentals.error.missing', 'That rental could not be found.'));
    $v = studio_rental_input($studioId, $rentalId ?: null);
    $now = gmdate('Y-m-d H:i:s');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($existing) {
            $lock = $pdo->prepare('SELECT status FROM studio_rentals WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
            $lock->execute(['id' => $rentalId, 'studio_id' => $studioId]);
            if ((string) $lock->fetchColumn() !== 'agreed') throw new InvalidArgumentException(t('rentals.error.locked', 'A rental can only be changed before the works go out.'));
            $paid = $pdo->prepare('SELECT COUNT(*) FROM studio_rental_payments WHERE rental_id=:id AND studio_id=:studio_id AND paid_minor>0');
            $paid->execute(['id' => $rentalId, 'studio_id' => $studioId]);
            if ((int) $paid->fetchColumn() > 0) throw new InvalidArgumentException(t('rentals.error.paid', 'Money is already recorded on this rental, so its terms cannot change. Use Extend for more time.'));
        }
        $contactId = $v['contact_id'];
        if ($contactId > 0) {
            $owned = $pdo->prepare('SELECT id FROM contacts WHERE id=:id AND studio_id=:studio_id');
            $owned->execute(['id' => $contactId, 'studio_id' => $studioId]);
            if (!$owned->fetchColumn()) throw new InvalidArgumentException(t('rentals.error.renter_missing', 'That renter could not be found.'));
        } else {
            $pdo->prepare('INSERT INTO contacts (studio_id,name,email,notes,created_at,updated_at) VALUES (:studio_id,:name,:email,:notes,:created_at,:updated_at)')->execute([
                'studio_id' => $studioId, 'name' => $v['new_name'], 'email' => $v['new_email'] === '' ? null : mb_strtolower($v['new_email']),
                'notes' => t('rentals.people.note', 'Added with a rental.'), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $contactId = (int) $pdo->lastInsertId();
        }
        $columns = ['contact_id' => $contactId, 'production_text' => $v['production_text'], 'on_camera' => $v['on_camera'], 'start_on' => $v['start_on'], 'end_on' => $v['end_on'],
            'fee_minor' => $v['fee_minor'], 'fee_basis' => $v['fee_basis'], 'total_fee_minor' => $v['total_fee_minor'], 'upfront_percent' => $v['upfront_percent'],
            'rest_due' => $v['rest_due'], 'rest_due_on' => $v['rest_due_on'], 'deposit_minor' => $v['deposit_minor'], 'delivery_minor' => $v['delivery_minor'],
            'insurance_by' => $v['insurance_by'], 'payment_terms' => $v['payment_terms'], 'private_note' => $v['private_note'], 'updated_at' => $now];
        if ($existing) {
            $set = implode(',', array_map(static fn (string $c): string => $c . '=:' . $c, array_keys($columns)));
            $pdo->prepare("UPDATE studio_rentals SET $set WHERE id=:id AND studio_id=:studio_id")->execute($columns + ['id' => $rentalId, 'studio_id' => $studioId]);
            $pdo->prepare('DELETE FROM studio_rental_payments WHERE rental_id=:id AND studio_id=:studio_id')->execute(['id' => $rentalId, 'studio_id' => $studioId]);
            $pdo->prepare('DELETE FROM studio_rental_items WHERE rental_id=:id AND studio_id=:studio_id')->execute(['id' => $rentalId, 'studio_id' => $studioId]);
        } else {
            $columns += ['studio_id' => $studioId, 'rental_number' => studio_rental_next_number($pdo, $studioId), 'status' => 'agreed',
                'terms_text' => nullable_text((string) studio_setting($studioId, 'rental_terms_text', '')), 'currency_code' => (string) $user['currency_code'],
                'created_by_user_id' => (int) $user['id'], 'created_at' => $now];
            $pdo->prepare('INSERT INTO studio_rentals (' . implode(',', array_keys($columns)) . ') VALUES (:' . implode(',:', array_keys($columns)) . ')')->execute($columns);
            $rentalId = (int) $pdo->lastInsertId();
        }
        $item = $pdo->prepare('INSERT INTO studio_rental_items (studio_id,rental_id,artwork_id,created_at,updated_at) VALUES (:studio_id,:rental_id,:artwork_id,:created_at,:updated_at)');
        foreach ($v['works'] as $artworkId) $item->execute(['studio_id' => $studioId, 'rental_id' => $rentalId, 'artwork_id' => $artworkId, 'created_at' => $now, 'updated_at' => $now]);
        studio_rental_write_schedule($pdo, $studioId, $rentalId, $v, $now);
        audit_event($existing ? 'rental.changed' : 'rental.created', (int) $user['id'], $studioId, ['rental_id' => $rentalId]);
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $fault;
    }
    return $rentalId;
}

/** Lock one rental row for a change and return it. */
function studio_rental_for_update(PDO $pdo, int $studioId, int $rentalId): array
{
    $q = $pdo->prepare('SELECT r.*,c.name contact_name FROM studio_rentals r JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id WHERE r.id=:id AND r.studio_id=:studio_id FOR UPDATE');
    $q->execute(['id' => $rentalId, 'studio_id' => $studioId]);
    $row = $q->fetch();
    if (!$row) throw new InvalidArgumentException(t('rentals.error.missing', 'That rental could not be found.'));
    return $row;
}

/** Every rental action posts to the rental page. */
function handle_studio_rental_page(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    verify_csrf();
    $studioId = (int) $user['studio_id'];
    $action = (string) ($_POST['rental_action'] ?? '');
    $rentalId = max(0, (int) ($_POST['rental_id'] ?? ($_GET['id'] ?? 0)));
    $returnArtwork = max(0, (int) ($_POST['return_artwork'] ?? 0));
    $back = $rentalId > 0 ? url('rental', ['id' => $rentalId]) : ($returnArtwork > 0 ? url('artwork', ['id' => $returnArtwork]) : url('sales', ['view' => 'rentals']));
    try {
        if ($action === 'save') {
            $rentalId = studio_rental_save($user);
            flash('success', t('rentals.flash.saved', 'The rental is saved. Mark it out on rental when the works leave.'));
            redirect($returnArtwork > 0 ? url('artwork', ['id' => $returnArtwork]) : url('rental', ['id' => $rentalId]));
        }
        $pdo = db();
        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $rental = studio_rental_for_update($pdo, $studioId, $rentalId);
            $status = (string) $rental['status'];
            $items = studio_rental_items($studioId, $rentalId);
            $message = '';
            if ($action === 'out') {
                if ($status !== 'agreed') throw new InvalidArgumentException(t('rentals.error.not_agreed', 'Only a rental that has not gone out can be marked out.'));
                $conditions = (array) ($_POST['condition_out'] ?? []);
                $location = studio_place_location_id($pdo, $studioId, 'rental_client', (string) $rental['contact_name'], $now);
                $note = t('rentals.history.out', 'Out on rental {number} to {renter}, back {date}.', ['number' => (string) $rental['rental_number'], 'renter' => (string) $rental['contact_name'], 'date' => studio_rental_date((string) $rental['end_on'], $studioId)]);
                foreach ($items as $item) {
                    $condition = mb_substr(trim((string) ($conditions[(int) $item['artwork_id']] ?? '')), 0, 2000);
                    if ($condition === '') throw new InvalidArgumentException(t('rentals.error.condition_out', 'Write one line about the condition of {title} before it leaves.', ['title' => (string) $item['title']]));
                    $pdo->prepare('UPDATE studio_rental_items SET condition_out=:condition,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute(['condition' => $condition, 'updated_at' => $now, 'id' => (int) $item['id'], 'studio_id' => $studioId]);
                    studio_artwork_move($pdo, $user, (int) $item['artwork_id'], $location, 'rental_out', $note, $now);
                    if (function_exists('record_history_add')) record_history_add($user, (int) $item['artwork_id'], 'rental_out', $note);
                }
                $signed = !empty($_POST['receipt_signed']) ? (module_date($_POST['signed_on'] ?? '') ?? studio_today($studioId)) : null;
                $pdo->prepare("UPDATE studio_rentals SET status='out',out_at=:out_at,out_signed_on=:signed,updated_at=:now WHERE id=:id AND studio_id=:studio_id")->execute(['out_at' => $now, 'now' => $now, 'signed' => $signed, 'id' => $rentalId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.out', 'Marked out on rental. Each work now shows where it is and when it comes back.');
            } elseif ($action === 'return') {
                if ($status !== 'out') throw new InvalidArgumentException(t('rentals.error.not_out', 'Only a rental that is out can be returned.'));
                $conditions = (array) ($_POST['condition_back'] ?? []);
                $kind = in_array($_POST['return_kind'] ?? '', STUDIO_PLACE_KINDS, true) ? (string) $_POST['return_kind'] : 'studio';
                $name = $kind === 'studio' ? '' : mb_substr(trim((string) ($_POST['return_name'] ?? '')), 0, 180);
                $location = studio_place_location_id($pdo, $studioId, $kind, $name, $now);
                $note = t('rentals.history.back', 'Back from {renter} (rental {number}).', ['renter' => (string) $rental['contact_name'], 'number' => (string) $rental['rental_number']]);
                foreach ($items as $item) {
                    $condition = mb_substr(trim((string) ($conditions[(int) $item['artwork_id']] ?? '')), 0, 2000);
                    if ($condition === '') throw new InvalidArgumentException(t('rentals.error.condition_back', 'Write one line about the condition of {title} as it came back.', ['title' => (string) $item['title']]));
                    $pdo->prepare('UPDATE studio_rental_items SET condition_back=:condition,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute(['condition' => $condition, 'updated_at' => $now, 'id' => (int) $item['id'], 'studio_id' => $studioId]);
                    studio_artwork_move($pdo, $user, (int) $item['artwork_id'], $location, 'rental_return', $note . ' ' . $condition, $now);
                    if (function_exists('record_history_add')) record_history_add($user, (int) $item['artwork_id'], 'rental_return', $note);
                }
                $signed = !empty($_POST['receipt_signed']) ? (module_date($_POST['signed_on'] ?? '') ?? studio_today($studioId)) : null;
                $pdo->prepare("UPDATE studio_rentals SET status='returned',returned_at=:returned_at,return_signed_on=:signed,updated_at=:now WHERE id=:id AND studio_id=:studio_id")->execute(['returned_at' => $now, 'now' => $now, 'signed' => $signed, 'id' => $rentalId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.returned', 'The return is recorded. The works are back on record where you said.');
            } elseif ($action === 'payment') {
                $paymentId = (int) ($_POST['payment_id'] ?? 0);
                $line = $pdo->prepare("SELECT * FROM studio_rental_payments WHERE id=:id AND rental_id=:rental_id AND studio_id=:studio_id FOR UPDATE");
                $line->execute(['id' => $paymentId, 'rental_id' => $rentalId, 'studio_id' => $studioId]);
                $payment = $line->fetch();
                if (!$payment || !in_array((string) $payment['status'], ['due', 'partial'], true)) throw new InvalidArgumentException(t('rentals.error.payment_missing', 'That payment is already recorded or could not be found.'));
                $remaining = (int) $payment['amount_minor'] - (int) $payment['paid_minor'];
                $raw = trim((string) ($_POST['amount'] ?? ''));
                $amount = $raw === '' ? $remaining : studio_rental_money_input('amount', t('rentals.label.amount', 'the amount received'));
                if ($amount < 1 || $amount > $remaining) throw new InvalidArgumentException(t('rentals.error.amount', 'Enter an amount up to {amount}.', ['amount' => format_money($remaining, (string) $rental['currency_code'])]));
                $paidOn = module_date($_POST['paid_on'] ?? '') ?? studio_today($studioId);
                $method = in_array($_POST['method'] ?? '', STUDIO_RENTAL_PAYMENT_METHODS, true) ? (string) $_POST['method'] : 'other';
                $paid = (int) $payment['paid_minor'] + $amount;
                $pdo->prepare('UPDATE studio_rental_payments SET paid_minor=:paid,paid_on=:paid_on,method=:method,reference=:reference,status=:status,updated_at=:now WHERE id=:id AND studio_id=:studio_id')->execute([
                    'paid' => $paid, 'paid_on' => $paidOn, 'method' => $method, 'reference' => nullable_text(mb_substr((string) ($_POST['reference'] ?? ''), 0, 120)),
                    'status' => $paid >= (int) $payment['amount_minor'] ? 'paid' : 'partial', 'now' => $now, 'id' => $paymentId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.payment', 'Payment recorded.');
            } elseif ($action === 'deposit-back') {
                if (!in_array($status, ['returned', 'cancelled'], true)) throw new InvalidArgumentException(t('rentals.error.deposit_early', 'Give the deposit back after the works return.'));
                $paymentId = (int) ($_POST['payment_id'] ?? 0);
                $q = $pdo->prepare("UPDATE studio_rental_payments SET status='returned',returned_on=:returned_on,updated_at=:now WHERE id=:id AND rental_id=:rental_id AND studio_id=:studio_id AND kind='deposit' AND status='paid'");
                $q->execute(['returned_on' => module_date($_POST['returned_on'] ?? '') ?? studio_today($studioId), 'now' => $now, 'id' => $paymentId, 'rental_id' => $rentalId, 'studio_id' => $studioId]);
                if ($q->rowCount() !== 1) throw new InvalidArgumentException(t('rentals.error.deposit', 'Only a deposit you received can be given back.'));
                $message = t('rentals.flash.deposit', 'The deposit is recorded as given back.');
            } elseif ($action === 'extend') {
                if (!in_array($status, ['agreed', 'out'], true)) throw new InvalidArgumentException(t('rentals.error.extend', 'Only an open rental can be extended.'));
                $newEnd = module_date($_POST['new_end_on'] ?? '');
                if ($newEnd === null || $newEnd <= (string) $rental['end_on']) throw new InvalidArgumentException(t('rentals.error.extend_date', 'Choose a new return date after {date}.', ['date' => studio_rental_date((string) $rental['end_on'], $studioId)]));
                $extra = studio_rental_money_input('extra_fee', t('rentals.label.extra', 'the fee for the extra time'));
                $pdo->prepare("UPDATE studio_rental_payments SET due_on=:new_end,updated_at=:now WHERE rental_id=:rental_id AND studio_id=:studio_id AND kind='balance' AND status IN ('due','partial') AND due_on=:old_end")
                    ->execute(['new_end' => $newEnd, 'now' => $now, 'rental_id' => $rentalId, 'studio_id' => $studioId, 'old_end' => (string) $rental['end_on']]);
                if ($extra > 0) {
                    $due = ($_POST['extra_due'] ?? 'return') === 'now' ? studio_today($studioId) : $newEnd;
                    $pdo->prepare("INSERT INTO studio_rental_payments (studio_id,rental_id,kind,amount_minor,due_on,status,created_at,updated_at) VALUES (:studio_id,:rental_id,'extension',:amount,:due_on,'due',:created_at,:now)")
                        ->execute(['studio_id' => $studioId, 'rental_id' => $rentalId, 'amount' => $extra, 'due_on' => $due, 'created_at' => $now, 'now' => $now]);
                }
                $pdo->prepare('UPDATE studio_rentals SET end_on=:end_on,updated_at=:now WHERE id=:id AND studio_id=:studio_id')->execute(['end_on' => $newEnd, 'now' => $now, 'id' => $rentalId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.extended', 'Extended to {date}.', ['date' => studio_rental_date($newEnd, $studioId)]);
            } elseif ($action === 'cancel') {
                if ($status !== 'agreed') throw new InvalidArgumentException(t('rentals.error.cancel', 'Only a rental that has not gone out can be canceled. Record the return instead.'));
                if (($_POST['cancel_confirmed'] ?? '') !== 'yes') throw new InvalidArgumentException(t('rentals.error.cancel_confirm', 'Tick the box to confirm the cancellation. Nothing was changed.'));
                $pdo->prepare("UPDATE studio_rental_payments SET status='cancelled',updated_at=:now WHERE rental_id=:rental_id AND studio_id=:studio_id AND status='due'")->execute(['now' => $now, 'rental_id' => $rentalId, 'studio_id' => $studioId]);
                $pdo->prepare("UPDATE studio_rentals SET status='cancelled',cancelled_at=:cancelled_at,updated_at=:now WHERE id=:id AND studio_id=:studio_id")->execute(['cancelled_at' => $now, 'now' => $now, 'id' => $rentalId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.cancelled', 'The rental is canceled. It stays in your Rentals list, and its works are free for other rentals.');
            } elseif ($action === 'signed') {
                $side = ($_POST['side'] ?? '') === 'back' ? 'back' : 'out';
                if ($side === 'out' && !in_array($status, ['out', 'returned'], true)) throw new InvalidArgumentException(t('rentals.error.signed_out', 'Mark the works out on rental first.'));
                if ($side === 'back' && $status !== 'returned') throw new InvalidArgumentException(t('rentals.error.signed_back', 'Record the return first.'));
                $column = $side === 'back' ? 'return_signed_on' : 'out_signed_on';
                $pdo->prepare("UPDATE studio_rentals SET $column=:signed,updated_at=:now WHERE id=:id AND studio_id=:studio_id")->execute(['signed' => module_date($_POST['signed_on'] ?? '') ?? studio_today($studioId), 'now' => $now, 'id' => $rentalId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.signed', 'The signed receipt is recorded.');
            } elseif ($action === 'terms') {
                $text = trim((string) ($_POST['terms_text'] ?? ''));
                if (mb_strlen($text) > 20000) throw new InvalidArgumentException(t('rentals.error.terms', 'Keep your rental terms under 20,000 characters.'));
                $pdo->prepare('UPDATE studio_rentals SET terms_text=:text,updated_at=:now WHERE id=:id AND studio_id=:studio_id')->execute(['text' => $text === '' ? null : $text, 'now' => $now, 'id' => $rentalId, 'studio_id' => $studioId]);
                if (!empty($_POST['terms_default'])) save_studio_setting($pdo, $studioId, 'rental_terms_text', $text);
                $message = t('rentals.flash.terms', 'Your rental terms are saved.');
            } elseif ($action === 'insurance') {
                $by = in_array($_POST['insurance_by'] ?? '', STUDIO_RENTAL_INSURANCE, true) ? (string) $_POST['insurance_by'] : 'renter';
                $coverage = studio_rental_money_input('insurance_coverage', t('rentals.label.coverage', 'the coverage'));
                $pdo->prepare('UPDATE studio_rentals SET insurance_by=:by,insurance_certificate=:certificate,insurance_coverage_minor=:coverage,updated_at=:now WHERE id=:id AND studio_id=:studio_id')
                    ->execute(['by' => $by, 'certificate' => !empty($_POST['insurance_certificate']) ? 1 : 0, 'coverage' => $coverage > 0 ? $coverage : null, 'now' => $now, 'id' => $rentalId, 'studio_id' => $studioId]);
                $message = t('rentals.flash.insurance', 'Insurance details saved.');
            } else {
                throw new InvalidArgumentException(t('rentals.error.action', 'That action is not available.'));
            }
            audit_event('rental.' . $action, (int) $user['id'], $studioId, ['rental_id' => $rentalId]);
            $pdo->commit();
            flash('success', $message);
        } catch (Throwable $fault) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $fault;
        }
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
        if ($action === 'save') {
            // Keep what was typed, and open the form again so nothing is lost.
            $_SESSION['studio_rental_form_old'] = ['rental_id' => $rentalId, 'values' => array_intersect_key($_POST, array_flip(STUDIO_RENTAL_FORM_FIELDS))];
            $back = $rentalId > 0 ? url('rental', ['id' => $rentalId]) . '#change-rental' : ($returnArtwork > 0 ? url('artwork', ['id' => $returnArtwork]) . '#rent-out-a-work' : url('sales', ['view' => 'rentals', 'add' => 'rental']));
        }
    }
    redirect($back);
}

/* ---------- Showing ---------- */

const STUDIO_RENTAL_ICON_PATHS = [
    'open' => 'M14 3h7v7M10 14L21 3M21 14v7H3V3h7',
    'return' => 'M3 12a9 9 0 109-9 9.75 9.75 0 00-6.74 2.74L3 8M3 3v5h5',
    'out' => 'M3 6h11v10H3zM14 10h4l3 3v3h-7M6.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3zM17.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3z',
    'print' => 'M6 9V3h12v6M6 18H4a1 1 0 01-1-1v-5a1 1 0 011-1h16a1 1 0 011 1v5a1 1 0 01-1 1h-2M6 14h12v7H6v-7z',
    'money' => 'M12 2v20M17 6H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6',
    'check' => 'M20 6L9 17l-5-5',
];

function studio_rental_icon(string $name, string $opacity = '.55'): string
{
    return '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none;opacity:' . $opacity . '"><path d="' . STUDIO_RENTAL_ICON_PATHS[$name] . '"/></svg>';
}

/** A card button in the Sales colors: a link, or a button that opens one of the page's dialogs. */
function studio_rental_action(string $label, string $icon, bool $primary, string $colour, string $href = '', string $dialog = ''): string
{
    $style = $primary ? 'background:' . $colour . ';border-color:' . $colour . ';color:#fff;font-weight:600' : '';
    $svg = studio_rental_icon($icon, $primary ? '.85' : '.55');
    if ($dialog !== '') return '<button class="sale-action" type="button" style="' . h($style) . '" data-dialog-open="' . h($dialog) . '">' . $svg . h($label) . '</button>';
    return '<a class="sale-action" style="' . h($style) . '" href="' . h($href) . '">' . $svg . h($label) . '</a>';
}

/** The one visible next step on a rental card or page (owner decision, 15 October 2026). */
function studio_rental_next(string $label, string $icon, string $href = '', string $dialog = ''): string
{
    $svg = studio_rental_icon($icon, '.9');
    if ($dialog !== '') return '<button class="sale-action sale-action--next" type="button" data-dialog-open="' . h($dialog) . '">' . $svg . h($label) . '</button>';
    return '<a class="sale-action sale-action--next" href="' . h($href) . '">' . $svg . h($label) . '</a>';
}

/** A small ••• menu holding everything that is not the next step. */
function studio_rental_more_menu(array $items, string $label, string $class = ''): string
{
    if ($items === []) return '';
    return '<details class="ui-menu ' . h(trim('sale-more ' . $class)) . '"><summary class="ui-more-button" aria-label="' . h($label) . '"><span aria-hidden="true">•••</span></summary><div class="ui-menu-panel">' . implode('', $items) . '</div></details>';
}

function studio_rental_pill(string $label, string $tone): string
{
    [$bg, $bc, $fg] = match ($tone) {
        'blue' => ['#eef2f5', '#c6d1d8', '#4f6573'],
        'taupe' => ['#f7f3ee', '#dfd3c6', '#7c624b'],
        'rust' => ['#fdf5f0', '#d8c4b4', '#b0400d'],
        'grey' => ['#f4f4f5', '#e4e4e7', '#71717a'],
        default => ['#eef1ec', '#cbd4c7', '#4a5a48'],
    };
    return '<span class="sale-pill" style="background:' . $bg . ';border-color:' . $bc . ';color:' . $fg . '">' . h($label) . '</span>';
}

/** The pill on a rental: its label and color. */
function studio_rental_state(array $rental, array $items, string $today): array
{
    $home = true;
    foreach ($items as $item) if (!in_array((string) ($item['place_kind'] ?? ''), ['', 'studio'], true)) $home = false;
    return match ((string) $rental['status']) {
        'out' => (string) $rental['end_on'] < $today ? [t('rentals.state.late', 'Overdue'), 'rust'] : [t('rentals.state.out', 'Out on rental'), 'blue'],
        'agreed' => [t('rentals.state.agreed', 'Agreed, not out yet'), 'taupe'],
        'returned' => [$home ? t('rentals.state.home', 'Back in the studio') : t('rentals.state.returned', 'Returned'), 'sage'],
        default => [t('rentals.state.cancelled', 'Canceled'), 'grey'],
    };
}

/** "Oct 1 to Dec 14, 2026", written the studio's way. */
function studio_rental_span(string $start, string $end, int $studioId): string
{
    $sameYear = substr($start, 0, 4) === substr($end, 0, 4);
    return t('rentals.span', '{start} to {end}', ['start' => studio_format_date($sameYear ? 'M j' : 'M j, Y', $start, $studioId), 'end' => studio_format_date('M j, Y', $end, $studioId)]);
}

function studio_rental_size(array $item): string
{
    $parts = array_values(array_filter([(string) ($item['height'] ?? ''), (string) ($item['width'] ?? ''), (string) ($item['depth'] ?? '')], static fn (string $v): bool => $v !== '' && (float) $v > 0));
    if ($parts === []) return '';
    $parts = array_map(static fn (string $v): string => function_exists('decimal_display') ? decimal_display($v) : rtrim(rtrim($v, '0'), '.'), $parts);
    return implode(' × ', $parts) . ' ' . (string) ($item['dimension_unit'] ?? '');
}

function studio_rental_image(array $item): string
{
    if (empty($item['primary_image'])) return '';
    return '<img src="' . h(public_versioned_image_url((string) $item['primary_image'], $item['artwork_updated_at'] ?? ($item['updated_at'] ?? ''))) . '" alt="">';
}

/** What the renter has paid and still owes, in one sentence. */
function studio_rental_money_sentence(array $rental, array $money): string
{
    $currency = (string) $rental['currency_code'];
    if ((string) $rental['status'] === 'cancelled') {
        return $money['received'] > 0
            ? t('rentals.money.cancelled_paid', '{amount} was received before it was canceled.', ['amount' => format_money($money['received'], $currency)])
            : t('rentals.money.cancelled', 'Nothing is due.');
    }
    if ($money['owed'] === 0) return t('rentals.money.free', 'No fee is due.');
    if ($money['due'] === 0) return t('rentals.money.full', '{amount} received in full.', ['amount' => format_money($money['received'], $currency)]);
    if ($money['received'] > 0) return t('rentals.money.part', '{received} received, {due} still to come.', ['received' => format_money($money['received'], $currency), 'due' => format_money($money['due'], $currency)]);
    return t('rentals.money.none', '{due} to come, nothing received yet.', ['due' => format_money($money['due'], $currency)]);
}

/** The sentence on a rental card. */
function studio_rental_sentence(array $rental, array $items, array $money, int $studioId): string
{
    $one = count($items) === 1;
    $for = trim((string) $rental['production_text']) !== '' ? t('rentals.card.for', ', for {production}', ['production' => trim((string) $rental['production_text'])]) : '';
    $span = studio_rental_span((string) $rental['start_on'], (string) $rental['end_on'], $studioId);
    $renter = (string) $rental['contact_name'];
    $fee = studio_rental_fee_phrase($rental) . '.';
    $paid = studio_rental_money_sentence($rental, $money);
    return match ((string) $rental['status']) {
        'out' => t($one ? 'rentals.card.out_one' : 'rentals.card.out_many', $one ? '{renter} has it from {span}{for}.' : '{renter} has them from {span}{for}.', ['renter' => $renter, 'span' => $span, 'for' => $for]) . ' ' . $fee . ' ' . $paid,
        'agreed' => t($one ? 'rentals.card.agreed_one' : 'rentals.card.agreed_many', $one ? '{renter} rents it from {span}{for}.' : '{renter} rents them from {span}{for}.', ['renter' => $renter, 'span' => $span, 'for' => $for]) . ' ' . $fee . ' '
            . t($one ? 'rentals.card.before_one' : 'rentals.card.before_many', $one ? 'Before it leaves, record its condition and print the receipt.' : 'Before they leave, record their condition and print the receipt.'),
        'returned' => t('rentals.card.returned', 'Back from {renter} on {date}.', ['renter' => $renter, 'date' => studio_format_date('M j, Y', (string) $rental['returned_at'], $studioId)]) . ' ' . $paid,
        default => t('rentals.card.cancelled', 'Canceled before the works went out.') . ' ' . $paid,
    };
}

/** What one money line is called. */
function studio_rental_line_label(array $line, array $rental): string
{
    $percent = rtrim(rtrim(number_format((float) $rental['upfront_percent'], 2, '.', ''), '0'), '.');
    return match ((string) $line['kind']) {
        'upfront' => t('rentals.line.upfront', 'Up front, {percent}%', ['percent' => $percent]),
        'installment' => t('rentals.line.installment', 'Payment {number} of {total}', ['number' => (int) $line['sequence_number'], 'total' => (int) $line['sequence_total']]),
        'balance' => t('rentals.line.balance', 'Balance'),
        'delivery' => t('rentals.line.delivery', 'Delivery and pickup'),
        'extension' => t('rentals.line.extension', 'Extra time'),
        'deposit' => t('rentals.line.deposit', 'Refundable deposit'),
        default => t('rentals.line.other', 'Payment'),
    };
}

/** The small grey line under a money line: when it is due, or when and how it arrived. */
function studio_rental_line_note(array $line, array $rental, int $studioId): string
{
    $date = static fn (?string $value): string => $value ? studio_rental_date((string) $value, $studioId) : '';
    $currency = (string) $rental['currency_code'];
    $status = (string) $line['status'];
    $kind = (string) $line['kind'];
    if ($status === 'cancelled') return t('rentals.note.cancelled', 'Canceled with the rental');
    if ($status === 'returned') return t('rentals.note.given_back', 'Given back on {date}', ['date' => $date($line['returned_on'])]);
    if ($status === 'paid') {
        $method = studio_rental_method_label((string) $line['method']);
        if (!in_array((string) $line['method'], ['zelle', 'venmo', 'paypal'], true)) $method = mb_strtolower($method);
        $received = t('rentals.note.received', 'Received {date}, {method}', ['date' => $date($line['paid_on']), 'method' => $method]);
        return $kind === 'deposit' ? $received . '. ' . t('rentals.note.deposit_hold', 'Give it back when the works return safely.') : $received;
    }
    if ($status === 'partial') {
        return t('rentals.note.partial', '{paid} received {date}, {left} still due', ['paid' => format_money((int) $line['paid_minor'], $currency), 'date' => $date($line['paid_on']), 'left' => format_money((int) $line['amount_minor'] - (int) $line['paid_minor'], $currency)]);
    }
    if ($kind === 'deposit') return t('rentals.note.deposit_due', 'Due before the works go out, {date}. Given back when they return safely.', ['date' => $date($line['due_on'])]);
    if ($kind === 'balance' && (string) $rental['rest_due'] === 'return' && (string) $line['due_on'] === (string) $rental['end_on']) {
        return t('rentals.note.on_return', 'Due when the works come back, {date}', ['date' => $date($line['due_on'])]);
    }
    if ($kind === 'delivery') return t('rentals.note.delivery', 'Paid by the renter with the first payment, {date}', ['date' => $date($line['due_on'])]);
    return t('rentals.note.due', 'Due {date}', ['date' => $date($line['due_on'])]);
}

function studio_rental_count(int $studioId): int
{
    try {
        $q = db()->prepare("SELECT COUNT(*) FROM studio_rentals WHERE studio_id=:studio_id AND status<>'cancelled'");
        $q->execute(['studio_id' => $studioId]);
        return (int) $q->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/** Sales › Rentals: one card per rental, newest worries first. */
function render_studio_rentals_list(array $user): void
{
    $studioId = (int) $user['studio_id'];
    $today = studio_today($studioId);
    $search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
    $where = 'r.studio_id=:studio_id';
    $params = ['studio_id' => $studioId];
    if ($search !== '') {
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $where .= ' AND (c.name LIKE :q1 OR r.production_text LIKE :q2 OR r.rental_number LIKE :q3 OR EXISTS (SELECT 1 FROM studio_rental_items si JOIN artworks sa ON sa.id=si.artwork_id AND sa.studio_id=si.studio_id WHERE si.rental_id=r.id AND si.studio_id=r.studio_id AND (sa.title LIKE :q4 OR sa.inventory_id LIKE :q5)))';
        $params += ['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like, 'q5' => $like];
    }
    $count = db()->prepare("SELECT COUNT(*) FROM studio_rentals r JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id WHERE $where");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $perPage = 20;
    $pages = max(1, (int) ceil($total / $perPage));
    $pageNumber = min(max(1, (int) ($_GET['p'] ?? 1)), $pages);
    $q = db()->prepare("SELECT r.*,c.name contact_name,c.email contact_email FROM studio_rentals r JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id WHERE $where
        ORDER BY FIELD(r.status,'out','agreed','returned','cancelled'), CASE WHEN r.status IN ('out','agreed') THEN r.end_on END, r.start_on DESC, r.id DESC LIMIT $perPage OFFSET " . (($pageNumber - 1) * $perPage));
    $q->execute($params);
    $rentals = $q->fetchAll();
    $listParams = ['view' => 'rentals'] + ($search !== '' ? ['q' => $search] : []);
    ?>
    <form class="list-finder" method="get" action="./" role="search">
      <input type="hidden" name="page" value="sales"><input type="hidden" name="view" value="rentals">
      <input type="search" name="q" value="<?= h($search) ?>" placeholder="<?= h(t('rentals.list.find_placeholder', 'Find a rental by work, renter or production')) ?>" aria-label="<?= h(t('rentals.list.find_label', 'Find a rental')) ?>">
      <button class="button button--secondary" type="submit"><?= h(t('rentals.list.find', 'Find')) ?></button><?php if ($search !== ''): ?><a class="list-finder-clear" href="<?= h(url('sales', ['view' => 'rentals'])) ?>"><?= h(t('rentals.list.show_all', 'Show all')) ?></a><?php endif ?>
      <span class="list-finder-count"><?= h($total === 0 ? t('rentals.list.count_none', 'No rentals') : ($total === 1 ? t('rentals.list.count_one', '1 rental') : t('rentals.list.count_many', '{count} rentals', ['count' => number_format($total)]))) ?><?= $pages > 1 ? h(t('rentals.list.page_of', ', page {page} of {pages}', ['page' => $pageNumber, 'pages' => $pages])) : '' ?></span>
    </form>
    <div class="sale-cards">
    <?php if (!$rentals && $search !== ''): ?>
      <div class="module-card module-empty"><?= h(t('rentals.list.no_match', 'No rental matches “{search}”. Try a shorter word.', ['search' => $search])) ?> <a href="<?= h(url('sales', ['view' => 'rentals'])) ?>"><?= h(t('rentals.list.show_all_rentals', 'Show all rentals')) ?></a></div>
    <?php elseif (!$rentals): ?>
      <div class="module-card module-empty"><?= h(t('rentals.list.empty', 'No rentals yet. When a film or TV set, a restaurant, an office or another gallery wants to borrow a work for a fee, press Rent out a work.')) ?></div>
    <?php endif ?>
    <?php foreach ($rentals as $rental):
        $id = (int) $rental['id'];
        $items = studio_rental_items($studioId, $id);
        $money = studio_rental_money(studio_rental_payments($studioId, $id));
        [$label, $tone] = studio_rental_state($rental, $items, $today);
        $status = (string) $rental['status'];
        $open = url('rental', ['id' => $id]);
        $paper = url('rental-paper', ['id' => $id, 'type' => 'receipt']);
    ?>
      <article class="sale-card" id="rental-<?= $id ?>">
        <div class="sale-card-body">
          <div class="sale-thumb<?= $status === 'cancelled' ? ' is-faded' : '' ?>"><?= $items ? studio_rental_image($items[0]) : '' ?></div>
          <div class="sale-text">
            <div class="sale-title-row"><a class="sale-title sale-title-link" href="<?= h($open) ?>"><?= h(studio_rental_titles($items)) ?></a><?= studio_rental_pill($label, $tone) ?></div>
            <p class="sale-sentence"><?= h(studio_rental_sentence($rental, $items, $money, $studioId)) ?></p>
          </div>
          <?php
          // One visible next step per rental; the rest behind ••• (owner decision, 15 October 2026).
          $openItem = studio_rental_action(t('rentals.action.open', 'Open the rental'), 'open', false, '#7a8a76', $open);
          $printItem = studio_rental_action(t('rentals.action.print', 'Print the paperwork'), 'print', false, '#7a8a76', $paper);
          [$next, $more] = match ($status) {
              'out' => [studio_rental_next(t('rentals.action.return', 'Record the return'), 'return', $open . '#record-return'), [$openItem, $printItem]],
              'agreed' => [studio_rental_next(t('rentals.action.out', 'Mark it out on rental'), 'out', $open . '#mark-out'), [$openItem]],
              'returned' => ['', [$openItem, $printItem]],
              default => ['', [$openItem]],
          };
          ?>
          <div class="sale-actions-row<?= $next === '' ? ' is-quiet' : '' ?>">
            <?= $next ?><?= studio_rental_more_menu($more, t('rentals.list.more', 'More for this rental')) ?>
          </div>
        </div>
      </article>
    <?php endforeach ?>
    </div>
    <?php
    echo list_pager('sales', $listParams, $pageNumber, $pages);
}

/** Works the artist can choose in the rental form, with why a work cannot be chosen. */
function studio_rental_work_choices(int $studioId, int $editingId = 0): array
{
    $q = db()->prepare("SELECT a.id,a.title,a.inventory_id,a.height,a.width,a.depth,a.dimension_unit,a.price_minor,a.currency_code,a.availability_status,a.updated_at artwork_updated_at,i.storage_path primary_image,l.location_type place_kind,l.name place_name
        FROM artworks a LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0 LEFT JOIN locations l ON l.id=a.current_location_id AND l.studio_id=a.studio_id
        WHERE a.studio_id=:studio_id AND a.deleted_at IS NULL AND a.catalogue_status<>'archived' AND a.availability_status<>'sold' ORDER BY a.title,a.id");
    $q->execute(['studio_id' => $studioId]);
    $works = $q->fetchAll();
    $busy = [];
    $b = db()->prepare("SELECT ri.artwork_id,r.status,r.start_on,c.name FROM studio_rental_items ri JOIN studio_rentals r ON r.id=ri.rental_id AND r.studio_id=ri.studio_id JOIN contacts c ON c.id=r.contact_id AND c.studio_id=r.studio_id
        WHERE ri.studio_id=:studio_id AND r.status IN ('agreed','out') AND r.id<>:editing");
    $b->execute(['studio_id' => $studioId, 'editing' => $editingId]);
    foreach ($b->fetchAll() as $row) $busy[(int) $row['artwork_id']] = $row;
    foreach ($works as &$work) {
        $taken = $busy[(int) $work['id']] ?? null;
        $work['blocked'] = '';
        if ($taken) {
            $work['blocked'] = (string) $taken['status'] === 'out'
                ? t('rentals.form.busy_out', 'Out on rental to {renter}', ['renter' => (string) $taken['name']])
                : t('rentals.form.busy_agreed', 'Rented to {renter} from {date}', ['renter' => (string) $taken['name'], 'date' => studio_format_date('M j', (string) $taken['start_on'], $studioId)]);
        } elseif ((string) $work['availability_status'] === 'reserved') {
            $work['blocked'] = t('rentals.form.held', 'Being held for someone');
        }
        $kind = (string) ($work['place_kind'] ?? '');
        $work['place_text'] = studio_place_words($kind === '' ? 'studio' : $kind, trim((string) ($work['place_name'] ?? '')));
    }
    unset($work);
    return $works;
}

/** "Rent out a work" (new) or "Change the rental" (an agreed rental with nothing paid yet). */
function render_studio_rental_form(array $user, array $contacts, ?array $rental = null, array $items = [], int $returnArtwork = 0): void
{
    $studioId = (int) $user['studio_id'];
    $editing = $rental !== null;
    $dialogId = $editing ? 'change-rental' : 'rent-out-a-work';
    $stash = $_SESSION['studio_rental_form_old'] ?? null;
    $old = null;
    if (is_array($stash) && (int) ($stash['rental_id'] ?? -1) === ($editing ? (int) $rental['id'] : 0)) {
        $old = is_array($stash['values'] ?? null) ? $stash['values'] : null;
        unset($_SESSION['studio_rental_form_old']);
    }
    // From Sell or rent this work the window opens on the artwork page with that work chosen,
    // and saving returns there (owner decision, 15 October 2026).
    $preselect = $returnArtwork > 0 ? $returnArtwork : (int) ($_GET['rent'] ?? 0);
    $autoOpen = !$editing && $returnArtwork === 0 && ($preselect > 0 || ($_GET['add'] ?? '') === 'rental');
    $currency = (string) ($rental['currency_code'] ?? $user['currency_code']);
    $minor = static fn (int $value): string => $value > 0 ? rtrim(rtrim(number_format($value / 100, 2, '.', ','), '0'), '.') : '';
    $value = static function (string $field, string $default) use ($old): string {
        return is_array($old) && array_key_exists($field, $old) && !is_array($old[$field]) ? (string) $old[$field] : $default;
    };
    $chosen = is_array($old) && isset($old['rental_works']) ? array_map('intval', (array) $old['rental_works']) : ($editing ? array_map(static fn (array $i): int => (int) $i['artwork_id'], $items) : ($preselect > 0 ? [$preselect] : []));
    $contactId = (int) $value('rental_contact_id', (string) ($rental['contact_id'] ?? ''));
    $basis = $value('rental_fee_basis', (string) ($rental['fee_basis'] ?? 'whole'));
    $restDue = $value('rental_rest_due', (string) ($rental['rest_due'] ?? 'return'));
    $insurance = $value('rental_insurance_by', (string) ($rental['insurance_by'] ?? 'renter'));
    $percent = $value('rental_upfront_percent', $editing ? rtrim(rtrim(number_format((float) $rental['upfront_percent'], 2, '.', ''), '0'), '.') : '50');
    ?>
    <dialog class="sale-refund-dialog sales-form-dialog rent-dialog" id="<?= h($dialogId) ?>" aria-labelledby="<?= h($dialogId) ?>-title"<?= $autoOpen ? ' data-auto-open' : '' ?>>
      <div class="sales-manual sales-form-body"><button class="sale-refund-close" type="button" aria-label="<?= h(t('rentals.close', 'Close')) ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
      <h2 id="<?= h($dialogId) ?>-title"><?= h($editing ? t('rentals.form.change_title', 'Change the rental') : t('rentals.form.title', 'Rent out a work')) ?></h2>
      
      </div>
    </dialog>
    <?php
}

function studio_rental_insurance_choices(): array
{
    return ['renter' => t('rentals.insurance.renter', 'The renter insures them'), 'artist' => t('rentals.insurance.artist', 'I insure them'), 'none' => t('rentals.insurance.none', 'No insurance')];
}

/** The opening of a small rental dialog: close button, title and a short note. */
function studio_rental_dialog_start(string $id, string $title, string $note, int $rentalId, string $action): string
{
    return '<dialog class="sale-refund-dialog sales-form-dialog rent-dialog" id="' . h($id) . '" aria-labelledby="' . h($id) . '-title"><div class="sales-manual sales-form-body">'
        . '<button class="sale-refund-close" type="button" aria-label="' . h(t('rentals.close', 'Close')) . '"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>'
        . '<h2 id="' . h($id) . '-title">' . h($title) . '</h2>' . ($note !== '' ? '<p class="sale-manual-note">' . h($note) . '</p>' : '')
        . '<form class="module-form rent-form" method="post" action="' . h(url('rental', ['id' => $rentalId])) . '">' . csrf_field()
        . '<input type="hidden" name="rental_action" value="' . h($action) . '"><input type="hidden" name="rental_id" value="' . $rentalId . '">';
}

function studio_rental_dialog_end(string $submit): string
{
    return '<div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>' . h(t('rentals.cancel', 'Cancel')) . '</button><button class="button button--primary" type="submit">' . h($submit) . '</button></div></form></div></dialog>';
}

/** One rental: its works, money and paperwork, and every next step. */
function render_studio_rental_page(array $user, int $rentalId): void
{
    $studioId = (int) $user['studio_id'];
    $rental = studio_rental_find($studioId, $rentalId);
    if (!$rental) {
        http_response_code(404);
        render_not_found($user);
        return;
    }
    $items = studio_rental_items($studioId, $rentalId);
    $payments = studio_rental_payments($studioId, $rentalId);
    $money = studio_rental_money($payments);
    $status = (string) $rental['status'];
    $currency = (string) $rental['currency_code'];
    $today = studio_today($studioId);
    $one = count($items) === 1;
    $anyPaid = (bool) array_filter($payments, static fn (array $p): bool => (int) $p['paid_minor'] > 0);
    $span = studio_rental_span((string) $rental['start_on'], (string) $rental['end_on'], $studioId);
    $for = trim((string) $rental['production_text']) !== '' ? t('rentals.card.for', ', for {production}', ['production' => trim((string) $rental['production_text'])]) : '';
    $lead = $one ? t('rentals.detail.lead_one', 'One work, from {span}{for}.', ['span' => $span, 'for' => $for]) : t('rentals.detail.lead_many', '{count} works, from {span}{for}.', ['count' => count($items), 'span' => $span, 'for' => $for]);
    $lead .= ' ' . (!empty($rental['on_camera'])
        ? ($one ? t('rentals.detail.camera_one', 'It may appear on camera.') : t('rentals.detail.camera_many', 'They may appear on camera.'))
        : t('rentals.detail.no_camera', 'Not filmed or photographed.'));
    [$pillLabel, $pillTone] = studio_rental_state($rental, $items, $today);
    $basisNote = match ((string) $rental['fee_basis']) {
        'week' => t('rentals.money.fee_week', '{fee} a week for {count} weeks', ['fee' => format_money((int) $rental['fee_minor'], $currency), 'count' => studio_rental_weeks((string) $rental['start_on'], (string) $rental['end_on'])]),
        'month' => t('rentals.money.fee_month', '{fee} a month for {count} months', ['fee' => format_money((int) $rental['fee_minor'], $currency), 'count' => studio_rental_months((string) $rental['start_on'], (string) $rental['end_on'])]),
        default => t('rentals.money.fee_whole', 'For the whole rental, {span}', ['span' => $span]),
    };
    $receiptUrl = url('rental-paper', ['id' => $rentalId, 'type' => 'receipt']);
    $invoiceUrl = url('rental-paper', ['id' => $rentalId, 'type' => 'invoice']);
    render_app_start($user, t('rentals.page.title', 'Rental {number}', ['number' => (string) $rental['rental_number']]), 'sales', true, 'sales-page');
    ?>
    <div class="rent-detail">
      <a class="back-link" href="<?= h(url('sales', ['view' => 'rentals'])) ?>">← <?= h(t('rentals.detail.back', 'All rentals')) ?></a>
      <div class="page-heading module-heading rent-head">
        <div>
          <p class="eyebrow"><?= h(t('rentals.detail.eyebrow', 'RENTAL {number}', ['number' => (string) $rental['rental_number']])) ?> <?= studio_rental_pill($pillLabel, $pillTone) ?></p>
          <h1><?= h((string) $rental['contact_name']) ?></h1>
          <p><?= h($lead) ?></p>
        </div>
        <?php if (in_array($status, ['agreed', 'out'], true)):
            // The next step, and the rest behind ••• with Cancel last, in red (owner decision, 15 October 2026).
            $pageMore = [];
            if ($status === 'agreed') {
                $pageNext = studio_rental_next(t('rentals.action.out', 'Mark it out on rental'), 'out', '', 'mark-out');
                if (!$anyPaid) $pageMore[] = '<button class="ui-menu-item" type="button" data-dialog-open="change-rental">' . h(t('rentals.action.change', 'Change it')) . '</button>';
                $pageMore[] = '<a class="ui-menu-item" href="' . h($receiptUrl) . '">' . h(t('rentals.action.print', 'Print the paperwork')) . '</a>';
                $pageMore[] = '<hr class="ui-menu-rule"><button class="ui-menu-item ui-menu-item--danger" type="button" data-dialog-open="cancel-rental">' . h(t('rentals.action.cancel', 'Cancel the rental')) . '</button>';
            } else {
                $pageNext = studio_rental_next(t('rentals.action.return', 'Record the return'), 'return', '', 'record-return');
                $pageMore[] = '<button class="ui-menu-item" type="button" data-dialog-open="extend-rental">' . h(t('rentals.action.extend', 'Extend')) . '</button>';
                $pageMore[] = '<a class="ui-menu-item" href="' . h($receiptUrl) . '">' . h(t('rentals.action.print', 'Print the paperwork')) . '</a>';
            }
        ?>
        <div class="sales-heading-actions rent-head-actions"><?= $pageNext ?><?= studio_rental_more_menu($pageMore, t('rentals.page.more', 'More for this rental')) ?></div>
        <?php endif ?>
      </div>

      <section class="module-card">
        <h2><?= h(t('rentals.detail.works', 'The works')) ?></h2>
        <div class="rent-cond-list">
          <?php foreach ($items as $item): $size = studio_rental_size($item); ?>
          <div class="rent-cond"><?= studio_rental_image($item) ?: '<span class="rent-work-blank"></span>' ?><div><a href="<?= h(url('artwork', ['id' => (int) $item['artwork_id']])) ?>"><b><?= h($item['title']) ?></b></a><span><?= h(implode(' · ', array_filter([(string) $item['inventory_id'], $size]))) ?></span></div>
            <div><span><?= h(t('rentals.detail.cond_out', 'Condition going out')) ?></span><?= h(trim((string) $item['condition_out']) !== '' ? (string) $item['condition_out'] : t('rentals.detail.cond_out_later', 'Recorded when it goes out')) ?></div>
            <div><span><?= h(t('rentals.detail.cond_back', 'Condition on return')) ?></span><?= h(trim((string) $item['condition_back']) !== '' ? (string) $item['condition_back'] : ($status === 'cancelled' ? t('rentals.detail.cond_none', 'It did not go out') : t('rentals.detail.cond_back_later', 'Recorded when it comes back'))) ?></div></div>
          <?php endforeach ?>
        </div>
      </section>

      <section class="module-card">
        <h2><?= h(t('rentals.detail.money', 'Money')) ?></h2>
        <div class="rent-rows">
          <div><span><?= h(t('rentals.money.fee', 'Rental fee')) ?><small><?= h($basisNote) ?></small></span><b><?= h(format_money((int) $rental['total_fee_minor'], $currency)) ?></b><span></span></div>
          <?php $firstDue = null; foreach ($payments as $line):
            $pid = (int) $line['id'];
            $lineStatus = (string) $line['status'];
            $isDeposit = (string) $line['kind'] === 'deposit';
          ?>
          <div class="<?= $lineStatus === 'cancelled' ? 'is-off' : '' ?>"><span><?= h(studio_rental_line_label($line, $rental)) ?><small><?= h(studio_rental_line_note($line, $rental, $studioId)) ?></small></span><b><?= h(format_money((int) $line['amount_minor'], $currency)) ?></b>
            <span class="rent-row-act"><?php
            if ($lineStatus === 'paid' && $isDeposit) {
                echo in_array($status, ['returned', 'cancelled'], true) ? studio_rental_action(t('rentals.action.deposit_back', 'Give it back'), 'return', false, '#7a8a76', '', 'deposit-back-' . $pid) : studio_rental_pill(t('rentals.pill.holding', 'Holding'), 'taupe');
            } elseif ($lineStatus === 'paid') {
                echo studio_rental_pill(t('rentals.pill.received', 'Received'), 'sage');
            } elseif ($lineStatus === 'returned') {
                echo studio_rental_pill(t('rentals.pill.given_back', 'Given back'), 'grey');
            } elseif ($lineStatus === 'cancelled') {
                echo studio_rental_pill(t('rentals.pill.cancelled', 'Canceled'), 'grey');
            } elseif ($status !== 'cancelled' && $firstDue === null) {
                $firstDue = $pid;
                echo studio_rental_action(t('rentals.action.payment', 'Record a payment'), 'money', false, '#7a8a76', '', 'record-payment-' . $pid);
            } elseif ($status !== 'cancelled') {
                $late = (string) $line['due_on'] < $today;
                echo '<span class="rent-row-later">' . studio_rental_pill($late ? t('rentals.pill.late', 'Late') : t('rentals.pill.due', 'Due'), $late ? 'rust' : 'taupe') . studio_rental_more_menu([studio_rental_action(t('rentals.action.payment', 'Record a payment'), 'money', false, '#7a8a76', '', 'record-payment-' . $pid)], t('rentals.action.payment', 'Record a payment')) . '</span>';
            } else {
                echo studio_rental_pill((string) $line['due_on'] < $today ? t('rentals.pill.late', 'Late') : t('rentals.pill.due', 'Due'), (string) $line['due_on'] < $today ? 'rust' : 'taupe');
            }
            ?></span></div>
          <?php endforeach ?>
          <div class="rent-total"><span><?= h(t('rentals.money.left', 'Still to come')) ?><small><?= h((int) $rental['deposit_minor'] > 0 ? t('rentals.money.received_so_far_deposit', '{amount} received so far, the deposit apart', ['amount' => format_money($money['received'], $currency)]) : t('rentals.money.received_so_far', '{amount} received so far', ['amount' => format_money($money['received'], $currency)])) ?></small></span><b><?= h(format_money($status === 'cancelled' ? 0 : $money['due'], $currency)) ?></b><span></span></div>
        </div>
        <?php if (trim((string) $rental['payment_terms']) !== ''): ?><p class="rent-terms-line"><?= h(t('rentals.money.terms', 'Payment terms: {terms}', ['terms' => trim((string) $rental['payment_terms'])])) ?></p><?php endif ?>
        <?php if (trim((string) $rental['private_note']) !== ''): ?><p class="rent-terms-line"><?= h(t('rentals.money.note', 'Private note: {note}', ['note' => trim((string) $rental['private_note'])])) ?></p><?php endif ?>
      </section>

      <section class="module-card">
        <h2><?= h(t('rentals.detail.paperwork', 'Paperwork')) ?></h2>
        <div class="rent-docs">
          <div class="rent-doc"><strong><?= h(t('rentals.doc.terms', 'Your rental terms')) ?></strong><p><?= h(t('rentals.doc.terms_note', 'Your own agreement, pasted in once and reused. Museum.Studio prints it with the rental; it does not write legal terms for you.')) ?></p>
            <p class="<?= trim((string) $rental['terms_text']) !== '' ? 'rent-ok' : 'rent-missing' ?>"><?= h(trim((string) $rental['terms_text']) !== '' ? t('rentals.doc.terms_set', 'Printed on the receipt.') : t('rentals.doc.terms_none', 'No terms on this rental yet.')) ?></p>
            <div class="rent-acts"><button class="button button--secondary" type="button" data-dialog-open="rental-terms"><?= h(t('rentals.doc.terms_edit', 'Edit terms')) ?></button></div></div>
          <div class="rent-doc"><strong><?= h(t('rentals.doc.receipt', 'Condition and custody receipt')) ?></strong><p><?= h(t('rentals.doc.receipt_note', 'Written from this rental: the works, their prices, dates, fees and condition, with a signature line for you and the renter, going out and coming back.')) ?></p>
            <?php if (!empty($rental['out_signed_on'])): ?><p class="rent-ok"><?= h(t('rentals.doc.signed_out', 'Signed going out on {date}.', ['date' => studio_rental_date((string) $rental['out_signed_on'], $studioId)])) ?></p><?php elseif (in_array($status, ['out', 'returned'], true)): ?><p class="rent-missing"><?= h(t('rentals.doc.unsigned_out', 'Not signed going out yet.')) ?></p><?php endif ?>
            <?php if (!empty($rental['return_signed_on'])): ?><p class="rent-ok"><?= h(t('rentals.doc.signed_back', 'Signed on return on {date}.', ['date' => studio_rental_date((string) $rental['return_signed_on'], $studioId)])) ?></p><?php elseif ($status === 'returned'): ?><p class="rent-missing"><?= h(t('rentals.doc.unsigned_back', 'Not signed on return yet.')) ?></p><?php endif ?>
            <div class="rent-acts"><a class="button button--secondary" href="<?= h($receiptUrl) ?>"><?= h(t('rentals.doc.print_receipt', 'Print or save as PDF')) ?></a>
              <?php if (in_array($status, ['out', 'returned'], true) && empty($rental['out_signed_on'])): ?><button class="button button--secondary" type="button" data-dialog-open="signed-out"><?= h(t('rentals.doc.mark_signed', 'The renter signed it')) ?></button>
              <?php elseif ($status === 'returned' && empty($rental['return_signed_on'])): ?><button class="button button--secondary" type="button" data-dialog-open="signed-back"><?= h(t('rentals.doc.mark_signed', 'The renter signed it')) ?></button><?php endif ?></div></div>
          <div class="rent-doc"><strong><?= h(t('rentals.doc.insurance', 'Insurance')) ?></strong><p><?= h(match ((string) $rental['insurance_by']) {
                'artist' => t('rentals.doc.insurance_artist', 'You insure the works while they are out.'),
                'none' => t('rentals.doc.insurance_none', 'No insurance is arranged for this rental.'),
                default => t('rentals.doc.insurance_renter', 'The renter insures the works while they have them.'),
            }) ?></p>
            <?php if ((string) $rental['insurance_by'] === 'renter'): ?><p class="<?= !empty($rental['insurance_certificate']) ? 'rent-ok' : 'rent-missing' ?>"><?= h(!empty($rental['insurance_certificate'])
                ? (!empty($rental['insurance_coverage_minor']) ? t('rentals.doc.certificate_cover', 'Certificate received, coverage {amount}.', ['amount' => format_money((int) $rental['insurance_coverage_minor'], $currency)]) : t('rentals.doc.certificate', 'Certificate received.'))
                : t('rentals.doc.no_certificate', 'No certificate recorded yet.')) ?></p><?php endif ?>
            <div class="rent-acts"><button class="button button--secondary" type="button" data-dialog-open="rental-insurance"><?= h(t('rentals.doc.insurance_edit', 'Change')) ?></button></div></div>
          <div class="rent-doc"><strong><?= h(t('rentals.doc.invoice', 'Invoice')) ?></strong><p><?= h(t('rentals.doc.invoice_note', 'Every amount on this rental and when it is due, with what is still to pay, in the same layout as your sale invoices.')) ?></p>
            <div class="rent-acts"><a class="button button--secondary" href="<?= h($invoiceUrl) ?>"><?= h(t('rentals.doc.print_invoice', 'Print the invoice')) ?></a></div></div>
        </div>
      </section>
    </div>
    <?php
    if ($status === 'agreed' && !$anyPaid) render_studio_rental_form($user, studio_contacts($studioId), $rental, $items);
    render_studio_rental_dialogs($user, $rental, $items, $payments);
    render_app_end();
}

/** The dialogs behind each button on the rental page. */
function render_studio_rental_dialogs(array $user, array $rental, array $items, array $payments): void
{
    $studioId = (int) $user['studio_id'];
    $id = (int) $rental['id'];
    $status = (string) $rental['status'];
    $currency = (string) $rental['currency_code'];
    $today = studio_today($studioId);
    $receipt = '<a href="' . h(url('rental-paper', ['id' => $id, 'type' => 'receipt'])) . '" target="_blank" rel="noopener">' . h(t('rentals.dialog.print_link', 'Print the receipt')) . '</a>';
    $signedRow = static fn (string $label): string => '<label class="rent-check"><input type="checkbox" name="receipt_signed" value="1"><span>' . h($label) . '</span></label>'
        . '<label>' . h(t('rentals.dialog.signed_on', 'Signed on')) . '<input type="date" name="signed_on" value="' . h($today) . '"></label>';

    if ($status === 'agreed') {
        echo studio_rental_dialog_start('mark-out', t('rentals.dialog.out_title', 'Mark it out on rental'), t('rentals.dialog.out_note', 'Write one line about the condition of each work as it leaves. It is printed on the receipt that you and the renter sign.'), $id, 'out');
        foreach ($items as $item) {
            echo '<label>' . h((string) $item['title']) . '<textarea name="condition_out[' . (int) $item['artwork_id'] . ']" rows="2" required placeholder="' . h(t('rentals.dialog.cond_out_placeholder', 'For example: Excellent. Small rub on the lower left edge of the frame, photographed.')) . '">' . h((string) $item['condition_out']) . '</textarea></label>';
        }
        echo '<p class="rent-dialog-hint">' . str_replace('{link}', $receipt, h(t('rentals.dialog.out_hint', 'Prefer to write the condition by hand at the handover? {link} first. It has blank lines for it.'))) . '</p>';
        echo $signedRow(t('rentals.dialog.signed_out', 'The renter has signed the receipt'));
        echo studio_rental_dialog_end(t('rentals.action.out', 'Mark it out on rental'));

        $anyPaid = (bool) array_filter($payments, static fn (array $p): bool => (int) $p['paid_minor'] > 0);
        echo '<dialog class="sale-refund-dialog" id="cancel-rental" aria-labelledby="cancel-rental-title"><form class="sale-refund-form" method="post" action="' . h(url('rental', ['id' => $id])) . '">' . csrf_field()
            . '<input type="hidden" name="rental_action" value="cancel"><input type="hidden" name="rental_id" value="' . $id . '">'
            . '<button class="sale-refund-close" type="button" aria-label="' . h(t('rentals.close', 'Close')) . '"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>'
            . '<div class="sale-refund-step sale-refund-step--details"><div class="sale-refund-copy"><div class="sale-refund-symbol sale-refund-symbol--cancel" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . STUDIO_RENTAL_ICON_PATHS['return'] . '"/></svg></div><div><p class="eyebrow">' . h(t('rentals.dialog.cancel_eyebrow', 'CANCEL RENTAL')) . '</p><h3 id="cancel-rental-title">' . h(t('rentals.dialog.cancel_title', 'Cancel rental {number}?', ['number' => (string) $rental['rental_number']])) . '</h3></div></div>'
            . '<div class="sale-refund-warning sale-refund-warning--unpaid"><strong>' . h(t('rentals.dialog.cancel_keep', 'Nothing is deleted')) . '</strong><span>' . h(t('rentals.dialog.cancel_explain', 'The rental stays in your Rentals list as canceled, and its works are free for other rentals. Payments not yet received are canceled.')) . '</span></div>'
            . ($anyPaid ? '<p>' . h(t('rentals.dialog.cancel_paid', 'Money you already received stays recorded. Give it back outside Museum.Studio if you need to.')) . '</p>' : '')
            . '<label class="sale-refund-confirm"><input type="checkbox" name="cancel_confirmed" value="yes" required><span>' . h(t('rentals.dialog.cancel_confirm', 'I understand the works will not go out on this rental.')) . '</span></label>'
            . '<div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>' . h(t('rentals.dialog.cancel_no', 'Keep the rental')) . '</button><button class="button button--primary" type="button" data-sale-review>' . h(t('rentals.dialog.cancel_review', 'Review the cancellation')) . '</button></div></div>'
            . '<div class="sale-refund-step sale-refund-step--confirm" hidden><div class="sale-refund-copy"><div class="sale-refund-symbol sale-refund-symbol--danger" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9L2.6 17.2A2 2 0 004.3 20h15.4a2 2 0 001.7-2.8L13.7 3.9a2 2 0 00-3.4 0z"/></svg></div><div><p class="eyebrow">' . h(t('rentals.dialog.final', 'FINAL CONFIRMATION')) . '</p><h3>' . h(t('rentals.dialog.cancel_final', 'Cancel the rental to {renter}?', ['renter' => (string) $rental['contact_name']])) . '</h3></div></div>'
            . '<div class="sale-refund-final"><span>' . h(t('rentals.dialog.final_works', 'Works')) . '</span><strong>' . h(studio_rental_titles($items)) . '</strong><span>' . h(t('rentals.dialog.final_dates', 'Dates')) . '</span><strong>' . h(studio_rental_span((string) $rental['start_on'], (string) $rental['end_on'], $studioId)) . '</strong></div>'
            . '<div class="sale-refund-actions"><button class="button button--secondary" type="button" data-sale-back>' . h(t('rentals.dialog.back', 'Go back')) . '</button><button class="button button--primary" type="submit">' . h(t('rentals.dialog.cancel_yes', 'Yes, cancel the rental')) . '</button></div></div>'
            . '</form></dialog>';
    }

    if ($status === 'out') {
        echo studio_rental_dialog_start('record-return', t('rentals.dialog.return_title', 'Record the return'), t('rentals.dialog.return_note', 'Write one line about the condition of each work as it came back, and where it goes now.'), $id, 'return');
        foreach ($items as $item) {
            echo '<label>' . h((string) $item['title']) . (trim((string) $item['condition_out']) !== '' ? '<small class="rent-left">' . h(t('rentals.dialog.left_as', 'Left as: {condition}', ['condition' => (string) $item['condition_out']])) . '</small>' : '')
                . '<textarea name="condition_back[' . (int) $item['artwork_id'] . ']" rows="2" required placeholder="' . h(t('rentals.dialog.cond_back_placeholder', 'For example: Same condition as it left.')) . '"></textarea></label>';
        }
        echo '<div class="form-grid"><label>' . h(t('rentals.dialog.goes_to', 'It goes back to')) . '<select name="return_kind">';
        foreach (STUDIO_PLACE_KINDS as $kind) echo '<option value="' . h($kind) . '">' . h(studio_place_label($kind)) . '</option>';
        echo '</select></label><label>' . h(t('rentals.dialog.place_name', 'Name of the place')) . '<input name="return_name" maxlength="180" placeholder="' . h(t('rentals.dialog.place_placeholder', 'Leave empty for your studio')) . '"></label></div>';
        echo $signedRow(t('rentals.dialog.signed_back', 'The renter has signed the receipt on return'));
        echo studio_rental_dialog_end(t('rentals.action.return', 'Record the return'));

        echo studio_rental_dialog_start('extend-rental', t('rentals.dialog.extend_title', 'Extend the rental'), t('rentals.dialog.extend_note', 'Choose the new return date. A balance due on the old return date moves to the new one.'), $id, 'extend');
        $nextDay = (new DateTimeImmutable((string) $rental['end_on']))->modify('+1 day')->format('Y-m-d');
        echo '<div class="form-grid"><label>' . h(t('rentals.dialog.new_end', 'Comes back by')) . '<input type="date" name="new_end_on" required min="' . h($nextDay) . '" value="' . h($nextDay) . '"></label>'
            . '<label>' . h(t('rentals.dialog.extra_fee', 'Fee for the extra time')) . ' ' . field_help(t('rentals.help.extra', 'Optional. Added as its own line on the rental and the invoice.'), t('rentals.help.what_q', 'What goes here?')) . '<span class="input-suffix"><input name="extra_fee" inputmode="decimal" placeholder="' . h(t('rentals.form.optional', 'Optional')) . '"> ' . h($currency) . '</span></label></div>'
            . '<div class="rent-works-label">' . h(t('rentals.dialog.extra_due', 'The extra fee is paid')) . '</div>'
            . '<div class="set-segment"><label><input type="radio" name="extra_due" value="return" checked>' . h(t('rentals.rest.return', 'When the works come back')) . '</label><label><input type="radio" name="extra_due" value="now">' . h(t('rentals.dialog.extra_now', 'Now')) . '</label></div>';
        echo studio_rental_dialog_end(t('rentals.dialog.extend_save', 'Extend the rental'));
    }

    foreach ($payments as $line) {
        $pid = (int) $line['id'];
        $lineStatus = (string) $line['status'];
        if (in_array($lineStatus, ['due', 'partial'], true) && $status !== 'cancelled') {
            $left = (int) $line['amount_minor'] - (int) $line['paid_minor'];
            echo studio_rental_dialog_start('record-payment-' . $pid, t('rentals.dialog.pay_title', '{line}, {amount}', ['line' => studio_rental_line_label($line, $rental), 'amount' => format_money($left, $currency)]), t('rentals.dialog.pay_note', 'Record the money when it arrives. Leave the amount empty if all of it came in.'), $id, 'payment');
            echo '<input type="hidden" name="payment_id" value="' . $pid . '"><div class="form-grid form-grid--three"><label>' . h(t('rentals.dialog.amount', 'Amount received')) . '<span class="input-suffix"><input name="amount" inputmode="decimal" placeholder="' . h(format_money($left, $currency)) . '"> ' . h($currency) . '</span></label>'
                . '<label>' . h(t('rentals.dialog.paid_on', 'Received on')) . ' ' . field_help(t('rentals.help.paid_on', 'The day the money arrived. It is shown beside this payment on the rental and on its invoice. If you leave it empty, today is used.'), t('rentals.help.paid_on_label', 'Which day do I enter?')) . '<input type="date" name="paid_on" value="' . h($today) . '"></label><label>' . h(t('rentals.dialog.method', 'How it was paid')) . ' ' . field_help(t('rentals.help.method', 'How the money reached you. It is kept with the payment and shown beside the date once the payment is fully received.'), t('rentals.help.method_label', 'What is this for?')) . '<select name="method">';
            foreach (STUDIO_RENTAL_PAYMENT_METHODS as $method) echo '<option value="' . h($method) . '">' . h(studio_rental_method_label($method)) . '</option>';
            echo '</select></label></div><label>' . h(t('rentals.dialog.reference', 'Reference')) . ' ' . field_help(t('rentals.help.reference', 'Optional. A check number or transfer reference, so the payment is easy to find later.'), t('rentals.help.what_q', 'What goes here?')) . '<input name="reference" maxlength="120"></label>';
            echo studio_rental_dialog_end(t('rentals.dialog.pay_save', 'Record payment'));
        }
        if ($lineStatus === 'paid' && (string) $line['kind'] === 'deposit' && in_array($status, ['returned', 'cancelled'], true)) {
            echo studio_rental_dialog_start('deposit-back-' . $pid, t('rentals.dialog.deposit_title', 'Give the deposit back'), t('rentals.dialog.deposit_note', 'Record the day you returned the {amount} deposit. Send the money itself the way you usually do.', ['amount' => format_money((int) $line['amount_minor'], $currency)]), $id, 'deposit-back');
            echo '<input type="hidden" name="payment_id" value="' . $pid . '"><label>' . h(t('rentals.dialog.given_on', 'Given back on')) . '<input type="date" name="returned_on" value="' . h($today) . '"></label>';
            echo studio_rental_dialog_end(t('rentals.dialog.deposit_save', 'Record it'));
        }
    }

    foreach (['out' => t('rentals.dialog.signed_out_title', 'The renter signed the receipt'), 'back' => t('rentals.dialog.signed_back_title', 'The renter signed the return')] as $side => $title) {
        echo studio_rental_dialog_start('signed-' . $side, $title, t('rentals.dialog.signed_note', 'Keep the signed paper or PDF with your records.'), $id, 'signed');
        echo '<input type="hidden" name="side" value="' . h($side) . '"><label>' . h(t('rentals.dialog.signed_on', 'Signed on')) . '<input type="date" name="signed_on" value="' . h($today) . '"></label>';
        echo studio_rental_dialog_end(t('rentals.dialog.signed_save', 'Save'));
    }

    echo studio_rental_dialog_start('rental-terms', t('rentals.dialog.terms_title', 'Your rental terms'), t('rentals.dialog.terms_note', 'Paste your own agreement. It is printed on this rental’s receipt, in your words. Museum.Studio does not write or check legal terms.'), $id, 'terms');
    echo '<label>' . h(t('rentals.dialog.terms_label', 'Terms')) . '<textarea name="terms_text" rows="12" maxlength="20000">' . h((string) $rental['terms_text']) . '</textarea></label>'
        . '<label class="rent-check"><input type="checkbox" name="terms_default" value="1"' . ((string) studio_setting($studioId, 'rental_terms_text', '') === '' ? ' checked' : '') . '><span>' . h(t('rentals.dialog.terms_default', 'Use these terms for every new rental')) . '</span></label>';
    echo studio_rental_dialog_end(t('rentals.dialog.terms_save', 'Save terms'));

    echo studio_rental_dialog_start('rental-insurance', t('rentals.dialog.insurance_title', 'Insurance'), t('rentals.dialog.insurance_note', 'Who insures the works while they are out. It is printed on the receipt.'), $id, 'insurance');
    echo '<label>' . h(t('rentals.form.insurance', 'Insurance')) . '<select name="insurance_by">';
    foreach (studio_rental_insurance_choices() as $key => $text) echo '<option value="' . h($key) . '"' . ((string) $rental['insurance_by'] === $key ? ' selected' : '') . '>' . h($text) . '</option>';
    $coverage = (int) ($rental['insurance_coverage_minor'] ?? 0);
    echo '</select></label><label class="rent-check"><input type="checkbox" name="insurance_certificate" value="1"' . (!empty($rental['insurance_certificate']) ? ' checked' : '') . '><span>' . h(t('rentals.dialog.certificate', 'I have the renter’s insurance certificate')) . '</span></label>'
        . '<label>' . h(t('rentals.dialog.coverage', 'Coverage')) . ' ' . field_help(t('rentals.help.coverage', 'Optional. The amount the certificate covers.'), t('rentals.help.what_q', 'What goes here?')) . '<span class="input-suffix"><input name="insurance_coverage" inputmode="decimal" value="' . ($coverage > 0 ? h(rtrim(rtrim(number_format($coverage / 100, 2, '.', ','), '0'), '.')) : '') . '" placeholder="' . h(t('rentals.form.optional', 'Optional')) . '"> ' . h($currency) . '</span></label>';
    echo studio_rental_dialog_end(t('rentals.dialog.insurance_save', 'Save'));
}

/** The custody receipt and the invoice, printed on the studio's paper. */
function render_studio_rental_paper(array $user): void
{
    $studioId = (int) $user['studio_id'];
    $rentalId = (int) ($_GET['id'] ?? 0);
    $type = ($_GET['type'] ?? '') === 'invoice' ? 'invoice' : 'receipt';
    $rental = studio_rental_find($studioId, $rentalId);
    if (!$rental) {
        http_response_code(404);
        render_not_found($user);
        return;
    }
    $items = studio_rental_items($studioId, $rentalId);
    $payments = studio_rental_payments($studioId, $rentalId);
    $currency = (string) $rental['currency_code'];
    // The invoice counts every live line, the deposit included, so its rows add up.
    $billed = ['received' => 0, 'due' => 0];
    foreach ($payments as $line) {
        if ((string) $line['status'] === 'cancelled') continue;
        $billed['received'] += (int) $line['paid_minor'];
        if (in_array((string) $line['status'], ['due', 'partial'], true)) $billed['due'] += (int) $line['amount_minor'] - (int) $line['paid_minor'];
    }
    $date = static fn (?string $value): string => $value ? studio_rental_date((string) $value, $studioId) : '';
    $studioEmail = trim((string) studio_setting($studioId, 'studio_email', (string) $user['email']));
    $from = array_values(array_filter([...document_business_address_lines($studioId), $studioEmail, trim((string) studio_setting($studioId, 'studio_phone', ''))]));
    $to = array_values(array_filter([
        trim((string) ($rental['address_line1'] ?? '')), trim((string) ($rental['address_line2'] ?? '')),
        trim(implode(', ', array_filter([(string) ($rental['city'] ?? ''), (string) ($rental['region'] ?? ''), (string) ($rental['postal_code'] ?? '')]))),
        trim((string) ($rental['address_line1'] ?? '')) !== '' ? trim((string) ($rental['country_code'] ?? '')) : '', trim((string) ($rental['contact_email'] ?? '')),
    ]));
    $seller = trim((string) studio_setting($studioId, 'invoice_seller_name', '')) ?: (string) $user['studio_name'];
    $title = $type === 'invoice' ? t('rentals.paper.invoice', 'Rental invoice') : t('rentals.paper.receipt', 'Condition and custody receipt');
    $number = $type === 'invoice' ? 'INV-' . (string) $rental['rental_number'] : (string) $rental['rental_number'];
    $span = studio_rental_span((string) $rental['start_on'], (string) $rental['end_on'], $studioId);
    $terms = trim((string) $rental['payment_terms']) !== '' ? trim((string) $rental['payment_terms']) : trim((string) studio_setting($studioId, 'invoice_payment_terms', ''));
    $restPhrase = match ((string) $rental['rest_due']) {
        'monthly' => t('rentals.paper.rest_monthly', 'the rest every month'),
        'date' => t('rentals.paper.rest_date', 'the rest on {date}', ['date' => $date((string) $rental['rest_due_on'])]),
        default => t('rentals.paper.rest_return', 'the rest when the works come back'),
    };
    $percent = rtrim(rtrim(number_format((float) $rental['upfront_percent'], 2, '.', ''), '0'), '.');
    render_head($title . ' ' . $number, 'document-page');
    ?>
    <main class="document-sheet rent-paper">
      <div class="document-tools"><button type="button" data-print><?= h(t('rentals.paper.print', 'Print or save as PDF')) ?></button><a href="<?= h(url('rental', ['id' => $rentalId])) ?>"><?= h(t('rentals.paper.back', 'Back to the rental')) ?></a></div>
      <header><p class="eyebrow"><?= h($seller) ?></p><h1><?= h($title) ?></h1><strong><?= h($number) ?></strong><?php if ($type === 'invoice'): ?><p class="document-origin"><?= h(t('rentals.paper.issued', 'Issued {date}', ['date' => $date(studio_today($studioId))])) ?></p><?php endif ?></header>
      <section class="document-grid document-parties">
        <div><span><?= h($type === 'invoice' ? t('rentals.paper.from', 'From') : t('rentals.paper.lender', 'Lent by')) ?></span><strong><?= h($seller) ?></strong><p><?= $from ? nl2br(h(implode("\n", $from))) : h(t('rentals.paper.no_address', 'Address not recorded')) ?></p></div>
        <div><span><?= h($type === 'invoice' ? t('rentals.paper.bill_to', 'Bill to') : t('rentals.paper.renter', 'Renter')) ?></span><strong><?= h((string) $rental['contact_name']) ?></strong><p><?= $to ? nl2br(h(implode("\n", $to))) : h(t('rentals.paper.no_address', 'Address not recorded')) ?></p></div>
      </section>
      <section class="document-grid">
        <div><span><?= h(t('rentals.paper.rental', 'Rental')) ?></span><strong><?= h($span) ?></strong><p><?= trim((string) $rental['production_text']) !== '' ? h(trim((string) $rental['production_text'])) . '<br>' : '' ?><?= h(!empty($rental['on_camera']) ? t('rentals.camera.yes', 'May appear on camera') : t('rentals.camera.no', 'Not filmed or photographed')) ?></p></div>
        <div><span><?= h(t('rentals.paper.fee', 'Fee')) ?></span><strong><?= h(studio_rental_fee_phrase($rental)) ?></strong><p><?= h((float) $rental['upfront_percent'] > 0 ? t('rentals.paper.split', '{percent}% up front, {rest}', ['percent' => $percent, 'rest' => $restPhrase]) : ucfirst($restPhrase)) ?><?php if ($type === 'receipt'): ?><br><?= h(match ((string) $rental['insurance_by']) { 'artist' => t('rentals.paper.insured_artist', 'Insured by the artist'), 'none' => t('rentals.paper.insured_none', 'No insurance arranged'), default => !empty($rental['insurance_coverage_minor']) ? t('rentals.paper.insured_renter_cover', 'Insured by the renter, coverage {amount}', ['amount' => format_money((int) $rental['insurance_coverage_minor'], $currency)]) : t('rentals.paper.insured_renter', 'Insured by the renter') }) ?><?php endif ?></p></div>
      </section>
      <?php if ($type === 'receipt'): ?>
      <table class="rent-paper-works">
        <thead><tr><th><?= h(t('rentals.paper.work', 'Work')) ?></th><th><?= h(t('rentals.paper.value', 'Value')) ?></th><th><?= h(t('rentals.paper.cond_out', 'Condition going out')) ?></th><th><?= h(t('rentals.paper.cond_back', 'Condition on return')) ?></th></tr></thead>
        <tbody><?php foreach ($items as $item): $size = studio_rental_size($item); ?>
          <tr><td><strong><?= h($item['title']) ?></strong><small><?= h(implode(' · ', array_filter([(string) $item['inventory_id'], (int) $item['year_created'] > 0 ? (string) $item['year_created'] : '', $size]))) ?></small><?php if (trim((string) $item['medium_materials']) !== ''): ?><small><?= h((string) $item['medium_materials']) ?></small><?php endif ?></td>
            <td><?= (int) $item['price_minor'] > 0 ? h(format_money((int) $item['price_minor'], (string) $item['currency_code'])) : '' ?></td>
            <td><?= trim((string) $item['condition_out']) !== '' ? h((string) $item['condition_out']) : '<span class="rent-paper-blank"></span>' ?></td>
            <td><?= trim((string) $item['condition_back']) !== '' ? h((string) $item['condition_back']) : '<span class="rent-paper-blank"></span>' ?></td></tr>
        <?php endforeach ?></tbody>
      </table>
      <table>
        <tr><th><?= h(t('rentals.money.fee', 'Rental fee')) ?></th><td><?= h(format_money((int) $rental['total_fee_minor'], $currency)) ?></td></tr>
        <?php if ((int) $rental['delivery_minor'] > 0): ?><tr><th><?= h(t('rentals.line.delivery', 'Delivery and pickup')) ?></th><td><?= h(format_money((int) $rental['delivery_minor'], $currency)) ?></td></tr><?php endif ?>
        <?php if ((int) $rental['deposit_minor'] > 0): ?><tr><th><?= h(t('rentals.paper.deposit', 'Refundable deposit, given back when the works return safely')) ?></th><td><?= h(format_money((int) $rental['deposit_minor'], $currency)) ?></td></tr><?php endif ?>
      </table>
      <?php if ($terms !== ''): ?><p><strong><?= h(t('rentals.paper.payment_terms', 'Payment terms')) ?></strong><br><?= h($terms) ?></p><?php endif ?>
      <?php if (trim((string) $rental['terms_text']) !== ''): ?><section class="rent-paper-terms"><h2><?= h(t('rentals.paper.terms', 'Rental terms')) ?></h2><p class="document-origin"><?= h(t('rentals.paper.terms_source', 'Provided by {studio}. Museum.Studio does not supply or approve these terms.', ['studio' => $seller])) ?></p><div><?= nl2br(h(trim((string) $rental['terms_text']))) ?></div></section><?php endif ?>
      <p class="rent-paper-custody"><?= h(t('rentals.paper.custody', 'By signing, the renter confirms receiving the works listed in the condition described, agrees to keep them safe for the rental period, and to return them by the date above.')) ?></p>
      <section class="rent-paper-signatures">
        <div><span><?= h(t('rentals.paper.sign_renter_out', 'Renter, going out')) ?></span><p><?= h(t('rentals.paper.sign_date', 'Date: {date}', ['date' => $date((string) $rental['out_signed_on'])])) ?></p></div>
        <div><span><?= h(t('rentals.paper.sign_artist_out', 'Artist, going out')) ?></span><p><?= h(t('rentals.paper.sign_date', 'Date: {date}', ['date' => $date((string) $rental['out_signed_on'])])) ?></p></div>
        <div><span><?= h(t('rentals.paper.sign_renter_back', 'Renter, on return')) ?></span><p><?= h(t('rentals.paper.sign_date', 'Date: {date}', ['date' => $date((string) $rental['return_signed_on'])])) ?></p></div>
        <div><span><?= h(t('rentals.paper.sign_artist_back', 'Artist, on return')) ?></span><p><?= h(t('rentals.paper.sign_date', 'Date: {date}', ['date' => $date((string) $rental['return_signed_on'])])) ?></p></div>
      </section>
      <?php else: ?>
      <table>
        <thead><tr><th><?= h(t('rentals.paper.item', 'Item')) ?></th><th><?= h(t('rentals.paper.due', 'Due')) ?></th><td><strong><?= h(t('rentals.paper.amount', 'Amount')) ?></strong></td></tr></thead>
        <?php foreach ($payments as $line): if ((string) $line['status'] === 'cancelled') continue; ?>
        <tr><th><?= h(studio_rental_line_label($line, $rental)) ?><?php if (in_array((string) $line['status'], ['paid', 'returned'], true)): ?><small><?= h(t('rentals.paper.received_on', 'Received {date}', ['date' => $date((string) $line['paid_on'])])) ?></small><?php elseif ((string) $line['status'] === 'partial'): ?><small><?= h(t('rentals.paper.partial', '{amount} received {date}', ['amount' => format_money((int) $line['paid_minor'], $currency), 'date' => $date((string) $line['paid_on'])])) ?></small><?php endif ?></th>
          <th class="rent-due"><?= h($date((string) $line['due_on'])) ?></th><td><?= h(format_money((int) $line['amount_minor'], $currency)) ?></td></tr>
        <?php endforeach ?>
        <tr><th><?= h(t('rentals.paper.received', 'Received')) ?></th><th></th><td>−<?= h(format_money($billed['received'], $currency)) ?></td></tr>
        <tr class="rent-paper-total"><th><?= h(t('rentals.paper.left', 'Still to pay')) ?></th><th></th><td><strong><?= h(format_money($billed['due'], $currency)) ?></strong></td></tr>
      </table>
      <p class="document-origin"><?= h(t('rentals.paper.invoice_works', 'For the rental of {works}.', ['works' => studio_rental_titles($items)])) ?><?php if ((int) $rental['deposit_minor'] > 0): ?> <?= h(t('rentals.paper.deposit_note', 'The refundable deposit is given back when the works return safely.')) ?><?php endif ?></p>
      <?php if ($terms !== ''): ?><p><strong><?= h(t('rentals.paper.payment_terms', 'Payment terms')) ?></strong><br><?= h($terms) ?></p><?php endif ?>
      <?php endif ?>
      <footer><?= h($seller) ?></footer>
    </main>
    </body></html><?php
}
