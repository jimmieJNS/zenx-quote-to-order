<?php
/**
 * zenX Quote-to-Order — storefront page controller.
 * Views: home (request form + my quotes), view/print/PDF by token.
 * Actions: request, accept, decline, question.
 */
require_once dirname(__DIR__, 3) . '/classes/ZenxQuoteManager.php';

// Product-search autocomplete for quote item rows (JSON, active
// products only; name/model/manufacturer + area context).
// Parameter is zenx_action, not action: Zen Cart's cart handler
// treats any GET action as a cart action and redirects cookieless
// requests to cookie_usage before this page loads.
if (($_GET['zenx_action'] ?? '') === 'product_search') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $products = ZenxQuoteManager::enabled()
        ? ZenxQuoteManager::searchProducts((string)($_GET['term'] ?? ''), 10) : [];
    echo json_encode(['products' => $products]);
    exit;
}

$zenxQuoteError = '';
$zenxQuoteNotice = '';
$zenxQuoteView = 'home';
$zenxQuote = null;
$zenxQuoteItems = [];
$zenxQuoteHistory = [];
$zenxQuoteMine = [];
$zenxQuotePrefill = [];
$zenxQuotePrint = !empty($_GET['print']);
$customerId = isset($_SESSION['customer_id']) ? (int)$_SESSION['customer_id'] : 0;
// Pre-fill contact details for a logged-in customer from their account
// (name, email, phone, company). Session values are only a fallback;
// the account record is authoritative and has phone/company.
$zenxQuoteContact = [
    'name' => trim((string)($_SESSION['customer_first_name'] ?? '') . ' ' . (string)($_SESSION['customer_last_name'] ?? '')),
    'email' => (string)($_SESSION['customer_email_address'] ?? ''),
    'phone' => '',
    'company' => '',
];
if ($customerId > 0) {
    foreach (ZenxQuoteManager::customerPrefill($customerId) as $key => $value) {
        if ($value !== '') $zenxQuoteContact[$key] = $value;
    }
}
// On a failed submit, keep exactly what the customer typed.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request') {
    foreach (['name' => 'customer_name', 'email' => 'customer_email',
              'phone' => 'customer_phone', 'company' => 'customer_company'] as $key => $field) {
        if (isset($_POST[$field])) $zenxQuoteContact[$key] = (string)$_POST[$field];
    }
}

ZenxQuoteManager::expireSweep();

// Prefill lines from a product or the cart.
if (!empty($_GET['products_id'])) {
    $p = ZenxQuoteManager::productRow((int)$_GET['products_id']);
    if ($p) {
        $info = ZenxQuoteManager::areaInfo($p);
        $area = max(0.0, (float)($_GET['area_sqft'] ?? 0));
        $waste = isset($_GET['waste_percent']) && $_GET['waste_percent'] !== ''
            ? max(0.0, min(50.0, (float)$_GET['waste_percent'])) : ZenxQuoteManager::areaWastePercent();
        $zenxQuotePrefill[] = ['products_id' => (int)$p['products_id'], 'name' => (string)$p['products_name'],
            'model' => (string)$p['products_model'], 'qty' => 1, 'unit_price' => (float)$p['products_price'],
            'is_area' => $info['is_area'], 'area_sqft' => $area, 'coverage_sqft' => (float)$info['coverage'],
            'waste_percent' => $waste, 'area_mode' => (int)$info['mode']];
    }
} elseif (!empty($_GET['from_cart']) && isset($_SESSION['cart']) && is_object($_SESSION['cart'])) {
    foreach ($_SESSION['cart']->get_products() as $cp) {
        $prod = ZenxQuoteManager::productRow((int)$cp['id']);
        $info = $prod ? ZenxQuoteManager::areaInfo($prod) : ['is_area' => false, 'coverage' => 0, 'mode' => 0];
        // Cart quantity for area flooring is already square feet
        // (waste included when it was added), so carry it as the area
        // with 0% extra waste to avoid double-counting.
        $zenxQuotePrefill[] = [
            'products_id' => (int)$cp['id'],
            'name' => (string)($cp['name'] ?? ''),
            'model' => (string)($cp['model'] ?? ''),
            'qty' => (float)($cp['quantity'] ?? 1),
            'unit_price' => (float)($cp['final_price'] ?? $cp['price'] ?? 0),
            'attributes' => !empty($cp['attributes']) ? json_encode($cp['attributes']) : '',
            'is_area' => $info['is_area'],
            'area_sqft' => $info['is_area'] ? (float)($cp['quantity'] ?? 0) : 0,
            'coverage_sqft' => (float)$info['coverage'],
            'waste_percent' => 0,
            'area_mode' => (int)$info['mode'],
        ];
    }
    if ($zenxQuotePrefill === []) $zenxQuoteError = 'Your cart is empty — add items first, or describe what you need below.';
}

// Submit a quote request.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request') {
    if ($customerId <= 0 && ZenxQuoteManager::cfg('ALLOW_GUEST', 'true') !== 'true') {
        $zenxQuoteError = 'Please log in or create an account to request a quote.';
    } else {
        $lines = [];
        $names = is_array($_POST['line_name'] ?? null) ? $_POST['line_name'] : [];
        foreach ($names as $i => $lineName) {
            $lines[] = [
                'products_id' => (int)($_POST['line_products_id'][$i] ?? 0),
                'name' => (string)$lineName,
                'model' => (string)($_POST['line_model'][$i] ?? ''),
                'qty' => (float)($_POST['line_qty'][$i] ?? 0),
                'area_sqft' => (float)($_POST['line_area'][$i] ?? 0),
                'waste_percent' => ($_POST['line_waste'][$i] ?? ''),
                'attributes' => (string)($_POST['line_attributes'][$i] ?? ''),
                'note' => (string)($_POST['line_note'][$i] ?? ''),
            ];
        }
        [$quote, $err] = ZenxQuoteManager::createRequest([
            'name' => (string)($_POST['customer_name'] ?? ''),
            'email' => (string)($_POST['customer_email'] ?? ''),
            'phone' => (string)($_POST['customer_phone'] ?? ''),
            'company' => (string)($_POST['customer_company'] ?? ''),
            'needed_by' => (string)($_POST['needed_by'] ?? ''),
            'fulfillment' => (string)($_POST['fulfillment'] ?? 'either'),
            'notes' => (string)($_POST['notes'] ?? ''),
            'customers_id' => $customerId,
        ], $lines);
        if ($quote) {
            zen_redirect(ZenxQuoteManager::viewUrl($quote, '&requested=1'));
        }
        $zenxQuoteError = $err;
        foreach ($lines as &$ln) {
            if ((int)$ln['products_id'] > 0) {
                $prod = ZenxQuoteManager::productRow((int)$ln['products_id']);
                $info = $prod ? ZenxQuoteManager::areaInfo($prod) : ['is_area' => false, 'coverage' => 0, 'mode' => 0];
                $ln['is_area'] = $info['is_area'];
                $ln['coverage_sqft'] = (float)$info['coverage'];
                $ln['area_mode'] = (int)$info['mode'];
            }
        }
        unset($ln);
        $zenxQuotePrefill = $lines;
    }
}

// View / act on a quote by number + token.
if (!empty($_GET['quote'])) {
    $zenxQuote = ZenxQuoteManager::getByNumberToken((string)$_GET['quote'], (string)($_GET['token'] ?? ''));
    if ($zenxQuote) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'accept') {
                [$mode, $err] = ZenxQuoteManager::acceptQuote($zenxQuote);
                if ($err !== '') {
                    $zenxQuoteError = $err;
                } elseif ($mode === 'checkout') {
                    // Use One Page Checkout when it is installed and enabled
                    // (its filename constant only exists when the plugin is
                    // loaded); otherwise the standard multi-step checkout.
                    $zenxQuoteCheckoutPage = 'checkout_shipping';
                    if (defined('FILENAME_ZENX_CHECKOUT')
                        && defined('ZENX_OPC_ENABLED')
                        && in_array(strtolower((string)ZENX_OPC_ENABLED), ['true', '1', 'yes'], true)) {
                        $zenxQuoteCheckoutPage = FILENAME_ZENX_CHECKOUT;
                    }
                    zen_redirect(zen_href_link($zenxQuoteCheckoutPage, '', 'SSL'));
                } else {
                    zen_redirect(ZenxQuoteManager::viewUrl(ZenxQuoteManager::getQuote((int)$zenxQuote['quote_id']), '&converted=1'));
                }
            } elseif ($action === 'decline') {
                if (in_array($zenxQuote['status'], ['sent', 'viewed', 'new', 'draft'], true)) {
                    $reason = substr(trim((string)($_POST['decline_reason'] ?? '')), 0, 1000);
                    ZenxQuoteManager::setStatus((int)$zenxQuote['quote_id'], 'declined',
                        'Customer declined the quote.' . ($reason !== '' ? ' Reason: ' . $reason : ''), 0, false);
                    ZenxQuoteManager::emailAdmin(ZenxQuoteManager::getQuote((int)$zenxQuote['quote_id']), 'declined', $reason);
                    zen_redirect(ZenxQuoteManager::viewUrl($zenxQuote, '&declined=1'));
                }
                $zenxQuoteError = 'This quote can no longer be declined online. Please contact us.';
            } elseif ($action === 'question') {
                $question = substr(trim((string)($_POST['question'] ?? '')), 0, 4000);
                if ($question === '') {
                    $zenxQuoteError = 'Please type your question.';
                } else {
                    ZenxQuoteManager::addHistory((int)$zenxQuote['quote_id'], (string)$zenxQuote['status'],
                        'Customer question: ' . $question, 0);
                    ZenxQuoteManager::emailAdmin($zenxQuote, 'question', $question);
                    zen_redirect(ZenxQuoteManager::viewUrl($zenxQuote, '&asked=1'));
                }
            }
            $zenxQuote = ZenxQuoteManager::getQuote((int)$zenxQuote['quote_id']);
        }
        // First view of a sent quote marks it viewed.
        if ($zenxQuote['status'] === 'sent' && empty($_GET['print']) && empty($_GET['pdf'])) {
            $zenxQuote = ZenxQuoteManager::setStatus((int)$zenxQuote['quote_id'], 'viewed',
                'Customer viewed the quote.', 0, false);
        }
        if (!empty($_GET['pdf'])) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="quote-' . $zenxQuote['quote_number'] . '.pdf"');
            echo ZenxQuoteManager::pdf($zenxQuote);
            exit;
        }
        $zenxQuoteView = 'view';
        $zenxQuoteItems = ZenxQuoteManager::items((int)$zenxQuote['quote_id']);
        $zenxQuoteHistory = ZenxQuoteManager::history((int)$zenxQuote['quote_id']);
        if (!empty($_GET['requested'])) $zenxQuoteNotice = 'Thank you — your quote request was received. We will email you when it is priced.';
        if (!empty($_GET['declined'])) $zenxQuoteNotice = 'Quote declined. Thank you for letting us know.';
        if (!empty($_GET['asked'])) $zenxQuoteNotice = 'Your question was sent. We will reply by email.';
        if (!empty($_GET['converted'])) $zenxQuoteNotice = 'Your quote was converted to an order. See the order number below.';
        $breadcrumb->add('Quotes', zen_href_link('zenx_quote'));
        $breadcrumb->add((string)$zenxQuote['quote_number']);
    } else {
        $zenxQuoteError = 'That quote link is not valid. Please check the link from your email.';
    }
}

if ($zenxQuoteView === 'home') {
    $breadcrumb->add('Quotes');
    if ($customerId > 0) $zenxQuoteMine = ZenxQuoteManager::customerQuotes($customerId);
}
