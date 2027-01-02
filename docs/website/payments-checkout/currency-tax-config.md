# Currency and Tax Settings

Set your marketplace currency and configure tax collection so prices display correctly and comply with your local requirements.

![The Tax configuration section of Settings > Commission & tax, with a two-tax rate for British Columbia (GST and PST) and a 19% rate for Germany](../images/settings-tax-rates.webp)

## Setting Your Currency

Your currency applies everywhere -- service prices, order totals, vendor earnings, and withdrawal amounts.

1. Go to **Sell Services > Settings > General**
2. Select your **Currency** from the dropdown
3. Click **Save changes**

### Supported Currencies

The marketplace supports 148 currencies. See the [full list with codes, symbols and decimal places](currency-reference.md); it is generated from the plugin, so it is always current.

**The currency locks after your first order.** Once any order exists, the Currency field is greyed out and the setup wizard keeps it as well. Service prices, vendor balances and past withdrawals store a number without a currency of their own, so changing the currency would relabel them without converting them. Orders keep the currency they were placed in, so an older order always shows its own currency. Developers can allow a deliberate change with the `wpss_currency_locked` filter (return `false`).

Symbol position, separators and decimal places are on the same screen. See [How prices look](../platform-settings/general-settings.md#how-prices-look).

## Enabling Tax

If you need to collect tax on services, the plugin has a built-in tax system that works with any checkout mode.

### How to Turn On Tax

1. Go to **Sell Services > Settings > Commission & tax**
2. Scroll to the **Tax configuration** section
3. Check **Enable tax**
4. Fill in the settings below
5. Click **Save changes**

### Tax Settings Explained

| Setting | What it does |
|---|---|
| **Rates for services** | Shown when another Wbcom plugin that takes payments (Learnomy, BuddyNext, ConnectPress) is active, or when this switch is on. Off: the site's tax rates, shared by those plugins, so one change reaches every plugin. On: the rates on this tab apply to service orders only. |
| **Enable tax** | Add tax to service orders. Off means no tax anywhere |
| **Tax label** | The name buyers see (e.g., "VAT", "GST", "Sales Tax") |
| **Tax rate (%)** | The site rate, used where no country or state rate matches the buyer. 0 to 100, decimals allowed (8.875) |
| **Prices include tax** | Whether your displayed prices already include tax or not |
| **Tax tips** | Charge tax on tips too. Off by default |
| **Rates by country and state** | Rows of country, optional state, and one or more taxes (see below) |

### Rates by country and state

Click **Add a rate**, pick the country, then a state for a state rate or leave it on **All of the country**. Countries with a state list (United States, Canada, Australia, India, and every country WooCommerce knows when it is active) show a dropdown; others take the 1 to 3 letter state code (NY, ON, NSW), never the state's name.

A row can hold several taxes. Canada's British Columbia, for example, is GST 5% plus PST 7%: add GST, click **Add another tax**, add PST. The **Total** column shows the combined rate. Tick **on top** for a tax charged on the price plus the taxes before it (Quebec's QST): GST 5% with QST 9.975% on top totals 15.47%.

The buyer's billing address picks the row: a state row first, then the country row, then the site rate. Rows that cannot be saved (a country not in the list, a state name instead of a code, a rate outside 0 to 100, or a second row for the same place) are named in a message after saving, and the other rows save normally.

### Business details

The site is the seller on every order, so the **Business details** below the tax settings (business name, address, country, tax number, email, phone) print on invoices. The country is where the business is registered; the EU reverse charge needs it. These details are shared with the other Wbcom plugins on the site.

### Prices Include Tax vs. Exclude Tax

**Prices exclude tax (common in the US):**
A $100 service with 7% tax charges $107 at checkout. The buyer sees the tax added separately. The service page says "Plus tax, calculated at checkout." under each package price. When WooCommerce or another store takes the payment, the store shows its own tax wording instead.

**Prices include tax (common in the EU):**
A E120 service with 20% VAT shows E120 at checkout. The tax (E20) is already baked into the displayed price, so the buyer pays what they see.

**A buyer who owes no tax does not pay it.** With prices that include tax, the tax is taken out for a tax-exempt buyer, an EU reverse charge, and a buyer in a country whose rate is 0%. A 69.00 service at 19% costs them 57.98. Checkout, the order, the emails and the invoice show "Tax not charged -11.02" between the price and the total. The tax taken out is the one a private buyer in your own country pays (your country comes from **Business details**); without a country there, it is the site rate. Private buyers pay 69.00 wherever they live, a buyer whose country is not known yet sees the full price, and orders placed before version 2.1.1 keep their amounts.

### What tax applies to

Tax is applied to everything the buyer pays for on a service:

- a **catalog service purchase** (the package price plus any add-ons)
- accepting a **fixed-price proposal** on a buyer request
- every **milestone phase** payment
- every paid **extension** on an existing order

The buyer's billing address picks the rate when the order is placed, and the order keeps those terms: each tax with its amount, the place, and your business details as the seller. A later change to your rates, or the buyer moving, never changes a past order. Milestone phases, extensions and taxed tips are charged on their order's terms, so a phase paid months later costs what the contract said. An order placed while tax was off keeps its phases and extensions untaxed. Each tax shows on its own line at checkout.

Once you have tax rules, checkout always asks for the buyer's country, even if you switched that field off, and asks for the state when one of your rules names a state for that country. Changing the country or state updates the tax and the total at once, and the buyer is charged the total they see. If a rate changes while a buyer is on the page, the payment is stopped and the new total is shown before anything is charged.

### Tax-exempt buyers and the EU reverse charge

- **Tax-exempt buyer:** on Users > Edit user, tick **Tax exempt** in Billing details for a charity, a school or another buyer you do not charge tax. Only an administrator sees and sets it. Their checkout shows "Tax exempt.", and their orders record it. If your prices include tax, they pay the price without it.
- **EU reverse charge:** when your business country (Business details) is in the EU, checkout asks for the buyer's VAT number (optional). A business buyer in a different EU country with a valid number pays no VAT; checkout and the order say "Reverse charge: the customer accounts for the VAT." with their number. The number is checked offline for the country's format, then against VIES, the EU's register (cached a day). A number that is not valid is taxed, and checkout says why. If VIES does not answer, the sale goes through as a reverse charge and the order records "not verified". Numbers from outside the EU are printed, never checked.
- Milestones and extensions on an exempt or reverse-charged order stay untaxed, and cost the price without tax if your prices include it. Phases already waiting for payment keep their price. A tip is always exactly what the buyer typed.

**Tips are not taxed** unless you turn on **Tax tips** in the same settings section. Many tax authorities treat a tip as a gift rather than a sale, so check with your accountant before enabling it.

### Tax and your commission

Commission is calculated on the **pre-tax** amount. Tax is money you are
holding on someone else's behalf, not revenue to split, so a $100 service at
7% tax with 10% commission charges $107, takes $10 (not $10.70), and leaves
the vendor $90.

### Invoices

Every paid sale gets an invoice with its own number, such as INV-0001, from a
gap-free sequence. Set the prefix in the tax settings. The invoice prints your
business details and tax number, the buyer's company, address and tax number,
and each tax as its own line (GST and PST separately). The buyer opens it from
their order. A paid order with nothing for the buyer to fill in still gets its
receipt straight away.

To correct a buyer's name, address or tax number after the sale, open the
order in admin and use **Edit billing details**. The invoice is marked
"Revised" with the date. The amount and the tax never change.

Test sales (the Test gateway, or a gateway in test mode) and sample orders get
no invoice, and they stay out of the tax report and the revenue figures in
Analytics. Vendor earnings still count test sales, so you can walk a test
order all the way to a payout.

### Tax report

**Sell Services > Tax report** totals the tax you collected in a period (this
quarter by default): one row per place and rate, with sales, tax and refunded
tax. Refunds are netted, and each tax is refunded in proportion. Sales with no
tax (exempt buyers, reverse charge) are listed separately. **Download CSV**
gives one line per sale and per refund, with the buyer's tax number, for your
accountant.

### Refunds and tax

A partial refund gives back the same share of each tax. On a $54.88 sale
(GST 2.45 and PST 3.43), refunding $10.00 returns $1.07 of tax ($0.45 GST and
$0.62 PST). The parts always add up to exactly the tax collected.

### Stripe Connect and tax **[PRO]**

With Stripe Connect the platform is the seller, so the tax stays with the
platform inside its application fee; the vendor receives their earnings
before tax. When a sale is refunded, Stripe gives back the platform's fee in
proportion to the refund (its commission and the tax it holds), so the vendor
keeps at Stripe exactly the earnings WP Sell Services shows. A site that wants
to keep its whole fee on refunds can turn this off with the
`wpss_stripe_refund_args` filter.

### Payment keys are checked when you save them

When you save new Stripe, PayPal or Razorpay keys, the plugin checks them with
the processor. Keys it accepts are offered at checkout. Keys it refuses, or
keys it could not check, are not offered: the settings page says why, and
saving again checks them again. Keys you saved before version 2.1.0 keep
working as they are.

To clear a saved secret key, tick **Remove** beside it and save. Leaving the
field blank keeps the saved key.

## How Tax Looks at Checkout

**Example with tax excluded (US-style):**

- Service price: $100.00
- Sales Tax (7%): $7.00
- **Total charged: $107.00**

**Example with tax included (EU-style VAT):**

- Service price: E120.00 (includes 20% VAT)
- VAT amount: E20.00
- **Total charged: E120.00** (no change at checkout)

## Tax and Commission Together

Tax is calculated on the service price. Commission is also calculated on the service price (before tax). They work independently:

- Service price: $100.00
- Tax (7%): $7.00
- Commission (15% of $100): $15.00
- Vendor receives: $85.00
- Platform receives: $15.00 commission
- Tax collected: $7.00 (handled per your tax settings)

## Tips for Getting It Right

- **Set currency before your first order.** After that it is locked.
- **Check local tax requirements.** Many regions require you to collect and remit tax on digital services.
- **Test checkout** after changing tax settings to make sure prices display correctly.
- **Keep it simple.** If you only serve one region, a single flat tax rate works fine.

## Related Docs

- [Commission System](../earnings-wallet/commission-system.md) -- How earnings are split
- [Standalone Mode](standalone-mode.md) -- Built-in checkout settings
- [WooCommerce Checkout](woocommerce-checkout.md) **[PRO]** -- WooCommerce integration
- [Stripe Payments](stripe-payments.md) -- Card payment setup
