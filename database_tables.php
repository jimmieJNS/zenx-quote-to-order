<?php
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (!defined('FILENAME_ZENX_QUOTES')) define('FILENAME_ZENX_QUOTES', 'zenx_quotes');
if (!defined('FILENAME_ZENX_QUOTE')) define('FILENAME_ZENX_QUOTE', 'zenx_quote');
if (!defined('TABLE_ZENX_QUOTE_QUOTES')) define('TABLE_ZENX_QUOTE_QUOTES', DB_PREFIX . 'zenx_quote_quotes');
if (!defined('TABLE_ZENX_QUOTE_ITEMS')) define('TABLE_ZENX_QUOTE_ITEMS', DB_PREFIX . 'zenx_quote_items');
if (!defined('TABLE_ZENX_QUOTE_HISTORY')) define('TABLE_ZENX_QUOTE_HISTORY', DB_PREFIX . 'zenx_quote_history');
if (!defined('TABLE_ZENX_QUOTE_VERSIONS')) define('TABLE_ZENX_QUOTE_VERSIONS', DB_PREFIX . 'zenx_quote_versions');
if (!defined('TABLE_ZENX_QUOTE_FORM')) define('TABLE_ZENX_QUOTE_FORM', DB_PREFIX . 'zenx_quote_form');
if (!defined('TABLE_ZENX_QUOTE_REMINDERS')) define('TABLE_ZENX_QUOTE_REMINDERS', DB_PREFIX . 'zenx_quote_reminders');
