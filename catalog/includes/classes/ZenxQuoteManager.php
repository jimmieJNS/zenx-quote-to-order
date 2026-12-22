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
    public static function e($v): string { return htmlspecialchars(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8'); }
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
            . " p.products_quantity_order_min, p.products_quantity_order_units,"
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
            $catalogPrice = round(max(0.0, (float)$p['products_price']), 2);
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
        $optIn = ['size', 'current_floor', 'install', 'stairs', 'transitions'];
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
     * Popup fulfillment choices, value => label. Labels are
     * configurable; blank config falls back to these generic
     * defaults. Shown for installation and materials-only alike —
     * the customer always picks, nothing is preselected.
     */
    public static function questionnaireFulfillmentOptions(): array
    {
        $defaults = [
            'pickup' => 'Pickup at store',
            'delivery' => 'Delivery to job site',
            'ship' => 'Ship it (freight)',
            'not_sure' => 'Not sure yet',
        ];
        $options = [];
        foreach ($defaults as $value => $default) {
            $label = trim(self::cfg('QUESTIONNAIRE_FULFILLMENT_'
                . strtoupper($value) . '_LABEL', ''));
            $options[$value] = $label !== '' ? $label : $default;
        }
        return $options;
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
            'fulfillment' => 'Built-in: how do you want to get it?',
            'location' => 'Built-in: town / ZIP',
            'contact' => 'Built-in: name / phone / email (always shown)',
        ];
    }

    /** Types that may appear at most once in a form. */
    private static function formSingletonTypes(): array
    {
        return ['photo', 'room_size', 'stairs', 'transitions', 'fulfillment', 'location', 'contact'];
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
        if (self::questionnaireAsk('location')) {
            $questions[] = self::formQuestion([
                'id' => 'location', 'key' => 'location', 'type' => 'location',
                'label' => self::questionnaireLabel('location', 'Town / city'),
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
                'label' => 'Town / ZIP',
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

    /** Enabled questions of a definition, in order. */
    public static function formEnabledQuestions(array $definition): array
    {
        return array_values(array_filter($definition['questions'] ?? [],
            static fn($q) => !empty($q['enabled'])));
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
            if ($type === 'fulfillment') {
                $fulfillment = (string)($post['fulfillment'] ?? '');
                $options = [];
                foreach ($question['options'] as $option) $options[$option['value']] = $option['label'];
                if (!isset($options[$fulfillment])) {
                    if ($required) {
                        return $fail('Please tell us how you want to get it — pickup, delivery, ship it, or not sure yet.');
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
                $town = substr(trim((string)($post['town'] ?? '')), 0, 80);
                $zip = substr(trim((string)($post['zip'] ?? '')), 0, 12);
                if ($fulfillment === 'delivery' || $fulfillment === 'ship') {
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
                if ($required && $fulfillment === '' && $town === '' && $zip === '') {
                    return $fail('Please enter your town / city and ZIP code.');
                }
                $answers['town'] = $town;
                $answers['zip'] = $zip;
                $snapshot['value'] = ['town' => $town, 'zip' => $zip];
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
                    if (($fulfillment === 'delivery' || $fulfillment === 'ship')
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
            $lines = [];
            foreach ($a['_answers'] as $snapshot) {
                foreach ((array)($snapshot['lines'] ?? []) as $line) {
                    $lines[] = (string)$line;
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
        foreach ($labels as $key => [$label, $options]) {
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
        $fulfillment = (string)($a['fulfillment'] ?? '');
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
            'fulfillment', 'town', 'zip', 'photo_attached',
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
        $legacy = ['delivery' => 'local_delivery', 'ship' => 'ship_freight',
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
        if ($field === 'vendor_pickup') {
            return trim((string)($quote['fulfillment_location'] ?? ''));
        }
        if ($field === 'ship_parcel' || $field === 'ship_freight') {
            return trim((string)($quote['shipping_carrier'] ?? ''));
        }
        return trim((string)($quote['fulfillment_note'] ?? ''));
    }
    /** Town / ZIP from the stored answers ('' when not given). */
    public static function locationText(array $quote): string
    {
        $a = self::questionnaireAnswers($quote);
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
        if (!file_exists($guardDir . '/.htaccess')) {
            @file_put_contents($guardDir . '/.htaccess',
                "php_admin_flag engine off\nRemoveHandler .php .phtml .php3 .php4 .php5 .phps .cgi .pl\n"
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
                    if ($resized !== false) { imagedestroy($image); $image = $resized; }
                }
                if ($ext === 'jpg') $stored = imagejpeg($image, $dest, 85);
                elseif ($ext === 'png') $stored = imagepng($image, $dest, 6);
                elseif ($ext === 'webp' && function_exists('imagewebp')) $stored = imagewebp($image, $dest, 85);
                elseif ($ext === 'gif') $stored = imagegif($image, $dest);
                imagedestroy($image);
            }
        }
        if (!$stored) $stored = @move_uploaded_file($file['tmp_name'], $dest);
        if (!$stored || !file_exists($dest)) {
            return ['', '', 'The photo could not be saved. Please send the request without a photo.'];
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
                'cash' => 'Cash', 'check' => 'Check', 'zelle' => 'Zelle',
                'debit_card' => 'Debit card', 'house_credit' => 'House Credit'];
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
        $n = strtolower(trim($name));
        if ($n === '') return false;
        if (preg_match('/\b(kit|kits|supplies|supply|materials?|products?)\b/', $n)) {
            return (bool)preg_match('/\b(labor|labour)\b/', $n)
                && !preg_match('/\b(kit|kits|supplies|supply)\b/', $n);
        }
        if (preg_match('/\b(labor|labour)\b/', $n)) return true;
        return (bool)preg_match('/^(installation|installing|install)\b/', $n);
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
            $unitBasis = ($fromAdmin && in_array(($line['unit_basis'] ?? 'each'),
                ['each', 'carton', 'sqft'], true)) ? ($line['unit_basis'] ?? 'each') : 'each';
            if ($pid > 0) {
                $p = self::productRow($pid);
                if (!$p) continue;
                if ($pname === '') $pname = (string)$p['products_name'];
                if ($model === '') $model = (string)$p['products_model'];
                $catalogPrice = (float)$p['products_price'];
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
                'attributes' => substr((string)($line['attributes'] ?? ''), 0, 2000),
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
        $taxable = array_key_exists('taxable', $c)
            ? (!empty($c['taxable']) ? 1 : 0)
            : (self::isLaborLineName((string)($c['name'] ?? '')) ? 0 : 1);
        $db->Execute("INSERT INTO " . self::itemsTable()
            . " (quote_id, products_id, products_model, products_name, qty, unit_price,"
            . " area_sqft, coverage_sqft, waste_percent, unit_basis, attributes, note"
            . (self::hasTaxItemColumn() ? ", taxable" : '') . ")"
            . " VALUES (" . $quoteId . "," . (int)($c['products_id'] ?? 0) . ",'"
            . zen_db_input(substr((string)($c['model'] ?? ''), 0, 64)) . "','"
            . zen_db_input(substr((string)($c['name'] ?? ''), 0, 255)) . "',"
            . (float)($c['qty'] ?? 1) . "," . round(max(0.0, (float)($c['unit_price'] ?? 0)), 2) . ","
            . round(max(0.0, (float)($c['area_sqft'] ?? 0)), 2) . ","
            . round(max(0.0, (float)($c['coverage_sqft'] ?? 0)), 2) . ","
            . round(max(0.0, min(50.0, (float)($c['waste_percent'] ?? 0))), 2) . ",'"
            . zen_db_input(in_array(($c['unit_basis'] ?? 'each'), ['each', 'carton', 'sqft'], true) ? $c['unit_basis'] : 'each') . "','"
            . zen_db_input(substr((string)($c['attributes'] ?? ''), 0, 2000)) . "','"
            . zen_db_input(substr((string)($c['note'] ?? ''), 0, 255)) . "'"
            . (self::hasTaxItemColumn() ? "," . $taxable : '') . ")");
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
                'attributes' => $it['attributes'], 'note' => $it['note'],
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

    private static function sendMail(string $to, string $name, string $subject, string $body, string $fromName = ''): void
    {
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        $from = defined('EMAIL_FROM') ? (string)EMAIL_FROM
            : (defined('STORE_OWNER_EMAIL_ADDRESS') ? (string)STORE_OWNER_EMAIL_ADDRESS : '');
        $store = $fromName !== '' ? $fromName
            : (defined('STORE_NAME') ? (string)STORE_NAME : 'Store');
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
        $fulfillment = self::normalizeFulfillment($quote['fulfillment'] ?? '');
        if ($fulfillment !== 'either') {
            $detail = self::fulfillmentDetail($quote);
            $lines[] = 'Fulfillment: ' . self::fulfillmentLabel($quote)
                . ($detail !== '' ? ' — ' . $detail : '');
        }
        $carrier = trim((string)($quote['shipping_carrier'] ?? ''));
        $lines[] = self::shippingLabel($quote)
            . (($fulfillment === 'ship_parcel' || $fulfillment === 'ship_freight')
                && $carrier !== '' ? ' (' . $carrier . ')' : '')
            . ': ' . self::money($t['shipping']);
        $lines[] = self::taxLabel($t) . ': ' . self::money($t['tax'])
            . (!empty($t['tax_exempt']) ? ' (exempt)' : '');
        $lines[] = 'Total: ' . self::money($t['total']);
        $lines[] = $t['terms_label'] . ': ' . self::money($t['due_now']);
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
                $lines[] = 'How will you be paying? Paying by ' . implode(' or ', $feeLabels)
                    . ' adds a ' . $pct . ' service fee (' . self::money($t['fee_due'])
                    . ' on the amount due now, ' . self::money($t['due_now_with_fee']) . ' due now in total). '
                    . 'Paying by ' . implode(', ', $freeLabels) . ' has no service fee ('
                    . self::money($t['due_now']) . ' due now). You will choose on the quote page before accepting.';
            }
        }
        return implode("\n", $lines);
    }

    /**
     * Friendly reminder / expired-notice email: quote number, total
     * and amount due both payment ways (via quoteText), valid-until
     * date, customer quote link, and store contact. Returns
     * [subject, body] so Settings preview can render it unsent.
     */
    public static function reminderEmailText(array $quote, string $kind): array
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
            if (trim((string)($quote['customer_message'] ?? '')) !== '') {
                $lines[] = '';
                $lines[] = (string)$quote['customer_message'];
            }
            $lines[] = '';
            $lines[] = 'Accept, decline, or ask a question here (no login needed):';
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
        return [$subject, implode("\n", $lines)];
    }

    public static function emailCustomer(array $quote, string $kind, string $note = '', bool $force = false): void
    {
        if (!$force && self::cfg('EMAIL_CUSTOMER', 'true') !== 'true') return;
        if ($kind === 'reminder' || $kind === 'expired') {
            [$subject, $body] = self::reminderEmailText($quote, $kind);
            $fromName = trim(self::cfg('REMINDER_FROM_NAME', ''));
            self::sendMail((string)$quote['customer_email'], (string)$quote['customer_name'],
                $subject, $body, $fromName);
            return;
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
        } elseif ($kind === 'sent') {
            $lines[] = 'Your quote '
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
        if ($terms !== '' && $kind === 'sent') {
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
        } elseif ($status === 'expired' && $until !== null && $until >= -30) {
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
            . " AND q.expiry_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)))";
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

    /** Quotes whose expired notice is due (once, within 7 days of expiry). */
    private static function expiredNoticeCandidates(): array
    {
        $rows = [];
        if (self::cfg('REMINDER_EXPIRED_NOTICE', 'true') !== 'true') return $rows;
        $r = self::q("SELECT * FROM " . self::quotesTable()
            . " WHERE status IN ('sent','viewed','expired')"
            . " AND expiry_date IS NOT NULL AND expiry_date <> '0000-00-00'"
            . " AND expiry_date < CURDATE()"
            . " AND expiry_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)"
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
        self::emailCustomer($quote, $kind, '', true);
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
            'payment_method' => $t['payment_method'],
            'fee_percent' => $t['fee_percent'],
            'fee_due' => $t['fee_due'],
            'fee_applies' => $t['fee_applies'],
            'prices' => $priceMap,
            'fulfillment' => (string)($quote['fulfillment'] ?? 'either'),
            'shipping_amount' => $t['shipping'],
            'shipping_carrier' => trim((string)($quote['shipping_carrier'] ?? '')),
            'fulfillment_location' => trim((string)($quote['fulfillment_location'] ?? '')),
        ];
        $_SESSION['shipping'] = self::checkoutShippingSelection();
        // Preselect the matching checkout payment method when the
        // store has it installed; the customer can still switch at
        // checkout, and the quote adjustment follows the method
        // actually selected there (fee charged exactly once).
        $payMap = ['credit_card' => 'authorizenet_accept', 'paypal' => 'paypalr',
            'zelle' => 'zelle', 'check' => 'zenx_check', 'house_credit' => 'jns_house_credit'];
        $payCode = $payMap[$t['payment_method']] ?? '';
        if ($payCode !== '' && defined('MODULE_PAYMENT_INSTALLED')
            && in_array($payCode . '.php', explode(';', (string)MODULE_PAYMENT_INSTALLED), true)) {
            $_SESSION['payment'] = $payCode;
        }
        return ['checkout', ''];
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
            if ($fulfillment === 'vendor_pickup' && $location !== '') {
                $title .= ' — ' . $location;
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
            . zen_db_input($t['payment_method'] !== '' ? $t['payment_label'] . ' (quote ' . $quote['quote_number'] . ')' : 'Quote ' . $quote['quote_number']) . "','','"
            . zen_db_input(self::fulfillmentLabel($quote)
                . (self::fulfillmentDetail($quote) !== '' ? ' — ' . self::fulfillmentDetail($quote) : '')) . "','','"
            . zen_db_input($currency) . "',1," . ($t['fee_applies'] ? $t['total_with_fee'] : $t['total']) . "," . $t['tax'] . ",1,NOW(),NOW())");
        $orderId = (int)$db->Insert_ID();
        foreach ($items as $it) {
            $db->Execute("INSERT INTO " . TABLE_ORDERS_PRODUCTS
                . " (orders_id, products_id, products_model, products_name, products_price, final_price,"
                . " products_tax, products_quantity, products_prid) VALUES ("
                . $orderId . "," . (int)$it['products_id'] . ",'" . zen_db_input((string)$it['products_model']) . "','"
                . zen_db_input((string)$it['products_name']) . "'," . (float)$it['unit_price'] . ","
                . (float)$it['unit_price'] . ","
                . (($t['tax_mode'] === 'auto' && !$t['tax_exempt']
                    && !$t['tax_override'] && self::itemTaxable($it))
                    ? $t['tax_rate'] : 0)
                . "," . (float)$it['qty'] . ",'"
                . (int)$it['products_id'] . "')");
        }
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
        $comment = 'Created from quote ' . $quote['quote_number'] . '. '
            . (!empty($t['tax_exempt']) ? 'Tax exempt. ' : '')
            . 'Total ' . self::money($t['fee_applies'] ? $t['total_with_fee'] : $t['total'])
            . ($t['payment_method'] !== '' ? ' paying by ' . $t['payment_label'] : '')
            . ($t['fee_applies'] ? ' including ' . self::qty($t['fee_percent']) . '% service fee ' . self::money($t['fee_full']) : '')
            . '; ' . lcfirst($t['terms_label']) . ' ' . self::money($t['due_now_payable'])
            . ($t['balance'] > 0 ? ', ' . lcfirst($t['balance_label']) . ' ' . self::money($t['balance']) : '') . '.';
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
            . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['due_now']
                + (!empty($_SESSION['zenx_quote_checkout']['fee_charged']) ? (float)($_SESSION['zenx_quote_checkout']['fee_due'] ?? 0) : 0)))
            . " of " . zen_db_input(self::money((float)$_SESSION['zenx_quote_checkout']['total']))
            . (!empty($_SESSION['zenx_quote_checkout']['fee_charged'])
                ? ", including " . zen_db_input(self::qty((float)($_SESSION['zenx_quote_checkout']['fee_percent'] ?? 0)))
                    . "% service fee " . zen_db_input(self::money((float)($_SESSION['zenx_quote_checkout']['fee_due'] ?? 0)))
                : '')
            . ").')");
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
