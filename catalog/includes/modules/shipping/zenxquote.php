<?php
/**
 * zenX Quote shipping method.
 *
 * Session-guarded: enabled only while an accepted quote is checking
 * out. Pickup quotes Store Pickup at $0; delivery quotes the exact
 * shipping amount priced on the quote. The quote observer replaces
 * all other shipping quotes with this sole method, so no carrier or
 * contact-only method can appear for an accepted quote.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
class zenxquote extends base
{
    public $code = 'zenxquote';
    public $title;
    public $description;
    public $icon = '';
    public $enabled = false;
    public $sort_order;
    public $tax_class = 0;
    public $tax_basis = 'Shipping';
    public $quotes = [];
    protected $_check;

    public function __construct()
    {
        $this->title = defined('MODULE_SHIPPING_ZENXQUOTE_TEXT_TITLE')
            ? MODULE_SHIPPING_ZENXQUOTE_TEXT_TITLE : 'zenX Quote Shipping';
        $this->description = defined('MODULE_SHIPPING_ZENXQUOTE_TEXT_DESCRIPTION')
            ? MODULE_SHIPPING_ZENXQUOTE_TEXT_DESCRIPTION : '';
        $this->sort_order = defined('MODULE_SHIPPING_ZENXQUOTE_SORT_ORDER')
            ? MODULE_SHIPPING_ZENXQUOTE_SORT_ORDER : null;
        if ($this->sort_order === null) return;
        $this->enabled = defined('MODULE_SHIPPING_ZENXQUOTE_STATUS')
            && MODULE_SHIPPING_ZENXQUOTE_STATUS === 'True'
            && !empty($_SESSION['zenx_quote_checkout']['quote_id']);
    }

    public function update_status()
    {
        $this->enabled = $this->enabled
            && !empty($_SESSION['zenx_quote_checkout']['quote_id']);
    }

    public function quote($method = ''): array
    {
        if (!class_exists('ZenxQuoteManager')) {
            $manager = __DIR__ . '/../../classes/ZenxQuoteManager.php';
            if (is_file($manager)) require_once $manager;
        }
        $quote = class_exists('ZenxQuoteManager')
            ? ZenxQuoteManager::checkoutShippingQuote() : null;
        if ($quote === null) {
            $this->quotes = [];
            return $this->quotes;
        }
        if ($method !== '' && $method !== $quote['methods'][0]['id']) {
            $this->quotes = [];
            return $this->quotes;
        }
        $this->quotes = $quote;
        return $this->quotes;
    }

    public function check()
    {
        global $db;
        if (!isset($this->_check)) {
            $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = 'MODULE_SHIPPING_ZENXQUOTE_STATUS' LIMIT 1");
            $this->_check = $r->EOF ? 0 : 1;
        }
        return $this->_check;
    }

    public function install(): void
    {
        global $db;
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
            . " (configuration_title, configuration_key, configuration_value, configuration_description,"
            . " configuration_group_id, sort_order, set_function, date_added) VALUES"
            . " ('Enable zenX Quote Shipping','MODULE_SHIPPING_ZENXQUOTE_STATUS','True',"
            . " 'Session-guarded shipping for accepted quotes: Store Pickup at $0, or delivery at the quoted shipping amount. Inert without an accepted quote in the session.',"
            . " 6,0,'zen_cfg_select_option(array(\\'True\\', \\'False\\'), ',NOW())");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
            . " (configuration_title, configuration_key, configuration_value, configuration_description,"
            . " configuration_group_id, sort_order, date_added) VALUES"
            . " ('Sort Order','MODULE_SHIPPING_ZENXQUOTE_SORT_ORDER','0','Sort order of display.',6,0,NOW())");
    }

    public function remove(): void
    {
        global $db;
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key IN ('MODULE_SHIPPING_ZENXQUOTE_STATUS',"
            . " 'MODULE_SHIPPING_ZENXQUOTE_SORT_ORDER')");
    }

    public function keys(): array
    {
        return ['MODULE_SHIPPING_ZENXQUOTE_STATUS', 'MODULE_SHIPPING_ZENXQUOTE_SORT_ORDER'];
    }
}
