# Processing Withdrawals

When vendors request payouts, their requests land in your withdrawal queue. Here is how to review, approve, and complete them.

![Withdrawal Approvals](../images/admin-withdrawals-dashboard.webp)

## Where to Find Withdrawal Requests

Go to **Sell Services > Withdrawals** in your WordPress admin. You will see summary cards at the top and a list of all withdrawal requests below. While requests wait for your approval, the Withdrawals menu shows a count, the same number as the **Withdrawals to approve** card on the WP Sell Services Dashboard.

To pay a vendor who has not asked, open the **Balances** tab. See [Paying Your Vendors](../earnings-wallet/vendor-payouts.md).

### Summary Cards

| Card | What It Shows |
|------|-------------|
| **Pending** | Requests waiting for your review, with total amount |
| **Approved** | Requests you have approved but not yet marked complete |
| **Paid** | Successfully paid out, with total amount |
| **Rejected** | Requests you denied |

## The Withdrawal Queue

Each request in the list shows:

- **Vendor name and email** -- who is requesting the payout
- **Amount** -- how much they want to withdraw
- **Method** -- bank transfer or PayPal, plus their account details
- **Status** -- pending, approved, completed, or rejected
- **Date** -- when the request was submitted (and processed date, if applicable)
- **Action buttons** -- approve, reject, or mark complete depending on current status

### Filtering

Click the status tabs above the table to view only pending, approved, completed, or rejected requests. This makes it easy to focus on what needs your attention.

## The Approval Workflow

### Step 1: Review the Request

Click **Approve** on a pending withdrawal. A confirmation popup shows the vendor name, amount, and payment method. You can add an optional message to the vendor.

Every confirmation popup in the plugin opens with **Cancel** selected, so pressing Enter by reflex cancels. This applies to bulk Approve and Mark paid too. Click the action button, or Tab to it, to go ahead.

Before approving, verify:
- The vendor has sufficient available balance
- Payment details look complete and correct
- There are no unresolved disputes on recent orders

### Step 2: Approve

Click **Confirm** in the popup. The request status changes to **Approved** and the vendor receives a notification.

### Step 3: Send Payment

Process the payment outside of WordPress -- send the bank transfer or PayPal payment using the vendor's account details shown in the request.

### Step 4: Mark paid

After you have sent the payment, return to the withdrawal request and click **Mark paid**. Add a note with the transaction reference (e.g., PayPal transaction ID or bank transfer reference). The vendor receives a completion notification.

## Rejecting a Withdrawal

Click **Reject** on any pending or approved request. Enter a reason explaining why (e.g., "Payment details are incomplete -- please update your bank account number and resubmit").

When rejected:
- The funds return to the vendor's available balance (nothing is lost)
- The vendor receives a notification with your reason
- The vendor can fix the issue and submit a new request

## Bulk Processing

For marketplaces with many vendors, the typical weekly workflow looks like this:

1. Filter by **Pending** to see all new requests
2. Review and **Approve** each valid request
3. Process all approved payments in one batch (via PayPal or bank)
4. Return and **Mark paid** for each one, noting the transaction reference

## Auto-Withdrawal Requests

If you have [automated payouts](../earnings-wallet/automated-payouts.md) enabled, system-generated withdrawal requests appear in the same queue with an "Auto" badge. Process them the same way as manual requests.

## Messages to the Vendor

Approve, Mark paid and Reject each have a message field. **The vendor reads what you write there**, so do not use it for private remarks. Good uses:
- Payment transaction IDs or reference numbers
- The reason for a rejection, and what to fix

## Best Practices

- **Process withdrawals promptly** -- aim for 1-3 business days after submission
- **Always add transaction references** when marking complete -- this protects both you and the vendor
- **Check for disputes** before approving -- if a vendor has active disputes, consider waiting until they are resolved
- **Keep rejection reasons clear** -- tell the vendor exactly what to fix so they can resubmit successfully
- **Review withdrawal history** for patterns -- unusually frequent or large requests may warrant a closer look

## Withdrawal Limits

**Minimum withdrawal amount:** Default is $25 (configurable in Settings > Payouts)

**Clearance period:** Earnings must pass the clearance period before they become available for withdrawal. It ships at 0 days (earnings clear immediately); raise it in **Settings > Payouts** if you want a refund buffer

Vendors cannot request more than their available balance, and they cannot have multiple pending requests at the same time.

## Negative Balances

A vendor can end up below zero when a refund or dispute claws back earnings that were already paid out. The balance is carried: nothing is deducted, the vendor cannot request a withdrawal, and new earnings pay the debt down first. The vendor sees a banner on their Earnings page explaining the amount.

![The negative balance notice on the Vendors screen with the Write off form open](../images/admin-write-off.webp)

Vendors in this state are listed in a notice at the top of **WP Sell Services > Vendors**. If you decide the debt will not be recovered, open **Write off** beside the vendor, enter a reason and choose **Write off to zero**. This adds one ledger entry that brings the balance to exactly zero. It is not counted as earnings, so **Total earned** does not change, and a second click does nothing. Developers can do the same with `POST /vendors/{id}/balance/write-off` (administrators only).

## Related Docs

- [Vendor Management](vendor-management.md) -- Managing vendor accounts
- [Commission System](../earnings-wallet/commission-system.md) -- How earnings are calculated
- [Withdrawals](../earnings-wallet/withdrawals.md) -- The vendor-side withdrawal experience
- [Automated Payouts](../earnings-wallet/automated-payouts.md) -- Scheduled auto-withdrawals
