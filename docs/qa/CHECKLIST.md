# Per-surface walk checklist

The release walk, one surface at a time. Each surface below is a key in [`smoke-surfaces.json`](smoke-surfaces.json), so a change to a mapped file re-walks that surface only. A file that maps to no surface (design-system CSS, `frontend.js`, `src/Core`, `src/Models`, `src/Database`, `src/Services`, `src/functions`) re-walks everything.

Run it with Playwright MCP, one browser, one surface at a time. Each row is a `browser_navigate` plus one `browser_evaluate` that returns a measured value. A screenshot is evidence for a human, not the assertion.

## How a row is run

| Step | Rule |
|---|---|
| Role | `?autologin=<login>` only when logged out; log out via `/wp-login.php?action=logout` first |
| Widths | 1280 and 390 for any row that renders UI |
| Overflow | `document.documentElement.scrollWidth <= innerWidth` |
| Console | `browser_console_messages` level error: a first-party error fails the row |
| Mode | combo (Free + Pro) first, then Free only; mark Pro-only rows `Pro` |
| Money surfaces | cart, checkout, earnings, analytics-and-ledger are walked last, after the rest is green |
| Untested | a row the walker could not run (denied action, missing fixture) is `UNTESTED` with the reason, never skipped silently |

Cycle: 2.1.0. Every row starts OPEN each release; earlier results are in git history.

Status per row: OPEN, FOUND (card), FIXED (commit), VERIFIED (by someone other than the author), ACCEPTED (reason + card).

## Surfaces

### cart, checkout (money, last)
| id | role | check | assertion | status |
|---|---|---|---|---|
| CART-1 | buyer | add a service with an add-on, open the cart | line total = package + add-on; tax row present when tax is on | OPEN |
| CART-2 | banned buyer | add to cart | refused with a visible notice, cart unchanged | OPEN |
| CHK-1 | buyer | standalone checkout, then Woo block checkout | order created with revisions, deadline, tax meta | OPEN |
| CHK-2 | buyer | pay twice (double click, replay) | one order, one ledger row | OPEN |

### publish, moderation, admin-service-list
| id | role | check | assertion | status |
|---|---|---|---|---|
| PUB-1 | vendor | create via wizard, then via dashboard, then via REST | the same limit refusal on all three | OPEN |
| PUB-2 | vendor | edit a live approved service | goes back to review when moderation is on | OPEN |
| PUB-3 | vendor | pause a service | listed state matches the label (see card: pause control) | OPEN |
| MOD-1 | admin | open the moderation queue with moderation on | pending services listed, approve and reject change status once | OPEN |
| ASL-1 | admin | service list table | pagination, status filter, no overflow at 390 | OPEN |

### dashboard-sections, vendor-doors, notifications
| id | role | check | assertion | status |
|---|---|---|---|---|
| DASH-1 | vendor | open every section (services, sales, earnings, portfolio, messages, profile, create, orders, requests, reviews) | HTTP 200, no PHP notice, no overflow at 390 | OPEN |
| DASH-2 | vendor | delete a service that has a paid order | refused with a message, row stays | OPEN |
| DASH-3 | suspended vendor | open the dashboard and the portfolio | standing message shown, new-activity buttons absent | OPEN |
| BUY-1 | buyer | dashboard orders, requests, favorites, messages, notifications, disputes and the orders page at 390 | HTTP 200, no PHP notice, no overflow | OPEN |
| NOT-1 | buyer | open notifications, mark one read | unread count drops by one, state survives reload | OPEN |

### order-view, order-titles-and-tax
| id | role | check | assertion | status |
|---|---|---|---|---|
| ORD-1 | buyer, vendor | open an order, a request order, a milestone and an extension | title is never empty or "No service linked" where a title exists | OPEN |
| ORD-2 | buyer | order with tax on top and tax included | totals and the VAT line agree with the order meta | OPEN |
| ORD-3 | buyer | open a dispute, add evidence after it is resolved | evidence refused | OPEN |
| TAX-1 | buyer | checkout with a company and a valid EU VAT number, then an invalid one | reverse charge only for the valid number; quote total = charged total = order total | OPEN |
| TAX-2 | buyer, admin | download the invoice of two paid orders | gap-free numbers with the prefix; seller and buyer tax numbers printed | OPEN |
| TAX-3 | admin | tax report for this month | totals equal the sum of the orders' tax meta; test sales counted only under "Reports only" | OPEN |

### owner-decisions, admin-screens
| id | role | check | assertion | status |
|---|---|---|---|---|
| OWN-1 | admin | resolve a report twice, assign a dispute to the same admin twice | one audit row, no second mail | OPEN |
| OWN-2 | admin | ban a member, then try to buy as them | purchase refused with the standing message | OPEN |
| ADM-1 | admin | open every admin screen (vendors, orders, disputes, withdrawals, review moderation, reports, audit log, settings, setup wizard, moderation, create order, service and request lists) | HTTP 200, no PHP notice, no overflow at 1280 | OPEN |
| ADM-2 | admin | audit log filter and pagination | filter narrows rows, page 2 loads | OPEN |

### rest-api, blocks, reviews-and-service-page
| id | role | check | assertion | status |
|---|---|---|---|---|
| API-1 | each role | the REST routes of journey 08 | 401 or 403 where the role must not act, tax present in the order payload | OPEN |
| BLK-1 | admin | insert each block in the editor, then view the page | block renders, no console error | OPEN |
| SVC-1 | visitor | home, vendors, buyer requests and cart at 390 | HTTP 200, no PHP notice, no overflow (cart is the plugin's `/service-cart/`; `/cart/` belongs to WooCommerce) | OPEN |
| SVC-2 | visitor | a suspended seller's service | not listed, page says unavailable | OPEN |

### request-page, vendor-badge
| id | role | check | assertion | status |
|---|---|---|---|---|
| REQ-1 | visitor, vendor | open a buyer request page at 1280 and 390 | budget and details readable, proposal form only for a vendor, no overflow | OPEN |
| BDG-1 | visitor | service card, vendor card and vendor profile of a levelled vendor | the same level badge on all three | OPEN |

### pro-admin-settings
| id | role | check | assertion | status |
|---|---|---|---|---|
| PRO-1 | admin (Pro) | open every Pro settings tab, save one unchanged | HTTP 200, no console error, saved values unchanged | OPEN |

### earnings, analytics-and-ledger (money, last)
| id | role | check | assertion | status |
|---|---|---|---|---|
| ERN-1 | vendor | earnings page, withdrawal request | balance = ledger sum, request creates one row | OPEN |
| ERN-2 | admin | approve the same withdrawal twice | second approve is a no-op | OPEN |
| PLN-1 | vendor (Pro) | subscribe to a paid plan, then downgrade to free | paid time kept until the period ends, then the free plan applies | OPEN |
| ANL-1 | admin (Pro) | analytics and ledger export | totals equal the ledger, export downloads | OPEN |

## Findings register

A row that fails becomes a Basecamp card (project 45156734) and its id goes in the status column as FOUND (card). What each release fixed is in `readme.txt`; the cards hold the evidence, so this file keeps no second list.

## Not walked this cycle

The full journey re-walk, Free-only mode, dark mode, RTL and the theme matrix, EDD and FluentCart rails, a fresh install of each zip, the 2.0.0 to 2.1.0 upgrade path. Rows above stay OPEN until a real run changes them.
