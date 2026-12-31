<?php
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Quote-to-Order & Pay Link installer (v1.2.38).
 * Creates quote tables, Configuration > zenX Quote-to-Order settings,
 * the Customers > zenX Quotes admin page, and enables the quote
 * order-total adjustment and session-guarded quote shipping
 * modules (both inert unless a quote checkout is in the session).
 * Uninstall deregisters the admin page, removes settings and both
 * modules; quote tables are retained
 * (purge SQL in README) so quote records are never destroyed.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys/
     *  addConfigurationGroup) arrived in Zen Cart 2.0.1; on 2.0.0 do the
     *  same work directly. addConfigurationGroup also changed signature:
     *  2.0.1 takes (string $title, array $properties), 2.1+ takes
     *  (array $properties). */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION, $data);
    }

    private function zenxAddConfigurationGroup(array $properties): int
    {
        global $db;
        $title = (string)($properties['configuration_group_title'] ?? '');
        if ($title !== '') {
            $existing = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "'"
                . " ORDER BY configuration_group_id LIMIT 1");
            if (!$existing->EOF) return (int)$existing->fields['configuration_group_id'];
        }
        if (method_exists($this, 'addConfigurationGroup')) {
            $param = (new ReflectionMethod($this, 'addConfigurationGroup'))->getParameters()[0] ?? null;
            $type = $param !== null ? $param->getType() : null;
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                // Zen Cart 2.0.1 signature. Its implementation runs a
                // broken UPDATE (double WHERE) when sort_order is empty,
                // which is a fatal DB error, so always supply one.
                if (empty($properties['sort_order'])) {
                    $max = $db->Execute("SELECT COALESCE(MAX(configuration_group_id), 0) AS m FROM " . TABLE_CONFIGURATION_GROUP);
                    $properties['sort_order'] = (int)$max->fields['m'] + 1;
                }
                return (int)$this->addConfigurationGroup($title, $properties);
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description',
                  'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION_GROUP, $data);
        $groupId = (int)$db->insert_ID();
        if (empty($properties['sort_order']) && $groupId > 0) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = " . $groupId
                . " WHERE configuration_group_id = " . $groupId);
        }
        return $groupId;
    }
    private function createTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_quotes (
            quote_id int(11) NOT NULL AUTO_INCREMENT,
            quote_number varchar(32) NOT NULL DEFAULT '',
            access_token char(32) NOT NULL DEFAULT '',
            customers_id int(11) NOT NULL DEFAULT 0,
            customer_name varchar(128) NOT NULL DEFAULT '',
            customer_email varchar(255) NOT NULL DEFAULT '',
            customer_phone varchar(64) NOT NULL DEFAULT '',
            customer_company varchar(128) NOT NULL DEFAULT '',
            status varchar(32) NOT NULL DEFAULT 'new',
            fulfillment varchar(32) NOT NULL DEFAULT 'either',
            needed_by date DEFAULT NULL,
            customer_notes text,
            customer_message text,
            admin_notes text,
            subtotal decimal(12,2) NOT NULL DEFAULT 0.00,
            shipping_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            shipping_label varchar(128) NOT NULL DEFAULT '',
            tax_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            tax_exempt tinyint(1) NOT NULL DEFAULT 0,
            tax_override tinyint(1) NOT NULL DEFAULT 0,
            discount_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            total decimal(12,2) NOT NULL DEFAULT 0.00,
            deposit_percent decimal(6,2) NOT NULL DEFAULT 0.00,
            deposit_override tinyint(1) NOT NULL DEFAULT 0,
            payment_method varchar(32) NOT NULL DEFAULT '',
            due_now decimal(12,2) NOT NULL DEFAULT 0.00,
            expiry_date date DEFAULT NULL,
            reminder_sent tinyint(1) NOT NULL DEFAULT 0,
            reminder_mode varchar(16) NOT NULL DEFAULT '',
            reminder_last_sent datetime DEFAULT NULL,
            reminder_count int(11) NOT NULL DEFAULT 0,
            orders_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            last_modified datetime DEFAULT NULL,
            sent_date datetime DEFAULT NULL,
            viewed_date datetime DEFAULT NULL,
            accepted_date datetime DEFAULT NULL,
            converted_date datetime DEFAULT NULL,
            questionnaire mediumtext,
            photo_path varchar(255) NOT NULL DEFAULT '',
            photo_name varchar(255) NOT NULL DEFAULT '',
            shipping_carrier varchar(128) NOT NULL DEFAULT '',
            fulfillment_location varchar(255) NOT NULL DEFAULT '',
            fulfillment_note varchar(255) NOT NULL DEFAULT '',
            fulfillment_meta mediumtext,
            barrier_choice varchar(32) NOT NULL DEFAULT '',
            barrier_subfloor varchar(16) NOT NULL DEFAULT '',
            barrier_install_state varchar(2) NOT NULL DEFAULT '',
            barrier_ack_at datetime DEFAULT NULL,
            barrier_ack_by varchar(16) NOT NULL DEFAULT '',
            barrier_meta mediumtext,
            PRIMARY KEY (quote_id),
            UNIQUE KEY idx_quote_number (quote_number),
            KEY idx_customer (customers_id), KEY idx_status (status), KEY idx_expiry (expiry_date)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_items (
            item_id int(11) NOT NULL AUTO_INCREMENT,
            quote_id int(11) NOT NULL DEFAULT 0,
            products_id int(11) NOT NULL DEFAULT 0,
            products_model varchar(64) NOT NULL DEFAULT '',
            products_name varchar(255) NOT NULL DEFAULT '',
            qty decimal(10,2) NOT NULL DEFAULT 1.00,
            unit_price decimal(12,2) NOT NULL DEFAULT 0.00,
            area_sqft decimal(12,2) NOT NULL DEFAULT 0.00,
            coverage_sqft decimal(10,2) NOT NULL DEFAULT 0.00,
            waste_percent decimal(6,2) NOT NULL DEFAULT 0.00,
            unit_basis varchar(16) NOT NULL DEFAULT 'each',
            attributes text,
            note varchar(255) NOT NULL DEFAULT '',
            taxable tinyint(1) NOT NULL DEFAULT 1,
            is_service tinyint(1) DEFAULT NULL,
            PRIMARY KEY (item_id), KEY idx_quote (quote_id), KEY idx_product (products_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_history (
            history_id int(11) NOT NULL AUTO_INCREMENT,
            quote_id int(11) NOT NULL DEFAULT 0,
            status varchar(32) NOT NULL DEFAULT '',
            comment text,
            notified tinyint(1) NOT NULL DEFAULT 0,
            admin_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (history_id), KEY idx_quote (quote_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Upgrade path: area columns on pre-existing items tables.
        $cols = [];
        $r = $db->Execute("SHOW COLUMNS FROM " . $p . "zenx_quote_items");
        while (!$r->EOF) { $cols[] = $r->fields['Field']; $r->MoveNext(); }
        $add = [
            // v1.2.13 per-line taxable flag (labor lines unticked).
            'taxable' => "tinyint(1) NOT NULL DEFAULT 1",
            'area_sqft' => "decimal(12,2) NOT NULL DEFAULT 0.00",
            'coverage_sqft' => "decimal(10,2) NOT NULL DEFAULT 0.00",
            'waste_percent' => "decimal(6,2) NOT NULL DEFAULT 0.00",
            'unit_basis' => "varchar(16) NOT NULL DEFAULT 'each'",
            // v1.2.38 per-line Service choice: NULL = Auto (name
            // check), 1 = service, 0 = goods. Existing lines stay
            // Auto, so nothing changes until staff classify a line.
            'is_service' => "tinyint(1) DEFAULT NULL",
        ];
        foreach ($add as $col => $def) {
            if (!in_array($col, $cols, true)) {
                $db->Execute("ALTER TABLE " . $p . "zenx_quote_items ADD COLUMN " . $col . " " . $def);
                if ($col === 'taxable') {
                    // One-time, only when the column is new: lines
                    // already named like labor/installation start
                    // unticked so auto tax excludes them. Stored
                    // quote tax/totals are NOT recalculated here,
                    // so sent/accepted quotes keep their snapshot.
                    // Staff can re-tick any line in admin.
                    $db->Execute("UPDATE " . $p . "zenx_quote_items SET taxable = 0"
                        . " WHERE LOWER(products_name) REGEXP 'labor|labour'"
                        . " AND LOWER(products_name) NOT REGEXP 'kit|supplies|supply'");
                    $db->Execute("UPDATE " . $p . "zenx_quote_items SET taxable = 0"
                        . " WHERE LOWER(products_name)"
                        . " REGEXP '^[[:space:]]*(installation|installing|install)([[:space:]]|$)'"
                        . " AND LOWER(products_name) NOT REGEXP 'kit|supplies|supply|material'");
                }
            }
        }
        // Upgrade path: questionnaire columns on pre-existing quotes tables.
        $qcols = [];
        $r = $db->Execute("SHOW COLUMNS FROM " . $p . "zenx_quote_quotes");
        while (!$r->EOF) { $qcols[] = $r->fields['Field']; $r->MoveNext(); }
        $qadd = [
            // v1.2.13 auto tax + exempt button state. Existing
            // quotes default exempt=0 / override=0 and keep their
            // stored tax exactly; nothing is recalculated here.
            'tax_exempt' => "tinyint(1) NOT NULL DEFAULT 0",
            'tax_override' => "tinyint(1) NOT NULL DEFAULT 0",
            'deposit_override' => "tinyint(1) NOT NULL DEFAULT 0",
            // v1.2.7 payment choice + service-fee disclosure.
            'payment_method' => "varchar(32) NOT NULL DEFAULT ''",
            'questionnaire' => "mediumtext",
            'photo_path' => "varchar(255) NOT NULL DEFAULT ''",
            'photo_name' => "varchar(255) NOT NULL DEFAULT ''",
            // v1.2.4 fulfillment types + rating panel.
            'shipping_label' => "varchar(128) NOT NULL DEFAULT ''",
            'shipping_carrier' => "varchar(128) NOT NULL DEFAULT ''",
            'fulfillment_location' => "varchar(255) NOT NULL DEFAULT ''",
            'fulfillment_note' => "varchar(255) NOT NULL DEFAULT ''",
            'fulfillment_meta' => "mediumtext",
            // v1.2.8 expiry reminders + follow-up.
            'reminder_mode' => "varchar(16) NOT NULL DEFAULT ''",
            'reminder_last_sent' => "datetime DEFAULT NULL",
            'reminder_count' => "int(11) NOT NULL DEFAULT 0",
            // v1.2.19 vapor barrier / Visqueen choice. Existing
            // quotes start with no choice recorded; the customer
            // page offers it dynamically on sent/viewed quotes.
            'barrier_choice' => "varchar(32) NOT NULL DEFAULT ''",
            'barrier_subfloor' => "varchar(16) NOT NULL DEFAULT ''",
            'barrier_install_state' => "varchar(2) NOT NULL DEFAULT ''",
            'barrier_ack_at' => "datetime DEFAULT NULL",
            'barrier_ack_by' => "varchar(16) NOT NULL DEFAULT ''",
            'barrier_meta' => "mediumtext",
        ];
        foreach ($qadd as $col => $def) {
            if (!in_array($col, $qcols, true)) {
                $db->Execute("ALTER TABLE " . $p . "zenx_quote_quotes ADD COLUMN " . $col . " " . $def);
            }
        }
        // v1.2.4: fulfillment type values outgrow varchar(16) headroom.
        $r = $db->Execute("SHOW COLUMNS FROM " . $p . "zenx_quote_quotes LIKE 'fulfillment'");
        if (!$r->EOF && stripos((string)$r->fields['Type'], 'varchar(32)') === false) {
            $db->Execute("ALTER TABLE " . $p . "zenx_quote_quotes"
                . " MODIFY fulfillment varchar(32) NOT NULL DEFAULT 'either'");
        }
        // v1.2.38 guest-request rate log (IP hash + email), so the
        // per-hour limit survives a fresh session. Rows are pruned
        // after a day by the manager.
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_requests (
            request_id int(11) NOT NULL AUTO_INCREMENT,
            ip_hash char(64) NOT NULL DEFAULT '',
            email varchar(255) NOT NULL DEFAULT '',
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (request_id),
            KEY idx_ip (ip_hash, date_added),
            KEY idx_email (email(191), date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // Form builder definition (one row, form_id = 1). Seeded by
        // seedFormDefinition(): generic preset on a fresh install,
        // the store's existing questionnaire on upgrade.
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_form (
            form_id int(11) NOT NULL DEFAULT 1,
            definition mediumtext,
            last_modified datetime DEFAULT NULL,
            PRIMARY KEY (form_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // v1.2.2 terms recalc for existing quotes (stored due_now
        // only; sent version snapshots and accepted/converted terms
        // are untouched): materials only = full total, installation
        // = install deposit % (config if set, else 50).
        $installPct = 50.0;
        $cfgR = $db->Execute("SELECT configuration_value FROM " . $p
            . "configuration WHERE configuration_key = 'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT' LIMIT 1");
        if (!$cfgR->EOF && (float)$cfgR->fields['configuration_value'] > 0) {
            $installPct = min(100.0, (float)$cfgR->fields['configuration_value']);
        }
        $fullPay = true;
        $cfgR = $db->Execute("SELECT configuration_value FROM " . $p
            . "configuration WHERE configuration_key = 'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY' LIMIT 1");
        if (!$cfgR->EOF) $fullPay = $cfgR->fields['configuration_value'] === 'true';
        if ($fullPay) {
            $db->Execute("UPDATE " . $p . "zenx_quote_quotes SET due_now = total"
                . " WHERE deposit_override = 0 AND status NOT IN ('accepted','converted')"
                . " AND questionnaire LIKE '%\"install_choice\":\"materials_only\"%'");
        }
        $db->Execute("UPDATE " . $p . "zenx_quote_quotes SET due_now = ROUND(total * " . $installPct . " / 100, 2)"
            . " WHERE deposit_override = 0 AND status NOT IN ('accepted','converted')"
            . " AND questionnaire LIKE '%\"install_choice\":\"install\"%'");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_versions (
            version_id int(11) NOT NULL AUTO_INCREMENT,
            quote_id int(11) NOT NULL DEFAULT 0,
            version_no int(11) NOT NULL DEFAULT 1,
            snapshot mediumtext,
            total decimal(12,2) NOT NULL DEFAULT 0.00,
            admin_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (version_id), KEY idx_quote (quote_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        // v1.2.8: reminder log — one row per automatic threshold /
        // expired notice per quote per expiry date (unique key is
        // the dedupe), plus manual sends (expiry_date NULL so staff
        // can send more than one).
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_quote_reminders (
            reminder_id int(11) NOT NULL AUTO_INCREMENT,
            quote_id int(11) NOT NULL DEFAULT 0,
            kind varchar(16) NOT NULL DEFAULT 'auto',
            threshold_key varchar(32) NOT NULL DEFAULT '',
            expiry_date date DEFAULT NULL,
            email_to varchar(255) NOT NULL DEFAULT '',
            admin_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (reminder_id),
            UNIQUE KEY idx_dedupe (quote_id, threshold_key, expiry_date),
            KEY idx_quote (quote_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }


    /**
     * Seed the form-builder definition if none is saved yet.
     * Fresh install: the neutral Generic quote preset (no trade
     * assumed). Upgrade: the questionnaire the store already asks,
     * rebuilt from its Ask:* / fulfillment-label settings, so the
     * popup renders and stores identically until the shop edits it
     * in Customers > zenX Quotes > Form builder.
     */
    private function seedFormDefinition(bool $isUpgrade): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $r = $db->Execute("SELECT form_id FROM " . $p . "zenx_quote_form WHERE form_id = 1 LIMIT 1");
        if (!$r->EOF) return;
        $manager = __DIR__ . '/../catalog/includes/classes/ZenxQuoteManager.php';
        if (!class_exists('ZenxQuoteManager') && file_exists($manager)) {
            require_once $manager;
        }
        if (!class_exists('ZenxQuoteManager')) return;
        $definition = $isUpgrade
            ? ZenxQuoteManager::legacyFormDefinition()
            : ZenxQuoteManager::formPresets()['generic']['definition'];
        [$clean, $error] = ZenxQuoteManager::sanitizeFormDefinition($definition);
        if ($error !== '' || $clean === null) return;
        $db->Execute("INSERT INTO " . $p . "zenx_quote_form"
            . " (form_id, definition, last_modified) VALUES (1, '"
            . zen_db_input((string)json_encode($clean)) . "', NOW())");
    }

    /** On upgrade only: seed the payment-module map if it is missing.
     *  Existing shops keep their own saved mapping untouched. */
    private function zenxSeedPaymentModules(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Quote-to-Order',
            'configuration_group_description' => 'Request-a-quote, quote inbox, pay link and conversion settings',
            'visible' => 1,
        ]);
        $this->zenxAddConfigurationKey('ZENX_QUOTE_PAYMENT_MODULES', [
            'configuration_title' => 'Checkout Module For Each Payment Choice',
            'configuration_value' => 'credit_card:authorizenet_accept,paypal:paypalr,zelle:zelle,check:moneyorder',
            'configuration_description' => 'Which checkout payment module to preselect for each payment choice, as key:module pairs separated by commas (the module is its file name without .php). A choice with no pair, or a module that is not installed, preselects nothing.',
            'configuration_group_id' => $groupId,
            'sort_order' => 500,
        ]);
    }

    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Quote-to-Order',
            'configuration_group_description' => 'Request-a-quote, quote inbox, pay link and conversion settings',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        // Seed the quote service fee from checkout's payment-module
        // fee (first percentage) so the quote discloses exactly what
        // checkout charges; 0 when checkout has no such fee.
        $seedFeePct = '0';
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $feeR = $db->Execute("SELECT configuration_value FROM " . $p
            . "configuration WHERE configuration_key = 'MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE' LIMIT 1");
        if (!$feeR->EOF) {
            foreach (explode(',', (string)$feeR->fields['configuration_value']) as $feePart) {
                $feePart = trim($feePart);
                if (substr($feePart, -1) === '%' && (float)$feePart > 0) {
                    $seedFeePct = (string)(float)$feePart;
                    break;
                }
            }
        }
        $settings = [
            'ZENX_QUOTE_ENABLED' => ['Quotes Enabled', 'true', 'Allow customers to request quotes online.', $bool],
            'ZENX_QUOTE_BUTTON_MODE' => ['Request a Quote Button', 'product_cart', 'Where the button shows: product pages and cart, product only, cart only, or off.', "zen_cfg_select_option(['product_cart', 'product', 'cart', 'off'], "],
            'ZENX_QUOTE_BUTTON_PLACEMENT' => ['Product Button Placement', 'beside', 'beside = under the product-help/Questions line if the template provides the #zenxProductHelp anchor, otherwise next to Add to Cart; questions = under that line only (falls back beside Add to Cart); above_cart / below_cart = before/after the Add to Cart area; below_price = under the price; replace = hide Add to Cart; custom = inside the element matching Button Custom Selector (falls back beside Add to Cart if absent).', "zen_cfg_select_option(['beside', 'questions', 'above_cart', 'below_cart', 'below_price', 'replace', 'custom'], "],
            'ZENX_QUOTE_BUTTON_CUSTOM_SELECTOR' => ['Button Custom Selector', '#zenxQuoteButtonPlaceholder', 'CSS selector for custom placement: put an empty element with this id/class in your template where the button should appear, e.g. <div id="zenxQuoteButtonPlaceholder"></div>.', null],
            'ZENX_QUOTE_BUTTON_CSS_CLASS' => ['Button Extra CSS Class', '', 'Optional extra CSS class(es) added to the quote button (it always carries zenx-quote-btn) for template styling.', null],
            'ZENX_QUOTE_BUTTON_SCOPE' => ['Product Button Scope', 'all', 'all products, or only Call for Price products.', "zen_cfg_select_option(['all', 'call_for_price'], "],
            'ZENX_QUOTE_BUTTON_LABEL' => ['Button Label', 'Request a Quote', 'Text on the product-page quote button.', null],
            'ZENX_QUOTE_BUTTON_CATEGORIES' => ['Button Category IDs', '', 'Optional comma list of category IDs; the button shows on products whose master category is inside these category trees (a top category covers all descendants). Blank = all categories.', null],
            'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORIES' => ['Button Excluded Category IDs', '', 'Optional comma list of category IDs whose trees never show the button (e.g. an accessories category).', null],
            'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORY_NAMES' => ['Button Excluded Category Names', '', 'Optional comma list of words; the button is hidden when any category in the product master-category path contains one (e.g. Accessories hides every Accessories subcategory).', null],
            'ZENX_QUOTE_QUESTIONNAIRE_ENABLED' => ['Popup Questionnaire', 'false', 'Off (default on a fresh install): button opens the generic full quote form. On: clicking the button opens the popup questionnaire. Build its questions in Customers > zenX Quotes > Form builder (presets: Flooring, Generic, Blank; add/edit/reorder/disable, conditional follow-ups, import/export).', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_CATEGORIES' => ['Questionnaire Category IDs', '', 'Optional comma list of category trees where the popup opens. Blank = wherever the button shows. Products with the button outside these trees use the full quote form (e.g. popup on one department only, button + full form elsewhere).', null],
            'ZENX_QUOTE_QUESTIONNAIRE_TITLE' => ['Questionnaire Title', 'Request a Quote', 'Popup heading.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_INTRO' => ['Questionnaire Intro', '', 'Popup intro text. Blank = default wording (estimate only, pricing confirmed by the store).', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_SIZE' => ['Question Label: Size', '', 'Heading/label wording for the size question. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_CURRENT_FLOOR' => ['Question Label: Current Floor', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_INSTALL' => ['Question Label: Installation', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_STAIRS' => ['Question Label: Stairs', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_TRANSITIONS' => ['Question Label: Transitions', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_ADDONS' => ['Question Label: Product Add-ons', '', 'Heading for the product add-on questions. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_LOCATION' => ['Question Label: Town / City', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_PHOTO' => ['Question Label: Photo', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_NOTES' => ['Question Label: Notes', '', 'Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE' => ['Ask: Size / Area', 'false', 'Ask length x width or total square feet with waste/overage and estimated boxes. Trade-specific; off by default.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_CURRENT_FLOOR' => ['Ask: Current Floor', 'false', 'Ask what floor is there now (carpet/tile/vinyl/wood/concrete/other).', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_INSTALL' => ['Ask: Installation vs Materials Only', 'false', 'Ask whether to quote installation, materials only, or not sure.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_STAIRS' => ['Ask: Stairs', 'false', 'Ask whether there are stairs, and how many steps.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_TRANSITIONS' => ['Ask: Transitions / Moldings', 'false', 'Ask whether transitions / moldings are needed.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_ADDONS' => ['Ask: Product Add-ons', 'false', 'Seed the built-in product add-ons question into a form that has not been saved yet (and the Flooring preset). The questions themselves come from Product Add-on Questions below; blank rules ask nothing. Saved forms: add the Built-in: product add-ons question in the Form builder.', $bool],
            'ZENX_QUOTE_ADDON_QUESTIONS' => ['Product Add-on Questions', '', 'One add-on question per line: category IDs | question label | summary label | excluded category names. Category IDs are trees matched on the product master-category path; excluded names prune a branch. Example: 101 | Do you need the matching accessory quoted? | Accessory — use your own category IDs, question and summary label. Each matching add-on is asked Yes / No / Not sure in the popup (when the form contains the Built-in: product add-ons question) and the answer is stored on the quote for staff to price. Blank (default) asks nothing.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_FULFILLMENT' => ['Ask: How Do You Want to Get It?', 'true', 'Ask pickup at store, delivery to job site (when offered, below), ship it (freight), or not sure yet — for installation and materials-only alike, nothing preselected. With Ask: Town / ZIP also on, delivery/ship require the delivery town + ZIP, pickup asks only an optional town (no ZIP), and not sure makes town/ZIP optional.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED' => ['Offer Delivery to Job Site Choice', 'true', 'Show the delivery-to-job-site choice in the popup fulfillment question. Turn off if you always ship freight: the choice leaves the popup (saved forms included, no form edit needed), a delivery answer posted anyway is stored as Ship it (freight), and older quotes read as freight instead of delivery. Staff-side admin fulfillment types (Local delivery / Installation job site) are unaffected.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_LABEL' => ['Fulfillment Question Label', 'How do you want to get it?', 'Popup heading for the fulfillment question. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_PICKUP_LABEL' => ['Fulfillment Pickup Label', 'Pickup at store', 'Popup label for the pickup choice. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_LABEL' => ['Fulfillment Delivery Label', 'Delivery to job site', 'Popup label for the delivery choice. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_SHIP_LABEL' => ['Fulfillment Ship Label', 'Ship it (freight)', 'Popup label for the ship-it choice. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_NOT_SURE_LABEL' => ['Fulfillment Not Sure Label', 'Not sure yet', 'Popup label for the not-sure choice. Blank = default.', null],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_LOCATION' => ['Ask: Delivery Address', 'true', 'Ask for the project address. With Require Full Delivery Address on, street, town/city, state and ZIP are all required on every request. Otherwise, with the fulfillment question on, town/ZIP become the delivery town/ZIP (required for delivery/ship, optional town only for pickup).', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_PHOTO' => ['Ask: Project Photo (Camera / Upload)', 'true', 'Allow an optional project photo: customers can snap one with their phone camera or upload a picture (images only, re-encoded, stored under images/zenx_quote_photos with script execution denied).', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_NOTES' => ['Ask: Notes', 'true', 'Show the optional notes box on the popup.', $bool],
            'ZENX_QUOTE_QUESTIONNAIRE_PHOTO_MAX_MB' => ['Project Photo Max Size (MB)', '5', 'Largest project photo accepted (camera snap or upload).', null],
            'ZENX_QUOTE_QUESTIONNAIRE_MIN_SECONDS' => ['Popup Spam Minimum Fill Seconds', '3', 'Popup submissions faster than this many seconds after the product page loaded are rejected (with the honeypot field, this stops most bots without a captcha). 0 = off.', null],
            'ZENX_QUOTE_ALLOW_GUEST' => ['Allow Guest Requests', 'true', 'Let guests request a quote with name + email (no account needed).', $bool],
            'ZENX_QUOTE_REQUIRE_PHONE' => ['Require Phone Number', 'false', 'Require a phone number on quote requests.', $bool],
            'ZENX_QUOTE_REQUIRE_FULL_NAME' => ['Require Full Name', 'false', 'Require first and last name on customer quote requests (popup and full form). Staff-created quotes in admin are exempt. Guests can still request a quote when Allow Guest Requests is on — logging in only pre-fills details.', $bool],
            'ZENX_QUOTE_REQUIRE_DELIVERY_ADDRESS' => ['Require Full Delivery Address', 'false', 'Require the full delivery/job address (street, town/city, state and ZIP) on every customer quote request, pickup included, so delivery and freight can be quoted without a follow-up email. The popup location question collects it (a separate street-address question is then hidden to avoid asking twice) and the full form gains address fields. Staff-created quotes in admin are exempt.', $bool],
            'ZENX_QUOTE_REQUEST_LIMIT_PER_HOUR' => ['Quote Requests Per Hour', '5', 'Most quote requests one visitor (by IP address) or one email address may send per hour, kept in the database so a new session does not reset it. Each request emails the typed address, so this also caps mail to an address someone else typed. Default: 5. 0 = off.', null],
            'ZENX_QUOTE_LINK_EXPIRY_DAYS' => ['Quote Link Lifetime (days)', '180', 'Days after a quote is sent (or requested, if never sent) that the customer link in old emails stops showing the quote. Staff can resend for a fresh link. Default: 180. 0 = links never expire.', null],
            'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS' => ['Default Quote Validity (days)', '14', 'Days a sent quote stays valid. 0 = no expiry.', null],
            'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT' => ['Default Deposit %', '0', 'Deposit due on acceptance when the customer is not sure about installation or did not answer, as a percent of the total. Staff can select a different % per quote. 0 or 100 = full amount due.', null],
            'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT' => ['Installation Deposit %', '50', 'When installation is included, this percent is due now and the balance is due on completion.', null],
            'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY' => ['Materials Only Paid in Full', 'true', 'When the customer chooses materials only (pickup, delivery or ship, no installation), the full total is due up front instead of a deposit. Staff can override per quote.', $bool],
            'ZENX_QUOTE_INSTALL_SERVICE_AREA' => ['Installation Service Area', '', 'Comma list of ZIP codes, ZIP prefixes ending in * (e.g. 123*), and/or town names where you offer installation. When the quote job town/ZIP is outside this area, the popup removes the installation choice with a materials-only note, the request is stored as materials only, no installation line shows on the quote, and a delivery choice is stored as freight. A ZIP decides on its own; with no ZIP the town is matched. Blank (default) = installation offered everywhere. Needs the town/ZIP question on the form.', null],
            'ZENX_QUOTE_TAX_MODE' => ['Quote Tax Mode', 'manual', 'manual (default) = staff type the Tax amount on each quote, as before. auto = the Tax box prefills and recalculates live at the Quote Tax Rate % below on new/draft quotes; typing in the Tax box overrides it (Recalculate returns to auto), and the Tax Exempt button zeroes it. Sent/accepted quotes are never auto-recalculated. Fresh installs start manual so nothing changes until the shop sets a rate and switches to auto.', "zen_cfg_select_option(['manual', 'auto'], "],
            'ZENX_QUOTE_TAX_RATE_PERCENT' => ['Quote Tax Rate %', '0', 'Auto-tax rate, e.g. 7 for 7%. Taxable base = taxable lines subtotal minus discount. Labor/installation lines are excluded by unticking their Taxable box on the quote (a new line named like labor starts unticked). Set this to your local rate; 0 = auto tax is always $0.', null],
            'ZENX_QUOTE_TAX_ON_SHIPPING' => ['Tax On Shipping', 'false', 'Add the shipping/delivery amount to the auto-tax base. Leave No unless your checkout taxes shipping (shipping module tax class set) — match checkout so quote tax and order tax agree.', $bool],
            'ZENX_QUOTE_PAYMENT_FEE_PERCENT' => ['Payment Service Fee %', $seedFeePct, 'Service fee added when the customer pays by a fee payment choice (below), shown on the quote page, email and PDF before acceptance so checkout is never a surprise. Basis matches checkout: subtotal + shipping - discount, tax excluded; on a deposit quote only the deposit share is charged now. Seeded from the checkout payment-module fee when present. 0 = no fee disclosure or payment choice required.', null],
            'ZENX_QUOTE_PAYMENT_METHODS' => ['Payment Choices', '', 'How-will-you-be-paying choices on the quote page as key|Label pairs separated by commas. Blank = Credit card, PayPal, Cash, Check, Zelle, Debit card, House Credit. The customer must pick one before accepting when a service fee is set; staff can preset it per quote.', null],
            'ZENX_QUOTE_PAYMENT_FEE_METHODS' => ['Payment Choices With Service Fee', 'credit_card,paypal', 'Keys of the payment choices that carry the service fee, comma separated. Every other choice is shown as no service fee.', null],
            'ZENX_QUOTE_REMINDER_MODE' => ['Reminder Mode', 'auto', 'auto = expiry reminders and the daily follow-up digest send themselves on the daily check (admin quotes page load, or the cron script). manual = nothing sends itself; staff work the Needs follow-up list and tap Send reminder now per quote. off = no automatic reminders or digest. The per-quote Send reminder now button always works in every mode, and each quote can override this mode (Auto / Manual only / Off) on its detail page.', "zen_cfg_select_option(['auto', 'manual', 'off'], "],
            'ZENX_QUOTE_REMINDER_DAYS' => ['Expiry Reminder Schedule (days before)', '3,1', 'Comma list of days before expiry to email the customer a friendly reminder, e.g. 3,1 = three days before and the day before. Each threshold sends once per quote; resending/revising re-arms the schedule. Blank or 0 = no threshold reminders.', null],
            'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE' => ['Expired Notice', 'true', 'In Auto mode, email the customer once after a sent/viewed quote expires (then no more reminders for that quote). The quote is marked Expired either way.', $bool],
            'ZENX_QUOTE_REMINDER_FOLLOWUP_DAYS' => ['Follow-up After (days since sent)', '3', 'A sent/viewed quote with no answer joins the Needs follow-up list (and the daily digest) this many days after it was sent, or sooner when it is about to expire. Recently expired quotes stay on the list for the Recently Expired days below.', null],
            'ZENX_QUOTE_REMINDER_RECENTLY_EXPIRED_DAYS' => ['Recently Expired on Follow-up List (days)', '30', 'Expired quotes stay on the Needs follow-up list this many days past expiry.', null],
            'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE_WINDOW_DAYS' => ['Expired Notice Window (days)', '7', 'The one expired-notice email may send within this many days after expiry.', null],
            'ZENX_QUOTE_REPORT_AGING_DAYS' => ['Report Aging (days)', '3', 'Report count of new/draft quotes older than this many days.', null],
            'ZENX_QUOTE_LIST_PER_PAGE' => ['Quotes Per Page (admin list)', '25', 'How many quotes each page of the admin list shows. Default: 25. Staff can pick a different count on the list itself.', null],
            'ZENX_QUOTE_ARCHIVE_AFTER_DAYS' => ['Archive Finished Quotes After (days)', '365', 'Expired, declined, converted and cancelled quotes older than this move off the Working list onto the Archived tab. Default: 365. 0 archives them as soon as they finish. Archiving only changes which tab shows them — nothing is deleted, and search/status links still find them under All.', null],
            'ZENX_QUOTE_PALLET_RIDER_MAX_LB' => ['Pallet Rider Max (lb)', '150', 'When rating freight, lines lighter than this ride the main pallet instead of getting their own.', null],
            'ZENX_QUOTE_TRANSITION_CATEGORY_WORD' => ['Transition Category Word', 'molding', 'Category-name word that boosts a transition auto-match. Blank = no boost.', null],
            'ZENX_QUOTE_REMINDER_DIGEST' => ['Daily Follow-up Digest', 'true', 'In Auto mode, email one summary per day of quotes needing follow-up, expiring soon and recently expired. Only sent when the list is not empty. Manual mode shows the list in admin only; Off sends nothing.', $bool],
            'ZENX_QUOTE_REMINDER_DIGEST_EMAIL' => ['Digest Email', '', 'Where the daily follow-up digest goes. Blank = Admin Notification Email, else the store owner email.', null],
            'ZENX_QUOTE_REMINDER_FROM_NAME' => ['Reminder From Name', '', 'Name reminders are signed with. Blank = store name.', null],
            'ZENX_QUOTE_REMINDER_LAST_RUN' => ['Reminder Last Run (internal)', '', 'Internal: date the daily reminder check last ran. Do not edit.', null],
            'ZENX_QUOTE_REMINDER_DIGEST_LAST' => ['Digest Last Sent (internal)', '', 'Internal: date the follow-up digest last sent. Do not edit.', null],
            'ZENX_QUOTE_PAYMENT_MODULES' => ['Checkout Module For Each Payment Choice', 'credit_card:authorizenet_accept,paypal:paypalr,zelle:zelle,check:moneyorder', 'Which checkout payment module to preselect for each payment choice, as key:module pairs separated by commas (the module is its file name without .php). A choice with no pair, or a module that is not installed, preselects nothing.', null],
            'ZENX_QUOTE_TERMS' => ['Quote Terms', '', 'Terms shown on the quote page, PDF and quote email (optional).', null],
            'ZENX_QUOTE_EMAIL_CUSTOMER' => ['Email Customer on Updates', 'true', 'Email the customer when a quote is received, sent, reminded and converted.', $bool],
            'ZENX_QUOTE_ATTACH_PAYMENT_FORMS' => ['Attach Payment Forms to Quote Email', 'false', 'Attach the quote-specific Check Authorization and Credit Card Authorization forms to the sent quote email, and spell out the three payment choices before the pay link: check (no service fee, form attached), Zelle (no service fee), then card/PayPal online including the service fee. Default off: the card form asks for card details on paper (it has no security-code field), so turn this on only if your shop takes payment that way. Staff can always send a form from quote detail. Existing shops keep their saved choice.', $bool],
            'ZENX_QUOTE_ITEMIZED_EMAIL' => ['Itemized Quote Email', 'true', 'List every quote line (item, model, quantity, unit price and amount) plus subtotal, discount, shipping/drop fee, tax, total, deposit and balance in the sent quote email, like an order invoice. Turn off to email totals only (the attached PDF and pay link still show every line).', $bool],
            'ZENX_QUOTE_DOC_LOGO' => ['Document Logo', '', 'Logo shown top-right on the quote email, quote PDF and payment authorization forms. Blank (default) = your template logo, else the classic header logo image. Or enter a catalog-relative path (e.g. images/my-logo.png) or a full https:// URL. PNG, JPG and GIF work; a transparent PNG is flattened onto white in PDFs.', null],
            'ZENX_QUOTE_DOC_ACCENT_COLOR' => ['Document Accent Colour', '#1b3a5c', 'Hex colour for document headings, the item-table header and the pay-link button in the quote email, quote PDF and payment forms. Default is navy (#1b3a5c); enter any #rrggbb colour to match your branding.', null],
            'ZENX_QUOTE_ATTACH_QUOTE_PDF' => ['Attach Itemized Quote PDF', 'true', 'Attach the itemized quote PDF to the sent quote email, in addition to the payment authorization forms when those are enabled. Preview email lists it before sending. Turn off to send the pay link without the quote PDF attached.', $bool],
            'ZENX_QUOTE_EMAIL_ADMIN' => ['Email Admin on Quote Activity', 'true', 'Email the store on new requests, acceptances, declines and questions.', $bool],
            'ZENX_QUOTE_ADMIN_EMAIL' => ['Admin Notification Email', '', 'Where quote notices go. Blank = store owner email.', null],
            'ZENX_QUOTE_AREA_ENABLED' => ['Area (Square Foot) Quoting', 'false', 'For products under the area categories below, ask square feet to cover instead of qty and convert to whole cartons using coverage.', $bool],
            'ZENX_QUOTE_AREA_CATEGORIES' => ['Area Category IDs', '', 'Comma list of category IDs for area-quoted products. Products under these with carton coverage are quoted by square feet. Blank = off.', null],
            'ZENX_QUOTE_AREA_WASTE_PERCENT' => ['Area Waste %', '5', 'Default waste/overage added to the square feet before converting to cartons. Customers can adjust it on the request.', null],
            'ZENX_QUOTE_AREA_PRICE_BASIS' => ['Area Catalog Price Basis', 'per_sqft', 'per_sqft = catalog price is per square foot (carton price = price x coverage); per_carton = catalog price is already per carton.', "zen_cfg_select_option(['per_sqft', 'per_carton'], "],
            'ZENX_QUOTE_FULFILLMENT_TYPES' => ['Admin Fulfillment Types', '', 'Which fulfillment types staff can pick on a quote, and their labels, as key|Label pairs separated by commas. Keys: pickup, local_delivery, ship_parcel, ship_freight, vendor_pickup, job_site. Blank = all six with default labels (Pickup at store, Local delivery, Ship parcel, Ship freight, Vendor pickup, Installation job site). Omit a key to hide that type.', null],
            'ZENX_QUOTE_RATING_ENABLED' => ['Live Parcel/Freight Rating Panel', 'true', 'On a quote set to Ship parcel or Ship freight, show a Get rates panel in admin that rates the quote lines through zenX Elite Shipper (its ShipStation or direct carrier/freight accounts) right there. Quote only, nothing is booked; picking a rate fills the shipping amount and carrier/service, and the amount stays editable by hand. Without Elite Shipper installed the panel explains that and manual pricing is unaffected.', $bool],
            'ZENX_QUOTE_RATING_DEFAULT_STATE' => ['Shop Tax / Home State', '', 'Your shop state for the per-quote Tax choice: Auto charges tax only when the destination is in this state and exempts out-of-state destinations. The destination state itself comes from the customer ZIP/address picker, never from this setting. Blank = Auto cannot decide tax.', null],
            'ZENX_QUOTE_VENDOR_PICKUP_LOCATIONS' => ['Vendor Pickup Locations', '', 'One vendor pickup location per line, offered as suggestions on vendor-pickup quotes (staff can always type a different one). Blank = no suggestions.', null],
            'ZENX_QUOTE_BARRIER_ENABLED' => ['Vapor Barrier Choice', 'false', 'Offer a vapor barrier (e.g. 6-mil poly / Visqueen) choice on quotes containing click-lock flooring: the customer adds the calculated rolls, says they already have a barrier, opts out with an acknowledgment, or records a wood/other subfloor, before accepting. This is a manufacturer/warranty instruction for flooring over concrete, not a building-code claim. Off by default; set the product and trigger categories below, then turn on.', $bool],
            'ZENX_QUOTE_BARRIER_LABEL' => ['Vapor Barrier Label', 'Vapor barrier', 'What the choice is called on the quote page, email and PDF, enter the name your shop uses.', null],
            'ZENX_QUOTE_BARRIER_PRODUCT_ID' => ['Vapor Barrier Product ID', '', 'Catalog product added when the customer chooses Add. Blank = use the model below.', null],
            'ZENX_QUOTE_BARRIER_PRODUCT_MODEL' => ['Vapor Barrier Product Model', '', 'Catalog model of the barrier product (used when no product ID is set). Price always comes from the catalog at add time.', null],
            'ZENX_QUOTE_BARRIER_COVERAGE_SQFT' => ['Vapor Barrier Coverage (sq ft/roll)', '', 'Square feet one roll covers; rolls needed = quote flooring sq ft / coverage, rounded up. Blank = read it from the product name/description.', null],
            'ZENX_QUOTE_BARRIER_TRIGGER_CATEGORIES' => ['Vapor Barrier Trigger Category IDs', '', 'Comma list of category trees whose products need the choice (e.g. residential luxury vinyl plank and laminate). A product counts by its master category; blank = feature never triggers.', null],
            'ZENX_QUOTE_BARRIER_EXCLUDE_CATEGORY_NAMES' => ['Vapor Barrier Excluded Category Names', '', 'Comma list of words; trigger subcategories whose name contains one are pruned (e.g. Moldings,Glue Down) so moldings/glue-down lines never trigger the choice.', null],
            'ZENX_QUOTE_BARRIER_PRODUCT_IDS' => ['Products That Count as a Barrier (IDs)', '', 'Comma list of product IDs that already satisfy the choice when on a quote (every barrier you sell). The configured Add product always counts.', null],
            'ZENX_QUOTE_BARRIER_HIGH_MOISTURE_STATES' => ['High-Moisture Install States', '', 'Comma list of state codes (your states) where the wording recommends the barrier more strongly. Wording only — the choice itself keys on concrete subfloor in every state.', null],
            'ZENX_QUOTE_BARRIER_REQUIRE_CHOICE' => ['Require Barrier Choice Before Accept', 'true', 'Block accept/pay and convert-to-order until the customer adds the barrier, says they already have one, opts out with an acknowledgment, or records a wood/other subfloor.', $bool],
        ];
        // Upgrade: widen the placement choices on existing installs
        // without touching the shop's chosen value.
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("UPDATE " . $p . "configuration SET set_function = \"zen_cfg_select_option(['beside', 'questions', 'above_cart', 'below_cart', 'below_price', 'replace', 'custom'], \", configuration_description = 'beside = under the product-help/Questions line if the template provides the #zenxProductHelp anchor, otherwise next to Add to Cart; questions = under that line only (falls back beside Add to Cart); above_cart / below_cart = before/after the Add to Cart area; below_price = under the price; replace = hide Add to Cart; custom = inside the element matching Button Custom Selector (falls back beside Add to Cart if absent).' WHERE configuration_key = 'ZENX_QUOTE_BUTTON_PLACEMENT'");
        // v1.2.8: the reminder schedule is now a list. A legacy
        // single number (e.g. 3) gains the day-before reminder
        // (3,1); 0 (off) and 1 stay as they are.
        $legacy = $db->Execute("SELECT configuration_value FROM " . $p
            . "configuration WHERE configuration_key = 'ZENX_QUOTE_REMINDER_DAYS' LIMIT 1");
        if (!$legacy->EOF) {
            $value = trim((string)$legacy->fields['configuration_value']);
            if (preg_match('/^\\d+$/', $value) && (int)$value > 1) {
                $db->Execute("UPDATE " . $p . "configuration SET configuration_value = '"
                    . (int)$value . ",1' WHERE configuration_key = 'ZENX_QUOTE_REMINDER_DAYS'");
            }
            $db->Execute("UPDATE " . $p . "configuration SET configuration_title = 'Expiry Reminder Schedule (days before)',"
                . " configuration_description = 'Comma list of days before expiry to email the customer a friendly reminder, e.g. 3,1 = three days before and the day before. Each threshold sends once per quote; resending/revising re-arms the schedule. Blank or 0 = no threshold reminders.'"
                . " WHERE configuration_key = 'ZENX_QUOTE_REMINDER_DAYS'");
        }
        // v1.2.15: rating-default-state is now the shop tax/home
        // state (destination state comes from the customer ZIP).
        $db->Execute("UPDATE " . $p . "configuration SET"
            . " configuration_title = 'Shop Tax / Home State',"
            . " configuration_description = 'Your shop state for the per-quote Tax choice: Auto charges tax only when the destination is in this state and exempts out-of-state destinations. The destination state itself comes from the customer ZIP/address picker, never from this setting. Blank = Auto cannot decide tax.'"
            . " WHERE configuration_key = 'ZENX_QUOTE_RATING_DEFAULT_STATE'");
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxQuotes')) {
                zen_register_admin_page('zenxQuotes', 'BOX_ZENX_QUOTES', 'FILENAME_ZENX_QUOTES', '', 'customers', 'Y', 30);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxQuotes','BOX_ZENX_QUOTES','FILENAME_ZENX_QUOTES','','customers','Y',30)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxQuotes')");
    }

    /** Enable the quote order-total adjustment module (session-guarded). */
    private function installOrderTotalModule(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $keys = [
            'MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS' => ['Enable Quote Adjustment', 'true', 'Adjusts checkout total to the accepted quote amount due. Inert without an accepted quote in the session.', "zen_cfg_select_option(['true', 'false'], "],
            'MODULE_ORDER_TOTAL_ZENX_QUOTE_SORT_ORDER' => ['Sort Order', '850', 'Sort order of display.', null],
        ];
        foreach ($keys as $key => [$title, $default, $description, $setFunction]) {
            $r = $db->Execute("SELECT configuration_id FROM " . $configTable . " WHERE configuration_key = '" . $key . "' LIMIT 1");
            if ($r->EOF) {
                $db->Execute("INSERT INTO " . $configTable
                    . " (configuration_title, configuration_key, configuration_value, configuration_description,"
                    . " configuration_group_id, sort_order, date_added, set_function) VALUES ('"
                    . zen_db_input($title) . "','" . $key . "','" . zen_db_input($default) . "','"
                    . zen_db_input($description) . "',6,850,NOW(),"
                    . ($setFunction ? "'" . zen_db_input($setFunction) . "'" : 'NULL') . ")");
            }
        }
        $r = $db->Execute("SELECT configuration_value FROM " . $configTable
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED' LIMIT 1");
        if (!$r->EOF) {
            $installed = array_filter(array_map('trim', explode(';', (string)$r->fields['configuration_value'])));
            $without = array_values(array_diff($installed, ['ot_zenx_quote.php']));
            $at = array_search('ot_total.php', $without, true);
            array_splice($without, $at === false ? count($without) : $at, 0, ['ot_zenx_quote.php']);
            if ($without !== array_values($installed)) {
                $installed = $without;
                $db->Execute("UPDATE " . $configTable . " SET configuration_value = '"
                    . zen_db_input(implode(';', $installed)) . "', last_modified = NOW()"
                    . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
            }
        }
    }
    private function removeOrderTotalModule(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $r = $db->Execute("SELECT configuration_value FROM " . $configTable
            . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED' LIMIT 1");
        if (!$r->EOF) {
            $installed = array_filter(array_map('trim', explode(';', (string)$r->fields['configuration_value'])));
            $installed = array_values(array_diff($installed, ['ot_zenx_quote.php']));
            $db->Execute("UPDATE " . $configTable . " SET configuration_value = '"
                . zen_db_input(implode(';', $installed)) . "', last_modified = NOW()"
                . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_INSTALLED'");
        }
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'MODULE_ORDER_TOTAL_ZENX_QUOTE_%'");
    }


    /** Enable the session-guarded quote shipping module. */
    private function installShippingModule(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $keys = [
            'MODULE_SHIPPING_ZENXQUOTE_STATUS' => ['Enable zenX Quote Shipping', 'True', 'Session-guarded shipping for accepted quotes: Store Pickup at $0, or delivery at the quoted shipping amount. Inert without an accepted quote in the session.', "zen_cfg_select_option(array('True', 'False'), "],
            'MODULE_SHIPPING_ZENXQUOTE_SORT_ORDER' => ['Sort Order', '0', 'Sort order of display.', null],
        ];
        foreach ($keys as $key => [$title, $default, $description, $setFunction]) {
            $r = $db->Execute("SELECT configuration_id FROM " . $configTable . " WHERE configuration_key = '" . $key . "' LIMIT 1");
            if ($r->EOF) {
                $db->Execute("INSERT INTO " . $configTable
                    . " (configuration_title, configuration_key, configuration_value, configuration_description,"
                    . " configuration_group_id, sort_order, date_added, set_function) VALUES ('"
                    . zen_db_input($title) . "','" . $key . "','" . zen_db_input($default) . "','"
                    . zen_db_input($description) . "',6,0,NOW(),"
                    . ($setFunction ? "'" . zen_db_input($setFunction) . "'" : 'NULL') . ")");
            }
        }
        $r = $db->Execute("SELECT configuration_value FROM " . $configTable
            . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1");
        if (!$r->EOF) {
            $installed = array_filter(array_map('trim', explode(';', (string)$r->fields['configuration_value'])));
            if (!in_array('zenxquote.php', $installed, true)) {
                $installed[] = 'zenxquote.php';
                $db->Execute("UPDATE " . $configTable . " SET configuration_value = '"
                    . zen_db_input(implode(';', $installed)) . "', last_modified = NOW()"
                    . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'");
            }
        }
    }
    private function removeShippingModule(): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $r = $db->Execute("SELECT configuration_value FROM " . $configTable
            . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED' LIMIT 1");
        if (!$r->EOF) {
            $installed = array_filter(array_map('trim', explode(';', (string)$r->fields['configuration_value'])));
            $installed = array_values(array_diff($installed, ['zenxquote.php']));
            $db->Execute("UPDATE " . $configTable . " SET configuration_value = '"
                . zen_db_input(implode(';', $installed)) . "', last_modified = NOW()"
                . " WHERE configuration_key = 'MODULE_SHIPPING_INSTALLED'");
        }
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'MODULE_SHIPPING_ZENXQUOTE_%'");
    }

    /** Is a bundled module still installed (status key or list)? */
    private function moduleStillInstalled(string $statusKey,
        string $listKey, string $file): bool
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $r = $db->Execute("SELECT configuration_id FROM " . $configTable
            . " WHERE configuration_key = '" . $statusKey . "' LIMIT 1");
        if (!$r->EOF) return true;
        $r = $db->Execute("SELECT configuration_value FROM " . $configTable
            . " WHERE configuration_key = '" . $listKey . "' LIMIT 1");
        return !$r->EOF && in_array($file, array_map('trim',
            explode(';', (string)$r->fields['configuration_value'])), true);
    }

    /**
     * Install the bundled order-total/shipping modules, respecting
     * an owner who removed one: after the first install/upgrade
     * that seeds them (marker setting), an upgrade only puts back
     * a module that is still installed.
     */
    private function installBundledModules(bool $isUpgrade): void
    {
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? DB_PREFIX : '') . 'configuration';
        $seeded = false;
        if ($isUpgrade) {
            $r = $db->Execute("SELECT configuration_id FROM " . $configTable
                . " WHERE configuration_key = 'ZENX_QUOTE_MODULES_SEEDED'"
                . " LIMIT 1");
            $seeded = !$r->EOF;
        }
        if (!$seeded || $this->moduleStillInstalled(
            'MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS',
            'MODULE_ORDER_TOTAL_INSTALLED', 'ot_zenx_quote.php')) {
            $this->installOrderTotalModule();
        }
        if (!$seeded || $this->moduleStillInstalled(
            'MODULE_SHIPPING_ZENXQUOTE_STATUS',
            'MODULE_SHIPPING_INSTALLED', 'zenxquote.php')) {
            $this->installShippingModule();
        }
        if (!$seeded) {
            $groupId = $this->zenxAddConfigurationGroup([
                'configuration_group_title' => 'zenX Quote-to-Order',
                'configuration_group_description' => 'Request-a-quote, quote inbox, pay link and conversion settings',
                'visible' => 1,
            ]);
            $this->zenxAddConfigurationKey('ZENX_QUOTE_MODULES_SEEDED', [
                'configuration_title' => 'Bundled Modules Seeded (internal)',
                'configuration_value' => 'true',
                'configuration_description' => 'Internal: the bundled quote order-total and shipping modules have been seeded once, so upgrades respect an owner removing one. Do not edit.',
                'configuration_group_id' => $groupId,
                'sort_order' => 999,
            ]);
        }
    }

    protected function executeInstall()
    {
        $this->createTables();
        $this->seedFormDefinition(false);
        $this->installSettings();
        $this->registerAdminPage();
        $this->installBundledModules(false);
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->seedFormDefinition(true);
        // Stores that already ran an earlier version keep the payment modules
        // that used to be built in.
        $this->zenxSeedPaymentModules();
        $this->installSettings();
        $this->registerAdminPage();
        $this->installBundledModules(true);
        // Replace the photo folder rule that made Apache refuse photos.
        $guard = (defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG : '') . 'images/zenx_quote_photos/.htaccess';
        if (is_file($guard) && is_writable($guard)) {
            $rules = (string)file_get_contents($guard);
            if (strpos($rules, 'php_admin_flag') !== false) {
                file_put_contents($guard, preg_replace('/^php_admin_flag.*\R/m', '', $rules));
            }
        }
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxQuotes']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxQuotes'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxQuotes'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_QUOTE_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Quote-to-Order'");
        $this->removeOrderTotalModule();
        $this->removeShippingModule();
        // Quote tables retained intentionally; see README purge SQL.
        parent::executeUninstall();
    }
}
