<?php
/**
 * Quote Adjustment order-total module.
 * Inert unless an accepted quote is in the session; then it adjusts
 * the checkout total so the customer pays exactly the quoted amount
 * due (deposit or full), absorbing catalog price / shipping / tax
 * drift since the quote was sent. No card data is handled here.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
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
            ? MODULE_ORDER_TOTAL_ZENX_QUOTE_TITLE : 'Quote Adjustment';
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
        if (!class_exists('ZenxQuoteManager')) require_once __DIR__ . '/../../classes/ZenxQuoteManager.php';
        if (ZenxQuoteManager::checkoutProblem() !== '') return;
        $due = round((float)($_SESSION['zenx_quote_checkout']['due_now'] ?? 0), 2);
        // Service fee exactly once: the checkout payment-module fee
        // module (sort order before this one) already added its fee
        // line on the cart subtotal+shipping; this adjustment then
        // settles the total to due-now + the quoted fee when the
        // payment method selected at checkout carries a fee, and to
        // plain due-now when it does not (absorbing any fee line).
        $feeDue = round((float)($_SESSION['zenx_quote_checkout']['fee_due'] ?? 0), 2);
        $feeCharged = false;
        if ($feeDue > 0 && !empty($_SESSION['payment'])) {
            if (defined('MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_PAYMENT_MODULES')
                && (!defined('MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE_ALLOW')
                    || MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_FEE_ALLOW === 'true')) {
                $feeModules = array_filter(array_map('trim',
                    explode(',', (string)MODULE_ORDER_TOTAL_PAYMENTMODULEFEE_PAYMENT_MODULES)));
                $feeCharged = in_array((string)$_SESSION['payment'], $feeModules, true);
            } else {
                $feeCharged = !empty($_SESSION['zenx_quote_checkout']['fee_applies']);
            }
        }
        $_SESSION['zenx_quote_checkout']['fee_charged'] = $feeCharged;
        if ($feeCharged) $due = round($due + $feeDue, 2);
        $number = (string)($_SESSION['zenx_quote_checkout']['quote_number'] ?? '');
        $current = round((float)$order->info['total'], 2);
        $adjustment = round($due - $current, 2);
        if (abs($adjustment) < 0.005) return;
        $order->info['total'] = $due;
        $title = 'Quote ' . $number . ' adjustment:';
        $text = ($adjustment < 0 ? '-' : '')
            . html_entity_decode((string)$currencies->format(abs($adjustment)),
                ENT_QUOTES, 'UTF-8');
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
            . " ('Enable Quote Adjustment','MODULE_ORDER_TOTAL_ZENX_QUOTE_STATUS','true',"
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
