<?php
/**
 * zenX Quote-to-Order: load the quote observer on the PayPal
 * Website Payments Standard IPN page (ipn_main_handler.php).
 *
 * That page creates the order itself, outside checkout. On Zen
 * Cart versions before 2.2.3 it does not load plugin observers,
 * so without this file a quote paid that way is never linked to
 * its order and the customer is asked to accept (and pay) again.
 * On 2.2.3 core loads plugin observers there too; the class
 * check below keeps the observer from loading twice.
 *
 * The class entry carries a classPath: without one, Zen Cart
 * 2.0.1/2.0.2 silently skip the file and the instantiate entry
 * would then fatal the PayPal page.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
if (!class_exists('zcObserverZenxQuote', false)) {
    if (!defined('ZENX_QUOTE_PAYPAL_IPN')) {
        define('ZENX_QUOTE_PAYPAL_IPN', true);
    }
    $autoLoadConfig[200][] = [
        'autoType' => 'class',
        'loadFile' => 'observers/auto.zenx_quote.php',
        'classPath' => DIR_WS_CLASSES . 'observers/',
    ];
    $autoLoadConfig[200][] = [
        'autoType' => 'classInstantiate',
        'className' => 'zcObserverZenxQuote',
        'objectName' => 'zcObserverZenxQuote',
    ];
}
