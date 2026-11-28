# What's New in 2.0.0

**Version**: 2.0.0 · **Released**: November 2026

Free and Pro ship in lockstep. Install both.

---

## Sell three ways

- **Digital products.** A service can be a file the buyer downloads the moment they pay. Vendors upload new versions, buyers find everything they own on a **Downloads** page, and every download is recorded. A buyer who already owns a product sees **You own this** with **Download** first. See [Digital Products](../service-creation/digital-products.md).
- **Fixed price or custom quote.** In the wizard a vendor chooses how a service is sold. A custom-quote service shows **Ask for a quote** and **Post a request** instead of an order button, and **All Services** in wp-admin shows and filters by how each service is sold.
- **Private offers.** In a conversation before any order, a vendor sends one buyer an offer with its own price and delivery time. The buyer accepts and pays, or declines. An accepted offer becomes a normal order. See [Private Offers](../buyer-requests/private-offers.md).

## One switch per feature

**Settings > Features** lists every optional feature with one on/off switch, Pro features included. Your existing choices carry over when you update. Apps read and change the same switches through `GET` and `POST /wpss/v1/modules`. See [Features](../platform-settings/features.md).

## Payments

- A **Payment methods** table at the top of **Settings > Payment gateways** shows whether each method is Ready, in Test mode, needs setup or is off. You can switch methods on and off there and drag them into order, and checkout follows that order.
- One store currency is used everywhere, with your symbol position, separators and decimals. The currency locks after the first order. On a WooCommerce, EDD or FluentCart route the shop sets the currency and its format.
- **Chargebacks.** When a Stripe, PayPal or Razorpay dispute opens, you get an email and the order is marked **Chargeback open**; no money moves. A lost dispute is recorded as a refund. Add the dispute events listed in the setup guides to your webhooks to receive them. See [Other Gateways](../payments-checkout/other-gateways.md).
- The Dashboard shows **Payments to confirm** for offline payments waiting for **Mark as paid**, and every owner queue has a bubble on its menu.
- A payment confirms only for the member who paid, and only at the price your site stored.

## One look on every screen

Every member page, public page and admin screen now shares one layout:

- One status badge, with one label and one colour per meaning.
- Dates in your site's date format everywhere.
- Orders, Sales, Buyer Requests, Proposals, My Services and Disputes use one filter row with counts.
- Services, Buyer Requests and Vendors share one archive header, with search on Requests and Vendors.
- Admin screens use one page shell and the WordPress box style. Labels use sentence case, and every settings section saves with **Save changes**.
- Emails use your store colour: your brand colour when you set one, otherwise WooCommerce's colour on the WooCommerce route, otherwise the plugin default.

On phones and iPads, **Replay tour** sits beside **Menu**, the message header is compact, and buttons and filters are at least 40px tall on touch screens.

## Smaller things members will notice

- Buyers get a reminder the day before a delivery completes on its own, and both sides see the date.
- A rejected or suspended member sees why, and how to contact you, instead of the **Start selling** form.
- **Messages** previews the last thing a person wrote.
- A request order shows the brief once, headed **Brief to confirm** until the buyer confirms it.
- Paying for a digital product sends one receipt to the buyer and one new-sale notice to the vendor.

## Pro

- Every Pro feature runs without a licence. The licence controls updates and support only, and its reminder shows on the WP Sell Services Dashboard only.
- Razorpay uses the shared payment and chargeback handling.
- PayPal Payouts has one switch, and Stripe Connect is offered only while Stripe checkout is on.
- With no colour chosen, White Label keeps your store colours.
- Subscription plans are not listed or sold while Vendor subscriptions is off.

## For developers

- New hooks include `wpss_modules`, `wpss_service_types`, the `wpss_private_offer_*` actions, `wpss_chargeback_opened` and `wpss_currency_locked`. See the [Hooks Reference](../developer-guide/hooks-reference.md).
- Every status pill renders through `wpss_status_class()`, with the classes `wpss-status-badge wpss-status-{status}`. The separate dashboard, service-card and request badge palettes are gone, so a theme that styled them should style these classes instead.
- Templates changed in this release carry `@version 2.0.0`, so WordPress reports outdated theme overrides.
- Pro's per-gateway `/payments/*` routes are deprecated and planned for removal in 2.1.0.

## Upgrading

Update Free and Pro together. Your feature choices carry over to **Settings > Features**. If your theme overrides plugin templates, update the ones WordPress reports as outdated.
