/**
 * Unified Dashboard JavaScript
 *
 * Handles AJAX interactions for the unified dashboard.
 *
 * @package WPSellServices
 * @since   1.1.0
 */

(function ($) {
	'use strict';

	if (typeof wpssUnifiedDashboard === 'undefined') {
		return;
	}

	const UnifiedDashboard = {
		/**
		 * Initialize the dashboard.
		 */
		init: function () {
			this.bindEvents();
			this.initWalletLedger();
			this.showFlash();
			this.pinThreadToBottom();
		},

		/**
		 * Show the confirmation a submit left for the page it reloaded into.
		 */
		showFlash: function () {
			var text = null;
			try {
				text = window.sessionStorage.getItem('wpssWithdrawalFlash');
				window.sessionStorage.removeItem('wpssWithdrawalFlash');
			} catch (e) {}
			if (text) {
				$('#wpss-withdrawal-message').removeClass('wpss-notice--error').addClass('wpss-notice--success').text(text).show();
			}
		},

		/**
		 * Bind event handlers.
		 */
		bindEvents: function () {
			// Become vendor button
			$(document).on('click', '[data-action="become-vendor"]', this.handleBecomeVendor.bind(this));

			// Request withdrawal button
			$(document).on('click', '[data-action="request-withdrawal"]', this.handleWithdrawal.bind(this));

			// Profile form submission
			$(document).on('submit', '[data-ajax-form="update-profile"]', this.handleProfileUpdate.bind(this));

			// Toggle service status
			$(document).on('click', '.wpss-toggle-status', this.handleToggleStatus.bind(this));

			// Private offers: the vendor sends one, the buyer accepts or declines it.
			$(document).on('submit', '[data-wpss-offer-form]', this.handleOfferSend.bind(this));
			$(document).on('click', '[data-wpss-offer]', this.handleOfferAnswer.bind(this));

			// Delete service
			$(document).on('click', '.wpss-delete-service', this.handleDeleteService.bind(this));
			$(document).on('click', '[data-wpss-rest-action]', this.handleRestAction.bind(this));
			$(document).on('change', '#withdrawal_method', this.handlePayoutMethod.bind(this));
			$(document).on('submit', '#wpss-withdrawal-form, #wpss-payout-form', this.handleWithdrawalSubmit.bind(this));

			// Avatar upload
			$(document).on('click', '#wpss-avatar-upload-btn', this.handleAvatarUpload.bind(this));
			$(document).on('click', '#wpss-avatar-remove-btn', this.handleAvatarRemove.bind(this));

			// Cover image upload
			$(document).on('click', '#wpss-cover-upload-btn', this.handleCoverUpload.bind(this));
			$(document).on('click', '#wpss-cover-remove-btn', this.handleCoverRemove.bind(this));

			// Buyer request management
			$(document).on('click', '.wpss-close-request', this.handleCloseRequest.bind(this));
			$(document).on('click', '.wpss-reopen-request', this.handleReopenRequest.bind(this));
			$(document).on('click', '.wpss-delete-request', this.handleDeleteRequest.bind(this));
			// Post a request and Edit request: one submit flow, told apart by the form's config.
			$(document).on('submit', '[data-wpss-request-form]', this.handleRequestSubmit.bind(this));
			$(document).on('change', '#request_attachments', this.handleRequestFilesPick.bind(this));
			$(document).on('click', '.wpss-request-files__remove', function () {
				$(this).closest('.wpss-request-files__item').remove();
			});

			// Messages section: reply in an open thread.
			$(document).on('submit', '#wpss-reply-form', this.handleReplySubmit.bind(this));
			$(document).on('change', '#wpss-reply-attachments', this.handleReplyFilesPick);

			// Portfolio
			$(document).on('click', '#wpss-portfolio-add-btn', this.handlePortfolioAdd.bind(this));
			$(document).on('click', '.wpss-portfolio-edit', this.handlePortfolioEdit.bind(this));
			$(document).on('click', '.wpss-portfolio-delete', this.handlePortfolioDelete.bind(this));
			$(document).on('click', '.wpss-portfolio-toggle-featured', this.handlePortfolioToggleFeatured.bind(this));
			$(document).on('submit', '#wpss-portfolio-form', this.handlePortfolioSave.bind(this));
			$(document).on('click', '#wpss-portfolio-upload-media', this.handlePortfolioMediaUpload.bind(this));
			$(document).on('click', '.wpss-portfolio-media-remove', this.handlePortfolioMediaRemove.bind(this));

			// Favorites — unfavorite from the saved grid.
			$(document).on('click', '.wpss-favorites__remove', this.handleFavoriteRemove.bind(this));

			// Wallet ledger — load the next page of transactions.
			$(document).on('click', '#wpss-wallet-load-more', this.handleWalletLoadMore.bind(this));

			// Collapsed nav (under 480px): Menu opens the list, picking a section closes it.
			$(document).on('click', '.wpss-dashboard__nav-toggle', this.handleNavToggle);
			$(document).on('click', '.wpss-dashboard__nav-item, .wpss-dashboard__drawer-close', this.closeNav);
			// The open drawer's backdrop is the sidebar's ::after, so a click on
			// it lands on the sidebar itself.
			$(document).on('click', '.wpss-dashboard__sidebar--open', function (e) {
				if (e.target === e.currentTarget) {
					this.closeNav();
				}
			}.bind(this));
			$(document).on('keydown', function (e) {
				var $drawer = $('.wpss-dashboard__sidebar--open .wpss-dashboard__drawer');
				if (!$drawer.length) {
					return;
				}
				if ('Escape' === e.key) {
					this.closeNav();
					return;
				}
				// Keep Tab inside the open drawer: it is a modal panel.
				if ('Tab' === e.key) {
					var $f = $drawer.find('a[href], button:not([disabled])').filter(':visible');
					var first = $f.get(0);
					var last = $f.get($f.length - 1);
					if (e.shiftKey && document.activeElement === first) {
						e.preventDefault();
						last.focus();
					} else if (!e.shiftKey && document.activeElement === last) {
						e.preventDefault();
						first.focus();
					} else if (!$.contains($drawer.get(0), document.activeElement)) {
						e.preventDefault();
						first.focus();
					}
				}
			}.bind(this));

			// Reviews section: vendor reply, through the same REST route the app uses.
			$(document).on('submit', '.wpss-review-reply-form', this.handleReviewReply.bind(this));
		},

		/**
		 * Toggle the collapsed dashboard nav.
		 *
		 * @param {Event} e Click event.
		 */
		handleNavToggle: function (e) {
			var $btn = $(e.currentTarget);
			var open = $btn.attr('aria-expanded') !== 'true';

			$btn.attr('aria-expanded', open ? 'true' : 'false');
			$btn.closest('.wpss-dashboard__sidebar').toggleClass('wpss-dashboard__sidebar--open', open);
			$('html').toggleClass('wpss-drawer-open', open);
			if (open) {
				$('#wpss-dashboard-drawer .wpss-dashboard__drawer-close').trigger('focus');
			}
		},

		/**
		 * Close the collapsed dashboard nav.
		 */
		closeNav: function () {
			var $toggle = $('.wpss-dashboard__sidebar--open')
				.removeClass('wpss-dashboard__sidebar--open')
				.find('.wpss-dashboard__nav-toggle')
				.attr('aria-expanded', 'false');
			$('html').removeClass('wpss-drawer-open');
			$toggle.trigger('focus');
		},

		// Current page already loaded into the wallet ledger.
		walletPage: 0,

		/**
		 * Boot the wallet transactions ledger on the earnings/wallet section.
		 *
		 * Reads the additive, read-only GET /wallet/transactions endpoint
		 * (standard list envelope: items at the response root, total in the
		 * X-WP-Total header) and renders the vendor's credit/debit history.
		 * No-ops on sections that don't contain the ledger container.
		 */
		initWalletLedger: function () {
			if (!$('#wpss-wallet-transactions').length) {
				return;
			}
			this.walletPage = 0;
			this.loadWalletTransactions(1);
		},

		/**
		 * Handle the "Load more" click in the wallet ledger.
		 *
		 * @param {Event} e Click event.
		 */
		handleWalletLoadMore: function (e) {
			e.preventDefault();
			this.loadWalletTransactions(this.walletPage + 1);
		},

		/**
		 * Fetch and render one page of wallet transactions.
		 *
		 * @param {number} page Page number to request (1-based).
		 */
		loadWalletTransactions: function (page) {
			var self = this;
			var $list = $('#wpss-wallet-transactions');
			var $more = $('#wpss-wallet-load-more');
			var i18n = (wpssUnifiedDashboard && wpssUnifiedDashboard.i18n) || {};
			var perPage = parseInt($list.data('per-page'), 10) || 10;
			var restPath = $list.data('rest-path') || 'wallet/transactions';

			$more.prop('disabled', true);
			$list.attr('aria-busy', 'true');

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + restPath,
				type: 'GET',
				data: { page: page, per_page: perPage, from: $list.attr('data-from') || undefined, to: $list.attr('data-to') || undefined },
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				}
			}).done(function (transactions, status, xhr) {
				var total = parseInt(xhr.getResponseHeader('X-WP-Total'), 10) || 0;
				self.renderWalletTransactions(transactions || [], page);
				self.walletPage = page;

				// Show "Load more" while there are more rows than rendered so far.
				if (page * perPage < total) {
					$more.show().prop('disabled', false);
				} else {
					$more.hide();
				}
			}).fail(function () {
				if (self.walletPage === 0) {
					$list.html(
						'<p class="wpss-text-muted">' +
						(i18n.walletLoadFailed) +
						'</p>'
					);
				} else {
					$more.prop('disabled', false);
					WPSS.showNotification(i18n.walletLoadFailed, 'error');
				}
			}).always(function () {
				$list.attr('aria-busy', 'false');
			});
		},

		/**
		 * Render wallet transaction rows into the ledger container.
		 *
		 * @param {Array}  transactions Rows from GET /wallet/transactions.
		 * @param {number} page         Page that produced these rows.
		 */
		renderWalletTransactions: function (transactions, page) {
			var i18n = (wpssUnifiedDashboard && wpssUnifiedDashboard.i18n) || {};
			var $list = $('#wpss-wallet-transactions');

			if (page === 1) {
				$list.empty();
			}

			if (page === 1 && !transactions.length) {
				$list.html(
					'<p class="wpss-text-muted">' +
					(i18n.walletEmpty) +
					'</p>'
				);
				return;
			}

			var $tbody;
			if (page === 1) {
				var $table = $(
					'<div class="wpss-table-responsive">' +
						'<table class="wpss-table wpss-table--stack wpss-wallet__table">' +
							'<thead><tr>' +
								'<th>' + (i18n.walletColDate) + '</th>' +
								'<th>' + (i18n.walletColType) + '</th>' +
								'<th>' + (i18n.walletColDescription) + '</th>' +
								'<th class="wpss-wallet__amount-col">' + (i18n.walletColAmount) + '</th>' +
							'</tr></thead>' +
							'<tbody></tbody>' +
						'</table>' +
					'</div>'
				);
				$list.append($table);
				$tbody = $table.find('tbody');
			} else {
				$tbody = $list.find('.wpss-wallet__table tbody');
			}

			var self = this;
			transactions.forEach(function (txn) {
				$tbody.append(self.buildWalletRow(txn, i18n));
			});

			if (window.lucide && typeof window.lucide.createIcons === 'function') {
				window.lucide.createIcons();
			}
		},

		/**
		 * Build one wallet ledger <tr> from a transaction row. All dynamic
		 * values are inserted via jQuery .text() so they are escaped.
		 *
		 * @param {Object} txn  Transaction row.
		 * @param {Object} i18n Localized strings.
		 * @return {jQuery} The row element.
		 */
		buildWalletRow: function (txn, i18n) {
			var amount = parseFloat(txn.amount) || 0;
			// Trust the server's is_debit. Debits are stored POSITIVE — the sign
			// is applied on read from the debit-type list — so inferring it from
			// amount < 0 rendered every withdrawal as "+90.00", a payout that
			// looked like a credit. Falls back to the sign for older payloads.
			var isDebit = ( typeof txn.is_debit !== 'undefined' ) ? !! txn.is_debit : ( amount < 0 );
			var $row = $('<tr>').addClass(isDebit ? 'wpss-wallet__row--debit' : 'wpss-wallet__row--credit');

			// Formatted by the server in the display timezone; never the browser's.
			var dateText = txn.created_at_label || '';

			var typeLabel = (txn.type || '').replace(/[_-]+/g, ' ').replace(/\b\w/g, function (c) {
				return c.toUpperCase();
			});

			// data-label: the column name each cell shows when the table stacks
			// into rows on a phone (.wpss-table--stack).
			$('<td>').attr('data-label', i18n.walletColDate).text(dateText).appendTo($row);
			$('<td>').attr('data-label', i18n.walletColType).append(
				$('<span>').addClass('wpss-badge wpss-badge--' + (txn.type || 'neutral')).text(typeLabel || i18n.walletTypeUnknown)
			).appendTo($row);

			// Description + an optional clickable reference link ("View Order" /
			// "View Tip" / ...). The server resolves reference_url (empty when the
			// reference is not a linkable order), so vendors get a real link to the
			// related order instead of an opaque internal ID.
			var $descCell = $('<td>').attr('data-label', i18n.walletColDescription);
			$('<span>').addClass('wpss-wallet__desc').text(txn.description || '').appendTo($descCell);
			if (txn.reference_url && txn.reference_label) {
				$('<a>')
					.addClass('wpss-wallet__reference-link')
					.attr('href', txn.reference_url)
					.text(txn.reference_label)
					.appendTo($descCell);
			}
			$descCell.appendTo($row);

			$('<td>')
				.attr('data-label', i18n.walletColAmount)
				.addClass('wpss-wallet__amount-col wpss-wallet__amount')
				.text((isDebit ? '-' : '+') + (txn.amount_formatted || window.wpssMoney.format(Math.abs(amount))))
				.appendTo($row);

			return $row;
		},

		/**
		 * Remove a service from the favorites grid and update the empty state
		 * if the grid becomes empty.
		 *
		 * @param {Event} e Click event.
		 */
		handleFavoriteRemove: function (e) {
			e.preventDefault();
			e.stopPropagation();

			var $button = $(e.currentTarget);
			var serviceId = parseInt($button.data('service-id'), 10);
			if (!serviceId || $button.prop('disabled')) {
				return;
			}

			var $card = $button.closest('.wpss-favorites__card');
			$button.prop('disabled', true);

			var i18n = (wpssUnifiedDashboard && wpssUnifiedDashboard.i18n) || {};

			// Migrated from admin-ajax to the wpss/v1 favorites REST twin:
			// DELETE /favorites/{id}.
			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'favorites/' + serviceId,
				type: 'DELETE',
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				}
			}).done(function (response) {
				if (response && response.success) {
					$card.fadeOut(180, function () {
						$card.remove();
						// If the last card was removed, reload to show the empty state.
						if ($('.wpss-favorites__card').length === 0) {
							window.location.reload();
						} else {
							var $count = $('.wpss-favorites__count');
							if ($count.length && typeof response.count === 'number') {
								$count.text(
									(response.count === 1
										? (i18n.favoriteCountSingular)
										: (i18n.favoriteCountPlural)
									).replace('%d', response.count)
								);
							}
						}
					});
				} else {
					$button.prop('disabled', false);
					WPSS.showNotification((response && response.message) || i18n.favoriteRemoveFailed, 'error');
				}
			}).fail(function () {
				$button.prop('disabled', false);
				WPSS.showNotification(i18n.favoriteRemoveFailed, 'error');
			});
		},

		/**
		 * Handle become vendor button click.
		 *
		 * @param {Event} e Click event.
		 */
		handleBecomeVendor: function (e) {
			e.preventDefault();

			const $button = $(e.currentTarget);
			const originalText = $button.text();

			// The site owner is joining their own marketplace: one click, no dialog.
			const confirmFirst = $button.data('skipConfirm') ? function (message, go) { go(); } : WPSS.showConfirm;

			confirmFirst(wpssUnifiedDashboard.i18n.becomeVendorConfirm, function () {
				$button
					.prop('disabled', true)
					.text(wpssUnifiedDashboard.i18n.processing);

			$.ajax({
				url: wpssUnifiedDashboard.ajaxUrl,
				type: 'POST',
				data: {
					action: 'wpss_become_vendor',
					nonce: wpssUnifiedDashboard.nonce,
					// Read from this button's own panel: the sidebar and the page can both carry one.
					tagline: $button.parent().find('[name="tagline"]').val() || '',
					bio: $button.parent().find('[name="bio"]').val() || ''
				},
				success: function (response) {
					if (response.success) {
						// Redirect to services section
						if (response.data.redirect) {
							window.location.href = response.data.redirect;
						} else {
							window.location.reload();
						}
					} else {
						WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.errorOccurred, 'error');
						$button
							.prop('disabled', false)
							.text(originalText);
					}
				},
				error: function () {
					WPSS.showNotification(wpssUnifiedDashboard.i18n.errorTryAgain, 'error');
					$button
						.prop('disabled', false)
						.text(originalText);
				}
			});
			});
		},

		/**
		 * Handle withdrawal request.
		 *
		 * @param {Event} e Click event.
		 */
		handleWithdrawal: function (e) {
			e.preventDefault();

			// Withdrawal form is handled inline in the earnings/wallet template.
			// Scroll to the withdrawal section if it exists.
			var $section = $('#wpss-withdrawal-form, #wpss-withdraw-form');
			if ($section.length) {
				$('html, body').animate({ scrollTop: $section.offset().top - 100 }, 300);
				$section.find('input[name="amount"]').focus();
			}
		},

		/**
		 * Handle profile form update.
		 *
		 * @param {Event} e Submit event.
		 */
		handleProfileUpdate: function (e) {
			e.preventDefault();

			const $form = $(e.currentTarget);
			const $button = $form.find('button[type="submit"]');
			const originalText = $button.text();

			$button
				.prop('disabled', true)
				.text(wpssUnifiedDashboard.i18n.processing);

			// Build the field set from the form. The whole form is submitted, so
			// force vacation_mode to an explicit 0/1 - an unchecked checkbox is
			// absent from serialize() and would otherwise leave vacation on.
			const data = {};
			$form.serializeArray().forEach(function (f) { data[f.name] = f.value; });
			const $vac = $form.find('[name="vacation_mode"]');
			if ($vac.length && $vac.is(':checkbox')) {
				data.vacation_mode = $vac.is(':checked') ? 1 : 0;
			}

			// REST: PUT /vendors/me for vendors, PUT /me for everyone else.
			//
			// vendors/me writes the wpss_vendor_profiles table - the single
			// canonical store - so intro video, country, city, website, vacation
			// and cover all persist. It also refuses a non-vendor with 403
			// wpss_not_vendor, and this form is shown to buyers too: sending
			// every member there meant a buyer pressing Save was told they were
			// not a vendor while their billing address silently failed to save.
			// Both routes write the account-level fields through the same
			// server-side helper, so the two are not a fork.
			var profileRoute = wpssUnifiedDashboard.isVendor ? 'vendors/me' : 'me';

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + profileRoute,
				method: 'PUT',
				data: data,
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				},
				success: function () {
					// Report through the shared toast rather than injecting an
					// alert at the top of the form: on a long profile form the
					// inline banner appears above the fold the user is not
					// looking at, so a save could look like it did nothing.
					wpssToast(wpssUnifiedDashboard.i18n.profileSaved, 'success');

					$button
						.prop('disabled', false)
						.text(originalText);
				},
				error: function (xhr) {
					const msg = (xhr.responseJSON && xhr.responseJSON.message)
						|| wpssUnifiedDashboard.i18n.errorTryAgain;
					WPSS.showNotification(msg, 'error');
					$button
						.prop('disabled', false)
						.text(originalText);
				}
			});
		},

		/**
		 * Handle toggle service status.
		 *
		 * @param {Event} e Click event.
		 */
		/**
		 * Send a private offer: POST /conversations/{id}/offers, then show it in the thread.
		 */
		handleOfferSend: function (e) {
			e.preventDefault();
			const $form = $(e.currentTarget);
			const $btn = $form.find('button[type="submit"]').prop('disabled', true);
			const data = {};
			$form.serializeArray().forEach(function (f) { data[f.name] = f.value; });

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'conversations/' + $form.data('conversation') + '/offers',
				method: 'POST',
				contentType: 'application/json',
				data: JSON.stringify(data),
				beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce); }
			}).done(function () {
				location.reload();
			}).fail(function (xhr) {
				window.wpssToast((xhr.responseJSON && xhr.responseJSON.message) || wpssUnifiedDashboard.i18n.offerFailed, 'error');
				$btn.prop('disabled', false);
			});
		},

		/**
		 * Accept (then pay) or decline an offer through the buyer's proposal routes.
		 */
		handleOfferAnswer: function (e) {
			const $btn = $(e.currentTarget);
			const accept = 'accept' === $btn.data('wpss-offer');
			const send = function () {
				$btn.closest('.wpss-offer-card__actions').find('button').prop('disabled', true);
				$.ajax({
					url: wpssUnifiedDashboard.restUrl.replace(/wpss\/v1\/$/, '') + String($btn.data('route')).replace(/^\//, ''),
					method: 'POST',
					// A theme's own copy of the card may not carry the price.
					data: accept && undefined !== $btn.data('price') ? { expected_price: $btn.data('price'), expected_terms: $btn.data('terms') } : {},
					beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce); }
				}).done(function (res) {
					if (accept && res && res.checkout_url) {
						window.location.href = res.checkout_url;
						return;
					}
					location.reload();
				}).fail(function (xhr) {
					if (xhr.responseJSON && 'wpss_proposal_changed' === xhr.responseJSON.code) {
						window.wpssConfirm(xhr.responseJSON.message, { confirmText: wpssUnifiedDashboard.i18n.seeChanges }).then(function () { location.reload(); });
						return;
					}
					window.wpssToast((xhr.responseJSON && xhr.responseJSON.message) || wpssUnifiedDashboard.i18n.offerFailed, 'error');
					$btn.closest('.wpss-offer-card__actions').find('button').prop('disabled', false);
				});
			};

			if (accept) {
				send();
				return;
			}

			window.wpssConfirm(wpssUnifiedDashboard.i18n.offerDeclineConfirm, { tone: 'danger' }).then(function (ok) {
				if (ok) {
					send();
				}
			});
		},

		handleToggleStatus: function (e) {
			e.preventDefault();

			const $button = $(e.currentTarget);
			const serviceId = $button.data('service-id');
			const currentStatus = $button.data('current-status');
			// A published service pauses and resumes (stays listed, stops taking
			// orders); a draft publishes. The REST twin takes the target state.
			const isPublished = currentStatus === 'publish';
			const payload = isPublished
				? { paused: String($button.data('paused')) !== '1' }
				: { status: 'publish' };

			$button.prop('disabled', true);

			// Migrated from admin-ajax wpss_update_service_status to the REST
			// twin PUT /services/{id} with the status param (6.0b).
			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'services/' + serviceId,
				type: 'PUT',
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				},
				data: payload,
				success: function (response) {
					var newStatus = response && response.status;
					if (newStatus) {
						var paused = newStatus === 'publish' && !!response.paused;
						$button.data('current-status', newStatus);
						$button.data('paused', paused ? '1' : '0');

						// Match the actual card markup in
						// templates/dashboard/sections/services.php:
						// .wpss-service-card wrapper + .wpss-service-card__status badge.
						const $card = $button.closest('.wpss-service-card');
						const $badge = $card.find('.wpss-service-card__status');
						const labels = {
							publish: wpssUnifiedDashboard.i18n.published,
							paused: wpssUnifiedDashboard.i18n.paused,
							pending: wpssUnifiedDashboard.i18n.pendingReview,
							draft: wpssUnifiedDashboard.i18n.draft
						};
						const shown = paused ? 'paused' : newStatus;
						const badgeStatus = labels[shown] ? shown : 'draft';
						$badge.text(labels[badgeStatus]);
						$badge.removeClass('wpss-status-publish wpss-status-paused wpss-status-pending wpss-status-draft');
						$badge.addClass('wpss-status-' + badgeStatus);

						// With moderation on, Publish sends it to review: the card
						// then has no toggle, as the template renders a pending one.
						if (newStatus === 'pending') {
							$button.remove();
							return;
						}

						// Button label is plain text ("Pause" / "Publish"),
						// matching how the template renders it.
						$button.text(newStatus !== 'publish' ? wpssUnifiedDashboard.i18n.publish : (paused ? wpssUnifiedDashboard.i18n.resume : wpssUnifiedDashboard.i18n.pause));
					} else {
						WPSS.showNotification((response && response.message) || wpssUnifiedDashboard.i18n.errorOccurred, 'error');
					}
					$button.prop('disabled', false);
				},
				error: function (xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.message) || wpssUnifiedDashboard.i18n.errorTryAgain;
					WPSS.showNotification(msg, 'error');
					$button.prop('disabled', false);
				}
			});
		},

		/**
		 * Handle delete service.
		 *
		 * @param {Event} e Click event.
		 */
		/**
		 * Show the detail fields of the chosen payout method.
		 *
		 * @param {Event} e Change event.
		 */
		handlePayoutMethod: function (e) {
			var method = $(e.currentTarget).val();
			$('.wpss-payout-fields').each(function () {
				this.hidden = this.getAttribute('data-payout-method') !== method;
			});
		},

		/**
		 * Request a withdrawal (POST /withdrawals), or save only the payout
		 * details (PUT /withdrawals/profile) while there is nothing to request.
		 * The details sent become the vendor's payout profile; the server checks
		 * they are complete.
		 *
		 * @param {Event} e Submit event.
		 */
		handleWithdrawalSubmit: function (e) {
			e.preventDefault();

			var $form = $(e.currentTarget);
			var saveOnly = 'wpss-payout-form' === $form.attr('id');
			var $button = $form.find('[type="submit"]');
			var $message = $form.find('#wpss-withdrawal-message, [data-payout-message]');
			var method = $form.find('#withdrawal_method').val();
			var amount = parseFloat($form.find('#withdrawal_amount').val());
			var details = {};
			var missing = (!saveOnly && !amount) || !method;

			$form.find('.wpss-payout-fields[data-payout-method="' + method + '"] [data-detail]').each(function () {
				var value = $.trim($(this).val());
				details[$(this).data('detail')] = value;
				if (!value && $(this).data('required')) {
					missing = true;
				}
			});

			var show = function (text, type) {
				$message.removeClass('wpss-notice--success wpss-notice--error').addClass('wpss-notice--' + type).text(text).show();
			};

			if (missing) {
				show(saveOnly ? wpssUnifiedDashboard.i18n.payoutFillRequired : wpssUnifiedDashboard.i18n.withdrawalFillRequired, 'error');
				return;
			}

			$button.prop('disabled', true);

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + (saveOnly ? 'withdrawals/profile' : 'withdrawals'),
				method: saveOnly ? 'PUT' : 'POST',
				contentType: 'application/json',
				data: JSON.stringify(saveOnly ? { method: method, details: details } : { amount: amount, method: method, details: details }),
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				},
				success: function () {
					if (saveOnly) {
						show(wpssUnifiedDashboard.i18n.payoutSaved, 'success');
						$('.wpss-dashboard__payout-banner').remove();
						$button.prop('disabled', false);
						return;
					}
					show(wpssUnifiedDashboard.i18n.withdrawalSubmitted, 'success');
					// The reload refreshes the history list; the reloaded page shows the confirmation again.
					try {
						window.sessionStorage.setItem('wpssWithdrawalFlash', wpssUnifiedDashboard.i18n.withdrawalSubmitted);
					} catch (e) {}
					window.location.reload();
				},
				error: function (xhr) {
					show((xhr.responseJSON && xhr.responseJSON.message) || wpssUnifiedDashboard.i18n.errorOccurred, 'error');
					$button.prop('disabled', false);
				}
			});
		},

		/**
		 * Cancel a pending withdrawal (DELETE /withdrawals/{id}).
		 *
		 * @param {Event} e Click event.
		 */
		/**
		 * A confirmed one-click REST action that changes the section's numbers
		 * (cancel a withdrawal, withdraw a proposal). The button names the
		 * route and method; the section reloads on success.
		 *
		 * Markup: data-wpss-rest-action="withdrawals/12" data-method="DELETE"
		 *         data-confirm="Question shown in the confirm dialog"
		 *
		 * @param {Event} e Click event.
		 */
		handleRestAction: function (e) {
			e.preventDefault();

			const $button = $(e.currentTarget);

			WPSS.showConfirm($button.data('confirm'), function () {
				$button.prop('disabled', true);

				$.ajax({
					url: wpssUnifiedDashboard.restUrl + $button.data('wpss-rest-action'),
					method: $button.data('method') || 'POST',
					beforeSend: function (xhr) {
						xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
					},
					success: function () {
						window.location.reload();
					},
					error: function (xhr) {
						WPSS.showNotification((xhr.responseJSON && xhr.responseJSON.message) || wpssUnifiedDashboard.i18n.errorOccurred, 'error');
						$button.prop('disabled', false);
					}
				});
			});
		},

		handleDeleteService: function (e) {
			e.preventDefault();

			const $button = $(e.currentTarget);
			const serviceId = $button.data('service-id');
			// Card wrapper is .wpss-service-card (the dashboard template), not
			// .wpss-card - without the correct selector the post-delete fadeOut
			// is a no-op and the deleted card stays on screen (twin of the
			// toggle-status selector bug).
			const $card = $button.closest('.wpss-service-card');

			WPSS.showConfirm(wpssUnifiedDashboard.i18n.confirmDelete, function () {
				$button.prop('disabled', true);

				$.ajax({
					url: wpssUnifiedDashboard.ajaxUrl,
					type: 'POST',
					data: {
						action: 'wpss_delete_service',
						nonce: wpssUnifiedDashboard.nonce,
						service_id: serviceId
					},
					success: function (response) {
						if (response.success) {
							$card.fadeOut(300, function () {
								$(this).remove();
							});
						} else {
							WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.errorOccurred, 'error');
							$button.prop('disabled', false);
						}
					},
					error: function () {
						WPSS.showNotification(wpssUnifiedDashboard.i18n.errorTryAgain, 'error');
						$button.prop('disabled', false);
					}
				});
			}, { confirmText: wpssUnifiedDashboard.i18n.deleteConfirmBtn, tone: 'danger' });
		},

		/**
		 * Handle avatar upload via WP media library.
		 *
		 * @param {Event} e Click event.
		 */
		handleAvatarUpload: function (e) {
			e.preventDefault();

			if (this.avatarFrame) {
				this.avatarFrame.open();
				return;
			}

			this.avatarFrame = wp.media({
				title: wpssUnifiedDashboard.i18n.chooseProfilePhoto,
				button: { text: wpssUnifiedDashboard.i18n.useAsProfilePhoto },
				multiple: false,
				library: { type: 'image' }
			});

			this.avatarFrame.on('select', function () {
				var attachment = this.avatarFrame.state().get('selection').first().toJSON();
				var url = attachment.sizes && attachment.sizes.thumbnail
					? attachment.sizes.thumbnail.url
					: attachment.url;

				$('#wpss-avatar-preview').attr('src', url);
				$('#wpss-avatar-id').val(attachment.id);

				// Show remove button if not already visible.
				if ($('#wpss-avatar-remove-btn').length === 0) {
					$('#wpss-avatar-upload-btn').after(
						' <button type="button" class="wpss-btn wpss-btn--sm wpss-btn--link" id="wpss-avatar-remove-btn">' + wpssUnifiedDashboard.i18n.remove + '</button>'
					);
				}
			}.bind(this));

			this.avatarFrame.open();
		},

		/**
		 * Handle avatar removal.
		 *
		 * @param {Event} e Click event.
		 */
		handleAvatarRemove: function (e) {
			e.preventDefault();

			$('#wpss-avatar-id').val('0');
			// Fall back to Gravatar.
			var $img = $('#wpss-avatar-preview');
			var gravatarUrl = $img.data('gravatar') || '';
			if (gravatarUrl) {
				$img.attr('src', gravatarUrl);
			}
			$(e.currentTarget).remove();
		},

		/**
		 * Handle cover image upload via WP media library.
		 *
		 * @param {Event} e Click event.
		 */
		handleCoverUpload: function (e) {
			e.preventDefault();

			if (this.coverFrame) {
				this.coverFrame.open();
				return;
			}

			this.coverFrame = wp.media({
				title: wpssUnifiedDashboard.i18n.selectCoverImage,
				button: { text: wpssUnifiedDashboard.i18n.setCoverImage },
				multiple: false,
				library: { type: 'image' }
			});

			this.coverFrame.on('select', function () {
				var attachment = this.coverFrame.state().get('selection').first().toJSON();
				var url = attachment.sizes && attachment.sizes.large
					? attachment.sizes.large.url
					: attachment.url;

				$('#wpss-cover-preview').attr('src', url).show();
				$('#wpss-cover-placeholder').hide();
				$('#wpss-cover-id').val(attachment.id);

				// Show remove button if not already visible.
				if ($('#wpss-cover-remove-btn').length === 0) {
					$('#wpss-cover-upload-btn').after(
						' <button type="button" class="wpss-btn wpss-btn--sm wpss-btn--link" id="wpss-cover-remove-btn">' + wpssUnifiedDashboard.i18n.remove + '</button>'
					);
				}
			}.bind(this));

			this.coverFrame.open();
		},

		/**
		 * Handle cover image removal.
		 *
		 * @param {Event} e Click event.
		 */
		handleCoverRemove: function (e) {
			e.preventDefault();

			$('#wpss-cover-id').val('0');
			$('#wpss-cover-preview').hide();
			$('#wpss-cover-placeholder').show();
			$(e.currentTarget).remove();
		},

		/**
		 * Handle closing a buyer request (set to draft).
		 *
		 * @param {Event} e Click event.
		 */
		handleCloseRequest: function (e) {
			e.preventDefault();
			var requestId = $(e.currentTarget).data('request-id');

			WPSS.showConfirm(
				wpssUnifiedDashboard.i18n.closeRequestConfirm,
				function () {
					$.ajax({
						url: wpssUnifiedDashboard.ajaxUrl,
						type: 'POST',
						data: {
							action: 'wpss_update_request_status',
							request_id: requestId,
							status: 'draft',
							nonce: wpssUnifiedDashboard.nonce
						},
						success: function (response) {
							if (response.success) {
								WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.requestClosed, 'success');
								location.reload();
							} else {
								WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.requestCloseFailed, 'error');
							}
						}
					});
				}
			);
		},

		/**
		 * Handle reopening a closed buyer request (set to publish).
		 *
		 * @param {Event} e Click event.
		 */
		handleReopenRequest: function (e) {
			e.preventDefault();
			var requestId = $(e.currentTarget).data('request-id');

			WPSS.showConfirm(
				wpssUnifiedDashboard.i18n.reopenRequestConfirm,
				function () {
					$.ajax({
						url: wpssUnifiedDashboard.ajaxUrl,
						type: 'POST',
						data: {
							action: 'wpss_update_request_status',
							request_id: requestId,
							status: 'publish',
							nonce: wpssUnifiedDashboard.nonce
						},
						success: function (response) {
							if (response.success) {
								WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.requestReopened, 'success');
								location.reload();
							} else {
								WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.requestReopenFailed, 'error');
							}
						}
					});
				}
			);
		},

		/**
		 * Handle deleting a buyer request.
		 *
		 * @param {Event} e Click event.
		 */
		handleDeleteRequest: function (e) {
			e.preventDefault();
			var requestId = $(e.currentTarget).data('request-id');

			WPSS.showConfirm(
				wpssUnifiedDashboard.i18n.deleteRequestConfirm,
				function () {
					$.ajax({
						url: wpssUnifiedDashboard.ajaxUrl,
						type: 'POST',
						data: {
							action: 'wpss_delete_request',
							request_id: requestId,
							nonce: wpssUnifiedDashboard.nonce
						},
						success: function (response) {
							if (response.success) {
								WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.requestDeleted, 'success');
								location.reload();
							} else {
								WPSS.showNotification(response.data.message || wpssUnifiedDashboard.i18n.requestDeleteFailed, 'error');
							}
						}
					});
				},
				{ confirmText: wpssUnifiedDashboard.i18n.deleteConfirmBtn, tone: 'danger' }
			);
		},

		/**
		 * Submit the Post a request / Edit request form (wpss_post_request or wpss_update_request).
		 *
		 * The form's data-wpss-request-form carries the AJAX action and the strings for its outcome.
		 *
		 * @param {Event} e Submit event.
		 */
		handleRequestSubmit: function (e) {
			e.preventDefault();

			var $form = $(e.currentTarget);
			var cfg = $form.data('wpss-request-form') || {};
			var $button = $form.find('button[type="submit"]');
			var originalHtml = $button.html();

			// An error stays until it is closed; a new attempt answers the old one.
			$('.wpss-toast--error .wpss-toast__close').trigger('click');

			if ($form.find('.wpss-request-files__item--uploading').length) {
				wpssToast(cfg.uploadWait, 'error');
				return;
			}

			var minBudget = parseFloat($form.find('#request_budget_min').val()) || 0;
			var maxBudget = parseFloat($form.find('#request_budget_max').val()) || 0;

			if (maxBudget > 0 && minBudget > maxBudget) {
				wpssToast(cfg.budgetError, 'error');
				return;
			}

			$button
				.prop('disabled', true)
				.html('<span class="wpss-spinner"></span> ')
				.append(document.createTextNode(cfg.busy));

			$.ajax({
				url: wpssUnifiedDashboard.ajaxUrl,
				type: 'POST',
				data: $form.serialize() + '&action=' + encodeURIComponent(cfg.action),
				success: function (response) {
					if (response.success) {
						var $done = $(
							'<div class="wpss-empty-state wpss-empty-state--compact">' +
								'<div class="wpss-empty-state__icon" style="color: var(--wpss-success);">' +
									'<i data-lucide="check-circle-2" class="wpss-icon wpss-icon--lg" aria-hidden="true"></i>' +
								'</div>' +
								'<h3></h3>' +
							'</div>'
						);
						$done.find('h3').text(cfg.doneTitle);
						if (cfg.doneText) {
							$('<p>').text(cfg.doneText).appendTo($done);
						}
						$('<a class="wpss-btn wpss-btn--primary"></a>')
							.attr('href', (response.data && response.data.redirect) || cfg.viewUrl)
							.text(cfg.viewLabel)
							.appendTo($done);
						$form.empty().append($done);
						if (window.lucide && typeof window.lucide.createIcons === 'function') {
							window.lucide.createIcons();
						}
					} else {
						wpssToast((response.data && response.data.message) || cfg.error, 'error');
						$button.prop('disabled', false).html(originalHtml);
					}
				},
				error: function () {
					wpssToast(cfg.errorRetry, 'error');
					$button.prop('disabled', false).html(originalHtml);
				}
			});
		},

		/**
		 * Request attachments: store each picked file privately at once; the form then carries only the IDs.
		 *
		 * @param {Event} e Change event on #request_attachments.
		 */
		handleRequestFilesPick: function (e) {
			var input = e.currentTarget;
			var $input = $(input);
			var $list = $input.siblings('.wpss-request-files');

			Array.prototype.forEach.call(input.files, function (file) {
				var $item = $('<li class="wpss-request-files__item wpss-request-files__item--uploading"></li>')
					.append($('<span class="wpss-request-files__name"></span>').text(file.name))
					.append($('<span class="wpss-request-files__state"></span>').text($input.data('i18n-uploading')))
					.appendTo($list);
				var body = new FormData();
				body.append('file', file);
				body.append('context', 'request');
				$.ajax({
					url: wpssUnifiedDashboard.restUrl + 'media',
					type: 'POST',
					data: body,
					processData: false,
					contentType: false,
					beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce); }
				}).done(function (media) {
					$item.removeClass('wpss-request-files__item--uploading');
					$item.find('.wpss-request-files__state').remove();
					$item.append($('<input type="hidden" name="attachments[]">').val(media.id));
					$item.append($('<button type="button" class="wpss-btn wpss-btn--ghost wpss-btn--sm wpss-request-files__remove"></button>').text($input.data('i18n-remove')));
				}).fail(function (xhr) {
					$item.remove();
					var msg = (xhr.responseJSON && xhr.responseJSON.message) || $input.data('i18n-failed');
					if (window.wpssToast) {
						window.wpssToast(msg, 'error');
					}
				});
			});
			input.value = '';
		},

		/**
		 * Messages section: send a reply (text plus attachments) to POST /conversations/{id}/messages.
		 *
		 * @param {Event} e Submit event.
		 */
		handleReplySubmit: function (e) {
			e.preventDefault();
			var $form = $(e.currentTarget);
			var $btn = $form.find('button[type="submit"]');
			var label = $btn.text();
			var $textarea = $form.find('textarea[name="message"]');

			if (!$textarea.val().trim()) {
				return;
			}

			$btn.prop('disabled', true).text($form.data('i18n-sending'));

			// FormData: the endpoint parses multipart attachments (wpss_handle_message_attachments).
			var fd = new FormData();
			fd.append('content', $textarea.val());
			var files = $form.find('input[type="file"]')[0];
			if (files && files.files) {
				for (var i = 0; i < files.files.length; i++) {
					fd.append('attachments[]', files.files[i]);
				}
			}

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'conversations/' + $form.find('[name="conversation_id"]').val() + '/messages',
				method: 'POST',
				data: fd,
				processData: false,
				contentType: false,
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				},
				success: function () {
					location.reload();
				},
				error: function (xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.message) || $form.data('i18n-send-failed');
					wpssToast(msg, 'error');
				},
				complete: function () {
					$btn.prop('disabled', false).text(label);
				}
			});
		},

		/**
		 * Name the reply's files the moment they are picked - a file input that shows nothing back looks broken.
		 */
		handleReplyFilesPick: function () {
			var names = [];
			for (var i = 0; i < this.files.length; i++) {
				names.push(this.files[i].name);
			}
			$(this).closest('.wpss-form-group').find('.wpss-messaging__composer-attachments').text(names.join(', '));
		},

		/**
		 * Open thread in the Messages section: start at the newest message.
		 *
		 * Images load after this runs and push the newest message back down, so re-pin on each load.
		 */
		pinThreadToBottom: function () {
			var container = document.querySelector('.wpss-conversation-thread__messages');
			if (!container || !document.getElementById('wpss-reply-form')) {
				return;
			}
			var pin = function () { container.scrollTop = container.scrollHeight; };
			pin();
			container.querySelectorAll('img').forEach(function (img) {
				if (!img.complete) {
					img.addEventListener('load', pin, { once: true });
				}
			});
		},

		/**
		 * Open portfolio modal for adding.
		 */
		handlePortfolioAdd: function (e) {
			e.preventDefault();
			this.resetPortfolioForm();
			$('#wpss-portfolio-modal-title').text(wpssUnifiedDashboard.i18n.addPortfolioItem);
			window.wpssModal.open('wpss-portfolio-modal');
		},

		/**
		 * Open portfolio modal for editing.
		 *
		 * @param {Event} e Click event.
		 */
		handlePortfolioEdit: function (e) {
			e.preventDefault();
			var $item = $(e.currentTarget).closest('.wpss-portfolio__item');
			var itemId = $item.data('item-id');

			this.resetPortfolioForm();
			$('#wpss-portfolio-modal-title').text(wpssUnifiedDashboard.i18n.editPortfolioItem);
			$('#wpss-portfolio-item-id').val(itemId);

			// Populate form from data attributes.
			var title = $item.find('.wpss-portfolio__title').text();
			var description = $item.attr('data-description') || '';
			var externalUrl = $item.attr('data-external-url') || '';
			var tags = $item.attr('data-tags') || '';
			var serviceId = $item.attr('data-service-id') || '0';
			var isFeatured = $item.attr('data-is-featured') === '1';
			var mediaIds = [];
			var mediaThumbs = [];

			try {
				mediaIds = JSON.parse($item.attr('data-media') || '[]');
				mediaThumbs = JSON.parse($item.attr('data-media-thumbs') || '[]');
			} catch (ex) {
				mediaIds = [];
				mediaThumbs = [];
			}

			$('#portfolio-title').val(title);
			$('#portfolio-description').val(description);
			$('#portfolio-external-url').val(externalUrl);
			$('#portfolio-tags').val(tags);
			$('#portfolio-service').val(serviceId);
			$('#portfolio-featured').prop('checked', isFeatured);

			// Restore media preview and hidden field.
			if (mediaIds.length) {
				var $preview = $('#wpss-portfolio-media-preview');
				$preview.empty();
				mediaThumbs.forEach(function (thumbUrl, i) {
					$preview.append(this.portfolioThumb(mediaIds[i], thumbUrl));
				}, this);
				$('#wpss-portfolio-media').val(JSON.stringify(mediaIds));
			}

			window.wpssModal.open('wpss-portfolio-modal');
		},

		/**
		 * Handle portfolio delete.
		 *
		 * @param {Event} e Click event.
		 */
		handlePortfolioDelete: function (e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			var itemId = $btn.data('item-id');

			WPSS.showConfirm(
				wpssUnifiedDashboard.i18n.deletePortfolioConfirm,
				function () {
					$btn.prop('disabled', true);

					$.ajax({
						url: wpssUnifiedDashboard.restUrl + 'portfolio/' + itemId,
						type: 'DELETE',
						beforeSend: function (xhr) {
							xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
						},
						success: function () {
							// The "n of max" counter, the Add button at the cap and the empty state all follow the count.
							$btn.closest('.wpss-portfolio__item').fadeOut(300, function () {
								window.location.reload();
							});
						},
						error: function (xhr) {
							var msg = wpssUnifiedDashboard.i18n.deleteFailed;
							try { msg = JSON.parse(xhr.responseText).message || msg; } catch (ex) {}
							WPSS.showNotification(msg, 'error');
							$btn.prop('disabled', false);
						}
					});
				},
				{ confirmText: wpssUnifiedDashboard.i18n.deleteConfirmBtn, tone: 'danger' }
			);
		},

		/**
		 * Handle portfolio toggle featured.
		 *
		 * @param {Event} e Click event.
		 */
		handlePortfolioToggleFeatured: function (e) {
			e.preventDefault();
			var $btn = $(e.currentTarget);
			var itemId = $btn.data('item-id');

			$btn.prop('disabled', true);

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'portfolio/' + itemId + '/featured',
				type: 'POST',
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				},
				success: function () {
					window.location.reload();
				},
				error: function (xhr) {
					var msg = wpssUnifiedDashboard.i18n.failed;
					try { msg = JSON.parse(xhr.responseText).message || msg; } catch (ex) {}
					WPSS.showNotification(msg, 'error');
					$btn.prop('disabled', false);
				}
			});
		},

		/**
		 * Handle portfolio form save.
		 *
		 * @param {Event} e Submit event.
		 */
		handlePortfolioSave: function (e) {
			e.preventDefault();
			var $form = $(e.currentTarget);
			var $btn = $form.find('button[type="submit"]');
			var originalText = $btn.text();
			var itemId = $form.find('[name="item_id"]').val();
			var isEdit = itemId && itemId !== '0';

			$btn.prop('disabled', true).text(wpssUnifiedDashboard.i18n.processing);

			// Build REST API payload from form fields.
			var mediaVal = $form.find('[name="media"]').val();
			var data = {
				title: $form.find('[name="title"]').val(),
				description: $form.find('[name="description"]').val(),
				external_url: $form.find('[name="external_url"]').val() || '',
				media: mediaVal ? JSON.parse(mediaVal) : [],
				// Sent as typed ("logo, branding"); the route splits it. Sent empty on edit so clearing the field clears the tags.
				tags: $form.find('[name="tags"]').val() || ''
			};
			var serviceId = $form.find('[name="service_id"]').val();
			if (serviceId) {
				data.service_id = parseInt(serviceId, 10);
			}

			// The "Mark as Featured" checkbox. This payload was built from title,
			// description, external_url, media and service_id only, so whatever
			// the vendor did with the checkbox was discarded before the request
			// left the browser - on Add AND on Edit, even though the modal
			// populates it correctly when opening an existing item
			// (Basecamp 10300287069). Always sent, so unticking it on Edit
			// unfeatures rather than being read as "not submitted".
			data.is_featured = $form.find('[name="is_featured"]').is(':checked') ? 1 : 0;

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'portfolio' + (isEdit ? '/' + itemId : ''),
				type: isEdit ? 'PUT' : 'POST',
				contentType: 'application/json',
				data: JSON.stringify(data),
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				},
				success: function () {
					window.wpssModal.close('wpss-portfolio-modal');
					window.location.reload();
				},
				error: function (xhr) {
					var msg = wpssUnifiedDashboard.i18n.saveFailed;
					try { msg = JSON.parse(xhr.responseText).message || msg; } catch (ex) {}
					WPSS.showNotification(msg, 'error');
					$btn.prop('disabled', false).text(originalText);
				}
			});
		},

		/**
		 * Handle portfolio media upload.
		 *
		 * @param {Event} e Click event.
		 */
		handlePortfolioMediaUpload: function (e) {
			e.preventDefault();

			if (this.portfolioMediaFrame) {
				this.portfolioMediaFrame.open();
				return;
			}

			this.portfolioMediaFrame = wp.media({
				title: wpssUnifiedDashboard.i18n.selectPortfolioImages,
				button: { text: wpssUnifiedDashboard.i18n.addToPortfolio },
				multiple: true,
				library: { type: 'image' }
			});

			this.portfolioMediaFrame.on('select', function () {
				var attachments = this.portfolioMediaFrame.state().get('selection').toJSON();
				var ids = attachments.map(function (a) { return a.id; });
				var $preview = $('#wpss-portfolio-media-preview');

				$preview.empty();
				attachments.forEach(function (att) {
					var url = att.sizes && att.sizes.thumbnail ? att.sizes.thumbnail.url : att.url;
					$preview.append(this.portfolioThumb(att.id, url));
				}, this);
				$('#wpss-portfolio-media').val(JSON.stringify(ids));
			}.bind(this));

			this.portfolioMediaFrame.open();
		},

		/**
		 * Post a vendor reply to a review (POST /wpss/v1/reviews/{id}/reply)
		 * and swap the form for the stored response.
		 *
		 * @param {Event} e Submit event.
		 */
		handleReviewReply: function (e) {
			e.preventDefault();
			var $form = $(e.currentTarget);
			var $button = $form.find('button[type="submit"]');
			var i18n = wpssUnifiedDashboard.i18n;
			var reply = $.trim($form.find('textarea[name="reply"]').val());

			if (!reply) {
				return;
			}

			$button.prop('disabled', true);

			$.ajax({
				url: wpssUnifiedDashboard.restUrl + 'reviews/' + $form.data('review-id') + '/reply',
				type: 'POST',
				data: { reply: reply },
				beforeSend: function (xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssUnifiedDashboard.restNonce);
				}
			}).done(function (review) {
				var $reply = $('<div class="wpss-review-reply"><div class="wpss-reply-header"><strong></strong><span class="wpss-reply-date"></span></div></div>');
				$reply.find('strong').text(i18n.sellerResponse);
				$reply.find('.wpss-reply-date').text(review.vendor_reply_human || '');
				$reply.append(review.vendor_reply_html || $('<p>').text(reply));
				$form.replaceWith($reply);
				WPSS.showNotification(i18n.reviewReplySent, 'success');
			}).fail(function (xhr) {
				var message = (xhr.responseJSON && xhr.responseJSON.message) || i18n.reviewReplyFailed;
				WPSS.showNotification(message, 'error');
				$button.prop('disabled', false);
			});
		},

		/**
		 * One staged portfolio image: the thumbnail plus a control to drop it.
		 *
		 * @param {number} id  Attachment ID.
		 * @param {string} url Thumbnail URL.
		 * @return {jQuery} Thumb wrapper.
		 */
		portfolioThumb: function (id, url) {
			var $item = $('<span class="wpss-portfolio-media-item"></span>').attr('data-id', id);
			$('<img class="wpss-portfolio-media-thumb" alt="">').attr('src', url).appendTo($item);
			$('<button type="button" class="wpss-portfolio-media-remove"><span aria-hidden="true">&times;</span></button>')
				.attr('aria-label', wpssUnifiedDashboard.i18n.removeImage)
				.appendTo($item);
			return $item;
		},

		/**
		 * Drop one staged image and keep the hidden id list in step.
		 *
		 * @param {Event} e Click event.
		 */
		handlePortfolioMediaRemove: function (e) {
			e.preventDefault();
			var $item = $(e.currentTarget).closest('.wpss-portfolio-media-item');
			var id = parseInt($item.attr('data-id'), 10);
			var ids = [];

			try {
				ids = JSON.parse($('#wpss-portfolio-media').val() || '[]');
			} catch (ex) {
				ids = [];
			}

			$('#wpss-portfolio-media').val(JSON.stringify(ids.filter(function (v) { return parseInt(v, 10) !== id; })));
			$item.remove();
		},

		/**
		 * Reset portfolio form to defaults.
		 */
		resetPortfolioForm: function () {
			$('#wpss-portfolio-form')[0].reset();
			$('#wpss-portfolio-item-id').val('0');
			$('#wpss-portfolio-media').val('[]');
			$('#wpss-portfolio-media-preview').empty();
		}
	};

	// Initialize when DOM is ready
	$(function () {
		UnifiedDashboard.init();
	});

})(jQuery);
