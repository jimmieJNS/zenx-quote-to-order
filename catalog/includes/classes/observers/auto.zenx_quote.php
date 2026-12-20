<?php
/**
 * zenX Quote-to-Order observer: Request a Quote button on product
 * pages, Send Cart for Quote on the cart page, My Quotes link in
 * My Account, and linking a checkout order back to its quote.
 * No core edits.
 */
class zcObserverZenxQuote extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_FOOTER_END', 'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE', 'NOTIFY_SHIPPING_MODULE_GET_ALL_QUOTES', 'NOTIFY_SHIPPING_MODULE_CALCULATE_CHEAPEST']);
    }
    public function update(&$class, $eventID, $paramsArray = [], &$param2 = null)
    {
        if ($eventID === 'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE') {
            if (!class_exists('ZenxQuoteManager')) require_once __DIR__ . '/../ZenxQuoteManager.php';
            ZenxQuoteManager::linkCheckoutOrder((int)$paramsArray);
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
            $replace = ZenxQuoteManager::cfg('BUTTON_PLACEMENT', 'beside') === 'replace';
            ?>
<style>
a.zenx-quote-btn{display:inline-flex!important;align-items:center;justify-content:center;min-height:52px;padding:13px 26px!important;border:2px solid #0369a1!important;border-radius:8px!important;background:#fff!important;color:#0369a1!important;font-size:17px!important;font-weight:700!important;line-height:1.2!important;text-decoration:none!important;cursor:pointer;box-shadow:0 2px 5px rgba(0,0,0,.18);margin:8px 8px 8px 0;vertical-align:middle}
a.zenx-quote-btn:hover,a.zenx-quote-btn:focus{background:#0369a1!important;color:#fff!important;text-decoration:none!important;outline:3px solid rgba(14,165,233,.4);outline-offset:2px}
</style>
<script>
(function(){
  var url = <?php echo json_encode($url); ?>;
  var replace = <?php echo $replace ? 'true' : 'false'; ?>;
  function addQuoteButton(){
    if (document.querySelector('a.zenx-quote-btn')) return;
    var form = document.querySelector('form[name="cart_quantity"], #cartAdd, .add-to-cart, form[action*="action=add_product"]');
    var host = form || document.querySelector('#productGeneral, .centerColumn');
    if (!host) return;
    var a = document.createElement('a');
    a.href = url; a.className = 'btn zenx-quote-btn';
    a.textContent = 'Request a Quote';
    a.setAttribute('role', 'button');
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
    var cartAdd = document.querySelector('#cartAdd');
    if (cartAdd) {
      cartAdd.appendChild(a);
    } else if (form && form.parentNode) {
      form.parentNode.insertBefore(a, form.nextSibling);
    } else {
      host.appendChild(a);
    }
    if (replace && form) {
      form.style.display = 'none';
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
            && $_SESSION['cart']->count_contents() > 0) {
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
