# Payments and Payouts Problems

Fixes for payment methods that do not appear, payments that do not complete, and vendor withdrawals.

## A payment method is missing at checkout

When you save payment keys, they are checked with the provider. If the check fails you see "These keys could not be checked ..., so buyers do not see it at checkout yet. Save again to retry." Check you pasted the right keys for the mode you chose (test or live), then save again.

To clear a saved key, tick **Remove** beside it and save.

## "Payment failed. Please try again."

The provider declined the payment, usually because of the card. The buyer can try another card. No order is marked paid and nothing is charged.

## Test payments are refunded by themselves

Another site that shares your Stripe account is running a version older than 1.8.0. See [Stripe Payments](../payments-checkout/stripe-payments.md).

## A vendor cannot request a withdrawal

- "Minimum withdrawal amount is ...": the request is below the minimum set in **Sell Services > Settings > Payouts**.
- "Insufficient balance for this withdrawal.": the vendor asked for more than their available balance. Earnings from orders still in their clearing period are not available yet.
- A suspended vendor cannot request a withdrawal unless you tick **Let suspended vendors view their earnings and request withdrawals** in **Vendor settings**.

## A withdrawal cannot be cancelled

Only a pending withdrawal can be cancelled. Once you approve or pay it, it is processed. Automatic withdrawals cannot be cancelled by the vendor.

## A vendor's plan payment failed **[PRO]**

The vendor gets an email and a notification asking them to update their card, and site admins get a notice. Stripe retries the payment, and the plan stays active while it does. The vendor updates their card from their **Subscription** page. See [Vendor Subscription Plans](../vendor-system/vendor-subscription-plans.md).

## Related

- [Stripe Payments](../payments-checkout/stripe-payments.md)
- [Withdrawals](../earnings-wallet/withdrawals.md)
- [Tax and Checkout Problems](02-tax-and-checkout.md)
