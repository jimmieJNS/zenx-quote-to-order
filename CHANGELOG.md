# zenX Quote-to-Order & Pay Link — changelog

## v1.2.38 (2026-12-31)

Library review fixes. Checkout-paid quote orders no longer get
their product lines twice (the quote links to the order after
core has written the lines, and only fills an order that has
none). PayPal Website Payments Standard now links the quote to
the IPN-created order (an IPN auto-loader is included for Zen
Cart before 2.2.3) and the customer returning from PayPal is no
longer told to accept and pay again. The same product on two
quote lines reaches checkout with the quantities added together.
Product options (including typed text and multiple checkboxes)
are shown in admin, on the customer quote page, in the email and
in the PDF, survive into the cart and onto the order, and the
starting price includes sale/special/group pricing plus option
prices. Pound/euro and accented letters render correctly in
email and PDF; a currency symbol the PDF font cannot draw prints
as its currency code instead. New settings with defaults shown
beside the fields: quote requests per hour per visitor/email
(default 5, kept in the database), quote link lifetime in days
(default 180, 0 = never), plus Require full name, Require full
delivery address and the checkout-module map now appear on the
settings page. The full quote form has the same honeypot and
minimum-time spam checks as the popup. A photo the server cannot
re-encode is refused instead of stored with camera location
data. Manual reminder emails report failure honestly. Payment
authorization forms no longer attach by default on a fresh
install (existing shops keep their choice) and the card form has
no security-code field. Each quote line has a Service choice
(Auto / Service / Goods) so names like "Labor Law Poster" are
not treated as labor; staff-only text only hides when marked
Internal:/Staff: and saving warns when text will be hidden.
Direct-conversion orders use the customer's country (asked on
the form, or from their account) instead of always the store
country. Upgrades no longer re-add the bundled order-total or
shipping module after the owner removed one. Flooring-only
settings sit under Advanced until the flooring questionnaire,
area quoting or the vapor-barrier choice is in use. Note: a
deposit checkout order's total is the deposit due now, so sales
reports show the deposit only; the balance owed is noted on the
order. The zip now unpacks at `zc_plugins/` in the store root,
and the full history lives in CHANGELOG.md.

## v1.2.37 (2026-12-30)

Admin list pagination/archive: Working / Archived / All tabs with
counts (Working is the default — open quotes plus finished ones from
the last Archive After days, default 365; Archived is expired /
declined / converted / cancelled older than that; 0 archives finished
quotes right away). Real pagination with a Quotes Per Page setting
(default 25, staff can pick 10/25/50/100 on the list), numbered
First/Previous/Next/Last pager, Showing X-Y of Z, search, status
chips, and From/To date filters that all carry through the pager.
Archiving only changes which tab shows a quote — nothing is deleted,
and explicit status/search/date links search All so old bookmarks
still find everything. Two new settings (Settings > 9. Admin list &
archive); no table changes, no quote/email/checkout behavior changes.

## v1.2.35 (2026-12-30)

Hardcoded-audit: recently-expired follow-up days (30), expired-notice window (7), report aging days (3), pallet-rider weight (150 lb) and transition category word (molding) are now settings with defaults shown beside the fields; neutral examples in settings text; saved shop values unchanged. Installer adds five settings.

## v1.2.34 (2026-12-30)

Sent quote, reminder and payment-form emails start at their heading; the core zen_mail template renders the store identity/logo header once, so it is no longer duplicated (admin Preview still shows the header). Document logo resolution prefers the core email logo (EMAIL_LOGO_FILENAME), so email, quote PDF and forms use the same logo file as core mail.

## v1.2.33 (2026-12-30)

- **Branded customer documents.** The quote email now sends a branded
  HTML part beside the unchanged plain-text part: store
  name/address/phone on the left, the store logo on the right, an
  accent bar, an itemized table (product image, qty, item, model,
  unit price, amount) with totals/deposit/balance, the payment
  choices, and a pay-link button. The same PDF and payment-form
  attachments ride along as before. Reminder/expired emails and the
  check/credit-card form emails share the branded shell.
- The **quote PDF** and both **payment authorization forms** get the
  matching header (logo right, name/address/phone left — the store
  name and phone print once even when the store address block
  repeats them), an accent (navy by default) item-table header band,
  and zebra rows.
- Logo and colour come from store settings/constants (template
  logo, then the classic header logo) plus two optional settings —
  **Document Logo** and **Document Accent Colour** — in
  Settings > Pricing & terms. Nothing store-specific is hardcoded,
  and every document renders cleanly when a shop has no logo.
- Catalog and admin manager copies are now **identical**: the catalog
  copy gains the payment-form PDF/email (a quote sent from either
  side attaches the forms), the admin copy gains the checkout
  shipping selection.
- Quote conversion keeps the structured delivery address and falls
  back to the stock address format instead of ever writing format 0.
- Preview email (and the payment-form preview) show the branded
  HTML exactly as sent, with the plain-text part below it.
- Installer adds two settings; no database change.

## v1.2.32 (2026-12-30)

- Paid quote checkout now guarantees the order carries the quoted
  lines: if the payment path created the order without
  orders_products rows, the missing lines (with chosen options) are
  inserted when the order is linked to its quote. Normal checkout
  lines are left exactly as core wrote them.
- Quote conversion and paid checkout copy catalog product weight
  onto order lines and set the order weight.
- Pickup at a named place (e.g. a vendor branch) now reads
  "Pickup at {place}" at checkout and on the order, instead of a
  generic "Pickup at store".

## v1.2.31 (2026-12-30)

- New setting **Checkout Module For Each Payment Choice** replaces the
  built-in list. Upgrades keep the previous modules.

## v1.2.30 (2026-12-30)

- An accepted quote price applies only to the cart that Accept loaded,
  and only while the quote is still accepted, unpaid, unexpired and
  unchanged. Otherwise the price is removed and the customer is told why.
- Security: text typed by guests is escaped everywhere it shows in admin.
- The quote adjustment runs before the Total line.
- Uploaded photos display on Apache servers.
- Coupons and gift certificates are not used up on a quote checkout.
- Orders converted without checkout keep the delivery address, chosen
  options and your default order status.
- Customer messages are shown as typed. Only lines marked "Internal:"
  or "Staff:" (or saying do not send) are withheld, plus cost and margin
  remarks in line notes. Admin marks a hidden note.
- Products such as installation adhesive count toward weight and boxes.
- Admin warns when a quote email was not sent.

## v1.2.29 (2026-12-30)

- **Itemized quote email + PDF attachment.** Save & send, Revise &
  resend and Preview email share one builder. The email lists every
  line (item, model, quantity, unit price, amount) with subtotal,
  discount, shipping/drop fee under its own label, tax with its
  basis, total, deposit and balance, then the payment choices and
  pay link. The clean multi-page itemized quote PDF is attached
  like an order invoice, in addition to the Check / Credit Card
  Authorization forms when those are enabled. Preview lists every
  attachment before sending. New **Itemized Quote Email** and
  **Attach Itemized Quote PDF** settings, both default on.
- **Customer copy cleanup.** Stored HTML entities (e.g. `&quot;`)
  print as the character meant; staff working notes typed in a line
  note are withheld from the email, PDF and customer page (the
  field is relabeled **Customer note** — staff-only notes belong in
  Internal notes); square-foot lines no longer read as cartons;
  installation square feet no longer double-count in quantity
  totals.
- **Shipping / fee label** on each quote (blank = automatic from
  the fulfillment type), so a drop fee or cabinet shipping charge
  is named correctly instead of plain Shipping.

Installer adds two settings and the `shipping_label` column.
Existing quotes and totals are unchanged.

## v1.2.28 (2026-12-29)

- Odd input (lists where one value is expected) on the quote page no longer raises PHP warnings.
- The full quote form now allows 5 requests per visitor per hour, the same as the popup.
- The plugin's PHP files answer a direct web request with "Illegal Access".
- Removed calls that PHP 8.5 reports as deprecated.
- Version list now includes Zen Cart 2.0.2, 2.1.1 and 2.2.0.

No database change.

## v1.2.27 (2026-12-29)

**Preview email** button beside **Save & send quote**: saves your edits,
then shows the exact email the customer will get — recipient, subject,
body and attachment names. **Confirm** sends it, **Cancel** sends
nothing. Preview and send share one builder, so what you preview is
what goes out.

**Discount % off subtotal** box above Discount ($ amount): type a
percent and the dollar discount fills in live (percent of the lines
subtotal; shipping and tax are not discounted); type dollars directly
and the percent clears. The server re-converts on save. This is
separate from **Deposit %**, which is the share due now.

Two new optional settings, both **off by default**: **Require Full
Name** (first and last name; initials alone are rejected) and
**Require Delivery Address** (street, city, state and ZIP on the
quote form and the product-page popup, pickup included). Login stays
optional either way — signing in only pre-fills name, email, phone,
company and the default address. Staff-created admin quotes are
exempt. Installer adds two settings; no database change.

## v1.2.26 (2026-12-23)

Delivery choice can be taken off, and no installation line outside
the service area. New **Settings > Fulfillment labels > Offer the
delivery-to-job-site choice** (default Yes, as before). Turn it off
if you always ship freight: the choice leaves the popup and the
full quote form (saved forms included, no form edit needed —
turning it back on restores it exactly as saved), a delivery answer
posted anyway (old cached popup, full form) is stored as **Ship it
(freight)** instead of local delivery, and older quotes read as
freight instead of delivery. Staff-side admin fulfillment types
(Local delivery / Installation job site) are unaffected. Outside
the installation service area the stored quote no longer carries an
installation line at all (the answer still becomes materials only
so payment terms follow, and a delivery choice is stored as
freight); older outside-area quotes hide the installation line and
read as freight too, without rewriting stored answers. Installer
adds one setting; no database change.
