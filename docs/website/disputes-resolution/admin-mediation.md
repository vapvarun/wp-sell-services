# Resolving Disputes (Admin Guide)

As a marketplace admin, you are the neutral mediator when buyers and vendors cannot agree. This guide walks you through how to investigate, decide, and resolve disputes fairly.

## Your Role

When a dispute is opened, it lands on your desk. Your job is to:

- Review the evidence from both sides.
- Investigate the order history and communication.
- Make a fair, well-reasoned decision.
- Apply the resolution (refund, payment release, etc.).
- Communicate the outcome clearly to both parties.

Stay impartial. Base every decision on evidence, not assumptions. Apply your marketplace policies consistently.

![Disputes list](../images/admin-disputes-dashboard.webp)

## Accessing Disputes

Go to **Sell Services > Disputes** to see all disputes on your marketplace. The list shows each dispute's status, order reference, the parties involved, and the date it was opened. While escalated disputes wait for your decision, the Disputes menu shows a count, the same number as the **Disputes waiting on you** card on the WP Sell Services Dashboard.

Click any dispute to view the full details: the reason, description, all submitted evidence, the message thread, and the complete order history.

## The Investigation Process

### Step 1: Read the Order Details

Understand what was purchased. Check the service description, the package the buyer chose, and the price paid.

### Step 2: Review the Requirements

Look at what the buyer submitted as project requirements. This is the agreed-upon scope of work.

### Step 3: Examine the Deliverables

Download and review what the vendor actually delivered. Compare it against the requirements and service description.

### Step 4: Read the Messages

Go through the full conversation between buyer and vendor. Look for evidence of communication attempts, revision requests, and any agreements or promises made.

### Step 5: Evaluate the Evidence

Review all evidence both parties have submitted. Consider:
- Is the evidence relevant to the claim?
- Does the timeline add up?
- Is the evidence consistent with other facts in the order?
- Which party has the stronger case?

![Dispute evidence view](../images/admin-dispute-investigation.webp)

## The Five Resolution Types

When you are ready to resolve the dispute, choose one of these outcomes:

### Full Refund

The buyer receives their full payment back. The vendor gets nothing.

**Use when:**
- The vendor never delivered.
- The delivered work is completely unusable.
- The vendor seriously violated the service terms.
- The work is so far from what was described that it has no value.

**Order status becomes:** Refunded

**On a project paid in phases:** every paid phase is refunded, each on its own payment, the unpaid phases are cancelled and the project becomes Refunded. If one phase cannot be refunded, the dispute stays open and the message names that phase; refunding again returns only what is left. A phase paid through WooCommerce is refunded in WooCommerce first.

### Partial Refund

**On a project paid in phases** this choice is not offered: refund the phase on its own order page (the dispute links to each paid phase), then close the dispute.

The buyer gets back a portion of the payment, and the vendor keeps the rest.

**Use when:**
- Some work was completed but it is incomplete.
- The quality is below what was promised but the work is partially usable.
- Both parties share some fault.
- A compromise is the fairest outcome.

**What happens to the order:** An order that is not finished goes back to the status it had before the dispute. The vendor delivers, the buyer accepts, and the vendor is then paid their share of the rest. The order page keeps showing the refunded amount. To end the order instead, set it to **Completed** after the ruling: the vendor is paid at once. An order that was already completed becomes Partially Refunded.

### Complete Order (Favor Vendor)

No refund is issued. The vendor receives the full payment.

**Use when:**
- The vendor met all requirements.
- The buyer's complaint is unreasonable or outside the original scope.
- The delivered work matches the service description.
- The evidence clearly supports the vendor.

**Order status becomes:** Completed

### In Favor of Buyer

The buyer receives their full payment back and the resolution explicitly sides with the buyer. Similar to a full refund, but the decision is recorded as a buyer-favored outcome for vendor tracking purposes.

**Use when:**
- The evidence clearly supports the buyer's claim.
- The vendor failed to meet obligations despite clear requirements.
- You want the resolution to count toward the vendor's dispute record as a buyer-favored decision.

**Order status becomes:** Refunded

### Mutual Agreement

Both parties have negotiated a solution that works for them. You formalize and enforce whatever they agreed to.

**Use when:**
- The buyer and vendor have already worked out a compromise.
- A custom arrangement fits better than the standard resolution types.
- Neither full refund nor full payment is appropriate.

**Order status becomes:** Completed.

Mutual Agreement does **not** refund the buyer -- it takes the same path as Favor Vendor, so the vendor keeps their earnings. If the compromise involves money going back, choose **Partial refund** and enter the agreed amount instead.

## How to Resolve a Dispute

1. Open the dispute from **Sell Services > Disputes**.
2. Complete your investigation (steps above).
3. Choose a resolution type.
4. Write clear resolution notes explaining your reasoning.
5. If a refund is involved, specify the amount.
6. Submit the resolution.

Both parties are notified of the outcome by email.

**Do not refund again in your payment gateway.** Resolving the dispute settles the money automatically: the buyer is refunded through the gateway that took the payment, and the vendor's earnings are reversed off their wallet in the same step. Refunding a second time in Stripe, PayPal or WooCommerce pays the buyer twice.

If the gateway refund fails, the order still records the refund and the vendor's earnings are still reversed, leaving the vendor in debt against future earnings. Check the order after resolving so you catch a failed gateway call.

## Writing Good Resolution Notes

Your resolution notes should explain your reasoning so both parties understand the decision. Here is an example:

> After reviewing the evidence, I am issuing a 50% partial refund.
>
> The logo design delivered matches the service description. However, the source files promised in the Premium package were not provided, and the delivery was 3 days late. The vendor completed 2 of 3 included revisions.
>
> Resolution: Buyer receives $50 refund (50%). Vendor receives $50 (50%). Order marked as completed.

Compare that with a poor note like "50% refund seems fair" -- which tells neither party anything useful.

## Managing Dispute Status

As you work through a dispute, you can update its status:

| Status | When to Use |
|--------|-------------|
| Open | Just submitted, waiting for the other party to respond |
| Pending Review | Both sides have had their say, you are investigating |
| Escalated | Complex case requiring deeper investigation |
| Resolved | You have made your decision |
| Closed | Everything is finalized |

Add a note each time you change the status to keep a clear paper trail.

## Impact on Vendors

A vendor's dispute history is tracked. Here is how dispute volume typically plays out:

- **1-2 disputes** -- Normal. Most come from misunderstandings.
- **3-5 disputes** -- Worth monitoring. Consider reaching out to the vendor about patterns.
- **5-10 disputes** -- Formal account review recommended.
- **10+ disputes** -- Suspension should be considered.

Multiple disputes that result in buyer-favored resolutions are a strong signal that a vendor may need coaching or removal.

## Tips for Fair Mediation

- **Review all evidence before deciding.** Do not rush to judgment.
- **Stay neutral.** No favorites, no bias.
- **Document everything.** Clear resolution notes protect you and your marketplace.
- **Be consistent.** Apply the same standards to every dispute.
- **Communicate clearly.** Both parties should understand exactly what happened and why.
- **Respond in a timely manner.** Aim to resolve disputes within 7-14 days. Letting them linger frustrates everyone.

## Related Documentation

- [Opening a Dispute](opening-a-dispute.md)
- [Dispute Process](dispute-process.md)
- [Order Lifecycle](../order-management/order-lifecycle.md)
