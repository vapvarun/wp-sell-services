=== WP Sell Services ===
Contributors: wbcomdesigns
Tags: marketplace, freelance, services, standalone, fiverr
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create a complete Fiverr-style service marketplace on WordPress with vendor management, order workflow, and commission system.

== Description ==

WP Sell Services transforms your WordPress site into a production-ready service marketplace where vendors list their services and buyers purchase them through a complete order workflow.

Build a freelance platform, gig marketplace, or service directory with tiered pricing packages, built-in messaging, review system, dispute resolution, and commission-based earnings.

= Complete Marketplace Platform =

**Service Management**

* Multi-step service creation wizard with live preview
* Three-tier pricing packages (Basic, Standard, Premium) with custom pricing and features
* Service add-ons and extras for increased order value
* Image gallery support (up to 4 images in free version)
* Video embeds for service demonstrations
* Custom FAQ section per service
* Service requirements for collecting buyer information
* Category and tag organization

**Order Workflow**

* Complete order lifecycle with 11 distinct statuses
* Requirements collection before work begins
* File delivery system with approval workflow
* Built-in messaging per order with file attachments
* Revision request management
* Deadline extension requests
* Order completion and approval process

**Vendor System**

* Vendor registration and approval workflow
* Vendor level progression (New Vendor, Rising Vendor, Top Rated, Pro Vendor)
* Unified vendor dashboard with earnings overview
* Portfolio showcase for work samples
* Vacation mode for pausing new orders
* Vendor profile with bio, tagline, and social links
* Commission tracking and withdrawal requests

**Buyer Features**

* Post buyer requests for vendors to bid on
* Browse and compare vendor proposals (Fixed vs Milestone contract types)
* Accept multi-phase milestone contracts, paid one phase at a time in order
* Buyer dashboard for order tracking
* Add services to favorites/wishlist
* Optional tipping for exceptional work
* Complete purchase history

**Milestone Contracts & Paid Extensions (1.1.0)**

* Upwork-style milestone contracts on buyer-request orders - each phase unlocks once the one before it is signed off
* Paid extensions on catalog orders for mid-order add-ons
* Mutual exclusion: a single order surfaces milestones OR extensions, never both
* Ad-hoc milestone additions when scope grows mid-contract
* Auto-complete the parent order once every phase is finished (approved, declined or cancelled)
* Phase, tip and extension payments are supported on Standalone and WooCommerce

**Reviews and Ratings**

* 5-star rating system with written reviews
* Multi-criteria ratings (communication, quality, delivery)
* Review moderation queue for admin approval
* Vendor reply to reviews
* Reputation tracking and display

**Dispute Resolution**

* Structured dispute workflow (open, in review, resolved)
* Evidence submission with file attachments
* Admin mediation interface
* Multiple resolution types: full refund, partial refund, revision, mutual agreement
* Dedicated messaging thread per dispute

**Commission and Earnings**

* Global commission rate configuration (0-50%)
* Per-vendor custom commission rates
* Commission-free tipping
* Earnings dashboard with balance tracking
* Withdrawal request system with admin approval
* Automated withdrawal scheduling (weekly, bi-weekly, monthly)
* Configurable minimum withdrawal amount and clearance period

**Standalone Checkout**

* Built-in checkout system - no WooCommerce or other e-commerce plugin required
* Offline payment gateway with admin confirmation workflow
* Free version includes Stripe, PayPal, and Offline gateways. Pro adds Razorpay gateway plus WooCommerce checkout; the EDD and FluentCart rails are beta and cannot take a catalog purchase yet.
* Milestone, tip and extension payments are supported on Standalone and WooCommerce

**Developer Ready**

* 6 Gutenberg blocks (Service Grid, Search, Categories, Featured Services, Vendor Card, Buyer Requests)
* 19 shortcodes for flexible page building
* 21 REST API controllers with 125+ endpoints and full CRUD operations
* 100% REST coverage for all user-facing features - fully mobile-app ready
* Batch endpoint for mobile apps (up to 25 requests in single call)
* Template override system compatible with any theme
* 100+ action and filter hooks
* 17 custom database tables for optimal performance
* PSR-4 autoloading with clean architecture
* WP-CLI commands for bulk operations

**Frontend Display**

* Service archive with category and tag filtering
* Advanced search with autocomplete
* Vendor directory with ratings and reviews
* SEO-optimized service pages with JSON-LD schema markup
* Responsive templates for all devices
* Compatible with Yoast SEO and RankMath

**Notification System**

* 26 email notification types for order events
* In-app notification center
* Customizable email templates
* Email notification preferences per user

= Pro Features =

Upgrade to [WP Sell Services Pro](https://wbcomdesigns.com/downloads/wp-sell-services-pro/) for additional capabilities:

* **E-commerce Platforms**: WooCommerce. Easy Digital Downloads and FluentCart are beta, off by default, and cannot take a catalog purchase yet
* **Additional Payment Gateway**: Razorpay (UPI, cards, netbanking)
* **Tiered Commission Rules**: Category, volume, and seller-level based commission rates
* **White-Label Branding**: Rebrand the entire marketplace with custom name and styling
* **PayPal Mass Payouts**: Automated batch vendor payouts via PayPal
* **Stripe Connect**: Direct vendor payments with Express onboarding
* **Vendor Subscription Plans**: Paid vendor tiers with service limits and feature gating
* **Cloud Storage**: Amazon S3, Google Cloud Storage, DigitalOcean Spaces for file storage
* **Advanced Analytics**: Revenue charts, order analytics, service performance, vendor statistics with CSV/Excel export
* **Expanded Service Limits**: Unlimited gallery images, FAQs, add-ons, and requirements
* **Display Currency**: Show shoppers prices in their own currency while your base currency stays authoritative

= What Makes This Different =

Unlike simple directory plugins, WP Sell Services provides a complete transaction platform with order management, messaging, deliverables, and dispute resolution built-in. You get everything needed to run a professional marketplace from day one.

= Mobile App Ready =

The complete REST API with 23 controllers makes building iOS and Android apps straightforward. The batch endpoint allows mobile apps to execute multiple requests efficiently in a single HTTP call.

= Documentation =

Full documentation at [wbcomdesigns.com/docs/wp-sell-services](https://wbcomdesigns.com/docs/wp-sell-services/) covering every feature, with guides for vendors, buyers, administrators, and developers.

== Installation ==

= Minimum Requirements =

* WordPress 6.4 or higher
* PHP 8.1 or higher
* MySQL 5.7 or higher
* No additional plugins required (standalone checkout included)

= Installation =

1. Download the plugin ZIP from [wbcomdesigns.com](https://wbcomdesigns.com/downloads/wp-sell-services/)
2. Go to **Plugins > Add New > Upload Plugin** and upload the ZIP
3. Click **Install Now** and then **Activate**
4. Complete the **Setup Wizard** to create pages and configure your marketplace

= Manual Installation =

1. Download and extract the plugin ZIP
2. Upload the `wp-sell-services` folder to `/wp-content/plugins/`
3. Activate through the **Plugins** menu in WordPress
4. Complete the **Setup Wizard** to create pages and configure your marketplace

= After Activation =

1. Complete the Setup Wizard (creates pages, configures currency, and imports demo content)
2. Configure commission rates and vendor settings under **WP Sell Services > Settings**
3. Set up service categories
4. Configure email notifications
5. Enable vendor registration or manually create vendor accounts
6. Create your first test service to verify setup

== Frequently Asked Questions ==

= Is WooCommerce required? =

No. WP Sell Services includes a built-in standalone checkout system with Stripe, PayPal, and Offline payment gateways. Your marketplace is fully functional out of the box - service listings, vendor management, order workflow, messaging, reviews, dispute resolution, and checkout all work without any additional plugins. The Pro version adds Razorpay as an additional gateway, plus WooCommerce checkout for sites that prefer it. The EDD and FluentCart rails are beta, off by default, and cannot take a catalog purchase yet.

= Does it work on multisite? =

Yes. Activate it on individual sites, or network-activate it and it installs its tables, roles and pages on every site in the network. Each site keeps its own settings, vendors and orders.

= Does this work with my WordPress theme? =

Yes. WP Sell Services is designed to work with any well-coded WordPress theme. All frontend templates can be overridden by copying them to your theme's `wp-sell-services/` directory for customization.

= Can I run a multi-vendor marketplace? =

Yes. Any registered WordPress user can apply to become a vendor. Administrators control vendor approval, set commission rates (global or per-vendor), manage service moderation, and oversee the entire marketplace.

= How does the commission system work? =

Set a global commission percentage (0-50%) in settings. The commission is calculated and deducted from the vendor's earnings automatically. On a service order that happens when the order completes; on a tip, milestone phase or paid extension it happens as soon as the buyer pays, so that money reaches the vendor's wallet before delivery rather than being held. Vendors can request withdrawals of their available balance. You can also set custom commission rates for individual vendors.

= Can buyers post job requests? =

Yes. Buyers can post project requests with budget range, description, and deadline. Vendors browse these requests and submit custom proposals with pricing and delivery time. Buyers review proposals and accept the one they prefer.

= What payment gateways are supported? =

The free version includes a standalone checkout with Stripe, PayPal, and Offline payment gateways - no e-commerce plugin required. The Pro version adds Razorpay as an additional gateway, plus WooCommerce checkout for sites already using it. The Easy Digital Downloads and FluentCart rails are beta, off by default, and cannot take a catalog purchase yet.

One difference worth knowing: paying a single existing amount (a milestone phase, a tip, a paid extension) is supported on Standalone and WooCommerce. If your marketplace needs milestones, tipping or paid extensions, run it on one of those two.

= How are disputes handled? =

Buyers can open a dispute on any active order. Both parties submit evidence and messages. Administrators review the dispute details and can enforce resolutions including full refund, partial refund, additional revision, or note mutual agreement reached by parties.

= Can vendors pause their services temporarily? =

Yes. Vendors can enable "Vacation Mode" which automatically pauses all their services from accepting new orders while keeping them published. A custom vacation message displays on their profile.

= Does it support multiple currencies? =

Yes. The plugin supports 148 currencies, including USD, EUR, GBP, AUD, CAD, INR, JPY, CNY, BRL, MXN, and ZAR. You configure one primary currency for your marketplace in settings.

= Is it translation ready? =

Yes. All plugin text uses the `wp-sell-services` text domain and can be translated using standard WordPress translation methods, WPML, Polylang, or translation plugins.

= How does the REST API work? =

The plugin provides 21 REST API controllers under `/wp-json/wpss/v1/` covering all marketplace functionality. Authentication works via WordPress cookies, Application Passwords, or JWT tokens. Perfect for building mobile apps or custom integrations.

= Can I customize the email templates? =

Yes. Email templates are located in `templates/emails/` and can be overridden in your theme. The plugin includes 26 email notification types for different order events, and administrators can customize subject lines and content.

= What vendor levels are included? =

Three auto-calculated levels plus one admin-granted: New Vendor (default), Rising Vendor (5+ orders, 4.0+ rating), Top Rated (25+ orders, 4.7+ rating), and Pro Vendor (admin-granted). Levels automatically update based on vendor performance metrics.

== Screenshots ==

1. Service listing page with category filters and search
2. Single service page showing packages, gallery, and reviews
3. Multi-step service creation wizard with live preview
4. Buyer dashboard with active orders and statistics
5. Vendor dashboard showing earnings, orders, and performance
6. Order detail page with messaging and delivery management
7. Buyer requests listing where vendors can submit proposals
8. Admin settings panel for marketplace configuration
9. Admin order management with status transitions and moderation
10. Dispute resolution interface with evidence and admin mediation

== Changelog ==

= 2.1.1 - January 2027 =

* New      - AI assistants can set up the marketplace, find and change its settings, and add or remove demo content, each with a dry run first and a confirmation before anything that cannot be undone.
* Improve  - Demo import runs in short steps, uses titles you can rewrite with the `wbcom_demo_content` filter, and never changes an existing member's account.
* Fix      - Demo messages never send an email, also when message emails are set to wait.
* Fix      - After a partial refund an unfinished order goes on: the seller can deliver, the buyer can accept, and the seller is then paid their share of the rest.
* Fix      - A delivered project phase completes after the auto-complete days when the buyer does not answer, with a reminder the day before. Phases already waiting get the full time again from the update.
* Fix      - Prices that include tax: a buyer who owes none (tax exempt, EU reverse charge, or a country at 0%) pays the price without the tax, shown as "Tax not charged" from the order box to the invoice. Orders already placed keep their amounts.
* Fix      - The order box on a service prices a signed-in buyer with their own country and tax status, the same as checkout.
* Improve  - When tax is added on top, each package says "Plus tax, calculated at checkout."
* Fix      - Seller Card block: choosing a vendor in the editor no longer ends in a critical error.
* Fix      - All blocks look in the editor as they do on the page, icons included, so Columns and Layout show what they do.
* Fix      - Seller Card block: the horizontal layout uses the full width, with the person on one side and the details beside them. On a phone it looks like the vertical card.
* Fix      - Service Search block: the category list is no longer cut off, and the search field keeps one color in dark mode.
* Fix      - A project paid in phases no longer offers Deliver, Request changes or Accept for the whole project, and when it is closed early its unpaid phases are cancelled.
* Fix      - Emails between a buyer and a seller no longer show the other person's email address. "Reply to message" in the contact email opens that conversation, and so does the bell.
* Fix      - A buyer gets an email when a seller answers a question sent with Contact me. It follows the message email setting, delay and online rule.
* Fix      - A partial refund during a dispute leaves the order disputed until the dispute is decided or closed.
* Fix      - A dispute on a project paid in phases can be decided for the buyer: a full refund returns every paid phase and cancels the unpaid ones. It always answered "already refunded in full".
* Fix      - After withdrawing a dispute a member can open a new one on the same order, as the confirmation says. A decided dispute stays final.
* Fix      - The admin page of a project phase shows what the seller delivered and when, not "Nothing delivered yet".
* Fix      - Updating the plugin no longer changes the date at which an old order was refunded, cancelled or disputed.
* Fix      - The dashboard's total orders is the number of orders in the list it opens, unpaid project phases included.
* Fix      - Success messages are green on every theme. A red theme color made them look like errors.
* Fix      - Dashboard pages keep their name in the site menu when no menu is assigned. The item was empty.
* Fix      - An order that goes on after a dispute gives the buyer the full auto-complete days again, not an automatic completion within hours.
* Fix      - Refund of an offline payment: the buyer reads that the money is sent back by hand, not that it is on its way.
* Fix      - The refund of a project phase tells the buyer and the seller.
* Fix      - After a partial refund the seller's "order completed" email names the amount they really get, and both emails show the refund.
* Fix      - A second partial refund: buyer and seller read the amount of this refund and the sum so far. On a completed order no notice was sent at all.
* Improve  - The emails and reminder about a delivered project phase name the phase and the Request changes button, which stops the automatic approval; a chat message does not.
* Improve  - The order screen lists the refund in the financial summary, and a dispute shows what is still at stake.
* Fix      - Stripe Connect: a new card checkout tells the split what each service earns its vendor, so tax and per-service commission stay with the site.
* Fix      - A buyer who creates an account from the sign-in, service, cart or checkout page goes back to what they were buying, not to an empty dashboard.
* Fix      - The vendor sign-up form asks for the tagline and bio after the email is confirmed, not before, when they were lost.
* Fix      - A new vendor who still has to confirm their email is told to open the link, not that the sign-up failed.
* Fix      - Create order: an exact total equal to its add-ons is accepted.
* Fix      - Offline payment: when you have not written payment instructions yet, the order email, the order screen and the dashboard tell you, and the buyer is no longer pointed at details that are not there. Instructions you add later also show on orders already waiting.
* Fix      - Demo reviews are signed by five demo buyers, not by the site owner. Deleting the demo removes them too.
* Fix      - The publish check calls a package by its own name when its price is too low.
* Improve  - Setup wizard: the category step says which categories are already added and where to remove them, and they are easy to read.
* Fix      - A seller can save PayPal or bank details at any time, not only once the balance reaches the minimum withdrawal. "Set up payouts" opens that form.
* Fix      - Create service: a message about something missing goes away as soon as the seller fixes it.
* Fix      - Only administrators see "Upgrade to Pro" in the seller dashboard. Sellers no longer do.
* Fix      - Hints in the order windows are blue in every theme. A red theme color made them look like errors.
* Improve  - "Accept & complete" says that the seller gets paid, that changes end, and how long a dispute stays open. "Mark as paid" says what happens next.
* Fix      - "Pay by another method" shows on an order only when the shop offers another method.
* Fix      - Orders from a buyer request keep the delivery time the seller offered. They got 7 days after the buyer confirmed the brief or asked for a revision.
* Fix      - The "Dispute resolved" email opens the dispute in the reader's dashboard, carries the decision note, and no longer tells the seller a wrong amount.
* Fix      - Withdrawals: a request that the vendor's balance no longer covers says so in the list, before you send money.
* Fix      - The "Dispute opened" and "Dispute escalated" emails take the site owner to the dispute.
* Fix      - A buyer request stays open through its last day. It closed at the start of that day.
* Fix      - Buyer requests no longer show a delivery time the buyer never gave; the seller enters their own in the proposal.
* Fix      - Orders from a buyer request ask the buyer to "Confirm your brief" instead of submitting requirements again.
* Fix      - On phones the proposal window opens above the theme header and below the admin bar.
* Fix      - Post a request: an old error message goes away when the form is sent again.
* Fix      - The site owner's tour explains the action items on the dashboard and uses the words on the screen.
* Fix      - Services list on a phone: the filter drawer opens above the dark layer, so filters can be used.
* Fix      - Buyer requests: "Posted ... ago" is right on sites that do not use UTC.
* Fix      - Orders from a buyer request: the reminder and the vendor's mail speak of confirming the brief, once.
* Fix      - Admin lists of orders, disputes and services to approve: every check box and filter has a label for screen readers.
* Fix      - Settings on a phone: the Stripe permissions table scrolls inside its box, not the whole card.
* Fix      - Projects in phases: the project itself can no longer be delivered and completed with nothing paid. Each phase is paid, delivered and approved on its own.
* Fix      - Projects in phases: a late phase can be delivered, and the project completes after its last phase. Projects that were stuck are repaired once by this update.
* Fix      - Projects in phases: the days of a phase start with its payment, so a seller is not late before the buyer has paid.
* Fix      - Projects in phases: the order page names the next step, and the pay page, order screen and emails name the phase.
* Fix      - Projects in phases: while a dispute is open, no phase is approved automatically and the project does not close.
* Fix      - Projects in phases: a phase refunded in full counts as finished, so the next phase can be paid and the project can close.
* Fix      - Projects in phases: when the buyer asks for changes at the moment a phase is approved, only the first answer counts.
* Fix      - A fixed-price project with an extra phase no longer completes when only the extra phase is approved.
* Fix      - On-time delivery rate: counts the day the seller delivered, not the day the buyer accepted, and is the same number on the vendor page, in REST and for the seller level.
* Fix      - Private offers: the offer form opens as a popup, so the price and the Send offer button are always in reach.
* Fix      - Proposals: a private offer past its end date reads Expired and has its own filter, instead of staying Pending.
* Fix      - Orders: no due date is shown before the work starts, so a paid order that waits for the brief no longer looks late.
* Fix      - Contact vendor popup: the second button says Cancel, and the form is empty again after a message was sent.
* Fix      - Forms: a required field turns red only after it was used, not as soon as the form opens.
* Fix      - Earnings: a finished project in phases no longer adds an empty +0.00 line to the wallet; its phases carry the money.
* Fix      - Dark mode: finished projects and the Edit service button are easy to read, and the contact popup shows its hint in grey.
* Fix      - Forms: the hint text in fields is dark enough to read, in light and dark mode.
* Fix      - Service page on phones: the About the vendor card is as wide as the other cards.
* Fix      - Imported reviews: a date that cannot be read or is in the future is refused with the right format, not saved as today.
* Fix      - Vendor screen: a changed vacation message is saved, and the Earnings tab says that its totals include open orders.
* Fix      - Dashboard tour: every step matches the seller's screens and shows its icon.
* Fix      - Dark mode: white text on green, such as "Published" on My services, is readable.
* Fix      - Manual orders: "View order" opens the order screen in wp-admin, and "Submit requirements" shows only when you are the buyer. Order links on the vendor screen open the order again.
* Fix      - Manual orders: "Admin notes" stay private and show on the order screen. They were posted in the order conversation, where the buyer and the seller could read them.
* Improve  - Withdrawals: the message field says that the seller reads it, and "Approve" says that it sends no money.
* Fix      - Order refund: a negative or unreadable amount is refused instead of refunding the whole order. Leave the field blank for a full refund.
* Fix      - A new store offers demo payments at checkout again. The Offline method that is on from installation no longer hides them; saving its settings does.
* Fix      - After paying for a service that asks no questions, the buyer sees their order instead of a broken page.
* Fix      - Choosing a country at checkout keeps the ticked extras in the total, and the order is no longer refused.
* Fix      - Placing the same order from two tabs at once makes one order, not two. If both tabs paid, the second payment is refunded.
* Fix      - Stripe Connect: when Stripe refuses to split a payment, the payment starts without the split and the vendor is paid through the wallet, instead of the checkout failing.
* Fix      - The tip buttons suit the size of the order, so a store in yen or rupiah no longer suggests tips of a few cents.
* Fix      - Tips, proposals, milestones and extensions above the maximum order amount are refused when they are sent. Amounts already agreed can still be accepted and paid.
* Fix      - A tip, milestone or extension on an order in another currency is rounded in that order's currency. An amount that rounds to zero, or is too large to store, is refused.
* Fix      - Earnings: money still in its clearance period is no longer counted both as earned and as clearing from open orders. The app's `pending_clearance` changes the same way.
* Fix      - Offline payment checks the minimum and maximum order amount with tax included, like the other payment methods.
* Fix      - The Cart and Checkout pages open in the WordPress editor, and lists of pages load over REST, when WooCommerce or another store takes the payments.
* Fix      - Checkout uses the minimum order amount of 5 shown in Settings > General on a new store. A store that updates and never saved a minimum keeps selling at any price, and Settings shows 0. There is no maximum until you set one: the 10,000 shown before did not suit every currency.
* Fix      - Service categories without a color of their own use your site's color for their icon; they were always blue.
* Fix      - The service search block fills the width it is given.
* Fix      - Service grid block: "No services found." is centered; it sat in the first column.
* Fix      - With BuddyNext active, marketplace buttons, links and tints use the community's color when it differs from the theme's.
* Fix      - PHP warning in the block editor when a permission check passed an object.
* Fix      - Earnings: a vendor whose balance is below zero sees one amount owed. Money in its clearance period pays the debt first; the tile used to add it on top. The app's `available_balance` changes the same way.
* Fix      - A second refund that has to be sent by hand is added to the one still waiting, instead of replacing it.
* Fix      - A project paid in phases shows its total in the Disputes list, the Order completed email, the My orders shortcode, WooCommerce My Account and the app's `formatted_total`; it read $0.00.
* Fix      - Cancellation request email: only the side that has to answer is told to respond. The one who asked gets a View order button.
* Fix      - Setup wizard: a required page that is in the trash or not published can be created again, so the wizard can be finished.
* Fix      - Setup wizard: a commission above 50 is refused with a message, instead of being saved as 50.
* Fix      - Translation: button labels in several dialogs, counts such as "3 add-ons" and a few admin messages can be translated.
* Fix      - Privacy: a seller you suspended or rejected cannot apply again after their personal data is erased. An erased seller also loses the Vendor role.
* Fix      - Setup: with WP-CLI, activating Pro right after the free plugin works.
* Fix      - Milestones: one the owner completed before it was paid now saves its commission when it is marked as paid, so a refund takes back the vendor's share. Milestones already in that state are corrected by the update.
* Fix      - Milestones: one part refunded before the work was approved credits the vendor for the part the buyer kept, not the full amount.
* Fix      - Checkout and the vendor's My Account page: card headings line up with the content below them.
* Fix      - A refunded tip, extra or milestone says Refunded or Partially refunded with the amount, instead of that it was declined or never paid.
* Fix      - Vendor dashboard inside My account: all four figures show on a computer, and card text lines up with its heading.
* Fix      - Order activity names who really completed the order, and lists refunds and other status changes.
* Fix      - Create order: on a phone the buttons after creating an order stay on the screen.
* Fix      - Buyer requests: a vendor whose proposal is declined is no longer told that the buyer chose someone else.
* Fix      - Updater library: the site keeps only the licence details it needs, and details stored by older versions are cleaned.
* Dev      - New action `wpss_stripe_split_refused`.
* Dev      - Abilities are for administrators only and moved to the `wpss` category. Those for buyers and vendors are gone; use the REST API for them.
* Dev      - New filters `wpss_ability_public`, `wpss_ability_settings`, `wpss_ability_describe`, `wbcom_demo_content` and `wpss_create_notification`.
* Dev      - Removed the unused `myaccount/service-orders.php` template and its `wpss_service_orders_before` and `wpss_service_orders_after` hooks. Nothing loaded it.
* Dev      - `wp wpss api:shapes` takes `--as` instead of `--user`, which WP-CLI kept for itself.
* Compat   - Install together with WP Sell Services Pro 2.1.1.

= 2.1.0 - December 2026 =

Full tax support: rates by country and state, invoices, a tax report, exempt buyers and the EU reverse charge.

* New      - Tax rates by country and state, with several taxes per rate (GST and PST, or a compound tax such as QST), set on the Tax tab with your business details and tax number.
* New      - Checkout tax follows the buyer's billing address as they type it, and the buyer is charged exactly the total shown.
* New      - Every paid sale gets a numbered invoice (INV-0001, your prefix) that prints both tax numbers and each tax on its own line, and the owner can correct the buyer's details, which marks it Revised.
* New      - Sell Services > Tax report totals tax by place and rate for any period, nets refunds, lists untaxed sales, and exports a CSV line per sale and refund.
* New      - Tax-exempt buyers, set by the owner on the user profile, pay no tax and their orders say why.
* New      - EU reverse charge: a business buyer in another EU country with a VAT number that passes the format check and VIES pays no VAT, and the order records the check.
* New      - A shared Billing details section on the user profile, with the buyer's company and tax number, and the billing data included in WordPress personal data export and erasure.
* New      - Every saved payment secret has a Remove box: tick it and save to clear the key.
* New      - Admins can approve, reject, suspend or reactivate a vendor over the REST API (POST /wpss/v1/vendors/{id}/status), with the same emails and audit entry as the Vendors screen.
* New      - AI agents get one ability per outcome, such as start, deliver, complete or cancel an order, answer requirements, handle milestones and disputes, and approve services, and none of them moves money.
* New      - Suggested privacy policy text under Settings > Privacy > Policy guide, covering billing details, the VIES VAT check, payment providers and what erasure keeps.
* Improve  - On the Withdrawals screen, Reject is styled as a destructive action and spaced apart from the primary action.
* Improve  - Block styles and scripts load only on pages that show a marketplace block or a shortcode that draws one, not on every page.
* Improve  - Each order freezes its tax place, rates and buyer details, so its page, emails, invoice and API show the same tax, and milestones, extensions and tips reuse them.
* Improve  - A refund gives back its share of each tax, and the parts always add up to exactly the tax collected.
* Improve  - New Stripe, PayPal and Razorpay keys are checked with the processor when you save them, and keys it refuses or cannot confirm stay off checkout until a save passes.
* Improve  - Analytics revenue, the tax report and invoices leave test sales out, while vendor earnings still count them so a test order can be walked to a payout.
* Improve  - Order exports and the vendor sales CSV include the tax, and Kuwaiti dinar tax rounds to the 10-fils step.
* Improve  - The profile State field is a list wherever the country's states are known.
* Fix      - With an SEO plugin active, a service checkout and a vendor profile no longer show a blog post's title and schema; both now open as their own page.
* Fix      - With or without an SEO plugin, each dashboard tab is named for its section (My orders, Favorites), and a Post a request page keeps its own title.
* Fix      - The tax rates table uses the full width: state names show in full, each tax sits on one line, and it says when tax is off.
* Fix      - On a phone, a long dashboard page title wraps instead of being cut (Earnings & payouts).
* Fix      - Cancelling with the reason "Other" asks for the details, so the other side and the admin know why.
* Fix      - A dispute a vendor opens by declining a cancellation shows the buyer's reason and details.
* Fix      - The [wpss_vendor_profile] shortcode no longer prints a second page when a page builder or a block template renders it.
* Fix      - Opening someone else's order shows a link back to your own orders.
* Fix      - Older requirement files are named in the personal data export.
* Fix      - Ability lists (orders, favorites, buyer requests, proposals, earnings history) return an empty list, not an empty object, when there is nothing to show.
* Fix      - A vendor on vacation keeps their service pages indexed and in the sitemap; only ordering pauses. Suspended, banned and rejected vendors are still removed.
* Fix      - A withdrawal stores the amount in whole cents, so a request a fraction over the balance can no longer leave the vendor owing.
* Fix      - A partial refund before completion keeps the commission split the order locked at payment, including a filtered commission base.
* Fix      - The REST earnings summary includes pending_clearance, the "Clearing from open orders" figure the dashboard shows.
* Fix      - The vendor's portfolio preview in the dashboard shows every image of a project, the same view buyers get on the profile, and has no arrows to nowhere.
* Fix      - The Messages item in the dashboard sidebar shows the unread message count, like Notifications.
* Fix      - The service wizard placed with its shortcode works on block themes such as Twenty Twenty-Five, which had broken its checklist and error box with script errors.
* Fix      - The vendor profile shortcode on a block theme no longer prints a second copy of the page footer scripts into the content, which caused script errors in the browser console.
* Fix      - The sign-in and sign-up shortcodes for a member already signed in, and the order details shortcode without an order, now show a button into the dashboard instead of a bare message.
* Fix      - Category cards keep their left border; only a featured category gets the coloured accent edge.
* Fix      - The favorites count after adding or removing a favorite counts only services the member can see, so the dashboard header no longer includes pending or deleted ones.
* Fix      - The wpss/browse-services ability filters by category: it takes the category ID or slug the route expects instead of a number the route refused.
* Fix      - An exact manual-order total now carries the buyer's tax inside it, and its milestones and extensions are taxed on top as on any order.
* Fix      - Offline and every pay-later method refuse to place an order at a total the buyer was not shown, and a refused payment shows the new total.
* Fix      - A buyer whose service needs no requirements gets the paid-order receipt straight away.
* Fix      - Writes to one order setting no longer rewrite the whole order record, so none can erase an invoice number or a refund's tax.
* Fix      - A Stripe split order is offset in the vendor's wallet once, and a refund Stripe reclaimed from the vendor no longer debits the wallet too.
* Fix      - A flat or category commission rule applies to the service order and the category's children, not again to tips, extensions or milestones.
* Fix      - A PayPal payout that came back no longer counts as earnings.
* Fix      - Sample-data orders no longer switch demo payments off for good, and an update never publishes a page or replaces an owner's unpublished one.
* Fix      - Offline tip emails and order pages talk about a tip, and the orders-in-queue count uses the vendor's active orders.
* Fix      - The refund box shows the remaining amount rounded to the currency.
* Fix      - Cancelling an order after a partial refund refunds only what is still paid, and a second refund for more than is left is refused.
* Fix      - A dispute ruling refunds and records what was left on the order, and the buyer's dispute card names the amount.
* Fix      - A vendor can withdraw exactly the balance the dashboard shows.
* Fix      - The order page, admin order screen, sales history, REST and orders CSV show the same vendor earnings after a refund made before the vendor was paid.
* Fix      - A retried earnings credit after a partial refund no longer reduces the vendor's share twice.
* Fix      - Order emails show the discount the order page and invoice show.
* Fix      - An invoice printed or saved as PDF from a browser in dark mode keeps its labels dark on white, so they stay readable.
* Fix      - Balances, the order page, private offers, the admin refund form and checkout keep a three-decimal (KWD) or zero-decimal (JPY) currency's own decimals.
* Fix      - A milestone contract's paid total counts partial refunds, and a vendor's tips total leaves out refunded and pending tips.
* Fix      - A vendor's average commission rate is worked out on the amount before tax.
* Fix      - Price decimal places follow a currency change made before the first order, so a switch to KWD shows three decimals; places you set yourself are kept.
* Fix      - The order page shows the Discount row before the tax rows, as the invoice and the emails do, and reads "1 review" for a single review.
* Fix      - Earnings and wallet rows name the order by its order number, and the commission they show is on the amount it was taken from.
* Fix      - The admin cancel confirmation says how much goes back to the buyer, or that an unpaid order has nothing to refund.
* Fix      - Payment gateways whose keys were refused or could not be checked say so in the Payment methods status, on the method's card and in the save message, not as Needs setup.
* Fix      - After a partial refund, the platform fee and the vendor's earnings add up to the amount the earning row names; the vendor gets the cent that rounding used to drop.
* Fix      - Deleting a member's account (privacy eraser, WP-CLI or the app) no longer logs out the admin who ran it; only the member's own sessions end.
* Fix      - The audit log row for a plan Stripe would not cancel shows the subscription id, Stripe's reason, and the deleted account's user id.
* Fix      - Paid digital purchases show in the buyer's downloads again, and the abandoned-milestone sweep never cancels a contract milestone, after an order's details were updated.
* Fix      - Each vendor profile gives search engines its own canonical link and title instead of the Vendors page, and theme builders treat profile and single-service checkout pages as real pages; the checkout is kept out of search.
* Fix      - Abilities for AI agents send each REST route the fields it expects: accepting, delivering and cancelling an order, withdrawals, messages, reviews, service and request posting, price filters and unread notifications all work.
* Fix      - Every control on the settings page has its own id, so labels and assistive technology reach the right switch (offline payment proof and real-time updates, and each gateway's webhook secret, shared one).
* Fix      - A vendor no longer sees Contact me on their own service or seller card.
* Fix      - The payment receipt and the admin Billed to card keep a gutter between their text and the card border.
* Fix      - A suspended or unlisted vendor's service page no longer offers a buy button and is kept out of search results and sitemaps.
* Fix      - Every settings field is named by its row title for screen readers, including each payment gateway's keys and fees.
* Fix      - The browser tab on each dashboard page names its section, as the page heading does.
* Fix      - A payment receipt for an approved offline payment shows the bank reference the buyer typed, not an internal id.
* Fix      - The payment reference has one name, Payment reference, on the buyer's receipt, the order page and the admin order screen.
* Fix      - Each payment method panel in settings is named after its method, and screen readers hear whether it is open.
* Fix      - A service page carries one robots tag, through WordPress's own, instead of two.
* Fix      - Contact me is hidden for a suspended, banned or rejected seller, who cannot receive messages, on the service page, the vendor profile and the Seller card.
* Fix      - A cancellation request keeps a reason typed in the buyer's or seller's own words, instead of squashing it into one lowercase word.
* Fix      - The Featured Services block draws the same service card as every other listing, so card hooks, theme overrides, favourites and the Show rating and Show price toggles apply there too.
* Fix      - Featured Services sizes its cards from the block's own width, so a narrow content column shows fewer, readable cards, fewer services fill the row, and the arrows and dots hide when there is nothing to page through.
* Fix      - A card's Featured label and category sit side by side in one row instead of on top of each other.
* Fix      - On a buyer request, the Open until date stays beside its label and wraps in two even lines instead of dropping to a line of its own.
* Fix      - The last page of the Featured Services carousel shows the last full set of cards instead of one card and empty space.
* Fix      - Vendor cards no longer run over the card below on themes without border-box sizing, such as Twenty Twenty-Five.
* Fix      - Service, category and vendor grids, as blocks or shortcodes, size their columns from their own width, so a narrow content column gets fewer, readable cards and category names no longer break mid-word.
* Fix      - Service cards in a row end level with the price at the bottom, and a narrow card wraps its rating and delivery time instead of cutting them off.
* Fix      - A buyer's offline payment receipts are in the personal data export, and erasing the buyer keeps the receipt for the accounts with the payment reference blanked and deletes the uploaded proof file.
* Fix      - Deleting an order's data also removes its payment receipt records, not only their files.
* Fix      - The success tick after posting a buyer request now shows.
* Fix      - Removing a service from the cart updates the order summary total straight away.
* Fix      - The terms line under Place order uses the plugin's small text size on every theme.
* Fix      - An open order page stops checking for new messages once the order is deleted or no longer yours.
* Security - The public checkout quote allows 10 new VAT number checks per 10 minutes per user or IP.
* Dev      - New template vendor/profile-content.php holds the profile body; vendor/profile.php adds the theme header and footer around it.
* Dev      - Every ability is one REST route dispatched one way; wpss/manage-favorites is replaced by wpss/list-favorites, wpss/add-favorite and wpss/remove-favorite.
* Dev      - Admin order totals cache in the object cache instead of transients; the pending moderation count and vendor rating summary read live, so neither writes to wp_options and the rating summary no longer lags an approved or deleted review.
* Dev      - The WordPress 6.4-6.8 fallbacks are removed: the Abilities API and script modules are always present on 6.9.
* Dev      - New wpss_service_card_display() returns a listing's card toggles through the wpss_service_card_display filter; content-service-card.php takes wpss_featured_badge.
* Dev      - wpss_tax_quote() is the one tax formula and wpss_tax_settings() the one reader, shared with the other Wbcom plugins through the wbcom_tax_rules and wbcom_business_details options.
* Dev      - New wpss_order_meta_sql() reads one order meta key in SQL; use it instead of LIKE on the meta text.
* Dev      - New filter wpss_stripe_webhook_retry lets a Stripe webhook listener ask Stripe to resend an event it could not handle yet.
* Dev      - New REST routes GET /orders/tax-report and PATCH /orders/{id}/billing, and new helpers wpss_is_test_sale() and wpss_test_sale_sql().
* Dev      - The notification label and icon registry filter is now wpss_notification_type_registry, so it no longer shares a name with the Settings > Emails list, and the new wpss_notification_type_settings filter lets an add-on map its types to its own checkbox.
* Dev      - New ServiceOrder::get_price_adjustment(), wpss_tax_settings() returns the invoice prefix, and the unused OrderRepository::get_vendor_tip_stats() is removed.
* Dev      - Payment gateways draw their settings table through AbstractPaymentGateway::render_settings_rows(), replacing five private copies.
* Dev      - wpss/manage-orders is replaced by single abilities such as wpss/start-order and wpss/cancel-order.
* Dev      - Inline styles and scripts in the cart, checkout, order, request, message and notification templates moved into enqueued asset files; themes that override those templates should copy the 2.1.0 versions.
* Compat   - Requires WordPress 6.9 or later.
* Compat   - Pro 2.1.0 keeps the tax inside the Stripe Connect application fee. Install both updates together.

= 2.0.0 - November 2026 =

Digital products, private offers, one payment path for every gateway, one store currency, and one look across every screen.

* New      - Digital products: a service type that sells one file buyers download the moment they pay, with versioned uploads, a Downloads page and a record of every download.
* New      - Service types: a vendor chooses fixed price or custom quote in the wizard, and a custom-quote service shows Ask for a quote and Post a request instead of an order button.
* New      - Private offers: a vendor sends one buyer a custom offer from a pre-sale conversation, and the buyer accepts and pays or declines; an accepted offer becomes a normal order at those terms.
* New      - Settings > Features gives every optional feature one on/off switch, also available to apps through GET and POST /modules; your existing choices carry over on upgrade.
* New      - A Payment methods table at the top of Settings > Payment gateways shows each method's status (Ready, Test mode, Needs setup, Off) with an on/off switch, drag ordering and a Manage link, and checkout follows that order.
* New      - Chargebacks: an opened Stripe or PayPal dispute emails the site owner and marks the order "Chargeback open" without moving money, and the mark clears when the dispute closes.
* New      - A lost chargeback is recorded as a refund on the order, and a won one changes nothing.
* New      - A Finish setting up block on the Dashboard lists what is left after the setup wizard.
* New      - A Payments to confirm card on the Dashboard and a bubble on the Orders menu count offline payments waiting for Mark as paid.
* New      - Every owner queue on the Dashboard (vendors awaiting approval, escalated disputes, withdrawals to approve) has a matching menu bubble.
* New      - Buyers get a reminder the day before a delivery auto-completes, and both parties see the auto-complete date on the order and in the Delivery Ready email.
* New      - A developer guide and a sample bank transfer gateway plugin show how to add a payment method.
* Improve  - Every status badge uses one label and one colour per meaning, and the order chips and badges now read the same.
* Improve  - Every date shows in your site's date format, on member pages, admin screens and emails.
* Improve  - Orders, Sales, Buyer Requests, Proposals, My Services and Disputes share one filter row with counts, and Disputes now pages past 50 rows.
* Improve  - Services, Buyer Requests and Vendors share one archive header, with search on Requests and Vendors.
* Improve  - Every admin screen uses one page shell and the WordPress box style for notices, tiles, filters and order panels.
* Improve  - Labels use sentence case and one word per thing, and every settings section saves with Save changes.
* Improve  - Emails use your store colour: the brand colour when set, WooCommerce's colour on the WooCommerce route, otherwise the plugin default.
* Improve  - A buyer who owns a digital product sees You own this with Download first, and All Services shows and filters by how each service is sold.
* Improve  - A rejected or suspended member sees why and how to contact you instead of the Start selling form.
* Improve  - Messages previews the last thing a person wrote, and a finished order with no messages hides the empty conversation panel.
* Improve  - On phones and iPads, Replay tour sits beside Menu, the message header is compact, and buttons and filters are at least 40px tall on touch screens.
* Improve  - One store currency is used everywhere: your symbol position, separators and decimals apply to every price, email and button, and amounts show in the order's own currency.
* Improve  - The store currency locks after the first order, and on a WooCommerce, EDD or FluentCart route the shop sets the currency and its format, shown read-only in settings.
* Improve  - Checkout, the order screens and the app ask what a gateway can do instead of checking its name, so a third-party pay-later gateway gets Mark as paid and the Payments to confirm queue.
* Improve  - Payout methods use one registry, so an add-on can offer its own payout method.
* Improve  - Request briefs and pre-sale contact files use the same private file store as order files, with one access check and one download link.
* Improve  - Files keep their original name on request pages and in the API, and same-named files in one order no longer overwrite each other.
* Improve  - Files too large to upload safely on your server stay on local disk instead of failing a cloud upload, and each cloud file remembers its bucket and region.
* Improve  - A refused requirements upload is reported to the buyer with the file name and reason instead of being dropped.
* Improve  - Checkout links and the webhook URLs in the Stripe and PayPal setup guides work with Plain permalinks.
* Improve  - Payment webhooks still reach their gateway after you switch checkout to WooCommerce, EDD or FluentCart, and a failed settle answers 500 so the provider sends the event again.
* Improve  - Sales Orders for a vendor with no services, an empty catalog and the Payouts clearance field each point to the next step, and Start selling is hidden from visitors while sign-up is off.
* Improve  - The setup wizard has a "Let visitors create accounts" box, and setup health names a mismatch between open vendor registration and closed WordPress sign-up.
* Improve  - The Featured Services carousel follows its Columns setting and no longer moves on its own unless autoplay is turned on.
* Improve  - Buyer request cards offer Send Proposal only to vendors who can send one, and Open until shows the request's closing date on every screen.
* Improve  - The vendor bio reads the same on the Vendor Card, profile page, shortcode and API.
* Improve  - A buyer with an offline-payment order sees View payment instructions in My Orders and keeps the bank details after Offline is turned off.
* Improve  - The welcome tour starts by itself only on the dashboard home, and archive filter columns pin below a sticky theme header.
* Improve  - The docs for the Pro licence, database tables, capabilities, moderation and reviews now match the plugin.
* Fix      - A payment confirms only for the member who paid, priced from what the site stored, so a quantity or add-on purchase is charged the page total.
* Fix      - A payment the buyer already started finishes even if the gateway is switched off or checkout moves to a shop plugin mid-payment.
* Fix      - Stripe amounts in zero- and three-decimal currencies such as JPY, KRW and KWD are read correctly, so those orders are no longer treated as underpaid and refunded.
* Fix      - Two refunds on one order can no longer both go through at the same moment.
* Fix      - A vendor commission is recorded only when the vendor credit lands, in the order's currency.
* Fix      - An admin can no longer mark a withdrawal paid for money a payout method already has in flight.
* Fix      - Demo payments switch off for good once the store is live, so turning a gateway off to rotate keys no longer lets buyers order without paying.
* Fix      - An unknown or switched-off gateway is no longer treated as a manual payment method.
* Fix      - Orders placed through a shop plugin stay with that shop after it is deactivated, and a refund reported twice for one shop order is recorded once.
* Fix      - Reviews: a posted review's stars and text can no longer be changed, and a review with no words is refused with a reason.
* Fix      - A pay link is no longer offered for an order the pay page would refuse, and Back to order on a proposal order opens the order.
* Fix      - Decline on an extension quote works on the extension page.
* Fix      - A FAQ needs both a question and an answer everywhere, and FAQs sent from the app are saved and returned.
* Fix      - Closing a buyer request from the dashboard records it as closed, and the proposal-accepted notice tells the vendor when the order or first milestone still waits for payment.
* Fix      - File cleanup never touches another site's files on shared hosting, and an older file no longer returns 404 after a folder change.
* Fix      - Uninstall with delete data on removes everything, including every plugin capability, and leaves former vendors' accounts usable.
* Fix      - The Settings colour picker no longer jumps the page to General, an empty box no longer shows under completed orders, and bank-instruction links stay readable in dark mode.
* Fix      - On block themes the theme's menu and scripts work on the services archive, single service and buyer request pages.
* Fix      - The service card level badge stays inside the card, wizard gallery icons show after adding or removing an image, and the wizard step bar centres on phones.
* Fix      - Paying for a digital product sends one receipt and a new-sale notice, not work-started and delivery-ready messages.
* Fix      - The wizard no longer publishes a digital product with no file, and digital products no longer claim a one-day delivery time.
* Fix      - Upload hints state the same size limit the upload enforces.
* Fix      - Chargebacks show only to the site owner, and Payments to confirm opens the same orders it counts.
* Fix      - Plugin pages no longer fail on WordPress 6.4 with a block theme, and form fields and dashboard text keep their size on themes with no reset, such as Twenty Twenty-Five.
* Fix      - Importing demo data no longer switches demo payments off for good.
* Fix      - A request order shows the brief once, headed Brief to confirm until the buyer confirms it.
* Fix      - The payment methods table refreshes each gateway card after a change, and the finished order page no longer fails at the tip presets.
* Security - Buyer request briefs are private with unguessable names, and other members can open a request's files only if they can open the request.
* Security - Message routes refuse file records built by the client and keep only the sender's own uploads.
* Dev      - New hooks: wpss_modules, wpss_service_types, wpss_private_offer_fields, wpss_private_offer_sent, wpss_private_offer_accepted, wpss_private_offer_declined, wpss_private_offer_expired, wpss_chargeback_opened, wpss_cloud_upload_max_bytes, wpss_order_needs_requirements and wpss_currency_locked.
* Dev      - Templates changed since 1.9.3 carry @version 2.0.0, so theme overrides of them are reported as outdated.
* Compat   - Aligned with WP Sell Services Pro 2.0.0. Install both updates together.

= 1.9.3 - November 2026 =

Clearer emails, honest publish errors, and a demo that looks like a marketplace.

* New      - Export CSV on the Orders screen downloads the orders matching the current filters, streamed in batches so large stores do not run out of memory.
* New      - A Buyer Cancellation Window (Hours) setting replaces the fixed 24 hours, and the order page says why Request Cancellation is gone once the window or a delivery has closed it. 0 turns the request off.
* New      - A Suspended Vendors and Earnings setting lets suspended vendors see their balance, request withdrawals and update payout details; off by default, and the Suspend dialog says which applies.
* New      - A Vendor Application Questions setting asks applicants what they sell and for a short description on the Start selling panel; the answers fill the vendor profile you review before approving. Off by default.
* New      - A Verify Email Before Selling setting makes members who sign up through the plugin confirm their email with a one-time link before they can become vendors; off by default, and earlier members are not affected.
* New      - A Sign-up Notice setting emails the site admin when someone signs up through the plugin, using WordPress's own New User Registration email; off by default.
* New      - A seller who cannot finish paid work can ask the buyer to cancel from the order page; the buyer accepts (cancelled and refunded) or declines (work continues), both get an email and a notification, and there is no auto-cancel timer on a seller's request.
* Improve  - Rejecting or suspending a vendor asks for an optional reason, shown in their email and notification and kept in the audit log.
* Improve  - An administrator becomes a vendor the first time they create a service or click Start Selling, so the site owner is no longer listed and counted as a vendor by default. Existing vendor profiles are unchanged.
* Improve  - Import Demo Content creates 14 distinct services, each sold by a demo vendor for its category, never by the administrator.
* Improve  - Demo service images can be matched to their category by adding category-named files to the demo media folder.
* Improve  - GET /buyer-requests/{id}/proposals accepts page and per_page and returns X-WP-Total, and still returns up to 50 when not paged.
* Improve  - A new wpss_email_from_address filter sets a plugin-specific sender address, and WooCommerce's sender is used only when WooCommerce is the active store rail, not whenever it is installed.
* Improve  - The sign-in lockout is removed: wrong passwords no longer lock an account on wp-login.php or in the app, so a security plugin or your host owns that. The app login keeps its per-address rate limit, and the wpss_web_login_lock filter is now a deprecated no-op.
* Improve  - When WordPress sign-up is closed, the Log In and Create account pages tell the buyer to contact the site owner and link to Sign in, and the new wpss_signup_closed_message filter lets the store add its own contact details.
* Improve  - On the front-end dashboard an administrator adds their first service in one click, with no confirmation dialog.
* Improve  - Declining a seller's cancellation request asks a plain confirmation instead of the dispute wording.
* Improve  - With "suspended vendors keep money access" on, a suspended vendor still sees Earnings & Payouts in the dashboard menu.
* Improve  - Approve, Reactivate, Reject and Suspend on the Vendors screen each say what will happen in their confirmation.
* Improve  - A dashboard order link that is missing or belongs to someone else shows a short notice above the list instead of silently ignoring it.
* Improve  - Setting an order to Completed or Cancelled on its page asks first and says what happens to the money.
* Improve  - A request's budget reads one way everywhere: a range, a fixed price, or Up to a maximum, and a seller who bids outside it sees a note before sending.
* Improve  - The request deadline is labelled Open until, with a helper that says sellers can send proposals until that date.
* Improve  - A vendor who is reactivated after a suspension is told so, instead of getting the new-vendor welcome.
* Improve  - Demo import spreads the services over the past weeks, and the setup card links to the imported services.
* Improve  - Settings > Payouts warns when the saved wallet provider is not active and balances are held in the Internal Wallet.
* Improve  - A service with one package and nothing to choose (no add-ons, express delivery or quantity) goes from Continue straight to checkout instead of opening an Order Options dialog. A failed add reopens the dialog with the message.
* Improve  - The vendor Wallet tab in wp-admin can be filtered by transaction type and jumped to a page.
* Improve  - With service moderation on, editing an approved live service no longer takes it offline; a new Re-review Live Edits setting under Vendors brings the old behaviour back. New services still wait for approval.
* Improve  - Opening an order conversation marks messages read with one lookup instead of one query per message.
* Improve  - Withdrawal History on the seller dashboard pages through every request, and the vendor Wallet tab in wp-admin pages through the full ledger and shows each row in its own currency.
* Improve  - Bulk Mark as Completed and Mark as Cancelled on Orders ask first, naming the number of orders and the money effect, and skip orders already in that status.
* Fix      - Bulk Mark as Completed / Cancelled now skips orders the workflow does not allow, and disputed orders, and reports them as not moved.
* Fix      - Editing a live service over the REST API with status=publish follows the Re-review setting like every other edit instead of failing on listings with older gaps.
* Fix      - EDD, FluentCart and test-gateway placeholder references are no longer shown as a payment Reference on offline receipts.
* Fix      - Confirm on the order page (Completed, Cancelled, Mark refund sent) and on the role-cleanup, vendor and report forms now submits the form instead of doing nothing.
* Fix      - A backdated order's vendor earning is stamped with the same date as the order and its delivery due date counts from when work started.
* Fix      - A relative date returned from the wpss_order_timestamp filter, such as yesterday, is saved as a real date instead of 0000-00-00.
* Fix      - Service schema reviews now include the review text, and Yoast pages no longer log an undefined property warning.
* Fix      - With Rank Math, the Service name is back in the structured data: the page-title blanking that keeps one heading on service pages no longer reaches the page head.
* Fix      - A dispute ruling for the vendor sends Dispute resolved only, without a second Order completed notice or email.
* Fix      - The bank transfer receipt picker offers the file types the store allows instead of a fixed list.
* Fix      - A refused Assign refund or Retry refund on an order now shows the reason, and Mark refund sent asks before it clears the pending refund.
* Fix      - The setup wizard stays on a step that failed to save and says why, rejects an unsupported currency, will not change the currency once orders exist, and asks before importing demo content.
* Fix      - With vendor registration closed, the site owner can still start selling from the dashboard sidebar, the Become a Vendor page and the REST register route, not only the AJAX button.
* Fix      - When buyer cancellation is closed, the order page writes out why (window passed or work delivered) instead of leaving it in a tooltip.
* Fix      - Re-review Live Edits off now keeps an approved live service published for title edits and add-on changes too.
* Fix      - A service that was already live before moderation was turned on stays live when its vendor edits it.
* Fix      - A suspended vendor no longer sees Send Proposal, Register as Vendor or Start selling prompts that lead nowhere.
* Fix      - A pay link opened while logged out asks the buyer to log in, and the pay page for a proposal order links back to the order.
* Fix      - Withdrawal notices say Paid, Approved or Rejected, and the withdrawal form explains that one is already in progress.
* Fix      - The Moderation menu badge and the dashboard queue no longer count pending services while moderation is off.
* Fix      - A resolved dispute on the admin order screen links as View dispute instead of Open dispute.
* Fix      - A made-up Transaction ID (offline cart checkout or a receipt with no typed reference) is no longer shown to the buyer on the order page or the payment receipt.
* Fix      - With Suspended Vendors and Earnings on, a suspended vendor also reaches the Pro wallet routes the app uses, and no longer sees a Start selling panel on the dashboard.
* Fix      - The missing Terms page notice waits until a gateway with keys is on or the first order exists, instead of showing on every screen of a brand-new site.
* Fix      - The site owner's Add your first service button opens the Create form without making them a listed vendor; the vendor profile is created when they save the first service.
* Fix      - Orders CSV writes the vendor name without HTML entities and labels the platform column platform.
* Fix      - The paging links are 44px tall on a phone, a wallet page past the end shows the last page, and a negative withdrawals page is page 1.
* Fix      - Applying to sell through the REST route before confirming email now says so (403 wpss_email_unverified), and the confirmation link lands on a notice that it worked.
* Fix      - Moving a started order back to Pending Requirements no longer re-sends New Service Order and Order Confirmed; only payment does.
* Fix      - A partial refund notice says the amount instead of a generic status update.
* Fix      - Toast messages sit below the WordPress admin bar on a phone.
* Fix      - The REST requirements answer and a buyer request's created_at are ISO 8601 in UTC, and the setup wizard no longer turns a negative max services into a positive one.
* Fix      - A dispute ruling that refunds money sends the Dispute resolved notice only, not a second refund notice beside it.
* Fix      - Max services per vendor and the Offline gateway auto-cancel hours refuse a negative value and keep what was saved, and clamp a too-large one to the field's limit.
* Fix      - POST /orders/{id}/deliver delivers the files posted with it, and refuses a bad file with a 400 instead of answering 200 and dropping it.
* Fix      - Every CSV export writes plain names, so Diego Smith &amp; Sons reads Diego Smith & Sons in payouts and vendor sales exports.
* Fix      - Dates on Pro REST routes (/wpss-pro/v1) now come back as ISO 8601 UTC, the same as the core routes.
* Fix      - Bulk order and dispute actions now show a result message, including how many could not be changed.
* Fix      - Buyer requests use their own capabilities, so Editors and Authors can no longer edit or delete them; administrators and shop managers keep full access, and the roles update on upgrade.
* Fix      - When the site owner is also the seller, an offline order sends one owner email instead of two, and the wording says offline payment rather than bank transfer.
* Fix      - The order payment details no longer show a Transaction ID the plugin generated itself; an ID the owner typed still shows.
* Fix      - A buyer can no longer pay a milestone phase out of order through the offline or test payment methods.
* Fix      - With disputes switched off in settings, a dispute can no longer be opened through the app or by rejecting a cancellation request.
* Fix      - A proposal that was already accepted, withdrawn or rejected can no longer be rejected again.
* Fix      - A service sold one at a time now enforces that limit at checkout, not only on the service page.
* Fix      - Buying one service with Buy Now no longer empties the rest of the buyer's cart.
* Fix      - Double-clicking Deliver no longer creates two deliveries, and an empty delivery is refused.
* Fix      - Proposals with a zero or negative price are refused.
* Fix      - Order and dashboard conversations open at the newest 50 messages with a Show earlier messages link, instead of loading the whole thread or only the oldest 100.
* Fix      - The Become a Vendor page tells a logged-out visitor sign-up is closed, with a Sign in link, instead of showing a form that always fails when WordPress registration is off.
* Fix      - With vendor registration closed, the site owner can still start selling from the dashboard.
* Fix      - A name typed once on the Create account form is split into first and last name, so checkout no longer shows "Casey Buyer" in First name and "Buyer" in Last name.
* Fix      - The setup wizard suggests the same eight starter categories the plugin creates, so it no longer adds near-duplicates such as Graphic Design beside Graphics & Design.
* Fix      - The Terms page notice says checkout can take payments instead of claiming buyers are paying, and the Open vendor registration label says any member can start selling instead of anyone can register.
* Fix      - Marking an order paid no longer sends buyer and vendor a third "Order status updated" email beside the order confirmation, on every payment rail.
* Fix      - The vendor gets one email when the buyer submits requirements, not a second "Now In Progress" email.
* Fix      - Publishing an incomplete service from the vendor dashboard or the REST API now says what is missing; updating through the REST API answers 400 with the reasons, and creating one returns the draft with the reasons in notices.
* Fix      - Every REST date is ISO 8601 over HTTP, including dispute status notes, and buyer request dates are UTC.
* Fix      - A negative number posted to an Orders & Disputes setting saves as the field minimum instead of its positive value.
* Fix      - Each Save button on the Settings page and the order screen has its own id.
* Fix      - The order number search field and its Search button are the same height on My Orders, Sales and the notifications filter.
* Fix      - The service wizard highlights the step you are on when editing a service, and marks it for screen readers.
* Fix      - Ratings and percentages follow the site's number format, and the proposal price on the admin buyer request screen shows its currency.
* Fix      - Relative times such as "2 hours ago" follow the translation's word order, and the dashboard messages list now says "ago".
* Fix      - Member names in emails, notifications, admin screens and exports all go through one helper, so the wpss_member_display_name filter applies everywhere and a blank display name falls back to the username.
* Fix      - Links to the services, dashboard and become-a-vendor pages follow the pages mapped in Settings, so a trashed or drafted page is no longer linked from emails, the setup wizard or the app, and both Become a vendor buttons lead to the same page.
* Fix      - With Yoast SEO or Rank Math active, a service page carries its service structured data once instead of twice; category, archive and vendor structured data is unchanged.
* Fix      - PayPal checkout and refunds work in Japanese yen, Hungarian forint and New Taiwan dollar, which PayPal takes only as whole amounts, and send three decimals for currencies that have them.
* Fix      - Review moderation shows the whole review, not the first 30 words, so an admin reads it before approving.
* Fix      - A vendor project in the public portfolio opens to show every image, the full description, tags and link, instead of the first image and a short excerpt.
* Fix      - The vendor order page no longer offers "Respond to this review" while the review is still awaiting moderation.
* Fix      - About the vendor on a service page shows the country name instead of its code.
* Fix      - The public vendor profile lists every portfolio item with featured ones first, not only the featured ones; the filter wpss_profile_portfolio_limit sets how many (24 by default).
* Security - A buyer can no longer cancel and refund a disputed or revision-stage order through the legacy cancel AJAX action; it now follows the same pre-delivery rule as the REST route.
* Security - Changing an order's status or refunding from the order screen is administrator-only on every path, so a shop manager can no longer run it through the AJAX action.
* Dev      - New wpss_order_timestamp filter lets an importer or demo installer set the created, paid, started and completed dates on orders it creates. Default behaviour is unchanged.
* Dev      - 27 admin-ajax actions that the plugin and app no longer call are deprecated and log a notice when WP_DEBUG is on; they keep working until the next major release. The list is in the REST API overview.
* Dev      - The developer tools wp wpss scale, test:flow, rest:contract and api:shapes are no longer in the plugin zip; they stay in the source repository.
* Dev      - Removed unused code: the Proposal model (use ProposalService), wpss_sanitize_html(), OrderRepository::update_status(), ServiceOrder::get_status_history() and ServicePackage::get_formatted_price().
* Dev      - ServiceOrder::update() hands a status change to OrderService::update_status(), so the transition rules and status hooks apply on every path.
* Dev      - The wpss_vendor_status_updated action passes the admin's reason as a fourth argument, and wpss_submit_button() accepts an optional button id.

= 1.9.2 - November 2026 =

Payments recorded from outside the plugin, secrets in wp-config.php, and one look on every page.

* New      - POST /orders/{id}/mark-paid lets an administrator's automation record a payment taken outside the plugin, with a developer guide for Flutterwave, Mobile Money and payment links.
* New      - Stripe, PayPal and realtime secrets can be set as wp-config.php constants; the constant wins and its settings field locks.
* New      - Settings > System > Trusted proxies tells the plugin which proxies or CDNs pass on the visitor's real address.
* New      - Placing a bank-transfer order emails the buyer the payment instructions and tells the admin and the seller.
* New      - The site owner is warned when the plugin's background jobs are more than an hour overdue.
* New      - The wpss_gallery_video_first filter opens the service gallery on the video.
* Improve  - Marketplace colours follow the site's theme, and every public page and dashboard form uses one button style.
* Improve  - Pausing a service keeps it listed and stops new orders everywhere.
* Improve  - The Vendors directory looks like the other discovery pages, and each vendor tile leads with the name.
* Improve  - A vendor's level badge, New vendor included, looks the same on service cards, the Vendors directory and the profile.
* Improve  - Filter and toolbar dropdowns size to their content on every theme, and dashboard sections line up on a phone and read in dark mode.
* Improve  - Notification lists page by number on the dashboard, My Account and admin.
* Improve  - The order page lists the tips and extensions paid on top, and shows a Discount or Price adjustment line when the lines do not add up to the total.
* Improve  - A buyer-request order reads as a Project, and accepting a phased proposal sends one project-plan email instead of one per phase.
* Improve  - Order chat picks up a conversation started after the page opened, checks for messages only while the tab is visible, and unread badges refresh without a reload.
* Improve  - Message threads open on the newest message.
* Improve  - Dashboard order counts open an Orders view that shows the same number.
* Improve  - Sales Orders tells a suspended vendor why the menu shrank.
* Improve  - On a store rail, the Payment Gateways tab links to the store's own payment settings.
* Improve  - EDD and FluentCart checkout are labelled beta and off by default everywhere.
* Improve  - Reign shows one navigation on plugin pages.
* Improve  - Category cards show the saved icon, and a service title shows in full on its page.
* Improve  - Licence and update checks use updates.wbcomdesigns.com and fall back to wbcomdesigns.com when it cannot be reached.
* Fix      - Lowest rated and least sold sorts keep unreviewed and unsold services last.
* Fix      - PayPal checkout saves the billing details the buyer typed.
* Fix      - A revision request notifies the vendor once, and each delivery and revision sends one notice.
* Fix      - Completing a phased project no longer tells the vendor that a payment of zero will be released.
* Fix      - An extension quote cannot be paid while its order is disputed or otherwise not active.
* Fix      - A tip, extension or milestone phase no longer takes a review of its own.
* Fix      - On WooCommerce, EDD or FluentCart the order popup quotes what the store charges.
* Fix      - Closing an unpaid sub-order in any way cancels its store order.
* Fix      - Scheduled order sweeps change only the orders whose status they checked.
* Fix      - Long emails are retried after a failure, and long held messages are sent.
* Fix      - Email sent while an order is being saved waits until the save completes.
* Fix      - The extension-paid email shows the new deadline in the vendor's time zone.
* Fix      - Order counters and flags no longer make a member a vendor.
* Fix      - The bank-transfer placement email goes out once per order.
* Fix      - A bank-transfer order with no instructions set tells the buyer the site owner will email them.
* Fix      - Notification emails carry the site name in the subject, like every other email.
* Fix      - Mark as Paid is offered for an unpaid phase, extension or tip with no payment method chosen.
* Fix      - Automatic withdrawals pass the same checks as a vendor's own request.
* Fix      - Vendor order counts refresh when an order is placed or changes status.
* Fix      - Buyer Requests sort and the Filters drawer work on the archive.
* Fix      - The settings page shows validation errors instead of always saying Settings saved.
* Fix      - A ?vendor= link to a member who is not a vendor is kept out of search indexes.
* Security - A service gallery video must be on YouTube or Vimeo, so a page view never contacts a host the vendor chose.
* Security - Every way of saving a service meets the same moderation check, including republishing a draft and editing categories.
* Security - The unused public live search endpoint is removed.
* Security - mark-paid refuses a payment method that names a gateway the plugin runs itself.
* Security - Database lock names carry the site's table prefix, so sites sharing a database server do not block each other.
* Security - Updates for WP Sell Services and Pro are checked against the release signature before they install.
* Dev      - Audit log rows are written only by listeners on documented actions.
* Compat   - Aligned with WP Sell Services Pro 1.9.2. Install both updates together.

= 1.9.1 - October 2026 =

Admins can import reviews for new vendors, and a set of payment, email and review fixes from the 1.9.0 reports.

* New      - Admins can add one review or import a CSV for a vendor's service; imported reviews show an Imported review label, count in ratings and send no email (needs Pro).
* New      - Buyers can add optional Communication, Quality and Value ratings to a review; they show on the review card and are accepted by the REST API. The overall rating is unchanged.
* New      - Vendors can set their own time zone in the profile, and the dates they see follow it.
* New      - A Tax tips setting under Commission and Tax; tips are untaxed unless it is on.
* Improve  - Custom-price manual orders read Custom order instead of a package name and price.
* Improve  - Payment, proposal, milestone and extension emails always send, and the email preferences screen says so.
* Improve  - The vendor profile review list uses the same markup as the service page, and View all reviews loads the next pages from the server.
* Improve  - Vendor and service ratings, the vendor card, REST stats and vendor levels all count the same reviews.
* Improve  - Milestone phases and paid extensions carry VAT like the order they belong to, and every pay page shows the VAT line.
* Improve  - The vendor directory and vendor profiles show a Home and Vendors breadcrumb.
* Improve  - Removed the review Helpful vote: reviews and the vendor rating already say how a vendor did.
* Improve  - Vendors are notified when a buyer requests a revision on a milestone phase, and buyers are told the outcome of a report they filed.
* Improve  - Dispute response reminders show as Dispute response due in the notification center.
* Improve  - The Earnings ledger follows the chosen period, and the cart tax line names the rate like checkout does.
* Improve  - Vendor profiles show the website and edit the social links from the dashboard.
* Improve  - Contact Vendor says which attachments were skipped, and notification and ledger buttons are 44px tall on phones.
* Improve  - Reviews written for an order show a Verified Purchase badge, and the owner is emailed when a service enters the review queue from the dashboard wizard or the REST API.
* Improve  - Orders keep the tax label they were priced with, so renaming the Tax label later does not change past orders.
* Improve  - Resolving a member report, assigning a dispute and changing a member's standing are recorded in the Audit Log.
* Improve  - The service order window shows the VAT line and now shows a refusal, such as a closed account, instead of failing silently.
* Improve  - A banned or suspended member can no longer buy, start a request, send a tip or post a review, and is told why; a banned or suspended seller's services are hidden and cannot be bought.
* Improve  - Accepting a proposal checks both the buyer's and the seller's standing, and any edit to a live service through the REST API goes back to the review queue.
* Improve  - Orders from WooCommerce, EDD and FluentCart start with the package's revisions and deadline, and FluentCart orders are announced to the vendor.
* Improve  - The order REST payload shows the tax inside the total, and Audit Log events carry plain labels.
* Improve  - A new dispute deadline earns the next response reminder.
* Improve  - Creating or updating a service over REST with more items than the plan allows saves the allowed ones and lists the trimmed items in a notices array, instead of failing with an error.
* Improve  - The site admin is emailed when a member files a report or a dispute is opened.
* Improve  - The dashboard Services list marks services waiting for approval as Pending review.
* Improve  - The owner gets at most five report alerts per member per hour; every report is still saved.
* Fix      - CSV exports no longer log a PHP 8.4 deprecation.
* Fix      - Portfolio reordering refuses another vendor's items.
* Fix      - A dispute opener can no longer cancel after escalation, and repeat notices are not sent.
* Fix      - A suspended or restricted vendor's proposal gets the standing message, and requirements can be skipped once.
* Fix      - Declining a milestone phase reads as declined, and extension and dispute assignment notifications have rows and messages.
* Fix      - Seller levels in REST report total earnings from the ledger and no next level for a manually set tier.
* Fix      - The portfolio counter updates after a delete, and a service with no reviews shows no empty Reviews section.
* Fix      - The empty service search state shows its icon.
* Fix      - A suspended vendor can no longer start new pre-sale conversations, and keeps Sales Orders to finish paid work.
* Fix      - Order amount limits and other number settings can no longer be saved below their minimum.
* Fix      - Submitting a milestone phase twice notifies the buyer once, and a paid extension returns a late order to In Progress.
* Fix      - A review held for moderation notifies the vendor only once it is approved.
* Fix      - A stale vendor link shows the vendor list and is kept out of search indexes.
* Fix      - Vendors get one email per tip instead of two.
* Fix      - Dispute escalation emails reach the site admin when no dispute email is set.
* Fix      - Approving or rejecting a service twice no longer emails the vendor twice.
* Fix      - Orders filters are usable on a phone, and the Withdrawals filter and Export button no longer run off the screen.
* Fix      - Withdrawals has a Cancelled tab, so the tab counts add up.
* Fix      - Member since and completed orders read the same everywhere; tips and extensions no longer count as orders.
* Fix      - Updating no longer removes reviews that came from another marketplace; they are kept without an order.
* Fix      - Registering with role vendor through the REST API now creates a vendor.
* Fix      - Offline milestone and tip pages show bank instructions and the receipt upload once.
* Fix      - An offline extra-work payment waiting for confirmation no longer reads Quote declined and shows the bank instructions and receipt upload.
* Fix      - Create Order no longer turns a package order into Custom order, and an order set to Pending Payment is saved unpaid.
* Fix      - The admin contract summary says how many phases are paid (1 of 2) instead of how many the contract has.
* Fix      - Checkout no longer prints unfilled placeholders or every offline method's bank details.
* Fix      - The admin order screen shows the contract total for milestone projects.
* Fix      - An unpaid milestone, tip or extension no longer credits the vendor's wallet when an admin marks the order completed.
* Fix      - The Extra Work and tip cards have inset spacing on mobile.
* Fix      - Publishing from the dashboard, the wizard or the REST API all enforce the vendor's service limit, and the limit shown on the dashboard follows the vendor's plan.
* Fix      - Publishing a pending service from the editor now approves it instead of putting it back in the review queue.
* Fix      - The package editor accepts -1 for unlimited revisions.
* Fix      - Request orders show the request title on the requirements page and in order emails instead of the page the buyer was on.
* Fix      - The service gallery thumbnail strip no longer widens the page on phones, and the Quick Edit refresh in the service list no longer logs a PHP warning.
* Fix      - The withdrawal confirmation stays on screen before the page refreshes.
* Fix      - Select boxes no longer clip their text.
* Fix      - An admin can open a seller's service in the editor from the dashboard, and the editor opens when gallery or package data is stored in an older format.
* Fix      - A failed delete from the dashboard says so instead of reporting success.
* Fix      - Repeating a decision that was already made, such as approving a withdrawal or setting the same status, sends no second email and writes no second Audit Log row.
* Fix      - A payment that cannot be settled now says so, and a second payment arriving at the same moment is handled quietly.
* Fix      - Updating Free before Pro no longer takes the site down: an older Pro is switched off with a notice until it is updated.
* Fix      - Order counts on the seller card, vendor stats, seller levels and earnings leave out tips, milestone phases and extensions, so they match the Vendors screen.
* Fix      - A vendor's response rate can no longer go above 100 percent.
* Fix      - A member who signs up as a vendor sees their vendor permissions at once.
* Fix      - Review stars and icons on the admin vendor detail screen show filled instead of blank.
* Fix      - A dispute ruled for the vendor, or settled by agreement, on an order that was already completed no longer sends the buyer a second Order completed notice.
* Fix      - The total override, commission rate and select-all fields in admin have names for screen readers.
* Fix      - A suspended or rejected vendor can no longer reinstate themselves by applying to sell again.
* Fix      - Offline checkout, new milestone phases, extensions and tips check the standing of both the buyer and the seller.
* Fix      - Posting a review or accepting a proposal while banned or suspended returns the standing message instead of a server error.
* Fix      - A manual order saved with any status after Pending Payment must be marked Paid, so unpaid money is never credited.
* Fix      - Mark as Paid is offered on an unpaid offline tip, milestone phase or extension even after it was set to completed, and credits the vendor once.
* Fix      - Milestone, extension and tip totals and tax round to the currency's decimals.
* Fix      - The waiting for payment confirmation notice still shows after the offline gateway is switched off.
* Fix      - Orders from older versions with no payment status can be marked paid.
* Fix      - A vendor's new service enters the review queue and notifies the owner once, and an admin's own new service is approved at once.
* Fix      - Restoring an order sends no status emails, and a dispute opening sends the owner one email.
* Fix      - A completed order handed back to the vendor keeps its completion date, and a seller level that did not change records nothing.
* Fix      - Editing a review without changes writes no Audit Log row.
* Fix      - The admin vendor detail Reviews tab shows the review text and the service it belongs to.
* Fix      - Imported review dates follow the site time zone.
* Fix      - The tax rate label on the service page can be translated, and the admin Orders filters fit on tablets.
* Security - Vendor stats no longer reveal when a non-vendor account registered.
* Security - A service gallery accepts only images the vendor uploaded.
* Dev      - Updating removes the retired Helpful vote options and cleanup job; the helpful_count column is left in place.
* Dev      - ReviewRepository::rating_stats() is the one rating query, and ReviewService::create_imported() the one door for imported reviews.
* Dev      - Removed unused classes (FAQService, three repositories and the admin viewer data classes).
* Dev      - Removed the unused service and bulk AJAX handlers and ServiceManager::delete; wpss_user_can_edit_service() is the one rule for who may edit a service.
* Dev      - Test scripts clean up the rows they create on any exit, and only those rows.
* Compat   - Aligned with WP Sell Services Pro 1.9.1. Install both updates together.

= 1.9.0 - October 2026 =

Refunds and payments follow the rail that collected the money, negative balances are handled end to end, and every date, button and setting follows one standard.

* New      - Order Again puts a finished order's package and options back in the cart in one click, on every checkout rail.
* New      - Admins can write off a vendor's negative balance, and the REST API reports the balance state.
* New      - Reviews have a Helpful toggle that remembers the vote and refuses a vote on your own review.
* New      - A refused publish explains why, with a notice on the service editor and the list.
* New      - Mark as featured and Remove from featured bulk actions on the Services list.
* New      - Each package tier in the service wizard has its own description field.
* New      - The My Services status tiles filter the list.
* New      - The notification center filters by unread and type, shows an unread badge and clears notifications after 90 days.
* New      - A withdrawal marked as paid sends its own Paid email and notification.
* New      - A rejected withdrawal shows the reason on the vendor's Earnings page and in the rejection email.
* Improve  - Refunds are made by the rail that collected the money; refunding stays admin-only and the wpss_can_refund_order filter opens it per site.
* Improve  - One earned figure: the Sales tile, the profile and the Earnings page all read the ledger.
* Improve  - Paid orders start at once when the service asks for no requirements.
* Improve  - A delivery with a file the site refuses is refused whole and names the file, and the message composer shows a notice for refused attachments.
* Improve  - A cancelled, refunded or declined order can no longer be paid, and a locked milestone phase says when it unlocks.
* Improve  - Cash on delivery orders read Pay on delivery instead of Paid.
* Improve  - Every date goes through one timezone helper and prints its zone on deadlines.
* Improve  - Dark mode, contrast and focus rings are fixed across the dashboard, checkout, settings and order screens.
* Improve  - Email templates resolve through the one template locator, carry a version, and outdated theme overrides are listed.
* Improve  - PayPal caches its access token per credentials and keeps PayPal's own error text.
* Fix      - The order page no longer fatals after a tip.
* Fix      - The buyer no longer gets two Order Completed emails.
* Fix      - Auto-withdrawal keeps to its 1st, 15th or Monday schedule, and negative balances no longer flip to positive.
* Fix      - Hold and resume are admin only, and a suspended vendor can finish paid work but start nothing new.
* Fix      - A Stripe charge that cannot be settled is refunded, and a rail refund already recorded adds nothing twice.
* Fix      - A service blocked from publishing no longer shows the notice to people who cannot edit it.
* Fix      - Admin publish approves a service and Quick Edit stops rewriting moderation.
* Fix      - Learnomy account pages resolve because the plugin no longer claims the /account/ base.
* Fix      - The checkout tax summary follows the priced lines and a blank tax label falls back to Tax.
* Security - Refund assignment is guarded by an atomic lock, PayPal order ids are checked before use, helpful votes count approved reviews only, and refused file names are sanitised.
* Dev      - Payment gateways share one base class and three contract methods, and orders record what was bought product-neutrally.
* Dev      - Release gates date the smoke walk by surface across Free and Pro.
* Compat   - Aligned with WP Sell Services Pro 1.9.0. Install both updates together.

= 1.8.0 - October 2026 =

Payments, refunds and dates made consistent across every checkout path, a rebuilt admin and member dashboard for phones and tablets, and member reporting from the website.

* New      - Members can report a service or a vendor from the service page and the vendor profile, and each report reaches the Member Reports screen.
* New      - Express delivery per package: a vendor can offer a faster turnaround at its own price and delivery time.
* New      - A Log In page with the marketplace's own sign-in form, which every Log in link on the site follows once it is selected under Settings > Pages.
* New      - Vendors can cancel a withdrawal request while it is still pending.
* New      - Buyers can add and remove attachments when editing a request, and vendors see them in the app.
* New      - Pending proposals can be withdrawn by the vendor who sent them.
* New      - The command wp wpss repair:stripe-tax corrects Stripe orders whose tax was counted twice, with a dry run by default.
* New      - The command wp wpss utc-migrate previews and runs the one-time conversion of stored dates to UTC.
* Improve  - Every stored date is now UTC, and dates written by earlier versions are converted once in the background after updating.
* Improve  - Settings are regrouped into one card per concern, with a warning before unsaved changes are lost.
* Improve  - The member dashboard works on phones and tablets, with an off-canvas menu at 1024px and below.
* Improve  - Admin lists for orders, vendors, withdrawals, disputes and moderation hold their layout at tablet width and stack cleanly on phones.
* Improve  - The Orders list has triage tabs, shows payment and due date on each row, and filters by vendor and buyer.
* Improve  - The admin order screen shows the payment, the activity and the money first, using the same blocks as the member order view.
* Improve  - The Audit Log reads in plain language and shows the note entered with a status change.
* Improve  - Every confirmation dialog opens with Cancel selected, so pressing Enter cannot approve a payout or suspend an account by reflex.
* Improve  - The reason and details entered when cancelling an order are shown to the buyer, the vendor and the site owner, and in the Order Cancelled email.
* Improve  - On block themes the member dashboard uses the theme's wide width instead of its reading width.
* Improve  - Order lists show the order number, amount, due date, late badge and next action on each row.
* Improve  - Shortcodes and blocks carry their own styling, so they look the same on a plain page in any theme, including inside a pattern or widget.
* Improve  - Deleting demo content removes the demo vendors as well, from Settings and from the command line alike, and keeps any demo service a buyer has ordered.
* Improve  - Gateway scripts load only on pages where a payment can happen.
* Improve  - The earnings cards on the vendor dashboard stay readable at every screen width.
* Fix      - One payment can pay only one order on every path, including the REST API and gateway webhooks.
* Fix      - A site acts only on Stripe and PayPal payments it started itself, so a staging copy or second store on the same gateway account cannot mark an order paid or refunded.
* Fix      - A buyer who is charged for a service that can no longer be ordered is refunded automatically.
* Fix      - A Stripe payment that reaches the site by webhook before the browser returns creates the order with the correct tax, add-ons and delivery time.
* Fix      - Each gateway refund is counted once, and a full refund reaches the order's paid extensions and tips.
* Fix      - A full refund closes the order's open dispute without moving money a second time.
* Fix      - Commission is taken on the price without tax, in tax-inclusive mode too.
* Fix      - Add-on prices come from the service on every checkout path, never from the checkout request.
* Fix      - Revenue has one definition on every screen: paid orders minus refunds.
* Fix      - A paused or unpublished service cannot be ordered through any route, and is left out of the cart total and the cart count.
* Fix      - Services from a vendor on vacation are left out of the services shortcode, blocks, Related services and live search, as they are in the catalog and search.
* Fix      - A service whose vendor is on vacation can no longer be paid for from a cart, a saved checkout link or the app.
* Fix      - A buyer request that has a proposal can be closed but no longer deleted, and deleting a request from the dashboard moves it to the trash.
* Fix      - Files a buyer attached to a buyer request now show on the order and download, and the requirements API returns them.
* Fix      - Submitting requirements on an order made from a buyer request keeps the request's description and files on the order.
* Fix      - The buyer request API returns the request's deadline and saves a changed one.
* Fix      - Sorting the services shortcode or block by rating, sales or price no longer hides services that have no rating or sales yet.
* Fix      - A refunded order shows no earnings on the vendor's Sales list, and the earnings total says that it includes tips.
* Fix      - Milestone phases are credited when the buyer approves them, and the requirements clock starts at payment.
* Fix      - Auto-complete counts from the latest delivery, and revisions run on their own deadline.
* Fix      - Closing vendor registration applies to logged-out visitors and to every sign-up path.
* Fix      - Guest checkout works with every gateway after the account step.
* Fix      - PayPal tells the buyer what happened when a capture is refused, and returns them to their order.
* Fix      - A file removed from a buyer request is deleted, and files stay on the request once a vendor has sent a proposal.
* Fix      - Deleting demo content no longer removes the site's own empty service categories.
* Fix      - Updating the plugin no longer creates a Log In page or changes how an existing site signs in.
* Fix      - A long transaction ID wraps inside its box on the order summary.
* Fix      - Column headings on the Vendors list line up with their values.
* Security - Batch API requests cannot contain another batch.
* Security - Guest rate limits can no longer be reset with a spoofed address header.
* Security - Public profile and portfolio uploads accept images only, and request attachments require a signed-in member.
* Security - A payment that has already paid an order is no longer refunded when a repeated confirm request for it fails, on Stripe and PayPal.
* Security - The app's pay-an-existing-order route only accepts a payment started by that buyer for that order.
* Security - A buyer request with a proposal, and the files attached to it, can no longer be deleted by the buyer.
* Dev      - New filters and actions are listed in the hook reference, including wpss_enqueue_dashboard_assets for loading dashboard assets where a shortcode is placed outside page content.
* Dev      - REST date fields are ISO 8601 with a +00:00 offset, where about 20 fields previously returned a bare date and time.
* Dev      - GET /cart marks lines that can no longer be bought with unavailable and unavailable_reason.
* Dev      - PUT /buyer-requests/{id} accepts attachments, and two new 409 codes are returned: wpss_payment_already_used and wpss_file_in_use.
* Dev      - Dashboard sections, the order row and the order filters are theme-overridable templates.
* Dev      - The plain-text email templates that nothing loaded were removed.
* Compat   - Aligned with WP Sell Services Pro 1.8.0. Install both updates together.

= 1.7.2 - September 2026 =

Fixes from a QA audit of the vendor and buyer dashboards, plus checkout, cart and service add-on corrections found in pre-release testing.

* New      - Members can withdraw a dispute they opened, or ask a site administrator to review one, from the dispute screen. Both already worked over the API but had no button.
* New      - The notifications list is paginated, so notifications older than the newest 50 can be reached.
* Improve  - The service wizard says when you have added more tags than the limit, instead of accepting them and dropping the extras on save. The limit is filterable.
* Improve  - Remove buttons on wizard extras, FAQs, requirements, deliverables and gallery images are visible and named for screen readers.
* Improve  - The link from Review Moderation opens Settings at the section holding the setting.
* Fix      - A service that is paused or deleted while it sits in a cart stays on the cart screen with a plain reason, is left out of the total, and stops checkout until the buyer removes it. It used to disappear and the total simply shrank, with nothing to explain where the item went.
* Fix      - Checkout refuses to take payment while anything in the cart is no longer for sale, and names what it is. A cart holding one available service and one the vendor had paused was charging for both.
* Fix      - A service that is already live but does not meet the publishing checklist can be edited again through the API. Every edit was being refused, including the one that would have filled in what was missing, while the same edit through the editor or WP-CLI was accepted.
* Fix      - Settings tells the site owner the setup wizard has been completed, instead of reporting a completion date of January 1, 1970 on sites upgraded from a version that recorded it differently.
* Fix      - A vendor and the reviewer can open a service that is waiting for approval. Holding it back correctly hid it from the public and hid it from them too, so the reviewer could not see what they were being asked to approve.
* Fix      - Withdraw and Escalate stay available on a dispute after the other party replies, which is when they matter most.
* Fix      - A long requirement answer can be expanded. The Show more control was being clipped away by the same rule that shortened the text.
* Fix      - Removing a requirement row in the service wizard no longer logs JavaScript errors.
* Fix      - The Reports screen keeps its confirmation step when the plugin menu has been renamed, so Suspend and Close account still ask before they act.
* Fix      - File evidence on a dispute is visible to the site owner. Uploaded files were rendering as empty messages on the admin dispute screen.
* Fix      - Creating or updating a service through the REST API follows the same rules as the wizard: the tag limit, no repeated gallery image, and the checks that decide whether a service is ready to publish. This also covers the Pause and Publish control on the vendor dashboard.
* Fix      - Right-to-left sites get the right stylesheet on the order screens, the order conversation and the vendor dashboard.
* Fix      - An extra with no price is refused instead of being published to buyers as a free add-on.
* Fix      - Mark all as read stays available when the unread notifications are on a later page, and a custom page size can no longer empty the list.
* Fix      - A custom project completes when its last remaining phase is cancelled, instead of staying In Progress with nothing left to do.
* Fix      - The Edit control on checkout underlines on hover again.
* Fix      - Add Image in the service wizard can be reached with a keyboard, wizard messages are announced by screen readers, and the pricing fields are linked to their labels.
* Fix      - The back link on a dispute is styled, and keeps its colour on themes that restyle links inside content.
* Fix      - A brand colour set under White Label now reaches the plugin's own controls on the Vendors screen. Status badges keep their own colours, because green means completed and red means cancelled.
* Fix      - Analytics and sales figures follow the site's timezone. Ranges were built in UTC while orders are recorded in site time, so totals covered the wrong window on any site not set to UTC.
* Fix      - Today is available on the vendor analytics API and on the free Sales tab.
* Fix      - An add-on is charged for when it is the only one selected. Picking just the first add-on on a service showed it on the order but left it out of the amount charged, so the buyer paid the base price and the vendor lost the add-on.
* Fix      - Add-ons created through the API, an import or a migration are saved with the service and shown to buyers. Only the service wizard and the editor were storing them.
* Fix      - An add-on saved with a negative number of extra delivery days is treated as no extra days. It was being stored as that many days later, so an add-on meant to speed delivery up slowed it down.
* Fix      - A service created through the API, an import or a migration is held as a draft until it meets the same publishing checklist the wizard applies, instead of going live incomplete and purchasable.
* Fix      - The service editor no longer tells a site owner that a published service is being held as a draft. It now says the service is live and lists what it is still missing.
* Fix      - A service using only the Basic package can be published. Switched-off Standard and Premium tiers were being validated and their empty fields reported against Basic.
* Fix      - A Standard or Premium tier that is switched on but left empty is refused, on the Pricing step and at Publish.
* Fix      - Services awaiting approval no longer go live when a vendor publishes from the dashboard. Moderation now applies however a service is published, and services already published without approval return to the review queue on upgrade.
* Fix      - A Yes/No requirement offers both answers. It showed only Yes, and when the question was required Yes was the only answer a buyer could give.
* Fix      - A custom project is only marked complete once a phase has actually been delivered. Cancelling every phase marked the order complete and blocked proposing a new one.
* Fix      - The vendor detail screen in wp-admin works when the plugin menu has been renamed. Its tabs previously sat on Loading forever.
* Fix      - The selected order filter stays readable on themes that recolour content links.
* Fix      - The checkout steps appear before the payment form on phones.
* Fix      - Removing a wizard extra no longer logs JavaScript errors.
* Dev      - The REST catalogue's version is taken from the plugin itself rather than a value kept by hand, which had left it a release behind.
* Dev      - The REST catalogue documents the period parameter on the earnings and analytics routes, including every value it accepts. Clients generated from the published document were rejecting valid values.
* Dev      - Removed templates/order/order-confirmation.php, which no rail rendered, along with its stylesheet rules. This retires three actions that only that template fired: wpss_before_order_confirmation, wpss_order_confirmation_details and wpss_after_order_confirmation. A site hooking them was never being called, because the template was never loaded.
* Compat   - Requires WP Sell Services Pro 1.7.2. Install both updates together.

= 1.7.1 - September 2026 =

* New      - Review window setting.
* New      - Vendors get Proposals and Reviews sections in the dashboard, with review replies and declined-proposal status.
* New      - Notifications for review replies, expired requests, dispute escalation and cancellation, withdrawal progress, service moderation decisions and tip receipts, each with an admin toggle.
* New      - Setting to allow vendor-initiated refunds, off by default.
* New      - Vendors opening a dispute now choose from reasons that describe their side: buyer unresponsive, payment or chargeback issue, abusive behaviour, requirements changed after acceptance, or work outside the agreed service.
* Improve  - Upgrading preserves access for people who were already selling, including author-role vendors, and tells the owner who was migrated.
* Improve  - The audit log now records withdrawals, dispute outcomes, vendor status changes, commission changes, moderation decisions, payments and every ledger entry; retention defaults to one year.
* Improve  - Dispute pages show the outcome, refund amount and admin note to both parties; the link after posting a request opens the request list.
* Improve  - The dashboard menu collapses on small screens so content comes first, and the vendor sales list can be filtered by status and searched.
* Improve  - Personal data export now covers disputes, deliveries, requirements, withdrawals, proposals, reports and notifications.
* Improve  - Replaced emoji and text stars with icons, fixed status labels and plural copy, and added accessible names and tab roles on the service page.
* Improve  - The orders API loads a page of orders with a fixed number of queries.
* Improve  - One setup notice tells the owner when a mapped page is missing, no payment method is enabled, or the selected store plugin is inactive; links to unpublished pages are hidden.
* Improve  - Dashboard lists, favourites and the vendor directory are paginated, the vendor directory can be sorted and filtered, admin counts are cached, and new indexes keep review moderation and the vendor directory fast on large sites.
* Improve  - The delete-data setting now says that mapped pages are left in place, and pages the plugin creates are marked so a future release can offer to remove them.
* Improve  - The "What happens next" steps now sit beside the order summary on checkout, where buyers see them before paying rather than after the payment form.
* Improve  - Adding a package, add-on, requirement or FAQ in the service editor opens it ready to fill in, and each row's remove button is visible.
* Improve  - Tipping is now part of Pro. Without Pro, buyers see no tip option and tip records are hidden; a tip a buyer already paid for is still credited to the vendor and still appears in their wallet history.
* Improve  - Dispute emails name whoever actually opened the dispute, and the copy to the admin says which side they were on.
* Improve  - The Open Dispute notice speaks to whoever is reading it, so a vendor is no longer told to settle with the vendor.
* Improve  - Analytics stays in Settings once Pro is active and points to the Analytics screen, instead of disappearing the moment Pro is installed.
* Improve  - A vendor on a paid subscription plan can create up to that plan's service limit rather than the site-wide default.
* Fix      - Refunds made in the PayPal or Razorpay dashboard now update the order and reverse the vendor credit.
* Fix      - A Stripe payment webhook arriving before checkout finishes no longer creates a duplicate order, and cart refunds land on the right order.
* Fix      - Offline and manual gateway refunds are marked as pending manual payment instead of being reported as sent.
* Fix      - Service content limits apply on every save path, and a proposal can only be accepted once.
* Fix      - New orders carry the package's revision count, so buyers can request revisions and vendors see the revision notes.
* Fix      - Deleting a user keeps and anonymises the other party's orders, ledger and reviews instead of deleting them; order files are removed when an order is deleted.
* Fix      - Demo delete removes only demo content.
* Fix      - Every command that writes or deletes data now asks first and refuses on a production site without --force.
* Fix      - Pay buttons for tips, milestones, extensions and proposals are hidden on a store rail that cannot take a single-order payment instead of linking to a page it ignores.
* Fix      - A store rail that cannot take a catalog purchase now says so instead of adding to the cart and looping.
* Fix      - Orders left without requirements now auto-start by default instead of being cancelled after the timeout.
* Fix      - Price decimals and currency position settings are applied; minimum and maximum order amounts are enforced at checkout.
* Fix      - Password reset over REST accepts a username as well as an email, private order files can be downloaded by app clients, and repeated failed logins lock the account temporarily.
* Fix      - Commission is locked when the order is paid, partial refunds can be issued more than once and each reverses the right vendor share, and orders created from proposals are taxed.
* Fix      - Vendor earnings totals are computed from the ledger everywhere, so the profile, earnings page and ledger agree.
* Fix      - Uninstall with delete data now removes scheduled jobs, order files and every plugin user meta.
* Fix      - Usage tracking is no longer switched on without the owner opting in.
* Fix      - Order, payment and moderation emails are never dropped by the message cooldown, review and requirement mails are sent once, and failed sends are logged and retried.
* Fix      - Notification checkboxes control the event named on the label, so turning off cancellation notices no longer silences a different event.
* Fix      - Suspended vendors receive a suspension notice instead of the rejection wording.
* Fix      - Dispute numbers are generated, the vendor profile page carries the vendor's name in its title, and several PHP notices on email and admin pages are gone.
* Fix      - Order requirements use one schema on every surface, so requirement forms show the vendor's questions and REST submissions validate correctly.
* Fix      - The review window filter is honoured by the API as well as the website, and review replies go through one writer.
* Fix      - Vendor detection now requires an approved vendor profile; the author role no longer receives vendor capabilities.
* Fix      - Vendor statistics refresh for every approved vendor, and marketplace search returns only active vendors.
* Fix      - A repeated payment webhook no longer resets a paid order or resends its notifications.
* Fix      - Tax is charged on multi-item cart checkout and on PayPal checkout, matching the single-service total.
* Fix      - The notification list runs one query instead of two identical ones.
* Fix      - Closing a dispute from the admin restores the order, a dispute cannot be resolved twice, and disputes cannot be opened on unpaid orders.
* Fix      - The Active count on the Sales and Orders screens matches the Active filter beside it.
* Fix      - The service gallery lightbox opens, zooms and moves between images, and a tall image no longer stretches the page.
* Fix      - A service page no longer blanks its own title: search-engine structured data, the social share title, the breadcrumb and the gallery image alt text all carry the service name again.
* Fix      - The cart page follows the theme's dark mode. Every colour on it referenced a token that did not exist, so it was locked to light.
* Fix      - The become a vendor card and the standalone account panel no longer stay white when the theme goes dark, which had made their headings unreadable.
* Fix      - Outline buttons take their colours from the design system again, so they follow the theme instead of a fixed grey.
* Fix      - The Contact Vendor button no longer keeps the browser's default grey, which left it unreadable when the theme is dark.
* Fix      - The Featured badge on portfolio items uses dark text on amber so the label is legible.
* Fix      - A rejected service stays in the Rejected tab of Moderation with its reason, and the Total Services count no longer drops when one is rejected.
* Fix      - Services created in the admin now follow the same rules as the vendor wizard: a category, a main image, a delivery time and the minimum price are required before one can go live.
* Fix      - A withdrawal is checked against the vendor's balance again at the moment it is paid, so a payout approved before a refund cleared the earnings can no longer overdraw the vendor.
* Fix      - Opening a dispute now shows the opening statement in the messages panel instead of "No messages yet", and lists it once on the activity timeline.
* Fix      - Approving or rejecting a vendor sends one email instead of two.
* Fix      - Buyer requests show every category they were filed under, on both the request card and the request page, instead of only the first.
* Fix      - The service wizard offers the same eight requirement answer types as the admin editor, and the type names now mean the same thing on both.
* Fix      - The services archive at /service/ shows the same number of services per page as the mapped services page, and the count above the grid matches what is listed.
* Fix      - Date fields follow the site's light or dark mode instead of the visitor's operating system.
* Fix      - The View action in My Services is styled as a button alongside Edit and Pause.
* Fix      - The floating cart button no longer sits on top of the package card or the vendor details while a buyer is choosing or paying.
* Fix      - Buttons in older templates keep their own colours instead of taking the theme's link colour, which left some labels unreadable against their own background.
* Fix      - The Earnings and Payouts tiles sit in even rows, so Total Withdrawn is no longer stranded on a line of its own.
* Fix      - A showcase video fills the service gallery instead of half of it.
* Fix      - The review countdown no longer reads zero days left while a review can still be left.
* Fix      - Add New Service and the service links on the WooCommerce My Account tabs open the frontend wizard instead of an admin screen vendors are not allowed to use.
* Fix      - The WooCommerce My Account service tabs load the plugin's styles and icons, and the vendor dashboard tab fits the column it sits in.
* Fix      - On a phone the order list is reachable without scrolling past every stat card first.
* Fix      - Dashboard sidebar headings and order filter counts meet contrast requirements in both light and dark mode.
* Fix      - The order search button keeps its own hover colour instead of the theme's, and View looks the same in orders, sales and disputes.
* Fix      - Controls that named a style the plugin never defined render as intended, including the focus ring and the file upload area.
* Fix      - The delivery and requirements file type filters fire again, so a site restricting either upload keeps its rule.
* Security - Message, contact and dispute attachments are stored privately like deliveries, dispute evidence checks ownership, and vendor payout details are encrypted at rest.
* Security - Payment receipts are stored privately like deliveries instead of in the media library.
* Security - Buyers and vendors can no longer refund or cancel orders outside their allowed steps; retired accept and decline actions removed.
* Security - Repeated failed sign-ins now lock the account on the website as well as the API.
* Security - Only the site owner can mark a service as Featured; a vendor can no longer promote their own service into the featured slot.
* Security - Attachment names are shown with direction and formatting characters removed, so an uploaded file cannot disguise what it is in a dispute or an order.
* Dev      - Stored files record which storage provider holds them.
* Dev      - Payment intents carry the vendor id for every order type.
* Dev      - New wpss_auth_login_challenge filter for two-factor plugins.
* Dev      - Unique keys on wallet transactions and reviews, and an index on order transaction ids.
* Dev      - Retired the unused service requirements and add-ons tables; post meta is the single store.
* Dev      - Pay-order URLs are read-only; rails create store orders through the new wpss_ensure_pay_order seam.
* Dev      - CI now runs the integration, REST and contract suites; run-tests.sh works on a fresh clone; OpenAPI marks Pro-only routes.
* Dev      - The pay-order support matrix lives in one place and the docs check now validates link anchors and hook names.
* Dev      - New filters wpss_tipping_enabled, wpss_vendor_max_services, wpss_user_can_feature_service, wpss_service_editor_url and wpss_analytics_page_url, plus the wpss_register_tipping_settings action.
* Dev      - wpss_get_dispute_reasons() takes a role, and the wpss_dispute_reasons filter receives it; GET /disputes/options adds reasons_by_role and reason_labels.
* Compat   - Requires WP Sell Services Pro 1.7.1. Install both updates together.

= 1.7.0 - August 2026 =

Tax shown at checkout is now actually charged, order files are served through a permission check instead of an unlisted URL, and a partial refund no longer returns the whole order total. Several screens that contradicted themselves now say one thing.

* New      - A submitted milestone phase can be sent back for changes, with your notes reaching the vendor and the order conversation.
* New      - A completed milestone contract opens with a Project complete summary: phases approved, total paid, and the date it finished.
* New      - Offline payments can have several named methods, each with its own instructions and its own on/off switch, edited from Settings > Payment Gateways.
* New      - The method a buyer chose is recorded on the order, so renaming or removing a method later never changes what a past order says.
* New      - My Orders has status filter chips. Nothing is hidden by default; the list is ordered so the orders needing the buyer come first.
* New      - A marketplace Create Account page, mapped like the other pages. Register links across the site point at it instead of the WordPress login screen.
* New      - A logged-out buyer reaches checkout with their package and add-ons intact and creates their account there, rather than meeting wp-login.php with their selection lost.
* New      - The owner is warned when payments are live and no Terms page is mapped. Dismissible, and it returns if another gateway is enabled.
* New      - Marketplace data reaches the WordPress privacy tools: orders, messages, reviews, profile and earnings are exported and erased with the account.
* New      - Message emails can be held for a few minutes and re-checked before sending, so a reply read on site does not also arrive by email.
* New      - Pretty URLs for viewing an order and for paying one.
* Improve  - The Become a Vendor page leads with what the marketplace offers, how selling works, and the sign-up form, instead of a narrow card in an empty page.
* Improve  - The buyer's brief reads the same way for the buyer, the vendor and the site owner.
* Improve  - Buyer-facing prices carry what a display-currency switcher needs, so a converted hint can appear on request budgets, proposals, cart lines and the order confirmation rather than only on service cards.
* Improve  - Order files are stored outside the web root and served through a link that checks the caller is the buyer, the vendor or an admin.
* Improve  - Order files are protected on IIS as well as Apache.
* Improve  - Files uploaded before this release move into the protected store the first time someone opens them, so existing links keep working and stop being public as they are used.
* Improve  - Checkout prefills a signed-in buyer's name and email from their account instead of asking for what the site already knows.
* Improve  - The vendors directory lays out correctly beside a sidebar: avatars are round, metadata lines up across cards, and the column count yields when tiles get too narrow.
* Improve  - A vendor whose balance is below zero is told what it means and what clears it, rather than shown a bare minus figure labelled Available for Withdrawal.
* Improve  - The owner is shown which vendors hold a negative balance, on the Vendors screen.
* Improve  - The Become a Vendor page states the real service limit for the site rather than promising unlimited listings, and no longer promises a Pro analytics dashboard.
* Improve  - The conversation panel on an unpaid order says when messaging opens instead of inviting a message it will refuse.
* Improve  - The Payouts screen describes what the plugin does with the money rather than implying automatic payment.
* Fix      - Tax shown at checkout was never charged: the buyer approved one total and was billed the package price without it.
* Fix      - The order then applied that tax a second time, and commission was taken on the tax as well as on the price.
* Fix      - A milestone contract showed a total of 0.00 on the order summary and on the service line even after every phase was paid.
* Fix      - The buyer's brief was not shown when the service had no requirement questions, leaving the vendor nothing to work from.
* Fix      - Paying a tip, a paid extension or a milestone phase sent the buyer to a requirements step that does not apply to those orders.
* Fix      - My Orders counted different orders in its summary cards than in its filter chips, so the two disagreed.
* Fix      - Orders with no platform recorded were left out of a buyer's order counts entirely.
* Fix      - A partial refund returned the buyer the entire order total. The admin screen had no amount field and the refund ran with no amount, which was read as everything.
* Fix      - A withdrawal could ADD to a vendor's balance. One legacy row stored a negative amount and the sign was applied again, overstating one vendor by 100.00.
* Fix      - A disabled payment gateway could still start a payment if a stale checkout page was submitted.
* Fix      - Paying an existing order by an offline method recorded the gateway but not which method, so those orders showed the wrong instructions.
* Fix      - Defining named offline methods left buyers with no payment instructions at all, because the instructions were read from the setting the migration removes.
* Fix      - Service add-ons saved in the admin did not appear on the single service page.
* Fix      - A disputed order had no link to its dispute; it could only be reached from the Disputes menu.
* Fix      - Eleven order actions were vetoed by a status list that had drifted from the actions themselves.
* Fix      - status__not_in on GET /orders is declared in the API schema, on the route that reads it rather than one that ignores it.
* Fix      - Several screens named the same thing two different ways, and a dashboard link named a section it did not open.
* Security - A suspended vendor kept full access to the money REST surface. Reads were login-only while writes were vendor-gated, and the vendor gate never consulted the suspension check.
* Dev      - New filters wpss_order_status_groups, wpss_offline_methods, wpss_offline_method_slots and wpss_vendor_benefit_listings_copy.
* Dev      - New hooks wpss_vendor_pitch_stats, wpss_vendor_pitch_steps, wpss_requirement_field_label and wpss_milestone_revision_requested.
* Dev      - A generated hook reference covering every hook in both plugins, regenerated from source and checked on every commit.
* Dev      - Five tables that no install has created for several releases are named in the schema with a pointer to where their data lives now, and reported by wp wpss preflight.
* Compat   - Requires WP Sell Services Pro 1.7.0. Install both updates together.

= 1.6.0 - August 2026 =

Security fixes for the mobile sign-in, a marketplace that credits vendors on every payment platform, fixes for screens that could white-screen or silently do nothing, and a large cut in the queries the marketplace pages run.

* New      - Buyers can upload proof of an offline payment and an admin can approve or reject it, which marks the order paid and credits the vendor through the same path as a card payment. Off by default.
* New      - A paid order has a printable receipt the buyer can save as a PDF.
* New      - Email preferences are role aware, so a buyer is offered the five categories that apply to them rather than a vendor's eight.
* New      - The plugin does not email someone about a message while they are actively using the site. Off by default, and the window is filterable with wpss_presence_window.
* New      - Owners choose which billing fields checkout collects. Name and email are always collected; address fields suit physical goods and can be switched off for digital services.
* New      - [wpss_my_orders] is paginated. A buyer with more than one page of orders can now reach the rest of them.
* New      - [wpss_seller_card] renders a single vendor card, so classic-editor and page-builder sites can place one without the block.
* New      - Buyer request blocks accept budget bounds, matching what the shortcode always supported.
* New      - Catalog prices carry their base amount in the markup, so a display-currency add-on can show an approximate price in the shopper's own currency without changing what is charged.
* New      - The order modal total now carries the same information, so the estimate follows the price as extras and quantity change.
* New      - New action wpss_payable_total_after fires wherever a payable total is shown, on both the cart summary and the checkout, so an add-on can state the charge currency at the last screen before payment.
* New      - Buyers can create their account during checkout instead of meeting a sign-in wall before they can pay. Off by default.
* New      - Members can see every device they are signed in on and revoke any one of them, without signing out everywhere.
* New      - Owners can point the site's header cart link at the marketplace cart, for sites running WooCommerce beside the built-in checkout. Off by default.
* New      - A Vendors directory page is created at install, so the Pages setting is no longer a mapping with nothing behind it.
* Improve  - An order now records the package the buyer actually bought, so editing or reordering a service later never changes what an existing order says was purchased.
* Improve  - Packages carry a stable id that does not shift when packages are reordered, and the REST API publishes it.
* Improve  - Every payment platform reports order status through one shared map, replacing three separate maps that disagreed with each other.
* Improve  - The member dashboard and [wpss_account] are one screen rather than two that had drifted apart, so both show the same sections.
* Improve  - Conversation messages render through one shared renderer everywhere, with clickable links and working attachments.
* Improve  - The setup wizard stops prompting a site that is already configured.
* Improve  - The plugin uses a single accent colour; the second, unrelated green palette has been retired.
* Improve  - Vendor and service grids run far fewer queries. A vendor grid dropped from 49 queries to 9 and a service grid from 70 to 30, with identical output.
* Improve  - Category choosers no longer load every category on the site. The limit is 200 and filterable with wpss_category_terms_limit.
* Improve  - Shortcodes and blocks that show the same thing now share one renderer and one template, so a theme override applies to both and they cannot drift apart again.
* Improve  - Prices are marked up identically for every visitor, so a page cache can never serve one shopper's currency to another.
* Improve  - Saving a vendor profile confirms with the same toast used everywhere else, rather than a banner above the fold the member was not looking at.
* Improve  - Losing bidders on a buyer request are told in the app rather than by email, so deciding a busy request no longer sends a burst of rejections.
* Improve  - The dashboard messages list is paginated, so a member with many conversations no longer loads all of them at once.
* Improve  - SureCart is no longer advertised in Settings or on the Upgrade page, which described an integration Pro does not include.
* Fix      - Vendors could not submit a fixed-price proposal. A hidden milestone field was marked required, so the browser blocked the form and reported nothing the vendor could see.
* Fix      - Orders placed before this release could show the wrong package name and price once a service was edited. Existing orders are repaired on update using what the buyer actually paid.
* Fix      - The category archive listed buyer requests alongside services.
* Fix      - Pages with the same title could not be told apart in the Pages settings dropdowns.
* Fix      - The dashboard Disputes section white-screened for everyone, in both the list and the detail view. It now renders.
* Fix      - An offline order could not be marked as paid from the admin. The control existed only on a screen that was never reachable.
* Fix      - The admin order detail screen fataled for every order.
* Fix      - Cancelling a dispute returned an error and left the order stuck as disputed. The cancel now completes or rolls back as one unit.
* Fix      - [wpss_vendors], [wpss_top_vendors], [wpss_vendor_profile] and the vendor sections of [wpss_account] fataled instead of rendering.
* Fix      - The buyer requests block listed expired requests that the shortcode correctly hid, so vendors could pitch for closed work.
* Fix      - columns="" was ignored by the services and categories grids, which always rendered a single stacked column.
* Fix      - Category cards and the search form rendered differently depending on whether the block or the shortcode was used.
* Fix      - A dispute opened automatically for a late order stored a translated label where a reason code belongs, which left non-English sites with an untranslatable reason.
* Fix      - The disputes table was unreadable on phones, with values pushed to the right against blank labels.
* Fix      - Demo data sized vendor withdrawals against earnings still inside the clearance window, leaving negative available balances, and re-running the seeder credited every order again.
* Fix      - Docblocks across the plugin cited @since versions that were never released; every one now names the version it actually shipped in.
* Fix      - On a site running Easy Digital Downloads, a checkout could complete and mark itself paid before the marketplace had loaded, so no order was created and no vendor was credited.
* Fix      - Accepting a proposal created an order whose service resolved to whichever page happened to be rendering, so the order showed the wrong title.
* Fix      - Paying for an existing order offline never recorded the payment method, leaving an order no admin could confirm and no buyer could send proof for.
* Fix      - Proposals produced no in-app notification at all; the notification types had existed since the first release and nothing ever wrote one.
* Fix      - A dispute conversation was stored in two places, so each screen showed only half of it.
* Fix      - A completed order with an open dispute showed no sign of that dispute on the admin order screen.
* Fix      - A completed order hid the review prompt but never showed the review the buyer had already written.
* Fix      - Vendor links across the site landed on the directory instead of the vendor's own profile.
* Fix      - The Become a Vendor page offered registration to members who were already vendors.
* Fix      - The messages unread count was hidden by a stylesheet rule, so a correct number rendered as a bare dot.
* Fix      - Settings deep links used a query argument the settings screen no longer reads, and five of them pointed at the wrong section.
* Fix      - The Create Service page was published but empty; it now sends the member to the service wizard.
* Fix      - The cart page took the generic /cart/ slug and accumulated orphaned duplicates on sites that already had one.
* Fix      - The admin screens never loaded the design tokens, so the retired green palette survived in every colour fallback.
* Fix      - The single service sidebar did not stick at all when a theme clipped overflow, so the price and Order button scrolled out of reach.
* Fix      - The sticky offset assumed the WordPress admin bar was the only fixed bar on the page and ignored a theme's own sticky header.
* Fix      - Mapped pages rendered two headings, the theme's and the plugin's.
* Fix      - The earnings banner offered a withdrawal to vendors whose balance was negative, because it counted money from orders still in progress.
* Fix      - Ten JavaScript strings were never sent for translation, so every message the favourites feature shows a buyer appeared in English in all locales.
* Fix      - The skip-email-when-online setting could never fire, because the code that records when a member was last active was never hooked to anything.
* Fix      - The cart accepted a stable package id and returned an array position, so a client could not match a cart line back to the package it bought.
* Fix      - The setup wizard rendered an empty browser tab title once setup was complete.
* Security - Mobile app tokens now expire, 30 days after last use or 90 days after they are issued, and are rejected at authentication instead of staying valid forever.
* Security - An app token can no longer be presented in place of the account password to mint further tokens.
* Security - The public vendor search no longer matches WordPress login names, which allowed usernames to be discovered one letter at a time.
* Dev      - GET /orders/{id} answers 404 for an order that does not exist, rather than 403.
* Dev      - An admin-only denial answers wpss_not_admin instead of reusing the ownership code.
* Dev      - The REST error codes are documented, with a committed contract smoke that checks them across anonymous, buyer, vendor and admin callers.
* Dev      - New actions wpss_payment_receipt_submitted, wpss_payment_receipt_verified and wpss_payment_receipt_rejected.
* Dev      - Orders record the paying platform's own order reference, so a platform that uses string ids can be linked back to its order.
* Dev      - Helper functions moved from one 6,187-line file into eleven files grouped by domain. No function was renamed or resignatured, so no call site changes.
* Dev      - wpss_admin_order_actions now fires on the order screen admins actually use.
* Dev      - New wpss_category_card_link and wpss_category_card_classes filters, and a category-card template that themes can override.
* Dev      - Translation templates regenerated for both plugins, and ambiguous translator comments corrected.
* Dev      - Hardcoded English fallbacks removed from JavaScript across both plugins, so every message shown to a user is translatable.
* Dev      - The translation check now fails when the plugin version and the translation template disagree, which is how a template for the previous version shipped before.

* Dev      - One actor shape across the API: every endpoint describes a person as id, name, avatar and deleted.
* Dev      - One date format across the API: every timestamp is ISO-8601 with an offset, replacing a mix of that and MySQL datetimes carrying no timezone.
* Dev      - One service card shape: /services and /favorites return the same keys from a single shared builder.
* Dev      - Every API change this release is additive, so the REST contract version is unchanged and existing clients keep working.
* Dev      - New GET /auth/sessions and DELETE /auth/sessions/{uuid} list and revoke a member's app sign-ins.
* Dev      - New filters wpss_app_token_lifetime and wpss_token_recovery_routes control how long a token lives and which routes stay reachable with an expired one.
* Dev      - New filter wpss_sticky_top_offset lets a theme declare the height of its own sticky header.
* Dev      - New filter wpss_messages_per_page sets the dashboard conversation page size.
* Dev      - wp wpss preflight now asks Action Scheduler, which the plugin actually uses, instead of reporting every job as unscheduled.
* Dev      - Static analysis and the full test suite run in CI; both had been failing to run at all.
= 1.4.0 - August 2026 =

Payment ownership is now unambiguous, milestone and tip payments work on WooCommerce, and the REST API tells clients the truth.

* New      - Milestone phases, tips and paid extensions can be paid on WooCommerce; the link opens a real WooCommerce order-pay page, so it works from an email with no cart session.
* New      - GET /orders/{id}/timeline returns one merged, chronological event history for an order.
* New      - GET /auth/devices lists a user's registered push devices, and POST /reviews works as an alias for the order review route.
* New      - New filter wpss_pay_order_url is the single seam for "send the buyer somewhere they can pay this order".
* New      - Returning from an off-site card authentication now shows the outcome instead of the checkout form again, so a buyer cannot pay twice for the same order.
* New      - Settings shows whether the Stripe webhook is actually receiving events, so an owner is not left guessing whether setup worked.
* Improve  - When WooCommerce, Easy Digital Downloads, FluentCart or SureCart is active, that platform now owns all payment; the plugin's own gateways and payment routes stay out of the way.
* Improve  - Switching e-commerce platform never rewrites past orders, and webhooks from the gateway that took the payment keep working.
* Improve  - Notification text is now plain, with HTML composed only where it belongs, in email.
* Improve  - Billing details are remembered on every payment method, not only Stripe, so a returning buyer confirms one line instead of retyping their address.
* Improve  - Order numbers are shorter and easier to read out to support, and no longer carry the time the order was placed.
* Improve  - Menu visibility is set one role at a time with plain "visible" toggles, rather than a grid of tick-to-hide boxes that meant the opposite of what it looked like.
* Improve  - Notifications name the order the way the rest of the site does, and a proposed milestone says which phase and how much.
* Improve  - Messages list every conversation by the person it is with, with a preview and what it is about.
* Improve  - Dashboard sections share one card style, so borders and corners match from screen to screen.
* Improve  - Every money value now carries a minor-unit integer alongside the decimal, so zero- and three-decimal currencies stay exact.
* Fix      - Refunding a WooCommerce order now also reverses the tip, milestone phase or paid extension attached to it.
* Fix      - A refund started at the payment gateway is no longer sent back to the gateway a second time, which could return double the money.
* Fix      - A partially refunded order can be completed, and the vendor is credited on what the buyer actually paid rather than the original total.
* Fix      - A vendor can no longer stack withdrawal requests past their available balance; pending requests and funds still clearing are now counted.
* Fix      - A declined card says it was declined and why, instead of asking the buyer to complete an authentication step that does not exist.
* Fix      - The settings API reports an unmapped page as null rather than 0, so an app no longer builds a link to a page that cannot open.
* Fix      - An existing terms page on the site is picked up automatically instead of the setting staying empty.
* Fix      - The REST API answers 401 for a caller with no session and 403 for one who is signed in but not allowed; a client refreshing an expired token no longer reads it as a permanent denial.
* Fix      - A 403 now names its reason so an app can act on it: wpss_not_vendor, wpss_vendor_pending, wpss_not_owner, wpss_not_admin, wpss_cannot_create or wpss_service_limit_reached, instead of one generic code for every refusal.
* Fix      - Submitting a delivery over the REST API now records it and notifies exactly as the dashboard does.
* Dev      - Removed the order actions accept and reject; they had no transition behind them. An order is accepted by being paid.
* Dev      - Removed the hooks wpss_order_accepted, wpss_order_rejected and wpss_order_delivered. Use wpss_order_paid, wpss_order_cancelled, and wpss_delivery_submitted / wpss_delivery_accepted.
* Dev      - The payment routes register only on the standalone rail; on a cart platform they are absent and answer rest_no_route.
* Dev      - Translation catalogs (.mo and .json) are generated in the build, with a CI gate to keep them current.
* Dev      - Every user-facing string in JavaScript is now translatable, including the whole wallet transactions table, which was English in every locale.
* Dev      - An accepted proposal records which order it produced, and existing accepted proposals are linked on upgrade where the match is unambiguous.
* Dev      - The dashboard credit is off by default; owners who want it can switch it on with the wpss_show_powered_by filter.
* Dev      - Documented the pay-order seam, the two REST namespaces, the milestone failure paths, and the three money settings tabs.
* Compat   - Aligned with WP Sell Services Pro 1.4.0. Install both updates together.
* Compat   - Milestone, tip and extension payment links are supported on Standalone and WooCommerce.

= 1.3.0 - July 2026 =

Large stability and polish release. Payments hardened across every gateway, full dark-mode support on all frontend surfaces, and a lighter first-run setup.

* New      - Role-based menu visibility so you can show or hide marketplace menu items per user role.
* New      - Frontend dispute messaging: buyer and vendor can message and attach evidence on a dispute without leaving the order.
* Improve  - Full dark-mode support on every frontend surface, following the active theme's toggle (BuddyX, BuddyX Pro, Reign) instead of the OS setting.
* Improve  - The setup wizard no longer forces a payment gateway as the first step; offline payment works out of the box and the wizard guides you to configure a gateway when ready.
* Improve  - Fresh installs are sell-ready: manual/offline payment enabled, default service categories seeded, and new services publish without forced moderation.
* Improve  - Reworked the Upgrade screen with an in-plugin Pro feature tour, and pointed the upgrade calls-to-action at the product site so frontend vendors are not sent to wp-admin.
* Improve  - Added a Log Out link to the frontend dashboard navigation.
* Improve  - Add-to-cart now continues straight to checkout so the "Continue to Checkout" action matches its label.
* Improve  - Accessibility pass: visible keyboard-focus indicators, service metabox field labels, and search input plus category select ARIA labels.
* Fix      - Buyer request cards keep their actions on a single line as icon controls on mobile and tablet instead of overflowing off the card.
* Fix      - Dark mode no longer renders dark text on dark surfaces anywhere in the dashboard or on frontend pages.
* Fix      - PayPal checkout sends the full checkout context, handles multi-cart orders server-side, submits through its own seam, and no longer shows a dead Pay button.
* Fix      - Money precision now respects 0- and 3-decimal currencies, and refunds round to the currency's precision instead of a hardcoded two places.
* Fix      - Stripe pay-order flow for milestone phases and proposal orders creates the payment intent correctly.
* Fix      - Paused services can no longer be ordered from the service call-to-action, the order modal, or the cart API.
* Fix      - The order call-to-action is guarded against zero-price or unpriced packages.
* Fix      - The purchased item is cleared from the cart after a single checkout.
* Fix      - A buyer could get stranded on a pending-requirements order with no way to proceed; the flow now always offers a next step.
* Fix      - A purchase no longer appears under Sales Orders the moment the buyer pays.
* Fix      - Vendor public profiles no longer return 404 when a legacy user meta value is absent.
* Fix      - The service-search shortcode now submits to the services archive with moderation and vacation filtering, not WordPress core search.
* Fix      - Requirement choices use one schema across the wizard, admin, and buyer views, and drag-dropped requirement files now submit.
* Fix      - Admin service save preserves Unlimited (-1) revisions and allows clearing FAQs and requirements.
* Fix      - Confirmation prompts for milestones and order actions use the design-system dialog and are always clickable.
* Fix      - Dead "Upgrade to Pro" links in the service wizard now resolve to the correct destination.
* Fix      - Consolidated duplicated service-grid, empty-state, and card styles so the same component renders consistently on every surface.
* Dev      - Added a gateway-agnostic CheckoutIntent seam (resolve plus settle) so payment gateways plug in uniformly.
* Dev      - Base currency is now authoritative for money, with a display-currency hint provided through a catalog price-html seam.
* Dev      - The free plugin reaches zero wp i18n make-pot warnings, with translator comments added throughout.
* Compat   - Aligned with WP Sell Services Pro 1.3.0. Install both updates together.

= 1.2.2 - July 2026 =

Migrated guest reviews now keep their original reviewer name instead of showing "Anonymous".

* Fix      - Migrated guest reviews with no linked account now show the original reviewer name across service pages, vendor profiles, and review moderation.
* Fix      - Review author name in the REST API and SEO review schema no longer falls back to "Anonymous" for migrated guest reviews.
* Dev      - Added a nullable reviewer_name column to the reviews table and a shared reviewer-name resolver so every review surface renders names consistently.

= 1.2.1 - July 2026 =

Currency now works correctly out of the box and displays consistently across every surface.

* Improve  - Unified WooCommerce-style currency system so prices are formatted correctly out of the box.
* Fix      - Currency-aware price display and inputs across all admin and frontend surfaces.
* Dev      - Resolved all PHPStan analysis errors and repaired the static-analysis tooling.

= 1.2.0 - June 2026 =

Full audit and hardening sprint. Every customer-facing surface rebuilt on the shared design system, all known issues from the 1.1.x cycle resolved.

* New      - Real-time updates (optional): live order messages and notification badges over WebSockets, powered by Pusher.com or a self-hosted Pusher-compatible server such as Soketi. Disabled by default; enable under Settings - Advanced.
* New      - Review Moderation admin page - approve, reject, and audit customer reviews with status filters and a four-card stats strip.
* New      - My Notifications admin page - a read-only mirror of your in-app marketplace notification stream.
* New      - Wallet ledger entries now link straight to the related order, tip, extension, or milestone.
* Improve  - Unified dashboard shell across every frontend template so Services, Dashboard, and profile sections read as one product.
* Improve  - Premium UX uplift on all frontend surfaces - token-driven styling, designed empty states, consistent buttons, badges, and notices at AA contrast.
* Improve  - Lucide line icons throughout, replacing emoji in notifications, single-service highlights, and helpful-vote controls.
* Improve  - Dashboard sections now use pretty permalinks (/dashboard/section/) with a 301 fallback for legacy ?section= URLs.
* Improve  - The earnings area is now "Earnings & Payouts" with manual withdrawal plus extension points so Pro can add PayPal and Stripe payout rails in the same section.
* Improve  - Confirmation prompts and toast messages use a shared design-system dialog instead of the browser native pop-ups.
* Improve  - Marketplace pages (Dashboard, Cart, Checkout, Become a Vendor) now render full-width without the theme blog sidebar, with native layout support for the Reign and BuddyX themes and a sidebar-free fallback for any other theme.
* Improve  - Opening the dashboard lands active vendors on their Sales overview and buyers on My Orders.
* Improve  - Plugin admin screens hide unrelated third-party notices so the marketplace pages stay focused.
* Fix      - Services archive no longer shows visitor-scoped data when set as the site front page.
* Fix      - Services archive and single templates - card borders, category-label overlay, button backgrounds, transparent popups, and sidebar filters.
* Fix      - Favorites now read and write a single canonical meta key, with a one-time lazy merge of the legacy key.
* Fix      - Resubmitting a rejected service re-queues it for moderation and clears the prior rejection reason.
* Fix      - Dashboard section header keeps the title on the left and groups the primary action with the Replay tour control on the right, with a clean wrap on mobile.
* Fix      - The set-up-payouts prompt no longer repeats on every dashboard tab; it stays within the Earnings & Payouts section.
* Fix      - Order conversation messages can be sent with only an image attached and no text.
* Fix      - Saving settings now shows a confirmation message instead of completing silently.
* Fix      - Service add-ons created from the admin service editor or WP-CLI now appear in the cart and checkout, not just the order modal.
* Fix      - Vendor vacation mode is now honored on the single service page - a notice banner shows the vendor's message and return date and the order button is disabled, so buyers cannot purchase while the vendor is away. Vendors and admins can set an optional return date.
* Dev      - REST status parameter on service update (publish or draft), owner-gated.
* Dev      - Service wizard extension hooks (wpss_wizard_service_data, wpss_wizard_pricing_after, wpss_wizard_sanitize_service_data, wpss_wizard_save_service_meta) let extensions inject fields into the frontend Create Service flow. New filters wpss_use_fullwidth_template, wpss_fullwidth_page_keys, wpss_dashboard_default_section, and wpss_realtime_settings.
* New      - Review moderation can now be switched on under Settings - Vendor; new reviews hold for approval and the API reports the same state.
* New      - Dispute timing is configurable: response window, reminder delay, auto-escalation, and a dedicated dispute notifications email under Settings - Orders.
* New      - Order amount limits, price decimal places, deadline-extension cap, buyer-request expiry, portfolio caps, and audit-log retention all have settings fields instead of fixed defaults.
* New      - Order Confirmation and Terms pages can be mapped under Settings - Pages.
* New      - Wallet provider selection under Settings - Payouts; the free plugin and Pro now resolve the same configured provider.
* Improve  - Vendor profile data (tagline, rating, review count, country, social links) now reads from the canonical vendor profile store everywhere: SEO schema, the vendors API, the Vendor Card block, and proposal lists.
* Improve  - Single service pages show the vendor's real last delivery date.
* Fix      - Vendor SEO schema now includes the vendor's title and aggregate rating; previously both were always empty.
* Fix      - Vacation mode and other profile changes persist reliably; failed saves now report an error instead of false success, and missing database columns self-heal on update.
* Fix      - Per-member email notification preferences are honored when sending; muted categories no longer email.
* Fix      - Admin service editor shows recurring billing fields and saves them with the same keys as the frontend wizard.
* Fix      - Admin Process Refund button performs the refund through the payment gateway instead of showing a placeholder notice.
* Fix      - Single service sidebar sticks smoothly while scrolling and scrolls internally when taller than the screen.
* Fix      - Delivery time and revision counts are consistent across the wizard, admin editor, REST API, SEO schema, and archive filters.
* Fix      - Vendors approved by an admin can set their PayPal payout email from their profile and it now saves.
* Security - Gateway settings pages no longer print saved secret keys into the page HTML; secret fields are masked and keep the saved value when left blank.
* Dev      - New filters wpss_show_powered_by, wpss_stripe_refund_args, wpss_auto_approve_vendors and wpss_require_service_moderation (now live at the decision points), and action wpss_vendor_profile_saved on both profile save paths.
* Dev      - Static contract audit gate added to the release pipeline; the free/pro pair ships with a clean audit baseline.
* Dev      - audit/manifest.json refreshed; full inventory of REST routes, hooks, tables, shortcodes, and admin pages.

= 1.1.1 =

**Install & reliability**

* Fix: The plugin now activates cleanly from the downloaded zip on every install. Previously, on some hosts the plugin could fatal-error on activation if the install was missing a runtime dependency. The release zip now bundles everything the plugin needs to run.
* Improvement: The release zip and the source repository are now both complete and self-contained - no extra setup step is required after install.

= 1.1.0 - 2026-04-23 =

**Admin UX Consistency**

* Vendors, Withdrawals, and Moderation admin pages now share the same shell - wrapper, heading, stats strip, and filter row - so operators see a consistent surface regardless of which list they open
* Moderation gains a 4-card stats strip (Total / Pending / Approved / Rejected) matching the other two listing pages
* Stats cards now use a single responsive grid that collapses from 5-up on desktop to 2-up on small phones, with no per-page styling required
* Shared status-color palette - green for active/approved/completed, amber for pending, red for suspended/rejected

**First-Time Guide (Admin + Frontend)**

* New: An 8-step admin walkthrough auto-opens on the WP Sell Services dashboard the first time an administrator lands there, covering the dashboard cards, services, vendors, orders, and settings.
* New: A role-aware frontend walkthrough on the `[wpss_dashboard]` shortcode. Active vendors get a 9-step tour covering Orders, Requests, Services, Sales, Earnings, and Messages. Buyers-only see a shorter flow with a "Want to sell too?" prompt highlighting the Start Selling button.
* New: A "Replay tour" button on both the admin and frontend dashboard headers so anyone can re-run the walkthrough on demand. Once finished or skipped, the tour never auto-opens again for that user.
* For developers: New `wpss_tour_steps` filter and `POST /wpss/v1/tour/complete` REST endpoint let Pro (and other extensions) append custom steps and integrate with the completion flag.

**Reliable background jobs**

* Improvement: Every recurring job the plugin runs (order lifecycle sweeps, dispute deadlines, sub-order cleanups, auto-withdrawal, vendor-stat refresh, seller-level recalc) is now powered by the more reliable Action Scheduler library. You can review and replay any background job from Tools &gt; Scheduled Actions. Page loads are no longer slowed down when the dispute cron is due.
* Upgrade path: on the first admin page load after upgrading from a pre-1.1.0 install, the plugin migrates its old scheduled jobs to the new system automatically - no action required from you.

**Empty-state polish**

* Improvement: Empty lists (Orders, Disputes, the buyer-orders tab on the frontend dashboard, and the vendor profile services section) now show a designed empty state with an icon, a one-line explanation, and a call-to-action button - instead of a bare "No X found." sentence.
* Improvement: Orders and Disputes admin screens now use the same card-shell layout as Vendors, Withdrawals, and Moderation, so all six listing screens look and behave consistently.
* New: Help tabs added to the Orders and Disputes admin screens, linking to the plugin docs and workflow guides.

**Database housekeeping**

* Improvement: The plugin's database setup / teardown code is now refactored so that adding or removing a plugin table is a single-line change. Uninstall removes tables in the correct dependency order - no more orphaned data after deactivation + delete.

**Milestone Contracts (Upwork-style)**

* Vendors choose Fixed or Milestone contract type when submitting a proposal
* Milestone proposals carry a phase repeater: title, description, amount, days
* Buyers compare proposals with a phase-count badge and see the full breakdown before accepting
* Acceptance pre-creates every phase on the order timeline - no upfront parent checkout
* Lock-step payment enforced on the server: phase N only unlocks after every earlier phase is approved or cancelled
* Ad-hoc milestones can still be proposed during a contract for legitimate scope changes
* Parent order auto-completes when every phase is terminal - standard completion email and review prompt fire
* Cancellation rules: paid phases stand, unpaid phases auto-cancel, paid-but-open phases route through dispute

**Paid Extensions (catalog orders)**

* Vendors on in-progress catalog orders can quote extra work with a price and extra days
* Buyers accept and pay, or decline with one click
* Commission is split at payment time; vendor wallet credited immediately
* Parent order deadline extends by the quoted days on acceptance
* Extensions are mutually exclusive with milestone contracts - a single order only ever shows one flow

**Vendor Intro Video**

* Vendors can add an Introduction section with a short intro video to their public profile
* Supported sources: MP4 upload or YouTube embed
* Renders above the vendor's tagline and bio on the profile page

**Earnings Ledger & CSV Export (Pro)**

* Wallet dashboard surfaces a dated ledger of every transaction - Earning, Tip, Extension, Milestone, Withdrawal, Credit, Debit, Dispute Refund
* Period selector: Last 30 Days, This Month, Last Month, This Year, All Time
* CSV export streams the same rows plus a summary block (Total Credits, Total Debits, Net, Tips, Total Withdrawn)
* Row columns: Date, Type, Description, Reference (linkable), Currency, Amount (signed), Balance After
* Compatible with QuickBooks, Xero, Wave, and spreadsheet tools

**Money-flow integrity**

* Fix: Sending more than one tip on the same order now credits each one correctly.
* Fix: When the final milestone of a contract is approved, the parent order now completes end-to-end - vendor stats update, the review prompt appears, and the completion email is sent.
* Fix: Converting a buyer request into a milestone contract is now an all-or-nothing operation. Partial conversions no longer leak premature notification emails to vendors.
* Fix: Buyers no longer receive a "Complete your requirements" email when they send a tip, request a paid extension, or pay a milestone. That email is only sent on the original order.
* Improvement: Email rate-limiting now applies only to high-volume notification types. Milestone, extension, tip, and proposal events are never silently dropped.
* Fix: Vendor wallets no longer get credited twice if a payment gateway retries the "order paid" event.

**Architecture**

* Improvement: Tips, paid extensions, and milestone payments now share a common credit / cleanup flow under the hood. Vendor wallets are credited consistently, and abandoned-payment cleanup behaves the same across all three.
* New: Seven new email templates for the milestone (proposed / paid / submitted / approved) and extension (proposed / approved / declined) flows. Every template ships with a plain-text fallback for clients that don't render HTML.
* For developers: New REST endpoints for milestones, extensions, and the Fixed vs Milestone proposal contract type - mobile app developers get full parity with the web frontend.

**Documentation**

* New: Guides for Milestone Contracts, Paid Extensions, Proposal Contracts (Fixed vs Milestone), and the Earnings Ledger & CSV Export on the docs site.
* For developers: New architecture write-up explaining how tips, extensions, and milestones share a common backend pattern (useful for extension authors).

= 1.0.0 - 2026-04-02 =

**Marketplace Core**

* Complete Fiverr-style service marketplace with standalone checkout
* Multi-step service creation wizard with live preview
* Three-tier pricing packages (Basic, Standard, Premium) with custom features
* Service add-ons and extras for upselling
* Image gallery, video embeds, FAQs, and requirements per service
* Category and tag organization with drag-and-drop ordering

**Order Workflow**

* Complete order lifecycle with 11 distinct statuses
* Requirements collection before work begins
* File delivery system with buyer approval workflow
* Built-in messaging per order with file attachments
* Revision request and deadline extension management
* Buyer-initiated order cancellation with vendor response flow

**Vendor System**

* Vendor registration with open, approval, or closed modes
* Vendor level progression with automatic and admin-granted tiers
* Unified vendor dashboard with earnings, orders, and analytics
* Portfolio showcase, vacation mode, and profile customization
* Commission tracking and withdrawal requests with admin approval

**Buyer Features**

* Post buyer requests for vendors to bid on
* Browse and compare vendor proposals
* Favorites/wishlist, optional tipping, and complete purchase history

**Reviews, Disputes, and Notifications**

* 5-star multi-criteria rating system with moderation queue
* Structured dispute workflow with admin mediation and multiple resolution types
* 26 configurable email notification types with template overrides
* In-app notification center

**Payments and Earnings**

* Standalone checkout with offline gateway (no WooCommerce required)
* Global and per-vendor commission rates (0-50%)
* Earnings dashboard with automated withdrawal scheduling

**Developer Features**

* 21 REST API controllers with 125+ endpoints and batch endpoint for mobile apps
* 100% REST coverage for all user-facing features
* 6 Gutenberg blocks and 19 shortcodes
* Template override system compatible with any theme
* SEO schema markup with Yoast and RankMath integration
* 9 extension hooks for Pro plugin integration
* WP-CLI commands for bulk operations
* 17 custom database tables with PSR-4 autoloaded architecture
* 100+ action and filter hooks for extensibility
* Post-activation setup wizard with demo content importer
* WP 6.7+ compatible (lazy-loaded translations)

== Upgrade Notice ==

= 2.1.0 =
Update Free and Pro together. No new table. Tax settings move to the shared rules (your rate carries over). New payment keys are checked when saved and stay off checkout until the processor accepts them; keys you already saved keep working. Test-gateway and test-mode sales no longer count in Analytics revenue. Paid orders from now on get numbered invoices.

= 2.0.0 =
Update Free and Pro together. The store currency now locks after the first order, and your optional features have their own switches under Settings > Features (existing choices carry over). To record chargebacks, add the dispute events listed in the Stripe and PayPal setup guides to your webhooks. Every screen now shares one look; if your theme overrides plugin templates, update the ones WordPress reports as outdated.

= 1.9.2 =
Update Free and Pro together. No database change. Gateway and realtime secrets can now be set as wp-config.php constants.

= 1.9.1 =
Update Free and Pro together. The reviews table now allows reviews without an order, and Pro encrypts stored gateway and storage secrets on first load.

= 1.9.0 =
Update Free and Pro together. Refunds, negative balances, delivery files and dates now follow one standard on every checkout rail.

= 1.8.0 =
Stored dates are converted to UTC once, in the background, after updating; run wp wpss utc-migrate --dry-run first on a site whose database server is in a different time zone from WordPress. A PayPal payment left unfinished at the moment of updating is not charged and the buyer pays again. Updating does not create a Log In page or change how the site signs in. Requires WP Sell Services Pro 1.8.0 if Pro is active - install both updates together.

= 1.7.1 =
Tipping is now a Pro feature. If your site takes tips on Free, buyers will no longer see the tip option after this update, and past tips are hidden from order pages; any tip already paid for is still credited to the vendor and still shows in their wallet history. Installing Pro 1.7.1 restores tipping, on by default, with an on/off setting under Commission and Tax. Requires WP Sell Services Pro 1.7.1 - install both updates together.

= 1.4.0 =
WooCommerce sites can now take milestone, tip and extension payments. A cart plugin, when active, owns all payment. The order actions accept and reject, and the hooks wpss_order_accepted / wpss_order_rejected / wpss_order_delivered, have been removed.

= 1.3.0 =
Hardens payments across every gateway, adds full dark-mode support on all frontend surfaces, and makes fresh installs sell-ready with offline payment and seeded categories. Safe to upgrade - no settings changes required.

= 1.1.1 =
Fixes an install-side fatal error that could occur on some hosts where a runtime dependency was missing from the previous release zip. The 1.1.1 zip now bundles everything the plugin needs to run, so the plugin activates cleanly out of the box. Safe to upgrade - no settings changes required.

= 1.1.0 =
Adds Upwork-style milestone contracts on buyer-request orders, paid extensions on catalog orders, vendor intro video, (Pro) Earnings Ledger with CSV export, a unified admin listing UX, a first-time admin guided tour, and moves all recurring background jobs onto a more reliable scheduler with replay support. Includes money-flow integrity fixes - safe to upgrade; on the first admin page load after upgrade the plugin migrates its existing scheduled jobs to the new system automatically.

= 1.0.0 =
Initial release of WP Sell Services. Transform your WordPress site into a complete service marketplace with vendor management, order workflow, and commission system.
