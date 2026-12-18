# FAQ

Answers to the most common questions about WP Sell Services, plus solutions for issues you might run into.

---

## Frequently Asked Questions

### Do I need WooCommerce to use this plugin?

No. WP Sell Services works completely standalone with its own built-in checkout, Stripe, PayPal, and Offline payment support. You do not need WooCommerce or any other e-commerce plugin. The Pro version optionally adds WooCommerce as an alternative checkout platform. EDD and FluentCart are in beta and off by default.

### How do I change the commission rate?

Go to **Sell Services > Settings > Commission & tax** and set a platform-wide percentage (0-50%, default 10%). Per-vendor rates are also included free -- open a vendor under **Sell Services > Vendors** and give them their own rate, which overrides the global one. Pro adds **tiered** rules on top: rates that resolve automatically by category, vendor level, or sales volume.

### Can vendors set their own prices?

Yes. Each service has its own pricing packages (Basic, Standard, Premium), and vendors set the prices for each tier. You control the commission the platform takes, but vendors decide what they charge.

### What happens if a vendor does not deliver on time?

Late orders are flagged in the system. Buyers can open a dispute, request a cancellation, or wait for the vendor to deliver. The dispute system lets both parties present their case, and an admin can step in to mediate and resolve the issue (including issuing refunds).

### Is the marketplace mobile-friendly?

Yes. All frontend pages -- service listings, dashboards, order management, messaging -- are fully responsive and work on phones and tablets. The plugin also includes a full REST API, making it ready for native mobile app development.

### Can I white-label the plugin?

**[PRO]** Yes, with the Pro version. You can rebrand the entire marketplace: custom platform name, logo, colors, and email branding. The "WP Sell Services" name does not appear anywhere your users can see it.

### How do vendors get paid?

Vendors accumulate earnings as their orders are completed. They can request a withdrawal from their dashboard, and the admin approves and processes the payout. **[PRO]** With Pro, you can also set up automatic payouts via PayPal or Stripe Connect so vendors get paid without manual intervention.

### Can buyers request custom work?

Yes. The Buyer Requests feature lets buyers post detailed project descriptions with budgets and timelines. Vendors browse these requests and submit proposals. When a buyer accepts a proposal, an order is created automatically.

### What payment gateways are supported?

The free version includes Stripe, PayPal, and Offline (manual) payment gateways, all built into the standalone checkout. **[PRO]** The Pro version adds Razorpay and integrates with the payment gateways of WooCommerce (EDD and FluentCart are in beta and off by default).

### Can I run multiple marketplaces on a multisite network?

Yes. WP Sell Services works on WordPress multisite. Each site in the network runs its own independent marketplace.

---

## Something not working?

Fixes for common problems are in Troubleshooting:

- [Store Setup Problems](../troubleshooting/01-store-setup.md)
- [Tax and Checkout Problems](../troubleshooting/02-tax-and-checkout.md)
- [Payments and Payouts Problems](../troubleshooting/03-payments-and-payouts.md)

## Getting Help

**Enable debug mode** for troubleshooting: Go to **Sell Services > Settings > System** and enable Debug Mode. Check `wp-content/debug.log` for detailed error messages.

**Have your details ready** when contacting support:
- WordPress version and PHP version
- WP Sell Services version
- Active theme name
- List of active plugins
- Error messages from the debug log
- Steps to reproduce the issue

**Support channels:**
- **Free version** -- open a ticket at [wbcomdesigns.com/support](https://wbcomdesigns.com/support/)
- **Pro version** -- the same form, with priority handling on an active licence
