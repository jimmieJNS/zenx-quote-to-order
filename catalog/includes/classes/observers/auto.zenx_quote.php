<?php
/**
 * zenX Quote-to-Order observer: Request a Quote button + popup
 * questionnaire on product pages, Send Cart for Quote on the cart page, My Quotes link in
 * My Account, and linking a checkout order back to its quote.
 * No core edits.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}
class zcObserverZenxQuote extends base
{
    public function __construct()
    {
        // On the PayPal IPN page this observer is loaded by the
        // paypal_ipn auto-loader only to hear the order-created
        // event; there is no shopper session to guard there (the
        // stored session copy is restored by core afterwards).
        if (!defined('ZENX_QUOTE_PAYPAL_IPN')) {
            $this->guardQuoteCheckout();
        }
        $this->attach($this, ['NOTIFY_FOOTER_END', 'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS', 'NOTIFY_SHIPPING_MODULE_GET_ALL_QUOTES', 'NOTIFY_SHIPPING_MODULE_CALCULATE_CHEAPEST']);
    }
    /**
     * Runs on every storefront request while an accepted quote is in the
     * session: drops the quote price when it no longer matches, and keeps
     * coupons and gift certificates out of a quote checkout.
     */
    private function guardQuoteCheckout(): void
    {
        global $messageStack, $current_page_base;
        if (empty($_SESSION['zenx_quote_checkout']['quote_id'])) return;
        if (!class_exists('ZenxQuoteManager')) require_once __DIR__ . '/../ZenxQuoteManager.php';
        $page = (string)($current_page_base ?? ($_GET['main_page'] ?? ''));
        // Returning from PayPal Website Payments Standard: the
        // order was made by ipn_main_handler.php from a stored
        // session copy, so this session still holds the quote.
        // Never stop that customer or tell them to accept (and pay)
        // again: let checkout_process finish, then drop the quote
        // quietly on the success page.
        $paypalReturn = ($page === 'checkout_process'
                || $page === 'checkout_success')
            && (($_GET['referer'] ?? '') === 'paypal'
                || ($_SESSION['payment'] ?? '') === 'paypal');
        if ($paypalReturn) {
            if ($page === 'checkout_success') {
                ZenxQuoteManager::clearCheckout();
            }
            return;
        }
        $inCheckout = strpos($page, 'checkout') === 0 && $page !== 'checkout_success';
        $problem = ZenxQuoteManager::checkoutProblem();
        if ($problem !== '') {
            ZenxQuoteManager::clearCheckout();
            if (isset($messageStack) && is_object($messageStack)) {
                $messageStack->add_session($inCheckout ? 'checkout_shipping' : 'header', $problem, 'caution');
            }
            if ($inCheckout) {
                zen_redirect(zen_href_link(FILENAME_CHECKOUT_SHIPPING, '', 'SSL'));
            }
            return;
        }
        // The quoted price is final: a coupon or gift certificate would
        // be used up without lowering it.
        unset($_SESSION['cc_id'], $_SESSION['cot_gv'], $_POST['dc_redeem_code'], $_POST['cot_gv']);
        if ($page === 'checkout_payment' && isset($messageStack) && is_object($messageStack)) {
            $messageStack->add('checkout_payment', 'Coupons and gift certificates cannot be used when paying a quote. Your balance and codes are not touched.', 'caution');
        }
    }

    public function update(&$class, $eventID, $paramsArray = [], &$param2 = null)
    {
        if ($eventID === 'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS') {
            if (!class_exists('ZenxQuoteManager')) require_once __DIR__ . '/../ZenxQuoteManager.php';
            // Core checkout sends the order id; older PayPal IPN
            // pages send no id, where the global $insert_id holds it.
            $orderId = (int)$paramsArray;
            if ($orderId <= 0) {
                global $insert_id;
                $orderId = (int)($insert_id ?? 0);
            }
            ZenxQuoteManager::linkCheckoutOrder($orderId);
            return;
        }
        if ($eventID === 'NOTIFY_SHIPPING_MODULE_GET_ALL_QUOTES'
            || $eventID === 'NOTIFY_SHIPPING_MODULE_CALCULATE_CHEAPEST') {
            if (!class_exists('ZenxQuoteManager')) require_once __DIR__ . '/../ZenxQuoteManager.php';
            $quote = ZenxQuoteManager::checkoutShippingQuote();
            if ($quote !== null) {
                // An accepted quote already decided fulfillment and
                // shipping price: replace every carrier/contact quote
                // with that sole method and preselect it.
                $_SESSION['shipping'] = ZenxQuoteManager::checkoutShippingSelection();
                $param2 = $eventID === 'NOTIFY_SHIPPING_MODULE_GET_ALL_QUOTES'
                    ? [$quote]
                    : $_SESSION['shipping'];
            }
            return;
        }
        global $current_page_base;
        if (!class_exists('ZenxQuoteManager')) require_once __DIR__ . '/../ZenxQuoteManager.php';
        if (!ZenxQuoteManager::enabled()) return;
        $page = $current_page_base ?? '';

        if ($page === 'product_info' && !empty($_GET['products_id'])) {
            $product = ZenxQuoteManager::productRow((int)$_GET['products_id']);
            if (!$product || !ZenxQuoteManager::buttonForProduct($product)) return;
            $url = html_entity_decode(
                zen_href_link('zenx_quote', 'products_id=' . (int)$product['products_id']),
                ENT_QUOTES, 'UTF-8'
            );
            $placement = ZenxQuoteManager::cfg('BUTTON_PLACEMENT', 'beside');
            if (!in_array($placement, ['beside','questions','above_cart','below_cart','below_price','replace','custom'], true)) $placement = 'beside';
            $replace = $placement === 'replace';
            $customSelector = trim(ZenxQuoteManager::cfg('BUTTON_CUSTOM_SELECTOR', '#zenxQuoteButtonPlaceholder'));
            $extraClass = preg_replace('/[^A-Za-z0-9 _-]/', '', ZenxQuoteManager::cfg('BUTTON_CSS_CLASS', ''));
            $label = ZenxQuoteManager::buttonLabel();
            $questionnaire = ZenxQuoteManager::questionnaireForProduct($product);
            $popup = null;
            if ($questionnaire) {
                $info = ZenxQuoteManager::areaInfo($product);
                $coverage = (float)$info['coverage'];
                if ($coverage <= 0) $coverage = ZenxQuoteManager::coverageForProduct($product);
                $customerId = isset($_SESSION['customer_id']) ? (int)$_SESSION['customer_id'] : 0;
                $contact = ['name' => '', 'email' => '', 'phone' => '',
                    'street' => '', 'city' => '', 'state' => '', 'zip' => ''];
                if ($customerId > 0) {
                    $prefill = ZenxQuoteManager::customerPrefill($customerId);
                    foreach ($contact as $key => $value) {
                        if (!empty($prefill[$key])) $contact[$key] = $prefill[$key];
                    }
                }
                if ($contact['name'] === '') {
                    $contact['name'] = trim((string)($_SESSION['customer_first_name'] ?? '')
                        . ' ' . (string)($_SESSION['customer_last_name'] ?? ''));
                }
                if ($contact['email'] === '') {
                    $contact['email'] = (string)($_SESSION['customer_email_address'] ?? '');
                }
                $_SESSION['zenx_quote_popup_token'] = bin2hex(random_bytes(16));
                $_SESSION['zenx_quote_popup_started'] = time();
                // The popup questions come from the shop's form
                // definition (Customers > zenX Quotes > Form
                // builder); stores that never edited it get the
                // legacy flooring questionnaire from their settings.
                $formDefinition = ZenxQuoteManager::formDefinition();
                $formQuestions = ZenxQuoteManager::formEnabledQuestions($formDefinition);
                $roomQuestion = ZenxQuoteManager::formQuestionOfType($formDefinition, 'room_size');
                $popup = [
                    'submitUrl' => html_entity_decode(zen_href_link('zenx_quote'), ENT_QUOTES, 'UTF-8'),
                    'fullFormUrl' => $url,
                    'productId' => (int)$product['products_id'],
                    'coverage' => $coverage,
                    'waste' => ZenxQuoteManager::areaWastePercent(),
                    'photoMaxMb' => max(1, min(20, (int)ZenxQuoteManager::cfg('QUESTIONNAIRE_PHOTO_MAX_MB', '5'))),
                    'questions' => $formQuestions,
                    'hasRoom' => $roomQuestion !== null,
                    'roomRequired' => $roomQuestion !== null && !empty($roomQuestion['required']),
                    'askFulfillment' => ZenxQuoteManager::formQuestionOfType($formDefinition, 'fulfillment') !== null,
                    'askLocation' => ZenxQuoteManager::formQuestionOfType($formDefinition, 'location') !== null,
                    'requireFullName' => ZenxQuoteManager::requireFullName(),
                    'requireDeliveryAddress' => ZenxQuoteManager::requireDeliveryAddress(),
                    'allowGuest' => ZenxQuoteManager::cfg('ALLOW_GUEST', 'true') === 'true',
                    'askStairs' => ZenxQuoteManager::formQuestionOfType($formDefinition, 'stairs') !== null,
                    'askTransitions' => ZenxQuoteManager::formQuestionOfType($formDefinition, 'transitions') !== null,
                    'addonQuestions' => ZenxQuoteManager::addonQuestionsForProduct($product),
                    'askAddons' => ZenxQuoteManager::formQuestionOfType($formDefinition, 'product_addons') !== null,
                    'addonsRequired' => ($addonQuestion = ZenxQuoteManager::formQuestionOfType($formDefinition, 'product_addons')) !== null && !empty($addonQuestion['required']),
                    'hasPhoto' => ZenxQuoteManager::formQuestionOfType($formDefinition, 'photo') !== null,
                    'installServiceArea' => ZenxQuoteManager::installServiceArea(),
                    'installOutsideNote' => ZenxQuoteManager::installOutsideNote(),
                ];
            }
            $e = static fn($v) => ZenxQuoteManager::e($v);
            ?>
<style>
a.zenx-quote-btn{display:inline-flex!important;align-items:center;justify-content:center;min-height:52px;padding:13px 26px!important;border:2px solid #0369a1!important;border-radius:8px!important;background:#fff!important;color:#0369a1!important;font-size:17px!important;font-weight:700!important;line-height:1.2!important;text-decoration:none!important;cursor:pointer;box-shadow:0 2px 5px rgba(0,0,0,.18);margin:8px 8px 8px 0;vertical-align:middle}
a.zenx-quote-btn:hover,a.zenx-quote-btn:focus{background:#0369a1!important;color:#fff!important;text-decoration:none!important;outline:3px solid rgba(14,165,233,.4);outline-offset:2px}
<?php if ($questionnaire) { ?>
.zqq-overlay{position:fixed;inset:0;background:rgba(2,20,35,.62);z-index:100000;display:none;align-items:flex-start;justify-content:center;overflow-y:auto;padding:12px;box-sizing:border-box}
.zqq-overlay.zqq-open{display:flex}
.zqq-modal{background:#fff;color:#0f172a;width:100%;max-width:640px;border-radius:14px;padding:22px 22px 18px;box-sizing:border-box;box-shadow:0 18px 50px rgba(0,0,0,.35);margin:auto 0;font-size:16px;line-height:1.45}
.zqq-modal *{box-sizing:border-box}
.zqq-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
.zqq-head h2{margin:0;font-size:24px;line-height:1.2;color:#0c4a6e}
.zqq-close{flex:0 0 auto;width:48px;height:48px;border:2px solid #0369a1;border-radius:8px;background:#fff;color:#0369a1;font-size:24px;line-height:1;cursor:pointer}
.zqq-close:hover,.zqq-close:focus{background:#0369a1;color:#fff;outline:3px solid rgba(14,165,233,.4);outline-offset:2px}
.zqq-product{font-weight:700;margin:10px 0 2px}
.zqq-intro{margin:6px 0 14px;color:#334155}
.zqq-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.zqq-field{margin:0 0 12px}
.zqq-field label,.zqq-field legend{display:block;font-weight:700;margin:0 0 5px;color:#0f172a}
.zqq-field input[type=text],.zqq-field input[type=email],.zqq-field input[type=tel],.zqq-field input[type=number],.zqq-field input[type=date],.zqq-field input[type=file],.zqq-field select,.zqq-field textarea{width:100%;min-height:52px;padding:12px;border:2px solid #94a3b8;border-radius:8px;font-size:16px;background:#fff;color:#0f172a}
.zqq-field textarea{min-height:84px}
.zqq-field input:focus,.zqq-field select:focus,.zqq-field textarea:focus{border-color:#0369a1;outline:3px solid rgba(14,165,233,.35);outline-offset:1px}
fieldset.zqq-field{border:0;padding:0}
.zqq-radios{display:flex;flex-wrap:wrap;gap:8px}
.zqq-radios label{display:inline-flex;align-items:center;gap:7px;font-weight:600;border:2px solid #94a3b8;border-radius:8px;padding:11px 14px;min-height:52px;cursor:pointer;margin:0}
.zqq-radios input{width:20px;height:20px;margin:0}
.zqq-radios label:has(input:checked){border-color:#0369a1;background:#e0f2fe}
.zqq-summary{background:#f0f9ff;border:2px solid #7dd3fc;border-radius:10px;padding:13px 15px;margin:14px 0}
.zqq-summary strong{color:#0c4a6e}
.zqq-error{display:none;background:#fef2f2;border:2px solid #fca5a5;color:#7f1d1d;border-radius:10px;padding:12px 14px;margin:14px 0;font-weight:600}
.zqq-error.zqq-show{display:block}
.zqq-success{display:none;text-align:center;padding:18px 4px}
.zqq-success.zqq-show{display:block}
.zqq-actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:16px}
.zqq-submit{flex:1 1 240px;min-height:56px;padding:14px 24px;border:2px solid #0369a1;border-radius:8px;background:#0369a1;color:#fff;font-size:18px;font-weight:700;cursor:pointer}
.zqq-submit:hover,.zqq-submit:focus{background:#075985;outline:3px solid rgba(14,165,233,.4);outline-offset:2px}
.zqq-submit[disabled]{opacity:.6;cursor:wait}
.zqq-cancel{min-height:56px;padding:14px 20px;border:2px solid #64748b;border-radius:8px;background:#fff;color:#334155;font-size:16px;font-weight:700;cursor:pointer}
.zqq-small{font-size:14px;color:#475569}
.zqq-conditional{border-left:4px solid #7dd3fc;padding:2px 0 2px 14px;margin:-4px 0 12px 4px}
.zqq-transition-types{display:grid;gap:8px}
.zqq-transition-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.zqq-transition-row>label{flex:1 1 200px;display:inline-flex;align-items:center;gap:7px;font-weight:600;border:2px solid #94a3b8;border-radius:8px;padding:11px 14px;min-height:52px;cursor:pointer;margin:0}
.zqq-transition-row>label input{width:20px;height:20px;margin:0}
.zqq-transition-row>label:has(input:checked){border-color:#0369a1;background:#e0f2fe}
.zqq-transition-qty{display:inline-flex;align-items:center;gap:7px;font-weight:700}
.zqq-transition-qty[hidden]{display:none}
.zqq-transition-qty input{width:96px;min-height:52px;padding:12px;border:2px solid #94a3b8;border-radius:8px;font-size:16px;background:#fff;color:#0f172a}
.zqq-addon{border:2px solid #cbd5e1;border-radius:10px;padding:12px 14px;margin:0 0 10px}.zqq-addon legend{font-weight:700;padding:0 4px}.zqq-transition-total{background:#f0f9ff;border:2px solid #7dd3fc;border-radius:10px;padding:11px 14px;margin:0 0 12px;font-weight:700;color:#0c4a6e}
.zqq-photo-choices{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 8px}
.zqq-photo-option{position:relative;flex:1 1 200px}
.zqq-photo-option input[type=file]{position:absolute!important;width:1px!important;height:1px!important;min-height:0!important;padding:0!important;border:0!important;opacity:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.zqq-photo-choice{display:flex!important;align-items:center;justify-content:center;min-height:56px;margin:0!important;padding:13px 18px;border:2px solid #0369a1;border-radius:8px;background:#fff;color:#0369a1!important;font-size:17px;font-weight:700;text-align:center;cursor:pointer}
.zqq-photo-choice:hover{background:#e0f2fe}
.zqq-photo-option input[type=file]:focus-visible+.zqq-photo-choice{outline:3px solid rgba(14,165,233,.55);outline-offset:2px;background:#e0f2fe}
/* Desktop: uploading an existing picture is the primary choice. */
.zqq-photo-upload{background:#0369a1;color:#fff!important}
.zqq-photo-upload:hover{background:#075985}
.zqq-photo-preview{display:flex;gap:14px;align-items:flex-start;background:#f0f9ff;border:2px solid #7dd3fc;border-radius:10px;padding:12px;margin:10px 0}
.zqq-photo-preview[hidden]{display:none}
.zqq-photo-preview img{width:120px;height:120px;max-width:40vw;object-fit:cover;border:1px solid #94a3b8;border-radius:8px;background:#fff}
.zqq-photo-preview p{margin:0 0 6px;overflow-wrap:anywhere}
.zqq-photo-name{font-weight:700}
.zqq-photo-remove{min-height:48px;padding:10px 16px;border:2px solid #64748b;border-radius:8px;background:#fff;color:#334155;font-size:16px;font-weight:700;cursor:pointer}
.zqq-photo-remove:hover,.zqq-photo-remove:focus{border-color:#0369a1;color:#0369a1;outline:3px solid rgba(14,165,233,.4);outline-offset:2px}
.zqq-hp{position:absolute!important;left:-10000px!important;top:auto;width:1px;height:1px;overflow:hidden}
@media(max-width:560px){.zqq-overlay{padding:0}.zqq-modal{max-width:none;min-height:100dvh;border-radius:0;padding:18px 16px}.zqq-grid{grid-template-columns:1fr}.zqq-actions{flex-direction:column}.zqq-submit,.zqq-cancel{width:100%}.zqq-photo-option{flex:1 1 140px}
/* Phone: snapping a photo is the primary choice. */
.zqq-photo-camera{background:#0369a1;color:#fff!important}.zqq-photo-camera:hover{background:#075985}
.zqq-photo-upload{background:#fff;color:#0369a1!important}.zqq-photo-upload:hover{background:#e0f2fe}}
<?php } ?>
</style>
<?php if ($questionnaire) { ?>
<div class="zqq-overlay" id="zqqOverlay" data-zenx-quote-version="1.2.38" hidden>
  <div class="zqq-modal" role="dialog" aria-modal="true" aria-labelledby="zqqTitle" aria-describedby="zqqIntro">
    <div class="zqq-head">
      <h2 id="zqqTitle"><?php echo $e(ZenxQuoteManager::questionnaireTitle()); ?></h2>
      <button type="button" class="zqq-close" id="zqqClose" aria-label="Close quote form">&times;</button>
    </div>
    <p class="zqq-product"><?php echo $e($product['products_name']); ?><?php if (trim((string)$product['products_model']) !== '') { ?> (<?php echo $e($product['products_model']); ?>)<?php } ?></p>
    <p class="zqq-intro" id="zqqIntro"><?php echo $e(ZenxQuoteManager::questionnaireIntro()); ?></p>
<?php if (!empty($popup['allowGuest'])) { ?>
    <p class="zqq-small">No account needed — logging in is optional and just pre-fills your details.</p>
<?php } ?>
    <form id="zqqForm" method="post" enctype="multipart/form-data" action="<?php echo $e($popup['submitUrl']); ?>">
      <input type="hidden" name="zenx_action" value="questionnaire_submit">
      <input type="hidden" name="products_id" value="<?php echo (int)$product['products_id']; ?>">
      <input type="hidden" name="zenx_form_token" id="zqqToken" value="<?php echo $e($_SESSION['zenx_quote_popup_token']); ?>">
<?php if (!empty($_SESSION['securityToken'])) { ?>      <input type="hidden" name="securityToken" value="<?php echo $e($_SESSION['securityToken']); ?>">
<?php } ?>
      <div class="zqq-hp" aria-hidden="true"><label>Leave this field empty<input type="text" name="zenx_hp_field" tabindex="-1" autocomplete="off"></label></div>
<?php
      // Questions come from the shop's form definition (Form builder).
      // Built-in types render the exact fields the fixed questionnaire
      // used; generic types render standard inputs. Conditional
      // questions start hidden and are revealed by the JS below (and
      // re-checked server-side — hidden answers are never stored).
      foreach ($popup['questions'] as $zqQuestion) {
        $zqType = $zqQuestion['type'];
        $zqKey = $zqQuestion['key'];
        $zqLabel = $zqQuestion['label'];
        $zqRequired = !empty($zqQuestion['required']);
        $zqStar = $zqRequired && ($zqQuestion['required_star'] ?? true) !== false ? ' *' : '';
        $zqShowWhen = $zqQuestion['show_when'] ?? null;
        $zqWrapAttrs = ' data-zqq-question="' . $e($zqQuestion['id']) . '"'
            . ($zqShowWhen !== null
                ? ' data-show-when-question="' . $e($zqShowWhen['question'])
                  . '" data-show-when-value="' . $e($zqShowWhen['value']) . '" hidden'
                : '');
        $zqHelp = trim((string)$zqQuestion['help']);
        $zqPlaceholder = trim((string)$zqQuestion['placeholder']);
        if ($zqType === 'room_size') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <div class="zqq-grid">
        <div class="zqq-field"><label for="zqqLength"><?php echo $e($zqLabel); ?></label>
          <input type="number" id="zqqLength" name="room_length_ft" step="any" min="0" inputmode="decimal" placeholder="e.g. 12"></div>
        <div class="zqq-field"><label for="zqqWidth">Room width (ft)</label>
          <input type="number" id="zqqWidth" name="room_width_ft" step="any" min="0" inputmode="decimal" placeholder="e.g. 10"></div>
        <div class="zqq-field"><label for="zqqArea">Or total sq ft to cover</label>
          <input type="number" id="zqqArea" name="area_sqft" step="any" min="0" inputmode="decimal" placeholder="e.g. 120"></div>
        <div class="zqq-field"><label for="zqqWaste">Waste / overage %</label>
          <input type="number" id="zqqWaste" name="waste_percent" step="any" min="0" max="50" inputmode="decimal" value="<?php echo $e(ZenxQuoteManager::qtyInput($popup['waste'])); ?>"></div>
      </div>
      <div class="zqq-summary" id="zqqSummary" aria-live="polite">Enter your room size and we will estimate the square feet and boxes needed. <strong>Estimate only — we will confirm pricing and quantities.</strong></div>
      </div>
<?php   } elseif ($zqType === 'stairs') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?></legend>
        <div class="zqq-radios">
          <label><input type="radio" name="stairs" value="no"<?php echo $zqRequired ? ' required' : ''; ?>> No stairs</label>
          <label><input type="radio" name="stairs" value="yes"> Yes, stairs</label>
        </div></fieldset>
      <div class="zqq-field" id="zqqStairCountWrap" hidden><label for="zqqStairCount">About how many stair steps?</label>
        <input type="number" id="zqqStairCount" name="stair_count" step="1" min="1" max="500" inputmode="numeric" placeholder="e.g. 13"></div>
      </div>
<?php   } elseif ($zqType === 'transitions') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?></legend>
        <div class="zqq-radios">
          <label><input type="radio" name="transitions" value="yes"<?php echo $zqRequired ? ' required' : ''; ?>> Yes</label>
          <label><input type="radio" name="transitions" value="no"> No</label>
          <label><input type="radio" name="transitions" value="not_sure"> Not sure</label>
        </div></fieldset>
      <div class="zqq-conditional" id="zqqTransitionWrap" hidden>
        <fieldset class="zqq-field"><legend>What types, and how many of each? (check each type you need)</legend>
          <div class="zqq-transition-types">
<?php     foreach ($zqQuestion['options'] as $zqOption) { ?>
            <div class="zqq-transition-row">
              <label><input type="checkbox" name="transition_types[]" value="<?php echo $e($zqOption['value']); ?>"<?php echo $zqOption['value'] === 'other' ? ' id="zqqTransitionOtherCheck"' : ''; ?>> <?php echo $e($zqOption['label']); ?></label>
              <span class="zqq-transition-qty" hidden><label for="zqqTransitionQty_<?php echo $e($zqOption['value']); ?>">How many?</label>
                <input type="number" id="zqqTransitionQty_<?php echo $e($zqOption['value']); ?>" name="transition_qty[<?php echo $e($zqOption['value']); ?>]" step="1" min="1" max="500" inputmode="numeric" placeholder="e.g. 2" aria-label="How many <?php echo $e($zqOption['label']); ?>"></span>
            </div>
<?php     } ?>
          </div></fieldset>
        <div class="zqq-transition-total" id="zqqTransitionTotal" aria-live="polite">Total transitions / moldings: 0</div>
        <div class="zqq-field" id="zqqTransitionOtherWrap" hidden><label for="zqqTransitionOther">Other type</label>
          <input type="text" id="zqqTransitionOther" name="transition_other" maxlength="120" placeholder="e.g. baby threshold"></div>
        <div class="zqq-field"><label for="zqqTransitionNotes">Lengths or notes (optional)</label>
          <input type="text" id="zqqTransitionNotes" name="transition_notes" maxlength="500" placeholder="e.g. two doorways about 3 ft each"></div>
      </div>
      </div>
<?php   } elseif ($zqType === 'product_addons') {
          if (($popup['addonQuestions'] ?? []) !== []) { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></legend>
<?php     if ($zqHelp !== '') { ?><p class="zqq-small"><?php echo $e($zqHelp); ?></p><?php } ?>
<?php     foreach ($popup['addonQuestions'] as $zqAddon) { ?>
        <fieldset class="zqq-addon"><legend><?php echo $e($zqAddon['label']); ?></legend>
          <div class="zqq-radios">
            <label><input type="radio" name="product_addons[<?php echo $e($zqAddon['key']); ?>]" value="yes"<?php echo $zqRequired ? ' required data-zqq-required="1"' : ''; ?>> Yes, quote it</label>
            <label><input type="radio" name="product_addons[<?php echo $e($zqAddon['key']); ?>]" value="no"> No</label>
            <label><input type="radio" name="product_addons[<?php echo $e($zqAddon['key']); ?>]" value="not_sure"> Not sure</label>
          </div></fieldset>
<?php     } ?>
        <div class="zqq-field"><label for="zqqAddonDetails">Add-on details (optional)</label>
          <input type="text" id="zqqAddonDetails" name="product_addons_details" maxlength="500" placeholder="e.g. grout color, pad thickness, glue type"></div>
      </fieldset>
      </div>
<?php     }
        } elseif ($zqType === 'fulfillment') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?></legend>
        <div class="zqq-radios">
<?php     $zqFirstOption = true;
          foreach ($zqQuestion['options'] as $zqOption) { ?>
          <label><input type="radio" name="fulfillment" value="<?php echo $e($zqOption['value']); ?>"<?php echo $zqFirstOption && $zqRequired ? ' required' : ''; ?>> <?php echo $e($zqOption['label']); ?></label>
<?php       $zqFirstOption = false; } ?>
        </div></fieldset>
      </div>
<?php   } elseif ($zqType === 'location') {
          $zqAskFulfillment = $popup['askFulfillment'];
          $zqRequireAddress = !empty($popup['requireDeliveryAddress']);
?>
      <div<?php echo $zqWrapAttrs; ?>>
      <div id="zqqLocationWrap"<?php echo $zqAskFulfillment && !$zqRequireAddress ? ' hidden' : ''; ?>>
        <p class="zqq-small" id="zqqLocationHelp"<?php echo $zqAskFulfillment && !$zqRequireAddress ? '' : ' hidden'; ?>></p>
        <div class="zqq-field" id="zqqStreetWrap"><label for="zqqStreet" id="zqqStreetLabel">Delivery street address<?php echo $zqRequireAddress ? ' *' : ''; ?></label>
          <input type="text" id="zqqStreet" name="delivery_street" autocomplete="street-address" maxlength="128" aria-describedby="zqqLocationHelp"<?php echo $zqRequireAddress ? ' required' : ''; ?> value="<?php echo $e($contact['street'] ?? ''); ?>"></div>
        <div class="zqq-grid">
          <div class="zqq-field" id="zqqTownWrap"><label for="zqqTown" id="zqqTownLabel"><?php echo $zqRequireAddress ? 'Delivery town / city *' : $e($zqLabel); ?></label>
            <input type="text" id="zqqTown" name="town" autocomplete="address-level2" maxlength="80" aria-describedby="zqqLocationHelp"<?php echo $zqRequireAddress ? ' required' : ''; ?> value="<?php echo $e($contact['city'] ?? ''); ?>"></div>
          <div class="zqq-field" id="zqqStateWrap"><label for="zqqState" id="zqqStateLabel">State<?php echo $zqRequireAddress ? ' *' : ''; ?></label>
            <input type="text" id="zqqState" name="state" autocomplete="address-level1" maxlength="32" placeholder="e.g. FL" aria-describedby="zqqLocationHelp"<?php echo $zqRequireAddress ? ' required' : ''; ?> value="<?php echo $e($contact['state'] ?? ''); ?>"></div>
          <div class="zqq-field" id="zqqZipWrap"><label for="zqqZip" id="zqqZipLabel">ZIP code<?php echo $zqRequireAddress ? ' *' : ''; ?></label>
            <input type="text" id="zqqZip" name="zip" autocomplete="postal-code" maxlength="12" inputmode="numeric" aria-describedby="zqqLocationHelp"<?php echo $zqRequireAddress ? ' required' : ''; ?> value="<?php echo $e($contact['zip'] ?? ''); ?>"></div>
        </div>
      </div>
      </div>
<?php   } elseif ($zqType === 'contact') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <div class="zqq-grid">
        <div class="zqq-field"><label for="zqqName"><?php echo !empty($popup['requireFullName']) ? 'Your full name *' : 'Your name *'; ?></label>
          <input type="text" id="zqqName" name="customer_name" autocomplete="name" maxlength="128" required<?php echo !empty($popup['requireFullName']) ? ' placeholder="First and last name" pattern=".*\\S+\\s+\\S+.*" title="Please enter your first and last name"' : ''; ?> value="<?php echo $e($contact['name']); ?>"></div>
        <div class="zqq-field"><label for="zqqPhone">Phone<?php echo ZenxQuoteManager::cfg('REQUIRE_PHONE', 'false') === 'true' ? ' *' : ''; ?></label>
          <input type="tel" id="zqqPhone" name="customer_phone" autocomplete="tel" maxlength="64"<?php echo ZenxQuoteManager::cfg('REQUIRE_PHONE', 'false') === 'true' ? ' required' : ''; ?> value="<?php echo $e($contact['phone']); ?>"></div>
      </div>
      <div class="zqq-field"><label for="zqqEmail">Email *</label>
        <input type="email" id="zqqEmail" name="customer_email" autocomplete="email" maxlength="255" required value="<?php echo $e($contact['email']); ?>"></div>
      </div>
<?php   } elseif ($zqType === 'photo') {
          $zqPhotoHelp = $zqHelp !== ''
              ? str_replace('{max_mb}', (string)(int)$popup['photoMaxMb'], $zqHelp)
              : 'On a phone, tap Take a photo to snap one now, or Upload a picture to choose one you already have. On a computer, choose Upload a picture. JPG, PNG, WebP or GIF, up to '
                  . (int)$popup['photoMaxMb'] . ' MB. A photo helps us quote accurately.';
?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></legend>
        <p class="zqq-small" id="zqqPhotoHelp"><?php echo $e($zqPhotoHelp); ?></p>
        <div class="zqq-photo-choices">
          <span class="zqq-photo-option">
            <input type="file" id="zqqPhotoCamera" name="room_photo_camera" accept="image/*" capture="environment" aria-label="Take a photo" aria-describedby="zqqPhotoHelp">
            <label class="zqq-photo-choice zqq-photo-camera" for="zqqPhotoCamera">Take a photo</label>
          </span>
          <span class="zqq-photo-option">
            <input type="file" id="zqqPhoto" name="room_photo" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="Upload a picture" aria-describedby="zqqPhotoHelp">
            <label class="zqq-photo-choice zqq-photo-upload" for="zqqPhoto">Upload a picture</label>
          </span>
        </div>
        <div class="zqq-photo-preview" id="zqqPhotoPreview" hidden>
          <img id="zqqPhotoThumb" alt="Preview of your photo">
          <div>
            <p class="zqq-photo-name" id="zqqPhotoName"></p>
            <p class="zqq-small">This is the one photo that will be sent. Tap Take a photo or Upload a picture above to replace it.</p>
            <button type="button" class="zqq-photo-remove" id="zqqPhotoRemove">Remove photo</button>
          </div>
        </div>
      </fieldset>
      </div>
<?php   } elseif ($zqType === 'select') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <div class="zqq-field"><label for="zqqQ_<?php echo $e($zqQuestion['id']); ?>"><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></label>
<?php     if ($zqHelp !== '') { ?><p class="zqq-small"><?php echo $e($zqHelp); ?></p><?php } ?>
        <select id="zqqQ_<?php echo $e($zqQuestion['id']); ?>" name="<?php echo $e($zqKey); ?>" data-zqq-input="<?php echo $e($zqQuestion['id']); ?>"<?php echo $zqRequired ? ' required data-zqq-required="1"' : ''; ?>>
          <option value="">Please choose</option>
<?php     foreach ($zqQuestion['options'] as $zqOption) { ?>
          <option value="<?php echo $e($zqOption['value']); ?>"><?php echo $e($zqOption['label']); ?></option>
<?php     } ?>
        </select></div>
      </div>
<?php   } elseif ($zqType === 'radio' || $zqType === 'yesno') {
          $zqOptions = $zqType === 'yesno'
              ? [['value' => 'yes', 'label' => 'Yes'], ['value' => 'no', 'label' => 'No']]
              : $zqQuestion['options'];
?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></legend>
<?php     if ($zqHelp !== '') { ?><p class="zqq-small"><?php echo $e($zqHelp); ?></p><?php } ?>
        <div class="zqq-radios">
<?php     $zqFirstOption = true;
          foreach ($zqOptions as $zqOption) { ?>
          <label><input type="radio" name="<?php echo $e($zqKey); ?>" value="<?php echo $e($zqOption['value']); ?>" data-zqq-input="<?php echo $e($zqQuestion['id']); ?>"<?php echo $zqFirstOption && $zqRequired ? ' required data-zqq-required="1"' : ''; ?>> <?php echo $e($zqOption['label']); ?></label>
<?php       $zqFirstOption = false; } ?>
        </div></fieldset>
      </div>
<?php   } elseif ($zqType === 'checkboxes') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <fieldset class="zqq-field"><legend><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></legend>
<?php     if ($zqHelp !== '') { ?><p class="zqq-small"><?php echo $e($zqHelp); ?></p><?php } ?>
        <div class="zqq-transition-types"<?php echo $zqRequired ? ' data-zqq-required-checkboxes="' . $e($zqLabel) . '"' : ''; ?>>
<?php     foreach ($zqQuestion['options'] as $zqOption) { ?>
          <div class="zqq-transition-row">
            <label><input type="checkbox" name="<?php echo $e($zqKey); ?>[]" value="<?php echo $e($zqOption['value']); ?>" data-zqq-input="<?php echo $e($zqQuestion['id']); ?>"> <?php echo $e($zqOption['label']); ?></label>
<?php       if (!empty($zqQuestion['quantity_per_option'])) { ?>
            <span class="zqq-transition-qty" hidden><label for="zqqQ_<?php echo $e($zqQuestion['id'] . '_' . $zqOption['value']); ?>">How many?</label>
              <input type="number" id="zqqQ_<?php echo $e($zqQuestion['id'] . '_' . $zqOption['value']); ?>" name="<?php echo $e($zqKey); ?>_qty[<?php echo $e($zqOption['value']); ?>]" step="1" min="1" max="500" inputmode="numeric" placeholder="e.g. 2" data-zqq-qty-for="<?php echo $e($zqOption['value']); ?>" aria-label="How many <?php echo $e($zqOption['label']); ?>"></span>
<?php       } ?>
          </div>
<?php     } ?>
        </div></fieldset>
      </div>
<?php   } elseif ($zqType === 'textarea') { ?>
      <div<?php echo $zqWrapAttrs; ?>>
      <div class="zqq-field"><label for="zqqQ_<?php echo $e($zqQuestion['id']); ?>"><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></label>
<?php     if ($zqHelp !== '') { ?><p class="zqq-small"><?php echo $e($zqHelp); ?></p><?php } ?>
        <textarea id="zqqQ_<?php echo $e($zqQuestion['id']); ?>" name="<?php echo $e($zqKey); ?>" maxlength="4000" data-zqq-input="<?php echo $e($zqQuestion['id']); ?>"<?php echo $zqPlaceholder !== '' ? ' placeholder="' . $e($zqPlaceholder) . '"' : ''; ?><?php echo $zqRequired ? ' required data-zqq-required="1"' : ''; ?>></textarea></div>
      </div>
<?php   } else {
          // text / number / date
          $zqInputType = $zqType === 'number' ? 'number' : ($zqType === 'date' ? 'date' : 'text');
?>
      <div<?php echo $zqWrapAttrs; ?>>
      <div class="zqq-field"><label for="zqqQ_<?php echo $e($zqQuestion['id']); ?>"><?php echo $e($zqLabel); ?><?php echo $zqStar; ?></label>
<?php     if ($zqHelp !== '') { ?><p class="zqq-small"><?php echo $e($zqHelp); ?></p><?php } ?>
        <input type="<?php echo $zqInputType; ?>" id="zqqQ_<?php echo $e($zqQuestion['id']); ?>" name="<?php echo $e($zqKey); ?>" data-zqq-input="<?php echo $e($zqQuestion['id']); ?>"<?php echo $zqType === 'number' ? ' step="any" inputmode="decimal"' : ''; ?><?php echo $zqType === 'text' ? ' maxlength="500"' : ''; ?><?php echo $zqPlaceholder !== '' ? ' placeholder="' . $e($zqPlaceholder) . '"' : ''; ?><?php echo $zqRequired ? ' required data-zqq-required="1"' : ''; ?>></div>
      </div>
<?php   }
      }
?>
      <div class="zqq-error" id="zqqError" role="alert"></div>
      <div class="zqq-actions">
        <button type="submit" class="zqq-submit" id="zqqSubmit">Send Quote Request</button>
        <button type="button" class="zqq-cancel" id="zqqCancel">Cancel</button>
      </div>
      <p class="zqq-small">Prefer the full form? <a href="<?php echo $e($url); ?>">Open the quote request page</a>.</p>
    </form>
    <div class="zqq-success" id="zqqSuccess" role="status">
      <h3>Request received</h3>
      <p id="zqqSuccessText"></p>
      <p><a id="zqqSuccessLink" href="#">View your quote request</a></p>
      <div class="zqq-actions"><button type="button" class="zqq-submit" id="zqqDone">Done</button></div>
    </div>
  </div>
</div>
<?php } ?>
<script>
(function(){
  var url = <?php echo json_encode($url); ?>;
  var replace = <?php echo $replace ? 'true' : 'false'; ?>;
  var placement = <?php echo json_encode($placement); ?>;
  var customSelector = <?php echo json_encode($customSelector); ?>;
  var extraClass = <?php echo json_encode(trim((string)$extraClass)); ?>;
  var label = <?php echo json_encode($label); ?>;
<?php if ($questionnaire) { ?>
  var popup = <?php echo json_encode($popup); ?>;
  var overlay = document.getElementById('zqqOverlay');
  var form = document.getElementById('zqqForm');
  var lastFocus = null;
  function el(id){ return document.getElementById(id); }
  function num(id){ var node = el(id); var n = node ? parseFloat(node.value) : NaN; return isNaN(n) ? 0 : n; }
  function fmt(n){ return (Math.round(n * 100) / 100).toString().replace(/\.0+$/, '').replace(/(\.\d)0$/, '$1'); }
  function currentArea(){
    var length = num('zqqLength'), width = num('zqqWidth');
    if (length > 0 && width > 0) return length * width;
    return num('zqqArea');
  }
  function updateSummary(){
    if (!el('zqqSummary')) return;
    var area = currentArea();
    var waste = Math.max(0, Math.min(50, num('zqqWaste')));
    var box = el('zqqSummary'); if (!box) return;
    if (!(area > 0)) {
      box.innerHTML = 'Enter your room size and we will estimate the square feet and boxes needed. <strong>Estimate only — we will confirm pricing and quantities.</strong>';
      return;
    }
    var withWaste = area * (1 + waste / 100);
    var text = '<strong>Estimate:</strong> ' + fmt(area) + ' sq ft'
      + (waste > 0 ? ' + ' + fmt(waste) + '% waste = ' + fmt(withWaste) + ' sq ft' : '');
    if (popup.coverage > 0) {
      var boxes = Math.ceil(withWaste / popup.coverage - 1e-9);
      text += ' &middot; about <strong>' + boxes + ' box' + (boxes === 1 ? '' : 'es') + '</strong>'
        + ' (' + fmt(popup.coverage) + ' sq ft per box)';
    } else {
      text += ' &middot; boxes to be confirmed';
    }
    text += '.<br><strong>Estimate only — we will confirm pricing and quantities before you pay anything.</strong>';
    box.innerHTML = text;
  }
  function syncAreaFromRoom(){
    var length = num('zqqLength'), width = num('zqqWidth');
    if (length > 0 && width > 0 && el('zqqArea')) el('zqqArea').value = fmt(length * width);
    updateSummary();
  }
  ['zqqLength', 'zqqWidth'].forEach(function(id){ if (el(id)) el(id).addEventListener('input', syncAreaFromRoom); });
  ['zqqArea', 'zqqWaste'].forEach(function(id){ if (el(id)) el(id).addEventListener('input', updateSummary); });
  if (popup.askStairs) {
    form.querySelectorAll('input[name="stairs"]').forEach(function(radio){
      radio.addEventListener('change', function(){
        var wrap = el('zqqStairCountWrap');
        var yes = form.querySelector('input[name="stairs"]:checked');
        wrap.hidden = !(yes && yes.value === 'yes');
        el('zqqStairCount').required = !wrap.hidden;
      });
    });
  }
  if (popup.askFulfillment) {
    // One town/ZIP pair, relabelled by the fulfillment choice:
    // delivery/ship reveal required delivery town + ZIP, pickup
    // reveals only an optional town (no ZIP needed to pick up),
    // not sure reveals optional town + ZIP. Hidden fields are
    // never required, and the pickup ZIP is cleared/disabled so
    // no delivery detail is sent with a pickup.
    var syncFulfillment = function(){
      var chosen = form.querySelector('input[name="fulfillment"]:checked');
      var value = chosen ? chosen.value : '';
      var wrap = el('zqqLocationWrap');
      if (!wrap) return;
      if (popup.requireDeliveryAddress) {
        // Full delivery/job address on every request, pickup
        // included — always shown, always required.
        wrap.hidden = false;
        ['zqqStreet', 'zqqTown', 'zqqState', 'zqqZip'].forEach(function(id){
          var input = el(id);
          if (input) { input.required = true; input.disabled = false; }
        });
        ['zqqStreetWrap', 'zqqTownWrap', 'zqqStateWrap', 'zqqZipWrap'].forEach(function(id){
          if (el(id)) el(id).hidden = false;
        });
        el('zqqStreetLabel').textContent = 'Delivery street address *';
        el('zqqTownLabel').textContent = 'Delivery town / city *';
        el('zqqStateLabel').textContent = 'State *';
        el('zqqZipLabel').textContent = 'ZIP code *';
        var addressHelp = el('zqqLocationHelp');
        addressHelp.textContent = 'We need the full delivery / job address so we can quote delivery or freight accurately.';
        addressHelp.hidden = false;
        return;
      }
      var town = el('zqqTown'), zip = el('zqqZip');
      var townWrap = el('zqqTownWrap'), zipWrap = el('zqqZipWrap');
      var help = el('zqqLocationHelp');
      wrap.hidden = value === '';
      var delivery = value === 'delivery' || value === 'ship';
      townWrap.hidden = false;
      zipWrap.hidden = value === 'pickup';
      town.required = delivery;
      zip.required = delivery;
      zip.disabled = value === 'pickup';
      if (value === 'pickup') zip.value = '';
      if (delivery) {
        el('zqqTownLabel').textContent = 'Delivery town / city *';
        el('zqqZipLabel').textContent = 'Delivery ZIP code *';
        help.textContent = value === 'ship'
          ? 'Where should we ship it? Town and ZIP are required so we can quote the freight.'
          : 'Where should we deliver it? Town and ZIP are required so we can quote the delivery.';
      } else if (value === 'pickup') {
        el('zqqTownLabel').textContent = 'Your town (optional)';
        help.textContent = 'No ZIP needed for pickup. Your town is optional — it just helps us know where the job is.';
      } else if (value === 'not_sure') {
        el('zqqTownLabel').textContent = 'Town / city (optional)';
        el('zqqZipLabel').textContent = 'ZIP code (optional)';
        help.textContent = 'Optional for now — your town and ZIP help us estimate delivery if you need it.';
      }
      help.hidden = value === '';
    };
    form.querySelectorAll('input[name="fulfillment"]').forEach(function(radio){
      radio.addEventListener('change', syncFulfillment);
    });
    syncFulfillment();
  }
  if (popup.askTransitions) {
    var syncTransitions = function(){
      var wrap = el('zqqTransitionWrap');
      var chosen = form.querySelector('input[name="transitions"]:checked');
      wrap.hidden = !(chosen && chosen.value === 'yes');
      var total = 0;
      form.querySelectorAll('input[name="transition_types[]"]').forEach(function(check){
        var qty = el('zqqTransitionQty_' + check.value);
        var qtyWrap = qty ? qty.closest('.zqq-transition-qty') : null;
        var show = !wrap.hidden && check.checked;
        if (qtyWrap) qtyWrap.hidden = !show;
        if (qty) {
          qty.required = show;
          if (!check.checked) qty.value = '';
          if (show) {
            var n = parseInt(qty.value, 10);
            if (!isNaN(n) && n > 0) total += n;
          }
        }
      });
      el('zqqTransitionTotal').textContent = 'Total transitions / moldings: ' + total;
      var other = el('zqqTransitionOtherCheck');
      el('zqqTransitionOtherWrap').hidden = wrap.hidden || !other.checked;
      el('zqqTransitionOther').required = !el('zqqTransitionOtherWrap').hidden;
    };
    form.querySelectorAll('input[name="transitions"]').forEach(function(radio){
      radio.addEventListener('change', syncTransitions);
    });
    form.querySelectorAll('input[name="transition_types[]"]').forEach(function(check){
      check.addEventListener('change', function(){
        syncTransitions();
        if (check.checked) {
          var qty = el('zqqTransitionQty_' + check.value);
          if (qty) qty.focus();
        }
      });
      var qtyInput = el('zqqTransitionQty_' + check.value);
      if (qtyInput) qtyInput.addEventListener('input', syncTransitions);
    });
    syncTransitions();
  }
  // Form-builder conditionals: a question with data-show-when-*
  // shows only while the parent question's answer equals the
  // chosen value. Hidden questions lose their required flags (the
  // server also ignores hidden answers entirely).
  function parentValues(questionId){
    var values = [];
    form.querySelectorAll('[data-zqq-input="' + questionId + '"]').forEach(function(input){
      if (input.type === 'radio' || input.type === 'checkbox') {
        if (input.checked) values.push(input.value);
      } else if (input.value !== '') {
        values.push(input.value);
      }
    });
    // Built-in parents post under their fixed field names.
    if (!values.length) {
      var builtin = {stairs: 'stairs', transitions: 'transitions', fulfillment: 'fulfillment'}[questionId];
      if (builtin) {
        var chosen = form.querySelector('input[name="' + builtin + '"]:checked');
        if (chosen) values.push(chosen.value);
      }
    }
    return values;
  }
  function syncConditionals(){
    form.querySelectorAll('[data-show-when-question]').forEach(function(wrap){
      var values = parentValues(wrap.getAttribute('data-show-when-question'));
      var show = values.indexOf(wrap.getAttribute('data-show-when-value')) !== -1;
      wrap.hidden = !show;
      wrap.querySelectorAll('[data-zqq-required]').forEach(function(input){
        input.required = show;
      });
    });
  }
  form.addEventListener('change', syncConditionals);
  form.addEventListener('input', syncConditionals);
  syncConditionals();
  // Installation service area: once the town/ZIP shows the job is
  // outside it, the installation choice is taken away (materials
  // only is selected) and a note explains why, right by the
  // town/ZIP fields. The server enforces the same rule, so this
  // is presentation, not the only guard. No area configured (the
  // default) = nothing changes.
  function installAreaStatus(){
    var entries = popup.installServiceArea || [];
    if (!entries.length) return 'unrestricted';
    var zipNode = el('zqqZip'), townNode = el('zqqTown');
    var zip = zipNode && !zipNode.disabled ? zipNode.value.trim() : '';
    var zip5 = /^\d{5}/.test(zip) ? zip.slice(0, 5) : '';
    if (zip5) {
      for (var i = 0; i < entries.length; i++) {
        var m = /^(\d{3,5})(\*?)$/.exec(entries[i].trim());
        if (m && (m[2] === '*' ? zip5.indexOf(m[1]) === 0 : zip5 === m[1])) return 'inside';
      }
      return 'outside';
    }
    var town = townNode ? townNode.value.toLowerCase().replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim() : '';
    if (!town) return 'unknown';
    var hasTowns = false;
    for (var j = 0; j < entries.length; j++) {
      if (/^\d{3,5}\*?$/.test(entries[j].trim())) continue;
      hasTowns = true;
      var entry = entries[j].toLowerCase().replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();
      if (entry && entry === town) return 'inside';
    }
    return hasTowns ? 'outside' : 'unknown';
  }
  function syncInstallArea(){
    if (!(popup.installServiceArea || []).length) return;
    var radios = form.querySelectorAll('input[name="install_choice"]');
    if (!radios.length) return;
    var wrap = radios[0].closest('[data-zqq-question]');
    var note = el('zqqInstallAreaNote');
    if (!note) {
      note = document.createElement('div');
      note.id = 'zqqInstallAreaNote';
      note.className = 'zqq-summary';
      note.setAttribute('role', 'status');
      note.textContent = popup.installOutsideNote || '';
      var locationWrap = el('zqqLocationWrap');
      var anchor = locationWrap ? locationWrap.closest('[data-zqq-question]') : wrap;
      if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(note, anchor.nextSibling);
    }
    var outside = installAreaStatus() === 'outside';
    note.hidden = !outside;
    radios.forEach(function(radio){
      if (radio.value === 'materials_only') {
        if (outside) radio.checked = true;
      } else {
        radio.disabled = outside;
        if (outside) radio.checked = false;
      }
    });
    if (wrap) {
      if (outside) wrap.hidden = true;
      else if (!wrap.hasAttribute('data-show-when-question')) wrap.hidden = false;
    }
  }
  ['zqqTown', 'zqqZip'].forEach(function(id){
    if (el(id)) {
      el(id).addEventListener('input', syncInstallArea);
      el(id).addEventListener('change', syncInstallArea);
    }
  });
  form.querySelectorAll('input[name="fulfillment"]').forEach(function(radio){
    radio.addEventListener('change', syncInstallArea);
  });
  syncInstallArea();
  // Quantity-per-option checkboxes: checking a choice reveals its
  // How many? box (same pattern as transition types).
  form.querySelectorAll('input[data-zqq-qty-for]').forEach(function(qty){
    var wrap = qty.closest('[data-zqq-question]');
    if (!wrap) return;
    var check = wrap.querySelector('input[type="checkbox"][value="'
      + qty.getAttribute('data-zqq-qty-for') + '"]');
    if (!check) return;
    var syncQty = function(){
      var qtyWrap = qty.closest('.zqq-transition-qty');
      if (qtyWrap) qtyWrap.hidden = !check.checked;
      qty.required = check.checked;
      if (!check.checked) qty.value = '';
    };
    check.addEventListener('change', function(){
      syncQty();
      if (check.checked) qty.focus();
    });
    syncQty();
  });
  function openPopup(){
    lastFocus = document.activeElement;
    // Carry the product-page estimator (Area to Cover + Waste %) in.
    var areaEl = document.querySelector('#zenxCalcArea, [data-zenx-calc-area]');
    var wasteEl = document.querySelector('#zenxCalcWaste, [data-zenx-calc-waste]');
    if (areaEl && parseFloat(areaEl.value) > 0 && !(num('zqqArea') > 0) && el('zqqArea')) {
      el('zqqArea').value = areaEl.value;
    }
    if (wasteEl && wasteEl.value !== '' && !isNaN(parseFloat(wasteEl.value)) && el('zqqWaste')) {
      el('zqqWaste').value = wasteEl.value;
    }
    updateSummary();
    syncConditionals();
    syncInstallArea();
    overlay.hidden = false;
    overlay.classList.add('zqq-open');
    document.body.style.overflow = 'hidden';
    var firstField = overlay.querySelector(
      '[data-zqq-question]:not([hidden]) input:not([type="hidden"]):not([type="file"]),'
      + ' [data-zqq-question]:not([hidden]) select, [data-zqq-question]:not([hidden]) textarea');
    if (firstField) firstField.focus();
  }
  function closePopup(){
    overlay.classList.remove('zqq-open');
    overlay.hidden = true;
    document.body.style.overflow = '';
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }
  el('zqqClose').addEventListener('click', closePopup);
  el('zqqCancel').addEventListener('click', closePopup);
  el('zqqDone').addEventListener('click', closePopup);
  overlay.addEventListener('click', function(event){ if (event.target === overlay) closePopup(); });
  document.addEventListener('keydown', function(event){
    if (!overlay.classList.contains('zqq-open')) return;
    if (event.key === 'Escape') { closePopup(); return; }
    if (event.key !== 'Tab') return;
    var focusable = Array.prototype.slice.call(overlay.querySelectorAll(
      'button:not([disabled]), input:not([type="hidden"]), select, textarea, a[href]'
    )).filter(function(node){ return node.offsetParent !== null || node === document.activeElement; });
    if (!focusable.length) return;
    var first = focusable[0], last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
  });
  function showError(message){
    var box = el('zqqError');
    box.textContent = message;
    box.classList.add('zqq-show');
    box.scrollIntoView({block: 'nearest'});
  }
  // One room photo, two ways to provide it: snap one with the phone
  // camera (capture="environment") or upload an existing picture.
  // Selecting one clears the other, so exactly one photo is sent.
  var photoInputs = [el('zqqPhotoCamera'), el('zqqPhoto')].filter(function(input){ return !!input; });
  var photoPreviewUrl = null;
  function selectedPhotoFile(){
    for (var i = 0; i < photoInputs.length; i++) {
      if (photoInputs[i].files && photoInputs[i].files.length) return photoInputs[i].files[0];
    }
    return null;
  }
  function clearPhotoPreview(){
    if (photoPreviewUrl) { URL.revokeObjectURL(photoPreviewUrl); photoPreviewUrl = null; }
    var preview = el('zqqPhotoPreview');
    if (preview) preview.hidden = true;
    var thumb = el('zqqPhotoThumb');
    if (thumb) thumb.removeAttribute('src');
    var name = el('zqqPhotoName');
    if (name) name.textContent = '';
  }
  function syncPhoto(changed){
    var file = changed.files && changed.files.length ? changed.files[0] : null;
    if (!file) {
      if (!selectedPhotoFile()) clearPhotoPreview();
      return;
    }
    photoInputs.forEach(function(input){ if (input !== changed) input.value = ''; });
    if (file.size > popup.photoMaxMb * 1024 * 1024) {
      changed.value = '';
      clearPhotoPreview();
      showError('That photo is too large (max ' + popup.photoMaxMb + ' MB). Please take or choose a smaller one.');
      return;
    }
    var allowedTypes = ['image/jpeg', 'image/jpg', 'image/pjpeg', 'image/png', 'image/webp', 'image/gif'];
    if (file.type && allowedTypes.indexOf(file.type) === -1) {
      changed.value = '';
      clearPhotoPreview();
      showError('Please take or upload a JPG, PNG, WebP or GIF photo.');
      return;
    }
    el('zqqError').classList.remove('zqq-show');
    clearPhotoPreview();
    if (window.URL && URL.createObjectURL) {
      photoPreviewUrl = URL.createObjectURL(file);
      el('zqqPhotoThumb').src = photoPreviewUrl;
    }
    el('zqqPhotoName').textContent = file.name || 'Room photo';
    el('zqqPhotoPreview').hidden = false;
  }
  photoInputs.forEach(function(input){
    input.addEventListener('change', function(){ syncPhoto(input); });
  });
  var photoRemove = el('zqqPhotoRemove');
  if (photoRemove) {
    photoRemove.addEventListener('click', function(){
      photoInputs.forEach(function(input){ input.value = ''; });
      clearPhotoPreview();
      if (photoInputs.length) photoInputs[0].focus();
    });
  }
  form.addEventListener('submit', function(event){
    event.preventDefault();
    el('zqqError').classList.remove('zqq-show');
    if (popup.hasRoom && popup.roomRequired && !(currentArea() > 0)) {
      showError('Please enter the room length and width, or the total square feet to cover.');
      if (el('zqqLength')) el('zqqLength').focus();
      return;
    }
    var requiredBoxes = form.querySelectorAll('[data-zqq-required-checkboxes]');
    for (var bi = 0; bi < requiredBoxes.length; bi++) {
      var boxWrap = requiredBoxes[bi].closest('[data-zqq-question]');
      if (boxWrap && boxWrap.hidden) continue;
      if (!requiredBoxes[bi].querySelector('input[type="checkbox"]:checked')) {
        showError('Please choose at least one for: ' + requiredBoxes[bi].getAttribute('data-zqq-required-checkboxes'));
        var firstBox = requiredBoxes[bi].querySelector('input[type="checkbox"]');
        if (firstBox) firstBox.focus();
        return;
      }
    }
    var qtyInputs = form.querySelectorAll('input[data-zqq-qty-for]');
    for (var qi = 0; qi < qtyInputs.length; qi++) {
      var qtyWrap = qtyInputs[qi].closest('[data-zqq-question]');
      if (qtyWrap && qtyWrap.hidden) continue;
      var qtyCheck = form.querySelector('input[type="checkbox"][value="'
        + qtyInputs[qi].getAttribute('data-zqq-qty-for') + '"]');
      // Only this question's checkbox counts (same option value may
      // exist in another question).
      qtyCheck = qtyWrap ? qtyWrap.querySelector('input[type="checkbox"][value="'
        + qtyInputs[qi].getAttribute('data-zqq-qty-for') + '"]') : qtyCheck;
      if (qtyCheck && qtyCheck.checked) {
        var qtyVal = parseInt(qtyInputs[qi].value, 10);
        if (isNaN(qtyVal) || qtyVal < 1 || qtyVal > 500
            || String(qtyVal) !== String(qtyInputs[qi].value).trim()) {
          showError('Please enter how many of each checked choice you need (1 or more).');
          qtyInputs[qi].focus();
          return;
        }
      }
    }
    if (popup.requireFullName && el('zqqName')) {
      var nameParts = el('zqqName').value.trim().split(/\s+/).filter(Boolean);
      var firstLetters = (nameParts[0] || '').replace(/[^A-Za-zÀ-ÖØ-öø-ÿ]/g, '');
      var lastLetters = (nameParts[nameParts.length - 1] || '').replace(/[^A-Za-zÀ-ÖØ-öø-ÿ]/g, '');
      if (nameParts.length < 2 || firstLetters.length < 2 || lastLetters.length < 2) {
        showError('Please enter your full name (first and last name).');
        el('zqqName').focus();
        return;
      }
    }
    if (popup.requireDeliveryAddress) {
      var addressChecks = [
        ['zqqStreet', 'Please enter the full delivery street address.'],
        ['zqqTown', 'Please enter the delivery town / city.'],
        ['zqqState', 'Please enter the delivery state.'],
        ['zqqZip', 'Please enter the delivery ZIP code so we can quote the delivery or freight.']
      ];
      for (var aci = 0; aci < addressChecks.length; aci++) {
        var addressInput = el(addressChecks[aci][0]);
        if (!addressInput || !addressInput.value.trim()
            || (addressChecks[aci][0] === 'zqqStreet' && addressInput.value.trim().length < 5)) {
          showError(addressChecks[aci][1]);
          if (addressInput) addressInput.focus();
          return;
        }
      }
      if (!/^[0-9A-Za-z][0-9A-Za-z \-]{2,11}$/.test(el('zqqZip').value.trim())) {
        showError('Please check the delivery ZIP / postal code.');
        el('zqqZip').focus();
        return;
      }
    }
    if (popup.askFulfillment) {
      var fChosen = form.querySelector('input[name="fulfillment"]:checked');
      if (!fChosen) {
        showError('Please tell us how you want to get it — pickup, delivery, ship it, or not sure yet.');
        var fFirst = form.querySelector('input[name="fulfillment"]');
        if (fFirst) fFirst.focus();
        return;
      }
      if (popup.askLocation && (fChosen.value === 'delivery' || fChosen.value === 'ship')) {
        if (!el('zqqTown').value.trim()) {
          showError('Please enter the delivery town / city.');
          el('zqqTown').focus();
          return;
        }
        var zipValue = el('zqqZip').value.trim();
        if (!zipValue) {
          showError('Please enter the delivery ZIP code so we can quote '
            + (fChosen.value === 'ship' ? 'the freight.' : 'the delivery.'));
          el('zqqZip').focus();
          return;
        }
        if (!/^[0-9A-Za-z][0-9A-Za-z \-]{2,11}$/.test(zipValue)) {
          showError('Please check the delivery ZIP / postal code.');
          el('zqqZip').focus();
          return;
        }
      }
    }
    if (popup.askAddons && popup.addonsRequired && popup.addonQuestions) {
      for (var ai = 0; ai < popup.addonQuestions.length; ai++) {
        var addon = popup.addonQuestions[ai];
        var addonChosen = form.querySelector('input[name="product_addons[' + addon.key + ']"]:checked');
        if (!addonChosen) {
          showError('Please tell us whether you need ' + addon.summary_label + ' quoted (or choose Not sure).');
          var addonFirst = form.querySelector('input[name="product_addons[' + addon.key + ']"]');
          if (addonFirst) addonFirst.focus();
          return;
        }
      }
    }
    if (popup.askTransitions) {
      var tChosen = form.querySelector('input[name="transitions"]:checked');
      if (tChosen && tChosen.value === 'yes') {
        var checkedTypes = form.querySelectorAll('input[name="transition_types[]"]:checked');
        if (!checkedTypes.length) {
          showError('Please choose at least one transition / molding type (choose Other if you are not sure).');
          return;
        }
        for (var ti = 0; ti < checkedTypes.length; ti++) {
          var qtyEl = el('zqqTransitionQty_' + checkedTypes[ti].value);
          var qtyVal = qtyEl ? parseInt(qtyEl.value, 10) : NaN;
          if (isNaN(qtyVal) || qtyVal < 1 || qtyVal > 500 || String(qtyVal) !== String(qtyEl.value).trim()) {
            showError('Please enter how many of each checked transition / molding type you need (1 or more).');
            if (qtyEl) qtyEl.focus();
            return;
          }
        }
        var otherCheck = el('zqqTransitionOtherCheck');
        if (otherCheck && otherCheck.checked && !el('zqqTransitionOther').value.trim()) {
          showError('Please tell us the other transition / molding type.');
          el('zqqTransitionOther').focus();
          return;
        }
      }
    }
    var photoFile = selectedPhotoFile();
    if (photoFile && photoFile.size > popup.photoMaxMb * 1024 * 1024) {
      showError('That photo is too large (max ' + popup.photoMaxMb + ' MB). Please take or choose a smaller one.');
      return;
    }
    var button = el('zqqSubmit');
    button.disabled = true;
    button.textContent = 'Sending...';
    fetch(popup.submitUrl, {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
      headers: {'Accept': 'application/json'}
    }).then(function(response){ return response.json(); }).then(function(data){
      button.disabled = false;
      button.textContent = 'Send Quote Request';
      if (data && data.ok) {
        form.style.display = 'none';
        el('zqqSuccessText').textContent = data.message || 'Thank you — your quote request was received.';
        var link = el('zqqSuccessLink');
        if (data.view_url) { link.href = data.view_url; link.parentNode.style.display = ''; }
        else { link.parentNode.style.display = 'none'; }
        el('zqqSuccess').classList.add('zqq-show');
        el('zqqDone').focus();
      } else {
        if (data && data.token) el('zqqToken').value = data.token;
        showError((data && data.message) || 'We could not send your request. Please try again or contact us.');
      }
    }).catch(function(){
      button.disabled = false;
      button.textContent = 'Send Quote Request';
      showError('We could not send your request from here. Please use the full quote form link below, or call us.');
    });
  });
<?php } ?>
  function addQuoteButton(){
    if (document.querySelector('a.zenx-quote-btn')) return;
    var form = document.querySelector('form[name="cart_quantity"], #cartAdd, .add-to-cart, form[action*="action=add_product"]');
    var host = form || document.querySelector('#productGeneral, .centerColumn');
    if (!host) return;
    var a = document.createElement('a');
    a.href = url; a.className = 'btn zenx-quote-btn' + (extraClass ? ' ' + extraClass : '');
    a.textContent = label;
    a.setAttribute('role', 'button');
<?php if ($questionnaire) { ?>
    a.setAttribute('aria-haspopup', 'dialog');
    // Open the popup questionnaire; the href stays as the no-JS /
    // full-form fallback.
    a.addEventListener('click', function(event){
      event.preventDefault();
      openPopup();
    });
<?php } else { ?>
    // Carry the product-page estimator (Area to Cover + Waste %) into
    // the quote request so flooring quotes start with square feet.
    a.addEventListener('click', function(){
      var areaEl = document.querySelector('#zenxCalcArea, [data-zenx-calc-area]');
      var wasteEl = document.querySelector('#zenxCalcWaste, [data-zenx-calc-waste]');
      var target = url;
      var area = areaEl ? parseFloat(areaEl.value) : NaN;
      if (!isNaN(area) && area > 0) {
        target += (target.indexOf('?') === -1 ? '?' : '&') + 'area_sqft=' + encodeURIComponent(area);
        var waste = wasteEl ? parseFloat(wasteEl.value) : NaN;
        if (!isNaN(waste) && waste >= 0) target += '&waste_percent=' + encodeURIComponent(waste);
      }
      a.href = target;
    });
<?php } ?>
    var cartAdd = document.querySelector('#cartAdd');
    var help = document.querySelector('#zenxProductHelp');
    var placed = false;
    function wrapAfter(target){
      if (!target || !target.parentNode) return false;
      var wrap = document.createElement('div');
      wrap.className = 'mt-2 zenx-quote-wrap';
      wrap.appendChild(a);
      target.parentNode.insertBefore(wrap, target.nextSibling);
      return true;
    }
    function wrapBefore(target){
      if (!target || !target.parentNode) return false;
      var wrap = document.createElement('div');
      wrap.className = 'mt-2 zenx-quote-wrap';
      wrap.appendChild(a);
      target.parentNode.insertBefore(wrap, target);
      return true;
    }
    if (placement === 'custom' && customSelector) {
      var customHost = null;
      try { customHost = document.querySelector(customSelector); } catch (e) { customHost = null; }
      if (customHost) { customHost.appendChild(a); placed = true; }
    } else if (placement === 'below_price') {
      placed = wrapAfter(document.querySelector('#productPrices, .product-price, #productPrice, .price'));
    } else if (placement === 'above_cart') {
      placed = wrapBefore(cartAdd || form);
    } else if (placement === 'below_cart') {
      placed = wrapAfter(cartAdd || form);
    } else if (placement === 'questions') {
      placed = wrapAfter(help);
    }
    if (!placed) {
      // 'beside' (default) and every fallback: under the template's
      // product-help/Questions line when present, otherwise beside
      // Add to Cart. This preserves the long-standing default spot.
      if (help && help.parentNode) {
        wrapAfter(help);
      } else if (replace && form && form.parentNode) {
        form.parentNode.insertBefore(a, form.nextSibling);
      } else if (cartAdd) {
        cartAdd.appendChild(a);
      } else if (form && form.parentNode) {
        form.parentNode.insertBefore(a, form.nextSibling);
      } else {
        host.appendChild(a);
      }
    }
    if (replace) {
      // Hide only the Add to Cart row so the help line and the quote
      // button under it stay visible.
      if (cartAdd) { cartAdd.style.display = 'none'; }
      else if (form) { form.style.display = 'none'; }
    }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', addQuoteButton);
  } else { addQuoteButton(); }
})();
</script>
            <?php
            return;
        }

        if ($page === 'shopping_cart' && ZenxQuoteManager::cartButtonEnabled()
            && isset($_SESSION['cart']) && is_object($_SESSION['cart'])
            && $_SESSION['cart']->count_contents() > 0
            && ZenxQuoteManager::cartQuoteEligible($_SESSION['cart']->get_products())) {
            $url = html_entity_decode(zen_href_link('zenx_quote', 'from_cart=1'), ENT_QUOTES, 'UTF-8');
            ?>
<script>
(function(){
  var url = <?php echo json_encode($url); ?>;
  function addCartQuoteButton(){
    if (document.querySelector('a.zenx-quote-cart-btn')) return;
    var host = document.querySelector('#cartContentsDisplay, .centerColumn, #shoppingCartDefault');
    if (!host) return;
    var p = document.createElement('p');
    var a = document.createElement('a');
    a.href = url; a.className = 'btn zenx-quote-btn zenx-quote-cart-btn'; a.setAttribute('role','button');
    a.textContent = 'Send Cart for Quote';
    a.style.cssText='display:inline-flex;align-items:center;justify-content:center;min-height:52px;padding:13px 26px;border:2px solid #0369a1;border-radius:8px;background:#fff;color:#0369a1;font-size:17px;font-weight:700;text-decoration:none;box-shadow:0 2px 5px rgba(0,0,0,.18)'; p.appendChild(a);
    host.appendChild(p);
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', addCartQuoteButton);
  } else { addCartQuoteButton(); }
})();
</script>
            <?php
            return;
        }

        $accountPages = ['account', 'account_history', 'account_history_info', 'account_edit', 'address_book'];
        if (in_array($page, $accountPages, true) && !empty($_SESSION['customer_id'])) {
            $url = html_entity_decode(zen_href_link('zenx_quote'), ENT_QUOTES, 'UTF-8');
            ?>
<script>
(function(){
  var url = <?php echo json_encode($url); ?>;
  function addQuotesLink(){
    if (document.querySelector('a[href*="main_page=zenx_quote"]')) return;
    var list = document.querySelector(
      '#myAccountGen, #accountLinksWrapper ul, .accountNav, #accountLinks, .myAccountLinks'
    );
    var a = document.createElement('a');
    a.href = url; a.textContent = 'My Quotes';
    if (list) {
      var li = document.createElement('li');
      li.appendChild(a); list.appendChild(li);
    } else {
      var host = document.querySelector('#accountDefault, .centerColumn');
      if (host) {
        var p = document.createElement('p');
        a.style.cssText='display:inline-flex;align-items:center;justify-content:center;min-height:52px;padding:13px 26px;border:2px solid #0369a1;border-radius:8px;background:#fff;color:#0369a1;font-size:17px;font-weight:700;text-decoration:none;box-shadow:0 2px 5px rgba(0,0,0,.18)'; p.appendChild(a);
        host.insertBefore(p, host.firstChild);
      }
    }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', addQuotesLink);
  } else { addQuotesLink(); }
})();
</script>
            <?php
        }
    }
}
