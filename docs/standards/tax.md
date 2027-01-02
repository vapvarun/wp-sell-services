# Wbcom Tax Standard

Status: adopted by the owner 2026-12-15 ("make it as standard so we can also apply same approach in
other plugins ... which have payment options"). Home: `~/.claude/workflows/wbcom-tax-standard.md`.
Each plugin that takes money keeps a synced copy at `docs/standards/tax.md` (BuddyNext: on the
private shelf, `buddynext-pro/free-internal/docs/standards/tax.md`).

Sits under `wbcom-money-journey-standard.md` (the money map) beside `wbcom-payment-gateway-standard.md`
(how a gateway plugs in), `wbcom-account-billing-standard.md` (where the billing address lives) and
`wbcom-money-format-standard.md` (how an amount is written). This one covers how TAX is decided,
charged, recorded and shown.

Reference implementations: Learnomy 2.4.3 (`learnomy/includes/functions.php`: `tax_settings()`,
`tax_rate()`, `tax_split_minor()`, `tax_quote()`) and BuddyNext Pro 1.3.3
(`includes/Membership/TaxService.php`). Browser test plans: each repo's `docs/qa/tax-test-cases.md`.

**Rule: tax is a rule the plugin owns. Money is just a number. The plugin works out net, tax and
gross once; every payment gateway (Stripe, PayPal, Razorpay, a test gateway, any future one) only
charges the gross number it is handed. A new gateway needs no tax code.**

Why: before this standard each plugin let gateways handle tax their own way. Learnomy taxed one-time
sales in core but handed subscriptions to Stripe TaxRates and PayPal plan overrides, so the same
course cost a different amount by gateway, WooCommerce subscriptions were quoted tax and charged
none, and a rate change never reached a subscriber. BuddyNext Pro lost the tax on every renewal of a
tax-inclusive plan and never stored the buyer's country. Learnomy rounded tax with float `round()`;
PHP 8.4 changed `round()`, so on 8.4 and 8.5 the server's total disagreed with the checkout page by a
cent at hundreds of prices and the buyer was refused with "The price changed".

## 1. The owner's settings (one place, the plugin's existing settings)

| Setting | Meaning |
|---|---|
| Collect tax (on/off) | Off means no tax anywhere. Nothing, the filter included, adds tax while it is off. |
| Tax rate (%) | The site rate: used where no country or state rate matches. 0 to 100, decimals allowed (8.875). |
| Tax label | What the tax is called (Tax, VAT, GST, Sales tax). |
| Prices include tax | Off: tax is added on top. On: the price the owner enters is what the buyer pays, and the tax is the part inside it. |
| Rates by country and state | Rows of country (picked from a list, never typed), optional state code, rate, optional label. |

- Store them in the plugin's existing settings option or existing rules table. A new key or table
  needs the owner's yes (`wbcom-scope-and-schema-standard.md`), quoted in the commit body.
- Validation refuses, with a message that says why, and never truncates: an unknown country, a
  state that is not a 1 to 3 character code, a rate outside 0 to 100, a duplicate country + state.
- The settings screen describes exactly what the plugin does. No copy that sends owners to
  WooCommerce for something the plugin already does.

## 2. One reader, one formula

Each plugin family (free + pro) has exactly these, in the free plugin (or the one service that owns
checkout). Pro and add-ons call them and never read the tax settings themselves.

| Helper | Job |
|---|---|
| `tax_settings()` | The one reader of the settings above. |
| `tax_rate( array $context )` | Returns 0 straight away while tax is off. Otherwise: the state rule, then the country rule, then the site rate, then the filter (section 3) has the last word. Resolved once per order (once per cart), never per line or list row. |
| `tax_split_minor( int $minor, float $rate, bool $inclusive )` | Net, tax and gross in the currency's smallest unit, integer arithmetic, half up. Zero-decimal currencies (JPY) taxed in whole units; three-decimal currencies need columns that hold them. Never float `round()`. |
| `tax_quote( $amount, $currency, $context )` | What checkout shows and what the gateway is asked to charge: one function, so quote and charge are one number. |

- Coupons come off before tax.
- The checkout page never invents its own figure: it shows the server's quote, or runs the identical
  integer formula, proven equal by a guard (section 9).
- A CI check refuses any other reader of the tax settings.

## 3. The filter: only for rules the settings cannot express

One filter in `tax_rate()`, named in the plugin's own prefix (`learnomy_tax_rate`,
`buddynextpro_tax_rate`, `wpcp_tax_rate`; use the plugin's existing hook prefix):

```php
apply_filters( '<prefix>_tax_rate', $rate, array $context );
```

`$context` always carries: `user_id`, `item_type`, `item_id`, `amount` (after discount, major units),
`currency`, `billing_country`, `billing_state`, `billing_postcode` (empty strings when not given) and
`mode` (`one_time` or `subscription`). It runs only while Collect tax is on.

Use it for what the settings cannot do: a tax-exempt buyer (a charity, a school, a business with a
`billing_gst` / VAT number), a different rate for some products or plans, a postcode or city rate, or a
rate from an outside tax service. Country and state rates belong in the settings. Document the filter
with a tax-exempt example, not a location example.

## 4. The buyer's address

- Billing details follow `wbcom-account-billing-standard.md` (Woo-compatible `billing_*` keys). They
  are private: never profile fields, never on public pages, never in another person's REST response.
- Country is asked on every paid checkout once tax rules exist. State is shown, and required, only
  when the owner has state rules for that country; it lists the ruled states plus "Elsewhere in
  <country>". The total updates when country or state changes.
- The address the buyer gives decides the rate. No IP geolocation.
- The personal-data exporter includes the billing address; the eraser removes it. Sales keep their
  amounts and tax as financial records.

## 5. Gateways

- Every gateway is handed the gross `amount` (and gross `recurring_amount` for subscriptions) and the
  agreed tax terms. It charges that number. It creates no gateway tax object.
- A store with its own tax engine (WooCommerce, EDD, SureCart, FluentCart) declares `handles_tax()`
  and receives the net price; the plugin adds no tax so the buyer is never taxed twice.
- Optional gateway tax mode (later, per plugin, owner approved for when built): a gateway may offer
  to compute tax itself (for example Stripe Tax) only if it covers EVERY order type the plugin sells
  through it, one-time and recurring. All or nothing per gateway, declared as a capability on the
  gateway contract, chosen by the owner in one "Tax is calculated by" setting, never alongside plugin
  tax. A single fixed gateway tax rate (Stripe TaxRate) cannot qualify.

## 6. Subscriptions

- At sign-up the plugin stores the agreed tax terms with the sale: rate, label, inclusive flag,
  country, state.
- Every renewal, on every gateway, records its tax split from those stored terms, never from what the
  gateway reports.
- A rate change applies to new purchases only. Existing subscribers keep the rate they agreed to.
- Subscriptions created before a plugin adopts this standard keep whatever their gateway does today;
  they are not migrated silently.
- What the member sees for a subscription (their account, the admin subscription row, renewal emails)
  is the amount they are billed, with the tax or "Includes X" wording, from the stored terms.

## 7. Records and display

- Every sale stores its own tax (a column, or the existing order record), plus the country, state,
  rate and label used. Historical rows are never rewritten; a backfill fills gaps in batches.
- Refunds carry their share of the tax. Where partial refunds exist, the parts add up to exactly the
  tax collected.
- The tax line, with its label (and "Includes X" when inclusive), shows on: the checkout summary, the
  receipt or invoice (PDF and page), the receipt email, the member's billing area, the admin orders or
  transactions list and detail, the CSV export (tax and amount before tax), and REST.
- Reports can show revenue with and without tax.
- Amounts are written per `wbcom-money-format-standard.md` (currency decimals, no "19.000").

## 8. Background work and upgrades

Any sweep over existing sales or subscriptions (backfill, re-pricing) runs as batched background jobs
with a keyset cursor (`wbcom-background-jobs` / the plugin's job standard), never inside an upgrade
request, and survives deactivation if cancelling it would leave work half done.

## 9. Tests every adopting plugin ships (each fails on the old code)

1. Rounding sweep: hundreds of thousands of price x rate cases; server equals the exact half-up answer
   and the page formula equals the server, on PHP 8.1/8.2, 8.4 and 8.5.
2. Quote equals charge, per gateway, exclusive and inclusive, with a coupon, one-time and subscription,
   in a decimal and a zero-decimal currency.
3. Resolution order: state rule, country rule, site rate, filter last; tax off means 0 even with the
   filter attached.
4. No other reader of the tax settings (static scan).
5. Renewal tax comes from the stored terms (including inclusive plans), and the country is stored.
6. Privacy: billing address absent from every public or other-user REST response; present in export.
7. A browser test plan, `docs/qa/tax-test-cases.md`, with exact figures for QA at 1440 and 390, every
   figure checked against `tax_split_minor()`.

## 10. Adoption checklist for a plugin

- [ ] Map every reader and writer of tax and money: checkout, every gateway (first charge and
      renewals), coupons, refunds, receipts, emails, admin, CSV, REST, reports, mobile app.
- [ ] Settings in section 1, validated, with copy that matches what the plugin does.
- [ ] The four helpers in section 2; all other readers removed.
- [ ] The filter in section 3.
- [ ] Address handling in section 4, private, exported and erased.
- [ ] Gateways charge the gross number (section 5); stores that tax themselves declare it.
- [ ] Subscription terms stored and used for renewals (section 6).
- [ ] Records and display in section 7.
- [ ] Tests in section 9, and the browser test plan.
- [ ] Docs: the plugin's tax page and developer page (filter, context, examples).

Adopted: Learnomy 2.4.3, BuddyNext 1.3.3, ConnectPress 1.3.2. Next to adopt: Eventonomy (follow sections 10, 13 and 14 in one release, not piecemeal).

## 11. The full tax feature set (owner, 2026-12-16: all in the current release)

Carded in all three plugins (Learnomy 2.4.3, BuddyNext 1.3.3, ConnectPress 1.3.2) and built in this release.
Build the first one first, because the others read its data. Item 7 stays a next-version card.

1. **Several taxes per sale (components).** A rule holds a list of name + rate pairs (optional compound flag):
   Canada GST + PST, India CGST + SGST, US state + county + city. One component behaves exactly as today, so no
   migration. The quote rounds each line once and the lines sum to the charge. Every surface shows one line per
   component, the sale stores the components beside the total, refunds net each in proportion, subscriptions
   keep theirs. Filter `<prefix>_tax_components( $components, $context )`. New tax code should already store a
   component list so this needs no data change.
2. **Buyer company and tax number** at checkout and in saved billing details, frozen onto the sale, on the
   receipt, in the privacy exporter and eraser.
3. **The site owner's tax registration number** on receipts, PDFs and receipt emails whenever tax is charged.
4. **State or province picker** with every state by name, labelled the way the country does; no
   "Elsewhere in <country>" option.
5. **Tax report**: CSV columns for country, state, tax name and rate, plus totals per jurisdiction and tax name
   for a period, refunds netted, test sales left out.
6. **B2B reverse charge and tax-exempt buyers**: no tax, the receipt says why with the buyer's number, the
   decision recorded on the sale and kept by subscriptions. EU VAT numbers are checked the way WooCommerce's EU
   VAT extension and EDD do (owner, 2026-12-16, replacing "just save them"):
   a. Format, offline: strip spaces/dots/dashes, uppercase; the prefix must be the buyer's billing country (Greece
      uses EL) and the rest must match that country's VAT pattern.
   b. VIES, online: the EU's free REST service (POST https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number
      {countryCode, vatNumber}), wp_remote_post with a 10 s timeout (VIES often takes 3-8 s), result cached per number for 24 h.
   c. Reverse charge only when (a) passes and VIES says valid. Invalid: tax is charged, the buyer sees why.
      VIES down or timed out: the sale goes through as reverse charge, recorded "not verified", and the admin
      sees that on the order. Never block a sale because VIES is down. Deny by default: a VIES answer of
      valid:false with any userError that is not a named outage (MS_UNAVAILABLE, MS_MAX_CONCURRENT_REQ,
      GLOBAL_MAX_CONCURRENT_REQ, SERVICE_UNAVAILABLE, TIMEOUT) counts as invalid, so tax is charged.
   d. The sale stores number, check result (valid / invalid / not verified) and check time; renewals keep it.
   e. Non-EU tax numbers (GST, HST, ABN...) are saved and printed only, never checked.
   Reverse charge applies when a business buyer in a different EU country from the seller passes (c).
7. **Optional gateway tax mode** (Stripe Tax): all or nothing per gateway, never alongside plugin tax
   (Learnomy card 10609423546). Skipped for now (owner, 2026-12-16: needs more discussion).

## 12. Shared across plugins on one site (owner, 2026-12-16)
Learnomy, BuddyNext and ConnectPress often run together, so these are stored once per site:
- Buyer details: WP user meta, WooCommerce billing_* keys + `billing_gst` (tax number) + `billing_tax_exempt`.
- Seller details: option `wbcom_business_details` {version, name, address, country (ISO-2, picked from the country list; fallback read woocommerce_default_country when empty), tax_number, email, phone, logo_id}. Reverse charge needs the seller country: none set means no reverse charge.
- Tax rules: option `wbcom_tax_rules` {version, enabled, inclusive, default_rate, default_label, rules:[{country, state, label, components:[{name, rate, compound}]}]}; a per-plugin override, off by default, lives in that plugin's own settings.
- One user-profile "Billing details" section and one billing-data exporter/eraser, registered under shared ids (`wbcom-billing-details`, `wbcom-billing-profile`) so they appear once.
- Shared fixture: Learnomy `tests/fixtures/wbcom-tax-rules.json`; BuddyNext and ConnectPress mirror it.
Each plugin writes its own reader for these shapes (no shared code); every sale freezes buyer, seller and tax lines; documents print the frozen copy. Plan: ~/work-artifacts/keep/plans/2026-12-16-tax-billing-placement.md

## 13. Rules proven in the 2026-12-16 release QA (Learnomy 2.4.3, BuddyNext 1.3.3, ConnectPress 1.3.2)
Each of these was a real bug or an owner ruling found in the browser. Every adopting plugin builds them in from day one.

**Selling**
- The quote shown is the amount charged. Each tax component prints as its own line, never "GST + PST" combined. This applies to checkout, thank-you, receipt, invoice PDF, emails, the member's billing and plan pages, admin, CSV and REST, and to the processor's own page where it shows tax (Stripe "Includes GST (5%) ... PST (7%)").
- Changing the country or state at checkout updates the tax lines live, and the amount charged matches.
- Stripe accounts in India: checkout always asks for the buyer's name and full address, whatever the address setting says, because Stripe refuses Indian export payments without them. A hint under the setting says so.
- A gateway is offered at checkout only after its keys pass Save and Test. Keys saved before adoption stay offered, so an update never hides a working gateway. A plain Save with new keys hides it again until it's re-tested.
- VIES check: 10 s timeout; deny by default (section 11.6c). Admin shows "Valid · checked <date time>" (or Not valid / Not verified), in the page's date and time format with a separator and no stray punctuation.

**Records**
- Every sale freezes its own buyer, seller and tax lines, and documents print the frozen copy. A guest order that uses an existing member's email keeps the ORDER's address and tax on the sale and receipt; the member's saved billing details are never overwritten.
- Renewals keep the tax place (country and state), rate and components agreed at sign-up, even after the buyer changes their address. The tax report lists the renewal under the original place.
- A past sale keeps the currency it was charged in. Changing the site currency never relabels history; new prices use the new currency. Mixed-currency summary totals are not split (owner, 2026-12-16).
- Demo or sample-data cleanup never deletes a real buyer's sale, refund or tax record, even on a demo item. The record stays and shows the item as "Deleted <item> #N" in transactions, details, the tax report, the buyer's history and the invoice.
- Admin "Edit billing details" on a sale revises the invoice (marked "Revised <date>", audit-logged) and never changes the amount, tax or status.
- Partial refunds net each tax component in proportion, and all the parts add up to exactly the tax collected. The refund dialog prefills a clean remaining amount (44.88, never float noise).
- The invoice or receipt PDF is the tax document: it prints the buyer's company, tax number and state, and the seller's registration number. The thank-you page is a payment confirmation (amount, tax lines, receipt link) and does not repeat the billing block (owner ruling, matching EDD).
- A receipt in a script the PDF fonts can't draw (Japanese, Arabic) falls back to the HTML print page ("Print or save as PDF"), never a broken PDF. Latin accents and currency symbols stay PDF.

**Settings and secrets**
- Every saved payment or integration secret has a "Remove" control: tick it and save to clear the secret, and the gateway then reads "not configured". A blank field keeps the saved value. The control has a 40px tap area at 390.
- Seller details and tax rules are the shared options (section 12). Each plugin's settings write those same options, so one site has one set.

## 14. QA acceptance bar for an adopting plugin (browser, 1440 and 390, Reign for BN-family plugins)
QA works in its own lab, never on the developers' site. It sets every setting in the browser, and uses the payment sandboxes in `~/Documents/wbcom-sandbox-credentials.md` (Stripe test mode, `stripe listen` for webhooks). Fixed figures:
1. CA/BC GST 5 + PST 7, exclusive: 100.00 = 5.00 + 7.00 = 112.00; 19.99 = 1.00 + 1.40 = 22.39; 49.00 = 2.45 + 3.43 = 54.88.
2. KWD (3 decimals): 12.340 = 0.620 + 0.860 = 13.820, or the plugin's documented equivalent.
3. Compound (QST 9.975% on price plus GST 5%): 100.00 → 5.00 + 10.47 = 115.47.
4. Partial refund of 10.00 on the 54.88 sale: tax -1.07 (-0.45 / -0.62); the rest (44.88) then refunds -4.81. Totals reconcile, and the tax report nets refunds.
5. Reverse charge: junk and wrong-prefix numbers are taxed with the "not valid" message; a valid DE number from a non-DE seller is reverse-charged and shows "Valid" plus the time; a well-formed unregistered number is taxed; VIES blocked gives "Not verified" reverse charge; an exempt buyer pays 0 with the reason; a non-EU number is saved only; Greece uses EL.
6. Each item in section 13, plus one real Stripe sandbox checkout, receipt, invoice PDF and partial refund. Record the ids and amounts in `docs/qa/real-processor/<version>.md`.
7. The release zip on a fresh install: no fatal and no PHP notice in debug.log through install, setup wizard, sample data (twice) and removal.

## 15. Never charge tax to a buyer who owes none (owner, 2027-01-02)

Prices show without tax by default, tax is added at checkout, and a buyer who owes none never pays it, in either
price mode. Found in Eventonomy: with "prices include tax" on, a reverse-charge buyer paid 69.00 instead of 57.98,
because a 0% rate left the inclusive price whole. Reference: Eventonomy Pro 2.2.3, `TaxFeeService::breakdown()` and
`included_rate()`.

- **Who owes none:** an exempt buyer, a valid (or "not verified") reverse charge, a known country whose rate is 0%.
  A buyer whose country is not known yet still sees the full price.
- **Inclusive price:** take out the tax a private buyer in the SELLER's country pays (that is what the owner's price
  contains), never the buyer's own rate. No seller country set: the site rate. 69.00 at 19% becomes 57.98.
- **What it applies to:** the amount after discounts, with taxed fees, without untaxed parts such as a donation.
- **Show it:** one line, "Tax not charged" -11.02, on the checkout summary, receipt, PDF and emails, so the lines add
  up to the total. Work it out from the figures frozen with the sale; no new stored data.
- **Leave alone:** a store that taxes the sale itself (WooCommerce), an item the rate filter makes untaxed for
  everyone, and past sales. Existing subscriptions keep the amount they agreed to.
- **Price note:** when tax is added on top, say so once where the buyer chooses ("Plus tax, calculated at
  checkout."), not on every listing card. Developers get a display-only filter for the price text and the note.
- **No new setting, and existing sites keep their choice.**
- **Tests (each fails on the old code):** reverse charge, exempt and a 0% country pay 57.98; private buyers at home
  and abroad pay 69.00; exclusive prices unchanged; quote, charge and invoice show the same number.
