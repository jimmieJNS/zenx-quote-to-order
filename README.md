# zenX Quote-to-Order & Pay Link

Request-a-quote workflow for Zen Cart 2.2.2, for sales that don't fit
"add to cart and pay": custom work, trade quantities, freight priced by
hand, a price you have to check first, a phone/email quote.

## What it does

- **Request a Quote** button on product pages (all products, Call for
  Price only, or chosen categories; beside Add to Cart or replacing it)
  and **Send Cart for Quote** on the cart page. Guests or account
  holders, with name/email/phone/company (pre-filled from the
  account when logged in), needed-by date, delivery-or-pickup
  choice, item lines and notes. Item rows have product-search
  autocomplete by name or model — including rows added with
  **Add another item** — and selecting a flooring product switches
  that row to square-feet entry. Free-text lines still work.
- **Admin quote inbox** (Customers → zenX Quotes): build and edit lines
  (catalog products linked by model, or free-text lines), set prices,
  shipping/freight, tax, discount, deposit percent and expiry date,
  customer-facing message vs internal notes. Duplicate quotes, and
  revise with version history kept.
- **Send by email** with a secure token link (no login needed) plus a
  printable quote and PDF download. The customer views the exact
  quote, **accepts, declines, or asks a question**.
- **Acceptance converts at the quoted prices**: catalog quotes load the
  cart at the quoted unit prices and go through your normal
  checkout/payment for the deposit or full amount due (a session-guarded
  order-total adjustment makes the charged amount exactly the quote's
  amount due, absorbing catalog/shipping/tax drift). Quotes with
  free-text lines convert directly to a real order at the quoted
  prices with the deposit/balance recorded on the order.
- Expiry dates with reminder emails, status pipeline
  (New → Draft → Sent → Viewed → Accepted → Converted / Declined /
  Expired), full history, and reports (quotes sent, win rate, value,
  most-quoted items).

Works with your existing payment modules untouched; never stores card
data. Token links are single-quote scoped.

## Install

Zen Cart v2.2.2 encapsulated plugin: copy `ZenxQuote` into
`zc_plugins/`, then Admin → Modules → Plugin Manager → install
**zenX Quote-to-Order & Pay Link**. Settings live at
Configuration → zenX Quote-to-Order (and Customers → zenX Quotes →
Settings). The installer enables the quote order-total adjustment
module; it is inert unless an accepted quote is in the session.

## Uninstall

Uninstalling deregisters the admin page, removes settings and the
order-total module. Quote tables and history are retained so records
are never destroyed. To purge them manually:

```sql
DROP TABLE IF EXISTS zenx_quote_quotes, zenx_quote_items,
  zenx_quote_history, zenx_quote_versions;
```

(adjust for your table prefix).

## License

GPL v2 or later; see LICENSE.

## Area (square-foot) quoting

Products under the configured **Area Category IDs** (e.g. Flooring)
that are sold by the carton — coverage from order units or a
"Coverage: X Sq Ft" description — are quoted by **square feet to
cover**, not qty 1. The request form asks for square feet plus waste
% (default from settings), shows coverage per carton and an estimated
carton count, and the server converts to whole cartons
(area × (1 + waste) ÷ coverage, rounded up). The quote line keeps the
requested square feet, coverage, waste and cartons, priced per carton
(catalog per-sq-ft price × coverage, or per-carton if that setting is
chosen). The product-page Request a Quote button carries the
estimator's Area to Cover and Waste % into the request. Carpet/sheet
area-priced lines keep qty as square feet. Plain eaches in the same
category tree (moldings etc.) stay normal qty lines.


Accepted-quote checkout shipping is fixed by the quote: pickup shows **Store Pickup $0.00**; delivery shows **Delivery** at the exact shipping amount priced on the quote. No carrier or contact-only shipping method is offered for an accepted quote.
