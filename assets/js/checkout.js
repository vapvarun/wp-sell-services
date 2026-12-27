/**
 * Standalone checkout: gateway picker, account step and generic submit.
 *
 * The ONE script for both checkout forms - the single-service / pay-order form
 * (#wpss-checkout-form) and the multi-item cart form (#wpss-multi-checkout-form).
 * Each used to carry its own inline copy and they had drifted. A form opts in
 * with data-wpss-checkout-notice="<id of its notice element>".
 *
 * Gateway scripts (stripe.js, paypal.js, Pro razorpay.js) bind to the same forms
 * by id; this handler stands down for any gateway that declares
 * data-wpss-own-submit, so exactly one listener ever posts a payment.
 *
 * Data comes from wp_localize_script as window.wpssCheckout.
 *
 * @package WPSellServices
 * @since   1.8.0
 */
(function() {
	'use strict';

	var config = window.wpssCheckout || {};
	var i18n = config.i18n || {};

	/*
	 * The billing block's fields as a flat billing_* map, for every gateway to
	 * post with its payment request so the server saves what the buyer typed.
	 * One collector: PayPal and Razorpay used to post none, so their buyers'
	 * addresses were never saved.
	 */
	window.wpssBillingFields = function() {
		var out = {};
		document.querySelectorAll('[data-wpss-billing] [name^="billing_"]').forEach(function(el) {
			out[el.name] = (el.value || '').trim();
		});
		return out;
	};

	/*
	 * Quantity and the full add-on selection, for every gateway that builds its
	 * own create-payment request. Without them the server priced quantity 1 and
	 * dropped dropdown/text add-ons, so the charge did not match the page.
	 * Named fields only: posting the whole form would also send amount,
	 * tax_amount and cart lines, which the server must never read.
	 */
	window.wpssCheckoutSelection = function() {
		var out = {};
		['quantity', 'addon_sel', 'addon_ids'].forEach(function(name) {
			var el = document.querySelector('input[name="' + name + '"]');
			if (el && el.value) {
				out[name] = el.value;
			}
		});
		// The total the buyer is looking at: the server refuses to charge a different one.
		var shown = document.querySelector('form[data-wpss-checkout-notice] input[name="amount"]');
		if (shown && shown.value) {
			out.expected_total = shown.value;
		}
		return out;
	};

	/*
	 * Create the buyer's account BEFORE paying, when they are logged out and
	 * the owner has enabled account-at-checkout.
	 *
	 * The order matters. Every gateway handler requires a logged-in user and
	 * the order row needs a real customer_id, so the account has to exist
	 * first - not after a successful charge, which would leave money taken
	 * against nobody if creation then failed.
	 *
	 * The fresh nonce also matters: WordPress nonces are bound to the user, so
	 * the checkout nonce rendered for a logged-out visitor stops verifying the
	 * instant they are signed in. Without swapping it, the payment request
	 * would fail its own security check with the account already created.
	 *
	 * needsAccount is decided on the server, never here: true only when the
	 * visitor is logged out AND the owner enabled account-at-checkout. The
	 * cart checkout needs a login to have a cart at all, so it is always false
	 * there and this resolves immediately.
	 */
	function initForm(form) {
		// Two Pay buttons (under the payment method and in the summary) submit
		// the same form; they always read and behave the same.
		var submitBtns = form.querySelectorAll('.wpss-checkout-button');

		function setButtons(text, disabled) {
			submitBtns.forEach(function(btn) {
				btn.disabled = disabled;
				var label = btn.querySelector('.wpss-checkout-button__text');
				if (label) {
					label.textContent = text;
				}
			});
		}

		function selectedLabel() {
			var checked = form.querySelector('input[name="payment_method"]:checked');
			var first = submitBtns[0] && submitBtns[0].querySelector('.wpss-checkout-button__text');
			return (checked && checked.getAttribute('data-button-label')) || (first ? first.textContent : '');
		}
		var noticeEl = document.getElementById(form.getAttribute('data-wpss-checkout-notice'));
		var needsAccount = !!config.needsAccount;

		function showNotice(msg, type) {
			if (!noticeEl) {
				return;
			}
			noticeEl.className = 'wpss-notice wpss-notice--' + (type || 'error');
			noticeEl.textContent = msg;
			noticeEl.style.display = 'flex';
			noticeEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
		}

		function hideNotice() {
			if (noticeEl) {
				noticeEl.style.display = 'none';
			}
		}

		function ensureAccount() {
			if (!needsAccount) {
				return Promise.resolve();
			}

			var accountData = new FormData();
			accountData.append('action', 'wpss_checkout_create_account');
			accountData.append('nonce', form.querySelector('[name="wpss_checkout_nonce"]').value);
			accountData.append('checkout_url', window.location.href);

			['billing_first_name', 'billing_last_name', 'billing_email'].forEach(function(name) {
				var field = form.querySelector('[name="' + name + '"]');
				accountData.append(name, field ? field.value : '');
			});

			return fetch(config.ajaxUrl, {
				method: 'POST',
				body: accountData,
				credentials: 'same-origin'
			})
			.then(function(response) { return response.json(); })
			.then(function(data) {
				if (data.success && data.data && data.data.checkout_nonce) {
					form.querySelector('[name="wpss_checkout_nonce"]').value = data.data.checkout_nonce;
					needsAccount = false;
					return;
				}

				var payload = data.data || {};

				if (payload.code === 'account_exists' && payload.login_url && noticeEl) {
					// A link, not a redirect: bouncing the buyer away from a
					// filled-in checkout without asking is worse than telling
					// them what to do next.
					noticeEl.className = 'wpss-notice wpss-notice--error';
					noticeEl.textContent = payload.message + ' ';
					var link = document.createElement('a');
					link.href = payload.login_url;
					link.textContent = i18n.logIn;
					noticeEl.appendChild(link);
					noticeEl.style.display = 'flex';
					noticeEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
					throw new Error('wpss_account_handled');
				}

				showNotice(payload.message || i18n.accountFailed);
				throw new Error('wpss_account_handled');
			});
		}

		// Published so gateways that own their own submit (Stripe, PayPal) can
		// await the same account step instead of each re-implementing it.
		// Assigned at init, not inside the submit handler - that handler returns
		// early for exactly those gateways, so publishing from in there would
		// define the seam only for the buyers who never need it.
		window.wpssEnsureCheckoutAccount = ensureAccount;

		// Show/hide gateway forms + active state on radio change.
		form.querySelectorAll('input[name="payment_method"]').forEach(function(radio) {
			radio.addEventListener('change', function() {
				hideNotice();
				form.querySelectorAll('.wpss-co-method').forEach(function(m) {
					m.classList.remove('wpss-co-method--active');
				});
				form.querySelectorAll('.wpss-gateway-form').forEach(function(gform) {
					gform.style.display = 'none';
				});
				var method = this.closest('.wpss-co-method');
				if (method) {
					method.classList.add('wpss-co-method--active');
				}
				var selected = form.querySelector('.wpss-gateway-form[data-gateway="' + this.value + '"]');
				if (selected) {
					selected.style.display = 'block';
				}
				var trust = form.querySelector('.wpss-co-trust');
				if (trust) {
					trust.hidden = !!this.dataset.manual;
				}
				// The gateway's own words: "Place order" for pay-later methods.
				setButtons(selectedLabel(), false);
			});
		});

		// Click anywhere on a method card to select its radio.
		form.querySelectorAll('.wpss-co-method').forEach(function(method) {
			method.addEventListener('click', function(e) {
				if (e.target.tagName === 'INPUT' || e.target.tagName === 'BUTTON' || e.target.tagName === 'A') {
					return;
				}
				var radio = this.querySelector('input[type="radio"]');
				if (radio && !radio.checked) {
					radio.checked = true;
					radio.dispatchEvent(new Event('change', { bubbles: true }));
				}
			});
		});

		initTaxQuote(form, function() {
			setButtons(selectedLabel(), false);
		});

		form.addEventListener('submit', function(e) {
			e.preventDefault();
			hideNotice();

			var paymentMethod = form.querySelector('input[name="payment_method"]:checked');
			if (!paymentMethod) {
				showNotice(i18n.selectMethod);
				return;
			}

			// Gateways that mount their own payment UI declare
			// data-wpss-own-submit and are bound to this same form by their own
			// script. They MUST confirm with the PSP before an order is created,
			// so this generic handler stands down - otherwise it races them and
			// posts an unconfirmed payment intent (card never charged). They
			// await window.wpssEnsureCheckoutAccount themselves.
			var ownSubmit = form.querySelector('.wpss-gateway-form[data-gateway="' + paymentMethod.value + '"] [data-wpss-own-submit], [data-gateway="' + paymentMethod.value + '"][data-wpss-own-submit]');
			if (ownSubmit) {
				return;
			}

			var restoreText = selectedLabel();
			setButtons(i18n.processing, true);

			function restoreButton() {
				setButtons(restoreText, false);
			}

			ensureAccount().then(function() {
				var formData = new FormData(form);
				formData.append('action', 'wpss_' + paymentMethod.value + '_process_payment');
				// The total on screen: a pay-later rail refuses to place the order at another one.
				var shown = window.wpssCheckoutSelection ? window.wpssCheckoutSelection().expected_total : '';
				if (shown) {
					formData.append('expected_total', shown);
				}
				// Gateway-specific nonce if the gateway renders one (e.g.
				// wpss_test_nonce), otherwise the checkout nonce.
				var gatewayNonce = form.querySelector('[name="wpss_' + paymentMethod.value + '_nonce"]');
				if (gatewayNonce) {
					formData.append('nonce', gatewayNonce.value);
				} else {
					formData.append('nonce', form.querySelector('[name="wpss_checkout_nonce"]').value);
				}

				return fetch(config.ajaxUrl, {
					method: 'POST',
					body: formData,
					credentials: 'same-origin'
				})
				.then(function(response) { return response.json(); })
				.then(function(data) {
					if (data.success && data.data && data.data.redirect_url) {
						window.location.href = data.data.redirect_url;
					} else if (data.success && data.data && data.data.redirect) {
						window.location.href = data.data.redirect;
					} else {
						showNotice((data.data && data.data.message) ? data.data.message : i18n.paymentFailed);
						document.dispatchEvent(new CustomEvent('wpss:payment-refused'));
						restoreButton();
					}
				});
			})
			.catch(function(error) {
				// The account step shows its own message; do not talk over it
				// with a generic payment error.
				if (error && 'wpss_account_handled' === error.message) {
					restoreButton();
					return;
				}
				console.error('Checkout error:', error);
				showNotice(i18n.genericError);
				restoreButton();
			});
		});
	}

	/*
	 * The tax follows the billing address (Wbcom Tax Standard section 4): when the country or state
	 * changes, POST /payments/quote prices the order for it and the summary's tax line, total, the
	 * hidden amount and the Pay labels are replaced with the server's figures. The state field becomes
	 * a list for a country whose states are known, free text otherwise. An existing order (pay_order)
	 * keeps the tax it was agreed at.
	 */
	function initTaxQuote(form, relabel) {
		var section = document.querySelector('[data-wpss-billing]');
		var payOrder = form.querySelector('input[name="pay_order"]');
		if (!section || !config.quoteUrl || (payOrder && payOrder.value)) {
			return;
		}
		var seq = 0;

		function stateField(states) {
			var current = section.querySelector('[name="billing_state"]');
			if (!current) {
				return;
			}
			var codes = Object.keys(states || {});
			var isSelect = current.tagName === 'SELECT';
			if (!codes.length && !isSelect) {
				return;
			}
			var next = document.createElement(codes.length ? 'select' : 'input');
			['id', 'name', 'class', 'autocomplete'].forEach(function(attr) {
				if (current.getAttribute(attr)) {
					next.setAttribute(attr, current.getAttribute(attr));
				}
			});
			next.required = current.required;
			if (codes.length) {
				var blank = document.createElement('option');
				blank.value = '';
				blank.textContent = i18n.selectState || '';
				next.appendChild(blank);
				codes.forEach(function(code) {
					var opt = document.createElement('option');
					opt.value = code;
					opt.textContent = states[code];
					next.appendChild(opt);
				});
				next.value = codes.indexOf(String(current.value).toUpperCase()) > -1 ? String(current.value).toUpperCase() : '';
			} else {
				next.type = 'text';
			}
			current.replaceWith(next);
		}

		function apply(q) {
			var card = form.querySelector('.wpss-co-card--summary');
			var totalRow = card && card.querySelector('.wpss-co-summary-total');
			if (!totalRow) {
				return;
			}
			var taxRow = card.querySelector('.wpss-co-summary-line--tax');
			if (q.tax_line) {
				if (!taxRow) {
					taxRow = document.createElement('div');
					taxRow.className = 'wpss-co-summary-line wpss-co-summary-line--tax';
					taxRow.appendChild(document.createElement('span'));
					taxRow.appendChild(document.createElement('span'));
					totalRow.parentNode.insertBefore(taxRow, totalRow);
				}
				taxRow.children[0].textContent = q.tax_line.label;
				if (q.tax_line.note) {
					// Why no tax (exempt, EU reverse charge) or why a VAT number is still taxed.
					var caption = document.createElement('span');
					caption.className = 'wpss-caption';
					caption.textContent = q.tax_line.note;
					taxRow.children[0].appendChild(document.createTextNode(' '));
					taxRow.children[0].appendChild(caption);
				}
				taxRow.children[1].textContent = q.tax_line.amount;
			} else if (taxRow) {
				taxRow.remove();
			}
			totalRow.lastElementChild.textContent = q.total_formatted;
			var amount = form.querySelector('input[name="amount"]');
			var tax = form.querySelector('input[name="tax_amount"]');
			if (amount) {
				amount.value = q.total;
			}
			if (tax) {
				tax.value = q.tax;
			}
			form.querySelectorAll('input[name="payment_method"]').forEach(function(radio) {
				if (q.button_labels && q.button_labels[radio.value]) {
					radio.setAttribute('data-button-label', q.button_labels[radio.value]);
				}
			});
			relabel();
			// Gateways that drew a payment field for the old amount (Stripe) follow it.
			document.dispatchEvent(new CustomEvent('wpss:checkout-total', { detail: { total: q.total } }));
		}

		function requote(countryChanged) {
			var country = section.querySelector('[name="billing_country"]');
			var state = section.querySelector('[name="billing_state"]');
			var body = Object.assign({
				billing_country: country ? country.value : '',
				billing_state: state && !countryChanged ? state.value : (state && state.tagName !== 'SELECT' ? state.value : ''),
				service_id: (form.querySelector('input[name="service_id"]') || {}).value || '',
				package_id: (form.querySelector('input[name="package_id"]') || {}).value || '',
				is_multi_checkout: form.id === 'wpss-multi-checkout-form' ? 1 : '',
			}, window.wpssCheckoutSelection ? window.wpssCheckoutSelection() : {});
			delete body.expected_total;
			// The tax number decides an EU reverse charge; sent only when the form asks for it.
			var gst = section.querySelector('[name="billing_gst"]');
			if (gst) {
				body.billing_gst = gst.value.trim();
			}
			var mine = ++seq;
			fetch(config.quoteUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.restNonce || '' },
				body: JSON.stringify(body),
			}).then(function(r) {
				return r.ok ? r.json() : null;
			}).then(function(q) {
				// A slower answer for an address already changed again is dropped.
				if (!q || mine !== seq) {
					return;
				}
				if (countryChanged) {
					stateField(q.states);
					var stateEl = section.querySelector('[name="billing_state"]');
					if (stateEl) {
						// Required where a tax rule names a state, else as the owner set it.
						stateEl.required = !!q.state_required || section.getAttribute('data-state-required') === '1';
						var label = section.querySelector('label[for="' + stateEl.id + '"]');
						var star = label && label.querySelector('.wpss-required');
						if (label && stateEl.required && !star) {
							star = document.createElement('span');
							star.className = 'wpss-required';
							star.setAttribute('aria-hidden', 'true');
							star.textContent = '*';
							label.appendChild(document.createTextNode(' '));
							label.appendChild(star);
						} else if (star && !stateEl.required) {
							star.remove();
						}
					}
				}
				apply(q);
			}).catch(function() {
				// The page keeps its total; the server still refuses to charge a different one.
			});
		}

		section.addEventListener('change', function(e) {
			if (e.target.name === 'billing_country') {
				requote(true);
			} else if (e.target.name === 'billing_state' || e.target.name === 'billing_gst') {
				requote(false);
			}
		});

		// A payment was refused (often "The total is now ..."): show the server's price again, so the
		// summary and the amount sent next match it. Every gateway script fires this on a refusal.
		document.addEventListener('wpss:payment-refused', function() {
			requote(false);
		});
	}

	function init() {
		// Hides the theme sidebar via the body.wpss-checkout-page rules the
		// checkout renders. Set on any page carrying the checkout shell,
		// including the sign-in wall, so the layout matches with or without
		// a form.
		if (document.querySelector('.wpss-checkout-page')) {
			document.body.classList.add('wpss-checkout-page');
		}

		document.querySelectorAll('form[data-wpss-checkout-notice]').forEach(initForm);

		// Off-site payment return still confirming: refresh until the webhook settles it.
		if (document.querySelector('[data-wpss-return-poll]')) {
			setTimeout(function() { window.location.reload(); }, 5000);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
