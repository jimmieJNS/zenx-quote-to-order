<?php
/**
 * zenX Quote-to-Order & Pay Link — shared manager.
 * Self-contained encapsulated plugin code. No core edits.
 * Copyright (C) 2026 zenX. GPL v2 or later; see LICENSE.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
class ZenxQuoteManager
{
    private static function q(string $sql)
    {
        global $db;
        return method_exists($db, 'ExecuteNoCache') ? $db->ExecuteNoCache($sql) : $db->Execute($sql);
    }
    public static function cfg(string $key, string $default = ''): string
    {
        $name = 'ZENX_QUOTE_' . $key;
        return defined($name) ? (string)constant($name) : $default;
    }
    public static function enabled(): bool { return self::cfg('ENABLED', 'true') === 'true'; }
    /** Require first + last name on customer quote requests. */
    public static function requireFullName(): bool { return self::cfg('REQUIRE_FULL_NAME', 'false') === 'true'; }
    /** Require a full delivery/job address on customer quote requests. */
    public static function requireDeliveryAddress(): bool { return self::cfg('REQUIRE_DELIVERY_ADDRESS', 'false') === 'true'; }
    /** First and last name (initials alone do not count as full). */
    public static function isFullName(string $name): bool
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $parts = array_values(array_filter($parts, static fn($part) => $part !== ''));
        if (count($parts) < 2) return false;
        foreach ([$parts[0], $parts[count($parts) - 1]] as $part) {
            $letters = preg_replace('/[^\p{L}]/u', '', $part) ?? '';
            if ((preg_match_all('/\p{L}/u', $letters) ?: 0) < 2) return false;
        }
        return true;
    }
    /** Normalize street/city/state/ZIP from any of our answer keys. */
    public static function deliveryAddressFromAnswers(array $a): array
    {
        $pick = static function (array $keys) use ($a): string {
            foreach ($keys as $key) {
                $value = $a[$key] ?? '';
                if (is_string($value) && trim($value) !== '') return trim($value);
            }
            return '';
        };
        return [
            'street' => substr($pick(['delivery_street', 'street', 'delivery_address', 'address']), 0, 128),
            'city' => substr($pick(['town', 'city', 'delivery_city']), 0, 80),
            'state' => substr($pick(['state', 'delivery_state']), 0, 32),
            'zip' => substr($pick(['zip', 'postcode', 'delivery_zip']), 0, 12),
        ];
    }
    /** '' when the delivery address is complete, else the customer message. */
    public static function deliveryAddressError(array $a): string
    {
        $address = self::deliveryAddressFromAnswers($a);
        if (strlen($address['street']) < 5) {
            return 'Please enter the full delivery street address.';
        }
        if (strlen($address['city']) < 2) {
            return 'Please enter the delivery town / city.';
        }
        if (!preg_match("/^[A-Za-z][A-Za-z .'-]{1,31}$/", $address['state'])) {
            return 'Please enter the delivery state.';
        }
        if ($address['zip'] === '') {
            return 'Please enter the delivery ZIP code so we can quote the delivery or freight.';
        }
        if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z \-]{2,11}$/', $address['zip'])) {
            return 'Please check the delivery ZIP / postal code.';
        }
        return '';
    }
    /** One-line delivery address for summaries ('' when none given). */
    public static function formatDeliveryAddress(array $a): string
    {
        $address = self::deliveryAddressFromAnswers($a);
        $cityStateZip = trim($address['city']
            . ($address['state'] !== '' ? ($address['city'] !== '' ? ', ' : '') . $address['state'] : '')
            . ($address['zip'] !== '' ? ' ' . $address['zip'] : ''));
        return trim($address['street']
            . ($cityStateZip !== '' ? ($address['street'] !== '' ? ', ' : '') . $cityStateZip : ''));
    }
    public static function e($v): string { return htmlspecialchars(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8'); }
    public static function money(float $v): string
    {
        global $currencies;
        if (isset($currencies) && is_object($currencies) && method_exists($currencies, 'format')) {
            // Zen Cart stores some symbols as HTML entities
            // (&pound;, &euro;): decode so plain text, the PDF and
            // the HTML email (which escapes again) all show the
            // symbol itself, never the entity text.
            return html_entity_decode((string)$currencies->format($v),
                ENT_QUOTES, 'UTF-8');
        }
        return '$' . number_format($v, 2);
    }
    /** Currency code in use (USD, GBP, ...), '' when unknown. */
    public static function currencyCode(): string
    {
        global $currencies;
        $code = (string)($_SESSION['currency'] ?? '');
        if ($code === '' && isset($currencies) && is_object($currencies)
            && !empty($currencies->currencies) && is_array($currencies->currencies)) {
            $code = (string)array_key_first($currencies->currencies);
        }
        if ($code === '' && defined('DEFAULT_CURRENCY')) {
            $code = (string)DEFAULT_CURRENCY;
        }
        return preg_match('/^[A-Za-z]{3}$/', $code) ? strtoupper($code) : '';
    }
    /**
     * Amount for the built-in PDF fonts (Helvetica, WinAnsi): when
     * the currency symbol has no glyph there (rupee sign, Polish
     * zl with its stroke, ...), print the currency code instead of
     * dropping or mangling the symbol.
     */
    public static function pdfMoney(float $v): string
    {
        $text = self::money($v);
        $converted = iconv('UTF-8', 'Windows-1252//IGNORE', $text);
        if ($converted === false
            || preg_match('/[^\x00-\x7F]/u', $text)
            && iconv('Windows-1252', 'UTF-8', $converted) !== $text) {
            $code = self::currencyCode();
            if ($code !== '') {
                return $code . ' ' . number_format($v, 2);
            }
        }
        return $text;
    }
    /** Text safe for the PDF fonts: WinAnsi, dashes/quotes folded. */
    public static function pdfText(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        $s = str_replace(["\u{2014}", "\u{2013}", "\u{2022}", "\u{2019}",
            "\u{201c}", "\u{201d}"], ['-', '-', '-', "'", '"', '"'], $s);
        $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        return $converted === false ? $s : $converted;
    }
    public static function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }
    /** qty() for <input type=number> values: no thousands
     *  separator — "3,964" is invalid there and the browser
     *  shows the box blank (Dec 23, 2026 Sergi quote). */
    public static function qtyInput($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); }

    /** Decode stored HTML entities and strip markup for customer copy. */
    public static function cleanCustomerText($value, bool $multiline = false): string
    {
        $text = (string)$value;
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            if ($decoded === $text) break;
            $text = $decoded;
        }
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        // Real tags only: strip_tags() would also cut "<2 weeks".
        $text = preg_replace('/<!--.*?-->|<\/?[A-Za-z][^<>]*>/s', '', $text) ?? $text;
        $text = str_replace(["\xc2\xa0", '&nbsp;'], ' ', $text);
        // Drop any entity that survived decoding rather than printing it.
        $text = preg_replace('/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', '', $text) ?? $text;
        $text = str_replace("\r\n", "\n", $text);
        if ($multiline) {
            $lines = array_map(static fn($line) => trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line),
                explode("\n", $text));
            return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
        }
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
    /**
     * True only for text clearly meant for staff: marked "Internal:"
     * or "Staff:", or saying not to send it. Line notes also hide
     * cost and margin remarks left on older quotes.
     */
    private static function hasInternalWording(string $text, bool $lineNote = false): bool
    {
        // Only an explicit staff marker hides text. Ordinary words
        // must never make a customer line vanish: "profit sharing
        // kit" is a product and "Please do not send cash." is a
        // customer instruction. Staff notes belong in the Internal
        // notes field; a note starting "Internal:" / "Staff:" (or
        // saying staff/internal only) is still withheld, and the
        // admin warns on save when a note will be hidden.
        return (bool)preg_match(
            '/^\s*(internal|staff)( only| note)?\s*[:\-]|\b(staff only|internal only|do not send (this|to (the )?customer))\b/i',
            $text);
    }
    /** Would this line note / message line be hidden from the customer? */
    public static function hiddenFromCustomer(string $text, bool $lineNote = false): bool
    {
        $clean = self::cleanCustomerText($text, !$lineNote);
        if ($clean === '') return false;
        if ($lineNote) return self::hasInternalWording($clean, true);
        foreach (explode("\n", $clean) as $line) {
            if (self::hasInternalWording($line)) return true;
        }
        return false;
    }
    /** Line note as the customer sees it ('' when it is a staff note). */
    public static function customerLineNote(array $item): string
    {
        $note = self::cleanCustomerText($item['note'] ?? '');
        return ($note === '' || self::hasInternalWording($note, true)) ? '' : $note;
    }
    /** Customer message with entities decoded and staff lines withheld. */
    public static function customerMessageText(array $quote): string
    {
        $message = self::cleanCustomerText($quote['customer_message'] ?? '', true);
        if ($message === '') return '';
        $kept = [];
        foreach (explode("\n", $message) as $line) {
            if (!self::hasInternalWording($line)) $kept[] = $line;
        }
        return trim(implode("\n", $kept));
    }
    /**
     * Service/fee lines never count as boxes, area or freight
     * weight. The per-line Service choice in admin (Auto / Service
     * / Goods) is exact and always wins; Auto falls back to the
     * name check below for lines staff have not classified.
     */
    public static function isServiceLine(array $item): bool
    {
        $flag = $item['is_service'] ?? null;
        if ($flag !== null && $flag !== '') return !empty($flag);
        return self::isServiceLineName((string)($item['products_name']
            ?? $item['name'] ?? ''));
    }
    public static function isServiceLineName(string $name): bool
    {
        $n = strtolower(self::cleanCustomerText($name));
        // Goods whose names merely contain a work word are not
        // services: "Labor Law Poster", "Tire Repair" (a kit),
        // "Garbage Disposal 1/2 HP", "Installation Adhesive".
        // Only wording that names the work itself counts, and a
        // size/model suffix means it is a product.
        if (preg_match('/\b(kit|kits|poster|adhesive|mortar|supplies|supply)\b/', $n)
            || preg_match('/\d\s*(\/\d+)?\s*(hp|in|inch|"|oz|lb|gal|ct)\b/', $n)) {
            return false;
        }
        return (bool)preg_match('/^(labor|labour|demolition|disposal|appliance moving|tariff fee)\b/', $n)
            || (bool)preg_match('/\b(labor|labour|demolition|disposal)\s+(fee|charge|service)\b/', $n)
            || (bool)preg_match('/\b(installation|install|demo|repair)(\s+(fee|charge|service))?\s*(\([^)]*\))?$/', $n)
            || (bool)preg_match('/^(installation|installing|install)\s*($|[-:(]|of\b)/', $n)
            || (bool)preg_match('/^demo\s*($|[-:(]|of\b|and\b|existing\b|old\b)/', $n);
    }
    /** True once the v1.2.29 shipping-label column exists. */
    public static function hasShippingLabelSchema(): bool
    {
        static $has = null;
        if ($has === null) {
            global $db;
            $r = $db->Execute("SHOW COLUMNS FROM " . self::quotesTable()
                . " LIKE 'shipping_label'");
            $has = !$r->EOF;
        }
        return $has;
    }
    /** True once the per-line Service choice column exists. */
    public static function hasServiceColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            $r = self::q("SHOW COLUMNS FROM " . self::itemsTable()
                . " LIKE 'is_service'");
            $has = !$r->EOF;
        }
        return $has;
    }
    public static function requestsTable(): string
    {
        return self::table('requests');
    }
    /**
     * Guest-request rate limit kept in the database (by visitor IP
     * and by email address), so a fresh session does not reset it.
     * Each request emails the typed address, so this also caps
     * mail sent to an address someone else typed. Limit is the
     * Requests Per Hour setting (default 5, 0 = off).
     */
    public static function requestRateLimited(string $email): bool
    {
        $limit = (int)self::cfg('REQUEST_LIMIT_PER_HOUR', '5');
        if ($limit <= 0) return false;
        self::ensureRequestsTable();
        $ipHash = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $r = self::q("SELECT COUNT(*) AS c FROM " . self::requestsTable()
            . " WHERE date_added > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
            . " AND (ip_hash = '" . $ipHash . "' OR email = '"
            . zen_db_input(strtolower(trim($email))) . "')");
        return !$r->EOF && (int)$r->fields['c'] >= $limit;
    }
    public static function recordRequest(string $email): void
    {
        if ((int)self::cfg('REQUEST_LIMIT_PER_HOUR', '5') <= 0) return;
        self::ensureRequestsTable();
        global $db;
        $db->Execute("INSERT INTO " . self::requestsTable()
            . " (ip_hash, email, date_added) VALUES ('"
            . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '')) . "','"
            . zen_db_input(strtolower(trim($email))) . "',NOW())");
        // Keep the log small: rows older than a day never count.
        $db->Execute("DELETE FROM " . self::requestsTable()
            . " WHERE date_added < DATE_SUB(NOW(), INTERVAL 1 DAY)");
    }
    private static function ensureRequestsTable(): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::requestsTable() . " (
            request_id int(11) NOT NULL AUTO_INCREMENT,
            ip_hash char(64) NOT NULL DEFAULT '',
            email varchar(255) NOT NULL DEFAULT '',
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (request_id),
            KEY idx_ip (ip_hash, date_added),
            KEY idx_email (email(191), date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }
    /**
     * Has this quote's customer link reached the Quote Link
     * Lifetime setting (days since sent, or since the request when
     * never sent; 0 = links never expire)?
     */
    public static function linkExpired(array $quote): bool
    {
        $days = (int)self::cfg('LINK_EXPIRY_DAYS', '180');
        if ($days <= 0) return false;
        $basis = trim((string)($quote['sent_date'] ?? ''));
        if ($basis === '' || $basis === '0000-00-00 00:00:00') {
            $basis = trim((string)($quote['date_added'] ?? ''));
        }
        $time = $basis !== '' ? strtotime($basis) : false;
        return $time !== false && $time < time() - $days * 86400;
    }
    public static function statuses(): array
    {
        return [
            'new' => 'New Request', 'draft' => 'Draft', 'sent' => 'Sent', 'viewed' => 'Viewed',
            'accepted' => 'Accepted', 'converted' => 'Converted to Order', 'declined' => 'Declined',
            'expired' => 'Expired', 'cancelled' => 'Cancelled',
        ];
    }
    public static function statusLabel(string $s): string { return self::statuses()[$s] ?? ucfirst(str_replace('_', ' ', $s)); }
    private static function table(string $suffix): string
    {
        $const = 'TABLE_ZENX_QUOTE_' . strtoupper($suffix);
        if (defined($const)) return (string)constant($const);
        return (defined('DB_PREFIX') ? DB_PREFIX : '') . 'zenx_quote_' . $suffix;
    }
    public static function quotesTable(): string { return self::table('quotes'); }
    public static function itemsTable(): string { return self::table('items'); }
    public static function historyTable(): string { return self::table('history'); }
    public static function versionsTable(): string { return self::table('versions'); }

    public static function productRow(int $productsId): ?array
    {
        global $db;
        if ($productsId <= 0) return null;
        $lang = defined('DEFAULT_LANGUAGE') ? 1 : 1;
        if (isset($_SESSION['languages_id'])) $lang = (int)$_SESSION['languages_id'];
        $r = self::q("SELECT p.products_id, p.products_model, p.products_price, p.products_status,"
            . " p.master_categories_id, p.product_is_call, p.products_weight, p.products_quantity_order_min,"
            . " p.products_quantity_order_units, pd.products_name, pd.products_description"
            . " FROM " . TABLE_PRODUCTS . " p LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
            . " ON pd.products_id = p.products_id AND pd.language_id = " . $lang
            . " WHERE p.products_id = " . $productsId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }
    public static function productByModel(string $model): ?array
    {
        global $db;
        $model = trim($model);
        if ($model === '') return null;
        $r = self::q("SELECT products_id FROM " . TABLE_PRODUCTS . " WHERE products_model = '"
            . zen_db_input($model) . "' ORDER BY products_id LIMIT 1");
        return $r->EOF ? null : self::productRow((int)$r->fields['products_id']);
    }

    /**
     * Contact details for pre-filling a quote request from a logged-in
     * customer's account. Company and the delivery address come from
     * the default address book entry (company falls back to any
     * address entry that has one). Returns
     * name/email/phone/company/street/city/state/zip; blanks when
     * unknown. Logging in only pre-fills — guests type the same fields.
     */
    public static function customerPrefill(int $customerId): array
    {
        $out = ['name' => '', 'email' => '', 'phone' => '', 'company' => '',
            'street' => '', 'city' => '', 'state' => '', 'zip' => '',
            'country' => ''];
        if ($customerId <= 0) return $out;
        $customers = defined('TABLE_CUSTOMERS') ? TABLE_CUSTOMERS : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'customers');
        $addressBook = defined('TABLE_ADDRESS_BOOK') ? TABLE_ADDRESS_BOOK : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'address_book');
        $zones = defined('TABLE_ZONES') ? TABLE_ZONES : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'zones');
        $r = self::q("SELECT c.customers_firstname, c.customers_lastname,"
            . " c.customers_email_address, c.customers_telephone,"
            . " COALESCE(NULLIF(TRIM(ab.entry_company), ''),"
            . " (SELECT NULLIF(TRIM(ab2.entry_company), '') FROM " . $addressBook . " ab2"
            . " WHERE ab2.customers_id = c.customers_id AND TRIM(ab2.entry_company) <> ''"
            . " ORDER BY ab2.address_book_id LIMIT 1), '') AS entry_company,"
            . " COALESCE(ab.entry_street_address, '') AS entry_street_address,"
            . " COALESCE(ab.entry_city, '') AS entry_city,"
            . " COALESCE(NULLIF(TRIM(ab.entry_state), ''), z.zone_code, '') AS entry_state,"
            . " COALESCE(ab.entry_postcode, '') AS entry_postcode,"
            . " COALESCE((SELECT countries_name FROM " . TABLE_COUNTRIES
            . " WHERE countries_id = ab.entry_country_id LIMIT 1), '')"
            . " AS entry_country"
            . " FROM " . $customers . " c"
            . " LEFT JOIN " . $addressBook . " ab"
            . " ON ab.address_book_id = c.customers_default_address_id AND ab.customers_id = c.customers_id"
            . " LEFT JOIN " . $zones . " z ON z.zone_id = ab.entry_zone_id"
            . " WHERE c.customers_id = " . $customerId . " LIMIT 1");
        if ($r->EOF) return $out;
        $f = $r->fields;
        $out['name'] = trim((string)($f['customers_firstname'] ?? '') . ' ' . (string)($f['customers_lastname'] ?? ''));
        $out['email'] = trim((string)($f['customers_email_address'] ?? ''));
        $out['phone'] = trim((string)($f['customers_telephone'] ?? ''));
        $out['company'] = trim((string)($f['entry_company'] ?? ''));
        $out['street'] = trim((string)($f['entry_street_address'] ?? ''));
        $out['city'] = trim((string)($f['entry_city'] ?? ''));
        $out['state'] = trim((string)($f['entry_state'] ?? ''));
        $out['zip'] = trim((string)($f['entry_postcode'] ?? ''));
        $out['country'] = trim((string)($f['entry_country'] ?? ''));
        return $out;
    }

    /**
     * Product search for quote-form autocomplete. Matches product name
     * or model (active products only) and returns the fields the form
     * needs to fill a line, including square-foot area context.
     */
    public static function searchProducts(string $term, int $limit = 10): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) return [];
        $limit = max(1, min(20, $limit));
        $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], zen_db_input($term));
        $manufacturers = defined('TABLE_MANUFACTURERS') ? TABLE_MANUFACTURERS
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'manufacturers');
        $r = self::q("SELECT p.products_id, p.products_model, p.products_price, p.products_status,"
            . " p.master_categories_id, p.product_is_call, p.products_quantity_order_min,"
            . " p.products_quantity_order_units, pd.products_name, pd.products_description,"
            . " COALESCE(m.manufacturers_name, '') AS manufacturers_name"
            . " FROM " . TABLE_PRODUCTS . " p"
            . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
            . " ON pd.products_id = p.products_id AND pd.language_id = " . $lang
            . " LEFT JOIN " . $manufacturers . " m ON m.manufacturers_id = p.manufacturers_id"
            . " WHERE p.products_status = 1 AND (pd.products_name LIKE '%" . $like . "%'"
            . " OR p.products_model LIKE '%" . $like . "%')"
            . " ORDER BY (p.products_model = '" . zen_db_input($term) . "') DESC,"
            . " (p.products_model LIKE '" . $like . "%') DESC,"
            . " (pd.products_name LIKE '" . $like . "%') DESC, pd.products_name, p.products_id"
            . " LIMIT " . $limit);
        $out = [];
        while (!$r->EOF) {
            $p = $r->fields;
            $info = self::areaInfo($p);
            $out[] = [
                'products_id' => (int)$p['products_id'],
                'name' => (string)($p['products_name'] ?? ''),
                'model' => (string)($p['products_model'] ?? ''),
                'manufacturer' => (string)($p['manufacturers_name'] ?? ''),
                'is_area' => (bool)$info['is_area'],
                'coverage_sqft' => (float)$info['coverage'],
                'area_mode' => (int)$info['mode'],
            ];
            $r->MoveNext();
        }
        return $out;
    }

    /**
     * Product search for the ADMIN quote line editor (v1.2.11).
     * Staff only — the admin endpoint checks the admin session and
     * security token before calling this; prices/stock must never be
     * added to the public searchProducts() above. Matches product
     * name or model (partial; exact model first), active products
     * only, and returns everything selecting a result fills into a
     * quote line: product linkage, name, model, unit price with its
     * basis (each / per carton with coverage / per sq ft), coverage,
     * thumbnail, manufacturer and stock. Names are entity-decoded
     * (19.7" not 19.7&quot;); the caller JSON-encodes and the admin
     * JS inserts them as text, never HTML.
     */
    public static function searchProductsAdmin(string $term, int $limit = 15): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) return [];
        $limit = max(1, min(15, $limit));
        $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], zen_db_input($term));
        $manufacturers = defined('TABLE_MANUFACTURERS') ? TABLE_MANUFACTURERS
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'manufacturers');
        $r = self::q("SELECT p.products_id, p.products_model, p.products_price, p.products_status,"
            . " p.products_image, p.products_quantity, p.master_categories_id, p.product_is_call,"
            . " p.products_quantity_order_min, p.products_quantity_order_units, p.products_weight,"
            . " pd.products_name, pd.products_description,"
            . " COALESCE(m.manufacturers_name, '') AS manufacturers_name"
            . " FROM " . TABLE_PRODUCTS . " p"
            . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
            . " ON pd.products_id = p.products_id AND pd.language_id = " . $lang
            . " LEFT JOIN " . $manufacturers . " m ON m.manufacturers_id = p.manufacturers_id"
            . " WHERE p.products_status = 1 AND (pd.products_name LIKE '%" . $like . "%'"
            . " OR p.products_model LIKE '%" . $like . "%')"
            . " ORDER BY (p.products_model = '" . zen_db_input($term) . "') DESC,"
            . " (p.products_model LIKE '" . $like . "%') DESC,"
            . " (pd.products_name LIKE '" . $like . "%') DESC, pd.products_name, p.products_id"
            . " LIMIT " . $limit);
        $out = [];
        while (!$r->EOF) {
            $p = $r->fields;
            $info = self::areaInfo($p);
            // Sale/special/group price, not the bare list price.
            $catalogPrice = round(max(0.0,
                self::startingPrice((int)$p['products_id'])), 2);
            $coverage = (float)$info['coverage'];
            $unitBasis = 'each';
            $unitPrice = $catalogPrice;
            $priceContext = self::money($catalogPrice) . ' each';
            if (!empty($info['is_area']) && (int)$info['mode'] === 2 && $coverage > 0) {
                $unitBasis = 'carton';
                if (self::cfg('AREA_PRICE_BASIS', 'per_sqft') === 'per_carton') {
                    $unitPrice = $catalogPrice;
                    $priceContext = self::money($unitPrice) . ' per carton ('
                        . self::qty($coverage) . ' sq ft/carton)';
                } else {
                    $unitPrice = round($catalogPrice * $coverage, 2);
                    $priceContext = self::money($unitPrice) . ' per carton ('
                        . self::qty($coverage) . ' sq ft/carton at '
                        . self::money($catalogPrice) . '/sq ft)';
                }
            } elseif (!empty($info['is_area']) && in_array((int)$info['mode'], [1, 6], true)) {
                $unitBasis = 'sqft';
                $priceContext = self::money($catalogPrice) . ' per sq ft';
            } elseif ($coverage > 0 && !empty($info['is_area'])) {
                $priceContext .= ' · ' . self::qty($coverage) . ' sq ft/carton';
            }
            if (!empty($p['product_is_call'])) {
                $priceContext = 'Call for price'
                    . ($catalogPrice > 0 ? ' (catalog ' . $priceContext . ')' : '');
            }
            $stock = (float)($p['products_quantity'] ?? 0);
            $image = trim((string)($p['products_image'] ?? ''));
            $imageUrl = '';
            if ($image !== '') {
                $base = defined('DIR_WS_CATALOG_IMAGES') ? (string)DIR_WS_CATALOG_IMAGES
                    : ((defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : '/')
                        . (defined('DIR_WS_IMAGES') ? (string)DIR_WS_IMAGES : 'images/'));
                $imageUrl = $base . implode('/', array_map('rawurlencode',
                    explode('/', ltrim($image, '/'))));
            }
            $out[] = [
                'products_id' => (int)$p['products_id'],
                'name' => html_entity_decode((string)($p['products_name'] ?? ''),
                    ENT_QUOTES, 'UTF-8'),
                'model' => html_entity_decode((string)($p['products_model'] ?? ''),
                    ENT_QUOTES, 'UTF-8'),
                'manufacturer' => html_entity_decode(
                    (string)($p['manufacturers_name'] ?? ''), ENT_QUOTES, 'UTF-8'),
                'image_url' => $imageUrl,
                'price' => $catalogPrice,
                'unit_price' => $unitPrice,
                'unit_basis' => $unitBasis,
                'coverage_sqft' => $coverage,
                'price_context' => $priceContext,
                'is_call' => !empty($p['product_is_call']),
                'is_area' => (bool)$info['is_area'],
                'area_mode' => (int)$info['mode'],
                'stock_qty' => $stock,
                'weight_parts' => self::lineWeightParts(
                    ['unit_basis' => $unitBasis], $p),
                'stock_label' => $stock > 0
                    ? 'In stock (' . self::qty($stock) . ')'
                    : 'Out of stock (0)',
            ];
            $r->MoveNext();
        }
        return $out;
    }
    /** Should the Request a Quote button show for this product? */
    public static function buttonForProduct(array $product): bool
    {
        if (!self::enabled()) return false;
        $mode = self::cfg('BUTTON_MODE', 'product_cart');
        if ($mode === 'off' || $mode === 'cart') return false;
        $scope = self::cfg('BUTTON_SCOPE', 'all');
        if ($scope === 'call_for_price' && empty($product['product_is_call'])) return false;
        // Blank = all categories. Otherwise the product's master
        // category must be inside one of the configured category
        // trees (a top category covers all descendants), minus any
        // excluded trees / excluded category names.
        return self::productInCategoryScope($product, self::categoryIdList('BUTTON_CATEGORIES'), true);
    }
    public static function cartButtonEnabled(): bool
    {
        return self::enabled() && in_array(self::cfg('BUTTON_MODE', 'product_cart'), ['cart', 'product_cart'], true);
    }

    /**
     * Should Send Cart for Quote show for this cart? Only when at
     * least one cart line is quote-eligible under the same scope the
     * product-page button uses (button category trees minus excluded
     * trees/names, plus the Call-for-Price scope when set). A cart of
     * tools/supplies only gets no button; a mixed cart does. Shops
     * with blank button categories (fresh installs) keep the button
     * for every non-empty cart, as before.
     */
    public static function cartQuoteEligible(array $cartProducts): bool
    {
        if (!self::cartButtonEnabled()) return false;
        $scope = self::cfg('BUTTON_SCOPE', 'all');
        $allowed = self::categoryIdList('BUTTON_CATEGORIES');
        foreach ($cartProducts as $cp) {
            $product = self::productRow((int)($cp['id'] ?? $cp['products_id'] ?? 0));
            if (!$product) continue;
            if ($scope === 'call_for_price' && empty($product['product_is_call'])) continue;
            if (self::productInCategoryScope($product, $allowed, true)) return true;
        }
        return false;
    }

    /** Comma-list config value as a list of category IDs. */
    public static function categoryIdList(string $cfgKey): array
    {
        return array_values(array_filter(array_map('intval',
            array_map('trim', explode(',', self::cfg($cfgKey, ''))))));
    }
    /** Category names for IDs, in the current language. */
    private static function categoryNames(array $ids): array
    {
        if ($ids === []) return [];
        $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
        $names = [];
        $r = self::q("SELECT categories_id, categories_name FROM " . TABLE_CATEGORIES_DESCRIPTION
            . " WHERE language_id = " . $lang . " AND categories_id IN ("
            . implode(',', array_map('intval', $ids)) . ")");
        while (!$r->EOF) { $names[(int)$r->fields['categories_id']] = (string)$r->fields['categories_name']; $r->MoveNext(); }
        return $names;
    }
    /**
     * Is this product inside an allowed category tree and outside every
     * excluded tree/name? Matching uses the product's master category
     * ancestry (master category first, then parents), so configuring a
     * top category covers all of its descendants. Excluded category
     * names match as case-insensitive substrings of any ancestor name
     * (e.g. "Moldings,Accessories" hides every Moldings/Accessories
     * subcategory in the tree without listing hundreds of IDs).
     */
    private static function productInCategoryScope(array $product, array $allowed, bool $applyExclusions): bool
    {
        $ancestors = self::categoryAncestors((int)($product['master_categories_id'] ?? 0));
        if ($ancestors === []) return $allowed === [];
        if ($allowed !== [] && array_intersect($allowed, $ancestors) === []) return false;
        if ($applyExclusions) {
            $excludedIds = self::categoryIdList('BUTTON_EXCLUDE_CATEGORIES');
            if ($excludedIds !== [] && array_intersect($excludedIds, $ancestors) !== []) return false;
            $patterns = array_values(array_filter(array_map('trim',
                explode(',', self::cfg('BUTTON_EXCLUDE_CATEGORY_NAMES', '')))));
            if ($patterns !== []) {
                foreach (self::categoryNames($ancestors) as $name) {
                    foreach ($patterns as $pattern) {
                        if ($pattern !== '' && stripos($name, $pattern) !== false) return false;
                    }
                }
            }
        }
        return true;
    }
    public static function buttonLabel(): string
    {
        $label = trim(self::cfg('BUTTON_LABEL', ''));
        return $label !== '' ? $label : 'Request a Quote';
    }
    /**
     * Should the product-page quote popup questionnaire open for this
     * product? Blank questionnaire categories = wherever the button
     * shows; otherwise the product must also be inside that tree, so a
     * store can show the button (full form) on more categories than
     * the popup (e.g. button on cabinets later, popup flooring-only).
     */
    public static function questionnaireForProduct(array $product): bool
    {
        if (!self::enabled() || self::cfg('QUESTIONNAIRE_ENABLED', 'false') !== 'true') return false;
        if (!self::buttonForProduct($product)) return false;
        $cats = self::categoryIdList('QUESTIONNAIRE_CATEGORIES');
        if ($cats === []) return true;
        return self::productInCategoryScope($product, $cats, true);
    }
    /** Is one questionnaire question switched on? $key: current_floor etc. */
    public static function questionnaireAsk(string $key): bool
    {
        // Trade-specific questions are opt-in: a fresh install asks
        // only generic questions until the shop enables its own.
        $optIn = ['size', 'current_floor', 'install', 'stairs', 'transitions', 'addons'];
        $default = in_array($key, $optIn, true) ? 'false' : 'true';
        return self::cfg('QUESTIONNAIRE_ASK_' . strtoupper($key), $default) === 'true';
    }
    /** Configurable popup question heading; blank = $default. */
    public static function questionnaireLabel(string $key, string $default): string
    {
        $label = trim(self::cfg('QUESTIONNAIRE_LABEL_' . strtoupper($key), ''));
        return $label !== '' ? $label : $default;
    }
    public static function questionnaireTitle(): string
    {
        $title = trim(self::cfg('QUESTIONNAIRE_TITLE', ''));
        return $title !== '' ? $title : 'Request a Quote';
    }
    public static function questionnaireIntro(): string
    {
        $intro = trim(self::cfg('QUESTIONNAIRE_INTRO', ''));
        return $intro !== '' ? $intro
            : 'Answer a few questions about your project and we will email you a priced quote. '
            . 'Quantities below are an estimate only — we will confirm pricing and quantities with you.';
    }
    /** Popup fulfillment question heading (configurable). */
    public static function questionnaireFulfillmentLabel(): string
    {
        $label = trim(self::cfg('QUESTIONNAIRE_FULFILLMENT_LABEL', ''));
        return $label !== '' ? $label : 'How do you want to get it?';
    }
    /**
     * Is the popup "Delivery to job site" choice offered? (v1.2.26)
     * Default yes, as before. Shops that always ship freight turn
     * it off in Settings > Fulfillment labels: the choice leaves
     * the popup (saved forms included, without editing the form),
     * and a delivery answer posted anyway (old cached popup) is
     * stored as Ship it (freight) instead of local delivery.
     * Admin fulfillment types (Local delivery / Installation job
     * site) are staff-side and unaffected.
     */
    public static function fulfillmentDeliveryOffered(): bool
    {
        return self::cfg('QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED', 'true') !== 'false';
    }
    /** One popup fulfillment label, offered or not (for old quotes). */
    public static function fulfillmentOptionLabel(string $value): string
    {
        $defaults = [
            'pickup' => 'Pickup at store',
            'delivery' => 'Delivery to job site',
            'ship' => 'Ship it (freight)',
            'not_sure' => 'Not sure yet',
        ];
        if (!isset($defaults[$value])) return $value;
        $label = trim(self::cfg('QUESTIONNAIRE_FULFILLMENT_'
            . strtoupper($value) . '_LABEL', ''));
        return $label !== '' ? $label : $defaults[$value];
    }
    /**
     * Popup fulfillment choices, value => label. Labels are
     * configurable; blank config falls back to these generic
     * defaults. Shown for installation and materials-only alike —
     * the customer always picks, nothing is preselected.
     */
    public static function questionnaireFulfillmentOptions(): array
    {
        $options = [];
        foreach (['pickup', 'delivery', 'ship', 'not_sure'] as $value) {
            if ($value === 'delivery' && !self::fulfillmentDeliveryOffered()) continue;
            $options[$value] = self::fulfillmentOptionLabel($value);
        }
        return $options;
    }
    /**
     * Installation service area entries (v1.2.24): comma list of
     * ZIP codes, ZIP prefixes ending in * (e.g. 346*), and/or town
     * names. Blank (the fresh-install default) = no restriction:
     * installation is offered everywhere, exactly as before.
     */
    public static function installServiceArea(): array
    {
        $entries = [];
        foreach (preg_split('/[,;\r\n]+/', self::cfg('INSTALL_SERVICE_AREA', '')) as $entry) {
            $entry = trim((string)$entry);
            if ($entry !== '') $entries[] = $entry;
        }
        return $entries;
    }
    /** Note shown when the job is outside the installation area. */
    public static function installOutsideNote(): string
    {
        return 'Installation is only available in our local service area, '
            . 'so this quote will be for materials only. '
            . 'Call us if you think we can reach your job.';
    }
    /**
     * Is a job town/ZIP inside the installation service area?
     * 'unrestricted' (no area set), 'inside', 'outside', or
     * 'unknown' (not enough location given to tell — the choice
     * is left alone and staff confirm). A ZIP decides on its own
     * when given (town names repeat across states); with no ZIP,
     * the town is matched against the town entries.
     */
    public static function installAreaStatus(string $town, string $zip): string
    {
        $entries = self::installServiceArea();
        if ($entries === []) return 'unrestricted';
        $zip5 = preg_match('/^(\d{5})/', trim($zip), $m) ? $m[1] : '';
        if ($zip5 !== '') {
            foreach ($entries as $entry) {
                if (preg_match('/^(\d{3,5})(\*?)$/', $entry, $em)
                    && ($em[2] === '*' ? strpos($zip5, $em[1]) === 0 : $zip5 === $em[1])) {
                    return 'inside';
                }
            }
            return 'outside';
        }
        $townNorm = strtolower(trim((string)preg_replace('/[^a-z0-9 ]+/i', ' ', $town)));
        $townNorm = trim((string)preg_replace('/\s+/', ' ', $townNorm));
        if ($townNorm === '') return 'unknown';
        $hasTownEntries = false;
        foreach ($entries as $entry) {
            if (preg_match('/^\d{3,5}\*?$/', $entry)) continue;
            $hasTownEntries = true;
            $entryNorm = strtolower(trim((string)preg_replace('/[^a-z0-9 ]+/i', ' ', $entry)));
            $entryNorm = trim((string)preg_replace('/\s+/', ' ', $entryNorm));
            if ($entryNorm !== '' && $entryNorm === $townNorm) return 'inside';
        }
        return $hasTownEntries ? 'outside' : 'unknown';
    }

    /**
     * Product add-on questions (v1.2.25), one rule per line in the
     * Product Add-on Questions setting:
     *   category IDs | question label | summary label | excluded names
     * Example: 17 | Do you need thinset quoted? | Thinset
     * Category IDs are trees matched on the product master-category
     * path; excluded names are comma-separated substrings that prune
     * a branch (e.g. Glue Down). Blank (the fresh-install default)
     * asks nothing, so no trade is assumed.
     */
    public static function addonQuestionRules(): array
    {
        $rules = [];
        $usedKeys = [];
        foreach (preg_split('/\r\n|\r|\n/', self::cfg('ADDON_QUESTIONS', '')) as $line) {
            $line = trim((string)$line);
            if ($line === '' || $line[0] === '#') continue;
            $parts = array_map('trim', explode('|', $line));
            $categories = array_values(array_filter(array_map('intval',
                array_map('trim', explode(',', $parts[0] ?? '')))));
            $label = substr(trim((string)($parts[1] ?? '')), 0, 200);
            if ($categories === [] || $label === '') continue;
            $summary = substr(trim((string)($parts[2] ?? '')), 0, 200);
            if ($summary === '') $summary = rtrim($label, "? \t");
            $key = self::formSlug($summary, 'addon');
            $baseKey = $key; $suffix = 2;
            while (isset($usedKeys[$key])) $key = $baseKey . '_' . $suffix++;
            $usedKeys[$key] = true;
            $excluded = array_values(array_filter(array_map('trim',
                explode(',', (string)($parts[3] ?? '')))));
            $rules[] = ['key' => $key, 'label' => $label,
                'summary_label' => $summary, 'categories' => $categories,
                'exclude_names' => $excluded];
            if (count($rules) >= 30) break;
        }
        return $rules;
    }

    /** Add-on questions that apply to this product, in setting order. */
    public static function addonQuestionsForProduct(array $product): array
    {
        $rules = self::addonQuestionRules();
        if ($rules === []) return [];
        $ancestors = self::categoryAncestors((int)($product['master_categories_id'] ?? 0));
        if ($ancestors === []) return [];
        $names = null;
        $out = [];
        foreach ($rules as $rule) {
            if (array_intersect($rule['categories'], $ancestors) === []) continue;
            if ($rule['exclude_names'] !== []) {
                if ($names === null) $names = self::categoryNames($ancestors);
                $pruned = false;
                foreach ($names as $name) {
                    foreach ($rule['exclude_names'] as $pattern) {
                        if ($pattern !== '' && stripos($name, $pattern) !== false) {
                            $pruned = true; break 2;
                        }
                    }
                }
                if ($pruned) continue;
            }
            $out[] = $rule;
        }
        return $out;
    }

    // -----------------------------------------------------------------
    // Form builder (v1.2.0): the popup questionnaire is a stored form
    // definition the shop builds itself (Customers > zenX Quotes >
    // Form builder). One definition row in zenx_quote_form; answers
    // are stored as structured JSON with label snapshots (_answers)
    // so editing the form later never rewrites old quotes. Built-in
    // question types keep the exact field names / answer keys the
    // fixed questionnaire used (room size + boxes estimate, stairs,
    // transitions with per-type quantities, fulfillment + town/ZIP,
    // camera/upload photo, notes), so a flooring form built from
    // them renders and stores identically to the old popup.
    // -----------------------------------------------------------------

    public static function formTable(): string { return self::table('form'); }

    /** Question types the builder offers: type => admin label. */
    public static function formQuestionTypes(): array
    {
        return [
            'text' => 'Short text',
            'textarea' => 'Long text',
            'number' => 'Number',
            'select' => 'Dropdown',
            'radio' => 'Radio choices (pick one)',
            'checkboxes' => 'Checkboxes (pick any)',
            'yesno' => 'Yes / No',
            'date' => 'Date',
            'photo' => 'Photo (camera / upload)',
            'room_size' => 'Built-in: room size + boxes estimate',
            'stairs' => 'Built-in: stairs + step count',
            'transitions' => 'Built-in: transitions / moldings with quantities',
            'product_addons' => 'Built-in: product add-ons by category (thinset / grout / pad / glue...)',
            'fulfillment' => 'Built-in: how do you want to get it?',
            'location' => 'Built-in: delivery address (street / town / state / ZIP)',
            'contact' => 'Built-in: full name / phone / email (always shown)',
        ];
    }

    /** Types that may appear at most once in a form. */
    private static function formSingletonTypes(): array
    {
        return ['photo', 'room_size', 'stairs', 'transitions', 'product_addons', 'fulfillment', 'location', 'contact'];
    }

    private static function formQuestion(array $q): array
    {
        return array_merge([
            'id' => '', 'key' => '', 'type' => 'text', 'label' => '',
            'help' => '', 'placeholder' => '', 'required' => false,
            'enabled' => true, 'options' => [], 'quantity_per_option' => false,
            'required_star' => true,
            'show_when' => null, 'summary_label' => '',
        ], $q);
    }

    private static function formOptions(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $value => $label) {
            $out[] = ['value' => (string)$value, 'label' => (string)$label];
        }
        return $out;
    }

    /**
     * The flooring questionnaire exactly as the fixed popup asked it
     * (v1.1.4), honoring the legacy Ask:* settings and fulfillment
     * label settings. Used to migrate existing stores and as the
     * Flooring preset.
     */
    public static function legacyFormDefinition(): array
    {
        $questions = [];
        // Size was always asked before the Ask: Size toggle existed
        // (v1.1.5); only an explicit saved 'false' removes it.
        if (!defined('ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE') || self::questionnaireAsk('size')) {
            $questions[] = self::formQuestion([
                'id' => 'room_size', 'key' => 'room_size', 'type' => 'room_size',
                'label' => self::questionnaireLabel('size', 'Room length (ft)'),
                'required' => true,
            ]);
        }
        if (self::questionnaireAsk('current_floor')) {
            $questions[] = self::formQuestion([
                'id' => 'current_floor', 'key' => 'current_floor', 'type' => 'select',
                'label' => self::questionnaireLabel('current_floor', 'What floor is there now?'), 'summary_label' => 'Current floor',
                'required' => true, 'required_star' => false,
                'options' => self::formOptions([
                    'carpet' => 'Carpet', 'tile' => 'Tile', 'vinyl' => 'Vinyl / LVP',
                    'wood' => 'Wood / laminate', 'concrete' => 'Concrete',
                    'other' => 'Other / not sure',
                ]),
            ]);
        }
        if (self::questionnaireAsk('install')) {
            $installOptions = self::formOptions([
                'install' => 'Quote installation too',
                'materials_only' => 'Materials only',
                'not_sure' => 'Not sure yet',
            ]);
            $installOptions[0]['summary_label'] = 'Please quote installation too';
            $questions[] = self::formQuestion([
                'id' => 'install_choice', 'key' => 'install_choice', 'type' => 'radio',
                'label' => self::questionnaireLabel('install', 'Installation or materials only?'), 'summary_label' => 'Installation',
                'required' => true, 'required_star' => false, 'options' => $installOptions,
            ]);
        }
        if (self::questionnaireAsk('fulfillment')) {
            $questions[] = self::formQuestion([
                'id' => 'fulfillment', 'key' => 'fulfillment', 'type' => 'fulfillment',
                'label' => self::questionnaireFulfillmentLabel(),
                'summary_label' => 'How to get it',
                'required' => true,
                'options' => self::formOptions(self::questionnaireFulfillmentOptions()),
            ]);
        }
        if (self::questionnaireAsk('stairs')) {
            $questions[] = self::formQuestion([
                'id' => 'stairs', 'key' => 'stairs', 'type' => 'stairs',
                'label' => self::questionnaireLabel('stairs', 'Are there stairs?'), 'required' => true,
            ]);
        }
        if (self::questionnaireAsk('transitions')) {
            $questions[] = self::formQuestion([
                'id' => 'transitions', 'key' => 'transitions', 'type' => 'transitions',
                'label' => self::questionnaireLabel('transitions', 'Do you need transitions / moldings?'), 'required' => true,
                'options' => self::formOptions([
                    't_molding' => 'T-molding', 'reducer' => 'Reducer',
                    'stair_nose' => 'Stair nose',
                    'end_cap_threshold' => 'End cap / threshold',
                    'quarter_round_shoe' => 'Quarter round / shoe', 'other' => 'Other',
                ]),
            ]);
        }
        if (self::questionnaireAsk('addons')) {
            $questions[] = self::formQuestion([
                'id' => 'product_addons', 'key' => 'product_addons', 'type' => 'product_addons',
                'label' => self::questionnaireLabel('addons', 'Do you need any of these quoted too?'),
                'summary_label' => 'Add-ons to quote', 'required' => true,
            ]);
        }
        if (self::questionnaireAsk('location')) {
            $questions[] = self::formQuestion([
                'id' => 'location', 'key' => 'location', 'type' => 'location',
                'label' => self::questionnaireLabel('location', 'Delivery address'),
                'required' => self::requireDeliveryAddress(),
            ]);
        }
        $questions[] = self::formQuestion([
            'id' => 'contact', 'key' => 'contact', 'type' => 'contact',
            'label' => 'Your contact details', 'required' => true,
        ]);
        if (self::questionnaireAsk('photo')) {
            $questions[] = self::formQuestion([
                'id' => 'room_photo', 'key' => 'room_photo', 'type' => 'photo',
                'label' => self::questionnaireLabel('photo', 'Photo of the room (optional)'), 'summary_label' => 'Room photo',
                'help' => 'On a phone, tap Take a photo to snap one now, or Upload a picture to choose one you already have. On a computer, choose Upload a picture. JPG, PNG, WebP or GIF, up to {max_mb} MB. A photo helps us quote accurately.',
            ]);
        }
        if (self::questionnaireAsk('notes')) {
            $questions[] = self::formQuestion([
                'id' => 'notes', 'key' => 'notes', 'type' => 'textarea',
                'label' => self::questionnaireLabel('notes', 'Anything else we should know? (optional)'),
                'placeholder' => 'Rooms, timing, pets, furniture to move...',
            ]);
        }
        return ['version' => 1, 'name' => 'Flooring questionnaire', 'questions' => $questions];
    }

    /**
     * Is this shop using the flooring questionnaire (preset or
     * flooring questions switched on)? Trade-specific settings
     * (area, vapor barrier, stairs, transitions...) are tucked
     * into Advanced for other shops instead of cluttering their
     * settings page; nothing is hidden from search.
     */
    public static function flooringFormInUse(): bool
    {
        if (self::cfg('AREA_ENABLED', 'false') === 'true'
            || self::cfg('BARRIER_ENABLED', 'false') === 'true') {
            return true;
        }
        foreach (['size', 'current_floor', 'install', 'stairs',
                  'transitions'] as $key) {
            if (self::questionnaireAsk($key)) return true;
        }
        $definition = self::formDefinition();
        if (stripos((string)($definition['name'] ?? ''), 'flooring') !== false) {
            return true;
        }
        foreach ((array)($definition['questions'] ?? []) as $question) {
            if (in_array((string)($question['type'] ?? ''),
                ['room_size', 'stairs', 'transitions'], true)
                && !empty($question['enabled'])) {
                return true;
            }
        }
        return false;
    }

    /** Built-in presets a shop can apply in the form builder. */
    public static function formPresets(): array
    {
        $generic = ['version' => 1, 'name' => 'Generic quote', 'questions' => [
            self::formQuestion([
                'id' => 'details', 'key' => 'details', 'type' => 'textarea',
                'label' => 'What would you like a quote for?', 'required' => true,
                'placeholder' => 'Tell us what you need...',
            ]),
            self::formQuestion([
                'id' => 'quantity', 'key' => 'quantity', 'type' => 'number',
                'label' => 'How many do you need?',
            ]),
            self::formQuestion([
                'id' => 'needed_by_date', 'key' => 'needed_by_date', 'type' => 'date',
                'label' => 'When do you need it by?',
            ]),
            self::formQuestion([
                'id' => 'location', 'key' => 'location', 'type' => 'location',
                'label' => 'Delivery address',
            ]),
            self::formQuestion([
                'id' => 'contact', 'key' => 'contact', 'type' => 'contact',
                'label' => 'Your contact details', 'required' => true,
            ]),
            self::formQuestion([
                'id' => 'photo', 'key' => 'photo', 'type' => 'photo',
                'label' => 'Photo (optional)', 'summary_label' => 'Photo',
                'help' => 'A photo helps us quote accurately.',
            ]),
            self::formQuestion([
                'id' => 'notes', 'key' => 'notes', 'type' => 'textarea',
                'label' => 'Anything else we should know? (optional)',
            ]),
        ]];
        $blank = ['version' => 1, 'name' => 'Blank', 'questions' => [
            self::formQuestion([
                'id' => 'contact', 'key' => 'contact', 'type' => 'contact',
                'label' => 'Your contact details', 'required' => true,
            ]),
            self::formQuestion([
                'id' => 'notes', 'key' => 'notes', 'type' => 'textarea',
                'label' => 'Anything else we should know? (optional)',
            ]),
        ]];
        return [
            'flooring' => ['label' => 'Flooring questionnaire', 'definition' => self::legacyFormDefinition()],
            'generic' => ['label' => 'Generic quote', 'definition' => $generic],
            'blank' => ['label' => 'Blank (contact + notes only)', 'definition' => $blank],
        ];
    }

    private static function hasFormTable(): bool
    {
        static $has = null;
        if ($has === null) {
            global $db;
            if (!isset($db) || !is_object($db)) { $has = false; return $has; }
            $r = self::q("SHOW TABLES LIKE '" . self::formTable() . "'");
            $has = !$r->EOF;
        }
        return $has;
    }

    /**
     * The shop's current form definition. Falls back to the legacy
     * fixed questionnaire (from the Ask:* settings) when no
     * definition has been saved yet, so existing stores see no
     * change until they edit the form.
     */
    public static function formDefinition(): array
    {
        if (self::hasFormTable()) {
            $r = self::q("SELECT definition FROM " . self::formTable() . " WHERE form_id = 1 LIMIT 1");
            if (!$r->EOF) {
                $decoded = json_decode((string)$r->fields['definition'], true);
                if (is_array($decoded)) {
                    [$definition, $error] = self::sanitizeFormDefinition($decoded);
                    if ($error === '' && $definition !== null) return $definition;
                }
            }
        }
        return self::legacyFormDefinition();
    }

    /** Save a definition (validated first). Returns error string, '' = saved. */
    public static function saveFormDefinition(array $definition): string
    {
        [$clean, $error] = self::sanitizeFormDefinition($definition);
        if ($error !== '' || $clean === null) return $error !== '' ? $error : 'That form definition is not valid.';
        if (!self::hasFormTable()) return 'The form table is missing — reinstall or upgrade the plugin in Plugin Manager.';
        global $db;
        $json = (string)json_encode($clean);
        $r = self::q("SELECT form_id FROM " . self::formTable() . " WHERE form_id = 1 LIMIT 1");
        if ($r->EOF) {
            $db->Execute("INSERT INTO " . self::formTable()
                . " (form_id, definition, last_modified) VALUES (1, '"
                . zen_db_input($json) . "', NOW())");
        } else {
            $db->Execute("UPDATE " . self::formTable() . " SET definition = '"
                . zen_db_input($json) . "', last_modified = NOW() WHERE form_id = 1");
        }
        return '';
    }

    /**
     * Validate + normalize a form definition (builder save, preset,
     * import). Returns [definition|null, error]. Unknown fields are
     * dropped; labels/options are length-capped; ids/keys are slugs.
     */
    public static function sanitizeFormDefinition($raw): array
    {
        if (!is_array($raw) || !isset($raw['questions']) || !is_array($raw['questions'])) {
            return [null, 'That does not look like a form definition (no questions list).'];
        }
        if (count($raw['questions']) > 60) {
            return [null, 'A form can have at most 60 questions.'];
        }
        $types = self::formQuestionTypes();
        $reservedKeys = ['customer_name', 'customer_email', 'customer_phone',
            'zenx_action', 'zenx_form_token', 'zenx_hp_field', 'securitytoken',
            'products_id', '_answers', '_form', 'photo_attached'];
        $questions = [];
        $ids = [];
        $keys = [];
        $singletonCount = [];
        foreach ($raw['questions'] as $rawQuestion) {
            if (!is_array($rawQuestion)) return [null, 'One of the questions is not valid.'];
            $type = (string)($rawQuestion['type'] ?? '');
            if (!isset($types[$type])) return [null, 'Unknown question type: ' . $type];
            $label = substr(trim((string)($rawQuestion['label'] ?? '')), 0, 200);
            if ($label === '') return [null, 'Every question needs a label.'];
            $id = self::formSlug((string)($rawQuestion['id'] ?? ''), $label);
            if (isset($ids[$id])) return [null, 'Two questions share the id "' . $id . '". Give each question a different label or id.'];
            $ids[$id] = true;
            $key = self::formSlug((string)($rawQuestion['key'] ?? ''), $id);
            if (in_array($key, $reservedKeys, true)) {
                return [null, 'The answer key "' . $key . '" is reserved. Choose a different key for "' . $label . '".'];
            }
            if (isset($keys[$key])) return [null, 'Two questions share the answer key "' . $key . '".'];
            $keys[$key] = true;
            if (in_array($type, self::formSingletonTypes(), true)) {
                $singletonCount[$type] = ($singletonCount[$type] ?? 0) + 1;
                if ($singletonCount[$type] > 1) {
                    return [null, 'A form can have only one "' . $types[$type] . '" question.'];
                }
            }
            $options = [];
            if (in_array($type, ['select', 'radio', 'checkboxes', 'transitions', 'fulfillment'], true)) {
                $seenValues = [];
                foreach ((array)($rawQuestion['options'] ?? []) as $rawOption) {
                    if (is_string($rawOption)) $rawOption = ['label' => $rawOption];
                    if (!is_array($rawOption)) continue;
                    $optionLabel = substr(trim((string)($rawOption['label'] ?? '')), 0, 200);
                    if ($optionLabel === '') continue;
                    $value = self::formSlug((string)($rawOption['value'] ?? ''), $optionLabel);
                    if (isset($seenValues[$value])) continue;
                    $seenValues[$value] = true;
                    $option = ['value' => $value, 'label' => $optionLabel];
                    $summaryLabel = substr(trim((string)($rawOption['summary_label'] ?? '')), 0, 200);
                    if ($summaryLabel !== '') $option['summary_label'] = $summaryLabel;
                    $options[] = $option;
                    if (count($options) >= 50) break;
                }
                if ($options === []) {
                    return [null, '"' . $label . '" needs at least one option (one per line).'];
                }
            }
            $showWhen = null;
            if (is_array($rawQuestion['show_when'] ?? null)) {
                $parent = self::formSlug((string)($rawQuestion['show_when']['question'] ?? ''), '');
                $value = substr(trim((string)($rawQuestion['show_when']['value'] ?? '')), 0, 200);
                if ($parent !== '' && $value !== '') {
                    $showWhen = ['question' => $parent, 'value' => $value];
                }
            }
            $questions[] = [
                'id' => $id, 'key' => $key, 'type' => $type, 'label' => $label,
                'help' => substr(trim((string)($rawQuestion['help'] ?? '')), 0, 500),
                'placeholder' => substr(trim((string)($rawQuestion['placeholder'] ?? '')), 0, 200),
                'required' => $type === 'contact' ? true : !empty($rawQuestion['required']),
                'enabled' => $type === 'contact' ? true : !isset($rawQuestion['enabled']) || !empty($rawQuestion['enabled']),
                'options' => $options,
                'quantity_per_option' => $type === 'checkboxes' && !empty($rawQuestion['quantity_per_option']),
                'required_star' => !isset($rawQuestion['required_star']) || !empty($rawQuestion['required_star']),
                'show_when' => $showWhen,
                'summary_label' => substr(trim((string)($rawQuestion['summary_label'] ?? '')), 0, 200),
            ];
        }
        // Conditional parents must exist and come earlier (so the
        // customer answers the parent before the follow-up shows).
        $seen = [];
        foreach ($questions as $question) {
            if ($question['show_when'] !== null && !isset($seen[$question['show_when']['question']])) {
                return [null, '"' . $question['label'] . '" is set to show based on a question that does not come before it. Move the other question above it, or clear the condition.'];
            }
            $seen[$question['id']] = true;
        }
        // Contact details are how the shop replies: exactly one,
        // added at the end if an import left it out.
        if (!isset($singletonCount['contact'])) {
            $contactId = isset($ids['contact']) ? 'contact_details' : 'contact';
            $questions[] = self::formQuestion([
                'id' => $contactId, 'key' => $contactId, 'type' => 'contact',
                'label' => 'Your contact details', 'required' => true,
            ]);
        }
        $name = substr(trim((string)($raw['name'] ?? 'Quote form')), 0, 120);
        return [['version' => 1, 'name' => $name !== '' ? $name : 'Quote form',
            'questions' => $questions], ''];
    }

    private static function formSlug(string $value, string $fallback): string
    {
        $slug = strtolower(trim($value));
        $slug = (string)preg_replace('/[^a-z0-9_]+/', '_', $slug);
        $slug = trim($slug, '_');
        if ($slug === '' && $fallback !== '') return self::formSlug($fallback, 'question');
        if ($slug === '') return 'question';
        if (is_numeric($slug[0])) $slug = 'q_' . $slug;
        return substr($slug, 0, 64);
    }

    /**
     * Enabled questions of a definition, in order. When the
     * delivery choice is turned off (v1.2.26) it is stripped from
     * the fulfillment question here — popup and validation alike —
     * so a saved form needs no edit and turning the setting back
     * on restores the choice exactly as saved.
     */
    public static function formEnabledQuestions(array $definition): array
    {
        $questions = array_values(array_filter($definition['questions'] ?? [],
            static fn($q) => !empty($q['enabled'])));
        if (self::requireDeliveryAddress()) {
            // The built-in location question now collects the full
            // street/town/state/ZIP, so a separate street-address
            // text question would ask twice — drop it from the popup
            // (the saved definition is left untouched).
            $questions = array_values(array_filter($questions,
                static fn($q) => !(($q['type'] ?? '') === 'text'
                    && in_array(($q['key'] ?? ''), ['delivery_address', 'delivery_street'], true))));
            $hasLocation = false;
            foreach ($questions as $i => $question) {
                if (($question['type'] ?? '') === 'location') {
                    $hasLocation = true;
                    // Always shown and required: a conditional or
                    // optional location could hide the address the
                    // shop requires on every request.
                    $questions[$i]['required'] = true;
                    $questions[$i]['show_when'] = null;
                }
            }
            if (!$hasLocation) {
                $location = self::formQuestion([
                    'id' => 'location', 'key' => 'location', 'type' => 'location',
                    'label' => 'Delivery address', 'required' => true,
                ]);
                $contactAt = null;
                foreach ($questions as $i => $question) {
                    if (($question['type'] ?? '') === 'contact') { $contactAt = $i; break; }
                }
                if ($contactAt === null) $questions[] = $location;
                else array_splice($questions, $contactAt, 0, [$location]);
            }
        }
        if (self::requireFullName()) {
            $hasContact = false;
            foreach ($questions as $question) {
                if (($question['type'] ?? '') === 'contact') $hasContact = true;
            }
            if (!$hasContact) {
                $questions[] = self::formQuestion([
                    'id' => 'contact', 'key' => 'contact', 'type' => 'contact',
                    'label' => 'Your contact details', 'required' => true,
                ]);
            }
        }
        if (!self::fulfillmentDeliveryOffered()) {
            foreach ($questions as $i => $question) {
                if (($question['type'] ?? '') === 'fulfillment') {
                    $questions[$i]['options'] = array_values(array_filter(
                        (array)($question['options'] ?? []),
                        static fn($o) => ($o['value'] ?? '') !== 'delivery'));
                }
            }
        }
        return $questions;
    }

    /** First enabled question of a type, or null. */
    public static function formQuestionOfType(array $definition, string $type): ?array
    {
        foreach (self::formEnabledQuestions($definition) as $question) {
            if ($question['type'] === $type) return $question;
        }
        return null;
    }

    /** HTML field name for a question (legacy names kept for built-ins). */
    public static function formFieldName(array $question): string
    {
        return (string)$question['key'];
    }

    /**
     * Validate a popup submission against the current definition.
     * $post/$files are $_POST/$_FILES; $product is the product row
     * (for the room-size boxes estimate). Returns
     * [answers, notes, photoPath, photoName, area, waste, boxes,
     *  quoteFulfillment, error]. Hidden conditional questions are
     * neither required nor stored. On error any stored photo is
     * removed by the caller via photoPath.
     */
    public static function validateFormSubmission(array $post, array $files, array $product): array
    {
        $definition = self::formDefinition();
        $questions = self::formEnabledQuestions($definition);
        $byId = [];
        foreach ($questions as $question) $byId[$question['id']] = $question;

        // First pass: raw scalar/array value per question, so
        // conditional visibility can be decided before validation.
        $rawValues = [];
        foreach ($questions as $question) {
            $rawValues[$question['id']] = self::formRawValue($question, $post);
        }
        $visible = [];
        foreach ($questions as $question) {
            $showWhen = $question['show_when'] ?? null;
            if ($showWhen === null) { $visible[$question['id']] = true; continue; }
            $parentValue = $rawValues[$showWhen['question']] ?? null;
            $visible[$question['id']] = is_array($parentValue)
                ? in_array($showWhen['value'], array_map('strval', $parentValue), true)
                : (string)$parentValue === (string)$showWhen['value'];
        }

        $answers = [];
        $snapshots = [];
        $notes = '';
        $photoPath = ''; $photoName = '';
        $area = 0.0; $waste = self::areaWastePercent(); $boxes = 0;
        $fulfillment = '';
        $town = ''; $zip = '';
        $hasLocation = self::formQuestionOfType($definition, 'location') !== null;
        $fail = static function (string $message) use (&$photoPath) {
            return [[], '', $photoPath, '', 0.0, 0.0, 0, 'either', $message];
        };

        foreach ($questions as $question) {
            if (empty($visible[$question['id']])) continue;
            $type = $question['type'];
            $key = $question['key'];
            $label = $question['label'];
            $summaryLabel = $question['summary_label'] !== '' ? $question['summary_label'] : $label;
            $required = !empty($question['required']);
            $snapshot = ['id' => $question['id'], 'key' => $key, 'type' => $type,
                'label' => $label, 'summary_label' => $summaryLabel,
                'value' => null, 'display' => '', 'lines' => []];

            if ($type === 'contact') {
                continue; // name/phone/email validated by the caller
            }
            if ($type === 'room_size') {
                $length = max(0.0, (float)($post['room_length_ft'] ?? 0));
                $width = max(0.0, (float)($post['room_width_ft'] ?? 0));
                $area = max(0.0, (float)($post['area_sqft'] ?? 0));
                if ($length > 0 && $width > 0) $area = round($length * $width, 2);
                if ($area > 100000) {
                    return $fail('Please check the room size — that square footage looks too large.');
                }
                if ($required && $area <= 0) {
                    return $fail('Please enter the room length and width, or the total square feet to cover.');
                }
                $waste = isset($post['waste_percent']) && $post['waste_percent'] !== ''
                    ? max(0.0, min(50.0, (float)$post['waste_percent']))
                    : self::areaWastePercent();
                $info = self::areaInfo($product);
                $coverage = (float)$info['coverage'];
                if ($coverage <= 0) $coverage = self::coverageForProduct($product);
                $boxes = ($area > 0 && $coverage > 0)
                    ? self::cartonsForArea($area, $coverage, $waste) : 0;
                $answers['room_length_ft'] = $length > 0 ? round($length, 2) : 0;
                $answers['room_width_ft'] = $width > 0 ? round($width, 2) : 0;
                $answers['area_sqft'] = round($area, 2);
                $answers['waste_percent'] = round($waste, 2);
                $answers['estimated_sqft_with_waste'] = round($area * (1 + $waste / 100), 2);
                $answers['coverage_sqft'] = round($coverage, 2);
                $answers['estimated_boxes'] = $boxes;
                $snapshot['value'] = ['room_length_ft' => $answers['room_length_ft'],
                    'room_width_ft' => $answers['room_width_ft'],
                    'area_sqft' => $answers['area_sqft'],
                    'waste_percent' => $answers['waste_percent'],
                    'estimated_boxes' => $boxes];
                if ($length > 0 && $width > 0) {
                    $snapshot['lines'][] = 'Room size: ' . self::qty($length) . ' ft x ' . self::qty($width) . ' ft';
                }
                if ($area > 0) {
                    $line = 'Area to cover: ' . self::qty($area) . ' sq ft';
                    if ($waste > 0) $line .= ' + ' . self::qty($waste) . '% waste';
                    if ($answers['estimated_sqft_with_waste'] > 0) {
                        $line .= ' = ' . self::qty($answers['estimated_sqft_with_waste']) . ' sq ft estimated';
                    }
                    $snapshot['lines'][] = $line;
                }
                if ($boxes > 0) {
                    $line = 'Estimated boxes/cartons: ' . $boxes;
                    if ($coverage > 0) $line .= ' (' . self::qty($coverage) . ' sq ft per box)';
                    $snapshot['lines'][] = $line;
                }
                $snapshot['display'] = implode('; ', $snapshot['lines']);
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'stairs') {
                $stairs = (string)($post['stairs'] ?? '');
                if (!in_array($stairs, ['yes', 'no'], true)) {
                    if ($required) return $fail('Please tell us whether there are stairs.');
                    continue;
                }
                $count = $stairs === 'yes'
                    ? max(0, min(500, (int)($post['stair_count'] ?? 0))) : 0;
                if ($stairs === 'yes' && $count <= 0) {
                    return $fail('Please enter about how many stair steps there are.');
                }
                $answers['stairs'] = $stairs;
                $answers['stair_count'] = $count;
                $snapshot['value'] = ['stairs' => $stairs, 'stair_count' => $count];
                $line = 'Stairs: ' . ($stairs === 'yes' ? 'Yes' : 'No');
                if ($stairs === 'yes' && $count > 0) $line .= ' (' . $count . ' steps)';
                $snapshot['lines'][] = $line;
                $snapshot['display'] = $line;
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'transitions') {
                $transitions = (string)($post['transitions'] ?? '');
                if (!in_array($transitions, ['yes', 'no', 'not_sure'], true)) {
                    if ($required) {
                        return $fail('Please tell us whether you need transitions / moldings (or choose not sure).');
                    }
                    continue;
                }
                $answers['transitions'] = $transitions;
                $snapshot['value'] = ['transitions' => $transitions];
                $tLabels = ['yes' => 'Yes', 'no' => 'No', 'not_sure' => 'Not sure'];
                $line = 'Transitions / moldings needed: ' . $tLabels[$transitions];
                if ($transitions === 'yes') {
                    $allowedTypes = [];
                    foreach ($question['options'] as $option) {
                        $allowedTypes[$option['value']] = $option['label'];
                    }
                    $types = [];
                    foreach ((array)($post['transition_types'] ?? []) as $postedType) {
                        $postedType = (string)$postedType;
                        if (isset($allowedTypes[$postedType]) && !in_array($postedType, $types, true)) {
                            $types[] = $postedType;
                        }
                    }
                    if ($types === []) {
                        return $fail('Please choose at least one transition / molding type (choose Other if you are not sure).');
                    }
                    $postedQty = is_array($post['transition_qty'] ?? null) ? $post['transition_qty'] : [];
                    $quantities = []; $total = 0;
                    foreach ($types as $postedType) {
                        $rawQty = trim((string)($postedQty[$postedType] ?? ''));
                        if (!preg_match('/^\d+$/', $rawQty) || (int)$rawQty < 1 || (int)$rawQty > 500) {
                            return $fail('Please enter how many ' . $allowedTypes[$postedType]
                                . ' transitions / moldings you need (1 or more).');
                        }
                        $quantities[$postedType] = (int)$rawQty;
                        $total += (int)$rawQty;
                    }
                    if ($total > 500) {
                        return $fail('That is a lot of transitions / moldings — please check the quantities, or call us and we will help.');
                    }
                    $other = in_array('other', $types, true)
                        ? substr(trim((string)($post['transition_other'] ?? '')), 0, 120) : '';
                    if (in_array('other', $types, true) && $other === '') {
                        return $fail('Please tell us the other transition / molding type.');
                    }
                    $transitionNotes = substr(trim((string)($post['transition_notes'] ?? '')), 0, 500);
                    $answers['transition_types'] = $types;
                    $answers['transition_quantities'] = $quantities;
                    $answers['transition_count'] = $total;
                    $answers['transition_other'] = $other;
                    $answers['transition_notes'] = $transitionNotes;
                    $snapshot['value'] = ['transitions' => 'yes', 'types' => $types,
                        'quantities' => $quantities, 'total' => $total,
                        'other' => $other, 'notes' => $transitionNotes];
                    $typeNames = [];
                    foreach ($types as $postedType) {
                        $name = $allowedTypes[$postedType];
                        if ($postedType === 'other' && $other !== '') $name .= ' (' . $other . ')';
                        $name .= ' x' . $quantities[$postedType];
                        $typeNames[] = $name;
                    }
                    $line .= ' — ' . implode(', ', $typeNames) . ' (total ' . $total . ')';
                    if ($transitionNotes !== '') $line .= '; lengths/notes: ' . $transitionNotes;
                } else {
                    $answers['transition_count'] = 0;
                    $answers['transition_types'] = [];
                    $answers['transition_quantities'] = [];
                    $answers['transition_other'] = '';
                    $answers['transition_notes'] = '';
                }
                $snapshot['lines'][] = $line;
                $snapshot['display'] = $line;
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'product_addons') {
                $addonRules = self::addonQuestionsForProduct($product);
                if ($addonRules === []) continue;
                $postedAddons = is_array($post['product_addons'] ?? null)
                    ? $post['product_addons'] : [];
                $choices = [];
                $choiceLabels = ['yes' => 'Yes — please quote it',
                    'no' => 'No', 'not_sure' => 'Not sure'];
                foreach ($addonRules as $addonRule) {
                    $value = (string)($postedAddons[$addonRule['key']] ?? '');
                    if (!in_array($value, ['yes', 'no', 'not_sure'], true)) {
                        if ($required) {
                            return $fail('Please tell us whether you need '
                                . $addonRule['summary_label']
                                . ' quoted (or choose Not sure).');
                        }
                        continue;
                    }
                    $choices[$addonRule['key']] = $value;
                    $snapshot['lines'][] = $addonRule['summary_label']
                        . ': ' . $choiceLabels[$value];
                }
                if ($choices === []) continue;
                $details = substr(trim((string)($post['product_addons_details'] ?? '')), 0, 500);
                $answers['product_addons'] = $choices;
                $answers['product_addons_details'] = $details;
                $snapshot['value'] = ['choices' => $choices,
                    'labels' => array_column($addonRules, 'summary_label', 'key'),
                    'details' => $details];
                if ($details !== '') {
                    $snapshot['lines'][] = 'Add-on details: ' . $details;
                }
                $snapshot['display'] = implode('; ', $snapshot['lines']);
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'fulfillment') {
                $fulfillment = (string)($post['fulfillment'] ?? '');
                $options = [];
                foreach ($question['options'] as $option) $options[$option['value']] = $option['label'];
                // Delivery turned off (v1.2.26): a delivery answer
                // from an old cached popup ships freight instead —
                // never local delivery, never a lost request.
                if ($fulfillment === 'delivery' && !self::fulfillmentDeliveryOffered()
                    && isset($options['ship'])) {
                    $fulfillment = 'ship';
                }
                if (!isset($options[$fulfillment])) {
                    if ($required) {
                        return $fail('Please tell us how you want to get it.');
                    }
                    $fulfillment = '';
                    continue;
                }
                $answers['fulfillment'] = $fulfillment;
                $snapshot['value'] = $fulfillment;
                $snapshot['display'] = $options[$fulfillment];
                // When a town/ZIP question follows, the combined
                // line is emitted there (delivery destination rides
                // on the fulfillment line, as before); otherwise
                // the fulfillment line stands on its own.
                if (!$hasLocation) {
                    $snapshot['lines'][] = $summaryLabel . ': ' . $options[$fulfillment];
                }
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'location') {
                $street = substr(trim((string)($post['delivery_street']
                    ?? $post['street'] ?? '')), 0, 128);
                if ($street === '' && is_string($post['delivery_address'] ?? null)) {
                    // Older cached popup with a separate street question.
                    $street = substr(trim((string)$post['delivery_address']), 0, 128);
                }
                $town = substr(trim((string)($post['town'] ?? $post['delivery_city'] ?? '')), 0, 80);
                $state = substr(trim((string)($post['state'] ?? $post['delivery_state'] ?? '')), 0, 32);
                $zip = substr(trim((string)($post['zip'] ?? $post['delivery_zip'] ?? '')), 0, 12);
                if (self::requireDeliveryAddress()) {
                    // Full delivery/job address on every request,
                    // pickup included, so delivery and freight can
                    // always be quoted without a follow-up email.
                    $addressError = self::deliveryAddressError([
                        'street' => $street, 'city' => $town,
                        'state' => $state, 'zip' => $zip]);
                    if ($addressError !== '') return $fail($addressError);
                } elseif ($fulfillment === 'delivery' || $fulfillment === 'ship') {
                    if ($town === '') return $fail('Please enter the delivery town / city.');
                    if ($zip === '') {
                        return $fail('Please enter the delivery ZIP code so we can quote '
                            . ($fulfillment === 'ship' ? 'the freight.' : 'the delivery.'));
                    }
                    if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z \-]{2,11}$/', $zip)) {
                        return $fail('Please check the delivery ZIP / postal code.');
                    }
                } elseif ($fulfillment === 'pickup') {
                    $zip = '';
                } elseif ($zip !== '' && !preg_match('/^[0-9A-Za-z][0-9A-Za-z \-]{2,11}$/', $zip)) {
                    return $fail('Please check the ZIP / postal code.');
                }
                if ($state !== '' && !preg_match("/^[A-Za-z][A-Za-z .'-]{1,31}$/", $state)) {
                    return $fail('Please check the delivery state.');
                }
                if ($required && !self::requireDeliveryAddress()
                    && $fulfillment === '' && $town === '' && $zip === '') {
                    return $fail('Please enter your town / city and ZIP code.');
                }
                $answers['delivery_street'] = $street;
                $answers['delivery_address'] = $street;
                $answers['town'] = $town;
                $answers['state'] = $state;
                $answers['delivery_state'] = $state;
                $answers['zip'] = $zip;
                $snapshot['value'] = ['delivery_street' => $street,
                    'town' => $town, 'state' => $state, 'zip' => $zip];
                $fulfillmentQuestion = self::formQuestionOfType($definition, 'fulfillment');
                if ($fulfillment !== '' && $fulfillmentQuestion !== null
                    && !empty($visible[$fulfillmentQuestion['id']])) {
                    $options = [];
                    foreach ($fulfillmentQuestion['options'] as $option) {
                        $options[$option['value']] = $option['label'];
                    }
                    $fulfillmentLabel = $fulfillmentQuestion['summary_label'] !== ''
                        ? $fulfillmentQuestion['summary_label'] : 'How to get it';
                    $line = $fulfillmentLabel . ': ' . ($options[$fulfillment] ?? $fulfillment);
                    $fullAddress = self::formatDeliveryAddress($answers);
                    if ($fullAddress !== '' && $street !== '') {
                        $snapshot['lines'][] = $line;
                        $snapshot['lines'][] = 'Delivery address: ' . $fullAddress;
                    } elseif (($fulfillment === 'delivery' || $fulfillment === 'ship')
                        && ($town !== '' || $zip !== '')) {
                        $line .= ' — ' . trim($town . ($zip !== '' ? ' ' . $zip : ''));
                        $snapshot['lines'][] = $line;
                    } else {
                        $snapshot['lines'][] = $line;
                        if ($town !== '' || $zip !== '') {
                            $snapshot['lines'][] = 'Project location: '
                                . trim($town . ($zip !== '' ? ' ' . $zip : ''));
                        }
                    }
                } elseif ($street !== '') {
                    $snapshot['lines'][] = 'Delivery address: '
                        . self::formatDeliveryAddress($answers);
                } elseif ($town !== '' || $zip !== '') {
                    $snapshot['lines'][] = 'Project location: '
                        . trim($town . ($zip !== '' ? ' ' . $zip : ''));
                }
                $snapshot['display'] = implode('; ', $snapshot['lines']);
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'photo') {
                // One photo, snapped with the phone camera
                // (room_photo_camera) or uploaded (room_photo);
                // exactly one is accepted, through the same
                // image-only re-encode storage as before.
                $photoFiles = [];
                foreach (['room_photo_camera', 'room_photo'] as $photoField) {
                    if (!empty($files[$photoField]) && is_array($files[$photoField])
                        && isset($files[$photoField]['error'])
                        && $files[$photoField]['error'] !== UPLOAD_ERR_NO_FILE) {
                        $photoFiles[] = $files[$photoField];
                    }
                }
                if (count($photoFiles) > 1) {
                    return $fail('Please send just one photo — remove one, then send again.');
                }
                if (count($photoFiles) === 1) {
                    [$photoPath, $photoName, $photoError] = self::storeQuestionnairePhoto($photoFiles[0]);
                    if ($photoError !== '') return $fail($photoError);
                }
                if ($required && $photoPath === '') {
                    return $fail('Please add a photo — tap Take a photo or Upload a picture.');
                }
                $snapshot['value'] = $photoPath !== '';
                if ($photoPath !== '') {
                    $snapshot['lines'][] = $summaryLabel . ': attached (see quote in admin)';
                    $snapshot['display'] = 'attached';
                }
                $snapshots[] = $snapshot;
                continue;
            }

            // Generic question types.
            $raw = $rawValues[$question['id']] ?? null;
            if ($type === 'text' || $type === 'textarea') {
                $value = substr(trim((string)$raw), 0, $type === 'textarea' ? 4000 : 500);
                if ($required && $value === '') {
                    return $fail('Please answer: ' . $label);
                }
                if ($key === 'notes') {
                    $notes = $value;
                    $snapshot['value'] = $value;
                    $snapshot['display'] = $value;
                    if ($value !== '') $snapshots[] = $snapshot;
                    continue;
                }
                if ($value === '') continue;
                $answers[$key] = $value;
                $snapshot['value'] = $value;
                $snapshot['display'] = $value;
                $snapshot['lines'][] = $summaryLabel . ': ' . $value;
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'number') {
                $value = trim((string)$raw);
                if ($value === '') {
                    if ($required) return $fail('Please answer: ' . $label);
                    continue;
                }
                if (!is_numeric($value) || (float)$value < -1000000 || (float)$value > 1000000) {
                    return $fail('Please enter a number for: ' . $label);
                }
                $number = (float)$value;
                $answers[$key] = $number == (int)$number ? (int)$number : round($number, 4);
                $snapshot['value'] = $answers[$key];
                $snapshot['display'] = self::qty($number);
                $snapshot['lines'][] = $summaryLabel . ': ' . self::qty($number);
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'date') {
                $value = trim((string)$raw);
                if ($value === '') {
                    if ($required) return $fail('Please answer: ' . $label);
                    continue;
                }
                $date = DateTime::createFromFormat('Y-m-d', $value);
                if ($date === false || $date->format('Y-m-d') !== $value) {
                    return $fail('Please enter a valid date for: ' . $label);
                }
                $answers[$key] = $value;
                $snapshot['value'] = $value;
                $snapshot['display'] = $date->format('M j, Y');
                $snapshot['lines'][] = $summaryLabel . ': ' . $snapshot['display'];
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'yesno') {
                $value = (string)$raw;
                if (!in_array($value, ['yes', 'no'], true)) {
                    if ($required) return $fail('Please answer: ' . $label);
                    continue;
                }
                $answers[$key] = $value;
                $snapshot['value'] = $value;
                $snapshot['display'] = $value === 'yes' ? 'Yes' : 'No';
                $snapshot['lines'][] = $summaryLabel . ': ' . $snapshot['display'];
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'select' || $type === 'radio') {
                $value = (string)$raw;
                $options = [];
                foreach ($question['options'] as $option) $options[$option['value']] = $option;
                if (!isset($options[$value])) {
                    if ($required) return $fail('Please answer: ' . $label);
                    continue;
                }
                $answers[$key] = $value;
                $snapshot['value'] = $value;
                $snapshot['display'] = $options[$value]['label'];
                $snapshot['lines'][] = $summaryLabel . ': '
                    . ($options[$value]['summary_label'] ?? $options[$value]['label']);
                $snapshots[] = $snapshot;
                continue;
            }
            if ($type === 'checkboxes') {
                $options = [];
                foreach ($question['options'] as $option) $options[$option['value']] = $option;
                $chosen = [];
                foreach ((array)$raw as $postedValue) {
                    $postedValue = (string)$postedValue;
                    if (isset($options[$postedValue]) && !in_array($postedValue, $chosen, true)) {
                        $chosen[] = $postedValue;
                    }
                }
                if ($chosen === []) {
                    if ($required) return $fail('Please choose at least one for: ' . $label);
                    continue;
                }
                $quantities = [];
                $displayParts = [];
                $postedQty = is_array($post[$key . '_qty'] ?? null) ? $post[$key . '_qty'] : [];
                foreach ($chosen as $chosenValue) {
                    $part = $options[$chosenValue]['label'];
                    if (!empty($question['quantity_per_option'])) {
                        $rawQty = trim((string)($postedQty[$chosenValue] ?? ''));
                        if (!preg_match('/^\d+$/', $rawQty) || (int)$rawQty < 1 || (int)$rawQty > 500) {
                            return $fail('Please enter how many ' . $options[$chosenValue]['label']
                                . ' you need (1 or more).');
                        }
                        $quantities[$chosenValue] = (int)$rawQty;
                        $part .= ' x' . (int)$rawQty;
                    }
                    $displayParts[] = $part;
                }
                $answers[$key] = $chosen;
                if ($quantities !== []) $answers[$key . '_quantities'] = $quantities;
                $snapshot['value'] = ['chosen' => $chosen, 'quantities' => $quantities];
                $snapshot['display'] = implode(', ', $displayParts);
                $snapshot['lines'][] = $summaryLabel . ': ' . $snapshot['display'];
                $snapshots[] = $snapshot;
                continue;
            }
        }

        // Installation service area (v1.2.24): outside it there is
        // no installation to quote, whatever was posted — the
        // answer becomes materials only (so payment terms follow)
        // with NO installation line on the quote (v1.2.26), and a
        // delivery choice is stored as freight instead of local
        // delivery. The popup hides the choice and explains; this
        // is the server-side backstop.
        $installArea = self::installAreaStatus($town, $zip);
        if ($installArea === 'outside') {
            $answers['install_outside_service_area'] = true;
            if (array_key_exists('install_choice', $answers)) {
                $answers['install_choice'] = 'materials_only';
            }
            foreach ($snapshots as $snapIndex => $snapshot) {
                if (($snapshot['key'] ?? '') === 'install_choice') {
                    $snapshots[$snapIndex]['value'] = 'materials_only';
                    $snapshots[$snapIndex]['display'] = 'Materials only';
                    $snapshots[$snapIndex]['lines'] = [];
                }
                if ($fulfillment === 'delivery'
                    && in_array(($snapshot['key'] ?? ''), ['fulfillment', 'location'], true)) {
                    // Outside the area it ships freight: say so on
                    // the line instead of promising job-site delivery.
                    $shipLabel = self::fulfillmentOptionLabel('ship');
                    $deliveryLabel = self::fulfillmentOptionLabel('delivery');
                    if (($snapshot['display'] ?? '') !== '') {
                        $snapshots[$snapIndex]['display'] = str_replace(
                            $deliveryLabel, $shipLabel, (string)$snapshot['display']);
                    }
                    foreach ((array)($snapshot['lines'] ?? []) as $lineIndex => $line) {
                        $snapshots[$snapIndex]['lines'][$lineIndex] = str_replace(
                            $deliveryLabel, $shipLabel, (string)$line);
                    }
                }
            }
        }
        $answers['photo_attached'] = $photoPath !== '';
        $answers['_form'] = ['name' => (string)($definition['name'] ?? ''), 'version' => 1];
        $answers['_answers'] = $snapshots;
        // Popup choice preselects the admin fulfillment type:
        // pickup -> Pickup at store, delivery -> Local delivery,
        // ship -> Ship freight (admin can switch to Ship parcel),
        // not sure -> either (admin decides).
        $quoteFulfillment = $fulfillment === 'pickup' ? 'pickup'
            : ($fulfillment === 'delivery' ? 'local_delivery'
            : ($fulfillment === 'ship' ? 'ship_freight' : 'either'));
        if ($installArea === 'outside' && $fulfillment === 'delivery') {
            $quoteFulfillment = 'ship_freight';
        }
        return [$answers, $notes, $photoPath, $photoName, $area, $waste, $boxes, $quoteFulfillment, ''];
    }

    /** Raw posted value for one question (for conditional checks). */
    private static function formRawValue(array $question, array $post)
    {
        $key = $question['key'];
        switch ($question['type']) {
            case 'stairs':
                return (string)($post['stairs'] ?? '');
            case 'transitions':
                return (string)($post['transitions'] ?? '');
            case 'product_addons':
                $postedAddons = is_array($post['product_addons'] ?? null)
                    ? $post['product_addons'] : [];
                $yesKeys = [];
                foreach ($postedAddons as $addonKey => $addonValue) {
                    if ((string)$addonValue === 'yes') $yesKeys[] = (string)$addonKey;
                }
                return $yesKeys;
            case 'fulfillment':
                return (string)($post['fulfillment'] ?? '');
            case 'checkboxes':
                return array_values(array_map('strval', (array)($post[$key] ?? [])));
            case 'contact':
            case 'room_size':
            case 'location':
            case 'photo':
                return '';
            default:
                return is_array($post[$key] ?? null) ? '' : (string)($post[$key] ?? '');
        }
    }

    /** Decoded questionnaire answers stored on a quote row ([] if none). */
    public static function questionnaireAnswers(array $quote): array
    {
        $raw = trim((string)($quote['questionnaire'] ?? ''));
        if ($raw === '') return [];
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
    /**
     * Human-readable questionnaire summary lines (admin, email,
     * customer view). Form-builder submissions carry label-snapshot
     * lines (_answers) so later form edits never rewrite history;
     * older quotes render through the legacy fixed-questionnaire
     * summary below, unchanged.
     */
    public static function questionnaireSummary(array $quote): array
    {
        $a = self::questionnaireAnswers($quote);
        if (is_array($a['_answers'] ?? null) && $a['_answers'] !== []) {
            // Quotes taken before the area/delivery rules (v1.2.26):
            // outside the installation area there is no installation
            // line, and a delivery choice reads as freight when
            // delivery is not offered or the job is outside the
            // area. Stored answers are not rewritten.
            $outside = !empty($a['install_outside_service_area'])
                || self::installAreaStatus((string)($a['town'] ?? ''),
                    (string)($a['zip'] ?? '')) === 'outside';
            $freightInstead = $outside || !self::fulfillmentDeliveryOffered();
            $lines = [];
            foreach ($a['_answers'] as $snapshot) {
                if ($outside && ($snapshot['key'] ?? '') === 'install_choice') continue;
                foreach ((array)($snapshot['lines'] ?? []) as $line) {
                    $line = (string)$line;
                    if ($freightInstead
                        && in_array(($snapshot['key'] ?? ''), ['fulfillment', 'location'], true)) {
                        $line = str_replace(self::fulfillmentOptionLabel('delivery'),
                            self::fulfillmentOptionLabel('ship'), $line);
                    }
                    $lines[] = $line;
                }
            }
            return $lines;
        }
        return self::legacyQuestionnaireSummary($quote);
    }

    /** Summary for quotes taken by the fixed (pre-form-builder) popup. */
    private static function legacyQuestionnaireSummary(array $quote): array
    {
        $a = self::questionnaireAnswers($quote);
        if ($a === []) return [];
        $lines = [];
        $length = (float)($a['room_length_ft'] ?? 0);
        $width = (float)($a['room_width_ft'] ?? 0);
        if ($length > 0 && $width > 0) {
            $lines[] = 'Room size: ' . self::qty($length) . ' ft x ' . self::qty($width) . ' ft';
        }
        if ((float)($a['area_sqft'] ?? 0) > 0) {
            $line = 'Area to cover: ' . self::qty($a['area_sqft']) . ' sq ft';
            if ((float)($a['waste_percent'] ?? 0) > 0) $line .= ' + ' . self::qty($a['waste_percent']) . '% waste';
            if ((float)($a['estimated_sqft_with_waste'] ?? 0) > 0) {
                $line .= ' = ' . self::qty($a['estimated_sqft_with_waste']) . ' sq ft estimated';
            }
            $lines[] = $line;
        }
        if ((int)($a['estimated_boxes'] ?? 0) > 0) {
            $line = 'Estimated boxes/cartons: ' . (int)$a['estimated_boxes'];
            if ((float)($a['coverage_sqft'] ?? 0) > 0) $line .= ' (' . self::qty($a['coverage_sqft']) . ' sq ft per box)';
            $lines[] = $line;
        }
        $labels = [
            'current_floor' => ['Current floor', [
                'carpet' => 'Carpet', 'tile' => 'Tile', 'vinyl' => 'Vinyl / LVP',
                'wood' => 'Wood / laminate', 'concrete' => 'Concrete', 'other' => 'Other / not sure']],
            'install_choice' => ['Installation', [
                'install' => 'Please quote installation too',
                'materials_only' => 'Materials only',
                'not_sure' => 'Not sure yet']],
        ];
        $outsideArea = !empty($a['install_outside_service_area'])
            || self::installAreaStatus((string)($a['town'] ?? ''),
                (string)($a['zip'] ?? '')) === 'outside';
        foreach ($labels as $key => [$label, $options]) {
            if ($key === 'install_choice' && $outsideArea) continue;
            $value = (string)($a[$key] ?? '');
            if ($value !== '' && isset($options[$value])) $lines[] = $label . ': ' . $options[$value];
        }
        if (isset($a['stairs']) && $a['stairs'] !== '') {
            $line = 'Stairs: ' . ($a['stairs'] === 'yes' ? 'Yes' : 'No');
            if ($a['stairs'] === 'yes' && (int)($a['stair_count'] ?? 0) > 0) {
                $line .= ' (' . (int)$a['stair_count'] . ' steps)';
            }
            $lines[] = $line;
        }
        if (isset($a['transitions']) && $a['transitions'] !== '') {
            $tLabels = ['yes' => 'Yes', 'no' => 'No', 'not_sure' => 'Not sure'];
            $line = 'Transitions / moldings needed: ' . ($tLabels[(string)$a['transitions']] ?? (string)$a['transitions']);
            if ($a['transitions'] === 'yes') {
                $typeLabels = [
                    't_molding' => 'T-molding', 'reducer' => 'Reducer',
                    'stair_nose' => 'Stair nose', 'end_cap_threshold' => 'End cap / threshold',
                    'quarter_round_shoe' => 'Quarter round / shoe', 'other' => 'Other'];
                $quantities = is_array($a['transition_quantities'] ?? null)
                    ? $a['transition_quantities'] : [];
                $types = (array)($a['transition_types'] ?? []);
                if ($types === [] && $quantities !== []) $types = array_keys($quantities);
                $typeNames = [];
                $qtyTotal = 0;
                foreach ($types as $type) {
                    if (isset($typeLabels[(string)$type])) {
                        $name = $typeLabels[(string)$type];
                        if ($type === 'other' && trim((string)($a['transition_other'] ?? '')) !== '') {
                            $name .= ' (' . trim((string)$a['transition_other']) . ')';
                        }
                        $qty = (int)($quantities[(string)$type] ?? 0);
                        if ($qty > 0) {
                            $name .= ' x' . $qty;
                            $qtyTotal += $qty;
                        }
                        $typeNames[] = $name;
                    }
                }
                if ($qtyTotal > 0) {
                    // Per-type quantities (v1.1.2+): total is the sum.
                    $line .= ' — ' . implode(', ', $typeNames) . ' (total ' . $qtyTotal . ')';
                } else {
                    // Older quotes: overall count + types, no per-type qty.
                    if ((int)($a['transition_count'] ?? 0) > 0) {
                        $line .= ' — about ' . (int)$a['transition_count'];
                    }
                    if ($typeNames !== []) $line .= '; types: ' . implode(', ', $typeNames);
                }
                if (trim((string)($a['transition_notes'] ?? '')) !== '') {
                    $line .= '; lengths/notes: ' . trim((string)$a['transition_notes']);
                }
            }
            $lines[] = $line;
        }
        $town = trim((string)($a['town'] ?? ''));
        $zip = trim((string)($a['zip'] ?? ''));
        $fullAddress = self::formatDeliveryAddress($a);
        if ($fullAddress !== ''
            && trim((string)($a['delivery_street'] ?? $a['delivery_address'] ?? '')) !== '') {
            $lines[] = 'Delivery address: ' . $fullAddress;
        }
        $fulfillment = (string)($a['fulfillment'] ?? '');
        if ($fulfillment === 'delivery'
            && ($outsideArea || !self::fulfillmentDeliveryOffered())) {
            $fulfillment = 'ship';
        }
        $fulfillmentOptions = self::questionnaireFulfillmentOptions();
        if (isset($fulfillmentOptions[$fulfillment])) {
            // Delivery / ship: the town + ZIP are the delivery
            // destination, so they ride on the fulfillment line.
            // Pickup / not sure: any town given is project-area
            // info and stays on its own Project location line.
            // Older quotes without a fulfillment answer skip this
            // and show Project location exactly as before.
            $line = 'How to get it: ' . $fulfillmentOptions[$fulfillment];
            if (($fulfillment === 'delivery' || $fulfillment === 'ship')
                && ($town !== '' || $zip !== '')) {
                $line .= ' — ' . trim($town . ($zip !== '' ? ' ' . $zip : ''));
                $lines[] = $line;
            } else {
                $lines[] = $line;
                if ($town !== '' || $zip !== '') {
                    $lines[] = 'Project location: '
                        . trim($town . ($zip !== '' ? ' ' . $zip : ''));
                }
            }
        } elseif ($town !== '' || $zip !== '') {
            $lines[] = 'Project location: ' . trim($town . ($zip !== '' ? ' ' . $zip : ''));
        }
        if (!empty($a['photo_attached'])) $lines[] = 'Room photo: attached (see quote in admin)';
        return $lines;
    }

    /** Label for the attached photo (from the answer snapshot). */
    public static function photoLabel(array $quote): string
    {
        $a = self::questionnaireAnswers($quote);
        foreach ((array)($a['_answers'] ?? []) as $snapshot) {
            if (($snapshot['type'] ?? '') === 'photo') {
                $label = trim((string)($snapshot['summary_label'] ?? ''));
                return $label !== '' ? $label : 'Photo';
            }
        }
        return 'Room photo';
    }
    /** Format one stored answer value for display (scalar/array/nested). */
    public static function answerValueText($value): string
    {
        if (is_bool($value)) return $value ? 'Yes' : 'No';
        if ($value === null) return '';
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $text = self::answerValueText($v);
                if ($text === '') continue;
                $parts[] = is_string($k) && !is_numeric($k)
                    ? self::answerLabelText($k) . ': ' . $text : $text;
            }
            return implode(', ', $parts);
        }
        return trim((string)$value);
    }
    /** Human label for a stored answer key (builder label snapshot wins). */
    public static function answerLabelText(string $key): string
    {
        $label = trim(str_replace(['_', '-'], ' ', $key));
        return $label === '' ? $key : ucfirst($label);
    }
    /**
     * Every stored answer as label/value pairs for the redesigned
     * admin detail + customer "What you told us" views. Known popup
     * questions keep their exact questionnaireSummary() wording
     * (room size, sq ft/waste/boxes, current floor, installation,
     * stairs, transitions per type with quantities + total,
     * fulfillment + town/ZIP); any other stored answer — e.g. a
     * form-builder question saved as label=>value, as a list of
     * {label, value} / {question, answer} entries under answers /
     * builder_answers / form_answers / questions / fields, or with
     * a "<key>_label" snapshot beside it — is shown generically
     * with its own label, so new questions display with no code
     * change. Internal keys (source, form ids) are not answers.
     */
    public static function questionnairePairs(array $quote): array
    {
        $a = self::questionnaireAnswers($quote);
        if ($a === []) return [];
        $pairs = [];
        foreach (self::questionnaireSummary($quote) as $line) {
            $pos = strpos($line, ': ');
            if ($pos === false) { $pairs[] = ['label' => $line, 'value' => '']; continue; }
            $label = substr($line, 0, $pos);
            $value = substr($line, $pos + 2);
            if ($value === 'attached (see quote in admin)' || $label === 'Room photo') $value = 'Attached';
            $pairs[] = ['label' => $label, 'value' => $value];
        }
        if (is_array($a['_answers'] ?? null) && $a['_answers'] !== []) {
            // Form-builder submission: the snapshot lines above are
            // the answers with their labels; top-level keys are the
            // same answers in raw form, so do not repeat them.
            $formName = trim((string)($a['_form']['name'] ?? ''));
            if ($formName !== '') {
                array_unshift($pairs, ['label' => 'Form', 'value' => $formName]);
            }
            return $pairs;
        }
        $known = ['room_length_ft', 'room_width_ft', 'area_sqft', 'waste_percent',
            'estimated_sqft_with_waste', 'coverage_sqft', 'estimated_boxes',
            'current_floor', 'install_choice', 'stairs', 'stair_count',
            'transitions', 'transition_types', 'transition_quantities',
            'transition_count', 'transition_other', 'transition_notes',
            'fulfillment', 'town', 'zip', 'state', 'delivery_state',
            'delivery_street', 'delivery_address', 'photo_attached',
            'source', '_source', 'form_id', 'form_name', 'preset', '_answers', '_form'];
        $containers = ['answers', 'builder_answers', 'form_answers', 'questions', 'fields'];
        $seen = [];
        foreach ($pairs as $p) $seen[strtolower($p['label'])] = true;
        $addPair = static function (string $label, $value) use (&$pairs, &$seen): void {
            $label = trim($label);
            $text = ZenxQuoteManager::answerValueText($value);
            if ($label === '' || $text === '') return;
            if (isset($seen[strtolower($label)])) return;
            $seen[strtolower($label)] = true;
            $pairs[] = ['label' => $label, 'value' => $text];
        };
        foreach ($a as $key => $value) {
            $key = (string)$key;
            if (in_array($key, $containers, true) && is_array($value)) {
                foreach ($value as $entryKey => $entry) {
                    if (is_array($entry)) {
                        $label = (string)($entry['label'] ?? $entry['question']
                            ?? $entry['title'] ?? $entry['name'] ?? '');
                        if ($label === '' && is_string($entryKey)) $label = self::answerLabelText($entryKey);
                        $entryValue = $entry['value'] ?? $entry['answer']
                            ?? $entry['response'] ?? $entry['selected'] ?? null;
                        if ($entryValue === null) {
                            $rest = $entry;
                            unset($rest['label'], $rest['question'], $rest['title'], $rest['name'],
                                $rest['id'], $rest['key'], $rest['type']);
                            $entryValue = $rest;
                        }
                        $addPair($label, $entryValue);
                    } elseif (is_string($entryKey)) {
                        $addPair(self::answerLabelText($entryKey), $entry);
                    }
                }
                continue;
            }
            if (in_array($key, $known, true)) continue;
            if (substr($key, -6) === '_label' && array_key_exists(substr($key, 0, -6), $a)) continue;
            $snapshot = trim((string)($a[$key . '_label'] ?? ''));
            $addPair($snapshot !== '' ? $snapshot : self::answerLabelText($key), $value);
        }
        if (trim((string)($a['form_name'] ?? '')) !== '') {
            array_unshift($pairs, ['label' => 'Form', 'value' => trim((string)$a['form_name'])]);
        }
        return $pairs;
    }
    /**
     * Where a quote request came from: ['key' => ..., 'label' => ...].
     * New requests store source in the answers JSON (popup / form /
     * cart / admin); older quotes are inferred — questionnaire
     * answers mean the popup, an admin-created history note (passed
     * in as zq_first_history by the admin list) means admin, and
     * anything else came through the full quote form.
     */
    public static function quoteSource(array $quote): array
    {
        $a = self::questionnaireAnswers($quote);
        $source = strtolower(trim((string)($a['source'] ?? $a['_source'] ?? '')));
        $labels = ['popup' => 'Popup questionnaire', 'form' => 'Quote form',
            'cart' => 'Cart', 'admin' => 'Created in admin'];
        if (isset($labels[$source])) return ['key' => $source, 'label' => $labels[$source]];
        $answers = $a;
        unset($answers['source'], $answers['_source']);
        if ($answers !== []) return ['key' => 'popup', 'label' => $labels['popup']];
        if (stripos((string)($quote['zq_first_history'] ?? ''), 'created in admin') !== false) {
            return ['key' => 'admin', 'label' => $labels['admin']];
        }
        return ['key' => 'form', 'label' => $labels['form']];
    }
    /**
     * Admin fulfillment types, value => label. Labels (and which
     * types are offered) are configurable in Settings as
     * "key|Label" pairs; unknown keys are ignored so the rating
     * panel and checkout always know what a type means.
     */
    public static function fulfillmentTypes(): array
    {
        $defaults = [
            'pickup' => 'Pickup at store',
            'local_delivery' => 'Local delivery',
            'ship_parcel' => 'Ship parcel',
            'ship_freight' => 'Ship freight',
            'vendor_pickup' => 'Vendor pickup',
            'job_site' => 'Installation job site',
        ];
        $configured = trim(self::cfg('FULFILLMENT_TYPES', ''));
        if ($configured === '') return $defaults;
        $types = [];
        foreach (explode(',', $configured) as $pair) {
            $parts = array_map('trim', explode('|', trim($pair), 2));
            $key = strtolower($parts[0] ?? '');
            if (isset($defaults[$key])) {
                $types[$key] = ($parts[1] ?? '') !== '' ? $parts[1] : $defaults[$key];
            }
        }
        return $types !== [] ? $types : $defaults;
    }
    /** Normalize any stored/posted fulfillment value to a known type. */
    public static function normalizeFulfillment($value): string
    {
        $v = strtolower(trim((string)$value));
        // A posted legacy "delivery" (full quote form / old popup)
        // ships freight when the delivery choice is turned off.
        $legacy = ['delivery' => self::fulfillmentDeliveryOffered()
                ? 'local_delivery' : 'ship_freight',
            'ship' => 'ship_freight',
            'freight' => 'ship_freight', 'parcel' => 'ship_parcel',
            'not_sure' => 'either', 'not sure' => 'either', '' => 'either'];
        if (isset($legacy[$v])) return $legacy[$v];
        return isset(self::fulfillmentTypes()[$v]) || in_array($v,
            ['pickup', 'local_delivery', 'ship_parcel', 'ship_freight',
             'vendor_pickup', 'job_site'], true) ? $v : 'either';
    }
    /**
     * Fulfillment badge / customer wording. A specific admin type
     * wins; an undecided (either) quote shows the customer's popup
     * choice in their words until staff set the type.
     */
    public static function fulfillmentLabel(array $quote): string
    {
        $field = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        $types = self::fulfillmentTypes();
        if ($field !== 'either') return $types[$field] ?? ucfirst(str_replace('_', ' ', $field));
        $a = self::questionnaireAnswers($quote);
        $choice = (string)($a['fulfillment'] ?? '');
        $short = ['pickup' => 'Pickup', 'delivery' => 'Delivery',
            'ship' => 'Ship', 'not_sure' => 'Not sure'];
        if (isset($short[$choice])) return $short[$choice];
        return 'Not set';
    }
    /** Totals-line label for the shipping/delivery amount. */
    public static function shippingLabel(array $quote): string
    {
        $custom = self::cleanCustomerText($quote['shipping_label'] ?? '');
        if ($custom !== '') return $custom;
        $labels = [
            'pickup' => 'Pickup',
            'local_delivery' => 'Local delivery',
            'ship_parcel' => 'Parcel shipping',
            'ship_freight' => 'Freight shipping',
            'vendor_pickup' => 'Vendor pickup',
            'job_site' => 'Delivery / installation',
        ];
        $field = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        return $labels[$field] ?? 'Shipping';
    }
    /** Carrier/service, vendor location or note riding with fulfillment. */
    public static function fulfillmentDetail(array $quote): string
    {
        $field = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        if ($field === 'vendor_pickup' || $field === 'pickup') {
            return trim((string)($quote['fulfillment_location'] ?? ''));
        }
        if ($field === 'ship_parcel' || $field === 'ship_freight') {
            return trim((string)($quote['shipping_carrier'] ?? ''));
        }
        return trim((string)($quote['fulfillment_note'] ?? ''));
    }
    /** Delivery address from the stored answers ('' when not given). */
    public static function locationText(array $quote): string
    {
        $a = self::questionnaireAnswers($quote);
        $full = self::formatDeliveryAddress($a);
        if ($full !== '') return $full;
        $town = trim((string)($a['town'] ?? ''));
        $zip = trim((string)($a['zip'] ?? ''));
        return trim($town . ($zip !== '' ? ' ' . $zip : ''));
    }
    /** Public URL of a quote's uploaded room photo ('' if none). */
    public static function photoUrl(array $quote): string
    {
        $path = trim((string)($quote['photo_path'] ?? ''));
        if ($path === '') return '';
        if (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG) {
            $base = defined('HTTP_CATALOG_SERVER') ? (string)HTTP_CATALOG_SERVER : '';
            $dir = defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : '/';
            return rtrim($base, '/') . '/' . trim($dir, '/') . ($dir === '/' ? '' : '/') . ltrim($path, '/');
        }
        $dir = defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : '/';
        return rtrim($dir, '/') . '/' . ltrim($path, '/');
    }
    /**
     * Validate and store a room photo (snapped with the phone
     * camera or uploaded). Images only (checked
     * by content, re-encoded when GD is available so nothing executable
     * or EXIF data survives), random filename, under
     * images/zenx_quote_photos/ with script execution denied there.
     * Returns [relativePath, originalName, error].
     */
    public static function storeQuestionnairePhoto(array $file): array
    {
        if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) return ['', '', ''];
        if ($file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['', '', 'That photo could not be received. Please try a smaller photo, or send the request without one.'];
        }
        $maxMb = max(1, min(20, (int)self::cfg('QUESTIONNAIRE_PHOTO_MAX_MB', '5')));
        if ((int)($file['size'] ?? 0) > $maxMb * 1024 * 1024) {
            return ['', '', 'That photo is too large (max ' . $maxMb . ' MB). Please choose a smaller one.'];
        }
        $info = @getimagesize($file['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
        if (!$info || !isset($types[$info[2]])) {
            return ['', '', 'Please take or upload a JPG, PNG, WebP or GIF photo.'];
        }
        $ext = $types[$info[2]];
        $root = defined('DIR_FS_CATALOG') ? (string)DIR_FS_CATALOG : (defined('DIR_FS_ADMIN') ? dirname((string)DIR_FS_ADMIN) . '/' : '');
        if ($root === '') return ['', '', 'Photos are not available right now. Please send the request without a photo.'];
        $month = date('Ym');
        $dir = $root . 'images/zenx_quote_photos/' . $month;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['', '', 'Photos are not available right now. Please send the request without a photo.'];
        }
        $guardDir = $root . 'images/zenx_quote_photos';
        if (!file_exists($guardDir . '/.htaccess')
            || strpos((string)@file_get_contents($guardDir . '/.htaccess'), 'php_admin_flag') !== false) {
            @file_put_contents($guardDir . '/.htaccess',
                "RemoveHandler .php .phtml .php3 .php4 .php5 .phps .cgi .pl\n"
                . "<FilesMatch \"\\.(php|phtml|phar|cgi|pl|asp|aspx|shtml)$\">\n  Require all denied\n</FilesMatch>\n");
        }
        if (!file_exists($guardDir . '/index.html')) @file_put_contents($guardDir . '/index.html', '');
        $name = 'quote-' . date('YmdHis') . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
        $dest = $dir . '/' . $name;
        $stored = false;
        if (function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
            if ($image !== false) {
                $w = imagesx($image); $h = imagesy($image);
                if (max($w, $h) > 2000) {
                    $scale = 2000 / max($w, $h);
                    $resized = imagescale($image, (int)round($w * $scale), (int)round($h * $scale));
                    if ($resized !== false) $image = $resized;
                }
                if ($ext === 'jpg') $stored = imagejpeg($image, $dest, 85);
                elseif ($ext === 'png') $stored = imagepng($image, $dest, 6);
                elseif ($ext === 'webp' && function_exists('imagewebp')) $stored = imagewebp($image, $dest, 85);
                elseif ($ext === 'gif') $stored = imagegif($image, $dest);
            }
        }
        if (!$stored || !file_exists($dest)) {
            // Never store the file exactly as sent: it can carry
            // camera location data (EXIF) the customer did not mean
            // to share. Re-encoding above strips it; when the
            // server cannot re-encode, refuse the photo instead.
            @unlink($dest);
            return ['', '', 'That photo could not be processed on this server. Please send the request without a photo, or try a JPG or PNG.'];
        }
        @chmod($dest, 0644);
        $original = substr(basename((string)($file['name'] ?? 'photo.' . $ext)), 0, 255);
        return ['images/zenx_quote_photos/' . $month . '/' . $name, $original, ''];
    }
    /** Remove a stored questionnaire photo file (failed submit cleanup). */
    public static function deleteQuestionnairePhoto(string $relativePath): void
    {
        if ($relativePath === '' || strpos($relativePath, 'images/zenx_quote_photos/') !== 0) return;
        $root = defined('DIR_FS_CATALOG') ? (string)DIR_FS_CATALOG : '';
        if ($root !== '') @unlink($root . $relativePath);
    }
    /** Does the quotes table have the questionnaire columns yet? */
    private static function hasQuestionnaireColumns(): bool
    {
        static $has = null;
        if ($has === null) {
            $r = self::q("SHOW COLUMNS FROM " . self::quotesTable() . " LIKE 'questionnaire'");
            $has = !$r->EOF;
        }
        return $has;
    }


    /** Category IDs configured for area (square-foot) quoting. */
    public static function areaCategoryIds(): array
    {
        return array_values(array_filter(array_map('intval',
            array_map('trim', explode(',', self::cfg('AREA_CATEGORIES', ''))))));
    }
    public static function areaEnabled(): bool
    {
        return self::cfg('AREA_ENABLED', 'true') === 'true' && self::areaCategoryIds() !== [];
    }
    public static function areaWastePercent(): float
    {
        return max(0.0, min(50.0, (float)self::cfg('AREA_WASTE_PERCENT', '5')));
    }
    /** Ancestor category IDs (self first) for a category, loop-safe. */
    private static function categoryAncestors(int $categoryId): array
    {
        $out = []; $seen = []; $id = $categoryId;
        while ($id > 0 && !isset($seen[$id]) && count($out) < 30) {
            $seen[$id] = true; $out[] = $id;
            $r = self::q("SELECT parent_id FROM " . TABLE_CATEGORIES . " WHERE categories_id = " . $id . " LIMIT 1");
            if ($r->EOF) break;
            $id = (int)$r->fields['parent_id'];
        }
        return $out;
    }
    /** Coverage (sq ft per carton/box) from order units, else description. 0 = unknown. */
    public static function coverageForProduct(array $product): float
    {
        $units = (float)($product['products_quantity_order_units'] ?? 0);
        if ($units > 1) return $units;
        // Tags become spaces, not nothing: "45 LB per CT</li><li>55"
        // must not glue into "CT55" and break the word boundary.
        $desc = html_entity_decode(preg_replace('/<[^>]+>/', ' ',
            (string)($product['products_description'] ?? '')), ENT_QUOTES, 'UTF-8');
        $desc = str_replace(["\xc2\xa0", ','], [' ', ''], $desc);
        $patterns = [
            '/coverage[^0-9]{0,30}([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b|square\s*feet)/i',
            '/([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b|square\s*feet)\s*(?:per|\/)\s*(?:box|carton|case|pack|ct)\b/i',
            '/(?:box|carton|case)\s*(?:coverage|size)?[^0-9]{0,20}([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b)/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $desc, $m) && (float)$m[1] > 1) return (float)$m[1];
        }
        $min = (float)($product['products_quantity_order_min'] ?? 0);
        return $min > 1 ? $min : 0.0;
    }
    /**
     * Area-quoting context for a product: [is_area, coverage_sqft, mode].
     * Mode 2 = sold by carton/box; modes 1/6 = area-priced (carpet/sheet).
     * A product qualifies when it sits under a configured area category
     * and either has carton coverage or a flooring calculator mode
     * (categories_description.calculator_mode, when that column exists).
     * Plain eaches in the same tree (e.g. moldings, coverage 1) stay qty.
     */
    public static function areaInfo(array $product): array
    {
        $none = ['is_area' => false, 'coverage' => 0.0, 'mode' => 0];
        if (!self::areaEnabled() || empty($product['products_id'])) return $none;
        $configured = self::areaCategoryIds();
        $catIds = [(int)($product['master_categories_id'] ?? 0)];
        $r = self::q("SELECT categories_id FROM " . TABLE_PRODUCTS_TO_CATEGORIES
            . " WHERE products_id = " . (int)$product['products_id']);
        while (!$r->EOF) { $catIds[] = (int)$r->fields['categories_id']; $r->MoveNext(); }
        $ancestors = [];
        foreach (array_unique($catIds) as $cid) {
            if ($cid > 0) $ancestors = array_merge($ancestors, self::categoryAncestors($cid));
        }
        $ancestors = array_values(array_unique($ancestors));
        if (array_intersect($configured, $ancestors) === []) return $none;
        $coverage = self::coverageForProduct($product);
        $mode = 0;
        static $hasCalcMode = null;
        if ($hasCalcMode === null) {
            $chk = self::q("SHOW COLUMNS FROM " . TABLE_CATEGORIES_DESCRIPTION . " LIKE 'calculator_mode'");
            $hasCalcMode = !$chk->EOF;
        }
        if ($hasCalcMode && $ancestors !== []) {
            $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
            $r = self::q("SELECT categories_id, calculator_mode FROM " . TABLE_CATEGORIES_DESCRIPTION
                . " WHERE language_id = " . $lang . " AND categories_id IN ("
                . implode(',', array_map('intval', $ancestors)) . ")");
            $modes = [];
            while (!$r->EOF) { $modes[(int)$r->fields['categories_id']] = (int)$r->fields['calculator_mode']; $r->MoveNext(); }
            foreach ($ancestors as $cid) {
                $m = $modes[$cid] ?? 0;
                if (in_array($m, [1, 2, 6], true)) { $mode = $m; break; }
                if ($m >= 3 && $m <= 5) return $none; // thinset/grout/patch: not area flooring
            }
        }
        if ($mode === 0 && $coverage > 1) $mode = 2;
        if ($mode === 0) return $none;
        return ['is_area' => true, 'coverage' => $coverage, 'mode' => $mode];
    }
    /** Whole cartons needed for an area, waste included. 0 if unknown. */
    public static function cartonsForArea(float $areaSqft, float $coverage, float $wastePercent): int
    {
        if ($areaSqft <= 0 || $coverage <= 0) return 0;
        return (int)ceil($areaSqft * (1 + max(0.0, min(50.0, $wastePercent)) / 100) / $coverage - 1e-9);
    }
    /** Human context for an area line, e.g. for quote view/email/admin. */
    public static function areaContext(array $it): string
    {
        $area = (float)($it['area_sqft'] ?? 0);
        if ($area <= 0 || self::isServiceLine($it)) return '';
        $coverage = (float)($it['coverage_sqft'] ?? 0);
        $waste = (float)($it['waste_percent'] ?? 0);
        $basis = (string)($it['unit_basis'] ?? 'each');
        $qty = (float)($it['qty'] ?? 0);
        $parts = [self::qty($area) . ' sq ft requested'];
        if ($waste > 0) $parts[] = '+' . self::qty($waste) . '% waste';
        if ($coverage > 0) {
            $parts[] = self::qty($coverage) . ' sq ft/carton';
            if ($basis === 'carton') {
                $cartons = $qty;
                $covered = $qty * $coverage;
            } elseif ($basis === 'sqft') {
                // Qty is square feet on this basis, never cartons.
                // Whole cartons are derived from coverage only.
                $cartons = (int)ceil(max($qty, $area) / $coverage - 1e-9);
                $covered = $cartons * $coverage;
            } else {
                return implode(' · ', $parts);
            }
            if ($cartons > 0) {
                $parts[] = self::qty($cartons) . ' cartons ('
                    . self::qty($covered) . ' sq ft coverage)';
            }
        } elseif ($basis === 'carton') {
            $parts[] = 'cartons to be confirmed';
        }
        return implode(' · ', $parts);
    }



    /**
     * Per-carton weight (lb) stated in a product description, e.g.
     * "45 LB per CT", "45 lb/carton", "Carton weight: 45 lbs".
     * 0 = not stated. This is the manufacturer's carton weight, so
     * it wins over catalog weight x coverage when both exist.
     */
    public static function cartonWeightForProduct(array $product): float
    {
        // Tags become spaces, not nothing: "45 LB per CT</li><li>55"
        // must not glue into "CT55" and break the word boundary.
        $desc = html_entity_decode(preg_replace('/<[^>]+>/', ' ',
            (string)($product['products_description'] ?? '')), ENT_QUOTES, 'UTF-8');
        $desc = str_replace(["\xc2\xa0", ','], [' ', ''], $desc);
        $patterns = [
            '/([0-9]+(?:\.[0-9]+)?)\s*(?:lbs?|pounds?)\s*(?:per|\/)\s*(?:ct|carton|box|case|pack)\b/i',
            '/(?:ct|carton|box|case|pack)\s*weight[^0-9]{0,20}([0-9]+(?:\.[0-9]+)?)\s*(?:lbs?|pounds?)\b/i',
            '/weight[^0-9]{0,20}([0-9]+(?:\.[0-9]+)?)\s*(?:lbs?|pounds?)\s*(?:per|\/)\s*(?:ct|carton|box|case|pack)\b/i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $desc, $m) && (float)$m[1] > 0) return (float)$m[1];
        }
        return 0.0;
    }

    /**
     * Weight parts for one quote line, from its catalog product:
     * [carton_lb, per_sqft_lb, each_lb, coverage_fallback].
     * Catalog weight is per square foot when the product is sold by
     * area (order minimum = coverage, the same convention the
     * shipping rating panel uses); otherwise it is per unit. A
     * stated per-carton weight in the description wins for carton
     * lines. Free-text lines return all zeros (weight unknown).
     */
    public static function lineWeightParts(array $it, ?array $product): array
    {
        $parts = ['carton_lb' => 0.0, 'per_sqft_lb' => 0.0,
            'each_lb' => 0.0, 'coverage_fallback' => 0.0];
        if (!$product) return $parts;
        $weight = max(0.0, (float)($product['products_weight'] ?? 0));
        $orderMin = max(0.0, (float)($product['products_quantity_order_min'] ?? 0));
        $basis = (string)($it['unit_basis'] ?? 'each');
        $parts['carton_lb'] = self::cartonWeightForProduct($product);
        $parts['coverage_fallback'] = $orderMin > 1 ? $orderMin : 0.0;
        if ($basis === 'carton') {
            if ($orderMin > 1) $parts['per_sqft_lb'] = $weight;
            else $parts['each_lb'] = $weight;
        } elseif ($basis === 'sqft') {
            $parts['per_sqft_lb'] = $weight;
        } else {
            $parts['each_lb'] = $weight;
            $parts['carton_lb'] = 0.0;
        }
        return $parts;
    }

    /** Catalog rows (weight/coverage/description) for quote lines, by products_id. */
    private static function lineProducts(array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            $pid = (int)($it['products_id'] ?? 0);
            if ($pid > 0) $ids[$pid] = true;
        }
        if ($ids === [] || !defined('TABLE_PRODUCTS')) return [];
        $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
        $descTable = defined('TABLE_PRODUCTS_DESCRIPTION')
            ? TABLE_PRODUCTS_DESCRIPTION
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'products_description');
        $out = [];
        try {
            $r = self::q("SELECT p.products_id, p.products_weight,"
                . " p.products_quantity_order_min, p.products_quantity_order_units,"
                . " pd.products_description FROM " . TABLE_PRODUCTS . " p"
                . " LEFT JOIN " . $descTable . " pd ON pd.products_id = p.products_id"
                . " AND pd.language_id = " . $lang
                . " WHERE p.products_id IN (" . implode(',', array_map('intval', array_keys($ids))) . ")");
            while (!$r->EOF) {
                $out[(int)$r->fields['products_id']] = $r->fields;
                $r->MoveNext();
            }
        } catch (Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * Quantity totals for a quote's lines: total boxes/cartons,
     * total square feet and total weight (lb), computed from the
     * lines themselves. Carton lines count their cartons and
     * cartons x coverage square feet; square-foot lines count
     * their square feet (and whole cartons when coverage is
     * known); each lines count neither. Weight prefers a stated
     * per-carton weight from the product description, else
     * catalog weight (per square foot for area-sold products,
     * per unit otherwise). A metric is only "complete" when every
     * line it should cover could be counted — callers show
     * incomplete metrics to staff with a note and leave them off
     * customer copies rather than guessing. A carton line with
     * an area but no coverage is "cartons to be confirmed": its
     * placeholder qty is never counted as boxes.
     */
    public static function quantityTotals(array $items): array
    {
        $products = self::lineProducts($items);
        $boxes = 0.0; $sqft = 0.0; $weight = 0.0;
        $boxesKnown = false; $sqftKnown = false; $weightKnown = false;
        $boxesComplete = true; $sqftComplete = true; $weightComplete = true;
        $anyLine = false;
        foreach ($items as $it) {
            $qty = (float)($it['qty'] ?? 0);
            if ($qty <= 0 || trim((string)($it['products_name'] ?? '')) === '') continue;
            if (self::isServiceLine($it)) continue;
            $anyLine = true;
            $basis = (string)($it['unit_basis'] ?? 'each');
            $coverage = max(0.0, (float)($it['coverage_sqft'] ?? 0));
            $area = max(0.0, (float)($it['area_sqft'] ?? 0));
            $product = $products[(int)($it['products_id'] ?? 0)] ?? null;
            $parts = self::lineWeightParts($it, $product);
            $lineWeight = null;
            if ($basis === 'carton') {
                if ($coverage <= 0 && $area > 0) {
                    // Cartons to be confirmed — qty is a placeholder.
                    $boxesComplete = false;
                    $sqft += $area; $sqftKnown = true;
                } else {
                    $boxes += $qty; $boxesKnown = true;
                    if ($coverage > 0) { $sqft += $qty * $coverage; $sqftKnown = true; }
                    elseif ($area > 0) { $sqft += $area; $sqftKnown = true; }
                    else $sqftComplete = false;
                    if ($parts['carton_lb'] > 0) {
                        $lineWeight = $qty * $parts['carton_lb'];
                    } elseif ($parts['per_sqft_lb'] > 0) {
                        $cov = $coverage > 0 ? $coverage : $parts['coverage_fallback'];
                        if ($cov > 0) $lineWeight = $qty * $cov * $parts['per_sqft_lb'];
                    } elseif ($parts['each_lb'] > 0) {
                        $lineWeight = $qty * $parts['each_lb'];
                    }
                }
            } elseif ($basis === 'sqft') {
                $sqft += $qty; $sqftKnown = true;
                if ($coverage > 0) {
                    $boxes += (int)ceil($qty / $coverage - 1e-9);
                    $boxesKnown = true;
                } else {
                    $boxesComplete = false;
                }
                if ($parts['per_sqft_lb'] > 0) {
                    $lineWeight = $qty * $parts['per_sqft_lb'];
                } elseif ($parts['carton_lb'] > 0 && $coverage > 0) {
                    $lineWeight = $qty / $coverage * $parts['carton_lb'];
                }
            } else {
                if ($parts['each_lb'] > 0) $lineWeight = $qty * $parts['each_lb'];
            }
            if ($lineWeight !== null && $lineWeight > 0) {
                $weight += $lineWeight; $weightKnown = true;
            } else {
                $weightComplete = false;
            }
        }
        if (!$anyLine) {
            $boxesComplete = $sqftComplete = $weightComplete = false;
        }
        return [
            'boxes' => round($boxes, 2), 'boxes_known' => $boxesKnown,
            'boxes_complete' => $boxesKnown && $boxesComplete,
            'sqft' => round($sqft, 2), 'sqft_known' => $sqftKnown,
            'sqft_complete' => $sqftKnown && $sqftComplete,
            'weight_lb' => round($weight, 2), 'weight_known' => $weightKnown,
            'weight_complete' => $weightKnown && $weightComplete,
        ];
    }

    /**
     * One-line quantity summary, e.g. "Total boxes/cartons: 88 ·
     * Total sq ft: 1,541.76 sq ft · Total weight: 3,960 lb".
     * Customer copies ($forAdmin false) only get complete metrics;
     * staff also see partial totals, marked as partial. '' when
     * there is nothing honest to show.
     */
    public static function quantityTotalsText(array $items, bool $forAdmin = false): string
    {
        $qt = self::quantityTotals($items);
        $parts = [];
        if ($qt['boxes_known'] && ($forAdmin || $qt['boxes_complete'])) {
            $parts[] = 'Total boxes/cartons: '
                . rtrim(rtrim(number_format($qt['boxes'], 2), '0'), '.')
                . ($qt['boxes_complete'] ? '' : ' (partial — some lines to be confirmed)');
        }
        if ($qt['sqft_known'] && ($forAdmin || $qt['sqft_complete'])) {
            $parts[] = 'Total sq ft: ' . number_format($qt['sqft'], 2) . ' sq ft'
                . ($qt['sqft_complete'] ? '' : ' (partial)');
        }
        if ($qt['weight_known'] && ($forAdmin || $qt['weight_complete'])) {
            $parts[] = 'Total weight: ' . number_format(round($qt['weight_lb'])) . ' lb'
                . ($qt['weight_complete'] ? '' : ' (partial — some lines have no catalog weight)');
        }
        return implode(' · ', $parts);
    }


    // -----------------------------------------------------------------
    // Vapor barrier / Visqueen choice (v1.2.19)
    // Click-lock flooring over a CONCRETE subfloor generally needs a
    // 6-mil vapor barrier sheet over the slab under the flooring.
    // That is a flooring-manufacturer / warranty / installation
    // instruction, NOT a building-code requirement for a sheet over
    // an existing slab (code vapor retarders sit under a new slab).
    // So the choice keys on the install subfloor (concrete / wood /
    // other / not sure) plus the quoted product; the install state
    // only changes wording emphasis (high-moisture states get a
    // stronger recommendation), never a legal claim by state.
    // Generic and opt-in: fresh installs have it off with no product
    // or categories set. A shop configures the barrier product
    // (id or model), roll coverage, trigger category trees and the
    // product ids that already count as a barrier. Applies
    // dynamically to already-sent quotes (nothing is rewritten or
    // re-emailed) until accepted/converted; the customer must add
    // it, say they already have one, opt out with an acknowledgment,
    // or record a wood/other subfloor before accepting/paying.
    // -----------------------------------------------------------------
    public static function barrierEnabled(): bool
    {
        return self::cfg('BARRIER_ENABLED', 'false') === 'true'
            && self::barrierTriggerCategoryIds() !== [];
    }
    public static function barrierLabel(): string
    {
        $label = trim(self::cfg('BARRIER_LABEL', ''));
        return $label !== '' ? $label : 'Vapor barrier';
    }
    public static function barrierRequireChoice(): bool
    {
        return self::cfg('BARRIER_REQUIRE_CHOICE', 'true') === 'true';
    }
    public static function barrierTriggerCategoryIds(): array
    {
        return array_values(array_filter(array_map('intval',
            array_map('trim', explode(',', self::cfg('BARRIER_TRIGGER_CATEGORIES', ''))))));
    }
    /** The configured barrier catalog product (id wins, else model). */
    public static function barrierProduct(): ?array
    {
        $id = (int)self::cfg('BARRIER_PRODUCT_ID', '0');
        if ($id > 0) return self::productRow($id);
        $model = trim(self::cfg('BARRIER_PRODUCT_MODEL', ''));
        return $model !== '' ? self::productByModel($model) : null;
    }
    /** Product ids that already count as a barrier on a quote. */
    public static function barrierProductIds(): array
    {
        $ids = array_values(array_filter(array_map('intval',
            array_map('trim', explode(',', self::cfg('BARRIER_PRODUCT_IDS', ''))))));
        $product = self::barrierProduct();
        if ($product) $ids[] = (int)$product['products_id'];
        return array_values(array_unique($ids));
    }
    /** Roll coverage (sq ft): setting, else product name/description. */
    public static function barrierCoverage(?array $product): float
    {
        $set = (float)self::cfg('BARRIER_COVERAGE_SQFT', '0');
        if ($set > 0) return $set;
        if (!$product) return 0.0;
        $fromProduct = self::coverageForProduct($product);
        if ($fromProduct > 1) return $fromProduct;
        $text = html_entity_decode(preg_replace('/<[^>]+>/', ' ',
            (string)($product['products_name'] ?? '') . ' '
            . (string)($product['products_description'] ?? '')), ENT_QUOTES, 'UTF-8');
        $text = str_replace([",", "\xc2\xa0"], ['', ' '], $text);
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b|square\s*feet)\s*(?:\/|per)\s*roll/i', $text, $m)) {
            return (float)$m[1];
        }
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b|square\s*feet)/i',
            (string)($product['products_name'] ?? ''), $m)) {
            return (float)$m[1];
        }
        return 0.0;
    }
    public static function barrierSubfloors(): array
    {
        return ['concrete' => 'Concrete slab', 'wood' => 'Wood subfloor',
            'other' => 'Other (not concrete)', 'not_sure' => 'Not sure'];
    }
    public static function normalizeBarrierSubfloor($value): string
    {
        $value = strtolower(trim((string)$value));
        return isset(self::barrierSubfloors()[$value]) ? $value : '';
    }
    public static function barrierStates(): array
    {
        return ['AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas','CA'=>'California',
            'CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware','DC'=>'District of Columbia',
            'FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii','ID'=>'Idaho','IL'=>'Illinois',
            'IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas','KY'=>'Kentucky','LA'=>'Louisiana',
            'ME'=>'Maine','MD'=>'Maryland','MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota',
            'MS'=>'Mississippi','MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada',
            'NH'=>'New Hampshire','NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York',
            'NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio','OK'=>'Oklahoma','OR'=>'Oregon',
            'PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina','SD'=>'South Dakota',
            'TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah','VT'=>'Vermont','VA'=>'Virginia',
            'WA'=>'Washington','WV'=>'West Virginia','WI'=>'Wisconsin','WY'=>'Wyoming'];
    }
    public static function normalizeBarrierState($value): string
    {
        $value = strtoupper(trim((string)$value));
        return isset(self::barrierStates()[$value]) ? $value : '';
    }
    /** True once the v1.2.19 barrier columns exist (pre-upgrade guard). */
    public static function hasBarrierSchema(): bool
    {
        static $has = null;
        if ($has === null) {
            global $db;
            $r = $db->Execute("SHOW COLUMNS FROM " . self::quotesTable()
                . " LIKE 'barrier_choice'");
            $has = !$r->EOF;
        }
        return $has;
    }
    /** Trigger category subtree ids, excluded-name branches pruned. */
    private static function barrierTriggerCategorySet(): array
    {
        static $cache = [];
        $roots = self::barrierTriggerCategoryIds();
        $excludeRaw = trim(self::cfg('BARRIER_EXCLUDE_CATEGORY_NAMES', ''));
        $key = implode(',', $roots) . '|' . strtolower($excludeRaw);
        if (isset($cache[$key])) return $cache[$key];
        $set = array_fill_keys($roots, true);
        if ($roots !== [] && defined('TABLE_CATEGORIES')) {
            $excludes = array_filter(array_map(static fn($w) => strtolower(trim($w)),
                explode(',', $excludeRaw)));
            $children = []; $names = [];
            $descTable = defined('TABLE_CATEGORIES_DESCRIPTION')
                ? TABLE_CATEGORIES_DESCRIPTION
                : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'categories_description');
            $r = self::q("SELECT c.categories_id, c.parent_id, cd.categories_name FROM "
                . TABLE_CATEGORIES . " c LEFT JOIN " . $descTable
                . " cd ON cd.categories_id = c.categories_id AND cd.language_id = 1");
            while (!$r->EOF) {
                $children[(int)$r->fields['parent_id']][] = (int)$r->fields['categories_id'];
                $names[(int)$r->fields['categories_id']] = strtolower((string)($r->fields['categories_name'] ?? ''));
                $r->MoveNext();
            }
            $queue = $roots; $seen = $set;
            while ($queue !== []) {
                $parent = array_shift($queue);
                foreach ($children[$parent] ?? [] as $child) {
                    if (isset($seen[$child])) continue;
                    $seen[$child] = true;
                    $prune = false;
                    foreach ($excludes as $word) {
                        if ($word !== '' && strpos($names[$child] ?? '', $word) !== false) { $prune = true; break; }
                    }
                    if ($prune) continue;
                    $set[$child] = true;
                    $queue[] = $child;
                }
            }
        }
        return $cache[$key] = $set;
    }
    private static function barrierMeta(array $quote): array
    {
        $raw = trim((string)($quote['barrier_meta'] ?? ''));
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
    /** Install state: recorded choice, else quote destination state. */
    private static function barrierInstallState(array $quote): string
    {
        $recorded = self::normalizeBarrierState($quote['barrier_install_state'] ?? '');
        if ($recorded !== '') return $recorded;
        $metaRaw = trim((string)($quote['fulfillment_meta'] ?? ''));
        $meta = $metaRaw !== '' ? json_decode($metaRaw, true) : null;
        if (is_array($meta)) {
            $dest = self::normalizeBarrierState($meta['dest_state'] ?? '');
            if ($dest !== '') return $dest;
        }
        return '';
    }
    /**
     * Everything the customer page, admin card, email/PDF and the
     * accept/convert gates need about the barrier on this quote.
     */
    public static function barrierInfo(array $quote, ?array $items = null): array
    {
        $items = $items ?? self::items((int)($quote['quote_id'] ?? 0));
        $product = self::barrierEnabled() ? self::barrierProduct() : null;
        $coverage = self::barrierCoverage($product);
        $barrierIds = self::barrierEnabled() ? self::barrierProductIds() : [];
        $triggerSet = self::barrierEnabled() ? self::barrierTriggerCategorySet() : [];
        $masterCats = [];
        $pids = [];
        foreach ($items as $it) {
            $pid = (int)($it['products_id'] ?? 0);
            if ($pid > 0) $pids[$pid] = true;
        }
        if ($pids !== [] && defined('TABLE_PRODUCTS')) {
            $r = self::q("SELECT products_id, master_categories_id FROM " . TABLE_PRODUCTS
                . " WHERE products_id IN (" . implode(',', array_map('intval', array_keys($pids))) . ")");
            while (!$r->EOF) {
                $masterCats[(int)$r->fields['products_id']] = (int)$r->fields['master_categories_id'];
                $r->MoveNext();
            }
        }
        $flooringSqft = 0.0; $triggerLines = 0;
        $barrierLines = []; $barrierQty = 0.0; $barrierAmount = 0.0;
        foreach ($items as $it) {
            $pid = (int)($it['products_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            if ($qty <= 0 || trim((string)($it['products_name'] ?? '')) === '') continue;
            if ($pid > 0 && in_array($pid, $barrierIds, true)) {
                $barrierLines[] = $it;
                $barrierQty += $qty;
                $barrierAmount += $qty * (float)$it['unit_price'];
                continue;
            }
            if ($pid <= 0 || !isset($triggerSet[$masterCats[$pid] ?? 0])) continue;
            $triggerLines++;
            $basis = (string)($it['unit_basis'] ?? 'each');
            $cov = (float)($it['coverage_sqft'] ?? 0);
            $area = (float)($it['area_sqft'] ?? 0);
            if ($basis === 'carton' && $cov > 0) $flooringSqft += $qty * $cov;
            elseif ($basis === 'sqft') $flooringSqft += $qty;
            elseif ($area > 0) $flooringSqft += $area;
            elseif ($cov > 0) $flooringSqft += $qty * $cov;
        }
        $flooringSqft = round($flooringSqft, 2);
        $applicable = self::barrierEnabled() && $triggerLines > 0;
        $neededQty = ($applicable && $flooringSqft > 0 && $coverage > 0)
            ? (int)ceil($flooringSqft / $coverage - 1e-9) : 0;
        $unitPrice = $product ? round(self::startingPrice(
            (int)$product['products_id']), 2) : 0.0;
        $productActive = $product && (int)($product['products_status'] ?? 0) === 1;
        $addAmount = round($neededQty * $unitPrice, 2);
        // Tax delta of adding (exempt = $0; auto = rate; manual =
        // the rate implied by the stored tax on the taxable base).
        $addTax = 0.0;
        if ($addAmount > 0 && empty($quote['tax_exempt'])) {
            if (self::taxMode() === 'auto' && empty($quote['tax_override'])) {
                $addTax = round($addAmount * self::taxRatePercent() / 100, 2);
            } else {
                $base = self::taxableBase($quote, $items);
                $storedTax = (float)($quote['tax_amount'] ?? 0);
                if ($base > 0 && $storedTax > 0) $addTax = round($addAmount * $storedTax / $base, 2);
            }
        }
        $choice = trim((string)($quote['barrier_choice'] ?? ''));
        if (!in_array($choice, ['added', 'already_have', 'opt_out', 'not_needed'], true)) $choice = '';
        $subfloor = self::normalizeBarrierSubfloor($quote['barrier_subfloor'] ?? '');
        $hasBarrierLine = $barrierLines !== [];
        $satisfied = $hasBarrierLine
            || $choice === 'already_have' || $choice === 'opt_out'
            || ($choice === 'not_needed' && in_array($subfloor, ['wood', 'other'], true));
        $meta = self::barrierMeta($quote);
        $installState = self::barrierInstallState($quote);
        $highStates = array_filter(array_map(static fn($s) => strtoupper(trim($s)),
            explode(',', self::cfg('BARRIER_HIGH_MOISTURE_STATES', ''))));
        return [
            'enabled' => self::barrierEnabled(), 'applicable' => $applicable,
            'label' => self::barrierLabel(), 'product' => $product,
            'product_active' => $productActive, 'coverage' => $coverage,
            'flooring_sqft' => $flooringSqft, 'trigger_lines' => $triggerLines,
            'needed_qty' => $neededQty, 'unit_price' => $unitPrice,
            'add_amount' => $addAmount, 'add_tax' => $addTax,
            'add_total' => round($addAmount + $addTax, 2),
            'weight_lb' => $product ? round($neededQty * max(0.0, (float)($product['products_weight'] ?? 0)), 2) : 0.0,
            'has_barrier_line' => $hasBarrierLine, 'barrier_lines' => $barrierLines,
            'barrier_qty' => $barrierQty, 'barrier_amount' => round($barrierAmount, 2),
            'choice' => $choice, 'subfloor' => $subfloor,
            'install_state' => $installState,
            'high_moisture' => $installState !== '' && in_array($installState, $highStates, true),
            'ack_at' => (string)($quote['barrier_ack_at'] ?? ''),
            'ack_by' => (string)($quote['barrier_ack_by'] ?? ''),
            'ack_text' => (string)($meta['ack_text'] ?? ''),
            'freight_review' => !empty($meta['freight_review']),
            'satisfied' => $satisfied,
            'required' => $applicable && self::barrierRequireChoice() && !$satisfied,
            'can_add' => $applicable && $productActive && $neededQty > 0,
            'meta' => $meta,
        ];
    }
    /** Plain-language barrier status for email/PDF/order history. '' = n/a. */
    public static function barrierText(array $quote, ?array $items = null): string
    {
        $info = self::barrierInfo($quote, $items);
        if (!$info['applicable']) return '';
        $label = $info['label'];
        $subfloorText = $info['subfloor'] !== ''
            ? ' Subfloor: ' . (self::barrierSubfloors()[$info['subfloor']] ?? $info['subfloor']) . '.'
            : '';
        $stateText = $info['install_state'] !== ''
            ? ' Install state: ' . $info['install_state'] . '.' : '';
        if ($info['has_barrier_line']) {
            return $label . ': included on this quote ('
                . self::qty($info['barrier_qty']) . ' x '
                . self::money($info['barrier_qty'] > 0 ? $info['barrier_amount'] / $info['barrier_qty'] : 0)
                . ' = ' . self::money($info['barrier_amount']) . ').'
                . $subfloorText . $stateText
                . ($info['freight_review']
                    ? ' Shipping/freight was priced without it and will be re-rated/confirmed before shipping.'
                    : '');
        }
        if ($info['choice'] === 'already_have') {
            return $label . ': customer already has a vapor barrier — none added.'
                . $subfloorText . $stateText;
        }
        if ($info['choice'] === 'opt_out') {
            return $label . ': customer opted out and acknowledged that click-lock flooring'
                . ' over concrete without a vapor barrier may not be covered by the'
                . ' manufacturer warranty for moisture damage.' . $subfloorText . $stateText;
        }
        if ($info['choice'] === 'not_needed' && $info['satisfied']) {
            return $label . ': not needed — recorded subfloor is not concrete.'
                . $subfloorText . $stateText;
        }
        if ($info['can_add']) {
            return $label . ': choice needed before accepting — add '
                . $info['needed_qty'] . ' roll' . ($info['needed_qty'] === 1 ? '' : 's')
                . ' (' . self::qty($info['coverage']) . ' sq ft/roll, '
                . self::qty($info['flooring_sqft']) . ' sq ft of flooring) for '
                . self::money($info['add_amount'])
                . ($info['add_tax'] > 0 ? ' plus ' . self::money($info['add_tax']) . ' tax' : '')
                . ', or tell us you already have a barrier / opt out with an acknowledgment'
                . ' / record a wood or other non-concrete subfloor on the quote page.';
        }
        return $label . ': choice needed before accepting — please contact the store.';
    }
    /**
     * Record a barrier choice. $choice: add | remove | already_have |
     * opt_out | not_needed | save_context | clear_freight.
     * $actor: customer | admin. Returns [quote|null, error, notice].
     */
    public static function applyBarrierChoice(int $quoteId, string $choice,
        string $subfloor, string $installState, bool $ack,
        string $actor = 'customer', int $adminId = 0): array
    {
        global $db;
        $quote = self::getQuote($quoteId);
        if (!$quote) return [null, 'Quote not found.', ''];
        if (!self::hasBarrierSchema()) return [null, 'Vapor barrier choices are not available yet. Please contact us.', ''];
        $status = (string)$quote['status'];
        if (in_array($status, ['converted', 'declined', 'cancelled', 'expired'], true)) {
            return [null, 'This quote is ' . self::statusLabel($status) . ' and its vapor barrier choice can no longer be changed online. Please contact us.', ''];
        }
        if ($actor === 'customer' && !in_array($status, ['sent', 'viewed', 'accepted'], true)) {
            return [null, 'This quote is not ready yet. We will email you when it is priced.', ''];
        }
        $items = self::items($quoteId);
        $info = self::barrierInfo($quote, $items);
        if (!$info['applicable']) {
            return [null, 'No vapor barrier choice applies to the items on this quote.', ''];
        }
        $subfloor = self::normalizeBarrierSubfloor($subfloor);
        if ($subfloor === '') $subfloor = $info['subfloor'];
        $installState = self::normalizeBarrierState($installState);
        if ($installState === '') $installState = $info['install_state'];
        $meta = $info['meta'];
        $label = $info['label'];
        $byText = $actor === 'admin' ? 'Staff recorded on behalf of the customer' : 'Customer';
        $oldTaxableBarrier = 0.0;
        foreach ($info['barrier_lines'] as $bl) {
            if (self::itemTaxable($bl)) $oldTaxableBarrier += (float)$bl['qty'] * (float)$bl['unit_price'];
        }
        $newChoice = $info['choice'];
        $ackText = (string)($meta['ack_text'] ?? '');
        $ackAtSql = !empty($quote['barrier_ack_at']) && $quote['barrier_ack_at'] !== '0000-00-00 00:00:00'
            ? "'" . zen_db_input((string)$quote['barrier_ack_at']) . "'" : 'NULL';
        $ackBy = (string)($quote['barrier_ack_by'] ?? '');
        $history = ''; $notice = '';
        $deleteBarrierLines = static function () use ($db, $quoteId, $info): void {
            foreach ($info['barrier_lines'] as $bl) {
                $db->Execute("DELETE FROM " . self::itemsTable()
                    . " WHERE quote_id = " . $quoteId . " AND item_id = " . (int)$bl['item_id']);
            }
        };
        if ($choice === 'save_context') {
            if ($subfloor === '' && $installState === '') {
                return [null, 'Choose the install subfloor and/or state first.', ''];
            }
            $history = $byText . ' recorded install subfloor/state for the vapor barrier choice: '
                . ($subfloor !== '' ? (self::barrierSubfloors()[$subfloor] ?? $subfloor) : 'subfloor not set')
                . ($installState !== '' ? ', ' . $installState : '') . '.';
            $notice = 'Install subfloor/state saved.';
        } elseif ($choice === 'clear_freight') {
            if ($actor !== 'admin') return [null, 'Only staff can clear the freight flag.', ''];
            $meta['freight_review'] = false;
            $history = 'Staff re-rated/confirmed shipping after the vapor barrier change and cleared the freight flag.';
            $notice = 'Freight flag cleared.';
        } elseif ($choice === 'add') {
            if (!$info['can_add']) {
                return [null, 'We could not work out the ' . $label . ' quantity for this quote. Please contact us and we will add it for you.', ''];
            }
            if ($info['has_barrier_line']
                && (int)($info['barrier_lines'][0]['products_id'] ?? 0) !== (int)$info['product']['products_id']) {
                return [null, 'A vapor barrier is already on this quote. Contact us if you want a different one.', ''];
            }
            $p = $info['product'];
            $note = $label . ' added for ' . self::qty($info['flooring_sqft'])
                . ' sq ft of flooring (' . self::qty($info['coverage']) . ' sq ft/roll).';
            if ($info['has_barrier_line']) {
                $bl = $info['barrier_lines'][0];
                $db->Execute("UPDATE " . self::itemsTable() . " SET products_model = '"
                    . zen_db_input((string)$p['products_model']) . "', products_name = '"
                    . zen_db_input((string)$p['products_name']) . "', qty = " . (int)$info['needed_qty']
                    . ", unit_price = " . $info['unit_price']
                    . ", coverage_sqft = " . $info['coverage']
                    . ", unit_basis = 'each', note = '" . zen_db_input($note) . "'"
                    . (self::hasTaxItemColumn() ? ", taxable = 1" : '')
                    . " WHERE quote_id = " . $quoteId . " AND item_id = " . (int)$bl['item_id']);
            } else {
                self::insertItem($quoteId, [
                    'products_id' => (int)$p['products_id'], 'name' => (string)$p['products_name'],
                    'model' => (string)$p['products_model'], 'qty' => (int)$info['needed_qty'],
                    'unit_price' => $info['unit_price'], 'coverage_sqft' => $info['coverage'],
                    'unit_basis' => 'each', 'taxable' => 1, 'note' => $note,
                ]);
            }
            $newChoice = 'added'; $ackText = ''; $ackAtSql = 'NOW()'; $ackBy = $actor;
            $history = $byText . ' added ' . $label . ': ' . $info['needed_qty'] . ' roll'
                . ($info['needed_qty'] === 1 ? '' : 's') . ' x ' . self::money($info['unit_price'])
                . ' = ' . self::money($info['add_amount']) . ' for '
                . self::qty($info['flooring_sqft']) . ' sq ft of flooring'
                . ($subfloor !== '' ? ' (subfloor: ' . (self::barrierSubfloors()[$subfloor] ?? $subfloor) . ')' : '')
                . ($installState !== '' ? ' (install state: ' . $installState . ')' : '') . '.';
            $notice = $label . ' added: ' . $info['needed_qty'] . ' roll'
                . ($info['needed_qty'] === 1 ? '' : 's') . ' — totals below are updated.';
        } elseif ($choice === 'remove') {
            if (!$info['has_barrier_line']) return [null, 'No vapor barrier line is on this quote to remove.', ''];
            $deleteBarrierLines();
            $newChoice = ''; $ackText = ''; $ackAtSql = 'NULL'; $ackBy = '';
            $history = $byText . ' removed the ' . $label . ' line from the quote.';
            $notice = $label . ' removed — totals below are updated. A vapor barrier choice is still needed before accepting.';
        } elseif (in_array($choice, ['already_have', 'opt_out', 'not_needed'], true)) {
            if ($subfloor === '') {
                return [null, 'Please tell us the install subfloor (concrete, wood, other, or not sure) first.', ''];
            }
            if ($choice === 'not_needed' && !in_array($subfloor, ['wood', 'other'], true)) {
                return [null, '“Not needed” is only for a wood or other non-concrete subfloor. Over concrete, please add the ' . $label . ', tell us you already have a barrier, or opt out with the acknowledgment.', ''];
            }
            if ($choice !== 'not_needed' && in_array($subfloor, ['wood'], true)) {
                return [null, 'Over a wood subfloor no vapor barrier acknowledgment is needed — choose “Not needed — wood/other subfloor” instead.', ''];
            }
            if ($choice !== 'not_needed' && !$ack) {
                return [null, 'Please tick the acknowledgment box so we can record your vapor barrier choice.', ''];
            }
            if ($info['has_barrier_line']) $deleteBarrierLines();
            $newChoice = $choice; $ackAtSql = 'NOW()'; $ackBy = $actor;
            if ($choice === 'already_have') {
                $ackText = 'I already have a vapor barrier for this flooring.';
                $history = $byText . ' recorded: customer already has a vapor barrier (subfloor: '
                    . (self::barrierSubfloors()[$subfloor] ?? $subfloor)
                    . ($installState !== '' ? ', install state: ' . $installState : '') . '). No barrier added.';
                $notice = 'Recorded: you already have a vapor barrier. Nothing was added to the quote.';
            } elseif ($choice === 'opt_out') {
                $ackText = 'I understand click-lock flooring over concrete generally needs a 6-mil vapor barrier under the flooring (manufacturer/warranty instruction), and I choose not to add one. I accept that moisture damage without a barrier may not be covered by the manufacturer warranty.';
                $history = $byText . ' opted out of ' . $label . ' with acknowledgment (subfloor: '
                    . (self::barrierSubfloors()[$subfloor] ?? $subfloor)
                    . ($installState !== '' ? ', install state: ' . $installState : '')
                    . '): ' . $ackText;
                $notice = 'Recorded: you opted out of the ' . $label . ' with the acknowledgment above.';
            } else {
                $ackText = 'Install subfloor is not concrete, so no vapor barrier is needed.';
                $history = $byText . ' recorded subfloor '
                    . (self::barrierSubfloors()[$subfloor] ?? $subfloor)
                    . ($installState !== '' ? ' (' . $installState . ')' : '')
                    . ' — vapor barrier not needed, no acknowledgment required.';
                $notice = 'Recorded: ' . (self::barrierSubfloors()[$subfloor] ?? $subfloor)
                    . ' subfloor — no vapor barrier needed.';
            }
        } else {
            return [null, 'Please choose a vapor barrier option.', ''];
        }
        // Freight: a barrier change after pricing changes shipment
        // weight. Never silently keep the old freight as final —
        // flag it for staff re-rate/confirmation (the line itself
        // carries catalog weight, so the rating panel includes it).
        $freightFlag = !empty($meta['freight_review']);
        if (in_array($choice, ['add', 'remove', 'already_have', 'opt_out', 'not_needed'], true)
            && $info['has_barrier_line'] !== ($choice === 'add')
            && in_array((string)($quote['fulfillment'] ?? ''), ['ship_parcel', 'ship_freight', 'local_delivery', 'job_site'], true)
            && (in_array($status, ['sent', 'viewed', 'accepted'], true)
                || (float)($quote['shipping_amount'] ?? 0) > 0)) {
            $freightFlag = true;
            $history .= ' Shipping/freight was priced without this change (barrier weight about '
                . self::qty($info['weight_lb']) . ' lb) — flagged for staff to re-rate/confirm before shipping.';
            if ($actor === 'customer') {
                $notice .= ' Shipping/freight on this quote was priced without it, so we will confirm/re-rate freight before shipping and contact you if it changes.';
            }
        }
        if ($choice === 'clear_freight') $freightFlag = false;
        $meta['freight_review'] = $freightFlag;
        $meta['flooring_sqft'] = $info['flooring_sqft'];
        $meta['needed_qty'] = $info['needed_qty'];
        $meta['coverage_sqft'] = $info['coverage'];
        $meta['unit_price'] = $info['unit_price'];
        $meta['weight_lb'] = $info['weight_lb'];
        if ($info['product']) {
            $meta['products_id'] = (int)$info['product']['products_id'];
            $meta['products_model'] = (string)$info['product']['products_model'];
        }
        $meta['ack_text'] = $ackText;
        $meta['recorded_by'] = $actor;
        // Tax delta from the barrier line change only, so a sent
        // quote's other tax is never silently recalculated.
        $freshItems = self::items($quoteId);
        $freshInfo = self::barrierInfo($quote, $freshItems);
        $newTaxableBarrier = 0.0;
        foreach ($freshInfo['barrier_lines'] as $bl) {
            if (self::itemTaxable($bl)) $newTaxableBarrier += (float)$bl['qty'] * (float)$bl['unit_price'];
        }
        $taxSql = '';
        if (!empty($quote['tax_exempt'])) {
            $taxSql = ", tax_amount = 0";
        } elseif (abs($newTaxableBarrier - $oldTaxableBarrier) > 0.004) {
            $rate = 0.0;
            if (self::taxMode() === 'auto' && empty($quote['tax_override'])) {
                $rate = self::taxRatePercent();
            } else {
                $base = self::taxableBase($quote, $items);
                if ($base > 0 && (float)($quote['tax_amount'] ?? 0) > 0) {
                    $rate = (float)$quote['tax_amount'] / $base * 100;
                }
            }
            $newTax = max(0.0, round((float)($quote['tax_amount'] ?? 0)
                + ($newTaxableBarrier - $oldTaxableBarrier) * $rate / 100, 2));
            $taxSql = ", tax_amount = " . $newTax;
        }
        $db->Execute("UPDATE " . self::quotesTable() . " SET barrier_choice = '"
            . zen_db_input($newChoice) . "', barrier_subfloor = '" . zen_db_input($subfloor)
            . "', barrier_install_state = '" . zen_db_input($installState)
            . "', barrier_ack_at = " . $ackAtSql . ", barrier_ack_by = '" . zen_db_input($ackBy)
            . "', barrier_meta = '" . zen_db_input((string)json_encode($meta)) . "'"
            . $taxSql . ", last_modified = NOW() WHERE quote_id = " . $quoteId);
        self::refreshTotals($quoteId);
        if ($history !== '') self::addHistory($quoteId, $status, $history, $adminId, false);
        $fresh = self::getQuote($quoteId);
        if ($actor === 'customer' && $choice !== 'save_context') {
            self::emailAdmin($fresh, 'barrier', $history);
        }
        return [$fresh, '', $notice];
    }
    /**
     * After staff edit quote lines by hand: keep the recorded choice
     * honest (a manually removed barrier re-opens the choice; a
     * manually added one supersedes an earlier acknowledgment).
     */
    public static function barrierReconcileAfterLineEdit(int $quoteId, int $adminId = 0): void
    {
        global $db;
        if (!self::hasBarrierSchema()) return;
        $quote = self::getQuote($quoteId);
        if (!$quote) return;
        $info = self::barrierInfo($quote);
        if (!$info['applicable']) return;
        if ($info['choice'] === 'added' && !$info['has_barrier_line']) {
            $db->Execute("UPDATE " . self::quotesTable()
                . " SET barrier_choice = '', barrier_ack_at = NULL, barrier_ack_by = ''"
                . " WHERE quote_id = " . $quoteId);
            self::addHistory($quoteId, (string)$quote['status'],
                'Vapor barrier line was removed while editing items — customer choice is open again.', $adminId);
        } elseif ($info['has_barrier_line']
            && in_array($info['choice'], ['already_have', 'opt_out', 'not_needed'], true)) {
            $db->Execute("UPDATE " . self::quotesTable()
                . " SET barrier_choice = 'added' WHERE quote_id = " . $quoteId);
            self::addHistory($quoteId, (string)$quote['status'],
                'Vapor barrier line added while editing items — earlier acknowledgment superseded.', $adminId);
        }
    }

    /**
     * Payment terms from the customer's installation answer.
     * Materials only = paid in full up front (when the toggle is on);
     * installation included = deposit percent, balance on completion.
     * Not sure / no answer = the quote's stored deposit percent, which
     * staff can select per quote. A staff override always wins, and
     * accepted/converted quotes keep the terms they were accepted on.
     * Sent version snapshots are never rewritten by this.
     */
    public static function paymentTerms(array $quote): array
    {
        $answers = self::questionnaireAnswers($quote);
        $install = (string)($answers['install_choice'] ?? '');
        $stored = max(0.0, min(100.0, (float)($quote['deposit_percent'] ?? 0)));
        $override = !empty($quote['deposit_override']);
        $frozen = in_array((string)($quote['status'] ?? ''), ['accepted', 'converted'], true);
        $mode = 'default';
        $pct = $stored;
        if ($override || $frozen) {
            $mode = $override ? 'override' : 'accepted';
        } elseif ($install === 'materials_only'
            && self::cfg('MATERIALS_ONLY_FULL_PAY', 'true') === 'true') {
            $mode = 'materials_full';
            $pct = 100.0;
        } elseif ($install === 'install') {
            $mode = 'install_deposit';
            $pct = max(0.0, min(100.0, (float)self::cfg('INSTALL_DEPOSIT_PERCENT', '50')));
            if ($pct <= 0) $pct = $stored > 0 ? $stored : 50.0;
        } elseif ($install === 'not_sure') {
            $mode = 'not_sure';
        }
        if ($pct <= 0) $pct = 100.0; // legacy 0 = full amount due
        if ($pct >= 100.0) {
            $label = 'Due now (paid in full)';
            $balanceLabel = '';
        } elseif ($mode === 'install_deposit') {
            $label = 'Deposit due now (' . self::qty($pct) . '%)';
            $balanceLabel = 'Balance on completion';
        } else {
            $label = 'Deposit due now (' . self::qty($pct) . '%)';
            $balanceLabel = 'Balance after deposit';
        }
        return ['percent' => $pct, 'mode' => $mode, 'install_choice' => $install,
            'override' => $override, 'label' => $label, 'balance_label' => $balanceLabel];
    }


    /** Payment choices offered on the quote page: key => label. */
    public static function paymentMethods(): array
    {
        $raw = trim(self::cfg('PAYMENT_METHODS', ''));
        $methods = [];
        if ($raw !== '') {
            foreach (explode(',', $raw) as $pair) {
                $parts = explode('|', trim($pair), 2);
                $key = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($parts[0])));
                if ($key !== '') $methods[$key] = trim($parts[1] ?? '') !== '' ? trim($parts[1]) : ucwords(str_replace('_', ' ', $key));
            }
        }
        if ($methods === []) {
            $methods = ['credit_card' => 'Credit card', 'paypal' => 'PayPal',
                'cash' => 'Cash (at store)', 'check' => 'Check', 'zelle' => 'Zelle',
                'debit_card' => 'Debit card', 'house_credit' => 'House Credit (approved accounts only)'];
        }
        return $methods;
    }
    public static function normalizePaymentMethod($method): string
    {
        $method = preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string)$method)));
        return isset(self::paymentMethods()[$method]) ? $method : '';
    }
    public static function paymentLabel(string $method): string
    {
        return self::paymentMethods()[$method] ?? ucwords(str_replace('_', ' ', $method));
    }
    /** Service-fee percent for fee payment methods. 0 = no fee shown. */
    public static function paymentFeePercent(): float
    {
        return max(0.0, min(100.0, (float)self::cfg('PAYMENT_FEE_PERCENT', '0')));
    }
    /** Does this payment choice carry the service fee? */
    public static function paymentFeeApplies(string $method): bool
    {
        if ($method === '') return false;
        $raw = trim(self::cfg('PAYMENT_FEE_METHODS', 'credit_card,paypal'));
        $keys = array_filter(array_map(static fn($k) => preg_replace('/[^a-z0-9_]/', '', strtolower(trim($k))), explode(',', $raw)));
        return in_array($method, $keys, true);
    }
    /** Labels of the fee / no-fee choices, for disclosure wording. */
    public static function paymentFeeMethodLabels(): array
    {
        $fee = []; $free = [];
        foreach (self::paymentMethods() as $key => $label) {
            if (self::paymentFeeApplies($key)) $fee[] = $label; else $free[] = $label;
        }
        return [$fee, $free];
    }
    /** Store the customer's/staff payment choice on the quote. */
    public static function setPaymentMethod(int $quoteId, string $method): string
    {
        global $db;
        $method = self::normalizePaymentMethod($method);
        $r = $db->Execute("SHOW COLUMNS FROM " . self::quotesTable() . " LIKE 'payment_method'");
        if (!$r->EOF) {
            $db->Execute("UPDATE " . self::quotesTable() . " SET payment_method = '"
                . zen_db_input($method) . "', last_modified = NOW() WHERE quote_id = " . $quoteId);
        }
        return $method;
    }


    // -----------------------------------------------------------------
    // Quote tax (v1.2.12): auto / manual mode + per-quote exempt.
    // Auto tax = rate % x taxable base. The base is the taxable
    // lines subtotal minus the discount, plus shipping only when
    // the shop turns Tax On Shipping on (match it to checkout: if
    // checkout shipping has no tax class, shipping is not taxed).
    // Labor / installation lines are excluded by unticking their
    // Taxable box in admin; a new line named like labor starts
    // unticked. Exempt quotes always tax $0.00 until untoggled.
    // A manual override (staff typed in the Tax box) sticks until
    // staff presses Recalculate. Sent/accepted/converted quotes
    // are never auto-recalculated behind staff's back: auto only
    // prefills new/draft quotes (and a Revise & resend).
    // -----------------------------------------------------------------
    public static function taxMode(): string
    {
        return self::cfg('TAX_MODE', 'manual') === 'auto' ? 'auto' : 'manual';
    }
    public static function taxRatePercent(): float
    {
        return max(0.0, min(100.0, (float)self::cfg('TAX_RATE_PERCENT', '0')));
    }
    public static function taxOnShipping(): bool
    {
        return self::cfg('TAX_ON_SHIPPING', 'false') === 'true';
    }
    /** True once the v1.2.12 tax columns exist (pre-upgrade guard). */
    public static function hasTaxSchema(): bool
    {
        static $has = null;
        if ($has === null) {
            global $db;
            $r = $db->Execute("SHOW COLUMNS FROM " . self::quotesTable()
                . " LIKE 'tax_exempt'");
            $has = !$r->EOF;
        }
        return $has;
    }
    /** True once the v1.2.12 items taxable column exists. */
    public static function hasTaxItemColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            global $db;
            $r = $db->Execute("SHOW COLUMNS FROM " . self::itemsTable()
                . " LIKE 'taxable'");
            $has = !$r->EOF;
        }
        return $has;
    }
    /**
     * Does this line name read as labor / installation work rather
     * than materials? "Installation labor", "Labor", "Install
     * flooring" yes; "Installation kit" / "Install supplies" no
     * (those are materials). Only a starting point: the per-line
     * Taxable tick in admin is what is stored and used.
     */
    public static function isLaborLineName(string $name): bool
    {
        // Starting guess for the Taxable tick only (staff can always
        // re-tick): "Labor Law Poster" is a taxable product, not
        // labor. Only wording that names the work counts.
        $n = strtolower(trim($name));
        if ($n === '') return false;
        if (preg_match('/\b(kit|kits|poster|adhesive|mortar|supplies|supply|materials?|products?)\b/', $n)) {
            return false;
        }
        if (preg_match('/^(labor|labour)\b/', $n)) return true;
        if (preg_match('/\b(labor|labour)\s+(fee|charge|service)\b/', $n)) return true;
        return (bool)preg_match('/^(installation|installing|install)\s*($|[-:(]|of\b)/', $n);
    }
    /** Is this quote line in the taxable base? */
    public static function itemTaxable(array $item): bool
    {
        if (array_key_exists('taxable', $item) && $item['taxable'] !== null
            && $item['taxable'] !== '') {
            return !empty($item['taxable']);
        }
        return !self::isLaborLineName((string)($item['products_name']
            ?? $item['name'] ?? ''));
    }
    /** Taxable base: taxable lines - discount (+ shipping if set). */
    public static function taxableBase(array $quote, array $items): float
    {
        $base = 0.0;
        foreach ($items as $it) {
            if (self::itemTaxable($it)) {
                $base += (float)$it['qty'] * (float)$it['unit_price'];
            }
        }
        $base -= (float)($quote['discount_amount'] ?? 0);
        if (self::taxOnShipping()) {
            $base += (float)($quote['shipping_amount'] ?? 0);
        }
        return round(max(0.0, $base), 2);
    }
    /** What auto tax would be for these lines right now. */
    public static function autoTax(array $quote, array $items): float
    {
        return round(self::taxableBase($quote, $items)
            * self::taxRatePercent() / 100, 2);
    }
    /** Statuses whose tax auto-prefills / recalculates on save. */
    public static function taxEditableStatus(string $status): bool
    {
        return in_array($status, ['new', 'draft'], true);
    }
    /**
     * Resolve the tax to store on a save. Exempt always wins ($0).
     * Auto mode recalculates only when $allowAuto (new/draft, or a
     * revise) and staff have not overridden by typing a tax.
     * Otherwise the posted/stored amount is kept exactly, so sent
     * and accepted quotes never change behind staff's back.
     * Returns [tax_amount, tax_exempt, tax_override].
     */
    public static function resolveTax(array $quote, array $items,
        float $postedTax, bool $exempt, bool $override, bool $allowAuto): array
    {
        if ($exempt) return [0.0, 1, 0];
        if ($allowAuto && !$override && self::taxMode() === 'auto') {
            return [self::autoTax($quote, $items), 0, 0];
        }
        return [round(max(0.0, $postedTax), 2), 0, $override ? 1 : 0];
    }
    /** Customer-facing tax label, e.g. Tax (7%) / Tax (exempt). */
    public static function taxLabel(array $totals): string
    {
        if (!empty($totals['tax_exempt'])) return 'Tax (exempt)';
        if (($totals['tax_mode'] ?? '') === 'auto'
            && empty($totals['tax_override'])
            && (float)($totals['tax_rate'] ?? 0) > 0) {
            return 'Tax (' . self::qty((float)$totals['tax_rate']) . '%)';
        }
        return 'Tax';
    }

    public static function totals(array $quote, array $items): array
    {
        $subtotal = 0.0;
        foreach ($items as $it) $subtotal += (float)$it['qty'] * (float)$it['unit_price'];
        $subtotal = round($subtotal, 2);
        $shipping = round((float)($quote['shipping_amount'] ?? 0), 2);
        $taxExempt = !empty($quote['tax_exempt']);
        $tax = $taxExempt ? 0.0
            : round(max(0.0, (float)($quote['tax_amount'] ?? 0)), 2);
        $discount = round((float)($quote['discount_amount'] ?? 0), 2);
        $total = max(0.0, round($subtotal + $shipping + $tax - $discount, 2));
        $terms = self::paymentTerms($quote);
        $depositPct = $terms['percent'];
        $due = round($total * $depositPct / 100, 2);
        // Payment-method service fee (e.g. card/PayPal). Basis matches
        // checkout's payment-module fee: subtotal + shipping - discount,
        // tax excluded. On a deposit quote only the deposit share of
        // that basis is charged now; the balance share is charged when
        // the balance is paid by a fee method.
        $feePct = self::paymentFeePercent();
        $feeBasisFull = max(0.0, round($subtotal + $shipping - $discount, 2));
        $feeBasisDue = round($feeBasisFull * $depositPct / 100, 2);
        $feeFull = round($feeBasisFull * $feePct / 100, 2);
        $feeDue = round($feeBasisDue * $feePct / 100, 2);
        $payMethod = self::normalizePaymentMethod($quote['payment_method'] ?? '');
        $feeApplies = $feePct > 0 && self::paymentFeeApplies($payMethod);
        return ['subtotal' => $subtotal, 'shipping' => $shipping, 'tax' => $tax,
            'tax_exempt' => $taxExempt,
            'tax_override' => !empty($quote['tax_override']),
            'tax_mode' => self::taxMode(), 'tax_rate' => self::taxRatePercent(),
            'tax_on_shipping' => self::taxOnShipping(),
            'taxable_base' => self::taxableBase($quote, $items),
            'auto_tax' => self::autoTax($quote, $items),
            'discount' => $discount, 'total' => $total, 'deposit_percent' => $depositPct,
            'due_now' => $due, 'balance' => round($total - $due, 2),
            'terms_mode' => $terms['mode'], 'terms_label' => $terms['label'],
            'balance_label' => $terms['balance_label'],
            'install_choice' => $terms['install_choice'],
            'deposit_override' => $terms['override'],
            'payment_method' => $payMethod,
            'payment_label' => $payMethod !== '' ? self::paymentLabel($payMethod) : '',
            'fee_percent' => $feePct, 'fee_basis_full' => $feeBasisFull,
            'fee_basis_due' => $feeBasisDue, 'fee_full' => $feeFull,
            'fee_due' => $feeDue, 'fee_applies' => $feeApplies,
            'total_with_fee' => round($total + $feeFull, 2),
            'due_now_with_fee' => round($due + $feeDue, 2),
            'due_now_payable' => round($due + ($feeApplies ? $feeDue : 0), 2)];
    }
    public static function refreshTotals(int $quoteId): array
    {
        global $db;
        $quote = self::getQuote($quoteId);
        if (!$quote) return [];
        $t = self::totals($quote, self::items($quoteId));
        $db->Execute("UPDATE " . self::quotesTable() . " SET subtotal = " . $t['subtotal']
            . ", tax_amount = " . $t['tax']
            . ", total = " . $t['total'] . ", due_now = " . $t['due_now']
            . ", last_modified = NOW() WHERE quote_id = " . $quoteId);
        return $t;
    }
    public static function isExpired(array $quote): bool
    {
        if (in_array($quote['status'], ['converted', 'declined', 'cancelled'], true)) return false;
        $exp = trim((string)($quote['expiry_date'] ?? ''));
        if ($exp === '' || $exp === '0000-00-00') return false;
        return strtotime($exp . ' 23:59:59') < time();
    }
    /** Mark sent/viewed quotes past expiry as expired. Returns count. */
    public static function expireSweep(): int
    {
        global $db;
        $r = self::q("SELECT quote_id FROM " . self::quotesTable()
            . " WHERE status IN ('sent','viewed') AND expiry_date IS NOT NULL"
            . " AND expiry_date <> '0000-00-00' AND expiry_date < CURDATE()");
        $n = 0;
        while (!$r->EOF) {
            $id = (int)$r->fields['quote_id'];
            $db->Execute("UPDATE " . self::quotesTable() . " SET status = 'expired', last_modified = NOW() WHERE quote_id = " . $id);
            self::addHistory($id, 'expired', 'Quote expired.', 0);
            $n++;
            $r->MoveNext();
        }
        return $n;
    }

    /**
     * Create a quote request. $data: name,email,phone,company,needed_by,
     * fulfillment,notes,customers_id. $lines: each [products_id,qty,name,
     * model,unit_price,attributes]. Returns [quote|null, error].
     */
    public static function createRequest(array $data, array $lines, bool $fromAdmin = false): array
    {
        global $db;
        if (!self::enabled() && !$fromAdmin) return [null, 'Quote requests are not available online right now. Please contact us.'];
        $name = substr(trim((string)($data['name'] ?? '')), 0, 128);
        $email = substr(trim((string)($data['email'] ?? '')), 0, 255);
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || preg_match('/[<>"\s\\\\]/', $email)
            || (function_exists('zen_validate_email') && !zen_validate_email($email))) {
            return [null, 'Please enter your name and a valid email address.'];
        }
        if (!$fromAdmin && self::requireFullName() && !self::isFullName($name)) {
            return [null, 'Please enter your full name (first and last name).'];
        }
        if (!$fromAdmin && self::requireDeliveryAddress()) {
            $addressData = is_array($data['delivery_address'] ?? null)
                ? $data['delivery_address']
                : (is_array($data['questionnaire'] ?? null) ? $data['questionnaire'] : []);
            $addressError = self::deliveryAddressError($addressData);
            if ($addressError !== '') return [null, $addressError];
        }
        if (!$fromAdmin && self::cfg('REQUIRE_PHONE', 'false') === 'true' && trim((string)($data['phone'] ?? '')) === '') {
            return [null, 'Please enter a phone number so we can reach you about this quote.'];
        }
        if (!$fromAdmin && self::requestRateLimited($email)) {
            return [null, 'You have sent several quote requests already. Please call or email us and we will help right away.'];
        }
        $clean = [];
        foreach ($lines as $line) {
            $qty = (float)($line['qty'] ?? 0);
            $pid = (int)($line['products_id'] ?? 0);
            $pname = substr(trim((string)($line['name'] ?? '')), 0, 255);
            $model = substr(trim((string)($line['model'] ?? '')), 0, 64);
            $price = max(0.0, (float)($line['unit_price'] ?? 0));
            $areaSqft = max(0.0, (float)($line['area_sqft'] ?? 0));
            $coverage = max(0.0, (float)($line['coverage_sqft'] ?? 0));
            $waste = isset($line['waste_percent']) && $line['waste_percent'] !== ''
                ? max(0.0, min(50.0, (float)$line['waste_percent'])) : self::areaWastePercent();
            $unitBasis = ($fromAdmin && in_array(($line['unit_basis'] ?? 'each'),
                ['each', 'carton', 'sqft'], true)) ? ($line['unit_basis'] ?? 'each') : 'each';
            if ($pid > 0) {
                $p = self::productRow($pid);
                if (!$p) continue;
                if ($pname === '') $pname = (string)$p['products_name'];
                if ($model === '') $model = (string)$p['products_model'];
                // Starting price includes sale/special/group price
                // and the chosen options, so staff are not quoted
                // the bare base price for a size/color they were
                // never shown. Staff still confirm every price.
                $catalogPrice = self::startingPrice($pid,
                    $line['attributes'] ?? '');
                $info = self::areaInfo($p);
                // A popup form without the room-size question (built
                // in the form builder for non-flooring shops) quotes
                // qty 1 and staff confirms — no area is demanded.
                if ($info['is_area'] && !$fromAdmin && empty($line['skip_area_conversion'])) {
                    // Area flooring: the customer gives square feet, never
                    // a bare qty of 1. Server converts to whole cartons.
                    if ($areaSqft <= 0) {
                        return [null, 'Please enter how many square feet you need to cover for: ' . $pname];
                    }
                    $coverage = (float)$info['coverage'];
                    if ($coverage > 0 && (int)$info['mode'] === 2) {
                        $qty = self::cartonsForArea($areaSqft, $coverage, $waste);
                        $unitBasis = 'carton';
                        $price = self::cfg('AREA_PRICE_BASIS', 'per_sqft') === 'per_carton'
                            ? $catalogPrice : round($catalogPrice * $coverage, 2);
                    } elseif ((int)$info['mode'] === 2) {
                        // Coverage unknown: keep the area, staff confirms
                        // cartons and price. Qty 1 is a placeholder only.
                        $qty = 1; $unitBasis = 'carton'; $price = 0.0;
                    } else {
                        // Carpet/sheet: priced by area; qty is sq ft incl. waste.
                        $qty = round($areaSqft * (1 + $waste / 100), 2);
                        $unitBasis = 'sqft'; $price = $catalogPrice;
                    }
                } elseif ($info['is_area'] && $fromAdmin && $areaSqft <= 0
                    && $unitBasis !== 'each') {
                    // Staff picked the product in admin autocomplete
                    // (carton / sq ft basis + coverage already filled)
                    // without typing an area: qty is cartons / sq ft
                    // as entered, price is the filled unit price.
                    $coverage = $coverage > 0 ? $coverage : (float)$info['coverage'];
                } elseif ($info['is_area'] && $fromAdmin && $areaSqft > 0) {
                    $coverage = $coverage > 0 ? $coverage : (float)$info['coverage'];
                    if ($coverage > 0 && (int)$info['mode'] === 2) {
                        if ($qty <= 0) $qty = self::cartonsForArea($areaSqft, $coverage, $waste);
                        $unitBasis = 'carton';
                        if (!isset($line['unit_price']) || $line['unit_price'] === null || $line['unit_price'] === '') {
                            $price = self::cfg('AREA_PRICE_BASIS', 'per_sqft') === 'per_carton'
                                ? $catalogPrice : round($catalogPrice * $coverage, 2);
                        }
                    }
                }
                if ($unitBasis === 'each'
                    && (!isset($line['unit_price']) || $line['unit_price'] === null)) $price = $catalogPrice;
            }
            if ($qty <= 0 || $pname === '') continue;
            $clean[] = ['products_id' => $pid, 'name' => $pname, 'model' => $model,
                'taxable' => array_key_exists('taxable', $line)
                    ? (!empty($line['taxable']) ? 1 : 0)
                    : (self::isLaborLineName($pname) ? 0 : 1),
                'qty' => $qty, 'unit_price' => round($price, 2),
                'area_sqft' => round($areaSqft, 2), 'coverage_sqft' => round($coverage, 2),
                'waste_percent' => round($waste, 2), 'unit_basis' => $unitBasis,
                'attributes' => substr(self::encodeAttributes(
                    $line['attributes'] ?? ''), 0, 4000),
                'is_service' => array_key_exists('is_service', $line)
                    && $line['is_service'] !== null && $line['is_service'] !== ''
                    ? (!empty($line['is_service']) ? 1 : 0) : null,
                'note' => substr(trim((string)($line['note'] ?? '')), 0, 255)];
        }
        if ($clean === []) return [null, 'Please add at least one item to quote.'];
        $expiryDays = max(0, (int)self::cfg('DEFAULT_EXPIRY_DAYS', '14'));
        $expiry = $expiryDays > 0 ? date('Y-m-d', time() + $expiryDays * 86400) : null;
        $deposit = max(0.0, min(100.0, (float)self::cfg('DEFAULT_DEPOSIT_PERCENT', '0')));
        $token = bin2hex(random_bytes(16));
        $status = $fromAdmin ? 'draft' : 'new';
        $fulfillment = self::normalizeFulfillment($data['fulfillment'] ?? 'either');
        $neededBy = trim((string)($data['needed_by'] ?? ''));
        $neededSql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $neededBy) ? "'" . $neededBy . "'" : 'NULL';
        $questionnaireData = is_array($data['questionnaire'] ?? null) ? $data['questionnaire'] : [];
        if (is_array($data['delivery_address'] ?? null)) {
            $address = self::deliveryAddressFromAnswers($data['delivery_address']);
            if ($address['street'] !== '' || $address['city'] !== ''
                || $address['state'] !== '' || $address['zip'] !== '') {
                $questionnaireData['delivery_street'] = $address['street'];
                $questionnaireData['delivery_address'] = $address['street'];
                $questionnaireData['town'] = $address['city'];
                $questionnaireData['state'] = $address['state'];
                $questionnaireData['delivery_state'] = $address['state'];
                $questionnaireData['zip'] = $address['zip'];
                if (trim((string)($data['delivery_address']['country'] ?? '')) !== '') {
                    $questionnaireData['country'] = substr(trim(
                        (string)$data['delivery_address']['country']), 0, 64);
                }
            }
        }
        if ($fromAdmin && !isset($questionnaireData['source'])) $questionnaireData['source'] = 'admin';
        $questionnaire = $questionnaireData !== []
            ? (string)json_encode($questionnaireData) : '';
        $photoPath = substr(trim((string)($data['photo_path'] ?? '')), 0, 255);
        $photoName = substr(trim((string)($data['photo_name'] ?? '')), 0, 255);
        $extraCols = self::hasQuestionnaireColumns() ? ", questionnaire, photo_path, photo_name" : '';
        $extraVals = self::hasQuestionnaireColumns()
            ? ",'" . zen_db_input($questionnaire) . "','" . zen_db_input($photoPath) . "','" . zen_db_input($photoName) . "'"
            : '';
        $db->Execute("INSERT INTO " . self::quotesTable()
            . " (quote_number, access_token, customers_id, customer_name, customer_email, customer_phone,"
            . " customer_company, status, fulfillment, needed_by, customer_notes, deposit_percent, expiry_date,"
            . " date_added, last_modified" . $extraCols . ") VALUES ('PENDING','" . zen_db_input($token) . "',"
            . (int)($data['customers_id'] ?? 0) . ",'" . zen_db_input($name) . "','" . zen_db_input($email) . "','"
            . zen_db_input(substr(trim((string)($data['phone'] ?? '')), 0, 64)) . "','"
            . zen_db_input(substr(trim((string)($data['company'] ?? '')), 0, 128)) . "','" . $status . "','"
            . $fulfillment . "'," . $neededSql . ",'"
            . zen_db_input(substr(trim((string)($data['notes'] ?? '')), 0, 4000)) . "'," . $deposit . ","
            . ($expiry ? "'" . $expiry . "'" : 'NULL') . ",NOW(),NOW()" . $extraVals . ")");
        $quoteId = (int)$db->Insert_ID();
        $number = 'Q-' . date('Ymd') . '-' . $quoteId;
        $db->Execute("UPDATE " . self::quotesTable() . " SET quote_number = '" . zen_db_input($number)
            . "' WHERE quote_id = " . $quoteId);
        foreach ($clean as $c) self::insertItem($quoteId, $c);
        // Transition moldings (v1.2.20): customer type/qty choices
        // become real priced lines, not just Job answers.
        self::addMatchedTransitions($quoteId);
        // Tax (v1.2.12): a new quote prefills auto tax in Auto mode
        // unless staff marked it exempt or typed their own tax
        // (override). Manual mode keeps the typed tax (default $0).
        $taxExempt = !empty($data['tax_exempt']);
        $taxOverride = !empty($data['tax_override']);
        $postedTax = round(max(0.0, (float)($data['tax_amount'] ?? 0)), 2);
        $freshQuote = self::getQuote($quoteId);
        [$taxAmount, $taxExemptFlag, $taxOverrideFlag] = self::resolveTax(
            $freshQuote ?: [], self::items($quoteId),
            $postedTax, $taxExempt, $taxOverride, true);
        $db->Execute("UPDATE " . self::quotesTable()
            . " SET tax_amount = " . $taxAmount
            . (self::hasTaxSchema()
                ? ", tax_exempt = " . $taxExemptFlag
                    . ", tax_override = " . $taxOverrideFlag : '')
            . " WHERE quote_id = " . $quoteId);
        self::refreshTotals($quoteId);
        if (!$fromAdmin) self::recordRequest($email);
        self::addHistory($quoteId, $status, $fromAdmin ? 'Quote created in admin.' : 'Quote request received.', 0);
        $quote = self::getQuote($quoteId);
        if (!$fromAdmin) {
            self::emailCustomer($quote, 'received');
            self::emailAdmin($quote, 'new');
        }
        return [$quote, ''];
    }

    // -----------------------------------------------------------------
    // Transition / molding auto-match (v1.2.20)
    // The popup asks type + how many (reducer x2 etc.) but that answer
    // used to sit in Job answers only — staff had to hunt the molding
    // model and add the line by hand (Sergi Q-20261223-7). Now the
    // matching molding from the flooring's own collection/color is
    // added as a real quote line at request time, and staff can run
    // the same match on an existing quote from quote detail. A match
    // must be unambiguous (clear top score) or nothing is added and
    // the type is reported unresolved for staff to pick by hand.
    // -----------------------------------------------------------------

    /** [['type'=>..,'label'=>..,'qty'=>..], ...] from questionnaire. */
    public static function transitionRequests(array $quote): array
    {
        $a = self::questionnaireAnswers($quote);
        if (is_array($a['answers'] ?? null)) $a = array_merge($a, $a['answers']);
        if (($a['transitions'] ?? '') !== 'yes') return [];
        $labels = ['t_molding' => 'T-molding', 'reducer' => 'Reducer',
            'stair_nose' => 'Stair nose', 'end_cap' => 'End cap / threshold',
            'quarter_round' => 'Quarter round / shoe', 'other' => 'Other'];
        $quantities = is_array($a['transition_quantities'] ?? null)
            ? $a['transition_quantities'] : [];
        $out = [];
        foreach ((array)($a['transition_types'] ?? []) as $type) {
            $type = (string)$type;
            if (!isset($labels[$type])) continue;
            $qty = max(1, (int)($quantities[$type] ?? 1));
            $out[] = ['type' => $type, 'label' => $labels[$type], 'qty' => $qty];
        }
        return $out;
    }

    /** Best unambiguous molding product for a transition type, or null. */
    public static function matchTransitionMolding(array $items, string $type): ?array
    {
        $keywords = [
            'reducer' => ['reducer', 'slimtrim', '3-in-1', '3 in 1', 'transition'],
            't_molding' => ['t-molding', 't molding', 'slimtrim', '3-in-1', '3 in 1'],
            'stair_nose' => ['stair nose', 'stairnose', 'versaedge'],
            'end_cap' => ['end cap', 'endcap', 'slimcap', 'threshold'],
            'quarter_round' => ['quarter round', 'shoe'],
        ];
        if (!isset($keywords[$type])) return null;
        // Base line: the flooring (carton/sqft basis first).
        $base = null;
        foreach ($items as $it) {
            if ((int)($it['products_id'] ?? 0) <= 0) continue;
            if (in_array(($it['unit_basis'] ?? 'each'), ['carton', 'sqft'], true)) { $base = $it; break; }
            if ($base === null) $base = $it;
        }
        if ($base === null) return null;
        $baseRow = self::productRow((int)$base['products_id']);
        if (!$baseRow) return null;
        $lang = isset($_SESSION['languages_id']) ? (int)$_SESSION['languages_id'] : 1;
        $mfr = self::q("SELECT manufacturers_id FROM " . TABLE_PRODUCTS
            . " WHERE products_id = " . (int)$base['products_id'] . " LIMIT 1");
        $manufacturersId = $mfr->EOF ? 0 : (int)$mfr->fields['manufacturers_id'];
        // Collection name from the flooring's master category.
        $collection = '';
        $cat = self::q("SELECT categories_name FROM " . TABLE_CATEGORIES_DESCRIPTION
            . " WHERE categories_id = " . (int)$baseRow['master_categories_id']
            . " AND language_id = " . $lang . " LIMIT 1");
        if (!$cat->EOF) {
            $collection = trim(preg_replace('/\s+collection$/i', '',
                html_entity_decode((string)$cat->fields['categories_name'], ENT_QUOTES, 'UTF-8')));
        }
        // Color segment: "... - Old Fashioned MODEL" -> "Old Fashioned".
        $color = '';
        $baseName = html_entity_decode((string)$baseRow['products_name'], ENT_QUOTES, 'UTF-8');
        $model = trim((string)$baseRow['products_model']);
        if ($model !== '' && str_ends_with($baseName, $model)) {
            $baseName = trim(substr($baseName, 0, -strlen($model)));
        }
        if (str_contains($baseName, ' - ')) {
            $color = trim(substr($baseName, strrpos($baseName, ' - ') + 3));
        }
        $p2c = defined('TABLE_PRODUCTS_TO_CATEGORIES') ? TABLE_PRODUCTS_TO_CATEGORIES
            : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'products_to_categories');
        $where = "p.products_status = 1 AND p.products_id <> " . (int)$base['products_id'];
        if ($manufacturersId > 0) $where .= " AND p.manufacturers_id = " . $manufacturersId;
        $likes = [];
        foreach ($keywords[$type] as $kw) {
            $likes[] = "pd.products_name LIKE '%" . zen_db_input($kw) . "%'";
        }
        $r = self::q("SELECT p.products_id, p.products_model, p.products_price,"
            . " pd.products_name, cd.categories_name"
            . " FROM " . TABLE_PRODUCTS . " p"
            . " JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd ON pd.products_id = p.products_id"
            . " AND pd.language_id = " . $lang
            . " LEFT JOIN " . $p2c . " p2c ON p2c.products_id = p.products_id"
            . " LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd"
            . " ON cd.categories_id = p2c.categories_id AND cd.language_id = " . $lang
            . " WHERE " . $where . " AND (" . implode(' OR ', $likes) . ")"
            . " LIMIT 400");
        $scored = [];
        while (!$r->EOF) {
            $f = $r->fields;
            $name = html_entity_decode((string)$f['products_name'], ENT_QUOTES, 'UTF-8');
            $catName = html_entity_decode((string)($f['categories_name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $score = 0;
            foreach ($keywords[$type] as $kw) {
                if (stripos($name, $kw) !== false) { $score += 40; break; }
            }
            if ($color !== '' && stripos($name, $color) !== false) $score += 50;
            if ($collection !== '' && stripos($catName, $collection) !== false) $score += 30;
            if ($collection !== '' && stripos($name, $collection) !== false) $score += 10;
            $transitionWord = trim(self::cfg('TRANSITION_CATEGORY_WORD', 'molding'));
            if ($transitionWord !== '' && stripos($catName, $transitionWord) !== false) $score += 10;
            if ($type === 'stair_nose' && stripos($name, 'extra tall') !== false) $score -= 25;
            if ($score > 0) {
                $pid = (int)$f['products_id'];
                if (!isset($scored[$pid]) || $score > $scored[$pid]['score']) {
                    $scored[$pid] = ['score' => $score, 'products_id' => $pid,
                        'model' => (string)$f['products_model'], 'name' => $name,
                        'price' => self::startingPrice($pid)];
                }
            }
            $r->MoveNext();
        }
        if ($scored === []) return null;
        $ranked = array_values($scored);
        usort($ranked, static fn($x, $y) => $y['score'] <=> $x['score']);
        // Require color/collection evidence and a clear winner.
        if ($ranked[0]['score'] < 80) return null;
        if (isset($ranked[1]) && $ranked[1]['score'] >= $ranked[0]['score']) return null;
        return $ranked[0];
    }

    /**
     * Add matched molding lines for the customer's transition choices.
     * Returns [addedLines[], unresolvedLabels[]]. Never duplicates a
     * product already on the quote.
     */
    public static function addMatchedTransitions(int $quoteId, int $adminId = 0): array
    {
        $quote = self::getQuote($quoteId);
        if (!$quote) return [[], []];
        $requests = self::transitionRequests($quote);
        if ($requests === []) return [[], []];
        $items = self::items($quoteId);
        $existing = [];
        foreach ($items as $it) $existing[(int)$it['products_id']] = true;
        $added = []; $unresolved = [];
        foreach ($requests as $req) {
            $match = self::matchTransitionMolding($items, $req['type']);
            if ($match === null) { $unresolved[] = $req['label'] . ' x' . $req['qty']; continue; }
            if (isset($existing[$match['products_id']])) continue;
            self::insertItem($quoteId, [
                'products_id' => $match['products_id'], 'model' => $match['model'],
                'name' => $match['name'], 'qty' => $req['qty'],
                'unit_price' => $match['price'], 'unit_basis' => 'each',
                'note' => 'Auto-matched molding for customer ' . $req['label']
                    . ' choice — verify before sending.']);
            $existing[$match['products_id']] = true;
            $added[] = $req['label'] . ' x' . $req['qty'] . ' -> ' . $match['model'];
            $items = self::items($quoteId);
        }
        if ($added !== []) {
            self::refreshTotals($quoteId);
            self::addHistory($quoteId, (string)$quote['status'],
                'Transition moldings added to items: ' . implode('; ', $added) . '.',
                $adminId, false);
        }
        return [$added, $unresolved];
    }

    public static function insertItem(int $quoteId, array $c): void
    {
        global $db;
        $taxable = array_key_exists('taxable', $c)
            ? (!empty($c['taxable']) ? 1 : 0)
            : (self::isLaborLineName((string)($c['name'] ?? '')) ? 0 : 1);
        $service = array_key_exists('is_service', $c)
            && $c['is_service'] !== null && $c['is_service'] !== ''
            ? (!empty($c['is_service']) ? '1' : '0') : 'NULL';
        $db->Execute("INSERT INTO " . self::itemsTable()
            . " (quote_id, products_id, products_model, products_name, qty, unit_price,"
            . " area_sqft, coverage_sqft, waste_percent, unit_basis, attributes, note"
            . (self::hasTaxItemColumn() ? ", taxable" : '')
            . (self::hasServiceColumn() ? ", is_service" : '') . ")"
            . " VALUES (" . $quoteId . "," . (int)($c['products_id'] ?? 0) . ",'"
            . zen_db_input(substr((string)($c['model'] ?? ''), 0, 64)) . "','"
            . zen_db_input(substr((string)($c['name'] ?? ''), 0, 255)) . "',"
            . (float)($c['qty'] ?? 1) . "," . round(max(0.0, (float)($c['unit_price'] ?? 0)), 2) . ","
            . round(max(0.0, (float)($c['area_sqft'] ?? 0)), 2) . ","
            . round(max(0.0, (float)($c['coverage_sqft'] ?? 0)), 2) . ","
            . round(max(0.0, min(50.0, (float)($c['waste_percent'] ?? 0))), 2) . ",'"
            . zen_db_input(in_array(($c['unit_basis'] ?? 'each'), ['each', 'carton', 'sqft'], true) ? $c['unit_basis'] : 'each') . "','"
            . zen_db_input(substr(self::encodeAttributes($c['attributes'] ?? ''), 0, 4000)) . "','"
            . zen_db_input(substr((string)($c['note'] ?? ''), 0, 255)) . "'"
            . (self::hasTaxItemColumn() ? "," . $taxable : '')
            . (self::hasServiceColumn() ? "," . $service : '') . ")");
    }
    public static function getQuote(int $quoteId): ?array
    {
        $r = self::q("SELECT * FROM " . self::quotesTable() . " WHERE quote_id = " . $quoteId . " LIMIT 1");
        return $r->EOF ? null : $r->fields;
    }
    public static function getByNumberToken(string $number, string $token): ?array
    {
        $r = self::q("SELECT * FROM " . self::quotesTable() . " WHERE quote_number = '"
            . zen_db_input($number) . "' LIMIT 1");
        if ($r->EOF) return null;
        if (!hash_equals((string)$r->fields['access_token'], $token)) return null;
        return $r->fields;
    }
    public static function items(int $quoteId): array
    {
        $rows = [];
        $r = self::q("SELECT * FROM " . self::itemsTable() . " WHERE quote_id = " . $quoteId . " ORDER BY item_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function history(int $quoteId): array
    {
        $rows = [];
        $r = self::q("SELECT * FROM " . self::historyTable() . " WHERE quote_id = " . $quoteId . " ORDER BY history_id");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function versions(int $quoteId): array
    {
        $rows = [];
        $r = self::q("SELECT * FROM " . self::versionsTable() . " WHERE quote_id = " . $quoteId . " ORDER BY version_id DESC");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function addHistory(int $quoteId, string $status, string $comment, int $adminId = 0, bool $notified = false): void
    {
        global $db;
        $db->Execute("INSERT INTO " . self::historyTable()
            . " (quote_id, status, comment, notified, admin_id, date_added) VALUES ("
            . $quoteId . ",'" . zen_db_input($status) . "','" . zen_db_input(substr($comment, 0, 4000)) . "',"
            . ($notified ? 1 : 0) . "," . $adminId . ",NOW())");
    }
    public static function setStatus(int $quoteId, string $status, string $comment = '', int $adminId = 0, bool $notify = false): ?array
    {
        global $db;
        if (!isset(self::statuses()[$status])) return null;
        $extra = '';
        if ($status === 'sent') $extra = ", sent_date = NOW()";
        if ($status === 'viewed') $extra = ", viewed_date = COALESCE(viewed_date, NOW())";
        if ($status === 'accepted') $extra = ", accepted_date = NOW()";
        if ($status === 'converted') $extra = ", converted_date = NOW()";
        $db->Execute("UPDATE " . self::quotesTable() . " SET status = '" . $status
            . "', last_modified = NOW()" . $extra . " WHERE quote_id = " . $quoteId);
        self::addHistory($quoteId, $status, $comment !== '' ? $comment : 'Status updated to ' . self::statusLabel($status) . '.', $adminId, $notify);
        $quote = self::getQuote($quoteId);
        if ($status === 'sent' && $quote) self::markCartContacted($quote);
        if ($notify && $quote) self::emailCustomer($quote, 'status', $comment);
        return $quote;
    }
    /**
     * Sending a quote is contacting the customer: if zenX Cart
     * Abandonment is installed (its zenx_scart contacted-tracking table
     * exists), mark the customer contacted so their still-open cart
     * shows Contacted there instead of Uncontacted. Guest quotes are
     * matched to an account by email. Best-effort only: a missing
     * table/account or any error never blocks the quote send.
     */
    public static function markCartContacted(array $quote): void
    {
        global $db;
        try {
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
            $scart = defined('TABLE_SCART') ? (string)TABLE_SCART : $prefix . 'zenx_scart';
            $r = self::q("SELECT COUNT(*) AS c FROM information_schema.TABLES"
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . zen_db_input($scart) . "'");
            if ($r->EOF || (int)$r->fields['c'] === 0) return;
            $customersId = (int)($quote['customers_id'] ?? 0);
            if ($customersId <= 0) {
                $email = strtolower(trim((string)($quote['customer_email'] ?? '')));
                if ($email === '') return;
                $customers = defined('TABLE_CUSTOMERS') ? (string)TABLE_CUSTOMERS : $prefix . 'customers';
                $c = self::q("SELECT customers_id FROM " . $customers
                    . " WHERE LOWER(customers_email_address) = '" . zen_db_input($email) . "'"
                    . " ORDER BY customers_id LIMIT 1");
                if ($c->EOF) return;
                $customersId = (int)$c->fields['customers_id'];
            }
            if ($customersId <= 0) return;
            $today = date('Ymd');
            $db->Execute("INSERT INTO " . $scart . " (customers_id, dateadded, datemodified) VALUES ("
                . $customersId . ", '" . $today . "', '" . $today . "')"
                . " ON DUPLICATE KEY UPDATE datemodified = VALUES(datemodified)");
        } catch (Throwable $e) {
            // Contacted-marking must never break sending a quote.
        }
    }
    /** Snapshot current quote+items as a new version (before a revision). */
    public static function snapshotVersion(int $quoteId, int $adminId = 0): int
    {
        global $db;
        $quote = self::getQuote($quoteId);
        if (!$quote) return 0;
        $r = self::q("SELECT COALESCE(MAX(version_no),0) AS v FROM " . self::versionsTable() . " WHERE quote_id = " . $quoteId);
        $versionNo = (int)($r->fields['v'] ?? 0) + 1;
        $snapshot = json_encode(['quote' => $quote, 'items' => self::items($quoteId)]);
        $db->Execute("INSERT INTO " . self::versionsTable()
            . " (quote_id, version_no, snapshot, total, admin_id, date_added) VALUES ("
            . $quoteId . "," . $versionNo . ",'" . zen_db_input((string)$snapshot) . "',"
            . (float)$quote['total'] . "," . $adminId . ",NOW())");
        self::addHistory($quoteId, (string)$quote['status'], 'Saved as version ' . $versionNo . ' before revision.', $adminId);
        return $versionNo;
    }
    public static function duplicateQuote(int $quoteId, int $adminId = 0): ?array
    {
        $quote = self::getQuote($quoteId);
        if (!$quote) return null;
        $lines = [];
        foreach (self::items($quoteId) as $it) {
            $lines[] = ['products_id' => (int)$it['products_id'], 'name' => $it['products_name'],
                'model' => $it['products_model'], 'qty' => (float)$it['qty'],
                'unit_price' => (float)$it['unit_price'], 'area_sqft' => (float)($it['area_sqft'] ?? 0),
                'coverage_sqft' => (float)($it['coverage_sqft'] ?? 0), 'waste_percent' => (float)($it['waste_percent'] ?? 0),
                'unit_basis' => (string)($it['unit_basis'] ?? 'each'),
                'attributes' => $it['attributes'], 'note' => $it['note'],
                'is_service' => $it['is_service'] ?? null,
                'taxable' => self::itemTaxable($it) ? 1 : 0];
        }
        [$new, $err] = self::createRequest([
            'name' => $quote['customer_name'], 'email' => $quote['customer_email'],
            'phone' => $quote['customer_phone'], 'company' => $quote['customer_company'],
            'customers_id' => (int)$quote['customers_id'], 'fulfillment' => $quote['fulfillment'],
            'notes' => $quote['customer_notes'],
        ], $lines, true);
        if (!$new) return null;
        global $db;
        $db->Execute("UPDATE " . self::quotesTable() . " SET shipping_amount = " . (float)$quote['shipping_amount']
            . ", tax_amount = " . (float)$quote['tax_amount']
            . (array_key_exists('tax_exempt', $quote)
                ? ", tax_exempt = " . (int)$quote['tax_exempt']
                    . ", tax_override = " . (int)($quote['tax_override'] ?? 0) : '')
            . ", discount_amount = " . (float)$quote['discount_amount']
            . ", deposit_percent = " . (float)$quote['deposit_percent']
            . (array_key_exists('payment_method', $quote) ? ", payment_method = '" . zen_db_input((string)$quote['payment_method']) . "'" : '')
            . (array_key_exists('deposit_override', $quote) ? ", deposit_override = " . (int)$quote['deposit_override'] : '')
            . ", admin_notes = '" . zen_db_input((string)$quote['admin_notes']) . "'"
            . ", customer_message = '" . zen_db_input((string)$quote['customer_message']) . "'"
            . (array_key_exists('shipping_label', $quote) && self::hasShippingLabelSchema()
                ? ", shipping_label = '" . zen_db_input((string)$quote['shipping_label']) . "'" : '')
            . (array_key_exists('shipping_carrier', $quote)
                ? ", shipping_carrier = '" . zen_db_input((string)$quote['shipping_carrier']) . "'"
                . ", fulfillment_location = '" . zen_db_input((string)($quote['fulfillment_location'] ?? '')) . "'"
                . ", fulfillment_note = '" . zen_db_input((string)($quote['fulfillment_note'] ?? '')) . "'"
                . ", fulfillment_meta = '" . zen_db_input((string)($quote['fulfillment_meta'] ?? '')) . "'"
                : '')
            . (self::hasQuestionnaireColumns()
                ? ", questionnaire = '" . zen_db_input((string)($quote['questionnaire'] ?? '')) . "'"
                . ", photo_path = '" . zen_db_input((string)($quote['photo_path'] ?? '')) . "'"
                . ", photo_name = '" . zen_db_input((string)($quote['photo_name'] ?? '')) . "'"
                : '')
            . (array_key_exists('barrier_choice', $quote)
                ? ", barrier_choice = '" . (($quote['barrier_choice'] ?? '') === 'added' ? 'added' : '') . "'"
                . ", barrier_subfloor = '" . zen_db_input((string)($quote['barrier_subfloor'] ?? '')) . "'"
                . ", barrier_install_state = '" . zen_db_input((string)($quote['barrier_install_state'] ?? '')) . "'"
                . ", barrier_ack_at = NULL, barrier_ack_by = ''"
                : '')
            . " WHERE quote_id = " . (int)$new['quote_id']);
        self::refreshTotals((int)$new['quote_id']);
        self::addHistory((int)$new['quote_id'], 'draft', 'Duplicated from ' . $quote['quote_number'] . '.', $adminId);
        return self::getQuote((int)$new['quote_id']);
    }
    public static function customerQuotes(int $customersId): array
    {
        $rows = [];
        if ($customersId <= 0) return $rows;
        $r = self::q("SELECT * FROM " . self::quotesTable() . " WHERE customers_id = " . $customersId . " ORDER BY quote_id DESC");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }
    public static function viewUrl(array $quote, string $extra = ''): string
    {
        $params = 'quote=' . urlencode((string)$quote['quote_number'])
            . '&token=' . urlencode((string)$quote['access_token']) . $extra;
        if (function_exists('zen_href_link') && !defined('IS_ADMIN_FLAG')) return zen_href_link('zenx_quote', $params);
        if (function_exists('zen_catalog_href_link')) return zen_catalog_href_link('zenx_quote', $params);
        return 'index.php?main_page=zenx_quote&' . $params;
    }
    public static function plainUrl(array $quote): string
    {
        return html_entity_decode(self::viewUrl($quote), ENT_QUOTES, 'UTF-8');
    }

    // -----------------------------------------------------------------
    // Branded customer documents (v1.2.33)
    // Quote email (HTML + plain), quote PDF, check/card authorization
    // forms and reminder emails share one store-branded header: store
    // name / address / phone on the left, the store logo on the right,
    // and an accent colour (navy by default) for headings and the
    // item-table header. Everything comes from store settings and
    // constants (STORE_NAME, STORE_NAME_ADDRESS, the store phone,
    // the template logo) plus two optional quote settings
    // (Document Logo, Document Accent Colour) — nothing about any
    // one store is hardcoded, and every document still renders
    // cleanly when a shop has no logo file.
    // -----------------------------------------------------------------

    /** Accent colour for customer documents: [hex, r, g, b] (0-1). */
    public static function docAccent(): array
    {
        $hex = trim(self::cfg('DOC_ACCENT_COLOR', ''));
        if (!preg_match('/^#?[0-9a-fA-F]{6}$/', $hex)) $hex = '#1b3a5c';
        if ($hex[0] !== '#') $hex = '#' . $hex;
        return [strtolower($hex),
            hexdec(substr($hex, 1, 2)) / 255,
            hexdec(substr($hex, 3, 2)) / 255,
            hexdec(substr($hex, 5, 2)) / 255];
    }

    /** Store phone from whichever constant the shop/template defines. */
    public static function storePhone(): string
    {
        foreach (['STORE_TELEPHONE_CUSTSERVICE', 'STORE_TELEPHONE_CUST_SERVICE',
                  'STORE_PHONE'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                return trim((string)constant($const));
            }
        }
        return '';
    }

    /**
     * [store name, address lines, phone] for document headers.
     * STORE_NAME_ADDRESS usually repeats the store name (sometimes in
     * slightly different words) and the phone as its own lines; those
     * repeats are dropped so the name and phone print exactly once.
     */
    public static function storeHeader(): array
    {
        $name = defined('STORE_NAME')
            ? self::cleanCustomerText(STORE_NAME) : 'Store';
        $phone = self::storePhone();
        $phoneDigits = preg_replace('/\D+/', '', $phone) ?? '';
        $nameTokens = array_filter(preg_split('/[^a-z0-9]+/',
            strtolower($name)) ?: []);
        $address = defined('STORE_NAME_ADDRESS')
            ? self::cleanCustomerText(STORE_NAME_ADDRESS, true) : '';
        $lines = [];
        foreach (preg_split('/\R/', $address) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || in_array($line, $lines, true)) continue;
            $digits = preg_replace('/\D+/', '', $line) ?? '';
            if ($phoneDigits !== '' && $digits === $phoneDigits) continue;
            if (!preg_match('/\d/', $line)) {
                $tokens = array_filter(preg_split('/[^a-z0-9]+/',
                    strtolower($line)) ?: []);
                if ($tokens !== []) {
                    $shared = count(array_intersect($tokens, $nameTokens));
                    if ($shared / count($tokens) >= 0.8) continue;
                }
            }
            $lines[] = $line;
        }
        return [$name, $lines, $phone];
    }

    /** Catalog filesystem root ('' when unknown). */
    private static function catalogRoot(): string
    {
        if (defined('DIR_FS_CATALOG') && (string)DIR_FS_CATALOG !== '') {
            return rtrim((string)DIR_FS_CATALOG, '/') . '/';
        }
        return '';
    }

    /** Absolute catalog base URL with trailing slash ('' when unknown). */
    private static function catalogBaseUrl(): string
    {
        if (!defined('HTTP_SERVER') || (string)HTTP_SERVER === '') return '';
        $dir = defined('DIR_WS_CATALOG') ? (string)DIR_WS_CATALOG : '/';
        return rtrim((string)HTTP_SERVER, '/') . '/'
            . trim($dir, '/') . ($dir === '/' || trim($dir, '/') === '' ? '' : '/');
    }

    /**
     * Store logo for documents: ['url' => absolute URL for email,
     * 'path' => local file for PDF embedding]; either may be ''.
     * Resolution order: the Document Logo setting (URL or catalog-
     * relative path), then the zenX template logo constants, then
     * the classic HEADER_LOGO_IMAGE, searched in the template image
     * folders and the catalog images folder.
     */
    public static function docLogo(): array
    {
        $root = self::catalogRoot();
        $base = self::catalogBaseUrl();
        $fromPath = static function (string $path) use ($root, $base): array {
            $rel = $root !== '' && strpos($path, $root) === 0
                ? substr($path, strlen($root)) : '';
            $url = ($base !== '' && $rel !== '')
                ? $base . str_replace('%2F', '/',
                    rawurlencode(str_replace('\\', '/', $rel))) : '';
            return ['url' => $url, 'path' => $path];
        };
        $setting = trim(self::cfg('DOC_LOGO', ''));
        if ($setting !== '') {
            if (preg_match('#^https?://#i', $setting)) {
                $path = '';
                if ($base !== '' && $root !== ''
                    && stripos($setting, $base) === 0) {
                    $candidate = $root . rawurldecode(substr($setting, strlen($base)));
                    if (is_file($candidate)) $path = $candidate;
                }
                return ['url' => $setting, 'path' => $path];
            }
            $rel = ltrim(str_replace('\\', '/', $setting), '/');
            foreach ([$root . $rel, $root . 'images/' . $rel] as $candidate) {
                if ($root !== '' && is_file($candidate)) return $fromPath($candidate);
            }
            return ['url' => $base !== '' ? $base . $rel : '', 'path' => ''];
        }
        // Prefer the core email logo (EMAIL_LOGO_FILENAME in
        // email/) so quote documents use the exact same logo file
        // as the core email shell; template logos are the fallback.
        if ($root !== '' && defined('EMAIL_LOGO_FILENAME')
            && trim((string)EMAIL_LOGO_FILENAME) !== '') {
            $emailLogo = $root . 'email/'
                . ltrim(trim((string)EMAIL_LOGO_FILENAME), '/');
            if (is_file($emailLogo)) return $fromPath($emailLogo);
        }
        $names = [];
        foreach (['ZENX_TPL_LOGO_FILE', 'JNS_TPL_LOGO_FILE',
                  'HEADER_LOGO_IMAGE', 'HEADER_LOGO_FILENAME'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $names[] = trim((string)constant($const));
            }
        }
        if ($root !== '') {
            foreach ($names as $name) {
                $name = ltrim(str_replace('\\', '/', $name), '/');
                $candidates = [$root . 'images/' . $name, $root . $name];
                foreach (glob($root . 'includes/templates/*/images/'
                    . basename($name)) ?: [] as $found) {
                    $candidates[] = $found;
                }
                foreach ($candidates as $candidate) {
                    if (is_file($candidate)) return $fromPath($candidate);
                }
            }
        }
        return ['url' => '', 'path' => ''];
    }

    /** Product image URL per product id ('' when a line has none). */
    private static function productImageUrls(array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            $pid = (int)($it['products_id'] ?? 0);
            if ($pid > 0) $ids[$pid] = true;
        }
        $out = [];
        if ($ids === [] || !defined('TABLE_PRODUCTS')) return $out;
        $base = self::catalogBaseUrl();
        if ($base === '') return $out;
        $imgDir = defined('DIR_WS_IMAGES') ? trim((string)DIR_WS_IMAGES, '/') : 'images';
        try {
            $r = self::q("SELECT products_id, products_image FROM " . TABLE_PRODUCTS
                . " WHERE products_id IN ("
                . implode(',', array_map('intval', array_keys($ids))) . ")");
            while (!$r->EOF) {
                $image = trim((string)($r->fields['products_image'] ?? ''));
                if ($image !== '') {
                    $out[(int)$r->fields['products_id']] = preg_match('#^https?://#i', $image)
                        ? $image
                        : $base . $imgDir . '/' . str_replace('%2F', '/',
                            rawurlencode(ltrim(str_replace('\\', '/', $image), '/')));
                }
                $r->MoveNext();
            }
        } catch (Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * Branded HTML shell shared by the quote, reminder and payment
     * form emails: header (name/address/phone left, logo right),
     * accent bar, heading, body, sign-off footer. Inline styles
     * only, table layout, so mail clients render it as sent.
     */
    public static function brandedEmailHtml(string $heading, string $bodyHtml,
        string $signOff = '', bool $withHeader = true): string
    {
        [$name, $addressLines, $phone] = self::storeHeader();
        [$accent] = self::docAccent();
        $logo = self::docLogo();
        $left = '<div style="font-size:19px;font-weight:bold;color:' . $accent
            . ';line-height:1.25">' . self::e($name) . '</div>';
        foreach ($addressLines as $line) {
            $left .= '<div style="font-size:13px;color:#444;line-height:1.45">'
                . self::e($line) . '</div>';
        }
        if ($phone !== '') {
            $left .= '<div style="font-size:13px;color:#444;line-height:1.45">'
                . self::e($phone) . '</div>';
        }
        $right = $logo['url'] !== ''
            ? '<img src="' . self::e($logo['url']) . '" alt="' . self::e($name)
                . '" style="max-width:220px;max-height:64px;border:0;display:block">'
            : '<div style="font-size:15px;font-weight:bold;color:' . $accent
                . ';text-align:right">' . self::e($heading) . '</div>';
        $footer = $signOff !== '' ? $signOff : $name;
        // Sent mail goes through zen_mail(), whose core email
        // template already renders the store header (identity +
        // logo) once; email callers pass $withHeader=false so the
        // header is not duplicated. Admin previews keep it.
        $headerHtml = $withHeader
            ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="vertical-align:top;padding-right:16px">' . $left . '</td>'
            . '<td style="vertical-align:top;text-align:right" align="right">' . $right . '</td>'
            . '</tr></table>'
            . '<div style="height:4px;background:' . $accent . ';margin:14px 0 18px"></div>'
            : '';
        return '<div style="font-family:Arial,Helvetica,sans-serif;color:#222;'
            . 'max-width:680px;margin:0 auto;padding:8px">'
            . $headerHtml
            . '<h2 style="font-size:19px;color:' . $accent . ';margin:0 0 14px">'
            . self::e($heading) . '</h2>'
            . $bodyHtml
            . '<p style="margin:22px 0 2px">Thank you,</p>'
            . '<p style="margin:0;font-weight:bold">' . self::e($footer) . '</p>'
            . ($phone !== '' && $footer === $name
                ? '<p style="margin:2px 0 0;color:#444;font-size:13px">'
                    . self::e($phone) . '</p>' : '')
            . '</div>';
    }

    /** A paragraph of customer text as safe HTML (line breaks kept). */
    private static function emailParagraph(string $text): string
    {
        $text = trim($text);
        if ($text === '') return '';
        return '<p style="margin:0 0 12px;line-height:1.55">'
            . nl2br(self::e($text)) . '</p>';
    }

    /**
     * Itemized quote table for the HTML email: image, qty, item,
     * model, unit price, amount, then the totals / deposit /
     * balance block. Mirrors quoteText() figures exactly (same
     * totals(), same labels, staff notes already withheld by
     * customerLineNote()); totals-only when itemized email is off.
     */
    public static function quoteItemsHtml(array $quote, bool $itemized = true): string
    {
        $items = self::items((int)$quote['quote_id']);
        $t = self::totals($quote, $items);
        [$accent] = self::docAccent();
        $html = '';
        if ($itemized) {
            $images = self::productImageUrls($items);
            $th = 'style="background:' . $accent . ';color:#fff;text-align:left;'
                . 'padding:8px 10px;font-size:13px"';
            $thR = 'style="background:' . $accent . ';color:#fff;text-align:right;'
                . 'padding:8px 10px;font-size:13px"';
            $html .= '<table role="presentation" width="100%" cellpadding="0" '
                . 'cellspacing="0" style="border-collapse:collapse;margin:0 0 6px">'
                . '<tr><th ' . $th . '></th><th ' . $thR . '>Qty</th>'
                . '<th ' . $th . '>Item</th><th ' . $th . '>Model</th>'
                . '<th ' . $thR . '>Unit price</th><th ' . $thR . '>Amount</th></tr>';
            $row = 0;
            foreach ($items as $it) {
                $row++;
                $bg = $row % 2 === 0 ? 'background:#f2f5f9;' : '';
                $td = 'style="' . $bg . 'padding:8px 10px;font-size:14px;'
                    . 'vertical-align:top;border-bottom:1px solid #dde3ea"';
                $tdR = 'style="' . $bg . 'padding:8px 10px;font-size:14px;'
                    . 'vertical-align:top;text-align:right;white-space:nowrap;'
                    . 'border-bottom:1px solid #dde3ea"';
                $basis = (string)($it['unit_basis'] ?? 'each');
                $qtyText = self::qty($it['qty'])
                    . ($basis === 'carton' ? ' cartons'
                        : ($basis === 'sqft' ? ' sq ft' : ''));
                $unitText = self::money((float)$it['unit_price'])
                    . ($basis === 'carton' ? '/carton'
                        : ($basis === 'sqft' ? '/sq ft' : ''));
                $name = self::cleanCustomerText($it['products_name'] ?? '');
                $model = self::cleanCustomerText($it['products_model'] ?? '');
                if ($model !== '' && stripos($name, $model) !== false) $model = '';
                $imgUrl = $images[(int)($it['products_id'] ?? 0)] ?? '';
                $img = $imgUrl !== ''
                    ? '<img src="' . self::e($imgUrl) . '" alt="" width="54" '
                        . 'style="width:54px;height:54px;object-fit:cover;'
                        . 'border:1px solid #dde3ea;border-radius:4px;display:block">'
                    : '<div style="width:54px;height:54px;background:#eef1f5;'
                        . 'border:1px solid #dde3ea;border-radius:4px"></div>';
                $sub = '';
                foreach (self::attributeLines($it) as $optionLine) {
                    $sub .= '<div style="font-size:12px;color:#555;margin-top:3px">'
                        . self::e($optionLine) . '</div>';
                }
                $ctx = self::areaContext($it);
                if ($ctx !== '') {
                    $sub .= '<div style="font-size:12px;color:#555;margin-top:3px">'
                        . self::e($ctx) . '</div>';
                }
                $note = self::customerLineNote($it);
                if ($note !== '') {
                    $sub .= '<div style="font-size:12px;color:#555;margin-top:3px">'
                        . self::e($note) . '</div>';
                }
                $html .= '<tr><td ' . $td . '>' . $img . '</td>'
                    . '<td ' . $tdR . '>' . self::e($qtyText) . '</td>'
                    . '<td ' . $td . '>' . self::e($name) . $sub . '</td>'
                    . '<td ' . $td . '>' . self::e($model) . '</td>'
                    . '<td ' . $tdR . '>' . self::e($unitText) . '</td>'
                    . '<td ' . $tdR . '><strong>'
                    . self::e(self::money((float)$it['qty'] * (float)$it['unit_price']))
                    . '</strong></td></tr>';
            }
            $html .= '</table>';
            $qtyTotals = self::quantityTotalsText($items);
            if ($qtyTotals !== '') {
                $html .= '<p style="margin:0 0 10px;font-size:13px;color:#444">'
                    . self::e($qtyTotals) . '</p>';
            }
            $barrierText = self::barrierText($quote, $items);
            if ($barrierText !== '') {
                $html .= self::emailParagraph($barrierText);
            }
        }
        $rows = [];
        $rows[] = ['Subtotal', self::money($t['subtotal']), false];
        if ($t['discount'] > 0) {
            $rows[] = [self::discountLabel($t), '-' . self::money($t['discount']), false];
        }
        $fulfillment = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        if ($fulfillment !== 'either') {
            $detail = self::fulfillmentDetail($quote);
            $rows[] = ['Fulfillment: ' . self::fulfillmentLabel($quote)
                . ($detail !== '' ? ' — ' . self::cleanCustomerText($detail) : ''), '', false];
        }
        $carrier = trim((string)($quote['shipping_carrier'] ?? ''));
        $rows[] = [self::shippingLabel($quote)
            . (($fulfillment === 'ship_parcel' || $fulfillment === 'ship_freight')
                && $carrier !== '' ? ' (' . self::cleanCustomerText($carrier) . ')' : ''),
            self::money($t['shipping']), false];
        $rows[] = [self::taxBasisLabel($t),
            self::money($t['tax']) . (!empty($t['tax_exempt']) ? ' (exempt)' : ''), false];
        $rows[] = [$t['fee_percent'] > 0
            ? 'Total before payment-method service fee' : 'Total',
            self::money($t['total']), true];
        if (!($t['fee_percent'] > 0 && $t['payment_method'] === '')) {
            $rows[] = [$t['terms_label'], self::money($t['due_now']), true];
        }
        if ($t['balance'] > 0) {
            $rows[] = [$t['balance_label'], self::money($t['balance']), true];
        }
        if ($t['fee_percent'] > 0) {
            [$feeLabels, $freeLabels] = self::paymentFeeMethodLabels();
            $pct = self::qty($t['fee_percent']) . '%';
            if ($t['payment_method'] !== '' && $t['fee_applies']) {
                $rows[] = ['Paying by: ' . $t['payment_label']
                    . ' — service fee (' . $pct . ')'
                    . ($t['balance'] > 0 ? ' on the amount due now' : ''),
                    self::money($t['fee_due']), false];
                $rows[] = ['Due now including service fee',
                    self::money($t['due_now_with_fee']), true];
            } elseif ($t['payment_method'] !== '') {
                $rows[] = ['Paying by: ' . $t['payment_label'] . ' (no service fee)', '', false];
                $rows[] = ['Paying by ' . implode(' or ', $feeLabels)
                    . ' adds a ' . $pct . ' service fee on the amount due now',
                    self::money($t['fee_due']), false];
            } else {
                $rows[] = ['Payment method: not chosen yet — you will choose it '
                    . 'on the quote page before accepting.', '', false];
                $rows[] = [$t['terms_label'] . ' by ' . implode(', ', $freeLabels)
                    . ' (no service fee)', self::money($t['due_now']), true];
                $rows[] = [$t['terms_label'] . ' by ' . implode(' or ', $feeLabels)
                    . ' (includes ' . $pct . ' service fee of '
                    . self::money($t['fee_due']) . ')',
                    self::money($t['due_now_with_fee']), true];
            }
        }
        $html .= '<table role="presentation" width="100%" cellpadding="0" '
            . 'cellspacing="0" style="border-collapse:collapse;margin:4px 0 14px">';
        foreach ($rows as [$label, $amount, $bold]) {
            $style = 'padding:5px 10px;font-size:14px;'
                . ($bold ? 'font-weight:bold;color:' . $accent . ';'
                    . 'border-top:2px solid ' . $accent . ';' : '');
            $html .= '<tr><td style="' . $style . '">' . self::e($label) . '</td>'
                . '<td style="' . $style . 'text-align:right;white-space:nowrap">'
                . self::e($amount) . '</td></tr>';
        }
        $html .= '</table>';
        return $html;
    }

    /**
     * The payment choices as HTML, mirroring paymentChoicesText()
     * wording and totals (the plain-text part keeps that builder).
     */
    public static function paymentChoicesHtml(array $quote,
        string $formState = 'ask'): string
    {
        $t = self::totals($quote, self::items((int)$quote['quote_id']));
        $methods = self::paymentMethods();
        [$accent] = self::docAccent();
        $feePct = $t['fee_percent'] > 0 ? self::qty($t['fee_percent']) . '%' : '';
        $due = $t['terms_label'];
        $html = '<h3 style="font-size:16px;color:' . $accent
            . ';margin:18px 0 10px">How to pay — take your pick</h3>';
        if ($t['payment_method'] !== '') {
            $html .= self::emailParagraph('You picked ' . $t['payment_label']
                . ' — you can still choose a different way below before you accept.');
        } elseif ($feePct !== '') {
            $html .= self::emailParagraph('You have not chosen how to pay yet, '
                . 'and you do not have to pay by card. The first two ways have '
                . 'NO service fee:');
        }
        $choices = [];
        if (isset($methods['check'])) {
            $body = $formState === 'attached'
                ? 'The Check Authorization form is ATTACHED to this email '
                    . '(the Credit Card Authorization form is attached too, in '
                    . 'case you prefer that way). Print the check form, fill it '
                    . 'out and sign it, and attach a voided check.'
                : ($formState === 'sent_before'
                    ? 'Use the Check Authorization form attached to your quote '
                        . 'email (reply and we will resend it if you need another '
                        . 'copy). Print it, fill it out and sign it, and attach a '
                        . 'voided check.'
                    : 'Reply to this email or call us and we will send you the '
                        . 'Check Authorization form to print, fill out and sign, '
                        . 'with a voided check attached.');
            $body .= ' For your security, please do not send the completed form '
                . 'or your bank information by regular email — call us and we '
                . 'will arrange a secure way to get it to us. Your order is '
                . 'held until the check funds clear, then we release it.';
            $choices[] = ['Pay by CHECK — ' . $due . ': ' . self::money($t['due_now'])
                . ($feePct !== '' ? ' (NO service fee — paying by check '
                    . 'eliminates the ' . $feePct . ' fee and saves you '
                    . self::money($t['fee_due']) . ')' : ' (no service fee)'), $body];
        }
        if (isset($methods['zelle'])) {
            $zelle = self::zellePayTo();
            $body = $zelle !== ''
                ? 'Send it to ' . $zelle . ' and put quote '
                    . $quote['quote_number'] . ' in the memo so we can match it '
                    . 'to your quote. Please note: many banks set a daily Zelle '
                    . 'limit, so a large payment may need to be split over more '
                    . 'than one day — if your bank will not let the full amount '
                    . 'go at once, paying by check (option 1) avoids the limit. '
                    . 'We release your order once the full amount has arrived '
                    . 'in our account.'
                : 'Reply to this email or call us for the Zelle pay-to, and put '
                    . 'quote ' . $quote['quote_number'] . ' in the memo. We '
                    . 'release your order once the full amount has arrived in '
                    . 'our account.';
            $choices[] = ['Pay by ZELLE — ' . $due . ': '
                . self::money($t['due_now']) . ' (NO service fee)', $body];
        }
        [$feeLabels] = self::paymentFeeMethodLabels();
        if ($feeLabels !== []) {
            $choices[] = ['Pay ONLINE by ' . implode(' or ', $feeLabels)
                . ' — ' . $due . ': ' . self::money($t['due_now_with_fee'])
                . ($feePct !== '' ? ' (includes the ' . $feePct
                    . ' service fee of ' . self::money($t['fee_due']) . ')' : ''),
                'Use your quote / pay link below, choose '
                    . implode(' or ', $feeLabels) . ', and accept. Nothing is '
                    . 'charged until you finish checkout.'];
        }
        $html .= '<ol style="margin:0 0 6px;padding-left:22px">';
        foreach ($choices as [$title, $body]) {
            $html .= '<li style="margin:0 0 12px;line-height:1.55">'
                . '<strong>' . self::e($title) . '</strong>'
                . '<div style="color:#333">' . self::e($body) . '</div></li>';
        }
        $html .= '</ol>';
        $otherFree = [];
        foreach ($methods as $key => $label) {
            if ($key === 'check' || $key === 'zelle') continue;
            if (!self::paymentFeeApplies($key)) $otherFree[] = $label;
        }
        if ($otherFree !== []) {
            $html .= self::emailParagraph('Also no service fee at '
                . self::money($t['due_now']) . ': ' . implode(', ', $otherFree)
                . ' — choose on the quote page or call us.');
        }
        if ($t['balance'] > 0) {
            $html .= self::emailParagraph($t['balance_label'] . ': '
                . self::money($t['balance'])
                . ($feePct !== '' ? ' (plus the ' . $feePct . ' service fee only '
                    . 'if that balance is paid by '
                    . implode(' or ', $feeLabels) . ')' : '') . '.');
        }
        return $html;
    }

    /** Pay-link button + plain URL for the HTML email. */
    private static function payLinkHtml(array $quote): string
    {
        [$accent] = self::docAccent();
        $url = self::plainUrl($quote);
        return '<p style="margin:16px 0 8px"><a href="' . self::e($url) . '" '
            . 'style="display:inline-block;background:' . $accent . ';color:#fff;'
            . 'text-decoration:none;font-weight:bold;padding:12px 22px;'
            . 'border-radius:6px">View your quote / pay online</a></p>'
            . '<p style="margin:0 0 12px;font-size:13px;color:#444">'
            . 'Accept, decline, or ask a question — no login needed:<br>'
            . '<a href="' . self::e($url) . '">' . self::e($url) . '</a></p>';
    }

    /**
     * Logo as embeddable JPEG for PDFs: [bytes, width, height] or
     * null. GD flattens transparency onto white and converts
     * PNG/GIF; a JPEG logo embeds as-is when GD is unavailable.
     */
    private static function pdfLogoJpeg(): ?array
    {
        $path = self::docLogo()['path'];
        if ($path === '' || !is_file($path)) return null;
        $info = @getimagesize($path);
        if ($info === false) return null;
        if (function_exists('imagecreatefromstring')) {
            $src = @imagecreatefromstring((string)file_get_contents($path));
            if ($src !== false) {
                $w = imagesx($src);
                $h = imagesy($src);
                $scale = min(1.0, 640 / max(1, $w));
                $nw = max(1, (int)round($w * $scale));
                $nh = max(1, (int)round($h * $scale));
                $dst = imagecreatetruecolor($nw, $nh);
                $white = imagecolorallocate($dst, 255, 255, 255);
                imagefill($dst, 0, 0, $white);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                ob_start();
                imagejpeg($dst, null, 88);
                $bytes = (string)ob_get_clean();
                imagedestroy($src);
                imagedestroy($dst);
                if ($bytes !== '') return [$bytes, $nw, $nh];
            }
        }
        if (($info[2] ?? 0) === IMAGETYPE_JPEG) {
            return [(string)file_get_contents($path), (int)$info[0], (int)$info[1]];
        }
        return null;
    }

    /**
     * Branded PDF header commands shared by the quote PDF and the
     * payment forms: name/address/phone left, logo right (document
     * title + right lines under it, or top-right when no logo),
     * accent bar. Returns [commands, yBelowBar, logoJpeg|null];
     * commands reference the logo as /Im1 when one is returned.
     */
    private static function pdfHeaderCommands(string $docTitle,
        array $rightLines): array
    {
        [$name, $addressLines, $phone] = self::storeHeader();
        [, $ar, $ag, $ab] = self::docAccent();
        $accent = round($ar, 3) . ' ' . round($ag, 3) . ' ' . round($ab, 3);
        $esc = static function (string $s): string {
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'],
                self::pdfText($s));
        };
        $width = static function (string $s, float $size, bool $bold = false): float {
            return strlen(self::pdfText($s)) * $size * ($bold ? 0.56 : 0.52);
        };
        $cmds = [];
        $text = static function (float $x, float $y, float $size, bool $bold,
            string $str, string $color = '0 0 0') use (&$cmds, $esc) {
            $cmds[] = $color . ' rg BT /' . ($bold ? 'F2' : 'F1') . ' ' . $size
                . ' Tf ' . round($x, 1) . ' ' . round($y, 1) . ' Td ('
                . $esc($str) . ') Tj ET 0 0 0 rg';
        };
        $right = static function (float $y, float $size, bool $bold, string $str,
            string $color = '0 0 0') use ($text, $width) {
            $text(564 - $width($str, $size, $bold), $y, $size, $bold, $str, $color);
        };
        $text(48, 748, 15, true, $name, $accent);
        $y = 731;
        foreach ($addressLines as $line) {
            $text(48, $y, 9.5, false, $line);
            $y -= 12;
        }
        if ($phone !== '') {
            $text(48, $y, 9.5, false, $phone);
            $y -= 12;
        }
        $logo = self::pdfLogoJpeg();
        $rightY = 748;
        if ($logo !== null) {
            [, $lw, $lh] = $logo;
            $boxW = 176.0;
            $boxH = 56.0;
            $scale = min($boxW / max(1, $lw), $boxH / max(1, $lh));
            $dw = $lw * $scale;
            $dh = $lh * $scale;
            $cmds[] = 'q ' . round($dw, 1) . ' 0 0 ' . round($dh, 1) . ' '
                . round(564 - $dw, 1) . ' ' . round(764 - $dh, 1)
                . ' cm /Im1 Do Q';
            $rightY = 764 - $dh - 16;
        }
        if ($docTitle !== '') {
            $right($rightY, $logo !== null ? 13 : 16, true, $docTitle, $accent);
            $rightY -= 15;
        }
        foreach ($rightLines as $i => $line) {
            $right($rightY, 9.5, $i === 0, (string)$line);
            $rightY -= 12;
        }
        $barY = min($y, $rightY) - 2;
        $cmds[] = $accent . ' rg 48 ' . round($barY, 1)
            . ' 516 3 re f 0 0 0 rg';
        return [$cmds, $barY - 20, $logo];
    }

    private static function sendMail(string $to, string $name, string $subject, string $body, string $fromName = '', array $attachments = [], string $html = ''): bool
    {
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
        $from = defined('EMAIL_FROM') ? (string)EMAIL_FROM
            : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string)STORE_OWNER_EMAIL_ADDRESS : '');
        $store = $fromName !== '' ? $fromName
            : (defined('STORE_NAME') ? (string)STORE_NAME : 'Store');
        if (function_exists('zen_mail')) {
            if ($attachments !== [] || $html !== '') {
                $sent = zen_mail($name !== '' ? $name : $to, $to, $subject, $body, $store, $from,
                    ['EMAIL_MESSAGE_HTML' => $html !== '' ? $html
                        : '<p>' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')) . '</p>'],
                    'zenx_quote', $attachments, $store, $from);
            } else {
                $sent = zen_mail($name !== '' ? $name : $to, $to, $subject, $body, $store, $from, [], 'zenx_quote');
            }
            return $sent === '' || $sent === null;
        } elseif (function_exists('mail')) {
            return (bool)@mail($to, $subject, $body, 'From: ' . $store . ' <' . $from . '>');
        }
        return false;
    }

    /** Zelle pay-to from the checkout Zelle module, '' when not set up. */
    public static function zellePayTo(): string
    {
        if (defined('MODULE_PAYMENT_ZELLE_STATUS')
            && strtolower((string)MODULE_PAYMENT_ZELLE_STATUS) !== 'true') return '';
        return defined('MODULE_PAYMENT_ZELLE_PAYTO')
            ? trim((string)MODULE_PAYMENT_ZELLE_PAYTO) : '';
    }

    /**
     * The three payment choices, spelled out BEFORE the pay link in
     * the quote email (v1.2.21) so a customer who has not chosen yet
     * sees the no-fee ways first and is not scared off by the card
     * service fee on the pay link:
     *   1. Check — due now, NO service fee (fee eliminated), with
     *      the Check Authorization form attached to the quote email.
     *   2. Zelle — due now, NO service fee.
     *   3. Card/PayPal on the pay link — due now including the fee.
     * $formState: attached | sent_before | ask.
     */
    public static function paymentChoicesText(array $quote, string $formState = 'ask'): string
    {
        $t = self::totals($quote, self::items((int)$quote['quote_id']));
        $methods = self::paymentMethods();
        $feePct = $t['fee_percent'] > 0 ? self::qty($t['fee_percent']) . '%' : '';
        $due = $t['terms_label'];
        $lines = ['HOW TO PAY — TAKE YOUR PICK', ''];
        if ($t['payment_method'] !== '') {
            $lines[] = 'You picked ' . $t['payment_label'] . ' — you can still choose a'
                . ' different way below before you accept.';
            $lines[] = '';
        } elseif ($feePct !== '') {
            $lines[] = 'You have not chosen how to pay yet, and you do not have to pay'
                . ' by card. The first two ways have NO service fee:';
            $lines[] = '';
        }
        $n = 1;
        if (isset($methods['check'])) {
            $lines[] = $n++ . '. Pay by CHECK — ' . $due . ': ' . self::money($t['due_now'])
                . ($feePct !== '' ? ' (NO service fee — paying by check eliminates the '
                    . $feePct . ' fee and saves you ' . self::money($t['fee_due']) . ')' : ' (no service fee)');
            if ($formState === 'attached') {
                $lines[] = '   The Check Authorization form is ATTACHED to this email'
                    . ' (the Credit Card Authorization form is attached too, in case you'
                    . ' prefer that way). Print the check form, fill it out and sign it,'
                    . ' and attach a voided check.';
            } elseif ($formState === 'sent_before') {
                $lines[] = '   Use the Check Authorization form attached to your quote'
                    . ' email (reply and we will resend it if you need another copy).'
                    . ' Print it, fill it out and sign it, and attach a voided check.';
            } else {
                $lines[] = '   Reply to this email or call us and we will send you the'
                    . ' Check Authorization form to print, fill out and sign, with a'
                    . ' voided check attached.';
            }
            $lines[] = '   For your security, please do not send the completed form or'
                . ' your bank information by regular email — call us and we will arrange'
                . ' a secure way to get it to us. Your order is held until the check'
                . ' funds clear, then we release it.';
            $lines[] = '';
        }
        if (isset($methods['zelle'])) {
            $lines[] = $n++ . '. Pay by ZELLE — ' . $due . ': ' . self::money($t['due_now'])
                . ' (NO service fee)';
            $zelle = self::zellePayTo();
            if ($zelle !== '') {
                $lines[] = '   Send it to ' . $zelle . ' and put quote '
                    . $quote['quote_number'] . ' in the memo so we can match it to your'
                    . ' quote. Please note: many banks set a daily Zelle limit, so a'
                    . ' large payment may need to be split over more than one day — if'
                    . ' your bank will not let the full amount go at once, paying by'
                    . ' check (option 1) avoids the limit. We release your order once'
                    . ' the full amount has arrived in our account.';
            } else {
                $lines[] = '   Reply to this email or call us for the Zelle pay-to, and'
                    . ' put quote ' . $quote['quote_number'] . ' in the memo. We release'
                    . ' your order once the full amount has arrived in our account.';
            }
            $lines[] = '';
        }
        [$feeLabels, $freeLabels] = self::paymentFeeMethodLabels();
        if ($feeLabels !== []) {
            $lines[] = $n++ . '. Pay ONLINE by ' . implode(' or ', $feeLabels)
                . ' — ' . $due . ': ' . self::money($t['due_now_with_fee'])
                . ($feePct !== '' ? ' (includes the ' . $feePct . ' service fee of '
                    . self::money($t['fee_due']) . ')' : '');
            $lines[] = '   Use your quote / pay link below, choose '
                . implode(' or ', $feeLabels) . ', and accept. Nothing is charged'
                . ' until you finish checkout.';
            $lines[] = '';
        }
        $otherFree = [];
        foreach ($methods as $key => $label) {
            if ($key === 'check' || $key === 'zelle') continue;
            if (!self::paymentFeeApplies($key)) $otherFree[] = $label;
        }
        if ($otherFree !== []) {
            $lines[] = 'Also no service fee at ' . self::money($t['due_now']) . ': '
                . implode(', ', $otherFree) . ' — choose on the quote page or call us.';
            $lines[] = '';
        }
        if ($t['balance'] > 0) {
            $lines[] = $t['balance_label'] . ': ' . self::money($t['balance'])
                . ($feePct !== '' ? ' (plus the ' . $feePct . ' service fee only if that'
                    . ' balance is paid by ' . implode(' or ', $feeLabels) . ')' : '') . '.';
            $lines[] = '';
        }
        return rtrim(implode("\n", $lines));
    }

    /** Attach the check + credit-card authorization forms to the sent quote email? */
    public static function attachPaymentForms(): bool
    {
        // Default off: the card form asks for card details on
        // paper, so a shop turns this on deliberately.
        return self::cfg('ATTACH_PAYMENT_FORMS', 'false') === 'true'
            && method_exists(self::class, 'paymentFormPdf');
    }

    /** Discount label, with the percent when it is a clean % of subtotal. */
    public static function discountLabel(array $totals): string
    {
        $discount = (float)($totals['discount'] ?? 0);
        $subtotal = (float)($totals['subtotal'] ?? 0);
        if ($discount > 0 && $subtotal > 0) {
            $pct = $discount / $subtotal * 100;
            $rounded = round($pct * 2) / 2;
            if ($rounded > 0 && abs($pct - $rounded) < 0.01) {
                return 'Discount (' . self::qty($rounded) . '% off subtotal)';
            }
        }
        return 'Discount';
    }
    /** Tax label with rate and taxable basis when known. */
    public static function taxBasisLabel(array $totals): string
    {
        $label = self::taxLabel($totals);
        $base = (float)($totals['taxable_base'] ?? 0);
        if ((float)($totals['tax'] ?? 0) > 0 && $base > 0) {
            $label .= ' on ' . self::money($base)
                . (!empty($totals['tax_on_shipping']) ? ' taxable amount' : ' taxable materials');
        }
        return $label;
    }
    /** Itemized customer quote lines + totals (email, PDF, reminders). */
    public static function quoteText(array $quote): string
    {
        $items = self::items((int)$quote['quote_id']);
        $t = self::totals($quote, $items);
        $lines = [];
        foreach ($items as $it) {
            $basis = (string)($it['unit_basis'] ?? 'each');
            $unitLabel = $basis === 'carton' ? ' cartons'
                : ($basis === 'sqft' ? ' sq ft' : '');
            $name = self::cleanCustomerText($it['products_name'] ?? '');
            $model = self::cleanCustomerText($it['products_model'] ?? '');
            if ($model !== '' && stripos($name, $model) !== false) $model = '';
            $lines[] = '- ' . $name . ($model !== '' ? ' (' . $model . ')' : '')
                . ' x ' . self::qty($it['qty']) . $unitLabel
                . ' @ ' . self::money((float)$it['unit_price'])
                . ($unitLabel !== '' ? '/' . trim(str_replace('cartons', 'carton', $unitLabel)) : '')
                . ' = ' . self::money((float)$it['qty'] * (float)$it['unit_price']);
            foreach (self::attributeLines($it) as $optionLine) {
                $lines[] = '  ' . $optionLine;
            }
            $ctx = self::areaContext($it);
            if ($ctx !== '') $lines[] = '  ' . $ctx;
            $note = self::customerLineNote($it);
            if ($note !== '') $lines[] = '  ' . $note;
        }
        $qtyTotals = self::quantityTotalsText($items);
        if ($qtyTotals !== '') $lines[] = $qtyTotals;
        $barrierText = self::barrierText($quote, $items);
        if ($barrierText !== '') $lines[] = $barrierText;
        $lines[] = 'Subtotal: ' . self::money($t['subtotal']);
        if ($t['discount'] > 0) {
            $lines[] = self::discountLabel($t) . ': -' . self::money($t['discount']);
        }
        $fulfillment = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        if ($fulfillment !== 'either') {
            $detail = self::fulfillmentDetail($quote);
            $lines[] = 'Fulfillment: ' . self::fulfillmentLabel($quote)
                . ($detail !== '' ? ' — ' . self::cleanCustomerText($detail) : '');
        }
        $carrier = trim((string)($quote['shipping_carrier'] ?? ''));
        $lines[] = self::shippingLabel($quote)
            . (($fulfillment === 'ship_parcel' || $fulfillment === 'ship_freight')
                && $carrier !== '' ? ' (' . self::cleanCustomerText($carrier) . ')' : '')
            . ': ' . self::money($t['shipping']);
        $lines[] = self::taxBasisLabel($t) . ': ' . self::money($t['tax'])
            . (!empty($t['tax_exempt']) ? ' (exempt)' : '');
        $lines[] = ($t['fee_percent'] > 0 ? 'Total before payment-method service fee: ' : 'Total: ')
            . self::money($t['total']);
        if (!($t['fee_percent'] > 0 && $t['payment_method'] === '')) {
            $lines[] = $t['terms_label'] . ': ' . self::money($t['due_now']);
        }
        if ($t['balance'] > 0) {
            $lines[] = $t['balance_label'] . ': ' . self::money($t['balance']);
        }
        if ($t['fee_percent'] > 0) {
            [$feeLabels, $freeLabels] = self::paymentFeeMethodLabels();
            $pct = self::qty($t['fee_percent']) . '%';
            if ($t['payment_method'] !== '' && $t['fee_applies']) {
                $lines[] = 'Paying by: ' . $t['payment_label']
                    . ' — service fee (' . $pct . '): ' . self::money($t['fee_due'])
                    . ($t['balance'] > 0 ? ' on the amount due now' : '');
                $lines[] = 'Due now including service fee: ' . self::money($t['due_now_with_fee']);
                if ($t['balance'] > 0) {
                    $lines[] = 'The ' . $pct . ' service fee also applies to the balance if it is paid by '
                        . implode(' or ', $feeLabels) . '.';
                }
            } elseif ($t['payment_method'] !== '') {
                $lines[] = 'Paying by: ' . $t['payment_label'] . ' (no service fee).';
                $lines[] = 'Paying by ' . implode(' or ', $feeLabels)
                    . ' adds a ' . $pct . ' service fee (' . self::money($t['fee_due'])
                    . ' on the amount due now).';
            } else {
                $lines[] = 'Payment method: not chosen yet — you will choose it on the quote page before accepting.';
                $lines[] = $t['terms_label'] . ' by ' . implode(', ', $freeLabels)
                    . ' (no service fee): ' . self::money($t['due_now']);
                $lines[] = $t['terms_label'] . ' by ' . implode(' or ', $feeLabels)
                    . ' (includes ' . $pct . ' service fee of ' . self::money($t['fee_due']) . '): '
                    . self::money($t['due_now_with_fee']);
            }
        }
        return implode("\n", $lines);
    }
    /** Totals-only summary used when itemized email is turned off. */
    public static function quoteSummaryText(array $quote): string
    {
        $t = self::totals($quote, self::items((int)$quote['quote_id']));
        $lines = ['Subtotal: ' . self::money($t['subtotal'])];
        if ($t['discount'] > 0) $lines[] = self::discountLabel($t) . ': -' . self::money($t['discount']);
        $lines[] = self::shippingLabel($quote) . ': ' . self::money($t['shipping']);
        $lines[] = self::taxBasisLabel($t) . ': ' . self::money($t['tax']);
        $lines[] = 'Total: ' . self::money($t['total']);
        $lines[] = $t['terms_label'] . ': ' . self::money($t['due_now']);
        if ($t['balance'] > 0) $lines[] = $t['balance_label'] . ': ' . self::money($t['balance']);
        return implode("\n", $lines);
    }

    /**
     * Friendly reminder / expired-notice email: quote number, total
     * and amount due both payment ways (via quoteText), valid-until
     * date, customer quote link, and store contact. Returns
     * [subject, body] so Settings preview can render it unsent.
     */
    public static function reminderEmailText(array $quote, string $kind, bool $withHeader = true): array
    {
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Our store';
        $fromName = trim(self::cfg('REMINDER_FROM_NAME', ''));
        if ($fromName === '') $fromName = $store;
        $exp = trim((string)($quote['expiry_date'] ?? ''));
        $expText = ($exp !== '' && $exp !== '0000-00-00')
            ? date('F j, Y', strtotime($exp)) : '';
        $until = self::daysUntilExpiry($quote);
        $lines = ['Hello ' . ($quote['customer_name'] !== '' ? $quote['customer_name'] : 'there') . ',', ''];
        if ($kind === 'expired') {
            $subject = 'Your ' . $store . ' quote ' . $quote['quote_number']
                . ' has expired — we can refresh it';
            $lines[] = 'Just a friendly note: your quote ' . $quote['quote_number']
                . ($expText !== '' ? ' expired on ' . $expText : ' has expired') . '.';
            $lines[] = '';
            $lines[] = 'Here is what was quoted:';
            $lines[] = '';
            $lines[] = self::quoteText($quote);
            $lines[] = '';
            $lines[] = 'Prices and availability can change, so please reply to this email'
                . ' or give us a call and we will happily refresh the quote for you.';
            $lines[] = '';
            $lines[] = 'You can still view the quote here:';
        } else {
            $subject = 'Friendly reminder: your ' . $store . ' quote '
                . $quote['quote_number']
                . ($expText !== '' ? ' is valid until ' . $expText : '');
            $when = '';
            if ($until === 0) $when = ' — it expires today';
            elseif ($until === 1) $when = ' — it expires tomorrow';
            elseif ($until !== null && $until > 1) $when = ' — that is ' . $until . ' days from now';
            $lines[] = 'Just checking in on your quote ' . $quote['quote_number'] . '.'
                . ($expText !== '' ? ' It is valid until ' . $expText . $when . '.' : '');
            $lines[] = '';
            $lines[] = self::quoteText($quote);
            $zqMessage = self::customerMessageText($quote);
            if ($zqMessage !== '') {
                $lines[] = '';
                $lines[] = $zqMessage;
            }
            $lines[] = '';
            $lines[] = self::paymentChoicesText($quote, 'sent_before');
            $lines[] = '';
            $lines[] = 'Your quote / pay link (accept, decline, or ask a question — no login needed):';
        }
        $lines[] = self::plainUrl($quote);
        $terms = trim(self::cfg('TERMS', ''));
        if ($terms !== '' && $kind !== 'expired') {
            $lines[] = '';
            $lines[] = $terms;
        }
        $contact = [];
        foreach (['STORE_TELEPHONE_CUSTSERVICE', 'STORE_TELEPHONE_CUST_SERVICE', 'STORE_PHONE'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $contact[] = 'call ' . trim((string)constant($const));
                break;
            }
        }
        $contactEmail = defined('EMAIL_FROM') ? (string)EMAIL_FROM
            : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string)STORE_OWNER_EMAIL_ADDRESS : '');
        if ($contactEmail !== '') $contact[] = 'email ' . $contactEmail;
        if ($contact !== []) {
            $lines[] = '';
            $lines[] = 'Questions? Just reply to this email, or ' . implode(' / ', $contact) . '.';
        }
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $fromName;
        // Branded HTML part (v1.2.33): same words and figures, with
        // the itemized table, payment choices and pay-link button.
        $hello = 'Hello ' . ($quote['customer_name'] !== ''
            ? self::cleanCustomerText($quote['customer_name']) : 'there') . ',';
        if ($kind === 'expired') {
            $bodyHtml = self::emailParagraph($hello)
                . self::emailParagraph('Just a friendly note: your quote '
                    . $quote['quote_number']
                    . ($expText !== '' ? ' expired on ' . $expText : ' has expired')
                    . '. Here is what was quoted:')
                . self::quoteItemsHtml($quote, self::itemizedEmail())
                . self::emailParagraph('Prices and availability can change, so '
                    . 'please reply to this email or give us a call and we will '
                    . 'happily refresh the quote for you.')
                . self::emailParagraph('You can still view the quote here:')
                . self::payLinkHtml($quote);
        } else {
            $untilText = '';
            if ($until === 0) $untilText = ' — it expires today';
            elseif ($until === 1) $untilText = ' — it expires tomorrow';
            elseif ($until !== null && $until > 1) {
                $untilText = ' — that is ' . $until . ' days from now';
            }
            $bodyHtml = self::emailParagraph($hello)
                . self::emailParagraph('Just checking in on your quote '
                    . $quote['quote_number'] . '.'
                    . ($expText !== '' ? ' It is valid until ' . $expText
                        . $untilText . '.' : ''))
                . self::quoteItemsHtml($quote, self::itemizedEmail());
            $zqMessage = self::customerMessageText($quote);
            if ($zqMessage !== '') $bodyHtml .= self::emailParagraph($zqMessage);
            $bodyHtml .= self::paymentChoicesHtml($quote, 'sent_before')
                . self::payLinkHtml($quote);
        }
        if ($terms !== '' && $kind !== 'expired') {
            $bodyHtml .= self::emailParagraph(self::cleanCustomerText($terms, true));
        }
        if ($contact !== []) {
            $bodyHtml .= self::emailParagraph('Questions? Just reply to this '
                . 'email, or ' . implode(' / ', $contact) . '.');
        }
        $heading = ($kind === 'expired' ? 'Quote expired — we can refresh it'
            : 'Friendly reminder') . ' — quote ' . $quote['quote_number'];
        return [$subject, implode("\n", $lines),
            self::brandedEmailHtml($heading, $bodyHtml, $fromName, $withHeader)];
    }

    /** Itemized lines in the sent quote email? (default on) */
    public static function itemizedEmail(): bool
    {
        return self::cfg('ITEMIZED_EMAIL', 'true') === 'true';
    }
    /** Attach the itemized quote PDF to the sent quote email? (default on) */
    public static function attachQuotePdf(): bool
    {
        return self::cfg('ATTACH_QUOTE_PDF', 'true') === 'true';
    }
    /** Attachment filename for the itemized quote PDF. */
    public static function quotePdfFilename(array $quote): string
    {
        return 'quote-' . preg_replace('/[^A-Za-z0-9-]+/', '-',
            (string)$quote['quote_number']) . '.pdf';
    }
    /**
     * [subject, body, attachments] for the quote email staff send
     * with Save & send / Revise & resend. Preview and send share
     * this builder, so what staff proof is exactly what the
     * customer gets, attachment names included. Callers previewing
     * a not-yet-sent quote pass a copy with status 'sent' so the
     * subject matches the sent email.
     */
    public static function sentQuoteEmail(array $quote, bool $withHeader = true): array
    {
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Our store';
        $subject = $store . ' quote ' . $quote['quote_number'] . ' — '
            . self::statusLabel((string)$quote['status']);
        $lines = ['Hello ' . ($quote['customer_name'] !== '' ? self::cleanCustomerText($quote['customer_name']) : 'there') . ',', ''];
        $lines[] = 'Your quote ' . $quote['quote_number'] . ' is ready:';
        if (self::attachQuotePdf()) {
            $lines[] = 'The itemized quote is attached as a PDF ('
                . self::quotePdfFilename($quote) . ')'
                . (self::itemizedEmail() ? ' and listed below.' : '.');
        }
        $lines[] = '';
        $lines[] = self::itemizedEmail() ? self::quoteText($quote) : self::quoteSummaryText($quote);
        $message = self::customerMessageText($quote);
        if ($message !== '') {
            $lines[] = '';
            $lines[] = $message;
        }
        $exp = trim((string)($quote['expiry_date'] ?? ''));
        if ($exp !== '' && $exp !== '0000-00-00') {
            $lines[] = '';
            $lines[] = 'This quote is valid until ' . date('F j, Y', strtotime($exp)) . '.';
        }
        $lines[] = '';
        $lines[] = self::paymentChoicesText($quote,
            self::attachPaymentForms() ? 'attached' : 'ask');
        $lines[] = '';
        $lines[] = 'Your quote / pay link (accept, decline, or ask a question — no login needed):';
        $lines[] = self::plainUrl($quote);
        $terms = trim(self::cfg('TERMS', ''));
        if ($terms !== '') {
            $lines[] = '';
            $lines[] = self::cleanCustomerText($terms, true);
        }
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $store;
        $attachments = [];
        if (self::attachQuotePdf()) {
            $attachments[] = ['raw_data' => self::pdf($quote),
                'name' => self::quotePdfFilename($quote),
                'mime_type' => 'application/pdf'];
        }
        if (self::attachPaymentForms()) {
            foreach (['check', 'credit_card'] as $formKind) {
                $attachments[] = ['raw_data' => self::paymentFormPdf($quote, $formKind),
                    'name' => ($formKind === 'check' ? 'check' : 'credit-card')
                        . '-authorization-quote-'
                        . preg_replace('/[^A-Za-z0-9-]+/', '-', (string)$quote['quote_number']) . '.pdf',
                    'mime_type' => 'application/pdf'];
            }
        }
        // Branded HTML part (v1.2.33): itemized table with product
        // images, totals/deposit/balance, payment choices, pay link.
        $bodyHtml = self::emailParagraph('Hello '
                . ($quote['customer_name'] !== ''
                    ? self::cleanCustomerText($quote['customer_name']) : 'there') . ',')
            . self::emailParagraph('Your quote ' . $quote['quote_number'] . ' is ready:'
                . (self::attachQuotePdf()
                    ? ' The itemized quote is attached as a PDF ('
                        . self::quotePdfFilename($quote) . ')'
                        . (self::itemizedEmail() ? ' and listed below.' : '.')
                    : ''))
            . self::quoteItemsHtml($quote, self::itemizedEmail());
        if ($message !== '') $bodyHtml .= self::emailParagraph($message);
        if ($exp !== '' && $exp !== '0000-00-00') {
            $bodyHtml .= self::emailParagraph('This quote is valid until '
                . date('F j, Y', strtotime($exp)) . '.');
        }
        $bodyHtml .= self::paymentChoicesHtml($quote,
                self::attachPaymentForms() ? 'attached' : 'ask')
            . self::payLinkHtml($quote);
        if ($terms !== '') {
            $bodyHtml .= self::emailParagraph(self::cleanCustomerText($terms, true));
        }
        $html = self::brandedEmailHtml('Quote ' . $quote['quote_number'],
            $bodyHtml, '', $withHeader);
        return [$subject, implode("\n", $lines), $attachments, $html];
    }

    public static function emailCustomer(array $quote, string $kind, string $note = '', bool $force = false): bool
    {
        if (!$force && self::cfg('EMAIL_CUSTOMER', 'true') !== 'true') return false;
        if ($kind === 'reminder' || $kind === 'expired') {
            [$subject, $body, $html] = self::reminderEmailText($quote, $kind, false);
            $fromName = trim(self::cfg('REMINDER_FROM_NAME', ''));
            return self::sendMail((string)$quote['customer_email'], (string)$quote['customer_name'],
                $subject, $body, $fromName, [], $html);
        }
        if ($kind === 'sent') {
            [$subject, $body, $attachments, $html] = self::sentQuoteEmail($quote, false);
            return self::sendMail((string)$quote['customer_email'], (string)$quote['customer_name'],
                $subject, $body, '', $attachments, $html);
        }
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Our store';
        $subject = $store . ' quote ' . $quote['quote_number'] . ' — ' . self::statusLabel((string)$quote['status']);
        $lines = ['Hello ' . ($quote['customer_name'] !== '' ? $quote['customer_name'] : 'there') . ',', ''];
        if ($kind === 'received') {
            $lines[] = 'We received your quote request ' . $quote['quote_number'] . ' and will price it shortly.';
            $summary = self::questionnaireSummary($quote);
            if ($summary !== []) {
                $lines[] = '';
                $lines[] = 'What you told us (quantities are an estimate — we will confirm pricing and quantities):';
                foreach ($summary as $line) $lines[] = '- ' . $line;
                $lines[] = '';
            }
            $lines[] = 'You can view it any time here:';
        } else {
            $lines[] = 'Your quote ' . $quote['quote_number'] . ' is now: ' . self::statusLabel((string)$quote['status']) . '.';
            if ((int)$quote['orders_id'] > 0) $lines[] = 'Order number: #' . (int)$quote['orders_id'];
            $lines[] = '';
            $lines[] = 'View your quote here:';
        }
        if ($note !== '' && $kind === 'status') { $lines[] = ''; $lines[] = $note; }
        $lines[] = self::plainUrl($quote);
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $store;
        return self::sendMail((string)$quote['customer_email'], (string)$quote['customer_name'], $subject, implode("\n", $lines));
    }

    // -----------------------------------------------------------------
    // Payment authorization forms (v1.2.18)
    // Staff send a quote-specific check or credit-card authorization
    // form from quote detail: preview first, confirm, then email with
    // the PDF attached. The email always lays out the customer's
    // choices with clear totals: the attached form, Zelle (no fee,
    // when a Zelle pay-to is configured), or the quote pay link by
    // card/PayPal (service fee included in that total). No bank or
    // card numbers are collected online or stored.
    // -----------------------------------------------------------------

    /**
     * [subject, body, attachment filename] for a payment-form email.
     * $kind: check | credit_card. Preview and send share this text so
     * what staff proof is exactly what the customer gets.
     */
    public static function paymentFormEmail(array $quote, string $kind, string $note = '', bool $withHeader = true): array
    {
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Our store';
        $t = self::totals($quote, self::items((int)$quote['quote_id']));
        $feePct = $t['fee_percent'] > 0 ? self::qty($t['fee_percent']) . '%' : '';
        $dueLabel = $t['terms_label'];
        $isCheck = $kind !== 'credit_card';
        $formName = $isCheck ? 'Check Authorization' : 'Credit Card Authorization';
        $subject = 'Quote ' . $quote['quote_number'] . ' — '
            . ($isCheck && $feePct !== ''
                ? 'pay by check and save the ' . $feePct . ' service fee'
                : 'payment form attached');
        $lines = ['Hello ' . ($quote['customer_name'] !== '' ? $quote['customer_name'] : 'there') . ',', ''];
        $lines[] = 'Following up on quote ' . $quote['quote_number'] . ' from ' . rtrim($store, '.') . '.';
        $lines[] = 'You have a choice of how to pay — here are the totals for each way:';
        $barrierText = self::barrierText($quote);
        if ($barrierText !== '') { $lines[] = ''; $lines[] = $barrierText; }
        $lines[] = '';
        if ($isCheck) {
            $lines[] = '1. Pay by check — ' . $dueLabel . ': ' . self::money($t['due_now'])
                . ($feePct !== '' ? ' (no service fee — you save ' . self::money($t['fee_due']) . ')' : '');
            $lines[] = '   The ' . $formName . ' form is attached. Print it, fill it out and sign it,'
                . ' and attach a voided check. For your security, please do not send the completed'
                . ' form or your bank information by regular email — call us and we will arrange a'
                . ' secure way to get it to us. Your order is held until the check funds clear,'
                . ' then we release it.';
        } else {
            $lines[] = '1. Pay by credit card using the attached form — ' . $dueLabel . ': '
                . self::money($t['due_now_with_fee'])
                . ($feePct !== '' ? ' (includes the ' . $feePct . ' service fee of '
                    . self::money($t['fee_due']) . ')' : '');
            $lines[] = '   The ' . $formName . ' form is attached. Print it, fill it out and sign it.'
                . ' For your security, please do not send the completed form or your card number'
                . ' by regular email — call us and we will arrange a secure way to get it to us.';
        }
        $n = 2;
        $zelle = self::zellePayTo();
        if ($zelle !== '') {
            $lines[] = '';
            $lines[] = $n++ . '. Pay by Zelle — ' . $dueLabel . ': ' . self::money($t['due_now'])
                . ' (no service fee)';
            $lines[] = '   Send it to ' . $zelle . ' and put quote ' . $quote['quote_number']
                . ' in the memo so we can match it to your quote. Please note: many banks set a'
                . ' daily Zelle limit, so a large payment may need to be split over more than one'
                . ' day — if your bank will not let the full amount go at once, paying by check'
                . ' (option 1) avoids the limit. We release your order once the full amount has'
                . ' arrived in our account.';
        }
        $lines[] = '';
        $lines[] = $n . '. Pay online by card or PayPal — ' . $dueLabel . ': '
            . self::money($t['due_now_with_fee'])
            . ($feePct !== '' ? ' (includes the ' . $feePct . ' service fee of '
                . self::money($t['fee_due']) . ')' : '');
        $lines[] = '   Use your quote link, choose Credit card or PayPal, and accept:';
        $lines[] = '   ' . self::plainUrl($quote);
        if ($t['balance'] > 0) {
            $lines[] = '';
            $lines[] = $t['balance_label'] . ': ' . self::money($t['balance'])
                . ($feePct !== '' ? ' (plus the ' . $feePct
                    . ' service fee if that balance is paid by card or PayPal)' : '') . '.';
        }
        if (trim($note) !== '') { $lines[] = ''; $lines[] = trim($note); }
        $lines[] = '';
        $lines[] = 'Any questions, just reply to this email or call us.';
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $store;
        $address = defined('STORE_NAME_ADDRESS') ? trim((string)STORE_NAME_ADDRESS) : '';
        if ($address !== '') $lines[] = $address;
        foreach (['STORE_TELEPHONE_CUSTSERVICE', 'STORE_TELEPHONE_CUST_SERVICE', 'STORE_PHONE'] as $const) {
            if (defined($const) && trim((string)constant($const)) !== '') {
                $lines[] = trim((string)constant($const));
                break;
            }
        }
        $file = ($isCheck ? 'check' : 'credit-card') . '-authorization-quote-'
            . preg_replace('/[^A-Za-z0-9-]+/', '-', (string)$quote['quote_number']) . '.pdf';
        // Branded HTML part (v1.2.33): same choices and totals.
        $bodyHtml = self::emailParagraph('Hello '
                . ($quote['customer_name'] !== ''
                    ? self::cleanCustomerText($quote['customer_name']) : 'there') . ',')
            . self::emailParagraph('Following up on quote '
                . $quote['quote_number'] . ' from ' . rtrim($store, '.')
                . '. You have a choice of how to pay — here are the totals '
                . 'for each way:');
        if ($barrierText !== '') $bodyHtml .= self::emailParagraph($barrierText);
        $bodyHtml .= self::paymentChoicesHtml($quote, 'attached')
            . self::payLinkHtml($quote);
        if (trim($note) !== '') {
            $bodyHtml .= self::emailParagraph(self::cleanCustomerText($note, true));
        }
        $bodyHtml .= self::emailParagraph('Any questions, just reply to '
            . 'this email or call us.');
        $html = self::brandedEmailHtml($formName . ' — quote '
            . $quote['quote_number'], $bodyHtml, '', $withHeader);
        return [$subject, implode("\n", $lines), $file, $html];
    }

    /** One-page quote-specific authorization form PDF (check or card). */
    public static function paymentFormPdf(array $quote, string $kind): string
    {
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        $t = self::totals($quote, self::items((int)$quote['quote_id']));
        $isCheck = $kind !== 'credit_card';
        $amount = self::pdfMoney($isCheck ? $t['due_now'] : $t['due_now_with_fee']);
        $title = $isCheck ? 'CHECK AUTHORIZATION' : 'CREDIT CARD AUTHORIZATION';
        $cmds = [];
        $text = static function ($x, $y, $size, $bold, $str) use (&$cmds) {
            $str = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'],
                self::pdfText((string)$str));
            $cmds[] = 'BT /' . ($bold ? 'F2' : 'F1') . ' ' . $size
                . ' Tf ' . $x . ' ' . $y . ' Td (' . $str . ') Tj ET';
        };
        $line = static function ($x1, $y, $x2) use (&$cmds) {
            $cmds[] = '0.6 w ' . $x1 . ' ' . $y . ' m ' . $x2 . ' ' . $y . ' l S';
        };
        $wrap = static function ($str, $width) {
            return explode("\n", wordwrap((string)$str, $width, "\n", false));
        };
        [$headerCmds, $y, $logo] = self::pdfHeaderCommands($title,
            ['Quote ' . (string)$quote['quote_number']]);
        $cmds = array_merge($cmds, $headerCmds);
        $y -= 4;
        $intro = $isCheck
            ? 'I authorize ' . $store . ' to debit my bank account for the quote below. '
              . 'I have attached a voided check. I understand the order is held until the funds clear.'
            : 'I authorize ' . $store . ' to charge my credit card for the quote below.';
        foreach ($wrap($intro, 92) as $l) { $text(48, $y, 10.5, false, $l); $y -= 14; }
        $y -= 10;
        $fields = [
            ['Customer / business name', (string)$quote['customer_name']],
            ['Email', (string)$quote['customer_email']],
            ['Phone', (string)($quote['customer_phone'] ?? '')],
            ['Quote number', (string)$quote['quote_number']],
            ['Amount authorized', $amount . '  (' . $t['terms_label'] . ')'],
        ];
        if ($t['balance'] > 0) {
            $fields[] = [$t['balance_label'], self::pdfMoney($t['balance'])];
        }
        if (!$isCheck && $t['fee_percent'] > 0) {
            $fields[] = ['Includes service fee', self::qty($t['fee_percent']) . '% = '
                . self::pdfMoney($t['fee_due'])];
        }
        [, $ar, $ag, $ab] = self::docAccent();
        $accentCmd = round($ar, 3) . ' ' . round($ag, 3) . ' ' . round($ab, 3) . ' rg';
        foreach ($fields as [$label, $value]) {
            $cmds[] = $accentCmd;
            $text(48, $y, 9, true, $label);
            $cmds[] = '0 0 0 rg';
            $text(220, $y, 10.5, false, $value);
            $line(216, $y - 3, 564);
            $y -= 26;
        }
        $y -= 6;
        if ($isCheck) {
            $blank = ['Bank name', 'Name on account', 'Routing number', 'Account number',
                'Check number (from voided check)'];
        } else {
            // No security-code field: card rules forbid keeping it
            // after approval, and a paper form would keep it.
            $blank = ['Name on card', 'Card number', 'Expiration (MM/YY)',
                'Billing ZIP'];
        }
        foreach ($blank as $label) {
            $cmds[] = $accentCmd;
            $text(48, $y, 9, true, $label);
            $cmds[] = '0 0 0 rg';
            $line(216, $y - 3, 564);
            $y -= 26;
        }
        $y -= 14;
        $text(48, $y, 9, true, 'Signature'); $line(216, $y - 3, 420);
        $text(436, $y, 9, true, 'Date'); $line(466, $y - 3, 564);
        $y -= 34;
        $warn = 'For your security, do not return this completed form by regular email. '
            . 'Call the store and we will arrange a secure way to send it'
            . ($isCheck ? ' with your voided check.' : '.');
        foreach ($wrap($warn, 92) as $l) { $text(48, $y, 9.5, true, $l); $y -= 13; }
        $stream = implode("\n", $cmds);
        $objs = [];
        $objs[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '
            . '/Resources << /Font << /F1 4 0 R /F2 5 0 R >> '
            . ($logo !== null ? '/XObject << /Im1 7 0 R >> ' : '')
            . '>> /Contents 6 0 R >>';
        $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        if ($logo !== null) {
            $objs[] = '<< /Type /XObject /Subtype /Image /Width ' . $logo[1]
                . ' /Height ' . $logo[2]
                . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 '
                . '/Filter /DCTDecode /Length ' . strlen($logo[0])
                . " >>\nstream\n" . $logo[0] . "\nendstream";
        }
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        $pdf .= 'trailer << /Size ' . (count($objs) + 1) . ' /Root 1 0 R >>'
            . "\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    /**
     * Email the payment form (PDF attached) after staff preview/confirm.
     * Returns [sent, message]. Logged in the quote timeline.
     */
    public static function sendPaymentForm(int $quoteId, string $kind, string $note = '', int $adminId = 0): array
    {
        $quote = self::getQuote($quoteId);
        if (!$quote) return [false, 'Quote not found'];
        $to = trim((string)$quote['customer_email']);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [false, 'This quote has no valid customer email address.'];
        }
        if (self::items($quoteId) === []) return [false, 'Add at least one line first.'];
        [$subject, $body, $file, $html] = self::paymentFormEmail($quote, $kind, $note, false);
        $pdf = self::paymentFormPdf($quote, $kind);
        $from = defined('EMAIL_FROM') && trim((string)EMAIL_FROM) !== ''
            ? (string)EMAIL_FROM
            : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string)STORE_OWNER_EMAIL_ADDRESS : '');
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        $sent = false;
        if (function_exists('zen_mail')) {
            $result = zen_mail((string)$quote['customer_name'], $to, $subject, $body,
                $store, $from,
                ['EMAIL_MESSAGE_HTML' => $html],
                'zenx_quote',
                [['raw_data' => $pdf, 'name' => $file, 'mime_type' => 'application/pdf']],
                $store, $from);
            $sent = ($result === '' || $result === true);
        }
        $label = $kind === 'credit_card' ? 'Credit Card Authorization' : 'Check Authorization';
        self::addHistory($quoteId, (string)$quote['status'],
            $label . ' form email ' . ($sent ? 'sent to ' . $to : 'FAILED to send to ' . $to)
            . ' (attachment ' . $file . ').', $adminId, $sent);
        return [$sent, $sent
            ? $label . ' form emailed to ' . $to . ' with ' . $file . ' attached.'
            : 'The form email failed to send — check the store mail settings and try again.'];
    }

    public static function emailAdmin(array $quote, string $kind, string $note = ''): void
    {
        if (self::cfg('EMAIL_ADMIN', 'true') !== 'true') return;
        $to = trim(self::cfg('ADMIN_EMAIL', ''));
        if ($to === '' && defined('STORE_OWNER_EMAIL_ADDRESS')) $to = (string)STORE_OWNER_EMAIL_ADDRESS;
        $subjects = [
            'new' => 'New quote request ' . $quote['quote_number'],
            'accepted' => 'Quote ' . $quote['quote_number'] . ' accepted',
            'declined' => 'Quote ' . $quote['quote_number'] . ' declined',
            'question' => 'Question on quote ' . $quote['quote_number'],
            'converted' => 'Quote ' . $quote['quote_number'] . ' converted to order #' . (int)$quote['orders_id'],
            'barrier' => 'Quote ' . $quote['quote_number'] . ' vapor barrier choice recorded',
        ];
        $subject = $subjects[$kind] ?? ('Quote ' . $quote['quote_number'] . ' update');
        $body = $subject . ".\n\nCustomer: " . $quote['customer_name'] . ' <' . $quote['customer_email'] . '>'
            . ($quote['customer_phone'] !== '' ? "\nPhone: " . $quote['customer_phone'] : '')
            . "\nTotal: " . self::money((float)$quote['total'])
            . "\nStatus: " . self::statusLabel((string)$quote['status']);
        if ($kind === 'new') {
            $body .= "\n\nItems:\n" . self::quoteText($quote);
            $summary = self::questionnaireSummary($quote);
            if ($summary !== []) {
                $body .= "\n\nQuestionnaire answers:";
                foreach ($summary as $line) $body .= "\n- " . $line;
                $body .= "\n(Quantities are the customer's estimate — pricing to be confirmed.)";
            }
            $photo = self::photoUrl($quote);
            if ($photo !== '') {
                $body .= "\n\n" . self::photoLabel($quote) . ": " . (strpos($photo, 'http') === 0 ? $photo
                    : rtrim((defined('HTTP_SERVER') ? (string)HTTP_SERVER : ''), '/') . $photo);
            }
            if (trim((string)($quote['customer_notes'] ?? '')) !== '') {
                $body .= "\n\nCustomer notes:\n" . $quote['customer_notes'];
            }
        }
        $body .= ($note !== '' ? "\n\n" . $note : '')
            . "\n\nReview it in Admin > Customers > zenX Quotes.";
        self::sendMail($to, 'Store Admin', $subject, $body);
    }
    // -----------------------------------------------------------------
    // Expiry reminders + follow-up (v1.2.8)
    //
    // Shop mode (ZENX_QUOTE_REMINDER_MODE): auto = reminders + daily
    // digest send themselves on the daily check; manual = nothing
    // sends itself, staff use the follow-up list and the per-quote
    // "Send reminder now" button; off = no automatic anything.
    // The manual button always works in every mode. A per-quote
    // override (reminder_mode column: '' = use shop setting, auto,
    // manual, off) beats the shop mode for automatic sending.
    // Schedule: ZENX_QUOTE_REMINDER_DAYS is a comma list of days
    // before expiry (default "3,1"); each threshold emails once per
    // quote per expiry date (log table dedupe). The expired notice
    // (toggle, default on) emails once after expiry, then no more.
    // -----------------------------------------------------------------

    public static function remindersTable(): string { return self::table('reminders'); }

    /** True once the v1.2.8 columns + log table exist (pre-upgrade guard). */
    public static function hasReminderSchema(): bool
    {
        static $has = null;
        if ($has === null) {
            global $db;
            $r = $db->Execute("SHOW COLUMNS FROM " . self::quotesTable() . " LIKE 'reminder_mode'");
            $has = !$r->EOF;
            if ($has) {
                $r = $db->Execute("SHOW TABLES LIKE '" . self::remindersTable() . "'");
                $has = !$r->EOF;
            }
        }
        return $has;
    }

    /** Shop reminder mode: auto | manual | off. */
    public static function reminderShopMode(): string
    {
        $mode = strtolower(trim(self::cfg('REMINDER_MODE', 'auto')));
        return in_array($mode, ['auto', 'manual', 'off'], true) ? $mode : 'auto';
    }

    /** Effective mode for one quote (per-quote override wins). */
    public static function reminderModeFor(array $quote): string
    {
        $own = strtolower(trim((string)($quote['reminder_mode'] ?? '')));
        if (in_array($own, ['auto', 'manual', 'off'], true)) return $own;
        return self::reminderShopMode();
    }

    public static function reminderModeLabel(string $mode): string
    {
        return ['auto' => 'Auto', 'manual' => 'Manual only', 'off' => 'Off'][$mode] ?? $mode;
    }

    /** Reminder schedule: days-before-expiry thresholds, largest first. */
    public static function reminderThresholds(): array
    {
        $days = [];
        foreach (explode(',', self::cfg('REMINDER_DAYS', '3,1')) as $part) {
            $n = (int)trim($part);
            if ($n > 0 && $n <= 60) $days[$n] = $n;
        }
        $days = array_values($days);
        rsort($days);
        return $days;
    }

    /** Days after sending before a sent/viewed quote needs follow-up. */
    public static function followUpDays(): int
    {
        return max(0, min(60, (int)self::cfg('REMINDER_FOLLOWUP_DAYS', '3')));
    }

    /** Days a recently expired quote stays on the follow-up list. */
    public static function recentlyExpiredDays(): int
    {
        return max(0, min(365, (int)self::cfg('REMINDER_RECENTLY_EXPIRED_DAYS', '30')));
    }

    /** Window after expiry in which the one expired notice may send. */
    public static function expiredNoticeWindowDays(): int
    {
        return max(0, min(90, (int)self::cfg('REMINDER_EXPIRED_NOTICE_WINDOW_DAYS', '7')));
    }

    /** Whole days from today until expiry (negative = past), or null. */
    public static function daysUntilExpiry(array $quote): ?int
    {
        $exp = trim((string)($quote['expiry_date'] ?? ''));
        if ($exp === '' || $exp === '0000-00-00') return null;
        $today = strtotime(date('Y-m-d'));
        $expiry = strtotime(substr($exp, 0, 10));
        if ($expiry === false) return null;
        return (int)round(($expiry - $today) / 86400);
    }

    /** Whole days since the quote was sent (falls back to created). */
    public static function daysSinceSent(array $quote): ?int
    {
        $sent = trim((string)($quote['sent_date'] ?? ''));
        if ($sent === '' || $sent === '0000-00-00 00:00:00') {
            $sent = trim((string)($quote['date_added'] ?? ''));
        }
        if ($sent === '') return null;
        $ts = strtotime(substr($sent, 0, 10));
        if ($ts === false) return null;
        return max(0, (int)round((strtotime(date('Y-m-d')) - $ts) / 86400));
    }

    /**
     * Follow-up state for one quote: needs follow-up when it is
     * sent/viewed and aging (sent at least followUpDays ago) or
     * expiring within the largest reminder threshold (or past
     * expiry), or recently expired (last 30 days) so staff can
     * chase or refresh it. Accepted/declined/converted/cancelled
     * and new/draft never need follow-up.
     */
    public static function followUpInfo(array $quote): array
    {
        $status = (string)($quote['status'] ?? '');
        $since = self::daysSinceSent($quote);
        $until = self::daysUntilExpiry($quote);
        $reasons = [];
        if (in_array($status, ['sent', 'viewed'], true)) {
            if ($until !== null && $until < 0) {
                $reasons[] = 'expired ' . abs($until) . ' day' . (abs($until) === 1 ? '' : 's') . ' ago';
            } elseif ($until !== null && $until <= max(self::reminderThresholds() ?: [0])) {
                $reasons[] = $until === 0 ? 'expires today'
                    : 'expires in ' . $until . ' day' . ($until === 1 ? '' : 's');
            }
            if ($since !== null && $since >= self::followUpDays() && $reasons === []) {
                $reasons[] = 'sent ' . $since . ' day' . ($since === 1 ? '' : 's') . ' ago, no answer yet';
            }
        } elseif ($status === 'expired' && $until !== null && $until >= -self::recentlyExpiredDays()) {
            $reasons[] = $until === 0 ? 'expired today'
                : 'expired ' . abs($until) . ' day' . (abs($until) === 1 ? '' : 's') . ' ago';
        }
        return ['needs' => $reasons !== [], 'reasons' => $reasons,
            'days_since_sent' => $since, 'days_until_expiry' => $until];
    }

    /** SQL fragment (alias q) matching followUpInfo, for list filtering. */
    public static function followUpWhereSql(): string
    {
        $maxThreshold = max(self::reminderThresholds() ?: [0]);
        $aging = self::followUpDays();
        return "((q.status IN ('sent','viewed') AND ("
            . "COALESCE(q.sent_date, q.date_added) <= DATE_SUB(NOW(), INTERVAL " . $aging . " DAY)"
            . " OR (q.expiry_date IS NOT NULL AND q.expiry_date <> '0000-00-00'"
            . " AND q.expiry_date <= DATE_ADD(CURDATE(), INTERVAL " . $maxThreshold . " DAY))))"
            . " OR (q.status = 'expired' AND q.expiry_date IS NOT NULL"
            . " AND q.expiry_date >= DATE_SUB(CURDATE(), INTERVAL " . self::recentlyExpiredDays() . " DAY)))";
    }

    /** All quotes currently needing follow-up, soonest expiry first. */
    public static function followUpQuotes(): array
    {
        $rows = [];
        $r = self::q("SELECT * FROM " . self::quotesTable() . " q WHERE "
            . self::followUpWhereSql()
            . " ORDER BY (q.expiry_date IS NULL), q.expiry_date ASC, q.quote_id ASC");
        while (!$r->EOF) {
            $quote = $r->fields;
            $info = self::followUpInfo($quote);
            if ($info['needs']) $rows[] = ['quote' => $quote, 'info' => $info];
            $r->MoveNext();
        }
        return $rows;
    }

    /** Reminder log rows for one quote, newest first. */
    public static function reminderHistory(int $quoteId): array
    {
        if (!self::hasReminderSchema()) return [];
        $rows = [];
        $r = self::q("SELECT * FROM " . self::remindersTable()
            . " WHERE quote_id = " . $quoteId . " ORDER BY reminder_id DESC");
        while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
        return $rows;
    }

    /** Most recent reminder log row for one quote, or null. */
    public static function lastReminder(int $quoteId): ?array
    {
        $rows = self::reminderHistory($quoteId);
        return $rows[0] ?? null;
    }

    private static function reminderAlreadyLogged(int $quoteId, string $thresholdKey, string $expiryDate): bool
    {
        $r = self::q("SELECT reminder_id FROM " . self::remindersTable()
            . " WHERE quote_id = " . $quoteId
            . " AND threshold_key = '" . zen_db_input($thresholdKey) . "'"
            . " AND expiry_date = '" . zen_db_input($expiryDate) . "' LIMIT 1");
        return !$r->EOF;
    }

    private static function logReminder(array $quote, string $kind, string $thresholdKey, int $adminId = 0): void
    {
        global $db;
        $expiry = trim((string)($quote['expiry_date'] ?? ''));
        $expirySql = ($kind !== 'manual' && $expiry !== '' && $expiry !== '0000-00-00')
            ? "'" . zen_db_input(substr($expiry, 0, 10)) . "'" : 'NULL';
        $db->Execute("INSERT IGNORE INTO " . self::remindersTable()
            . " (quote_id, kind, threshold_key, expiry_date, email_to, admin_id, date_added) VALUES ("
            . (int)$quote['quote_id'] . ",'" . zen_db_input($kind) . "','"
            . zen_db_input($thresholdKey) . "'," . $expirySql . ",'"
            . zen_db_input((string)$quote['customer_email']) . "'," . $adminId . ",NOW())");
        $db->Execute("UPDATE " . self::quotesTable()
            . " SET reminder_sent = 1, reminder_last_sent = NOW(),"
            . " reminder_count = reminder_count + 1 WHERE quote_id = " . (int)$quote['quote_id']);
    }

    /**
     * Re-arm automatic reminders after a resend/revise: the new
     * sending gets its own threshold + expired notices. Manual
     * reminder log rows and the timeline are kept.
     */
    public static function resetReminderCycle(int $quoteId): void
    {
        global $db;
        if (self::hasReminderSchema()) {
            $db->Execute("DELETE FROM " . self::remindersTable()
                . " WHERE quote_id = " . $quoteId . " AND kind IN ('auto','expired')");
        }
        $db->Execute("UPDATE " . self::quotesTable()
            . " SET reminder_sent = 0 WHERE quote_id = " . $quoteId);
    }

    /**
     * Which automatic threshold is due for a quote today, if any.
     * A threshold's window runs from its day until the next smaller
     * threshold (so a missed daily check still catches up once),
     * but a quote first sent after that threshold date skips it —
     * the customer just received the quote.
     */
    public static function reminderDueThreshold(array $quote): ?int
    {
        if (!in_array((string)($quote['status'] ?? ''), ['sent', 'viewed'], true)) return null;
        if (self::reminderModeFor($quote) !== 'auto') return null;
        $until = self::daysUntilExpiry($quote);
        if ($until === null || $until < 0) return null;
        $sent = trim((string)($quote['sent_date'] ?? ''));
        $sentDate = $sent !== '' ? substr($sent, 0, 10) : '';
        $thresholds = self::reminderThresholds();
        foreach ($thresholds as $i => $days) {
            $floor = $thresholds[$i + 1] ?? -1;
            if ($until > $days || $until <= $floor) continue;
            $thresholdDate = date('Y-m-d', strtotime(substr((string)$quote['expiry_date'], 0, 10)
                . ' -' . $days . ' days'));
            if ($sentDate !== '' && $sentDate > $thresholdDate) return null;
            if (self::hasReminderSchema() && self::reminderAlreadyLogged(
                (int)$quote['quote_id'], 'd' . $days, substr((string)$quote['expiry_date'], 0, 10))) {
                return null;
            }
            return $days;
        }
        return null;
    }

    /** Quotes whose expired notice is due (once, within the configured window after expiry). */
    private static function expiredNoticeCandidates(): array
    {
        $rows = [];
        if (self::cfg('REMINDER_EXPIRED_NOTICE', 'true') !== 'true') return $rows;
        $r = self::q("SELECT * FROM " . self::quotesTable()
            . " WHERE status IN ('sent','viewed','expired')"
            . " AND expiry_date IS NOT NULL AND expiry_date <> '0000-00-00'"
            . " AND expiry_date < CURDATE()"
            . " AND expiry_date >= DATE_SUB(CURDATE(), INTERVAL " . self::expiredNoticeWindowDays() . " DAY)"
            . " ORDER BY expiry_date ASC, quote_id ASC");
        while (!$r->EOF) {
            $quote = $r->fields;
            if (self::reminderModeFor($quote) === 'auto'
                && !self::reminderAlreadyLogged((int)$quote['quote_id'], 'expired',
                    substr((string)$quote['expiry_date'], 0, 10))) {
                $rows[] = $quote;
            }
            $r->MoveNext();
        }
        return $rows;
    }

    /** Where the daily digest goes (blank settings fall back sensibly). */
    public static function digestEmail(): string
    {
        $to = trim(self::cfg('REMINDER_DIGEST_EMAIL', ''));
        if ($to === '') $to = trim(self::cfg('ADMIN_EMAIL', ''));
        if ($to === '' && defined('STORE_OWNER_EMAIL_ADDRESS')) {
            $to = (string)STORE_OWNER_EMAIL_ADDRESS;
        }
        return $to;
    }

    /** Digest subject + body for the current follow-up list. */
    public static function digestText(array $followUp): array
    {
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        $subject = $store . ' quotes needing follow-up — ' . date('F j, Y')
            . ' (' . count($followUp) . ')';
        $lines = ['Quotes that need a follow-up today:', ''];
        foreach ($followUp as $entry) {
            $quote = $entry['quote'];
            $info = $entry['info'];
            $line = '- ' . $quote['quote_number'] . ' — ' . $quote['customer_name']
                . ' — ' . self::money((float)$quote['total'])
                . ' — ' . self::statusLabel((string)$quote['status'])
                . ' — ' . implode('; ', $info['reasons']);
            if ($info['days_since_sent'] !== null
                && strpos(implode('; ', $info['reasons']), 'sent ') !== 0) {
                $line .= ' — sent ' . $info['days_since_sent'] . ' day'
                    . ($info['days_since_sent'] === 1 ? '' : 's') . ' ago';
            }
            $last = self::lastReminder((int)$quote['quote_id']);
            $line .= $last
                ? ' — last reminder ' . date('M j', strtotime((string)$last['date_added']))
                : ' — no reminder sent yet';
            if (trim((string)$quote['customer_phone']) !== '') {
                $line .= ' — ' . $quote['customer_phone'];
            }
            $lines[] = $line;
            $lines[] = '  Customer link: ' . self::plainUrl($quote);
        }
        $lines[] = '';
        $lines[] = 'Open Customers > zenX Quotes and tap "Needs follow-up"'
            . ' to work this list, or use "Send reminder now" on a quote.';
        $lines[] = '';
        $lines[] = $store;
        return [$subject, implode("\n", $lines)];
    }

    private static function reminderState(string $key): string
    {
        global $db;
        $r = self::q("SELECT configuration_value FROM "
            . (defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
                : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration')
            . " WHERE configuration_key = 'ZENX_QUOTE_" . $key . "' LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['configuration_value'];
    }

    private static function setReminderState(string $key, string $value): void
    {
        global $db;
        $table = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $db->Execute("UPDATE " . $table . " SET configuration_value = '"
            . zen_db_input($value) . "', last_modified = NOW()"
            . " WHERE configuration_key = 'ZENX_QUOTE_" . $key . "'");
    }

    /**
     * What a reminder run would do right now, without sending or
     * writing anything. Used by Settings preview and cron --preview.
     */
    public static function previewReminders(): array
    {
        $due = [];
        $r = self::q("SELECT * FROM " . self::quotesTable()
            . " WHERE status IN ('sent','viewed')"
            . " AND expiry_date IS NOT NULL AND expiry_date <> '0000-00-00'"
            . " AND expiry_date >= CURDATE() ORDER BY expiry_date ASC, quote_id ASC");
        while (!$r->EOF) {
            $quote = $r->fields;
            $days = self::reminderDueThreshold($quote);
            if ($days !== null) $due[] = ['quote' => $quote, 'threshold_days' => $days];
            $r->MoveNext();
        }
        $expiredNotices = self::hasReminderSchema() ? self::expiredNoticeCandidates() : [];
        $pastExpiry = [];
        $r = self::q("SELECT * FROM " . self::quotesTable()
            . " WHERE status IN ('sent','viewed')"
            . " AND expiry_date IS NOT NULL AND expiry_date <> '0000-00-00'"
            . " AND expiry_date < CURDATE() ORDER BY expiry_date ASC, quote_id ASC");
        while (!$r->EOF) { $pastExpiry[] = $r->fields; $r->MoveNext(); }
        $followUp = self::followUpQuotes();
        [$digestSubject, $digestBody] = self::digestText($followUp);
        $sample = null;
        if ($due !== []) {
            $sample = self::reminderEmailText($due[0]['quote'], 'reminder');
        } elseif ($expiredNotices !== []) {
            $sample = self::reminderEmailText($expiredNotices[0], 'expired');
        }
        return [
            'mode' => self::reminderShopMode(),
            'thresholds' => self::reminderThresholds(),
            'expired_notice' => self::cfg('REMINDER_EXPIRED_NOTICE', 'true') === 'true',
            'digest_enabled' => self::cfg('REMINDER_DIGEST', 'true') === 'true',
            'digest_email' => self::digestEmail(),
            'last_run' => self::hasReminderSchema() ? self::reminderState('REMINDER_LAST_RUN') : '',
            'digest_last' => self::hasReminderSchema() ? self::reminderState('REMINDER_DIGEST_LAST') : '',
            'due' => $due,
            'expired_notices' => $expiredNotices,
            'past_expiry' => $pastExpiry,
            'follow_up' => $followUp,
            'digest_subject' => $digestSubject,
            'digest_body' => $digestBody,
            'sample_email' => $sample,
        ];
    }

    /**
     * The daily reminder check. Triggered throttled (once per day)
     * from the admin quotes page, or forced from Settings / cron.
     * Auto mode sends due threshold reminders, expired notices and
     * the daily digest. Manual/off modes only mark past-expiry
     * quotes expired — nothing emails itself. Returns a summary.
     */
    public static function runReminders(bool $force = false, int $adminId = 0): array
    {
        global $db;
        $result = ['ran' => false, 'skipped' => '', 'mode' => self::reminderShopMode(),
            'reminders_sent' => 0, 'expired_marked' => 0, 'expired_notices_sent' => 0,
            'digest_sent' => false, 'follow_up_count' => 0];
        if (!self::hasReminderSchema()) {
            $result['skipped'] = 'reminder schema not installed yet';
            return $result;
        }
        $today = date('Y-m-d');
        if (!$force && self::reminderState('REMINDER_LAST_RUN') === $today) {
            $result['skipped'] = 'already ran today';
            return $result;
        }
        $result['ran'] = true;
        $auto = $result['mode'] === 'auto';
        $emailCustomer = self::cfg('EMAIL_CUSTOMER', 'true') === 'true';
        if ($auto && $emailCustomer) {
            $preview = self::previewReminders();
            foreach ($preview['due'] as $entry) {
                $quote = $entry['quote'];
                self::emailCustomer($quote, 'reminder');
                self::logReminder($quote, 'auto', 'd' . $entry['threshold_days'], $adminId);
                self::addHistory((int)$quote['quote_id'], (string)$quote['status'],
                    'Automatic expiry reminder emailed to customer ('
                    . $entry['threshold_days'] . ' day' . ($entry['threshold_days'] === 1 ? '' : 's')
                    . ' before expiry).', $adminId, true);
                $result['reminders_sent']++;
            }
        }
        // Mark past-expiry quotes expired in every mode (status truth);
        // the final notice only goes out in Auto for Auto quotes.
        $noticeIds = [];
        if ($auto && $emailCustomer) {
            foreach (self::expiredNoticeCandidates() as $quote) {
                $noticeIds[(int)$quote['quote_id']] = $quote;
            }
        }
        $result['expired_marked'] = self::expireSweep();
        foreach ($noticeIds as $quote) {
            $fresh = self::getQuote((int)$quote['quote_id']) ?: $quote;
            self::emailCustomer($fresh, 'expired');
            self::logReminder($fresh, 'expired', 'expired', $adminId);
            self::addHistory((int)$fresh['quote_id'], 'expired',
                'Expired notice emailed to customer. No more automatic reminders for this quote.',
                $adminId, true);
            $result['expired_notices_sent']++;
        }
        $followUp = self::followUpQuotes();
        $result['follow_up_count'] = count($followUp);
        if ($auto && self::cfg('REMINDER_DIGEST', 'true') === 'true'
            && $followUp !== [] && self::reminderState('REMINDER_DIGEST_LAST') !== $today) {
            $to = self::digestEmail();
            if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
                [$subject, $body] = self::digestText($followUp);
                self::sendMail($to, 'Store Admin', $subject, $body);
                self::setReminderState('REMINDER_DIGEST_LAST', $today);
                $result['digest_sent'] = true;
            }
        }
        self::setReminderState('REMINDER_LAST_RUN', $today);
        return $result;
    }

    /**
     * Staff "Send reminder now". Always available in every shop and
     * per-quote mode (the admin confirms first); logged as manual.
     * Returns [sent, message].
     */
    public static function sendManualReminder(int $quoteId, int $adminId = 0): array
    {
        $quote = self::getQuote($quoteId);
        if (!$quote) return [false, 'Quote not found'];
        if (!in_array((string)$quote['status'], ['sent', 'viewed', 'expired'], true)) {
            return [false, 'Reminders can only be sent on sent, viewed or expired quotes — '
                . 'this quote is ' . self::statusLabel((string)$quote['status']) . '.'];
        }
        if (!filter_var((string)$quote['customer_email'], FILTER_VALIDATE_EMAIL)) {
            return [false, 'This quote has no valid customer email address.'];
        }
        $kind = ((string)$quote['status'] === 'expired' || self::isExpired($quote))
            ? 'expired' : 'reminder';
        if (!self::emailCustomer($quote, $kind, '', true)) {
            return [false, 'The reminder email could not be sent to '
                . $quote['customer_email'] . ' — nothing was emailed. '
                . 'Check the store email settings, then try again.'];
        }
        if (self::hasReminderSchema()) {
            self::logReminder($quote, 'manual', 'manual', $adminId);
        }
        $mode = self::reminderModeFor($quote);
        self::addHistory($quoteId, (string)$quote['status'],
            'Manual reminder emailed to customer by staff'
            . ($mode !== 'auto' ? ' (reminder mode for this quote: '
                . self::reminderModeLabel($mode) . ' — sent anyway at staff request)' : '')
            . '.', $adminId, true);
        return [true, 'Reminder emailed to ' . $quote['customer_email']
            . ' for quote ' . $quote['quote_number']];
    }

    /** Back-compat: old button entry point now runs the full check. */
    public static function sendReminders(): int
    {
        $result = self::runReminders(true);
        return $result['reminders_sent'] + $result['expired_notices_sent'];
    }

    /**
     * Accept a quote. Catalog-only quotes load the cart at quoted prices
     * (session override + order-total adjustment) and go to normal
     * checkout for the amount due. Quotes with free-text lines convert
     * directly to an order at the exact quoted prices.
     * Returns [mode, error] where mode is 'checkout' or 'order'.
     */
    public static function acceptQuote(array $quote, string $paymentMethod = ''): array
    {
        global $db;
        if (in_array($quote['status'], ['converted', 'declined', 'cancelled'], true)) {
            return ['', 'This quote is ' . self::statusLabel((string)$quote['status']) . ' and can no longer be accepted.'];
        }
        if (self::isExpired($quote) || $quote['status'] === 'expired') {
            if ($quote['status'] !== 'expired') self::setStatus((int)$quote['quote_id'], 'expired', 'Quote expired before acceptance.', 0, false);
            return ['', 'This quote has expired. Please contact us and we will re-quote it.'];
        }
        if (!in_array($quote['status'], ['sent', 'viewed', 'accepted'], true)) {
            return ['', 'This quote is not ready to accept yet. We will email you when it is priced.'];
        }
        $items = self::items((int)$quote['quote_id']);
        if ($items === []) return ['', 'This quote has no items.'];
        // Vapor barrier choice (v1.2.19): add / already have /
        // opt-out acknowledgment / wood-other subfloor, before pay.
        $barrierInfo = self::barrierInfo($quote, $items);
        if ($barrierInfo['required']) {
            return ['', 'Please make your ' . $barrierInfo['label'] . ' choice above before accepting: add it, tell us you already have a vapor barrier, opt out with the acknowledgment, or record a wood/other subfloor.'];
        }
        // Payment choice: posted choice wins, else the stored/admin
        // preset. When a service fee is configured the customer must
        // pick before accepting, so the fee is never a surprise.
        $chosen = self::normalizePaymentMethod($paymentMethod);
        if ($chosen === '') $chosen = self::normalizePaymentMethod($quote['payment_method'] ?? '');
        if (self::paymentFeePercent() > 0 && $chosen === '') {
            return ['', 'Please choose how you will be paying before accepting.'];
        }
        if ($chosen !== '' && $chosen !== (string)($quote['payment_method'] ?? '')) {
            self::setPaymentMethod((int)$quote['quote_id'], $chosen);
            $quote['payment_method'] = $chosen;
            self::addHistory((int)$quote['quote_id'], (string)$quote['status'],
                'Customer chose to pay by ' . self::paymentLabel($chosen) . '.', 0, false);
        }
        if ($quote['status'] !== 'accepted') {
            $quote = self::setStatus((int)$quote['quote_id'], 'accepted', 'Customer accepted the quote.', 0, false);
            self::emailAdmin($quote, 'accepted');
        }
        $hasFreeText = false;
        foreach ($items as $it) if ((int)$it['products_id'] <= 0) $hasFreeText = true;
        if ($hasFreeText || !isset($_SESSION['cart']) || !is_object($_SESSION['cart'])) {
            [$orderId, $err] = self::convertToOrder($quote);
            return $err === '' ? ['order', ''] : ['', $err];
        }
        // Load cart with quoted lines; remember quoted unit prices and the
        // exact amount due so checkout charges the quote, not catalog drift.
        $_SESSION['cart']->reset(true);
        $priceMap = [];
        // Add up lines for the same product with the same options
        // first: add_cart() replaces the quantity of a line already
        // in the cart instead of adding to it, so two rooms of the
        // same floor would otherwise order only the second room.
        $cartLines = [];
        foreach ($items as $it) {
            $attrs = self::cartAttributes($it['attributes'] ?? '');
            $cartQty = (float)$it['qty'];
            $cartPrice = (float)$it['unit_price'];
            // Carton lines priced from a per-sq-ft catalog: the cart
            // quantity for such flooring is square feet, so load total
            // coverage at the per-sq-ft price (carton price / coverage).
            if (($it['unit_basis'] ?? 'each') === 'carton' && (float)($it['coverage_sqft'] ?? 0) > 0
                && self::cfg('AREA_PRICE_BASIS', 'per_sqft') !== 'per_carton') {
                $cartQty = round((float)$it['qty'] * (float)$it['coverage_sqft'], 2);
                $cartPrice = round((float)$it['unit_price'] / (float)$it['coverage_sqft'], 4);
            }
            $key = (int)$it['products_id'] . '|' . json_encode($attrs);
            if (!isset($cartLines[$key])) {
                $cartLines[$key] = ['products_id' => (int)$it['products_id'],
                    'qty' => 0.0, 'attrs' => $attrs];
            }
            $cartLines[$key]['qty'] += $cartQty;
            $priceMap[(int)$it['products_id']] = $cartPrice;
        }
        foreach ($cartLines as $cartLine) {
            $_SESSION['cart']->add_cart($cartLine['products_id'],
                $cartLine['qty'], $cartLine['attrs'], false);
        }
        $t = self::totals($quote, $items);
        $_SESSION['zenx_quote_checkout'] = [
            'cart' => self::cartSnapshot(),
            'quote_id' => (int)$quote['quote_id'],
            'quote_number' => (string)$quote['quote_number'],
            'due_now' => $t['due_now'],
            'total' => $t['total'],
            'payment_method' => $t['payment_method'],
            'fee_percent' => $t['fee_percent'],
            'fee_due' => $t['fee_due'],
            'fee_applies' => $t['fee_applies'],
            'prices' => $priceMap,
            'fulfillment' => (string)($quote['fulfillment'] ?? 'either'),
            'shipping_amount' => $t['shipping'],
            'shipping_carrier' => trim((string)($quote['shipping_carrier'] ?? '')),
            'fulfillment_location' => trim((string)($quote['fulfillment_location'] ?? '')),
            'barrier_text' => self::barrierText($quote, $items),
        ];
        $_SESSION['shipping'] = self::checkoutShippingSelection();
        // Preselect the matching checkout payment method when the
        // store has it installed; the customer can still switch at
        // checkout, and the quote adjustment follows the method
        // actually selected there (fee charged exactly once).
        $payMap = [];
        foreach (explode(',', (string)(defined('ZENX_QUOTE_PAYMENT_MODULES') ? ZENX_QUOTE_PAYMENT_MODULES : '')) as $pair) {
            [$choice, $module] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
            if ($choice !== '' && preg_match('/^\w+$/', $module)) $payMap[$choice] = $module;
        }
        $payCode = $payMap[$t['payment_method']] ?? '';
        if ($payCode !== '' && defined('MODULE_PAYMENT_INSTALLED')
            && in_array($payCode . '.php', explode(';', (string)MODULE_PAYMENT_INSTALLED), true)) {
            $_SESSION['payment'] = $payCode;
        }
        return ['checkout', ''];
    }
    /** Product (with options) => quantity for what is in the cart now. */
    public static function cartSnapshot(): array
    {
        $snapshot = [];
        foreach ((array)($_SESSION['cart']->contents ?? []) as $uprid => $line) {
            $snapshot[(string)$uprid] = round((float)($line['qty'] ?? 0), 4);
        }
        ksort($snapshot);
        return $snapshot;
    }

    /**
     * Why the accepted quote in this session can no longer be paid:
     * '' when it still can. The quote is read again from the database,
     * and the cart must still hold exactly what Accept put in it.
     */
    public static function checkoutProblem(): string
    {
        $session = $_SESSION['zenx_quote_checkout'] ?? [];
        if (empty($session['quote_id'])) return '';
        $quote = self::getQuote((int)$session['quote_id']);
        if (!$quote || (int)$quote['orders_id'] > 0 || $quote['status'] !== 'accepted' || self::isExpired($quote)) {
            return 'That quote can no longer be paid. Please open your quote link to see its status.';
        }
        $t = self::totals($quote, self::items((int)$quote['quote_id']));
        foreach (['total', 'due_now', 'fee_due'] as $key) {
            if (abs((float)($t[$key] ?? 0) - (float)($session[$key] ?? 0)) >= 0.005) {
                return 'Your quote has changed. Please open your quote link and accept it again.';
            }
        }
        if (!isset($session['cart']) || $session['cart'] !== self::cartSnapshot()) {
            return 'Your cart changed, so the quoted price no longer applies. '
                . 'If you just logged in, items saved in your account cart may '
                . 'have been added to it. To pay your quote, open your quote '
                . 'link and accept it again.';
        }
        return '';
    }

    /** Drop the quote price and its shipping choice from this session. */
    public static function clearCheckout(): void
    {
        unset($_SESSION['zenx_quote_checkout'], $_SESSION['shipping']);
    }

    /**
     * The one shipping method an accepted quote may check out with.
     * Pickup/vendor pickup check out at the quoted amount (usually $0);
     * local delivery, parcel/freight shipping and job-site use the exact
     * shipping amount priced on the quote. An unresolved "either"
     * quote is delivery when shipping was priced, otherwise pickup.
     * Older accepted-quote sessions (before these fields were stored)
     * are backfilled from the quote record, so an already-accepted
     * quote does not need to be accepted again.
     */
    public static function checkoutShippingSelection(): ?array
    {
        if (empty($_SESSION['zenx_quote_checkout']['quote_id'])) return null;
        $session = &$_SESSION['zenx_quote_checkout'];
        if (!isset($session['fulfillment'], $session['shipping_amount'])) {
            $quote = self::getQuote((int)$session['quote_id']);
            if ($quote) {
                $session['fulfillment'] = (string)($quote['fulfillment'] ?? 'either');
                $session['shipping_amount'] = round((float)($quote['shipping_amount'] ?? 0), 2);
                $session['shipping_carrier'] = trim((string)($quote['shipping_carrier'] ?? ''));
                $session['fulfillment_location'] = trim((string)($quote['fulfillment_location'] ?? ''));
            }
        }
        $fulfillment = self::normalizeFulfillment($session['fulfillment'] ?? 'either');
        $amount = round(max(0.0, (float)($session['shipping_amount'] ?? 0)), 2);
        $types = self::fulfillmentTypes();
        if ($fulfillment === 'pickup' || $fulfillment === 'vendor_pickup') {
            $title = $types[$fulfillment] ?? 'Store Pickup';
            $location = trim((string)($session['fulfillment_location'] ?? ''));
            if ($location !== '') {
                // Pickup at a named place (e.g. a vendor branch) is
                // not "Pickup at store": name the place so the order
                // and staff work plan read it right.
                $title = 'Pickup at ' . $location;
            }
            return ['id' => 'zenxquote_pickup', 'title' => $title, 'cost' => $amount];
        }
        if ($fulfillment === 'either' && $amount <= 0) {
            return ['id' => 'zenxquote_pickup', 'title' => 'Store Pickup', 'cost' => 0.0];
        }
        $title = self::shippingLabel(['fulfillment' => $fulfillment]);
        $carrier = trim((string)($session['shipping_carrier'] ?? ''));
        if (($fulfillment === 'ship_parcel' || $fulfillment === 'ship_freight')
            && $carrier !== '') {
            $title .= ' (' . $carrier . ')';
        }
        return ['id' => 'zenxquote_delivery', 'title' => $title, 'cost' => $amount];
    }

    /** Create a real order at exact quoted prices (free-text quotes / admin). */
    public static function convertToOrder(array $quote, int $adminId = 0): array
    {
        global $db;
        if ((int)$quote['orders_id'] > 0) return [(int)$quote['orders_id'], ''];
        $items = self::items((int)$quote['quote_id']);
        if ($items === []) return [0, 'This quote has no items.'];
        $barrierInfo = self::barrierInfo($quote, $items);
        if ($barrierInfo['required']) {
            return [0, 'Record the customer ' . $barrierInfo['label'] . ' choice first (add it, already has a barrier, opt-out acknowledgment, or wood/other subfloor) — see the Vapor barrier card on this quote.'];
        }
        $t = self::totals($quote, $items);
        $name = (string)$quote['customer_name'];
        $currency = defined('DEFAULT_CURRENCY') ? (string)DEFAULT_CURRENCY : 'USD';
        $address = self::orderAddress($quote);
        $db->Execute("INSERT INTO " . TABLE_ORDERS
            . " (customers_id, customers_name, customers_company, customers_street_address, customers_city,"
            . " customers_postcode, customers_state, customers_country, customers_telephone, customers_email_address,"
            . " delivery_name, delivery_company, billing_name, billing_company, payment_method, payment_module_code,"
            . " shipping_method, shipping_module_code, currency, currency_value, order_total, order_tax,"
            . " orders_status, date_purchased, last_modified) VALUES ("
            . (int)$quote['customers_id'] . ",'" . zen_db_input($name) . "','"
            . zen_db_input((string)$quote['customer_company']) . "','','','','','','"
            . zen_db_input((string)$quote['customer_phone']) . "','"
            . zen_db_input((string)$quote['customer_email']) . "','"
            . zen_db_input($name) . "','" . zen_db_input((string)$quote['customer_company']) . "','"
            . zen_db_input($name) . "','" . zen_db_input((string)$quote['customer_company']) . "','"
            . zen_db_input($t['payment_method'] !== '' ? $t['payment_label'] . ' (quote ' . $quote['quote_number'] . ')' : 'Quote ' . $quote['quote_number']) . "','','"
            . zen_db_input(self::fulfillmentLabel($quote)
                . (self::fulfillmentDetail($quote) !== '' ? ' — ' . self::fulfillmentDetail($quote) : '')) . "','','"
            . zen_db_input($currency) . "',1," . ($t['fee_applies'] ? $t['total_with_fee'] : $t['total']) . "," . $t['tax'] . "," . self::newOrderStatus() . ",NOW(),NOW())");
        $orderId = (int)$db->Insert_ID();
        $set = [];
        foreach (['customers', 'delivery', 'billing'] as $who) {
            foreach (['street_address' => 'street', 'city' => 'city', 'state' => 'state',
                'postcode' => 'zip', 'country' => 'country'] as $column => $key) {
                $set[] = $who . '_' . $column . " = '" . zen_db_input($address[$key]) . "'";
            }
            $set[] = $who . '_address_format_id = ' . (int)$address['format'];
        }
        $db->Execute("UPDATE " . TABLE_ORDERS . " SET " . implode(', ', $set) . " WHERE orders_id = " . $orderId);
        $orderWeight = 0.0;
        foreach ($items as $it) {
            // Order/stock units mirror normal checkout (v1.2.20):
            // carton lines priced per sq ft order as total coverage
            // at the per-sq-ft price, so stock deduction below moves
            // the same quantity checkout would. Direct conversion
            // used to skip stock entirely.
            $orderQty = (float)$it['qty'];
            $orderPrice = (float)$it['unit_price'];
            if (($it['unit_basis'] ?? 'each') === 'carton'
                && (float)($it['coverage_sqft'] ?? 0) > 0
                && self::cfg('AREA_PRICE_BASIS', 'per_sqft') !== 'per_carton') {
                $orderQty = round((float)$it['qty'] * (float)$it['coverage_sqft'], 2);
                $orderPrice = round((float)$it['unit_price'] / (float)$it['coverage_sqft'], 4);
            }
            $unitWeight = self::catalogWeight((int)$it['products_id']);
            $orderWeight += $orderQty * $unitWeight;
            $db->Execute("INSERT INTO " . TABLE_ORDERS_PRODUCTS
                . " (orders_id, products_id, products_model, products_name, products_price, final_price,"
                . " products_tax, products_quantity, products_prid, products_weight) VALUES ("
                . $orderId . "," . (int)$it['products_id'] . ",'" . zen_db_input((string)$it['products_model']) . "','"
                . zen_db_input((string)$it['products_name']) . "'," . $orderPrice . ","
                . $orderPrice . ","
                . (($t['tax_mode'] === 'auto' && !$t['tax_exempt']
                    && !$t['tax_override'] && self::itemTaxable($it))
                    ? $t['tax_rate'] : 0)
                . "," . $orderQty . ",'"
                . (int)$it['products_id'] . "'," . $unitWeight . ")");
            self::addOrderAttributes($orderId, (int)$db->Insert_ID(), $it);
            // Stock deduction, same rule as core checkout: only when
            // STOCK_LIMITED is on; sold-out handling mirrors core.
            if ((int)$it['products_id'] > 0
                && (!defined('STOCK_LIMITED') || STOCK_LIMITED === 'true')) {
                $stockRow = self::q("SELECT products_quantity FROM " . TABLE_PRODUCTS
                    . " WHERE products_id = " . (int)$it['products_id'] . " LIMIT 1");
                if (!$stockRow->EOF) {
                    $stockLeft = (float)$stockRow->fields['products_quantity'] - $orderQty;
                    $statusSql = ($stockLeft <= 0 && defined('SHOW_PRODUCTS_SOLD_OUT')
                        && SHOW_PRODUCTS_SOLD_OUT == '0') ? ", products_status = 0" : '';
                    $db->Execute("UPDATE " . TABLE_PRODUCTS
                        . " SET products_quantity = " . $stockLeft
                        . ", products_ordered = products_ordered + " . $orderQty
                        . $statusSql
                        . " WHERE products_id = " . (int)$it['products_id'] . " LIMIT 1");
                }
            }
        }
        $db->Execute("UPDATE " . TABLE_ORDERS . " SET order_weight = "
            . round($orderWeight, 4) . " WHERE orders_id = " . $orderId);
        $totals = [
            ['Sub-Total:', $t['subtotal'], 'ot_subtotal', 100],
        ];
        if ($t['discount'] > 0) $totals[] = ['Discount:', -$t['discount'], 'ot_zenx_quote_discount', 200];
        $totals[] = [self::shippingLabel($quote) . ':', $t['shipping'], 'ot_shipping', 300];
        $totals[] = [self::taxLabel($t) . ':', $t['tax'], 'ot_tax', 400];
        if ($t['fee_applies']) {
            $totals[] = ['Service fee (' . self::qty($t['fee_percent']) . '%):', $t['fee_full'], 'ot_paymentmodulefee', 500];
        }
        $totals[] = ['Total:', $t['fee_applies'] ? $t['total_with_fee'] : $t['total'], 'ot_total', 999];
        foreach ($totals as [$title, $value, $class, $sort]) {
            $db->Execute("INSERT INTO " . TABLE_ORDERS_TOTAL
                . " (orders_id, title, text, value, class, sort_order) VALUES ("
                . $orderId . ",'" . zen_db_input($title) . "','" . zen_db_input(self::money($value)) . "',"
                . $value . ",'" . $class . "'," . $sort . ")");
        }
        $barrierText = self::barrierText($quote, $items);
        $comment = 'Created from quote ' . $quote['quote_number'] . '. '
            . ($barrierText !== '' ? $barrierText . ' ' : '')
            . (!empty($t['tax_exempt']) ? 'Tax exempt. ' : '')
            . 'Total ' . self::money($t['fee_applies'] ? $t['total_with_fee'] : $t['total'])
            . ($t['payment_method'] !== '' ? ' paying by ' . $t['payment_label'] : '')
            . ($t['fee_applies'] ? ' including ' . self::qty($t['fee_percent']) . '% service fee ' . self::money($t['fee_full']) : '')
            . '; ' . lcfirst($t['terms_label']) . ' ' . self::money($t['due_now_payable'])
            . ($t['balance'] > 0 ? ', ' . lcfirst($t['balance_label']) . ' ' . self::money($t['balance'])
                . ' (order total is the full quote total; the balance is still owed)' : '') . '.';
        $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY
            . " (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES ("
            . $orderId . "," . self::newOrderStatus() . ",NOW(),0,'" . zen_db_input($comment) . "')");
        $db->Execute("UPDATE " . self::quotesTable() . " SET orders_id = " . $orderId
            . " WHERE quote_id = " . (int)$quote['quote_id']);
        $fresh = self::getQuote((int)$quote['quote_id']);
        self::setStatus((int)$quote['quote_id'], 'converted', 'Converted to order #' . $orderId . '.', $adminId, false);
        self::emailCustomer(self::getQuote((int)$quote['quote_id']), 'status',
            'Your quote is now order #' . $orderId . '. ' . $comment);
        self::emailAdmin(self::getQuote((int)$quote['quote_id']), 'converted');
        return [$orderId, ''];
    }
    /** Delivery address from the request, else the account's default. */
    private static function orderAddress(array $quote): array
    {
        $answers = self::questionnaireAnswers($quote);
        if (is_array($answers['answers'] ?? null)) $answers = array_merge($answers, $answers['answers']);
        $address = self::deliveryAddressFromAnswers($answers);
        if ($address['street'] === '' && (int)$quote['customers_id'] > 0) {
            $address = self::customerPrefill((int)$quote['customers_id']);
        }
        // The customer's own country when they gave one (quote
        // form country field, or their account address), else the
        // store's country. A customer abroad must not get an order
        // addressed to the store's country.
        $countryName = trim((string)($answers['country'] ?? ''));
        $country = defined('STORE_COUNTRY') ? (int)STORE_COUNTRY : 223;
        $r = null;
        if ($countryName !== '') {
            $r = self::q("SELECT countries_name, address_format_id FROM "
                . TABLE_COUNTRIES . " WHERE countries_name = '"
                . zen_db_input($countryName) . "'"
                . " OR countries_iso_code_2 = '"
                . zen_db_input(strtoupper(substr($countryName, 0, 2))) . "'"
                . " OR countries_iso_code_3 = '"
                . zen_db_input(strtoupper(substr($countryName, 0, 3))) . "'"
                . " LIMIT 1");
            if ($r->EOF) $r = null;
        }
        if ($r === null && (int)$quote['customers_id'] > 0) {
            $addressBook = defined('TABLE_ADDRESS_BOOK')
                ? TABLE_ADDRESS_BOOK
                : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'address_book');
            $customers = defined('TABLE_CUSTOMERS') ? TABLE_CUSTOMERS
                : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'customers');
            $r = self::q("SELECT c.countries_name, c.address_format_id FROM "
                . $customers . " cu JOIN " . $addressBook . " ab"
                . " ON ab.address_book_id = cu.customers_default_address_id"
                . " JOIN " . TABLE_COUNTRIES . " c"
                . " ON c.countries_id = ab.entry_country_id"
                . " WHERE cu.customers_id = " . (int)$quote['customers_id']
                . " LIMIT 1");
            if ($r->EOF) $r = null;
        }
        if ($r === null) {
            $r = self::q("SELECT countries_name, address_format_id FROM "
                . TABLE_COUNTRIES . " WHERE countries_id = " . $country
                . " LIMIT 1");
        }
        return [
            'street' => (string)($address['street'] ?? ''),
            'city' => (string)($address['city'] ?? ''),
            'state' => (string)($address['state'] ?? ''),
            'zip' => (string)($address['zip'] ?? ''),
            'country' => $r->EOF ? '' : (string)$r->fields['countries_name'],
            // Defensive: a country row with a missing/zero address
            // format must never write format 0 onto the order (the
            // address then renders blank in admin/invoices); fall
            // back to the stock default format instead.
            'format' => (!$r->EOF && (int)$r->fields['address_format_id'] > 0)
                ? (int)$r->fields['address_format_id'] : 1,
        ];
    }

    /**
     * Stored product options, normalized to
     * option id => list of ['value' => value id, 'text' => typed text].
     * Accepts every shape older versions saved: option => value id,
     * option => [value ids], checkbox keys "option_chkValue", and
     * the current {"options": {...}, "values": {option: text}}.
     * The admin form sanitizer saves JSON with &quot; entities, so
     * decode first.
     */
    public static function normalizeAttributes($raw): array
    {
        if (is_string($raw)) {
            $text = trim($raw);
            for ($i = 0; $i < 3 && strpos($text, '&') !== false; $i++) {
                $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            }
            $decoded = json_decode($text, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) return [];
        $texts = [];
        if (isset($raw['options']) && is_array($raw['options'])) {
            foreach ((array)($raw['values'] ?? []) as $option => $value) {
                if (is_scalar($value)) $texts[(int)$option] = (string)$value;
            }
            $raw = $raw['options'];
        }
        $textId = defined('PRODUCTS_OPTIONS_VALUES_TEXT_ID')
            ? (int)PRODUCTS_OPTIONS_VALUES_TEXT_ID : 0;
        $out = [];
        foreach ($raw as $option => $value) {
            if (is_string($option)
                && preg_match('/^(\d+)_chk(\d+)$/', $option, $m)) {
                $option = (int)$m[1];
                $value = (int)$m[2];
            }
            $option = (int)$option;
            if ($option <= 0) continue;
            foreach (is_array($value) ? $value : [$value] as $one) {
                if (is_array($one)) {
                    $text = (string)($one['text'] ?? '');
                    $one = $one['value'] ?? 0;
                } else {
                    $text = '';
                }
                $one = (int)$one;
                if ($one <= 0 && $text === '') continue;
                if ($text === '' && isset($texts[$option])
                    && ($one === $textId || $textId === 0)) {
                    $text = $texts[$option];
                }
                $entry = ['value' => $one, 'text' => $text];
                if (!in_array($entry, $out[$option] ?? [], true)) {
                    $out[$option][] = $entry;
                }
            }
        }
        // Typed text whose option entry was lost in an old save.
        foreach ($texts as $option => $text) {
            if ($text !== '' && empty($out[$option])) {
                $out[$option][] = ['value' => $textId, 'text' => $text];
            }
        }
        ksort($out);
        return $out;
    }

    /** Stored options as JSON in the current shape ('' when none). */
    public static function encodeAttributes($raw): string
    {
        $normalized = self::normalizeAttributes($raw);
        if ($normalized === []) return '';
        $options = [];
        $values = [];
        foreach ($normalized as $option => $entries) {
            $ids = [];
            foreach ($entries as $entry) {
                $ids[] = $entry['value'];
                if ($entry['text'] !== '') $values[$option] = $entry['text'];
            }
            $options[$option] = count($ids) === 1 ? $ids[0] : $ids;
        }
        $payload = ['options' => $options];
        if ($values !== []) $payload['values'] = $values;
        return (string)json_encode($payload);
    }

    /**
     * Options in the shape a product page posts them, which is what
     * the cart's add_cart() expects: checkboxes as a list under the
     * option id, typed text under TEXT_PREFIX . option id.
     */
    public static function cartAttributes($raw): array
    {
        $prefix = defined('TEXT_PREFIX') ? (string)TEXT_PREFIX : 'txt_';
        $out = [];
        foreach (self::normalizeAttributes($raw) as $option => $entries) {
            $ids = [];
            foreach ($entries as $entry) {
                if ($entry['text'] !== '') {
                    $out[$prefix . $option] = $entry['text'];
                } elseif ($entry['value'] > 0) {
                    $ids[] = $entry['value'];
                }
            }
            if ($ids !== []) {
                $out[$option] = count($ids) === 1 ? $ids[0] : $ids;
            }
        }
        return $out;
    }

    /** Back-compat: option id => first value id. */
    public static function decodeAttributes($raw): array
    {
        $out = [];
        foreach (self::normalizeAttributes($raw) as $option => $entries) {
            $out[$option] = $entries[0]['value'] ?? 0;
        }
        return $out;
    }

    /**
     * Chosen options as display lines, e.g.
     * ["Size: Large", "Engraving: Happy birthday"].
     * Names come from the catalog; typed text is shown as typed.
     */
    public static function attributeLines(array $item): array
    {
        $chosen = self::normalizeAttributes($item['attributes'] ?? '');
        if ($chosen === []) return [];
        $lang = (int)($_SESSION['languages_id'] ?? 1);
        $lines = [];
        foreach ($chosen as $option => $entries) {
            $r = self::q("SELECT products_options_name FROM "
                . TABLE_PRODUCTS_OPTIONS
                . " WHERE products_options_id = " . $option
                . " AND language_id = " . $lang . " LIMIT 1");
            $optionName = $r->EOF ? 'Option ' . $option
                : self::cleanCustomerText($r->fields['products_options_name']);
            foreach ($entries as $entry) {
                if ($entry['text'] !== '') {
                    $lines[] = $optionName . ': ' . $entry['text'];
                    continue;
                }
                $r = self::q("SELECT products_options_values_name FROM "
                    . TABLE_PRODUCTS_OPTIONS_VALUES
                    . " WHERE products_options_values_id = " . $entry['value']
                    . " AND language_id = " . $lang . " LIMIT 1");
                $valueName = $r->EOF ? '#' . $entry['value']
                    : self::cleanCustomerText(
                        $r->fields['products_options_values_name']);
                $lines[] = $optionName . ': ' . $valueName;
            }
        }
        return $lines;
    }

    /**
     * Catalog starting price for a line, including its chosen
     * options and any sale/special/group price Zen Cart would
     * charge. Staff still confirm the quoted price.
     */
    public static function startingPrice(int $productsId, $attributes = ''): float
    {
        $product = self::productRow($productsId);
        if (!$product) return 0.0;
        $price = (float)$product['products_price'];
        if (function_exists('zen_get_products_actual_price')) {
            $actual = zen_get_products_actual_price($productsId);
            if ($actual !== false && $actual !== null
                && ((float)$actual > 0 || $price <= 0)) {
                $price = (float)$actual;
            }
        } elseif (function_exists('zen_get_products_special_price')) {
            $special = zen_get_products_special_price($productsId);
            if ($special !== false && $special !== null) {
                $price = min($price, (float)$special);
            }
        }
        $chosen = self::normalizeAttributes($attributes);
        if ($chosen !== [] && defined('TABLE_PRODUCTS_ATTRIBUTES')) {
            foreach ($chosen as $option => $entries) {
                foreach ($entries as $entry) {
                    if ($entry['value'] <= 0) continue;
                    $r = self::q("SELECT options_values_price, price_prefix"
                        . " FROM " . TABLE_PRODUCTS_ATTRIBUTES
                        . " WHERE products_id = " . $productsId
                        . " AND options_id = " . $option
                        . " AND options_values_id = " . $entry['value']
                        . " LIMIT 1");
                    if ($r->EOF) continue;
                    $delta = (float)$r->fields['options_values_price'];
                    $price += (($r->fields['price_prefix'] ?? '+') === '-')
                        ? -$delta : $delta;
                }
            }
        }
        return round(max(0.0, $price), 2);
    }

    /** Copy a quoted line's chosen product options onto the order. */
    private static function addOrderAttributes(int $orderId, int $orderProductId, array $item): void
    {
        global $db;
        $lang = (int)($_SESSION['languages_id'] ?? 1);
        foreach (self::normalizeAttributes($item['attributes'] ?? '')
            as $option => $entries) {
            $r = self::q("SELECT products_options_name FROM "
                . TABLE_PRODUCTS_OPTIONS
                . " WHERE products_options_id = " . $option
                . " AND language_id = " . $lang . " LIMIT 1");
            if ($r->EOF) continue;
            $optionName = (string)$r->fields['products_options_name'];
            foreach ($entries as $entry) {
                $valueName = $entry['text'];
                if ($valueName === '') {
                    $r = self::q("SELECT products_options_values_name FROM "
                        . TABLE_PRODUCTS_OPTIONS_VALUES
                        . " WHERE products_options_values_id = " . $entry['value']
                        . " AND language_id = " . $lang . " LIMIT 1");
                    if ($r->EOF) continue;
                    $valueName = (string)$r->fields['products_options_values_name'];
                }
                $db->Execute("INSERT INTO " . TABLE_ORDERS_PRODUCTS_ATTRIBUTES
                    . " (orders_id, orders_products_id, products_options, products_options_values,"
                    . " options_values_price, price_prefix, products_options_id, products_options_values_id, products_prid)"
                    . " VALUES (" . $orderId . "," . $orderProductId . ",'"
                    . zen_db_input($optionName) . "','"
                    . zen_db_input($valueName) . "',0,'+',"
                    . $option . "," . $entry['value'] . ",'"
                    . (int)$item['products_id'] . "')");
            }
        }
    }

    private static function newOrderStatus(): int
    {
        return defined('DEFAULT_ORDERS_STATUS_ID') ? max(1, (int)DEFAULT_ORDERS_STATUS_ID) : 1;
    }

    private static function orderStatus(int $orderId): int
    {
        $r = self::q("SELECT orders_status FROM " . TABLE_ORDERS . " WHERE orders_id = " . $orderId . " LIMIT 1");
        return $r->EOF ? self::newOrderStatus() : (int)$r->fields['orders_status'];
    }



    /** Catalog unit weight for a quoted line (0 when unknown). */
    private static function catalogWeight(int $productsId): float
    {
        if ($productsId <= 0) return 0.0;
        $r = self::q("SELECT products_weight FROM " . TABLE_PRODUCTS
            . " WHERE products_id = " . $productsId . " LIMIT 1");
        return $r->EOF ? 0.0 : (float)$r->fields['products_weight'];
    }

    /**
     * Guarantee the paid checkout order carries the quoted lines.
     * Some payment paths create the order and totals without writing
     * orders_products rows (order 22864, PayPal, 2026-12-30), which
     * leaves staff an order with no items. Insert any quoted line
     * missing from the order, mirroring convert-without-checkout
     * quantities/prices and copying chosen options. Lines already
     * present (normal checkout) are left exactly as core wrote them.
     */
    public static function ensureCheckoutOrderProducts(int $orderId, array $quote): int
    {
        global $db;
        if ($orderId <= 0) return 0;
        $items = self::items((int)$quote['quote_id']);
        if ($items === []) return 0;
        // Only fill an order that has NO lines at all (a payment
        // path that saved the order without its items). Counting
        // lines per product would double-write: checkout merges
        // two quote lines of one product into a single order line.
        $r = self::q("SELECT COUNT(*) AS c FROM " . TABLE_ORDERS_PRODUCTS
            . " WHERE orders_id = " . $orderId);
        if (!$r->EOF && (int)$r->fields['c'] > 0) return 0;
        $t = self::totals($quote, $items);
        $inserted = 0;
        foreach ($items as $it) {
            $pid = (int)$it['products_id'];
            $orderQty = (float)$it['qty'];
            $orderPrice = (float)$it['unit_price'];
            if (($it['unit_basis'] ?? 'each') === 'carton'
                && (float)($it['coverage_sqft'] ?? 0) > 0
                && self::cfg('AREA_PRICE_BASIS', 'per_sqft') !== 'per_carton') {
                $orderQty = round((float)$it['qty'] * (float)$it['coverage_sqft'], 2);
                $orderPrice = round((float)$it['unit_price'] / (float)$it['coverage_sqft'], 4);
            }
            $db->Execute("INSERT INTO " . TABLE_ORDERS_PRODUCTS
                . " (orders_id, products_id, products_model, products_name, products_price, final_price,"
                . " products_tax, products_quantity, products_prid, products_weight) VALUES ("
                . $orderId . "," . $pid . ",'" . zen_db_input((string)$it['products_model']) . "','"
                . zen_db_input((string)$it['products_name']) . "'," . $orderPrice . ","
                . $orderPrice . ","
                . (($t['tax_mode'] === 'auto' && !$t['tax_exempt']
                    && !$t['tax_override'] && self::itemTaxable($it))
                    ? $t['tax_rate'] : 0)
                . "," . $orderQty . ",'"
                . $pid . "'," . self::catalogWeight($pid) . ")");
            self::addOrderAttributes($orderId, (int)$db->Insert_ID(), $it);
            $inserted++;
        }
        return $inserted;
    }

    /**
     * Link a checkout order back to its quote. Called on
     * NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS,
     * after core has written the order lines (linking earlier
     * double-writes them). PayPal Website Payments Standard
     * creates the order in ipn_main_handler.php from a stored
     * session copy; the paypal_ipn auto-loader loads the observer
     * there on versions whose IPN page does not.
     */
    public static function linkCheckoutOrder(int $orderId): void
    {
        global $db;
        if (empty($_SESSION['zenx_quote_checkout']['quote_id']) || $orderId <= 0) return;
        $quoteId = (int)$_SESSION['zenx_quote_checkout']['quote_id'];
        $quote = self::getQuote($quoteId);
        if (!$quote || (int)$quote['orders_id'] > 0) { unset($_SESSION['zenx_quote_checkout']); return; }
        self::ensureCheckoutOrderProducts($orderId, $quote);
        $db->Execute("UPDATE " . TABLE_ORDERS . " o SET o.order_weight ="
            . " (SELECT COALESCE(SUM(op.products_quantity"
            . " * COALESCE(op.products_weight, 0)), 0)"
            . " FROM " . TABLE_ORDERS_PRODUCTS . " op"
            . " WHERE op.orders_id = o.orders_id)"
            . " WHERE o.orders_id = " . $orderId
            . " AND (o.order_weight IS NULL OR o.order_weight = 0)");
        // Name the pickup place on the order itself when the quote
        // has one, instead of a generic "Pickup at store".
        $pickupLocation = trim(html_entity_decode(
            (string)($quote['fulfillment_location'] ?? ''), ENT_QUOTES, 'UTF-8'));
        $fulfillment = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        if ($pickupLocation !== ''
            && ($fulfillment === 'pickup' || $fulfillment === 'vendor_pickup')) {
            $db->Execute("UPDATE " . TABLE_ORDERS
                . " SET shipping_method = '" . zen_db_input('Pickup at ' . $pickupLocation) . "'"
                . " WHERE orders_id = " . $orderId);
            $db->Execute("UPDATE " . TABLE_ORDERS_TOTAL
                . " SET title = '" . zen_db_input('Pickup at ' . $pickupLocation) . "'"
                . " WHERE orders_id = " . $orderId . " AND class = 'ot_shipping'");
        }
        $db->Execute("UPDATE " . self::quotesTable() . " SET orders_id = " . $orderId
            . " WHERE quote_id = " . $quoteId);
        $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY
            . " (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES ("
            . $orderId . "," . self::orderStatus($orderId) . ",NOW(),0,'Paid through checkout from quote "
            . zen_db_input((string)$quote['quote_number']) . " (amount due "
            . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['due_now']
                + (!empty($_SESSION['zenx_quote_checkout']['fee_charged']) ? (float)($_SESSION['zenx_quote_checkout']['fee_due'] ?? 0) : 0)))
            . " of " . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['total']))
            . (!empty($_SESSION['zenx_quote_checkout']['fee_charged'])
                ? ", including " . zen_db_input(self::qty((float)($_SESSION['zenx_quote_checkout']['fee_percent'] ?? 0)))
                    . "% service fee " . zen_db_input(self::money((float)($_SESSION['zenx_quote_checkout']['fee_due'] ?? 0)))
                : '')
            . ")."
            . ((float)($_SESSION['zenx_quote_checkout']['total'] ?? 0)
                > (float)($_SESSION['zenx_quote_checkout']['due_now'] ?? 0) + 0.005
                ? ' Order total is the amount due now (deposit); the balance of '
                    . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['total']
                        - (float)$_SESSION['zenx_quote_checkout']['due_now']))
                    . ' is still owed, so sales reports show the deposit only.'
                : '')
            . (!empty($_SESSION['zenx_quote_checkout']['barrier_text'])
                ? " " . zen_db_input((string)$_SESSION['zenx_quote_checkout']['barrier_text']) : '')
            . "')");
        unset($_SESSION['zenx_quote_checkout']);
        self::setStatus($quoteId, 'converted', 'Converted to order #' . $orderId . ' through checkout.', 0, false);
        self::emailAdmin(self::getQuote($quoteId), 'converted');
    }
    /**
     * Itemized quote PDF (no library needed), laid out like an
     * order invoice: store header, customer, every line with
     * model/qty/unit price/amount, then subtotal, discount,
     * shipping/drop fee under its own label, tax with basis,
     * total, deposit and balance. Multi-page; long names wrap.
     * Customer copy only — internal notes never print.
     */
    public static function pdf(array $quote): string
    {
        $store = defined('STORE_NAME') ? self::cleanCustomerText(STORE_NAME) : 'Store';
        $items = self::items((int)$quote['quote_id']);
        $t = self::totals($quote, $items);
        $pages = [[]];
        $page = 0;
        $y = 0.0;
        $esc = static function (string $s): string {
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'],
                self::pdfText($s));
        };
        $width = static function (string $s, float $size, bool $bold = false): float {
            // Helvetica average advance, good enough for right-align.
            return strlen(self::pdfText($s)) * $size * ($bold ? 0.56 : 0.52);
        };
        $text = function (float $x, float $yy, float $size, bool $bold, string $str) use (&$pages, &$page, $esc) {
            $pages[$page][] = 'BT /' . ($bold ? 'F2' : 'F1') . ' ' . $size
                . ' Tf ' . round($x, 1) . ' ' . round($yy, 1) . ' Td ('
                . $esc($str) . ') Tj ET';
        };
        $right = function (float $xRight, float $yy, float $size, bool $bold, string $str)
            use ($text, $width) {
            $text($xRight - $width($str, $size, $bold), $yy, $size, $bold, $str);
        };
        $rule = function (float $yy) use (&$pages, &$page) {
            $pages[$page][] = '0.6 w 48 ' . round($yy, 1) . ' m 564 ' . round($yy, 1) . ' l S';
        };
        $wrap = static function (string $str, int $chars): array {
            $str = trim($str);
            if ($str === '') return [];
            return explode("\n", wordwrap($str, max(8, $chars), "\n", false));
        };
        $logo = null;
        $header = function (bool $first) use (&$y, &$pages, &$page, &$logo, $text, $right, $quote) {
            $rightLines = [(string)$quote['quote_number']];
            $exp = trim((string)($quote['expiry_date'] ?? ''));
            if ($exp !== '' && $exp !== '0000-00-00') {
                $rightLines[] = 'Valid until: ' . date('F j, Y', strtotime($exp));
            }
            [$headerCmds, $y, $logo] = self::pdfHeaderCommands('QUOTE', $rightLines);
            foreach ($headerCmds as $cmd) $pages[$page][] = $cmd;
            if ($first) {
                $text(48, $y, 10, true, 'Customer');
                $y -= 13;
                $text(48, $y, 10, false, self::cleanCustomerText($quote['customer_name'] ?? ''));
                $y -= 12;
                $contact = trim(self::cleanCustomerText($quote['customer_email'] ?? '')
                    . (!empty($quote['customer_phone'])
                        ? '  ' . self::cleanCustomerText($quote['customer_phone']) : ''));
                if ($contact !== '') { $text(48, $y, 9, false, $contact); $y -= 12; }
                $y -= 6;
            }
            // Navy (accent) item-table header band, white labels.
            [, $ar, $ag, $ab] = self::docAccent();
            $accent = round($ar, 3) . ' ' . round($ag, 3) . ' ' . round($ab, 3);
            $pages[$page][] = $accent . ' rg 48 ' . round($y - 5, 1)
                . ' 516 19 re f 0 0 0 rg';
            $pages[$page][] = '1 1 1 rg';
            $text(56, $y, 9, true, 'Item');
            $text(318, $y, 9, true, 'Model');
            $right(430, $y, 9, true, 'Qty');
            $right(500, $y, 9, true, 'Unit price');
            $right(556, $y, 9, true, 'Amount');
            $pages[$page][] = '0 0 0 rg';
            $y -= 21;
        };
        $newPage = function () use (&$pages, &$page, $header) {
            $pages[] = [];
            $page++;
            $header(false);
        };
        $header(true);
        foreach ($items as $it) {
            $basis = (string)($it['unit_basis'] ?? 'each');
            $qtyText = self::qty($it['qty'])
                . ($basis === 'carton' ? ' cartons' : ($basis === 'sqft' ? ' sq ft' : ''));
            $unitText = self::pdfMoney((float)$it['unit_price'])
                . ($basis === 'carton' ? '/carton' : ($basis === 'sqft' ? '/sq ft' : ''));
            $nameLines = $wrap(self::cleanCustomerText($it['products_name'] ?? ''), 54);
            $modelLines = $wrap(self::cleanCustomerText($it['products_model'] ?? ''), 17);
            $subLines = [];
            foreach (self::attributeLines($it) as $optionLine) {
                $subLines = array_merge($subLines, $wrap($optionLine, 62));
            }
            $ctx = self::areaContext($it);
            if ($ctx !== '') $subLines = array_merge($subLines, $wrap($ctx, 62));
            $note = self::customerLineNote($it);
            if ($note !== '') $subLines = array_merge($subLines, $wrap($note, 62));
            $rowLines = max(count($nameLines), count($modelLines), 1) + count($subLines);
            $rowHeight = $rowLines * 11 + 5;
            if ($y - $rowHeight < 70) $newPage();
            $rowIndex = ($rowIndex ?? 0) + 1;
            if ($rowIndex % 2 === 0) {
                $pages[$page][] = '0.949 0.961 0.976 rg 48 '
                    . round($y - $rowHeight + 13, 1) . ' 516 '
                    . round($rowHeight, 1) . ' re f 0 0 0 rg';
            }
            $rowY = $y;
            foreach ($nameLines as $i => $line) $text(48, $rowY - $i * 11, 9.5, false, $line);
            foreach ($modelLines as $i => $line) $text(318, $rowY - $i * 11, 8.5, false, $line);
            $right(430, $rowY, 9.5, false, $qtyText);
            $right(500, $rowY, 9.5, false, $unitText);
            $right(556, $rowY, 9.5, true,
                self::pdfMoney((float)$it['qty'] * (float)$it['unit_price']));
            $subY = $rowY - max(count($nameLines), count($modelLines), 1) * 11;
            foreach ($subLines as $line) {
                $text(58, $subY, 8.5, false, $line);
                $subY -= 11;
            }
            $y -= $rowHeight;
        }
        $qtyTotals = self::quantityTotalsText($items);
        if ($qtyTotals !== '') {
            if ($y < 100) $newPage();
            $y -= 2;
            foreach ($wrap($qtyTotals, 95) as $line) {
                $text(48, $y, 9, false, $line);
                $y -= 12;
            }
        }
        $barrierText = self::barrierText($quote, $items);
        if ($barrierText !== '') {
            foreach ($wrap($barrierText, 95) as $line) {
                if ($y < 80) $newPage();
                $text(48, $y, 9, false, $line);
                $y -= 12;
            }
        }
        // Totals block; keep it together on one page where possible.
        if ($y < 230) $newPage();
        $y -= 6;
        $rule($y); $y -= 18;
        $totalRow = function (string $label, string $amount, bool $bold = false, float $size = 10)
            use (&$y, $text, $right, $wrap) {
            $labelLines = $wrap($label, $size > 10 ? 33 : 40);
            foreach ($labelLines as $i => $line) {
                $text(300, $y - $i * 12, $size, $bold, $line);
            }
            $right(564, $y, $size, $bold, $amount);
            $y -= max(1, count($labelLines)) * 12 + 3;
        };
        $totalRow('Subtotal', self::pdfMoney($t['subtotal']));
        if ($t['discount'] > 0) {
            $totalRow(self::discountLabel($t), '-' . self::pdfMoney($t['discount']));
        }
        $fulfillment = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        if ($fulfillment !== 'either') {
            $detail = self::fulfillmentDetail($quote);
            $totalRow('Fulfillment: ' . self::fulfillmentLabel($quote)
                . ($detail !== '' ? ' — ' . self::cleanCustomerText($detail) : ''), '');
        }
        $carrier = trim((string)($quote['shipping_carrier'] ?? ''));
        $totalRow(self::shippingLabel($quote)
            . (($fulfillment === 'ship_parcel' || $fulfillment === 'ship_freight')
                && $carrier !== '' ? ' (' . self::cleanCustomerText($carrier) . ')' : ''),
            self::pdfMoney($t['shipping']));
        $totalRow(self::taxBasisLabel($t), self::pdfMoney($t['tax'])
            . (!empty($t['tax_exempt']) ? ' (exempt)' : ''));
        $y -= 2;
        [, $ar, $ag, $ab] = self::docAccent();
        $pages[$page][] = round($ar, 3) . ' ' . round($ag, 3) . ' '
            . round($ab, 3) . ' RG 1.4 w 300 ' . round($y, 1)
            . ' m 564 ' . round($y, 1) . ' l S 0 0 0 RG';
        $y -= 17;
        $totalRow($t['fee_percent'] > 0 ? 'Total before payment-method service fee' : 'Total',
            self::pdfMoney($t['total']), true, 11.5);
        $totalRow($t['terms_label'], self::pdfMoney($t['due_now']), true);
        if ($t['balance'] > 0) {
            $totalRow($t['balance_label'], self::pdfMoney($t['balance']), true);
        }
        if ($t['fee_percent'] > 0) {
            [$feeLabels, $freeLabels] = self::paymentFeeMethodLabels();
            $pct = self::qty($t['fee_percent']) . '%';
            if ($t['payment_method'] !== '' && $t['fee_applies']) {
                $totalRow('Due now including ' . $pct . ' service fee',
                    self::pdfMoney($t['due_now_with_fee']));
            } elseif ($t['payment_method'] === '') {
                $totalRow($t['terms_label'] . ' by ' . implode(', ', $freeLabels)
                    . ' (no service fee)', self::pdfMoney($t['due_now']));
                $totalRow($t['terms_label'] . ' by ' . implode(' or ', $feeLabels)
                    . ' (includes ' . $pct . ' service fee)',
                    self::pdfMoney($t['due_now_with_fee']));
            }
        }
        $message = self::customerMessageText($quote);
        $terms = trim(self::cfg('TERMS', ''));
        $tail = [];
        if ($message !== '') $tail[] = $message;
        if ($terms !== '') $tail[] = self::cleanCustomerText($terms, true);
        $tail[] = 'Accept online: ' . self::plainUrl($quote);
        $y -= 10;
        foreach ($tail as $block) {
            foreach (explode("\n", $block) as $rawLine) {
                $wrapped = strlen($rawLine) > 98
                    ? explode("\n", wordwrap($rawLine, 98, "\n", true))
                    : $wrap($rawLine, 98);
                foreach ($wrapped as $line) {
                    if ($y < 60) $newPage();
                    $text(48, $y, 9, false, $line);
                    $y -= 12;
                }
            }
            $y -= 6;
        }
        $pageCount = count($pages);
        foreach ($pages as $i => $cmds) {
            $pages[$i][] = 'BT /F1 8 Tf 48 36 Td ('
                . $esc('Quote ' . (string)$quote['quote_number']
                    . ' — page ' . ($i + 1) . ' of ' . $pageCount)
                . ') Tj ET';
        }
        // Objects: 1 catalog, 2 pages, 3/4 fonts, optional 5 logo
        // image, then page+content pairs.
        $objs = [];
        $firstPageId = $logo !== null ? 6 : 5;
        $kids = [];
        for ($i = 0; $i < $pageCount; $i++) $kids[] = ($firstPageId + $i * 2) . ' 0 R';
        $objs[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
        $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        if ($logo !== null) {
            $objs[] = '<< /Type /XObject /Subtype /Image /Width ' . $logo[1]
                . ' /Height ' . $logo[2]
                . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 '
                . '/Filter /DCTDecode /Length ' . strlen($logo[0])
                . " >>\nstream\n" . $logo[0] . "\nendstream";
        }
        foreach ($pages as $cmds) {
            $stream = implode("\n", $cmds);
            $contentId = count($objs) + 2;
            $objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> '
                . ($logo !== null ? '/XObject << /Im1 5 0 R >> ' : '')
                . '>> /Contents ' . $contentId . ' 0 R >>';
            $objs[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        $pdf .= 'trailer' . "\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}
