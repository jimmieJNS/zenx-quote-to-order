<?php
/**
 * zenX Quote-to-Order & Pay Link — admin.
 * Quote inbox, line editor (catalog + free-text), pricing, deposit,
 * expiry, duplicate/revise with versions, send pay link, convert,
 * settings, and reports.
 */
if (!is_file('includes/application_top.php')) {
    die('Illegal Access');
}
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxQuoteManager.php';
require_once __DIR__ . '/includes/classes/ZenxQuoteRater.php';

function zq_e($v) { return ZenxQuoteManager::e($v); }
/** The admin message box prints HTML, so every message is escaped. */
function zq_message($text, $type = 'success') {
    global $messageStack;
    $messageStack->add_session(htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8', false), $type);
}
/** Text inside a JavaScript string inside an HTML attribute. */
function zq_js($v) {
    return htmlspecialchars(substr(json_encode((string)$v, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), 1, -1), ENT_QUOTES, 'UTF-8');
}
function zq_url($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8', false); }

/**
 * One Destination type drives both rating semantics:
 * Residence = residential; dock/no-dock/construction/terminal =
 * commercial, with the freight delivery location of the same name.
 * Returns [residential|commercial, delivery_location].
 */
function zq_destination_semantics($type)
{
    $map = [
        'Residence' => ['residential', 'Residence'],
        'Commercial - With Dock' => ['commercial', 'Commercial - With Dock'],
        'Commercial - No Dock' => ['commercial', 'Commercial - No Dock'],
        'Commercial' => ['commercial', 'Commercial - No Dock'],
        'Construction Site' => ['commercial', 'Construction Site'],
        'Terminal Pickup' => ['commercial', 'Terminal Pickup'],
        'Freight terminal' => ['commercial', 'Terminal Pickup'],
    ];
    return $map[trim((string)$type)] ?? ['residential', 'Residence'];
}
function zq_state_select($name, $value, $id = '')
{
    $value = strtoupper(trim((string)$value));
    $html = '<select name="' . zq_e($name) . '"'
        . ($id !== '' ? ' id="' . zq_e($id) . '"' : '')
        . ' class="form-control"><option value="">Choose state…</option>';
    foreach (ZenxQuoteRater::usStates() as $code => $label) {
        $html .= '<option value="' . $code . '"'
            . ($value === $code ? ' selected' : '') . '>'
            . $code . ' — ' . zq_e($label) . '</option>';
    }
    return $html . '</select>';
}
function zq_quote_meta($quote)
{
    $raw = trim((string)($quote['fulfillment_meta'] ?? ''));
    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}
$adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0;
$action = (string)($_GET['action'] ?? '');
$quoteId = (int)($_GET['quote_id'] ?? $_POST['quote_id'] ?? 0);

// Daily reminder check, throttled to once per day inside
// runReminders(): Auto mode sends due reminders / expired notices /
// digest; Manual and Off only mark past-expiry quotes Expired.
ZenxQuoteManager::runReminders(false, $adminId);

// Form builder export: download the current definition as JSON.
if ($action === 'form_export') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="zenx-quote-form.json"');
    echo json_encode(ZenxQuoteManager::formDefinition(),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Save detail form (fields + lines). Returns error string.
 * Tax (v1.2.12) is resolved server-side from the posted lines:
 * exempt = $0, auto mode recalculates on new/draft quotes (and on
 * Revise & resend, $allowAutoTax) unless staff overrode the Tax
 * box, and sent/accepted quotes keep their posted/stored tax.
 */
function zq_save_quote($quoteId, $adminId, $allowAutoTax = false)
{
    global $db;
    $quote = ZenxQuoteManager::getQuote($quoteId);
    if (!$quote) return 'Quote not found';
    $expiry = trim((string)($_POST['expiry_date'] ?? ''));
    $expirySql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry) ? "'" . $expiry . "'" : 'NULL';
    // Collect the posted lines first so tax can be computed from
    // exactly what is being saved (never trust the browser alone).
    $postedLines = [];
    $names = is_array($_POST['line_name'] ?? null) ? $_POST['line_name'] : [];
    foreach ($names as $i => $lineName) {
        $qty = (float)($_POST['line_qty'][$i] ?? 0);
        if (trim((string)$lineName) === '' || $qty <= 0) continue;
        $pid = (int)($_POST['line_products_id'][$i] ?? 0);
        $model = substr(trim((string)($_POST['line_model'][$i] ?? '')), 0, 64);
        if ($pid <= 0 && $model !== '' && !empty($_POST['line_resolve'][$i])) {
            $p = ZenxQuoteManager::productByModel($model);
            if ($p) $pid = (int)$p['products_id'];
        }
        $postedLines[] = [
            'products_id' => $pid, 'name' => (string)$lineName, 'model' => $model,
            'qty' => $qty, 'unit_price' => (float)($_POST['line_price'][$i] ?? 0),
            'area_sqft' => (float)($_POST['line_area'][$i] ?? 0),
            'coverage_sqft' => (float)($_POST['line_coverage'][$i] ?? 0),
            'waste_percent' => (float)($_POST['line_waste'][$i] ?? 0),
            'unit_basis' => (string)($_POST['line_unit_basis'][$i] ?? 'each'),
            'attributes' => (string)($_POST['line_attributes'][$i] ?? ''),
            'is_service' => in_array(($_POST['line_service'][$i] ?? ''), ['0', '1'], true)
                ? (int)$_POST['line_service'][$i] : null,
            'note' => (string)($_POST['line_note'][$i] ?? ''),
            // Taxable tick per line; forms without the marker fall
            // back to the labor-name check instead of untaxing all.
            'taxable' => isset($_POST['line_taxable_present'])
                ? (isset($_POST['line_taxable'][$i]) ? 1 : 0)
                : (ZenxQuoteManager::isLaborLineName((string)$lineName) ? 0 : 1),
        ];
    }
    // Discount % (2026-12-28): staff naturally type "5" meaning
    // 5% off; the Discount box alone is dollars, and 5 in the
    // Deposit % box made "due now" 5% of the total instead.
    // A posted discount_percent wins and is converted here, on
    // the server, to dollars off the lines subtotal (shipping
    // and tax are not discounted). Blank/0 keeps the $ amount.
    $zqPostedSubtotal = 0.0;
    foreach ($postedLines as $zqLine) {
        $zqPostedSubtotal += (float)$zqLine['qty'] * (float)$zqLine['unit_price'];
    }
    $zqDiscountPercent = max(0.0, min(100.0, (float)($_POST['discount_percent'] ?? 0)));
    $zqDiscountAmount = $zqDiscountPercent > 0
        ? round($zqPostedSubtotal * $zqDiscountPercent / 100, 2)
        : round(max(0.0, (float)($_POST['discount_amount'] ?? 0)), 2);
    $taxQuote = $quote;
    $taxQuote['shipping_amount'] = round(max(0.0, (float)($_POST['shipping_amount'] ?? 0)), 2);
    $taxQuote['discount_amount'] = $zqDiscountAmount;
    $taxItems = array_map(static fn($l) => [
        'products_name' => $l['name'], 'qty' => $l['qty'],
        'unit_price' => $l['unit_price'], 'taxable' => $l['taxable'],
    ], $postedLines);
    // Destination + tax choice (v1.2.15): state defaults from the
    // customer ZIP, never a shop-wide state; a ZIP/state mismatch
    // blocks save/send instead of pricing freight/tax wrong.
    $zqMeta = zq_quote_meta($quote);
    $zqAnswers = ZenxQuoteManager::questionnaireAnswers($quote);
    $zqDestCity = trim((string)($_POST['zq_rate_dest_city']
        ?? $zqMeta['dest_city'] ?? $zqAnswers['town'] ?? ''));
    $zqDestZip = trim((string)($_POST['zq_rate_dest_zip']
        ?? $zqMeta['dest_zip'] ?? $zqAnswers['zip'] ?? ''));
    $zqDestState = strtoupper(trim((string)($_POST['zq_rate_dest_state']
        ?? $zqMeta['dest_state'] ?? '')));
    if ($zqDestState === '') $zqDestState = ZenxQuoteRater::stateForZip($zqDestZip);
    $zqFulfillmentPosted = ZenxQuoteManager::normalizeFulfillment(
        $_POST['fulfillment'] ?? $quote['fulfillment'] ?? 'either');
    if (in_array($zqFulfillmentPosted, ['ship_parcel', 'ship_freight'], true)) {
        $zqAddrError = ZenxQuoteRater::addressError(
            $zqDestCity, $zqDestState, $zqDestZip, 'Destination');
        if ($zqAddrError !== '') return $zqAddrError . ' Quote not saved.';
        $zqOriginCity = trim((string)($_POST['zq_rate_origin_city']
            ?? $zqMeta['origin_city'] ?? ''));
        $zqOriginState = strtoupper(trim((string)($_POST['zq_rate_origin_state']
            ?? $zqMeta['origin_state'] ?? '')));
        $zqOriginZip = trim((string)($_POST['zq_rate_origin_zip']
            ?? $zqMeta['origin_zip'] ?? ''));
        if ($zqOriginZip !== '') {
            $zqOriginError = ZenxQuoteRater::addressError(
                $zqOriginCity, $zqOriginState, $zqOriginZip, 'Ships-from');
            if ($zqOriginError !== '') return $zqOriginError . ' Quote not saved.';
        }
    }
    $zqTaxMeta = $zqMeta;
    if (isset($_POST['zq_tax_choice'])) $zqTaxMeta['tax_choice'] = (string)$_POST['zq_tax_choice'];
    [, $zqTaxExemptChoice] = ZenxQuoteRater::taxChoice($zqTaxMeta, $zqDestState);
    $zqPostedExempt = isset($_POST['tax_exempt']) ? !empty($_POST['tax_exempt'])
        : !empty($quote['tax_exempt']);
    if ($zqTaxExemptChoice !== null
        && in_array($zqFulfillmentPosted, ['ship_parcel', 'ship_freight', 'local_delivery', 'job_site'], true)) {
        $zqPostedExempt = $zqTaxExemptChoice;
    }
    [$taxAmount, $taxExempt, $taxOverride] = ZenxQuoteManager::resolveTax(
        $taxQuote, $taxItems,
        round(max(0.0, (float)($_POST['tax_amount'] ?? $quote['tax_amount'] ?? 0)), 2),
        $zqPostedExempt,
        isset($_POST['tax_override']) ? !empty($_POST['tax_override'])
            : !empty($quote['tax_override']),
        $allowAutoTax
            || ZenxQuoteManager::taxEditableStatus((string)$quote['status']));
    $db->Execute("UPDATE " . ZenxQuoteManager::quotesTable() . " SET"
        . " customer_name = '" . zen_db_input(substr(trim((string)($_POST['customer_name'] ?? $quote['customer_name'])), 0, 128)) . "'"
        . ", customer_email = '" . zen_db_input(substr(trim((string)($_POST['customer_email'] ?? $quote['customer_email'])), 0, 255)) . "'"
        . ", customer_phone = '" . zen_db_input(substr(trim((string)($_POST['customer_phone'] ?? '')), 0, 64)) . "'"
        . ", customer_company = '" . zen_db_input(substr(trim((string)($_POST['customer_company'] ?? '')), 0, 128)) . "'"
        . ", fulfillment = '" . ZenxQuoteManager::normalizeFulfillment($_POST['fulfillment'] ?? 'either') . "'"
        . zq_fulfillment_detail_sql($quote)
        . ", shipping_amount = " . round(max(0.0, (float)($_POST['shipping_amount'] ?? 0)), 2)
        . (ZenxQuoteManager::hasShippingLabelSchema()
            ? ", shipping_label = '" . zen_db_input(substr(trim((string)($_POST['shipping_label'] ?? '')), 0, 128)) . "'" : '')
        . ", tax_amount = " . $taxAmount
        . (ZenxQuoteManager::hasTaxSchema()
            ? ", tax_exempt = " . $taxExempt . ", tax_override = " . $taxOverride : '')
        . ", discount_amount = " . $zqDiscountAmount
        . ", deposit_percent = " . max(0.0, min(100.0, (float)($_POST['deposit_percent'] ?? 0)))
        . ", deposit_override = " . (!empty($_POST['deposit_override']) ? 1 : 0)
        . (zq_has_payment_column() ? ", payment_method = '" . ZenxQuoteManager::normalizePaymentMethod($_POST['payment_method'] ?? '') . "'" : '')
        . (ZenxQuoteManager::hasReminderSchema() && isset($_POST['reminder_mode'])
            ? ", reminder_mode = '" . (in_array($_POST['reminder_mode'], ['auto', 'manual', 'off'], true)
                ? $_POST['reminder_mode'] : '') . "'" : '')
        . ", expiry_date = " . $expirySql
        . ", customer_message = '" . zen_db_input(substr(trim((string)($_POST['customer_message'] ?? '')), 0, 4000)) . "'"
        . ", admin_notes = '" . zen_db_input(substr(trim((string)($_POST['admin_notes'] ?? '')), 0, 4000)) . "'"
        . ", last_modified = NOW() WHERE quote_id = " . $quoteId);
    // Lines: replace wholesale from the form (blank name or qty 0
    // = removed), using the lines collected above for tax.
    $db->Execute("DELETE FROM " . ZenxQuoteManager::itemsTable() . " WHERE quote_id = " . $quoteId);
    foreach ($postedLines as $postedLine) {
        ZenxQuoteManager::insertItem($quoteId, $postedLine);
    }
    ZenxQuoteManager::refreshTotals($quoteId);
    ZenxQuoteManager::barrierReconcileAfterLineEdit($quoteId, $adminId);
    // Warn when staff text will be hidden from the customer, so a
    // note never vanishes silently (staff notes belong in
    // Internal notes; "Internal:" / "Staff:" markers also hide).
    $zqHidden = [];
    foreach ($postedLines as $postedLine) {
        if (ZenxQuoteManager::hiddenFromCustomer(
            (string)($postedLine['note'] ?? ''), true)) {
            $zqHidden[] = 'a line note';
            break;
        }
    }
    if (ZenxQuoteManager::hiddenFromCustomer(
        (string)($_POST['customer_message'] ?? ''))) {
        $zqHidden[] = 'part of the customer message';
    }
    if ($zqHidden !== []) {
        zq_message('Heads up: ' . implode(' and ', $zqHidden)
            . ' reads as a staff note and will NOT be shown to the '
            . 'customer. Staff-only text belongs in Internal notes.',
            'caution');
    }
    return '';
}

/** Does the payment_method column exist yet (pre-upgrade guard)? */
function zq_has_payment_column()
{
    static $has = null;
    if ($has === null) {
        global $db;
        $r = $db->Execute("SHOW COLUMNS FROM " . ZenxQuoteManager::quotesTable()
            . " LIKE 'payment_method'");
        $has = !$r->EOF;
    }
    return $has;
}


/**
 * Tax box + Tax Exempt button + Recalculate (v1.2.12), shared by
 * the quote detail and New quote screens. Auto mode prefills on
 * new/draft quotes and recalculates live in the browser as lines,
 * discount or shipping change; typing in the box overrides;
 * Exempt zeroes and stays zero until toggled off. The server
 * re-resolves the same rules on save (zq_save_quote/create).
 */
function zq_tax_controls(array $q, array $t, bool $editable)
{
    $exempt = !empty($q['tax_exempt']);
    $override = !empty($q['tax_override']);
    $auto = ZenxQuoteManager::taxMode() === 'auto';
    $rate = ZenxQuoteManager::taxRatePercent();
    $value = $exempt ? 0.0
        : (($editable && $auto && !$override)
            ? (float)$t['auto_tax'] : (float)($q['tax_amount'] ?? 0));
    if ($exempt) {
        $note = 'Tax exempt — tax is $0.00 and stays $0.00 through edits and saves until you click Tax exempt again.';
    } elseif ($override) {
        $note = 'Manual tax override — your typed amount sticks through item edits. Recalculate returns to auto'
            . ($auto ? ' (' . ZenxQuoteManager::qty($rate) . '%)' : '') . '.';
    } elseif ($auto && $editable) {
        $note = 'Auto tax: ' . ZenxQuoteManager::qty($rate) . '% of taxable lines minus discount'
            . (ZenxQuoteManager::taxOnShipping() ? ', plus shipping' : '; shipping is not taxed')
            . '. Untick Taxable on labor/installation lines to exclude them. Type in the box to override.';
    } elseif ($auto) {
        $note = 'This quote was already sent, so its tax stays as sent. Revise & resend recalculates auto tax ('
            . ZenxQuoteManager::qty($rate) . '%); typing a tax or clicking Tax exempt changes it on purpose.';
    } else {
        $note = 'Manual tax mode (Settings > Pricing & terms): type the tax amount. Tax exempt zeroes it.';
    }
    ?>
<div class="zq-tax-box" data-zq-tax
 data-rate="<?php echo zq_e(ZenxQuoteManager::qty($rate)); ?>"
 data-mode="<?php echo $auto ? 'auto' : 'manual'; ?>"
 data-on-shipping="<?php echo ZenxQuoteManager::taxOnShipping() ? '1' : '0'; ?>"
 data-editable="<?php echo $editable ? '1' : '0'; ?>">
<label>Tax<?php echo $auto ? ' (' . zq_e(ZenxQuoteManager::qty($rate)) . '% auto)' : ''; ?>
<span class="zq-tax-state"><?php echo $exempt ? '— exempt' : ($override ? '— manual override' : ''); ?></span></label>
<div class="zq-tax-row">
<input type="number" name="tax_amount" step="any" min="0" class="form-control zq-tax-amount"
 value="<?php echo zq_e(number_format($value, 2, '.', '')); ?>" aria-label="Tax amount">
<button type="button" class="btn zq-tax-exempt-btn<?php echo $exempt ? ' active' : ''; ?>"
 aria-pressed="<?php echo $exempt ? 'true' : 'false'; ?>"><?php echo $exempt ? 'Tax exempt ✓' : 'Tax exempt'; ?></button>
<button type="button" class="btn btn-default zq-tax-recalc-btn"<?php echo ($override && !$exempt && $auto) ? '' : ' hidden'; ?>>Recalculate</button>
</div>
<input type="hidden" name="tax_exempt" value="<?php echo $exempt ? '1' : '0'; ?>">
<input type="hidden" name="tax_override" value="<?php echo $override ? '1' : '0'; ?>">
<div class="zq-tax-exempt-banner"<?php echo $exempt ? '' : ' hidden'; ?>>Tax exempt ✓ — Tax: $0.00 (exempt)</div>
<small class="zq-tax-note" aria-live="polite"><?php echo zq_e($note); ?></small>
</div>
    <?php
}

/** Do the fulfillment detail columns exist yet (pre-upgrade guard)? */
function zq_has_fulfillment_columns()
{
    static $has = null;
    if ($has === null) {
        global $db;
        $r = $db->Execute("SHOW COLUMNS FROM " . ZenxQuoteManager::quotesTable()
            . " LIKE 'shipping_carrier'");
        $has = !$r->EOF;
    }
    return $has;
}

/** Extra UPDATE fragments for fulfillment detail + rating inputs. */
function zq_fulfillment_detail_sql($quote)
{
    if (!zq_has_fulfillment_columns()) return '';
    $meta = [];
    $raw = trim((string)($quote['fulfillment_meta'] ?? ''));
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) $meta = $decoded;
    }
    $rateKeys = ['dest_city', 'dest_state', 'dest_zip', 'dest_address', 'dest_source',
        'residential', 'delivery_location', 'destination_type', 'origin_city', 'origin_state',
        'origin_zip', 'origin_label'];
    foreach ($rateKeys as $key) {
        if (isset($_POST['zq_rate_' . $key]) && is_string($_POST['zq_rate_' . $key])) {
            $meta[$key] = substr(trim($_POST['zq_rate_' . $key]), 0, 128);
        }
    }
    if (isset($_POST['zq_rate_destination_type'])) {
        [$meta['residential'], $meta['delivery_location']] =
            zq_destination_semantics($_POST['zq_rate_destination_type']);
        $meta['destination_type'] = $meta['delivery_location'];
    }
    if (isset($_POST['zq_rate_liftgate_present'])) {
        $meta['liftgate'] = !empty($_POST['zq_rate_liftgate']);
    }
    if (isset($_POST['zq_tax_choice'])
        && in_array($_POST['zq_tax_choice'], ['auto', 'charge', 'exempt'], true)) {
        $meta['tax_choice'] = $_POST['zq_tax_choice'];
    }
    foreach (['dest_state', 'origin_state'] as $stateKey) {
        if (isset($meta[$stateKey])) $meta[$stateKey] = strtoupper(trim((string)$meta[$stateKey]));
    }
    // State follows the ZIP when they disagree (validated on save).
    $zipState = ZenxQuoteRater::stateForZip((string)($meta['dest_zip'] ?? ''));
    if ($zipState !== '' && ($meta['dest_state'] ?? '') !== $zipState
        && isset($_POST['zq_rate_dest_zip'])) {
        $meta['dest_state'] = $zipState;
    }
    return ", shipping_carrier = '"
        . zen_db_input(substr(trim((string)($_POST['shipping_carrier'] ?? '')), 0, 128)) . "'"
        . ", fulfillment_location = '"
        . zen_db_input(substr(trim((string)($_POST['fulfillment_location'] ?? '')), 0, 255)) . "'"
        . ", fulfillment_note = '"
        . zen_db_input(substr(trim((string)($_POST['fulfillment_note'] ?? '')), 0, 255)) . "'"
        . ", fulfillment_meta = '" . zen_db_input((string)json_encode($meta)) . "'";
}

/** Quote items from the detail form's current (possibly unsaved) lines. */
function zq_items_from_post($quoteId)
{
    $names = is_array($_POST['line_name'] ?? null) ? $_POST['line_name'] : [];
    if ($names === []) return ZenxQuoteManager::items($quoteId);
    $items = [];
    foreach ($names as $i => $lineName) {
        $qty = (float)($_POST['line_qty'][$i] ?? 0);
        if (trim((string)$lineName) === '' || $qty <= 0) continue;
        $items[] = [
            'products_id' => (int)($_POST['line_products_id'][$i] ?? 0),
            'products_name' => (string)$lineName,
            'products_model' => (string)($_POST['line_model'][$i] ?? ''),
            'qty' => $qty,
            'unit_price' => (float)($_POST['line_price'][$i] ?? 0),
            'coverage_sqft' => (float)($_POST['line_coverage'][$i] ?? 0),
            'unit_basis' => (string)($_POST['line_unit_basis'][$i] ?? 'each'),
        ];
    }
    return $items !== [] ? $items : ZenxQuoteManager::items($quoteId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || !is_string($_POST['securityToken']) || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        zq_message('Security token mismatch', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES));
    }
    // ---- Admin line-item autocomplete (JSON, staff only) ----
    // The POST security-token check above has already passed; also
    // require a logged-in admin so prices/stock never leak to a
    // session that is not staff. Search only: selecting a result in
    // the browser fills the row, nothing is saved here.
    if ($action === 'product_search') {
        header('Content-Type: application/json; charset=utf-8');
        if ($adminId <= 0) {
            http_response_code(403);
            echo json_encode(['results' => [], 'error' => 'Admin login required']);
            exit;
        }
        $term = is_string($_POST['term'] ?? null) ? $_POST['term'] : '';
        echo json_encode(['results' =>
            ZenxQuoteManager::searchProductsAdmin($term, 15)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    // ---- Shipping / freight rating (JSON, quote only) ----
    if ($action === 'rate') {
        header('Content-Type: application/json; charset=utf-8');
        $rateQuote = $quoteId > 0 ? ZenxQuoteManager::getQuote($quoteId) : null;
        if (!$rateQuote) {
            echo json_encode(['rates' => [], 'error' => 'Quote not found',
                'warnings' => [], 'summary' => []]);
            exit;
        }
        $rateInput = [
            'type' => ZenxQuoteManager::normalizeFulfillment($_POST['fulfillment'] ?? ''),
            'dest_city' => (string)($_POST['zq_rate_dest_city'] ?? ''),
            'dest_state' => (string)($_POST['zq_rate_dest_state'] ?? ''),
            'dest_zip' => (string)($_POST['zq_rate_dest_zip'] ?? ''),
            'dest_address' => (string)($_POST['zq_rate_dest_address'] ?? ''),
            'residential' => zq_destination_semantics(
                $_POST['zq_rate_destination_type'] ?? '')[0],
            'delivery_location' => zq_destination_semantics(
                $_POST['zq_rate_destination_type'] ?? '')[1],
            'liftgate' => !empty($_POST['zq_rate_liftgate']),
            'inside_delivery' => !empty($_POST['zq_rate_inside_delivery']),
            'carriers' => is_array($_POST['zq_rate_carriers'] ?? null)
                ? $_POST['zq_rate_carriers'] : ['ups', 'fedex', 'usps'],
            'origin_city' => (string)($_POST['zq_rate_origin_city'] ?? ''),
            'origin_state' => (string)($_POST['zq_rate_origin_state'] ?? ''),
            'origin_zip' => (string)($_POST['zq_rate_origin_zip'] ?? ''),
            'origin_label' => (string)($_POST['zq_rate_origin_label'] ?? ''),
            'total_weight' => (float)($_POST['zq_rate_total_weight'] ?? 0),
            'package_count' => (int)($_POST['zq_rate_package_count'] ?? 0),
            'pallet_count' => (int)($_POST['zq_rate_pallet_count'] ?? 0),
            'pkg_length' => (float)($_POST['zq_rate_pkg_length'] ?? 0),
            'pkg_width' => (float)($_POST['zq_rate_pkg_width'] ?? 0),
            'pkg_height' => (float)($_POST['zq_rate_pkg_height'] ?? 0),
            'freight_class' => (string)($_POST['zq_rate_freight_class'] ?? ''),
        ];
        [$rates, $rateError, $rateWarnings, $rateSummary] = ZenxQuoteRater::rate(
            $rateQuote, zq_items_from_post($quoteId), $rateInput);
        echo json_encode(['rates' => $rates, 'error' => $rateError,
            'warnings' => $rateWarnings, 'summary' => $rateSummary]);
        exit;
    }
    // ---- Form builder actions ----
    if (in_array($action, ['form_save', 'form_delete', 'form_move', 'form_toggle',
            'form_preset', 'form_import', 'form_rename'], true)) {
        $definition = ZenxQuoteManager::formDefinition();
        $questions = $definition['questions'];
        $error = '';
        $notice = '';
        if ($action === 'form_rename') {
            $definition['name'] = substr(trim((string)($_POST['form_name'] ?? '')), 0, 120);
            $error = ZenxQuoteManager::saveFormDefinition($definition);
            $notice = 'Form name saved';
        } elseif ($action === 'form_save') {
            $editId = trim((string)($_POST['question_id'] ?? ''));
            $options = [];
            foreach (preg_split('/\r\n|\r|\n/', (string)($_POST['options'] ?? '')) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                if (strpos($line, '|') !== false) {
                    [$value, $optionLabel] = array_map('trim', explode('|', $line, 2));
                    $options[] = ['value' => $value, 'label' => $optionLabel];
                } else {
                    $options[] = ['label' => $line];
                }
            }
            // Preserve preset summary labels for options that keep
            // their value (e.g. installation summary wording).
            $existing = null;
            foreach ($questions as $candidate) {
                if ($candidate['id'] === $editId) $existing = $candidate;
            }
            if ($existing !== null) {
                $summaryByValue = [];
                foreach ((array)$existing['options'] as $oldOption) {
                    if (!empty($oldOption['summary_label'])) {
                        $summaryByValue[$oldOption['value']] = $oldOption['summary_label'];
                    }
                }
                foreach ($options as &$option) {
                    $value = $option['value'] ?? '';
                    if ($value !== '' && isset($summaryByValue[$value])) {
                        $option['summary_label'] = $summaryByValue[$value];
                    }
                }
                unset($option);
            }
            $showWhenQuestion = trim((string)($_POST['show_when_question'] ?? ''));
            $showWhenValue = trim((string)($_POST['show_when_value'] ?? ''));
            $question = [
                'id' => $editId !== '' ? $editId : trim((string)($_POST['new_id'] ?? '')),
                'key' => trim((string)($_POST['key'] ?? '')),
                'type' => (string)($_POST['type'] ?? 'text'),
                'label' => trim((string)($_POST['label'] ?? '')),
                'help' => trim((string)($_POST['help'] ?? '')),
                'placeholder' => trim((string)($_POST['placeholder'] ?? '')),
                'required' => !empty($_POST['required']),
                'required_star' => !empty($_POST['required_star']),
                'enabled' => !empty($_POST['enabled']),
                'options' => $options,
                'quantity_per_option' => !empty($_POST['quantity_per_option']),
                'show_when' => ($showWhenQuestion !== '' && $showWhenValue !== '')
                    ? ['question' => $showWhenQuestion, 'value' => $showWhenValue] : null,
                'summary_label' => $existing !== null ? (string)$existing['summary_label'] : '',
            ];
            if ($editId !== '' && $existing !== null) {
                foreach ($questions as $i => $candidate) {
                    if ($candidate['id'] === $editId) $questions[$i] = $question;
                }
                $notice = 'Question saved';
            } else {
                $questions[] = $question;
                $notice = 'Question added';
            }
            $definition['questions'] = $questions;
            $error = ZenxQuoteManager::saveFormDefinition($definition);
        } elseif ($action === 'form_delete') {
            $deleteId = trim((string)($_POST['question_id'] ?? ''));
            $target = null;
            foreach ($questions as $candidate) {
                if ($candidate['id'] === $deleteId) $target = $candidate;
            }
            if ($target !== null && $target['type'] === 'contact') {
                $error = 'The contact details question cannot be deleted — the shop needs a name and email to reply. You can move it up or down.';
            } else {
                $questions = array_values(array_filter($questions,
                    static fn($q) => $q['id'] !== $deleteId));
                // Clear conditions that pointed at the deleted question.
                foreach ($questions as &$candidate) {
                    if (($candidate['show_when']['question'] ?? '') === $deleteId) {
                        $candidate['show_when'] = null;
                    }
                }
                unset($candidate);
                $definition['questions'] = $questions;
                $error = ZenxQuoteManager::saveFormDefinition($definition);
                $notice = 'Question deleted';
            }
        } elseif ($action === 'form_move') {
            $moveId = trim((string)($_POST['question_id'] ?? ''));
            $direction = (string)($_POST['direction'] ?? '') === 'up' ? -1 : 1;
            foreach ($questions as $i => $candidate) {
                if ($candidate['id'] !== $moveId) continue;
                $j = $i + $direction;
                if ($j >= 0 && $j < count($questions)) {
                    [$questions[$i], $questions[$j]] = [$questions[$j], $questions[$i]];
                }
                break;
            }
            $definition['questions'] = $questions;
            $error = ZenxQuoteManager::saveFormDefinition($definition);
            $notice = 'Question moved';
        } elseif ($action === 'form_toggle') {
            $toggleId = trim((string)($_POST['question_id'] ?? ''));
            foreach ($questions as &$candidate) {
                if ($candidate['id'] === $toggleId && $candidate['type'] !== 'contact') {
                    $candidate['enabled'] = empty($candidate['enabled']);
                }
            }
            unset($candidate);
            $definition['questions'] = $questions;
            $error = ZenxQuoteManager::saveFormDefinition($definition);
            $notice = 'Question updated';
        } elseif ($action === 'form_preset') {
            $preset = (string)($_POST['preset'] ?? '');
            $presets = ZenxQuoteManager::formPresets();
            if (empty($_POST['confirm_replace'])) {
                $error = 'Tick the confirmation box first — applying a preset replaces your current form questions.';
            } elseif (!isset($presets[$preset])) {
                $error = 'Choose a preset first.';
            } else {
                $error = ZenxQuoteManager::saveFormDefinition($presets[$preset]['definition']);
                $notice = 'Preset applied: ' . $presets[$preset]['label']
                    . '. Review the questions below, then test the popup on a product page.';
            }
        } elseif ($action === 'form_import') {
            $json = trim((string)($_POST['import_json'] ?? ''));
            if ($json === '' && !empty($_FILES['import_file']['tmp_name'])
                && is_uploaded_file($_FILES['import_file']['tmp_name'])) {
                $json = trim((string)file_get_contents($_FILES['import_file']['tmp_name']));
            }
            $decoded = $json !== '' ? json_decode($json, true) : null;
            if (!is_array($decoded)) {
                $error = 'That import is not valid JSON. Paste an exported form definition, or choose the exported file.';
            } elseif (empty($_POST['confirm_replace'])) {
                $error = 'Tick the confirmation box first — importing replaces your current form questions.';
            } else {
                $error = ZenxQuoteManager::saveFormDefinition($decoded);
                $notice = 'Form imported. Review the questions below, then test the popup on a product page.';
            }
        }
        if ($error !== '') {
            zq_message($error, 'error');
        } elseif ($notice !== '') {
            zq_message($notice, 'success');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form'));
    }
    if ($action === 'settings') {
        $keys = ['ZENX_QUOTE_ENABLED', 'ZENX_QUOTE_BUTTON_MODE', 'ZENX_QUOTE_BUTTON_PLACEMENT',
            'ZENX_QUOTE_BUTTON_SCOPE', 'ZENX_QUOTE_BUTTON_LABEL', 'ZENX_QUOTE_BUTTON_CUSTOM_SELECTOR',
            'ZENX_QUOTE_BUTTON_CSS_CLASS', 'ZENX_QUOTE_BUTTON_CATEGORIES',
            'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORIES', 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORY_NAMES',
            'ZENX_QUOTE_QUESTIONNAIRE_ENABLED', 'ZENX_QUOTE_QUESTIONNAIRE_CATEGORIES',
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_SIZE', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_CURRENT_FLOOR',
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_INSTALL', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_STAIRS',
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_TRANSITIONS', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_ADDONS', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_LOCATION',
            'ZENX_QUOTE_QUESTIONNAIRE_LABEL_PHOTO', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_NOTES',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE',
            'ZENX_QUOTE_QUESTIONNAIRE_TITLE', 'ZENX_QUOTE_QUESTIONNAIRE_INTRO',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_CURRENT_FLOOR', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_INSTALL',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_STAIRS', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_TRANSITIONS',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_ADDONS', 'ZENX_QUOTE_ADDON_QUESTIONS',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_FULFILLMENT', 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED',
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_LABEL',
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_PICKUP_LABEL', 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_LABEL',
            'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_SHIP_LABEL', 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_NOT_SURE_LABEL',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_LOCATION', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_PHOTO',
            'ZENX_QUOTE_QUESTIONNAIRE_ASK_NOTES', 'ZENX_QUOTE_QUESTIONNAIRE_PHOTO_MAX_MB',
            'ZENX_QUOTE_QUESTIONNAIRE_MIN_SECONDS', 'ZENX_QUOTE_ALLOW_GUEST',
            'ZENX_QUOTE_REQUIRE_PHONE', 'ZENX_QUOTE_REQUIRE_FULL_NAME',
            'ZENX_QUOTE_REQUIRE_DELIVERY_ADDRESS',
            'ZENX_QUOTE_REQUEST_LIMIT_PER_HOUR', 'ZENX_QUOTE_LINK_EXPIRY_DAYS',
            'ZENX_QUOTE_PAYMENT_MODULES', 'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS', 'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT',
            'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT', 'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY',
            'ZENX_QUOTE_INSTALL_SERVICE_AREA',
            'ZENX_QUOTE_TAX_MODE', 'ZENX_QUOTE_TAX_RATE_PERCENT', 'ZENX_QUOTE_TAX_ON_SHIPPING',
            'ZENX_QUOTE_PAYMENT_FEE_PERCENT', 'ZENX_QUOTE_PAYMENT_METHODS',
            'ZENX_QUOTE_PAYMENT_FEE_METHODS',
            'ZENX_QUOTE_REMINDER_MODE', 'ZENX_QUOTE_REMINDER_DAYS',
            'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE', 'ZENX_QUOTE_REMINDER_FOLLOWUP_DAYS',
            'ZENX_QUOTE_REMINDER_RECENTLY_EXPIRED_DAYS', 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE_WINDOW_DAYS',
            'ZENX_QUOTE_REPORT_AGING_DAYS', 'ZENX_QUOTE_LIST_PER_PAGE', 'ZENX_QUOTE_ARCHIVE_AFTER_DAYS',
            'ZENX_QUOTE_PALLET_RIDER_MAX_LB', 'ZENX_QUOTE_TRANSITION_CATEGORY_WORD',
            'ZENX_QUOTE_REMINDER_DIGEST', 'ZENX_QUOTE_REMINDER_DIGEST_EMAIL',
            'ZENX_QUOTE_REMINDER_FROM_NAME', 'ZENX_QUOTE_TERMS', 'ZENX_QUOTE_EMAIL_CUSTOMER', 'ZENX_QUOTE_ITEMIZED_EMAIL', 'ZENX_QUOTE_ATTACH_QUOTE_PDF', 'ZENX_QUOTE_ATTACH_PAYMENT_FORMS', 'ZENX_QUOTE_DOC_LOGO', 'ZENX_QUOTE_DOC_ACCENT_COLOR',
            'ZENX_QUOTE_EMAIL_ADMIN', 'ZENX_QUOTE_ADMIN_EMAIL', 'ZENX_QUOTE_AREA_ENABLED',
            'ZENX_QUOTE_AREA_CATEGORIES', 'ZENX_QUOTE_AREA_WASTE_PERCENT', 'ZENX_QUOTE_AREA_PRICE_BASIS',
            'ZENX_QUOTE_FULFILLMENT_TYPES', 'ZENX_QUOTE_RATING_ENABLED',
            'ZENX_QUOTE_RATING_DEFAULT_STATE', 'ZENX_QUOTE_VENDOR_PICKUP_LOCATIONS',
            'ZENX_QUOTE_BARRIER_ENABLED', 'ZENX_QUOTE_BARRIER_LABEL',
            'ZENX_QUOTE_BARRIER_PRODUCT_ID', 'ZENX_QUOTE_BARRIER_PRODUCT_MODEL',
            'ZENX_QUOTE_BARRIER_COVERAGE_SQFT', 'ZENX_QUOTE_BARRIER_TRIGGER_CATEGORIES',
            'ZENX_QUOTE_BARRIER_EXCLUDE_CATEGORY_NAMES', 'ZENX_QUOTE_BARRIER_PRODUCT_IDS',
            'ZENX_QUOTE_BARRIER_HIGH_MOISTURE_STATES', 'ZENX_QUOTE_BARRIER_REQUIRE_CHOICE'];
        foreach ($keys as $key) {
            if (!isset($_POST[$key]) || !is_string($_POST[$key])) continue;
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '"
                . zen_db_input(trim($_POST[$key])) . "', last_modified = NOW()"
                . " WHERE configuration_key = '" . $key . "'");
        }
        zq_message('zenX Quote settings saved', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=settings'));
    }
    if ($action === 'create') {
        $lines = [];
        $names = is_array($_POST['line_name'] ?? null) ? $_POST['line_name'] : [];
        foreach ($names as $i => $lineName) {
            if (trim((string)$lineName) === '') continue;
            $model = substr(trim((string)($_POST['line_model'][$i] ?? '')), 0, 64);
            // Autocomplete selection carries the product id; a hand-
            // typed exact model still links the old way. A custom
            // (unlinked) row posts products_id 0 and stays free-text.
            $pid = (int)($_POST['line_products_id'][$i] ?? 0);
            $price = (float)($_POST['line_price'][$i] ?? 0);
            if ($pid <= 0 && $model !== '') {
                $p = ZenxQuoteManager::productByModel($model);
                if ($p) {
                    $pid = (int)$p['products_id'];
                    if (trim((string)($_POST['line_price'][$i] ?? '')) === '') $price = (float)$p['products_price'];
                }
            }
            $lines[] = ['products_id' => $pid, 'name' => (string)$lineName, 'model' => $model,
                'taxable' => isset($_POST['line_taxable_present'])
                    ? (isset($_POST['line_taxable'][$i]) ? 1 : 0)
                    : (ZenxQuoteManager::isLaborLineName((string)$lineName) ? 0 : 1),
                'qty' => (float)($_POST['line_qty'][$i] ?? 1), 'unit_price' => $price,
                'area_sqft' => (float)($_POST['line_area'][$i] ?? 0),
                'coverage_sqft' => (float)($_POST['line_coverage'][$i] ?? 0),
                'unit_basis' => (string)($_POST['line_unit_basis'][$i] ?? 'each'),
                'waste_percent' => ($_POST['line_waste'][$i] ?? ''),
                'attributes' => (string)($_POST['line_attributes'][$i] ?? ''),
                'is_service' => in_array(($_POST['line_service'][$i] ?? ''), ['0', '1'], true)
                    ? (int)$_POST['line_service'][$i] : null,
                'note' => (string)($_POST['line_note'][$i] ?? '')];
        }
        $zqNewDestCity = trim((string)($_POST['zq_rate_dest_city'] ?? ''));
        $zqNewDestZip = trim((string)($_POST['zq_rate_dest_zip'] ?? ''));
        $zqNewDestState = strtoupper(trim((string)($_POST['zq_rate_dest_state'] ?? '')));
        if ($zqNewDestState === '') $zqNewDestState = ZenxQuoteRater::stateForZip($zqNewDestZip);
        $zqNewFulfillment = ZenxQuoteManager::normalizeFulfillment($_POST['fulfillment'] ?? 'either');
        if (in_array($zqNewFulfillment, ['ship_parcel', 'ship_freight'], true)
            || $zqNewDestZip !== '' || $zqNewDestCity !== '') {
            $zqNewAddrError = ZenxQuoteRater::addressError(
                $zqNewDestCity, $zqNewDestState, $zqNewDestZip, 'Destination');
            if ($zqNewAddrError !== '') {
                zq_message($zqNewAddrError . ' Quote not created.', 'error');
                zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=new'));
            }
        }
        $zqNewTaxChoice = in_array($_POST['zq_tax_choice'] ?? '', ['auto','charge','exempt'], true)
            ? $_POST['zq_tax_choice'] : 'auto';
        [, $zqNewExempt] = ZenxQuoteRater::taxChoice(
            ['tax_choice' => $zqNewTaxChoice], $zqNewDestState);
        [$quote, $err] = ZenxQuoteManager::createRequest([
            'name' => (string)($_POST['customer_name'] ?? ''),
            'email' => (string)($_POST['customer_email'] ?? ''),
            'phone' => (string)($_POST['customer_phone'] ?? ''),
            'company' => (string)($_POST['customer_company'] ?? ''),
            'fulfillment' => (string)($_POST['fulfillment'] ?? 'either'),
            'notes' => (string)($_POST['notes'] ?? ''),
            'tax_amount' => (float)($_POST['tax_amount'] ?? 0),
            'tax_exempt' => $zqNewExempt !== null ? $zqNewExempt : !empty($_POST['tax_exempt']),
            'tax_override' => !empty($_POST['tax_override']),
        ], $lines, true);
        if (!$quote) {
            zq_message($err, 'error');
            zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=new'));
        }
        if (zq_has_fulfillment_columns()) {
            $zqNewMeta = ['dest_city' => $zqNewDestCity, 'dest_state' => $zqNewDestState,
                'dest_zip' => $zqNewDestZip,
                'dest_address' => substr(trim((string)($_POST['zq_rate_dest_address'] ?? '')), 0, 128),
                'dest_source' => 'manual', 'tax_choice' => $zqNewTaxChoice];
            $db->Execute("UPDATE " . ZenxQuoteManager::quotesTable()
                . " SET fulfillment_meta = '" . zen_db_input((string)json_encode($zqNewMeta)) . "'"
                . " WHERE quote_id = " . (int)$quote['quote_id']);
            ZenxQuoteManager::refreshTotals((int)$quote['quote_id']);
        }
        zq_message('Quote ' . $quote['quote_number'] . ' created as draft', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$quote['quote_id']));
    }
    if ($action === 'reminders') {
        $result = ZenxQuoteManager::runReminders(true, $adminId);
        zq_message('Reminder check ran (mode: '
            . ZenxQuoteManager::reminderModeLabel($result['mode']) . '): '
            . $result['reminders_sent'] . ' reminder(s), '
            . $result['expired_notices_sent'] . ' expired notice(s), '
            . $result['expired_marked'] . ' marked expired, digest '
            . ($result['digest_sent'] ? 'sent' : 'not sent') . ', '
            . $result['follow_up_count'] . ' quote(s) need follow-up.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES,
            ($_POST['return'] ?? '') === 'settings' ? 'action=settings' : 'status=followup'));
    }
    if ($action === 'reminder_now') {
        [$sent, $msg] = ZenxQuoteManager::sendManualReminder($quoteId, $adminId);
        zq_message($msg, $sent ? 'success' : 'error');
        if (($_POST['return'] ?? '') === 'list') {
            zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'status=followup'));
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
    }
    if ($action === 'payment_form_send') {
        $zqKind = (($_POST['kind'] ?? '') === 'credit_card') ? 'credit_card' : 'check';
        [$zqSent, $zqMsg] = ZenxQuoteManager::sendPaymentForm($quoteId, $zqKind,
            trim((string)($_POST['payment_form_note'] ?? '')), $adminId);
        zq_message($zqMsg, $zqSent ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
    }
    if ($action === 'send_preview') {
        $zqQuote = ZenxQuoteManager::getQuote($quoteId);
        if (!$zqQuote) {
            zq_message('Quote not found', 'error');
        } elseif (ZenxQuoteManager::items($quoteId) === []) {
            zq_message('Add at least one line before sending', 'error');
        } elseif (!filter_var(trim((string)$zqQuote['customer_email']), FILTER_VALIDATE_EMAIL)) {
            zq_message('This quote has no valid customer email address.', 'error');
        } else {
            ZenxQuoteManager::resetReminderCycle($quoteId);
            ZenxQuoteManager::setStatus($quoteId, 'sent', 'Quote sent to customer.', $adminId, false);
            $zqSent = ZenxQuoteManager::emailCustomer(ZenxQuoteManager::getQuote($quoteId), 'sent');
            zq_message($zqSent ? 'Quote ' . $zqQuote['quote_number'] . ' emailed to ' . $zqQuote['customer_email']
                : 'Quote ' . $zqQuote['quote_number'] . ' is marked sent, but NO EMAIL went out. Check Customers Emails and Email Options, then send it again or give the customer the link.',
                $zqSent ? 'success' : 'error');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
    }
    if ($action === 'add_transitions') {
        [$zqAdded, $zqUnresolved] = ZenxQuoteManager::addMatchedTransitions($quoteId, $adminId);
        zq_message($zqAdded !== []
            ? 'Moldings added to items: ' . implode('; ', $zqAdded)
                . ($zqUnresolved !== [] ? ' — still needs a hand pick: ' . implode(', ', $zqUnresolved) : '')
            : ($zqUnresolved !== []
                ? 'No unambiguous molding match for: ' . implode(', ', $zqUnresolved) . ' — add it by model in Items & pricing.'
                : 'Transition moldings are already on the item list.'),
            $zqAdded !== [] ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
    }
    if ($action === 'barrier') {
        [$zqBarrierQuote, $zqBarrierErr, $zqBarrierNotice] = ZenxQuoteManager::applyBarrierChoice(
            $quoteId, (string)($_POST['barrier_choice'] ?? ''),
            (string)($_POST['barrier_subfloor'] ?? ''),
            (string)($_POST['barrier_install_state'] ?? ''),
            !empty($_POST['barrier_ack']), 'admin', $adminId);
        zq_message($zqBarrierErr !== '' ? $zqBarrierErr : $zqBarrierNotice,
            $zqBarrierErr !== '' ? 'error' : 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
    }
    $quote = $quoteId > 0 ? ZenxQuoteManager::getQuote($quoteId) : null;
    if (!$quote) {
        zq_message('Quote not found', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES));
    }
    if ($action === 'save' || $action === 'send' || $action === 'revise' || $action === 'preview') {
        if ($action === 'revise') {
            $v = ZenxQuoteManager::snapshotVersion($quoteId, $adminId);
            if ($v > 0) zq_message('Previous quote saved as version ' . $v, 'success');
        }
        $err = zq_save_quote($quoteId, $adminId, $action === 'revise');
        if ($err !== '') {
            zq_message($err, 'error');
        } elseif ($action === 'preview') {
            if (ZenxQuoteManager::items($quoteId) === []) {
                zq_message('Add at least one line before previewing the email', 'error');
            } else {
                zq_message('Quote saved — this is the exact email the customer will get. Nothing has been sent yet.', 'success');
                zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=email_preview&quote_id=' . $quoteId));
            }
        } elseif ($action === 'send' || $action === 'revise') {
            $fresh = ZenxQuoteManager::getQuote($quoteId);
            if (ZenxQuoteManager::items($quoteId) === []) {
                zq_message('Add at least one line before sending', 'error');
            } else {
                // Re-sending/revising re-arms the automatic reminder
                // schedule for the new sending (manual log kept).
                ZenxQuoteManager::resetReminderCycle($quoteId);
                ZenxQuoteManager::setStatus($quoteId, 'sent',
                    $action === 'revise' ? 'Revised quote sent to customer.' : 'Quote sent to customer.', $adminId, false);
                $zqSent = ZenxQuoteManager::emailCustomer(ZenxQuoteManager::getQuote($quoteId), 'sent');
                zq_message($zqSent ? 'Quote ' . $fresh['quote_number'] . ' emailed to ' . $fresh['customer_email']
                    : 'Quote ' . $fresh['quote_number'] . ' is marked sent, but NO EMAIL went out. Check Customers Emails and Email Options, then send it again or give the customer the link.',
                    $zqSent ? 'success' : 'error');
            }
        } else {
            ZenxQuoteManager::addHistory($quoteId, (string)$quote['status'], 'Quote edited in admin.', $adminId);
            zq_message('Quote saved', 'success');
        }
    } elseif ($action === 'status') {
        $status = (string)($_POST['status'] ?? '');
        $comment = trim((string)($_POST['comment'] ?? ''));
        ZenxQuoteManager::setStatus($quoteId, $status, $comment, $adminId, !empty($_POST['notify']));
        zq_message('Quote updated to ' . ZenxQuoteManager::statusLabel($status), 'success');
    } elseif ($action === 'duplicate') {
        $new = ZenxQuoteManager::duplicateQuote($quoteId, $adminId);
        if ($new) {
            zq_message('Duplicated as ' . $new['quote_number'], 'success');
            zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$new['quote_id']));
        }
        zq_message('Duplicate failed', 'error');
    } elseif ($action === 'convert') {
        [$orderId, $err] = ZenxQuoteManager::convertToOrder($quote, $adminId);
        if ($err !== '') zq_message($err, 'error');
        else zq_message('Converted to order #' . $orderId . ' at the quoted prices', 'success');
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
}

// ---- data for views ----
$settings = [];
$r = $db->Execute("SELECT configuration_key, configuration_value FROM " . TABLE_CONFIGURATION
    . " WHERE configuration_key LIKE 'ZENX_QUOTE_%'");
while (!$r->EOF) { $settings[$r->fields['configuration_key']] = $r->fields['configuration_value']; $r->MoveNext(); }
$detail = null; $detailItems = []; $detailHistory = []; $detailVersions = [];
if (($action === 'detail' || $action === 'payment_form' || $action === 'email_preview') && $quoteId > 0) {
    $detail = ZenxQuoteManager::getQuote($quoteId);
    if ($detail) {
        $detailItems = ZenxQuoteManager::items($quoteId);
        $detailHistory = ZenxQuoteManager::history($quoteId);
        $detailVersions = ZenxQuoteManager::versions($quoteId);
    }
}
$filterStatus = (string)($_GET['status'] ?? '');
$search = trim((string)($_GET['search'] ?? ''));
$zqDateOk = static function ($v) {
    $v = trim((string)$v);
    if ($v === '') return '';
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d !== false && $d->format('Y-m-d') === $v) ? $v : '';
};
$dateFrom = $zqDateOk($_GET['date_from'] ?? '');
$dateTo = $zqDateOk($_GET['date_to'] ?? '');
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) { $zqSwap = $dateFrom; $dateFrom = $dateTo; $dateTo = $zqSwap; }
// Working list = open + recent by default. Archived = finished
// (expired/declined/converted/cancelled) older than the archive-age
// setting (0 = archive finished quotes immediately). Nothing is
// deleted or hidden for good: Archived and All always reach them.
// An explicit status/search/date link without a view searches All,
// so old bookmarks and status chips never come up empty by surprise.
$listView = (string)($_GET['view'] ?? '');
if (!in_array($listView, ['working', 'archived', 'all'], true)) {
    $listView = ($filterStatus !== '' || $search !== '' || $dateFrom !== '' || $dateTo !== '') ? 'all' : 'working';
}
$archiveAfterDays = isset($settings['ZENX_QUOTE_ARCHIVE_AFTER_DAYS'])
    ? max(0, min(36500, (int)$settings['ZENX_QUOTE_ARCHIVE_AFTER_DAYS'])) : 365;
$zqArchivedSql = "(q.status IN ('expired','declined','converted','cancelled')"
    . ($archiveAfterDays > 0
        ? " AND COALESCE(q.last_modified, q.date_added) < DATE_SUB(NOW(), INTERVAL " . $archiveAfterDays . " DAY)"
        : '')
    . ')';
$viewCounts = ['working' => 0, 'archived' => 0, 'all' => 0];
$sortOptions = [
    'date_desc' => 'q.date_added DESC, q.quote_id DESC',
    'date_asc' => 'q.date_added ASC, q.quote_id ASC',
    'total_desc' => 'q.total DESC, q.quote_id DESC',
    'total_asc' => 'q.total ASC, q.quote_id DESC',
    'name_asc' => 'q.customer_name ASC, q.quote_id DESC',
];
$sort = isset($sortOptions[(string)($_GET['sort'] ?? '')]) ? (string)$_GET['sort'] : 'date_desc';
$perPageSetting = (int)($settings['ZENX_QUOTE_LIST_PER_PAGE'] ?? 25);
$perPageSetting = $perPageSetting <= 0 ? 25 : max(5, min(200, $perPageSetting));
$perPageOptions = array_values(array_unique(array_merge([10, 25, 50, 100], [$perPageSetting])));
sort($perPageOptions);
$perPage = in_array((int)($_GET['per_page'] ?? 0), $perPageOptions, true)
    ? (int)$_GET['per_page'] : $perPageSetting;
$zqPage = max(1, (int)($_GET['page'] ?? 1));
$rows = []; $rowItems = []; $listTotal = 0; $listPages = 1;
if ($action !== 'detail' && $action !== 'payment_form' && $action !== 'email_preview') {
    $r = $db->Execute("SELECT COUNT(*) AS c, COALESCE(SUM(CASE WHEN " . $zqArchivedSql
        . " THEN 1 ELSE 0 END), 0) AS a FROM " . ZenxQuoteManager::quotesTable() . " q");
    if (!$r->EOF) {
        $viewCounts['all'] = (int)$r->fields['c'];
        $viewCounts['archived'] = (int)$r->fields['a'];
        $viewCounts['working'] = $viewCounts['all'] - $viewCounts['archived'];
    }
    $where = '1=1';
    if ($listView === 'archived') $where .= " AND " . $zqArchivedSql;
    elseif ($listView === 'working') $where .= " AND NOT " . $zqArchivedSql;
    if ($dateFrom !== '') $where .= " AND q.date_added >= '" . $dateFrom . " 00:00:00'";
    if ($dateTo !== '') $where .= " AND q.date_added < DATE_ADD('" . $dateTo . "', INTERVAL 1 DAY)";
    if ($filterStatus === 'followup') {
        $where .= " AND " . ZenxQuoteManager::followUpWhereSql();
    } elseif ($filterStatus !== '' && isset(ZenxQuoteManager::statuses()[$filterStatus])) {
        $where .= " AND q.status = '" . $filterStatus . "'";
    }
    if ($search !== '') {
        $s = zen_db_input($search);
        $where .= " AND (q.quote_number LIKE '%" . $s . "%' OR q.customer_name LIKE '%" . $s
            . "%' OR q.customer_email LIKE '%" . $s . "%' OR q.customer_phone LIKE '%" . $s
            . "%' OR q.customer_company LIKE '%" . $s . "%' OR q.questionnaire LIKE '%" . $s
            . "%'" . (is_numeric($search) ? " OR q.orders_id = " . (int)$search : '')
            . " OR EXISTS (SELECT 1 FROM " . ZenxQuoteManager::itemsTable() . " zi"
            . " WHERE zi.quote_id = q.quote_id AND (zi.products_name LIKE '%" . $s
            . "%' OR zi.products_model LIKE '%" . $s . "%')))";
    }
    $r = $db->Execute("SELECT COUNT(*) AS c FROM " . ZenxQuoteManager::quotesTable() . " q WHERE " . $where);
    $listTotal = $r->EOF ? 0 : (int)$r->fields['c'];
    $listPages = max(1, (int)ceil($listTotal / $perPage));
    if ($zqPage > $listPages) $zqPage = $listPages;
    $r = $db->Execute("SELECT q.*, (SELECT h.comment FROM " . ZenxQuoteManager::historyTable()
        . " h WHERE h.quote_id = q.quote_id ORDER BY h.history_id ASC LIMIT 1) AS zq_first_history"
        . " FROM " . ZenxQuoteManager::quotesTable() . " q WHERE " . $where
        . " ORDER BY " . $sortOptions[$sort]
        . " LIMIT " . $perPage . " OFFSET " . (($zqPage - 1) * $perPage));
    while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
    if ($rows !== []) {
        $ids = implode(',', array_map(static fn($row) => (int)$row['quote_id'], $rows));
        $r = $db->Execute("SELECT * FROM " . ZenxQuoteManager::itemsTable()
            . " WHERE quote_id IN (" . $ids . ") ORDER BY quote_id, item_id");
        while (!$r->EOF) { $rowItems[(int)$r->fields['quote_id']][] = $r->fields; $r->MoveNext(); }
    }
}
$report = ['by_status' => [], 'sent_value' => 0, 'won_value' => 0, 'win_rate' => 0, 'aging' => 0, 'top_products' => []];
$r = $db->Execute("SELECT status, COUNT(*) AS c, COALESCE(SUM(total),0) AS v FROM "
    . ZenxQuoteManager::quotesTable() . " GROUP BY status");
while (!$r->EOF) {
    $report['by_status'][$r->fields['status']] = ['c' => (int)$r->fields['c'], 'v' => (float)$r->fields['v']];
    $r->MoveNext();
}
$sentCount = 0; $wonCount = 0;
foreach (['sent', 'viewed', 'accepted', 'converted', 'declined', 'expired'] as $s) {
    $sentCount += $report['by_status'][$s]['c'] ?? 0;
    $report['sent_value'] += $report['by_status'][$s]['v'] ?? 0;
}
foreach (['accepted', 'converted'] as $s) {
    $wonCount += $report['by_status'][$s]['c'] ?? 0;
    $report['won_value'] += $report['by_status'][$s]['v'] ?? 0;
}
$report['win_rate'] = $sentCount > 0 ? round($wonCount * 100 / $sentCount, 1) : 0;
$reportAgingDays = max(0, min(365, (int)ZenxQuoteManager::cfg('REPORT_AGING_DAYS', '3')));
$r = $db->Execute("SELECT COUNT(*) AS c FROM " . ZenxQuoteManager::quotesTable()
    . " WHERE status IN ('new','draft') AND date_added < DATE_SUB(NOW(), INTERVAL " . $reportAgingDays . " DAY)");
$report['aging'] = $r->EOF ? 0 : (int)$r->fields['c'];
$report['followup'] = count(ZenxQuoteManager::followUpQuotes());
$r = $db->Execute("SELECT products_name, products_model, COUNT(*) AS c, COALESCE(SUM(qty),0) AS q FROM "
    . ZenxQuoteManager::itemsTable() . " GROUP BY products_id, products_name, products_model ORDER BY q DESC LIMIT 10");
while (!$r->EOF) { $report['top_products'][] = $r->fields; $r->MoveNext(); }
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-quote-admin{padding:18px 22px 28px}.zenx-quote-admin h1{font-weight:700}
.zenx-quote-admin .card{background:#fff;border:1px solid #e1e8f0;border-radius:10px;padding:16px;margin:14px 0;box-shadow:0 1px 4px rgba(0,0,0,.06)}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .card{background:#1e242e;border-color:#333c48;color:#dde3ea}
.zenx-quote-admin label{display:block;margin:10px 0 4px;font-weight:600}
.zenx-quote-admin .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
.zenx-quote-admin .badge{display:inline-block;padding:2px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
.zenx-quote-admin table{width:100%}
.zenx-quote-admin .zq-tabs{display:flex;gap:10px;flex-wrap:wrap;margin:16px 0 6px}
.zenx-quote-admin .zq-tab{display:inline-block;padding:11px 26px;font-size:16px;font-weight:700;border-radius:8px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;text-decoration:none;cursor:pointer}
.zenx-quote-admin .zq-tab:hover{background:#e8f1fa;text-decoration:none}
.zenx-quote-admin .zq-tab.active{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tab{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tab:hover{background:#27313f}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tab.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
/* Quote inbox (v1.2.1 redesign) */
.zenx-quote-admin .zq-chips{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 14px}
.zenx-quote-admin .zq-chip{display:inline-flex;gap:7px;align-items:center;padding:7px 14px;border-radius:999px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;font-weight:700;text-decoration:none;font-size:14px}
.zenx-quote-admin .zq-chip:hover{background:#e8f1fa;text-decoration:none}
.zenx-quote-admin .zq-chip.active{background:#2b6cb0;color:#fff}
.zenx-quote-admin .zq-chip .zq-count{background:rgba(43,108,176,.14);border-radius:999px;padding:0 8px;font-size:12px}
.zenx-quote-admin .zq-chip.active .zq-count{background:rgba(255,255,255,.25)}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-chip{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-chip.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
.zenx-quote-admin .zq-search{display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin:0 0 6px}
.zenx-quote-admin .zq-search .zq-grow{flex:1 1 280px}
.zenx-quote-admin .zq-table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}
.zenx-quote-admin .zq-list{min-width:980px}
.zenx-quote-admin .zq-list td{vertical-align:top}
.zenx-quote-admin .zq-badge-new{background:#fde68a;color:#78350f}
.zenx-quote-admin .zq-badge-draft{background:#e5e7eb;color:#374151}
.zenx-quote-admin .zq-badge-sent,.zenx-quote-admin .zq-badge-viewed{background:#bfdbfe;color:#1e3a8a}
.zenx-quote-admin .zq-badge-accepted,.zenx-quote-admin .zq-badge-converted{background:#bbf7d0;color:#14532d}
.zenx-quote-admin .zq-badge-declined,.zenx-quote-admin .zq-badge-cancelled{background:#fecaca;color:#7f1d1d}
.zenx-quote-admin .zq-badge-expired{background:#e9d5ff;color:#581c87}
.zenx-quote-admin .zq-badge-source{background:#e0e7ff;color:#3730a3}
.zenx-quote-admin .zq-badge-fulfill{background:#ccfbf1;color:#134e4a}
.zenx-quote-admin .zq-badge-photo{background:#fef3c7;color:#92400e}
.zenx-quote-admin .zq-badge-followup{background:#ffedd5;color:#9a3412}
.zenx-quote-admin .zq-badge-urgent{background:#fecaca;color:#7f1d1d}
.zenx-quote-admin .zq-reminder-history{margin:8px 0 0;padding-left:18px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .badge{filter:brightness(.92)}
.zenx-quote-admin .zq-sub{display:block;color:#64748b;font-size:13px;margin-top:2px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-sub{color:#9aa7b5}
.zenx-quote-admin .zq-pager{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:12px}
/* Quote detail sections */
.zenx-quote-admin .zq-detail-head{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
.zenx-quote-admin .zq-detail-head h2{margin:0;font-weight:700}
.zenx-quote-admin .zq-answers{display:grid;grid-template-columns:minmax(170px,280px) 1fr;gap:0;margin:0}
.zenx-quote-admin .zq-answers dt{font-weight:700;padding:9px 14px 9px 0;border-bottom:1px solid #e8eef5}
.zenx-quote-admin .zq-answers dd{margin:0;padding:9px 0;border-bottom:1px solid #e8eef5;overflow-wrap:break-word}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-answers dt,
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-answers dd{border-color:#333c48}
.zenx-quote-admin .zq-two-col{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px}
.zenx-quote-admin .zq-two-col>.card{margin:0}
.zenx-quote-admin .zq-photo{max-width:420px;width:100%;height:auto;border:1px solid #cbd5e1;border-radius:8px}
.zenx-quote-admin .zq-rate-panel{border:2px solid #2b6cb0;border-radius:10px;padding:16px;margin-top:16px;background:#f0f7ff}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-rate-panel{background:#16222f;border-color:#8fc1f0}
.zenx-quote-admin .zq-rate-panel h4{margin-top:0;font-weight:700}
.zenx-quote-admin .zq-rate-dims{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px}
.zenx-quote-admin .zq-rate-warning{background:#fef3c7;color:#92400e;border-radius:8px;padding:9px 12px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-rate-warning{background:#3a2f14;color:#fcd34d}
.zenx-quote-admin .zq-rate-table td{vertical-align:middle}
.zenx-quote-admin .zq-rate-picked{background:#dcfce7}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-rate-picked{background:#173a26}
.zenx-quote-admin .zq-timeline{list-style:none;margin:0;padding:0}
.zenx-quote-admin .zq-timeline li{padding:9px 0 9px 18px;border-left:3px solid #cbd5e1;position:relative}
.zenx-quote-admin .zq-timeline li:before{content:"";position:absolute;left:-7px;top:15px;width:11px;height:11px;border-radius:50%;background:#2b6cb0}
/* Quote settings sections (v1.2.9) */
.zenx-quote-admin .zq-set-toolbar{display:flex;gap:12px;flex-wrap:wrap;align-items:end;margin:14px 0 4px}
.zenx-quote-admin .zq-set-search{flex:1 1 280px}
.zenx-quote-admin .zq-set-search label{margin-top:0}
.zenx-quote-admin .zq-set-tools{display:flex;gap:8px}
/* Settings buttons: explicit colors both themes (v1.2.10) so Expand/
   Collapse, Save and the reminder preview buttons never depend on the
   admin skin (or inherited text color) to stay readable. */
.zenx-quote-admin .zq-set-tools .btn.zq-set-btn, .zenx-quote-admin .zq-set-preview .btn.zq-set-btn {
  background:#fff; color:#334155; border:1px solid #94a3b8; font-weight:600; }
.zenx-quote-admin .zq-set-tools .btn.zq-set-btn:hover, .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:hover,
.zenx-quote-admin .zq-set-tools .btn.zq-set-btn:focus, .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:focus,
.zenx-quote-admin .zq-set-tools .btn.zq-set-btn:active, .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:active {
  background:#eef2f7; color:#1e293b; border-color:#64748b; text-decoration:none; }
.zenx-quote-admin .zq-set-savebar .btn-primary, .zenx-quote-admin .zq-set-preview .btn-primary {
  background:var(--zenx-accent,#2b6cb0); color:#fff;
  border:1px solid var(--zenx-accent,#2b6cb0); font-weight:700; }
.zenx-quote-admin .zq-set-savebar .btn-primary:hover, .zenx-quote-admin .zq-set-preview .btn-primary:hover,
.zenx-quote-admin .zq-set-savebar .btn-primary:focus, .zenx-quote-admin .zq-set-preview .btn-primary:focus,
.zenx-quote-admin .zq-set-savebar .btn-primary:active, .zenx-quote-admin .zq-set-preview .btn-primary:active {
  background:#245a94; color:#fff; border-color:#245a94; }
.zenx-quote-admin .zq-set-btn:focus-visible, .zenx-quote-admin .zq-set-savebar .btn-primary:focus-visible,
.zenx-quote-admin .zq-set-preview .btn:focus-visible {
  outline:3px solid rgba(43,108,176,.55); outline-offset:2px; }
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn,
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn,
body.zenx-dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn,
body.zenx-dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn,
[data-bs-theme="dark"] .zenx-quote-admin .zq-set-tools .btn.zq-set-btn,
[data-bs-theme="dark"] .zenx-quote-admin .zq-set-preview .btn.zq-set-btn,
body.dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn,
body.dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn {
  background:#232b36; color:#e8eef5; border-color:#5b6b7d; }
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn:hover,
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:hover,
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn:focus,
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:focus,
body.zenx-dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn:hover,
body.zenx-dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:hover,
[data-bs-theme="dark"] .zenx-quote-admin .zq-set-tools .btn.zq-set-btn:hover,
[data-bs-theme="dark"] .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:hover,
body.dark .zenx-quote-admin .zq-set-tools .btn.zq-set-btn:hover,
body.dark .zenx-quote-admin .zq-set-preview .btn.zq-set-btn:hover {
  background:#2c3846; color:#fff; border-color:#8aa0b5; }

.zenx-quote-admin .zq-set-count{margin:0;color:#64748b;font-weight:600}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-count{color:#9aa7b5}
.zenx-quote-admin .zq-set-noresults{background:#fef3c7;color:#92400e;border-radius:8px;padding:9px 12px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-noresults{background:#3a2f14;color:#fcd34d}
.zenx-quote-admin .zq-set-section{border:1px solid #dbe4ef;border-radius:10px;margin:12px 0;background:#fbfcfe}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-section{background:#232b36;border-color:#333c48}
.zenx-quote-admin .zq-set-section>summary{cursor:pointer;padding:14px 16px;list-style:none}
.zenx-quote-admin .zq-set-section>summary::-webkit-details-marker{display:none}
.zenx-quote-admin .zq-set-section>summary:before{content:"▸";display:inline-block;margin-right:8px;color:#2b6cb0;font-weight:700}
.zenx-quote-admin .zq-set-section[open]>summary:before{content:"▾"}
.zenx-quote-admin .zq-set-title{font-size:17px;font-weight:700}
.zenx-quote-admin .zq-set-badge{display:inline-block;margin-left:10px;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;vertical-align:2px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-badge{background:#2c3846;color:#c7d5e4}
.zenx-quote-admin .zq-set-section-help{display:block;margin:4px 0 0 22px;color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-section-help{color:#9aa7b5}
.zenx-quote-admin .zq-set-body{padding:2px 16px 14px}
.zenx-quote-admin .zq-set-note{background:#eef5fc;border:1px solid #c9def2;border-radius:8px;padding:9px 12px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-note{background:#16222f;border-color:#2b4a68}
.zenx-quote-admin .zq-set-row{display:grid;grid-template-columns:minmax(220px,340px) 1fr;gap:8px 22px;padding:11px 0;border-bottom:1px solid #e8eef5;align-items:start}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-row{border-color:#333c48}
.zenx-quote-admin .zq-set-row:last-child{border-bottom:0}
.zenx-quote-admin .zq-set-label label{margin:6px 0 2px}
.zenx-quote-admin .zq-set-help{display:block;color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-help{color:#9aa7b5}
.zenx-quote-admin .zq-set-key{display:block;color:#94a3b8;font-size:11px;font-family:monospace;margin-top:2px;word-break:break-all}
.zenx-quote-admin .zq-set-default{display:block;color:#64748b;font-size:12px;margin-top:4px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-default{color:#9aa7b5}
.zenx-quote-admin .zq-set-advanced{border:1px dashed #c3d2e2;border-radius:8px;margin:12px 0 4px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-advanced{border-color:#3c4a5a}
.zenx-quote-admin .zq-set-advanced>summary{cursor:pointer;padding:10px 14px;font-weight:700;color:#475569}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-advanced>summary{color:#b6c3d1}
.zenx-quote-admin .zq-set-savebar{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;background:#fff;border-top:2px solid #dbe4ef;padding:12px 4px;margin-top:14px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-savebar{background:#1e242e;border-color:#333c48}
.zenx-quote-admin .zq-set-dirty{color:#64748b;font-weight:600}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-dirty{color:#9aa7b5}
.zenx-quote-admin .zq-set-savebar.zq-set-dirty-on{border-top-color:#d97706}
.zenx-quote-admin .zq-set-savebar.zq-set-dirty-on .zq-set-dirty{color:#b45309}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-savebar.zq-set-dirty-on .zq-set-dirty{color:#fbbf24}
@media(max-width:700px){
 .zenx-quote-admin .zq-set-row{grid-template-columns:1fr;gap:2px}
 .zenx-quote-admin .zq-set-section-help{margin-left:0}
 .zenx-quote-admin .zq-set-body{padding:2px 10px 12px}
 .zenx-quote-admin .zq-set-section>summary{padding:12px 10px}
}
.zenx-quote-admin .zq-set-preview{margin-top:18px;border-top:1px solid #e1e8f0;padding-top:14px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-set-preview{border-color:#333c48}
@media(max-width:640px){
 .zenx-quote-admin{padding:12px 10px 22px}
 .zenx-quote-admin .zq-answers{grid-template-columns:1fr}
 .zenx-quote-admin .zq-answers dt{padding-bottom:0;border-bottom:0}
 .zenx-quote-admin .zq-answers dd{padding-top:2px}
 .zenx-quote-admin .zq-tab{padding:9px 16px;font-size:15px}
}
@media print{
 body{background:#fff!important}
 .zenx-quote-admin{padding:0;color:#000}
 .zenx-quote-admin .card{box-shadow:none;border:1px solid #999;background:#fff!important;color:#000!important;break-inside:avoid}
 .zenx-quote-admin .zq-tabs,.zenx-quote-admin .zq-noprint,.zenx-quote-admin button,
 .zenx-quote-admin .btn,.zenx-quote-admin input[type="checkbox"]{display:none!important}
 .zenx-quote-admin input,.zenx-quote-admin select,.zenx-quote-admin textarea{
   border:0!important;background:transparent!important;color:#000!important;box-shadow:none!important;
   -webkit-appearance:none;appearance:none;padding:2px 0!important}
 .zenx-quote-admin .badge{border:1px solid #666;background:#fff!important;color:#000!important}
 .zenx-quote-admin .zq-sub{color:#333}
 .zenx-quote-admin a{color:#000;text-decoration:none}
 header,footer,.navbar,#header,#footer,.zenx-admin-header,.zenx-admin-footer{display:none!important}
}

/* Auto tax + exempt button (v1.2.12): explicit light/dark colors,
   big tap target, active exempt state unmistakable. */
.zenx-quote-admin .zq-tax-row{display:flex;gap:10px;flex-wrap:wrap;align-items:stretch}
.zenx-quote-admin .zq-tax-amount{flex:1 1 140px;min-width:120px}
.zenx-quote-admin .zq-tax-exempt-btn{flex:0 0 auto;padding:10px 18px;font-size:15px;font-weight:700;border-radius:8px;border:2px solid #2b6cb0;background:#fff;color:#2b6cb0;cursor:pointer}
.zenx-quote-admin .zq-tax-exempt-btn:hover{background:#e8f1fa}
.zenx-quote-admin .zq-tax-exempt-btn.active{background:#15803d;border-color:#15803d;color:#fff}
.zenx-quote-admin .zq-tax-exempt-btn.active:hover{background:#166534}
.zenx-quote-admin .zq-tax-recalc-btn{flex:0 0 auto;padding:10px 16px;font-size:15px;font-weight:700}
.zenx-quote-admin .zq-tax-exempt-banner{margin-top:10px;padding:10px 14px;border-radius:8px;background:#dcfce7;border:2px solid #15803d;color:#14532d;font-weight:700;font-size:15px}
.zenx-quote-admin .zq-tax-note{display:block;margin-top:6px}
.zenx-quote-admin .zq-badge-exempt{background:#dcfce7;color:#14532d}
.zenx-quote-admin .zq-taxable-cell{text-align:center;vertical-align:middle}
.zenx-quote-admin .zq-route-summary{margin-top:14px;padding:10px 14px;border-radius:8px;border:2px solid #2b6cb0;background:#e8f1fa;color:#173a5e;font-weight:700}
.zenx-quote-admin .zq-origin-auto{display:block;margin-top:4px}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-route-summary,body.zenx-dark .zenx-quote-admin .zq-route-summary{background:#173a5e;color:#dbeafe;border-color:#60a5fa}
.zenx-quote-admin .zq-taxable-cell input[type="checkbox"]{width:20px;height:20px;cursor:pointer}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tax-exempt-btn,body.zenx-dark .zenx-quote-admin .zq-tax-exempt-btn{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tax-exempt-btn:hover,body.zenx-dark .zenx-quote-admin .zq-tax-exempt-btn:hover{background:#27313f}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tax-exempt-btn.active,body.zenx-dark .zenx-quote-admin .zq-tax-exempt-btn.active{background:#15803d;border-color:#22c55e;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tax-exempt-banner,body.zenx-dark .zenx-quote-admin .zq-tax-exempt-banner{background:#173a26;border-color:#22c55e;color:#bbf7d0}
@media print{.zenx-quote-admin .zq-tax-exempt-banner{background:#fff!important;border-color:#000;color:#000!important}}
/* Admin line-item autocomplete (v1.2.11): explicit light/dark colors
   so the dropdown is readable with or without the admin skin. The
   dropdown is position:fixed (appended to body) so the items
   table's horizontal scroll wrapper can never clip it. */
.zq-ac-dropdown{position:fixed;z-index:2000;overflow-y:auto;background:#fff;color:#1e293b;border:1px solid #94a3b8;border-radius:8px;box-shadow:0 10px 28px rgba(15,23,42,.28);padding:4px}
.zq-ac-item{display:flex;gap:10px;align-items:center;padding:7px 8px;border-radius:6px;cursor:pointer}
.zq-ac-item.zq-ac-active{background:#dbeafe;color:#0f2a4a}
.zq-ac-thumb{width:46px;height:46px;object-fit:cover;border-radius:6px;border:1px solid #cbd5e1;flex:0 0 auto;background:#f1f5f9}
.zq-ac-thumb-blank{display:flex;align-items:center;justify-content:center;font-size:10px;color:#64748b;text-align:center}
.zq-ac-main{flex:1 1 auto;min-width:0}
.zq-ac-name{display:block;font-weight:600;overflow-wrap:break-word}
.zq-ac-name mark{background:#fde68a;color:#78350f;padding:0 1px;border-radius:2px}
.zq-ac-meta{display:block;color:#64748b;font-size:12px;margin-top:1px}
.zq-ac-price{flex:0 0 auto;font-weight:700;text-align:right;max-width:190px}
.zq-ac-empty{padding:10px;color:#475569}
.zenx-quote-admin .zq-line-link{display:block;color:#64748b;font-size:12px;margin-top:2px}
body.zenx-admin-skin.zenx-dark .zq-ac-dropdown,body.zenx-dark .zq-ac-dropdown,[data-bs-theme="dark"] .zq-ac-dropdown,body.dark .zq-ac-dropdown{background:#232b36;color:#e8eef5;border-color:#5b6b7d}
body.zenx-admin-skin.zenx-dark .zq-ac-item.zq-ac-active,body.zenx-dark .zq-ac-item.zq-ac-active,[data-bs-theme="dark"] .zq-ac-item.zq-ac-active,body.dark .zq-ac-item.zq-ac-active{background:#2b4a68;color:#fff}
body.zenx-admin-skin.zenx-dark .zq-ac-meta,body.zenx-dark .zq-ac-meta,[data-bs-theme="dark"] .zq-ac-meta,body.dark .zq-ac-meta{color:#aebac7}
body.zenx-admin-skin.zenx-dark .zq-ac-empty,body.zenx-dark .zq-ac-empty,[data-bs-theme="dark"] .zq-ac-empty,body.dark .zq-ac-empty{color:#c7d5e4}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-line-link{color:#9aa7b5}
.zenx-quote-admin .zq-qty-totals{margin:12px 0;padding:10px 14px;border:1px solid #b6c9dd;border-radius:8px;background:#eef4fa;color:#173a5c;font-weight:700}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-qty-totals,body.zenx-dark .zenx-quote-admin .zq-qty-totals,[data-bs-theme="dark"] .zenx-quote-admin .zq-qty-totals,body.dark .zenx-quote-admin .zq-qty-totals{background:#1d2a3a;border-color:#3d5875;color:#dbeafe}
@media print{.zenx-quote-admin .zq-qty-totals{background:#fff!important;border-color:#666;color:#000!important}}
@media print{.zq-ac-dropdown{display:none!important}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-quote-admin">
<h1>zenX Quotes</h1>
<nav class="zq-tabs zq-noprint">
<a class="zq-tab<?php echo ($action !== 'new' && $action !== 'settings' && $action !== 'reports' && $action !== 'form') ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES)); ?>">All quotes</a>
<a class="zq-tab<?php echo $action === 'new' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=new')); ?>">New quote</a>
<a class="zq-tab<?php echo $action === 'settings' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=settings')); ?>">Settings</a>
<a class="zq-tab<?php echo $action === 'form' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form')); ?>">Form builder</a>
<a class="zq-tab<?php echo $action === 'reports' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=reports')); ?>">Reports</a>
</nav>
<p class="zq-noprint"><small>Storefront: <a href="<?php echo zq_url(zen_catalog_href_link('zenx_quote')); ?>" target="_blank">index.php?main_page=zenx_quote</a></small></p>

<?php if ($action === 'form') {
    $zqDefinition = ZenxQuoteManager::formDefinition();
    $zqTypes = ZenxQuoteManager::formQuestionTypes();
    $zqEditId = (string)($_GET['edit'] ?? '');
    $zqEditing = null;
    foreach ($zqDefinition['questions'] as $zqCandidate) {
        if ($zqCandidate['id'] === $zqEditId) $zqEditing = $zqCandidate;
    }
    $zqIsNew = !empty($_GET['new']);
    $zqFormQuestion = $zqEditing ?? [
        'id' => '', 'key' => '', 'type' => 'text', 'label' => '', 'help' => '',
        'placeholder' => '', 'required' => false, 'required_star' => true,
        'enabled' => true, 'options' => [], 'quantity_per_option' => false,
        'show_when' => null, 'summary_label' => '',
    ];
    $zqOptionsText = '';
    foreach ((array)$zqFormQuestion['options'] as $zqOption) {
        $zqOptionsText .= $zqOption['value'] . ' | ' . $zqOption['label'] . "\n";
    }
?>
<div class="card"><h3>Form builder — popup questionnaire</h3>
<p>Build the questions customers answer when they click <strong><?php echo zq_e(ZenxQuoteManager::buttonLabel()); ?></strong> on a product page.
Add, edit, reorder, enable/disable or delete questions below. Answers show on the quote in admin,
in the store and customer emails, and on the customer's quote page — with the labels as they were
when the customer answered, so editing the form never changes old quotes.</p>
<p><strong>Built-in questions</strong> (room size, stairs, transitions, product add-ons by category, how do you want to get it,
town/ZIP, photo, contact) keep their special behavior. A salon, for example, can delete the flooring
questions and add a service dropdown, a date, a stylist choice and add-on checkboxes instead.</p>
<?php echo zen_draw_form('zq_form_rename', FILENAME_ZENX_QUOTES, 'action=form_rename', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="grid">
<div><label>Form name</label><input type="text" name="form_name" class="form-control" maxlength="120" value="<?php echo zq_e($zqDefinition['name']); ?>"></div>
<div><label>&nbsp;</label><button type="submit" class="btn btn-default">Save form name</button></div>
</div>
</form>
<table class="table" style="margin-top:14px"><thead><tr>
<th>#</th><th>Question</th><th>Type</th><th>Required</th><th>Shows when</th><th>On</th><th>Actions</th>
</tr></thead><tbody>
<?php foreach ($zqDefinition['questions'] as $zqIndex => $zqQuestion) { ?>
<tr<?php echo empty($zqQuestion['enabled']) ? ' style="opacity:.55"' : ''; ?>>
<td><?php echo $zqIndex + 1; ?></td>
<td><strong><?php echo zq_e($zqQuestion['label']); ?></strong><br><small>id: <?php echo zq_e($zqQuestion['id']); ?> · key: <?php echo zq_e($zqQuestion['key']); ?></small></td>
<td><?php echo zq_e($zqTypes[$zqQuestion['type']] ?? $zqQuestion['type']); ?></td>
<td><?php echo !empty($zqQuestion['required']) ? 'Yes' : 'No'; ?></td>
<td><?php echo $zqQuestion['show_when'] !== null
    ? zq_e($zqQuestion['show_when']['question'] . ' = ' . $zqQuestion['show_when']['value']) : 'Always'; ?></td>
<td><?php echo !empty($zqQuestion['enabled']) ? 'Yes' : 'No'; ?></td>
<td>
<a class="btn btn-default btn-sm" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form&edit=' . urlencode($zqQuestion['id']))); ?>">Edit</a>
<?php foreach (['up' => '↑ Up', 'down' => '↓ Down'] as $zqDirection => $zqDirectionLabel) {
    echo zen_draw_form('zq_form_move_' . $zqQuestion['id'] . '_' . $zqDirection,
        FILENAME_ZENX_QUOTES, 'action=form_move', 'post', 'style="display:inline"');
    echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
    echo zen_draw_hidden_field('question_id', $zqQuestion['id']);
    echo zen_draw_hidden_field('direction', $zqDirection);
    echo '<button type="submit" class="btn btn-default btn-sm">' . $zqDirectionLabel . '</button></form> ';
}
echo zen_draw_form('zq_form_toggle_' . $zqQuestion['id'], FILENAME_ZENX_QUOTES, 'action=form_toggle', 'post', 'style="display:inline"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('question_id', $zqQuestion['id']);
echo '<button type="submit" class="btn btn-default btn-sm">'
    . (!empty($zqQuestion['enabled']) ? 'Disable' : 'Enable') . '</button></form> ';
if ($zqQuestion['type'] !== 'contact') {
    echo zen_draw_form('zq_form_delete_' . $zqQuestion['id'], FILENAME_ZENX_QUOTES, 'action=form_delete', 'post',
        'style="display:inline" onsubmit="return confirm(\'Delete this question from the form? Old quotes keep their answers.\')"');
    echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
    echo zen_draw_hidden_field('question_id', $zqQuestion['id']);
    echo '<button type="submit" class="btn btn-danger btn-sm">Delete</button></form>';
} ?>
</td></tr>
<?php } ?>
</tbody></table>
<p><a class="btn btn-primary" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form&new=1')); ?>">Add a question</a></p>
</div>

<?php if ($zqEditing !== null || $zqIsNew) { ?>
<div class="card"><h3><?php echo $zqEditing !== null ? 'Edit question' : 'Add a question'; ?></h3>
<?php echo zen_draw_form('zq_form_save', FILENAME_ZENX_QUOTES, 'action=form_save', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('question_id', $zqEditing !== null ? $zqEditing['id'] : ''); ?>
<div class="grid">
<div><label>Question label *</label>
<input type="text" name="label" class="form-control" maxlength="200" required value="<?php echo zq_e($zqFormQuestion['label']); ?>"
 placeholder="e.g. Which service do you want?"></div>
<div><label>Type</label><select name="type" class="form-control">
<?php foreach ($zqTypes as $zqTypeValue => $zqTypeLabel) { ?>
<option value="<?php echo zq_e($zqTypeValue); ?>"<?php echo $zqFormQuestion['type'] === $zqTypeValue ? ' selected' : ''; ?>><?php echo zq_e($zqTypeLabel); ?></option>
<?php } ?>
</select></div>
<div><label>Help text (optional, shown under the label)</label>
<input type="text" name="help" class="form-control" maxlength="500" value="<?php echo zq_e($zqFormQuestion['help']); ?>"></div>
<div><label>Placeholder (optional, text/number/date/long text)</label>
<input type="text" name="placeholder" class="form-control" maxlength="200" value="<?php echo zq_e($zqFormQuestion['placeholder']); ?>"></div>
<div><label>Answer key (optional — blank makes one from the label)</label>
<input type="text" name="key" class="form-control" maxlength="64" value="<?php echo zq_e($zqFormQuestion['key']); ?>"
 placeholder="e.g. service"></div>
<?php if ($zqEditing === null) { ?>
<div><label>Question id (optional — blank makes one from the label)</label>
<input type="text" name="new_id" class="form-control" maxlength="64" value="" placeholder="e.g. service"></div>
<?php } ?>
</div>
<label>Options — dropdown / radio / checkboxes / transitions / fulfillment only, one per line. Product add-ons ignore this box; their questions come from Settings &gt; Popup questions &gt; Product add-on questions.
Write just the label, or <code>value | Label</code> to control the stored value.</label>
<textarea name="options" class="form-control" rows="6" placeholder="Haircut&#10;color | Hair color&#10;Highlights"><?php echo zq_e(trim($zqOptionsText)); ?></textarea>
<div class="grid">
<div><label><input type="checkbox" name="required" value="1"<?php echo !empty($zqFormQuestion['required']) ? ' checked' : ''; ?>> Required — customer must answer</label></div>
<div><label><input type="checkbox" name="required_star" value="1"<?php echo ($zqFormQuestion['required_star'] ?? true) !== false ? ' checked' : ''; ?>> Show * next to the label when required</label></div>
<div><label><input type="checkbox" name="enabled" value="1"<?php echo !empty($zqFormQuestion['enabled']) ? ' checked' : ''; ?>> Enabled — show on the form</label></div>
<div><label><input type="checkbox" name="quantity_per_option" value="1"<?php echo !empty($zqFormQuestion['quantity_per_option']) ? ' checked' : ''; ?>> Checkboxes: ask “how many?” for each checked choice</label></div>
</div>
<div class="grid">
<div><label>Only show when this earlier question…</label>
<select name="show_when_question" class="form-control">
<option value="">Always show</option>
<?php foreach ($zqDefinition['questions'] as $zqCandidate) {
    if ($zqEditing !== null && $zqCandidate['id'] === $zqEditing['id']) continue; ?>
<option value="<?php echo zq_e($zqCandidate['id']); ?>"<?php echo ($zqFormQuestion['show_when']['question'] ?? '') === $zqCandidate['id'] ? ' selected' : ''; ?>><?php echo zq_e($zqCandidate['label'] . ' (' . $zqCandidate['id'] . ')'); ?></option>
<?php } ?>
</select></div>
<div><label>…is answered with this value</label>
<input type="text" name="show_when_value" class="form-control" maxlength="200"
 value="<?php echo zq_e($zqFormQuestion['show_when']['value'] ?? ''); ?>"
 placeholder="e.g. color, or yes">
<small>Use the option value (left of the |), or yes/no for Yes/No, stairs and transitions questions.
Hidden questions are not required and their answers are not stored.</small></div>
</div>
<p style="margin-top:14px">
<button type="submit" class="btn btn-primary"><?php echo $zqEditing !== null ? 'Save question' : 'Add question'; ?></button>
<a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form')); ?>">Cancel</a></p>
</form></div>
<?php } ?>

<div class="card"><h3>Presets</h3>
<p>Start from a ready-made form. <strong>Applying a preset replaces your current questions</strong> —
export first (below) if you want to keep them.</p>
<?php echo zen_draw_form('zq_form_preset', FILENAME_ZENX_QUOTES, 'action=form_preset', 'post',
    'onsubmit="return confirm(\'Replace the current form questions with this preset?\')"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="grid">
<div><label>Preset</label><select name="preset" class="form-control">
<?php foreach (ZenxQuoteManager::formPresets() as $zqPresetKey => $zqPreset) { ?>
<option value="<?php echo zq_e($zqPresetKey); ?>"><?php echo zq_e($zqPreset['label']); ?></option>
<?php } ?>
</select></div>
<div><label><input type="checkbox" name="confirm_replace" value="1"> Yes, replace my current form questions</label></div>
</div>
<p style="margin-top:14px"><button type="submit" class="btn btn-primary">Apply preset</button></p>
</form></div>

<div class="card"><h3>Export / import form definition</h3>
<p>Export copies this exact form to another store, or backs it up before big changes.
Import replaces the current questions after validation.</p>
<label>Export (copy this, or download the file)</label>
<textarea class="form-control" rows="8" readonly onclick="this.select()"><?php
echo zq_e(json_encode($zqDefinition, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></textarea>
<p style="margin-top:10px"><a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form_export')); ?>">Download form JSON</a></p>
<?php echo zen_draw_form('zq_form_import', FILENAME_ZENX_QUOTES, 'action=form_import', 'post',
    'enctype="multipart/form-data" onsubmit="return confirm(\'Replace the current form questions with the imported form?\')"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<label>Import — paste an exported definition…</label>
<textarea name="import_json" class="form-control" rows="6" placeholder="Paste exported form JSON here"></textarea>
<label>…or choose the exported file</label>
<input type="file" name="import_file" class="form-control" accept=".json,application/json,text/plain">
<div><label><input type="checkbox" name="confirm_replace" value="1"> Yes, replace my current form questions</label></div>
<p style="margin-top:14px"><button type="submit" class="btn btn-primary">Import form</button></p>
</form></div>

<?php } elseif ($action === 'settings') { ?>

<div class="card zq-settings-card"><h3>Settings</h3>
<p>Start at the top and work down — most stores only touch <strong>Button</strong>, <strong>Popup questions</strong> and <strong>Pricing &amp; terms</strong>. Open a section to change it, or type in the search box to jump straight to a setting. These are the same values as Configuration &gt; zenX Quote-to-Order; saving here changes nothing until you press <strong>Save settings</strong>.</p>
<p>The popup questions themselves are built in the <strong><a href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form')); ?>">Form builder</a></strong> tab — that is the main way to build questions. The Ask: toggles and labels in Popup questions / Fulfillment labels below only seed the form for stores that have not saved a form yet (and the Flooring preset).</p>
<div class="zq-set-toolbar">
  <div class="zq-set-search">
    <label for="zqSettingsSearch">Search settings</label>
    <input type="search" id="zqSettingsSearch" class="form-control" placeholder="Try: button, deposit, reminder, ZIP…" autocomplete="off">
  </div>
  <div class="zq-set-tools">
    <button type="button" class="btn btn-default btn-sm zq-set-btn" id="zqSettingsExpand">Expand all</button>
    <button type="button" class="btn btn-default btn-sm zq-set-btn" id="zqSettingsCollapse">Collapse all</button>
  </div>
  <p class="zq-set-count" id="zqSettingsCount" aria-live="polite"></p>
</div>
<p class="zq-set-noresults" id="zqSettingsNoResults" hidden>No settings match that search. Clear the search box to see everything again.</p>
<?php echo zen_draw_form('zq_settings', FILENAME_ZENX_QUOTES, 'action=settings', 'post', 'id="zqSettingsForm"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<?php
$fields = [
 'ZENX_QUOTE_ENABLED' => ['Quotes enabled', 'bool'],
 'ZENX_QUOTE_BUTTON_MODE' => ['Request a Quote button', 'mode'],
 'ZENX_QUOTE_BUTTON_PLACEMENT' => ['Product button placement', 'placement'],
 'ZENX_QUOTE_BUTTON_SCOPE' => ['Product button scope', 'scope'],
 'ZENX_QUOTE_BUTTON_LABEL' => ['Button label', 'text'],
 'ZENX_QUOTE_BUTTON_CUSTOM_SELECTOR' => ['Button custom selector (custom placement; e.g. #zenxQuoteButtonPlaceholder)', 'text'],
 'ZENX_QUOTE_BUTTON_CSS_CLASS' => ['Button extra CSS class (optional)', 'text'],
 'ZENX_QUOTE_BUTTON_CATEGORIES' => ['Button category IDs — trees (blank = all)', 'text'],
 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORIES' => ['Button excluded category IDs — trees', 'text'],
 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORY_NAMES' => ['Button excluded category names (e.g. Moldings,Accessories)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_ENABLED' => ['Popup questionnaire', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_CATEGORIES' => ['Questionnaire category IDs — trees (blank = wherever button shows)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_TITLE' => ['Questionnaire title', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_INTRO' => ['Questionnaire intro (blank = default)', 'area'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_SIZE' => ['Question label: size (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_CURRENT_FLOOR' => ['Question label: current floor (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_INSTALL' => ['Question label: installation (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_STAIRS' => ['Question label: stairs (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_TRANSITIONS' => ['Question label: transitions (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_ADDONS' => ['Question label: product add-ons (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_LOCATION' => ['Question label: town / city (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_PHOTO' => ['Question label: photo (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_NOTES' => ['Question label: notes (blank = default)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE' => ['Ask: size / area (length x width, sq ft, waste)', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_CURRENT_FLOOR' => ['Ask: current floor', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_INSTALL' => ['Ask: installation vs materials only', 'bool'],
 'ZENX_QUOTE_INSTALL_SERVICE_AREA' => ['Installation service area — ZIPs, ZIP prefixes (123*) and/or towns, comma separated (blank = installation offered everywhere)', 'area'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_STAIRS' => ['Ask: stairs + step count', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_TRANSITIONS' => ['Ask: transitions / moldings', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_ADDONS' => ['Ask: product add-ons (seeds unsaved forms / Flooring preset)', 'bool'],
 'ZENX_QUOTE_ADDON_QUESTIONS' => ['Product add-on questions — one per line: category IDs | question | summary label | excluded names (e.g. 101 | Do you need the matching accessory quoted? | Accessory)', 'area'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_FULFILLMENT' => ['Ask: how do you want to get it? (pickup / delivery / ship / not sure)', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED' => ['Offer the delivery-to-job-site choice (off = always ship freight)', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_LABEL' => ['Fulfillment question label', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_PICKUP_LABEL' => ['Fulfillment pickup label', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_LABEL' => ['Fulfillment delivery label', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_SHIP_LABEL' => ['Fulfillment ship label', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_NOT_SURE_LABEL' => ['Fulfillment not-sure label', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_LOCATION' => ['Ask: town / ZIP (delivery town/ZIP when fulfillment is on)', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_PHOTO' => ['Ask: project photo (camera snap / upload)', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_NOTES' => ['Ask: notes', 'bool'],
 'ZENX_QUOTE_QUESTIONNAIRE_PHOTO_MAX_MB' => ['Project photo max size (MB)', 'text'],
 'ZENX_QUOTE_QUESTIONNAIRE_MIN_SECONDS' => ['Popup spam minimum fill seconds (0 = off)', 'text'],
 'ZENX_QUOTE_ALLOW_GUEST' => ['Allow guest requests', 'bool'],
 'ZENX_QUOTE_REQUIRE_PHONE' => ['Require phone number', 'bool'],
 'ZENX_QUOTE_REQUIRE_FULL_NAME' => ['Require full name (first + last)', 'bool'],
 'ZENX_QUOTE_REQUIRE_DELIVERY_ADDRESS' => ['Require full delivery address', 'bool'],
 'ZENX_QUOTE_REQUEST_LIMIT_PER_HOUR' => ['Quote requests per hour, per visitor/email (0 = off)', 'text'],
 'ZENX_QUOTE_LINK_EXPIRY_DAYS' => ['Quote link lifetime (days since sent, 0 = never expires)', 'text'],
 'ZENX_QUOTE_PAYMENT_MODULES' => ['Checkout module for each payment choice (key:module, comma separated)', 'area'],
 'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS' => ['Default validity (days, 0 = none)', 'text'],
 'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT' => ['Default deposit % — not sure / no install answer (0 = full due)', 'text'],
 'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT' => ['Installation deposit % (balance on completion)', 'text'],
 'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY' => ['Materials only: paid in full up front', 'bool'],
 'ZENX_QUOTE_TAX_MODE' => ['Quote tax mode — Auto prefills/recalculates tax on new/draft quotes; Manual = staff type tax each time', 'taxmode'],
 'ZENX_QUOTE_TAX_RATE_PERCENT' => ['Quote tax rate % (auto tax; e.g. 7 = 7%)', 'text'],
 'ZENX_QUOTE_TAX_ON_SHIPPING' => ['Tax on shipping/delivery too (match checkout — leave No if checkout shipping is untaxed)', 'bool'],
 'ZENX_QUOTE_PAYMENT_FEE_PERCENT' => ['Payment service fee % (card/PayPal; 0 = no fee shown)', 'text'],
 'ZENX_QUOTE_PAYMENT_METHODS' => ['Payment choices on quote page (key|Label, comma separated; blank = Credit card, PayPal, Cash, Check, Zelle, Debit card, House Credit)', 'area'],
 'ZENX_QUOTE_PAYMENT_FEE_METHODS' => ['Payment choices that carry the service fee (keys, comma separated)', 'text'],
 'ZENX_QUOTE_REMINDER_MODE' => ['Reminder mode — Auto sends reminders + daily digest itself; Manual = follow-up list + Send reminder now only; Off = nothing automatic (manual button always works)', 'remindermode'],
 'ZENX_QUOTE_REMINDER_DAYS' => ['Expiry reminder schedule, days before expiry (comma list, e.g. 3,1; blank/0 = none)', 'text'],
 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE' => ['Expired notice email once after expiry (Auto mode)', 'bool'],
 'ZENX_QUOTE_REMINDER_FOLLOWUP_DAYS' => ['Needs follow-up after (days since sent, no answer)', 'text'],
 'ZENX_QUOTE_REMINDER_RECENTLY_EXPIRED_DAYS' => ['Recently expired stays on follow-up list (days)', 'text'],
 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE_WINDOW_DAYS' => ['Expired notice window (days after expiry)', 'text'],
 'ZENX_QUOTE_REPORT_AGING_DAYS' => ['Report: new/draft older than (days)', 'text'],
 'ZENX_QUOTE_LIST_PER_PAGE' => ['Admin list: quotes per page (default 25)', 'text'],
 'ZENX_QUOTE_ARCHIVE_AFTER_DAYS' => ['Admin list: archive finished quotes after (days, 0 = right away)', 'text'],
 'ZENX_QUOTE_PALLET_RIDER_MAX_LB' => ['Pallet rider: light lines under (lb) ride the main pallet', 'text'],
 'ZENX_QUOTE_TRANSITION_CATEGORY_WORD' => ['Transition auto-match category word', 'text'],
 'ZENX_QUOTE_REMINDER_DIGEST' => ['Daily follow-up digest email (Auto mode, only when list not empty)', 'bool'],
 'ZENX_QUOTE_REMINDER_DIGEST_EMAIL' => ['Digest email (blank = admin notification email / store owner)', 'text'],
 'ZENX_QUOTE_REMINDER_FROM_NAME' => ['Reminder from / sign-off name (blank = store name)', 'text'],
 'ZENX_QUOTE_TERMS' => ['Quote terms (optional)', 'area'],
 'ZENX_QUOTE_EMAIL_CUSTOMER' => ['Email customer on updates', 'bool'],
 'ZENX_QUOTE_ITEMIZED_EMAIL' => ['Itemized quote email (every line, like an order invoice)', 'bool'],
 'ZENX_QUOTE_ATTACH_QUOTE_PDF' => ['Attach itemized quote PDF to quote email', 'bool'],
 'ZENX_QUOTE_ATTACH_PAYMENT_FORMS' => ['Attach check + credit card forms to quote email (three payment choices before the pay link)', 'bool'],
 'ZENX_QUOTE_DOC_LOGO' => ['Document logo (blank = template/header logo; or images/my-logo.png or full https:// URL)', 'text'],
 'ZENX_QUOTE_DOC_ACCENT_COLOR' => ['Document accent colour (hex, e.g. #1b3a5c navy)', 'text'],
 'ZENX_QUOTE_EMAIL_ADMIN' => ['Email admin on quote activity', 'bool'],
 'ZENX_QUOTE_ADMIN_EMAIL' => ['Admin notification email (blank = store owner)', 'text'],
 'ZENX_QUOTE_AREA_ENABLED' => ['Area (square foot) quoting', 'bool'],
 'ZENX_QUOTE_AREA_CATEGORIES' => ['Area category IDs (blank = off)', 'text'],
 'ZENX_QUOTE_AREA_WASTE_PERCENT' => ['Area waste % default', 'text'],
 'ZENX_QUOTE_AREA_PRICE_BASIS' => ['Area catalog price basis', 'basis'],
 'ZENX_QUOTE_FULFILLMENT_TYPES' => ['Admin fulfillment types (key|Label, comma separated; blank = Pickup at store, Local delivery, Ship parcel, Ship freight, Vendor pickup, Installation job site)', 'area'],
 'ZENX_QUOTE_RATING_ENABLED' => ['Live parcel/freight rating panel (needs zenX Elite Shipper)', 'bool'],
 'ZENX_QUOTE_RATING_DEFAULT_STATE' => ['Shop tax / home state (your state code — destination state itself comes from the customer ZIP)', 'text'],
 'ZENX_QUOTE_VENDOR_PICKUP_LOCATIONS' => ['Vendor pickup locations (one per line, offered as suggestions)', 'area'],
 'ZENX_QUOTE_BARRIER_ENABLED' => ['Vapor barrier choice on quotes (add / already have / opt out / wood-other)', 'bool'],
 'ZENX_QUOTE_BARRIER_LABEL' => ['Vapor barrier label', 'text'],
 'ZENX_QUOTE_BARRIER_PRODUCT_ID' => ['Vapor barrier product ID (blank = use model)', 'text'],
 'ZENX_QUOTE_BARRIER_PRODUCT_MODEL' => ['Vapor barrier product model', 'text'],
 'ZENX_QUOTE_BARRIER_COVERAGE_SQFT' => ['Vapor barrier coverage, sq ft per roll (blank = from product)', 'text'],
 'ZENX_QUOTE_BARRIER_TRIGGER_CATEGORIES' => ['Vapor barrier trigger category IDs — trees', 'text'],
 'ZENX_QUOTE_BARRIER_EXCLUDE_CATEGORY_NAMES' => ['Vapor barrier excluded category names (e.g. Moldings,Glue Down)', 'text'],
 'ZENX_QUOTE_BARRIER_PRODUCT_IDS' => ['Product IDs that count as a barrier already on a quote', 'text'],
 'ZENX_QUOTE_BARRIER_HIGH_MOISTURE_STATES' => ['High-moisture install states, stronger wording (state codes)', 'text'],
 'ZENX_QUOTE_BARRIER_REQUIRE_CHOICE' => ['Require vapor barrier choice before accept/pay', 'bool'],
];
$selects = [
 'mode' => ['product_cart' => 'Product pages + cart', 'product' => 'Product pages only', 'cart' => 'Cart only', 'off' => 'Off'],
 'placement' => ['beside' => 'Questions line if present, else beside Add to Cart (default)', 'questions' => 'Under Questions line', 'above_cart' => 'Above Add to Cart', 'below_cart' => 'Below Add to Cart', 'below_price' => 'Below price', 'replace' => 'Replace Add to Cart', 'custom' => 'Custom placeholder (selector below)'],
 'scope' => ['all' => 'All products', 'call_for_price' => 'Call for Price only'],
 'basis' => ['per_sqft' => 'Catalog price is per sq ft', 'per_carton' => 'Catalog price is per carton'],
 'remindermode' => ['auto' => 'Auto — reminders + digest send themselves', 'manual' => 'Manual only — follow-up list, staff send', 'off' => 'Off — no automatic reminders or digest'],
 'taxmode' => ['manual' => 'Manual — staff type the Tax amount on each quote', 'auto' => 'Auto — prefill + recalculate at the tax rate (override/exempt per quote)'],
];
// Fresh-install defaults (what the installer seeds). Shown under each
// field so a changed value is easy to spot and undo by hand.
$zqDefaults = [
 'ZENX_QUOTE_ENABLED' => 'Yes',
 'ZENX_QUOTE_BUTTON_MODE' => 'Product pages + cart',
 'ZENX_QUOTE_BUTTON_PLACEMENT' => 'Questions line if present, else beside Add to Cart',
 'ZENX_QUOTE_BUTTON_SCOPE' => 'All products',
 'ZENX_QUOTE_BUTTON_LABEL' => 'Request a Quote',
 'ZENX_QUOTE_BUTTON_CUSTOM_SELECTOR' => '#zenxQuoteButtonPlaceholder',
 'ZENX_QUOTE_BUTTON_CSS_CLASS' => 'blank (none)',
 'ZENX_QUOTE_BUTTON_CATEGORIES' => 'blank (all categories)',
 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORIES' => 'blank (none excluded)',
 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORY_NAMES' => 'blank (none excluded)',
 'ZENX_QUOTE_QUESTIONNAIRE_ENABLED' => 'No (popup is opt-in)',
 'ZENX_QUOTE_QUESTIONNAIRE_CATEGORIES' => 'blank (wherever the button shows)',
 'ZENX_QUOTE_QUESTIONNAIRE_TITLE' => 'Request a Quote',
 'ZENX_QUOTE_QUESTIONNAIRE_INTRO' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_SIZE' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_CURRENT_FLOOR' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_INSTALL' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_STAIRS' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_TRANSITIONS' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_ADDONS' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_LOCATION' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_PHOTO' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_NOTES' => 'blank (default wording)',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE' => 'No',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_CURRENT_FLOOR' => 'No',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_INSTALL' => 'No',
 'ZENX_QUOTE_INSTALL_SERVICE_AREA' => 'blank (installation offered everywhere)',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_STAIRS' => 'No',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_TRANSITIONS' => 'No',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_ADDONS' => 'No',
 'ZENX_QUOTE_ADDON_QUESTIONS' => 'blank (no add-on questions asked)',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_FULFILLMENT' => 'Yes',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED' => 'Yes',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_LABEL' => 'How do you want to get it?',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_PICKUP_LABEL' => 'Pickup at store',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_LABEL' => 'Delivery to job site',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_SHIP_LABEL' => 'Ship it (freight)',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_NOT_SURE_LABEL' => 'Not sure yet',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_LOCATION' => 'Yes',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_PHOTO' => 'Yes',
 'ZENX_QUOTE_QUESTIONNAIRE_ASK_NOTES' => 'Yes',
 'ZENX_QUOTE_QUESTIONNAIRE_PHOTO_MAX_MB' => '5',
 'ZENX_QUOTE_QUESTIONNAIRE_MIN_SECONDS' => '3',
 'ZENX_QUOTE_ALLOW_GUEST' => 'Yes',
 'ZENX_QUOTE_REQUIRE_PHONE' => 'No',
 'ZENX_QUOTE_REQUIRE_FULL_NAME' => 'No',
 'ZENX_QUOTE_REQUIRE_DELIVERY_ADDRESS' => 'No',
 'ZENX_QUOTE_REQUEST_LIMIT_PER_HOUR' => '5',
 'ZENX_QUOTE_LINK_EXPIRY_DAYS' => '180',
 'ZENX_QUOTE_PAYMENT_MODULES' => 'credit_card:authorizenet_accept,paypal:paypalr,zelle:zelle,check:moneyorder (only installed modules preselect)',
 'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS' => '14',
 'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT' => '0 (full amount due)',
 'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT' => '50',
 'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY' => 'Yes',
 'ZENX_QUOTE_TAX_MODE' => 'Manual (nothing changes until you set a rate and switch to Auto)',
 'ZENX_QUOTE_TAX_RATE_PERCENT' => '0 (set your local rate, e.g. 7)',
 'ZENX_QUOTE_TAX_ON_SHIPPING' => 'No (shipping not taxed)',
 'ZENX_QUOTE_PAYMENT_FEE_PERCENT' => 'seeded from the checkout payment-module fee (0 if checkout has none)',
 'ZENX_QUOTE_PAYMENT_METHODS' => 'blank (Credit card, PayPal, Cash, Check, Zelle, Debit card, House Credit)',
 'ZENX_QUOTE_PAYMENT_FEE_METHODS' => 'credit_card,paypal',
 'ZENX_QUOTE_REMINDER_MODE' => 'Auto — reminders + digest send themselves',
 'ZENX_QUOTE_REMINDER_DAYS' => '3,1',
 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE' => 'Yes',
 'ZENX_QUOTE_REMINDER_FOLLOWUP_DAYS' => '3',
 'ZENX_QUOTE_REMINDER_RECENTLY_EXPIRED_DAYS' => '30',
 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE_WINDOW_DAYS' => '7',
 'ZENX_QUOTE_REPORT_AGING_DAYS' => '3',
 'ZENX_QUOTE_LIST_PER_PAGE' => '25',
 'ZENX_QUOTE_ARCHIVE_AFTER_DAYS' => '365 (finished quotes move to the Archived tab after a year; nothing is deleted)',
 'ZENX_QUOTE_PALLET_RIDER_MAX_LB' => '150',
 'ZENX_QUOTE_TRANSITION_CATEGORY_WORD' => 'molding',
 'ZENX_QUOTE_REMINDER_DIGEST' => 'Yes',
 'ZENX_QUOTE_REMINDER_DIGEST_EMAIL' => 'blank (admin notification email, else store owner)',
 'ZENX_QUOTE_REMINDER_FROM_NAME' => 'blank (store name)',
 'ZENX_QUOTE_TERMS' => 'blank (no terms shown)',
 'ZENX_QUOTE_EMAIL_CUSTOMER' => 'Yes',
 'ZENX_QUOTE_ITEMIZED_EMAIL' => 'Yes',
 'ZENX_QUOTE_ATTACH_QUOTE_PDF' => 'Yes',
 'ZENX_QUOTE_ATTACH_PAYMENT_FORMS' => 'No (card form asks for card details on paper — turn on deliberately)',
 'ZENX_QUOTE_DOC_LOGO' => 'blank (template/header logo)',
 'ZENX_QUOTE_DOC_ACCENT_COLOR' => '#1b3a5c (navy)',
 'ZENX_QUOTE_EMAIL_ADMIN' => 'Yes',
 'ZENX_QUOTE_ADMIN_EMAIL' => 'blank (store owner email)',
 'ZENX_QUOTE_AREA_ENABLED' => 'No',
 'ZENX_QUOTE_AREA_CATEGORIES' => 'blank (off)',
 'ZENX_QUOTE_AREA_WASTE_PERCENT' => '5',
 'ZENX_QUOTE_AREA_PRICE_BASIS' => 'Catalog price is per sq ft',
 'ZENX_QUOTE_FULFILLMENT_TYPES' => 'blank (all six types, default labels)',
 'ZENX_QUOTE_RATING_ENABLED' => 'Yes',
 'ZENX_QUOTE_RATING_DEFAULT_STATE' => 'blank (set your shop state code)',
 'ZENX_QUOTE_VENDOR_PICKUP_LOCATIONS' => 'blank (no suggestions)',
 'ZENX_QUOTE_BARRIER_ENABLED' => 'No (opt-in; set product + trigger categories first)',
 'ZENX_QUOTE_BARRIER_LABEL' => 'Vapor barrier',
 'ZENX_QUOTE_BARRIER_PRODUCT_ID' => 'blank (use model)',
 'ZENX_QUOTE_BARRIER_PRODUCT_MODEL' => 'blank',
 'ZENX_QUOTE_BARRIER_COVERAGE_SQFT' => 'blank (from product name/description)',
 'ZENX_QUOTE_BARRIER_TRIGGER_CATEGORIES' => 'blank (never triggers)',
 'ZENX_QUOTE_BARRIER_EXCLUDE_CATEGORY_NAMES' => 'blank (none pruned)',
 'ZENX_QUOTE_BARRIER_PRODUCT_IDS' => 'blank (only the Add product counts)',
 'ZENX_QUOTE_BARRIER_HIGH_MOISTURE_STATES' => 'blank (same wording everywhere)',
 'ZENX_QUOTE_BARRIER_REQUIRE_CHOICE' => 'Yes',
];
// One plain line under the fields that need it.
$zqHelp = [
 'ZENX_QUOTE_ENABLED' => 'Master switch for online quote requests.',
 'ZENX_QUOTE_BUTTON_PLACEMENT' => 'Where the button sits on a product page. Custom placeholder uses the selector under Advanced.',
 'ZENX_QUOTE_BUTTON_CATEGORIES' => 'Comma list of category IDs; a top category covers everything under it.',
 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORIES' => 'Category trees that never show the button, even if included above.',
 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORY_NAMES' => 'Words matched against category names in the product path, e.g. Accessories hides every Accessories subcategory.',
 'ZENX_QUOTE_QUESTIONNAIRE_ENABLED' => 'On: the button opens the popup. Off: it opens the full quote form.',
 'ZENX_QUOTE_QUESTIONNAIRE_CATEGORIES' => 'Category trees where the popup opens; elsewhere the button uses the full form.',
 'ZENX_QUOTE_QUESTIONNAIRE_MIN_SECONDS' => 'Submissions faster than this are rejected as bots (with the honeypot field).',
 'ZENX_QUOTE_INSTALL_SERVICE_AREA' => 'When the job town/ZIP is outside this area, the popup takes the installation choice away, shows a materials-only note, and the quote is stored as materials only with no installation line (a delivery choice is stored as freight). A ZIP decides on its own; with no ZIP the town is matched. Blank = no restriction. Needs the town/ZIP question on the form.',
 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED' => 'Off: the delivery-to-job-site choice leaves the popup (saved forms included — no form edit needed, and turning it back on restores it as saved), a delivery answer posted anyway is stored as Ship it (freight), and older quotes read as freight instead of delivery. Admin fulfillment types for staff (Local delivery / Installation job site) still work either way.',
 'ZENX_QUOTE_ADDON_QUESTIONS' => 'Each line asks Yes / No / Not sure in the popup when the product master category is inside the listed category trees and no excluded name appears in its category path (e.g. Glue Down prunes glue-down vinyl from a Visqueen question). Answers are stored on the quote for staff to price — nothing is added or priced automatically. The form must contain the Built-in: product add-ons question (Form builder); with blank rules that question hides itself.',
 'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT' => 'Used when the customer is not sure about installation, or did not answer. Staff can change it per quote.',
 'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT' => 'Due now when installation is included; the balance is due on completion. Staff can override per quote.',
 'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY' => 'Materials only (no installation) pays the full total up front instead of a deposit.',
 'ZENX_QUOTE_TAX_MODE' => 'Auto: Tax box prefills on new/draft quotes and recalculates live as items/discount/shipping change. Typing in the Tax box overrides it (Recalculate returns to auto); the Tax Exempt button zeroes it and stays zero until toggled off. Sent/accepted quotes are never auto-recalculated.',
 'ZENX_QUOTE_TAX_RATE_PERCENT' => 'Taxable base = taxable lines minus discount. Untick Taxable on labor/installation lines to exclude them (a new line named like labor starts unticked).',
 'ZENX_QUOTE_TAX_ON_SHIPPING' => 'Only turn on if checkout taxes shipping (shipping tax class set), so quote tax matches order tax.',
 'ZENX_QUOTE_PAYMENT_FEE_PERCENT' => 'Shown on the quote page, email and PDF before acceptance, so checkout is never a surprise. Basis: subtotal + shipping − discount, tax excluded.',
 'ZENX_QUOTE_PAYMENT_METHODS' => 'The “How will you be paying?” choices. The customer must pick one before accepting when a service fee is set.',
 'ZENX_QUOTE_PAYMENT_FEE_METHODS' => 'Keys from the list above that carry the fee; every other choice shows as no service fee.',
 'ZENX_QUOTE_REMINDER_MODE' => 'Auto: reminders and the daily digest send themselves on the daily check. Manual: nothing sends itself — work the Needs follow-up list and send per quote. Off: no automatic reminders or digest. Send reminder now on a quote always works, and each quote can override this mode.',
 'ZENX_QUOTE_REMINDER_DAYS' => 'Comma list of days before expiry to email the customer, e.g. 3,1 = three days before and the day before. Each sends once per quote; resending re-arms the schedule.',
 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE' => 'In Auto mode, one last email after a sent/viewed quote expires. The quote is marked Expired either way.',
 'ZENX_QUOTE_REMINDER_FOLLOWUP_DAYS' => 'A sent/viewed quote with no answer joins the Needs follow-up list (and the digest) this many days after it was sent, or sooner when about to expire.',
 'ZENX_QUOTE_REMINDER_RECENTLY_EXPIRED_DAYS' => 'Expired quotes stay on the Needs follow-up list this many days past expiry.',
 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE_WINDOW_DAYS' => 'The one expired-notice email may send within this many days after expiry.',
 'ZENX_QUOTE_REPORT_AGING_DAYS' => 'Report count of new/draft quotes older than this many days.',
 'ZENX_QUOTE_LIST_PER_PAGE' => 'How many quotes each page of the admin list shows. Staff can pick a different count on the list itself.',
 'ZENX_QUOTE_ARCHIVE_AFTER_DAYS' => 'Expired, declined, converted and cancelled quotes older than this move off the Working list onto the Archived tab. 0 archives them as soon as they finish. Archiving only changes which tab shows them — nothing is deleted, and search/status links still find them under All.',
 'ZENX_QUOTE_PALLET_RIDER_MAX_LB' => 'When rating freight, lines lighter than this ride the main pallet instead of getting their own.',
 'ZENX_QUOTE_TRANSITION_CATEGORY_WORD' => 'Category-name word that boosts a transition auto-match (blank = no boost).',
 'ZENX_QUOTE_REMINDER_DIGEST' => 'In Auto mode, one summary email per day of quotes needing follow-up. Only sent when the list is not empty.',
 'ZENX_QUOTE_REMINDER_DIGEST_EMAIL' => 'Where the daily follow-up digest goes.',
 'ZENX_QUOTE_REMINDER_FROM_NAME' => 'Name reminder emails are signed with.',
 'ZENX_QUOTE_TERMS' => 'Shown on the customer quote page, PDF and quote email.',
 'ZENX_QUOTE_ADMIN_EMAIL' => 'Where new-request and activity notices go.',
 'ZENX_QUOTE_AREA_ENABLED' => 'For products under the area categories, ask square feet instead of quantity and convert to whole cartons.',
 'ZENX_QUOTE_AREA_CATEGORIES' => 'Comma list of category IDs for area-quoted products.',
 'ZENX_QUOTE_FULFILLMENT_TYPES' => 'Keys: pickup, local_delivery, ship_parcel, ship_freight, vendor_pickup, job_site. Omit a key to hide that type.',
 'ZENX_QUOTE_RATING_ENABLED' => 'Get-rates panel on Ship parcel / Ship freight quotes, through zenX Elite Shipper. Quote only — nothing is booked.',
 'ZENX_QUOTE_RATING_DEFAULT_STATE' => 'Your shop state for the per-quote Tax choice: Auto charges tax only when the destination is in this state and exempts out-of-state destinations. The destination state itself always comes from the customer ZIP / address picker — never from this setting.',
 'ZENX_QUOTE_VENDOR_PICKUP_LOCATIONS' => 'Offered as suggestions on vendor-pickup quotes; staff can always type a different one.',
 'ZENX_QUOTE_BARRIER_ENABLED' => 'On quotes with trigger-category flooring, the customer must add the calculated barrier rolls, say they already have one, opt out with an acknowledgment, or record a wood/other subfloor before accepting. Manufacturer/warranty wording for concrete — never a building-code claim. Already-sent quotes show it dynamically; nothing is re-emailed.',
 'ZENX_QUOTE_BARRIER_TRIGGER_CATEGORIES' => 'Products count by master category inside these trees. Prune moldings/glue-down branches with the excluded-names setting.',
 'ZENX_QUOTE_BARRIER_COVERAGE_SQFT' => 'Rolls needed = quote flooring sq ft / coverage, rounded up. Price always from the catalog at add time; tax updates by the barrier amount only; shipping/freight after a sent quote is flagged for re-rate, never silently final.',
 'ZENX_QUOTE_BARRIER_HIGH_MOISTURE_STATES' => 'Wording emphasis only. The choice keys on concrete subfloor in every state.',
 'ZENX_QUOTE_REQUEST_LIMIT_PER_HOUR' => 'Kept in the database by visitor address and email, so a new session does not reset it. Each request emails the typed address, so this also caps mail to an address someone else typed.',
 'ZENX_QUOTE_LINK_EXPIRY_DAYS' => 'After this many days the customer link in old emails stops showing the quote. Staff can resend for a fresh link. 0 = links never expire.',
 'ZENX_QUOTE_PAYMENT_MODULES' => 'Which checkout payment module to preselect for each payment choice, as key:module pairs (module = file name without .php). A choice with no pair, or a module that is not installed, preselects nothing.',
 'ZENX_QUOTE_ATTACH_PAYMENT_FORMS' => 'Attaches check + credit-card authorization forms to every quote email. The card form has no security-code field. Default off — turn on only if your shop takes payment that way.',
];
// Sections in the order a shop works through them. 'advanced' fields
// sit in a collapsed Advanced block inside their section. Any field
// not listed here still renders, in a final Other section, so a new
// setting can never silently disappear from this page.
$zqSections = [
 ['id' => 'button', 'title' => '1. Button', 'open' => true,
  'help' => 'The Request a Quote button: whether it shows, where it sits, and what it says.',
  'fields' => ['ZENX_QUOTE_ENABLED', 'ZENX_QUOTE_BUTTON_MODE', 'ZENX_QUOTE_BUTTON_PLACEMENT',
      'ZENX_QUOTE_BUTTON_SCOPE', 'ZENX_QUOTE_BUTTON_LABEL'],
  'advanced' => ['ZENX_QUOTE_BUTTON_CUSTOM_SELECTOR', 'ZENX_QUOTE_BUTTON_CSS_CLASS',
      'ZENX_QUOTE_BUTTON_CATEGORIES', 'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORIES',
      'ZENX_QUOTE_BUTTON_EXCLUDE_CATEGORY_NAMES']],
 ['id' => 'popup', 'title' => '2. Popup questions', 'open' => true,
  'help' => 'The popup that opens from the button. Build the actual questions in the Form builder tab (link at the top); these toggles and labels seed a form that has not been saved yet.',
  'fields' => ['ZENX_QUOTE_QUESTIONNAIRE_ENABLED', 'ZENX_QUOTE_QUESTIONNAIRE_TITLE',
      'ZENX_QUOTE_QUESTIONNAIRE_INTRO', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE',
      'ZENX_QUOTE_QUESTIONNAIRE_ASK_CURRENT_FLOOR', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_INSTALL',
      'ZENX_QUOTE_INSTALL_SERVICE_AREA',
      'ZENX_QUOTE_QUESTIONNAIRE_ASK_STAIRS', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_TRANSITIONS',
      'ZENX_QUOTE_QUESTIONNAIRE_ASK_ADDONS', 'ZENX_QUOTE_ADDON_QUESTIONS',
      'ZENX_QUOTE_QUESTIONNAIRE_ASK_PHOTO', 'ZENX_QUOTE_QUESTIONNAIRE_ASK_NOTES',
      'ZENX_QUOTE_QUESTIONNAIRE_PHOTO_MAX_MB'],
  'advanced' => ['ZENX_QUOTE_QUESTIONNAIRE_CATEGORIES', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_SIZE',
      'ZENX_QUOTE_QUESTIONNAIRE_LABEL_CURRENT_FLOOR', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_INSTALL',
      'ZENX_QUOTE_QUESTIONNAIRE_LABEL_STAIRS', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_TRANSITIONS', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_ADDONS',
      'ZENX_QUOTE_QUESTIONNAIRE_LABEL_PHOTO', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_NOTES',
      'ZENX_QUOTE_QUESTIONNAIRE_MIN_SECONDS']],
 ['id' => 'fulfillment', 'title' => '3. Fulfillment labels', 'open' => false,
  'help' => '“How do you want to get it?” — the question, its choices, and the town/ZIP that follows.',
  'fields' => ['ZENX_QUOTE_QUESTIONNAIRE_ASK_FULFILLMENT', 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_OFFERED',
      'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_LABEL',
      'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_PICKUP_LABEL', 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_DELIVERY_LABEL',
      'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_SHIP_LABEL', 'ZENX_QUOTE_QUESTIONNAIRE_FULFILLMENT_NOT_SURE_LABEL',
      'ZENX_QUOTE_QUESTIONNAIRE_ASK_LOCATION', 'ZENX_QUOTE_QUESTIONNAIRE_LABEL_LOCATION'],
  'advanced' => []],
 ['id' => 'pricing', 'title' => '4. Pricing & terms', 'open' => false,
  'help' => 'What is due when: auto/manual quote tax and rate, deposits, materials-only paid in full, the payment service fee and its choices, and your quote terms. Staff can still override tax and deposit on each quote.',
  'fields' => ['ZENX_QUOTE_TAX_MODE', 'ZENX_QUOTE_TAX_RATE_PERCENT',
      'ZENX_QUOTE_TAX_ON_SHIPPING', 'ZENX_QUOTE_INSTALL_DEPOSIT_PERCENT',
      'ZENX_QUOTE_MATERIALS_ONLY_FULL_PAY',
      'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT', 'ZENX_QUOTE_PAYMENT_FEE_PERCENT',
      'ZENX_QUOTE_PAYMENT_METHODS', 'ZENX_QUOTE_PAYMENT_FEE_METHODS',
      'ZENX_QUOTE_PAYMENT_MODULES',
      'ZENX_QUOTE_ITEMIZED_EMAIL', 'ZENX_QUOTE_ATTACH_QUOTE_PDF',
      'ZENX_QUOTE_ATTACH_PAYMENT_FORMS', 'ZENX_QUOTE_DOC_LOGO',
      'ZENX_QUOTE_DOC_ACCENT_COLOR', 'ZENX_QUOTE_TERMS'],
  'advanced' => []],
 ['id' => 'reminders', 'title' => '5. Reminders', 'open' => false,
  'help' => 'Auto / Manual / Off, the reminder schedule, expired notice, follow-up list and daily digest. Preview what would send, or run the check now, in the panel below the Save bar.',
  'fields' => ['ZENX_QUOTE_REMINDER_MODE', 'ZENX_QUOTE_REMINDER_DAYS',
      'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE', 'ZENX_QUOTE_REMINDER_FOLLOWUP_DAYS',
            'ZENX_QUOTE_REMINDER_RECENTLY_EXPIRED_DAYS', 'ZENX_QUOTE_REMINDER_EXPIRED_NOTICE_WINDOW_DAYS',
            'ZENX_QUOTE_REPORT_AGING_DAYS', 'ZENX_QUOTE_PALLET_RIDER_MAX_LB',
            'ZENX_QUOTE_TRANSITION_CATEGORY_WORD',
      'ZENX_QUOTE_REMINDER_DIGEST', 'ZENX_QUOTE_REMINDER_DIGEST_EMAIL',
      'ZENX_QUOTE_REMINDER_FROM_NAME'],
  'advanced' => []],
 ['id' => 'email', 'title' => '6. Email & expiry', 'open' => false,
  'help' => 'How long a sent quote stays valid, who gets emailed, and who may request a quote.',
  'fields' => ['ZENX_QUOTE_DEFAULT_EXPIRY_DAYS', 'ZENX_QUOTE_EMAIL_CUSTOMER',
      'ZENX_QUOTE_EMAIL_ADMIN', 'ZENX_QUOTE_ADMIN_EMAIL', 'ZENX_QUOTE_ALLOW_GUEST',
      'ZENX_QUOTE_REQUIRE_PHONE', 'ZENX_QUOTE_REQUIRE_FULL_NAME',
      'ZENX_QUOTE_REQUIRE_DELIVERY_ADDRESS',
      'ZENX_QUOTE_REQUEST_LIMIT_PER_HOUR', 'ZENX_QUOTE_LINK_EXPIRY_DAYS'],
  'advanced' => []],
 ['id' => 'area', 'title' => '7. Area quoting & admin shipping', 'open' => false,
  'help' => 'Square-foot quoting for area products, plus the admin fulfillment types, live rating panel and vendor pickup suggestions.',
  'fields' => ['ZENX_QUOTE_AREA_ENABLED', 'ZENX_QUOTE_AREA_WASTE_PERCENT',
      'ZENX_QUOTE_AREA_PRICE_BASIS', 'ZENX_QUOTE_RATING_ENABLED',
      'ZENX_QUOTE_RATING_DEFAULT_STATE'],
  'advanced' => ['ZENX_QUOTE_AREA_CATEGORIES', 'ZENX_QUOTE_FULFILLMENT_TYPES',
      'ZENX_QUOTE_VENDOR_PICKUP_LOCATIONS', 'ZENX_QUOTE_PALLET_RIDER_MAX_LB',
      'ZENX_QUOTE_TRANSITION_CATEGORY_WORD']],
 ['id' => 'barrier', 'title' => '8. Vapor barrier (Visqueen)', 'open' => false,
  'help' => 'Add / already-have / opt-out choice on click-lock flooring quotes. Set the barrier product, roll coverage and trigger categories, then turn it on.',
  'fields' => ['ZENX_QUOTE_BARRIER_ENABLED', 'ZENX_QUOTE_BARRIER_LABEL',
      'ZENX_QUOTE_BARRIER_PRODUCT_MODEL', 'ZENX_QUOTE_BARRIER_COVERAGE_SQFT',
      'ZENX_QUOTE_BARRIER_TRIGGER_CATEGORIES', 'ZENX_QUOTE_BARRIER_REQUIRE_CHOICE'],
  'advanced' => ['ZENX_QUOTE_BARRIER_PRODUCT_ID', 'ZENX_QUOTE_BARRIER_EXCLUDE_CATEGORY_NAMES',
      'ZENX_QUOTE_BARRIER_PRODUCT_IDS', 'ZENX_QUOTE_BARRIER_HIGH_MOISTURE_STATES']],
 ['id' => 'adminlist', 'title' => '9. Admin list & archive', 'open' => false,
  'help' => 'Quotes per page, and when finished quotes move from the Working list to the Archived tab (nothing is ever deleted by archiving).',
  'fields' => ['ZENX_QUOTE_LIST_PER_PAGE', 'ZENX_QUOTE_ARCHIVE_AFTER_DAYS'],
  'advanced' => []],
];
// Trade-specific settings only front-and-center for shops using
// the flooring questionnaire; other shops find them under
// Advanced (search still finds every setting).
if (!ZenxQuoteManager::flooringFormInUse()) {
    $zqTradeKeys = ['ZENX_QUOTE_QUESTIONNAIRE_ASK_SIZE',
        'ZENX_QUOTE_QUESTIONNAIRE_ASK_CURRENT_FLOOR',
        'ZENX_QUOTE_QUESTIONNAIRE_ASK_INSTALL',
        'ZENX_QUOTE_INSTALL_SERVICE_AREA',
        'ZENX_QUOTE_QUESTIONNAIRE_ASK_STAIRS',
        'ZENX_QUOTE_QUESTIONNAIRE_ASK_TRANSITIONS',
        'ZENX_QUOTE_QUESTIONNAIRE_ASK_ADDONS', 'ZENX_QUOTE_ADDON_QUESTIONS'];
    foreach ($zqSections as &$zqSectionRef) {
        if ($zqSectionRef['id'] === 'popup') {
            $zqSectionRef['advanced'] = array_merge($zqSectionRef['advanced'],
                array_values(array_intersect($zqSectionRef['fields'], $zqTradeKeys)));
            $zqSectionRef['fields'] = array_values(array_diff(
                $zqSectionRef['fields'], $zqTradeKeys));
        } elseif (in_array($zqSectionRef['id'], ['area', 'barrier'], true)) {
            $zqSectionRef['advanced'] = array_merge($zqSectionRef['advanced'],
                $zqSectionRef['fields']);
            $zqSectionRef['fields'] = [];
            $zqSectionRef['help'] .= ' (Flooring shops: these live under Advanced until the flooring questionnaire, area quoting or the vapor-barrier choice is in use.)';
        }
    }
    unset($zqSectionRef);
}
$zqPlaced = [];
foreach ($zqSections as $zqSection) {
    foreach (array_merge($zqSection['fields'], $zqSection['advanced']) as $zqKey) $zqPlaced[$zqKey] = true;
}
$zqLeftover = array_values(array_diff(array_keys($fields), array_keys($zqPlaced)));
if ($zqLeftover !== []) {
    $zqSections[] = ['id' => 'other', 'title' => 'Other settings', 'open' => false,
        'help' => 'Settings not grouped above yet.', 'fields' => $zqLeftover, 'advanced' => []];
}
$zqRenderField = static function ($key) use ($fields, $selects, $settings, $zqDefaults, $zqHelp) {
    [$label, $type] = $fields[$key];
    $val = $settings[$key] ?? '';
    $id = 'zq-set-' . $key;
    $search = strtolower($label . ' ' . $key . ' ' . ($zqHelp[$key] ?? '') . ' ' . ($zqDefaults[$key] ?? ''));
    echo '<div class="zq-set-row" data-search="' . zq_e($search) . '">';
    echo '<div class="zq-set-label"><label for="' . $id . '">' . zq_e($label) . '</label>';
    if (!empty($zqHelp[$key])) echo '<small class="zq-set-help">' . zq_e($zqHelp[$key]) . '</small>';
    echo '<small class="zq-set-key">' . zq_e($key) . '</small></div>';
    echo '<div class="zq-set-field">';
    if ($type === 'bool') {
        echo '<select id="' . $id . '" name="' . $key . '" class="form-control"><option value="true"' . ($val === 'true' ? ' selected' : '') . '>Yes</option>'
            . '<option value="false"' . ($val !== 'true' ? ' selected' : '') . '>No</option></select>';
    } elseif (isset($selects[$type])) {
        echo '<select id="' . $id . '" name="' . $key . '" class="form-control">';
        foreach ($selects[$type] as $v => $t) {
            echo '<option value="' . $v . '"' . ($val === $v ? ' selected' : '') . '>' . $t . '</option>';
        }
        echo '</select>';
    } elseif ($type === 'area') {
        echo '<textarea id="' . $id . '" name="' . $key . '" class="form-control" rows="3">' . zq_e($val) . '</textarea>';
    } else {
        echo '<input type="text" id="' . $id . '" name="' . $key . '" class="form-control" value="' . zq_e($val) . '">';
    }
    if (isset($zqDefaults[$key])) {
        echo '<small class="zq-set-default">Default: ' . zq_e($zqDefaults[$key]) . '</small>';
    }
    echo '</div></div>';
};
foreach ($zqSections as $zqSection) {
    $zqCount = count($zqSection['fields']) + count($zqSection['advanced']);
    echo '<details class="zq-set-section" id="zq-set-section-' . $zqSection['id'] . '"'
        . (!empty($zqSection['open']) ? ' open' : '') . '>';
    echo '<summary><span class="zq-set-title">' . zq_e($zqSection['title']) . '</span>'
        . '<span class="zq-set-badge">' . $zqCount . ' setting' . ($zqCount === 1 ? '' : 's') . '</span>'
        . '<span class="zq-set-section-help">' . zq_e($zqSection['help']) . '</span></summary>';
    echo '<div class="zq-set-body">';
    if ($zqSection['id'] === 'popup') {
        echo '<p class="zq-set-note">Looking for the questions themselves? Build them in the '
            . '<a href="' . zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=form')) . '">Form builder</a>'
            . ' tab — add, edit, reorder and switch questions there. The toggles below only seed a form that has not been saved yet.</p>';
    }
    if ($zqSection['id'] === 'reminders') {
        echo '<p class="zq-set-note">See exactly what would send right now, run the reminder check, or open the '
            . '<a href="' . zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'status=followup')) . '">Needs follow-up list</a>'
            . ' in the <a href="#zq-reminders-preview">Reminders preview &amp; run</a> panel below the Save bar.</p>';
    }
    foreach ($zqSection['fields'] as $zqKey) $zqRenderField($zqKey);
    if ($zqSection['advanced'] !== []) {
        echo '<details class="zq-set-advanced"><summary>Advanced — rarely changed ('
            . count($zqSection['advanced']) . ')</summary><div class="zq-set-body">';
        foreach ($zqSection['advanced'] as $zqKey) $zqRenderField($zqKey);
        echo '</div></details>';
    }
    echo '</div></details>';
}
?>
<div class="zq-set-savebar" id="zqSettingsSaveBar">
  <span class="zq-set-dirty" id="zqSettingsDirty">No unsaved changes</span>
  <button type="submit" class="btn btn-primary" id="zqSettingsSave">Save settings</button>
</div>
</form>
<?php $zqPreview = ZenxQuoteManager::previewReminders(); ?>
<div class="zq-set-preview" id="zq-reminders-preview">
<h4>Reminders preview &amp; run</h4>
<p>Mode: <strong><?php echo zq_e(ZenxQuoteManager::reminderModeLabel($zqPreview['mode'])); ?></strong>
&middot; Schedule: <strong><?php echo $zqPreview['thresholds'] !== []
    ? zq_e(implode(', ', $zqPreview['thresholds'])) . ' day(s) before expiry' : 'none'; ?></strong>
&middot; Expired notice: <strong><?php echo $zqPreview['expired_notice'] ? 'on' : 'off'; ?></strong>
&middot; Digest: <strong><?php echo $zqPreview['digest_enabled']
    ? 'on, to ' . zq_e($zqPreview['digest_email']) : 'off'; ?></strong>
&middot; Last daily check: <strong><?php echo zq_e($zqPreview['last_run'] !== '' ? $zqPreview['last_run'] : 'never'); ?></strong>
&middot; Digest last sent: <strong><?php echo zq_e($zqPreview['digest_last'] !== '' ? $zqPreview['digest_last'] : 'never'); ?></strong></p>
<p><small>The daily check runs by itself the first time this quotes page is opened each day
(Auto mode), or from the optional cron script at a set time (see INSTRUCTIONS). Preview shows
exactly what would send right now, without sending anything.</small></p>
<p>
<a class="btn btn-default zq-set-btn" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=settings&preview=1')); ?>">Preview reminders</a>
<?php echo zen_draw_form('zq_reminders_run', FILENAME_ZENX_QUOTES, 'action=reminders', 'post', 'style="display:inline"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('return', 'settings'); ?>
<button type="submit" class="btn btn-primary"
 onclick="return confirm('Run the reminder check now? In Auto mode this emails due customer reminders, expired notices and today\'s digest if it has not gone yet.')">Run reminders now</button>
</form>
<a class="btn btn-default zq-set-btn" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'status=followup')); ?>">Needs follow-up list (<?php echo (int)$report['followup']; ?>)</a>
</p>
<?php if (!empty($_GET['preview'])) { ?>
<div class="card" style="background:#f8fafc">
<h4>Preview — nothing has been sent</h4>
<p><strong><?php echo count($zqPreview['due']); ?></strong> customer reminder(s) due now
<?php if ($zqPreview['mode'] !== 'auto') { ?>(mode is <?php echo zq_e(ZenxQuoteManager::reminderModeLabel($zqPreview['mode'])); ?>, so these would <strong>not</strong> send automatically)<?php } ?>:</p>
<?php if ($zqPreview['due'] !== []) { ?><ul>
<?php foreach ($zqPreview['due'] as $zqDue) { ?>
<li><?php echo zq_e($zqDue['quote']['quote_number']); ?> — <?php echo zq_e($zqDue['quote']['customer_name']); ?>
&lt;<?php echo zq_e($zqDue['quote']['customer_email']); ?>&gt; — <?php echo (int)$zqDue['threshold_days']; ?>-day reminder,
valid until <?php echo zq_e(date('M j, Y', strtotime((string)$zqDue['quote']['expiry_date']))); ?></li>
<?php } ?></ul><?php } ?>
<p><strong><?php echo count($zqPreview['expired_notices']); ?></strong> expired notice(s) due,
<strong><?php echo count($zqPreview['past_expiry']); ?></strong> quote(s) past expiry to mark Expired,
<strong><?php echo count($zqPreview['follow_up']); ?></strong> quote(s) need follow-up.</p>
<?php if ($zqPreview['follow_up'] !== []) { ?>
<p><strong>Digest preview</strong> (to <?php echo zq_e($zqPreview['digest_email']); ?>):<br>
<em><?php echo zq_e($zqPreview['digest_subject']); ?></em></p>
<pre style="white-space:pre-wrap"><?php echo zq_e($zqPreview['digest_body']); ?></pre>
<?php } ?>
<?php if ($zqPreview['sample_email'] !== null) { ?>
<p><strong>Sample customer email:</strong><br><em><?php echo zq_e($zqPreview['sample_email'][0]); ?></em></p>
<pre style="white-space:pre-wrap"><?php echo zq_e($zqPreview['sample_email'][1]); ?></pre>
<?php } ?>
</div>
<?php } ?>
</div>
</div>
<script>
(function () {
  var form = document.getElementById('zqSettingsForm');
  if (!form) return;
  var search = document.getElementById('zqSettingsSearch');
  var count = document.getElementById('zqSettingsCount');
  var noResults = document.getElementById('zqSettingsNoResults');
  var dirtyLabel = document.getElementById('zqSettingsDirty');
  var saveBar = document.getElementById('zqSettingsSaveBar');
  var sections = Array.prototype.slice.call(form.querySelectorAll('.zq-set-section'));
  var initialOpen = sections.map(function (s) { return s.open; });
  var advanced = Array.prototype.slice.call(form.querySelectorAll('.zq-set-advanced'));

  // --- search: filter rows across sections, auto-expand matches ---
  function applySearch() {
    var q = (search.value || '').trim().toLowerCase();
    var terms = q === '' ? [] : q.split(/\s+/);
    var matches = 0;
    sections.forEach(function (section, i) {
      var sectionMatches = 0;
      section.querySelectorAll('.zq-set-row').forEach(function (row) {
        var hay = row.getAttribute('data-search') || '';
        var show = terms.every(function (t) { return hay.indexOf(t) !== -1; });
        row.style.display = show ? '' : 'none';
        if (show) { sectionMatches++; matches++; }
      });
      section.style.display = sectionMatches > 0 ? '' : 'none';
      if (terms.length > 0) {
        if (sectionMatches > 0) section.open = true;
      } else {
        section.open = initialOpen[i];
      }
    });
    advanced.forEach(function (block) {
      var visible = 0;
      block.querySelectorAll('.zq-set-row').forEach(function (row) {
        if (row.style.display !== 'none') visible++;
      });
      block.style.display = visible > 0 ? '' : 'none';
      if (terms.length > 0 && visible > 0) block.open = true;
      if (terms.length === 0) block.open = false;
    });
    count.textContent = terms.length === 0 ? '' :
      matches + (matches === 1 ? ' setting matches' : ' settings match');
    noResults.hidden = !(terms.length > 0 && matches === 0);
  }
  if (search) {
    search.addEventListener('input', applySearch);
    search.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') e.preventDefault();
    });
  }
  var expand = document.getElementById('zqSettingsExpand');
  var collapse = document.getElementById('zqSettingsCollapse');
  if (expand) expand.addEventListener('click', function () {
    sections.forEach(function (s) { s.open = true; });
    advanced.forEach(function (b) { b.open = true; });
  });
  if (collapse) collapse.addEventListener('click', function () {
    sections.forEach(function (s) { s.open = false; });
    advanced.forEach(function (b) { b.open = false; });
  });

  // --- unsaved-changes warning + sticky save bar state ---
  var inputs = Array.prototype.slice.call(
    form.querySelectorAll('[name^="ZENX_QUOTE_"]'));
  var initial = inputs.map(function (el) { return el.value; });
  var submitting = false;
  function isDirty() {
    return inputs.some(function (el, i) { return el.value !== initial[i]; });
  }
  function refreshDirty() {
    var dirty = isDirty();
    dirtyLabel.textContent = dirty ? 'Unsaved changes — press Save settings' : 'No unsaved changes';
    saveBar.classList.toggle('zq-set-dirty-on', dirty);
  }
  inputs.forEach(function (el) {
    el.addEventListener('input', refreshDirty);
    el.addEventListener('change', refreshDirty);
  });
  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) {
    if (!submitting && isDirty()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });
  refreshDirty();
})();
</script>


<?php } elseif ($action === 'reports') { ?>
<div class="card"><h3>Quote reports</h3>
<p>Quotes sent: <strong><?php echo (int)array_sum(array_map(static fn($s) => $s['c'], array_intersect_key($report['by_status'], array_flip(['sent','viewed','accepted','converted','declined','expired'])))); ?></strong>
&middot; Sent value: <strong><?php echo zq_e(ZenxQuoteManager::money($report['sent_value'])); ?></strong>
&middot; Won value: <strong><?php echo zq_e(ZenxQuoteManager::money($report['won_value'])); ?></strong>
&middot; Win rate: <strong><?php echo zq_e($report['win_rate']); ?>%</strong>
&middot; New/draft older than <?php echo (int)$reportAgingDays; ?> days: <strong><?php echo (int)$report['aging']; ?></strong></p>
<table class="table"><thead><tr><th>Status</th><th>Quotes</th><th>Value</th></tr></thead><tbody>
<?php foreach (ZenxQuoteManager::statuses() as $s => $label) { ?>
<tr><td><?php echo zq_e($label); ?></td><td><?php echo (int)($report['by_status'][$s]['c'] ?? 0); ?></td>
<td><?php echo zq_e(ZenxQuoteManager::money($report['by_status'][$s]['v'] ?? 0)); ?></td></tr>
<?php } ?>
</tbody></table>
<h4>Most quoted items</h4>
<table class="table"><thead><tr><th>Item</th><th>Model</th><th>Times quoted</th><th>Qty</th></tr></thead><tbody>
<?php foreach ($report['top_products'] as $tp) { ?>
<tr><td><?php echo zq_e($tp['products_name']); ?></td><td><?php echo zq_e($tp['products_model']); ?></td>
<td><?php echo (int)$tp['c']; ?></td><td><?php echo zq_e(ZenxQuoteManager::qty($tp['q'])); ?></td></tr>
<?php } ?>
</tbody></table></div>

<?php } elseif ($action === 'new') { ?>
<div class="card"><h3>New quote</h3>
<p>Creates a draft you can price and send. Start typing in <strong>Item</strong> or <strong>Model</strong>
and pick from the catalog list that drops down — name, model, price, coverage and the product link fill
in for you. Or type a free-text custom item and your own price; that still works exactly as before.</p>
<?php echo zen_draw_form('zq_create', FILENAME_ZENX_QUOTES, 'action=create', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="grid">
<div><label>Customer name *</label><input type="text" name="customer_name" class="form-control" required></div>
<div><label>Customer email *</label><input type="email" name="customer_email" class="form-control" required></div>
<div><label>Phone</label><input type="text" name="customer_phone" class="form-control"></div>
<div><label>Company</label><input type="text" name="customer_company" class="form-control"></div>
<div><label>Fulfillment</label><select name="fulfillment" class="form-control">
<option value="either">Either / not set yet</option>
<?php foreach (ZenxQuoteManager::fulfillmentTypes() as $zqType => $zqTypeLabel) { ?>
<option value="<?php echo zq_e($zqType); ?>"><?php echo zq_e($zqTypeLabel); ?></option>
<?php } ?></select></div>
<div><label>Destination town</label><input type="text" name="zq_rate_dest_city" id="zq-new-dest-city" class="form-control" placeholder="Ship-to town"></div>
<div><label>Destination state</label><?php echo zq_state_select('zq_rate_dest_state', '', 'zq-new-dest-state'); ?></div>
<div><label>Destination ZIP</label><input type="text" name="zq_rate_dest_zip" id="zq-new-dest-zip" class="form-control" inputmode="numeric" placeholder="State fills from ZIP">
<small id="zq-new-dest-hint" aria-live="polite"></small></div>
<div><label>Destination street address (optional)</label><input type="text" name="zq_rate_dest_address" class="form-control"></div>
<div><label>Tax choice</label>
<select name="zq_tax_choice" id="zq-new-tax-choice" class="form-control"
 data-home-state="<?php echo zq_e(ZenxQuoteRater::homeState()); ?>">
<option value="auto" selected>Auto from destination state<?php echo ZenxQuoteRater::homeState() !== '' ? ' (' . zq_e(ZenxQuoteRater::homeState()) . ' = tax, out of state = exempt)' : ''; ?></option>
<option value="charge">Charge tax</option>
<option value="exempt">Tax exempt</option>
</select><small id="zq-new-tax-note" aria-live="polite"></small></div>
</div>
<input type="hidden" name="line_taxable_present" value="1">
<table class="table" style="margin-top:14px"><thead><tr><th>Item</th><th>Model</th><th>Qty / Cartons</th><th>Area sq ft (flooring)</th><th>Waste %</th><th>Unit price</th><th title="Untick for labor/installation lines so auto tax excludes them">Taxable?</th><th title="Shown to the customer on the quote, email and PDF. Staff-only notes go in Internal notes below.">Customer note</th></tr></thead><tbody>
<?php for ($i = 0; $i < 5; $i++) { ?>
<tr data-zq-carton-lb="0" data-zq-per-sqft-lb="0" data-zq-each-lb="0" data-zq-coverage-fallback="0"><td><input type="text" name="line_name[]" class="form-control" autocomplete="off" placeholder="Start typing to search…">
<input type="hidden" name="line_products_id[]" value="0">
<input type="hidden" name="line_coverage[]" value="">
<input type="hidden" name="line_unit_basis[]" value="each">
<input type="hidden" name="line_attributes[]" value="">
<small class="zq-line-link"></small></td>
<td><input type="text" name="line_model[]" class="form-control" autocomplete="off" placeholder="…or by model"></td>
<td><input type="number" name="line_qty[]" step="any" min="0" class="form-control" value="1"></td>
<td><input type="number" name="line_area[]" step="any" min="0" class="form-control" placeholder="e.g. 500"></td>
<td><input type="number" name="line_waste[]" step="any" min="0" max="50" class="form-control" placeholder="5"></td>
<td><input type="number" name="line_price[]" step="any" min="0" class="form-control"></td>
<td class="zq-taxable-cell"><input type="checkbox" name="line_taxable[<?php echo $i; ?>]" value="1" checked aria-label="Taxable line">
<br><label style="font-weight:normal"><small>Service?</small><br>
<select name="line_service[<?php echo $i; ?>]" class="form-control" aria-label="Service line choice">
<option value="" selected>Auto</option><option value="1">Service</option><option value="0">Goods</option>
</select></label></td>
<td><input type="text" name="line_note[]" class="form-control"></td></tr>
<?php } ?>
</tbody></table>
<p class="zq-noprint"><button type="button" class="btn btn-default zq-add-item">+ Add another item</button></p>
<p class="zq-qty-totals" aria-live="polite" style="display:none"></p>
<p><small>Untick <strong>Taxable?</strong> on labor/installation lines so auto tax excludes them — a line named like labor unticks itself.</small></p>
<div class="grid" style="margin-top:14px">
<?php $zqNewQuote = ['status' => 'draft', 'tax_amount' => 0, 'tax_exempt' => 0,
    'tax_override' => 0, 'shipping_amount' => 0, 'discount_amount' => 0,
    'deposit_percent' => 0, 'deposit_override' => 0, 'payment_method' => '',
    'questionnaire' => ''];
zq_tax_controls($zqNewQuote, ZenxQuoteManager::totals($zqNewQuote, []), true); ?>
</div>
<label>Customer notes</label><textarea name="notes" class="form-control" rows="3"></textarea>
<p style="margin-top:14px"><button type="submit" class="btn btn-primary">Create draft quote</button></p>
</form></div>

<?php } elseif ($action === 'email_preview' && $detail) { $q = $detail;
$zqPreviewQuote = $q;
$zqPreviewQuote['status'] = 'sent';
[$zqSubject, $zqBody, $zqAttachments, $zqHtml] = ZenxQuoteManager::sentQuoteEmail($zqPreviewQuote);
$zqEmailOk = (bool)filter_var(trim((string)$q['customer_email']), FILTER_VALIDATE_EMAIL); ?>
<div class="card">
<h2>Preview email — quote <?php echo zq_e($q['quote_number']); ?></h2>
<p>Nothing has been sent yet. This is the exact email
<strong><?php echo zq_e($q['customer_name']); ?> &lt;<?php echo zq_e($q['customer_email']); ?>&gt;</strong>
will get<?php if ($zqAttachments !== []) { ?>, with
<strong><?php echo zq_e(implode(', ', array_column($zqAttachments, 'name'))); ?></strong> attached<?php } ?>.</p>
<?php if (!$zqEmailOk) { ?><p><strong>This quote has no valid customer email address — fix it on the quote before sending.</strong></p><?php } ?>
<p><label>Subject</label><input type="text" class="form-control" readonly value="<?php echo zq_e($zqSubject); ?>"></p>
<p><label>Email (branded HTML, exactly as the customer sees it)</label>
<iframe title="Quote email preview" sandbox="" srcdoc="<?php echo zq_e($zqHtml); ?>" style="width:100%;height:640px;border:1px solid #cbd5e1;border-radius:8px;background:#fff"></iframe></p>
<p><label>Plain-text part</label>
<textarea class="form-control" rows="18" readonly><?php echo zq_e($zqBody); ?></textarea></p>
<?php echo zen_draw_form('zq_email_preview', FILENAME_ZENX_QUOTES, 'action=send_preview&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>
<p style="margin-top:14px">
<?php if ($zqEmailOk) { ?><button type="submit" class="btn btn-primary">Confirm — send quote email</button><?php } ?>
<a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$q['quote_id'])); ?>">Cancel, back to quote</a>
</p>
</form>
</div>

<?php } elseif ($action === 'payment_form' && $detail) { $q = $detail;
$zqKind = (($_GET['kind'] ?? '') === 'credit_card') ? 'credit_card' : 'check';
[$zqSubject, $zqBody, $zqFile, $zqHtml] = ZenxQuoteManager::paymentFormEmail($q, $zqKind);
$zqFormLabel = $zqKind === 'credit_card' ? 'Credit Card Authorization' : 'Check Authorization'; ?>
<div class="card">
<h2>Send <?php echo zq_e($zqFormLabel); ?> form — quote <?php echo zq_e($q['quote_number']); ?></h2>
<p>Nothing has been sent yet. This is the exact email
<strong><?php echo zq_e($q['customer_name']); ?> &lt;<?php echo zq_e($q['customer_email']); ?>&gt;</strong>
will get, with <strong><?php echo zq_e($zqFile); ?></strong> attached
(quote number and amount filled in; bank/card fields blank for the customer to complete and sign).</p>
<p><label>Subject</label><input type="text" class="form-control" readonly value="<?php echo zq_e($zqSubject); ?>"></p>
<p><label>Email (branded HTML, exactly as the customer sees it)</label>
<iframe title="Payment form email preview" sandbox="" srcdoc="<?php echo zq_e($zqHtml); ?>" style="width:100%;height:560px;border:1px solid #cbd5e1;border-radius:8px;background:#fff"></iframe></p>
<p><label>Plain-text part</label>
<textarea class="form-control" rows="14" readonly><?php echo zq_e($zqBody); ?></textarea></p>
<?php echo zen_draw_form('zq_payment_form', FILENAME_ZENX_QUOTES, 'action=payment_form_send&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']);
echo zen_draw_hidden_field('kind', $zqKind); ?>
<p><label>Add a short note (optional, added near the end of the email)</label>
<textarea name="payment_form_note" class="form-control" rows="2"></textarea></p>
<p style="margin-top:14px">
<button type="submit" class="btn btn-primary">Confirm — send form email</button>
<a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$q['quote_id'])); ?>">Cancel, back to quote</a>
</p>
</form>
</div>

<?php } elseif ($action === 'detail' && $detail) { $q = $detail; $t = ZenxQuoteManager::totals($q, $detailItems);
$zqPairs = ZenxQuoteManager::questionnairePairs($q);
$zqSource = ZenxQuoteManager::quoteSource($q);
$zqPhoto = ZenxQuoteManager::photoUrl($q); ?>
<div class="card">
<div class="zq-detail-head">
<h2>Quote <?php echo zq_e($q['quote_number']); ?></h2>
<span class="badge zq-badge-<?php echo zq_e($q['status']); ?>"><?php echo zq_e(ZenxQuoteManager::statusLabel((string)$q['status'])); ?></span>
<span class="badge zq-badge-source"><?php echo zq_e($zqSource['label']); ?></span>
<span class="badge zq-badge-fulfill"><?php echo zq_e(ZenxQuoteManager::fulfillmentLabel($q)); ?></span>
<?php if ($zqPhoto !== '') { ?><span class="badge zq-badge-photo">Photo attached</span><?php } ?>
<?php if (!empty($q['tax_exempt'])) { ?><span class="badge zq-badge-exempt">Tax exempt ✓</span><?php } ?>
<?php if ((int)$q['orders_id'] > 0) { ?><span class="badge">Order #<?php echo (int)$q['orders_id']; ?></span><?php } ?>
<span class="zq-noprint" style="margin-left:auto">
<a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES)); ?>">&larr; All quotes</a>
<button type="button" class="btn btn-default" onclick="window.print()">Print quote</button>
</span>
</div>
<p class="zq-sub">Received <?php echo zq_e(date('M j, Y g:i A', strtotime((string)$q['date_added']))); ?>
<?php if (!empty($q['sent_date'])) { ?> &middot; Sent <?php echo zq_e(date('M j, Y g:i A', strtotime((string)$q['sent_date']))); ?><?php } ?>
<?php if (!empty($q['viewed_date'])) { ?> &middot; Viewed <?php echo zq_e(date('M j, Y g:i A', strtotime((string)$q['viewed_date']))); ?><?php } ?>
<?php if (trim((string)($q['expiry_date'] ?? '')) !== '' && $q['expiry_date'] !== '0000-00-00') { ?>
 &middot; Valid until <?php echo zq_e(date('M j, Y', strtotime((string)$q['expiry_date']))); ?><?php } ?></p>
<p class="zq-noprint"><label>Customer link (pay link, no login needed)</label>
<input type="text" class="form-control" readonly value="<?php echo zq_e(ZenxQuoteManager::plainUrl($q)); ?>"
 onclick="this.select()"></p>
</div>

<?php echo zen_draw_form('zq_detail', FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>

<div class="card"><h3>Customer</h3>
<p class="zq-noprint">
<?php if (trim((string)$q['customer_phone']) !== '') { ?><a class="btn btn-default btn-sm" href="tel:<?php echo zq_e(preg_replace('/[^0-9+]/', '', (string)$q['customer_phone'])); ?>">Call <?php echo zq_e($q['customer_phone']); ?></a> <?php } ?>
<a class="btn btn-default btn-sm" href="mailto:<?php echo zq_e($q['customer_email']); ?>">Email <?php echo zq_e($q['customer_email']); ?></a>
<?php if ((int)$q['customers_id'] > 0) { ?>
<a class="btn btn-default btn-sm" href="<?php echo zq_url(zen_href_link(FILENAME_CUSTOMERS, 'cID=' . (int)$q['customers_id'] . '&action=edit')); ?>">Customer account #<?php echo (int)$q['customers_id']; ?></a>
<?php } else { ?><span class="badge">Guest request</span><?php } ?>
</p>
<div class="grid">
<div><label>Customer name</label><input type="text" name="customer_name" class="form-control" value="<?php echo zq_e($q['customer_name']); ?>"></div>
<div><label>Customer email</label><input type="email" name="customer_email" class="form-control" value="<?php echo zq_e($q['customer_email']); ?>"></div>
<div><label>Phone</label><input type="text" name="customer_phone" class="form-control" value="<?php echo zq_e($q['customer_phone']); ?>"></div>
<div><label>Company</label><input type="text" name="customer_company" class="form-control" value="<?php echo zq_e($q['customer_company']); ?>"></div>
<div><label>Valid until</label><input type="date" name="expiry_date" class="form-control"
 value="<?php echo zq_e($q['expiry_date'] !== '0000-00-00' ? $q['expiry_date'] : ''); ?>"></div>
</div>
</div>

<div class="zq-two-col">
<div class="card"><h3>Job answers</h3>
<?php if ($zqPairs !== []) { ?>
<dl class="zq-answers">
<?php foreach ($zqPairs as $zqPair) { ?>
<dt><?php echo zq_e($zqPair['label']); ?></dt><dd><?php echo nl2br(zq_e($zqPair['value'])); ?></dd>
<?php } ?>
</dl>
<p><small>Quantities are the customer's estimate — confirm pricing and quantities before sending the quote.</small></p>
<?php $zqTransitions = ZenxQuoteManager::transitionRequests($q);
if ($zqTransitions !== []) { ?>
<p class="zq-noprint"><button type="submit" class="btn btn-default btn-sm"
 formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=add_transitions&quote_id=' . (int)$q['quote_id'])); ?>">Add matched moldings to items</button>
<small>Matches each transition type to the molding in this flooring's collection/color at catalog price. Already-listed moldings are not duplicated; anything ambiguous is reported for a hand pick by model.</small></p>
<?php } ?>
<?php } else { ?>
<p>No questionnaire answers on this quote<?php echo $zqSource['key'] === 'cart' ? ' — it came in from the cart' : ($zqSource['key'] === 'admin' ? ' — it was created in admin' : ' — it came through the full quote form'); ?>.</p>
<?php } ?>
<?php if (!empty($q['needed_by']) && $q['needed_by'] !== '0000-00-00') { ?>
<p><strong>Needed by:</strong> <?php echo zq_e(date('M j, Y', strtotime((string)$q['needed_by']))); ?></p><?php } ?>
<?php if (trim((string)$q['customer_notes']) !== '') { ?>
<p><strong>Customer notes:</strong><br><?php echo nl2br(zq_e($q['customer_notes'])); ?></p><?php } ?>
</div>

<div class="card"><h3>Photo</h3>
<?php if ($zqPhoto !== '') { ?>
<p><?php if (trim((string)($q['photo_name'] ?? '')) !== '') { ?><span class="zq-sub"><?php echo zq_e($q['photo_name']); ?></span><?php } ?>
<a href="<?php echo zq_url($zqPhoto); ?>" target="_blank" rel="noopener"><img class="zq-photo" src="<?php echo zq_url($zqPhoto); ?>" alt="Customer room photo"></a><br>
<small class="zq-noprint">Click the photo to open it full size.</small></p>
<?php } else { ?><p>No photo attached to this request.</p><?php } ?>
</div>
</div>

<?php
$zqFulfillment = ZenxQuoteManager::normalizeFulfillment($q['fulfillment'] ?? 'either');
$zqRateType = in_array($zqFulfillment, ['ship_parcel', 'ship_freight'], true)
    ? $zqFulfillment : 'ship_freight';
$zqDefaults = ZenxQuoteRater::defaults($q, $detailItems, $zqRateType);
$zqEliteOk = ZenxQuoteRater::eliteAvailable();
$zqVendorLocations = array_values(array_filter(array_map('trim',
    preg_split('/\r\n|\r|\n/', ZenxQuoteManager::cfg('VENDOR_PICKUP_LOCATIONS', '')))));
$zqLocationValue = trim((string)($q['fulfillment_location'] ?? ''));
if ($zqLocationValue === '') $zqLocationValue = $zqDefaults['vendor_pickup_suggestion'];
?>
<div class="card" id="zq-fulfillment-card"><h3>Fulfillment &amp; shipping</h3>
<div class="grid">
<div><label>How does the customer get it?</label>
<select name="fulfillment" id="zq-fulfillment" class="form-control">
<option value="either"<?php echo $zqFulfillment === 'either' ? ' selected' : ''; ?>>Either / not set yet</option>
<?php foreach (ZenxQuoteManager::fulfillmentTypes() as $zqType => $zqTypeLabel) { ?>
<option value="<?php echo zq_e($zqType); ?>"<?php echo $zqFulfillment === $zqType ? ' selected' : ''; ?>><?php echo zq_e($zqTypeLabel); ?></option>
<?php } ?></select>
<small>Preselected from the customer's popup answer. Pick
<strong>Ship parcel</strong> or <strong>Ship freight</strong> and the
rating panel opens right here.</small></div>
<div><label id="zq-shipping-amount-label">Shipping / delivery amount</label>
<input type="number" name="shipping_amount" id="zq-shipping-amount" step="any" min="0"
 class="form-control" value="<?php echo zq_e($q['shipping_amount']); ?>">
<small>Always editable by hand — picking a rate below only fills this in.</small></div>
<div><label>Shipping / fee label (shown to customer)</label>
<input type="text" name="shipping_label" class="form-control" maxlength="128"
 value="<?php echo zq_e($q['shipping_label'] ?? ''); ?>"
 placeholder="Blank = automatic, e.g. Drop fee, Cabinet shipping">
<small>What the amount above is called on the quote, email and PDF. Blank uses the fulfillment type (Shipping, Freight shipping, Local delivery...).</small></div>
<div data-zq-show="ship_parcel ship_freight"><label>Carrier / service (shown to customer)</label>
<input type="text" name="shipping_carrier" id="zq-shipping-carrier" class="form-control"
 maxlength="128" value="<?php echo zq_e($q['shipping_carrier'] ?? ''); ?>"
 placeholder="Filled when you pick a rate, or type your own"></div>
<div data-zq-show="vendor_pickup"><label>Vendor pickup location (shown to customer)</label>
<input type="text" name="fulfillment_location" class="form-control" maxlength="255"
 list="zq-vendor-locations" value="<?php echo zq_e($zqLocationValue); ?>"
 placeholder="e.g. Vendor name — town, state ZIP">
<?php if ($zqVendorLocations !== []) { ?>
<datalist id="zq-vendor-locations">
<?php foreach ($zqVendorLocations as $zqVendorLocation) { ?>
<option value="<?php echo zq_e($zqVendorLocation); ?>"></option>
<?php } ?></datalist>
<?php } ?>
<?php if ($zqDefaults['vendor_pickup_suggestion'] !== '') { ?>
<small>Suggested from the items' vendor pickup method — check it before sending.</small>
<?php } ?></div>
<div data-zq-show="local_delivery job_site pickup either"><label>Delivery / installation note (shown to customer, optional)</label>
<input type="text" name="fulfillment_note" class="form-control" maxlength="255"
 value="<?php echo zq_e($q['fulfillment_note'] ?? ''); ?>"
 placeholder="e.g. Delivery to job site, call on arrival"></div>
</div>
<p data-zq-show="pickup"><small>Customer picks up at the store — no shipping
panel. Leave the amount at 0 unless you are pricing a handling charge.</small></p>
<p data-zq-show="vendor_pickup"><small>Customer picks up at the vendor — no
shipping panel. The location above shows on the quote and in the email.</small></p>
<p data-zq-show="local_delivery"><small>Your own delivery: type the delivery
fee in the amount above. No carrier panel for local delivery.</small></p>
<p data-zq-show="job_site"><small>Installation job site: put any delivery or
installation charge in the amount above and explain it in the note.</small></p>

<div data-zq-show="ship_parcel ship_freight" id="zq-rate-panel" class="zq-rate-panel">
<h4 id="zq-rate-title">Get shipping rates</h4>
<p><strong>Quote only — nothing booked.</strong>
<span id="zq-rate-source"><?php echo $zqEliteOk
    ? 'Live rates from ' . zq_e(ZenxQuoteRater::rateSourceLabel()) . '.'
    : 'zenX Elite Shipper is not installed/enabled on this store, so live '
        . 'rating is unavailable here — type the amount manually above.'; ?></span>
Picking a rate fills the amount and carrier/service above; then Save the quote.</p>
<?php if ($zqDefaults['lines'] !== []) { ?>
<p><small>Shipment from the quote lines:
<?php foreach ($zqDefaults['lines'] as $zqLine) { ?>
<br><?php echo zq_e($zqLine['name']); ?> — <?php echo zq_e(ZenxQuoteManager::qty($zqLine['qty'])); ?>
<?php echo $zqLine['basis'] === 'carton' ? 'cartons' : ($zqLine['basis'] === 'sqft' ? 'sq ft' : 'units'); ?>
<?php if ($zqLine['coverage'] > 0) { ?>(<?php echo zq_e(ZenxQuoteManager::qty($zqLine['coverage'])); ?> sq ft/carton)<?php } ?>
<?php echo $zqLine['weight_known']
    ? '· ' . zq_e(ZenxQuoteManager::qty($zqLine['total_weight'])) . ' lb'
    : '· weight unknown'; ?>
<?php if ($zqLine['length'] > 0 && $zqLine['width'] > 0 && $zqLine['height'] > 0) { ?>
· <?php echo zq_e(ZenxQuoteManager::qty($zqLine['length']) . 'x'
    . ZenxQuoteManager::qty($zqLine['width']) . 'x'
    . ZenxQuoteManager::qty($zqLine['height'])); ?> in<?php } ?>
<?php if (!empty($zqLine['pallet_rider'])) { ?>· rides main pallet(s)<?php } elseif ($zqLine['pallets'] > 0) { ?>· est. <?php echo (int)$zqLine['pallets']; ?> pallet<?php echo $zqLine['pallets'] === 1 ? '' : 's'; ?><?php } ?>
<?php } ?>
<br><small>Changed items or quantities above? The panel rates the lines as
they are on this page right now — no need to save first.</small></small></p>
<?php } ?>
<?php foreach ($zqDefaults['warnings'] as $zqWarning) { ?>
<p class="zq-rate-warning"><?php echo zq_e($zqWarning); ?></p>
<?php } ?>
<?php if ($zqDefaults['unknown_weight'] !== []) { ?>
<p class="zq-rate-warning">No catalog weight for:
<?php echo zq_e(implode(', ', $zqDefaults['unknown_weight'])); ?> —
type the total weight below before rating.</p>
<?php } ?>
<div class="grid">
<div><label>Ships from (vendor / store)</label>
<?php
$zqOriginCity = trim((string)($zqDefaults['origin']['city'] ?? ''));
$zqOriginState = trim((string)($zqDefaults['origin']['state'] ?? ''));
$zqOriginZip = trim((string)($zqDefaults['origin']['postcode'] ?? ''));
$zqOriginMatched = false;
foreach ($zqDefaults['origins'] as $zqOrigin) {
    if (strcasecmp($zqOrigin['city'], $zqOriginCity) === 0
        && strcasecmp($zqOrigin['state'], $zqOriginState) === 0
        && $zqOrigin['postcode'] === $zqOriginZip) { $zqOriginMatched = true; break; }
}
$zqOriginGroups = [];
foreach ($zqDefaults['origins'] as $zqOrigin) {
    $zqOriginGroups[$zqOrigin['vendor'] ?? $zqOrigin['label']][] = $zqOrigin;
}
?>
<select id="zq-rate-origin-picker" class="form-control">
<?php foreach ($zqOriginGroups as $zqVendor => $zqVendorOrigins) { ?>
<optgroup label="<?php echo zq_e($zqVendor); ?>">
<?php foreach ($zqVendorOrigins as $zqOrigin) {
    $zqSelected = strcasecmp($zqOrigin['city'], $zqOriginCity) === 0
        && strcasecmp($zqOrigin['state'], $zqOriginState) === 0
        && $zqOrigin['postcode'] === $zqOriginZip; ?>
<option value="<?php echo zq_e($zqOrigin['city'] . '|' . $zqOrigin['state'] . '|' . $zqOrigin['postcode'] . '|' . $zqOrigin['label']); ?>"<?php echo $zqSelected ? ' selected' : ''; ?>>
<?php echo zq_e($zqOrigin['label'] . ' — ' . $zqOrigin['city'] . ', '
    . $zqOrigin['state'] . ' ' . $zqOrigin['postcode']); ?></option>
<?php } ?>
</optgroup>
<?php } ?>
<option value="__custom"<?php echo $zqOriginMatched ? '' : ' selected'; ?>>Custom ships-from…</option>
</select>
<small id="zq-rate-origin-summary">Ships from <?php echo zq_e(trim($zqOriginCity
    . ', ' . $zqOriginState . ' ' . $zqOriginZip, ', ')); ?>.
Every vendor location stored in Elite is listed, grouped by vendor —
a location that is not listed needs adding in Elite settings first.</small>
<?php if (($zqDefaults['origin_auto'] ?? '') !== '') { ?>
<small class="zq-origin-auto"><?php echo zq_e($zqDefaults['origin_auto']); ?></small>
<?php } ?>
<div id="zq-rate-origin-custom"<?php echo $zqOriginMatched ? ' style="display:none"' : ''; ?>>
<label>Ships-from town</label>
<input type="text" name="zq_rate_origin_city" id="zq-rate-origin-city" class="form-control"
 value="<?php echo zq_e($zqOriginCity); ?>">
<label>Ships-from state</label>
<?php echo zq_state_select('zq_rate_origin_state', $zqOriginState, 'zq-rate-origin-state'); ?>
<label>Ships-from ZIP</label>
<input type="text" name="zq_rate_origin_zip" id="zq-rate-origin-zip" class="form-control"
 value="<?php echo zq_e($zqOriginZip); ?>">
</div>
<input type="hidden" name="zq_rate_origin_label" id="zq-rate-origin-label"
 value="<?php echo zq_e($zqDefaults['origin_label']); ?>">
</div>
<div><label>Destination address from</label>
<select name="zq_rate_dest_source" id="zq-dest-source" class="form-control">
<option value="questionnaire"<?php echo ($zqDefaults['dest_source'] ?? '') === 'questionnaire' ? ' selected' : ''; ?>>Customer questionnaire (town / ZIP they typed)</option>
<?php foreach (($zqDefaults['customer_addresses'] ?? []) as $zqAddr) { ?>
<option value="account:<?php echo (int)$zqAddr['id']; ?>"
 data-address="<?php echo zq_e($zqAddr['address']); ?>"
 data-city="<?php echo zq_e($zqAddr['city']); ?>"
 data-state="<?php echo zq_e($zqAddr['state']); ?>"
 data-zip="<?php echo zq_e($zqAddr['zip']); ?>"
<?php echo ($zqDefaults['dest_source'] ?? '') === 'account:' . (int)$zqAddr['id'] ? ' selected' : ''; ?>>Customer account: <?php echo zq_e(trim($zqAddr['label'] . ' — ' . $zqAddr['address'] . ', ' . $zqAddr['city'] . ', ' . $zqAddr['state'] . ' ' . $zqAddr['zip'], ' —,')); ?></option>
<?php } ?>
<option value="manual"<?php echo ($zqDefaults['dest_source'] ?? '') === 'manual' ? ' selected' : ''; ?>>Type it manually below</option>
</select>
<small>State fills in from the ZIP automatically — check town, state and ZIP
match before rating. A mismatch stops rating and saving.</small></div>
<div><label>Destination town</label>
<input type="text" name="zq_rate_dest_city" id="zq-dest-city" class="form-control"
 value="<?php echo zq_e($zqDefaults['dest_city']); ?>" placeholder="From the questionnaire"></div>
<div><label>Destination state</label>
<?php echo zq_state_select('zq_rate_dest_state', $zqDefaults['dest_state'], 'zq-dest-state'); ?></div>
<div><label>Destination ZIP</label>
<input type="text" name="zq_rate_dest_zip" id="zq-dest-zip" class="form-control"
 inputmode="numeric" autocomplete="postal-code"
 value="<?php echo zq_e($zqDefaults['dest_zip']); ?>" placeholder="From the questionnaire">
<small id="zq-dest-zip-hint" aria-live="polite"></small></div>
<div><label>Destination street address (optional, helps classification)</label>
<input type="text" name="zq_rate_dest_address" id="zq-dest-address" class="form-control"
 value="<?php echo zq_e($zqDefaults['dest_address']); ?>"></div>
<div><label>Tax choice</label>
<select name="zq_tax_choice" id="zq-tax-choice" class="form-control"
 data-home-state="<?php echo zq_e($zqDefaults['home_state'] ?? ''); ?>">
<option value="auto"<?php echo ($zqDefaults['tax_choice'] ?? 'auto') === 'auto' ? ' selected' : ''; ?>>Auto from destination state<?php echo ($zqDefaults['home_state'] ?? '') !== '' ? ' (' . zq_e($zqDefaults['home_state']) . ' = tax, out of state = exempt)' : ''; ?></option>
<option value="charge"<?php echo ($zqDefaults['tax_choice'] ?? '') === 'charge' ? ' selected' : ''; ?>>Charge tax</option>
<option value="exempt"<?php echo ($zqDefaults['tax_choice'] ?? '') === 'exempt' ? ' selected' : ''; ?>>Tax exempt</option>
</select>
<small id="zq-tax-choice-note" aria-live="polite"><?php echo zq_e($zqDefaults['tax_note'] ?? ''); ?>
Freight/shipping is not taxed unless Settings say so.</small></div>
<div><label>Destination type</label>
<select name="zq_rate_destination_type" id="zq-rate-destination-type" class="form-control">
<?php foreach (['Residence', 'Commercial - With Dock', 'Commercial - No Dock',
        'Construction Site', 'Terminal Pickup'] as $zqDestType) { ?>
<option value="<?php echo zq_e($zqDestType); ?>"<?php echo $zqDefaults['destination_type'] === $zqDestType ? ' selected' : ''; ?>><?php echo zq_e($zqDestType === 'Terminal Pickup' ? 'Freight terminal' : $zqDestType); ?></option>
<?php } ?></select>
<small id="zq-rate-destination-hint"></small></div>
<div><label>Total weight (lb)</label>
<input type="number" name="zq_rate_total_weight" step="any" min="0" class="form-control"
 value="<?php echo $zqDefaults['total_weight'] > 0 ? zq_e(ZenxQuoteManager::qtyInput($zqDefaults['total_weight'])) : ''; ?>"></div>
<div data-zq-show="ship_parcel"><label>Packages</label>
<input type="number" name="zq_rate_package_count" step="1" min="1" class="form-control"
 value="<?php echo (int)$zqDefaults['package_count']; ?>">
<small>Cartons ship as their own packages by default.</small></div>
<div data-zq-show="ship_freight"><label>Pallets</label>
<input type="number" name="zq_rate_pallet_count" step="1" min="1" class="form-control"
 value="<?php echo (int)$zqDefaults['pallets']; ?>">
<?php if (($zqDefaults['pallet_note'] ?? '') !== '') { ?><small><?php echo zq_e($zqDefaults['pallet_note']); ?>. Light lines ride the main pallet(s) — no extra pallet. Change the count only if the vendor packs it differently.</small><?php } ?></div>
<div><label id="zq-rate-dims-label">Package size L x W x H (in)</label>
<div class="zq-rate-dims">
<input type="number" name="zq_rate_pkg_length" id="zq-rate-pkg-length" step="any" min="0"
 class="form-control" value="<?php echo $zqDefaults['dims'][0] > 0 ? zq_e(ZenxQuoteManager::qtyInput($zqDefaults['dims'][0])) : ''; ?>"
 data-parcel="<?php echo zq_e($zqDefaults['dims'][0]); ?>"
 data-freight="<?php echo zq_e($zqDefaults['pallet_dims'][0]); ?>">
<input type="number" name="zq_rate_pkg_width" id="zq-rate-pkg-width" step="any" min="0"
 class="form-control" value="<?php echo $zqDefaults['dims'][1] > 0 ? zq_e(ZenxQuoteManager::qtyInput($zqDefaults['dims'][1])) : ''; ?>"
 data-parcel="<?php echo zq_e($zqDefaults['dims'][1]); ?>"
 data-freight="<?php echo zq_e($zqDefaults['pallet_dims'][1]); ?>">
<input type="number" name="zq_rate_pkg_height" id="zq-rate-pkg-height" step="any" min="0"
 class="form-control" value="<?php echo $zqDefaults['dims'][2] > 0 ? zq_e(ZenxQuoteManager::qtyInput($zqDefaults['dims'][2])) : ''; ?>"
 data-parcel="<?php echo zq_e($zqDefaults['dims'][2]); ?>"
 data-freight="<?php echo zq_e($zqDefaults['pallet_dims'][2]); ?>">
</div></div>
<div data-zq-show="ship_parcel"><label>Parcel carriers</label>
<label style="font-weight:normal"><input type="checkbox" name="zq_rate_carriers[]" value="ups" checked> UPS</label>
<label style="font-weight:normal"><input type="checkbox" name="zq_rate_carriers[]" value="fedex" checked> FedEx</label>
<label style="font-weight:normal"><input type="checkbox" name="zq_rate_carriers[]" value="usps" checked> USPS</label></div>
<div data-zq-show="ship_freight"><label>Freight options</label>
<input type="hidden" name="zq_rate_liftgate_present" value="1">
<label style="font-weight:normal"><input type="checkbox" name="zq_rate_liftgate" value="1"<?php echo $zqDefaults['liftgate'] ? ' checked' : ''; ?>> Liftgate delivery</label>
<label style="font-weight:normal"><input type="checkbox" name="zq_rate_inside_delivery" value="1"> Inside delivery</label>
<small>Liftgate defaults from Destination type — untick it if a dock or forklift is waiting.</small></div>
<div data-zq-show="ship_freight"><label>Freight class (blank = product / Elite default)</label>
<input type="text" name="zq_rate_freight_class" class="form-control"
 value="<?php echo zq_e($zqDefaults['freight_class']); ?>"></div>
</div>
<p class="zq-route-summary" id="zq-route-summary" aria-live="polite"></p>
<p style="margin-top:14px" class="zq-noprint">
<button type="button" class="btn btn-primary" id="zq-rate-button"<?php echo $zqEliteOk ? '' : ' disabled'; ?>>Get rates</button>
<small id="zq-rate-status"></small></p>
<div id="zq-rate-results" aria-live="polite"></div>
</div>
</div>

<div class="card"><h3>Items &amp; pricing</h3>
<div class="zq-table-wrap">
<table class="table zq-list">
<thead><tr><th>Item</th><th>Model</th><th>Qty / Cartons</th><th>Area sq ft</th><th>Coverage</th><th>Waste %</th><th>Unit price</th><th>Amount</th><th title="Untick for labor/installation lines so auto tax excludes them">Taxable?</th><th title="Shown to the customer on the quote, email and PDF. Staff-only notes go in Internal notes below.">Customer note</th></tr></thead><tbody>
<?php
$editRows = $detailItems;
for ($i = 0; $i < 3; $i++) $editRows[] = ['products_id' => 0, 'products_name' => '', 'products_model' => '', 'qty' => 1, 'unit_price' => '', 'area_sqft' => 0, 'coverage_sqft' => 0, 'waste_percent' => 0, 'unit_basis' => 'each', 'attributes' => '', 'note' => '', 'taxable' => 1];
foreach ($editRows as $rowIdx => $it) {
$zqWeightParts = ZenxQuoteManager::lineWeightParts($it,
    (int)$it['products_id'] > 0
        ? ZenxQuoteManager::productRow((int)$it['products_id']) : null); ?>
<tr data-zq-carton-lb="<?php echo zq_e($zqWeightParts['carton_lb']); ?>" data-zq-per-sqft-lb="<?php echo zq_e($zqWeightParts['per_sqft_lb']); ?>" data-zq-each-lb="<?php echo zq_e($zqWeightParts['each_lb']); ?>" data-zq-coverage-fallback="<?php echo zq_e($zqWeightParts['coverage_fallback']); ?>">
<td><input type="text" name="line_name[]" class="form-control" autocomplete="off" placeholder="Start typing to search…" value="<?php echo zq_e($it['products_name']); ?>">
<input type="hidden" name="line_products_id[]" value="<?php echo (int)$it['products_id']; ?>">
<input type="hidden" name="line_attributes[]" value="<?php echo zq_e($it['attributes'] ?? ''); ?>">
<small class="zq-line-link"><?php echo (int)$it['products_id'] > 0 ? 'Catalog #' . (int)$it['products_id'] : ''; ?></small>
<?php foreach (ZenxQuoteManager::attributeLines($it) as $zqOpt) { ?><br><small class="zq-line-options"><?php echo zq_e($zqOpt); ?></small><?php } ?></td>
<td><input type="text" name="line_model[]" class="form-control" autocomplete="off" placeholder="…or by model" value="<?php echo zq_e($it['products_model']); ?>">
<label style="font-weight:normal"><input type="checkbox" name="line_resolve[<?php echo $rowIdx; ?>]" value="1"> link by model</label></td>
<td><input type="number" name="line_qty[]" step="any" min="0" class="form-control" value="<?php echo zq_e(ZenxQuoteManager::qtyInput($it['qty'])); ?>">
<?php if (($it['unit_basis'] ?? 'each') === 'carton') { ?><small>cartons</small><?php } elseif (($it['unit_basis'] ?? 'each') === 'sqft') { ?><small>sq ft</small><?php } ?></td>
<td><input type="number" name="line_area[]" step="any" min="0" class="form-control" value="<?php echo ($it['area_sqft'] ?? 0) > 0 ? zq_e(ZenxQuoteManager::qtyInput($it['area_sqft'])) : ''; ?>" placeholder="sq ft"></td>
<td><input type="number" name="line_coverage[]" step="any" min="0" class="form-control" value="<?php echo ($it['coverage_sqft'] ?? 0) > 0 ? zq_e(ZenxQuoteManager::qtyInput($it['coverage_sqft'])) : ''; ?>" placeholder="sq ft/carton"></td>
<td><input type="number" name="line_waste[]" step="any" min="0" max="50" class="form-control" value="<?php echo zq_e(ZenxQuoteManager::qtyInput($it['waste_percent'] ?? 0)); ?>">
<input type="hidden" name="line_unit_basis[]" value="<?php echo zq_e($it['unit_basis'] ?? 'each'); ?>"></td>
<td><input type="number" name="line_price[]" step="any" min="0" class="form-control" value="<?php echo zq_e($it['unit_price']); ?>">
<?php if (($it['unit_basis'] ?? 'each') === 'carton') { ?><small>per carton</small><?php } ?></td>
<td class="zq-line-amount"><?php echo $it['products_name'] !== '' ? zq_e(ZenxQuoteManager::money((float)$it['qty'] * (float)$it['unit_price'])) : ''; ?></td>
<td class="zq-taxable-cell"><input type="checkbox" name="line_taxable[<?php echo $rowIdx; ?>]" value="1"<?php echo ZenxQuoteManager::itemTaxable($it) ? ' checked' : ''; ?> aria-label="Taxable line">
<br><label style="font-weight:normal"><small>Service?</small><br>
<select name="line_service[<?php echo $rowIdx; ?>]" class="form-control" aria-label="Service line choice">
<option value=""<?php echo ($it['is_service'] ?? null) === null || ($it['is_service'] ?? '') === '' ? ' selected' : ''; ?>>Auto</option>
<option value="1"<?php echo !empty($it['is_service']) ? ' selected' : ''; ?>>Service</option>
<option value="0"<?php echo isset($it['is_service']) && $it['is_service'] !== null && $it['is_service'] !== '' && empty($it['is_service']) ? ' selected' : ''; ?>>Goods</option>
</select></label></td>
<td><input type="text" name="line_note[]" class="form-control" value="<?php echo zq_e($it['note'] ?? ''); ?>"><?php if (trim((string)($it["note"] ?? "")) !== "" && ZenxQuoteManager::customerLineNote($it) === "") { ?><small class="text-danger">Hidden from the customer (reads as a staff note)</small><?php } ?></td>
</tr>
<?php } ?>
</tbody></table>
</div>
<p class="zq-noprint"><button type="button" class="btn btn-default zq-add-item">+ Add another item</button></p>
<?php $zqQtyTotalsText = ZenxQuoteManager::quantityTotalsText($detailItems, true); ?>
<p class="zq-qty-totals" aria-live="polite"<?php echo $zqQtyTotalsText === '' ? ' style="display:none"' : ''; ?>><?php echo zq_e($zqQtyTotalsText); ?></p>
<p><small>Start typing in <strong>Item</strong> or <strong>Model</strong> on any row and pick from the
catalog list that drops down — name, model, unit price (per carton / per sq ft where that applies),
coverage and the product link fill in, and the row then rates for parcel/freight with the product's
weight and size. Typing alone never changes a price. Editing the name or model after picking unlinks
the row and marks it a custom item; free-text custom items still save as before.
Blank item name or qty 0 removes the line. Untick <strong>Taxable?</strong> on labor/installation lines so auto tax excludes them (a new line named like labor unticks itself). Tick "link by model" on a new line to attach it to that catalog product.
Flooring lines carry the customer's square feet, coverage and waste; qty is whole cartons (area x (1 + waste) / coverage, rounded up) — edit qty directly to override.</small></p>

<input type="hidden" name="line_taxable_present" value="1">
<div class="grid">
<?php zq_tax_controls($q, $t, ZenxQuoteManager::taxEditableStatus((string)$q['status'])); ?>
<div><label>Discount % off subtotal</label><input type="number" name="discount_percent" step="any" min="0" max="100" class="form-control" value="" placeholder="e.g. 5">
<label style="margin-top:8px">Discount ($ amount)</label><input type="number" name="discount_amount" step="any" min="0" class="form-control" value="<?php echo zq_e($q['discount_amount']); ?>">
<small>Type a % (5 = 5% off the lines subtotal; shipping/tax not discounted) and the $ amount fills in. Or type the $ amount directly and leave % blank. This is the discount — Deposit % beside it is how much is due now.</small></div>
<div><label>Deposit % (staff selectable; 0 = full due)</label><input type="number" name="deposit_percent" step="any" min="0" max="100" class="form-control" value="<?php echo zq_e(ZenxQuoteManager::qtyInput($t['deposit_percent'])); ?>">
<label style="font-weight:normal"><input type="checkbox" name="deposit_override" value="1"<?php echo !empty($q['deposit_override']) ? ' checked' : ''; ?>> Override automatic terms with this %</label>
<small>Automatic: materials only = paid in full; installation = deposit %, balance on completion; not sure = this %.</small></div>
<div><label>How will they be paying? (customer picks on the quote page; preset here if known)</label>
<select name="payment_method" class="form-control">
<option value=""<?php echo $t['payment_method'] === '' ? ' selected' : ''; ?>>Not chosen yet</option>
<?php foreach (ZenxQuoteManager::paymentMethods() as $zqPayKey => $zqPayLabel) { ?>
<option value="<?php echo $zqPayKey; ?>"<?php echo $t['payment_method'] === $zqPayKey ? ' selected' : ''; ?>><?php echo zq_e($zqPayLabel); ?><?php echo $t['fee_percent'] > 0 && ZenxQuoteManager::paymentFeeApplies($zqPayKey) ? ' (+' . zq_e(ZenxQuoteManager::qty($t['fee_percent'])) . '% service fee)' : ' (no service fee)'; ?></option>
<?php } ?></select>
<?php if ($t['fee_percent'] > 0) { ?><small>Quote shows both totals before accept: <?php echo zq_e(ZenxQuoteManager::money($t['total'])); ?> with no service fee, <?php echo zq_e(ZenxQuoteManager::money($t['total_with_fee'])); ?> paying by card/PayPal. Fee basis matches checkout: subtotal + shipping &minus; discount, tax excluded<?php echo $t['balance'] > 0 ? '; only the deposit share (' . zq_e(ZenxQuoteManager::money($t['fee_due'])) . ') is charged now' : ''; ?>.</small><?php } ?></div>
</div>
<p style="margin-top:12px">Subtotal <strong><?php echo zq_e(ZenxQuoteManager::money($t['subtotal'])); ?></strong>
&middot; Total <strong><?php echo zq_e(ZenxQuoteManager::money($t['total'])); ?></strong>
&middot; <?php echo zq_e($t['terms_label']); ?> <strong><?php echo zq_e(ZenxQuoteManager::money($t['due_now'])); ?></strong>
<?php if ($t['balance'] > 0) { ?>&middot; <?php echo zq_e($t['balance_label']); ?> <strong><?php echo zq_e(ZenxQuoteManager::money($t['balance'])); ?></strong><?php } ?>
<?php if ($t['fee_percent'] > 0) { ?>&middot; Paying by <strong><?php echo $t['payment_method'] !== '' ? zq_e($t['payment_label']) : 'not chosen yet'; ?></strong>
&middot; Due now with <?php echo zq_e(ZenxQuoteManager::qty($t['fee_percent'])); ?>% service fee <strong><?php echo zq_e(ZenxQuoteManager::money($t['due_now_with_fee'])); ?></strong><?php } ?></p>
<label>Message to customer (shown on quote + email)</label>
<textarea name="customer_message" class="form-control" rows="3"><?php echo zq_e($q['customer_message']); ?></textarea>
<label>Internal notes (never shown to customer)</label>
<textarea name="admin_notes" class="form-control" rows="3"><?php echo zq_e($q['admin_notes']); ?></textarea>
<p style="margin-top:14px" class="zq-noprint">
<button type="submit" class="btn btn-default" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=save&quote_id=' . (int)$q['quote_id'])); ?>">Save</button>
<button type="submit" class="btn btn-default" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=preview&quote_id=' . (int)$q['quote_id'])); ?>">Preview email</button>
<button type="submit" class="btn btn-primary" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=send&quote_id=' . (int)$q['quote_id'])); ?>">Save &amp; send quote</button>
<button type="submit" class="btn btn-default" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=revise&quote_id=' . (int)$q['quote_id'])); ?>">Revise (save version) &amp; resend</button>
</p>
</div>
</form>

<?php $zqBarrier = ZenxQuoteManager::barrierInfo($q, $detailItems);
if ($zqBarrier['applicable']) { ?>
<div class="card"><h3>Vapor barrier — <?php echo zq_e($zqBarrier['label']); ?></h3>
<p>Click-lock flooring on this quote: <strong><?php echo zq_e(ZenxQuoteManager::qty($zqBarrier['flooring_sqft'])); ?> sq ft</strong>.
Over concrete the manufacturer generally requires/recommends a 6-mil vapor barrier under the flooring
(manufacturer/warranty instruction, not a building-code claim for a sheet over an existing slab);
over wood/other subfloor none is needed. The customer sees this choice on the quote page and must
choose before accepting<?php echo ZenxQuoteManager::barrierRequireChoice() ? '' : ' (require-choice is off in Settings)'; ?>.
You can also record it here on their behalf.</p>
<p><strong>Status:</strong>
<?php if ($zqBarrier['has_barrier_line']) { ?>
<span class="badge">Included: <?php echo zq_e(ZenxQuoteManager::qty($zqBarrier['barrier_qty'])); ?> x
<?php echo zq_e(ZenxQuoteManager::money($zqBarrier['barrier_qty'] > 0 ? $zqBarrier['barrier_amount'] / $zqBarrier['barrier_qty'] : 0)); ?>
= <?php echo zq_e(ZenxQuoteManager::money($zqBarrier['barrier_amount'])); ?></span>
<?php } elseif ($zqBarrier['choice'] === 'already_have') { ?><span class="badge">Customer already has a barrier</span>
<?php } elseif ($zqBarrier['choice'] === 'opt_out') { ?><span class="badge">Customer opted out (acknowledged)</span>
<?php } elseif ($zqBarrier['choice'] === 'not_needed' && $zqBarrier['satisfied']) { ?><span class="badge">Not needed — non-concrete subfloor</span>
<?php } else { ?><span class="badge zq-badge-followup">Choice needed before accept</span><?php } ?>
<?php if ($zqBarrier['subfloor'] !== '') { ?> &middot; Subfloor: <strong><?php echo zq_e(ZenxQuoteManager::barrierSubfloors()[$zqBarrier['subfloor']] ?? $zqBarrier['subfloor']); ?></strong><?php } ?>
<?php if ($zqBarrier['install_state'] !== '') { ?> &middot; Install state: <strong><?php echo zq_e($zqBarrier['install_state']); ?></strong><?php echo $zqBarrier['high_moisture'] ? ' (high-moisture wording)' : ''; ?><?php } ?>
<?php if (!empty($zqBarrier['ack_at']) && $zqBarrier['ack_at'] !== '0000-00-00 00:00:00') { ?>
&middot; Recorded <?php echo zq_e(date('M j, Y g:i A', strtotime($zqBarrier['ack_at']))); ?>
by <?php echo zq_e($zqBarrier['ack_by'] !== '' ? $zqBarrier['ack_by'] : 'customer'); ?><?php } ?>
<?php if ($zqBarrier['freight_review']) { ?>
<br><span class="badge zq-badge-urgent">Freight re-rate needed</span>
Shipping/freight was priced without this barrier change (about <?php echo zq_e(ZenxQuoteManager::qty($zqBarrier['weight_lb'])); ?> lb).
Re-rate in Fulfillment &amp; shipping above (the barrier line rates with its catalog weight), save, then clear the flag.
<?php } ?></p>
<?php if ($zqBarrier['ack_text'] !== '') { ?><p><small><?php echo zq_e($zqBarrier['ack_text']); ?></small></p><?php } ?>
<?php if ($zqBarrier['can_add'] && !$zqBarrier['has_barrier_line']) { ?>
<p>Add would be: <strong><?php echo (int)$zqBarrier['needed_qty']; ?> roll<?php echo $zqBarrier['needed_qty'] === 1 ? '' : 's'; ?>
(<?php echo zq_e(ZenxQuoteManager::qty($zqBarrier['coverage'])); ?> sq ft/roll) x
<?php echo zq_e(ZenxQuoteManager::money($zqBarrier['unit_price'])); ?> =
<?php echo zq_e(ZenxQuoteManager::money($zqBarrier['add_amount'])); ?></strong><?php
if ($zqBarrier['add_tax'] > 0) { ?> plus <?php echo zq_e(ZenxQuoteManager::money($zqBarrier['add_tax'])); ?> tax<?php }
elseif (!empty($q['tax_exempt'])) { ?>, no tax (tax exempt)<?php } ?>,
about <?php echo zq_e(ZenxQuoteManager::qty($zqBarrier['weight_lb'])); ?> lb.
Catalog product: <?php echo zq_e($zqBarrier['product']['products_name'] ?? ''); ?>
(<?php echo zq_e($zqBarrier['product']['products_model'] ?? ''); ?>).</p>
<?php } ?>
<?php if (!in_array($q['status'], ['converted', 'declined', 'cancelled', 'expired'], true)) { ?>
<?php echo zen_draw_form('zq_barrier', FILENAME_ZENX_QUOTES, 'action=barrier&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>
<div class="grid">
<div><label>Install subfloor</label>
<select name="barrier_subfloor" class="form-control">
<option value="">Choose…</option>
<?php foreach (ZenxQuoteManager::barrierSubfloors() as $zqSubKey => $zqSubLabel) { ?>
<option value="<?php echo zq_e($zqSubKey); ?>"<?php echo $zqBarrier['subfloor'] === $zqSubKey ? ' selected' : ''; ?>><?php echo zq_e($zqSubLabel); ?></option>
<?php } ?></select></div>
<div><label>Install state</label>
<?php echo zq_state_select('barrier_install_state', $zqBarrier['install_state']); ?></div>
<div><label style="font-weight:normal"><input type="checkbox" name="barrier_ack" value="1">
Customer confirmed the acknowledgment (already has a barrier / opt out)</label></div>
</div>
<p style="margin-top:10px" class="zq-noprint">
<?php if ($zqBarrier['can_add'] && !$zqBarrier['has_barrier_line']) { ?>
<button type="submit" name="barrier_choice" value="add" class="btn btn-primary">Add <?php echo zq_e($zqBarrier['label']); ?> (<?php echo (int)$zqBarrier['needed_qty']; ?> rolls, <?php echo zq_e(ZenxQuoteManager::money($zqBarrier['add_amount'])); ?>)</button>
<?php } ?>
<?php if ($zqBarrier['has_barrier_line']) { ?>
<button type="submit" name="barrier_choice" value="remove" class="btn btn-default">Remove barrier line</button>
<?php } ?>
<button type="submit" name="barrier_choice" value="already_have" class="btn btn-default">Record: already has barrier</button>
<button type="submit" name="barrier_choice" value="opt_out" class="btn btn-default">Record: opt out</button>
<button type="submit" name="barrier_choice" value="not_needed" class="btn btn-default">Record: not needed (wood/other)</button>
<button type="submit" name="barrier_choice" value="save_context" class="btn btn-default">Save subfloor/state only</button>
<?php if ($zqBarrier['freight_review']) { ?>
<button type="submit" name="barrier_choice" value="clear_freight" class="btn btn-default">Freight re-rated — clear flag</button>
<?php } ?>
</p>
<p><small>Save the quote first if you just changed items/prices — quantities here use the saved lines.
Adding/removing after the quote was sent flags shipping/freight for re-rate instead of silently
keeping the old freight as final.</small></p>
</form>
<?php } ?>
</div>

<?php } ?>
<div class="card zq-noprint"><h3>Payment forms</h3>
<p>Customer said how they are paying? Send the matching authorization form as a PDF
attachment. You preview the exact email first and confirm before anything sends.
The email lays out every choice with clear totals: the attached form,
<?php if (ZenxQuoteManager::zellePayTo() !== '') { ?>Zelle (no service fee, with a
bank daily-limit warning and check as the alternative), <?php } ?>or the quote pay
link by card/PayPal (service fee included in that total).</p>
<p>
<a class="btn btn-primary" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=payment_form&kind=check&quote_id=' . (int)$q['quote_id'])); ?>">Send check form&hellip;</a>
<a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=payment_form&kind=credit_card&quote_id=' . (int)$q['quote_id'])); ?>">Send credit card form&hellip;</a>
</p>
<p><small>Check: <?php echo zq_e($t['terms_label']); ?> <strong><?php echo zq_e(ZenxQuoteManager::money($t['due_now'])); ?></strong> (no service fee)
<?php if (ZenxQuoteManager::zellePayTo() !== '') { ?>&middot; Zelle: <strong><?php echo zq_e(ZenxQuoteManager::money($t['due_now'])); ?></strong> (no service fee)<?php } ?>
&middot; Card/PayPal: <strong><?php echo zq_e(ZenxQuoteManager::money($t['due_now_with_fee'])); ?></strong><?php if ($t['fee_percent'] > 0) { ?> (includes <?php echo zq_e(ZenxQuoteManager::qty($t['fee_percent'])); ?>% service fee)<?php } ?>.
Save the quote first if you just changed prices — the form uses the saved totals.</small></p>
</div>

<div class="card zq-noprint"><h3>Reminders &amp; follow-up</h3>
<?php $zqFollow = ZenxQuoteManager::followUpInfo($q);
$zqReminderHistory = ZenxQuoteManager::reminderHistory((int)$q['quote_id']);
$zqLastReminder = $zqReminderHistory[0] ?? null;
$zqShopMode = ZenxQuoteManager::reminderShopMode();
$zqEffectiveMode = ZenxQuoteManager::reminderModeFor($q); ?>
<p>
<?php if ($zqFollow['needs']) { ?><span class="badge zq-badge-followup">Needs follow-up: <?php echo zq_e(implode('; ', $zqFollow['reasons'])); ?></span> <?php } ?>
<?php if ($zqFollow['days_since_sent'] !== null && in_array($q['status'], ['sent', 'viewed', 'expired'], true)) { ?>
<span class="badge">Sent <?php echo (int)$zqFollow['days_since_sent']; ?> day<?php echo $zqFollow['days_since_sent'] === 1 ? '' : 's'; ?> ago</span> <?php } ?>
<?php if ($zqFollow['days_until_expiry'] !== null) { ?>
<span class="badge <?php echo $zqFollow['days_until_expiry'] < 0 ? 'zq-badge-urgent' : ''; ?>"><?php
echo $zqFollow['days_until_expiry'] < 0
    ? 'Expired ' . abs($zqFollow['days_until_expiry']) . ' day' . (abs($zqFollow['days_until_expiry']) === 1 ? '' : 's') . ' ago'
    : ($zqFollow['days_until_expiry'] === 0 ? 'Expires today'
        : 'Expires in ' . $zqFollow['days_until_expiry'] . ' day' . ($zqFollow['days_until_expiry'] === 1 ? '' : 's'));
?></span> <?php } ?>
<span class="badge">Last reminder: <?php echo $zqLastReminder
    ? zq_e(date('M j, Y g:i A', strtotime((string)$zqLastReminder['date_added']))
        . ' (' . $zqLastReminder['kind'] . ')') : 'none sent'; ?></span>
</p>
<p><small>Shop mode is <strong><?php echo zq_e(ZenxQuoteManager::reminderModeLabel($zqShopMode)); ?></strong>;
this quote is effectively <strong><?php echo zq_e(ZenxQuoteManager::reminderModeLabel($zqEffectiveMode)); ?></strong>.
Auto emails at <?php echo zq_e(implode(', ', ZenxQuoteManager::reminderThresholds()) ?: 'no'); ?> day(s) before expiry
plus one expired notice. Manual only / Off stop the automatic emails for this quote —
<strong>Send reminder now</strong> below always works when you tap it.</small></p>
<div class="grid">
<div>
<?php echo zen_draw_form('zq_reminder_mode', FILENAME_ZENX_QUOTES, 'action=save&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']);
// Carry the current detail fields so Save here changes nothing else.
foreach (['customer_name', 'customer_email', 'customer_phone', 'customer_company',
    'expiry_date', 'fulfillment', 'shipping_amount', 'tax_amount', 'discount_amount',
    'deposit_percent', 'customer_message', 'admin_notes',
    'shipping_carrier', 'fulfillment_location', 'fulfillment_note'] as $zqCarry) {
    echo zen_draw_hidden_field($zqCarry, (string)($q[$zqCarry] ?? ''));
}
if (!empty($q['deposit_override'])) echo zen_draw_hidden_field('deposit_override', '1');
echo zen_draw_hidden_field('tax_exempt', !empty($q['tax_exempt']) ? '1' : '0');
echo zen_draw_hidden_field('tax_override', !empty($q['tax_override']) ? '1' : '0');
echo zen_draw_hidden_field('line_taxable_present', '1');
echo zen_draw_hidden_field('payment_method', (string)($q['payment_method'] ?? ''));
foreach ($detailItems as $zqCarryIdx => $zqCarryItem) {
    echo zen_draw_hidden_field('line_name[]', (string)$zqCarryItem['products_name']);
    echo zen_draw_hidden_field('line_model[]', (string)$zqCarryItem['products_model']);
    echo zen_draw_hidden_field('line_products_id[]', (string)(int)$zqCarryItem['products_id']);
    echo zen_draw_hidden_field('line_qty[]', (string)$zqCarryItem['qty']);
    echo zen_draw_hidden_field('line_price[]', (string)$zqCarryItem['unit_price']);
    echo zen_draw_hidden_field('line_area[]', (string)($zqCarryItem['area_sqft'] ?? 0));
    echo zen_draw_hidden_field('line_coverage[]', (string)($zqCarryItem['coverage_sqft'] ?? 0));
    echo zen_draw_hidden_field('line_waste[]', (string)($zqCarryItem['waste_percent'] ?? 0));
    echo zen_draw_hidden_field('line_unit_basis[]', (string)($zqCarryItem['unit_basis'] ?? 'each'));
    echo zen_draw_hidden_field('line_attributes[]', (string)($zqCarryItem['attributes'] ?? ''));
    echo zen_draw_hidden_field('line_note[]', (string)($zqCarryItem['note'] ?? ''));
    if (ZenxQuoteManager::itemTaxable($zqCarryItem)) {
        echo zen_draw_hidden_field('line_taxable[' . $zqCarryIdx . ']', '1');
    }
} ?>
<label>Reminders for this quote</label>
<select name="reminder_mode" class="form-control">
<option value=""<?php echo ($q['reminder_mode'] ?? '') === '' ? ' selected' : ''; ?>>Use shop setting (<?php echo zq_e(ZenxQuoteManager::reminderModeLabel($zqShopMode)); ?>)</option>
<option value="auto"<?php echo ($q['reminder_mode'] ?? '') === 'auto' ? ' selected' : ''; ?>>Auto — email reminders automatically</option>
<option value="manual"<?php echo ($q['reminder_mode'] ?? '') === 'manual' ? ' selected' : ''; ?>>Manual only — no automatic emails, staff send</option>
<option value="off"<?php echo ($q['reminder_mode'] ?? '') === 'off' ? ' selected' : ''; ?>>Off — no automatic reminders for this quote</option>
</select>
<p style="margin-top:8px"><button type="submit" class="btn btn-default">Save reminder setting</button></p>
</form>
</div>
<div>
<label>Send a reminder right now</label>
<?php if (in_array($q['status'], ['sent', 'viewed', 'expired'], true)) {
echo zen_draw_form('zq_reminder_now', FILENAME_ZENX_QUOTES, 'action=reminder_now&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>
<p><button type="submit" class="btn btn-primary"
 onclick="return confirm('Email a reminder for quote <?php echo zq_js($q['quote_number']); ?> to <?php echo zq_js($q['customer_email']); ?> now?')">Send reminder now</button></p>
</form>
<?php } else { ?>
<p><small>Available once the quote is sent (sent / viewed / expired quotes).</small></p>
<?php } ?>
<?php if ($zqReminderHistory !== []) { ?>
<label>Reminder history</label>
<ul class="zq-reminder-history">
<?php foreach ($zqReminderHistory as $zqRh) { ?>
<li><?php echo zq_e(date('M j, Y g:i A', strtotime((string)$zqRh['date_added']))); ?> —
<?php echo zq_e($zqRh['kind'] === 'manual' ? 'Manual reminder'
    : ($zqRh['kind'] === 'expired' ? 'Expired notice'
        : 'Automatic reminder (' . str_replace('d', '', (string)$zqRh['threshold_key']) . ' days before expiry)')); ?>
to <?php echo zq_e($zqRh['email_to']); ?></li>
<?php } ?>
</ul>
<?php } ?>
</div>
</div>
</div>

<div class="card zq-noprint"><h3>Timeline &amp; actions</h3>
<div class="grid">
<div>
<?php echo zen_draw_form('zq_status', FILENAME_ZENX_QUOTES, 'action=status&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>
<label>Status</label>
<select name="status" class="form-control">
<?php foreach (ZenxQuoteManager::statuses() as $s => $label) { ?>
<option value="<?php echo $s; ?>"<?php echo $q['status'] === $s ? ' selected' : ''; ?>><?php echo zq_e($label); ?></option>
<?php } ?></select>
<label>Comment</label><input type="text" name="comment" class="form-control">
<label style="font-weight:normal"><input type="checkbox" name="notify" value="1"> Email customer</label>
<p><button type="submit" class="btn btn-default">Update status</button></p>
</form>
</div>
<div>
<?php echo zen_draw_form('zq_actions', FILENAME_ZENX_QUOTES, 'action=duplicate&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>
<label>More actions</label>
<p><button type="submit" class="btn btn-default">Duplicate quote</button>
<button type="submit" class="btn btn-default"
 formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=convert&quote_id=' . (int)$q['quote_id'])); ?>"
 onclick="return confirm('Convert to an order at the quoted prices now?')">Convert to order</button></p>
<p><small>Convert creates the order directly (for phone/in-person acceptance). Online acceptance
through the pay link goes through normal checkout instead.</small></p>
</form>
</div>
</div>
</div>

<?php if ($detailVersions !== []) { ?>
<div class="card"><h3>Versions</h3>
<div class="zq-table-wrap"><table class="table"><thead><tr><th>Version</th><th>Saved</th><th>Total then</th></tr></thead><tbody>
<?php foreach ($detailVersions as $v) { ?>
<tr><td>v<?php echo (int)$v['version_no']; ?></td>
<td><?php echo zq_e(date('M j, Y g:i A', strtotime((string)$v['date_added']))); ?></td>
<td><?php echo zq_e(ZenxQuoteManager::money((float)$v['total'])); ?></td></tr>
<?php } ?>
</tbody></table></div></div>
<?php } ?>

<div class="card"><h3>History</h3>
<?php if ($detailHistory === []) { ?><p>No history yet.</p><?php } else { ?>
<ul class="zq-timeline">
<?php foreach ($detailHistory as $h) { ?>
<li><span class="badge zq-badge-<?php echo zq_e($h['status']); ?>"><?php echo zq_e(ZenxQuoteManager::statusLabel((string)$h['status'])); ?></span>
<span class="zq-sub" style="display:inline"><?php echo zq_e(date('M j, Y g:i A', strtotime((string)$h['date_added']))); ?></span>
<?php if (trim((string)$h['comment']) !== '') { ?><br><?php echo nl2br(zq_e($h['comment'])); ?><?php } ?></li>
<?php } ?>
</ul>
<?php } ?>
</div>

<script>
(function () {
  var select = document.getElementById('zq-fulfillment');
  if (!select) return;
  var amountLabel = document.getElementById('zq-shipping-amount-label');
  var rateTitle = document.getElementById('zq-rate-title');
  var dimsLabel = document.getElementById('zq-rate-dims-label');
  var labels = {
    pickup: 'Pickup amount (usually 0)',
    local_delivery: 'Local delivery fee',
    ship_parcel: 'Parcel shipping amount',
    ship_freight: 'Freight shipping amount',
    vendor_pickup: 'Vendor pickup amount (usually 0)',
    job_site: 'Delivery / installation amount',
    either: 'Shipping / delivery amount'
  };
  function applyType() {
    var type = select.value;
    document.querySelectorAll('[data-zq-show]').forEach(function (el) {
      var show = el.getAttribute('data-zq-show').split(' ').indexOf(type) !== -1;
      el.style.display = show ? '' : 'none';
    });
    if (amountLabel) amountLabel.textContent = labels[type] || labels.either;
    if (rateTitle) {
      rateTitle.textContent = type === 'ship_parcel'
        ? 'Get parcel rates (UPS / FedEx / USPS)'
        : 'Get freight rates';
    }
    if (dimsLabel) {
      dimsLabel.textContent = type === 'ship_freight'
        ? 'Pallet size L x W x H (in)'
        : 'Package size L x W x H (in)';
    }
    ['zq-rate-pkg-length', 'zq-rate-pkg-width', 'zq-rate-pkg-height'].forEach(function (id) {
      var input = document.getElementById(id);
      if (!input) return;
      var value = type === 'ship_freight'
        ? input.getAttribute('data-freight')
        : input.getAttribute('data-parcel');
      if (value && parseFloat(value) > 0) input.value = parseFloat(value);
    });
  }
  select.addEventListener('change', applyType);
  applyType();

  var picker = document.getElementById('zq-rate-origin-picker');
  var originCustom = document.getElementById('zq-rate-origin-custom');
  var originSummary = document.getElementById('zq-rate-origin-summary');
  function syncOriginSummary() {
    if (!originSummary) return;
    var city = document.getElementById('zq-rate-origin-city').value;
    var state = document.getElementById('zq-rate-origin-state').value;
    var zip = document.getElementById('zq-rate-origin-zip').value;
    originSummary.textContent = 'Ships from ' + [city, state, zip]
      .filter(Boolean).join(', ').replace(/, ([A-Z]{2}),/, ', $1')
      + '. Every vendor location stored in Elite is listed, grouped by vendor'
      + ' — a location that is not listed needs adding in Elite settings first.';
  }
  if (picker) {
    picker.addEventListener('change', function () {
      var custom = picker.value === '__custom';
      if (originCustom) originCustom.style.display = custom ? '' : 'none';
      if (!custom && picker.value) {
        var parts = picker.value.split('|');
        document.getElementById('zq-rate-origin-city').value = parts[0] || '';
        document.getElementById('zq-rate-origin-state').value = parts[1] || '';
        document.getElementById('zq-rate-origin-zip').value = parts[2] || '';
        document.getElementById('zq-rate-origin-label').value = parts[3] || '';
      }
      syncOriginSummary();
    });
    ['zq-rate-origin-city', 'zq-rate-origin-state', 'zq-rate-origin-zip']
      .forEach(function (id) {
        var input = document.getElementById(id);
        if (input) input.addEventListener('input', syncOriginSummary);
      });
    syncOriginSummary();
  }

  var destType = document.getElementById('zq-rate-destination-type');
  var destHint = document.getElementById('zq-rate-destination-hint');
  var liftgate = document.querySelector('input[name="zq_rate_liftgate"]');
  var liftgateDefault = {
    'Residence': true,
    'Commercial - With Dock': false,
    'Commercial - No Dock': true,
    'Construction Site': true,
    'Terminal Pickup': false
  };
  function syncDestination(fromUser) {
    if (!destType) return;
    var freight = select.value === 'ship_freight';
    // Parcel only needs residence vs commercial: collapse the
    // freight-only choices while keeping the same single selector.
    Array.prototype.forEach.call(destType.options, function (option) {
      var freightOnly = option.value === 'Construction Site'
        || option.value === 'Terminal Pickup'
        || option.value === 'Commercial - With Dock';
      option.hidden = !freight && freightOnly;
      option.disabled = !freight && freightOnly;
    });
    if (!freight && destType.selectedOptions[0]
        && destType.selectedOptions[0].disabled) {
      destType.value = 'Commercial - No Dock';
    }
    if (destHint) {
      destHint.textContent = freight
        ? 'Sets residential/commercial and the liftgate default.'
        : 'Residence or Commercial — that is all parcel rating needs.';
    }
    if (fromUser && liftgate
        && Object.prototype.hasOwnProperty.call(liftgateDefault, destType.value)) {
      liftgate.checked = liftgateDefault[destType.value];
    }
  }
  if (destType) {
    destType.addEventListener('change', function () { syncDestination(true); });
    select.addEventListener('change', function () { syncDestination(false); });
    syncDestination(false);
  }


  /* Destination address/state/tax choices (v1.2.15): state from
     ZIP, address picker, route summary, tax-choice sync, and
     client validation mirroring the server (ZIP/state mismatch
     never rates or saves). */
  var zqZipRanges = [[6,9,'PR'],[10,27,'MA'],[28,29,'RI'],[30,38,'NH'],
    [39,49,'ME'],[50,59,'VT'],[60,69,'CT'],[70,89,'NJ'],[100,149,'NY'],
    [150,196,'PA'],[197,199,'DE'],[200,205,'DC'],[206,219,'MD'],
    [220,246,'VA'],[247,268,'WV'],[270,289,'NC'],[290,299,'SC'],
    [300,319,'GA'],[320,349,'FL'],[350,369,'AL'],[370,385,'TN'],
    [386,397,'MS'],[398,399,'GA'],[400,427,'KY'],[430,458,'OH'],
    [460,479,'IN'],[480,499,'MI'],[500,528,'IA'],[530,549,'WI'],
    [550,567,'MN'],[570,577,'SD'],[580,588,'ND'],[590,599,'MT'],
    [600,629,'IL'],[630,658,'MO'],[660,679,'KS'],[680,693,'NE'],
    [700,714,'LA'],[716,729,'AR'],[730,749,'OK'],[750,799,'TX'],
    [800,816,'CO'],[820,831,'WY'],[832,838,'ID'],[840,847,'UT'],
    [850,865,'AZ'],[870,884,'NM'],[885,885,'TX'],[889,898,'NV'],
    [900,961,'CA'],[967,968,'HI'],[970,979,'OR'],[980,994,'WA'],
    [995,999,'AK']];
  function zqStateForZip(zip) {
    var m = /^(\d{3})\d{2}(-\d{4})?$/.exec(String(zip || '').trim());
    if (!m) return '';
    var p = parseInt(m[1], 10);
    for (var i = 0; i < zqZipRanges.length; i++) {
      if (p >= zqZipRanges[i][0] && p <= zqZipRanges[i][1]) return zqZipRanges[i][2];
    }
    return '';
  }
  var destSource = document.getElementById('zq-dest-source');
  var destCity = document.getElementById('zq-dest-city');
  var destState = document.getElementById('zq-dest-state');
  var destZip = document.getElementById('zq-dest-zip');
  var destAddress = document.getElementById('zq-dest-address');
  var destHint = document.getElementById('zq-dest-zip-hint');
  var taxChoice = document.getElementById('zq-tax-choice');
  var taxChoiceNote = document.getElementById('zq-tax-choice-note');
  var routeSummary = document.getElementById('zq-route-summary');
  function zqDestError() {
    if (!destCity || !destState || !destZip) return '';
    if (!destCity.value.trim()) return 'Destination town is required.';
    if (!destState.value) return 'Destination state: choose a state from the list.';
    if (!/^\d{5}(-\d{4})?$/.test(destZip.value.trim())) {
      return 'Destination ZIP must be a 5-digit ZIP code.';
    }
    var zs = zqStateForZip(destZip.value);
    if (zs && zs !== destState.value) {
      return 'Destination ZIP ' + destZip.value.trim() + ' is in ' + zs
        + ', not ' + destState.value + ' — fix the state (or the ZIP) first.';
    }
    return '';
  }
  function zqSyncTaxChoice() {
    if (!taxChoice) return;
    var home = taxChoice.getAttribute('data-home-state') || '';
    var dest = destState ? destState.value : '';
    var exempt = null, note = '';
    if (taxChoice.value === 'exempt') { exempt = true; note = 'Tax exempt (staff choice).'; }
    else if (taxChoice.value === 'charge') { exempt = false; note = 'Charge tax (staff choice).'; }
    else if (home && dest) {
      exempt = dest !== home;
      note = exempt
        ? 'Auto: destination ' + dest + ' is out of state (' + home + ' tax) — tax exempt.'
        : 'Auto: destination is in ' + home + ' — charge tax.';
    } else {
      note = 'Auto: pick a destination state to decide tax'
        + (home ? '.' : ' (set the shop tax state in Settings first).');
    }
    if (taxChoiceNote) {
      taxChoiceNote.textContent = note
        + ' Freight/shipping is not taxed unless Settings say so.';
    }
    if (exempt !== null) {
      var field = document.querySelector('[data-zq-tax] [name="tax_exempt"]');
      if (field && field.value !== (exempt ? '1' : '0')) {
        field.value = exempt ? '1' : '0';
        if (window.zqTaxRecalcAll) window.zqTaxRecalcAll();
      }
    }
  }
  function zqSyncRoute() {
    if (!routeSummary) return;
    var oc = document.getElementById('zq-rate-origin-city');
    var os = document.getElementById('zq-rate-origin-state');
    var oz = document.getElementById('zq-rate-origin-zip');
    var ol = document.getElementById('zq-rate-origin-label');
    var carrier = document.getElementById('zq-shipping-carrier');
    var origin = [ol && ol.value ? ol.value : 'Ships from',
      [oc ? oc.value : '', os ? os.value : '', oz ? oz.value : '']
        .filter(Boolean).join(' ')].filter(Boolean).join(' — ');
    var dest = [destCity ? destCity.value : '', destState ? destState.value : '',
      destZip ? destZip.value : ''].filter(Boolean).join(' ');
    var typeLabel = destType && destType.selectedOptions[0]
      ? destType.selectedOptions[0].textContent : '';
    routeSummary.textContent = 'Route: ' + origin + ' → ' + (dest || 'destination?')
      + (typeLabel ? ' · ' + typeLabel : '')
      + (liftgate && liftgate.checked && select.value === 'ship_freight'
          ? ' · Liftgate' : '')
      + (carrier && carrier.value ? ' · Carrier: ' + carrier.value : ' · Carrier: pick a rate below');
    var err = zqDestError();
    if (destHint) destHint.textContent = err;
  }
  function zqSyncDest(fromZip) {
    if (fromZip && destZip && destState) {
      var zs = zqStateForZip(destZip.value);
      if (zs) destState.value = zs;
    }
    zqSyncTaxChoice();
    zqSyncRoute();
  }
  if (destSource) {
    destSource.addEventListener('change', function () {
      var opt = destSource.selectedOptions[0];
      if (opt && opt.getAttribute('data-zip') !== null
          && destSource.value.indexOf('account:') === 0) {
        if (destAddress) destAddress.value = opt.getAttribute('data-address') || '';
        if (destCity) destCity.value = opt.getAttribute('data-city') || '';
        if (destState) destState.value = opt.getAttribute('data-state') || '';
        if (destZip) destZip.value = opt.getAttribute('data-zip') || '';
      }
      zqSyncDest(false);
    });
  }
  [destCity, destState, destAddress].forEach(function (el) {
    if (el) el.addEventListener('input', function () { zqSyncDest(false); });
    if (el) el.addEventListener('change', function () { zqSyncDest(false); });
  });
  if (destZip) {
    destZip.addEventListener('input', function () { zqSyncDest(true); });
    destZip.addEventListener('change', function () { zqSyncDest(true); });
  }
  if (taxChoice) taxChoice.addEventListener('change', zqSyncTaxChoice);
  ['zq-rate-origin-city','zq-rate-origin-state','zq-rate-origin-zip',
   'zq-shipping-carrier'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) { el.addEventListener('input', zqSyncRoute);
              el.addEventListener('change', zqSyncRoute); }
  });
  if (picker) picker.addEventListener('change', function () {
    setTimeout(zqSyncRoute, 0);
  });
  if (destType) destType.addEventListener('change', zqSyncRoute);
  if (liftgate) liftgate.addEventListener('change', zqSyncRoute);
  select.addEventListener('change', zqSyncRoute);
  /* Tax Exempt button / typed tax keep the Tax choice in step. */
  var exemptBtn = document.querySelector('[data-zq-tax] .zq-tax-exempt-btn');
  if (exemptBtn && taxChoice) {
    exemptBtn.addEventListener('click', function () {
      setTimeout(function () {
        var field = document.querySelector('[data-zq-tax] [name="tax_exempt"]');
        taxChoice.value = field && field.value === '1' ? 'exempt' : 'charge';
        zqSyncTaxChoice();
      }, 0);
    });
  }
  var taxAmount = document.querySelector('[data-zq-tax] .zq-tax-amount');
  if (taxAmount && taxChoice) {
    taxAmount.addEventListener('input', function () {
      if (taxChoice.value === 'exempt') taxChoice.value = 'charge';
    });
  }
  /* Validate before rating and before save/send. */
  var rateBtnGuard = document.getElementById('zq-rate-button');
  if (rateBtnGuard) {
    rateBtnGuard.addEventListener('click', function (e) {
      var err = zqDestError();
      if (err) {
        e.preventDefault(); e.stopImmediatePropagation();
        var st = document.getElementById('zq-rate-status');
        if (st) st.textContent = err;
        if (destHint) destHint.textContent = err;
      }
    });
  }
  var detailForm = select.closest('form');
  if (detailForm) {
    detailForm.addEventListener('submit', function (e) {
      if (select.value !== 'ship_parcel' && select.value !== 'ship_freight') return;
      var err = zqDestError();
      if (err) {
        e.preventDefault();
        if (destHint) destHint.textContent = err;
        alert(err + ' Quote not saved.');
        if (destZip) destZip.focus();
      }
    });
  }
  zqSyncDest(false);
  /* Tax box script loads after this one; sync once it exists. */
  setTimeout(zqSyncTaxChoice, 0);

  var button = document.getElementById('zq-rate-button');
  var results = document.getElementById('zq-rate-results');
  var status = document.getElementById('zq-rate-status');
  if (!button || !results) return;
  function money(value) {
    return '$' + Number(value).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function text(tag, value, className) {
    var el = document.createElement(tag);
    if (className) el.className = className;
    el.textContent = value;
    return el;
  }
  button.addEventListener('click', function () {
    var form = button.closest('form');
    if (!form) return;
    button.disabled = true;
    status.textContent = 'Rating… quote only, nothing is being booked.';
    results.textContent = '';
    var body = new FormData(form);
    fetch(<?php echo json_encode(html_entity_decode(
        zen_href_link(FILENAME_ZENX_QUOTES, 'action=rate&quote_id=' . (int)$q['quote_id']),
        ENT_QUOTES, 'UTF-8')); ?>, {
      method: 'POST',
      body: body,
      credentials: 'same-origin'
    }).then(function (response) {
      return response.json();
    }).then(function (data) {
      button.disabled = false;
      status.textContent = '';
      if (data.summary && data.summary.source) {
        var summary = data.summary;
        var line = 'Rated ' + summary.total_weight + ' lb · '
          + (summary.route || (summary.origin + ' → ' + summary.dest))
          + ' via ' + summary.source
          + (summary.package_count ? ' · ' + summary.package_count + ' package(s)' : '')
          + (summary.pallet_count ? ' · ' + summary.pallet_count + ' pallet(s)' : '')
          + '. Quote only — nothing booked.';
        results.appendChild(text('p', line, 'zq-rate-summary'));
      }
      (data.warnings || []).forEach(function (warning) {
        results.appendChild(text('p', warning, 'zq-rate-warning'));
      });
      if (data.error) {
        results.appendChild(text('p', data.error, 'zq-rate-warning'));
        return;
      }
      var table = document.createElement('table');
      table.className = 'table zq-rate-table';
      var head = document.createElement('tr');
      ['Carrier', 'Service', 'Transit', 'Amount', ''].forEach(function (label) {
        head.appendChild(text('th', label));
      });
      table.appendChild(head);
      (data.rates || []).forEach(function (rate) {
        var row = document.createElement('tr');
        row.appendChild(text('td', rate.carrier));
        var serviceCell = text('td', rate.service);
        if (rate.terminal) {
          serviceCell.appendChild(document.createElement('br'));
          serviceCell.appendChild(text('small', 'Terminal: ' + rate.terminal));
        }
        row.appendChild(serviceCell);
        var transit = '';
        if (rate.days !== null && rate.days !== undefined) {
          transit = rate.days + (rate.days_max && rate.days_max !== rate.days
            ? '–' + rate.days_max : '') + ' business day'
            + (rate.days === 1 && !rate.days_max ? '' : 's');
        }
        row.appendChild(text('td', transit || '—'));
        row.appendChild(text('td', money(rate.cost)));
        var actionCell = document.createElement('td');
        var use = text('button', 'Use this rate', 'btn btn-primary btn-sm');
        use.type = 'button';
        use.addEventListener('click', function () {
          document.getElementById('zq-shipping-amount').value = Number(rate.cost).toFixed(2);
          if (window.zqTaxRecalcAll) window.zqTaxRecalcAll();
          var carrierInput = document.getElementById('zq-shipping-carrier');
          if (carrierInput) {
            carrierInput.value = rate.service.indexOf(rate.carrier) === 0
              ? rate.service
              : rate.carrier + ' — ' + rate.service;
          }
          table.querySelectorAll('tr').forEach(function (tr) {
            tr.classList.remove('zq-rate-picked');
          });
          row.classList.add('zq-rate-picked');
          status.textContent = 'Filled in above — check it, then Save the quote. '
            + 'The amount stays editable by hand.';
          zqSyncRoute();
        });
        actionCell.appendChild(use);
        row.appendChild(actionCell);
        table.appendChild(row);
      });
      results.appendChild(table);
    }).catch(function () {
      button.disabled = false;
      status.textContent = '';
      results.appendChild(text('p',
        'Rating request failed. Check the fields and try again, or type '
        + 'the amount manually above. Nothing was booked.', 'zq-rate-warning'));
    });
  });
})();
</script>

<?php } else { $zqAllCount = array_sum(array_map(static fn($s) => $s['c'], $report['by_status']));
$zqListUrl = static function (array $params) use ($filterStatus, $search, $sort, $listView, $dateFrom, $dateTo, $perPage, $perPageSetting) {
    $base = ['view' => $listView];
    if ($filterStatus !== '') $base['status'] = $filterStatus;
    if ($search !== '') $base['search'] = $search;
    if ($dateFrom !== '') $base['date_from'] = $dateFrom;
    if ($dateTo !== '') $base['date_to'] = $dateTo;
    if ($sort !== 'date_desc') $base['sort'] = $sort;
    if ($perPage !== $perPageSetting) $base['per_page'] = $perPage;
    return zen_href_link(FILENAME_ZENX_QUOTES, http_build_query(array_merge($base, $params)));
}; ?>
<div class="card">
<h3>Quote requests</h3>
<nav class="zq-chips" aria-label="Working, archived or all quotes">
<?php foreach (['working' => 'Working', 'archived' => 'Archived', 'all' => 'All quotes'] as $zqViewKey => $zqViewLabel) { ?>
<a class="zq-chip<?php echo $listView === $zqViewKey ? ' active' : ''; ?>"
 href="<?php echo zq_url($zqListUrl(['view' => $zqViewKey, 'page' => 1])); ?>"><?php echo $zqViewLabel; ?>
 <span class="zq-count"><?php echo (int)$viewCounts[$zqViewKey]; ?></span></a>
<?php } ?>
</nav>
<p class="zq-sub">Working = open quotes plus finished ones from the last <?php echo (int)$archiveAfterDays; ?> days.
Archived = expired / declined / converted / cancelled older than that. Nothing is deleted — Archived and All always reach every quote.</p>
<nav class="zq-chips" aria-label="Filter by status">
<a class="zq-chip<?php echo $filterStatus === '' ? ' active' : ''; ?>"
 href="<?php echo zq_url($zqListUrl(['status' => '', 'page' => 1])); ?>">All statuses <span class="zq-count"><?php echo (int)$zqAllCount; ?></span></a>
<a class="zq-chip<?php echo $filterStatus === 'followup' ? ' active' : ''; ?>"
 href="<?php echo zq_url($zqListUrl(['status' => 'followup', 'page' => 1])); ?>">Needs follow-up
 <span class="zq-count"><?php echo (int)$report['followup']; ?></span></a>
<?php foreach (ZenxQuoteManager::statuses() as $s => $label) {
    $chipLabel = $s === 'sent' ? 'Sent (priced)' : $label; ?>
<a class="zq-chip<?php echo $filterStatus === $s ? ' active' : ''; ?>"
 href="<?php echo zq_url($zqListUrl(['status' => $s, 'page' => 1])); ?>"><?php echo zq_e($chipLabel); ?>
 <span class="zq-count"><?php echo (int)($report['by_status'][$s]['c'] ?? 0); ?></span></a>
<?php } ?>
</nav>
<?php echo zen_draw_form('zq_filter', FILENAME_ZENX_QUOTES, '', 'get'); ?>
<?php if ($filterStatus !== '') echo zen_draw_hidden_field('status', $filterStatus);
echo zen_draw_hidden_field('view', $listView); ?>
<div class="zq-search">
<div class="zq-grow"><label>Search</label>
<input type="search" name="search" class="form-control" value="<?php echo zq_e($search); ?>"
 placeholder="Quote #, name, email, phone, product, model, town / ZIP, order #"></div>
<div><label>Sort</label>
<select name="sort" class="form-control">
<?php foreach (['date_desc' => 'Newest first', 'date_asc' => 'Oldest first',
    'total_desc' => 'Total: high to low', 'total_asc' => 'Total: low to high',
    'name_asc' => 'Customer name'] as $v => $label) { ?>
<option value="<?php echo $v; ?>"<?php echo $sort === $v ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php } ?></select></div>
<div><label>From date</label>
<input type="date" name="date_from" class="form-control" value="<?php echo zq_e($dateFrom); ?>"></div>
<div><label>To date</label>
<input type="date" name="date_to" class="form-control" value="<?php echo zq_e($dateTo); ?>"></div>
<div><label>Per page</label>
<select name="per_page" class="form-control">
<?php foreach ($perPageOptions as $zqPp) { ?>
<option value="<?php echo (int)$zqPp; ?>"<?php echo $perPage === $zqPp ? ' selected' : ''; ?>><?php echo (int)$zqPp; ?></option>
<?php } ?></select></div>
<div><button type="submit" class="btn btn-primary">Search</button>
<?php if ($search !== '' || $filterStatus !== '' || $dateFrom !== '' || $dateTo !== '' || $listView !== 'working') { ?>
<a class="btn btn-default" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES)); ?>">Clear</a>
<?php } ?></div>
</div>
</form>
<p class="zq-sub"><?php echo $listTotal > 0
    ? 'Showing ' . (($zqPage - 1) * $perPage + 1) . '–' . min($listTotal, $zqPage * $perPage) . ' of ' . (int)$listTotal
    : '0'; ?> quote<?php echo $listTotal === 1 ? '' : 's'; ?>
 &middot; <?php echo $listView === 'archived' ? 'Archived' : ($listView === 'all' ? 'All quotes' : 'Working'); ?>
<?php echo $filterStatus === 'followup' ? ' &middot; Needs follow-up'
    : ($filterStatus !== '' ? ' &middot; ' . zq_e(ZenxQuoteManager::statusLabel($filterStatus)) : ''); ?>
<?php echo $search !== '' ? ' matching &ldquo;' . zq_e($search) . '&rdquo;' : ''; ?>
<?php echo ($dateFrom !== '' || $dateTo !== '') ? ' &middot; ' . zq_e($dateFrom !== '' ? $dateFrom : '…') . ' to ' . zq_e($dateTo !== '' ? $dateTo : '…') : ''; ?></p>
<?php if ($rows === []) { ?><p>No quotes found.</p><?php } else { ?>
<div class="zq-table-wrap">
<table class="table zq-list"><thead><tr>
<th>Quote</th><th>Customer</th><th>Job / items</th><th>Status</th><th>Total</th><th>Valid until / follow-up</th><th></th>
</tr></thead><tbody>
<?php foreach ($rows as $row) {
    $answers = ZenxQuoteManager::questionnaireAnswers($row);
    $source = ZenxQuoteManager::quoteSource($row);
    $items = $rowItems[(int)$row['quote_id']] ?? [];
    $jobBits = [];
    if ((float)($answers['area_sqft'] ?? 0) > 0) {
        $bit = ZenxQuoteManager::qty($answers['area_sqft']) . ' sq ft';
        if ((float)($answers['waste_percent'] ?? 0) > 0) $bit .= ' + ' . ZenxQuoteManager::qty($answers['waste_percent']) . '% waste';
        $jobBits[] = $bit;
    }
    if ((int)($answers['estimated_boxes'] ?? 0) > 0) $jobBits[] = 'est. ' . (int)$answers['estimated_boxes'] . ' boxes';
    if (($answers['install_choice'] ?? '') === 'install') $jobBits[] = 'Installation too';
    elseif (($answers['install_choice'] ?? '') === 'materials_only') $jobBits[] = 'Materials only';
    elseif (($answers['install_choice'] ?? '') === 'not_sure') $jobBits[] = 'Install: not sure';
    $location = ZenxQuoteManager::locationText($row);
    $firstItem = $items[0] ?? null;
?>
<tr>
<td><strong><?php echo zq_e($row['quote_number']); ?></strong>
<span class="zq-sub"><?php echo zq_e(date('M j, Y g:i A', strtotime((string)$row['date_added']))); ?></span>
<span class="badge zq-badge-source"><?php echo zq_e($source['label']); ?></span>
<?php if (trim((string)($row['photo_path'] ?? '')) !== '') { ?> <span class="badge zq-badge-photo" title="Customer photo attached">Photo</span><?php } ?>
<?php if ((int)$row['orders_id'] > 0) { ?><span class="zq-sub">Order #<?php echo (int)$row['orders_id']; ?></span><?php } ?></td>
<td><strong><?php echo zq_e($row['customer_name']); ?></strong>
<?php if (trim((string)$row['customer_company']) !== '') { ?><span class="zq-sub"><?php echo zq_e($row['customer_company']); ?></span><?php } ?>
<?php if (trim((string)$row['customer_phone']) !== '') { ?><span class="zq-sub"><a href="tel:<?php echo zq_e(preg_replace('/[^0-9+]/', '', (string)$row['customer_phone'])); ?>"><?php echo zq_e($row['customer_phone']); ?></a></span><?php } ?>
<span class="zq-sub"><a href="mailto:<?php echo zq_e($row['customer_email']); ?>"><?php echo zq_e($row['customer_email']); ?></a></span></td>
<td><?php if ($firstItem) { ?><?php echo zq_e($firstItem['products_name']); ?>
<?php if (trim((string)$firstItem['products_model']) !== '') { ?><span class="zq-sub"><?php echo zq_e($firstItem['products_model']); ?> &middot; qty <?php echo zq_e(ZenxQuoteManager::qty($firstItem['qty'])); ?><?php echo ($firstItem['unit_basis'] ?? 'each') === 'carton' ? ' cartons' : ''; ?></span><?php } ?>
<?php if (count($items) > 1) { ?><span class="zq-sub">+ <?php echo count($items) - 1; ?> more item<?php echo count($items) > 2 ? 's' : ''; ?></span><?php } ?>
<?php } ?>
<?php if ($jobBits !== []) { ?><span class="zq-sub"><?php echo zq_e(implode(' · ', $jobBits)); ?></span><?php } ?>
<span class="badge zq-badge-fulfill"><?php echo zq_e(ZenxQuoteManager::fulfillmentLabel($row)); ?></span>
<?php if ($location !== '') { ?> <span class="zq-sub" style="display:inline"><?php echo zq_e($location); ?></span><?php } ?></td>
<td><span class="badge zq-badge-<?php echo zq_e($row['status']); ?>"><?php echo zq_e(ZenxQuoteManager::statusLabel((string)$row['status'])); ?></span></td>
<td><?php echo zq_e(ZenxQuoteManager::money((float)$row['total'])); ?>
<?php if (in_array($row['status'], ['new', 'draft'], true)) { ?><span class="zq-sub">not priced yet</span><?php }
elseif ((float)$row['total'] > 0) { $rowTerms = ZenxQuoteManager::paymentTerms($row); ?><span class="zq-sub"><?php echo zq_e(lcfirst($rowTerms['label'])); ?> <?php echo zq_e(ZenxQuoteManager::money((float)$row['total'] * $rowTerms['percent'] / 100)); ?></span><?php } ?></td>
<td><?php echo trim((string)($row['expiry_date'] ?? '')) !== '' && $row['expiry_date'] !== '0000-00-00'
    ? zq_e(date('M j, Y', strtotime((string)$row['expiry_date']))) : '—';
$rowFollow = ZenxQuoteManager::followUpInfo($row);
if ($rowFollow['needs']) { ?><span class="badge zq-badge-followup">Needs follow-up</span><?php }
if (in_array($row['status'], ['sent', 'viewed', 'expired'], true)) {
    if ($rowFollow['days_since_sent'] !== null) {
        ?><span class="zq-sub">sent <?php echo (int)$rowFollow['days_since_sent']; ?> day<?php echo $rowFollow['days_since_sent'] === 1 ? '' : 's'; ?> ago</span><?php
    }
    if ($rowFollow['days_until_expiry'] !== null) {
        ?><span class="zq-sub"><?php echo $rowFollow['days_until_expiry'] < 0
            ? 'expired ' . abs($rowFollow['days_until_expiry']) . ' day' . (abs($rowFollow['days_until_expiry']) === 1 ? '' : 's') . ' ago'
            : ($rowFollow['days_until_expiry'] === 0 ? 'expires today'
                : 'expires in ' . $rowFollow['days_until_expiry'] . ' day' . ($rowFollow['days_until_expiry'] === 1 ? '' : 's')); ?></span><?php
    }
    $rowLastReminder = ZenxQuoteManager::lastReminder((int)$row['quote_id']);
    ?><span class="zq-sub">last reminder: <?php echo $rowLastReminder
        ? zq_e(date('M j', strtotime((string)$rowLastReminder['date_added']))
            . ' (' . $rowLastReminder['kind'] . ')') : 'none'; ?></span><?php
    $rowMode = ZenxQuoteManager::reminderModeFor($row);
    if ($rowMode !== 'auto') {
        ?><span class="zq-sub">reminders: <?php echo zq_e(ZenxQuoteManager::reminderModeLabel($rowMode)); ?></span><?php
    }
} ?></td>
<td><a class="btn btn-primary btn-sm" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$row['quote_id'])); ?>">Open</a>
<?php if (in_array($row['status'], ['sent', 'viewed', 'expired'], true)) {
echo zen_draw_form('zq_reminder_now_' . (int)$row['quote_id'], FILENAME_ZENX_QUOTES,
    'action=reminder_now&quote_id=' . (int)$row['quote_id'], 'post', 'style="display:inline"');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$row['quote_id']);
echo zen_draw_hidden_field('return', 'list'); ?>
<button type="submit" class="btn btn-default btn-sm"
 onclick="return confirm('Email a reminder for quote <?php echo zq_js($row['quote_number']); ?> to <?php echo zq_js($row['customer_email']); ?> now?')">Send reminder now</button>
</form>
<?php } ?></td></tr>
<?php } ?>
</tbody></table>
</div>
<?php if ($listPages > 1) { ?>
<nav class="zq-pager" aria-label="Quote pages">
<?php if ($zqPage > 1) { ?><a class="btn btn-default btn-sm" href="<?php echo zq_url($zqListUrl(['page' => 1])); ?>">&laquo; First</a>
<a class="btn btn-default btn-sm" href="<?php echo zq_url($zqListUrl(['page' => $zqPage - 1])); ?>">&larr; Previous</a><?php } ?>
<?php $zqPagerFrom = max(1, min($zqPage - 2, $listPages - 4)); $zqPagerTo = min($listPages, $zqPagerFrom + 4);
for ($zqPg = $zqPagerFrom; $zqPg <= $zqPagerTo; $zqPg++) {
    if ($zqPg === $zqPage) { ?><span class="btn btn-primary btn-sm" aria-current="page"><?php echo (int)$zqPg; ?></span><?php }
    else { ?><a class="btn btn-default btn-sm" href="<?php echo zq_url($zqListUrl(['page' => $zqPg])); ?>"><?php echo (int)$zqPg; ?></a><?php }
} ?>
<span>Page <?php echo (int)$zqPage; ?> of <?php echo (int)$listPages; ?></span>
<?php if ($zqPage < $listPages) { ?><a class="btn btn-default btn-sm" href="<?php echo zq_url($zqListUrl(['page' => $zqPage + 1])); ?>">Next &rarr;</a>
<a class="btn btn-default btn-sm" href="<?php echo zq_url($zqListUrl(['page' => $listPages])); ?>">Last &raquo;</a><?php } ?>
</nav>
<?php } ?>
<?php } ?>
<?php echo zen_draw_form('zq_reminders', FILENAME_ZENX_QUOTES, 'action=reminders', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<p style="margin-top:14px"><button type="submit" class="btn btn-default btn-sm"
 onclick="return confirm('Run the reminder check now? In Auto mode this emails due customer reminders, expired notices and today\'s digest if it has not gone yet.')">Run reminders now</button>
<small>Mode: <?php echo zq_e(ZenxQuoteManager::reminderModeLabel(ZenxQuoteManager::reminderShopMode())); ?>.
The check also runs by itself once a day when this page is opened (Auto mode sends then),
or from the optional cron script. Preview and settings are under the Settings tab.</small></p>
</form>
</div>
<div class="card"><h3>At a glance</h3>
<p>Win rate: <strong><?php echo zq_e($report['win_rate']); ?>%</strong> &middot;
Won value: <strong><?php echo zq_e(ZenxQuoteManager::money($report['won_value'])); ?></strong> &middot;
New/draft older than <?php echo (int)$reportAgingDays; ?> days: <strong><?php echo (int)$report['aging']; ?></strong></p></div>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
<script>
/* zenX Quote v1.2.11/v1.2.12/v1.2.14 — admin line-item autocomplete + quantity totals.
   Every item row (existing, blank "add" rows, cloned rows, and the
   New quote rows): typing 2+ characters in Item OR Model searches
   the catalog after a short pause. Picking a result fills the whole
   row; typing alone never changes the price, and free-text custom
   items still save exactly as before. */
(function () {
  'use strict';
  var SEARCH_URL = <?php echo json_encode(html_entity_decode(
        zen_href_link(FILENAME_ZENX_QUOTES, 'action=product_search'),
        ENT_QUOTES, 'UTF-8')); ?>;
  var DEBOUNCE_MS = 250;
  var MIN_CHARS = 2;
  var dropdown = null;
  var activeInput = null;
  var results = [];
  var activeIndex = -1;
  var requestSeq = 0;
  var debounceTimer = null;
  var applying = false;

  function isSearchInput(el) {
    return el && el.tagName === 'INPUT' && el.type === 'text'
      && (el.name === 'line_name[]' || el.name === 'line_model[]')
      && el.closest('.zenx-quote-admin');
  }
  function rowOf(el) { return el ? el.closest('tr') : null; }
  function field(row, name) {
    return row ? row.querySelector('[name="' + name + '"]') : null;
  }
  function money(value) {
    return '$' + Number(value || 0).toFixed(2)
      .replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function setLinkLabel(row, text) {
    var label = row ? row.querySelector('.zq-line-link') : null;
    if (label) label.textContent = text;
  }
  function updateAmount(row) {
    if (!row) return;
    var cell = row.querySelector('.zq-line-amount');
    if (!cell) return;
    var qty = parseFloat((field(row, 'line_qty[]') || {}).value) || 0;
    var price = parseFloat((field(row, 'line_price[]') || {}).value) || 0;
    var name = field(row, 'line_name[]');
    cell.textContent = name && name.value.trim() !== '' && qty > 0
      ? money(qty * price) : '';
  }
  /* Snapshot of the catalog name/model this row is linked to. Rows
     rendered linked start with their saved values as the snapshot;
     editing name/model away from it unlinks the row (custom item)
     so a renamed line never silently points at the wrong product. */
  function snapshot(row) {
    if (!row) return null;
    if (!row.dataset.zqSnapName && !row.dataset.zqSnapModel) {
      var pid = field(row, 'line_products_id[]');
      if (pid && parseInt(pid.value, 10) > 0) {
        row.dataset.zqSnapName = (field(row, 'line_name[]') || {}).value || '';
        row.dataset.zqSnapModel = (field(row, 'line_model[]') || {}).value || '';
      }
    }
    return row.dataset.zqSnapName !== undefined
      ? { name: row.dataset.zqSnapName, model: row.dataset.zqSnapModel || '' }
      : null;
  }
  function checkCustom(row) {
    if (!row || applying) return;
    var pid = field(row, 'line_products_id[]');
    if (!pid || parseInt(pid.value, 10) <= 0) return;
    var snap = snapshot(row);
    if (!snap) return;
    var name = (field(row, 'line_name[]') || {}).value || '';
    var model = (field(row, 'line_model[]') || {}).value || '';
    if (name !== snap.name || model !== snap.model) {
      pid.value = '0';
      delete row.dataset.zqSnapName;
      delete row.dataset.zqSnapModel;
      var resolve = row.querySelector('input[type="checkbox"][name^="line_resolve"]');
      if (resolve) resolve.checked = false;
      row.dataset.zqCartonLb = '0';
      row.dataset.zqPerSqftLb = '0';
      row.dataset.zqEachLb = '0';
      row.dataset.zqCoverageFallback = '0';
      setLinkLabel(row, 'Custom item (not linked to catalog)');
      updateQtyTotals();
    }
  }

  /* Quantity totals (v1.2.14): total boxes/cartons, sq ft and
     weight from the rows as they are on the page, mirroring
     ZenxQuoteManager::quantityTotals() on the server. Weight
     parts ride on each row (data-zq-*-lb) from the catalog
     product; free-text rows have none and mark weight partial. */
  function fmtBoxes(v) {
    return String(Math.round(v * 100) / 100)
      .replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function fmtSqft(v) {
    return v.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function updateQtyTotals() {
    document.querySelectorAll('.zq-qty-totals').forEach(function (box) {
      var card = box.closest('.card');
      if (!card) return;
      var boxes = 0, sqft = 0, weight = 0;
      var boxesKnown = false, sqftKnown = false, weightKnown = false;
      var boxesComplete = true, sqftComplete = true, weightComplete = true;
      var anyLine = false;
      card.querySelectorAll('tbody tr').forEach(function (row) {
        var name = field(row, 'line_name[]');
        if (!name || name.value.trim() === '') return;
        var qty = parseFloat((field(row, 'line_qty[]') || {}).value) || 0;
        if (qty <= 0) return;
        anyLine = true;
        var basis = (field(row, 'line_unit_basis[]') || {}).value || 'each';
        var coverage = parseFloat((field(row, 'line_coverage[]') || {}).value) || 0;
        var area = parseFloat((field(row, 'line_area[]') || {}).value) || 0;
        var cartonLb = parseFloat(row.dataset.zqCartonLb) || 0;
        var perSqftLb = parseFloat(row.dataset.zqPerSqftLb) || 0;
        var eachLb = parseFloat(row.dataset.zqEachLb) || 0;
        var covFallback = parseFloat(row.dataset.zqCoverageFallback) || 0;
        var lineWeight = null;
        if (basis === 'carton') {
          if (coverage <= 0 && area > 0) {
            boxesComplete = false;
            sqft += area; sqftKnown = true;
          } else {
            boxes += qty; boxesKnown = true;
            if (coverage > 0) { sqft += qty * coverage; sqftKnown = true; }
            else if (area > 0) { sqft += area; sqftKnown = true; }
            else sqftComplete = false;
            if (cartonLb > 0) lineWeight = qty * cartonLb;
            else if (perSqftLb > 0) {
              var cov = coverage > 0 ? coverage : covFallback;
              if (cov > 0) lineWeight = qty * cov * perSqftLb;
            } else if (eachLb > 0) lineWeight = qty * eachLb;
          }
        } else if (basis === 'sqft') {
          sqft += qty; sqftKnown = true;
          if (coverage > 0) {
            boxes += Math.ceil(qty / coverage - 1e-9); boxesKnown = true;
          } else boxesComplete = false;
          if (perSqftLb > 0) lineWeight = qty * perSqftLb;
          else if (cartonLb > 0 && coverage > 0) {
            lineWeight = qty / coverage * cartonLb;
          }
        } else if (eachLb > 0) {
          lineWeight = qty * eachLb;
        }
        if (lineWeight !== null && lineWeight > 0) {
          weight += lineWeight; weightKnown = true;
        } else weightComplete = false;
      });
      var parts = [];
      if (anyLine && boxesKnown) {
        parts.push('Total boxes/cartons: ' + fmtBoxes(boxes)
          + (boxesComplete ? '' : ' (partial — some lines to be confirmed)'));
      }
      if (anyLine && sqftKnown) {
        parts.push('Total sq ft: ' + fmtSqft(sqft) + ' sq ft'
          + (sqftComplete ? '' : ' (partial)'));
      }
      if (anyLine && weightKnown) {
        parts.push('Total weight: '
          + String(Math.round(weight)).replace(/\B(?=(\d{3})+(?!\d))/g, ',')
          + ' lb' + (weightComplete ? ''
            : ' (partial — some lines have no catalog weight)'));
      }
      box.textContent = parts.join(' · ');
      box.style.display = parts.length ? '' : 'none';
    });
  }
  document.addEventListener('input', function (e) {
    var el = e.target;
    if (el && ['line_name[]', 'line_model[]', 'line_qty[]',
        'line_coverage[]', 'line_area[]'].indexOf(el.name) !== -1) {
      updateQtyTotals();
    }
  });

  function ensureDropdown() {
    if (dropdown) return dropdown;
    dropdown = document.createElement('div');
    dropdown.className = 'zq-ac-dropdown';
    dropdown.setAttribute('role', 'listbox');
    dropdown.style.display = 'none';
    document.body.appendChild(dropdown);
    dropdown.addEventListener('mousedown', function (e) {
      /* Keep focus in the input so blur does not close us first. */
      e.preventDefault();
      var item = e.target.closest('.zq-ac-item');
      if (item) selectResult(parseInt(item.dataset.index, 10));
    });
    dropdown.addEventListener('mousemove', function (e) {
      var item = e.target.closest('.zq-ac-item');
      if (item) setActive(parseInt(item.dataset.index, 10), false);
    });
    return dropdown;
  }
  function positionDropdown() {
    if (!dropdown || !activeInput || dropdown.style.display === 'none') return;
    var rect = activeInput.getBoundingClientRect();
    var width = Math.min(Math.max(rect.width, 440), window.innerWidth - 16);
    var left = Math.min(rect.left, window.innerWidth - width - 8);
    dropdown.style.width = width + 'px';
    dropdown.style.left = Math.max(8, left) + 'px';
    var below = window.innerHeight - rect.bottom;
    if (below < 240 && rect.top > below) {
      dropdown.style.top = '';
      dropdown.style.bottom = (window.innerHeight - rect.top + 2) + 'px';
      dropdown.style.maxHeight = Math.max(140, rect.top - 12) + 'px';
    } else {
      dropdown.style.bottom = '';
      dropdown.style.top = (rect.bottom + 2) + 'px';
      dropdown.style.maxHeight = Math.max(140, below - 12) + 'px';
    }
  }
  function closeDropdown() {
    if (dropdown) dropdown.style.display = 'none';
    results = [];
    activeIndex = -1;
    if (activeInput) activeInput.setAttribute('aria-expanded', 'false');
  }
  function setActive(index, scroll) {
    activeIndex = index;
    if (!dropdown) return;
    Array.prototype.forEach.call(
      dropdown.querySelectorAll('.zq-ac-item'), function (item, i) {
        item.classList.toggle('zq-ac-active', i === index);
        item.setAttribute('aria-selected', i === index ? 'true' : 'false');
        if (i === index && scroll) item.scrollIntoView({ block: 'nearest' });
      });
  }
  function highlightedText(text, term) {
    var span = document.createElement('span');
    var hay = String(text || '');
    var idx = term ? hay.toLowerCase().indexOf(term.toLowerCase()) : -1;
    if (idx < 0) { span.textContent = hay; return span; }
    span.appendChild(document.createTextNode(hay.slice(0, idx)));
    var mark = document.createElement('mark');
    mark.textContent = hay.slice(idx, idx + term.length);
    span.appendChild(mark);
    span.appendChild(document.createTextNode(hay.slice(idx + term.length)));
    return span;
  }
  function renderResults(term) {
    var box = ensureDropdown();
    box.textContent = '';
    if (!results.length) {
      var empty = document.createElement('div');
      empty.className = 'zq-ac-empty';
      empty.textContent = 'No catalog match — keep typing, or leave it '
        + 'as a custom item and type the price yourself.';
      box.appendChild(empty);
    }
    results.forEach(function (product, i) {
      var item = document.createElement('div');
      item.className = 'zq-ac-item';
      item.dataset.index = i;
      item.setAttribute('role', 'option');
      item.setAttribute('aria-selected', 'false');
      if (product.image_url) {
        var img = document.createElement('img');
        img.className = 'zq-ac-thumb';
        img.src = product.image_url;
        img.alt = '';
        img.loading = 'lazy';
        img.addEventListener('error', function () { img.remove(); });
        item.appendChild(img);
      } else {
        var blank = document.createElement('span');
        blank.className = 'zq-ac-thumb zq-ac-thumb-blank';
        blank.textContent = 'No photo';
        item.appendChild(blank);
      }
      var main = document.createElement('span');
      main.className = 'zq-ac-main';
      var nameLine = document.createElement('span');
      nameLine.className = 'zq-ac-name';
      nameLine.appendChild(highlightedText(product.name, term));
      main.appendChild(nameLine);
      var meta = [];
      if (product.model) meta.push('Model ' + product.model);
      if (product.manufacturer) meta.push(product.manufacturer);
      meta.push(product.stock_label || '');
      var metaLine = document.createElement('span');
      metaLine.className = 'zq-ac-meta';
      metaLine.textContent = meta.filter(Boolean).join(' · ');
      main.appendChild(metaLine);
      item.appendChild(main);
      var price = document.createElement('span');
      price.className = 'zq-ac-price';
      price.textContent = product.price_context
        || money(product.unit_price);
      item.appendChild(price);
      box.appendChild(item);
    });
    box.style.display = 'block';
    if (activeInput) activeInput.setAttribute('aria-expanded', 'true');
    setActive(results.length ? 0 : -1, false);
    positionDropdown();
  }
  function search(input) {
    var term = input.value.trim();
    if (term.length < MIN_CHARS) { closeDropdown(); return; }
    var form = input.closest('form');
    var token = form
      ? form.querySelector('input[name="securityToken"]') : null;
    var body = new FormData();
    body.append('securityToken', token ? token.value : '');
    body.append('term', term);
    var seq = ++requestSeq;
    fetch(SEARCH_URL, {
      method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (response) { return response.json(); })
      .then(function (data) {
        if (seq !== requestSeq || activeInput !== input) return;
        results = (data && data.results) || [];
        renderResults(term);
      }).catch(function () {
        if (seq === requestSeq) closeDropdown();
      });
  }
  function selectResult(index) {
    var product = results[index];
    var input = activeInput;
    if (!product || !input) return;
    var row = rowOf(input);
    if (!row) return;
    applying = true;
    var name = field(row, 'line_name[]');
    var model = field(row, 'line_model[]');
    var pid = field(row, 'line_products_id[]');
    var price = field(row, 'line_price[]');
    var coverage = field(row, 'line_coverage[]');
    var basis = field(row, 'line_unit_basis[]');
    var qty = field(row, 'line_qty[]');
    if (name) name.value = product.name || '';
    if (model) model.value = product.model || '';
    if (pid) pid.value = product.products_id;
    if (price) price.value = Number(product.unit_price || 0).toFixed(2);
    if (coverage) {
      coverage.value = Number(product.coverage_sqft) > 0
        ? product.coverage_sqft : '';
    }
    if (basis) basis.value = product.unit_basis || 'each';
    var resolve = row.querySelector(
      'input[type="checkbox"][name^="line_resolve"]');
    if (resolve) resolve.checked = false;
    row.dataset.zqSnapName = product.name || '';
    row.dataset.zqSnapModel = product.model || '';
    var basisNote = product.unit_basis === 'carton' ? ' · per carton'
      : (product.unit_basis === 'sqft' ? ' · per sq ft' : '');
    setLinkLabel(row, 'Catalog #' + product.products_id + basisNote
      + (product.coverage_sqft > 0
        ? ' · ' + product.coverage_sqft + ' sq ft/carton' : '')
      + ' · ' + (product.stock_label || ''));
    var wp = product.weight_parts || {};
    row.dataset.zqCartonLb = wp.carton_lb || 0;
    row.dataset.zqPerSqftLb = wp.per_sqft_lb || 0;
    row.dataset.zqEachLb = wp.each_lb || 0;
    row.dataset.zqCoverageFallback = wp.coverage_fallback || 0;
    if (qty && !(parseFloat(qty.value) > 0)) qty.value = 1;
    updateAmount(row);
    updateQtyTotals();
    applying = false;
    if (window.zqTaxAfterRowChange) window.zqTaxAfterRowChange(row);
    closeDropdown();
    if (qty) { qty.focus(); qty.select(); }
  }

  document.addEventListener('input', function (e) {
    var el = e.target;
    if (el && (el.name === 'line_qty[]' || el.name === 'line_price[]')) {
      updateAmount(rowOf(el));
      return;
    }
    if (!isSearchInput(el)) return;
    activeInput = el;
    el.setAttribute('aria-autocomplete', 'list');
    checkCustom(rowOf(el));
    window.clearTimeout(debounceTimer);
    if (el.value.trim().length < MIN_CHARS) { closeDropdown(); return; }
    debounceTimer = window.setTimeout(function () { search(el); },
      DEBOUNCE_MS);
  });
  document.addEventListener('focusin', function (e) {
    if (isSearchInput(e.target)) {
      activeInput = e.target;
      e.target.setAttribute('autocomplete', 'off');
      snapshot(rowOf(e.target));
    }
  });
  document.addEventListener('focusout', function (e) {
    if (isSearchInput(e.target)) {
      window.setTimeout(function () {
        if (document.activeElement !== activeInput) closeDropdown();
      }, 120);
    }
  });
  document.addEventListener('keydown', function (e) {
    if (!isSearchInput(e.target)) return;
    var open = dropdown && dropdown.style.display !== 'none'
      && results.length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      if (!open) {
        activeInput = e.target;
        search(e.target);
        return;
      }
      e.preventDefault();
      var next = e.key === 'ArrowDown'
        ? Math.min(results.length - 1, activeIndex + 1)
        : Math.max(0, activeIndex - 1);
      setActive(next, true);
    } else if (e.key === 'Enter' && open && activeIndex >= 0) {
      /* Pick the highlighted product instead of submitting. */
      e.preventDefault();
      selectResult(activeIndex);
    } else if (e.key === 'Escape') {
      closeDropdown();
    } else if (e.key === 'Tab') {
      closeDropdown();
    }
  });
  document.addEventListener('click', function (e) {
    var addBtn = e.target.closest('.zq-add-item');
    if (addBtn) {
      var table = addBtn.closest('.card')
        ? addBtn.closest('.card').querySelector('table') : null;
      var tbody = table ? table.querySelector('tbody') : null;
      if (!tbody || !tbody.rows.length) return;
      var clone = tbody.rows[tbody.rows.length - 1].cloneNode(true);
      Array.prototype.forEach.call(
        clone.querySelectorAll('input'), function (input) {
          if (input.type === 'checkbox') {
            /* Indexed checkboxes: give the clone the next index
               so it never collides with an existing row. Taxable
               starts ticked; link-by-model starts unticked. */
            var isTaxable = input.name.indexOf('line_taxable') === 0;
            input.checked = isTaxable;
            input.name = (isTaxable ? 'line_taxable[' : 'line_resolve[')
              + tbody.rows.length + ']';
            delete input.dataset.zqTouched;
            delete input.dataset.zqAutoOff;
          } else if (input.name === 'line_qty[]') {
            input.value = 1;
          } else if (input.name === 'line_products_id[]') {
            input.value = '0';
          } else if (input.name === 'line_unit_basis[]') {
            input.value = 'each';
          } else {
            input.value = '';
          }
        });
      Array.prototype.forEach.call(
        clone.querySelectorAll('select'), function (select) {
          if (select.name.indexOf('line_service') === 0) {
            select.name = 'line_service[' + tbody.rows.length + ']';
            select.value = '';
          }
        });
      Array.prototype.forEach.call(
        clone.querySelectorAll('.zq-line-options'), function (node) {
          node.remove();
        });
      delete clone.dataset.zqSnapName;
      delete clone.dataset.zqSnapModel;
      clone.dataset.zqCartonLb = '0';
      clone.dataset.zqPerSqftLb = '0';
      clone.dataset.zqEachLb = '0';
      clone.dataset.zqCoverageFallback = '0';
      var amount = clone.querySelector('.zq-line-amount');
      if (amount) amount.textContent = '';
      setLinkLabel(clone, '');
      tbody.appendChild(clone);
      updateQtyTotals();
      if (window.zqTaxRecalcAll) window.zqTaxRecalcAll();
      var first = field(clone, 'line_name[]');
      if (first) first.focus();
      return;
    }
    if (dropdown && dropdown.style.display !== 'none'
        && !dropdown.contains(e.target) && e.target !== activeInput) {
      closeDropdown();
    }
  });
  updateQtyTotals();
  window.addEventListener('resize', positionDropdown);
  window.addEventListener('scroll', positionDropdown, true);
})();
</script>
<script>
(function () {
  var zip = document.getElementById('zq-new-dest-zip');
  if (!zip) return;
  var state = document.getElementById('zq-new-dest-state');
  var city = document.getElementById('zq-new-dest-city');
  var hint = document.getElementById('zq-new-dest-hint');
  var choice = document.getElementById('zq-new-tax-choice');
  var note = document.getElementById('zq-new-tax-note');
  var ranges = [[6,9,'PR'],[10,27,'MA'],[28,29,'RI'],[30,38,'NH'],[39,49,'ME'],
    [50,59,'VT'],[60,69,'CT'],[70,89,'NJ'],[100,149,'NY'],[150,196,'PA'],
    [197,199,'DE'],[200,205,'DC'],[206,219,'MD'],[220,246,'VA'],[247,268,'WV'],
    [270,289,'NC'],[290,299,'SC'],[300,319,'GA'],[320,349,'FL'],[350,369,'AL'],
    [370,385,'TN'],[386,397,'MS'],[398,399,'GA'],[400,427,'KY'],[430,458,'OH'],
    [460,479,'IN'],[480,499,'MI'],[500,528,'IA'],[530,549,'WI'],[550,567,'MN'],
    [570,577,'SD'],[580,588,'ND'],[590,599,'MT'],[600,629,'IL'],[630,658,'MO'],
    [660,679,'KS'],[680,693,'NE'],[700,714,'LA'],[716,729,'AR'],[730,749,'OK'],
    [750,799,'TX'],[800,816,'CO'],[820,831,'WY'],[832,838,'ID'],[840,847,'UT'],
    [850,865,'AZ'],[870,884,'NM'],[885,885,'TX'],[889,898,'NV'],[900,961,'CA'],
    [967,968,'HI'],[970,979,'OR'],[980,994,'WA'],[995,999,'AK']];
  function stateForZip(z) {
    var m = /^(\d{3})\d{2}(-\d{4})?$/.exec(String(z || '').trim());
    if (!m) return '';
    var p = parseInt(m[1], 10);
    for (var i = 0; i < ranges.length; i++) {
      if (p >= ranges[i][0] && p <= ranges[i][1]) return ranges[i][2];
    }
    return '';
  }
  function sync(fromZip) {
    if (fromZip) { var zs = stateForZip(zip.value); if (zs) state.value = zs; }
    var zs2 = stateForZip(zip.value);
    hint.textContent = (zs2 && state.value && zs2 !== state.value)
      ? 'ZIP ' + zip.value.trim() + ' is in ' + zs2 + ', not ' + state.value + '.'
      : '';
    var home = choice.getAttribute('data-home-state') || '';
    var exempt = null;
    if (choice.value === 'exempt') exempt = true;
    else if (choice.value === 'charge') exempt = false;
    else if (home && state.value) exempt = state.value !== home;
    note.textContent = exempt === null
      ? 'Auto: enter destination ZIP/state to decide tax.'
      : (exempt ? 'Tax exempt.' : 'Charge tax.');
    if (exempt !== null) {
      var field = document.querySelector('[data-zq-tax] [name="tax_exempt"]');
      if (field) field.value = exempt ? '1' : '0';
      if (window.zqTaxRecalcAll) window.zqTaxRecalcAll();
    }
  }
  zip.addEventListener('input', function () { sync(true); });
  state.addEventListener('change', function () { sync(false); });
  choice.addEventListener('change', function () { sync(false); });
  zip.closest('form').addEventListener('submit', function (e) {
    var zs = stateForZip(zip.value);
    if ((zip.value.trim() || city.value.trim())
        && (!city.value.trim() || !state.value
            || !/^\d{5}(-\d{4})?$/.test(zip.value.trim())
            || (zs && zs !== state.value))) {
      e.preventDefault();
      alert('Fix destination town/state/ZIP first — ZIP and state must match.');
      zip.focus();
    }
  });
  sync(false);
  setTimeout(function () { sync(false); }, 0);
})();
</script>
<script>
/* zenX Quote v1.2.12 — auto tax + Tax Exempt button.
   Auto mode: Tax prefills on new/draft quotes and recalculates
   live as items / discount / shipping change. Typing in the Tax
   box sets a manual override that sticks; Recalculate returns
   to auto. Tax Exempt zeroes tax and keeps it zero through
   edits until clicked again. Labor/installation lines are
   excluded by their Taxable tick (a line named like labor
   unticks itself until staff tick it by hand). Sent quotes keep
   their tax until Revise & resend. The server re-resolves the
   same rules on save, so this is display + convenience only. */
(function () {
  'use strict';
  function num(el) { return el ? (parseFloat(el.value) || 0) : 0; }
  function money(v) {
    return '$' + Number(v || 0).toFixed(2)
      .replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  }
  function laborLike(name) {
    var n = String(name || '').toLowerCase().trim();
    if (!n) return false;
    var labor = /\b(labor|labour)\b/.test(n);
    if (/\b(kit|kits|supplies|supply)\b/.test(n)) return false;
    if (labor) return true;
    if (/\b(materials?|products?)\b/.test(n)) return false;
    return /^(installation|installing|install)\b/.test(n);
  }
  function taxableBox(row) {
    return row ? row.querySelector('input[type="checkbox"][name^="line_taxable"]') : null;
  }
  function syncLabor(row) {
    if (!row) return;
    var box = taxableBox(row);
    var name = row.querySelector('[name="line_name[]"]');
    if (!box || !name || box.dataset.zqTouched) return;
    if (laborLike(name.value)) {
      if (box.checked) { box.checked = false; box.dataset.zqAutoOff = '1'; }
    } else if (box.dataset.zqAutoOff) {
      box.checked = true;
      delete box.dataset.zqAutoOff;
    }
  }
  function taxableBase(form, onShipping) {
    var base = 0;
    form.querySelectorAll('[name="line_name[]"]').forEach(function (nameEl) {
      var row = nameEl.closest('tr');
      if (!row || nameEl.value.trim() === '') return;
      var qty = num(row.querySelector('[name="line_qty[]"]'));
      var price = num(row.querySelector('[name="line_price[]"]'));
      var box = taxableBox(row);
      if (qty > 0 && (!box || box.checked)) base += qty * price;
    });
    base -= num(form.querySelector('[name="discount_amount"]'));
    if (onShipping) base += num(form.querySelector('[name="shipping_amount"]'));
    return Math.max(0, Math.round(base * 100) / 100);
  }

  var boxes = [];
  document.querySelectorAll('[data-zq-tax]').forEach(function (box) {
    var form = box.closest('form');
    if (!form) return;
    var state = {
      box: box, form: form,
      rate: parseFloat(box.dataset.rate) || 0,
      auto: box.dataset.mode === 'auto',
      onShipping: box.dataset.onShipping === '1',
      editable: box.dataset.editable === '1',
      amount: box.querySelector('.zq-tax-amount'),
      exemptBtn: box.querySelector('.zq-tax-exempt-btn'),
      recalcBtn: box.querySelector('.zq-tax-recalc-btn'),
      exemptField: box.querySelector('[name="tax_exempt"]'),
      overrideField: box.querySelector('[name="tax_override"]'),
      banner: box.querySelector('.zq-tax-exempt-banner'),
      note: box.querySelector('.zq-tax-note'),
      stateLabel: box.querySelector('.zq-tax-state'),
      prevTax: 0, setting: false
    };
    state.prevTax = num(state.amount);
    boxes.push(state);

    function exempt() { return state.exemptField.value === '1'; }
    function override() { return state.overrideField.value === '1'; }
    function autoAmount() {
      return Math.round(taxableBase(form, state.onShipping)
        * state.rate) / 100;
    }
    function setAmount(v) {
      state.setting = true;
      state.amount.value = Number(v || 0).toFixed(2);
      state.setting = false;
    }
    function render(forceCalc) {
      var isExempt = exempt();
      var isOverride = override();
      if (isExempt) {
        setAmount(0);
      } else if (!isOverride && state.auto
          && (state.editable || forceCalc)) {
        setAmount(autoAmount());
      }
      state.exemptBtn.classList.toggle('active', isExempt);
      state.exemptBtn.setAttribute('aria-pressed', isExempt ? 'true' : 'false');
      state.exemptBtn.textContent = isExempt ? 'Tax exempt ✓' : 'Tax exempt';
      state.banner.hidden = !isExempt;
      state.recalcBtn.hidden = !(isOverride && !isExempt && state.auto);
      state.stateLabel.textContent = isExempt ? '— exempt'
        : (isOverride ? '— manual override' : '');
      var base = taxableBase(form, state.onShipping);
      if (isExempt) {
        state.note.textContent = 'Tax exempt — tax is $0.00 and stays '
          + '$0.00 through edits and saves until you click Tax exempt again.';
      } else if (isOverride) {
        state.note.textContent = 'Manual tax override — your typed amount '
          + 'sticks through item edits.'
          + (state.auto ? ' Recalculate returns to auto (' + state.rate + '%).' : '');
      } else if (state.auto && state.editable) {
        state.note.textContent = 'Auto tax: ' + state.rate + '% × '
          + money(base) + ' taxable (taxable lines minus discount'
          + (state.onShipping ? ', plus shipping' : '; shipping is not taxed')
          + '). Untick Taxable on labor/installation lines to exclude '
          + 'them. Type in the box to override.';
      } else if (state.auto) {
        state.note.textContent = 'This quote was already sent, so its tax '
          + 'stays as sent. Revise & resend recalculates auto tax ('
          + state.rate + '%); typing a tax or clicking Tax exempt '
          + 'changes it on purpose.';
      } else {
        state.note.textContent = 'Manual tax mode (Settings > Pricing & '
          + 'terms): type the tax amount. Tax exempt zeroes it.';
      }
    }
    state.render = render;
    if (exempt()) state.prevTax = autoAmount();

    state.amount.addEventListener('input', function () {
      if (state.setting) return;
      /* Typing a tax is a manual override; typing while exempt
         turns exemption off and keeps the typed amount. */
      state.exemptField.value = '0';
      state.overrideField.value = '1';
      render(false);
    });
    state.exemptBtn.addEventListener('click', function () {
      if (exempt()) {
        state.exemptField.value = '0';
        state.overrideField.value = '0';
        if (state.auto) {
          render(true);
        } else {
          setAmount(state.prevTax);
          render(false);
        }
      } else {
        state.prevTax = num(state.amount);
        state.exemptField.value = '1';
        state.overrideField.value = '0';
        render(false);
      }
    });
    state.recalcBtn.addEventListener('click', function () {
      state.overrideField.value = '0';
      render(true);
    });
    render(false);
  });
  if (!boxes.length) return;

  function renderAll(forceCalc) {
    boxes.forEach(function (state) { state.render(forceCalc); });
  }
  window.zqTaxRecalcAll = function () { renderAll(false); };
  window.zqTaxAfterRowChange = function (row) {
    syncLabor(row);
    renderAll(false);
  };
  /* Discount % -> Discount $ live (2026-12-28): % of the lines
     subtotal, matching the server conversion on save. Typing
     the $ amount directly clears the % so the two never fight. */
  function syncDiscountPercent(form) {
    var pctEl = form.querySelector('[name="discount_percent"]');
    var amtEl = form.querySelector('[name="discount_amount"]');
    if (!pctEl || !amtEl) return;
    var pct = Math.max(0, Math.min(100, num(pctEl)));
    if (!(pct > 0)) return;
    var subtotal = 0;
    form.querySelectorAll('[name="line_name[]"]').forEach(function (nameEl) {
      var row = nameEl.closest('tr');
      if (!row || nameEl.value.trim() === '') return;
      var qty = num(row.querySelector('[name="line_qty[]"]'));
      var price = num(row.querySelector('[name="line_price[]"]'));
      if (qty > 0) subtotal += qty * price;
    });
    amtEl.value = (Math.round(subtotal * pct) / 100).toFixed(2);
  }
  document.addEventListener('input', function (e) {
    var el = e.target;
    if (!el || !el.name) return;
    if (el.name === 'line_name[]') syncLabor(el.closest('tr'));
    var form = el.closest ? el.closest('form') : null;
    if (form && (el.name === 'discount_percent'
        || el.name === 'line_qty[]' || el.name === 'line_price[]'
        || el.name === 'line_name[]')) {
      syncDiscountPercent(form);
    }
    if (form && el.name === 'discount_amount') {
      var pctEl = form.querySelector('[name="discount_percent"]');
      if (pctEl) pctEl.value = '';
    }
    if (['line_name[]', 'line_qty[]', 'line_price[]',
        'discount_amount', 'discount_percent',
        'shipping_amount'].indexOf(el.name) >= 0) {
      renderAll(false);
    }
  });
  document.addEventListener('change', function (e) {
    var el = e.target;
    if (el && el.type === 'checkbox'
        && el.name.indexOf('line_taxable') === 0) {
      el.dataset.zqTouched = '1';
      delete el.dataset.zqAutoOff;
      renderAll(false);
    }
  });
})();
</script>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
