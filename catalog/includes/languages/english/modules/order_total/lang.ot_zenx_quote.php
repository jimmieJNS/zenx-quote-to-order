<?php
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
$define = [
    'MODULE_ORDER_TOTAL_ZENX_QUOTE_TITLE' => 'Quote Adjustment',
    'MODULE_ORDER_TOTAL_ZENX_QUOTE_DESCRIPTION' => 'Adjusts the checkout total to the accepted quote amount due (deposit or full). Only active when an accepted quote is in the session.',
];
return $define;
