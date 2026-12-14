<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$loader = file_get_contents($root . '/public/assets/app.js');
if ($loader === false) {
    throw new RuntimeException('Application loader could not be read.');
}
$searchCss = file_get_contents($root . '/public/assets/search.css');
if ($searchCss === false) {
    throw new RuntimeException('Search/global-shell stylesheet could not be read.');
}
$index = file_get_contents($root . '/public/studio/index.php');
$bootstrap = file_get_contents($root . '/public/app/bootstrap.php');
$coreJs = file_get_contents($root . '/public/assets/app-core.js');
$cspActions = file_get_contents($root . '/public/assets/csp-actions.js');
$modules = file_get_contents($root . '/public/app/modules.php');
$record = file_get_contents($root . '/public/app/record.php');
$settings = file_get_contents($root . '/public/app/settings_approved.php');
$selling = (string) file_get_contents(dirname(__DIR__) . '/public/app/selling_settings.php');
$publicGallery = file_get_contents($root . '/public/app/public_gallery.php');
$css = file_get_contents($root . '/public/assets/app.css');
if ($index === false || $bootstrap === false || $coreJs === false || $cspActions === false || $modules === false || $record === false || $settings === false || $publicGallery === false || $css === false) {
    throw new RuntimeException('Application shell sources could not be read.');
}

// Asset URLs follow each deployed file's modification time. This prevents a
// newly deployed layout from being paired with an older cached stylesheet.
foreach ([
    'function site_asset_url(string $path): string',
    "@filemtime(public_path(\$normalized))",
    "['assets/app-core.js', 'assets/mobile.css', 'assets/search.css', 'assets/search.js', 'assets/csp-actions.js']",
] as $rule) {
    if (!str_contains($bootstrap, $rule)) {
        throw new RuntimeException('Asset cache-version contract is missing: ' . $rule);
    }
}
foreach ([
    "asset_url('assets/app.css')",
    "asset_url('assets/app.js')",
] as $rule) {
    if (!str_contains($index, $rule)) {
        throw new RuntimeException('Asset cache-version contract is missing: ' . $rule);
    }
}

// The same visible action handles both outcomes, while the modal and backend
// distinguish an unpaid cancellation from a paid refund. Cancellation returns
// the artwork to inventory, keeps the person as an interested contact, and
// still requires review plus final confirmation.
foreach ([
    "\$action === 'cancel'",
    "(\$_POST['cancel_confirmed'] ?? '') !== 'yes'",
    'Confirm the cancellation before recording it.',
    'Only a sale waiting for payment can be canceled without a refund.',
    "UPDATE sales SET status='cancelled'",
    "UPDATE artworks SET availability_status='available'",
    "UPDATE artwork_interests SET interest_level='interested'",
    "audit_event('sale.cancelled'",
    "'awaiting','label'=>'Waiting for payment'",
    "'cancelled','label'=>t('sales.state.canceled', 'Canceled')",
    "in_array(\$tone['key'],['waiting','paid','awaiting'],true)",
    'CANCEL UNPAID SALE',
    'No payment was received',
    'Nothing will be refunded.',
    'name="cancel_confirmed" value="yes" required',
    'Review cancellation',
    'No refund will be recorded because no payment was received.',
    'Yes, cancel sale',
] as $rule) {
    if (!str_contains($modules, $rule)) {
        throw new RuntimeException('Unpaid sale cancellation contract is missing: ' . $rule);
    }
}
if (str_contains($modules, "sale_action_icon('Cancel sale')")) {
    throw new RuntimeException('Unpaid cancellation must not add a separate Sales action button.');
}

foreach ([
    '.app-page .workspace-main>.page-heading h1,',
    '.app-page .workspace-main>.dash-head h1,',
    '.app-page .workspace-main>.intake-heading h1,',
    '.app-page .workspace-main>.record-heading h1,',
    '.app-page .workspace-main>.lb-header h1{',
    'font-size:42px;',
    'line-height:1.08;',
    'letter-spacing:-.04em;',
    '.app-page .global-search-esc{display:none!important}',
    '.app-page .workspace-main.dash-page>.dash-head .dash-add{display:none!important}',
    '@media(max-width:720px)',
    'font-size:36px',
] as $rule) {
    if (!str_contains($loader, $rule)) {
        throw new RuntimeException('UI consistency rule is missing: ' . $rule);
    }
}

// Primary authenticated page headings share one final scale, including record
// and lookbook-detail headings, so no module falls back to a smaller legacy H1.
if (substr_count($loader, 'font-size:42px;') < 1) {
    throw new RuntimeException('Desktop page-title size is not locked.');
}

// Help marks attached directly to large page titles are annotations to those
// titles and therefore sit like superscripts. This selector is deliberately
// restricted to H1 children so the beautifully aligned help marks beside form
// labels and smaller text remain untouched.
foreach ([
    '.app-page .workspace-main h1>.helpmark{',
    'top:-.45em;',
    'vertical-align:baseline;',
    'line-height:1;',
] as $titleHelpRule) {
    if (!str_contains($searchCss, $titleHelpRule)) {
        throw new RuntimeException('Page-title help-mark superscript rule is missing: ' . $titleHelpRule);
    }
}

// Field-level help uses the approved light help-dot interaction everywhere in
// the artist workspace. The icon stays beside the label text and opens on
// hover, while keyboard focus provides the equivalent accessible behavior.
foreach ([
    'function field_help(string $text',
    'data-help-label=',
] as $fieldHelpRule) {
    if (!str_contains($bootstrap, $fieldHelpRule)) {
        throw new RuntimeException('Shared artist field-help markup is missing: ' . $fieldHelpRule);
    }
}
foreach ([
    "dot.dataset.helpLabel || 'What this means'",
    "labelLine.className = 'field-help-label'",
    "anchor.className = 'field-help-anchor'",
    'anchor.append(document.createTextNode(wordMatch ? wordMatch[2] : labelText), dot)',
    "bubble.setAttribute('role', 'tooltip')",
    'document.body.appendChild(bubble)',
    "dot.setAttribute('tabindex', '-1')",
    "bind(dot, bubble)",
    "new MutationObserver",
    "trigger.addEventListener('mouseenter', () => show(trigger, pairs.get(trigger)))",
    "trigger.addEventListener('mouseleave', () => hide(trigger))",
    'window.innerWidth - viewportGap - bubbleBox.width',
    'window.innerHeight - viewportGap - bubbleBox.height',
    "if (event.key === 'Escape') { hide(trigger); trigger.blur(); }",
] as $fieldHelpBehaviorRule) {
    if (!str_contains($coreJs, $fieldHelpBehaviorRule)) {
        throw new RuntimeException('Artist field-help interaction is missing: ' . $fieldHelpBehaviorRule);
    }
}
foreach ([
    '.field-help-label { display: inline;',
    '.field-help-anchor { display: inline-flex;',
    'white-space: nowrap;',
    'position: fixed; top: 0; left: 0;',
    'max-width: min(268px, calc(100vw - 24px));',
    '.help-bubble.is-visible',
] as $fieldHelpLayoutRule) {
    if (!str_contains($css, $fieldHelpLayoutRule)) {
        throw new RuntimeException('Artist field-help layout is missing: ' . $fieldHelpLayoutRule);
    }
}
foreach (["dot.addEventListener('click'", "dot.classList.toggle('is-open'"] as $rejectedFieldHelpBehavior) {
    if (str_contains($coreJs, $rejectedFieldHelpBehavior)) {
        throw new RuntimeException('Artist field help became click-toggle behavior again.');
    }
}

// Settings fields must keep equal columns and never let long labels or help
// marks widen the drawer, shift neighboring controls or create a horizontal
// scrollbar.
foreach ([
    '.set-grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));',
    '.set-grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));',
    'align-items:start;',
    '.drawer-body{flex:1;min-width:0;overflow-x:hidden;overflow-y:auto;',
    '.settings-approved{min-width:0}',
    '.settings-approved .set-card,.settings-approved .set-card label,.settings-approved .set-grid2>*,.settings-approved .set-grid3>*{min-width:0}',
    '.settings-approved .set-card label{display:grid;align-self:start;align-content:start;',
    '.settings-approved .set-card input:not([type=checkbox]):not([type=radio]),.settings-approved .set-card select{height:43px;min-height:43px}',
    '.module-form label input:not([type=checkbox]):not([type=radio]):not([type=file]),.module-form label select{height:43px;min-height:43px}',
    '.settings-approved .set-grid3>label{grid-template-rows:44px 43px auto}',
    '.drawer-head-left{display:flex;align-items:flex-start;',
    '.drawer-head-title{display:flex;align-items:flex-start;',
    '.set-row{display:grid;grid-template-columns:110px minmax(0,1fr);',
] as $settingsAlignmentRule) {
    if (!str_contains($css, $settingsAlignmentRule)) {
        throw new RuntimeException('Settings horizontal-alignment contract is missing: ' . $settingsAlignmentRule);
    }
}
foreach ([
    '.form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));',
    '.record-fields > * { min-width: 0; }',
    '.module-form{display:grid;min-width:0;',
    '.module-form label,.snippet-label{display:grid;min-width:0;',
    '.provider-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));',
    '.quotes-price-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));',
    '.lb-email-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));',
    '@media(max-width:760px){.gal-pausefields{grid-template-columns:minmax(0,1fr)}',
    '@media(max-width:560px){.people-phone{grid-template-columns:100px minmax(0,1fr)}}',
] as $artistFieldAlignmentRule) {
    if (!str_contains($css, $artistFieldAlignmentRule)) {
        throw new RuntimeException('Artist field-alignment contract is missing: ' . $artistFieldAlignmentRule);
    }
}

// Every field in the artist's manual sale form must explain both the input and
// its operational consequence. This is the acceptance example for this audit.
foreach ([
    'Artwork',
    'Collector',
    'Artwork amount',
    'Shipping',
    'Tax',
    'Payment state',
    'Sold on',
    'Payment method',
    'Provider reference',
    'Private note',
] as $manualSaleField) {
    if (!str_contains($modules, '<label>' . $manualSaleField . ' <?=field_help(')) {
        throw new RuntimeException('Record-a-sale help is missing for: ' . $manualSaleField);
    }
}

// Representative anchors lock broad artist-page and Settings coverage without
// turning ordinary self-explanatory fields into visual noise.
foreach ([
    [$index, 'Artwork title <?=field_help('],
    [$modules, 'Remind me to follow up on <?=field_help('],
    [$modules, 'How are you pricing it? <?=field_help('],
    [$modules, 'Collector button text <?=field_help('],
    [$modules, 'Closing line <?=field_help('],
    [$modules, 'What collectors see instead <?=field_help('],
    [$record, 'Page address <?=field_help('],
    [$record, 'How it can be bought <?=field_help('],
    [$record, 'Packed in <?=field_help('],
    [$settings, 'Name you exhibit under <?=field_help('],
    [$selling, 'Main currency <?=field_help('], // Regional became Settings, Selling (13 Oct 2026).
    [$selling, 'Country <?=field_help('],
    [$settings, 'Crate or freight above <?=field_help('],
    [$settings, 'How is my email changed?'],
] as [$fieldHelpSource, $fieldHelpAnchor]) {
    if (!str_contains($fieldHelpSource, $fieldHelpAnchor)) {
        throw new RuntimeException('Artist field-help coverage is missing: ' . $fieldHelpAnchor);
    }
}
if (substr_count($index . $modules . $record . $settings . $selling, 'field_help(') < 100) {
    throw new RuntimeException('Artist field-help coverage fell below the broad audit baseline.');
}

// Every main workspace that previously lacked the small location/context line
// must now show an eyebrow. Pages that already render a real eyebrow in PHP,
// such as Your works and Add an artwork, are deliberately not duplicated here.
foreach ([
    "content:'TODAY IN YOUR STUDIO'",
    "content:'YOUR CONTACTS'",
    "content:'PRIVATE OFFERS'",
    "content:'SALES & ORDERS'",
    "content:'PAYMENTS'",
    "content:'YOUR STUDIO'",
    "content:'PRIVATE PRESENTATIONS'",
    "content:'YOUR PUBLIC GALLERY'",
] as $eyebrow) {
    if (!str_contains($loader, $eyebrow)) {
        throw new RuntimeException('A required page eyebrow is missing: ' . $eyebrow);
    }
}

// The visible Esc badge was rejected in live owner review. Keyboard Escape may
// remain supported, but the redundant badge beside the X must stay hidden.
if (!str_contains($loader, '.global-search-esc{display:none!important}')) {
    throw new RuntimeException('The rejected Esc badge can become visible again.');
}

// The owner asked to remove the duplicate Add a new work action from Today
// only. Lookbooks and other modules reuse dash-add for legitimate page actions,
// so a broad .dash-head .dash-add hide would silently remove their controls.
if (str_contains($loader, '.app-page .dash-head .dash-add{display:none!important}')) {
    throw new RuntimeException('Dashboard-only Add action hiding became global again.');
}
if (!str_contains($loader, '.workspace-main.dash-page>.dash-head .dash-add')) {
    throw new RuntimeException('Today-only Add action scoping is missing.');
}

// Add an artwork is its own navigation destination. Its redundant Back to
// artworks link remains removed, and the desktop sidebar must highlight Add a
// work rather than Your works when this page is open.
foreach ([
    "heading.querySelector('h1')?.textContent.trim() === 'Add an artwork'",
    "addArtworkHeading.querySelector('.back-link')?.remove()",
    "primaryNavItems.forEach((item) => item.classList.remove('is-active'))",
    "item.textContent.trim() === 'Add a work'",
    "addWorkNav.classList.add('is-active')",
] as $cleanup) {
    if (!str_contains($loader, $cleanup)) {
        throw new RuntimeException('Add Artwork navigation cleanup is missing: ' . $cleanup);
    }
}

// Sales had a legacy flex H1, which placed the eyebrow beside the title instead
// of above it. The header shortcut is deliberately concise and one line. On
// desktop, every order reserves the same amount column so action stacks form
// one vertical rail regardless of whether the total is $19.34 or $7,428.50.
foreach ([
    '.app-page .workspace-main.sales-page>.sales-heading h1{',
    'display:block;',
    '.app-page .workspace-main.sales-page>.sales-heading>.button{',
    'white-space:nowrap;',
    '@media(min-width:761px){',
    '.app-page .workspace-main.sales-page .sale-card-body{',
    'grid-template-columns:56px minmax(0,1fr) 200px 120px;',
    "salesHeaderAction.textContent = 'Record an in-person sale'",
] as $salesRule) {
    if (!str_contains($loader, $salesRule)) {
        throw new RuntimeException('Sales header/action-column correction is missing: ' . $salesRule);
    }
}

// A short Lookbooks index and a taller Lookbook detail page must not change the
// width of the centered application shell when the browser scrollbar appears.
if (!str_contains($loader, "document.documentElement.style.scrollbarGutter = 'stable'")) {
    throw new RuntimeException('Scrollbar gutter stabilization is missing.');
}

// Your works annotated button acceptance: the Add action and Save website
// order control are peer controls. They must share the exact same desktop
// geometry while retaining primary/secondary color treatment. The approved
// wording is literal.
foreach ([
    "worksPrimaryAction.textContent = '+ Add artwork'",
    "worksPrimaryAction.classList.add('works-action')",
    "worksOrderAction.classList.add('works-action')",
    '.app-page .workspace-main>.page-heading .works-action,',
    '.app-page .workspace-main .works-tools .works-action{',
    'width:178px;',
    'min-width:178px;',
    'height:44px;',
    'min-height:44px;',
    'white-space:nowrap;',
] as $worksButtonRule) {
    if (!str_contains($loader, $worksButtonRule)) {
        throw new RuntimeException('Your works action-button acceptance is missing: ' . $worksButtonRule);
    }
}

// Save website order is only meaningful after the artist changes the running
// order. The live review requires a visible question-mark explanation and the
// action must sit level with the search input rather than dropping below it.
foreach ([
    '.app-page .workspace-main .works-tools>label{margin-bottom:0}',
    '.app-page .workspace-main .works-order-action{',
    'align-self:flex-end;',
    "help.className = 'helpmark works-order-help'",
    'aria-label="Why save the website order?"',
    'Click this after you drag works into a new order. It saves the new order for your website.',
    'actionGroup.append(worksOrderAction, help)',
] as $worksOrderRule) {
    if (!str_contains($loader, $worksOrderRule)) {
        throw new RuntimeException('Website-order help/alignment acceptance is missing: ' . $worksOrderRule);
    }
}

// The question-mark control belongs on the LEFT of Save website order. The
// visual order is reversed without touching the existing form/action DOM, and
// its tooltip now opens back toward the content instead of off the right edge.
foreach ([
    '.app-page .workspace-main .works-order-action{',
    'flex-direction:row-reverse!important;',
    '.app-page .workspace-main .works-order-action .helpmark-pop{',
    'left:-8px!important;',
    'right:auto!important;',
] as $worksOrderHelpPositionRule) {
    if (!str_contains($searchCss, $worksOrderHelpPositionRule)) {
        throw new RuntimeException('Website-order help-mark left-position rule is missing: ' . $worksOrderHelpPositionRule);
    }
}

// Navigation stays navigation. Real, unresolved work belongs at the top of
// Today, with direct actions and state-backed counts.
foreach ([
    'NEEDS YOUR ATTENTION',
    'Take care of these first',
    "gi.studio_id=:s AND gi.status='new'",
    "CASE gi.status WHEN 'new' THEN 0 ELSE 1 END",
    "'message_id'=>(int)\$firstInquiry['id']",
    "'All recorded orders'",
    "'Add images when you have time.'",
    'follow_up_on<=:today',
    "'title'=>'Follow up with '.(string)\$followUp['name']",
    "url('contacts',['id'=>(int)\$followUp['id']])",
    "refunded_minor=0",
    "fulfillment_status NOT IN ('shipped','delivered')",
    "url('contacts',['view'=>'messages'])",
    "icon(\$item['icon'])",
] as $rule) {
    if (!str_contains($index, $rule)) {
        throw new RuntimeException('Today attention contract is missing: ' . $rule);
    }
}
foreach (['Collectors email you', 'Not installed yet', 'sidebar-status', "waiting to be shipped'):'none waiting to be shipped"] as $rejectedSidebarCopy) {
    if (str_contains($index, $rejectedSidebarCopy)) {
        throw new RuntimeException('Operational status leaked back into the sidebar: ' . $rejectedSidebarCopy);
    }
}
foreach ([
    '.dash-head-summary{',
    '.dash-attention-dot{position:absolute;',
    'width:10px;height:10px;',
    '.dash-attention-mark .icon{width:20px;height:20px}',
    '.dash-attention-item.is-sage .dash-attention-mark{',
    '.dash-attention-item.is-sage .dash-attention-dot{',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('Today attention styling is missing: ' . $rule);
    }
}

// An inquiry notice must never be a dead end. Messages are retained, tenant
// scoped, linked to People and artwork records, and have explicit read/handled
// states that control the Today count.
foreach ([
    "['inquiry-open', 'inquiry-read', 'inquiry-unread', 'inquiry-handled']",
    'gallery_inquiries WHERE id=:id AND studio_id=:studio_id',
    "'inquiry-handled' => 'handled'",
    "url('contacts', ['view' => 'messages', 'message_id' => \$inquiryId])",
    'Inquiries from your public gallery, connected to the person and artwork.',
    'Reply in email',
    'Mark handled',
    'View person',
    'View artwork',
] as $rule) {
    if (!str_contains($modules, $rule)) {
        throw new RuntimeException('Inquiry inbox contract is missing: ' . $rule);
    }
}
foreach ([
    '.people-tabs{',
    '.inquiry-layout{',
    '.inquiry-row-state i{width:8px;height:8px;',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('Inquiry inbox styling is missing: ' . $rule);
    }
}

// Contact details give useful width to names and contact information rather
// than an usually empty follow-up date. Email addresses are actionable and
// truncate cleanly instead of breaking across lines.
foreach ([
    '.people-row{display:grid;grid-template-columns:minmax(120px,1.05fr) minmax(190px,1.7fr) 100px 90px;gap:15px;',
    '.people-row>:nth-child(2){min-width:0;text-align:left}',
    '.people-email{display:block;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;',
    '.people-name{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
    '.people-follow{color:#9c968d;font-size:13px;white-space:nowrap}',
    '@media(max-width:680px){.people-row{grid-template-columns:minmax(0,1fr) auto;',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('People contact-column alignment is missing: ' . $rule);
    }
}
foreach ([
    'class="people-name"',
    'class="people-reach"',
    'class="people-email" href="mailto:',
    'title="<?=h($c[\'email\'])?>"',
] as $rule) {
    if (!str_contains($modules, $rule)) {
        throw new RuntimeException('People contact markup is missing: ' . $rule);
    }
}

// Private price offers keep their five information columns on a single track,
// then align both control groups on one second track within the same offer row.
foreach ([
    '.quotes-row{display:grid;grid-template-columns:minmax(118px,1.2fr) minmax(92px,.9fr) 82px 92px 62px;',
    '.quotes-work{min-width:0;display:flex;flex-direction:column;align-items:flex-start;gap:9px;',
    '.quotes-thumb{display:flex;width:54px;height:54px;',
    '.quotes-actions{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between;',
    '.quotes-link{display:flex;align-items:center;gap:6px;',
    '.quotes-do{display:flex;gap:6px;justify-content:flex-end;',
    '.quotes-do form{margin:0;display:flex;flex:0 0 94px}',
    '.quotes-act{box-sizing:border-box;display:inline-flex;align-items:center;min-height:34px;',
    '.quotes-person{min-width:0;overflow-wrap:anywhere}',
    '@media(max-width:680px){.quotes-row{grid-template-columns:minmax(0,1fr) minmax(0,1fr);',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('Private price offer alignment is missing: ' . $rule);
    }
}
foreach ([
    'i.storage_path primary_image',
    'class="quotes-work"><span><?=h($o[\'title\'])?></span><span class="quotes-thumb"',
    'class="quotes-actions"',
] as $rule) {
    if (!str_contains($modules, $rule)) {
        throw new RuntimeException('Private price offer structure is missing: ' . $rule);
    }
}

// A paid sale can be reversed without erasing its history. The operation is
// tenant scoped, transactional, removes the shipment task through the existing
// refunded amount, and makes returning the work to sale an explicit choice.
foreach ([
    "\$action === 'refund'",
    "(\$_POST['refund_confirmed'] ?? '') !== 'yes'",
    'Confirm the refund before recording it.',
    'FROM sales WHERE id=:id AND studio_id=:studio_id FOR UPDATE',
    "\$gross = (int)\$sale['artwork_minor'] + (int)\$sale['shipping_minor'] + (int)\$sale['tax_minor'];",
    "UPDATE sales SET status=:refund_status,refunded_minor=:refunded",
    "'refund_status'=>\$full?'refunded':'paid'",
    "'availability'=>\$makeAvailable?'available':'not_for_sale'",
    "audit_event('sale.refunded'",
    'Refund or cancel',
    'Record a refund',
    'Review full refund',
    'This updates Museum.Studio only.',
    'name="refund_confirmed" value="yes" required',
    'FINAL CONFIRMATION',
    'Yes, record full refund',
] as $rule) {
    if (!str_contains($modules, $rule)) {
        throw new RuntimeException('Sale refund contract is missing: ' . $rule);
    }
}
foreach ([
    '.sale-action--refund{',
    '.sale-action{display:grid;grid-template-columns:18px minmax(0,1fr);',
    '.sale-action svg{display:block;width:16px;height:16px;justify-self:center}',
    '.sale-refund-dialog{',
    '.sale-refund-dialog::backdrop{',
    '.sale-refund-form{position:relative;padding:0}.sale-refund-step{display:grid;gap:20px;padding:28px}',
    '.sale-refund-close{',
    '.sale-refund-warning{',
    '.sale-refund-confirm{',
    '.sale-refund-final{',
    '.sale-cancel-result{',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('Sale refund interface is missing: ' . $rule);
    }
}

foreach ([
    'aria-haspopup="dialog"',
    '<dialog class="sale-refund-dialog"',
    'aria-label="Close refund window"',
] as $rule) {
    if (!str_contains($modules, $rule)) {
        throw new RuntimeException('Sale refund dialog behavior is missing: ' . $rule);
    }
}
foreach ([
    '.showModal();',
    "button.closest('dialog')?.close();",
    'button.form?.reportValidity()',
] as $rule) {
    if (!str_contains($cspActions, $rule)) {
        throw new RuntimeException('CSP-safe sale refund behavior is missing: ' . $rule);
    }
}
foreach (['sale-refund-toggle', 'sale-refund-panel'] as $legacyRule) {
    if (str_contains($modules, $legacyRule) || str_contains($css, $legacyRule)) {
        throw new RuntimeException('Legacy in-card refund panel remains: ' . $legacyRule);
    }
}

// The compact fulfillment form opts out of the global label margin and gives
// fields and its action the same height, so Tracking and Update share a base.
foreach ([
    '.sale-fulfilment label{display:grid;gap:5px;margin:0;',
    '.sale-fulfilment input,.sale-fulfilment select{height:43px;box-sizing:border-box;',
    '.sale-fulfilment .button{height:43px;min-height:43px;align-self:end;margin:0}',
] as $rule) {
    if (!str_contains($css, $rule)) {
        throw new RuntimeException('Sale fulfillment alignment is missing: ' . $rule);
    }
}

// Preview is an access context, not a publication state. A live, available
// work must show the same collector action area in its owner preview; only an
// unpublished private preview may call itself a draft.
foreach ([
    "\$liveNow=(string)(\$art['record_status']??'')==='published'&&(int)(\$art['public_site_visible']??0)===1;",
    'if($available&&(!$privatePreview||$liveNow)):',
    "\$privatePreview&&!\$micrositePreview&&!\$liveNow?'This is a draft. Nothing is live yet.'",
] as $rule) {
    if (!str_contains($publicGallery, $rule)) {
        throw new RuntimeException('Artwork preview publication-state contract is missing: ' . $rule);
    }
}

echo "UI consistency contract passed.\n";
