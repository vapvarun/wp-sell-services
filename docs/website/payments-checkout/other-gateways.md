# PayPal, Razorpay, and Offline Payments

Beyond Stripe, WP Sell Services supports PayPal, Razorpay, and offline bank transfers so you can offer the payment methods your buyers prefer.

![Payment gateway settings](../images/settings-payment-gateways.webp)

## PayPal

PayPal lets buyers pay with their PayPal balance, linked bank account, or credit/debit card -- even without a PayPal account.

### Setting Up PayPal

1. Create a PayPal Business account at [paypal.com/business](https://paypal.com/business) (if you do not have one)
2. Go to the [PayPal Developer Dashboard](https://developer.paypal.com/dashboard/)
3. Create an app to get your **Client ID** and **Secret**
4. In WordPress, go to **Sell Services > Settings > Payment gateways**
5. Check **Enable PayPal** and paste your credentials
6. Click **Save changes**

### Sandbox (Test) Mode

PayPal provides a full sandbox environment for testing without real money.

1. Go to [PayPal Developer Dashboard](https://developer.paypal.com/dashboard/)
2. Under **Sandbox**, click **Accounts** -- PayPal auto-creates a sandbox business and personal account
3. Click **Apps & Credentials** and make sure **Sandbox** tab is selected (not Live)
4. Create a sandbox app or use the default one
5. Copy the **Client ID** and **Secret** from the sandbox app
6. In WP Sell Services settings, check **Sandbox mode** and paste the sandbox credentials
7. Use the sandbox personal account email to test buyer checkout

**Sandbox test credentials:**
- Login: Use the sandbox personal account from Developer Dashboard
- Any sandbox credit card will work for testing

**To go live:** Switch to the **Live** tab in PayPal Developer Dashboard, create a live app, copy the live credentials, and uncheck Sandbox Mode in WP Sell Services.

**Keeping the secret out of the database:** define `WPSS_PAYPAL_LIVE_CLIENT_SECRET` (and `WPSS_PAYPAL_SANDBOX_CLIENT_SECRET` for testing) in `wp-config.php`. The constant wins over the saved value, its field is locked, and the next save clears the stored copy. The Client ID stays on the settings screen.

### Setting Up PayPal Webhooks

1. In PayPal Developer Dashboard, go to **Webhooks**
2. Add your endpoint: `https://yoursite.com/wpss-payment/paypal/callback`. With Plain permalinks (Settings > Permalinks) the URL is `https://yoursite.com/?wpss_payment_callback=1&wpss_gateway=paypal` instead; the gateway's setup guide always shows the right one for your site.
3. Select events: `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED`, `CUSTOMER.DISPUTE.CREATED` and `CUSTOMER.DISPUTE.RESOLVED`. The two dispute events email you when a buyer opens a chargeback or PayPal claim and mark the order **Chargeback open** until it is resolved; a lost one moves money only through `PAYMENT.CAPTURE.REVERSED`.
4. Save and copy the **Webhook ID** to your WP Sell Services settings

### How Checkout Works

Buyers see a PayPal button on your checkout page. They can:

- Pay with their PayPal balance
- Use a credit or debit card (no PayPal account needed)
- Pay with Venmo (US buyers only)

PayPal's Smart Payment Buttons automatically show the most relevant options for each buyer.

### Invoice Numbers and Shared PayPal Accounts

Every PayPal payment started by your site carries an invoice number that begins
with `WPSS-`, followed by a short code for your site and a unique reference, for
example `WPSS-2dcd2f2eff-AB12CD34EF56`. Buyers see it on their PayPal receipt.

The site code is how your site recognises its own payments. PayPal sends every
event on an account to every site connected to it, so since 1.8.0 a site acts
only on payments whose invoice number carries its own code. A payment made on a
staging copy or a second store that shares your PayPal account cannot mark an
order paid or refunded on this site.

A PayPal payment that was started before you updated to 1.8.0 and not yet
completed has no invoice number. The buyer is asked to pay again; nothing is
charged for the unfinished attempt.

### PayPal Transaction Fees

| Type | Fee |
|------|-----|
| Domestic (US) | 2.9% + $0.30 |
| International | 4.4% + fixed fee (varies by country) |

## Razorpay **[PRO]**

Razorpay is the go-to payment gateway for marketplaces serving buyers in India. It supports UPI, cards, net banking, and mobile wallets.

### Setting Up Razorpay

1. Create a Razorpay account at [razorpay.com](https://razorpay.com)
2. Complete the KYC process (PAN, GSTIN, bank details)
3. Get your API keys from **Settings > API Keys** in the Razorpay Dashboard
4. In WordPress, go to **Sell Services > Settings > Payment gateways**
5. Check **Enable Razorpay** and enter your Key ID and Key Secret
6. Click **Save changes**

**Keeping the secrets out of the database:** define `WPSS_RAZORPAY_LIVE_KEY_SECRET`, `WPSS_RAZORPAY_TEST_KEY_SECRET` and `WPSS_RAZORPAY_WEBHOOK_SECRET` in `wp-config.php`. Each constant wins over the saved value, its field is locked, and the next save clears the stored copy. The Key IDs stay on the settings screen.

### Test Mode

Razorpay provides test mode keys for development.

1. In Razorpay Dashboard, go to **Settings > API Keys**
2. Switch to **Test Mode** using the toggle
3. Generate test API keys -- they start with `rzp_test_`
4. In WP Sell Services settings, check **Test Mode** and paste the test credentials

**Test payment methods:**
- UPI: Use `success@razorpay` for successful payments, `failure@razorpay` for failures
- Cards: Use Razorpay's [test card numbers](https://razorpay.com/docs/payments/payments/test-card-details/)
- Net Banking: Any test bank option works in test mode

**To go live:** Generate live API keys (start with `rzp_live_`), complete KYC verification, and uncheck Test Mode.

### Razorpay Webhooks

1. In Razorpay Dashboard, go to **Webhooks**
2. Add endpoint: `https://yoursite.com/wpss-payment/razorpay/callback`. With Plain permalinks (Settings > Permalinks) the URL is `https://yoursite.com/?wpss_payment_callback=1&wpss_gateway=razorpay` instead; the gateway's setup guide always shows the right one for your site.
3. Select events: `order.paid`, `payment.failed`, `refund.created`, `payment.dispute.created`, `payment.dispute.won`, `payment.dispute.lost`, `payment.dispute.closed`. An opened dispute emails you and marks the order **Chargeback open**; won or closed clears it; lost also records the refund.
4. Copy the Webhook Secret to your WP Sell Services settings

`order.paid` also creates the order when a buyer pays and closes the page before checkout finishes, so
no buyer is charged without an order. Without the webhook, that buyer has paid and has no order.

Razorpay sends every event on an account to every site connected to it. Since
1.8.0 your site acts only on Razorpay orders it created itself, so a staging
copy or a second store on the same Razorpay account cannot mark an order paid
here.

### Payment Methods Available

- **UPI:** Google Pay, PhonePe, Paytm, BHIM
- **Cards:** Visa, Mastercard, Amex, RuPay
- **Net Banking:** 50+ Indian banks
- **Wallets:** Paytm, PhonePe, Mobikwik

### Razorpay Transaction Fees

| Method | Fee |
|--------|-----|
| UPI | Free (promotional) |
| Domestic cards | 2% |
| International cards | 3% + GST |
| Net banking | Around 3-10 INR per transaction |

## Offline / Bank Transfer Payments

Offline payments let you accept bank transfers, checks, or any manual payment method. This is useful for high-trust relationships or regions where online payment adoption is low.

### Setting Up Offline Payments

1. Go to **Sell Services > Settings > Payment gateways**
2. Check **Enable Offline Payments**
3. Set a title like "Bank Transfer" or "Pay by Check"
4. In the **Instructions** field, add your payment details (bank name, account number, routing number, etc.)
5. Click **Save changes**

### How It Works

1. Buyer selects offline payment at checkout
2. Order is created with **Pending Payment** status
3. Buyer sees your payment instructions and sends money
4. You check your bank statement and verify the payment
5. In the order, click **Mark as paid**
6. Order moves to **In progress** and the vendor is notified to begin work

Orders waiting for you are counted on the **Sell Services > Dashboard** under Action items as **Payments to confirm**, and on the **Orders** menu item. The card links to the Orders list filtered to those orders.

### When to Use Offline Payments

- Buyers who prefer direct bank transfers
- Phone orders or special arrangements
- Markets where online payment is less common
- High-value orders where buyers want wire transfers

## Using Multiple Gateways at Once

You can enable as many gateways as you like. Buyers will see all enabled options at checkout and choose the one they prefer. There is no limit on how many gateways you run simultaneously.

## Gateway Comparison

| | PayPal | Razorpay **[PRO]** | Offline |
|---|--------|---------|---------|
| Instant payment | Yes | Yes | No (manual confirmation) |
| Auto-confirmation | Yes | Yes | No |
| Refunds | Automatic | Automatic | Manual |
| Best for | Global buyers | India | High-trust / manual |
| Transaction fees | 2.9-4.4% | 0-3% | None |

## Test Gateway

WP Sell Services includes a built-in **Test gateway** for developers. It auto-completes payments instantly -- no external accounts, API keys, or webhooks needed.

### When the Test Gateway Appears

It appears in two cases:

- **Demo payments on a new store.** Until the store has taken or can take real money, a store with no payment method set up offers the Test Gateway so you can try the whole buying flow. A notice says demo payments are on, with a **Turn demo payments off** link.
- **Developer sites.** With `WP_DEBUG` on, you can enable it from its settings at any time.

Demo payments switch off for good the first time the store is live: a gateway such as Stripe, PayPal or Razorpay is turned on with its keys, or a real (non-test) order exists. They do not come back if you later turn every method off, for example to rotate keys; checkout then shows that no payment method is available. Offline payments, which are on from installation, do not count on a new store until you save their settings. Once you do, the Test Gateway leaves checkout.

### How It Works

1. Buyer selects "Test gateway" at checkout
2. Clicks "Pay" -- no card details needed
3. Payment is instantly marked as successful
4. Order is created and moved to "Pending Requirements"
5. A test transaction ID is generated (`test_` prefix)

### When to Use It

- **Plugin development** -- test the full order lifecycle without setting up Stripe/PayPal
- **Theme development** -- test checkout page styling and flow
- **QA testing** -- rapid order creation for testing requirements, delivery, disputes
- **Demo sites** -- showcase the marketplace without real payment credentials

**Important:** On a live store the Test Gateway is available only with `WP_DEBUG` on. Never leave `WP_DEBUG` on in production.

## Troubleshooting

| Problem | Solution |
|---------|----------|
| PayPal button not appearing | Ensure your PayPal Client ID is correct and the app is approved. Check browser console for JavaScript errors. |
| PayPal webhook not received | Verify webhook URL is `https://yoursite.com/wpss-payment/paypal/callback`. PayPal requires HTTPS for webhooks. |
| Razorpay "Bad Request" error | Check that Key ID and Key Secret match the same mode (test or live). |
| Razorpay webhook failing | Verify the Webhook Secret matches. Razorpay webhooks require the exact URL with no trailing slash changes. |
| Offline payment order stuck at "Pending" | Admin must manually confirm payment in Sell Services > Orders > click "Confirm Payment". |
| Test Gateway not showing | Enable `WP_DEBUG` in wp-config.php. The Test Gateway is hidden on production sites. |
| Gateway not appearing at checkout | Go to Settings > Payment gateways and verify the gateway is checked as "Enabled". |
| Currency not supported | Check your gateway's supported currencies. Some gateways (Razorpay) only support certain currencies. |
| "This payment was not made on this site" | The payment was started on a different site that shares the gateway account, or (PayPal) before the site was updated to 1.8.0. Ask the buyer to start the payment again on this site. |

## Related Docs

- [Stripe Payments](stripe-payments.md) -- Card payments with Stripe
- [Standalone Mode](standalone-mode.md) -- Built-in checkout system
- [Currency and Tax](currency-tax-config.md) -- Financial settings
