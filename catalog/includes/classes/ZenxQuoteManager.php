<?php
/**
 * zenX Quote-to-Order & Pay Link — shared manager.
 * Self-contained encapsulated plugin code. No core edits.
 * Copyright (C) 2026 zenX. GPL v2 or later; see LICENSE.
 */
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
    public static function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
    public static function money(float $v): string
    {
        global $currencies;
        if (isset($currencies) && is_object($currencies) && method_exists($currencies, 'format')) {
            return $currencies->format($v);
        }
        return '$' . number_format($v, 2);
    }
    public static function qty($v): string { return rtrim(rtrim(number_format((float)$v, 2), '0'), '.'); }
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
            . " p.master_categories_id, p.product_is_call, p.products_quantity_order_min,"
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
     * customer's account. Company comes from the default address book
     * entry, falling back to any address entry that has a company.
     * Returns name/email/phone/company; blanks when unknown.
     */
    public static function customerPrefill(int $customerId): array
    {
        $out = ['name' => '', 'email' => '', 'phone' => '', 'company' => ''];
        if ($customerId <= 0) return $out;
        $customers = defined('TABLE_CUSTOMERS') ? TABLE_CUSTOMERS : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'customers');
        $addressBook = defined('TABLE_ADDRESS_BOOK') ? TABLE_ADDRESS_BOOK : ((defined('DB_PREFIX') ? DB_PREFIX : '') . 'address_book');
        $r = self::q("SELECT c.customers_firstname, c.customers_lastname,"
            . " c.customers_email_address, c.customers_telephone,"
            . " COALESCE(NULLIF(TRIM(ab.entry_company), ''),"
            . " (SELECT NULLIF(TRIM(ab2.entry_company), '') FROM " . $addressBook . " ab2"
            . " WHERE ab2.customers_id = c.customers_id AND TRIM(ab2.entry_company) <> ''"
            . " ORDER BY ab2.address_book_id LIMIT 1), '') AS entry_company"
            . " FROM " . $customers . " c"
            . " LEFT JOIN " . $addressBook . " ab"
            . " ON ab.address_book_id = c.customers_default_address_id AND ab.customers_id = c.customers_id"
            . " WHERE c.customers_id = " . $customerId . " LIMIT 1");
        if ($r->EOF) return $out;
        $f = $r->fields;
        $out['name'] = trim((string)($f['customers_firstname'] ?? '') . ' ' . (string)($f['customers_lastname'] ?? ''));
        $out['email'] = trim((string)($f['customers_email_address'] ?? ''));
        $out['phone'] = trim((string)($f['customers_telephone'] ?? ''));
        $out['company'] = trim((string)($f['entry_company'] ?? ''));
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
    /** Should the Request a Quote button show for this product? */
    public static function buttonForProduct(array $product): bool
    {
        if (!self::enabled()) return false;
        $mode = self::cfg('BUTTON_MODE', 'product_cart');
        if ($mode === 'off' || $mode === 'cart') return false;
        $scope = self::cfg('BUTTON_SCOPE', 'all');
        if ($scope === 'call_for_price' && empty($product['product_is_call'])) return false;
        $cats = trim(self::cfg('BUTTON_CATEGORIES', ''));
        if ($cats !== '') {
            $allowed = array_map('intval', array_filter(array_map('trim', explode(',', $cats))));
            if (!in_array((int)($product['master_categories_id'] ?? 0), $allowed, true)) return false;
        }
        return true;
    }
    public static function cartButtonEnabled(): bool
    {
        return self::enabled() && in_array(self::cfg('BUTTON_MODE', 'product_cart'), ['cart', 'product_cart'], true);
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
        $desc = html_entity_decode(strip_tags((string)($product['products_description'] ?? '')), ENT_QUOTES, 'UTF-8');
        $desc = str_replace(["\xc2\xa0", ','], [' ', ''], $desc);
        $patterns = [
            '/coverage[^0-9]{0,30}([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b|square\s*feet)/i',
            '/([0-9]+(?:\.[0-9]+)?)\s*(?:sq\.?\s*(?:ft|feet)|sf\b|square\s*feet)\s*(?:per|\/)\s*(?:box|carton|case|pack)/i',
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
        if ($area <= 0) return '';
        $coverage = (float)($it['coverage_sqft'] ?? 0);
        $waste = (float)($it['waste_percent'] ?? 0);
        $parts = [self::qty($area) . ' sq ft requested'];
        if ($waste > 0) $parts[] = '+' . self::qty($waste) . '% waste';
        if ($coverage > 0) {
            $parts[] = self::qty($coverage) . ' sq ft/carton';
            $parts[] = self::qty($it['qty'] ?? 0) . ' cartons (' . self::qty((float)($it['qty'] ?? 0) * $coverage) . ' sq ft coverage)';
        } else {
            $parts[] = 'cartons to be confirmed';
        }
        return implode(' · ', $parts);
    }

    public static function totals(array $quote, array $items): array
    {
        $subtotal = 0.0;
        foreach ($items as $it) $subtotal += (float)$it['qty'] * (float)$it['unit_price'];
        $subtotal = round($subtotal, 2);
        $shipping = round((float)($quote['shipping_amount'] ?? 0), 2);
        $tax = round((float)($quote['tax_amount'] ?? 0), 2);
        $discount = round((float)($quote['discount_amount'] ?? 0), 2);
        $total = max(0.0, round($subtotal + $shipping + $tax - $discount, 2));
        $depositPct = max(0.0, min(100.0, (float)($quote['deposit_percent'] ?? 0)));
        $due = $depositPct > 0 ? round($total * $depositPct / 100, 2) : $total;
        return ['subtotal' => $subtotal, 'shipping' => $shipping, 'tax' => $tax,
            'discount' => $discount, 'total' => $total, 'deposit_percent' => $depositPct,
            'due_now' => $due, 'balance' => round($total - $due, 2)];
    }
    public static function refreshTotals(int $quoteId): array
    {
        global $db;
        $quote = self::getQuote($quoteId);
        if (!$quote) return [];
        $t = self::totals($quote, self::items($quoteId));
        $db->Execute("UPDATE " . self::quotesTable() . " SET subtotal = " . $t['subtotal']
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
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [null, 'Please enter your name and a valid email address.'];
        }
        if (!$fromAdmin && self::cfg('REQUIRE_PHONE', 'false') === 'true' && trim((string)($data['phone'] ?? '')) === '') {
            return [null, 'Please enter a phone number so we can reach you about this quote.'];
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
            $unitBasis = 'each';
            if ($pid > 0) {
                $p = self::productRow($pid);
                if (!$p) continue;
                if ($pname === '') $pname = (string)$p['products_name'];
                if ($model === '') $model = (string)$p['products_model'];
                $catalogPrice = (float)$p['products_price'];
                $info = self::areaInfo($p);
                if ($info['is_area'] && !$fromAdmin) {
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
                'qty' => $qty, 'unit_price' => round($price, 2),
                'area_sqft' => round($areaSqft, 2), 'coverage_sqft' => round($coverage, 2),
                'waste_percent' => round($waste, 2), 'unit_basis' => $unitBasis,
                'attributes' => substr((string)($line['attributes'] ?? ''), 0, 2000),
                'note' => substr(trim((string)($line['note'] ?? '')), 0, 255)];
        }
        if ($clean === []) return [null, 'Please add at least one item to quote.'];
        $expiryDays = max(0, (int)self::cfg('DEFAULT_EXPIRY_DAYS', '14'));
        $expiry = $expiryDays > 0 ? date('Y-m-d', time() + $expiryDays * 86400) : null;
        $deposit = max(0.0, min(100.0, (float)self::cfg('DEFAULT_DEPOSIT_PERCENT', '0')));
        $token = bin2hex(random_bytes(16));
        $status = $fromAdmin ? 'draft' : 'new';
        $fulfillment = in_array(($data['fulfillment'] ?? ''), ['delivery', 'pickup', 'either'], true) ? $data['fulfillment'] : 'either';
        $neededBy = trim((string)($data['needed_by'] ?? ''));
        $neededSql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $neededBy) ? "'" . $neededBy . "'" : 'NULL';
        $db->Execute("INSERT INTO " . self::quotesTable()
            . " (quote_number, access_token, customers_id, customer_name, customer_email, customer_phone,"
            . " customer_company, status, fulfillment, needed_by, customer_notes, deposit_percent, expiry_date,"
            . " date_added, last_modified) VALUES ('PENDING','" . zen_db_input($token) . "',"
            . (int)($data['customers_id'] ?? 0) . ",'" . zen_db_input($name) . "','" . zen_db_input($email) . "','"
            . zen_db_input(substr(trim((string)($data['phone'] ?? '')), 0, 64)) . "','"
            . zen_db_input(substr(trim((string)($data['company'] ?? '')), 0, 128)) . "','" . $status . "','"
            . $fulfillment . "'," . $neededSql . ",'"
            . zen_db_input(substr(trim((string)($data['notes'] ?? '')), 0, 4000)) . "'," . $deposit . ","
            . ($expiry ? "'" . $expiry . "'" : 'NULL') . ",NOW(),NOW())");
        $quoteId = (int)$db->Insert_ID();
        $number = 'Q-' . date('Ymd') . '-' . $quoteId;
        $db->Execute("UPDATE " . self::quotesTable() . " SET quote_number = '" . zen_db_input($number)
            . "' WHERE quote_id = " . $quoteId);
        foreach ($clean as $c) self::insertItem($quoteId, $c);
        self::refreshTotals($quoteId);
        self::addHistory($quoteId, $status, $fromAdmin ? 'Quote created in admin.' : 'Quote request received.', 0);
        $quote = self::getQuote($quoteId);
        if (!$fromAdmin) {
            self::emailCustomer($quote, 'received');
            self::emailAdmin($quote, 'new');
        }
        return [$quote, ''];
    }
    public static function insertItem(int $quoteId, array $c): void
    {
        global $db;
        $db->Execute("INSERT INTO " . self::itemsTable()
            . " (quote_id, products_id, products_model, products_name, qty, unit_price,"
            . " area_sqft, coverage_sqft, waste_percent, unit_basis, attributes, note)"
            . " VALUES (" . $quoteId . "," . (int)($c['products_id'] ?? 0) . ",'"
            . zen_db_input(substr((string)($c['model'] ?? ''), 0, 64)) . "','"
            . zen_db_input(substr((string)($c['name'] ?? ''), 0, 255)) . "',"
            . (float)($c['qty'] ?? 1) . "," . round(max(0.0, (float)($c['unit_price'] ?? 0)), 2) . ","
            . round(max(0.0, (float)($c['area_sqft'] ?? 0)), 2) . ","
            . round(max(0.0, (float)($c['coverage_sqft'] ?? 0)), 2) . ","
            . round(max(0.0, min(50.0, (float)($c['waste_percent'] ?? 0))), 2) . ",'"
            . zen_db_input(in_array(($c['unit_basis'] ?? 'each'), ['each', 'carton', 'sqft'], true) ? $c['unit_basis'] : 'each') . "','"
            . zen_db_input(substr((string)($c['attributes'] ?? ''), 0, 2000)) . "','"
            . zen_db_input(substr((string)($c['note'] ?? ''), 0, 255)) . "')");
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
        if ($notify && $quote) self::emailCustomer($quote, 'status', $comment);
        return $quote;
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
                'attributes' => $it['attributes'], 'note' => $it['note']];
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
            . ", tax_amount = " . (float)$quote['tax_amount'] . ", discount_amount = " . (float)$quote['discount_amount']
            . ", deposit_percent = " . (float)$quote['deposit_percent']
            . ", admin_notes = '" . zen_db_input((string)$quote['admin_notes']) . "'"
            . ", customer_message = '" . zen_db_input((string)$quote['customer_message']) . "'"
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

    private static function sendMail(string $to, string $name, string $subject, string $body): void
    {
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        $from = defined('EMAIL_FROM') ? (string)EMAIL_FROM
            : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string)STORE_OWNER_EMAIL_ADDRESS : '');
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        if (function_exists('zen_mail')) {
            zen_mail($name !== '' ? $name : $to, $to, $subject, $body, $store, $from, [], 'zenx_quote');
        } elseif (function_exists('mail')) {
            @mail($to, $subject, $body, 'From: ' . $store . ' <' . $from . '>');
        }
    }
    public static function quoteText(array $quote): string
    {
        $items = self::items((int)$quote['quote_id']);
        $t = self::totals($quote, $items);
        $lines = [];
        foreach ($items as $it) {
            $unitLabel = ($it['unit_basis'] ?? 'each') === 'carton' ? ' cartons'
                : ((($it['unit_basis'] ?? 'each') === 'sqft') ? ' sq ft' : '');
            $lines[] = '- ' . $it['products_name'] . ($it['products_model'] !== '' ? ' (' . $it['products_model'] . ')' : '')
                . ' x ' . self::qty($it['qty']) . $unitLabel . ' @ ' . self::money((float)$it['unit_price'])
                . ($unitLabel !== '' ? '/' . trim(str_replace('cartons', 'carton', $unitLabel)) : '')
                . ' = ' . self::money((float)$it['qty'] * (float)$it['unit_price']);
            $ctx = self::areaContext($it);
            if ($ctx !== '') $lines[] = '  ' . $ctx;
            if (trim((string)$it['note']) !== '') $lines[] = '  ' . $it['note'];
        }
        $lines[] = 'Subtotal: ' . self::money($t['subtotal']);
        if ($t['discount'] > 0) $lines[] = 'Discount: -' . self::money($t['discount']);
        $lines[] = 'Shipping: ' . self::money($t['shipping']);
        $lines[] = 'Tax: ' . self::money($t['tax']);
        $lines[] = 'Total: ' . self::money($t['total']);
        if ($t['deposit_percent'] > 0 && $t['deposit_percent'] < 100) {
            $lines[] = 'Due now (' . self::qty($t['deposit_percent']) . '% deposit): ' . self::money($t['due_now']);
            $lines[] = 'Balance after deposit: ' . self::money($t['balance']);
        }
        return implode("\n", $lines);
    }
    public static function emailCustomer(array $quote, string $kind, string $note = ''): void
    {
        if (self::cfg('EMAIL_CUSTOMER', 'true') !== 'true') return;
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Our store';
        $subject = $store . ' quote ' . $quote['quote_number'] . ' — ' . self::statusLabel((string)$quote['status']);
        $lines = ['Hello ' . ($quote['customer_name'] !== '' ? $quote['customer_name'] : 'there') . ',', ''];
        if ($kind === 'received') {
            $lines[] = 'We received your quote request ' . $quote['quote_number'] . ' and will price it shortly.';
            $lines[] = 'You can view it any time here:';
        } elseif ($kind === 'sent' || $kind === 'reminder') {
            $lines[] = ($kind === 'reminder' ? 'A reminder: your quote ' : 'Your quote ')
                . $quote['quote_number'] . ' is ready:';
            $lines[] = '';
            $lines[] = self::quoteText($quote);
            if (trim((string)$quote['customer_message']) !== '') {
                $lines[] = '';
                $lines[] = (string)$quote['customer_message'];
            }
            $exp = trim((string)($quote['expiry_date'] ?? ''));
            if ($exp !== '' && $exp !== '0000-00-00') {
                $lines[] = '';
                $lines[] = 'This quote is valid until ' . date('F j, Y', strtotime($exp)) . '.';
            }
            $lines[] = '';
            $lines[] = 'Accept, decline, or ask a question here (no login needed):';
        } else {
            $lines[] = 'Your quote ' . $quote['quote_number'] . ' is now: ' . self::statusLabel((string)$quote['status']) . '.';
            if ((int)$quote['orders_id'] > 0) $lines[] = 'Order number: #' . (int)$quote['orders_id'];
            $lines[] = '';
            $lines[] = 'View your quote here:';
        }
        if ($note !== '' && $kind === 'status') { $lines[] = ''; $lines[] = $note; }
        $lines[] = self::plainUrl($quote);
        $terms = trim(self::cfg('TERMS', ''));
        if ($terms !== '' && ($kind === 'sent' || $kind === 'reminder')) {
            $lines[] = '';
            $lines[] = $terms;
        }
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $store;
        self::sendMail((string)$quote['customer_email'], (string)$quote['customer_name'], $subject, implode("\n", $lines));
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
        ];
        $subject = $subjects[$kind] ?? ('Quote ' . $quote['quote_number'] . ' update');
        $body = $subject . ".\n\nCustomer: " . $quote['customer_name'] . ' <' . $quote['customer_email'] . '>'
            . ($quote['customer_phone'] !== '' ? "\nPhone: " . $quote['customer_phone'] : '')
            . "\nTotal: " . self::money((float)$quote['total'])
            . "\nStatus: " . self::statusLabel((string)$quote['status'])
            . ($note !== '' ? "\n\n" . $note : '')
            . "\n\nReview it in Admin > Customers > zenX Quotes.";
        self::sendMail($to, 'Store Admin', $subject, $body);
    }
    /** Send expiry reminders for sent/viewed quotes expiring within N days. */
    public static function sendReminders(): int
    {
        global $db;
        $days = max(0, (int)self::cfg('REMINDER_DAYS', '3'));
        if ($days <= 0) return 0;
        $r = self::q("SELECT * FROM " . self::quotesTable()
            . " WHERE status IN ('sent','viewed') AND reminder_sent = 0"
            . " AND expiry_date IS NOT NULL AND expiry_date >= CURDATE()"
            . " AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL " . $days . " DAY)");
        $n = 0;
        while (!$r->EOF) {
            $quote = $r->fields;
            self::emailCustomer($quote, 'reminder');
            $db->Execute("UPDATE " . self::quotesTable() . " SET reminder_sent = 1 WHERE quote_id = " . (int)$quote['quote_id']);
            self::addHistory((int)$quote['quote_id'], (string)$quote['status'], 'Expiry reminder emailed to customer.', 0, true);
            $n++;
            $r->MoveNext();
        }
        return $n;
    }

    /**
     * Accept a quote. Catalog-only quotes load the cart at quoted prices
     * (session override + order-total adjustment) and go to normal
     * checkout for the amount due. Quotes with free-text lines convert
     * directly to an order at the exact quoted prices.
     * Returns [mode, error] where mode is 'checkout' or 'order'.
     */
    public static function acceptQuote(array $quote): array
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
        foreach ($items as $it) {
            $attrs = [];
            $raw = trim((string)$it['attributes']);
            if ($raw !== '' && $raw[0] === '{') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) $attrs = $decoded;
            }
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
            $_SESSION['cart']->add_cart((int)$it['products_id'], $cartQty, $attrs, false);
            $priceMap[(int)$it['products_id']] = $cartPrice;
        }
        $t = self::totals($quote, $items);
        $_SESSION['zenx_quote_checkout'] = [
            'quote_id' => (int)$quote['quote_id'],
            'quote_number' => (string)$quote['quote_number'],
            'due_now' => $t['due_now'],
            'total' => $t['total'],
            'prices' => $priceMap,
            'fulfillment' => (string)($quote['fulfillment'] ?? 'either'),
            'shipping_amount' => $t['shipping'],
        ];
        $_SESSION['shipping'] = self::checkoutShippingSelection();
        return ['checkout', ''];
    }

    /**
     * The one shipping method an accepted quote may check out with.
     * Pickup is always Store Pickup at $0; delivery uses the exact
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
            }
        }
        $fulfillment = strtolower((string)($session['fulfillment'] ?? 'either'));
        $amount = round(max(0.0, (float)($session['shipping_amount'] ?? 0)), 2);
        if ($fulfillment === 'pickup' || ($fulfillment !== 'delivery' && $amount <= 0)) {
            return ['id' => 'zenxquote_pickup', 'title' => 'Store Pickup', 'cost' => 0.0];
        }
        return ['id' => 'zenxquote_delivery', 'title' => 'Delivery', 'cost' => $amount];
    }

    /** Core shipping-quote array containing only the quoted method. */
    public static function checkoutShippingQuote(): ?array
    {
        $selected = self::checkoutShippingSelection();
        if ($selected === null) return null;
        $method = substr($selected['id'], strlen('zenxquote_'));
        return [
            'id' => 'zenxquote',
            'module' => 'Shipping',
            'methods' => [[
                'id' => $method,
                'title' => $selected['title'],
                'cost' => $selected['cost'],
            ]],
            'tax' => 0,
        ];
    }

    /** Create a real order at exact quoted prices (free-text quotes / admin). */
    public static function convertToOrder(array $quote, int $adminId = 0): array
    {
        global $db;
        if ((int)$quote['orders_id'] > 0) return [(int)$quote['orders_id'], ''];
        $items = self::items((int)$quote['quote_id']);
        if ($items === []) return [0, 'This quote has no items.'];
        $t = self::totals($quote, $items);
        $name = (string)$quote['customer_name'];
        $currency = defined('DEFAULT_CURRENCY') ? (string)DEFAULT_CURRENCY : 'USD';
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
            . zen_db_input('Quote ' . $quote['quote_number']) . "','','"
            . zen_db_input($quote['fulfillment'] === 'pickup' ? 'Pickup' : 'Delivery') . "','','"
            . zen_db_input($currency) . "',1," . $t['total'] . "," . $t['tax'] . ",1,NOW(),NOW())");
        $orderId = (int)$db->Insert_ID();
        foreach ($items as $it) {
            $db->Execute("INSERT INTO " . TABLE_ORDERS_PRODUCTS
                . " (orders_id, products_id, products_model, products_name, products_price, final_price,"
                . " products_tax, products_quantity, products_prid) VALUES ("
                . $orderId . "," . (int)$it['products_id'] . ",'" . zen_db_input((string)$it['products_model']) . "','"
                . zen_db_input((string)$it['products_name']) . "'," . (float)$it['unit_price'] . ","
                . (float)$it['unit_price'] . ",0," . (float)$it['qty'] . ",'"
                . (int)$it['products_id'] . "')");
        }
        $totals = [
            ['Sub-Total:', $t['subtotal'], 'ot_subtotal', 100],
        ];
        if ($t['discount'] > 0) $totals[] = ['Discount:', -$t['discount'], 'ot_zenx_quote_discount', 200];
        $totals[] = ['Shipping:', $t['shipping'], 'ot_shipping', 300];
        $totals[] = ['Tax:', $t['tax'], 'ot_tax', 400];
        $totals[] = ['Total:', $t['total'], 'ot_total', 999];
        foreach ($totals as [$title, $value, $class, $sort]) {
            $db->Execute("INSERT INTO " . TABLE_ORDERS_TOTAL
                . " (orders_id, title, text, value, class, sort_order) VALUES ("
                . $orderId . ",'" . zen_db_input($title) . "','" . zen_db_input(self::money($value)) . "',"
                . $value . ",'" . $class . "'," . $sort . ")");
        }
        $comment = 'Created from quote ' . $quote['quote_number'] . '. Total ' . self::money($t['total'])
            . ($t['deposit_percent'] > 0 && $t['deposit_percent'] < 100
                ? '; deposit due now ' . self::money($t['due_now']) . ' (' . self::qty($t['deposit_percent'])
                    . '%), balance ' . self::money($t['balance']) . '.' : '; amount due ' . self::money($t['due_now']) . '.');
        $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY
            . " (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES ("
            . $orderId . ",1,NOW(),0,'" . zen_db_input($comment) . "')");
        $db->Execute("UPDATE " . self::quotesTable() . " SET orders_id = " . $orderId
            . " WHERE quote_id = " . (int)$quote['quote_id']);
        $fresh = self::getQuote((int)$quote['quote_id']);
        self::setStatus((int)$quote['quote_id'], 'converted', 'Converted to order #' . $orderId . '.', $adminId, false);
        self::emailCustomer(self::getQuote((int)$quote['quote_id']), 'status',
            'Your quote is now order #' . $orderId . '. ' . $comment);
        self::emailAdmin(self::getQuote((int)$quote['quote_id']), 'converted');
        return [$orderId, ''];
    }
    /** After normal checkout creates an order for an accepted quote. */
    public static function linkCheckoutOrder(int $orderId): void
    {
        global $db;
        if (empty($_SESSION['zenx_quote_checkout']['quote_id']) || $orderId <= 0) return;
        $quoteId = (int)$_SESSION['zenx_quote_checkout']['quote_id'];
        $quote = self::getQuote($quoteId);
        if (!$quote || (int)$quote['orders_id'] > 0) { unset($_SESSION['zenx_quote_checkout']); return; }
        $db->Execute("UPDATE " . self::quotesTable() . " SET orders_id = " . $orderId
            . " WHERE quote_id = " . $quoteId);
        $db->Execute("INSERT INTO " . TABLE_ORDERS_STATUS_HISTORY
            . " (orders_id, orders_status_id, date_added, customer_notified, comments) VALUES ("
            . $orderId . ",1,NOW(),0,'Paid through checkout from quote "
            . zen_db_input((string)$quote['quote_number']) . " (amount due "
            . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['due_now']))
            . " of " . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['total'])) . ").')");
        unset($_SESSION['zenx_quote_checkout']);
        self::setStatus($quoteId, 'converted', 'Converted to order #' . $orderId . ' through checkout.', 0, false);
        self::emailAdmin(self::getQuote($quoteId), 'converted');
    }
    /** Simple text PDF (no library needed) of the quote. */
    public static function pdf(array $quote): string
    {
        $store = defined('STORE_NAME') ? (string)STORE_NAME : 'Store';
        $text = $store . "\nQuote " . $quote['quote_number'] . "\n"
            . 'Customer: ' . $quote['customer_name'] . ' <' . $quote['customer_email'] . ">\n"
            . ($quote['customer_phone'] !== '' ? 'Phone: ' . $quote['customer_phone'] . "\n" : '')
            . 'Status: ' . self::statusLabel((string)$quote['status']) . "\n"
            . (trim((string)($quote['expiry_date'] ?? '')) !== '' && $quote['expiry_date'] !== '0000-00-00'
                ? 'Valid until: ' . date('F j, Y', strtotime((string)$quote['expiry_date'])) . "\n" : '')
            . "\n" . self::quoteText($quote) . "\n";
        if (trim((string)$quote['customer_message']) !== '') $text .= "\n" . $quote['customer_message'] . "\n";
        $terms = trim(self::cfg('TERMS', ''));
        if ($terms !== '') $text .= "\n" . $terms . "\n";
        $text .= "\nAccept online: " . self::plainUrl($quote) . "\n";
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            foreach (explode("\n", wordwrap($line, 95, "\n", true)) as $wrapped) $lines[] = $wrapped;
        }
        $escape = static function (string $s): string {
            $s = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string)$s);
        };
        $content = "BT /F1 11 Tf 50 750 Td 14 TL\n";
        foreach (array_slice($lines, 0, 48) as $i => $line) {
            $content .= ($i === 0 ? '' : "T*\n") . '(' . $escape($line) . ") Tj\n";
        }
        $content .= 'ET';
        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792]'
            . ' /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>';
        $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) $pdf .= sprintf("%010d 00000 n \n", $off);
        $pdf .= 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}
