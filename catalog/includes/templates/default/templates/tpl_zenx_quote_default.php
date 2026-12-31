<?php
/** zenX Quote-to-Order storefront template. */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
$e = static fn($v) => ZenxQuoteManager::e($v);
$storeName = defined('STORE_NAME') ? STORE_NAME : 'Our store';
?>
<style>
.zenx-quote-page .zenx-quote-box{border:1px solid #d9e2ec;border-radius:8px;padding:16px;margin:16px 0;background:#f8fafc}
.zenx-quote-page label{margin-right:14px}
.zenx-quote-page input,.zenx-quote-page select,.zenx-quote-page textarea{max-width:100%}
.zenx-quote-table-wrap{overflow-x:auto}
.zenx-quote-items{width:100%;min-width:640px}
.zenx-quote-items .zenx-quote-col-item{width:42%}
.zenx-quote-items td:first-child{overflow-wrap:break-word}
.zenx-quote-items input[type="text"]{width:100%}
.zenx-quote-area-note{display:block;font-size:13px;color:#475569;margin-top:4px}
.zenx-quote-area-est{display:block;font-weight:700;color:#075985;margin-top:2px}
@media print{.zenx-quote-noprint,#headerWrapper,#navMainWrapper,#footer,#navBreadCrumb{display:none!important}}

.zenx-quote-actions{display:flex;flex-wrap:wrap;gap:12px;margin:20px 0}
.zenx-quote-page .zenx-quote-btn{display:inline-flex!important;align-items:center;justify-content:center;min-height:48px;padding:12px 22px!important;border:2px solid #075985!important;border-radius:8px!important;background:#fff!important;color:#075985!important;font-size:16px!important;font-weight:700!important;line-height:1.2!important;text-decoration:none!important;cursor:pointer;box-shadow:0 2px 5px rgba(0,0,0,.18)}
.zenx-quote-page .zenx-quote-btn:hover,.zenx-quote-page .zenx-quote-btn:focus{background:#e0f2fe!important;color:#0c4a6e!important;text-decoration:none!important;outline:3px solid rgba(14,165,233,.35);outline-offset:2px}
.zenx-quote-page .zenx-quote-btn-primary{background:#0369a1!important;border-color:#0369a1!important;color:#fff!important}
.zenx-quote-page .zenx-quote-btn-primary:hover,.zenx-quote-page .zenx-quote-btn-primary:focus{background:#075985!important;color:#fff!important}
.zenx-quote-page .zenx-quote-btn-danger{background:#fff!important;border-color:#b91c1c!important;color:#b91c1c!important}
.zenx-quote-page .zenx-quote-btn-danger:hover,.zenx-quote-page .zenx-quote-btn-danger:focus{background:#fef2f2!important;color:#991b1b!important}
.zenx-quote-page .zenx-quote-btn-large{min-height:56px;padding:15px 28px!important;font-size:18px!important}
@media(max-width:640px){.zenx-quote-actions .zenx-quote-btn{flex:1 1 100%}}

.zenx-quote-pill{display:inline-block;padding:2px 11px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:13px;font-weight:700;vertical-align:middle}
.zenx-quote-pill-new{background:#fde68a;color:#78350f}
.zenx-quote-pill-sent,.zenx-quote-pill-viewed{background:#bfdbfe;color:#1e3a8a}
.zenx-quote-pill-accepted,.zenx-quote-pill-converted{background:#bbf7d0;color:#14532d}
.zenx-quote-pill-declined,.zenx-quote-pill-cancelled{background:#fecaca;color:#7f1d1d}
.zenx-quote-pill-expired{background:#e9d5ff;color:#581c87}
.zenx-quote-answers{display:grid;grid-template-columns:minmax(160px,260px) 1fr;gap:0;margin:8px 0}
.zenx-quote-answers dt{font-weight:700;padding:8px 14px 8px 0;border-bottom:1px solid #d9e2ec}
.zenx-quote-answers dd{margin:0;padding:8px 0;border-bottom:1px solid #d9e2ec;overflow-wrap:break-word}
.zenx-quote-photo{max-width:420px;width:100%;height:auto;border:1px solid #cbd5e1;border-radius:8px}
.zenx-quote-totals{max-width:420px;margin:16px 0 16px auto;border:1px solid #d9e2ec;border-radius:8px;padding:12px 16px;background:#f8fafc}
.zenx-quote-totals>div{display:flex;justify-content:space-between;gap:18px;padding:5px 0}
.zenx-quote-payment{border:1px solid #d9e2ec;border-radius:8px;padding:12px 16px;margin:12px 0}
.zenx-quote-payment-choice{display:flex;gap:8px;align-items:flex-start;padding:6px 0;cursor:pointer}
.zenx-quote-total-row{border-top:2px solid #075985;font-size:18px;margin-top:6px;padding-top:10px!important}
@media(max-width:640px){
 .zenx-quote-answers{grid-template-columns:1fr}
 .zenx-quote-answers dt{padding-bottom:0;border-bottom:0}
 .zenx-quote-answers dd{padding-top:2px}
 .zenx-quote-totals{max-width:none;margin-left:0}
 .zenx-quote-items{min-width:0}
 .zenx-quote-table-wrap{overflow-x:visible}
 .zenx-quote-view-items,.zenx-quote-view-items tbody,.zenx-quote-view-items tr,.zenx-quote-view-items td{display:block;width:100%;box-sizing:border-box}
 .zenx-quote-view-items thead{display:none}
 .zenx-quote-view-items tr{border:1px solid #d9e2ec;border-radius:8px;padding:10px 14px;margin:0 0 12px;background:#fff}
 .zenx-quote-view-items td{border:0!important;padding:4px 0!important}
 .zenx-quote-view-items td.zenx-quote-cell-item{font-weight:600;padding-bottom:8px!important}
 .zenx-quote-view-items td[data-label]{display:flex;justify-content:space-between;gap:18px;text-align:right}
 .zenx-quote-view-items td[data-label]::before{content:attr(data-label);font-weight:700;text-align:left;color:#334155}
 .zenx-quote-view-items td.zenx-quote-cell-amount{font-weight:700;font-size:17px;border-top:1px solid #d9e2ec!important;margin-top:4px;padding-top:8px!important}
}
@media print{.zenx-quote-box,.zenx-quote-totals{background:#fff;border-color:#999}.zenx-quote-pill{border:1px solid #666;background:#fff;color:#000}}
</style>
<div class="centerColumn zenx-quote-page">
<?php if (!empty($zenxQuoteError)) { ?><div class="alert alert-danger" role="alert"><?php echo $e($zenxQuoteError); ?></div><?php } ?>
<?php if (!empty($zenxQuoteNotice)) { ?><div class="alert alert-success" role="alert"><?php echo $e($zenxQuoteNotice); ?></div><?php } ?>

<?php if ($zenxQuoteView === 'view' && $zenxQuote) { $q = $zenxQuote; $t = ZenxQuoteManager::totals($q, $zenxQuoteItems);
  $zqQtyTotals = ZenxQuoteManager::quantityTotals($zenxQuoteItems);
  $zqUnpriced = in_array($q['status'], ['new', 'draft'], true);
  $zqPairs = ZenxQuoteManager::questionnairePairs($q);
  $zqPhoto = ZenxQuoteManager::photoUrl($q);
  $zqFulfillment = ZenxQuoteManager::fulfillmentLabel($q);
  $zqFulfillmentType = ZenxQuoteManager::normalizeFulfillment($q['fulfillment'] ?? 'either');
  $zqFulfillmentDetail = ZenxQuoteManager::fulfillmentDetail($q);
  $zqLocation = ZenxQuoteManager::locationText($q); ?>
  <h1>Quote <?php echo $e($q['quote_number']); ?></h1>
  <div class="zenx-quote-box zenx-quote-head">
    <p><strong><?php echo $e($storeName); ?></strong>
    <span class="zenx-quote-pill zenx-quote-pill-<?php echo $e($q['status']); ?>"><?php echo $e(ZenxQuoteManager::statusLabel((string)$q['status'])); ?></span>
    <?php if ((int)$q['orders_id'] > 0) { ?> <span class="zenx-quote-pill">Order #<?php echo (int)$q['orders_id']; ?></span><?php } ?></p>
    <dl class="zenx-quote-answers">
      <dt>Prepared for</dt><dd><?php echo $e($q['customer_name']); ?> (<?php echo $e($q['customer_email']); ?>)<?php if ($q['customer_company'] !== '') { ?> &middot; <?php echo $e($q['customer_company']); } ?></dd>
      <dt>How to get it</dt><dd><?php echo $e($zqFulfillment); ?><?php if ($zqFulfillmentDetail !== '') { ?> — <?php echo $e($zqFulfillmentDetail); } ?><?php if ($zqLocation !== '' && in_array($zqFulfillmentType, ['local_delivery', 'ship_parcel', 'ship_freight', 'job_site'], true)) { ?> — <?php echo $e($zqLocation); } ?></dd>
      <?php if (trim((string)($q['expiry_date'] ?? '')) !== '' && $q['expiry_date'] !== '0000-00-00') { ?>
      <dt>Valid until</dt><dd><?php echo $e(date('F j, Y', strtotime((string)$q['expiry_date']))); ?></dd>
      <?php } ?>
      <?php if (!empty($q['needed_by']) && $q['needed_by'] !== '0000-00-00') { ?>
      <dt>Needed by</dt><dd><?php echo $e(date('F j, Y', strtotime((string)$q['needed_by']))); ?></dd>
      <?php } ?>
    </dl>
  </div>

  <?php if ($zqUnpriced) { ?>
    <div class="zenx-quote-box"><p><strong>We are pricing your request</strong> and will email you when the quote is ready. Quantities below are your estimate — we will confirm pricing and quantities.</p></div>
  <?php } ?>

  <?php if ($zqPairs !== [] || trim((string)$q['customer_notes']) !== '' || $zqPhoto !== '') { ?>
    <div class="zenx-quote-box"><h2>What you told us</h2>
    <?php if ($zqPairs !== []) { ?>
    <dl class="zenx-quote-answers">
    <?php foreach ($zqPairs as $zqPair) { ?>
      <dt><?php echo $e($zqPair['label']); ?></dt><dd><?php echo nl2br($e($zqPair['value'])); ?></dd>
    <?php } ?>
    </dl>
    <?php } ?>
    <?php if (trim((string)$q['customer_notes']) !== '') { ?>
      <p><strong>Your notes:</strong><br><?php echo nl2br($e($q['customer_notes'])); ?></p>
    <?php } ?>
    <?php if ($zqPhoto !== '') { ?>
      <p><strong>Your photo:</strong><br>
      <a href="<?php echo $e($zqPhoto); ?>" target="_blank" rel="noopener"><img class="zenx-quote-photo" src="<?php echo $e($zqPhoto); ?>" alt="Your room photo"></a></p>
    <?php } ?>
    </div>
  <?php } ?>

  <h2>Items</h2>
  <div class="zenx-quote-table-wrap"><table class="table zenx-quote-items zenx-quote-view-items">
    <thead><tr><th class="zenx-quote-col-item">Item</th><th>Qty</th><?php if (!$zqUnpriced) { ?><th>Unit price</th><th>Amount</th><?php } ?></tr></thead>
    <tbody>
    <?php foreach ($zenxQuoteItems as $it) { ?>
      <tr><td class="zenx-quote-cell-item"><?php echo $e($it['products_name']); ?><?php if ($it['products_model'] !== '') { ?> (<?php echo $e($it['products_model']); ?>)<?php } ?>
      <?php foreach (ZenxQuoteManager::attributeLines($it) as $zqOpt) { ?><br><small><?php echo $e($zqOpt); ?></small><?php } ?>
      <?php $ctx = ZenxQuoteManager::areaContext($it); if ($ctx !== '') { ?><br><small><?php echo $e($ctx); ?></small><?php } ?>
      <?php $zqNote = ZenxQuoteManager::customerLineNote($it); if ($zqNote !== '') { ?><br><small><?php echo $e($zqNote); ?></small><?php } ?></td>
      <td data-label="Qty"><?php echo $e(ZenxQuoteManager::qty($it['qty'])); ?><?php echo ($it['unit_basis'] ?? 'each') === 'carton' ? ' cartons' : ((($it['unit_basis'] ?? 'each') === 'sqft') ? ' sq ft' : ''); ?></td>
      <?php if (!$zqUnpriced) { ?><td data-label="Unit price"><?php echo $e(ZenxQuoteManager::money((float)$it['unit_price'])); ?><?php echo ($it['unit_basis'] ?? 'each') === 'carton' ? '/carton' : ((($it['unit_basis'] ?? 'each') === 'sqft') ? '/sq ft' : ''); ?></td>
      <td class="zenx-quote-cell-amount" data-label="Amount"><?php echo $e(ZenxQuoteManager::money((float)$it['qty'] * (float)$it['unit_price'])); ?></td><?php } ?></tr>
    <?php } ?>
    </tbody></table></div>
  <?php if ($zqUnpriced && ($zqQtyTotals['boxes_complete'] || $zqQtyTotals['sqft_complete'] || $zqQtyTotals['weight_complete'])) { ?>
  <div class="zenx-quote-totals" aria-label="Quantity totals">
    <?php if ($zqQtyTotals['boxes_complete']) { ?><div><span>Total boxes/cartons</span><strong><?php echo $e(rtrim(rtrim(number_format($zqQtyTotals['boxes'], 2), '0'), '.')); ?></strong></div><?php } ?>
    <?php if ($zqQtyTotals['sqft_complete']) { ?><div><span>Total sq ft</span><strong><?php echo $e(number_format($zqQtyTotals['sqft'], 2)); ?> sq ft</strong></div><?php } ?>
    <?php if ($zqQtyTotals['weight_complete']) { ?><div><span>Total weight</span><strong><?php echo $e(number_format(round($zqQtyTotals['weight_lb']))); ?> lb</strong></div><?php } ?>
  </div>
  <?php } ?>
  <?php if (!$zqUnpriced) { ?>
  <div class="zenx-quote-totals">
    <?php if ($zqQtyTotals['boxes_complete']) { ?><div><span>Total boxes/cartons</span><strong><?php echo $e(rtrim(rtrim(number_format($zqQtyTotals['boxes'], 2), '0'), '.')); ?></strong></div><?php } ?>
    <?php if ($zqQtyTotals['sqft_complete']) { ?><div><span>Total sq ft</span><strong><?php echo $e(number_format($zqQtyTotals['sqft'], 2)); ?> sq ft</strong></div><?php } ?>
    <?php if ($zqQtyTotals['weight_complete']) { ?><div><span>Total weight</span><strong><?php echo $e(number_format(round($zqQtyTotals['weight_lb']))); ?> lb</strong></div><?php } ?>
    <div><span>Subtotal</span><strong><?php echo $e(ZenxQuoteManager::money($t['subtotal'])); ?></strong></div>
    <?php if ($t['discount'] > 0) { ?><div><span><?php echo $e(ZenxQuoteManager::discountLabel($t)); ?></span><strong>&minus;<?php echo $e(ZenxQuoteManager::money($t['discount'])); ?></strong></div><?php } ?>
    <div><span><?php echo $e(ZenxQuoteManager::shippingLabel($q)); ?><?php if (in_array($zqFulfillmentType, ['ship_parcel', 'ship_freight'], true) && trim((string)($q['shipping_carrier'] ?? '')) !== '') { ?> (<?php echo $e($q['shipping_carrier']); ?>)<?php } ?></span><strong><?php echo $e(ZenxQuoteManager::money($t['shipping'])); ?></strong></div>
    <div><span><?php echo $e(ZenxQuoteManager::taxBasisLabel($t)); ?></span><strong><?php echo $e(ZenxQuoteManager::money($t['tax'])); ?><?php echo !empty($t['tax_exempt']) ? ' (exempt)' : ''; ?></strong></div>
    <?php if ($t['fee_percent'] > 0) { [$zqFeeLabels, $zqFreeLabels] = ZenxQuoteManager::paymentFeeMethodLabels(); ?>
    <div class="zenx-quote-total-row"><span>Total before payment-method service fee</span><strong><?php echo $e(ZenxQuoteManager::money($t['total'])); ?></strong></div>
    <div><span><?php echo $e($t['terms_label']); ?> by <?php echo $e(implode(', ', $zqFreeLabels)); ?> (no service fee)</span><strong><?php echo $e(ZenxQuoteManager::money($t['due_now'])); ?></strong></div>
    <div><span><?php echo $e($t['terms_label']); ?> by <?php echo $e(implode(' or ', $zqFeeLabels)); ?> (includes <?php echo $e(ZenxQuoteManager::qty($t['fee_percent'])); ?>% service fee of <?php echo $e(ZenxQuoteManager::money($t['fee_due'])); ?>)</span><strong><?php echo $e(ZenxQuoteManager::money($t['due_now_with_fee'])); ?></strong></div>
    <?php } else { ?>
    <div class="zenx-quote-total-row"><span>Total</span><strong><?php echo $e(ZenxQuoteManager::money($t['total'])); ?></strong></div>
    <div><span><?php echo $e($t['terms_label']); ?></span><strong><?php echo $e(ZenxQuoteManager::money($t['due_now'])); ?></strong></div>
    <?php } ?>
    <?php if ($t['balance'] > 0) { ?>
    <div><span><?php echo $e($t['balance_label']); ?></span><strong><?php echo $e(ZenxQuoteManager::money($t['balance'])); ?></strong></div>
    <?php } ?>
  </div>
  <?php } ?>

  <?php $zqCustomerMessage = ZenxQuoteManager::customerMessageText($q); if ($zqCustomerMessage !== '') { ?>
    <div class="zenx-quote-box"><h2>A note from us</h2><?php echo nl2br($e($zqCustomerMessage)); ?></div>
  <?php } ?>
  <?php $terms = trim(ZenxQuoteManager::cfg('TERMS', '')); if ($terms !== '') { ?>
    <p><small><?php echo nl2br($e($terms)); ?></small></p>
  <?php } ?>

  <div class="zenx-quote-actions zenx-quote-noprint" role="group" aria-label="Quote actions">
    <button type="button" class="zenx-quote-btn zenx-quote-btn-secondary" onclick="window.print()">Print quote</button>
    <a class="zenx-quote-btn zenx-quote-btn-secondary" href="<?php echo $e(ZenxQuoteManager::viewUrl($q, '&pdf=1')); ?>">Download PDF</a>
  </div>

  <?php $zqBarrier = ZenxQuoteManager::barrierInfo($q, $zenxQuoteItems);
  if ($zqBarrier['applicable'] && in_array($q['status'], ['sent', 'viewed', 'accepted'], true)
      && !ZenxQuoteManager::isExpired($q)) { ?>
    <div class="zenx-quote-box" id="zenx-quote-barrier" style="border-left:6px solid #b45309">
      <h2><?php echo $e($zqBarrier['label']); ?> — please choose</h2>
      <p>Your quote has <strong><?php echo $e(ZenxQuoteManager::qty($zqBarrier['flooring_sqft'])); ?> sq ft</strong>
      of click-lock flooring. Over a <strong>concrete slab</strong>, the flooring manufacturer generally
      requires or recommends a <strong>6-mil vapor barrier</strong> sheet over the slab, under the flooring —
      moisture damage without one may not be covered by the manufacturer warranty.
      This is a manufacturer/warranty instruction for flooring over concrete, not a building-code
      requirement for a sheet over an existing slab.
      <?php if ($zqBarrier['high_moisture']) { ?><strong>Slab moisture is a bigger risk in
      <?php echo $e($zqBarrier['install_state']); ?>, so we strongly recommend adding it over concrete.</strong>
      <?php } elseif ($zqBarrier['install_state'] !== '') { ?>That applies over concrete in
      <?php echo $e($zqBarrier['install_state']); ?> too — the subfloor is what matters, not the state.
      <?php } ?>
      Over a wood or other non-concrete subfloor, no barrier is needed.</p>
      <?php if ($zqBarrier['has_barrier_line']) { ?>
      <p><strong>Already on this quote:</strong> <?php echo $e($zqBarrier['barrier_lines'][0]['products_name']); ?>
      x <?php echo $e(ZenxQuoteManager::qty($zqBarrier['barrier_qty'])); ?> =
      <?php echo $e(ZenxQuoteManager::money($zqBarrier['barrier_amount'])); ?>.
      <?php if ($zqBarrier['freight_review']) { ?>Shipping/freight was priced without it, so we will
      confirm/re-rate freight before shipping and contact you if it changes.<?php } ?></p>
      <?php } elseif ($zqBarrier['choice'] === 'already_have') { ?>
      <p><strong>Recorded:</strong> you already have a vapor barrier — none was added.</p>
      <?php } elseif ($zqBarrier['choice'] === 'opt_out') { ?>
      <p><strong>Recorded:</strong> you opted out of the <?php echo $e($zqBarrier['label']); ?>
      with the acknowledgment below.</p>
      <?php } elseif ($zqBarrier['choice'] === 'not_needed' && $zqBarrier['satisfied']) { ?>
      <p><strong>Recorded:</strong> subfloor is not concrete, so no vapor barrier is needed.</p>
      <?php } elseif ($zqBarrier['can_add']) { ?>
      <p><strong>Add it here:</strong> <?php echo (int)$zqBarrier['needed_qty']; ?> roll<?php echo $zqBarrier['needed_qty'] === 1 ? '' : 's'; ?>
      (<?php echo $e(ZenxQuoteManager::qty($zqBarrier['coverage'])); ?> sq ft/roll) x
      <?php echo $e(ZenxQuoteManager::money($zqBarrier['unit_price'])); ?> =
      <strong><?php echo $e(ZenxQuoteManager::money($zqBarrier['add_amount'])); ?></strong><?php
      if ($zqBarrier['add_tax'] > 0) { ?> plus <?php echo $e(ZenxQuoteManager::money($zqBarrier['add_tax'])); ?> tax<?php }
      elseif (!empty($q['tax_exempt'])) { ?>, no tax (this quote is tax exempt)<?php } ?>.
      Totals and the amount due update as soon as you add it.
      <?php if (in_array($zqFulfillmentType, ['ship_parcel', 'ship_freight', 'local_delivery', 'job_site'], true)) { ?>
      It adds about <?php echo $e(ZenxQuoteManager::qty($zqBarrier['weight_lb'])); ?> lb, and
      shipping/freight on this quote was priced without it — we will confirm/re-rate freight
      before shipping and contact you if it changes.<?php } ?></p>
      <?php } ?>
      <?php if ($zqBarrier['required']) { ?>
      <p><strong>Please make this choice before accepting</strong> — add it, tell us you already
      have a barrier, opt out, or record a wood/other subfloor.</p>
      <?php } ?>
      <div class="zenx-quote-noprint">
      <?php echo zen_draw_form('zenx_quote_barrier', ZenxQuoteManager::viewUrl($q)); ?>
        <?php echo zen_draw_hidden_field('action', 'barrier'); ?>
        <p>
          <label>Install subfloor *
            <select name="barrier_subfloor">
              <option value="">Choose…</option>
              <?php foreach (ZenxQuoteManager::barrierSubfloors() as $zqSubKey => $zqSubLabel) { ?>
              <option value="<?php echo $e($zqSubKey); ?>"<?php echo $zqBarrier['subfloor'] === $zqSubKey ? ' selected' : ''; ?>><?php echo $e($zqSubLabel); ?></option>
              <?php } ?>
            </select></label>
          <label>Install state
            <select name="barrier_install_state">
              <option value="">Choose…</option>
              <?php foreach (ZenxQuoteManager::barrierStates() as $zqStateCode => $zqStateName) { ?>
              <option value="<?php echo $e($zqStateCode); ?>"<?php echo $zqBarrier['install_state'] === $zqStateCode ? ' selected' : ''; ?>><?php echo $e($zqStateCode . ' — ' . $zqStateName); ?></option>
              <?php } ?>
            </select></label>
        </p>
        <p><label class="zenx-quote-payment-choice">
          <input type="checkbox" name="barrier_ack" value="1">
          <span><strong>Acknowledgment (for “already have” / opt out):</strong>
          I already have a vapor barrier, <em>or</em> I understand click-lock flooring over concrete
          generally needs a 6-mil vapor barrier under the flooring (manufacturer/warranty instruction)
          and I choose not to add one, accepting that moisture damage without a barrier may not be
          covered by the manufacturer warranty.</span>
        </label></p>
        <div class="zenx-quote-actions">
          <?php if ($zqBarrier['can_add'] && !$zqBarrier['has_barrier_line']) { ?>
          <button type="submit" name="barrier_choice" value="add" class="zenx-quote-btn zenx-quote-btn-primary">
            Add <?php echo $e($zqBarrier['label']); ?> — <?php echo (int)$zqBarrier['needed_qty']; ?> roll<?php echo $zqBarrier['needed_qty'] === 1 ? '' : 's'; ?>, <?php echo $e(ZenxQuoteManager::money($zqBarrier['add_amount'])); ?></button>
          <?php } ?>
          <?php if ($zqBarrier['has_barrier_line']) { ?>
          <button type="submit" name="barrier_choice" value="remove" class="zenx-quote-btn zenx-quote-btn-danger">
            Remove <?php echo $e($zqBarrier['label']); ?></button>
          <?php } ?>
          <button type="submit" name="barrier_choice" value="already_have" class="zenx-quote-btn">
            I already have a vapor barrier</button>
          <button type="submit" name="barrier_choice" value="opt_out" class="zenx-quote-btn">
            Opt out — no barrier</button>
          <button type="submit" name="barrier_choice" value="not_needed" class="zenx-quote-btn">
            Not needed — wood/other subfloor</button>
        </div>
      </form>
      </div>
    </div>
  <?php } ?>

  <?php if (in_array($q['status'], ['sent', 'viewed', 'accepted'], true) && !ZenxQuoteManager::isExpired($q)) { ?>
    <div class="zenx-quote-box zenx-quote-noprint">
      <h2>Accept this quote</h2>
      <?php if (!empty($zqBarrier['required'])) { ?>
      <p><strong>One choice first:</strong> please make your <?php echo $e($zqBarrier['label']); ?>
      choice in the box above before accepting.</p>
      <?php } ?>
      <?php if ($t['fee_percent'] > 0 && $t['payment_method'] === '') { ?>
      <p><strong>You have not chosen a payment method yet — that is fine.</strong> Choose one below and the amount due now will update before you accept. Nothing is charged until you finish checkout.</p>
      <?php } ?>
      <p><strong>Anything already in your cart is removed</strong> and replaced by the items on this quote.</p>
      <p>Accepting loads these items at the quoted prices and takes you to checkout to pay
      <strong id="zqDueNowText"><?php echo $t['fee_percent'] > 0 && $t['payment_method'] === '' ? 'the amount for the payment method you choose' : $e(ZenxQuoteManager::money($t['due_now_payable'])); ?></strong><?php echo $t['balance'] > 0 ? ' now (' . $e(lcfirst($t['terms_label'])) . '), with ' . $e(ZenxQuoteManager::money($t['balance'])) . ' ' . $e(lcfirst($t['balance_label'])) : ' (paid in full)'; ?>.</p>
      <?php echo zen_draw_form('zenx_quote_accept', ZenxQuoteManager::viewUrl($q)); ?>
        <?php echo zen_draw_hidden_field('action', 'accept'); ?>
        <?php if ($t['fee_percent'] > 0) { ?>
        <fieldset class="zenx-quote-payment">
          <legend><strong>Choose how you will pay</strong></legend>
          <?php foreach (ZenxQuoteManager::paymentMethods() as $zqPayKey => $zqPayLabel) {
              $zqFee = ZenxQuoteManager::paymentFeeApplies($zqPayKey);
              $zqDue = $zqFee ? $t['due_now_with_fee'] : $t['due_now']; ?>
          <label class="zenx-quote-payment-choice">
            <input type="radio" name="payment_method" value="<?php echo $e($zqPayKey); ?>"
              data-due="<?php echo $e(ZenxQuoteManager::money($zqDue)); ?>"<?php echo $t['payment_method'] === $zqPayKey ? ' checked' : ''; ?> required>
            <span><strong><?php echo $e($zqPayLabel); ?> — due now <?php echo $e(ZenxQuoteManager::money($zqDue)); ?></strong><?php echo $zqFee
                ? ' (includes ' . $e(ZenxQuoteManager::qty($t['fee_percent'])) . '% service fee of ' . $e(ZenxQuoteManager::money($t['fee_due'])) . ')'
                : ' (no service fee)'; ?></span>
          </label>
          <?php } ?>
          <p><small>No surprises at checkout: the service fee above is the only extra charge for paying by
          <?php echo $e(implode(' or ', $zqFeeLabels)); ?>, and it is shown before you accept.
          <?php if ($t['balance'] > 0) { ?>The same <?php echo $e(ZenxQuoteManager::qty($t['fee_percent'])); ?>% applies to the balance if you pay it by <?php echo $e(implode(' or ', $zqFeeLabels)); ?>.<?php } ?></small></p>
        </fieldset>
        <script>
        (function(){var barrierRequired=<?php echo !empty($zqBarrier['required']) ? 'true' : 'false'; ?>;
        var radios=document.querySelectorAll('input[name="payment_method"]');
        var btn=document.getElementById('zqAcceptBtn');var due=document.getElementById('zqDueNowText');
          function upd(){var picked=false;for(var i=0;i<radios.length;i++){if(radios[i].checked){picked=true;
          if(btn&&barrierRequired){btn.disabled=true;btn.textContent='Choose vapor barrier option above first';}
          else if(btn){btn.disabled=false;btn.textContent='Accept & Pay '+radios[i].getAttribute('data-due');}
          if(due)due.textContent=radios[i].getAttribute('data-due');}}
          if(!picked&&btn){btn.disabled=true;btn.textContent=barrierRequired?'Choose vapor barrier option above first':'Choose a payment method above';}}
        for(var i=0;i<radios.length;i++){radios[i].addEventListener('change',upd);}upd();})();
        </script>
        <?php } ?>
        <button type="submit" id="zqAcceptBtn" class="zenx-quote-btn zenx-quote-btn-primary zenx-quote-btn-large"<?php echo (!empty($zqBarrier['required']) || ($t['fee_percent'] > 0 && $t['payment_method'] === '')) ? ' disabled' : ''; ?>><?php echo !empty($zqBarrier['required']) ? 'Choose vapor barrier option above first' : ($t['fee_percent'] > 0 && $t['payment_method'] === '' ? 'Choose a payment method above' : 'Accept &amp; Pay ' . $e(ZenxQuoteManager::money($t['due_now_payable']))); ?></button>
      </form>
      <h3>Ask a question</h3>
      <?php echo zen_draw_form('zenx_quote_question', ZenxQuoteManager::viewUrl($q)); ?>
        <?php echo zen_draw_hidden_field('action', 'question'); ?>
        <p><textarea name="question" rows="3" cols="60" required></textarea></p>
        <button type="submit" class="zenx-quote-btn zenx-quote-btn-secondary">Send question</button>
      </form>
      <?php if ($q['status'] !== 'accepted') { ?>
      <h3>Decline</h3>
      <?php echo zen_draw_form('zenx_quote_decline', ZenxQuoteManager::viewUrl($q)); ?>
        <?php echo zen_draw_hidden_field('action', 'decline'); ?>
        <p><input type="text" name="decline_reason" size="50" placeholder="Reason (optional)"></p>
        <button type="submit" class="zenx-quote-btn zenx-quote-btn-danger">Decline quote</button>
      </form>
      <?php } ?>
    </div>
  <?php } elseif ($q['status'] === 'converted') { ?>
    <div class="zenx-quote-box"><p>This quote is now order <strong>#<?php echo (int)$q['orders_id']; ?></strong>. Thank you!</p></div>
  <?php } elseif ($q['status'] === 'expired' || ZenxQuoteManager::isExpired($q)) { ?>
    <div class="zenx-quote-box"><p>This quote has expired. <a href="<?php echo $e(zen_href_link('zenx_quote')); ?>">Request a new quote</a> and we will re-price it.</p></div>
  <?php } ?>

<?php } else { ?>
  <h1>Request a Quote</h1>
  <p>Tell us what you need and we will email you a priced quote with a link to accept and pay online.</p>
  <?php if (ZenxQuoteManager::cfg('ALLOW_GUEST', 'true') === 'true') { ?>
  <p>No account needed — logging in is optional and just pre-fills your details.</p>
  <?php } ?>

  <?php if (!empty($zenxQuoteMine)) { ?>
    <h2>My Quotes</h2>
    <div class="zenx-quote-table-wrap"><table class="table">
      <thead><tr><th>Quote</th><th>Date</th><th>Status</th><th>Total</th><th></th></tr></thead><tbody>
      <?php foreach ($zenxQuoteMine as $mq) { ?>
        <tr><td><?php echo $e($mq['quote_number']); ?></td>
        <td><?php echo $e(date('M j, Y', strtotime((string)$mq['date_added']))); ?></td>
        <td><span class="zenx-quote-pill zenx-quote-pill-<?php echo $e($mq['status']); ?>"><?php echo $e(ZenxQuoteManager::statusLabel((string)$mq['status'])); ?></span></td>
        <td><?php echo in_array($mq['status'], ['new', 'draft'], true) ? 'Being priced' : $e(ZenxQuoteManager::money((float)$mq['total'])); ?></td>
        <td><a href="<?php echo $e(ZenxQuoteManager::viewUrl($mq)); ?>">View</a></td></tr>
      <?php } ?>
      </tbody></table></div>
  <?php } ?>

  <?php echo zen_draw_form('zenx_quote_request', zen_href_link('zenx_quote')); ?>
    <?php echo zen_draw_hidden_field('action', 'request'); ?>
    <?php echo zen_draw_hidden_field('quote_source', ($zenxQuoteSource ?? 'form') === 'cart' ? 'cart' : 'form'); ?>
    <p class="zenx-quote-hp" aria-hidden="true"><label>Leave this field empty<input type="text" name="zenx_hp_field" tabindex="-1" autocomplete="off"></label></p>
    <div class="zenx-quote-box">
      <p><label><?php echo ZenxQuoteManager::requireFullName() ? 'Your full name *' : 'Your name *'; ?><br><input type="text" name="customer_name" size="40" required autocomplete="name" maxlength="128"<?php echo ZenxQuoteManager::requireFullName() ? ' placeholder="First and last name" pattern=".*\\S+\\s+\\S+.*" title="Please enter your first and last name"' : ''; ?>
        value="<?php echo $e($zenxQuoteContact['name'] ?? ''); ?>"></label></p>
      <p><label>Email *<br><input type="email" name="customer_email" size="40" required
        value="<?php echo $e($zenxQuoteContact['email'] ?? ''); ?>"></label></p>
      <p><label>Phone<?php echo ZenxQuoteManager::cfg('REQUIRE_PHONE', 'false') === 'true' ? ' *' : ''; ?><br>
        <input type="tel" name="customer_phone" size="40" value="<?php echo $e($zenxQuoteContact['phone'] ?? ''); ?>"></label></p>
      <p><label>Company<br><input type="text" name="customer_company" size="40" value="<?php echo $e($zenxQuoteContact['company'] ?? ''); ?>"></label></p>
<?php if (ZenxQuoteManager::requireDeliveryAddress()) { ?>
      <fieldset class="zenx-quote-address">
        <legend>Delivery / job address *</legend>
        <p>We need the full address so we can quote delivery or freight accurately.</p>
        <p><label>Street address *<br><input type="text" name="delivery_street" size="40" required autocomplete="street-address" maxlength="128"
          value="<?php echo $e($zenxQuoteContact['street'] ?? ''); ?>"></label></p>
        <p><label>Town / city *<br><input type="text" name="delivery_city" size="40" required autocomplete="address-level2" maxlength="80"
          value="<?php echo $e($zenxQuoteContact['city'] ?? ''); ?>"></label></p>
        <p><label>State *<br><input type="text" name="delivery_state" size="12" required autocomplete="address-level1" maxlength="32" placeholder="e.g. FL"
          value="<?php echo $e($zenxQuoteContact['state'] ?? ''); ?>"></label>
        &nbsp;<label>ZIP / postal code *<br><input type="text" name="delivery_zip" size="12" required autocomplete="postal-code" maxlength="12"
          value="<?php echo $e($zenxQuoteContact['zip'] ?? ''); ?>"></label></p>
        <p><label>Country<br><input type="text" name="delivery_country" size="24" autocomplete="country-name" maxlength="64"
          value="<?php echo $e($zenxQuoteContact['country'] ?? ''); ?>"></label></p>
      </fieldset>
<?php } ?>
<?php if (!ZenxQuoteManager::requireDeliveryAddress()) { ?>
      <p><label>Country (if outside our country)<br><input type="text" name="delivery_country" size="24" autocomplete="country-name" maxlength="64"
        value="<?php echo $e($zenxQuoteContact['country'] ?? ''); ?>"></label></p>
<?php } ?>
      <p><label>Needed by<br><input type="date" name="needed_by"></label>
      &nbsp;<label>Delivery or pickup<br>
        <select name="fulfillment">
          <option value="either">Either</option>
<?php if (ZenxQuoteManager::fulfillmentDeliveryOffered()) { ?>
          <option value="delivery">Delivery</option>
<?php } ?>
          <option value="ship_freight">Ship it (freight)</option>
          <option value="pickup">Pickup</option>
        </select></label></p>
    </div>
    <h2>Items to quote</h2>
    <div class="zenx-quote-table-wrap"><table class="table zenx-quote-items" id="zenx-quote-lines">
      <thead><tr><th class="zenx-quote-col-item">Item</th><th>Model</th><th>Qty / Square Feet</th><th>Note</th></tr></thead>
      <tbody>
      <?php
      $rows = $zenxQuotePrefill !== [] ? $zenxQuotePrefill : [['products_id' => 0, 'name' => '', 'model' => '', 'qty' => 1]];
      foreach ($rows as $i => $line) { ?>
        <tr>
          <td><div class="zenx-quote-search-wrap"><input type="text" name="line_name[]" class="zenx-quote-product-search" size="40" autocomplete="off"
              value="<?php echo $e($line['name'] ?? ''); ?>"
              placeholder="Search product name or model, or describe the item"></div>
              <input type="hidden" name="line_products_id[]" value="<?php echo (int)($line['products_id'] ?? 0); ?>">
              <input type="hidden" name="line_attributes[]" value="<?php echo $e($line['attributes'] ?? ''); ?>">
              <?php foreach (ZenxQuoteManager::attributeLines($line) as $zqOpt) { ?><br><small><?php echo $e($zqOpt); ?></small><?php } ?></td>
          <td><input type="text" name="line_model[]" size="14" value="<?php echo $e($line['model'] ?? ''); ?>"></td>
          <td><?php if (!empty($line['is_area'])) { $cov = (float)($line['coverage_sqft'] ?? 0); ?>
            <label>Square feet to cover *<br>
            <input type="number" name="line_area[]" class="zenx-quote-area-input" step="any" min="0" size="8" required
              placeholder="e.g. 500" value="<?php echo ($line['area_sqft'] ?? 0) > 0 ? $e(ZenxQuoteManager::qtyInput($line['area_sqft'])) : ''; ?>"
              data-coverage="<?php echo $e($cov); ?>" data-mode="<?php echo (int)($line['area_mode'] ?? 0); ?>"></label>
            <label>Waste %<br><input type="number" name="line_waste[]" class="zenx-quote-waste-input" step="any" min="0" max="50" size="5"
              value="<?php echo $e(ZenxQuoteManager::qtyInput($line['waste_percent'] ?? ZenxQuoteManager::areaWastePercent())); ?>"></label>
            <input type="hidden" name="line_qty[]" value="1">
            <?php if ($cov > 0 && (int)($line['area_mode'] ?? 0) === 2) { ?>
              <span class="zenx-quote-area-note">Sold by the carton: <?php echo $e(ZenxQuoteManager::qty($cov)); ?> sq ft per carton.</span>
              <span class="zenx-quote-area-est" aria-live="polite"></span>
            <?php } elseif ((int)($line['area_mode'] ?? 0) === 2) { ?>
              <span class="zenx-quote-area-note">Sold by the carton — tell us the square feet and we will work out the cartons.</span>
            <?php } else { ?>
              <span class="zenx-quote-area-note">Priced by square foot.</span>
            <?php } ?>
          <?php } else { ?>
            <label>Qty<br><input type="number" name="line_qty[]" step="any" min="0" size="6" value="<?php echo $e(ZenxQuoteManager::qtyInput($line['qty'] ?? 1)); ?>"></label>
            <input type="hidden" name="line_area[]" value="0"><input type="hidden" name="line_waste[]" value="">
          <?php } ?></td>
          <td><input type="text" name="line_note[]" size="24" value="<?php echo $e($line['note'] ?? ''); ?>"></td>
        </tr>
      <?php } ?>
      </tbody></table></div>
    <p><button type="button" class="zenx-quote-btn zenx-quote-btn-secondary" id="zenx-quote-add-line">Add another item</button></p>
    <p><label>Notes for us<br><textarea name="notes" rows="4" cols="70"
      placeholder="Sizes, colors, job details, anything that helps us price it right"></textarea></label></p>
    <p><button type="submit" class="zenx-quote-btn zenx-quote-btn-primary zenx-quote-btn-large">Send quote request</button></p>
  </form>
  <style>
  .zenx-quote-search-wrap{position:relative}
  .zenx-quote-search-list{position:absolute;z-index:1050;left:0;right:0;top:100%;margin:2px 0 0;padding:0;list-style:none;background:#fff;border:2px solid #0369a1;border-radius:8px;box-shadow:0 8px 24px rgba(0,0,0,.22);max-height:320px;overflow:auto}
  .zenx-quote-search-list li{margin:0;padding:0}
  .zenx-quote-search-list button{display:block;width:100%;text-align:left;background:#fff;border:0;border-bottom:1px solid #e2e8f0;padding:10px 12px;cursor:pointer;color:#0f172a;font-size:15px;line-height:1.35}
  .zenx-quote-search-list button:hover,.zenx-quote-search-list button.zenx-quote-search-active{background:#e0f2fe}
  .zenx-quote-search-list .zenx-quote-search-meta{display:block;color:#475569;font-size:13px;margin-top:2px}
  .zenx-quote-search-empty{padding:10px 12px;color:#475569}
  </style>
  <script>
  (function(){
    var searchUrl = <?php echo json_encode(html_entity_decode(zen_href_link('zenx_quote', 'zenx_action=product_search'), ENT_QUOTES, 'UTF-8')); ?>;
    var defaultWaste = <?php echo json_encode(ZenxQuoteManager::qty(ZenxQuoteManager::areaWastePercent())); ?>;

    function estimate(input){
      var cell = input.closest('td'); if (!cell) return;
      var est = cell.querySelector('.zenx-quote-area-est'); if (!est) return;
      var area = parseFloat(input.value) || 0;
      var coverage = parseFloat(input.getAttribute('data-coverage')) || 0;
      var wasteInput = cell.querySelector('.zenx-quote-waste-input');
      var waste = wasteInput ? (parseFloat(wasteInput.value) || 0) : 0;
      if (area > 0 && coverage > 0) {
        var cartons = Math.ceil(area * (1 + waste / 100) / coverage - 1e-9);
        est.textContent = '≈ ' + cartons + ' cartons (' + (cartons * coverage).toFixed(2) + ' sq ft coverage)';
      } else { est.textContent = ''; }
    }
    function bindEstimate(cell){
      if (!cell) return;
      var input = cell.querySelector('.zenx-quote-area-input');
      if (!input || input.dataset.zenxEstimateBound) return;
      input.dataset.zenxEstimateBound = '1';
      estimate(input);
      input.addEventListener('input', function(){ estimate(input); });
      var waste = cell.querySelector('.zenx-quote-waste-input');
      if (waste) waste.addEventListener('input', function(){ estimate(input); });
    }
    function qtyCell(row){ return row.cells[2]; }
    function setQtyCell(row, product){
      var cell = qtyCell(row); if (!cell) return;
      cell.textContent = '';
      if (product && product.is_area) {
        var coverage = parseFloat(product.coverage_sqft) || 0;
        var mode = parseInt(product.area_mode, 10) || 0;
        var areaLabel = document.createElement('label');
        areaLabel.appendChild(document.createTextNode('Square feet to cover *'));
        areaLabel.appendChild(document.createElement('br'));
        var area = document.createElement('input');
        area.type = 'number'; area.name = 'line_area[]'; area.className = 'zenx-quote-area-input';
        area.step = 'any'; area.min = '0'; area.size = 8; area.required = true;
        area.placeholder = 'e.g. 500';
        area.setAttribute('data-coverage', coverage);
        area.setAttribute('data-mode', mode);
        areaLabel.appendChild(area);
        cell.appendChild(areaLabel);
        var wasteLabel = document.createElement('label');
        wasteLabel.appendChild(document.createTextNode('Waste %'));
        wasteLabel.appendChild(document.createElement('br'));
        var waste = document.createElement('input');
        waste.type = 'number'; waste.name = 'line_waste[]'; waste.className = 'zenx-quote-waste-input';
        waste.step = 'any'; waste.min = '0'; waste.max = '50'; waste.size = 5; waste.value = defaultWaste;
        wasteLabel.appendChild(waste);
        cell.appendChild(wasteLabel);
        var qty = document.createElement('input');
        qty.type = 'hidden'; qty.name = 'line_qty[]'; qty.value = '1';
        cell.appendChild(qty);
        var note = document.createElement('span');
        note.className = 'zenx-quote-area-note';
        note.textContent = coverage > 0 && mode === 2
          ? 'Sold by the carton: ' + coverage + ' sq ft per carton.'
          : (mode === 2 ? 'Sold by the carton — tell us the square feet and we will work out the cartons.' : 'Priced by square foot.');
        cell.appendChild(note);
        var est = document.createElement('span');
        est.className = 'zenx-quote-area-est'; est.setAttribute('aria-live', 'polite');
        cell.appendChild(est);
        bindEstimate(cell);
        area.focus();
      } else {
        var label = document.createElement('label');
        label.appendChild(document.createTextNode('Qty'));
        label.appendChild(document.createElement('br'));
        var qtyInput = document.createElement('input');
        qtyInput.type = 'number'; qtyInput.name = 'line_qty[]';
        qtyInput.step = 'any'; qtyInput.min = '0'; qtyInput.size = 6; qtyInput.value = '1';
        label.appendChild(qtyInput);
        cell.appendChild(label);
        var areaHidden = document.createElement('input');
        areaHidden.type = 'hidden'; areaHidden.name = 'line_area[]'; areaHidden.value = '0';
        cell.appendChild(areaHidden);
        var wasteHidden = document.createElement('input');
        wasteHidden.type = 'hidden'; wasteHidden.name = 'line_waste[]'; wasteHidden.value = '';
        cell.appendChild(wasteHidden);
        qtyInput.focus();
        qtyInput.select();
      }
    }
    function initAutocomplete(input){
      if (!input || input.dataset.zenxAutocompleteBound) return;
      input.dataset.zenxAutocompleteBound = '1';
      input.setAttribute('role', 'combobox');
      input.setAttribute('aria-autocomplete', 'list');
      input.setAttribute('aria-expanded', 'false');
      var wrap = input.closest('.zenx-quote-search-wrap') || input.parentNode;
      var list = document.createElement('ul');
      list.className = 'zenx-quote-search-list';
      list.setAttribute('role', 'listbox');
      list.hidden = true;
      wrap.appendChild(list);
      var timer = null, controller = null, results = [], active = -1;
      function close(){
        list.hidden = true; list.textContent = ''; results = []; active = -1;
        input.setAttribute('aria-expanded', 'false');
      }
      function row(){ return input.closest('tr'); }
      function clearSelection(){
        var r = row(); if (!r) return;
        var id = r.querySelector('input[name="line_products_id[]"]');
        var attrs = r.querySelector('input[name="line_attributes[]"]');
        if (id) id.value = '0';
        if (attrs) attrs.value = '';
      }
      function choose(product){
        var r = row(); if (!r) return;
        input.value = product.name || '';
        var model = r.querySelector('input[name="line_model[]"]');
        var id = r.querySelector('input[name="line_products_id[]"]');
        var attrs = r.querySelector('input[name="line_attributes[]"]');
        if (model) model.value = product.model || '';
        if (id) id.value = product.products_id || '0';
        if (attrs) attrs.value = '';
        close();
        setQtyCell(r, product);
      }
      function render(products){
        results = products; active = -1; list.textContent = '';
        if (!products.length) {
          var empty = document.createElement('li');
          empty.className = 'zenx-quote-search-empty';
          empty.textContent = 'No matching product — you can still describe it and send the request.';
          list.appendChild(empty);
        } else {
          products.forEach(function(product, index){
            var li = document.createElement('li');
            var button = document.createElement('button');
            button.type = 'button';
            button.setAttribute('role', 'option');
            button.appendChild(document.createTextNode(product.name || ''));
            var meta = [];
            if (product.model) meta.push(product.model);
            if (product.manufacturer) meta.push(product.manufacturer);
            if (product.is_area) meta.push('enter square feet');
            if (meta.length) {
              var span = document.createElement('span');
              span.className = 'zenx-quote-search-meta';
              span.textContent = meta.join(' · ');
              button.appendChild(span);
            }
            button.addEventListener('mousedown', function(event){ event.preventDefault(); choose(product); });
            button.addEventListener('mouseenter', function(){ setActive(index); });
            li.appendChild(button);
            list.appendChild(li);
          });
        }
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
      }
      function setActive(index){
        var buttons = list.querySelectorAll('button');
        if (!buttons.length) return;
        active = (index + buttons.length) % buttons.length;
        buttons.forEach(function(button, i){
          button.classList.toggle('zenx-quote-search-active', i === active);
        });
      }
      input.addEventListener('input', function(){
        clearSelection();
        var term = input.value.trim();
        window.clearTimeout(timer);
        if (controller) controller.abort();
        if (term.length < 2) { close(); return; }
        timer = window.setTimeout(function(){
          controller = window.AbortController ? new AbortController() : null;
          fetch(searchUrl + (searchUrl.indexOf('?') === -1 ? '?' : '&') + 'term=' + encodeURIComponent(term), {
            credentials: 'same-origin',
            headers: {'Accept': 'application/json'},
            signal: controller ? controller.signal : undefined
          }).then(function(response){ return response.ok ? response.json() : {products: []}; })
            .then(function(data){ render(Array.isArray(data.products) ? data.products : []); })
            .catch(function(error){ if (!error || error.name !== 'AbortError') close(); });
        }, 250);
      });
      input.addEventListener('keydown', function(event){
        if (list.hidden) return;
        if (event.key === 'ArrowDown') { event.preventDefault(); setActive(active + 1); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); setActive(active - 1); }
        else if (event.key === 'Enter' && active >= 0 && results[active]) {
          event.preventDefault(); choose(results[active]);
        } else if (event.key === 'Escape') { close(); }
      });
      input.addEventListener('blur', function(){ window.setTimeout(close, 150); });
      var r = row();
      var model = r ? r.querySelector('input[name="line_model[]"]') : null;
      if (model && !model.dataset.zenxModelBound) {
        model.dataset.zenxModelBound = '1';
        model.addEventListener('input', clearSelection);
      }
    }
    document.querySelectorAll('.zenx-quote-product-search').forEach(initAutocomplete);
    document.querySelectorAll('#zenx-quote-lines tbody tr').forEach(function(row){ bindEstimate(qtyCell(row)); });
    document.getElementById('zenx-quote-add-line').addEventListener('click', function(){
      var tbody = document.querySelector('#zenx-quote-lines tbody');
      var row = tbody.rows[tbody.rows.length - 1].cloneNode(true);
      row.querySelectorAll('.zenx-quote-search-list').forEach(function(list){ list.remove(); });
      row.querySelectorAll('input').forEach(function(input){
        delete input.dataset.zenxAutocompleteBound;
        delete input.dataset.zenxEstimateBound;
        delete input.dataset.zenxModelBound;
        if (input.name === 'line_qty[]' && input.type !== 'hidden') { input.value = '1'; }
        else if (input.classList.contains('zenx-quote-waste-input')) { input.value = defaultWaste; }
        else { input.value = input.type === 'hidden' ? '0' : ''; }
      });
      var est = row.querySelector('.zenx-quote-area-est'); if (est) est.textContent = '';
      tbody.appendChild(row);
      initAutocomplete(row.querySelector('.zenx-quote-product-search'));
      bindEstimate(qtyCell(row));
      var search = row.querySelector('.zenx-quote-product-search');
      if (search) search.focus();
    });
  })();
  </script>
<?php } ?>
</div>
