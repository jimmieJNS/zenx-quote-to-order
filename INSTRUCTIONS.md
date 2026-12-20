# zenX Quote-to-Order & Pay Link — Instructions

## Install

1. Copy the `ZenxQuote` folder into your store's `zc_plugins/` folder.
2. Admin → Modules → Plugin Manager → install
   **zenX Quote-to-Order & Pay Link**.
3. Review Configuration → zenX Quote-to-Order: where the Request a
   Quote button shows (product pages/cart, beside or replacing Add to
   Cart, all products or Call for Price only, optional category list),
   guest requests on/off, default validity days, default deposit %,
   reminder timing, and quote terms.

## How a quote flows

1. A customer clicks **Request a Quote** on a product, **Send Cart for
   Quote** on the cart page, or opens `index.php?main_page=zenx_quote`
   and describes what they need. Logged-in customers get their
   name/email/phone/company pre-filled from their account. Item rows
   search products by name or model as they type (including rows
   added with **Add another item**); picking a flooring product
   switches that row to square-feet entry. You get an email; the
   request lands in
   Customers → zenX Quotes as **New Request**.
2. Open it, price the lines (edit quantities and unit prices, add
   catalog lines by ticking "link by model", or free-text lines), set
   shipping/freight, tax, discount, deposit % and the valid-until
   date, add a customer message if you like, then **Save & send quote**.
   The customer gets an email with the quote and a secure link.
3. The customer opens the link (no login needed), and can print or
   download a PDF, ask a question, decline, or **Accept & Pay**.
   Accepting loads the items at the quoted prices and goes through
   normal checkout for the deposit or full amount due. Quotes with
   free-text lines become an order directly at the quoted prices, with
   the deposit/balance noted on the order.
4. To change a sent quote, edit it and use **Revise (save version) &
   resend** — the previous version is kept in the Versions list.
   **Duplicate** starts a new draft from an existing quote.
   **Convert to order** creates the order directly for phone or
   in-person acceptance.
5. Sent quotes expire on their valid-until date. Use **Send expiry
   reminders now** on the quote list to email customers whose quotes
   expire within the configured reminder window.

## Notes

- The pay link is token-secured and scoped to one quote. Anyone with
  the link can view and accept that quote, so treat it like an invoice
  link.
- The checkout adjustment only applies while an accepted quote is in
  the customer's session; normal checkouts are untouched.
- Internal notes are never shown to the customer. The customer message
  and quote terms are shown on the quote page, PDF and email.
- Uninstalling keeps quote tables/history; see README for purge SQL.

## Area (square-foot) quoting

Set **Area Category IDs** in Settings to your flooring category (or
categories). Flooring sold by the carton is then quoted by square
feet: the customer enters the area to cover and waste %, sees the
coverage per carton and estimated cartons, and the quote line is
stored as whole cartons with the requested square feet, coverage and
waste kept for reference. If the customer used the product-page
Area to Cover estimator, those values carry into the request
automatically. **Area Waste %** sets the default waste;
**Area Catalog Price Basis** says whether your catalog price is per
square foot or already per carton. In admin you can edit area,
coverage, waste, cartons and per-carton price on each line.


Accepted-quote checkout shipping is fixed by the quote: pickup shows **Store Pickup $0.00**; delivery shows **Delivery** at the exact shipping amount priced on the quote. No carrier or contact-only shipping method is offered for an accepted quote.
