<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/ui_text.php';

/*
 * "Go to" in Universal Search: every place and feature in Museum.Studio,
 * including ones that live inside tabs, drawers and forms rather than in the
 * sidebar, with the everyday words an artist might use for them.
 *
 * Each entry: label, where (the path an artist would follow), what (one plain
 * line), words (synonyms and page-help vocabulary), and a link builder.
 * Artwork tabs link to the current artwork when search is opened from one.
 */
function studio_search_place_registry(): array
{
    $settings = static fn (string $section): callable => static fn (): string => url('settings', ['section' => $section]);
    $page = static fn (string $name, array $params = []): callable => static fn (): string => url($name, $params);
    $tab = static fn (string $tab): callable => static fn (array $context): string => ($context['type'] ?? '') === 'artwork' && (int) ($context['id'] ?? 0) > 0
        ? url('artwork', ['id' => (int) $context['id'], 'tab' => $tab])
        : url('artworks');
    $tabWhere = static fn (string $name): string => 'Your works › open a work › ' . $name;

    return [
        // Everyday pages
        ['Today', 'Sidebar › Today', 'Your overview: what needs attention, recent activity and sales this year.', 'home dashboard overview start front page summary attention activity', $page('dashboard')],
        ['Your works', 'Sidebar › Your works', 'Every artwork you have added, drafts and published.', 'artworks inventory catalogue catalog paintings sculptures list collection portfolio stock', $page('artworks')],
        ['Add a work', 'Sidebar › Add a work', 'Add a new artwork with its facts and front image.', 'new artwork add painting create upload record enter', $page('artwork-new')],
        // Print labels: one sheet for one work or many (issue #759). From an artwork, that work is ticked.
        [t('fair_kit.search.place', 'Print labels'), t('fair_kit.search.where', 'Your works › ••• › Print labels, or a work › Paperwork › Wall label'), t('fair_kit.search.what', 'Wall labels and a price list for a fair, open studio or show, from your artwork records.'), 'labels label wall label wall labels price tags price tag price list qr qr code qr codes fair fairs art fair open studio show exhibition booth stand avery print labels', static function (array $context): string {
            require_once __DIR__ . '/fair_kit.php';
            return fair_kit_sheet_url(($context['type'] ?? '') === 'artwork' ? (int) ($context['id'] ?? 0) : 0);
        }],
        ['People', 'Sidebar › People', 'Collectors, buyers and everyone interested in your work.', 'contacts collectors buyers clients customers address book crm persons', $page('contacts')],
        ['Messages', 'Sidebar › Messages', 'Inquiries from your gallery and website, linked to the person and artwork.', 'inquiries inquiry inbox emails questions leads enquiries contact form', $page('contacts', ['view' => 'messages'])],
        ['Private prices', 'Sidebar › Private prices', 'Special prices offered to one person, with their own private link.', 'offer discount quote special price negotiate deal private link', $page('private-prices')],
        ['Sales', 'Sidebar › Sales', 'Every sale, payment and delivery in one list.', 'sold orders purchases transactions revenue income money', $page('sales')],
        ['Payments', 'Sidebar › Payments', 'Connect PayPal, or collect payment yourself, so collectors can buy.', 'getting paid payments paypal checkout card connect payment provider buy button no cards Venmo Zelle MobilePay bank transfer collect externally', $page('getting-paid')],
        ['Lookbooks', 'Sidebar › Lookbooks', 'Curated selections of works to send to a collector or curator.', 'lookbook portfolio selection catalogue pdf presentation send works collection curator', $page('lookbooks')],
        ['View gallery', 'Sidebar › View gallery', 'Your public gallery of published works.', 'public gallery storefront shop online store showroom', $page('gallery')],
        ['Website', 'Sidebar › Website', 'Build and publish your own artist website: pages, menu, logo and design.', 'microsite site homepage pages about cv bio biography press menu design builder domain', $page('microsite', ['screen' => 'design'])],
        ['Recently deleted', 'Sidebar › Recently deleted', 'Works you removed. Restore them from here.', 'trash bin deleted restore undo recover removed', $page('recently-deleted')],
        ['Support', 'Sidebar › Support', 'The Help site with guides for every part of Museum.Studio.', 'help guide documentation faq question contact support manual', static fn (): string => studio_support_origin()],

        // Commissions and sales tools
        [t('rentals.search.rent', 'Rent out a work'), t('rentals.search.rent_where', 'Sales › Rent out a work'), t('rentals.search.rent_what', 'Lend works for a fee to a film or TV set, a restaurant, an office or a gallery, with dates, money and paperwork.'), 'rent rental rentals lend loan hire lease borrow film tv movie set props production restaurant hotel office corporate staging fee per month per week', static fn (): string => url('sales', ['view' => 'rentals', 'add' => 'rental']) . '#rent-out-a-work'],
        [t('rentals.search.list', 'Rentals'), t('rentals.search.list_where', 'Sales › Rentals'), t('rentals.search.list_what', 'Every work out on rental, agreed or back, with what the renter still owes.'), 'rentals rented out on loan on set lent borrowed due back return condition receipt custody where is my painting', static fn (): string => url('sales', ['view' => 'rentals'])],
        ['Add a commission', 'Sales › Add a commission', 'A work you agreed to make for someone: deposit invoice, receipts and balance.', 'commission commissioned custom order job deposit down payment advance installment instalment 50% half upfront made to order bespoke', static fn (): string => url('sales', ['add' => 'commission']) . '#add-a-commission'],
        ['Record a sale made elsewhere', 'Sales › Record a sale made elsewhere', 'Record a sale made outside your Studio website, including Etsy, Instagram, email or in person.', 'sold myself cash cheque check bank transfer fair studio visit manual sale offline in person elsewhere Etsy Instagram email outside website record', static fn (): string => url('sales') . '#record-a-sale'],
        ['Statistics', 'Sales › View statistics', 'Sales by month, what you kept and what never went through.', 'stats statistics numbers chart graph report analytics yearly totals', static fn (): string => url('sales', ['stats' => 1])],
        ['Archived sales', 'Sales › Archived', t('search.sales.archived_summary', 'Canceled and refunded sales you put away.'), 'archive archived old cancelled refunded history', $page('sales', ['view' => 'archived'])],
        ['Refund or cancel a sale', 'Sales › a sale › Refund or cancel', 'Record money returned, or cancel an unpaid sale.', 'refund cancel return money back chargeback undo sale', $page('sales')],
        ['Mark as shipped', 'Sales › a sale › Mark as shipped', 'Add the carrier and tracking number when a sold work leaves.', 'ship shipped tracking carrier ups fedex dhl delivery courier send', $page('sales')],

        // Artwork record tabs
        ['Facts', $tabWhere('Facts'), 'Title, year, size, materials and edition.', 'title year size dimensions materials medium edition facts details weight', $tab('facts')],
        ['Words', $tabWhere('Words'), 'Caption, description and search keywords for this work.', 'description caption text writing statement story words keywords seo', $tab('words')],
        ['Images', $tabWhere('Images'), 'Photographs of the work, the front image and extra views.', 'photos pictures images upload front image main image gallery photographs', $tab('images')],
        ['Price', $tabWhere('Price'), 'Asking price, shipping price and what you keep.', 'price pricing cost asking amount value shipping price keep proceeds', $tab('price')],
        ['Who wants it', $tabWhere('Who wants it'), 'People interested in this work, offers and reservations.', 'interested interest reserve reserved hold waiting list buyer collector', $tab('interest')],
        ['Selling & shipping', $tabWhere('Selling & shipping'), 'Packing, weight, crate and how this work ships.', 'shipping packing crate box tube weight courier selling checkout buy', $tab('selling')],
        ['Paperwork', $tabWhere('Paperwork'), 'Certificate of Authenticity, invoice, receipt, packing slip and shipping label.', 'certificate authenticity coa invoice receipt packing slip shipping label documents print paperwork pdf', $tab('paperwork')],
        ['History', $tabWhere('History'), 'Every change to the record, with earlier versions.', 'history changes versions log audit undo previous', $tab('history')],
        ['Publish a work', 'Your works › open a work › Publish it', 'Put a finished work on your gallery and website.', 'publish go live online show public visible draft unpublish hide', $page('artworks')],
        ['Offer someone a price', 'Your works › open a work › Offer someone a price', 'Make a private price for one person, with its own link.', 'offer private price quote discount one person', $page('private-prices')],
        ['Collector wall views', 'Messages › an inquiry › Collector wall view', 'Rooms collectors saved with your work at true scale on their own wall.', 'wall view room mockup scale visualise visualize interior preview on wall', $page('contacts', ['view' => 'messages'])],

        // Settings drawer
        ['Settings: You', 'Settings › You', 'Your name, photo, bio and contact details.', 'profile name photo portrait bio biography about me artist statement cv', $settings('profile')],
        ['Settings: Studio', 'Settings › Studio', 'Studio name, address, email and phone used on paperwork.', 'studio address email phone business name paperwork letterhead units inches centimetres centimeters measurements time zone', $settings('studio')],
        ['Settings: Appearance', 'Settings › Appearance', 'What shows under each work, and the style of your website.', 'fonts colors colours theme style look appearance design layout columns', $settings('appearance')],
        ['Settings: Selling', 'Settings › Selling', 'Country, currency, business address, tax and who pays shipping.', 'selling regional currency second currency country numbers business address invoice tax vat moms sales tax gst rate registration shipping free shipping buyer pays', $settings('selling')],
        ['Settings: Shipping', 'Settings › Shipping', 'Where you ship from and your usual carriers and rules.', 'shipping origin carrier insurance customs international domestic', $settings('shipping')],
        ['Settings: Account', 'Settings › Account', 'Email, password and a copy of your records.', 'password email login security sign in', $settings('account')],

        // Features inside the screens above (issue #764).
        [t('search.place.import', 'Import'), t('search.place.import_where', 'Settings › Account › Import artwork into Museum.Studio'), t('search.place.import_what', 'Bring in the records you already have from a spreadsheet or another system.'), 'import spreadsheet csv excel xlsx artlogic artwork archive bring in move over migrate upload', $page('migrations')],
        [t('search.place.export', 'Export'), t('search.place.export_where', 'Settings › Account › Your records'), t('search.place.export_what', 'Download everything as a spreadsheet, or all your images.'), 'export download records backup back up copy spreadsheet images zip take my data', $settings('account')],
        [t('search.place.status', 'Status and availability'), $tabWhere(t('search.place.status_tab', 'Price')), t('search.place.status_what', 'Whether a work is available, on hold, sold or not for sale.'), 'status availability available for sale not for sale on hold sold reserved', $tab('price')],
        [t('search.place.public_prices', 'Public prices'), $tabWhere(t('search.place.public_prices_tab', 'Price')), t('search.place.public_prices_what', 'Show the price of a work on your gallery and website.'), 'public price public prices show price price on request', $tab('price'), 'public_prices'],
        [t('search.place.address', 'Web address'), t('search.place.address_where', 'Website › Web address'), t('search.place.address_what', 'The address of your website, ready to copy.'), 'web address url link address website', $page('microsite', ['screen' => 'address'])],
        [t('search.place.sharing', 'Search & sharing'), t('search.place.sharing_where', 'Website › Search & sharing'), t('search.place.sharing_what', 'How your website shows up on Google and when someone shares a link.'), 'search and sharing google sharing share seo search results link preview social', $page('microsite', ['screen' => 'sharing'])],
        [t('search.place.exhibitions', 'Exhibitions page'), t('search.place.exhibitions_where', 'Website › Exhibitions'), t('search.place.exhibitions_what', 'Your shows and exhibitions on your website.'), 'exhibitions exhibition shows show solo group events', $page('microsite', ['screen' => 'exhibitions'])],
        [t('search.place.contact', 'Contact page'), t('search.place.contact_where', 'Website › Contact'), t('search.place.contact_what', 'The page where visitors write to you from your website.'), 'contact page contact form get in touch reach me', $page('microsite', ['screen' => 'contact'])],
        [t('search.place.formats', 'Local dates and numbers'), t('search.place.formats_where', 'Settings › Selling'), t('search.place.formats_what', 'How dates and numbers are written for your country.'), 'date format dates number format numbers local formats decimal comma', $settings('selling'), 'local_formats'],
        [t('search.place.secondary_currency', 'Secondary currency'), t('search.place.secondary_currency_where', 'Settings › Selling › Second currency'), t('search.place.secondary_currency_what', 'Show a second currency next to your prices.'), 'secondary currency second currency other currency dual currency', $settings('selling'), 'secondary_currency'],
        [t('search.place.paper', 'Paper size'), t('search.place.paper_where', 'Settings › Selling › Paper'), t('search.place.paper_what', 'US Letter or A4 for invoices, receipts and certificates.'), 'paper size paper a4 us letter letter print size', $settings('selling'), 'paper_size'],
        [t('search.place.shipping_prices', 'Shipping prices'), t('search.place.shipping_prices_where', 'Settings › Selling'), t('search.place.shipping_prices_what', 'Your shipping price list and who pays for shipping.'), 'shipping prices shipping price rates shipping rates postage delivery cost', $settings('selling'), 'shipping'],
        [t('search.place.checkout_tax', 'Tax at checkout'), t('search.place.checkout_tax_where', 'Settings › Selling › Sales tax'), t('search.place.checkout_tax_what', 'Sales tax added when a collector buys on your website.'), 'checkout tax sales tax tax at checkout collect tax', $settings('selling'), 'tax_at_checkout'],
        [t('search.place.labels', 'Shipping label and Shipping summary'), $tabWhere(t('search.place.labels_tab', 'Paperwork')), t('search.place.labels_what', 'The address label for the box and the summary for the courier.'), 'address label shipping label shipping summary box label courier', $tab('paperwork'), 'sale_paperwork'],
        [t('search.place.commissions', 'Commissions'), t('search.place.commissions_where', 'Sales › Commissions'), t('search.place.commissions_what', 'Every commission, with its journal for the collector.'), 'commissions commission list journal commission journal collector updates progress', $page('sales', ['view' => 'commissions']), 'commissions'],
        [t('search.place.rental_terms', 'Rental agreement'), t('search.place.rental_terms_where', 'Sales › Rentals › Your rental terms'), t('search.place.rental_terms_what', 'Your own rental terms, printed with each rental.'), 'agreement contract rental agreement rental contract terms rental terms', static fn (): string => url('sales', ['view' => 'rentals'])],
        [t('search.place.sign_out', 'Sign out'), t('search.place.sign_out_where', 'Sidebar › Sign out'), t('search.place.sign_out_what', 'Leave Museum.Studio on this device.'), 'sign out log out logout signout leave exit', $page('logout'), null, 'sign-out'],
    ];
}

function studio_search_places(array $user, array $parsed, array $context): array
{
    $query = studio_search_lower(trim((string) ($parsed['raw'] ?? '')));
    if (mb_strlen($query) < 2) return [];
    // Two letters only find a place that has them as a word of its own, such as "A4".
    $short = mb_strlen($query) < 3;
    $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}%&]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn (string $w): bool => mb_strlen($w) >= 2));
    $skip = ['the', 'my', 'a', 'an', 'to', 'of', 'for', 'and', 'how', 'where', 'what', 'do', 'is', 'can', 'in', 'on', 'at', 'from', 'find', 'go', 'open', 'show', 'me', 'i'];
    $words = array_values(array_diff($words, $skip));
    if ($words === []) return [];
    $stem = static fn (string $w): string => mb_strlen($w) > 5 ? (string) preg_replace('/(ings|ing|ers|er|es|ed|s)$/u', '', $w) : $w;
    $items = [];
    foreach (studio_search_place_registry() as $index => $entry) {
        [$label, $where, $what, $vocabulary, $link] = $entry;
        $name = studio_search_lower($label);
        $haystack = ' ' . $name . ' ' . studio_search_lower($vocabulary) . ' ' . studio_search_lower($what) . ' ';
        $hits = 0;
        $nameHits = 0;
        $forgiven = 0;
        $tokens = null;
        foreach ($words as $word) {
            $w = $stem($word);
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '/u', $haystack) === 1) {
                $hits++;
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '/u', $name) === 1) $nameHits++;
                continue;
            }
            // Forgive a typo in a longer word ("comission", "certifcate").
            if (mb_strlen($word) < 5) continue;
            $tokens ??= array_unique(preg_split('/[^\p{L}\p{N}]+/u', $haystack, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $allowed = mb_strlen($word) >= 8 ? 2 : 1;
            foreach ($tokens as $token) {
                if (mb_strlen($token) >= 5 && abs(strlen($token) - strlen($word)) <= $allowed && levenshtein($word, $token) <= $allowed) {
                    $hits++;
                    $forgiven++;
                    if (str_contains($name, $token)) $nameHits++;
                    break;
                }
            }
        }
        if ($hits < count($words)) continue;
        $exact = $name === $query || str_contains(' ' . studio_search_lower($vocabulary) . ' ', ' ' . $query . ' ');
        if ($short && !$exact) continue;
        // A word read as a typo ranks below a word typed as it is: "settings" is Settings, not "getting".
        $score = ($exact ? 240 : 110) + 20 * $nameHits - 40 * $forgiven - $index * 0.01;
        $url = $link($context);
        $items[] = [
            'id' => 'place:' . $index,
            'domain' => 'places',
            'type' => 'Go to',
            'title' => $label,
            'subtitle' => $where,
            'meta' => [$what],
            'url' => $url,
            'external' => str_starts_with($url, 'https://'),
            'image' => null,
            'action' => $entry[6] ?? null,
            'score' => $score,
        ];
    }
    usort($items, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
    return array_slice($items, 0, 8);
}
