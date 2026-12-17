/**
 * WP Sell Services Pro - PayPal Payment Integration
 *
 * @package WPSellServicesPro
 * @since   1.0.0
 */

(function($) {
	'use strict';

	const WPSSPayPal = {
		form: null,
		errorElement: null,
		buttonRendered: false,

		/**
		 * Initialize PayPal integration.
		 */
		init: function() {
			const container = document.querySelector('.wpss-paypal-payment');
			if (!container) {
				return;
			}

			// Bind whichever checkout form is on the page: the single-service
			// form or the multi-cart form. Without the multi fallback, this.form
			// was null on the multi-cart page, so is_multi_checkout was never
			// sent and multi-cart PayPal never settled (parity with stripe.js).
			this.form = document.getElementById('wpss-checkout-form')
				|| document.getElementById('wpss-multi-checkout-form');
			this.errorElement = document.getElementById('wpss-paypal-error');

			this.setupEventListeners();
		},

		/**
		 * Set up event listeners.
		 */
		setupEventListeners: function() {
			// The PayPal Smart Button owns the payment flow (it posts to the
			// registered wpss_paypal_create_order / wpss_paypal_capture actions).
			// The generic checkout Pay button stands down for PayPal because our
			// container carries data-wpss-own-submit — previously clicking it
			// posted wpss_paypal_process_payment, an action no one registers, and
			// admin-ajax returned a bare 0 (Basecamp #10110287493). Hide that Pay
			// button whenever PayPal is selected so buyers only see the working
			// PayPal button; restore it when another method is chosen.
			const syncForPayPal = () => {
				const selected = document.querySelector('input[name="payment_method"]:checked');
				const isPayPal = selected && selected.value === 'paypal';

				// Every Pay button: the checkout renders one under the payment
				// method and one in the summary.
				if (this.form) {
					this.form.querySelectorAll('button[type="submit"], .wpss-checkout-button').forEach((btn) => {
						btn.style.display = isPayPal ? 'none' : '';
					});
				}

				if (isPayPal) {
					this.renderPayPalButtons();
				}
			};

			document.querySelectorAll('input[name="payment_method"]').forEach((radio) => {
				radio.addEventListener('change', syncForPayPal);
			});

			// Reflect the initially-selected method on load.
			syncForPayPal();
		},

		/**
		 * Render PayPal buttons.
		 */
		renderPayPalButtons: function() {
			if (this.buttonRendered || typeof paypal === 'undefined') {
				return;
			}

			const buttonContainer = document.getElementById('wpss-paypal-button-container');
			if (!buttonContainer) {
				return;
			}

			this.buttonRendered = true;

			paypal.Buttons({
				style: {
					layout: 'vertical',
					color: 'gold',
					shape: 'rect',
					label: 'paypal',
				},

				// Create order.
				createOrder: async () => {
					this.hideError();

					// Same reason as stripe.js: none of the wpss_paypal_* AJAX
					// actions register a nopriv handler, so a logged-out buyer on
					// an account-at-checkout site would get a bare 0 back. The
					// generic checkout handler stands down for PayPal
					// (data-wpss-own-submit) and publishes its account step, so we
					// await that one instead of writing a second. No-op when the
					// buyer is already signed in.
					if (typeof window.wpssEnsureCheckoutAccount === 'function') {
						try {
							await window.wpssEnsureCheckoutAccount();
						} catch (e) {
							// The account step has already shown the buyer why.
							return Promise.reject(new Error('wpss_account_required'));
						}
					}

					const amount = parseFloat(document.querySelector('input[name="amount"]')?.value || 0);
					const currency = document.querySelector('input[name="currency"]')?.value || 'USD';
					const serviceId = document.querySelector('input[name="service_id"]')?.value || 0;
					const packageId = document.querySelector('input[name="package_id"]')?.value || 0;

					if (amount <= 0) {
						this.showError(wpssPayPal.i18n.invalidAmount);
						return Promise.reject(new Error('Invalid amount'));
					}

					try {
						const response = await this.createOrder(amount, currency, serviceId, packageId);

						if (!response.success) {
							this.showError(response.data?.message || wpssPayPal.i18n.createFailed);
							document.dispatchEvent(new CustomEvent('wpss:payment-refused'));
							return Promise.reject(new Error(response.data?.message));
						}

						document.getElementById('wpss-paypal-order-id').value = response.data.id;
						return response.data.id;

					} catch (error) {
						console.error('PayPal createOrder error:', error);
						this.showError(wpssPayPal.i18n.error);
						return Promise.reject(error);
					}
				},

				// Capture order.
				onApprove: async (data) => {
					this.setLoading(true);

					try {
						const serviceId = document.querySelector('input[name="service_id"]')?.value || 0;
						const packageId = document.querySelector('input[name="package_id"]')?.value || 0;

						const response = await this.captureOrder(data.orderID, serviceId, packageId);

						if (response.success) {
							window.location.href = response.data.redirect_url;
						} else {
							this.showError(response.data?.message || wpssPayPal.i18n.captureFailed);
							this.setLoading(false);
						}

					} catch (error) {
						console.error('PayPal onApprove error:', error);
						this.showError(wpssPayPal.i18n.error);
						this.setLoading(false);
					}
				},

				// Handle errors.
				onError: (err) => {
					console.error('PayPal error:', err);
					this.showError(wpssPayPal.i18n.error);
				},

				// Handle cancel.
				onCancel: () => {
					this.showError(wpssPayPal.i18n.cancelled);
				},

			}).render(buttonContainer);
		},

		/**
		 * Create PayPal order via AJAX.
		 */
		createOrder: function(amount, currency, serviceId, packageId) {
			// Parity with stripe.js: forward the pay-order / multi-cart routing
			// signals so the server settles the right context (add-ons, an existing
			// order, or a cart) instead of only the single-service case. The server
			// prices from these keys, not from the client amount (BC 10134360358).
			const payOrder = document.querySelector('input[name="pay_order"]')?.value || '';
			const isMulti = (this.form && this.form.id === 'wpss-multi-checkout-form') ? 1 : '';
			const addonIds = document.querySelector('input[name="addon_ids"]')?.value || '';
			return new Promise((resolve) => {
				$.ajax({
					url: wpssPayPal.ajaxUrl,
					type: 'POST',
					data: {
						action: 'wpss_paypal_create_order',
						nonce: wpssPayPal.nonce,
						// Fresh after the guest account step; the page nonce was the visitor's.
						wpss_checkout_nonce: document.querySelector('[name="wpss_checkout_nonce"]')?.value || '',
						amount: amount,
						currency: currency,
						service_id: serviceId,
						package_id: packageId,
						pay_order: payOrder,
						is_multi_checkout: isMulti,
						addon_ids: addonIds,
						...(window.wpssCheckoutSelection ? window.wpssCheckoutSelection() : {}),
						// Saved to the profile before the order is made, so the order snapshot carries it.
						...(window.wpssBillingFields ? window.wpssBillingFields() : {}),
					},
					success: resolve,
					error: () => {
						resolve({ success: false, data: { message: wpssPayPal.i18n.error } });
					},
				});
			});
		},

		/**
		 * Capture PayPal order via AJAX.
		 */
		captureOrder: function(orderId, serviceId, packageId) {
			return new Promise((resolve) => {
				$.ajax({
					url: wpssPayPal.ajaxUrl,
					type: 'POST',
					data: {
						action: 'wpss_paypal_capture',
						nonce: wpssPayPal.nonce,
						// Fresh after the guest account step; the page nonce was the visitor's.
						wpss_checkout_nonce: document.querySelector('[name="wpss_checkout_nonce"]')?.value || '',
						paypal_order_id: orderId,
						service_id: serviceId,
						package_id: packageId,
					},
					success: resolve,
					error: () => {
						resolve({ success: false, data: { message: wpssPayPal.i18n.error } });
					},
				});
			});
		},

		/**
		 * Show error message.
		 */
		showError: function(message) {
			if (this.errorElement) {
				this.errorElement.textContent = message;
				this.errorElement.style.display = 'block';
			}
		},

		/**
		 * Hide error message.
		 */
		hideError: function() {
			if (this.errorElement) {
				this.errorElement.style.display = 'none';
			}
		},

		/**
		 * Set loading state.
		 */
		setLoading: function(loading) {
			const submitButton = this.form?.querySelector('button[type="submit"]');

			if (submitButton) {
				submitButton.disabled = loading;

				if (loading) {
					submitButton.dataset.originalText = submitButton.textContent;
					submitButton.textContent = wpssPayPal.i18n.processing;
				} else if (submitButton.dataset.originalText) {
					submitButton.textContent = submitButton.dataset.originalText;
				}
			}
		},
	};

	// Initialize on DOM ready.
	$(document).ready(function() {
		WPSSPayPal.init();
	});

	// Export for external use.
	window.WPSSPayPal = WPSSPayPal;

})(jQuery);
