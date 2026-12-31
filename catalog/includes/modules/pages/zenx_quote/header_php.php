<?php
/**
 * zenX Quote-to-Order — storefront page controller.
 * Views: home (request form + my quotes), view/print/PDF by token.
 * Actions: request, accept, decline, question.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
require_once dirname(__DIR__, 3) . '/classes/ZenxQuoteManager.php';

// Drop arrays where a single value is expected, and arrays nested
// inside the line / choice lists, so odd input cannot raise warnings.
foreach ([&$_GET, &$_POST] as &$zqInput) {
    foreach (['zenx_action', 'action', 'term', 'quote', 'token', 'products_id', 'print', 'pdf', 'area_sqft',
        'waste_percent', 'from_cart', 'barrier_notice', 'zenx_hp_field', 'zenx_form_token', 'customer_name',
        'customer_email', 'customer_phone', 'customer_company', 'needed_by', 'fulfillment', 'notes',
        'quote_source', 'delivery_street', 'delivery_city', 'delivery_state', 'delivery_zip', 'delivery_country', 'payment_method',
        'barrier_choice', 'barrier_subfloor', 'barrier_install_state', 'decline_reason', 'question', 'stairs',
        'stair_count', 'transitions', 'transition_other', 'transition_notes', 'product_addons_details',
        'room_length_ft', 'room_width_ft'] as $zqKey) {
        if (isset($zqInput[$zqKey]) && !is_scalar($zqInput[$zqKey])) unset($zqInput[$zqKey]);
    }
    foreach ($zqInput as $zqKey => $zqValue) {
        if (is_array($zqValue)) $zqInput[$zqKey] = array_filter($zqValue, 'is_scalar');
    }
}
unset($zqInput, $zqKey, $zqValue);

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


// Product-page popup questionnaire submit (JSON, multipart for the
// optional room photo). Spam protection: honeypot field, a session
// form token + minimum fill time, and a per-session rate limit — no
// captcha. Creates a normal quote request with the questionnaire
// answers stored on it; pricing is never promised to the customer.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['zenx_action'] ?? '') === 'questionnaire_submit') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $respond = static function (bool $ok, string $message, array $extra = []): void {
        echo json_encode(array_merge(['ok' => $ok, 'message' => $message], $extra));
        exit;
    };
    // Honeypot: real customers never see or fill this field. Answer
    // like a success so bots learn nothing, but create nothing.
    if (trim((string)($_POST['zenx_hp_field'] ?? '')) !== '') {
        $respond(true, 'Thank you — your quote request was received. We will email you when it is priced.');
    }
    $newToken = static function (): string {
        $token = bin2hex(random_bytes(16));
        $_SESSION['zenx_quote_popup_token'] = $token;
        return $token;
    };
    $fail = static function (string $message) use ($respond, $newToken): void {
        $respond(false, $message, ['token' => $newToken()]);
    };
    if (!ZenxQuoteManager::enabled()) $fail('Quote requests are not available online right now. Please contact us.');
    $customerId = isset($_SESSION['customer_id']) ? (int)$_SESSION['customer_id'] : 0;
    if ($customerId <= 0 && ZenxQuoteManager::cfg('ALLOW_GUEST', 'true') !== 'true') {
        $fail('Please log in or create an account to request a quote.');
    }
    $token = (string)($_POST['zenx_form_token'] ?? '');
    if ($token === '' || empty($_SESSION['zenx_quote_popup_token'])
        || !hash_equals((string)$_SESSION['zenx_quote_popup_token'], $token)) {
        $fail('Your session timed out. Please review your answers and send again.');
    }
    $minSeconds = max(0, min(60, (int)ZenxQuoteManager::cfg('QUESTIONNAIRE_MIN_SECONDS', '3')));
    $started = (int)($_SESSION['zenx_quote_popup_started'] ?? 0);
    if ($minSeconds > 0 && $started > 0 && time() - $started < $minSeconds) {
        $fail('Please take a moment to check your answers, then send again.');
    }
    $now = time();
    $recent = array_values(array_filter(
        is_array($_SESSION['zenx_quote_popup_submits'] ?? null) ? $_SESSION['zenx_quote_popup_submits'] : [],
        static fn($t) => $now - (int)$t < 3600
    ));
    if (count($recent) >= 5) {
        $fail('You have sent several quote requests already. Please call or email us and we will help right away.');
    }
    $product = ZenxQuoteManager::productRow((int)($_POST['products_id'] ?? 0));
    if (!$product || !ZenxQuoteManager::questionnaireForProduct($product)) {
        $fail('That product cannot be quoted this way. Please contact us and we will help.');
    }
    $name = substr(trim((string)($_POST['customer_name'] ?? '')), 0, 128);
    $email = substr(trim((string)($_POST['customer_email'] ?? '')), 0, 255);
    $phone = substr(trim((string)($_POST['customer_phone'] ?? '')), 0, 64);
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[<>"\s\\\\]/', $email)) {
        $fail('Please enter your name and a valid email address.');
    }
    if (ZenxQuoteManager::requireFullName() && !ZenxQuoteManager::isFullName($name)) {
        $fail('Please enter your full name (first and last name).');
    }
    if (ZenxQuoteManager::cfg('REQUIRE_PHONE', 'false') === 'true' && $phone === '') {
        $fail('Please enter a phone number so we can reach you about this quote.');
    }
    if ($phone !== '' && !preg_match('/^[0-9+().\-\s]{7,32}$/', $phone)) {
        $fail('Please check the phone number — it does not look complete.');
    }
    // Validate against the shop's form definition (Form builder):
    // required/type/option checks, conditional questions hidden =
    // not required and not stored, built-in room/stairs/transitions/
    // fulfillment/town-ZIP/photo handling identical to the fixed
    // questionnaire. Answers carry label snapshots (_answers).
    [$answers, $notes, $photoPath, $photoName, $area, $waste, $boxes,
        $quoteFulfillment, $formError] =
        ZenxQuoteManager::validateFormSubmission($_POST, $_FILES, $product);
    if ($formError !== '') {
        if ($photoPath !== '') ZenxQuoteManager::deleteQuestionnairePhoto($photoPath);
        $fail($formError);
    }
    $answers['source'] = 'popup';
    $info = ZenxQuoteManager::areaInfo($product);
    $line = [
        'products_id' => (int)$product['products_id'],
        'name' => (string)$product['products_name'],
        'model' => (string)$product['products_model'],
        'qty' => 1,
        'area_sqft' => $area,
        'waste_percent' => $waste,
        'note' => 'Popup questionnaire request — quantities are an estimate, pricing to be confirmed.',
    ];
    if (ZenxQuoteManager::formQuestionOfType(ZenxQuoteManager::formDefinition(), 'room_size') === null) {
        $line['skip_area_conversion'] = true;
        $line['area_sqft'] = 0;
    }
    if (!$info['is_area']) {
        // Not an area-quoted product: carry the estimated box count as
        // qty (staff confirms), area stays on the questionnaire.
        // Forms without a room-size question quote qty 1.
        $line['qty'] = $boxes > 0 ? $boxes : 1;
        $line['area_sqft'] = 0;
    }
    [$quote, $err] = ZenxQuoteManager::createRequest([
        'name' => $name, 'email' => $email, 'phone' => $phone,
        'company' => '', 'needed_by' => '', 'fulfillment' => $quoteFulfillment,
        'notes' => $notes, 'customers_id' => $customerId,
        'questionnaire' => $answers,
        'photo_path' => $photoPath, 'photo_name' => $photoName,
    ], [$line]);
    if (!$quote) {
        if ($photoPath !== '') ZenxQuoteManager::deleteQuestionnairePhoto($photoPath);
        $fail($err !== '' ? $err : 'We could not save your request. Please try again or contact us.');
    }
    $recent[] = $now;
    $_SESSION['zenx_quote_popup_submits'] = $recent;
    unset($_SESSION['zenx_quote_popup_token'], $_SESSION['zenx_quote_popup_started']);
    $respond(true,
        'Thank you, ' . $name . ' — your quote request ' . $quote['quote_number']
        . ' was received. We will confirm pricing and quantities and email you at ' . $email . '.',
        ['quote_number' => (string)$quote['quote_number'],
         'view_url' => ZenxQuoteManager::plainUrl($quote)]);
}


$zenxQuoteError = '';
$zenxQuoteNotice = '';
$zenxQuoteView = 'home';
$zenxQuote = null;
$zenxQuoteItems = [];
$zenxQuoteHistory = [];
$zenxQuoteMine = [];
$zenxQuotePrefill = [];
$zenxQuoteSource = 'form';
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
    'street' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '',
];
if ($customerId > 0) {
    foreach (ZenxQuoteManager::customerPrefill($customerId) as $key => $value) {
        if ($value !== '') $zenxQuoteContact[$key] = $value;
    }
}
// On a failed submit, keep exactly what the customer typed.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request') {
    foreach (['name' => 'customer_name', 'email' => 'customer_email',
              'phone' => 'customer_phone', 'company' => 'customer_company',
              'street' => 'delivery_street', 'city' => 'delivery_city',
              'state' => 'delivery_state', 'zip' => 'delivery_zip',
              'country' => 'delivery_country'] as $key => $field) {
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
            'model' => (string)$p['products_model'], 'qty' => 1, 'unit_price' => ZenxQuoteManager::startingPrice((int)$p['products_id']),
            'is_area' => $info['is_area'], 'area_sqft' => $area, 'coverage_sqft' => (float)$info['coverage'],
            'waste_percent' => $waste, 'area_mode' => (int)$info['mode']];
    }
} elseif (!empty($_GET['from_cart']) && isset($_SESSION['cart']) && is_object($_SESSION['cart'])) {
    $zenxQuoteSource = 'cart';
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
            // Chosen options AND typed text (engraving etc.):
            // attributes alone holds only the option numbers.
            'attributes' => ZenxQuoteManager::encodeAttributes([
                'options' => is_array($cp['attributes'] ?? null)
                    ? $cp['attributes'] : [],
                'values' => is_array($cp['attributes_values'] ?? null)
                    ? $cp['attributes_values'] : [],
            ]),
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
    } elseif (trim((string)($_POST['zenx_hp_field'] ?? '')) !== '') {
        $zenxQuoteError = 'We could not save your request. Please try again or contact us.';
    } elseif ((int)($_SESSION['zenx_quote_form_started'] ?? 0) <= 0
        || time() - (int)$_SESSION['zenx_quote_form_started']
            < max(0, min(60, (int)ZenxQuoteManager::cfg('QUESTIONNAIRE_MIN_SECONDS', '3')))) {
        $zenxQuoteError = 'Please take a moment to check your answers, then send again.';
        if ((int)($_SESSION['zenx_quote_form_started'] ?? 0) <= 0) {
            $_SESSION['zenx_quote_form_started'] = time();
        }
    } elseif (count($zqRecent = array_filter(
            is_array($_SESSION['zenx_quote_form_submits'] ?? null) ? $_SESSION['zenx_quote_form_submits'] : [],
            static fn($t) => time() - (int)$t < 3600)) >= 5) {
        $zenxQuoteError = 'You have sent several quote requests already. Please call or email us and we will help right away.';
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
        $deliveryAddress = [
            'street' => substr(trim((string)($_POST['delivery_street'] ?? '')), 0, 128),
            'city' => substr(trim((string)($_POST['delivery_city'] ?? '')), 0, 80),
            'state' => substr(trim((string)($_POST['delivery_state'] ?? '')), 0, 32),
            'zip' => substr(trim((string)($_POST['delivery_zip'] ?? '')), 0, 12),
            'country' => substr(trim((string)($_POST['delivery_country'] ?? '')), 0, 64),
        ];
        $questionnaire = ['source' => (($_POST['quote_source'] ?? '') === 'cart' ? 'cart' : 'form')];
        $fullAddress = ZenxQuoteManager::formatDeliveryAddress($deliveryAddress);
        if ($fullAddress !== '') {
            $questionnaire['_answers'] = [[
                'id' => 'location', 'key' => 'location', 'type' => 'location',
                'label' => 'Delivery address', 'summary_label' => 'Delivery address',
                'value' => ['delivery_street' => $deliveryAddress['street'],
                    'town' => $deliveryAddress['city'],
                    'state' => $deliveryAddress['state'],
                    'zip' => $deliveryAddress['zip']],
                'display' => $fullAddress,
                'lines' => ['Delivery address: ' . $fullAddress],
            ]];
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
            'delivery_address' => $deliveryAddress,
            'questionnaire' => $questionnaire,
        ], $lines);
        if ($quote) {
            $_SESSION['zenx_quote_form_submits'] = array_merge(array_values($zqRecent), [time()]);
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
    if ($zenxQuote && ZenxQuoteManager::linkExpired($zenxQuote)) {
        // Old forwarded links stop showing the quote after the
        // Quote Link Lifetime setting; staff can resend a fresh one.
        $zenxQuote = null;
        $zenxQuoteError = 'That quote link has expired. Please contact us and we will send you a fresh link.';
    }
    if ($zenxQuote) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'accept') {
                [$mode, $err] = ZenxQuoteManager::acceptQuote($zenxQuote, (string)($_POST['payment_method'] ?? ''));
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
            } elseif ($action === 'barrier') {
                [$barrierQuote, $barrierErr, $barrierNotice] = ZenxQuoteManager::applyBarrierChoice(
                    (int)$zenxQuote['quote_id'],
                    (string)($_POST['barrier_choice'] ?? ''),
                    (string)($_POST['barrier_subfloor'] ?? ''),
                    (string)($_POST['barrier_install_state'] ?? ''),
                    !empty($_POST['barrier_ack']), 'customer', 0);
                if ($barrierErr !== '') {
                    $zenxQuoteError = $barrierErr;
                } else {
                    zen_redirect(ZenxQuoteManager::viewUrl($barrierQuote,
                        '&barrier=1&barrier_notice=' . urlencode($barrierNotice)));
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
        if (!empty($_GET['barrier'])) $zenxQuoteNotice = substr(trim((string)($_GET['barrier_notice'] ?? 'Vapor barrier choice recorded.')), 0, 500);
        $breadcrumb->add('Quotes', zen_href_link('zenx_quote'));
        $breadcrumb->add((string)$zenxQuote['quote_number']);
    } elseif ($zenxQuoteError === '') {
        $zenxQuoteError = 'That quote link is not valid. Please check the link from your email.';
    }
}

if ($zenxQuoteView === 'home') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $_SESSION['zenx_quote_form_started'] = time();
    }
    $breadcrumb->add('Quotes');
    if ($customerId > 0) $zenxQuoteMine = ZenxQuoteManager::customerQuotes($customerId);
}
