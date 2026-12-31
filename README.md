# zenX Quote-to-Order & Pay Link

Request-a-quote workflow for Zen Cart 2.0.0-2.2.3, for sales that don't fit
"add to cart and pay": custom work, trade quantities, freight priced by
hand, a price you have to check first, a phone/email quote.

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

## What it does

- **Request a Quote** button on product pages (all products, Call for
  Price only, or chosen categories; under the product-help line when the template provides one, otherwise beside Add to Cart, or replacing it)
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
- **Expiry reminders + follow-up list**: shop Reminder Mode
  **Auto** (default) / **Manual** / **Off**, with a per-quote
  override (Use shop setting / Auto / Manual only / Off). Auto
  emails a friendly reminder on a configurable schedule (default
  3 days and 1 day before expiry) plus one expired notice after
  expiry — each once per quote, logged, resend/revise re-arms.
  The **Needs follow-up** list shows aging sent/viewed quotes
  (days since sent, expires in/expired, last reminder) with a
  **Send reminder now** button that always works in every mode.
  Auto mode also sends one **daily follow-up digest** email
  (default on; Manual shows the list only, Off sends nothing).
  The daily check runs on the admin quotes page or from the
  included cron script. Status pipeline
  (New → Draft → Sent → Viewed → Accepted → Converted / Declined /
  Expired), full history, and reports (quotes sent, win rate, value,
  most-quoted items).

Works with your existing payment modules untouched; never stores card
data. Token links are single-quote scoped.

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
(+ step count), transitions/moldings needed (Yes reveals the types — check each type needed and enter how many of that type, with a live total — plus lengths/notes), product add-ons that match the product category (each asked Yes / No / Not sure — e.g. tile asks thinset and grout, carpet asks pad, hardwood asks glue, vinyl plank asks Visqueen — plus optional details), **how do you want to get it?** (pickup at store / delivery to job site / ship it (freight) / not sure yet — asked for installation and materials-only alike, nothing preselected; delivery/ship reveal the delivery town + ZIP, both required, pickup asks only an optional town with no ZIP, not sure makes town/ZIP optional), name/phone/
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
     type, product add-ons by category, how do you want to get it (pickup/delivery/ship/not sure,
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
   installation, fulfillment, stairs, transitions, product add-ons
   (when Ask: product add-ons is on), town/ZIP, contact,
   room photo, notes), **Generic quote** (what/quantity/date/
   location/contact/photo/notes), or **Blank** (contact + notes).
5. **Export / import**: copy the JSON (or download the file) to back
   the form up or copy it to another store; paste or upload it under
   Import to restore. Import is validated and replaces the current
   questions after confirmation.

**Product add-ons:** add the **Built-in: product add-ons by
category** question to the form, then set **Settings > Popup
questions > Product add-on questions**, one rule per line:
`category IDs | question | summary label | excluded names`.
Category IDs are trees matched on the product's master-category
path; excluded names prune a branch. Examples:
`17 | Do you need thinset quoted? | Thinset`,
`17 | Do you need grout quoted? | Grout`,
`12 | Do you need carpet pad quoted? | Carpet pad`,
`16 | Do you need hardwood glue quoted? | Hardwood glue`, and
`13 | Do you need Visqueen (6-mil vapor barrier) quoted? | Visqueen | Glue Down`.
Each matching add-on is asked **Yes, quote it / No / Not sure**
(required when the form question is required) with an optional
details box (grout color, pad thickness, glue type...). Answers
show in admin, emails and the customer quote page for staff to
price; nothing is added or priced automatically. Products with no
matching rule hide the question entirely, and blank rules (the
fresh-install default) ask nothing.

Answers are stored on each quote with the question labels as they
were when the customer answered, and show in the admin quote, the
store notification email, the customer's received email and the
customer's quote page. Editing the form later never changes old
quotes.

Limits: at most 60 questions; one each of photo, room size, stairs,
transitions, product add-ons, fulfillment, town/ZIP and contact;
quantities 1–500;
photos are images only (JPG/PNG/WebP/GIF), size-limited by the Room
Photo Max Size setting, re-encoded and stored with script execution
denied. The button label, placement (Questions line, beside/above/below Add to Cart, below price, replace, or custom placeholder),
scope and category trees stay in Settings / Configuration →
zenX Quote-to-Order; the old Ask: toggles there only seed the form
for stores that have not saved one yet and the Flooring preset.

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

## Install

Zen Cart encapsulated plugin: unzip the package in your store
root (it unpacks into `zc_plugins/ZenxQuote/`), or copy the
`ZenxQuote` folder into `zc_plugins/` yourself, then
Admin → Modules → Plugin Manager → install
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
  zenx_quote_history, zenx_quote_versions, zenx_quote_form,
  zenx_quote_reminders, zenx_quote_requests;
```

(adjust for your table prefix).

Uninstall also keeps these; delete them by hand to remove everything:

1. The `images/zenx_quote_photos/` folder, which holds customers' photos.
2. The `zenx_quote_reminders.php` file, if you copied it into your store.
3. The cron job that runs that file.

## Support

After this plugin is approved in the Zen Cart Plugins Library, a
support thread will be opened in the Zen Cart forum and linked
here and in the release notes. Until then, please use the
Library listing for the current version.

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

Reminder Mode **Auto** (default) / **Manual** / **Off**, per-quote
override on the quote detail page. Auto schedule default `3,1` days
before expiry + one expired notice, each once per quote (reminder
log table), resend/revise re-arms. **Needs follow-up** chip/list
with days-since-sent, expires-in and last-reminder badges;
**Send reminder now** on list and detail always works in every
mode. Daily follow-up digest email in Auto mode (default on, once
per day, only when the list is not empty). Daily check on admin
quotes page load, Settings Preview / Run reminders now, or the
included `cron/zenx_quote_reminders.php` (suggested 8am daily).
See INSTRUCTIONS step 5 for the full walkthrough and cron setup.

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

## v1.2.14 (2026-12-23) — quantity totals: boxes, sq ft, weight

Every quote now carries a quantity summary computed from its lines:
**Total boxes/cartons**, **Total sq ft** and **Total weight (lb)**.
Carton lines count their cartons and cartons x coverage square feet;
square-foot lines count their square feet (and whole cartons when
coverage is known); each lines count neither. Weight prefers a
per-carton weight stated in the product description (for example
"45 LB per CT"), otherwise catalog weight — per square foot for
area-sold products, per unit otherwise, the same convention the
shipping rating panel uses (the panel now prefers the stated carton
weight too, so its total matches the quote). The summary shows in
admin quote detail under Items & pricing (and updates live as
quantities, coverage or area are edited, on the New quote screen
too), on the customer quote page in the totals box, and in the
quote email and PDF/print copy. Staff see partial totals marked
partial when a line has no catalog weight or its cartons are still
to be confirmed; customer copies only show a total when every line
it covers could be counted — nothing is guessed. No setting added,
removed or changed; no database change.

## v1.2.15 (2026-12-23) — destination address / state / tax / freight choices

The rating panel no longer prefills the destination state from a
shop-wide default. Destination comes from the customer's
questionnaire town/ZIP, a customer-account address picker, or
manual entry with a state dropdown; typing a ZIP fills in its
state, and a ZIP/state mismatch is corrected on open with a
warning and blocks rating, saving and sending until town, state
and ZIP agree. Each quote gets a **Tax choice** — Auto from
destination state (charge only in the shop tax/home state, exempt
out of state), Charge tax, or Tax exempt — synced with the Tax
Exempt button and re-resolved on the server at save. The former
"Rating Destination State Default" setting is now **Shop Tax /
Home State** (same setting, value kept). Ships-from shows the
auto origin Elite picked from the item manufacturer/vendor, a
saved ships-from sticks when the quote is reopened, and a live
**Route** summary shows origin vendor/town/state/ZIP, destination,
destination type, liftgate and the chosen carrier; rate results
show the same route. New quote gains destination town/state/ZIP/
address and Tax choice. No database change.

## v1.2.17 (2026-12-23) — rating weight box + pallet consolidation

Total weight (and every other number box) no longer shows blank at
1,000 or more: the value was formatted with a thousands separator
(3,964), which is invalid in a number input, so the browser emptied
the box even though rating used the computed weight. Number boxes
now get a separator-free value; on-screen text keeps commas. The
pallet estimate consolidates the way Elite freight does: light
lines under 150 lb (transitions, moldings) ride the heaviest
line's pallet(s) instead of adding their own, so 88 cartons at
963.6 sq ft/pallet (55 cartons) plus 2 transitions is 2 pallets,
not 3. The sq ft/cartons-per-pallet and rider lines show under
Pallets and per line, and a staff-typed pallet count now applies
on multi-line quotes too. No database or setting change.

## v1.2.18 (2026-12-23) — payment authorization form buttons

Quote detail gains a **Payment forms** card: **Send check form** and
**Send credit card form**. Each opens a preview of the exact email
(recipient, subject, body, attachment name) with an optional staff
note — nothing sends until **Confirm — send form email**.

The email lays out the customer's choices with clear totals:
1. the attached form (check = amount due now with no service fee,
   saving the fee; credit card form = due now including the fee),
2. Zelle at the no-fee total when a checkout Zelle pay-to is
   configured — quote number in the memo, a warning that bank daily
   Zelle limits may require splitting a large payment over more
   than one day (check avoids the limit), released once the full
   amount arrives, and
3. pay online by card/PayPal through the quote pay link at the
   fee-included total.

The attached one-page PDF is quote-specific (customer, quote
number, amount authorized, balance/fee where they apply; bank/card
fields blank to complete and sign) and tells the customer not to
return it by regular email. Sends are logged in the quote timeline.
No database or setting change.

## v1.2.19 (2026-12-23) — vapor barrier (Visqueen) add / opt-out choice

Quotes containing click-lock flooring (configurable trigger category
trees, by master category, moldings/glue-down branches prunable by
name) now carry a clear vapor barrier choice on the customer quote
page, in quote email/PDF, and in a **Vapor barrier** card on admin
quote detail. It is generic and opt-in: fresh installs have it off
with no product/categories set (Settings > 8. Vapor barrier
(Visqueen): label, product ID or model, roll coverage, trigger
categories, excluded category names, product IDs that already count
as a barrier, high-moisture states, require-choice toggle).

The logic keys on the **install subfloor** (concrete / wood / other /
not sure) plus the quoted product. A 6-mil sheet over an existing
slab under click-lock flooring is a manufacturer/warranty/install
instruction — the wording says so and never claims building code
requires it (code vapor retarders sit under a new slab). Install
state only changes emphasis: high-moisture states (e.g. FL) get a
stronger recommendation; over concrete the choice applies in every
state. Staff can set subfloor/state on the quote; the customer
confirms them with their choice.

Customer choices, required before accept/pay (and before
convert-to-order) when the toggle is on:

- **Add** — rolls = quote flooring sq ft / roll coverage, rounded
  up, at the current catalog price. Totals, tax (barrier amount
  only; exempt stays $0), amount due and service-fee totals update
  immediately. The line carries catalog weight for rating; if
  shipping/freight was already priced, it is flagged for staff
  re-rate/confirmation before shipping instead of silently staying
  final, and the customer is told so.
- **I already have a vapor barrier** — declaration recorded.
- **Opt out** — acknowledgment recorded (moisture damage without a
  barrier may not be covered by the manufacturer warranty).
- **Not needed — wood/other subfloor** — subfloor recorded, no
  acknowledgment required.

Admin can add/remove/record any choice on the customer's behalf,
save subfloor/state only, and clear the freight flag after
re-rating. Choices, subfloor, state, acknowledgment text/time/by
and a quantity/price/weight snapshot are stored on the quote, shown
in email/PDF, logged in the timeline, and carried into the order
(product line, or acknowledgment in order history). Already-sent
quotes show the choice dynamically when opened — nothing is
rewritten or re-emailed — until accepted/converted. Installer adds
six barrier columns and ten settings; existing quotes start with no
choice recorded and totals untouched.


## v1.2.20

- Customer transition/molding choices (type + quantity) auto-match the molding in the flooring's collection/color and are added as priced quote lines when unambiguous; quote detail has an **Add matched moldings to items** button for existing quotes. Ambiguous matches are never guessed — staff adds by model.
- Stock: accepted quotes checking out normally deduct stock through core checkout (carton lines deduct total coverage sq ft). Direct convert-to-order now deducts the same way when STOCK_LIMITED is on.

## v1.2.21

- The sent quote email now spells out **HOW TO PAY — TAKE YOUR PICK**
  before the quote/pay link, so a customer who has not chosen yet sees
  the no-fee ways first: **1. Pay by check** at the due-now total with
  no service fee (paying by check eliminates the fee — the savings are
  shown), **2. Pay by Zelle** at the same no-fee total (pay-to, quote
  number in the memo, daily-limit warning), **3. Pay online by
  card/PayPal** through the pay link at the total including the service
  fee, with the fee amount shown. Other no-fee choices are listed under
  the three. Reminder emails repeat the three choices before the link.
- The quote-specific **Check Authorization and Credit Card
  Authorization forms are attached** to the sent quote email (new
  *Attach Payment Forms to Quote Email* setting, default on; off sends
  the choices with ask-us-for-the-form wording and no attachments).
  Staff can still send a single form from quote detail with preview.

## v1.2.22 (2026-12-23)

Compatibility widened to Zen Cart 2.0.0-2.2.3 (PHP 8.0+). Installer configuration key/group writes now fall back on 2.0.0 and use the 2.0.1 string-title group signature. No settings or data changes; upgrade via Plugin Manager as usual and delete the old version folder afterwards.

## v1.2.23 (2026-12-23)

Sending a quote (including Revise & resend) now marks the customer **contacted** in zenX Cart Abandonment when that module is installed, so their still-open cart shows Contacted there instead of Uncontacted and is not queued for an abandonment reminder. Guest quotes are matched to a customer account by email. It is best-effort: with no Cart Abandonment module or no matching account, sending works exactly as before. No settings or database change; upgrade via Plugin Manager and delete the old version folder afterwards.

## v1.2.24 (2026-12-23)

Installation service area. Settings > Popup questions gains
**Installation service area**: a comma list of ZIP codes, ZIP
prefixes ending in `*` (e.g. `346*`), and/or town names. Blank
(the default) leaves installation offered everywhere, as before.
When the popup job town/ZIP is outside the area, the installation
vs materials-only choice is removed, materials only is selected,
and a note by the town/ZIP fields explains installation is
local-only. The server enforces the same rule on submit: the
stored answer becomes materials only (payment terms follow), a
delivery choice is treated as freight for admin instead of local
delivery, and the stored summary says why. A ZIP decides on its
own; with no ZIP the town is matched; not enough location leaves
the choice alone for staff to confirm. Installer adds one setting;
no database change.

## v1.2.25 (2026-12-23)

Product add-on questions in the popup. New **Built-in: product
add-ons by category** form question plus **Settings > Popup
questions > Product add-on questions** (one rule per line:
`category IDs | question | summary label | excluded names`; blank,
the default, asks nothing). Matching products ask each add-on
**Yes, quote it / No / Not sure** — e.g. tile: thinset and grout;
carpet: pad; hardwood: glue; vinyl plank: Visqueen with
`Glue Down` pruned — required when the form question is required,
with an optional details box. Answers store on the quote with label
snapshots (admin, emails, customer page) for staff to price;
nothing is added or priced automatically, and non-matching products
hide the question entirely. Saved forms add the built-in question in
the Form builder (Ask: product add-ons seeds unsaved forms and the
Flooring preset). Installer adds three settings; no database change.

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
