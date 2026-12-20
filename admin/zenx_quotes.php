<?php
/**
 * zenX Quote-to-Order & Pay Link — admin.
 * Quote inbox, line editor (catalog + free-text), pricing, deposit,
 * expiry, duplicate/revise with versions, send pay link, convert,
 * settings, and reports.
 */
require 'includes/application_top.php';
require_once __DIR__ . '/includes/classes/ZenxQuoteManager.php';

function zq_e($v) { return ZenxQuoteManager::e($v); }
function zq_url($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8', false); }
$adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0;
$action = (string)($_GET['action'] ?? '');
$quoteId = (int)($_GET['quote_id'] ?? $_POST['quote_id'] ?? 0);

ZenxQuoteManager::expireSweep();

/** Save detail form (fields + lines). Returns error string. */
function zq_save_quote($quoteId, $adminId)
{
    global $db;
    $quote = ZenxQuoteManager::getQuote($quoteId);
    if (!$quote) return 'Quote not found';
    $expiry = trim((string)($_POST['expiry_date'] ?? ''));
    $expirySql = preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry) ? "'" . $expiry . "'" : 'NULL';
    $db->Execute("UPDATE " . ZenxQuoteManager::quotesTable() . " SET"
        . " customer_name = '" . zen_db_input(substr(trim((string)($_POST['customer_name'] ?? $quote['customer_name'])), 0, 128)) . "'"
        . ", customer_email = '" . zen_db_input(substr(trim((string)($_POST['customer_email'] ?? $quote['customer_email'])), 0, 255)) . "'"
        . ", customer_phone = '" . zen_db_input(substr(trim((string)($_POST['customer_phone'] ?? '')), 0, 64)) . "'"
        . ", customer_company = '" . zen_db_input(substr(trim((string)($_POST['customer_company'] ?? '')), 0, 128)) . "'"
        . ", fulfillment = '" . (in_array(($_POST['fulfillment'] ?? ''), ['delivery', 'pickup', 'either'], true) ? $_POST['fulfillment'] : 'either') . "'"
        . ", shipping_amount = " . round(max(0.0, (float)($_POST['shipping_amount'] ?? 0)), 2)
        . ", tax_amount = " . round(max(0.0, (float)($_POST['tax_amount'] ?? 0)), 2)
        . ", discount_amount = " . round(max(0.0, (float)($_POST['discount_amount'] ?? 0)), 2)
        . ", deposit_percent = " . max(0.0, min(100.0, (float)($_POST['deposit_percent'] ?? 0)))
        . ", expiry_date = " . $expirySql
        . ", customer_message = '" . zen_db_input(substr(trim((string)($_POST['customer_message'] ?? '')), 0, 4000)) . "'"
        . ", admin_notes = '" . zen_db_input(substr(trim((string)($_POST['admin_notes'] ?? '')), 0, 4000)) . "'"
        . ", last_modified = NOW() WHERE quote_id = " . $quoteId);
    // Lines: replace wholesale from the form (blank name or qty 0 = removed).
    $names = is_array($_POST['line_name'] ?? null) ? $_POST['line_name'] : [];
    $db->Execute("DELETE FROM " . ZenxQuoteManager::itemsTable() . " WHERE quote_id = " . $quoteId);
    foreach ($names as $i => $lineName) {
        $qty = (float)($_POST['line_qty'][$i] ?? 0);
        if (trim((string)$lineName) === '' || $qty <= 0) continue;
        $pid = (int)($_POST['line_products_id'][$i] ?? 0);
        $model = substr(trim((string)($_POST['line_model'][$i] ?? '')), 0, 64);
        // Resolve a catalog product by model when no id was carried.
        if ($pid <= 0 && $model !== '' && !empty($_POST['line_resolve'][$i])) {
            $p = ZenxQuoteManager::productByModel($model);
            if ($p) $pid = (int)$p['products_id'];
        }
        ZenxQuoteManager::insertItem($quoteId, [
            'products_id' => $pid, 'name' => (string)$lineName, 'model' => $model,
            'qty' => $qty, 'unit_price' => (float)($_POST['line_price'][$i] ?? 0),
            'area_sqft' => (float)($_POST['line_area'][$i] ?? 0),
            'coverage_sqft' => (float)($_POST['line_coverage'][$i] ?? 0),
            'waste_percent' => (float)($_POST['line_waste'][$i] ?? 0),
            'unit_basis' => (string)($_POST['line_unit_basis'][$i] ?? 'each'),
            'attributes' => (string)($_POST['line_attributes'][$i] ?? ''),
            'note' => (string)($_POST['line_note'][$i] ?? ''),
        ]);
    }
    ZenxQuoteManager::refreshTotals($quoteId);
    return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || !is_string($_POST['securityToken']) || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES));
    }
    if ($action === 'settings') {
        $keys = ['ZENX_QUOTE_ENABLED', 'ZENX_QUOTE_BUTTON_MODE', 'ZENX_QUOTE_BUTTON_PLACEMENT',
            'ZENX_QUOTE_BUTTON_SCOPE', 'ZENX_QUOTE_BUTTON_CATEGORIES', 'ZENX_QUOTE_ALLOW_GUEST',
            'ZENX_QUOTE_REQUIRE_PHONE', 'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS', 'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT',
            'ZENX_QUOTE_REMINDER_DAYS', 'ZENX_QUOTE_TERMS', 'ZENX_QUOTE_EMAIL_CUSTOMER',
            'ZENX_QUOTE_EMAIL_ADMIN', 'ZENX_QUOTE_ADMIN_EMAIL', 'ZENX_QUOTE_AREA_ENABLED',
            'ZENX_QUOTE_AREA_CATEGORIES', 'ZENX_QUOTE_AREA_WASTE_PERCENT', 'ZENX_QUOTE_AREA_PRICE_BASIS'];
        foreach ($keys as $key) {
            if (!isset($_POST[$key]) || !is_string($_POST[$key])) continue;
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '"
                . zen_db_input(trim($_POST[$key])) . "', last_modified = NOW()"
                . " WHERE configuration_key = '" . $key . "'");
        }
        $messageStack->add_session('zenX Quote settings saved', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=settings'));
    }
    if ($action === 'create') {
        $lines = [];
        $names = is_array($_POST['line_name'] ?? null) ? $_POST['line_name'] : [];
        foreach ($names as $i => $lineName) {
            if (trim((string)$lineName) === '') continue;
            $model = substr(trim((string)($_POST['line_model'][$i] ?? '')), 0, 64);
            $pid = 0; $price = (float)($_POST['line_price'][$i] ?? 0);
            if ($model !== '') {
                $p = ZenxQuoteManager::productByModel($model);
                if ($p) {
                    $pid = (int)$p['products_id'];
                    if (trim((string)($_POST['line_price'][$i] ?? '')) === '') $price = (float)$p['products_price'];
                }
            }
            $lines[] = ['products_id' => $pid, 'name' => (string)$lineName, 'model' => $model,
                'qty' => (float)($_POST['line_qty'][$i] ?? 1), 'unit_price' => $price,
                'area_sqft' => (float)($_POST['line_area'][$i] ?? 0),
                'waste_percent' => ($_POST['line_waste'][$i] ?? ''),
                'note' => (string)($_POST['line_note'][$i] ?? '')];
        }
        [$quote, $err] = ZenxQuoteManager::createRequest([
            'name' => (string)($_POST['customer_name'] ?? ''),
            'email' => (string)($_POST['customer_email'] ?? ''),
            'phone' => (string)($_POST['customer_phone'] ?? ''),
            'company' => (string)($_POST['customer_company'] ?? ''),
            'fulfillment' => (string)($_POST['fulfillment'] ?? 'either'),
            'notes' => (string)($_POST['notes'] ?? ''),
        ], $lines, true);
        if (!$quote) {
            $messageStack->add_session($err, 'error');
            zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=new'));
        }
        $messageStack->add_session('Quote ' . $quote['quote_number'] . ' created as draft', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$quote['quote_id']));
    }
    if ($action === 'reminders') {
        $n = ZenxQuoteManager::sendReminders();
        $messageStack->add_session($n . ' expiry reminder(s) sent', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES));
    }
    $quote = $quoteId > 0 ? ZenxQuoteManager::getQuote($quoteId) : null;
    if (!$quote) {
        $messageStack->add_session('Quote not found', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES));
    }
    if ($action === 'save' || $action === 'send' || $action === 'revise') {
        if ($action === 'revise') {
            $v = ZenxQuoteManager::snapshotVersion($quoteId, $adminId);
            if ($v > 0) $messageStack->add_session('Previous quote saved as version ' . $v, 'success');
        }
        $err = zq_save_quote($quoteId, $adminId);
        if ($err !== '') {
            $messageStack->add_session($err, 'error');
        } elseif ($action === 'send' || $action === 'revise') {
            $fresh = ZenxQuoteManager::getQuote($quoteId);
            if (ZenxQuoteManager::items($quoteId) === []) {
                $messageStack->add_session('Add at least one line before sending', 'error');
            } else {
                // Re-sending resets the reminder flag so a fresh expiry can remind again.
                $db->Execute("UPDATE " . ZenxQuoteManager::quotesTable()
                    . " SET reminder_sent = 0 WHERE quote_id = " . $quoteId);
                ZenxQuoteManager::setStatus($quoteId, 'sent',
                    $action === 'revise' ? 'Revised quote sent to customer.' : 'Quote sent to customer.', $adminId, false);
                ZenxQuoteManager::emailCustomer(ZenxQuoteManager::getQuote($quoteId), 'sent');
                $messageStack->add_session('Quote ' . $fresh['quote_number'] . ' emailed to ' . $fresh['customer_email'], 'success');
            }
        } else {
            ZenxQuoteManager::addHistory($quoteId, (string)$quote['status'], 'Quote edited in admin.', $adminId);
            $messageStack->add_session('Quote saved', 'success');
        }
    } elseif ($action === 'status') {
        $status = (string)($_POST['status'] ?? '');
        $comment = trim((string)($_POST['comment'] ?? ''));
        ZenxQuoteManager::setStatus($quoteId, $status, $comment, $adminId, !empty($_POST['notify']));
        $messageStack->add_session('Quote updated to ' . ZenxQuoteManager::statusLabel($status), 'success');
    } elseif ($action === 'duplicate') {
        $new = ZenxQuoteManager::duplicateQuote($quoteId, $adminId);
        if ($new) {
            $messageStack->add_session('Duplicated as ' . $new['quote_number'], 'success');
            zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$new['quote_id']));
        }
        $messageStack->add_session('Duplicate failed', 'error');
    } elseif ($action === 'convert') {
        [$orderId, $err] = ZenxQuoteManager::convertToOrder($quote, $adminId);
        if ($err !== '') $messageStack->add_session($err, 'error');
        else $messageStack->add_session('Converted to order #' . $orderId . ' at the quoted prices', 'success');
    }
    zen_redirect(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . $quoteId));
}

// ---- data for views ----
$settings = [];
$r = $db->Execute("SELECT configuration_key, configuration_value FROM " . TABLE_CONFIGURATION
    . " WHERE configuration_key LIKE 'ZENX_QUOTE_%'");
while (!$r->EOF) { $settings[$r->fields['configuration_key']] = $r->fields['configuration_value']; $r->MoveNext(); }
$detail = null; $detailItems = []; $detailHistory = []; $detailVersions = [];
if ($action === 'detail' && $quoteId > 0) {
    $detail = ZenxQuoteManager::getQuote($quoteId);
    if ($detail) {
        $detailItems = ZenxQuoteManager::items($quoteId);
        $detailHistory = ZenxQuoteManager::history($quoteId);
        $detailVersions = ZenxQuoteManager::versions($quoteId);
    }
}
$filterStatus = (string)($_GET['status'] ?? '');
$search = trim((string)($_GET['search'] ?? ''));
$rows = [];
if ($action !== 'detail') {
    $where = '1=1';
    if ($filterStatus !== '' && isset(ZenxQuoteManager::statuses()[$filterStatus])) {
        $where .= " AND status = '" . $filterStatus . "'";
    }
    if ($search !== '') {
        $s = zen_db_input($search);
        $where .= " AND (quote_number LIKE '%" . $s . "%' OR customer_name LIKE '%" . $s
            . "%' OR customer_email LIKE '%" . $s . "%' OR orders_id = " . (int)$search . ")";
    }
    $r = $db->Execute("SELECT * FROM " . ZenxQuoteManager::quotesTable()
        . " WHERE " . $where . " ORDER BY quote_id DESC LIMIT 200");
    while (!$r->EOF) { $rows[] = $r->fields; $r->MoveNext(); }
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
$r = $db->Execute("SELECT COUNT(*) AS c FROM " . ZenxQuoteManager::quotesTable()
    . " WHERE status IN ('new','draft') AND date_added < DATE_SUB(NOW(), INTERVAL 3 DAY)");
$report['aging'] = $r->EOF ? 0 : (int)$r->fields['c'];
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
.zenx-quote-admin .badge{display:inline-block;padding:2px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700}
.zenx-quote-admin table{width:100%}
.zenx-quote-admin .zq-tabs{display:flex;gap:10px;flex-wrap:wrap;margin:16px 0 6px}
.zenx-quote-admin .zq-tab{display:inline-block;padding:11px 26px;font-size:16px;font-weight:700;border-radius:8px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff;text-decoration:none;cursor:pointer}
.zenx-quote-admin .zq-tab:hover{background:#e8f1fa;text-decoration:none}
.zenx-quote-admin .zq-tab.active{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tab{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tab:hover{background:#27313f}
body.zenx-admin-skin.zenx-dark .zenx-quote-admin .zq-tab.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-quote-admin">
<h1>zenX Quotes</h1>
<nav class="zq-tabs">
<a class="zq-tab<?php echo ($action !== 'new' && $action !== 'settings' && $action !== 'reports') ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES)); ?>">All quotes</a>
<a class="zq-tab<?php echo $action === 'new' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=new')); ?>">New quote</a>
<a class="zq-tab<?php echo $action === 'settings' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=settings')); ?>">Settings</a>
<a class="zq-tab<?php echo $action === 'reports' ? ' active' : ''; ?>" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=reports')); ?>">Reports</a>
</nav>
<p><small>Storefront: <a href="<?php echo zq_url(zen_catalog_href_link('zenx_quote')); ?>" target="_blank">index.php?main_page=zenx_quote</a></small></p>

<?php if ($action === 'settings') { ?>
<div class="card"><h3>Settings</h3>
<p>These are the same values as Configuration &gt; zenX Quote-to-Order.</p>
<?php echo zen_draw_form('zq_settings', FILENAME_ZENX_QUOTES, 'action=settings', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="grid">
<?php
$fields = [
 'ZENX_QUOTE_ENABLED' => ['Quotes enabled', 'bool'],
 'ZENX_QUOTE_BUTTON_MODE' => ['Request a Quote button', 'mode'],
 'ZENX_QUOTE_BUTTON_PLACEMENT' => ['Product button placement', 'placement'],
 'ZENX_QUOTE_BUTTON_SCOPE' => ['Product button scope', 'scope'],
 'ZENX_QUOTE_BUTTON_CATEGORIES' => ['Button category IDs (blank = all)', 'text'],
 'ZENX_QUOTE_ALLOW_GUEST' => ['Allow guest requests', 'bool'],
 'ZENX_QUOTE_REQUIRE_PHONE' => ['Require phone number', 'bool'],
 'ZENX_QUOTE_DEFAULT_EXPIRY_DAYS' => ['Default validity (days, 0 = none)', 'text'],
 'ZENX_QUOTE_DEFAULT_DEPOSIT_PERCENT' => ['Default deposit % (0 = full due)', 'text'],
 'ZENX_QUOTE_REMINDER_DAYS' => ['Expiry reminder days before (0 = off)', 'text'],
 'ZENX_QUOTE_TERMS' => ['Quote terms (optional)', 'area'],
 'ZENX_QUOTE_EMAIL_CUSTOMER' => ['Email customer on updates', 'bool'],
 'ZENX_QUOTE_EMAIL_ADMIN' => ['Email admin on quote activity', 'bool'],
 'ZENX_QUOTE_ADMIN_EMAIL' => ['Admin notification email (blank = store owner)', 'text'],
 'ZENX_QUOTE_AREA_ENABLED' => ['Area (square foot) quoting', 'bool'],
 'ZENX_QUOTE_AREA_CATEGORIES' => ['Area category IDs (e.g. Flooring; blank = off)', 'text'],
 'ZENX_QUOTE_AREA_WASTE_PERCENT' => ['Area waste % default', 'text'],
 'ZENX_QUOTE_AREA_PRICE_BASIS' => ['Area catalog price basis', 'basis'],
];
$selects = [
 'mode' => ['product_cart' => 'Product pages + cart', 'product' => 'Product pages only', 'cart' => 'Cart only', 'off' => 'Off'],
 'placement' => ['beside' => 'Beside Add to Cart', 'replace' => 'Replace Add to Cart'],
 'scope' => ['all' => 'All products', 'call_for_price' => 'Call for Price only'],
 'basis' => ['per_sqft' => 'Catalog price is per sq ft', 'per_carton' => 'Catalog price is per carton'],
];
foreach ($fields as $key => [$label, $type]) {
    $val = $settings[$key] ?? '';
    echo '<div><label>' . zq_e($label) . '</label>';
    if ($type === 'bool') {
        echo '<select name="' . $key . '" class="form-control"><option value="true"' . ($val === 'true' ? ' selected' : '') . '>Yes</option>'
            . '<option value="false"' . ($val !== 'true' ? ' selected' : '') . '>No</option></select>';
    } elseif (isset($selects[$type])) {
        echo '<select name="' . $key . '" class="form-control">';
        foreach ($selects[$type] as $v => $t) {
            echo '<option value="' . $v . '"' . ($val === $v ? ' selected' : '') . '>' . $t . '</option>';
        }
        echo '</select>';
    } elseif ($type === 'area') {
        echo '<textarea name="' . $key . '" class="form-control" rows="3">' . zq_e($val) . '</textarea>';
    } else {
        echo '<input type="text" name="' . $key . '" class="form-control" value="' . zq_e($val) . '">';
    }
    echo '</div>';
}
?>
</div>
<p style="margin-top:14px"><button type="submit" class="btn btn-primary">Save settings</button></p>
</form></div>

<?php } elseif ($action === 'reports') { ?>
<div class="card"><h3>Quote reports</h3>
<p>Quotes sent: <strong><?php echo (int)array_sum(array_map(static fn($s) => $s['c'], array_intersect_key($report['by_status'], array_flip(['sent','viewed','accepted','converted','declined','expired'])))); ?></strong>
&middot; Sent value: <strong><?php echo zq_e(ZenxQuoteManager::money($report['sent_value'])); ?></strong>
&middot; Won value: <strong><?php echo zq_e(ZenxQuoteManager::money($report['won_value'])); ?></strong>
&middot; Win rate: <strong><?php echo zq_e($report['win_rate']); ?>%</strong>
&middot; New/draft older than 3 days: <strong><?php echo (int)$report['aging']; ?></strong></p>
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
<p>Creates a draft you can price and send. Enter a catalog model to link the line to that product
(price fills from the catalog if left blank); leave the model blank for a free-text line.</p>
<?php echo zen_draw_form('zq_create', FILENAME_ZENX_QUOTES, 'action=create', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<div class="grid">
<div><label>Customer name *</label><input type="text" name="customer_name" class="form-control" required></div>
<div><label>Customer email *</label><input type="email" name="customer_email" class="form-control" required></div>
<div><label>Phone</label><input type="text" name="customer_phone" class="form-control"></div>
<div><label>Company</label><input type="text" name="customer_company" class="form-control"></div>
<div><label>Fulfillment</label><select name="fulfillment" class="form-control">
<option value="either">Either</option><option value="delivery">Delivery</option><option value="pickup">Pickup</option>
</select></div>
</div>
<table class="table" style="margin-top:14px"><thead><tr><th>Item</th><th>Model</th><th>Qty / Cartons</th><th>Area sq ft (flooring)</th><th>Waste %</th><th>Unit price</th><th>Note</th></tr></thead><tbody>
<?php for ($i = 0; $i < 5; $i++) { ?>
<tr><td><input type="text" name="line_name[]" class="form-control"></td>
<td><input type="text" name="line_model[]" class="form-control"></td>
<td><input type="number" name="line_qty[]" step="any" min="0" class="form-control" value="1"></td>
<td><input type="number" name="line_area[]" step="any" min="0" class="form-control" placeholder="e.g. 500"></td>
<td><input type="number" name="line_waste[]" step="any" min="0" max="50" class="form-control" placeholder="5"></td>
<td><input type="number" name="line_price[]" step="any" min="0" class="form-control"></td>
<td><input type="text" name="line_note[]" class="form-control"></td></tr>
<?php } ?>
</tbody></table>
<label>Customer notes</label><textarea name="notes" class="form-control" rows="3"></textarea>
<p style="margin-top:14px"><button type="submit" class="btn btn-primary">Create draft quote</button></p>
</form></div>

<?php } elseif ($action === 'detail' && $detail) { $q = $detail; $t = ZenxQuoteManager::totals($q, $detailItems); ?>
<div class="card">
<h3>Quote <?php echo zq_e($q['quote_number']); ?>
<span class="badge"><?php echo zq_e(ZenxQuoteManager::statusLabel((string)$q['status'])); ?></span>
<?php if ((int)$q['orders_id'] > 0) { ?> Order #<?php echo (int)$q['orders_id']; ?><?php } ?></h3>
<p>Customer link (pay link, no login needed):<br>
<input type="text" class="form-control" readonly value="<?php echo zq_e(ZenxQuoteManager::plainUrl($q)); ?>"
 onclick="this.select()"></p>
<?php if (trim((string)$q['customer_notes']) !== '') { ?>
<p><strong>Customer notes:</strong><br><?php echo nl2br(zq_e($q['customer_notes'])); ?></p><?php } ?>
<?php if (!empty($q['needed_by']) && $q['needed_by'] !== '0000-00-00') { ?>
<p><strong>Needed by:</strong> <?php echo zq_e(date('M j, Y', strtotime((string)$q['needed_by']))); ?></p><?php } ?>

<?php echo zen_draw_form('zq_detail', FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$q['quote_id'], 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']);
echo zen_draw_hidden_field('quote_id', (int)$q['quote_id']); ?>
<div class="grid">
<div><label>Customer name</label><input type="text" name="customer_name" class="form-control" value="<?php echo zq_e($q['customer_name']); ?>"></div>
<div><label>Customer email</label><input type="email" name="customer_email" class="form-control" value="<?php echo zq_e($q['customer_email']); ?>"></div>
<div><label>Phone</label><input type="text" name="customer_phone" class="form-control" value="<?php echo zq_e($q['customer_phone']); ?>"></div>
<div><label>Company</label><input type="text" name="customer_company" class="form-control" value="<?php echo zq_e($q['customer_company']); ?>"></div>
<div><label>Fulfillment</label><select name="fulfillment" class="form-control">
<?php foreach (['either' => 'Either', 'delivery' => 'Delivery', 'pickup' => 'Pickup'] as $v => $label) { ?>
<option value="<?php echo $v; ?>"<?php echo $q['fulfillment'] === $v ? ' selected' : ''; ?>><?php echo $label; ?></option>
<?php } ?></select></div>
<div><label>Valid until</label><input type="date" name="expiry_date" class="form-control"
 value="<?php echo zq_e($q['expiry_date'] !== '0000-00-00' ? $q['expiry_date'] : ''); ?>"></div>
</div>

<table class="table" style="margin-top:14px">
<thead><tr><th>Item</th><th>Model</th><th>Qty / Cartons</th><th>Area sq ft</th><th>Coverage</th><th>Waste %</th><th>Unit price</th><th>Amount</th><th>Note</th></tr></thead><tbody>
<?php
$editRows = $detailItems;
for ($i = 0; $i < 3; $i++) $editRows[] = ['products_id' => 0, 'products_name' => '', 'products_model' => '', 'qty' => 1, 'unit_price' => '', 'area_sqft' => 0, 'coverage_sqft' => 0, 'waste_percent' => 0, 'unit_basis' => 'each', 'attributes' => '', 'note' => ''];
foreach ($editRows as $rowIdx => $it) { ?>
<tr>
<td><input type="text" name="line_name[]" class="form-control" value="<?php echo zq_e($it['products_name']); ?>">
<input type="hidden" name="line_products_id[]" value="<?php echo (int)$it['products_id']; ?>">
<input type="hidden" name="line_attributes[]" value="<?php echo zq_e($it['attributes'] ?? ''); ?>">
<?php if ((int)$it['products_id'] > 0) { ?><small>Catalog #<?php echo (int)$it['products_id']; ?></small><?php } ?></td>
<td><input type="text" name="line_model[]" class="form-control" value="<?php echo zq_e($it['products_model']); ?>">
<label style="font-weight:normal"><input type="checkbox" name="line_resolve[<?php echo $rowIdx; ?>]" value="1"> link by model</label></td>
<td><input type="number" name="line_qty[]" step="any" min="0" class="form-control" value="<?php echo zq_e(ZenxQuoteManager::qty($it['qty'])); ?>">
<?php if (($it['unit_basis'] ?? 'each') === 'carton') { ?><small>cartons</small><?php } elseif (($it['unit_basis'] ?? 'each') === 'sqft') { ?><small>sq ft</small><?php } ?></td>
<td><input type="number" name="line_area[]" step="any" min="0" class="form-control" value="<?php echo ($it['area_sqft'] ?? 0) > 0 ? zq_e(ZenxQuoteManager::qty($it['area_sqft'])) : ''; ?>" placeholder="sq ft"></td>
<td><input type="number" name="line_coverage[]" step="any" min="0" class="form-control" value="<?php echo ($it['coverage_sqft'] ?? 0) > 0 ? zq_e(ZenxQuoteManager::qty($it['coverage_sqft'])) : ''; ?>" placeholder="sq ft/carton"></td>
<td><input type="number" name="line_waste[]" step="any" min="0" max="50" class="form-control" value="<?php echo zq_e(ZenxQuoteManager::qty($it['waste_percent'] ?? 0)); ?>">
<input type="hidden" name="line_unit_basis[]" value="<?php echo zq_e($it['unit_basis'] ?? 'each'); ?>"></td>
<td><input type="number" name="line_price[]" step="any" min="0" class="form-control" value="<?php echo zq_e($it['unit_price']); ?>">
<?php if (($it['unit_basis'] ?? 'each') === 'carton') { ?><small>per carton</small><?php } ?></td>
<td><?php echo $it['products_name'] !== '' ? zq_e(ZenxQuoteManager::money((float)$it['qty'] * (float)$it['unit_price'])) : ''; ?></td>
<td><input type="text" name="line_note[]" class="form-control" value="<?php echo zq_e($it['note'] ?? ''); ?>"></td>
</tr>
<?php } ?>
</tbody></table>
<p><small>Blank item name or qty 0 removes the line. Tick "link by model" on a new line to attach it to that catalog product.
Flooring lines carry the customer's square feet, coverage and waste; qty is whole cartons (area x (1 + waste) / coverage, rounded up) — edit qty directly to override.</small></p>

<div class="grid">
<div><label>Shipping / freight</label><input type="number" name="shipping_amount" step="any" min="0" class="form-control" value="<?php echo zq_e($q['shipping_amount']); ?>"></div>
<div><label>Tax</label><input type="number" name="tax_amount" step="any" min="0" class="form-control" value="<?php echo zq_e($q['tax_amount']); ?>"></div>
<div><label>Discount</label><input type="number" name="discount_amount" step="any" min="0" class="form-control" value="<?php echo zq_e($q['discount_amount']); ?>"></div>
<div><label>Deposit % (0 = full due)</label><input type="number" name="deposit_percent" step="any" min="0" max="100" class="form-control" value="<?php echo zq_e(ZenxQuoteManager::qty($q['deposit_percent'])); ?>"></div>
</div>
<p style="margin-top:12px">Subtotal <strong><?php echo zq_e(ZenxQuoteManager::money($t['subtotal'])); ?></strong>
&middot; Total <strong><?php echo zq_e(ZenxQuoteManager::money($t['total'])); ?></strong>
&middot; Due now <strong><?php echo zq_e(ZenxQuoteManager::money($t['due_now'])); ?></strong>
<?php if ($t['balance'] > 0) { ?>&middot; Balance <strong><?php echo zq_e(ZenxQuoteManager::money($t['balance'])); ?></strong><?php } ?></p>
<label>Message to customer (shown on quote + email)</label>
<textarea name="customer_message" class="form-control" rows="3"><?php echo zq_e($q['customer_message']); ?></textarea>
<label>Internal notes (never shown to customer)</label>
<textarea name="admin_notes" class="form-control" rows="3"><?php echo zq_e($q['admin_notes']); ?></textarea>
<p style="margin-top:14px">
<button type="submit" class="btn btn-default" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=save&quote_id=' . (int)$q['quote_id'])); ?>">Save</button>
<button type="submit" class="btn btn-primary" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=send&quote_id=' . (int)$q['quote_id'])); ?>">Save &amp; send quote</button>
<button type="submit" class="btn btn-default" formaction="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=revise&quote_id=' . (int)$q['quote_id'])); ?>">Revise (save version) &amp; resend</button>
</p>
</form>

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
<table class="table"><thead><tr><th>Version</th><th>Saved</th><th>Total then</th></tr></thead><tbody>
<?php foreach ($detailVersions as $v) { ?>
<tr><td>v<?php echo (int)$v['version_no']; ?></td>
<td><?php echo zq_e(date('M j, Y g:i A', strtotime((string)$v['date_added']))); ?></td>
<td><?php echo zq_e(ZenxQuoteManager::money((float)$v['total'])); ?></td></tr>
<?php } ?>
</tbody></table></div>
<?php } ?>

<div class="card"><h3>History</h3>
<table class="table"><thead><tr><th>When</th><th>Status</th><th>Comment</th></tr></thead><tbody>
<?php foreach ($detailHistory as $h) { ?>
<tr><td><?php echo zq_e(date('M j, Y g:i A', strtotime((string)$h['date_added']))); ?></td>
<td><?php echo zq_e(ZenxQuoteManager::statusLabel((string)$h['status'])); ?></td>
<td><?php echo nl2br(zq_e($h['comment'])); ?></td></tr>
<?php } ?>
</tbody></table></div>

<?php } else { ?>
<div class="card">
<?php echo zen_draw_form('zq_filter', FILENAME_ZENX_QUOTES, '', 'get'); ?>
<label style="display:inline">Status</label>
<select name="status">
<option value="">All</option>
<?php foreach (ZenxQuoteManager::statuses() as $s => $label) { ?>
<option value="<?php echo $s; ?>"<?php echo $filterStatus === $s ? ' selected' : ''; ?>><?php echo zq_e($label); ?></option>
<?php } ?></select>
<label style="display:inline">Search</label>
<input type="text" name="search" value="<?php echo zq_e($search); ?>" placeholder="Quote #, name, email, order #">
<button type="submit" class="btn btn-primary btn-sm">Filter</button>
</form>
<?php echo zen_draw_form('zq_reminders', FILENAME_ZENX_QUOTES, 'action=reminders', 'post');
echo zen_draw_hidden_field('securityToken', $_SESSION['securityToken']); ?>
<p style="margin-top:10px"><button type="submit" class="btn btn-default btn-sm">Send expiry reminders now</button>
<small>Reminders also go out for quotes expiring within the configured days when this button is used.</small></p>
</form>
<?php if ($rows === []) { ?><p>No quotes found.</p><?php } else { ?>
<table class="table"><thead><tr><th>Quote</th><th>Customer</th><th>Status</th><th>Total</th><th>Due now</th><th>Valid until</th><th>Date</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $row) { ?>
<tr><td><?php echo zq_e($row['quote_number']); ?><?php if ((int)$row['orders_id'] > 0) { ?><br><small>Order #<?php echo (int)$row['orders_id']; ?></small><?php } ?></td>
<td><?php echo zq_e($row['customer_name']); ?><br><small><?php echo zq_e($row['customer_email']); ?></small></td>
<td><span class="badge"><?php echo zq_e(ZenxQuoteManager::statusLabel((string)$row['status'])); ?></span></td>
<td><?php echo zq_e(ZenxQuoteManager::money((float)$row['total'])); ?></td>
<td><?php echo zq_e(ZenxQuoteManager::money((float)$row['due_now'])); ?></td>
<td><?php echo trim((string)($row['expiry_date'] ?? '')) !== '' && $row['expiry_date'] !== '0000-00-00'
    ? zq_e(date('M j, Y', strtotime((string)$row['expiry_date']))) : '—'; ?></td>
<td><?php echo zq_e(date('M j, Y', strtotime((string)$row['date_added']))); ?></td>
<td><a class="btn btn-default btn-sm" href="<?php echo zq_url(zen_href_link(FILENAME_ZENX_QUOTES, 'action=detail&quote_id=' . (int)$row['quote_id'])); ?>">Open</a></td></tr>
<?php } ?>
</tbody></table>
<?php } ?>
</div>
<div class="card"><h3>At a glance</h3>
<p>Win rate: <strong><?php echo zq_e($report['win_rate']); ?>%</strong> &middot;
Won value: <strong><?php echo zq_e(ZenxQuoteManager::money($report['won_value'])); ?></strong> &middot;
New/draft older than 3 days: <strong><?php echo (int)$report['aging']; ?></strong></p></div>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
