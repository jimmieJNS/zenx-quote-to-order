# zenX Quote-to-Order & Pay Link — Instructions


**Fresh-install defaults are trade-neutral:** the button shows on all
products and opens the generic full quote form. The popup and the
trade-specific questions and area quoting are opt-in. Turn the popup
on in Settings, then build its questions in the Form builder (a fresh
install starts from the neutral Generic quote preset; the Flooring
preset has the trade questions). Set button/questionnaire category
trees and relabel the button and popup title/intro in Settings.
Upgrading never overwrites a shop's saved settings or form.

**Button placement** (Settings → Product button placement): Questions
line if present else beside Add to Cart (default), under the Questions
line, above/below Add to Cart, below price, replace Add to Cart, or
custom — put `<div id="zenxQuoteButtonPlaceholder"></div>` (or your own
selector in Button Custom Selector) anywhere in your product template
and the button renders inside it. Button label and an optional extra
CSS class are configurable; the button always carries `zenx-quote-btn`.

## Quote inbox, detail & customer page (v1.2.1)

The admin quote list is now an inbox built around the questionnaire:
status filter chips with counts (All, New Request, Draft, Sent
(priced), Viewed, Accepted, Converted, Declined, Expired, Cancelled),
search across quote number, customer, email, phone, product/model and
town/ZIP, sorting (newest first by default) and pagination. Each row
shows where the request came from (Popup questionnaire / Quote form /
Cart / Created in admin), a photo badge when a room photo is attached,
the first item plus job summary (square feet, estimated boxes,
installation vs materials only), a fulfillment badge
(Pickup / Delivery / Ship / Not sure) with town/ZIP, and the status.

Opening a quote shows clean sections: **Customer** (call / email /
account links plus the editable fields), **Job answers** (every stored
answer with its label — room size, square feet/waste/boxes, current
floor, installation, stairs, transitions per type with quantities and
total, fulfillment and town/ZIP), **Photo**, **Items & pricing** (the
same pricing, send and revise controls), and **Timeline & actions**
(status, duplicate, convert, versions, history). A **Print quote**
button prints a clean black-and-white copy. Answers are rendered
generically from what is stored on the quote, so extra questions saved
with their labels show up automatically.

The customer quote page mirrors this: status, fulfillment and validity
up top, a **What you told us** section with their answers, notes and
photo, the items, and — once priced — a totals box with deposit and
balance. Prices stay hidden while a request is still being priced,
including in My Quotes. Accept, decline, ask-a-question, print and PDF
work exactly as before.
## Fulfillment types & live parcel/freight rating (v1.2.3, panel simplified v1.2.4, pickup-region origins v1.2.5)

Every quote now has a real **fulfillment type** staff set in admin —
**Pickup at store**, **Local delivery**, **Ship parcel**, **Ship
freight**, **Vendor pickup** or **Installation job site** (labels, and
which types are offered, are configurable in Settings). The customer's
popup answer preselects it: pickup → Pickup at store, delivery → Local
delivery, ship → Ship freight (switch to Ship parcel when it goes by
carrier instead), not sure → staff decide.

Pick **Ship parcel** or **Ship freight** and a **Get rates** panel opens
right on the quote — no hunting for a separate freight tool. It builds
the shipment from the quote lines as they are on the page (linked
product weight, dimensions, cartons, pallets and coverage; free-text
lines ask for a typed total weight), preselects the ships-from from
the zenX Elite Shipper method covering the items (every Elite source
is pickable, and the town/state/ZIP stay editable), takes the
destination town/ZIP from the questionnaire, and offers
residential/commercial, parcel carrier checkboxes (UPS/FedEx/USPS),
freight delivery location (residence, commercial with/without dock,
construction site, terminal pickup), liftgate/inside-delivery and
freight class. Total weight, package or pallet count and package/pallet
size are all editable before rating.

Rating itself is **zenX Elite Shipper's own engine** — parcel and
freight alike, through whichever Rate Source Elite is set to
(ShipStation or direct carrier/freight accounts). Rates list
carrier, service, transit and amount; **Use this rate** fills the
quote's shipping amount and carrier/service note, and the amount
stays editable by hand either way. The panel is labeled **quote only —
nothing booked**: no label is bought and no freight is tendered.
Stores without Elite Shipper see a clear "rating unavailable" message
in the panel and price shipping manually exactly as before.

Pickup hides the panel; vendor pickup shows a location field
(suggested from the items' vendor-pickup method, with a configurable
suggestion list) that prints on the customer quote and email; local
delivery and job site take a fee/amount plus an optional
customer-facing note. The customer quote page, sent email and PDF
show the fulfillment type (with carrier/service, vendor location or
note) and the labeled shipping/delivery amount, and accepting or
converting a quote carries the type through to the order.

## Install

1. Copy the `ZenxQuote` folder into your store's `zc_plugins/` folder.
2. Admin → Modules → Plugin Manager → install
   **zenX Quote-to-Order & Pay Link**.
3. Review Configuration → zenX Quote-to-Order: where the Request a
   Quote button shows (product pages/cart, under the product-help line when the template provides one, otherwise beside or replacing Add to
   Cart, all products or Call for Price only, optional category list),
   guest requests on/off, default validity days, default deposit %,
   reminder mode/schedule and quote terms (see step 5 under
   How a quote flows).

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
5. Sent quotes expire on their valid-until date and are then marked
   **Expired**. Reminders work three ways — pick in Customers →
   zenX Quotes → Settings (or Configuration → zenX Quote-to-Order):
   - **Auto** (default): the customer is emailed a friendly reminder
     on your schedule (**Expiry Reminder Schedule**, default `3,1` =
     3 days before and the day before expiry) and once more after
     expiry (**Expired Notice**, default on), then no more. Each
     reminder sends once per quote; resending/revising re-arms the
     schedule. You also get one **daily follow-up digest** email
     (**Daily Follow-up Digest**, default on; address blank = admin /
     store-owner email) listing quotes needing follow-up, expiring
     soon and recently expired — only on days the list is not empty.
   - **Manual**: nothing sends itself and no digest email; work the
     **Needs follow-up** list (chip on the quote list) and tap
     **Send reminder now** on a quote when you want one sent.
   - **Off**: no automatic reminders or digest.
   **Send reminder now** (quote list and quote detail) always works
   in every mode — it asks you to confirm, then emails and logs it.
   Each quote can also override the shop mode on its detail page
   (**Reminders for this quote**: Use shop setting / Auto / Manual
   only / Off). A sent/viewed quote joins **Needs follow-up** after
   **Follow-up After** days (default 3) with no answer, or sooner
   when it is about to expire; recently expired quotes stay listed
   30 days. Settings → **Preview reminders** shows exactly what
   would send right now without sending; **Run reminders now**
   runs the check immediately.
   The daily check runs by itself the first time the admin quotes
   page is opened each day. For a set time instead (e.g. 8am,
   whether or not admin is opened), copy
   `cron/zenx_quote_reminders.php` from the plugin folder into your
   store root and add a daily cron job:
   `0 8 * * * /usr/bin/php /path/to/store/zenx_quote_reminders.php`
   (use your host's PHP CLI path). Test with
   `php zenx_quote_reminders.php --preview` first.

## Popup questionnaire

On product pages where the questionnaire is enabled, **Request a
Quote** opens an accessible, mobile-friendly popup instead of going
straight to the full form (the full form stays one click away in the
popup, and is still what the cart button and non-questionnaire
products use). The customer enters room length × width **or** total
square feet, sees a live estimate (square feet + configurable waste %
— **Area Waste %**, default 5 — and estimated boxes from the
product's coverage; estimate only, no price is shown or promised),
then answers: current floor, installation vs materials only, stairs
(+ step count), transitions/moldings needed (Yes reveals the types — check each type needed and enter how many of that type, with a live total — plus lengths/notes), **how do you want to get it?** (pickup at store / delivery to job site / ship it (freight) / not sure yet — asked for installation and materials-only alike, nothing preselected; delivery/ship reveal the delivery town + ZIP, both required, pickup asks only an optional town with no ZIP, not sure makes town/ZIP optional), name/phone/
email (pre-filled from the account when logged in), an optional room
photo, and notes. For the photo the customer can tap **Take a photo**
to snap one with their phone camera, or **Upload a picture** to choose
an existing image (the primary choice on desktop); a preview thumbnail
shows the one photo that will be sent, with remove/replace, and
choosing one option clears the other. Questions are built in the form builder (below); the popup title/intro and button label are configurable in Settings.

Submitting creates a normal quote request (status **New Request**)
with the product line converted to whole cartons where coverage is
known, all answers stored on the quote, and the room photo saved
under `images/zenx_quote_photos/` (images only, size-limited,
re-encoded, random filename, script execution denied in that folder).
The store notification email includes the items, every answer and a
photo link; the customer gets a received email with their answers
(no prices). In admin the quote detail shows a **Popup questionnaire
answers** card with the photo, and popup requests carry a **Popup**
badge in the quote list. Pricing, sending, acceptance and conversion
work exactly as before; until a quote is priced/sent, the customer
view hides unit prices and totals.

Spam protection needs no captcha: a honeypot field, a session form
token with a minimum fill time, and a per-session rate limit.

**Where the button/popup show** is configurable by category tree:
**Button Category IDs** (blank = all; a top category covers all
descendants), minus **Button Excluded Category IDs** and **Button
Excluded Category Names** (e.g. `Moldings,Accessories` hides every
Moldings/Accessories subcategory in the tree). **Questionnaire
Category IDs** can narrow the popup to fewer trees than the button —
e.g. button + full form on Cabinets, popup only on Flooring.
Matching uses each product's master category path.


## Form builder — build your own popup questions (v1.2.0)

The popup questionnaire is yours to build: **Customers → zenX Quotes →
Form builder**. A flooring store can keep the flooring questions; a
salon can ask for a service, a date and a stylist instead. Upgrading
stores keep asking exactly what they asked before until someone edits
the form; a fresh install starts from the neutral **Generic quote**
preset.

Step by step:

1. Open **Customers → zenX Quotes → Form builder**. The table lists
   every question in popup order.
2. **Add a question** (or **Edit** one): type the label customers see,
   pick a type, and fill in what applies:
   - Types: short text, long text, number, dropdown, radio choices,
     checkboxes, yes/no, date, photo (camera snap or upload), plus
     built-ins with special behavior — room size + boxes estimate,
     stairs + step count, transitions/moldings with a quantity per
     type, how do you want to get it (pickup/delivery/ship/not sure,
     with the town/ZIP rules), town/ZIP, and contact details
     (name/phone/email — always shown, cannot be deleted, can be
     moved).
   - Options (dropdown/radio/checkboxes/transitions/fulfillment):
     one per line, either just the label or `value | Label` to
     control the stored value.
   - Help text and placeholder are optional. **Required** makes the
     customer answer before sending. **Enabled** shows/hides the
     question without deleting it.
   - Checkboxes can ask **how many?** for each checked choice.
   - **Only show when…** makes a follow-up question appear only when
     an earlier question is answered with a chosen value (use the
     option value, or `yes`/`no`). Hidden questions are not required
     and their answers are not stored.
3. Reorder with **↑ Up / ↓ Down**, hide with **Disable**, remove with
   **Delete**. Save, then open a product page and click the quote
   button to test the popup exactly as a customer sees it.
4. **Presets** replace the whole form after you tick the confirmation
   box: **Flooring questionnaire** (room size/boxes, current floor,
   installation, fulfillment, stairs, transitions, town/ZIP, contact,
   room photo, notes), **Generic quote** (what/quantity/date/
   location/contact/photo/notes), or **Blank** (contact + notes).
5. **Export / import**: copy the JSON (or download the file) to back
   the form up or copy it to another store; paste or upload it under
   Import to restore. Import is validated and replaces the current
   questions after confirmation.

Answers are stored on each quote with the question labels as they
were when the customer answered, and show in the admin quote, the
store notification email, the customer's received email and the
customer's quote page. Editing the form later never changes old
quotes.

Limits: at most 60 questions; one each of photo, room size, stairs,
transitions, fulfillment, town/ZIP and contact; quantities 1–500;
photos are images only (JPG/PNG/WebP/GIF), size-limited by the Room
Photo Max Size setting, re-encoded and stored with script execution
denied. The button label, placement (beside/replace Add to Cart),
scope and category trees stay in Settings / Configuration →
zenX Quote-to-Order; the old Ask: toggles there only seed the form
for stores that have not saved one yet and the Flooring preset.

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


## Payment terms (v1.2.2)

Due-now follows the customer's installation answer: **materials only**
(pickup, delivery or ship — no installation) is **Due now (paid in
full)** when *Materials Only Paid in Full* is on; **installation
included** is **Deposit due now** at the *Installation Deposit %*
(default 50) with **Balance on completion**; **not sure / no answer**
uses the per-quote Deposit % staff select on the quote. Tick
**Override automatic terms** on a quote to force any percent.
Accepted/converted quotes keep the terms they were accepted on, and
sent version snapshots are never rewritten.

## Customer quote page display (v1.2.6)

Product names containing HTML entities (for example `19.7&quot;`) display as `19.7"` on the customer quote page and in admin — values are decoded then escaped exactly once. On phone widths the customer Items table stacks into per-item cards with labeled Qty, Unit price and Amount rows instead of a wide table.

## Payment method + service fee (v1.2.7)

The customer quote page asks **How will you be paying?** before
acceptance — Credit card, PayPal, Cash, Check, Zelle, Debit card and
House Credit by default (configurable key|Label list). Both totals are
shown up front: the no-service-fee total, and the total including the
*Payment Service Fee %* (seeded from checkout's payment-module fee on
upgrade, e.g. 3.25) for the choices listed in *Payment Choices With
Service Fee* (default credit card + PayPal). The fee basis matches
checkout: subtotal + shipping − discount, tax excluded. On an
installation-deposit quote only the deposit share of the fee is due
now; the balance share applies if the balance is paid by a fee method.
The customer must pick a payment choice before accepting when a fee is
set (staff can preset it on the quote in admin); the choice is stored,
shown in the quote email/PDF (fee line when a fee method is chosen,
disclosure note otherwise), preselects the matching checkout payment
method, and checkout charges the fee exactly once — switching payment
method at checkout switches the fee with it.

## Expiry reminders + follow-up (v1.2.8)

See step 5 under "How a quote flows" for Auto / Manual / Off modes,
the per-quote override, the Needs follow-up list, Send reminder
now, the daily digest, Settings Preview / Run reminders now, and
the optional 8am cron setup.

## Settings page in sections (v1.2.9)

Customers → zenX Quotes → **Settings** is no longer one long wall of
fields. The same settings, with the same names and values, are
grouped into collapsible sections you work through top to bottom:
**1. Button**, **2. Popup questions** (with a link to the Form
builder, which is where the questions themselves are built),
**3. Fulfillment labels**, **4. Pricing & terms**, **5. Reminders**
(mode, schedule, expired notice, follow-up, digest — with the
preview/run panel below the Save bar), **6. Email & expiry**, and
**7. Area quoting & admin shipping**. Rarely touched fields (custom
selector, extra CSS class, category IDs, question-label wording,
fulfillment types, vendor pickup locations) sit in a collapsed
**Advanced** block inside their section. A **Search settings** box
filters across every section and opens the sections that match;
Expand all / Collapse all open or close everything. Each field
shows its fresh-install default under it, labels sit left with
fields right (stacked on phones), the **Save settings** bar sticks
to the bottom of the screen, and leaving the page with unsaved
changes warns you first. No setting was added, removed, renamed or
changed in value — this is layout only.

## v1.2.10 (2026-12-21)

Dark-mode button fix: Settings Expand all / Collapse all, Save settings and the reminder preview buttons now have explicit light/dark colors. CSS only.

## v1.2.11 (2026-12-21) — admin item autocomplete

No more typing a whole item by hand in admin. On a quote's
**Items & pricing** rows — existing lines, the blank add rows, rows
added with the new **+ Add another item** button — and on the
**New quote** screen, start typing in either **Item** or **Model**
(2+ characters) and a catalog list drops down: thumbnail, product
name, model, manufacturer, price (per carton with coverage and
per-sq-ft price, per sq ft, or each; Call for price is marked) and
stock. Arrow keys + Enter, Esc, or a mouse/tap pick fills the row —
product link, name, model, unit price, coverage and unit basis — so
the line prices and rates for parcel/freight as that product, and
the cursor lands in Qty. Typing alone never changes a price.
Editing the name or model after picking unlinks the row and marks
it **Custom item**; typing a free-text item with your own price
still saves exactly as before. The search runs only for a logged-in
admin (session + security token); the public quote form search
still returns no prices. No setting added, removed or changed.

## v1.2.12 (2026-12-21) — auto tax + Tax Exempt button

Quote tax can now calculate itself. Settings → **4. Pricing &
terms** gains **Quote tax mode** (Manual / Auto), **Quote tax
rate %** and **Tax on shipping**. Fresh installs and upgrades
start **Manual, 0%** — nothing changes until the shop sets its
rate (e.g. 7) and switches to Auto. In Auto mode the **Tax** box
on a new/draft quote (detail and New quote screens) prefills and
recalculates live as items, discount or shipping change:
taxable base = taxable lines subtotal minus discount, plus
shipping only if Tax on shipping is on (match checkout — leave
it off when checkout shipping has no tax class). Each line has a
**Taxable?** tick; untick labor/installation lines to exclude
them (a new line named like labor/installation starts unticked,
"installation kit" stays taxable). Typing in the Tax box sets a
**manual override** that sticks through item edits, with a
**Recalculate** button to return to auto. The big **Tax exempt**
button beside the Tax box zeroes tax, shows **Tax exempt ✓**
(active button + banner, and "Tax: $0.00 (exempt)" on the
customer quote page, email and PDF/print), and stays zero
through edits and saves until clicked again, which restores the
auto calculation. The server re-resolves the same rules on save,
so the stored tax never depends on the browser alone.
Sent/accepted/converted quotes are never auto-recalculated —
their tax stays as sent until **Revise & resend** (typing a tax
or clicking Tax exempt still changes it on purpose). Convert to
order carries the quote tax exactly, including exempt $0.
Deposit terms and the payment service-fee basis (subtotal +
shipping − discount, tax excluded) are unchanged. Installer adds
`tax_exempt` / `tax_override` quote columns, a per-line `taxable`
flag (existing labor-named lines start unticked, stored totals
untouched) and the three settings.


## v1.2.13 (2026-12-21) — Send Cart for Quote eligibility

The **Send Cart for Quote** button on the cart page now follows the
same eligibility as the product-page button: it shows only when at
least one cart line is inside the configured button category trees
(and outside the excluded trees/names, and Call for Price when that
scope is set). A cart holding only tools/supplies no longer offers a
quote; a mixed cart still does, and all its lines carry into the
quote. Shops with blank button categories keep the button on every
non-empty cart. No setting changed.
