<?php
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Quote-to-Order & Pay Link installer (v1.0.0).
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
            fulfillment varchar(16) NOT NULL DEFAULT 'either',
            needed_by date DEFAULT NULL,
            customer_notes text,
            customer_message text,
            admin_notes text,
            subtotal decimal(12,2) NOT NULL DEFAULT 0.00,
            shipping_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            tax_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            discount_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            total decimal(12,2) NOT NULL DEFAULT 0.00,
            deposit_percent decimal(6,2) NOT NULL DEFAULT 0.00,
            due_now decimal(12,2) NOT NULL DEFAULT 0.00,
            expiry_date date DEFAULT NULL,
            reminder_sent tinyint(1) NOT NULL DEFAULT 0,
            orders_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            last_modified datetime DEFAULT NULL,
            sent_date datetime DEFAULT NULL,
            viewed_date datetime DEFAULT NULL,
            accepted_date datetime DEFAULT NULL,
            converted_date datetime DEFAULT NULL,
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
            'area_sqft' => "decimal(12,2) NOT NULL DEFAULT 0.00",
            'coverage_sqft' => "decimal(10,2) NOT NULL DEFAULT 0.00",
            'waste_percent' => "decimal(6,2) NOT NULL DEFAULT 0.00",
            'unit_basis' => "varchar(16) NOT NULL DEFAULT 'each'",
        ];
        foreach ($add as $col => $def) {
            if (!in_array($col, $cols, true)) {
                $db->Execute("ALTER TABLE " . $p . "zenx_quote_items ADD COLUMN " . $col . " " . $def);
            }
        }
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
    }

    private function installSettings(): void
    {
        $groupId = $this->addConfigurationGroup([
            'configuration_group_title' => 'zenX Quote-to-Order',
            'configuration_group_description' => 'Request-a-quote, quote inbox, pay link and conversion settings',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_QUOTE_ENABLED' => ['Quotes Enabled', 'true', 'Allow customers to request quotes online.', $bool],
            'ZENX_QUOTE_BUTTON_MODE' => ['Request a Quote Button', 'product_cart', 'Where the button shows: product pages and cart, product only, cart only, or off.', "zen_cfg_select_option(['product_cart', 'product', 'cart', 'off'], "],
            'ZENX_QUOTE_BUTTON_PLACEMENT' => ['Product Button Placement', 'beside', 'beside = next to Add to Cart; replace = hide Add to Cart and show only Request a Quote.', "zen_cfg_select_option(['beside', 'replace'], "],
            'ZENX_QUOTE_BUTTON_SCOPE' => ['Product Button Scope', 'all', 'all products, or only Call for Price products.', "zen_cfg_select_option(['all', 'call_for_price'], "],
            'ZENX_QUOTE_BUTTON_CATEGORIES' => ['Button Category IDs', '', 'Optional comma list of master category IDs; blank = all categories.', null],
            'ZENX_QUOTE_ALLOW_GUEST' => ['Allow Guest Requests', 'true', 'Let guests request a quote with name + email (no account needed).', $bool],
            'ZENX_QUOTE_REQUIRE_PHONE' => ['Require Phone Number', 'false', 'Require a phone number on quote requests.', $bool],
            'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS' => ['Default Quote Validity (days)', '14', 'Days a sent quote stays valid. 0 = no expiry.', null],
            'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT' => ['Default Deposit %', '0', 'Deposit due on acceptance, as a percent of the total. 0 or 100 = full amount due.', null],
            'ZENX_QUOTE_REMINDER_DAYS' => ['Expiry Reminder (days before)', '3', 'Email a reminder this many days before a sent quote expires. 0 = off.', null],
            'ZENX_QUOTE_TERMS' => ['Quote Terms', '', 'Terms shown on the quote page, PDF and quote email (optional).', null],
            'ZENX_QUOTE_EMAIL_CUSTOMER' => ['Email Customer on Updates', 'true', 'Email the customer when a quote is received, sent, reminded and converted.', $bool],
            'ZENX_QUOTE_EMAIL_ADMIN' => ['Email Admin on Quote Activity', 'true', 'Email the store on new requests, acceptances, declines and questions.', $bool],
            'ZENX_QUOTE_ADMIN_EMAIL' => ['Admin Notification Email', '', 'Where quote notices go. Blank = store owner email.', null],
            'ZENX_QUOTE_AREA_ENABLED' => ['Area (Square Foot) Quoting', 'true', 'For products under the area categories below, ask square feet to cover instead of qty and convert to whole cartons using coverage.', $bool],
            'ZENX_QUOTE_AREA_CATEGORIES' => ['Area Category IDs', '', 'Comma list of category IDs (e.g. your Flooring category). Products under these with carton coverage, or a flooring calculator mode, are quoted by square feet. Blank = off.', null],
            'ZENX_QUOTE_AREA_WASTE_PERCENT' => ['Area Waste %', '5', 'Default waste/overage added to the square feet before converting to cartons. Customers can adjust it on the request.', null],
            'ZENX_QUOTE_AREA_PRICE_BASIS' => ['Area Catalog Price Basis', 'per_sqft', 'per_sqft = catalog price is per square foot (carton price = price x coverage); per_carton = catalog price is already per carton.', "zen_cfg_select_option(['per_sqft', 'per_carton'], "],
        ];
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
            $this->addConfigurationKey($key, $properties);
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
            'MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS' => ['Enable zenX Quote Adjustment', 'true', 'Adjusts checkout total to the accepted quote amount due. Inert without an accepted quote in the session.', "zen_cfg_select_option(['true', 'false'], "],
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
            if (!in_array('ot_zenx_quote.php', $installed, true)) {
                $installed[] = 'ot_zenx_quote.php';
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

    protected function executeInstall()
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        $this->installOrderTotalModule();
        $this->installShippingModule();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        $this->installOrderTotalModule();
        $this->installShippingModule();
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
