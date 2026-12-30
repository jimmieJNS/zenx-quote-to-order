<?php
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
$define = [
    'MODULE_SHIPPING_ZENXQUOTE_TEXT_TITLE' => 'zenX Quote Shipping',
    'MODULE_SHIPPING_ZENXQUOTE_TEXT_DESCRIPTION' => 'Session-guarded shipping for accepted quotes: Store Pickup at $0, or delivery at the exact shipping amount priced on the quote. Inert without an accepted quote in the session.',
];
return $define;
