# Journey 06 - Buyer pays on the standalone rail

**Role:** logged-out visitor, then buyer, then administrator
**Rail:** standalone
**Status:** rewritten 2026-10-18; walk pending (see .qa-results/walks.json)

Guards cards 10208392848, 10208094640, 10163575694, 10584751929.

## Why this one matters

Checkout is the one screen where a defect costs money directly, and the three it
has produced were each invisible from the code alone:

- **The page rendered full-bleed** on any theme that opens its content wrapper
  in a page template rather than `header.php`. That includes stock Twenty
  Twenty-Four. On BuddyX free it looked fine — by luck, not design — so reading
  the template told you nothing.
- **Offline pay-order never recorded `payment_method`**, which left an order no
  admin could confirm and no buyer could send proof for. Every other gateway
  writes that column as a side effect of `mark_as_paid()`; this was the one path
  that did not settle, so it was the one path that had to write it itself.
- **A sign-in wall stood between a buyer and paying**, on a marketplace whose
  owner wanted neither.

## Preconditions

- `wpss_general['ecommerce_platform']` is `standalone`.
- The offline gateway is enabled with instruction text set.
- Run step 1 on **two themes**: one that opens a container in `header.php`
  (BuddyX free) and one that does not (Twenty Twenty-Four). The bug only exists
  on the second kind.

## Steps

### 1. The page is contained
Open `/service-checkout/{service_id}/?package=0`.

**Expect**
- The checkout content is **not** the full width of the viewport.
- On a theme with its own container: our wrapper stands down —
  `[data-wpss-auto-container]` computes `max-width: none` and zero horizontal
  padding, and the content is as wide as the theme allows. No double gutter.
- On a theme without one: our wrapper binds at `--wpss-container-max` and
  centres.
- Both: `document.documentElement.scrollWidth === clientWidth`.

Measure it. "Looks about right" is what let this through the first time.

### 2. 390px
Same URL at 390px.

**Expect**
- No horizontal scroll.
- The guarantees bar has **wrapped** onto more than one row rather than forcing
  the page wider than the screen. A buyer must never have to pan sideways to
  read the total.

### 3. A logged-out buyer can reach payment
Log out. Open the same URL.

**Expect** — with `checkout_account_creation` **on** — the form, not a sign-in
wall. With it **off**, the wall is correct; that is the default.

### 4. The account is created from what was already typed
Fill the billing fields and pay.

**Expect**
- The order is created and attributed to a real user — never `customer_id = 0`.
- The buyer is signed in afterwards, and the **payment succeeds in the same
  request**. A "Security check failed." here means the session token was not
  established before the nonce was minted.

### 5. Offline records which method was chosen
Choose offline payment on an order reached through `?pay_order={id}` — an
accepted proposal is the realistic route.

**Expect**
- `wpss_orders.payment_method` is `offline`. **Not NULL.**
- The order view shows the payment instructions.
- The buyer sees the proof-of-payment upload.
- The admin order screen shows "Awaiting Confirmation" with **Mark as Paid**.

All four read the same column. If it is NULL the order is a dead end for
everyone, which is what made this a fatal-class defect rather than a cosmetic
one.

### 6. Admin confirms, vendor is credited once
Mark the order paid.

**Expect** the vendor credited exactly once, through
`StandaloneOrderProvider::mark_as_paid()`. Repeat the action: no second credit.

### 7. The other rail is untouched
Open a checkout reached through the mapped `service-checkout` **page** rather
than the `/service-checkout/{id}/` rewrite.

**Expect** it renders contained on both themes. It goes through the theme's
normal page flow and never touched the renderer this journey exercises — which
is worth confirming precisely because it is easy to assume one fix covered both.

### 8. Tax reads the same on one item and on a cart
Settings > Payment gateways > Tax: enable, label VAT, 20%. Buy one service, then a cart of two.

**Expect** (card:10403205865, card:10403205035)
- Both summaries read "VAT (20%)" and the total equals the charge.
- Clear the label and save: it stores and shows "Tax", never a bare "(20%)".
- A site that lowers the rate per vendor through `wpss_checkout_tax_rate` sees that rate (or the label alone when the cart mixes rates) in the summary, never the settings rate.

### Sidebar cards never overlap (card:10411948180)
At 1440x900 scroll the checkout from top to bottom in 100px steps.

**Expect** the Order Summary, About the Vendor and What happens next cards never intersect at any step, each is fully readable at some step, and at 390 the summary comes first and nothing overflows sideways (guard `tests/test-layout-surface-css.php`).

### 9. The checkout is the owner's checkout page, whatever SEO plugin runs (card:10584751929)
Most live sites run Yoast, Rank Math or AIOSEO. Walk this with one of them active, then remove it and its options.
Open `/service-checkout/{service_id}/` logged out, and read the raw HTML the way a crawler and a link preview get it.

**Expect** what a site owner expects of their own checkout:
- The browser tab and `og:title` carry the checkout page's own title (rename the page in Pages: the tab follows).
  Never a blog post's title. "Hello world!" in the tab or in the JSON-LD is the failure this step exists for.
- `robots` says `noindex`: a checkout is not a landing page.
- The body class is the checkout page's `page-id-{n}`, so a theme builder's checkout header and footer apply.
- Plain permalinks: the Continue link is `?page_id={checkout}&wpss_service_id={id}` and opens the same checkout.
- An owner who makes the checkout page the front page still gets `/service-checkout/{id}/` (no bounce to the
  home page). The same holds for the Vendors page with `/provider/{user}/` and the Dashboard page with its sections.
- After the owner picks a different checkout page in Settings > Pages, the next visit serves the new page with no
  Permalinks save (the rule is rebuilt on its own).
- Removing `[wpss_checkout]` from the page leaves it empty; `wp wpss preflight` names the page. That is the owner's
  signal, as with WooCommerce's checkout page.

Guards: `tests/test-routes-have-own-identity.php`, `tests/test-routes-work-on-plain-permalinks.php`.

## Notes for whoever runs this

- The container behaviour is decided in JS on load. If you disable JavaScript,
  the wrapper stays constrained; that is the safe direction and not a failure.
- `?pay_order={id}` and `/service-checkout/{id}/` are **different routes** with
  different renderers. A pass on one says nothing about the other.

### Payment methods, summary and legal links
`checkout/payment-methods` lists only enabled gateways and hides the list when one is enough; `checkout/summary` totals match the charge; `partials/legal-links` shows the terms and privacy links only when those pages are mapped.

**Expect** with no pages mapped there is no empty "Terms" link.

### A closed order is not "already paid" (card:10416548799)
Open the pay link of an order that was cancelled or refunded.

**Expect** the page says the order was cancelled (or refunded) and can no longer be paid; "already been paid" appears only for an order that is paid.
