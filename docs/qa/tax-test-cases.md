# Tax test cases (2.1.0)

Fixed figures from the Wbcom Tax Standard (`docs/standards/tax.md`, sections 13 and 14).
Each test is listed with the automated test that covers it. Browser runs go at 1440 and 390.

| # | Case | Expected | Automated |
|---|---|---|---|
| 1 | CA/BC GST 5 + PST 7, exclusive | 100.00 = 5.00 + 7.00 = 112.00; 19.99 = 1.00 + 1.40 = 22.39; 49.00 = 2.45 + 3.43 = 54.88 | test-tax-engine |
| 2 | KWD, 3 decimals, 10-fils step | 12.340 = 0.620 + 0.860 = 13.820 | test-tax-engine |
| 3 | Compound QST 9.975% on price plus GST | 100.00 = 5.00 + 10.47 = 115.47 | test-tax-engine |
| 4 | Partial refund 10.00 on the 54.88 sale | tax -1.07 (-0.45 GST, -0.62 PST); the rest (44.88) refunds -4.81; the tax report nets both | test-refund-tax-netting, test-tax-report |
| 5 | Reverse charge | junk or wrong-prefix number taxed with "not valid"; valid DE number from a non-DE seller reverse-charged, "Valid" with the time; VIES down gives "Not verified" reverse charge; exempt buyer pays 0 with the reason; non-EU number saved only; Greece uses EL | test-tax-exemption-reverse-charge |
| 6 | Invoice | gap-free number with the prefix; seller and buyer tax numbers; one line per tax; "Revised <date>" after Edit billing details, amount unchanged | test-invoice |
| 7 | Test sales | no invoice, not in the tax report or Analytics revenue; still in vendor earnings | test-revenue-test-sales |
| 8 | Gateway keys | refused or unchecked new keys are off checkout; keys from before 2.1.0 stay offered | test-gateway-key-check |
| 9 | Remove a saved secret | tick plus save clears it; blank keeps it | test-secret-remove |
| 10 | Stripe Connect | application fee = total - vendor earnings (commission + tax); a refund sends refund_application_fee=true, so Stripe returns the fee pro rata and the vendor nets their WPSS earnings | Pro test-connect-suborder-fee-pretax, test-connect-refund-returns-fee-pro-rata |
| 11 | Real Stripe sandbox | checkout, receipt, invoice, partial refund recorded in `real-processor/2.1.0.md` | manual |

Run one: `wp eval-file wp-content/plugins/wp-sell-services/tests/<name>.php`.
