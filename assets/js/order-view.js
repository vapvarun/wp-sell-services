/**
 * WP Sell Services - Order view
 *
 * Cancel-order modal and the vendor's "Quote extra work" (extension) modal on
 * the order view. Requirement copy/thumbnail clicks are owned by
 * WPSS.initRequirementsView() in frontend.js; milestones by milestone-actions.js.
 *
 * Data comes from wp_localize_script as `wpssOrderView`; the REST root and
 * nonce come from `wpssApi` (inline before wp-api-fetch in order-view.php).
 *
 * @package WPSellServices
 * @since   2.1.0
 */

(function () {
	'use strict';

	if (typeof wpssOrderView === 'undefined') {
		return;
	}

	var i18n = wpssOrderView.i18n || {};

	// Cancel button: open modal instead of direct action.
	document.querySelectorAll('.wpss-cancel-btn').forEach(function (btn) {
		btn.addEventListener('click', function (e) {
			e.preventDefault();
			window.wpssModal.open('wpss-cancel-modal');
		});
	});

	// Cancel form submission.
	var cancelForm = document.getElementById('wpss-cancel-form');
	if (cancelForm) {
		// "Other" needs the details; the server refuses it without them too.
		cancelForm.querySelector('[name="reason"]').addEventListener('change', function () {
			var other = 'other' === this.value;
			cancelForm.querySelector('[name="note"]').required = other;
			cancelForm.querySelector('[data-wpss-note-optional]').hidden = other;
			cancelForm.querySelector('[data-wpss-note-required]').hidden = !other;
		});
		cancelForm.addEventListener('submit', function (e) {
			e.preventDefault();

			var orderId = cancelForm.querySelector('[name="order_id"]').value;
			var reason = cancelForm.querySelector('[name="reason"]').value;
			var note = cancelForm.querySelector('[name="note"]').value;
			var btn = cancelForm.querySelector('[type="submit"]');

			if (!reason) {
				return;
			}

			btn.disabled = true;
			btn.textContent = btn.textContent.replace(/\S.+/, i18n.processing);

			fetch(wpssApi.root + 'wpss/v1/orders/' + orderId + '/cancel', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': wpssApi.nonce
				},
				body: JSON.stringify({
					reason: reason,
					note: note
				})
			})
				.then(function (response) { return response.json(); })
				.then(function (data) {
					if (data.code) {
						if (typeof WPSS !== 'undefined' && WPSS.showNotification) {
							WPSS.showNotification(data.message || i18n.cancelFailed, 'error');
						}
						btn.disabled = false;
					} else {
						window.location.reload();
					}
				})
				.catch(function () {
					if (typeof WPSS !== 'undefined' && WPSS.showNotification) {
						WPSS.showNotification(i18n.genericError, 'error');
					}
					btn.disabled = false;
				});
		});
	}

	// Vendor's "Quote extra work" modal. Its nonce is the form's own
	// wpss_extension_nonce field.
	(function () {
		var modal = document.getElementById('wpss-extension-modal');
		if (!modal) return;
		var openBtns = document.querySelectorAll('.wpss-open-extension-modal');
		var form = modal.querySelector('.wpss-extension-form');
		var feedback = modal.querySelector('.wpss-modal__feedback');

		openBtns.forEach(function (btn) { btn.addEventListener('click', function () { window.wpssModal.open(modal); }); });
		modal.addEventListener('wpss:modal:close', function () { if (feedback) { feedback.hidden = true; feedback.textContent = ''; feedback.className = 'wpss-modal__feedback'; } });

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var data = new FormData(form);
			data.append('action', 'wpss_request_extension');
			data.append('order_id', modal.dataset.order);
			data.append('_ajax_nonce', data.get('wpss_extension_nonce'));
			var submitBtn = form.querySelector('button[type=submit]');
			submitBtn.disabled = true;

			fetch(window.ajaxurl || wpssOrderView.ajaxUrl, {
				method: 'POST',
				credentials: 'include',
				body: data
			}).then(function (r) { return r.json(); }).then(function (res) {
				submitBtn.disabled = false;
				if (res && res.success) {
					feedback.hidden = false;
					feedback.className = 'wpss-modal__feedback wpss-modal__feedback--success';
					feedback.textContent = (res.data && res.data.message) || i18n.quoteSent;
					setTimeout(function () { window.location.reload(); }, 800);
				} else {
					feedback.hidden = false;
					feedback.className = 'wpss-modal__feedback wpss-modal__feedback--error';
					feedback.textContent = (res && res.data && res.data.message) || i18n.quoteFailed;
				}
			}).catch(function () {
				submitBtn.disabled = false;
				feedback.hidden = false;
				feedback.className = 'wpss-modal__feedback wpss-modal__feedback--error';
				feedback.textContent = i18n.quoteNetworkError;
			});
		});
	}());
}());
