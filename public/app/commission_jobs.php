<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/*
 * Commissions the artist has landed ("I have a job, bill the deposit").
 *
 * A commission is a sale of a work that does not exist yet, paid in two parts:
 * a deposit before work starts and the balance before shipping. It reuses the
 * existing sale, sale_payments and paperwork records. It is NOT the retired
 * collector-initiated Commission Requests feature (removed 26 Aug 2026), whose
 * dormant tables stay untouched.
 */

const COMMISSION_PAYMENT_METHODS = ['Zelle', 'Check', 'Card', 'Bank transfer', 'Cash', 'Other'];
const COMMISSION_DOCUMENT_TYPES = [
    'deposit-invoice' => 'Deposit invoice',
    'deposit-receipt' => 'Deposit receipt',
    'balance-invoice' => 'Balance invoice',
    'balance-receipt' => 'Balance receipt',
];

/** Money received so far against one commission. */
function commission_paid_minor(int $studioId, int $saleId): int
{
    $query = db()->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM sale_payments WHERE studio_id=:studio_id AND sale_id=:sale_id AND status='received'");
    $query->execute(['studio_id' => $studioId, 'sale_id' => $saleId]);
    return (int) $query->fetchColumn();
}

/** Where the commission stands: deposit due, balance due, or paid in full. */
function commission_state(array $sale, ?int $paidMinor = null): array
{
    $total = (int) $sale['artwork_minor'] + (int) $sale['shipping_minor'] + (int) $sale['tax_minor'];
    $percent = (float) ($sale['commission_deposit_percent'] ?? 50);
    $deposit = (int) round((int) $sale['artwork_minor'] * $percent / 100);
    $paid = $paidMinor ?? commission_paid_minor((int) $sale['studio_id'], (int) $sale['id']);
    $key = $paid >= $total ? 'paid' : ($paid >= $deposit ? 'balance' : 'deposit');
    return [
        'key' => $key,
        'total' => $total,
        'deposit' => $deposit,
        'balance' => max(0, $total - $deposit),
        'paid' => $paid,
        'due' => $key === 'deposit' ? $deposit - $paid : max(0, $total - $paid),
        'percent' => $percent,
    ];
}

function commission_percent_label(float $percent): string
{
    return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.') . '%';
}

/** How collectors can pay this artist. Saved once, used on every invoice. */
function commission_payment_details(int $studioId): array
{
    return [
        'zelle' => trim((string) studio_setting($studioId, 'commission_zelle_to', '')),
        'check_payable' => trim((string) studio_setting($studioId, 'commission_check_payable_to', '')),
    ];
}

function commission_sale_for_update(PDO $pdo, int $studioId, int $saleId): array
{
    $query = $pdo->prepare('SELECT * FROM sales WHERE id=:id AND studio_id=:studio_id FOR UPDATE');
    $query->execute(['id' => $saleId, 'studio_id' => $studioId]);
    $sale = $query->fetch();
    if (!$sale || empty($sale['is_commission'])) throw new InvalidArgumentException('That commission could not be found.');
    return $sale;
}

/** Add a commission: a private draft work, the collector and the agreed terms. */
function handle_commission_create(array $user): void
{
    $studioId = (int) $user['studio_id'];
    $userId = (int) $user['id'];
    $now = gmdate('Y-m-d H:i:s');

    $title = trim((string) ($_POST['commission_title'] ?? ''));
    if ($title === '') throw new InvalidArgumentException('Give the commission a working title. You can change it later.');
    if (mb_strlen($title) > 255) throw new InvalidArgumentException('Keep the working title to 255 characters or fewer.');
    $kinds = ['Painting', 'Sculpture', 'Photography', 'Drawing', 'Collage'];
    $kind = in_array($_POST['commission_kind'] ?? '', $kinds, true) ? (string) $_POST['commission_kind'] : 'Painting';
    $price = money_to_minor((string) ($_POST['commission_price'] ?? ''));
    if ($price < 1) throw new InvalidArgumentException('Enter the agreed price.');
    $percentRaw = trim((string) ($_POST['commission_deposit_percent'] ?? '50'));
    $percent = $percentRaw === '' ? 50.0 : (float) $percentRaw;
    if (!is_numeric($percentRaw === '' ? '50' : $percentRaw) || $percent <= 0 || $percent > 100) throw new InvalidArgumentException('Enter a deposit between 1 and 100 percent.');
    $agreedRaw = trim((string) ($_POST['commission_agreed_on'] ?? ''));
    $agreedOn = module_date($agreedRaw) ?? studio_today($studioId);
    if ($agreedRaw !== '' && module_date($agreedRaw) === null) throw new InvalidArgumentException('Enter a valid date for when it was agreed.');
    $deliveryRaw = trim((string) ($_POST['commission_delivery_on'] ?? ''));
    $deliveryOn = $deliveryRaw === '' ? null : module_date($deliveryRaw);
    if ($deliveryRaw !== '' && $deliveryOn === null) throw new InvalidArgumentException('Enter a valid expected delivery date, or leave it blank.');
    $height = nullable_decimal($_POST['commission_height'] ?? null);
    $width = nullable_decimal($_POST['commission_width'] ?? null);
    $unit = in_array($_POST['commission_unit'] ?? '', ['in', 'cm'], true) ? (string) $_POST['commission_unit'] : 'in';
    $medium = mb_substr(trim((string) ($_POST['commission_medium'] ?? '')), 0, 1000);

    $contactId = (int) ($_POST['commission_contact_id'] ?? 0);
    $newName = trim((string) ($_POST['commission_new_name'] ?? ''));
    $newEmail = trim((string) ($_POST['commission_new_email'] ?? ''));
    if ($contactId < 1 && $newName === '') throw new InvalidArgumentException('Choose the collector, or type the name of someone new.');
    if ($newEmail !== '' && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email for the collector, or leave it blank.');

    $zelle = mb_substr(trim((string) ($_POST['commission_zelle_to'] ?? '')), 0, 200);
    $payable = mb_substr(trim((string) ($_POST['commission_check_payable_to'] ?? '')), 0, 200);
    $note = nullable_text($_POST['commission_note'] ?? null);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($contactId > 0) {
            $owned = $pdo->prepare('SELECT id FROM contacts WHERE id=:id AND studio_id=:studio_id');
            $owned->execute(['id' => $contactId, 'studio_id' => $studioId]);
            if (!$owned->fetchColumn()) throw new InvalidArgumentException('That collector could not be found.');
        } else {
            $pdo->prepare('INSERT INTO contacts (studio_id,name,email,notes,created_at,updated_at) VALUES (:studio_id,:name,:email,:notes,:created_at,:updated_at)')->execute([
                'studio_id' => $studioId, 'name' => mb_substr($newName, 0, 255), 'email' => $newEmail === '' ? null : mb_strtolower($newEmail),
                'notes' => 'Added with a commission.', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $contactId = (int) $pdo->lastInsertId();
        }

        $inventoryId = next_inventory_id($pdo, $studioId);
        $pdo->prepare(
            'INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,height,width,dimension_unit,medium_materials,price_minor,currency_code,record_status,availability_status,created_at,updated_at)
             VALUES (:studio_id,:user_id,:inventory_id,:title,:category,:year,:height,:width,:unit,:medium,:price,:currency,:record_status,:availability,:created_at,:updated_at)'
        )->execute([
            'studio_id' => $studioId, 'user_id' => $userId, 'inventory_id' => $inventoryId, 'title' => $title, 'category' => $kind,
            'year' => (int) substr(studio_today($studioId), 0, 4), 'height' => $height, 'width' => $width, 'unit' => $unit, 'medium' => $medium,
            'price' => $price, 'currency' => (string) $user['currency_code'], 'record_status' => 'draft', 'availability' => 'reserved',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $artworkId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO sales (studio_id,artwork_id,contact_id,sale_uuid,status,artwork_minor,shipping_minor,shipping_price_mode,tax_minor,currency_code,fulfillment_status,sold_on,private_note,is_commission,commission_deposit_percent,commission_delivery_on,created_at,updated_at)
             VALUES (:studio_id,:artwork_id,:contact_id,:uuid,'unpaid',:price,0,'not_set',0,:currency,'not_started',:sold_on,:note,1,:percent,:delivery,:created_at,:updated_at)"
        )->execute([
            'studio_id' => $studioId, 'artwork_id' => $artworkId, 'contact_id' => $contactId, 'uuid' => uuid_v4(), 'price' => $price,
            'currency' => (string) $user['currency_code'], 'sold_on' => $agreedOn, 'note' => $note, 'percent' => $percent,
            'delivery' => $deliveryOn, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $saleId = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:level,:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE interest_level=VALUES(interest_level),updated_at=VALUES(updated_at)')->execute([
            'studio_id' => $studioId, 'artwork_id' => $artworkId, 'contact_id' => $contactId, 'level' => 'reserved',
            'notes' => 'Commission ' . $saleId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($zelle !== '') save_studio_setting($pdo, $studioId, 'commission_zelle_to', $zelle);
        if ($payable !== '') save_studio_setting($pdo, $studioId, 'commission_check_payable_to', $payable);
        audit_event('commission.created', $userId, $studioId, ['sale_id' => $saleId, 'artwork_id' => $artworkId]);
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $fault;
    }
    flash('success', 'The commission was added. Its deposit invoice is ready to send.');
    redirect(url('sales') . '#sale-' . $saleId);
}

/** Record the deposit or the balance as received. Full payment makes it a normal sold work. */
function handle_commission_payment(array $user): void
{
    $studioId = (int) $user['studio_id'];
    $userId = (int) $user['id'];
    $now = gmdate('Y-m-d H:i:s');
    $saleId = (int) ($_POST['sale_id'] ?? 0);
    $part = ($_POST['commission_part'] ?? '') === 'balance' ? 'balance' : 'deposit';
    $method = in_array($_POST['commission_method'] ?? '', COMMISSION_PAYMENT_METHODS, true) ? (string) $_POST['commission_method'] : 'Other';
    $paidRaw = trim((string) ($_POST['commission_paid_on'] ?? ''));
    $paidOn = module_date($paidRaw) ?? studio_today($studioId);
    if ($paidOn > studio_today($studioId)) throw new InvalidArgumentException('The payment date cannot be in the future.');
    $reference = mb_substr(trim((string) ($_POST['commission_reference'] ?? '')), 0, 200);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $sale = commission_sale_for_update($pdo, $studioId, $saleId);
        if ((string) $sale['status'] !== 'unpaid') throw new InvalidArgumentException('This commission is already paid in full.');
        $state = commission_state($sale, null);
        if ($part === 'deposit' && $state['key'] !== 'deposit') throw new InvalidArgumentException('The deposit is already recorded.');
        if ($part === 'balance' && $state['key'] !== 'balance') throw new InvalidArgumentException('Record the deposit first.');
        $amount = $state['due'];
        if ($amount < 1) throw new InvalidArgumentException('Nothing is due on this commission.');
        $pdo->prepare("INSERT INTO sale_payments (studio_id,sale_id,amount_minor,currency_code,source,provider,provider_reference,status,paid_on,entered_by_user_id,created_at) VALUES (:studio_id,:sale_id,:amount,:currency,'manual',:provider,:reference,'received',:paid_on,:user_id,:created_at)")->execute([
            'studio_id' => $studioId, 'sale_id' => $saleId, 'amount' => $amount, 'currency' => (string) $sale['currency_code'],
            'provider' => $method, 'reference' => $reference === '' ? null : $reference, 'paid_on' => $paidOn, 'user_id' => $userId, 'created_at' => $now,
        ]);
        $fullyPaid = $state['paid'] + $amount >= $state['total'];
        if ($fullyPaid) {
            $pdo->prepare("UPDATE sales SET status='paid',paid_at=:paid_at,payment_provider=:provider,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute([
                'paid_at' => $now, 'provider' => $method, 'updated_at' => $now, 'id' => $saleId, 'studio_id' => $studioId,
            ]);
            $pdo->prepare("UPDATE artworks SET availability_status='sold',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id")->execute([
                'updated_at' => $now, 'id' => (int) $sale['artwork_id'], 'studio_id' => $studioId,
            ]);
            if (!empty($sale['contact_id'])) {
                $pdo->prepare("UPDATE artwork_interests SET interest_level='purchased',updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id")->execute([
                    'updated_at' => $now, 'studio_id' => $studioId, 'artwork_id' => (int) $sale['artwork_id'], 'contact_id' => (int) $sale['contact_id'],
                ]);
            }
        } else {
            $pdo->prepare('UPDATE sales SET payment_provider=:provider,updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id')->execute([
                'provider' => $method, 'updated_at' => $now, 'id' => $saleId, 'studio_id' => $studioId,
            ]);
        }
        audit_event('commission.payment_received', $userId, $studioId, ['sale_id' => $saleId, 'part' => $part, 'amount_minor' => $amount, 'method' => $method]);
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $fault;
    }
    flash('success', $part === 'deposit'
        ? 'The deposit was recorded. Its receipt is ready, and the balance invoice is waiting for when the work is finished.'
        : 'The balance was recorded. The commission is paid in full and now continues like any sale: ship it and print its paperwork.');
    if (function_exists('commission_log_event')) commission_log_event($studioId, $saleId, ($part === 'deposit' ? 'Deposit received: ' : 'Balance received: ') . format_money($amount, (string) $sale['currency_code']) . ', by ' . $method . '.');
    redirect((int) ($_POST['return_commission'] ?? 0) === $saleId ? url('commission', ['id' => $saleId]) : url('sales') . '#sale-' . $saleId);
}

function commission_document_url(array $sale, string $type): string
{
    return url('document', ['sale_id' => (int) $sale['id'], 'type' => $type]);
}

function commission_action_link(string $label, string $href, bool $primary = false): string
{
    $style = $primary ? 'background:#7a8a76;border-color:#7a8a76;color:#fff;font-weight:600' : '';
    return '<a class="sale-action" style="' . h($style) . '" target="_blank" href="' . h($href) . '"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="flex:none;opacity:' . ($primary ? '.85' : '.55') . '"><path d="M14 3H6a1 1 0 00-1 1v16a1 1 0 001 1h12a1 1 0 001-1V8zM14 3v5h5M9 13h6M9 17h6"/></svg>' . h($label) . '</a>';
}

/**
 * Commission actions for the calm sale card (owner decision, 15 October 2026):
 * the payment that is due is the one visible step ('next'), the invoices,
 * receipt and Write to them go behind ••• ('more'), and the payment window
 * ('after') stays outside the menu so it can always open.
 */
function commission_sale_action_parts(array $sale, array $state, string $currency): array
{
    $id = (int) $sale['id'];
    $part = $state['key'] === 'deposit' ? 'deposit' : 'balance';
    $more = [];
    if ($part === 'deposit') {
        $more[] = commission_action_link('Deposit invoice', commission_document_url($sale, 'deposit-invoice'));
    } else {
        $more[] = commission_action_link('Balance invoice', commission_document_url($sale, 'balance-invoice'));
        $more[] = commission_action_link('Deposit receipt', commission_document_url($sale, 'deposit-receipt'));
    }
    $label = $part === 'deposit' ? 'Deposit received' : 'Balance received';
    $next = '<button class="sale-action sale-action--next" type="button" data-dialog-open="commission-pay-' . $id . '"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>' . h($label) . '</button>';
    // Writing goes through the commission's page so every message is kept (owner decision, 15 October 2026).
    array_unshift($more, '<a class="sale-action" href="' . h(url('commission', ['id' => $id])) . '">' . '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3h7v7M10 14L21 3M21 14v7H3V3h7"/></svg>Open the commission</a>');
    $more[] = '<a class="sale-action" href="' . h(url('commission', ['id' => $id]) . '#conversation') . '"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18v12H3zM3 7l9 6 9-6"/></svg>Write to them</a>';

    $methods = '';
    foreach (COMMISSION_PAYMENT_METHODS as $method) $methods .= '<option value="' . h($method) . '">' . h($method) . '</option>';
    $after = '<dialog class="sale-refund-dialog sales-form-dialog sale-small-dialog" id="commission-pay-' . $id . '" aria-labelledby="commission-pay-title-' . $id . '"><div class="sales-manual sales-form-body">' . sale_dialog_close()
        . '<h2 id="commission-pay-title-' . $id . '">' . h($label) . ', ' . h(format_money($state['due'], $currency)) . '</h2>'
        . '<p class="sale-manual-note">' . h($part === 'deposit' ? 'A deposit receipt is made for you. The work stays reserved for this collector.' : 'The commission becomes a normal sold work, ready to ship, with its receipt made for you.') . '</p>'
        . '<form class="module-form" method="post" action="' . h(url('sales')) . '">' . csrf_field()
        . '<input type="hidden" name="module_action" value="commission-payment"><input type="hidden" name="sale_id" value="' . $id . '"><input type="hidden" name="commission_part" value="' . $part . '">'
        . '<div class="form-grid"><label>How it was paid ' . field_help('Zelle or check. It is printed on the receipt so you and the collector can match the payment later.', 'Which payment method?') . '<select name="commission_method">' . $methods . '</select></label>'
        . '<label>Paid on ' . field_help('The day the money arrived. It becomes the date on the receipt.', 'Which date goes here?') . '<input type="date" name="commission_paid_on" value="' . h(studio_today((int) $sale['studio_id'])) . '"></label></div>'
        . '<label>Reference ' . field_help('Optional. The check number or the Zelle confirmation, so the payment is easy to find later.', 'What reference?') . '<input name="commission_reference" placeholder="Optional"></label>'
        . '<div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>Cancel</button><button class="button button--primary" type="submit">Record payment</button></div>'
        . '</form></div></dialog>';
    return ['next' => $next, 'more' => $more, 'after' => $after];
}

/** All commission actions in one string, for any caller that still wants them together. */
function commission_sale_actions(array $sale, array $state, string $currency): string
{
    $parts = commission_sale_action_parts($sale, $state, $currency);
    return $parts['next'] . implode('', $parts['more']) . $parts['after'];
}

/** The one sentence on the sale card. */
function commission_sentence(array $sale, array $state, string $currency, int $studioId): string
{
    $buyer = (string) ($sale['contact_name'] ?: 'A collector');
    $when = studio_format_date('j F Y', (string) ($sale['sold_on'] ?: $sale['created_at']), $studioId);
    $start = $buyer . ' commissioned it on ' . $when . ' for ' . format_money($state['total'], $currency) . '.';
    $delivery = !empty($sale['commission_delivery_on']) ? ' Expected delivery ' . studio_format_date('j F Y', (string) $sale['commission_delivery_on'], $studioId) . '.' : '';
    return match ($state['key']) {
        'deposit' => $start . ' The ' . commission_percent_label($state['percent']) . ' deposit of ' . format_money($state['deposit'], $currency) . ' is due before work starts.' . $delivery,
        'balance' => $start . ' Deposit received. The balance of ' . format_money($state['due'], $currency) . ' is due before shipping.' . $delivery,
        default => $start . ' Paid in full.',
    };
}

/** The "Add a commission" form on the Sales page. */
function render_commission_form(array $user, array $contacts): void
{
    $studioId = (int) $user['studio_id'];
    $details = commission_payment_details($studioId);
    $open = ($_GET['add'] ?? '') === 'commission';
    ?>
    <dialog class="sale-refund-dialog sales-form-dialog" id="add-a-commission" aria-labelledby="add-a-commission-title"<?= $open ? ' data-auto-open' : '' ?>>
      <div class="sales-manual sales-form-body"><button class="sale-refund-close" type="button" aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
      <h2 id="add-a-commission-title">Add a commission</h2>
      
      <p class="sale-manual-note">For a work you have agreed to make for someone. Museum.Studio keeps it as a private draft, writes the deposit invoice, and turns it into a normal sale when the balance is paid.</p>
      <form class="module-form" method="post" action="<?= h(url('sales')) ?>"><?= csrf_field() ?><input type="hidden" name="module_action" value="commission-create">
        <div class="form-grid"><label>Working title <?= field_help('A name to keep track of the job. It can be changed on the artwork later, before anything is published.', 'Can I change the title later?') ?><input name="commission_title" required maxlength="255" placeholder="For example Commission for Morgan, large panel"></label>
          <label>Kind of work <?= field_help('What kind of piece you are making. It sets up the artwork record the commission lives on.', 'Why does this matter?') ?><select name="commission_kind"><?php foreach (['Painting', 'Sculpture', 'Photography', 'Drawing', 'Collage'] as $kind): ?><option><?= h($kind) ?></option><?php endforeach ?></select></label></div>
        <div class="form-grid"><label>Collector <?= field_help('Choose someone already under People, or type a new name below and they are added to People for you.', 'Who is the collector?') ?><select name="commission_contact_id"><option value="">Someone new</option><?php foreach ($contacts as $c): ?><option value="<?= (int) $c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach ?></select></label>
          <label>Or someone new <?= field_help('For a collector who is not under People yet. Their name and email are added to People when you save.', 'Where does this person go?') ?><span class="form-grid"><input name="commission_new_name" placeholder="Their name" maxlength="255"><input name="commission_new_email" type="email" placeholder="Their email"></span></label></div>
        <div class="form-grid form-grid--three"><label>Agreed price (<?= h((string) $user['currency_code']) ?>) <?= field_help('The price agreed for the work itself. Shipping is quoted separately and added to the balance invoice.', 'What belongs in the agreed price?') ?><input name="commission_price" inputmode="decimal" required></label>
          <label>Deposit <?= field_help('The share paid before you start. 50% is usual. The rest is due before shipping.', 'How much is the deposit?') ?><span class="input-suffix"><input name="commission_deposit_percent" inputmode="decimal" value="50"> %</span></label>
          <label>Agreed on <?= field_help('The day you and the collector agreed the price. It is printed on the deposit invoice.', 'Which date is this?') ?><input type="date" name="commission_agreed_on" value="<?= h(studio_today($studioId)) ?>"></label></div>
        <div class="form-grid form-grid--three"><label>Expected delivery <?= field_help('Optional. The date you expect to finish. It is shown on the invoices so the collector knows when to expect the balance.', 'Do I have to set this?') ?><input type="date" name="commission_delivery_on" aria-label="Expected delivery, optional"></label>
          <label>Size <?= field_help('Optional for now. The planned height and width. You can correct it on the artwork when the work is finished.', 'What if the size changes?') ?><span class="form-grid"><input name="commission_height" inputmode="decimal" placeholder="Height"><input name="commission_width" inputmode="decimal" placeholder="Width"></span></label>
          <label>Unit <?= field_help('Inches or centimeters for the size.', 'Which unit?') ?><select name="commission_unit"><option value="in">in</option><option value="cm">cm</option></select></label></div>
        <label>Materials <?= field_help('Optional. What the work will be made with. It appears on the invoices and can be changed later.', 'What goes here?') ?><input name="commission_medium" maxlength="1000" placeholder="For example Acrylic and oil stick on canvas"></label>
        <div class="form-grid"><label>Zelle to <?= field_help('The email or phone number collectors send Zelle payments to. Saved for every future invoice.', 'Where do Zelle payments go?') ?><input name="commission_zelle_to" value="<?= h($details['zelle']) ?>" placeholder="Email or phone"></label>
          <label>Checks payable to <?= field_help('The name collectors write on a check. Checks are mailed to your studio address from Settings. Saved for every future invoice.', 'Who are checks payable to?') ?><input name="commission_check_payable_to" value="<?= h($details['check_payable'] !== '' ? $details['check_payable'] : (string) $user['studio_name']) ?>"></label></div>
        <label>Private note <?= field_help('Only you see this. Size changes, colors, deadlines or anything agreed in conversation.', 'Who can see this note?') ?><textarea name="commission_note"></textarea></label>
        <div class="sale-refund-actions"><button class="button button--secondary" type="button" data-dialog-close>Cancel</button><button class="button button--primary">Add commission</button></div>
      </form>
      
      </div>
    </dialog>
    <?php
}

/** Deposit and balance invoices and receipts, in the same layout as every other invoice. */
function render_commission_document(array $user, string $type, array $sale, array $art, string $number, string $studioAddress, string $recipientAddress): void
{
    $studioId = (int) $user['studio_id'];
    $currency = (string) $sale['currency_code'];
    $state = commission_state($sale);
    $payments = db()->prepare("SELECT amount_minor,provider,provider_reference,paid_on FROM sale_payments WHERE studio_id=:studio_id AND sale_id=:sale_id AND status='received' ORDER BY paid_on,id");
    $payments->execute(['studio_id' => $studioId, 'sale_id' => (int) $sale['id']]);
    $paymentRows = $payments->fetchAll();
    $isDeposit = str_starts_with($type, 'deposit');
    $isReceipt = str_ends_with($type, 'receipt');
    $number = ($isReceipt ? 'REC-' : 'INV-') . $art['inventory_id'] . '-' . (int) $sale['id'] . ($isDeposit ? '-D' : '-B');
    $receiptRow = $isReceipt ? ($paymentRows[$isDeposit ? 0 : count($paymentRows) - 1] ?? null) : null;
    if ($isReceipt && ($receiptRow === null || (!$isDeposit && $state['key'] !== 'paid'))) {
        flash('error', 'A receipt is proof of payment, so it is available only after that payment is recorded.');
        redirect(url('sales') . '#sale-' . (int) $sale['id']);
    }
    $details = commission_payment_details($studioId);
    $mailTo = implode(', ', array_filter([
        trim((string) studio_setting($studioId, 'studio_address', '')),
        trim(implode(' ', array_filter([
            trim((string) studio_setting($studioId, 'studio_city', '')) . (trim((string) studio_setting($studioId, 'studio_region', '')) !== '' ? ',' : ''),
            trim((string) studio_setting($studioId, 'studio_region', '')),
            trim((string) studio_setting($studioId, 'studio_postal', '')),
        ]))),
    ]));
    if (preg_match('/^[A-Z]{2}$/', trim($recipientAddress))) $recipientAddress = '';
    $label = COMMISSION_DOCUMENT_TYPES[$type];
    $pct = commission_percent_label($state['percent']);
    $size = ($art['height'] && $art['width']) ? decimal_display($art['height']) . ' × ' . decimal_display($art['width']) . ' ' . $art['dimension_unit'] : '';
    $date = static fn (?string $value): string => $value ? studio_format_date('j M Y', $value, $studioId) : '';
    render_head($label, 'document-page');
    ?>
    <main class="document-sheet">
      <div class="document-tools"><button type="button" data-print>Print or save as PDF</button><a href="<?= h(url('sales') . '#sale-' . (int) $sale['id']) ?>">Back to Sales</a></div>
      <header><p class="eyebrow"><?= h($user['studio_name']) ?></p><h1><?= h($label) ?></h1><strong><?= h($number) ?></strong></header>
      <section class="document-grid document-parties">
        <div><span>From</span><strong><?= h($user['studio_name']) ?></strong><p><?= $studioAddress !== '' ? nl2br(h($studioAddress)) : 'Studio address not recorded' ?></p></div>
        <div><span><?= $isReceipt ? 'Receipt for' : 'Bill to' ?></span><strong><?= h((string) ($sale['contact_name'] ?? 'Not recorded')) ?></strong><p><?= $recipientAddress !== '' ? nl2br(h($recipientAddress)) : 'Address not recorded' ?></p><?php if (!empty($sale['contact_email'])): ?><p><?= h((string) $sale['contact_email']) ?></p><?php endif ?></div>
      </section>
      <section class="document-grid">
        <div><span>Commissioned work</span><strong><?= h($art['title']) ?></strong><p><?= h($art['inventory_id']) ?><?php if (trim((string) $art['medium_materials']) !== ''): ?><br><?= h($art['medium_materials']) ?><?php endif ?><?php if ($size !== ''): ?><br><?= h($size) ?><?php endif ?></p></div>
        <div><span>Agreement</span><strong>Agreed <?= h($date((string) $sale['sold_on'])) ?></strong><p><?php if (!empty($sale['commission_delivery_on'])): ?>Expected delivery <?= h($date((string) $sale['commission_delivery_on'])) ?><br><?php endif ?><?= $isDeposit ? 'Work starts when the deposit is received' : 'The balance is due before shipping' ?></p></div>
      </section>
      <?php if ($isReceipt): ?>
        <p><strong>Payment received <?= h($date((string) $receiptRow['paid_on'])) ?> by <?= h((string) $receiptRow['provider']) ?><?= !empty($receiptRow['provider_reference']) ? ', reference ' . h((string) $receiptRow['provider_reference']) : '' ?>. Thank you.</strong></p>
      <?php endif ?>
      <table>
        <tr><th>Agreed price for the work</th><td><?= h(format_money((int) $sale['artwork_minor'], $currency)) ?></td></tr>
        <tr><th>Shipping</th><td><?= (int) $sale['shipping_minor'] > 0 ? h(format_money((int) $sale['shipping_minor'], $currency)) : 'Quoted separately' ?></td></tr>
        <?php if ((int) $sale['tax_minor'] > 0): ?><tr><th>Tax</th><td><?= h(format_money((int) $sale['tax_minor'], $currency)) ?></td></tr><?php endif ?>
        <?php if ($isDeposit): ?>
          <tr style="border-bottom:2px solid #1a1a19"><th><?= $isReceipt ? 'Deposit received' : 'Deposit due before work starts' ?>, <?= h($pct) ?></th><td><strong><?= h(format_money($isReceipt ? (int) $receiptRow['amount_minor'] : $state['deposit'], $currency)) ?></strong></td></tr>
          <tr style="color:#6b665e"><th>Balance due before shipping</th><td><?= h(format_money($state['balance'], $currency)) ?></td></tr>
        <?php else: ?>
          <tr style="color:#6b665e"><th>Deposit received</th><td>−<?= h(format_money(min($state['paid'], $state['deposit']), $currency)) ?></td></tr>
          <tr style="border-bottom:2px solid #1a1a19"><th><?= $isReceipt ? 'Balance received' : 'Balance due before shipping' ?></th><td><strong><?= h(format_money($isReceipt ? (int) $receiptRow['amount_minor'] : $state['due'], $currency)) ?></strong></td></tr>
        <?php endif ?>
      </table>
      <?php if (!$isReceipt): ?>
        <p><?= $isDeposit ? 'The deposit secures the commission and work begins once it is received. The balance and any shipping are invoiced when the finished work is ready and are due before it ships. A receipt follows each payment.' : 'Thank you for the deposit. The work is finished and ships once the balance is received. A receipt follows the payment.' ?></p>
        <section class="document-grid document-pay">
          <?php if ($details['zelle'] !== ''): ?><div><span>Pay by Zelle</span><p><?= h($details['zelle']) ?><br>Include <?= h($number) ?> in the memo</p></div><?php endif ?>
          <div><span>Pay by check</span><p>Payable to <?= h($details['check_payable'] !== '' ? $details['check_payable'] : (string) $user['studio_name']) ?><?php if ($mailTo !== ''): ?><br>Mail to <?= h($mailTo) ?><?php endif ?></p></div>
        </section>
      <?php endif ?>
      <footer><?= h($user['studio_name']) ?></footer>
    </main>
    </body></html><?php
}
