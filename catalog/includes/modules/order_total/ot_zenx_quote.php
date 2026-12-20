<?php
/**
 * zenX Quote Adjustment order-total module.
 * Inert unless an accepted quote is in the session; then it adjusts
 * the checkout total so the customer pays exactly the quoted amount
 * due (deposit or full), absorbing catalog price / shipping / tax
 * drift since the quote was sent. No card data is handled here.
 */
class ot_zenx_quote
{
    public $title;
    public $output = [];
    public $code = 'ot_zenx_quote';
    public $description;
    public $enabled = false;
    public $sort_order;
    public $_check;

    public function __construct()
    {
        $this->title = defined('MODULE_ORDER_TOTAL_ZENX_QUOTE_TITLE')
            ? MODULE_ORDER_TOTAL_ZENX_QUOTE_TITLE : 'zenX Quote Adjustment';
        $this->description = defined('MODULE_ORDER_TOTAL_ZENX_QUOTE_DESCRIPTION')
            ? MODULE_ORDER_TOTAL_ZENX_QUOTE_DESCRIPTION : '';
        $this->sort_order = defined('MODULE_ORDER_TOTAL_ZENX_QUOTE_SORT_ORDER')
            ? (int)MODULE_ORDER_TOTAL_ZENX_QUOTE_SORT_ORDER : 850;
        $this->enabled = defined('MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS')
            && MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS === 'true'
            && !empty($_SESSION['zenx_quote_checkout']['quote_id']);
    }

    public function process()
    {
        global $order, $currencies;
        if (!$this->enabled || empty($_SESSION['zenx_quote_checkout'])) return;
        $due = round((float)($_SESSION['zenx_quote_checkout']['due_now'] ?? 0), 2);
        $number = (string)($_SESSION['zenx_quote_checkout']['quote_number'] ?? '');
        $current = round((float)$order->info['total'], 2);
        $adjustment = round($due - $current, 2);
        if (abs($adjustment) < 0.005) return;
        $order->info['total'] = $due;
        $title = 'Quote ' . $number . ' adjustment:';
        $text = ($adjustment < 0 ? '-' : '') . $currencies->format(abs($adjustment));
        $this->output[] = [
            'title' => $title,
            'text' => $text,
            'value' => $adjustment,
        ];
    }

    public function check()
    {
        global $db;
        if (!isset($this->_check)) {
            $r = $db->Execute("SELECT configuration_value FROM " . TABLE_CONFIGURATION
                . " WHERE configuration_key = 'MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS' LIMIT 1");
            $this->_check = $r->EOF ? 0 : 1;
        }
        return $this->_check;
    }

    public function keys()
    {
        return ['MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS', 'MODULE_ORDER_TOTAL_ZENX_QUOTE_SORT_ORDER'];
    }

    public function install()
    {
        global $db;
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
            . " (configuration_title, configuration_key, configuration_value, configuration_description,"
            . " configuration_group_id, sort_order, date_added, set_function) VALUES"
            . " ('Enable zenX Quote Adjustment','MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS','true',"
            . " 'Adjusts checkout total to the accepted quote amount due. Inert without an accepted quote in the session.',"
            . " 6,1,NOW(),'zen_cfg_select_option([\'true\', \'false\'], ')");
        $db->Execute("INSERT INTO " . TABLE_CONFIGURATION
            . " (configuration_title, configuration_key, configuration_value, configuration_description,"
            . " configuration_group_id, sort_order, date_added) VALUES"
            . " ('Sort Order','MODULE_ORDER_TOTAL_ZENX_QUOTE_SORT_ORDER','850','Sort order of display.',6,2,NOW())");
    }

    public function remove()
    {
        global $db;
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key IN ('MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS',"
            . " 'MODULE_ORDER_TOTAL_ZENX_QUOTE_SORT_ORDER')");
    }
}
