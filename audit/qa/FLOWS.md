# WP Sell Services: core flows (F01-F14)

Seeded from docs/qa/CORE_PATHS.md and audit/journeys/, then checked against code at Free HEAD 7ff9e810 (branch 2.1.0, plugin header 2.0.0). Flow ids are used in screens.json `flows`. Evidence column: DB = table in `wp_` prefix (Free: wpss_orders, wpss_disputes, wpss_withdrawals, wpss_wallet_transactions, wpss_payment_receipts, wpss_proposals, wpss_reviews, wpss_vendor_profiles, wpss_audit_log, wpss_notifications; Pro: wpss_pro_subscription_plans, wpss_pro_vendor_subscriptions). Verified-in-code notes are marked (code). Anything marked (assumed) was not traced and must be confirmed on the first walk.

Roles: visitor, buyer (subscriber, no wpss_* cap, acts as order participant), vendor (`wpss_vendor`), admin. Default rail: standalone. Run each flow also on 390px, RTL, dark where a screen is touched.

## F01 Vendor onboarding and first service (core path 3, 4, 12)
Settings: `wpss_vendor[vendor_registration]` open|approval|closed, `[require_service_moderation]`, `[verify_email_for_vendors]`, `[application_fields]`, `[max_services_per_vendor]`.

| # | Actor | Action | Expected on screen | Evidence |
|---|---|---|---|---|
| 1 | visitor | Open /become-a-vendor/ (or register at /create-account/) | Registration form; closed mode shows the closed notice, not the form (`templates/partials/vendor-closed-notice.php`) | page 200, no PHP notice |
| 2 | buyer | Dashboard > Profile or "Start selling" (AJAX wpss_become_vendor / POST /vendors/register) | Open: vendor at once; approval: "pending" standing and only Buying/Account sections; closed: refused (code: Plugin.php vendor_registration) | DB wpss_vendor_profiles.status; user has role wpss_vendor |
| 3 | admin | Sell Services > Vendors, approve (POST /vendors/{id}/status) | Row moves to active; vendor email sent (templates/emails/vendor-approved.php) | wpss_vendor_profiles.status=active; wpss_audit_log row |
| 4 | vendor | /dashboard/create/ wizard: fill packages, requirements, gallery; publish | With moderation off: service live at /service/<slug>/; on: "pending review" state | post_status publish vs pending; POST /services 201 |
| 5 | vendor | Same service count limit via wp-admin editor and REST | Identical refusal at max_services_per_vendor on all three doors | POST /services 4xx, same message |
| 6 | admin | Sell Services > Moderation: approve or reject with reason | Approve publishes; reject emails reason and shows rejection notice to vendor (templates/partials/service-rejection-notice.php) | post_status; moderation email |
| 7 | visitor | /services/ and vendor profile | Service in catalog; vendor profile lists it | GET /services?... shows id |

## F02 Buyer browse, checkout and offline payment (core path 1, 2)
Settings: `wpss_general[ecommerce_platform]` (auto/standalone/woo/edd/fluentcart), `wpss_offline_receipt_settings[enabled]`, `wpss_general[checkout_account_creation]`, `wpss_tax[enable_tax]`.

| # | Actor | Action | Expected on screen | Evidence |
|---|---|---|---|---|
| 1 | visitor | /services/ search and filter, open a service | Cards, pagination, empty state when none | AJAX wpss_load_services |
| 2 | buyer | Pick a package + add-on; Order / add to cart | Cart (/service-cart/) line total = package + add-on, tax row when tax is on | GET /services/{id}/quote; POST /cart/add |
| 3 | buyer | Checkout /service-checkout/<id>/, fill billing, choose Offline/bank transfer | Order created as pending_payment; instructions shown; upload-proof box only when the receipt setting is on | wpss_orders.status=pending_payment; POST /payments/... |
| 4 | buyer | Upload receipt on order page | Receipt "pending review" | wpss_payment_receipts row; POST /orders/{id}/receipts |
| 5 | admin | Order detail: approve receipt (or mark paid) | Order moves to pending_requirements (paid); buyer notified; reject needs a reason and lets buyer retry | wpss_orders.status; wpss_wallet_transactions credit only after payment |
| 6 | buyer | Pay twice (double click / replay) | One order, one ledger row | count(wpss_orders) and wallet rows = 1 |

## F03 Buyer checkout with Stripe (Pro)
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | buyer | Checkout, choose Stripe | Stripe element/session (Pro StripeCheckoutSession) | POST /payments/stripe/create-intent |
| 2 | buyer | Complete card (test mode 4242) | Redirect to order; status paid | POST /payments/stripe/confirm; webhook callback /wpss-payment/stripe/callback/ |
| 3 | buyer | Reload confirm URL | No second order (idempotent) | one wpss_orders row; GET /payments/{order_id}/status |
Note: local FPM cannot call out over HTTP (memory: local-fpm-outbound-http-crash); run the gateway leg through a php -S side server.

## F04 Order lifecycle: requirements, start, deliver, revision, complete, review, tip (core path 6, 7)
Settings: `wpss_orders[requirements_timeout_days]`=7, `[auto_start_on_timeout]`, `[auto_complete_days]`=3, `[review_window_days]`=30; tipping module ON.

| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | buyer | Order page requirements form: answers + file | Status requirements_submitted -> vendor notified | POST /orders/{id}/requirements; wpss_order_requirements |
| 2 | vendor | Dashboard > Sales: Start work | in_progress; deadline set | POST /orders/{id}/start (vendor only, code AjaxHandlers order_action) |
| 3 | vendor | Deliver with message/files | pending_approval; buyer sees Accept / Request revision | POST /orders/{id}/deliver; wpss_deliveries |
| 4 | buyer | Request revision | revision_requested; counter decrements; vendor delivers again | POST /orders/{id}/revision |
| 5 | buyer | Accept delivery (or wait auto_complete_days) | completed; vendor earnings credited net of commission (`wpss_commission[commission_rate]`) | wpss_orders.status=completed; wpss_wallet_transactions credit |
| 6 | buyer | Leave review (within review_window_days) | Review pending when `wpss_vendor[moderate_reviews]` on, else published | POST /orders/{id}/review; wpss_reviews |
| 7 | vendor | Reply to review | Reply under review | POST /reviews/{id}/reply |
| 8 | buyer | Tip on completed order | Tip order created; vendor credited tip net of `tip_commission_rate`; tax only if `wpss_tax[tax_tips]` | POST /orders/{id}/tip; wpss_wallet_transactions |

## F05 Cancellation request, both directions (core path 8 adjacent)
Code facts: buyer asks within `wpss_orders[cancel_window_hours]` (24), only before any delivery; vendor asks via request_seller_cancellation; unanswered requests auto-cancel after 48h (OrderWorkflowManager). Reject: if the vendor requested, the buyer's decline resumes the prior status (decline_seller_cancellation); if the buyer requested, the vendor's decline opens a dispute (status disputed). Dashboard allow-map: cancel buyer|admin, accept/reject-cancellation vendor|buyer (answerer must be the other party).

| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | buyer | In-progress order, request cancellation (reason) | cancellation_requested; vendor emailed (templates/emails/cancellation-requested.php) | wpss_orders.status; order meta cancellation request |
| 2a | vendor | Accept | cancelled; refund path starts | POST /orders/{id}/accept-cancellation; refund row / wallet |
| 2b | vendor | Decline | Order becomes disputed; dispute created "Vendor disputed the buyer cancellation request" | POST /orders/{id}/reject-cancellation; wpss_disputes row |
| 2c | vendor | No answer for 48h | Auto-cancelled with timeline note | cron wpss order auto-cancel; status cancelled |
| 3 | buyer after delivery | Try to request cancellation | Refused: "Cannot request cancellation after a delivery" | 4xx message |
| 4 | vendor | Request cancellation | cancellation_requested with vendor flag | request_seller_cancellation |
| 5a | buyer | Accept | cancelled | POST accept-cancellation |
| 5b | buyer | Decline | Order resumes previous status (not disputed) | status back to from_status; timeline note "Buyer declined..." |

## F06 Dispute and admin resolution (core path 8)
Settings: `wpss_orders[allow_disputes]`, `[dispute_window_days]`=14, `wpss_dispute_response_days`, `wpss_dispute_auto_escalate_days`, `wpss_dispute_admin_email`.

| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | buyer | Open dispute from order with reason + statement | Status open; statement visible to buyer immediately; "No messages yet" absent | POST /orders/{order_id}/dispute; wpss_disputes, wpss_dispute_messages |
| 2 | vendor | Respond + evidence | Message exactly once in thread and Activity | POST /disputes/{id}/respond, /evidence |
| 3 | admin | Sell Services > Disputes: assign, reply | Admin thread shows member evidence | POST /disputes/{id}/assign |
| 4 | admin | Resolve: full_refund / partial_refund (amount) / favor_vendor / favor_buyer / mutual_agreement | Order settles; both parties emailed; refund moves ledger | POST /disputes/{id}/resolve; wpss_disputes.resolution; wpss_audit_log |
| 5 | admin | Resolve already-resolved dispute in a second tab | Graceful "already resolved" | 4xx, no double refund |

## F07 Withdrawal request, admin approve (core path 9)
Settings: `wpss_payouts[min_withdrawal]`=25, `[clearance_days]`, `[auto_withdrawal_enabled]`. Statuses: pending, approved, completed, rejected, cancelled (EarningsService).

| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | vendor | Dashboard > Earnings: save payout details, request amount >= minimum | Request listed Pending; below minimum refused with the threshold stated | POST /withdrawals; wpss_withdrawals.status=pending |
| 2 | admin | Sell Services > Withdrawals: Approve (single or bulk) | approved then completed when marked paid; vendor emailed | AJAX wpss_process_withdrawal; status; wallet debit row |
| 3 | admin | Reject with note | Funds return to available balance; vendor emailed | status rejected; balance back to pre-request (memory: fixture cleanup ledger) |
| 4 | vendor | Cancel own pending request | cancelled | DELETE/POST /withdrawals/{id} |
| 5 | vendor (suspended) | Open Earnings | Allowed only when `wpss_vendor[suspended_money_access]` | section visibility |
| 6 (Pro) | admin | PayPal payout batch / Stripe Connect payout | Batch status syncs; unknown outcome flagged | /paypal-payouts/batches; wpss_pro_paypal_payout_batches |

## F08 Buyer request, proposal, accept (core path 10)
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | buyer | /dashboard/create-request/ submit title, budget, category | Request published (or held) on /buyer-request/ | POST /buyer-requests; post type wpss_request |
| 2 | vendor | Open request, submit proposal | Listed under Proposals; buyer notified | POST /buyer-requests/{id}/proposals; wpss_proposals |
| 3 | buyer | Compare proposals, accept one | Order created via BuyerRequestService::convert_to_order; request closes; other proposals rejected (code: ProposalService accept) | POST .../proposals/{pid}/accept; wpss_orders row; request status |
| 4 | buyer | Reject / vendor withdraw | Status changes once | POST .../reject, /proposals/{id}/withdraw |
| 5 | buyer | Request files follow into order | Files present on order requirements (journey 09) | wpss_order_requirements |

## F09 Moderation: services, reviews, vendors, reports
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | admin | Turn on `require_service_moderation`; vendor publishes | Service pending, absent from catalog | post_status pending |
| 2 | admin | Moderation page approve / reject | Visible / rejection notice to vendor | POST /moderation/{id}/approve|reject |
| 3 | admin | Turn on `moderate_reviews`; buyer reviews | Review in Review moderation, absent publicly until approved | wpss_reviews.status |
| 4 | member | Report a service/vendor (report modal) | Confirmation; row in Member reports | POST /reports; wpss_reports |
| 5 | admin | Resolve report | Marked resolved once | POST /reports/{id}/resolve |
| 6 | admin | Suspend vendor | Vendor keeps Sales orders only; services hidden/paused as designed | POST /vendors/{id}/status |

## F10 Pro vendor subscription plan: subscribe and downgrade
Module `vendor_subscriptions` (default off). Verified (code): plan routes /subscription-plans/{my-subscription,subscribe,keep,billing-portal}; DELETE subscribe cancels; a downgrade to a lower plan is scheduled for period end and can be taken back via /keep (VendorSubscriptionService, SubscriptionPlanController).
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | admin | Settings > Features: turn module on; Settings > Vendor: create plans | Plans listed | wpss_pro_subscription_plans |
| 2 | vendor | /dashboard/subscription/: subscribe to paid plan (Stripe) | Plan active; listing limit follows plan | POST /subscription-plans/subscribe; wpss_pro_vendor_subscriptions |
| 3 | vendor | Choose lower plan | "Changes at <period end>" banner, current limits kept until then | scheduled downgrade user meta |
| 4 | vendor | Keep plan | Banner gone | POST /subscription-plans/keep |
| 5 | vendor | Exceed limit after downgrade | New listing refused, existing stay | POST /services 4xx |
| 6 | admin | Module off | Section/ page not reachable; routes stay registered (see SCREEN-CATALOG) | /dashboard/subscription/ shows "not available" |

## F11 Privacy: export and erase
Code: PersonalData registers wp_privacy_personal_data_exporters/erasers (groups wpss-orders and others); AccountDeletionService + Pro ProAccountDeletion; dashboard profile has AJAX wpss_export_data.
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | admin | Tools > Export Personal Data for a buyer | Export contains Marketplace orders, billing details, messages groups | export zip groups wpss-* |
| 2 | admin | Tools > Erase Personal Data | Personal fields anonymised; orders needed for accounting retained with message | DB rows anonymised, wpss_audit_log |
| 3 | member | Profile: export my data | Download generated | AJAX wpss_export_data |
| 4 | member | Delete account with open order / vendor with balance | Refused with reason or cascades per DataCascadeHandler (assumed, confirm) | status; wallet |
| 5 | admin | Uninstall with delete_data_on_uninstall off | Data kept | tables remain |

## F12 Milestones, extensions, tips
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | vendor | Propose milestone with price | Buyer sees offer; tax applies as order | POST /orders/{order_id}/milestones |
| 2 | buyer | Pay milestone | Milestone paid, vendor submits, buyer approves or requests revision | POST /milestones/{id}/pay, /submit, /approve, /request-revision |
| 3 | vendor | Request deadline extension | Buyer accepts or declines | POST /orders/{order_id}/extension; /extensions/{id}/decline |
| 4 | buyer | Decline milestone | Marked declined | POST /milestones/{id}/decline |

## F13 First run: setup wizard and owner configuration
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | admin | Activate plugin | 13 pages created and mapped (wpss_pages), role wpss_vendor created | option wpss_pages |
| 2 | admin | Setup wizard (admin.php?page=wpss-setup-wizard) | Steps save and can be revisited after completion | options |
| 3 | admin | Settings every tab (#general ... #advanced) | Each form saves independently; no unsaved sibling lost | option rows |
| 4 | visitor | Zero-config path: /services/ -> service -> checkout | Completes with only the Terms notice | CORE_PATHS C-2 |
| 5 | admin | Pro: Features tab toggles a module | Related tab/section/menu appears or goes | wpss_modules option |

## F14 Messages and notifications
| # | Actor | Action | Expected | Evidence |
|---|---|---|---|---|
| 1 | buyer | Contact vendor from service | Conversation created | POST /conversations/.../messages |
| 2 | vendor | Reply; send custom offer | Offer card in thread | POST /conversations/{id}/offers |
| 3 | both | Notifications: filter, mark read, mark all | Unread count drops and survives reload | GET /notifications/unread-count |
| 4 | both | Realtime on | Private-channel auth works | POST /realtime/auth 200 |
| 5 | admin | Disable an event in Settings > Emails | No email, in-app kept per setting | wpss_notifications[notify_*] |
