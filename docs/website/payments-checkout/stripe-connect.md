# Stripe Connect Split Payments [PRO]

Stripe Connect pays vendors their share automatically at checkout. No manual
payouts, no withdrawal queue, no money sitting in your account waiting to be
forwarded.

It uses **Stripe Connect Express**: each vendor completes a short Stripe-hosted
onboarding to connect their bank account. Stripe handles their identity and
compliance checks, so you never collect or store vendor bank details.

![The Stripe Connect card on the Payment gateways tab](../images/settings-stripe-connect.webp)

## How it works

1. You enable Stripe Connect once, using the Stripe keys you already configured.
2. Each vendor connects their own Stripe account from their dashboard.
3. When a buyer pays, Stripe splits the charge: your platform fee stays with you, the remainder goes straight to the vendor's Stripe account.
4. Stripe pays the vendor out on their own Stripe payout schedule.

## Setup

**No extra API keys are needed.** Stripe Connect uses the same platform keys
already set up for Stripe payments -- there is nothing new to paste.

1. Switch on Connect in your [Stripe Dashboard](https://dashboard.stripe.com/connect). Until you do, vendors who press **Connect with Stripe** are told that setup could not start. Try the button yourself as an administrator to read Stripe's own reason.
2. In WordPress, go to **Sell Services > Settings > Payment gateways**.
3. Make sure the **Stripe** card is configured with your keys.
4. Find the **Stripe Connect** card below it and tick **Enable Stripe Connect**.
5. Click **Save Connect settings**.

Stripe Connect needs Stripe checkout switched on, because it pays vendors out of
Stripe charges. While Stripe is off under **Payment methods**, vendors cannot connect
a new account and the Connect card says so. Payouts and refunds on payments already
taken keep working.

**No extra webhook is needed.** Keep the payment webhook from the Stripe card. The
plugin asks Stripe about a vendor's account itself: when the vendor opens their
payout screen, and at checkout while the account is not ready yet.

### Platform fee vs commission

You keep the commission the order already has -- global rate, per-vendor
override, or a tiered rule -- plus any tax. One number governs every way of
paying vendors.

The **Platform Fee (%)** field does not change this. It applies only if a payment
arrives with no known vendor.

See [Commission System](../earnings-wallet/commission-system.md) and
[Tiered Commission Rules](../earnings-wallet/tiered-commission.md).

## Vendor onboarding

Once Connect is enabled, vendors see a **Connect with Stripe** option in their
dashboard. Clicking it sends them to Stripe's hosted onboarding, where they
supply their identity and bank details directly to Stripe.

You can watch progress under the **Connected vendor accounts** table on the
Connect settings screen, which lists each vendor's Stripe account, status,
whether charges and payouts are enabled, country, and connection date.

| Status | What it means |
|--------|--------------|
| **Active** | Fully onboarded. Charges split to this vendor. |
| **Pending** | Onboarding started but not finished. Stripe is still waiting on information. |
| **Restricted** | Stripe needs more information, or has limited the account. The vendor must resolve it in Stripe. |
| **Inactive** | Not connected, or disconnected. |
| **Must connect again** | The store uses live keys and this account was connected in test mode, or Stripe no longer knows it. |
| **Not used in test mode** | A live account while the store is in test mode. It is kept, and works again when test mode is off. |

A vendor is only paid through Connect when their account is active and payouts
are enabled. Until then they fall back to the standard ledger.

## Going live after testing

Stripe keeps test and live accounts apart. When you turn off **Test mode** and
save your live keys, vendors who connected while you were testing see **Connect
with Stripe** again and complete the setup once more. Until they do, buyers can
still pay by card: the whole payment comes to you and the vendor's share goes to
their wallet.

## Vendors who do not connect

**Orders still work.** Nothing blocks a sale because a vendor has not onboarded.
Unconnected vendors accrue earnings in the standard wallet ledger and request
withdrawals manually, exactly as they would without Pro.

This means you can turn Connect on for a live marketplace without a migration
window -- vendors move over as they get round to it.

## Refunds

A refund reverses the vendor's earnings and your platform fee proportionally.

Crucially, the ledger only reverses **when Stripe actually reclaimed the money**
from the connected account. If Stripe could not pull it back, the reversal
becomes debt that nets against the vendor's next earnings instead. This is what
stops a vendor being effectively paid twice for a refunded order.

See [Paying Your Vendors](../earnings-wallet/vendor-payouts.md) for how debt
netting works across every rail.

## Things to know

- **Connect is per-vendor, not per-order.** You cannot route one order through Connect and another manually for the same connected vendor.
- **Stripe controls payout timing** to the vendor once the money is in their account. Their Stripe payout schedule applies, not yours.
- **Disconnecting** a vendor stops future splits. Earnings already transferred stay with them; anything still owed remains on your ledger.
- **Test with Stripe test keys first.** Connect onboarding has a full test mode with prefilled test data.

## Troubleshooting

| Problem | Cause |
|---------|-------|
| Vendors see no "Connect with Stripe" option | Connect is not enabled, or the Pro license is inactive. |
| Charges are not splitting | The vendor's account is Pending or Restricted, so they are not eligible yet. |
| Vendor is told "Stripe could not start the setup" | Usually Connect is not switched on in your Stripe account, or Stripe does not allow it for your country. |
| Account stuck on Pending | Stripe is waiting on the vendor. They must finish onboarding in Stripe. |
| Refund did not reverse earnings | Stripe could not reclaim the funds -- check for debt netted against future earnings. |

## Related

- [Stripe Direct Payments](stripe-payments.md)
- [Paying Your Vendors](../earnings-wallet/vendor-payouts.md)
- [Commission System](../earnings-wallet/commission-system.md)
- [License Activation](../getting-started/pro-license.md)
