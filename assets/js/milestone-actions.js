/**
 * WP Sell Services - Milestone actions
 *
 * One wiring for every milestone button on the order view (parent order
 * timeline) and the milestone sub-order view: approve, decline, cancel
 * proposal, submit delivery, request changes and propose a phase.
 *
 * Data comes from wp_localize_script as `wpssMilestones`
 * (see wpss_enqueue_milestone_actions_script()).
 *
 * @package WPSellServices
 * @since   2.1.0
 */

(function () {
	'use strict';

	if (typeof wpssMilestones === 'undefined') {
		return;
	}

	var cfg = wpssMilestones;
	var i18n = cfg.i18n || {};
	var ajaxurl = window.ajaxurl || cfg.ajaxUrl;

	function post(action, payload) {
		var data = new FormData();
		data.append('action', action);
		data.append('_ajax_nonce', cfg.nonce);
		Object.keys(payload).forEach(function (k) { data.append(k, payload[k]); });
		return fetch(ajaxurl, { method: 'POST', credentials: 'include', body: data }).then(function (r) { return r.json(); });
	}

	// Confirm via the design-system modal (wpssConfirm), never native confirm()/
	// alert() - matches the rest of the plugin. Fall back gracefully if wpss-ui
	// ever fails to load.
	function confirmAction(message, tone) {
		if (window.wpssConfirm) {
			return window.wpssConfirm(message, tone ? { tone: tone } : {});
		}
		return Promise.resolve(window.confirm(message));
	}

	function notifyError(message) {
		if (window.wpssToast) { window.wpssToast(message, 'error'); }
		else { window.alert(message); }
	}

	function wireButton(selector, message, tone, action) {
		document.querySelectorAll(selector).forEach(function (btn) {
			btn.addEventListener('click', function () {
				confirmAction(message, tone).then(function (ok) {
					if (!ok) return;
					btn.disabled = true;
					post(action, { milestone_id: btn.dataset.milestone }).then(function (res) {
						if (res && res.success) window.location.reload();
						else { btn.disabled = false; notifyError((res && res.data && res.data.message) || i18n.error); }
					});
				});
			});
		});
	}

	wireButton('.wpss-milestone-approve-btn', i18n.approveConfirm, '', 'wpss_approve_milestone');
	wireButton('.wpss-milestone-decline-btn', i18n.declineConfirm, 'danger', 'wpss_decline_milestone');
	wireButton('.wpss-milestone-delete-btn', i18n.deleteConfirm, 'danger', 'wpss_delete_milestone');

	// One wiring, two modals. The seller's Submit delivery and the buyer's
	// Request changes are the same interaction with a different verb.
	function wireModal(modalId, formClass, openerClass, action, field) {
		var modal = document.getElementById(modalId);
		if (!modal) return;

		var form = modal.querySelector('.' + formClass);
		var feedback = modal.querySelector('.wpss-modal__feedback');

		document.querySelectorAll('.' + openerClass).forEach(function (btn) {
			btn.addEventListener('click', function () {
				window.wpssModal.open(modal);
				var input = form.querySelector('[name=' + field + ']');
				if (input) input.focus();
			});
		});

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var submitBtn = form.querySelector('button[type=submit]');
			var payload = { milestone_id: form.dataset.milestone };
			payload[field] = form.querySelector('[name=' + field + ']').value;
			submitBtn.disabled = true;
			post(action, payload).then(function (res) {
				submitBtn.disabled = false;
				feedback.hidden = false;
				if (res && res.success) {
					feedback.className = 'wpss-modal__feedback wpss-modal__feedback--success';
					feedback.textContent = (res.data && res.data.message) || i18n.done;
					setTimeout(function () { window.location.reload(); }, 700);
				} else {
					feedback.className = 'wpss-modal__feedback wpss-modal__feedback--error';
					feedback.textContent = (res && res.data && res.data.message) || i18n.error;
				}
			});
		});
	}

	wireModal('wpss-milestone-submit-modal', 'wpss-milestone-submit-form', 'wpss-milestone-submit-btn', 'wpss_submit_milestone', 'note');
	wireModal('wpss-milestone-revision-modal', 'wpss-milestone-revision-form', 'wpss-milestone-revision-btn', 'wpss_request_milestone_revision', 'reason');

	// Vendor's "Propose a phase" modal on the parent order view. Its nonce is
	// the form's own wpss_propose_milestone field, not the shared action nonce.
	(function () {
		var modal = document.getElementById('wpss-milestone-modal');
		if (!modal) return;
		var form = modal.querySelector('.wpss-milestone-form');
		var feedback = modal.querySelector('.wpss-modal__feedback');

		document.querySelectorAll('.wpss-open-milestone-modal').forEach(function (b) { b.addEventListener('click', function () { window.wpssModal.open(modal); }); });

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var data = new FormData(form);
			data.append('action', 'wpss_propose_milestone');
			data.append('order_id', form.dataset.order);
			data.append('_ajax_nonce', data.get('wpss_milestone_nonce'));
			var submitBtn = form.querySelector('button[type=submit]');
			submitBtn.disabled = true;
			fetch(ajaxurl, { method: 'POST', credentials: 'include', body: data })
				.then(function (r) { return r.json(); })
				.then(function (res) {
					submitBtn.disabled = false;
					feedback.hidden = false;
					if (res && res.success) {
						feedback.className = 'wpss-modal__feedback wpss-modal__feedback--success';
						feedback.textContent = (res.data && res.data.message) || i18n.sent;
						setTimeout(function () { window.location.reload(); }, 700);
					} else {
						feedback.className = 'wpss-modal__feedback wpss-modal__feedback--error';
						feedback.textContent = (res && res.data && res.data.message) || i18n.error;
					}
				})
				.catch(function () {
					submitBtn.disabled = false;
					feedback.hidden = false;
					feedback.className = 'wpss-modal__feedback wpss-modal__feedback--error';
					feedback.textContent = i18n.networkError;
				});
		});
	}());
}());
