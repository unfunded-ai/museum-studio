<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/secondary_currency.php';

require_once __DIR__ . '/shipping_pricing.php';
require_once __DIR__ . '/accepted_offer_sales.php';
require_once __DIR__ . '/collector_offers.php';
require_once __DIR__ . '/artwork_sale_state.php';
require_once __DIR__ . '/lookbook_sharing.php';

function studio_contacts(int $studioId): array
{
    $statement = db()->prepare('SELECT * FROM contacts WHERE studio_id = :studio_id ORDER BY name, id');
    $statement->execute(['studio_id' => $studioId]);
    return $statement->fetchAll();
}

/**
 * The people in $contactIds who have bought from this studio: a paid sale, or
 * a work's Who wants it row marked purchased. The People list and the person
 * page both read this, so a buyer never shows there as Interested.
 */
function studio_contact_buyer_ids(int $studioId, array $contactIds): array
{
    $contactIds = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn(int $id): bool => $id > 0)));
    if (!$contactIds) return [];
    $marks = implode(',', array_fill(0, count($contactIds), '?'));
    $statement = db()->prepare("SELECT contact_id FROM artwork_interests WHERE studio_id=? AND interest_level='purchased' AND contact_id IN ($marks)
        UNION SELECT contact_id FROM sales WHERE studio_id=? AND status='paid' AND contact_id IN ($marks)");
    $statement->execute(array_merge([$studioId], $contactIds, [$studioId], $contactIds));
    return array_fill_keys(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)), true);
}

/** Who this person is to the artist. Someone saved as Interested who has bought is a Collector. */
function studio_contact_type(array $contact, array $buyerIds): string
{
    $type = (string) ($contact['contact_type'] ?? 'interested');
    return $type === 'interested' && isset($buyerIds[(int) ($contact['id'] ?? 0)]) ? 'collector' : $type;
}

function studio_artwork_choices(int $studioId): array
{
    $statement = db()->prepare('SELECT id, title, inventory_id, price_minor, shipping_cost_minor, currency_code, availability_status FROM artworks WHERE studio_id = :studio_id AND deleted_at IS NULL AND catalogue_status <> :archived ORDER BY title');
    $statement->execute(['studio_id' => $studioId, 'archived' => 'archived']);
    return $statement->fetchAll();
}

function module_date(mixed $value): ?string
{
    $value = trim((string) $value);
    if ($value === '') return null;
    $date = DateTimeImmutable::createFromFormat('Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : null;
}

function studio_token(): string
{
    return bin2hex(random_bytes(24));
}

function uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function handle_module_page(array $user, string $module): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    verify_csrf();
    $studioId = (int) $user['studio_id'];
    $userId = (int) $user['id'];
    $action = (string) ($_POST['module_action'] ?? 'save');
    $now = gmdate('Y-m-d H:i:s');
    $saleTransaction = false;

    try {
        if ($module === 'contacts' && $action === 'inquiry-reply') {
            $inquiryId = max(0, (int) ($_POST['inquiry_id'] ?? 0));
            $owned = db()->prepare('SELECT id,name FROM gallery_inquiries WHERE id=:id AND studio_id=:studio_id');
            $owned->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
            $inquiry = $owned->fetch();
            if (!$inquiry) throw new InvalidArgumentException('That message could not be found.');
            try {
                $sent = message_artist_reply($studioId, $inquiryId, (string) ($_POST['message'] ?? ''), (string) ($_POST['message_html'] ?? ''), reply_photos_from_request());
            } catch (InvalidArgumentException $refused) {
                // One plain line (a photo too large, too many photos), back in the same conversation.
                flash('error', $refused->getMessage());
                redirect(url('contacts', ['view' => 'messages', 'message_id' => $inquiryId]) . '#conversation');
            }
            audit_event('inquiry.replied', $userId, $studioId, ['inquiry_id' => $inquiryId]);
            flash($sent === 'sent' ? 'success' : 'error', message_reply_flash($sent, (string) $inquiry['name']));
            redirect(url('contacts', ['view' => 'messages', 'message_id' => $inquiryId]) . '#conversation');
        } elseif ($module === 'contacts' && $action === 'conversation-open') {
            // Write to them on a sale (issue #710): the buyer's conversation in Messages, where the reply box is.
            $contactId = max(0, (int) ($_POST['contact_id'] ?? 0));
            if (!studio_owns_contact($studioId, $contactId)) throw new InvalidArgumentException('That person could not be found.');
            $artworkId = max(0, (int) ($_POST['artwork_id'] ?? 0));
            $thread = message_conversation_for_person($studioId, $contactId, $artworkId > 0 && get_artwork($studioId, $artworkId) ? $artworkId : null);
            redirect(url('contacts', ['view' => 'messages', 'message_id' => (int) $thread['inquiry_id']]) . '#conversation');
        } elseif ($module === 'contacts' && in_array($action, ['inquiry-open', 'inquiry-read', 'inquiry-unread', 'inquiry-handled'], true)) {
            $inquiryId = max(0, (int) ($_POST['inquiry_id'] ?? 0));
            $owned = db()->prepare('SELECT id,status FROM gallery_inquiries WHERE id=:id AND studio_id=:studio_id');
            $owned->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
            $inquiry = $owned->fetch();
            if (!$inquiry) throw new InvalidArgumentException('That message could not be found.');
            $status = match ($action) {
                'inquiry-unread' => 'new',
                'inquiry-handled' => 'handled',
                default => 'read',
            };
            if ((string) $inquiry['status'] !== $status) {
                db()->prepare('UPDATE gallery_inquiries SET status=:status WHERE id=:id AND studio_id=:studio_id')->execute([
                    'status' => $status, 'id' => $inquiryId, 'studio_id' => $studioId,
                ]);
            }
            if ($action === 'inquiry-handled') {
                audit_event('inquiry.handled', $userId, $studioId, ['inquiry_id' => $inquiryId]);
                flash('success', 'The inquiry was marked handled.');
            }
            redirect(url('contacts', ['view' => 'messages', 'message_id' => $inquiryId]));
        } elseif ($module === 'contacts' && ($_POST['module_action'] ?? '') === 'delete') {
            $deleteId = max(0, (int) ($_POST['contact_id'] ?? 0));
            $owned = false;
            if ($deleteId > 0) {
                $q = db()->prepare('SELECT id FROM contacts WHERE id=:id AND studio_id=:studio_id');
                $q->execute(['id' => $deleteId, 'studio_id' => $studioId]);
                $owned = (bool) $q->fetch();
            }
            if (!$owned) throw new InvalidArgumentException('That person could not be found.');
            // A person attached to a sale is part of the permanent record. Removing
            // them would leave paperwork pointing at nobody.
            $q = db()->prepare('SELECT COUNT(*) c FROM sales WHERE studio_id=:studio_id AND contact_id=:id');
            $q->execute(['studio_id' => $studioId, 'id' => $deleteId]);
            if ((int) ($q->fetch()['c'] ?? 0) > 0) throw new InvalidArgumentException('This person is on a sale, so they stay on the record. You can change their details instead.');
            // Preserve foreign-key safety for dormant rows left by migration 0012
            // without surfacing the retired workflow anywhere in the interface.
            $q = db()->prepare('SELECT COUNT(*) c FROM commission_requests WHERE studio_id=:studio_id AND contact_id=:id');
            $q->execute(['studio_id' => $studioId, 'id' => $deleteId]);
            if ((int) ($q->fetch()['c'] ?? 0) > 0) throw new InvalidArgumentException('This person is connected to a retained historical record, so they stay on the record. You can change their details instead.');
            db()->prepare('DELETE FROM artwork_interests WHERE studio_id=:studio_id AND contact_id=:id')->execute(['studio_id' => $studioId, 'id' => $deleteId]);
            db()->prepare('DELETE FROM contacts WHERE id=:id AND studio_id=:studio_id')->execute(['id' => $deleteId, 'studio_id' => $studioId]);
            audit_event('contact.deleted', $userId, $studioId, ['contact_id' => $deleteId]);
            flash('success', 'That person was removed.');
        } elseif ($module === 'contacts') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            if ($name === '') throw new InvalidArgumentException('Add the person’s name.');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address or leave it blank.');
            $id = max(0, (int) ($_POST['contact_id'] ?? 0));
            // Privacy boundary (#555): a contact number from the form is only
            // accepted when that person belongs to this studio. Otherwise the
            // save stops before anything is written or linked.
            if ($id > 0 && !studio_owns_contact($studioId, $id)) throw new InvalidArgumentException('That person could not be found.');
            $data = [
                'studio_id' => $studioId, 'name' => $name, 'email' => $email !== '' ? $email : null,
                'phone' => nullable_text($_POST['phone'] ?? null), 'address_line1' => nullable_text($_POST['address_line1'] ?? null),
                'address_line2' => nullable_text($_POST['address_line2'] ?? null), 'city' => nullable_text($_POST['city'] ?? null),
                'region' => nullable_text($_POST['region'] ?? null), 'postal_code' => nullable_text($_POST['postal_code'] ?? null),
                'country_code' => strtoupper(substr(trim((string) ($_POST['country_code'] ?? 'US')), 0, 2)) ?: 'US',
                'contact_type' => in_array($_POST['contact_type'] ?? '', ['interested', 'collector', 'rental_client', 'gallery', 'press', 'other'], true) ? (string) $_POST['contact_type'] : 'interested',
                'source_text' => nullable_text($_POST['source_text'] ?? null),
                'preferred_contact' => in_array($_POST['preferred_contact'] ?? '', ['email', 'phone'], true) ? (string) $_POST['preferred_contact'] : 'email',
                'personal_updates' => isset($_POST['personal_updates']) ? 1 : 0, 'newsletter_consent' => isset($_POST['newsletter_consent']) ? 1 : 0,
                'follow_up_on' => module_date($_POST['follow_up_on'] ?? null), 'notes' => nullable_text($_POST['notes'] ?? null), 'updated_at' => $now,
            ];
            if ($id > 0) {
                $sql = 'UPDATE contacts SET name=:name,email=:email,phone=:phone,address_line1=:address_line1,address_line2=:address_line2,city=:city,region=:region,postal_code=:postal_code,country_code=:country_code,contact_type=:contact_type,source_text=:source_text,preferred_contact=:preferred_contact,personal_updates=:personal_updates,newsletter_consent=:newsletter_consent,follow_up_on=:follow_up_on,notes=:notes,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id';
                $data['id'] = $id;
                db()->prepare($sql)->execute($data);
            } else {
                $sql = 'INSERT INTO contacts (studio_id,name,email,phone,address_line1,address_line2,city,region,postal_code,country_code,contact_type,source_text,preferred_contact,personal_updates,newsletter_consent,follow_up_on,notes,created_at,updated_at) VALUES (:studio_id,:name,:email,:phone,:address_line1,:address_line2,:city,:region,:postal_code,:country_code,:contact_type,:source_text,:preferred_contact,:personal_updates,:newsletter_consent,:follow_up_on,:notes,:created_at,:updated_at)';
                $data['created_at'] = $now;
                db()->prepare($sql)->execute($data);
                $id = (int) db()->lastInsertId();
            }
            $artworkId = max(0, (int) ($_POST['artwork_id'] ?? 0));
            if ($artworkId > 0 && get_artwork($studioId, $artworkId)) {
                db()->prepare('INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:level,:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE interest_level=VALUES(interest_level),notes=VALUES(notes),updated_at=VALUES(updated_at)')->execute([
                    'studio_id' => $studioId, 'artwork_id' => $artworkId, 'contact_id' => $id, 'level' => 'interested', 'notes' => nullable_text($_POST['interest_notes'] ?? null), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            audit_event('contact.saved', $userId, $studioId, ['contact_id' => $id]);
            flash('success', 'The person and their studio relationship were saved.');
        } elseif ($module === 'private-prices' && $action === 'offer-answer') {
            flash('success', collector_offer_answer($studioId, $userId, (int) ($_POST['private_price_id'] ?? 0), (string) ($_POST['offer_answer'] ?? ''), (string) ($_POST['counter_amount'] ?? ''), (string) ($_POST['offer_note'] ?? '')));
        } elseif ($module === 'private-prices' && in_array($action, ['accepted', 'declined', 'withdrawn', 'reopen', 'delete'], true)) {
            $priceId = (int) ($_POST['private_price_id'] ?? 0);
            $own = db()->prepare('SELECT p.id,p.status,p.expires_on,p.artwork_id,p.contact_id FROM private_prices p JOIN artworks a ON a.id=p.artwork_id AND a.deleted_at IS NULL WHERE p.id=:id AND p.studio_id=:studio_id');
            $own->execute(['id' => $priceId, 'studio_id' => $studioId]);
            $ownedOffer = $own->fetch();
            if (!$ownedOffer) throw new InvalidArgumentException('That offer could not be found.');
            if ($action === 'accepted' && ((string) $ownedOffer['status'] !== 'active' || (!empty($ownedOffer['expires_on']) && (string) $ownedOffer['expires_on'] < studio_today($studioId)))) {
                throw new InvalidArgumentException('Only an open, unexpired offer can be marked as taken.');
            }
            if ($action === 'accepted') {
                db()->beginTransaction();
                $saleTransaction = true;
                lock_artwork_for_sale($studioId, (int)$ownedOffer['artwork_id']);
                $currentOffer = db()->prepare('SELECT status,expires_on FROM private_prices WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
                $currentOffer->execute(['id'=>$priceId, 'studio_id'=>$studioId]);
                $current = $currentOffer->fetch();
                if (!$current || $current['status'] !== 'active' || (!empty($current['expires_on']) && $current['expires_on'] < studio_today($studioId))) {
                    throw new InvalidArgumentException('Only an open, unexpired offer can be marked as taken.');
                }
            }
            if ($action === 'delete') {
                db()->prepare('DELETE FROM private_prices WHERE id=:id AND studio_id=:studio_id')->execute(['id' => $priceId, 'studio_id' => $studioId]);
                audit_event('private_price.deleted', $userId, $studioId, ['private_price_id' => $priceId]);
                if ((string) $ownedOffer['status'] === 'accepted') private_price_release_hold($studioId, (int) $ownedOffer['artwork_id'], $now);
                flash('success', 'The offer was removed. The person is untouched.');
            } else {
                $status = $action === 'reopen' ? 'active' : $action;
                db()->prepare('UPDATE private_prices SET status=:status,accepted_at=:accepted_at,expires_on=CASE WHEN :reopen=1 THEN NULL ELSE expires_on END,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                    'status' => $status, 'accepted_at' => $status === 'accepted' ? $now : null,
                    'reopen' => $action === 'reopen' ? 1 : 0, 'updated_at' => $now, 'id' => $priceId, 'studio_id' => $studioId,
                ]);
                if ($status === 'accepted') {
                    db()->prepare("UPDATE artworks SET availability_status='reserved',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id AND availability_status<>'sold'")->execute(['updated_at' => $now, 'id' => (int) $ownedOffer['artwork_id'], 'studio_id' => $studioId]);
                    db()->prepare("UPDATE artwork_interests SET interest_level='reserved',updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id")->execute(['updated_at' => $now, 'studio_id' => $studioId, 'artwork_id' => (int) $ownedOffer['artwork_id'], 'contact_id' => (int) $ownedOffer['contact_id']]);
                }
                audit_event('private_price.' . $status, $userId, $studioId, ['private_price_id' => $priceId]);
                if ((string) $ownedOffer['status'] === 'accepted' && $status !== 'accepted') private_price_release_hold($studioId, (int) $ownedOffer['artwork_id'], $now);
                if ($saleTransaction) { db()->commit(); $saleTransaction = false; }
                $said = [
                    'accepted' => 'Marked as taken. Record the money under Sales when it arrives.',
                    'declined' => 'Marked as turned down.',
                    'withdrawn' => 'That offer is withdrawn. It no longer stands.',
                    'active' => 'That offer is open again.',
                ];
                flash('success', $said[$status]);
                if ($action === 'accepted' && ($_POST['record_sale_now'] ?? '') === '1') {
                    redirect(accepted_offer_sale_url(['id'=>$priceId, 'artwork_id'=>$ownedOffer['artwork_id']]));
                }
            }
        } elseif ($module === 'private-prices') {
            db()->beginTransaction();
            $saleTransaction = true;
            $contactId = (int) ($_POST['contact_id'] ?? 0);
            $artworkId = (int) ($_POST['artwork_id'] ?? 0);
            $contact = db()->prepare('SELECT id FROM contacts WHERE id=:id AND studio_id=:studio_id');
            $contact->execute(['id' => $contactId, 'studio_id' => $studioId]);
            $artwork = lock_artwork_for_sale($studioId, $artworkId, true);
            if (!$contact->fetchColumn() || !$artwork) throw new InvalidArgumentException('Choose a person and an artwork.');
            $mode = in_array($_POST['pricing_mode'] ?? '', ['exact', 'list', 'percent'], true) ? (string) $_POST['pricing_mode'] : 'exact';
            $priceMinor = $mode === 'list' ? (int) $artwork['price_minor'] : money_to_minor((string) ($_POST['price_amount'] ?? ''));
            $shippingTerms = shipping_pricing_agreement($artwork, $_POST['shipping_amount'] ?? '');
            $shippingMinor = (int) ($shippingTerms['charge_minor'] ?? 0);
            $percentRaw = trim((string) ($_POST['discount_percent'] ?? ''));
            if ($mode === 'percent' && (!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/', $percentRaw) || (float) $percentRaw <= 0 || (float) $percentRaw >= 100)) {
                throw new InvalidArgumentException('Enter a discount greater than 0 and less than 100 percent.');
            }
            $percent = $mode === 'percent' ? (float) $percentRaw : null;
            if ($mode === 'percent') $priceMinor = (int) round((int) $artwork['price_minor'] * (1 - ($percent / 100)));
            if ($priceMinor < 1) throw new InvalidArgumentException('Enter a private price greater than zero.');
            if ($shippingMinor < 0) throw new InvalidArgumentException('Shipping cannot be negative.');
            $expiresOn = module_date($_POST['expires_on'] ?? null);
            if (trim((string) ($_POST['expires_on'] ?? '')) !== '' && $expiresOn === null) throw new InvalidArgumentException('Enter a valid end date.');
            if ($expiresOn !== null && $expiresOn < studio_today($studioId)) throw new InvalidArgumentException('The end date cannot be in the past.');
            db()->prepare('INSERT INTO private_prices (studio_id,artwork_id,contact_id,public_token,pricing_mode,price_minor,shipping_minor,shipping_price_mode,shipping_terms_note,discount_percent,currency_code,status,expires_on,private_note,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:token,:mode,:price,:shipping,:shipping_mode,:shipping_note,:percent,:currency,:status,:expires,:note,:created_at,:updated_at)')->execute([
                'studio_id' => $studioId, 'artwork_id' => $artworkId, 'contact_id' => $contactId, 'token' => studio_token(), 'mode' => $mode,
                'price' => $priceMinor, 'shipping' => $shippingMinor, 'shipping_mode' => $shippingTerms['mode'], 'shipping_note' => $shippingTerms['note'], 'percent' => $percent, 'currency' => $artwork['currency_code'], 'status' => 'active',
                'expires' => $expiresOn, 'note' => nullable_text($_POST['private_note'] ?? null), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $priceId = (int) db()->lastInsertId();
            db()->prepare('INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:level,:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE interest_level=VALUES(interest_level),updated_at=VALUES(updated_at)')->execute(['studio_id'=>$studioId,'artwork_id'=>$artworkId,'contact_id'=>$contactId,'level'=>'quoted','notes'=>'Private price offered.','created_at'=>$now,'updated_at'=>$now]);
            audit_event('private_price.created', $userId, $studioId, ['private_price_id' => $priceId]);
            db()->commit();
            $saleTransaction = false;
            flash('success', 'The private price was saved and linked to the person and artwork.');
        } elseif ($module === 'sales') {
            if ($action === 'commission-create') {
                handle_commission_create($user);
            } elseif ($action === 'commission-payment') {
                handle_commission_payment($user);
            } elseif ($action === 'cancel') {
                $saleId = (int) ($_POST['sale_id'] ?? 0);
                if (($_POST['cancel_confirmed'] ?? '') !== 'yes') throw new InvalidArgumentException('Confirm the cancellation before recording it.');
                $cancelNote = trim((string) ($_POST['cancel_note'] ?? ''));
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $saleQuery = $pdo->prepare('SELECT id,artwork_id,contact_id,status FROM sales WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
                    $saleQuery->execute(['id'=>$saleId,'studio_id'=>$studioId]);
                    $sale = $saleQuery->fetch();
                    if (!$sale) throw new InvalidArgumentException('That sale could not be found.');
                    if ((string)$sale['status'] !== 'unpaid') throw new InvalidArgumentException(t('sales.error.cancel_paid', 'Only a sale waiting for payment can be canceled without a refund.'));
                    if (function_exists('commission_paid_minor') && commission_paid_minor($studioId, $saleId) > 0) throw new InvalidArgumentException(t('sales.error.cancel_deposit', 'A deposit was already recorded on this commission, so it cannot be canceled as unpaid. Settle the deposit with the collector first.'));
                    $recordNote = t('sales.note.canceled', 'Unpaid sale canceled {date}. No payment was received.', ['date'=>studio_format_date('j M Y',time(),$studioId)]);
                    if ($cancelNote !== '') $recordNote .= ' '.$cancelNote;
                    $pdo->prepare("UPDATE sales SET status='cancelled',private_note=CONCAT_WS('\n\n',NULLIF(private_note,''),:note),updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute([
                        'note'=>$recordNote,'updated_at'=>$now,'id'=>$saleId,'studio_id'=>$studioId,
                    ]);
                    $pdo->prepare("UPDATE artworks SET availability_status='available',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute([
                        'updated_at'=>$now,'id'=>(int)$sale['artwork_id'],'studio_id'=>$studioId,
                    ]);
                    if (!empty($sale['contact_id'])) {
                        $pdo->prepare("UPDATE artwork_interests SET interest_level='interested',notes=CONCAT_WS('\n\n',NULLIF(notes,''),:note),updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id AND interest_level='reserved'")->execute([
                            'note'=>t('sales.interest.canceled', 'Unpaid sale canceled; the person remains an interested contact.'),'updated_at'=>$now,'studio_id'=>$studioId,'artwork_id'=>(int)$sale['artwork_id'],'contact_id'=>(int)$sale['contact_id'],
                        ]);
                    }
                    audit_event('sale.cancelled', $userId, $studioId, ['sale_id'=>$saleId,'artwork_id'=>(int)$sale['artwork_id'],'payment_received'=>false,'made_available'=>true]);
                    $pdo->commit();
                    flash('success', t('sales.flash.canceled', 'The unpaid sale was canceled and the work is available again.'));
                } catch (Throwable $cancelFault) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $cancelFault;
                }
            } elseif ($action === 'refund') {
                $saleId = (int) ($_POST['sale_id'] ?? 0);
                if (($_POST['refund_confirmed'] ?? '') !== 'yes') throw new InvalidArgumentException('Confirm the refund before recording it.');
                $makeAvailable = isset($_POST['make_available']);
                $refundNote = trim((string) ($_POST['refund_note'] ?? ''));
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $saleQuery = $pdo->prepare('SELECT id,artwork_id,status,artwork_minor,shipping_minor,tax_minor,refunded_minor FROM sales WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
                    $saleQuery->execute(['id'=>$saleId,'studio_id'=>$studioId]);
                    $sale = $saleQuery->fetch();
                    if (!$sale) throw new InvalidArgumentException('That sale could not be found.');
                    if ((string)$sale['status'] !== 'paid') throw new InvalidArgumentException('Only a paid sale can be refunded.');
                    $gross = (int)$sale['artwork_minor'] + (int)$sale['shipping_minor'] + (int)$sale['tax_minor'];
                    if ($gross < 1 || (int)$sale['refunded_minor'] >= $gross) throw new InvalidArgumentException('That sale has already been fully refunded.');
                    $partial=($_POST['refund_kind']??'')==='partial';
                    if($partial && (!isset($_POST['refund_previous_minor'])||(string)$_POST['refund_previous_minor']!==(string)$sale['refunded_minor']))throw new InvalidArgumentException('This refund record changed. Reload the sale before recording another refund.');
                    $remaining=$gross-(int)$sale['refunded_minor'];
                    $increment=$partial?money_to_minor((string)($_POST['refund_amount']??'')):$remaining;
                    if($increment<1||$increment>$remaining||($partial&&$increment===$remaining))throw new InvalidArgumentException('Enter a partial refund greater than zero and less than the amount still paid. Use full refund to return the rest.');
                    $refunded=(int)$sale['refunded_minor']+$increment;$full=$refunded===$gross;
                    if(!$full)$makeAvailable=false;
                    $recordNote = ($full?'Full refund':'Partial refund of '.format_money($increment,(string)$user['currency_code'])).' recorded '.studio_format_date('j M Y',time(),$studioId).'.';
                    if ($refundNote !== '') $recordNote .= ' '.$refundNote;
                    $pdo->prepare("UPDATE sales SET status=:refund_status,refunded_minor=:refunded,private_note=CONCAT_WS('\n\n',NULLIF(private_note,''),:note),updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute([
                        'refund_status'=>$full?'refunded':'paid','refunded'=>$refunded,'note'=>$recordNote,'updated_at'=>$now,'id'=>$saleId,'studio_id'=>$studioId,
                    ]);
                    if($full)$pdo->prepare('UPDATE artworks SET availability_status=:availability,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                        'availability'=>$makeAvailable?'available':'not_for_sale','updated_at'=>$now,'id'=>(int)$sale['artwork_id'],'studio_id'=>$studioId,
                    ]);
                    audit_event('sale.refunded', $userId, $studioId, ['sale_id'=>$saleId,'artwork_id'=>(int)$sale['artwork_id'],'refunded_minor'=>$refunded,'made_available'=>$makeAvailable]);
                    $pdo->commit();
                    flash('success', !$full?'The partial refund was recorded. The work remains sold.':($makeAvailable?'The full refund was recorded and the work is available again.':'The full refund was recorded and the work remains off sale.'));
                } catch (Throwable $refundFault) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $refundFault;
                }
            } elseif ($action === 'mark-paid') {
                $saleId = (int) ($_POST['sale_id'] ?? 0);
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $saleQuery = $pdo->prepare('SELECT id,artwork_id,contact_id,status,is_commission FROM sales WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
                    $saleQuery->execute(['id' => $saleId, 'studio_id' => $studioId]);
                    $sale = $saleQuery->fetch();
                    if (!$sale) throw new InvalidArgumentException('That sale could not be found.');
                    if (!empty($sale['is_commission'])) throw new InvalidArgumentException('Record a commission with Deposit received and Balance received, so each part gets its receipt.');
                    if ((string) $sale['status'] !== 'unpaid') throw new InvalidArgumentException('Only a sale waiting for payment can be marked paid.');
                    $pdo->prepare("UPDATE sales SET status='paid',paid_at=:paid_at,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute(['paid_at' => $now, 'updated_at' => $now, 'id' => $saleId, 'studio_id' => $studioId]);
                    $pdo->prepare("UPDATE artworks SET availability_status='sold',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute(['updated_at' => $now, 'id' => (int) $sale['artwork_id'], 'studio_id' => $studioId]);
                    if (!empty($sale['contact_id'])) {
                        $pdo->prepare("UPDATE artwork_interests SET interest_level='purchased',updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id")->execute(['updated_at' => $now, 'studio_id' => $studioId, 'artwork_id' => (int) $sale['artwork_id'], 'contact_id' => (int) $sale['contact_id']]);
                    }
                    audit_event('sale.payment_received', $userId, $studioId, ['sale_id' => $saleId, 'artwork_id' => (int) $sale['artwork_id']]);
                    $pdo->commit();
                    flash('success', 'Payment was recorded. The work is sold and its receipt is ready.');
                } catch (Throwable $paymentFault) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $paymentFault;
                }
            } elseif ($action === 'archive' || $action === 'unarchive') {
                // Archiving is not deleting. The sale, the person on it, the money
                // recorded against it and its Activity Log history all stay. Only the
                // everyday Sales view stops showing it.
                $saleId = (int) ($_POST['sale_id'] ?? 0);
                $archiving = $action === 'archive';
                $archiveNote = trim((string) ($_POST['archive_note'] ?? ''));
                $saleQuery = db()->prepare('SELECT id,status,refunded_minor,archived_at FROM sales WHERE id=:id AND studio_id=:studio_id');
                $saleQuery->execute(['id'=>$saleId,'studio_id'=>$studioId]);
                $sale = $saleQuery->fetch();
                if (!$sale) throw new InvalidArgumentException('That sale could not be found.');
                $closed = (string)$sale['status'] === 'cancelled' || (string)$sale['status'] === 'refunded' || (int)$sale['refunded_minor'] > 0;
                if ($archiving && !$closed) throw new InvalidArgumentException(t('sales.error.archive_active', 'Only a canceled or refunded sale can be archived.'));
                if ($archiving && !empty($sale['archived_at'])) throw new InvalidArgumentException('That sale is already archived.');
                if (!$archiving && empty($sale['archived_at'])) throw new InvalidArgumentException('That sale is not archived.');
                if ($archiving) {
                    if ($archiveNote !== '') {
                        db()->prepare("UPDATE sales SET archived_at=:archived_at,archive_note=CONCAT_WS('\n\n',NULLIF(archive_note,''),:note),updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute([
                            'archived_at'=>$now,'note'=>$archiveNote,'updated_at'=>$now,'id'=>$saleId,'studio_id'=>$studioId,
                        ]);
                    } else {
                        db()->prepare('UPDATE sales SET archived_at=:archived_at,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                            'archived_at'=>$now,'updated_at'=>$now,'id'=>$saleId,'studio_id'=>$studioId,
                        ]);
                    }
                    audit_event('sale.archived', $userId, $studioId, ['sale_id'=>$saleId,'had_note'=>$archiveNote !== '']);
                    flash('success', 'That sale was archived. The full record stays under Archived.');
                } else {
                    db()->prepare('UPDATE sales SET archived_at=NULL,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                        'updated_at'=>$now,'id'=>$saleId,'studio_id'=>$studioId,
                    ]);
                    audit_event('sale.unarchived', $userId, $studioId, ['sale_id'=>$saleId]);
                    flash('success', 'That sale is back in your active Sales list.');
                }
                redirect(url('sales', $archiving ? ['view'=>'archived'] : []));
            } elseif ($action === 'fulfillment') {
                $saleId = (int) ($_POST['sale_id'] ?? 0);
                $status = in_array($_POST['fulfillment_status'] ?? '', ['not_started', 'packing', 'shipped', 'delivered'], true) ? (string) $_POST['fulfillment_status'] : 'not_started';
                db()->prepare('UPDATE sales SET fulfillment_status=:status,carrier=:carrier,tracking_number=:tracking,shipped_at=:shipped,delivered_at=:delivered,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                    'status'=>$status,'carrier'=>nullable_text($_POST['carrier']??null),'tracking'=>nullable_text($_POST['tracking_number']??null),
                    'shipped'=>$status==='shipped'||$status==='delivered'?$now:null,'delivered'=>$status==='delivered'?$now:null,'updated_at'=>$now,'id'=>$saleId,'studio_id'=>$studioId,
                ]);
                // "Shipped", with the tracking link, to the collector. Kept on their record.
                if(function_exists('message_on_sale_shipped'))message_on_sale_shipped($studioId,$saleId);
                flash('success', 'The shipping status was updated.');
            } else {
                $artworkId = (int) ($_POST['artwork_id'] ?? 0);
                db()->beginTransaction();
                $saleTransaction = true;
                $artwork = lock_artwork_for_sale($studioId, $artworkId);
                if (!$artwork) throw new InvalidArgumentException('Choose an artwork.');
                $contactId = (int) ($_POST['contact_id'] ?? 0) ?: null;
                if ($contactId !== null && !studio_owns_contact($studioId, $contactId)) throw new InvalidArgumentException('That collector could not be found.');
                $offerId = (int) ($_POST['private_price_id'] ?? 0);
                $acceptedOffer = null;
                if ($offerId) {
                    foreach (accepted_offers_needing_sale($studioId) as $candidate) {
                        if ((int)$candidate['id'] === $offerId && (int)$candidate['artwork_id'] === $artworkId) $acceptedOffer = $candidate;
                    }
                    if (!$acceptedOffer) throw new InvalidArgumentException('This offer cannot be recorded again. Open Sales to check the work, or choose a current taken offer.');
                    if ($contactId !== (int)$acceptedOffer['contact_id']) throw new InvalidArgumentException('Keep the collector from the accepted offer when recording this sale.');
                }
                $status = in_array($_POST['status'] ?? '', ['unpaid', 'paid'], true) ? (string) $_POST['status'] : 'paid';
                $artworkMinor = trim((string) ($_POST['artwork_amount'] ?? '')) === '' ? (int) ($acceptedOffer['price_minor'] ?? $artwork['price_minor']) : money_to_minor((string) $_POST['artwork_amount']);
                $shippingTerms = $acceptedOffer ? accepted_offer_sale_shipping($acceptedOffer, $_POST['shipping_amount'] ?? '') : shipping_pricing_agreement($artwork, $_POST['shipping_amount'] ?? '');
                $shippingMinor = (int) ($shippingTerms['charge_minor'] ?? 0);
                $taxMinor = trim((string) ($_POST['tax_amount'] ?? '')) === '' ? 0 : money_to_minor((string) $_POST['tax_amount']);
                if ($artworkMinor < 1) throw new InvalidArgumentException('Enter an artwork amount greater than zero.');
                $soldOnRaw = trim((string) ($_POST['sold_on'] ?? ''));
                $soldOn = module_date($soldOnRaw);
                if ($soldOnRaw !== '' && $soldOn === null) throw new InvalidArgumentException('Enter a valid sale date.');
                $soldOn ??= studio_today($studioId);
                if ($soldOn > studio_today($studioId)) throw new InvalidArgumentException('The sale date cannot be in the future.');
                db()->prepare('INSERT INTO sales (studio_id,artwork_id,contact_id,private_price_id,sale_uuid,status,payment_provider,provider_reference,artwork_minor,shipping_minor,shipping_price_mode,shipping_terms_note,shipping_cost_minor,tax_minor,currency_code,fulfillment_status,sold_on,paid_at,private_note,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:private_price_id,:uuid,:status,:provider,:reference,:artwork,:shipping,:shipping_mode,:shipping_note,:shipping_cost,:tax,:currency,:fulfillment,:sold_on,:paid_at,:note,:created_at,:updated_at)')->execute([
                    'studio_id'=>$studioId,'artwork_id'=>$artworkId,'contact_id'=>$contactId,'private_price_id'=>$acceptedOffer ? $offerId : null,'uuid'=>uuid_v4(),'status'=>$status,
                    'provider'=>nullable_text($_POST['payment_provider']??null),'reference'=>nullable_text($_POST['provider_reference']??null),
                    'artwork'=>$artworkMinor,'shipping'=>$shippingMinor,'shipping_mode'=>$shippingTerms['mode'],'shipping_note'=>$shippingTerms['note'],'shipping_cost'=>(int)($artwork['shipping_cost_minor']??0),'tax'=>$taxMinor,'currency'=>$acceptedOffer['currency_code'] ?? $artwork['currency_code'],'fulfillment'=>'not_started',
                    'sold_on'=>$soldOn,'paid_at'=>$status==='paid'?$now:null,'note'=>nullable_text($_POST['private_note']??null),'created_at'=>$now,'updated_at'=>$now,
                ]);
                $saleId = (int) db()->lastInsertId();
                db()->prepare('UPDATE artworks SET availability_status=:availability,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute(['availability'=>$status==='paid'?'sold':'reserved','updated_at'=>$now,'id'=>$artworkId,'studio_id'=>$studioId]);
                if ($contactId) db()->prepare('INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:level,:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE interest_level=VALUES(interest_level),updated_at=VALUES(updated_at)')->execute(['studio_id'=>$studioId,'artwork_id'=>$artworkId,'contact_id'=>$contactId,'level'=>$status==='paid'?'purchased':'reserved','notes'=>'Sale record '.$saleId,'created_at'=>$now,'updated_at'=>$now]);
                audit_event('sale.created', $userId, $studioId, ['sale_id'=>$saleId,'artwork_id'=>$artworkId]);
                db()->commit();
                $saleTransaction = false;
                // Recording the sale is the artist's work. The email about it is
                // ours. A mail fault must never take the sale down with it.
                try{
                    $buyerName='';
                    if($contactId){$b=db()->prepare('SELECT name FROM contacts WHERE id=:id AND studio_id=:studio_id');$b->execute(['id'=>$contactId,'studio_id'=>$studioId]);$buyerName=(string)$b->fetchColumn();}
                    notify_sale_recorded($studioId,$artwork,$buyerName,$artworkMinor+$shippingMinor+$taxMinor,(string)$artwork['currency_code'],$status);
                }catch(Throwable $mailFault){error_log('Sale notification error: '.$mailFault->getMessage());}
                // The collector's own "thank you, here is what happens next", kept on their record.
                if(function_exists('message_on_sale_paid'))message_on_sale_paid($studioId,$saleId);
                flash('success', 'The sale was recorded and the artwork availability was updated.');
            }
        } elseif ($module === 'getting-paid') {
            payment_require_connection_owner($user);
            $allowedProviderLabels = ['PayPal', 'No checkout at all'];
            if (!array_key_exists('provider', $_POST)) {
                throw new InvalidArgumentException('Choose PayPal or No Cards.');
            }
            $provider = (string) $_POST['provider'];
            if (!in_array($provider, $allowedProviderLabels, true)) {
                throw new InvalidArgumentException('Choose PayPal or No Cards.');
            }
            $selectionOnly=isset($_POST['save_provider_only']);
            // One selling currency per artist: the main currency from Settings, Selling.
            $sellingCurrency = strtoupper(trim((string) ($user['currency_code'] ?? 'USD')));
            if (preg_match('/^[A-Z]{3}$/D', $sellingCurrency) !== 1) throw new InvalidArgumentException('Choose your main currency under Settings, Selling.');
            $providerKey = payment_provider_key_from_label($provider);
            $sellingComplete = studio_selling_status(db(), $studioId, (string) ($user['country_code'] ?? 'US'))['complete'];
            $environment = payment_environment_for_studio($studioId);
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $store = new PdoPaymentDepartmentStore($pdo);
                $paymentContext = payment_department_initialize_legacy_context($store, $user, $environment, $now);
                $preference = $paymentContext['preference'];
                $choiceMadeBefore = (bool) studio_setting($studioId, payment_provider_choice_setting_key(), false);
                $providerChanged = !$choiceMadeBefore || (string) $preference['selected_provider'] !== $providerKey;
                if ($providerChanged) {
                    $preference = payment_department_select_provider(
                        $store,
                        $studioId,
                        $userId,
                        $providerKey,
                        $environment,
                        new DateTimeImmutable($now, new DateTimeZone('UTC'))
                    );
                }
                if ((string) ($preference['currency_code'] ?? '') !== $sellingCurrency) {
                    $expectedVersion = (int) $preference['row_version'];
                    $preference['currency_code'] = $sellingCurrency;
                    $preference['row_version'] = $expectedVersion + 1;
                    $preference['updated_at'] = $now;
                    $store->savePreference($preference, $expectedVersion);
                }
                if (!$providerChanged && !$selectionOnly) {
                    if(isset($_POST['payments_enabled']) && empty($preference['checkout_enabled']) && !$sellingComplete){
                        throw new InvalidArgumentException('Fill in the boxes marked Required under Settings, Selling. Then you can turn on the Buy button.');
                    }
                    if(isset($_POST['payments_enabled']) && empty($preference['checkout_enabled'])){
                        $confirmConnection=$store->loadConnections($studioId,$environment)[$providerKey]??[];
                        if(!payment_account_confirmation_matches($preference,$confirmConnection,(string)($_POST['confirmed_payment_account']??'')))throw new InvalidArgumentException('Confirm the payment account shown before turning on checkout.');
                    }
                    $taxReadiness = studio_tax_readiness($pdo, $studioId, new DateTimeImmutable($now, new DateTimeZone('UTC')));
                    $preference = payment_department_set_checkout(
                        $store,
                        $studioId,
                        $userId,
                        $environment,
                        isset($_POST['payments_enabled']),
                        new DateTimeImmutable($now, new DateTimeZone('UTC')),
                        $taxReadiness
                    );
                    // Checkout is on again: the paused notice goes away (issue #736).
                    if (!empty($preference['checkout_enabled'])) checkout_pause_clear($pdo, $studioId, new DateTimeImmutable($now, new DateTimeZone('UTC')));
                }
                $connections = $store->loadConnections($studioId, $environment);
                $selectedConnection = is_array($connections[$providerKey] ?? null) ? $connections[$providerKey] : null;
                $projection = payment_project_legacy_settings($preference, $selectedConnection);
                foreach ($projection as $key => $value) {
                    save_studio_setting($pdo, $studioId, $key, $value);
                }
                save_studio_setting($pdo, $studioId, 'payment_preference_answered', true);
                save_studio_setting($pdo, $studioId, payment_provider_choice_setting_key(), true);
                if(!$selectionOnly)save_studio_setting($pdo, $studioId, 'checkout_label', trim((string) ($_POST['checkout_label'] ?? 'Acquire')));
                save_studio_setting($pdo, $studioId, 'selling_currency', $sellingCurrency);
                $pdo->commit();
            } catch (Throwable $paymentSaveFault) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $paymentSaveFault;
            }
            $connected = (bool) ($projection['payment_connected'] ?? false);
            flash('success', $providerKey === 'no_checkout'
                ? 'No Cards is selected. Collectors can inquire about your work.'
                : ($connected ? $provider . ' is selected. Your payment preferences were saved.' : $provider . ' is selected. Next, connect your own account below.'));
            // A card company needs Settings, Selling. Open it right away; it can be closed.
            if (($selectionOnly || $providerChanged) && $providerKey !== 'no_checkout' && !$sellingComplete) {
                redirect(url('getting-paid', ['settings' => 1, 'section' => 'selling']));
            }
        } elseif ($module === 'lookbooks') {
            if ($action === 'create') {
                $name = trim((string) ($_POST['name'] ?? ''));
                if ($name === '') throw new InvalidArgumentException('Name the lookbook.');
                db()->prepare('INSERT INTO lookbooks (studio_id,name,introduction,public_token,status,show_price,show_size,show_medium,orientation,contact_name,contact_email,contact_phone,closing_line,created_at,updated_at) VALUES (:studio_id,:name,:intro,:token,:status,1,1,1,\'landscape\',:contact_name,:contact_email,:contact_phone,:closing,:created_at,:updated_at)')->execute([
                    'studio_id'=>$studioId,'name'=>$name,'intro'=>nullable_text($_POST['introduction']??null),'token'=>studio_token(),'status'=>'draft',
                    'contact_name'=>nullable_text($_POST['contact_name']??null)??nullable_text($user['studio_name']??null),'contact_email'=>nullable_text($_POST['contact_email']??null)??nullable_text($user['email']??null),'contact_phone'=>nullable_text($_POST['contact_phone']??null),'closing'=>nullable_text($_POST['closing_line']??null)??'Happy to arrange a studio visit.','created_at'=>$now,'updated_at'=>$now,
                ]);
                // Open the new lookbook on its Works tab, where the next step is choosing works.
                $_POST['lookbook_id'] = (int) db()->lastInsertId();
                flash('success', 'The lookbook was created.');
            } else {
                $lookbookId = (int) ($_POST['lookbook_id'] ?? 0);
                $book = db()->prepare('SELECT * FROM lookbooks WHERE id=:id AND studio_id=:studio_id');
                $book->execute(['id'=>$lookbookId,'studio_id'=>$studioId]);
                $existingBook=$book->fetch();
                if (!$existingBook) throw new InvalidArgumentException('That lookbook was not found.');
                if ($action === 'cover') {
                    $kind = in_array($_POST['cover_footer_kind'] ?? '', ['logo', 'text', 'none'], true) ? (string) $_POST['cover_footer_kind'] : 'text';
                    $orientation = in_array($_POST['orientation'] ?? '', ['portrait', 'landscape'], true) ? (string) $_POST['orientation'] : 'portrait';
                    $logoPath = null;
                    $existing = db()->prepare('SELECT cover_logo_path FROM lookbooks WHERE id=:id AND studio_id=:studio_id');
                    $existing->execute(['id' => $lookbookId, 'studio_id' => $studioId]);
                    $logoPath = $existing->fetchColumn() ?: null;
                    if (isset($_FILES['cover_logo']) && (int) ($_FILES['cover_logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                        $upload = normalize_upload($_FILES['cover_logo']);
                        $stored = store_artwork_image($studioId, 0, $upload);
                        $logoPath = $stored['path'];
                    }
                    if (isset($_POST['remove_logo'])) $logoPath = null;
                    $bookName = trim((string) ($_POST['name'] ?? ''));
                    if ($bookName === '') throw new InvalidArgumentException('The lookbook needs a name.');
                    db()->prepare('UPDATE lookbooks SET name=:name,orientation=:orientation,cover_enabled=:enabled,cover_names=:names,cover_footer_kind=:kind,cover_footer_text=:text,cover_logo_path=:logo,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                        'name' => $bookName,
                        'orientation' => $orientation,
                        'enabled' => isset($_POST['cover_enabled']) ? 1 : 0,
                        'names' => nullable_text($_POST['cover_names'] ?? null),
                        'kind' => $kind,
                        'text' => nullable_text($_POST['cover_footer_text'] ?? null),
                        'logo' => $logoPath,
                        'updated_at' => $now,
                        'id' => $lookbookId,
                        'studio_id' => $studioId,
                    ]);
                    flash('success', 'The lookbook settings were saved.');
                } elseif ($action === 'send') {
                    // Send it, Send (issue #710): from the studio, kept in the person's conversation in Messages.
                    if ((string) $existingBook['status'] !== 'published') throw new InvalidArgumentException(t('lookbooks.send.not_live', 'Turn the link on and save before sending this lookbook.'));
                    lookbook_require_collector_works($studioId, $lookbookId);
                    $sent = lookbook_send_email($studioId, $existingBook, (string) ($_POST['lb_to'] ?? ''), (string) ($_POST['lb_subject'] ?? ''), (string) ($_POST['lb_message'] ?? ''), (string) ($_POST['send_key'] ?? ''));
                    audit_event('lookbook.sent', $userId, $studioId, ['lookbook_id' => $lookbookId, 'inquiry_id' => $sent['inquiry_id']]);
                    flash(in_array($sent['status'], ['sent', 'duplicate'], true) ? 'success' : 'error', lookbook_send_flash($sent['status'], $sent['name']));
                } elseif ($action === 'delete') {
                    db()->prepare('DELETE FROM lookbooks WHERE id=:id AND studio_id=:studio_id')->execute(['id' => $lookbookId, 'studio_id' => $studioId]);
                    flash('success', 'The lookbook was deleted. The works themselves are untouched.');
                    redirect(url('lookbooks'));
                } elseif ($action === 'add-items') {
                    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['artwork_ids'] ?? [])))));
                    if ($ids === []) throw new InvalidArgumentException('Choose at least one work.');
                    $order = (int) db()->query('SELECT COALESCE(MAX(sort_order),-1)+1 FROM lookbook_items WHERE lookbook_id=' . $lookbookId)->fetchColumn();
                    $insert = db()->prepare('INSERT IGNORE INTO lookbook_items (lookbook_id,artwork_id,sort_order,created_at) VALUES (:lookbook_id,:artwork_id,:sort_order,:created_at)');
                    $added = 0;
                    foreach ($ids as $artworkId) {
                        if (!get_artwork($studioId, $artworkId)) continue;
                        $insert->execute(['lookbook_id' => $lookbookId, 'artwork_id' => $artworkId, 'sort_order' => $order++, 'created_at' => $now]);
                        $added++;
                    }
                    flash('success', $added === 1 ? 'One work was added to the lookbook.' : $added . ' works were added to the lookbook.');
                } elseif ($action === 'add-item') {
                    $artworkId = (int) ($_POST['artwork_id'] ?? 0);
                    if (!get_artwork($studioId, $artworkId)) throw new InvalidArgumentException('Choose an artwork.');
                    $order = (int) db()->query('SELECT COALESCE(MAX(sort_order),-1)+1 FROM lookbook_items WHERE lookbook_id=' . $lookbookId)->fetchColumn();
                    db()->prepare('INSERT IGNORE INTO lookbook_items (lookbook_id,artwork_id,sort_order,created_at) VALUES (:lookbook_id,:artwork_id,:sort_order,:created_at)')->execute(['lookbook_id'=>$lookbookId,'artwork_id'=>$artworkId,'sort_order'=>$order,'created_at'=>$now]);
                    flash('success', 'The artwork was added to the lookbook.');
                } elseif ($action === 'reorder') {
                    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_POST['item_order'] ?? ''))))));
                    if ($ids === []) throw new InvalidArgumentException('The new order did not arrive.');
                    $move = db()->prepare('UPDATE lookbook_items SET sort_order=:sort_order WHERE lookbook_id=:lookbook_id AND artwork_id=:artwork_id');
                    $position = 0;
                    foreach ($ids as $artworkId) $move->execute(['sort_order' => $position++, 'lookbook_id' => $lookbookId, 'artwork_id' => $artworkId]);
                    db()->prepare('UPDATE lookbooks SET updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute(['updated_at' => $now, 'id' => $lookbookId, 'studio_id' => $studioId]);
                    flash('success', 'The order was saved.');
                } elseif ($action === 'remove-item') {
                    db()->prepare('DELETE FROM lookbook_items WHERE lookbook_id=:lookbook_id AND artwork_id=:artwork_id')->execute(['lookbook_id'=>$lookbookId,'artwork_id'=>(int)($_POST['artwork_id']??0)]);
                    flash('success', 'The artwork was removed from the lookbook.');
                } else {
                    $status = isset($_POST['published']) ? 'published' : 'draft';
                    if ($status === 'published' && ($existingBook['status']!=='published' || ($_POST['return_tab']??'')==='share')) lookbook_require_collector_works($studioId, $lookbookId);
                    db()->prepare('UPDATE lookbooks SET name=:name,introduction=:intro,status=:status,show_price=:price,show_size=:size,show_medium=:medium,show_description=:description,body_style=:body_style,contact_name=:contact_name,contact_email=:contact_email,contact_phone=:contact_phone,closing_line=:closing,published_at=:published_at,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                        'name'=>trim((string)($_POST['name']??''))?:'Untitled lookbook','intro'=>nullable_text($_POST['introduction']??null),'status'=>$status,
                        'price'=>isset($_POST['show_price'])?1:0,'size'=>isset($_POST['show_size'])?1:0,'medium'=>isset($_POST['show_medium'])?1:0,'description'=>isset($_POST['show_description'])?1:0,
                        'body_style'=>in_array($_POST['body_style']??'',['serif','plain'],true)?$_POST['body_style']:'serif',
                        'contact_name'=>nullable_text($_POST['contact_name']??null),'contact_email'=>nullable_text($_POST['contact_email']??null),'contact_phone'=>nullable_text($_POST['contact_phone']??null),'closing'=>nullable_text($_POST['closing_line']??null),
                        'published_at'=>$status==='published'?($now):null,'updated_at'=>$now,'id'=>$lookbookId,'studio_id'=>$studioId,
                    ]);
                    if (($_GET['tab'] ?? '') === 'share' && ($_POST['return_tab'] ?? '') === 'share') {
                        $_SESSION['lookbook_share_saved'] = ['id'=>$lookbookId, 'status'=>$status];
                    } else {
                        flash('success', 'The lookbook details and sharing state were saved.');
                    }
                }
            }
        } elseif ($module === 'storefront') {
            save_studio_setting(db(), $studioId, 'gallery_paused', isset($_POST['gallery_paused']) && !isset($_POST['gallery_paused_off']));
            save_studio_setting(db(), $studioId, 'gallery_pause_message', trim((string) ($_POST['gallery_pause_message'] ?? '')));
            save_studio_setting(db(), $studioId, 'gallery_back_on', module_date($_POST['gallery_back_on'] ?? null));
            save_studio_setting(db(), $studioId, 'gallery_heading', trim((string) ($_POST['gallery_heading'] ?? 'Available works')));
            flash('success', 'The public gallery state was saved.');
        }
        if ($module === 'lookbooks' && $action === 'save' && ($_GET['tab'] ?? '') === 'share') {
            redirect(url('lookbooks', ['id'=>$lookbookId, 'tab'=>'share']));
        }
        redirect(module_return_url($module));
    } catch (Throwable $exception) {
        if ($saleTransaction && db()->inTransaction()) db()->rollBack();
        error_log('Studio module error: ' . $exception->getMessage());
        flash('error', $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'That change could not be saved.');
        redirect(module_return_url($module));
    }
}

/**
 * After saving, come back to where the artist was, not to the top of the
 * section. Removing one work from a lookbook should leave you in that lookbook.
 */
function module_return_url(string $module): string
{
    $artwork = (int) ($_POST['return_artwork'] ?? 0);
    if ($artwork > 0) return url('artwork', ['id' => $artwork]);
    $commission = (int) ($_POST['return_commission'] ?? 0);
    if ($commission > 0) return url('commission', ['id' => $commission]);
    $params = [];
    $id = (int) ($_POST['return_id'] ?? $_POST['lookbook_id'] ?? 0);
    if ($id > 0) $params['id'] = $id;
    $tab = (string) ($_POST['return_tab'] ?? '');
    if ($tab !== '') $params['tab'] = $tab;
    return url($module, $params);
}

function render_module_page(array $user, string $module): void
{
    match ($module) {
        'contacts' => render_contacts_page($user),
        'private-prices' => render_private_prices_page($user),
        'sales' => render_sales_page($user),
        'getting-paid' => render_getting_paid_page($user),
        'account' => render_account_page($user),
        'lookbooks' => render_lookbooks_page($user),
        'storefront' => render_storefront_page($user),
        default => render_not_found($user),
    };
}

function module_header(string $eyebrow, string $title, string $intro): void
{
    ?><div class="page-heading module-heading"><div><p class="eyebrow"><?= h($eyebrow) ?></p><h1><?= h($title) ?></h1><p><?= h($intro) ?></p></div></div><?php
}

function render_contacts_page(array $user): void
{
    $studioId=(int)$user['studio_id'];
    $contacts=studio_contacts($studioId);
    $artworkId=(int)($_GET['artwork_id']??0);
    $view=(string)($_GET['view']??'people');
    if(!in_array($view,['people','messages'],true))$view='people';

    $q=db()->prepare("SELECT COUNT(*) FROM gallery_inquiries WHERE studio_id=:studio_id AND status='new'");
    $q->execute(['studio_id'=>$studioId]);
    $unread=(int)$q->fetchColumn();

    render_app_start($user,$view==='messages'?'Messages':'People',$view==='messages'?'messages':'contacts',true,'people-page');
    ?>
    <div class="dash-head people-head">
      <div>
        <h1><?=$view==='messages'?'Messages':'People'?><?=help_mark($view==='messages'?'Every inquiry sent through your public gallery is kept here. Opening a new message marks it read; marking it handled removes it from Today.':'Every collector and contact you have added by hand, plus anyone who has bought from you or asked about a work. Museum.Studio never shares this list, and it never appears on your website.')?></h1>
        <p><?=$view==='messages'?'Inquiries from your public gallery, connected to the person and artwork.':'Everyone who has bought from you or asked about your work. Only you see this.'?></p>
      </div>
    </div>
    <nav class="people-tabs" aria-label="People sections">
      <a class="<?=$view==='people'?'is-active':''?>" href="<?=h(url('contacts'))?>">People</a>
      <a class="<?=$view==='messages'?'is-active':''?>" href="<?=h(url('contacts',['view'=>'messages']))?>">Messages<?php if($unread>0): ?><span><?=$unread?></span><?php endif ?></a>
    </nav>
    <?php
    if($view==='messages'){
        $messageBase="SELECT gi.*,a.title artwork_title,wv.public_token wall_view_token,wv.room_image_path wall_view_room_image,wv.created_at wall_view_created_at FROM gallery_inquiries gi LEFT JOIN artworks a ON a.id=gi.artwork_id AND a.studio_id=gi.studio_id AND a.deleted_at IS NULL LEFT JOIN artwork_wall_views wv ON wv.id=gi.wall_view_id AND wv.studio_id=gi.studio_id WHERE gi.studio_id=:studio_id";
        $messageSearch=mb_substr(trim((string)($_GET['q']??'')),0,120);$messageFilter='';$messageParams=['studio_id'=>$studioId];
        if($messageSearch!==''){$like='%'.addcslashes($messageSearch,'%_\\').'%';$messageFilter=' AND (gi.name LIKE :q1 OR gi.email LIKE :q2 OR gi.message LIKE :q3 OR a.title LIKE :q4)';$messageParams+=['q1'=>$like,'q2'=>$like,'q3'=>$like,'q4'=>$like];}
        $messageTotalQuery=db()->prepare('SELECT COUNT(*) FROM gallery_inquiries gi LEFT JOIN artworks a ON a.id=gi.artwork_id AND a.studio_id=gi.studio_id AND a.deleted_at IS NULL WHERE gi.studio_id=:studio_id'.$messageFilter);
        $messageTotalQuery->execute($messageParams);$messageTotal=(int)$messageTotalQuery->fetchColumn();
        $messagePages=max(1,(int)ceil($messageTotal/25));$messagePage=min(max(1,(int)($_GET['p']??1)),$messagePages);
        $q=db()->prepare($messageBase.$messageFilter." ORDER BY CASE gi.status WHEN 'new' THEN 0 WHEN 'read' THEN 1 ELSE 2 END,gi.created_at DESC LIMIT 25 OFFSET ".(($messagePage-1)*25));
        $q->execute($messageParams);
        $messages=$q->fetchAll();
        $artistName=(string)studio_setting($studioId,'public_artist_name',$user['display_name']);
        foreach($messages as &$sampleMessage)if(signup_is_seed_record($studioId,'gallery_inquiries',(int)$sampleMessage['id']))$sampleMessage['message']=signup_personalize((string)$sampleMessage['message'],$artistName);
        unset($sampleMessage);
        $selectedId=max(0,(int)($_GET['message_id']??0));
        $selected=null;
        if($selectedId>0)foreach($messages as $message)if((int)$message['id']===$selectedId){$selected=$message;break;}
        if($selectedId>0&&$selected===null){$one=db()->prepare($messageBase.' AND gi.id=:id');$one->execute(['studio_id'=>$studioId,'id'=>$selectedId]);$selected=$one->fetch()?:null;}
        $latestLines=message_latest_lines($studioId,array_column($messages,'id'));$setupNotes=array_values(array_filter([message_sending_note(),message_replies_note()]));
        ?>
        <?php if($setupNotes): ?><div class="msg-setup" role="status"><?php foreach($setupNotes as $setupNote): ?><p><?=h($setupNote)?></p><?php endforeach ?></div><?php endif ?>
        <div class="inquiry-layout">
          <section class="dash-card inquiry-list" aria-label="Gallery inquiries">
            <div class="inquiry-list-head">
              <strong>Inbox</strong>
              <span><?=$unread?> new</span>
            </div>
            <form class="list-finder list-finder--compact" method="get" action="./" role="search"><input type="hidden" name="page" value="contacts"><input type="hidden" name="view" value="messages"><input type="search" name="q" value="<?=h($messageSearch)?>" placeholder="Find by name, email, work or words" aria-label="Find a message"><?php if($messageSearch!==''):?><a class="list-finder-clear" href="<?=h(url('contacts',['view'=>'messages']))?>">Show all</a><?php endif?></form>
            <?php if(!$messages&&$messageSearch!==''): ?>
            <div class="inquiry-empty"><strong>No message matches “<?=h($messageSearch)?>”</strong><p>Try a shorter word, or show all messages.</p></div>
            <?php elseif(!$messages): ?>
            <div class="inquiry-empty">
              <span class="inquiry-empty-icon"><?=icon('mail')?></span>
              <strong>No messages yet</strong>
              <p>When someone writes through your public gallery, the message appears here and the sender is added to People as Interested.</p>
            </div>
            <?php endif ?>
            <?php foreach($messages as $message): $newest=$latestLines[(int)$message['id']]??null;$newestIsInquiry=!$newest||$newest['kind']==='inquiry'; ?>
            <form class="inquiry-row<?=$selectedId===(int)$message['id']?' is-active':''?><?=$message['status']==='new'?' is-new':''?>" method="post" action="<?=h(url('contacts'))?>">
              <?=csrf_field()?>
              <input type="hidden" name="module_action" value="inquiry-open">
              <input type="hidden" name="inquiry_id" value="<?=(int)$message['id']?>">
              <button type="submit">
                <span class="inquiry-row-top"><strong><?=h($message['name'])?></strong><time><?=h(studio_format_date('M j',(string)($newestIsInquiry?$message['created_at']:$newest['created_at']),(int)$user['studio_id']))?></time></span>
                <span class="inquiry-row-subject"><?=h($message['artwork_title']?:(trim((string)$message['message'])===''?t('messages.row.you_wrote','You wrote first'):'General gallery inquiry'))?></span>
                <span class="inquiry-row-preview"><?=h(message_preview_text($newestIsInquiry?['sender'=>'collector','body'=>(string)$message['message']]:$newest,(string)$message['name']))?></span>
                <span class="inquiry-row-state"><?php if($message['status']==='new'): ?><i></i>New<?php elseif($message['status']==='handled'): ?>Handled<?php else: ?>Read<?php endif ?></span>
              </button>
            </form>
            <?php endforeach ?>
            <?=list_pager('contacts',['view'=>'messages']+($messageSearch!==''?['q'=>$messageSearch]:[]),$messagePage,$messagePages)?>
          </section>

          <section class="dash-card inquiry-detail" aria-live="polite">
            <?php if(!$messages): ?>
              <div class="inquiry-detail-empty">Your first gallery inquiry will open here.</div>
            <?php elseif(!$selected): ?>
              <div class="inquiry-detail-empty">
                <span class="inquiry-empty-icon"><?=icon('mail')?></span>
                <strong>Choose a message</strong>
                <p>Open an inquiry to read it and see the connected person and artwork.</p>
              </div>
            <?php else: ?>
              <?php $convThread=message_thread_for_inquiry((int)$user['studio_id'],(int)$selected['id']);$convLines=$convThread?message_thread_messages((int)$user['studio_id'],(int)$convThread['id']):[]; ?>
              <div class="inquiry-detail-head">
                <div>
                  <span class="inquiry-detail-kicker"><?=h(message_conversation_stage((int)$user['studio_id'],$selected,$convLines))?></span>
                  <h2><?=h($selected['name'])?></h2>
                  <a href="mailto:<?=h(rawurlencode((string)$selected['email']))?>"><?=h($selected['email'])?></a>
                </div>
                <time><?=h(studio_format_date('M j, Y \a\t g:i a',(string)$selected['created_at'],(int)$user['studio_id']))?></time>
              </div>
              <?php if(!empty($selected['artwork_title'])): ?>
              <div class="inquiry-about"><span>About</span><strong><?=h($selected['artwork_title'])?></strong></div>
              <?php endif ?>
              <?php if(trim((string)$selected['message'])!==''): ?><div class="inquiry-message"><?=nl2br(h((string)$selected['message']))?></div><?php endif ?>
              <?php if(!empty($selected['wall_view_token'])): ?>
              <a class="inquiry-wall-view" href="<?=h(wall_view_token_link((string)$selected['wall_view_token']))?>" target="_blank" rel="noreferrer"><img src="<?=h(media_wall_view_url($selected))?>" alt="Collector room"><span><strong>Collector wall view</strong><small>Open the saved, accurately scaled room view</small></span></a>
              <?php endif ?>
              <section class="msg-conversation" id="conversation" aria-label="<?=h(t('messages.conversation','Conversation'))?>">
                <h3><?=h(t('messages.conversation','Conversation'))?></h3>
                <?=message_thread_html(array_values(array_filter($convLines,static fn(array $l):bool=>!($l['kind']==='inquiry'))),(int)$user['studio_id'])?>
                <form class="msg-reply" method="post" enctype="multipart/form-data" action="<?=h(url('contacts'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="inquiry-reply"><input type="hidden" name="inquiry_id" value="<?=(int)$selected['id']?>">
                  <label><?=h(t('messages.reply.label','Your reply'))?><textarea name="message" rows="5" maxlength="5000" required placeholder="<?=h(t('messages.reply.placeholder','Write back to {name}',['name'=>(string)$selected['name']]))?>"></textarea></label>
                  <?=reply_format_toolbar()?>
                  <p class="msg-note<?=message_sending_connected()?'':' msg-note--warn'?>"><?=h(message_reply_how((string)$selected['email']))?></p>
                  <?=reply_photos_picker((int)$user['studio_id'],!empty($selected['artwork_id'])?(int)$selected['artwork_id']:null)?>
                  <div class="msg-reply-actions"><?=reply_photos_button()?><div class="msg-reply-send"><?=reply_format_toggle()?><button class="people-save" type="submit"><?=h(t('messages.reply.send','Reply in email'))?></button></div></div>
                </form>
              </section>
              <div class="inquiry-actions">
                <?php if($selected['status']!=='handled'): ?>
                <form method="post" action="<?=h(url('contacts'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="inquiry-handled"><input type="hidden" name="inquiry_id" value="<?=(int)$selected['id']?>"><button class="quotes-act" type="submit">Mark handled</button></form>
                <?php else: ?>
                <form method="post" action="<?=h(url('contacts'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="inquiry-unread"><input type="hidden" name="inquiry_id" value="<?=(int)$selected['id']?>"><button class="quotes-act" type="submit">Mark new</button></form>
                <?php endif ?>
              </div>
              <div class="inquiry-links">
                <?php if(!empty($selected['contact_id'])): ?><a href="<?=h(url('contacts',['id'=>(int)$selected['contact_id']]))?>"><?=icon('users')?>View person</a><?php endif ?>
                <?php if(!empty($selected['artwork_id'])): ?><a href="<?=h(url('artwork',['id'=>(int)$selected['artwork_id']]))?>"><?=icon('image')?>View artwork</a><?php endif ?>
              </div>
            <?php endif ?>
          </section>
        </div>
        <?php
        render_app_end();
        return;
    }

    // Clicking a name linked to ?id=N opens that person for editing.
    $editId=(int)($_GET['id']??0);$edit=null;
    if($editId>0){$one=db()->prepare('SELECT * FROM contacts WHERE id=:id AND studio_id=:studio_id');$one->execute(['id'=>$editId,'studio_id'=>$studioId]);$edit=$one->fetch()?:null;}
    $peopleSearch=mb_substr(trim((string)($_GET['q']??'')),0,120);$peopleFilter='';$peopleParams=['studio_id'=>$studioId];
    if($peopleSearch!==''){$like='%'.addcslashes($peopleSearch,'%_\\').'%';$peopleFilter=' AND (name LIKE :q1 OR email LIKE :q2 OR phone LIKE :q3 OR city LIKE :q4)';$peopleParams+=['q1'=>$like,'q2'=>$like,'q3'=>$like,'q4'=>$like];}
    $peopleTotalQuery=db()->prepare('SELECT COUNT(*) FROM contacts WHERE studio_id=:studio_id'.$peopleFilter);$peopleTotalQuery->execute($peopleParams);$peopleTotal=(int)$peopleTotalQuery->fetchColumn();
    $peoplePages=max(1,(int)ceil($peopleTotal/25));$peoplePage=min(max(1,(int)($_GET['p']??1)),$peoplePages);
    $peopleQuery=db()->prepare('SELECT * FROM contacts WHERE studio_id=:studio_id'.$peopleFilter.' ORDER BY name,id LIMIT 25 OFFSET '.(($peoplePage-1)*25));$peopleQuery->execute($peopleParams);$contacts=$peopleQuery->fetchAll();
    $buyerIds=studio_contact_buyer_ids($studioId,array_merge(array_column($contacts,'id'),$edit?[(int)$edit['id']]:[]));
    if($edit)$edit['contact_type']=studio_contact_type($edit,$buyerIds);
    $cv=static fn(string $k,string $fallback=''):string=>$edit?(string)($edit[$k]??''):$fallback;
    $types=['interested'=>'Interested','collector'=>'Collector','rental_client'=>'Rental client','gallery'=>'Gallery','press'=>'Press','other'=>'Other'];
    ?>
    <div class="people-layout">
      <form class="dash-card people-form" method="post" action="<?=h(url('contacts'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save"><input type="hidden" name="artwork_id" value="<?=$artworkId?>"><?php if($edit): ?><input type="hidden" name="contact_id" value="<?=(int)$edit['id']?>"><?php endif ?>
        <div class="dash-card-title"><?=$edit?'Edit '.h((string)$edit['name']):'Add someone'?></div>
        <div class="dash-card-sub"><?=$edit?'Change anything and save. <a href="'.h(url('contacts')).'">Add someone new instead</a>.':'A name is enough to start. Fill in the rest whenever you like.'?></div>
        <div class="set-grid2">
          <label class="set-span2">Name<input name="name" value="<?=h($cv('name'))?>" required></label>
          <label class="set-span2">Email<input type="email" name="email" value="<?=h($cv('email'))?>"></label>
          <label class="set-span2">Phone <?=field_help('Choose the country code first, then enter the rest of the number. Museum.Studio stores one complete number so links and exports do not lose the country code.','How should I enter the phone number?')?><span class="people-phone"><select name="phone_country" aria-label="Country code"><?php foreach(['+1'=>'US +1','+44'=>'UK +44','+45'=>'DK +45','+49'=>'DE +49','+61'=>'AU +61'] as $code=>$lbl):?><option value="<?=h($code)?>"<?=$code==='+1'?' selected':''?>><?=h($lbl)?></option><?php endforeach?></select><input name="phone" inputmode="tel" data-phone value="<?=h($cv('phone'))?>" placeholder="212-555-0100"></span></label>
          <label class="set-span2">Address<input name="address_line1" value="<?=h($cv('address_line1'))?>"></label>
          <label class="set-span2">Address line 2<input name="address_line2" value="<?=h($cv('address_line2'))?>" placeholder="Apartment, suite, unit"></label>
          <label>City<input name="city" value="<?=h($cv('city'))?>"></label>
          <label>State or region<input name="region" value="<?=h($cv('region'))?>"></label>
          <label>Postcode<input name="postal_code" value="<?=h($cv('postal_code'))?>"></label>
          <label>Country<input name="country_code" value="<?=h($cv('country_code','US'))?>" maxlength="2"></label>
          <label class="set-span2">Remind me to follow up on <?=field_help('On this date the person appears in Today. The date does not send them anything and it does not contact them automatically.','What happens on this date?')?><input type="date" name="follow_up_on" value="<?=h($cv('follow_up_on'))?>"></label>
          <label>Who are they? <?=field_help('Use the relationship that best describes them now. Collector means they have bought from you. Interested is for someone who has asked or may buy. You can change this later.','Which kind of person should I choose?')?><select name="contact_type"><?php foreach($types as $k=>$lbl):?><option value="<?=h($k)?>"<?=$cv('contact_type')===$k?' selected':''?>><?=h($lbl)?></option><?php endforeach?></select></label>
          <label>Best way to reach them <?=field_help('Your own reminder of the method this person prefers. Museum.Studio does not contact them automatically.','What does this change?')?><select name="preferred_contact"><option value="email"<?=$cv('preferred_contact')==='email'?' selected':''?>>Email</option><option value="phone"<?=$cv('preferred_contact')==='phone'?' selected':''?>>Phone</option></select></label>
        </div>
        <div class="people-permission">
          <div class="people-permission-title">Permission</div>
          <label class="people-check"><input type="checkbox" name="personal_updates"<?=$cv('personal_updates')==='1'?' checked':''?>><span>They are happy to hear from me personally about new work <?=field_help('Use this only when the person has told you that personal messages from you are welcome. It is separate from mailing-list permission.','What permission does this record?')?></span></label>
          <label class="people-check"><input type="checkbox" name="newsletter_consent"<?=$cv('newsletter_consent')==='1'?' checked':''?>><span>They signed up for my newsletter <?=field_help('Use this only when the person explicitly joined your mailing list. A purchase or a private conversation does not automatically give newsletter permission.','When should this be switched on?')?></span></label>
          <p>These are two different things on purpose. Someone can want a personal note from you without wanting a mailing list.</p>
        </div>
        <label class="people-source">How did they find you? <?=field_help('Use one clear source, for example Instagram, your website, a studio visit, an art fair or a referral. Sales statistics group this wording, so use the same name for the same source.','How is this used?')?><input name="source_text" value="<?=h($cv('source_text'))?>" placeholder="Instagram, your site, a studio visit, a friend"><small>Used for the Found you through figure in your statistics.</small></label>
        <label class="people-notes">Notes <?=field_help('Private studio memory only. Good notes include what they liked, where you met, delivery details or what to mention when you follow up. Nothing here appears on your website.','Who can see these notes?')?><textarea name="notes" rows="3" placeholder="What they liked, where you met, anything worth remembering."><?=h($cv('notes'))?></textarea></label>
        <div class="people-form-actions">
          <button class="people-save" type="submit">Save this person</button>
          <?php if($edit): ?><button class="set-btn set-btn--danger" type="submit" form="people-delete">Remove this person</button><?php endif ?>
        </div>
      </form>
      <?php if($edit): ?>
      <section class="dash-card"><h2>Purchases and offers</h2>
      <?php foreach(['sales'=>'Purchases','private_prices'=>'Private offers'] as $table=>$label):
        $historyQuery=db()->prepare('SELECT r.*,a.title artwork_title FROM '.$table.' r JOIN artworks a ON a.id=r.artwork_id AND a.studio_id=r.studio_id WHERE r.studio_id=? AND r.contact_id=? ORDER BY r.created_at DESC,r.id DESC');
        $historyQuery->execute([$studioId,(int)$edit['id']]);$personRecords=$historyQuery->fetchAll(); ?>
        <h3><?=h($label)?></h3><?php if(!$personRecords):?><p>No <?=h(strtolower($label))?> recorded.</p><?php endif?>
        <?php foreach($personRecords as $personRecord):?><p><a href="<?=h(url($table==='sales'?'sales':'private-prices',['artwork_id'=>(int)$personRecord['artwork_id']]))?>"><?=h($personRecord['artwork_title'])?></a> · <?=h(format_money((int)($personRecord['artwork_minor']??$personRecord['price_minor']),$personRecord['currency_code']))?> · <?=h(ucfirst($personRecord['status']))?></p><?php endforeach?>
      <?php endforeach?></section>
      <?php $personThreads=message_person_threads($studioId,(int)$edit['id']); ?>
      <section class="dash-card msg-person" id="messages"><h2><?=h(t('messages.person.title','Messages'))?></h2>
        <?php if(!$personThreads): ?><p><?=h(t('messages.person.none','No messages with {name} yet. When they write, or you email them from Studio, it is kept here.',['name'=>(string)$edit['name']]))?></p><?php endif ?>
        <?php foreach($personThreads as $personThread): ?>
          <h3><?=h($personThread['artwork_title']?:t('messages.person.general','General'))?><?php if($personThread['inquiry_id']): ?> · <a href="<?=h(url('contacts',['view'=>'messages','message_id'=>(int)$personThread['inquiry_id']]))?>#conversation"><?=h(t('messages.person.open','Open in Messages and reply'))?></a><?php endif ?></h3>
          <?=message_thread_html($personThread['messages'],$studioId)?>
        <?php endforeach ?>
      </section>
      <form id="people-delete" data-delete-label="<?=h($edit['name'])?> from People" method="post" action="<?=h(url('contacts'))?>" hidden><?=csrf_field()?><input type="hidden" name="module_action" value="delete"><input type="hidden" name="contact_id" value="<?=(int)$edit['id']?>"></form>
      <?php endif ?>

      <div class="dash-card people-list">
        <form class="people-search" method="get" action="./" role="search">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="#9c968d" stroke-width="1.8" stroke-linecap="round"><path d="M21 21l-4.3-4.3M11 19a8 8 0 100-16 8 8 0 000 16z"/></svg>
          <input type="hidden" name="page" value="contacts">
          <input type="search" name="q" value="<?=h($peopleSearch)?>" placeholder="Search by name, email, phone or city" data-people-search>
          <span class="list-finder-count"><?=$peopleTotal===1?'1 person':h(number_format($peopleTotal)).' people'?></span>
        </form>
        <div class="people-row people-row--head"><span>Name</span><span>How to reach them</span><span>Who they are</span><span>Follow up on</span></div>
        <?php if(!$contacts&&$peopleSearch!==''): ?><div class="dash-empty people-empty">Nobody matches “<?=h($peopleSearch)?>”. <a href="<?=h(url('contacts'))?>">Show everyone</a></div><?php elseif(!$contacts): ?><div class="dash-empty people-empty">Nobody saved yet.</div><?php endif ?>
        <?php foreach($contacts as $c): ?>
        <div class="people-row" data-person data-person-search="<?=h(strtolower(($c['name']??'').' '.($c['email']??'').' '.($c['phone']??'')))?>">
          <a class="people-name" href="<?=h(url('contacts',['id'=>(int)$c['id']]))?>"><?=h($c['name'])?></a>
          <div class="people-reach"><?php if($c['email']): ?><a class="people-email" href="mailto:<?=h($c['email'])?>" title="<?=h($c['email'])?>"><?=h($c['email'])?></a><?php endif ?><div><?=h($c['phone']?:'')?></div></div>
          <span class="people-type"><?php $cType=studio_contact_type($c,$buyerIds); ?><?=h($types[$cType]??ucfirst($cType))?></span>
          <span class="people-follow"><?=h($c['follow_up_on']?studio_format_date('j M Y',(string)$c['follow_up_on'],(int)$user['studio_id']):'')?></span>
        </div>
        <?php endforeach ?>
        <?=list_pager('contacts',$peopleSearch!==''?['q'=>$peopleSearch]:[],$peoplePage,$peoplePages)?>
      </div>
    </div>
    <?php
    render_app_end();
}

function render_private_prices_page(array $user): void
{
    $offersNeedingSale = array_column(accepted_offers_needing_sale((int)$user['studio_id']), null, 'id');
    $studioId=(int)$user['studio_id'];$contacts=studio_contacts($studioId);$works=sale_artwork_choices($studioId, true);
    $selectedArtwork=(int)($_GET['artwork_id']??0);$currency=(string)$user['currency_code'];
    $offerSearch=mb_substr(trim((string)($_GET['q']??'')),0,120);$offerFilter='';$offerParams=['s'=>$studioId];
    if($offerSearch!==''){$like='%'.addcslashes($offerSearch,'%_\\').'%';$offerFilter=' AND (a.title LIKE :q1 OR a.inventory_id LIKE :q2 OR c.name LIKE :q3)';$offerParams+=['q1'=>$like,'q2'=>$like,'q3'=>$like];}
    $offerFrom=' FROM private_prices p JOIN artworks a ON a.id=p.artwork_id AND a.deleted_at IS NULL JOIN contacts c ON c.id=p.contact_id AND c.studio_id=p.studio_id WHERE p.studio_id=:s'.$offerFilter;
    $offerTotalQuery=db()->prepare('SELECT COUNT(*)'.$offerFrom);$offerTotalQuery->execute($offerParams);$offerTotal=(int)$offerTotalQuery->fetchColumn();
    $offerPages=max(1,(int)ceil($offerTotal/20));$offerPage=min(max(1,(int)($_GET['p']??1)),$offerPages);
    $q=db()->prepare('SELECT p.*,a.title,a.inventory_id,(SELECT i.storage_path FROM artwork_images i WHERE i.artwork_id=a.id AND i.sort_order=0 LIMIT 1) primary_image,c.name contact_name'.$offerFrom.' ORDER BY p.created_at DESC LIMIT 20 OFFSET '.(($offerPage-1)*20));
    $q->execute($offerParams);$offers=$q->fetchAll();
    $shareBase=studio_canonical_origin().rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/')),'/').'/';
    render_app_start($user,'Private prices','private-prices',true,'quotes-page');
    ?>
    <?php if($selectedArtwork&&($backWork=get_artwork($studioId,$selectedArtwork))): ?><a class="back-link" href="<?=h(url('artwork',['id'=>$selectedArtwork]))?>">← <?=h($backWork['title'])?></a><?php endif ?>
    <div class="dash-head people-head">
      <div>
        <h1>Private prices<?=help_mark('Useful when someone asks what you would take for a work, or you want to hold a number open for a studio visit or a show. It expires on the date you choose, and only the person you send it to ever sees it.')?></h1>
        <p class="quotes-intro">A price you offer one person, for one work, until one date. It never appears on your website, and sales tax is never part of it. Your payment system adds that at checkout if it applies.</p>
      </div>
    </div>

    <div class="quotes-layout">
      <fieldset class="studio-plan-fields">
      <form class="dash-card people-form" method="post" action="<?=h(url('private-prices'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save">
        <div class="dash-card-title">Offer a price</div>
        <div class="quotes-fields">
          <label>Who is it for? <?=field_help('Choose the one person allowed to use this offer. The private page is unlisted, but anyone with its link can open it, so send the link only to the intended person.','Who can use this offer?')?><select name="contact_id" required><option value="">Choose a person</option><?php foreach($contacts as $c):?><option value="<?=(int)$c['id']?>"><?=h($c['name'])?></option><?php endforeach?></select></label>
          <label>Which work? <?=field_help('The offer applies to one work only. It does not change that work\'s public asking price and it does not reserve the work until the offer is accepted or you record a hold.','Does this change the public price?')?><select name="artwork_id" required><option value="">Choose a work</option><?php foreach($works as $w):?><option value="<?=(int)$w['id']?>"<?=$selectedArtwork===(int)$w['id']?' selected':''?>><?=h($w['title'])?>, <?=h($w['inventory_id'])?>, <?=h(format_money((int)$w['price_minor'],(string)$w['currency_code']))?></option><?php endforeach?></select>
            <?php if($selectedArtwork): ?><small>Already filled in because you came here from that work.</small><?php endif ?>
          </label>
          <div class="quotes-price-row">
            <label>How are you pricing it? <?=field_help('Exact price uses the amount you type. Usual list price uses the artwork\'s current asking price. Percentage off calculates from that asking price.','How are these choices different?')?><select name="pricing_mode"><option value="exact">An exact price I choose</option><option value="list">My usual list price</option><option value="percent">A percentage off</option></select></label>
            <label data-pricing-field="exact">Price <?=field_help('Enter this only when you chose An exact price I choose. Use the artwork amount before sales tax.','When is this field used?')?><input name="price_amount" inputmode="decimal" placeholder="1,850"></label>
            <label data-pricing-field="percent" hidden>Percent off <?=field_help('Enter the discount percentage only when you chose A percentage off. For example, 10 means ten percent below the current asking price.','How is this calculated?')?><input name="discount_percent" inputmode="decimal" placeholder="10"></label>
            <label>Shipping <?=field_help('Your agreed extra shipping charge. Leave blank to use the artwork’s shipping choice; included shipping adds nothing. If no price is set, the offer says shipping is to be agreed. Your private cost estimate is never used.','What shipping amount belongs here?')?><input name="shipping_amount" inputmode="decimal" placeholder="170"></label>
          </div>
          <label>Good until <?=field_help('At the end of this date the offer page shows that the price has run out. The artwork and its public price are unchanged. You can reopen the offer later.','What happens when the date passes?')?><input type="date" name="expires_on"><small>A deadline gently encourages a decision. Two to four weeks is normal.</small></label>
          <label>Note to yourself <?=field_help('Private context for you, such as why you offered this amount or what was discussed. The recipient never sees it.','Who can see this note?')?><textarea name="private_note" rows="3" placeholder="Not sent to them."></textarea></label>
        </div>
        <button class="people-save" type="submit">Save this offer</button>
      </form>

      <div class="dash-card people-list">
        <div class="quotes-list-head"><?=h(t('offers.list.head','Offers you have made and offers you received'))?></div>
        <?php if($offerTotal>0||$offerSearch!==''): ?><form class="list-finder list-finder--compact" method="get" action="./" role="search"><input type="hidden" name="page" value="private-prices"><input type="search" name="q" value="<?=h($offerSearch)?>" placeholder="Find by work, reference or person" aria-label="Find an offer"><?php if($offerSearch!==''):?><a class="list-finder-clear" href="<?=h(url('private-prices'))?>">Show all</a><?php endif?><span class="list-finder-count"><?=$offerTotal===1?'1 offer':h(number_format($offerTotal)).' offers'?></span></form><?php endif ?>
        <?php if($offers): ?><p class="quotes-list-note">Each offer has its own page you can send by email or text. It shows the work, the price and the date it runs out, and it lets them accept.</p><?php endif ?>
        <?php if(!$offers&&$offerSearch!==''): ?>
        <div class="quotes-empty"><div>No offer matches “<?=h($offerSearch)?>”.</div><p><a href="<?=h(url('private-prices'))?>">Show all offers</a></p></div>
        <?php elseif(!$offers): ?>
        <div class="quotes-empty">
          <div>You have not offered a private price yet.</div>
          <p>When you do, they appear here with the date they run out, so you always know what is still on the table.</p>
        </div>
        <?php else: ?>
        <div class="quotes-row quotes-row--head"><span>Work</span><span>Who it is for</span><span>Price</span><span>Good until</span><span>State</span></div>
        <?php foreach($offers as $o):
          $status=(string)$o['status'];
          $expired=$status==='active'&&$o['expires_on']&&$o['expires_on']<studio_today($studioId);
          $open=$status==='active'&&!$expired;
          $label=$expired?'Ran out':collector_offer_status_label($status);
          $fromCollector=(string)($o['origin']??'artist')==='collector';
          $quiet=$expired||in_array($status,['declined','withdrawn'],true);
        ?>
        <div class="quotes-row">
          <div class="quotes-work"><span><?=h($o['title'])?></span><span class="quotes-thumb"><?php if(!empty($o['primary_image'])): ?><img src="<?=h(public_versioned_image_url((string)$o['primary_image'],$o['updated_at']??''))?>" alt=""><?php else: ?><?=icon('image')?><?php endif ?></span><small><?=h($o['inventory_id'])?></small></div>
          <span class="quotes-person"><?=h($o['contact_name'])?></span>
          <span class="quotes-amount"><?=h(format_money((int)$o['price_minor'],(string)$o['currency_code']))?><?php if($fromCollector&&$status!=='offered'&&(int)($o['offered_minor']??0)>0&&(int)$o['offered_minor']!==(int)$o['price_minor']):?><small><?=h(t('offers.list.they_offered','They offered {amount}',['amount'=>format_money((int)$o['offered_minor'],(string)$o['currency_code'])]))?></small><?php endif?></span>
          <span class="quotes-until"><?=h($o['expires_on']?studio_format_date('j M Y',(string)$o['expires_on'],(int)$user['studio_id']):'No end date')?></span>
          <span class="quotes-state<?=$quiet?' is-expired':''?><?=$status==='accepted'?' is-taken':''?><?=$status==='offered'?' is-offered':''?>"><?=h($label)?><?php if($fromCollector):?><small><?=h(t('offers.list.from_them','Their offer'))?></small><?php endif?><?php if($status==='accepted'&&$o['accepted_at']): ?><small><?=h(studio_format_date('j M Y',(string)$o['accepted_at'],(int)$user['studio_id']))?></small><?php endif ?></span>
          <div class="quotes-actions">
          <span class="quotes-link">
            <?php $sheet=$shareBase.ltrim(url('public-price',['token'=>(string)$o['public_token']]),'./'); ?>
            <button class="quotes-act" type="button" data-copy-text="<?=h($sheet)?>">Copy the link</button>
            <a class="quotes-act quotes-act--quiet" target="_blank" rel="noopener" href="<?=h(url('public-price',['token'=>(string)$o['public_token'],'preview'=>1]))?>">See the sheet</a>
            <span class="quotes-seen"><?=$status==='accepted'?'Accepted':($o['viewed_at']?'Opened '.h(studio_format_date('j M',(string)$o['viewed_at'],(int)$user['studio_id'])):'Not opened yet')?></span>
          </span>
          <span class="quotes-do">
            <?php if(isset($offersNeedingSale[$o['id']])): ?><a class="quotes-act" href="<?=h(accepted_offer_sale_url($o))?>">Record the sale</a><?php endif ?>
            <?php if($status==='offered'): ?>
            <?php render_collector_offer_answer_forms($o); ?>
            <?php elseif($open): ?>
            <form method="post" action="<?=h(url('private-prices'))?>" data-destructive="accepted"><?=csrf_field()?><input type="hidden" name="module_action" value="accepted"><input type="hidden" name="private_price_id" value="<?=(int)$o['id']?>"><button class="quotes-act" type="submit">They took it</button></form>
            <form method="post" action="<?=h(url('private-prices'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="declined"><input type="hidden" name="private_price_id" value="<?=(int)$o['id']?>"><button class="quotes-act quotes-act--quiet" type="submit">They passed</button></form>
            <?php else: ?>
            <form method="post" action="<?=h(url('private-prices'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="reopen"><input type="hidden" name="private_price_id" value="<?=(int)$o['id']?>"><button class="quotes-act quotes-act--quiet" type="submit">Open it again</button></form>
            <form method="post" action="<?=h(url('private-prices'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="delete"><input type="hidden" name="private_price_id" value="<?=(int)$o['id']?>"><button class="quotes-act quotes-act--quiet" type="submit" data-delete-label="the offer for <?=h($o['title'])?> to <?=h($o['contact_name'])?>">Remove</button></form>
            <?php endif ?>
          </span>
          </div>
        </div>
        <?php endforeach ?>
        <?=list_pager('private-prices',$offerSearch!==''?['q'=>$offerSearch]:[],$offerPage,$offerPages)?>
        <?php endif ?>
      </div>
      </fieldset>
    </div>
    <?php
    render_app_end();
}

function help_mark(string $text): string
{
    ob_start();?><span class="helpmark"><button type="button" class="helpmark-q" tabindex="-1" aria-label="What is this?">?</button><span class="helpmark-pop" role="tooltip"><?=h($text)?></span></span><?php return (string)ob_get_clean();
}

function sale_tone(array $sale): array
{
    if((string)$sale['status']==='refunded')return ['key'=>'refunded','label'=>'Money returned','bg'=>'#fdf6e7','bc'=>'#ecd9a8','fg'=>'#8a6a12','title'=>'#1a1a19','amount'=>'#8a6a12'];
    if((string)$sale['status']==='cancelled')return ['key'=>'cancelled','label'=>t('sales.state.canceled', 'Canceled'),'bg'=>'#f4f2ef','bc'=>'#e2ded8','fg'=>'#8b857c','title'=>'#1a1a19','amount'=>'#a8a29a'];
    if((string)$sale['status']!=='paid')return ['key'=>'awaiting','label'=>'Waiting for payment','bg'=>'#f7f3ee','bc'=>'#dfd3c6','fg'=>'#7c624b','title'=>'#1a1a19','amount'=>'#6b665e'];
    if(!in_array((string)$sale['fulfillment_status'],['shipped','delivered'],true))return ['key'=>'waiting','label'=>'Sold, not shipped yet','bg'=>'#fdf5f0','bc'=>'#d8c4b4','fg'=>'#b0400d','title'=>'#1a1a19','amount'=>'#1a1a19'];
    return ['key'=>'paid','label'=>'Sold','bg'=>'#eef1ec','bc'=>'#cbd4c7','fg'=>'#4a5a48','title'=>'#1a1a19','amount'=>'#1a1a19'];
}

function sale_action_icon(string $label): string
{
    return [
        'Print the paperwork'=>'M6 9V3h12v6M6 18H4a1 1 0 01-1-1v-5a1 1 0 011-1h16a1 1 0 011 1v5a1 1 0 01-1 1h-2M6 14h12v7H6v-7z',
        'Mark as shipped'=>'M3 6h11v10H3zM14 10h4l3 3v3h-7M6.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3zM17.5 19a1.5 1.5 0 100-3 1.5 1.5 0 000 3z',
        'View tracking'=>'M12 21s7-5.7 7-11a7 7 0 10-14 0c0 5.3 7 11 7 11zM12 12a2.5 2.5 0 100-5 2.5 2.5 0 000 5z',
        'Send a new link'=>'M10 13a5 5 0 007 0l3-3a5 5 0 00-7-7l-1 1M14 11a5 5 0 00-7 0l-3 3a5 5 0 007 7l1-1',
        'Write to them'=>'M3 6h18v12H3zM3 7l9 6 9-6',
        'See the refund'=>'M3 12a9 9 0 109-9 9.75 9.75 0 00-6.74 2.74L3 8M3 3v5h5',
    ][$label]??'M12 22a10 10 0 100-20 10 10 0 000 20z';
}

function sale_action_colour(string $label): string
{
    return ['Print the paperwork'=>'#7a8a76','Mark as shipped'=>'#6c808c','View tracking'=>'#71717a','Send a new link'=>'#8a7966','Write to them'=>'#7a8a76','See the refund'=>'#71717a'][$label]??'#7a8a76';
}

/** Write to them (issue #710): opens the buyer's conversation in Messages, where the reply box is. Never their own mail program. */
function sale_write_to_them(array $sale): string
{
    $icon='<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:.55"><path d="'.sale_action_icon('Write to them').'"/></svg>';
    return '<form class="sale-inline-form" method="post" action="'.h(url('contacts',['view'=>'messages'])).'">'.csrf_field().'<input type="hidden" name="module_action" value="conversation-open"><input type="hidden" name="contact_id" value="'.(int)$sale['contact_id'].'"><input type="hidden" name="artwork_id" value="'.(int)$sale['artwork_id'].'">'
        .'<button class="sale-action" type="submit">'.$icon.h(t('sales.write_to_them','Write to them')).'</button></form>';
}

/** The Mark as shipped window, on a sale card and on a commission's page. */
function sale_ship_dialog(array $sale): string
{
    $id=(int)$sale['id'];
    return '<dialog class="sale-refund-dialog sales-form-dialog sale-small-dialog" id="ship-sale-'.$id.'" aria-labelledby="ship-title-'.$id.'"><div class="sales-manual sales-form-body">'.sale_dialog_close()
        .'<h2 id="ship-title-'.$id.'">Ship '.h($sale['title']).'</h2>'
        .'<p class="sale-manual-note">Both are optional. Leave tracking blank for hand delivery or a shipment without tracking.</p>'
        .'<form class="module-form" method="post" action="'.h(url('sales')).'">'.csrf_field().'<input type="hidden" name="module_action" value="fulfillment"><input type="hidden" name="sale_id" value="'.$id.'"><input type="hidden" name="fulfillment_status" value="shipped">'
        .'<div class="form-grid"><label>Carrier<input name="carrier" value="'.h((string)$sale['carrier']).'" placeholder="UPS, FedEx, hand delivery…"></label>'
        .'<label>Tracking number<input name="tracking_number" value="'.h((string)$sale['tracking_number']).'" placeholder="Optional"></label></div>'
        .'<div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>Cancel</button><button class="button button--primary" type="submit">Save and mark shipped</button></div></form></div></dialog>';
}

/** The round close button every Sales window shares. */
function sale_dialog_close(): string
{
    return '<button class="sale-refund-close" type="button" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>';
}

function sale_action_button(string $label,bool $primary,?string $href=null,?string $note=null): string
{
    $colour=sale_action_colour($label);
    $style=$primary?'background:'.$colour.';border-color:'.$colour.';color:#fff;font-weight:600':'';
    $icon='<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:'.($primary?'.85':'.55').'"><path d="'.sale_action_icon($label).'"/></svg>';
    if($href!==null)return '<a class="sale-action" style="'.h($style).'" href="'.h($href).'">'.$icon.h($label).'</a>';
    return '<button type="button" class="sale-action" style="'.h($style).'" disabled title="'.h((string)$note).'">'.$icon.h($label).'</button>';
}

function render_sales_page(array $user): void
{
    $studioId=(int)$user['studio_id'];$currency=(string)$user['currency_code'];
    $contacts=studio_contacts($studioId);$works=sale_artwork_choices($studioId);$selectedArtwork=(int)($_GET['artwork_id']??0);
    $demoSaleBreakdown=demo_studio_binding($studioId)!==null;
    $saleOffers = accepted_offers_needing_sale($studioId);
    $offerDefaults = [];
    $selectedOffer = null;
    foreach ($saleOffers as $saleOffer) {
        $offerDefaults[(int)$saleOffer['artwork_id']] ??= accepted_offer_sale_defaults($saleOffer);
        if ((int)($_GET['private_price_id'] ?? 0) === (int)$saleOffer['id']) $selectedOffer = $saleOffer;
    }
    if ($selectedOffer) {
        $selectedArtwork = (int)$selectedOffer['artwork_id'];
        $offerDefaults[$selectedArtwork] = accepted_offer_sale_defaults($selectedOffer);
    }
    $saleDefaults = $offerDefaults[$selectedArtwork] ?? [];
    // Archived sales stay in the database and stay readable. This only decides
    // which of the two lists the artist is looking at.
    $view=($_GET['view']??'')==='archived'?'archived':'active';
    // Rentals is a third list beside Active and Archived (owner decision, 14 October 2026).
    $rentalsView=($_GET['view']??'')==='rentals';$rentalCount=studio_rental_count($studioId);
    // Commissions get their own tab so they can be found (owner decision, 15 October 2026).
    $commissionsView=($_GET['view']??'')==='commissions';
    $archiveFilter=$view==='archived'?' AND s.archived_at IS NOT NULL':' AND s.archived_at IS NULL';
    if($commissionsView)$archiveFilter.=' AND s.is_commission=1';
    $salesPerPage=20;$salesPage=max(1,(int)($_GET['p']??1));$salesSearch=mb_substr(trim((string)($_GET['q']??'')),0,120);
    $searchFilter='';$searchParams=[];
    if($salesSearch!==''){$searchFilter=' AND (a.title LIKE :q1 OR a.inventory_id LIKE :q2 OR c.name LIKE :q3 OR c.email LIKE :q4)';$like='%'.addcslashes($salesSearch,'%_\\').'%';$searchParams=['q1'=>$like,'q2'=>$like,'q3'=>$like,'q4'=>$like];}
    $totalQuery=db()->prepare('SELECT COUNT(*) FROM sales s JOIN artworks a ON a.id=s.artwork_id LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id WHERE s.studio_id=:studio_id'.$archiveFilter.$searchFilter);
    $totalQuery->execute(['studio_id'=>$studioId]+$searchParams);$salesTotal=(int)$totalQuery->fetchColumn();
    $salesPages=max(1,(int)ceil($salesTotal/$salesPerPage));$salesPage=min($salesPage,$salesPages);$salesOffset=($salesPage-1)*$salesPerPage;
    $q=db()->prepare('SELECT s.*,(SELECT COALESCE(SUM(sp.amount_minor),0) FROM sale_payments sp WHERE sp.studio_id=s.studio_id AND sp.sale_id=s.id AND sp.status=\'received\') commission_paid_minor,a.title,a.availability_status artwork_availability,i.storage_path primary_image,c.name contact_name,c.email contact_email FROM sales s JOIN artworks a ON a.id=s.artwork_id LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0 LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id WHERE s.studio_id=:studio_id'.$archiveFilter.$searchFilter.' ORDER BY COALESCE(s.sold_on,s.created_at) DESC,s.id DESC LIMIT '.$salesPerPage.' OFFSET '.$salesOffset);
    $q->execute(['studio_id'=>$studioId]+$searchParams);$sales=$q->fetchAll();
    $countQuery=db()->prepare('SELECT SUM(archived_at IS NULL) active_count,SUM(archived_at IS NOT NULL) archived_count,SUM(archived_at IS NULL AND is_commission=1) commission_count,SUM(archived_at IS NULL AND is_commission=1 AND status=\'unpaid\') commission_open FROM sales WHERE studio_id=:studio_id');
    $countQuery->execute(['studio_id'=>$studioId]);$counts=$countQuery->fetch()?:[];
    $activeCount=(int)($counts['active_count']??0);$archivedCount=(int)($counts['archived_count']??0);$commissionCount=(int)($counts['commission_count']??0);$commissionOpenCount=(int)($counts['commission_open']??0);
    // The numbers line under the title opens Statistics (owner decision, 15 October 2026).
    $yearFigures=studio_statistics_calendar(studio_today_sale_rows($studioId),(int)studio_format_date('Y',time(),$studioId),$studioId)['totals'];
    $keptYear=max(0,(int)$yearFigures['kept']);$soldYear=(int)$yearFigures['c'];
    $keptYearText=$keptYear%100===0?studio_apply_number_style(($currency==='USD'?'$':$currency.' ').number_format($keptYear/100,0),studio_number_style()):format_money($keptYear,$currency);
    render_app_start($user,'Sales','sales',true,'sales-page');
    ?>
    <div class="page-heading module-heading sales-heading">
      <div>
        <h1>Sales<?=$rentalsView?help_mark(t('rentals.list.help','Sales, and works you rent out for a fee.')):help_mark('Every checkout that has ever started, whether or not it ended in money. A sale appears here on its own the moment a collector pays. Record a sale here yourself when it was made outside your Studio website.')?></h1>
        <a class="sales-summary" href="<?=h(drawer_current_url(['stats'=>1]))?>" data-drawer-open="stats" aria-label="Open your statistics"><span><b><?=h($keptYearText)?></b> kept this year</span><span><b><?=$soldYear?></b> <?=$soldYear===1?'sale':'sales'?></span><?php if($commissionOpenCount>0): ?><span><b><?=$commissionOpenCount?></b> <?=$commissionOpenCount===1?'commission':'commissions'?> in progress</span><?php endif ?><span class="sales-summary-more" aria-hidden="true">›</span></a>
      </div>
      <div class="sales-heading-actions">
        <details class="ui-menu sales-new">
          <summary class="button button--primary sales-new-button"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>New</summary>
          <div class="ui-menu-panel ui-menu-panel--wide">
            <button class="ui-menu-item" type="button" data-dialog-open="record-a-sale">Record a sale made elsewhere<small><?=h(t('sales.manual.examples', 'in person, by check, at a fair'))?></small></button>
            <button class="ui-menu-item" type="button" data-dialog-open="add-a-commission">Add a commission<small>a work someone ordered, with a deposit</small></button>
            <button class="ui-menu-item" type="button" data-dialog-open="rent-out-a-work"><?=h(t('rentals.form.title','Rent out a work'))?><small><?=h(t('rentals.record.rent_note','a set, a restaurant, an office'))?></small></button>
          </div>
        </details>
      </div>
    </div>

    <?php $activeTab=$view==='active'&&!$rentalsView&&!$commissionsView; ?>
    <div class="sales-tabs-row">
    <nav class="record-tabs sales-view-tabs" aria-label="Which sales to show">
      <a class="<?=$activeTab?'is-active':''?>" href="<?=h(url('sales'))?>"<?=$activeTab?' aria-current="page"':''?>>Active<?=$activeCount>0?' ('.$activeCount.')':''?></a>
      <a class="<?=$commissionsView?'is-active':''?>" href="<?=h(url('sales',['view'=>'commissions']))?>"<?=$commissionsView?' aria-current="page"':''?>>Commissions<?=$commissionCount>0?' ('.$commissionCount.')':''?></a>
      <a class="<?=$rentalsView?'is-active':''?>" href="<?=h(url('sales',['view'=>'rentals']))?>"<?=$rentalsView?' aria-current="page"':''?>><?=h(t('rentals.list.tab','Rentals'))?><?=$rentalCount>0?' ('.$rentalCount.')':''?></a>
      <a class="<?=$view==='archived'?'is-active':''?>" href="<?=h(url('sales',['view'=>'archived']))?>"<?=$view==='archived'?' aria-current="page"':''?>>Archived<?=$archivedCount>0?' ('.$archivedCount.')':''?></a>
    </nav>
    </div>

    <?php if($rentalsView): render_studio_rentals_list($user); else: ?>

    <?php $salesViewParams=$view==='archived'?['view'=>'archived']:($commissionsView?['view'=>'commissions']:[]); ?>
    <form class="list-finder" method="get" action="./" role="search">
      <input type="hidden" name="page" value="sales"><?php if($view==='archived'):?><input type="hidden" name="view" value="archived"><?php elseif($commissionsView):?><input type="hidden" name="view" value="commissions"><?php endif?>
      <input type="search" name="q" value="<?=h($salesSearch)?>" placeholder="Work, reference, buyer or email" aria-label="Find a sale by work, reference, buyer or email">
      <button class="button button--secondary" type="submit">Find</button><?php if($salesSearch!==''):?><a class="list-finder-clear" href="<?=h(url('sales',$salesViewParams))?>">Show all</a><?php endif?>
      <span class="list-finder-count"><?=$salesTotal===0?'No sales':($salesTotal===1?'1 sale':h(number_format($salesTotal)).' sales')?><?=$salesPages>1?', page '.$salesPage.' of '.$salesPages:''?></span>
    </form>
    <div class="sale-cards">
    <?php if(!$sales&&$salesSearch!==''): ?>
      <div class="module-card module-empty">No sale matches “<?=h($salesSearch)?>”. Try a shorter word, or <a href="<?=h(url('sales',$salesViewParams))?>">show all sales</a>.</div>
    <?php elseif(!$sales): ?>
      <div class="module-card module-empty"><?=$view==='archived'?t('sales.empty.archived', 'Nothing archived yet. Canceled and refunded sales you put away will be kept here.'):($commissionsView?'No commissions yet. Use Add a commission to start one.':'No sales yet. When a collector pays, the sale appears here on its own.')?></div>
    <?php endif ?>
    <?php $unreadCommission=function_exists('commission_unread_counts')?commission_unread_counts($studioId):[]; ?>
    <?php foreach($sales as $sale):
      $tone=sale_tone($sale);
      $commission=!empty($sale['is_commission'])?commission_state($sale,(int)$sale['commission_paid_minor']):null;
      $commissionOpen=$commission!==null&&(string)$sale['status']==='unpaid';
      if($commissionOpen&&$commission['key']==='deposit')$tone=array_replace($tone,['label'=>'Commission, deposit due']);
      if($commissionOpen&&$commission['key']!=='deposit')$tone=['key'=>'commission-balance','label'=>'Commission, in progress','bg'=>'#f2f5f1','bc'=>'#cbd4c7','fg'=>'#4a5a48','title'=>'#1a1a19','amount'=>'#1a1a19'];
      $gross=(int)$sale['artwork_minor']+(int)$sale['shipping_minor']+(int)$sale['tax_minor'];
      $shippingCost = isset($sale['shipping_cost_minor']) ? (int)$sale['shipping_cost_minor'] : (int)$sale['shipping_minor'];
      $kept=(int)$sale['artwork_minor']+(isset($sale['shipping_cost_minor'])?(int)$sale['shipping_minor']:0)-$shippingCost-(int)$sale['fee_minor']-(int)$sale['refunded_minor'];
      $buyer=(string)($sale['contact_name']?:'A collector');
      $when=studio_format_date('j F Y',(string)($sale['sold_on']?:$sale['created_at']),$studioId);
      $sentence=match($tone['key']){
        'awaiting'=>$buyer.' reserved it on '.$when.' for '.format_money($gross,$currency).', but no payment has been recorded yet.',
        'cancelled'=>t('sales.summary.canceled', 'The unpaid sale was canceled. Nothing was charged, and the work is available again.'),
        'refunded'=>'Paid on '.$when.', then refunded. '.format_money((int)$sale['refunded_minor'],$currency).' was recorded as returned.'.((string)$sale['artwork_availability']==='available'?' The work is available again.':' The work remains off sale.'),
        default=>$buyer.' bought it on '.$when.' for '.format_money($gross,$currency).'. You kept '.format_money(max(0,$kept),$currency).($demoSaleBreakdown?' after shipping, tax and payment fees.':' after shipping.'),
      };
      if($commissionOpen)$sentence=commission_sentence($sale,$commission,$currency,$studioId);
      $paperwork=url('artwork',['id'=>$sale['artwork_id'],'tab'=>'paperwork','sale_id'=>$sale['id']]);
      // Only a closed sale can be put away, and putting it away never removes it.
      $isArchived=!empty($sale['archived_at']);
      $canArchive=!$isArchived&&in_array($tone['key'],['cancelled','refunded'],true);
    ?>
      <article class="sale-card" id="sale-<?=(int)$sale['id']?>">
        <div class="sale-card-body">
          <div class="sale-thumb<?=$tone['key']==='cancelled'?' is-faded':''?>"><?php $src=!empty($sale['primary_image'])?public_versioned_image_url((string)$sale['primary_image'],$sale['updated_at']??''):''; if($src!==''):?><img src="<?=h($src)?>" alt=""><?php endif?></div>
          <div class="sale-text">
            <div class="sale-title-row">
              <?php if(!empty($sale['is_commission'])): ?><a class="sale-title sale-title-link" style="color:<?=h($tone['title'])?>" href="<?=h(url('commission',['id'=>(int)$sale['id']]))?>"><?=h($sale['title'])?></a><?php else: ?><span class="sale-title" style="color:<?=h($tone['title'])?>"><?=h($sale['title'])?></span><?php endif ?>
              <span class="sale-pill" style="background:<?=h($tone['bg'])?>;border-color:<?=h($tone['bc'])?>;color:<?=h($tone['fg'])?>"><?=h($tone['label'])?></span><?php if(($unreadCommission[(int)$sale['id']]??0)>0): $n=$unreadCommission[(int)$sale['id']]; ?><a class="sale-pill sale-pill--news" href="<?=h(url('commission',['id'=>(int)$sale['id']]).'#conversation')?>"><?=$n===1?'1 new message':$n.' new messages'?></a><?php endif ?>
            </div>
            <p class="sale-sentence"><?=h($sentence)?><?php if($sale['status']==='paid'&&(int)$sale['refunded_minor']>0):?> <?=h(format_money((int)$sale['refunded_minor'],$currency))?> has been refunded.<?php endif?></p>
            <?php if($isArchived): ?><p class="sale-sentence sale-archived-note"><strong>Archived <?=h(studio_format_date('j F Y',(string)$sale['archived_at'],(int)$user['studio_id']))?>.</strong> The full record is kept.<?php if(trim((string)($sale['archive_note']??''))!==''): ?> <span class="sale-archive-private">Private note: <?=h(trim((string)$sale['archive_note']))?></span><?php endif ?></p><?php endif ?>
          </div>
          <?php
          // One visible next step per sale; everything else sits behind ••• (owner decision, 15 October 2026).
          $next='';$more=[];$after='';$id=(int)$sale['id'];
          $refundButton='<button class="sale-action sale-action--refund" type="button" aria-haspopup="dialog"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:.65"><path d="'.h(sale_action_icon('See the refund')).'"/></svg>Refund or cancel</button>';
          $archiveButton='<button class="sale-action sale-action--archive" type="button" aria-haspopup="dialog"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:.55"><path d="M3 7h18v4H3zM5 11v9h14v-9M10 15h4"/></svg>Archive</button>';
          $detailsButton='<button class="sale-action" type="button" aria-expanded="false" aria-controls="sale-details-'.$id.'"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:.55"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg><span class="sale-action-label"><span class="sale-breakdown-shut">'.(in_array($tone['key'],['awaiting','cancelled','commission-balance'],true)?'Sale details':'Where the money went').'</span><span class="sale-breakdown-open">Hide the breakdown</span></span></button>';
          if($commissionOpen){
            $parts=commission_sale_action_parts($sale,$commission,$currency);$next=$parts['next'];$more=$parts['more'];$after=$parts['after'];
          }elseif($tone['key']==='waiting'){
            $next='<button class="sale-action sale-action--next" type="button" data-dialog-open="ship-sale-'.$id.'"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.h(sale_action_icon('Mark as shipped')).'"/></svg>Mark as shipped</button>';
            $after=sale_ship_dialog($sale);
            $more[]=sale_action_button('Print the paperwork',false,$paperwork);
          }elseif($tone['key']==='paid'){
            $more[]=sale_action_button('Print the paperwork',false,$paperwork);
            if(!empty($sale['tracking_number']))$more[]='<p class="ui-menu-note">Tracking '.h((string)$sale['tracking_number']).' with '.h((string)($sale['carrier']?:'your carrier')).'</p>';
          }elseif($tone['key']==='awaiting'){
            $next='<form class="sale-inline-form" method="post" action="'.h(url('sales')).'" data-destructive="mark-paid">'.csrf_field().'<input type="hidden" name="module_action" value="mark-paid"><input type="hidden" name="sale_id" value="'.$id.'"><button class="sale-action sale-action--next" type="submit"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>Payment received</button></form>';
            $more[]=sale_action_button('Print the paperwork',false,$paperwork);
            if(!empty($sale['contact_id'])&&!empty($sale['contact_email']))$more[]=sale_write_to_them($sale);
          }elseif($tone['key']!=='cancelled'){
            $more[]=sale_action_button('Print the paperwork',false,$paperwork);
          }
          if($canArchive)$more[]=$archiveButton;
          if($isArchived)$next='<form method="post" action="'.h(url('sales')).'" style="display:contents">'.csrf_field().'<input type="hidden" name="module_action" value="unarchive"><input type="hidden" name="sale_id" value="'.$id.'"><button class="sale-action sale-action--restore sale-action--next" type="submit"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:.8"><path d="M3 12a9 9 0 109-9 9.75 9.75 0 00-6.74 2.74L3 8M3 3v5h5"/></svg>Put back in Active</button></form>';
          $more[]=$detailsButton;
          if(in_array($tone['key'],['waiting','paid','awaiting'],true))$more[]='<hr class="ui-menu-rule">'.$refundButton;
          ?>
          <div class="sale-actions-row<?=$next===''?' is-quiet':''?>">
            <?=$next?>
            <details class="ui-menu sale-more"><summary class="ui-more-button sale-more-button" aria-label="More for <?=h($sale['title'])?>"><span aria-hidden="true">•••</span></summary><div class="ui-menu-panel"><?=implode('',$more)?></div></details>
            <?=$after?>
          </div>
          <div class="sale-amount">
            <div style="color:<?=h($tone['amount'])?>"><?=$tone['key']==='refunded'?'−':''?><?=h(format_money($gross,$currency))?></div>
            <small><?=$commissionOpen?h(format_money($commission['paid'],$currency)).' received':(in_array($tone['key'],['awaiting','cancelled','commission-balance'],true)?'not paid':($tone['key']==='refunded'?'returned':h(format_money(max(0,$kept),$currency)).' kept'))?></small>
          </div>
          <input type="checkbox" id="sale-bd-<?=(int)$sale['id']?>" class="sale-breakdown-toggle" hidden>
          <div class="sale-breakdown-panel" id="sale-details-<?=(int)$sale['id']?>">
            <div class="sale-lines">
              <?php
              $lines=[
                [in_array($tone['key'],['awaiting','cancelled','commission-balance'],true)?'They would have paid':'They paid',format_money($gross,$currency),'#1a1a19'],
                [isset($sale['shipping_cost_minor'])?'Estimated shipping cost':(in_array($tone['key'],['awaiting','cancelled','commission-balance'],true)?'Shipping would have cost you':'Shipping cost you'),(($sale['shipping_price_mode']??'')==='not_set'&&$shippingCost===0?'Quoted separately':format_money($shippingCost,$currency)),'#6b665e'],
                [$demoSaleBreakdown||strtoupper((string)($user['country_code']??'US'))!=='US'?'Tax collected':'Tax collected, passed to the state',format_money((int)$sale['tax_minor'],$currency),'#6b665e'],
                [match($tone['key']){'refunded'=>'Recorded as returned','awaiting','cancelled','commission-balance'=>'You would have kept',default=>'You kept'},$tone['key']==='refunded'?format_money((int)$sale['refunded_minor'],$currency):($kept<0?'−'.format_money(-$kept,$currency):format_money($kept,$currency)),$tone['key']==='refunded'?'#8a6a12':($kept<0?'#8a6a12':'#1a1a19')],
              ];
              if($demoSaleBreakdown&&(int)$sale['fee_minor']>0)array_splice($lines,2,0,[['Payment fee',format_money((int)$sale['fee_minor'],$currency),'#6b665e']]);
              foreach($lines as [$lbl,$val,$col]): ?>
              <div class="sale-line"><span><?=h($lbl)?></span><span style="color:<?=h($col)?>"><?=h($val)?></span></div>
              <?php endforeach ?>
            </div>
            <?php if(in_array($tone['key'],['waiting','paid'],true)): ?>
            <form class="sale-fulfilment" method="post" action="<?=h(url('sales'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="fulfillment"><input type="hidden" name="sale_id" value="<?=(int)$sale['id']?>">
              <label>Shipping <?=field_help('Where the physical handoff stands. Marking it Shipped removes the sale from the waiting-to-ship count. Delivered keeps the tracking details but closes the shipping work.','What does Shipping mean?')?><select name="fulfillment_status"><?php foreach(['not_started'=>'Not started','packing'=>'Packing','shipped'=>'Shipped','delivered'=>'Delivered'] as $k=>$lbl):?><option value="<?=h($k)?>"<?=$sale['fulfillment_status']===$k?' selected':''?>><?=h($lbl)?></option><?php endforeach?></select></label>
              <label>Carrier <?=field_help('The courier or freight company carrying the work, for example UPS, FedEx, DHL or an art shipper. Use the name the buyer will recognize.','What belongs in Carrier?')?><input name="carrier" value="<?=h((string)$sale['carrier'])?>"></label>
              <label>Tracking <?=field_help('The tracking, consignment or freight reference supplied by the carrier. Leave it empty if this shipment has no tracking number.','What belongs in Tracking?')?><input name="tracking_number" value="<?=h((string)$sale['tracking_number'])?>"></label>
              <button class="button button--secondary" type="submit">Update</button>
            </form>
            <?php endif ?>
          </div>
        </div>
        <?php if(in_array($tone['key'],['waiting','paid','awaiting'],true)): ?>
        <dialog class="sale-refund-dialog" id="sale-refund-<?=(int)$sale['id']?>" aria-labelledby="sale-refund-title-<?=(int)$sale['id']?>">
          <?php if($tone['key']==='awaiting'): ?>
          <form class="sale-refund-form" method="post" action="<?=h(url('sales'))?>">
            <?=csrf_field()?><input type="hidden" name="module_action" value="cancel"><input type="hidden" name="sale_id" value="<?=(int)$sale['id']?>">
            <button class="sale-refund-close" type="button" aria-label="Close cancellation window"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            <div class="sale-refund-step sale-refund-step--details">
              <div class="sale-refund-copy"><div class="sale-refund-symbol sale-refund-symbol--cancel" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 109-9 9.75 9.75 0 00-6.74 2.74L3 8M3 3v5h5"/></svg></div><div><p class="eyebrow">CANCEL UNPAID SALE</p><h3 id="sale-refund-title-<?=(int)$sale['id']?>">Cancel this reservation?</h3></div></div>
              <div class="sale-refund-warning sale-refund-warning--unpaid"><strong>No payment was received</strong><span><?=h(t('sales.cancel.warning', 'Nothing will be refunded. Canceling only removes the unpaid sale from active work.'))?></span></div>
              <div class="sale-refund-available sale-cancel-result"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l4 4L19 6"/></svg><span><strong>Return <?=h($sale['title'])?> to inventory</strong><small>The work will automatically become Available for sale again.</small></span></div>
              <label class="sale-refund-note"><span class="sale-refund-label">Private note <small>Optional</small></span><textarea name="cancel_note" rows="3" placeholder="<?=h(t('sales.cancel.reason', 'Why was this unpaid sale canceled?'))?>"></textarea></label>
              <label class="sale-refund-confirm"><input type="checkbox" name="cancel_confirmed" value="yes" required><span><?=h(t('sales.cancel.confirm', 'I understand that no refund is being recorded and this unpaid sale will be canceled.'))?></span></label>
              <div class="sale-refund-actions"><button class="button button--secondary" type="button">Keep sale unchanged</button><button class="button button--primary" type="button">Review cancellation</button></div>
            </div>
            <div class="sale-refund-step sale-refund-step--confirm" hidden>
              <div class="sale-refund-copy"><div class="sale-refund-symbol sale-refund-symbol--danger" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9L2.6 17.2A2 2 0 004.3 20h15.4a2 2 0 001.7-2.8L13.7 3.9a2 2 0 00-3.4 0z"/></svg></div><div><p class="eyebrow">FINAL CONFIRMATION</p><h3>Cancel this unpaid sale?</h3></div></div>
              <p class="sale-refund-final-copy"><?=h(t('sales.cancel.result', 'No refund will be recorded because no payment was received. The canceled sale stays in your history.'))?></p>
              <div class="sale-refund-final"><span>Work</span><strong><?=h($sale['title'])?></strong><span>Payment</span><strong>Not received</strong><span>Inventory</span><strong>Available</strong></div>
              <div class="sale-refund-actions"><button class="button button--secondary" type="button">Go back</button><button class="button button--primary" type="submit">Yes, cancel sale</button></div>
            </div>
          </form>
          <?php else: ?>
          <form class="sale-refund-form" method="post" action="<?=h(url('sales'))?>">
            <?=csrf_field()?><input type="hidden" name="module_action" value="refund"><input type="hidden" name="sale_id" value="<?=(int)$sale['id']?>">
            <button class="sale-refund-close" type="button" aria-label="Close refund window"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            <div class="sale-refund-step sale-refund-step--details">
              <div class="sale-refund-copy"><div class="sale-refund-symbol" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 109-9 9.75 9.75 0 00-6.74 2.74L3 8M3 3v5h5"/></svg></div><div><p class="eyebrow">REFUND OR CANCEL</p><h3 id="sale-refund-title-<?=(int)$sale['id']?>">Record a refund</h3></div></div>
              <div class="sale-refund-warning"><strong>Choose a partial amount or return the remaining <?=h(format_money($gross-(int)$sale['refunded_minor'],$currency))?></strong><span>This updates Museum.Studio only. Return the payment through <?=h(trim((string)$sale['payment_provider'])?:'the original payment method')?> separately.</span></div>
              <label class="sale-refund-available"><input type="checkbox" name="make_available" value="1"<?=!in_array((string)$sale['fulfillment_status'],['shipped','delivered'],true)?' checked':''?>><span><strong>Make <?=h($sale['title'])?> available again</strong><small>Turn this off if the work should remain unavailable.</small></span></label>
              <input type="hidden" name="refund_previous_minor" value="<?=(int)$sale['refunded_minor']?>"><label class="sale-refund-note">Partial refund amount (<?=h($currency)?>)<input name="refund_amount" inputmode="decimal" placeholder="Leave blank for a full refund"><small>A partial refund keeps the work sold. The amount is added to any earlier refund.</small></label>
              <label class="sale-refund-note"><span class="sale-refund-label">Private note <small>Optional</small></span><textarea name="refund_note" rows="3" placeholder="<?=h(t('sales.refund.reason', 'Why was this sale canceled?'))?>"></textarea></label>
              <label class="sale-refund-confirm"><input type="checkbox" name="refund_confirmed" value="yes" required><span>I confirm the buyer’s money has been returned, or I am recording the return after completing it through the original payment method.</span></label>
              <div class="sale-refund-actions"><button class="button button--secondary" type="button">Keep sale unchanged</button><button class="button button--primary" name="refund_kind" value="partial" type="submit" data-partial-refund>Record partial refund</button><button class="button button--primary" type="button">Review full refund</button></div>
            </div>
            <div class="sale-refund-step sale-refund-step--confirm" hidden>
              <div class="sale-refund-copy"><div class="sale-refund-symbol sale-refund-symbol--danger" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9L2.6 17.2A2 2 0 004.3 20h15.4a2 2 0 001.7-2.8L13.7 3.9a2 2 0 00-3.4 0z"/></svg></div><div><p class="eyebrow">FINAL CONFIRMATION</p><h3>Refund <?=h(format_money($gross,$currency))?>?</h3></div></div>
              <p class="sale-refund-final-copy">This will cancel the sale and record the full amount as returned. The sale will remain in your history.</p>
              <div class="sale-refund-final"><span>Sale</span><strong><?=h($sale['title'])?></strong><span>Amount</span><strong><?=h(format_money($gross,$currency))?></strong></div>
              <div class="sale-refund-actions"><button class="button button--secondary" type="button">Go back</button><button class="button button--primary" type="submit">Yes, record full refund</button></div>
            </div>
          </form>
          <?php endif ?>
        </dialog>
        <?php endif ?>
        <?php if($canArchive): ?>
        <dialog class="sale-refund-dialog" id="sale-archive-<?=(int)$sale['id']?>" aria-labelledby="sale-archive-title-<?=(int)$sale['id']?>">
          <form class="sale-refund-form" method="post" action="<?=h(url('sales'))?>">
            <?=csrf_field()?><input type="hidden" name="module_action" value="archive"><input type="hidden" name="sale_id" value="<?=(int)$sale['id']?>">
            <button class="sale-refund-close" type="button" aria-label="Close archive window"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            <div class="sale-refund-step sale-refund-step--details">
              <div class="sale-refund-copy"><div class="sale-refund-symbol" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h18v4H3zM5 11v9h14v-9M10 15h4"/></svg></div><div><p class="eyebrow">ARCHIVE THIS SALE</p><h3 id="sale-archive-title-<?=(int)$sale['id']?>">Put this sale away?</h3></div></div>
              <div class="sale-refund-available"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l4 4L19 6"/></svg><span><strong>Nothing is deleted</strong><small>The sale, the person on it and its history stay exactly as they are. It moves out of Active and into Archived, where you can read it any time.</small></span></div>
              <label class="sale-refund-note"><span class="sale-refund-label">Private note <small>Optional, only you see this</small></span><textarea name="archive_note" rows="3" placeholder="Anything worth remembering about this buyer or this attempt."></textarea></label>
              <div class="sale-refund-actions"><button class="button button--secondary" type="button">Keep it in Active</button><button class="button button--primary" type="submit">Archive this sale</button></div>
            </div>
          </form>
        </dialog>
        <?php endif ?>
      </article>
    <?php endforeach ?>
    </div>

    <?=list_pager('sales',$salesViewParams+($salesSearch!==''?['q'=>$salesSearch]:[]),$salesPage,$salesPages)?>
    <?php endif ?>

    <?php render_commission_form($user,$contacts); ?>
    <?php render_studio_rental_form($user,$contacts); ?>

    <?php render_record_sale_dialog($user,$contacts,$works,$selectedArtwork,$offerDefaults,$saleDefaults,$selectedArtwork>0); ?>
    <?php
    render_app_end();
}

/**
 * Record a sale made elsewhere. The same window opens on Sales and, from
 * Sell or rent this work, right on the artwork page; saving there returns to
 * the artwork (owner decision, 15 October 2026).
 */
function render_record_sale_dialog(array $user,array $contacts,array $works,int $selectedArtwork,array $offerDefaults,array $saleDefaults,bool $autoOpen,int $returnArtwork=0): void
{
    ?>
    <dialog class="sale-refund-dialog sales-form-dialog" id="record-a-sale" aria-labelledby="record-a-sale-title"<?=$autoOpen?' data-auto-open':''?>>
      <div class="sales-manual sales-form-body"><button class="sale-refund-close" type="button" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
      <h2 id="record-a-sale-title">Record a sale made elsewhere</h2>
      <p class="sale-manual-note"<?=$saleDefaults ? ' hidden' : ''?>>Record a sale made outside your Studio website, including Etsy, Instagram, email or in person. Sales through your Studio website appear in Sales automatically.</p>
      <p class="sale-manual-note" data-sale-offer-note<?=$saleDefaults ? '' : ' hidden'?>>Filled in from the accepted private offer. Check the details and choose whether payment has arrived.</p>
      <form class="module-form" data-sale-offers="<?=h(json_encode($offerDefaults, JSON_THROW_ON_ERROR))?>" method="post" action="<?=h(url('sales'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="create"><?php if($returnArtwork>0):?><input type="hidden" name="return_artwork" value="<?=$returnArtwork?>"><?php endif?><input type="hidden" name="private_price_id" value="<?=h($saleDefaults['private_price_id'] ?? (string)(int)($_GET['private_price_id'] ?? 0))?>">
        <div class="form-grid"><label>Artwork <?=field_help('Choose the work that was sold. A paid sale marks it Sold. Waiting for payment holds it so it is not offered to someone else.','What happens to the artwork?')?><select name="artwork_id" required><option value="">Choose a work</option><?php foreach($works as $w):?><option value="<?=$w['id']?>"<?=$selectedArtwork===(int)$w['id']?' selected':''?>><?=h($w['title'])?>, <?=h($w['inventory_id'])?></option><?php endforeach?></select></label><label>Collector <?=field_help('Link the buyer if they are already under People. Leave Not recorded if you do not have their details. Buyer paperwork cannot include a name or address until a person is linked.','Why link a collector?')?><select name="contact_id"><option value="">Not recorded</option><?php foreach($contacts as $c):?><option value="<?=$c['id']?>"<?=(int)($saleDefaults['contact_id'] ?? 0)===(int)$c['id']?' selected':''?>><?=h($c['name'])?></option><?php endforeach?></select></label></div>
        <div class="form-grid form-grid--three"><label>Artwork amount <?=field_help('The price agreed for the work itself, before shipping and tax. Leave this empty to use the artwork\'s current asking price.','What is the Artwork amount?')?><input name="artwork_amount" inputmode="decimal" value="<?=h($saleDefaults['artwork_amount'] ?? '')?>"></label><label>Shipping <?=field_help('The extra shipping amount agreed with the buyer. Leave blank to use the artwork’s buyer-facing shipping choice; included shipping adds nothing. This is separate from your private shipping-cost estimate.','What shipping amount belongs here?')?><input name="shipping_amount" inputmode="decimal" value="<?=h($saleDefaults['shipping_amount'] ?? '')?>"></label><label>Tax <?=field_help('Sales tax or VAT charged on this sale. Leave it empty if none was charged. Tax appears in the buyer total but is never counted as money you kept.','What tax belongs here?')?><input name="tax_amount" inputmode="decimal"></label></div>
        <div class="form-grid"><label>Payment state <?=field_help('Paid marks the work Sold and counts the money in your totals. Waiting for payment reserves the work but does not count any money as received.','Which payment state should I choose?')?><select name="status"><option value="paid">Paid</option><option value="unpaid"<?=$saleDefaults ? ' selected' : ''?>>Waiting for payment</option></select></label><label>Sold on <?=field_help('Use the date the sale was agreed or paid. It defaults to today and decides where the sale appears in your history and yearly statistics.','Which date belongs here?')?><input type="date" name="sold_on" value="<?=studio_today((int)$user['studio_id'])?>"></label></div>
        <div class="form-grid"><label>Payment method <?=field_help('How you received or expect the money, for example cash, check, bank transfer, Venmo, Zelle or PayPal. This stays with the sale record and helps later if a refund is needed.','What is a payment method?')?><input name="payment_provider" placeholder="Cash, check, Venmo, PayPal…"></label><label>Provider reference <?=field_help(t('sales.reference.help', 'The receipt, transfer, check or transaction number from the payment method. It is private and gives you something exact to match against your payment records later.'),'What is a provider reference?')?><input name="provider_reference"></label></div>
        <label>Private note <?=field_help('Only you see this. Record where the sale happened, special terms, delivery arrangements or anything you may need later. It is not printed on buyer paperwork.','Who can see this note?')?><textarea name="private_note"></textarea></label>
        <div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>Cancel</button><button class="button button--primary">Save sale</button></div>
      </form>
      </div>
    </dialog>
    <?php
}

/** Accepted private offers that still need a sale, keyed by artwork, for filling in the sale window. */
function sale_offer_defaults(int $studioId): array
{
    $defaults=[];
    foreach (accepted_offers_needing_sale($studioId) as $offer) $defaults[(int)$offer['artwork_id']] ??= accepted_offer_sale_defaults($offer);
    return $defaults;
}

/** Numbered pages for long lists: never an endless scroll. */
function list_pager(string $page, array $params, int $current, int $pages): string
{
    if ($pages <= 1) return '';
    $link = static fn (int $n): string => url($page, $params + ($n > 1 ? ['p' => $n] : []));
    $numbers = array_values(array_unique(array_filter([1, $current - 2, $current - 1, $current, $current + 1, $current + 2, $pages], static fn (int $n): bool => $n >= 1 && $n <= $pages)));
    sort($numbers);
    $out = '<nav class="list-pager" aria-label="Pages">';
    $out .= $current > 1 ? '<a href="' . h($link($current - 1)) . '">Previous</a>' : '<span class="is-disabled">Previous</span>';
    $last = 0;
    foreach ($numbers as $n) {
        if ($last && $n > $last + 1) $out .= '<span class="list-pager-gap">…</span>';
        $out .= $n === $current ? '<span class="is-current" aria-current="page">' . $n . '</span>' : '<a href="' . h($link($n)) . '">' . $n . '</a>';
        $last = $n;
    }
    $out .= $current < $pages ? '<a href="' . h($link($current + 1)) . '">Next</a>' : '<span class="is-disabled">Next</span>';
    return $out . '</nav>';
}

function statistics_compact_money(int $minor,string $currency): string
{
    $major=$minor/100;
    if($major<=0)return '';
    // The same short chart amount as Today's sales chart, in the artist's own currency.
    return studio_chart_money($minor,$currency);
}

/** First to last sale in the busiest week: "4 Sep" for one day, "4–9 Sep", or "28 Aug – 3 Sep" across a month. */
function statistics_week_range(string $first,string $last,int $studioId): string
{
    if($first===$last)return studio_format_date('j M',$first,$studioId);
    $iso=studio_date_style($studioId)==='2026-09-12';
    if($iso)return studio_format_date('m-d',$first,$studioId).' – '.studio_format_date('m-d',$last,$studioId);
    if(substr($first,0,7)!==substr($last,0,7))return studio_format_date('j M',$first,$studioId).' – '.studio_format_date('j M',$last,$studioId);
    return studio_date_style($studioId)==='Sep 12, 2026'
        ?studio_format_date('M j',$first,$studioId).'–'.studio_format_date('j',$last,$studioId)
        :studio_format_date('j',$first,$studioId).'–'.studio_format_date('j M',$last,$studioId);
}

function statistics_data(int $studioId,string $currency): array
{
    $pdo=db();$year=(int)studio_format_date('Y',time(),$studioId);$names=['January','February','March','April','May','June','July','August','September','October','November','December'];
    $calendar=studio_statistics_calendar(studio_today_sale_rows($studioId),$year,$studioId);
    $kept=$calendar['kept'];$missed=$calendar['missed'];$totals=$calendar['totals'];$lastYear=$calendar['lastYear'];$week=$calendar['week'];

    $q=$pdo->prepare("SELECT COUNT(*) FROM artworks WHERE studio_id=:s AND deleted_at IS NULL AND availability_status<>'sold'");
    $q->execute(['s'=>$studioId]);$offered=(int)$q->fetchColumn();

    $q=$pdo->prepare("SELECT COUNT(*) c,MIN(COALESCE(paid_at,sold_on,created_at)) oldest FROM sales WHERE studio_id=:s AND status='paid' AND fulfillment_status NOT IN ('shipped','delivered')");
    $q->execute(['s'=>$studioId]);$waiting=$q->fetch()?:['c'=>0,'oldest'=>null];

    $q=$pdo->prepare("SELECT COUNT(*) FROM private_prices WHERE studio_id=:s AND status<>'accepted' AND expires_on IS NOT NULL AND expires_on<:today");
    $q->execute(['s'=>$studioId,'today'=>studio_today($studioId)]);$ranOut=(int)$q->fetchColumn();

    $q=$pdo->prepare("SELECT COUNT(*) FROM sales WHERE studio_id=:s AND refunded_minor>0");
    $q->execute(['s'=>$studioId]);$refunded=(int)$q->fetchColumn();

    $q=$pdo->prepare("SELECT contact_id,COUNT(*) c FROM sales WHERE studio_id=:s AND status='paid' AND contact_id IS NOT NULL GROUP BY contact_id");
    $q->execute(['s'=>$studioId]);$buyers=$q->fetchAll();$returning=count(array_filter($buyers,fn($b)=>(int)$b['c']>1));

    $q=$pdo->prepare("SELECT c.source_text t,COUNT(*) n FROM sales s JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id WHERE s.studio_id=:s AND s.status='paid' AND c.source_text IS NOT NULL AND c.source_text<>'' GROUP BY t ORDER BY n DESC LIMIT 1");
    $q->execute(['s'=>$studioId]);$source=$q->fetch()?:[];
    $q=$pdo->prepare("SELECT COUNT(*) FROM sales s JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id WHERE s.studio_id=:s AND s.status='paid' AND c.source_text IS NOT NULL AND c.source_text<>''");
    $q->execute(['s'=>$studioId]);$sourceTotal=(int)$q->fetchColumn();

    $q=$pdo->prepare("SELECT c.city,c.country_code FROM sales s JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id WHERE s.studio_id=:s AND s.status='paid' AND c.city IS NOT NULL AND c.city<>'' ORDER BY (c.country_code<>:home) DESC,s.created_at DESC LIMIT 1");
    $q->execute(['s'=>$studioId,'home'=>(string)studio_setting($studioId,'home_country','US')]);$furthest=$q->fetch()?:[];

    $bestMonth=0;foreach($kept as $m=>$v)if($v>$kept[$bestMonth?:1]||$bestMonth===0)$bestMonth=$m;
    if(array_sum($kept)===0)$bestMonth=0;

    $change=$lastYear>0?round(((int)$totals['kept']-$lastYear)/$lastYear*100):null;

    return compact('names','kept','missed','totals','lastYear','offered','week','waiting','ranOut','refunded','returning','buyers','source','sourceTotal','furthest','bestMonth','change','year');
}

function render_statistics_drawer(array $user): void
{
    $studioId=(int)$user['studio_id'];$currency=(string)$user['currency_code'];$d=statistics_data($studioId,$currency);
    $kept=$d['kept'];$missed=$d['missed'];$names=$d['names'];
    $peak=1;for($m=1;$m<=12;$m++)$peak=max($peak,$kept[$m]+$missed[$m]);
    $keptTotal=(int)$d['totals']['kept'];$soldCount=(int)$d['totals']['c'];
    $waitingCount=(int)$d['waiting']['c'];
    $waitingNote='nothing waiting';
    if($waitingCount>0&&!empty($d['waiting']['oldest'])){$days=(int)((time()-strtotime((string)$d['waiting']['oldest']))/86400);$waitingNote='paid '.($days<=0?'today':($days===1?'yesterday':$days.' days ago'));}
    $weekNote='';$weekValue='None yet';
    if(!empty($d['week'])){$weekValue=statistics_week_range((string)$d['week']['a'],(string)$d['week']['b'],$studioId);$n=(int)$d['week']['c'];$weekNote=$n.' work'.($n===1?'':'s').' sold';}
    else $weekNote='no sales recorded yet';
    $blocks=[
      ['heading'=>'This year so far','items'=>[
        ['label'=>'Kept, after shipping','value'=>format_money($keptTotal,$currency),'note'=>'tax excluded, never yours'],
        ['label'=>'Works sold','value'=>(string)$soldCount,'note'=>$d['offered']>0?'of '.$d['offered'].' offered':'nothing offered yet'],
        ['label'=>'Typical sale','value'=>format_money((int)$d['totals']['avg_sale'],$currency),'note'=>'before shipping and tax'],
      ]],
      ['heading'=>'How the year is going','items'=>[
        ['label'=>'Best month','value'=>$d['bestMonth']?$names[$d['bestMonth']-1]:'None yet','note'=>$d['bestMonth']?format_money($kept[$d['bestMonth']],$currency).' kept':'no sales recorded yet'],
        ['label'=>'Busiest week','value'=>$weekValue,'note'=>$weekNote],
        ['label'=>'Compared with last year','value'=>$d['change']===null?'None yet':($d['change']>0?'+':'').$d['change'].'%','note'=>$d['change']===null?'nothing to compare in '.($d['year']-1):'same point in '.($d['year']-1)],
      ]],
      ['heading'=>'What needs attention','items'=>[
        ['label'=>'Waiting to ship','value'=>(string)$waitingCount,'note'=>$waitingNote,'accent'=>$waitingCount>0?'#b0400d':null],
        ['label'=>'Links that ran out','value'=>(string)$d['ranOut'],'note'=>$d['ranOut']>0?'works still for sale':'none expired'],
        ['label'=>'Refunded','value'=>(string)$d['refunded'],'note'=>$d['refunded']>0?'money returned':'nothing refunded'],
      ]],
      ['heading'=>'Who is buying','items'=>[
        ['label'=>'Returning collectors','value'=>(string)$d['returning'],'note'=>count($d['buyers'])>0?'of '.count($d['buyers']).' buyer'.(count($d['buyers'])===1?'':'s'):'no buyers yet'],
        ['label'=>'Found you through','value'=>!empty($d['source'])?(string)$d['source']['t']:'None yet','note'=>!empty($d['source'])?(int)$d['source']['n'].' of '.$d['sourceTotal'].' sales':'not recorded on your contacts yet'],
        ['label'=>'Furthest sale','value'=>!empty($d['furthest'])?(string)$d['furthest']['city']:'None yet','note'=>!empty($d['furthest'])?(studio_setting($studioId,'full_insurance',false)?'shipped insured':'shipped'):'no sales shipped yet'],
      ]],
    ];
    $closeHref=drawer_current_url();?>
    <div class="stats-layer">
      <a class="stats-veil" href="<?=h($closeHref)?>" aria-label="Close statistics" data-drawer-close tabindex="-1"></a>
      <section class="stats-panel" role="dialog" aria-modal="true" aria-labelledby="stats-drawer-title" data-drawer="stats">
        <header class="stats-head">
          <div><h1 id="stats-drawer-title">Your statistics</h1><p>Nothing here needs doing. It is only here when you want to look.</p></div>
          <a class="drawer-close-round" href="<?=h($closeHref)?>" aria-label="Close statistics" data-drawer-close><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></a>
        </header>
        <div class="stats-body">
          <div class="stats-chart-head">
            <div class="stats-eyebrow">Month by month, <?=$d['year']?></div>
            <div class="stats-key">
              <div><span class="stats-swatch stats-swatch--kept"></span><span class="stats-key-label">You kept</span><span class="stats-key-total"><?=h(format_money($keptTotal,$currency))?></span></div>
              <div><span class="stats-swatch stats-swatch--missed"></span><span class="stats-key-label">Never went through</span><span class="stats-key-total"><?=h(format_money(array_sum($missed),$currency))?></span></div>
            </div>
          </div>
          <div class="stats-bars">
            <?php /* Each bar's height is its share of the busiest month, under room kept free for the amount, so every bar stays over its month on a phone. */
            for($m=1;$m<=12;$m++): $k=$kept[$m];$x=$missed[$m];$share=$k+$x>0?max(.02,round(($k+$x)/$peak,4)):0; ?>
            <div class="stats-bar">
              <div class="stats-bar-amount"><?=h(statistics_compact_money($k,$currency))?></div>
              <div class="stats-bar-stack<?=$share?'':' is-empty'?>" style="--share:<?=$share?>">
                <?php if($x): ?><div class="stats-bar-missed" style="flex-grow:<?=$x?>;border-radius:4px 4px <?=$k?'0 0':'4px 4px'?>"></div><?php endif ?>
                <?php if($k||!$x): ?><div class="stats-bar-kept<?=$k?'':' is-empty'?>" style="flex-grow:<?=$k?:1?>;border-radius:<?=$x?'0 0 4px 4px':'4px'?>"></div><?php endif ?>
              </div>
            </div>
            <?php endfor; ?>
          </div>
          <div class="stats-bar-labels"><?php foreach($names as $n): ?><div><?=h(substr($n,0,3))?></div><?php endforeach; ?></div>
          <div class="stats-blocks">
            <?php foreach($blocks as $block): ?>
            <div class="stats-block">
              <div class="stats-eyebrow stats-block-head"><?=h($block['heading'])?></div>
              <div class="stats-block-items">
                <?php foreach($block['items'] as $item): ?>
                <div class="stats-item">
                  <div><div class="stats-item-label"><?=h($item['label'])?></div><div class="stats-item-note"><?=h($item['note'])?></div></div>
                  <div class="stats-item-value"<?=!empty($item['accent'])?' style="color:'.h($item['accent']).'"':''?>><?=h($item['value'])?></div>
                </div>
                <?php endforeach; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </section>
    </div><?php
}

function render_account_page(array $user): void
{
    $id=(int)$user['studio_id'];
    $v=static fn(string $k,mixed $d=''):mixed=>studio_setting($id,$k,$d);
    $paymentsOn=(bool)$v('payments_enabled',false);
    $provider=(string)$v('payment_provider','PayPal');
    render_app_start($user,'Your studio','account',true,'acct-page');
    ?>
    <div class="dash-head">
      <div>
        <h1>Your studio</h1>
        <p>Your details, and the accounts Museum.Studio connects to.</p>
      </div>
    </div>

    <div class="dash-card">
      <div class="dash-card-title">About you</div>
      <div class="dash-card-sub">This is what appears on certificates, invoices, and your storefront.</div>
      <div class="set-grid2 acct-fields">
        <label>Studio name<input value="<?=h((string)$user['studio_name'])?>" readonly></label>
        <label>Name you exhibit under<input value="<?=h((string)$v('public_artist_name',$user['display_name']))?>" readonly></label>
        <label>Email<input value="<?=h((string)$user['email'])?>" readonly></label>
        <label>Where you are<input value="<?=h(trim(((string)$v('studio_city','')).', '.((string)$v('studio_region','')),', ')?:'Not set yet')?>" readonly></label>
      </div>
      <div class="dash-card-sub acct-note">Change any of these in Settings.</div>
      <a class="set-btn" href="<?=h(drawer_current_url(['settings'=>1,'section'=>'studio']))?>">Open Settings</a>
    </div>

    <div class="acct-connection">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#1a1a19" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M2 9h20M4 5h16a2 2 0 012 2v10a2 2 0 01-2 2H4a2 2 0 01-2-2V7a2 2 0 012-2z"/></svg>
      <div>
        <div class="acct-connection-top"><span><?=h($provider)?></span><span class="acct-pill <?=$paymentsOn?'is-on':'is-off'?>"><i></i><?=$paymentsOn?'Switched on':'Not connected yet'?></span></div>
        <div class="acct-connection-note"><?=$paymentsOn?'Collectors can buy from your site.':'No payment company is connected, so the buy button does not appear.'?></div>
      </div>
      <a class="set-btn" href="<?=h(url('getting-paid'))?>">Manage</a>
    </div>

    <form class="acct-signout" method="post" action="<?=h(url('logout'))?>"><?=csrf_field()?><button class="set-btn" type="submit">Sign out</button></form>
    <?php
    render_app_end();
}

function render_getting_paid_page(array $user, ?array $paymentContext = null): void
{
    $id=(int)$user['studio_id'];
    $paymentContextProvided=$paymentContext!==null;
    $legacyProvider=(string)studio_setting($id,'payment_provider','');
    $providerKey=payment_provider_key_from_label($legacyProvider);
    if($paymentContext===null){
        try{
            $store=new PdoPaymentDepartmentStore(db());
            $paymentContext=payment_department_initialize_legacy_context($store,$user,payment_environment_for_studio($id),gmdate('Y-m-d H:i:s'));
        }catch(Throwable $paymentContextFault){
            error_log('Payment context load failed for studio '.$id.': '.get_class($paymentContextFault));
            $paymentContext=[
              'preference'=>['studio_id'=>$id,'selected_provider'=>$providerKey,'active_connection_id'=>null,'checkout_enabled'=>false],
              'connections'=>[], 'connection_unavailable'=>true,
            ];
        }
    }
    $preference=(array)($paymentContext['preference']??[]);
    $connectionUnavailable=!empty($paymentContext['connection_unavailable']);
    $connections=(array)($paymentContext['connections']??[]);
    $taxReadiness=is_array($paymentContext['tax_readiness']??null)
      ?(array)$paymentContext['tax_readiness']
      :(($paymentContextProvided||$connectionUnavailable)?['ready'=>false,'reason_code'=>'business_address_needed']:studio_tax_readiness(db(),$id,new DateTimeImmutable('now',new DateTimeZone('UTC'))));
    $taxModel=payment_department_tax_view_model($taxReadiness);
    $paymentContext=array_replace($paymentContext,$taxModel);
    $taxProfileReady=(bool)$paymentContext['tax_profile_ready'];
    $taxProfileReason=(string)$paymentContext['tax_profile_reason'];
    $providerKey=(string)($preference['selected_provider']??$providerKey);
    $paymentChoiceMade=(bool)studio_setting($id,payment_provider_choice_setting_key(),false)
      &&payment_customer_provider_is_supported($providerKey);
    $activeProviderKey=$paymentChoiceMade?$providerKey:'';
    $provider=$activeProviderKey===''?'':payment_provider_label_from_key($activeProviderKey);
    $selectedConnection=$activeProviderKey!==''&&is_array($connections[$activeProviderKey]??null)?$connections[$activeProviderKey]:null;
    if($selectedConnection!==null && ((int)($selectedConnection['studio_id']??0)!==$id || ($selectedConnection['provider']??'')!==$activeProviderKey))$selectedConnection=null;
    $accountReference=trim((string)($selectedConnection['provider_account_reference']??''));
    $accountLabel=trim((string)($selectedConnection['display_label']??''));
    $environment=function_exists('payment_environment_for_studio')?payment_environment_for_studio($id):(string)($selectedConnection['environment']??'test');
    $liveConnection=($selectedConnection['environment']??$environment)==='live';
    $connectionState=!$paymentChoiceMade?'unselected':($providerKey==='no_checkout'?'no_checkout':(string)($selectedConnection['lifecycle_state']??'selected'));
    $connected=$connectionState==='enabled';
    $artistEnabled=$connected&&(bool)($preference['checkout_enabled']??false)&&$taxProfileReady;
    $providerReady=is_array($selectedConnection)&&payment_connection_can_enable(array_replace($preference,['environment'=>(string)($selectedConnection['environment']??'live')]),$selectedConnection,new DateTimeImmutable('now',new DateTimeZone('UTC')),['ready'=>true,'reason_code'=>'ready']);
    $connectionFresh=$providerReady&&$taxProfileReady;
    $enabled=$artistEnabled&&$connectionFresh;
    $cards=payment_provider_card_models($preference,$connections,$paymentChoiceMade);
    $wantsCheckout=$paymentChoiceMade&&$providerKey!=='no_checkout';
    $taxOn=(bool)studio_setting($id,'collect_tax',true);
    $taxReasonCopy=match($taxProfileReason){
      'business_address_needed'=>'Add the private business address Museum.Studio needs to determine your studio tax state.',
      'address_verification_needed'=>'Your private business address is saved but still needs verification.',
      'address_verification_stale'=>'Your business-address evidence is out of date and must be refreshed.',
      'address_verification_failed'=>'Museum.Studio could not verify the business address. Correct it before enabling checkout.',
      'declared_tax_rate_needed'=>'Enter your tax rate under Settings, Selling. Enter 0 if you do not add tax.',
      default=>'Official government tax data for this studio location must be current before checkout can be enabled.',
    };
    $label=(string)studio_setting($id,'checkout_label','Acquire');
    $currencyPick=(string)($user['currency_code']??'USD');
    $sellingComplete=array_key_exists('selling_complete',$paymentContext)?(bool)$paymentContext['selling_complete']:($connectionUnavailable||!function_exists('studio_selling_status')?true:studio_selling_status(db(),$id,(string)($user['country_code']??'US'))['complete']);
    $blurbs=[
      'PayPal'=>'Collectors pay with their PayPal balance or a card.',
      ''=>'Collect payment yourself through Venmo, bank transfer, Zelle, MobilePay or another method.',
    ];
    $providerSummary=$paymentChoiceMade
      ?($blurbs[$provider]??'')
      :'Nothing is active yet. Choose one option below, then save your choice.';
    render_app_start($user,'Payments','getting-paid',true,'paid-page');
    ?>
    <div class="dash-head paid-head">
      <div>
        <h1>Payments<?=help_mark('Choose your payment company, connect your own account, then turn checkout on. Selected means your choice is saved. It does not mean an account is connected or accepting payments. Check the account and checkout status below.')?></h1>
        <p class="paid-intro">Money goes from the collector straight into your own account with whichever payment company you use. Museum.Studio never touches it.</p>
      </div>
    </div>

    <form class="paid-form" method="post" action="<?=h(url('getting-paid'))?>" data-saved-provider="<?=h($paymentChoiceMade?($providerKey==='no_checkout'?'No checkout at all':$provider):'') ?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save">
      <fieldset class="studio-plan-fields">
      <?php // Owner decision 15 Oct 2026: no password box on the page. Choosing a payment company (not No Cards), or connecting or disconnecting, asks for it in a pop-up.
      $needsPassword=!function_exists('security_step_up_is_recent')||!security_step_up_is_recent($_SESSION);
      if($needsPassword):?><dialog class="sale-refund-dialog sales-form-dialog paid-password-dialog" id="payment-password" aria-labelledby="payment-password-title"><div class="sales-manual sales-form-body">
        <button class="sale-refund-close" type="button" data-dialog-close aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        <h2 id="payment-password-title">Confirm with your Studio password</h2>
        <p class="sale-manual-note">Payment accounts handle real money, so we check it is you before you connect or change one.</p>
        <label class="paid-password-field" for="payment-password-field">Studio password</label>
        <div class="field-with-eye paid-password-eye"><input id="payment-password-field" type="password" name="current_password" autocomplete="current-password" data-payment-password><button type="button" class="field-eye" data-payment-eye aria-label="Show password" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true" data-eye-open><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg><svg viewBox="0 0 24 24" aria-hidden="true" data-eye-shut hidden><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg></button></div>
        <div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>Go back</button><button class="button button--primary" type="button" data-payment-password-continue>Continue</button></div>
      </div></dialog><?php endif?>
      <div class="dash-card">
        <div class="paid-card-head">
          <div class="dash-card-title">1. Choose your payment company<?=help_mark('Choose PayPal or No Cards. Save your choice, then connect your own account in step 2. Choosing a card does not connect an account or switch on payments.')?></div>
          <span class="dash-card-sub paid-oneat">One at a time. You can switch whenever you like.</span>
        </div>
        <div class="dash-card-sub paid-blurb"><?=h($providerSummary)?></div>
        <div class="paid-providers">
          <?php foreach($cards as $card): $p=(string)$card['label'];$on=(bool)$card['selected'];$badge=(string)$card['badge']; ?>
          <label class="paid-provider<?=$on?' is-on':' is-inactive'?>">
            <input type="radio" name="provider" value="<?=h($p)?>"<?=$on?' checked':''?><?=$card['key']!=='no_checkout'?' data-needs-password':''?>>
            <span class="paid-provider-top"><span><?=h($card['key']==='no_checkout'?'No Cards':$p)?></span><span class="paid-badge<?=$on?' is-on':''?>"><?=h($badge)?></span></span>
            <span class="paid-provider-note"><?=h($card['key']==='no_checkout'?$blurbs['']:($blurbs[$p]??''))?></span>
          </label>
          <?php endforeach ?>
        </div>
        <p class="paid-next-note">Already have an account? Choose its company, save your choice, then connect that account below.</p>
        <div class="paid-choice-actions"><button class="set-btn set-btn--primary" type="submit" formnovalidate name="save_provider_only" value="1" data-save-provider>Save and continue</button><span class="paid-next-note" data-provider-change role="status" hidden>Save this choice to see its account. Checkout switches off when you change company.</span></div>
        <div class="paid-foot"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v-5M12 8h.01M12 22a10 10 0 100-20 10 10 0 000 20z"/></svg>Sales you have already made stay exactly as they are if you switch. Only new checkouts use the new company.</div>
      </div>

      <?php if($connectionUnavailable): ?><p class="paid-mode-note" role="alert">Museum.Studio cannot check your payment connection right now. Reload this page before making changes. Your saved payment account has not been changed.</p><?php endif ?>
      <fieldset class="paid-connection-controls" data-connection-controls<?=$connectionUnavailable?' disabled data-connection-unavailable="true"':''?>>
      <?php if($wantsCheckout): ?>
      <section class="dash-card paid-account" aria-labelledby="paid-account-title">
        <div class="paid-card-head"><div class="dash-card-title" id="paid-account-title">2. Connect your <?=h($provider)?> account</div></div>
        <?php if($connected): ?>
          <p class="paid-next-note">This is the PayPal account saved for this studio. Check that it is the account you want to receive payments.</p>
          <dl class="paid-account-details"><div><dt>Client ID</dt><dd><?=h(payment_paypal_client_id_shown((string)($selectedConnection['capabilities']['client_id_hint']??'')))?></dd></div><div><dt>Last checked</dt><dd><?=h((string)($selectedConnection['last_checked_at']??'Not checked yet'))?> UTC</dd></div></dl>
          <p class="paid-next-note">Wrong account? Use Disconnect PayPal below, then connect the correct one. Your past sales stay saved.</p>
        <?php else: ?>
          <?php if($connectionState==='restricted'): ?><p class="paid-mode-note"><?=h((string)($selectedConnection['restriction_message']??''))?></p><?php endif ?>
          <p class="paid-next-note">Money goes straight into the PayPal account that owns these two codes.</p>
          <div class="set-grid2 paid-fields">
            <label>Client ID<input name="paypal_client_id" type="text" autocomplete="off" spellcheck="false" maxlength="256" value=""></label>
            <label>Secret<input name="paypal_secret" type="password" autocomplete="new-password" spellcheck="false" maxlength="512" value=""><span class="paid-next-note">PayPal shows it as Secret key 1.</span></label>
          </div>
          <button class="set-btn set-btn--primary" type="submit" formmethod="post" formaction="<?=h(url('payment-connect-paypal'))?>" formnovalidate data-needs-password>Connect PayPal</button>
          <details class="setup-advanced">
            <summary>Where do I find these?</summary>
            <ol class="setup-note">
              <li>You need a PayPal Business account. A personal account can be changed to Business for free inside PayPal.</li>
              <li>Go to developer.paypal.com, choose Log in to Dashboard and sign in with your normal PayPal email and password.</li>
              <li>At the top left there is a small switch that says Sandbox and Live. Choose Live.</li>
              <li>In the menu on the left, open Apps &amp; Credentials. Choose Create App at the top right, type any name, such as your studio's name, and choose Create App.</li>
              <li>The page that opens shows Client ID and Secret key 1. Use the small copy button beside each one and paste them into the two boxes here.</li>
            </ol>
          </details>
          <?php $paypalAiQuestion='I am connecting my own PayPal Business account to an app called Museum.Studio on my own website. It asks for a PayPal Client ID and Secret. Walk me through getting the Live Client ID and Secret from developer.paypal.com, one step at a time. Ask me what I see on my screen if you need to. Never ask me to paste my Secret to you.'; ?>
          <details class="setup-advanced setup-ai">
            <summary>Not sure how? Ask your own AI</summary>
            <p class="setup-note">Copy this question into the AI you already use, such as Claude or ChatGPT. It will walk you through it, step by step.</p>
            <p class="setup-ai-question"><?=h($paypalAiQuestion)?></p>
            <button class="button button--secondary" type="button" data-copy-text="<?=h($paypalAiQuestion)?>">Copy the question</button>
          </details>
        <?php endif ?>
      </section>
      <?php endif ?>
      <?php if($connectionUnavailable): ?>
      <div class="paid-state"><div><div class="paid-state-title">Account status unavailable</div><div class="paid-state-note">Museum.Studio cannot confirm whether checkout is on or off right now. Reload this page to get the current status.</div></div></div>
      <?php elseif(!$paymentChoiceMade): ?>
      <div class="paid-state">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#8a7966" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 17v-5M12 8h.01M12 22a10 10 0 100-20 10 10 0 000 20z"/></svg>
        <div>
          <div class="paid-state-title">No checkout choice yet</div>
          <div class="paid-state-note">Choose a company above and select Save and continue. Until then, nobody can be charged and collectors can still inquire about your work.</div>
        </div>
      </div>
      <?php elseif(!$wantsCheckout): ?>
      <div class="paid-state is-live">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#6b7f66" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
        <div>
          <div class="paid-state-title">Collectors will email you</div>
          <div class="paid-state-note">Every work shows Inquire about this work instead of a buy button, and the message reaches you with the title already filled in. Nothing here needs connecting. Plenty of artists sell this way and never change it.</div>
        </div>
      </div>
      <?php else: ?>
      <?php if(!$sellingComplete):?>
      <div class="dash-card paid-next" data-selling-needed>
        <div class="dash-card-title">Finish Selling in Settings</div>
        <p class="paid-next-note">Fill in the boxes marked Required under Settings, Selling. Then you can turn on the Buy button. Collectors can still inquire meanwhile.</p>
        <a class="set-btn set-btn--primary" href="<?=h(url('getting-paid',['settings'=>1,'section'=>'selling']))?>">Open Selling</a>
      </div>
      <?php elseif(!$taxProfileReady):?>
      <div class="dash-card paid-next" data-tax-readiness="<?=h($taxProfileReason)?>">
        <div class="dash-card-title">Sales tax setup must be completed</div>
        <p class="paid-next-note"><?=h($taxReasonCopy)?> Your payment connections and test evidence are unchanged, and collectors can still inquire.</p>
        <a class="set-btn set-btn--primary" href="<?=h(url('getting-paid',['settings'=>1,'section'=>'selling']))?>">Open Selling</a>
      </div>
      <?php endif?>
      <div class="paid-state<?=$connected&&$enabled?' is-live':''?>">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="<?=$connected?'#6b7f66':'#8a7966'?>" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?=$connected?'M20 6L9 17l-5-5':'M12 17v-5M12 8h.01M12 22a10 10 0 100-20 10 10 0 000 20z'?>"/></svg>
        <div>
          <div class="paid-state-title"><?=h($connected?(!$taxProfileReady?'Sales tax setup is blocking checkout':($enabled?'Checkout is switched on':'PayPal is connected, checkout is switched off')):($connectionState==='disconnect_pending'?'Disconnect pending':($connectionState==='restricted'?'Connection needs attention':'PayPal is not connected')))?></div>
          <div class="paid-state-note"><?=h($connected?(!$taxProfileReady?$taxReasonCopy.' Your provider connection remains intact.':($enabled?'Collectors can buy from your site.':'PayPal is connected. Customers cannot pay until you complete step 3 and save.')):($connectionState==='disconnect_pending'?'Checkout is off. Select Disconnect PayPal again to finish.':($connectionState==='restricted'?(string)($selectedConnection['restriction_message']??'Connect PayPal again before checkout can be turned on.'):'Nothing here can charge a collector yet. Your works still show and people can still inquire.')))?></div>
        </div>
      </div>

      <?php if(is_array($selectedConnection)&&!in_array($connectionState,['selected','disconnected'],true)):?>
      <div class="dash-card paid-disconnect">
        <div class="dash-card-title"><?=$connectionState==='disconnect_pending'?'Finish disconnecting PayPal':'Disconnect PayPal'?></div>
        <p class="paid-next-note">Disconnecting removes the two codes from this site and turns checkout off. Existing sales stay saved. To close the app in PayPal as well, delete it at developer.paypal.com.</p>
        <?php if($connected):?><button class="set-btn" type="submit" formmethod="post" formaction="<?=h(url('payment-refresh-connection'))?>" formnovalidate>Check connection</button><?php endif?>
        <button class="set-btn set-btn--danger" type="submit" formmethod="post" formaction="<?=h(url('payment-disconnect'))?>" formnovalidate data-destructive="disconnect-payment" data-needs-password>Disconnect PayPal</button>
      </div>
      <?php endif?>

      <?php endif ?>

      <div class="dash-card">
        <div class="dash-card-title"><?=$wantsCheckout?'3. Turn on the Buy button':'Your payment preferences'?></div>
        <?php if($wantsCheckout && $connected && $accountReference!=='' && !$artistEnabled): ?><label class="paid-confirm"><input type="checkbox" name="confirmed_payment_account" value="<?=h(hash('sha256',$providerKey.':'.($selectedConnection['environment']??'').':'.$accountReference))?>"><span>I confirm that the <?=h($provider)?> account shown above is the account I want to receive payments.</span></label><?php endif ?>
        <div class="paid-toggles">
          <?php $sellingLock=$wantsCheckout&&!$sellingComplete&&!$artistEnabled; ?>
          <?=setting_toggle('payments_enabled',$artistEnabled,'Collectors can buy directly from my website',$sellingLock?'Locked until Selling in Settings is finished.':(!$taxProfileReady?($taxProfileReason==='declared_tax_rate_needed'?'Locked until you enter your tax rate under Settings, Selling.':'Locked until sales tax from your business address is verified.'):($connected?'Turn this off and your works still show, but the buy button disappears.':'Connect and confirm your PayPal account above before turning this on.')),$sellingLock||!$connectionFresh,'This controls whether eligible works show a live purchase button. Settings, Selling and the connected PayPal account must be ready before it can be switched on.')?>
        </div>
        <div class="set-grid2 paid-fields">
          <label>Collector button text <?=field_help('The words shown on the purchase button beside an available work, for example Acquire or Buy this work. This changes the label only, not how checkout works.','Where does this text appear?')?><input name="checkout_label" value="<?=h($label)?>"></label>
        </div>

      </div>

      <button class="people-save paid-save" type="submit">Save payment preferences</button>
      </fieldset>
      </fieldset>
    </form>
    <script src="<?=h(function_exists('asset_url')?asset_url('assets/payment-password.js'):'assets/payment-password.js')?>" defer></script>
    <?php
    render_app_end();
}

function render_lookbooks_page(array $user): void
{
    $studioId=(int)$user['studio_id'];$currency=(string)$user['currency_code'];
    $bookId=(int)($_GET['id']??0);
    $q=db()->prepare('SELECT l.*,(SELECT COUNT(*) FROM lookbook_items li WHERE li.lookbook_id=l.id) item_count FROM lookbooks l WHERE l.studio_id=:s ORDER BY l.created_at DESC,l.id DESC');
    $q->execute(['s'=>$studioId]);$books=$q->fetchAll();
    $book=null;foreach($books as $b)if((int)$b['id']===$bookId)$book=$b;

    $cardThumbs=[];
    if($books){
        $ti=db()->prepare('SELECT li.lookbook_id,im.storage_path FROM lookbook_items li JOIN artwork_images im ON im.artwork_id=li.artwork_id AND im.sort_order=0 WHERE li.lookbook_id IN ('.implode(',',array_map('intval',array_column($books,'id'))).') ORDER BY li.sort_order');
        $ti->execute();
        foreach($ti->fetchAll() as $row){
            $lid=(int)$row['lookbook_id'];
            if(!isset($cardThumbs[$lid]))$cardThumbs[$lid]=(string)$row['storage_path'];
        }
    }

    if(!$book){
        render_app_start($user,'Lookbooks','lookbooks',true,'lb-page');
        ?>
        <div class="dash-head">
          <div>
            <h1>Lookbooks<?=help_mark('A private selection of works made for one person or one show. You pick the works, add a line or two, and send it as a link or a PDF. It never appears on your website and nobody finds it by searching.')?></h1>
            <p><?=count($books)?count($books).' lookbook'.(count($books)===1?'':'s').' so far.':'Nothing here yet. Make one for a collector or a show.'?></p>
          </div>
          
          <details class="lb-new"><summary class="dash-add" data-lookbook-new><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>New lookbook</summary>
            <form class="lb-new-form" method="post" action="<?=h(url('lookbooks'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="create">
              <label>Name <?=field_help('The title shown on the cover of the shared lookbook and PDF. It also helps you find this lookbook again.','Who sees this name?')?><input name="name" required placeholder="For Margit Halvorsen, autumn selection"></label>
              <label>Introduction <?=field_help('A short note explaining why you chose these works. It appears near the beginning of the shared link and PDF, so write it for the recipient.','Where does this introduction appear?')?><textarea name="introduction" rows="3" placeholder="Why you chose these works for this person."></textarea></label>
              <button class="people-save" type="submit">Create lookbook</button>
            </form>
          </details>
          
        </div>
        <div class="lb-grid">
          <?php foreach($books as $b): $live=$b['status']==='published'; ?>
          <a class="lb-card" href="<?=h(url('lookbooks',['id'=>(int)$b['id']]))?>">
            <span class="lb-card-image"><?php $thumb=$cardThumbs[(int)$b['id']]??null;if($thumb):?><img src="<?=h(public_versioned_image_url($thumb))?>" alt=""><?php endif?></span>
            <span class="lb-card-body">
              <span class="lb-card-name"><?=h($b['name'])?></span>
              <span class="lb-card-meta"><i class="<?=$live?'is-live':'is-draft'?>"></i><?=(int)$b['item_count']?> work<?=(int)$b['item_count']===1?'':'s'?>, <?=h($live?t('lookbooks.card.live','live'):t('lookbooks.card.not_live','not live'))?></span>
            </span>
          </a>
          <?php endforeach ?>
          <?php if(!$books): ?><div class="lb-empty">No lookbooks yet.</div><?php endif ?>
        </div>
        <?php
        render_app_end();
        return;
    }

    $tab=(string)($_GET['tab']??'works');if(!in_array($tab,['works','look','share'],true))$tab='works';
    $items=lookbook_selected_works($studioId,$bookId);
    $chosen=array_map(static fn(array $r):int=>(int)$r['id'],$items);
    $all=studio_artwork_choices($studioId);
    $available=array_values(array_filter($all,static fn(array $a):bool=>!in_array((int)$a['id'],$chosen,true)));
    $live=$book['status']==='published';
    $hasCollectorWorks=lookbook_collector_works($items)!==[];
    $canShare=$live&&$hasCollectorWorks;
    $savedNotice=$_SESSION['lookbook_share_saved']??null;
    if (is_array($savedNotice) && (int)($savedNotice['id']??0)===$bookId) unset($_SESSION['lookbook_share_saved']);
    else $savedNotice=null;
    $shareUrl=lookbook_share_url($studioId,(string)$book['public_token']);
    // The email the person gets, shown as a page to the signed-in artist (issue #710): the card's opening message, as Send writes it.
    if($tab==='share'&&isset($_GET['email_preview'])&&$canShare){echo lookbook_email_html($studioId,$book,lookbook_default_message($user,$book,$shareUrl),$shareUrl);return;}
    render_app_start($user,(string)$book['name'],'lookbooks',true,'lb-page lb-edit');
    ?>
    <div class="lb-header">
      <div class="lb-header-top">
        <div class="lb-header-left">
          <a class="lb-back" href="<?=h(url('lookbooks'))?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg>All lookbooks</a>
          <div class="lb-title-row">
            <h1><?=h($book['name'])?></h1>
            <span class="lb-status <?=$live?'is-live':'is-draft'?>"><?=h($live?t('lookbooks.badge.live','Live'):t('lookbooks.badge.not_live','Not live'))?></span>
          </div>
        </div>
        <div class="lb-header-actions">
          <a class="set-btn" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'look','cover'=>1]))?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-2.83 2.83-.06-.06A1.7 1.7 0 0 0 15 19.4a1.7 1.7 0 0 0-1 .6 1.7 1.7 0 0 0-.4 1.1V21H9.6v-.1A1.7 1.7 0 0 0 8.5 19.4a1.7 1.7 0 0 0-1.88.34l-.06.06-2.83-2.83.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-.6-1 1.7 1.7 0 0 0-1.1-.4H3V9.6h.1A1.7 1.7 0 0 0 4.6 8.5a1.7 1.7 0 0 0-.34-1.88l-.06-.06 2.83-2.83.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-.6 1.7 1.7 0 0 0 .4-1.1V3h4v.1A1.7 1.7 0 0 0 15.5 4.6a1.7 1.7 0 0 0 1.88-.34l.06-.06 2.83 2.83-.06.06A1.7 1.7 0 0 0 19.4 9c.4.25.73.6.94 1 .14.31.2.65.2 1v1c0 .35-.06.69-.2 1-.21.4-.54.75-.94 1Z"/></svg>General settings</a>
          <a class="set-btn" target="_blank" rel="noopener" href="<?=h(public_studio_link('public-lookbook',['token'=>$book['public_token'],'preview'=>1]))?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zM12 15a3 3 0 100-6 3 3 0 000 6z"/></svg>Preview it</a>
          <a class="lb-send" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'share']))?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12v7a1 1 0 001 1h14a1 1 0 001-1v-7M12 3v12M8 7l4-4 4 4"/></svg>Send it</a>
        </div>
      </div>
      <nav class="lb-tabs">
        <a class="<?=$tab==='works'?'is-active':''?>" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'works']))?>">Works <span><?=count($items)?></span></a>
        <a class="<?=$tab==='look'?'is-active':''?>" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'look']))?>">How it looks</a>
        <a class="<?=$tab==='share'?'is-active':''?>" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'share']))?>">Send it</a>
      </nav>
    </div>

    <div class="lb-body">
    <?php if($tab==='works'): ?>
      <div class="lb-works-head">
        <div><?=count($items)?count($items).' work'.(count($items)===1?'':'s').' in the order they will be seen. Drag a card to change it.':'Pick the works you want this person to see.'?></div>
        <?php if($items && !$available): ?>
        <span class="lb-all-in">Every work in your catalog is already in here.</span>
        <?php endif ?>
        <?php if($available && $items): ?>
        <a class="lb-add" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'works','picker'=>1]))?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>Add works</a>
        <?php endif ?>
      </div>
      <?php if(!$items): ?>
      <div class="lb-nothing">
        <div class="lb-nothing-title">Nothing in here yet</div>
        <div class="lb-nothing-note">Pick the works you want this person to see.</div>
        <a class="lb-add lb-nothing-add" href="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'works','picker'=>1]))?>"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>Choose works</a>
      </div>
      <?php else: ?>
      <div class="lb-works" data-lb-sort>
        <?php foreach($items as $n=>$w): ?>
        <div class="lb-work" data-lb-item data-artwork-id="<?=(int)$w['id']?>">
          <div class="lb-work-image">
            <?php if(!empty($w['primary_image'])): ?><img src="<?=h(public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''))?>" alt=""><?php endif ?>
            <span class="lb-work-pos" data-lb-pos><?=$n+1?></span>
            <form method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'works']))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="remove-item"><input type="hidden" name="lookbook_id" value="<?=$bookId?>"><input type="hidden" name="return_tab" value="works"><input type="hidden" name="artwork_id" value="<?=(int)$w['id']?>">
              <button class="lb-work-remove" type="submit" title="Take it out" aria-label="Remove <?=h($w['title'])?> from this Lookbook" data-delete-label="<?=h($w['title'])?> from this Lookbook"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></button>
            </form>
          </div>
          <div class="lb-work-body">
            <div>
              <div class="lb-work-title"><?=h($w['title'])?></div>
              <?php if(lookbook_sample_hidden($w)): ?><div class="lb-work-line">Sample, not sent to collectors</div><?php endif ?>
               <div class="lb-work-line"><?=h($w['inventory_id'].' · '.trim((string)$w['year_created'].' '.(string)$w['medium_materials']))?></div>
            </div>
            <span class="lb-work-grip" aria-hidden="true" title="Drag to change the order"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><circle cx="8" cy="6" r="1.6"/><circle cx="16" cy="6" r="1.6"/><circle cx="8" cy="12" r="1.6"/><circle cx="16" cy="12" r="1.6"/><circle cx="8" cy="18" r="1.6"/><circle cx="16" cy="18" r="1.6"/></svg></span>
          </div>
        </div>
        <?php endforeach ?>
      </div>
      <form class="lb-order" method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'works']))?>" data-lb-order-form><?=csrf_field()?><input type="hidden" name="module_action" value="reorder"><input type="hidden" name="lookbook_id" value="<?=$bookId?>"><input type="hidden" name="return_tab" value="works"><input type="hidden" name="item_order" data-lb-order-value value="<?=h(implode(',',$chosen))?>">
        <span>You changed the order.</span>
        <button class="people-save" type="submit">Save the new order</button>
      </form>
      <?php endif ?>

      <?php if(isset($_GET['picker'])):
        $closeHref=url('lookbooks',['id'=>$bookId,'tab'=>'works']);
        $q=db()->prepare("SELECT a.id,a.inventory_id,a.title,a.year_created,a.medium_materials,i.storage_path primary_image FROM artworks a LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0 WHERE a.studio_id=:s AND a.deleted_at IS NULL ORDER BY a.created_at DESC,a.id DESC");
        $q->execute(['s'=>$studioId]);$pickable=$q->fetchAll();
      ?>
      <a class="drawer-veil" href="<?=h($closeHref)?>" aria-label="Close" data-drawer-close tabindex="-1"></a>
      <aside class="drawer-panel lb-picker" role="dialog" aria-modal="true" aria-labelledby="lb-picker-title" data-drawer="picker">
        <header class="lb-picker-head">
          <div class="lb-picker-titlerow">
            <div><h1 id="lb-picker-title">Add works</h1><p data-picker-count><?=count($pickable)?> work<?=count($pickable)===1?'':'s'?> in your catalog</p></div>
            <a class="drawer-close-round" href="<?=h($closeHref)?>" aria-label="Close" data-drawer-close><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></a>
          </div>
          <div class="lb-picker-search">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="#9c968d" stroke-width="1.8" stroke-linecap="round"><path d="M21 21l-4.3-4.3M11 19a8 8 0 100-16 8 8 0 000 16z"/></svg>
            <input type="search" placeholder="Search your works" data-picker-search>
          </div>
        </header>
        <form class="lb-picker-form" method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'works']))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="add-items"><input type="hidden" name="lookbook_id" value="<?=$bookId?>">
          <div class="lb-picker-grid">
            <?php foreach($pickable as $a): $already=in_array((int)$a['id'],$chosen,true); ?>
            <label class="lb-pick<?=$already?' is-already':''?>" data-pick data-pick-search="<?=h(strtolower((string)$a['title'].' '.(string)$a['inventory_id'].' '.(string)$a['medium_materials']))?>">
              <input type="checkbox" name="artwork_ids[]" value="<?=(int)$a['id']?>"<?=$already?' checked disabled':''?>>
              <span class="lb-pick-image"><?php if(!empty($a['primary_image'])): ?><img src="<?=h(public_versioned_image_url((string)$a['primary_image'],$a['updated_at']??''))?>" alt=""><?php endif ?><span class="lb-pick-tick"><svg viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg></span></span>
              <span class="lb-pick-title"><?=h($a['title'])?></span>
              <span class="lb-pick-meta"><?=h($a['inventory_id'])?> · <?=$already?'Already in this lookbook':h((string)$a['year_created'])?></span>
            </label>
            <?php endforeach ?>
          </div>
          <div class="lb-picker-foot">
            <span data-picker-selected>Nothing selected</span>
            <div><a class="set-btn" href="<?=h($closeHref)?>" data-drawer-close>Cancel</a><button class="lb-add" type="submit">Add selected</button></div>
          </div>
        </form>
      </aside>
      <?php endif ?>

    <?php elseif($tab==='look'): ?>
      <form class="lb-look" method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'look']))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save"><input type="hidden" name="lookbook_id" value="<?=$bookId?>"><input type="hidden" name="return_tab" value="look"><input type="hidden" name="name" value="<?=h($book['name'])?>"><?php if($live):?><input type="hidden" name="published" value="1"><?php endif?>
        <div class="lb-look-main">
          <div class="dash-card">
            <div class="dash-card-title">A short introduction</div>
            <textarea name="introduction" rows="4" placeholder="Why you chose these works for this person."><?=h((string)$book['introduction'])?></textarea>
            <div class="dash-card-sub lb-note">Optional. It sits under your name on the first page.</div>
          </div>
          <div class="dash-card">
            <div class="dash-card-title">Show under each work</div>
            <div class="dash-card-sub">Leave the price off if you would rather discuss it.</div>
            <div class="lb-chips">
              <?php foreach([['show_price','Price'],['show_size','Size'],['show_medium','What it is made of'],['show_description','The caption']] as [$k,$lbl]): $on=(int)$book[$k]===1; ?>
              <label class="lb-chip<?=$on?' is-on':''?>"><input type="checkbox" name="<?=h($k)?>"<?=$on?' checked':''?>><svg class="lb-chip-tick lb-chip-tick--on" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg><svg class="lb-chip-tick lb-chip-tick--off" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="12" cy="12" r="9"/></svg><?=h($lbl)?></label>
              <?php endforeach ?>
            </div>
          </div>
          <div class="dash-card">
            <div class="dash-card-title">How the words look</div>
            <div class="dash-card-sub">Applies to the introduction and the caption under each work.</div>
            <div class="set-segment lb-bodystyle">
              <?php foreach(['serif'=>'Elegant serif','plain'=>'Plain'] as $k=>$lbl): $bon=(string)($book['body_style']??'serif')===$k; ?>
              <label class="<?=$bon?'is-on':''?>"><input type="radio" name="body_style" value="<?=h($k)?>"<?=$bon?' checked':''?>><?=h($lbl)?></label>
              <?php endforeach ?>
            </div>
          </div>
          <div class="dash-card">
            <div class="dash-card-title">How they reach you</div>
            <div class="set-grid2 lb-contact">
              <label>Name shown<input name="contact_name" value="<?=h((string)($book['contact_name']?:$user['studio_name']))?>"></label>
              <label>Email<input name="contact_email" value="<?=h((string)($book['contact_email']?:$user['email']))?>"></label>
              <label>Phone<input name="contact_phone" value="<?=h((string)$book['contact_phone'])?>" data-phone placeholder="212-555-0100"></label>
              <label>Closing line <?=field_help('The final sentence shown with your contact details, for example an invitation to reply or arrange a studio visit. It appears in the shared lookbook.','Where does this line appear?')?><input name="closing_line" value="<?=h((string)($book['closing_line']?:'Happy to arrange a studio visit.'))?>"></label>
            </div>
          </div>
          <button class="people-save lb-save" type="submit">Save and keep editing</button>
        </div>
        <aside class="lb-preview">
          <div class="lb-preview-head"><span>Rough idea of the first page</span><a target="_blank" rel="noopener" href="<?=h(public_studio_link('public-lookbook',['token'=>$book['public_token'],'preview'=>1]))?>">Open the real preview</a></div>
          <div class="lb-preview-body">
            <div class="lb-preview-sheet">
              <div class="lb-preview-studio"><?=h($user['studio_name'])?></div>
              <div class="lb-preview-title"><?=h($book['name'])?></div>
              <div class="lb-preview-intro"><?=h((string)$book['introduction'])?></div>
              <div class="lb-preview-grid">
                <?php foreach(array_slice($items,0,4) as $w): ?>
                <div>
                  <div class="lb-preview-image"><?php if(!empty($w['primary_image'])): ?><img src="<?=h(public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''))?>" alt=""><?php endif ?></div>
                  <div class="lb-preview-work"><?=h($w['title'])?></div>
                  <?php if(lookbook_sample_hidden($w)): ?><div class="lb-preview-meta">Sample, not sent to collectors</div><?php endif ?>
                  <div class="lb-preview-meta"><?=h((int)$book['show_price']?format_money((int)$w['price_minor'],(string)$w['currency_code']):(string)$w['year_created'])?></div>
                </div>
                <?php endforeach ?>
              </div>
            </div>
          </div>
        </aside>
      </form>

      <?php if(isset($_GET['cover'])): $closeHref=url('lookbooks',['id'=>$bookId,'tab'=>'look']);
        $names=(string)($book['cover_names']??'')?:(string)$user['display_name'];
        $kind=(string)($book['cover_footer_kind']??'text');
        $orientation=(string)($book['orientation']??'portrait');
        $coverOn=(int)($book['cover_enabled']??1)===1; ?>
      <a class="drawer-veil" href="<?=h($closeHref)?>" aria-label="Close" data-drawer-close tabindex="-1"></a>
      <aside class="drawer-panel lb-cover-drawer" role="dialog" aria-modal="true" aria-labelledby="lb-cover-title" data-drawer="cover">
        <header class="lb-picker-head">
          <div class="lb-picker-titlerow">
            <div><h1 id="lb-cover-title">General settings</h1><p>What this lookbook is called, and what a collector sees before the works.</p></div>
            <a class="drawer-close-round" href="<?=h($closeHref)?>" aria-label="Close" data-drawer-close><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></a>
          </div>
        </header>
        <form class="lb-cover-form" method="post" enctype="multipart/form-data" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'look']))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="cover"><input type="hidden" name="lookbook_id" value="<?=$bookId?>"><input type="hidden" name="return_tab" value="look">
          <div class="lb-cover-body">
            <div class="dash-card">
              <div class="dash-card-title">Name of this lookbook</div>
              <div class="dash-card-sub">Shown on the cover of the shared lookbook and PDF.</div>
              <input name="name" required value="<?=h((string)$book['name'])?>" placeholder="For Margit Halvorsen, autumn selection">
            </div>

            <div class="dash-card">
              <div class="dash-card-title">Shape of the whole lookbook</div>
              <div class="dash-card-sub">Every page uses this, including the PDF.</div>
              <div class="set-segment lb-orient">
                <?php foreach(['portrait'=>'Portrait','landscape'=>'Landscape'] as $k=>$lbl): $on=$orientation===$k; ?>
                <label class="<?=$on?'is-on':''?>"><input type="radio" name="orientation" value="<?=h($k)?>"<?=$on?' checked':''?>><?=h($lbl)?></label>
                <?php endforeach ?>
              </div>
            </div>

            <div class="dash-card">
              <?=setting_toggle('cover_enabled',$coverOn,'Start with a front page','Turn this off and the lookbook opens straight into the works.')?>
            </div>

            <div class="dash-card">
              <div class="dash-card-title">Name in the middle</div>
              <div class="dash-card-sub">One name, or one per line for a show with several artists.</div>
              <textarea name="cover_names" rows="3" placeholder="Artist name"><?=h($names)?></textarea>
            </div>

            <div class="dash-card">
              <div class="dash-card-title">In the footer</div>
              <div class="dash-card-sub">A gallery usually puts its logo here. Without one, plain words work just as well.</div>
              <div class="set-segment lb-footkind">
                <?php foreach(['logo'=>'A logo','text'=>'Words','none'=>'Nothing'] as $k=>$lbl): $on=$kind===$k; ?>
                <label class="<?=$on?'is-on':''?>"><input type="radio" name="cover_footer_kind" value="<?=h($k)?>"<?=$on?' checked':''?>><?=h($lbl)?></label>
                <?php endforeach ?>
              </div>
              <div class="lb-cover-fields">
                <label>Words in the footer<input name="cover_footer_text" value="<?=h((string)($book['cover_footer_text']??''))?>" placeholder="<?=h((string)$user['studio_name'])?>"></label>
                <label>Logo<input type="file" name="cover_logo" accept="image/png,image/jpeg,image/webp"><small>PNG, JPG or WebP. It sits small and centered in the footer.</small></label>
                <?php if(!empty($book['cover_logo_path'])): ?>
                <div class="lb-cover-logo"><img src="<?=h((string)$book['cover_logo_path'])?>" alt="Current logo"><label class="lb-cover-remove"><input type="checkbox" name="remove_logo" data-delete-label="the logo in Lookbook <?=h($book['name'])?>">Remove this logo</label></div>
                <?php endif ?>
              </div>
            </div>
          </div>
          <div class="lb-picker-foot">
            <span>Saved to this lookbook only.</span>
            <div><a class="set-btn" href="<?=h($closeHref)?>" data-drawer-close>Cancel</a><button class="lb-add" type="submit">Save settings</button></div>
          </div>
        </form>
      </aside>
      <?php endif ?>

    <?php else: ?>
      <div class="lb-share">
        <?php if(!$hasCollectorWorks): ?><p class="alert alert--notice" role="status">Add your own works before sending this lookbook.</p><?php endif ?>
        <form class="dash-card" method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'share']))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save"><input type="hidden" name="lookbook_id" value="<?=$bookId?>"><input type="hidden" name="name" value="<?=h($book['name'])?>"><input type="hidden" name="introduction" value="<?=h((string)$book['introduction'])?>"><?php foreach(['show_price','show_size','show_medium','show_description'] as $k):?><?php if((int)$book[$k]===1):?><input type="hidden" name="<?=h($k)?>" value="1"><?php endif?><?php endforeach?><input type="hidden" name="body_style" value="<?=h((string)($book['body_style']??'serif'))?>"><input type="hidden" name="contact_name" value="<?=h((string)$book['contact_name'])?>"><input type="hidden" name="contact_email" value="<?=h((string)$book['contact_email'])?>"><input type="hidden" name="contact_phone" value="<?=h((string)$book['contact_phone'])?>"><input type="hidden" name="closing_line" value="<?=h((string)$book['closing_line'])?>">
          <input type="hidden" name="return_tab" value="share">
          <div class="dash-card-title">Is it live?</div>
          <div class="dash-card-sub"><?=h(t('lookbooks.share.not_live_note','A link that is not live shows nothing until you turn it on.'))?></div>
          <?php if($savedNotice!==null): ?><p class="alert alert--success" role="status"><?=$live?'The link is live. You can copy or email it.':'The link is off. Collectors cannot open it.'?></p><?php endif ?>
          <label class="set-toggle"><input type="checkbox" name="published"<?=$live?' checked':''?>><span class="set-toggle-track"><span></span></span><span class="set-toggle-text"><span data-on="The link is live" data-off="The link is off"><?=$live?'The link is live':'The link is off'?></span></span></label>
          <button class="people-save lb-save" type="submit">Save</button>
        </form>
        <div class="dash-card">
          <div class="dash-card-title">A private link</div>
          <div class="dash-card-sub">Anyone with the link can open it. It is unlisted, so nobody finds it by searching.</div>
          <div class="lb-link-row">
            <div class="lb-link" id="lb-link"><?=$canShare?h($shareUrl):($hasCollectorWorks?'Turn the link on below, then save to share it.':'')?></div>
            <button type="button" class="set-btn" data-copy-link<?=$canShare?'':' disabled'?>>Copy</button>
          </div>
        </div>
        <?php $people=studio_contacts((int)$user['studio_id']); ?>
        <form class="dash-card" method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'share']))?>" data-lb-send data-live="<?=$canShare?'1':'0'?>"><?=csrf_field()?><input type="hidden" name="module_action" value="send"><input type="hidden" name="lookbook_id" value="<?=$bookId?>"><input type="hidden" name="return_tab" value="share"><input type="hidden" name="send_key" value="<?=h(bin2hex(random_bytes(12)))?>">
          <div class="dash-card-title"><?=h(t('lookbooks.send.title','Write the email'))?></div>
          <div class="dash-card-sub"><?=h(lookbook_send_line())?></div>
          <div class="lb-email-grid">
            <label><?=h(t('lookbooks.send.who','Who is it for'))?> <?=field_help(t('lookbooks.send.who_help','Choose someone from People, or enter an email address below. Someone who is not in People yet is added, so the conversation has a home in Messages.'),t('lookbooks.send.who_help_title','Who can I send it to?'))?>
              <select id="lb-person"><option value=""><?=h(t('lookbooks.send.choose','Choose a person or enter an email'))?></option><?php foreach($people as $pers): $email=trim((string)$pers['email']); ?><option value="<?=h($email)?>"<?=$email===''?' disabled':''?>><?=h($email===''?t('lookbooks.send.person_no_email','{name} · no email address',['name'=>(string)$pers['name']]):t('lookbooks.send.person','{name} · {email}',['name'=>(string)$pers['name'],'email'=>$email]))?></option><?php endforeach ?></select>
            </label>
            <label><?=h(t('lookbooks.send.address','Email address'))?><input type="email" name="lb_to" id="lb-to" placeholder="name@example.com" value="" required></label>
            <label class="lb-email-subject"><?=h(t('lookbooks.send.subject','Subject'))?><input name="lb_subject" id="lb-subject" maxlength="255" required value="<?=h(trim(((string)$user['studio_name']).', '.$book['name'],', '))?>"></label>
          </div>
          <label class="lb-email-body"><?=h(t('lookbooks.send.message','Message'))?><textarea name="lb_message" id="lb-message" rows="5" maxlength="5000" required><?=h(lookbook_default_message($user,$book,$canShare?$shareUrl:''))?></textarea></label>
          <div class="lb-email-actions">
            <button class="people-save" type="submit" id="lb-send" data-sending="<?=h(t('lookbooks.send.sending','Sending…'))?>"<?=$canShare?'':' disabled'?>><?=h(t('lookbooks.send.send','Send'))?></button>
            <button type="button" class="set-btn" data-copy-message<?=$canShare?'':' disabled'?>><?=h(t('lookbooks.send.copy','Copy the message'))?></button>
          </div>
        </form>
        <form class="dash-card lb-danger" method="post" action="<?=h(url('lookbooks',['id'=>$bookId,'tab'=>'share']))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="delete"><input type="hidden" name="lookbook_id" value="<?=$bookId?>">
          <div class="dash-card-title">Delete this lookbook</div>
          <div class="dash-card-sub">The lookbook and its link go away. Your works are not touched.</div>
          <button class="set-btn set-btn--danger" type="submit" data-delete-label="Lookbook <?=h($book['name'])?>">Delete lookbook</button>
        </form>
        <div class="dash-card">
          <div class="dash-card-title">Or a PDF</div>
          <div class="dash-card-sub">Opens the lookbook and your browser's print dialog. Choose Save as PDF as the destination.</div>
          <?php if($hasCollectorWorks): ?><a class="set-btn" target="_blank" rel="noopener" href="<?=h(public_studio_link('public-lookbook',['token'=>$book['public_token'],'preview'=>1,'print'=>1]))?>">Export as PDF</a><?php else: ?><button type="button" class="set-btn" disabled>Export as PDF</button><?php endif ?>
        </div>
      </div>
    <?php endif ?>
    </div>
    <?php
    render_app_end();
}

function render_storefront_page(array $user): void
{
    $studioId=(int)$user['studio_id'];
    $websiteEditor=in_array($user['role']??'',['owner','admin'],true);
    $websiteSite=$websiteEditor?microsite_owner_site($user):microsite_get(db(),$studioId);
    $workNavigation=$websiteSite?array_column($websiteSite['draft']['navigation'],null,'page')['work']:['label'=>'Work'];
    // Preview this page opens the Work page of the Museum.Studio website.
    $workWebsiteUrl=public_studio_link('public-gallery',['preview'=>1]);
    $paused=(bool)studio_setting($studioId,'gallery_paused',false);
    $message=(string)studio_setting($studioId,'gallery_pause_message','');
    $backOn=(string)studio_setting($studioId,'gallery_back_on','');
    $heading=(string)studio_setting($studioId,'gallery_heading','Available works');
    // Mirror the actual public catalogue, including visible sold works.
    $works=public_artworks($studioId);
    $filters=gallery_filter_state($works,$_GET['kind']??null);
    render_app_start($user,'Your gallery','storefront',true,'gal-page');
    ?>
    <div class="gal-bar">
      <div>
        <div class="gal-bar-title">Your public Work page</div>
      </div>
      <div class="gal-bar-actions">
        <form method="post" action="<?=h(url('gallery'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save">
          <input type="hidden" name="gallery_pause_message" value="<?=h($message)?>">
          <input type="hidden" name="gallery_back_on" value="<?=h($backOn)?>">
          <input type="hidden" name="gallery_heading" value="<?=h($heading)?>">
          <?php if($paused): ?><input type="hidden" name="gallery_paused_off" value="1"><?php else: ?><input type="hidden" name="gallery_paused" value="1"><?php endif ?>
          <button class="gal-pause<?=$paused?' is-paused':''?>" type="submit">
            <span class="set-toggle-track"><span></span></span>
            <span><?=$paused?'Gallery is paused':(($websiteSite && !account_emergency_apply_site(db(),$studioId,$websiteSite)['is_online'])?'Website is offline':'Gallery is live')?></span>
          </button>
        </form>
        <a class="set-btn" href="<?=h(url('artworks'))?>">Change the order</a>
        <a class="gal-open" target="_blank" rel="noopener noreferrer" href="<?=h($workWebsiteUrl)?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 01-1 1H5a1 1 0 01-1-1V7a1 1 0 011-1h5"/></svg>Preview this page</a>
      </div>
    </div>

    <?php if($websiteEditor):?><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-admin.css'))?>"><details class="ms-work-name"><summary>Name in your website menu: <?=h($workNavigation['label'])?></summary><?php microsite_form_start($websiteSite,'work-label','pages');?><label>Name in your website menu<input name="work_label" maxlength="24" required value="<?=h($workNavigation['label'])?>"></label><p>This changes the menu label. Artworks stay managed in Your works. Save this draft, then publish through Website.</p><button class="set-btn" type="submit">Save menu name</button></form></details><?php endif?>
    <?php if($paused): ?>
    <form class="gal-pausepanel" method="post" action="<?=h(url('gallery'))?>"><?=csrf_field()?><input type="hidden" name="module_action" value="save"><input type="hidden" name="gallery_paused" value="1"><input type="hidden" name="gallery_heading" value="<?=h($heading)?>">
      <div class="gal-pausefields">
          <label>What collectors see instead <?=field_help('This replaces the artwork grid while your public gallery is paused. Your works stay published and keep their order, they are simply hidden until you switch the gallery on again.','What does pausing change?')?><input name="gallery_pause_message" value="<?=h($message)?>" placeholder="<?=h(gallery_pause_default_message())?>"></label>
        <label>Back by <?=field_help('An optional public date shown with the pause message. It does not turn the gallery back on automatically.','Does this reopen the gallery automatically?')?> <span>optional</span><input type="date" name="gallery_back_on" value="<?=h($backOn)?>"></label>
        <button class="set-btn" type="submit">Save</button>
      </div>
      <div class="gal-pausenote">Leave the message blank and the default is used. Your works stay exactly as they are while the gallery is paused.</div>
    </form>
    <?php endif ?>

    <div class="gal-sheet">
      <?php if($paused): ?>
      <div class="gal-paused-state">
        <div class="gal-paused-title"><?=h(trim($message)?:gallery_pause_default_message())?></div>
        <?php if($backOn): ?><div class="gal-paused-note">Back by <?=h(studio_format_date('j F Y',(string)$backOn,(int)$user['studio_id']))?></div><?php endif ?>
      </div>
      <?php endif ?>
      <?php if(!$works): ?>
      <div class="gal-empty">Nothing is published and visible yet, so the page would be empty.</div>
      <?php else: ?>
      <?php render_gallery_filters($filters,'gallery'); ?>
      <div class="gal-works" id="gallery-artworks">
        <?php foreach($works as $w): $size=trim(decimal_display($w['height']).' × '.decimal_display($w['width']).' '.$w['dimension_unit']); ?>
        <div class="gal-work" data-gallery-category="<?=h(gallery_filter_category($w))?>"<?= $filters['selected']!=='all'&&$filters['selected']!==gallery_filter_category($w)?' hidden':'' ?>>
          <a class="gal-work-image" target="_blank" rel="noopener" href="<?=h(public_artwork_link($w))?>" aria-label="View artwork: <?=h($w['title'])?>"><?php if(!empty($w['primary_image'])): ?><img src="<?=h(public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''))?>" alt="<?=h($w['title'])?>"><?php endif ?></a>
          <div class="gal-work-title"><?=h($w['title'])?></div>
          <div class="gal-work-meta"><?=h(trim((string)$w['year_created'].', '.$size,', '))?><?php if($w['availability_status']!=='available'):?> · <?=h(ucfirst(str_replace('_',' ',(string)$w['availability_status'])))?><?php endif?></div>
          <a class="gal-work-link" target="_blank" rel="noopener" href="<?=h(public_artwork_link($w))?>">View artwork</a>
        </div>
        <?php endforeach ?>
      </div>
      <?php endif ?>
    </div>
    <?php
    render_app_end();
}
