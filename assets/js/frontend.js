/**
 * WP Sell Services - Frontend JavaScript
 *
 * @package WPSellServices
 * @since   1.0.0
 */

(function($) {
	'use strict';

	// Global WPSS object.
	window.WPSS = window.WPSS || {};

	/**
	 * Initialize all components.
	 */
	WPSS.init = function() {
		WPSS.initGallery();
		WPSS.initPackages();
		WPSS.initFAQs();
		WPSS.initMessages();
		WPSS.initOrderActions();
		WPSS.initExtensionDecline();
		WPSS.initReviews();
		WPSS.initModals();
		WPSS.initContactVendor();
		WPSS.initFilterSidebar();
		WPSS.initProposals();
		WPSS.initRequirementsView();
		WPSS.initFavorites();
		WPSS.portfolioServicesOptions();
		WPSS.initCartRemove();
		WPSS.initBecomeVendorPitch();
		WPSS.initPublicSignup();
	};

	/**
	 * Cart page: remove an item (templates/cart/cart.php).
	 */
	WPSS.initCartRemove = function() {
		$( '.wpss-remove-cart-item' ).on( 'click', function() {
			var $btn     = $( this );
			var $item    = $btn.closest( '.wpss-cart-item' );
			var itemKey  = $btn.data( 'item-key' );
			var nonce    = ( typeof wpssData !== 'undefined' && wpssData.cartNonce ) ? wpssData.cartNonce : '';

			if ( ! itemKey || ! nonce ) {
				return;
			}

			$item.addClass( 'is-removing' );

			$.ajax( {
				url:    ( typeof wpssData !== 'undefined' && wpssData.ajaxUrl ) ? wpssData.ajaxUrl : ajaxurl,
				type:   'POST',
				data:   {
					action:   'wpss_remove_cart_item',
					nonce:    nonce,
					item_key: itemKey,
				},
				success: function( response ) {
					if ( response.success ) {
						$item.slideUp( 250, function() {
							$item.remove();

							// Update cart count in header if element exists.
							var newCount = parseInt( response.data.cart_count, 10 ) || 0;
							$( '.wpss-cart-count' ).text( newCount );
							if ( typeof wpssData !== 'undefined' ) {
								wpssData.cartCount = newCount;
							}

							// Show empty state if no items remain.
							if ( $( '.wpss-cart-item' ).length === 0 ) {
								location.reload();
								return;
							}

							// The summary's totals are the server's: re-render it rather than redo the sums here.
							$( '.wpss-cart-summary' ).load( window.location.href + ' .wpss-cart-summary > *' );
						} );
					} else {
						$item.removeClass( 'is-removing' );
					}
				},
				error: function() {
					$item.removeClass( 'is-removing' );
				},
			} );
		} );
	};

	/**
	 * Become a Vendor page: the one-click "Register as vendor" button
	 * ([wpss_vendor_registration], Shortcodes::vendor_registration()).
	 *
	 * Nonce, redirect and the short error come from the button's data-* attributes.
	 */
	WPSS.initBecomeVendorPitch = function() {
		var btn = document.querySelector( '[data-wpss-become-vendor]' );
		if ( ! btn ) {
			return;
		}
		var label  = btn.textContent.trim();
		var config = window.wpssData || {};
		var i18n   = config.i18n || {};

		btn.addEventListener( 'click', function() {
			btn.disabled = true;
			btn.textContent = i18n.processing;
			var xhr = new XMLHttpRequest();
			xhr.open( 'POST', config.ajaxUrl );
			xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
			xhr.onload = function() {
				try {
					var r = JSON.parse( xhr.responseText );
					if ( r.success ) {
						window.location.href = r.data.redirect || btn.dataset.redirect;
					} else {
						window.wpssToast( r.data.message || btn.dataset.error, 'error' );
						btn.disabled = false;
						btn.textContent = label;
					}
				} catch ( e ) {
					window.wpssToast( i18n.error, 'error' );
					btn.disabled = false;
					btn.textContent = label;
				}
			};
			var body = 'action=wpss_become_vendor&nonce=' + encodeURIComponent( btn.dataset.nonce );
			document.querySelectorAll( '.wpss-vr .wpss-application-fields [name]' ).forEach( function( field ) {
				body += '&' + field.name + '=' + encodeURIComponent( field.value );
			} );
			xhr.send( body );
		} );
	};

	/**
	 * Public sign-up form (PublicSignup::render_form()).
	 *
	 * Status strings come from the form's data-* attributes.
	 */
	WPSS.initPublicSignup = function() {
		var form = document.querySelector( '[data-wpss-signup-form]' );
		if ( ! form ) { return; }
		var ajaxUrl = ( window.wpssData || {} ).ajaxUrl;
		var submitBtn = form.querySelector( '.wpss-signup-form__submit' );
		var submitLabel = submitBtn.textContent;
		var fieldIds = [ 'wpss-signup-display-name', 'wpss-signup-email', 'wpss-signup-password' ];
		var fieldByName = {
			display_name: 'wpss-signup-display-name',
			email: 'wpss-signup-email',
			password: 'wpss-signup-password'
		};

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();

			// Clear stale errors from any previous attempt.
			if ( window.WpssFormError ) {
				fieldIds.forEach( function ( id ) { window.WpssFormError.clear( id ); } );
				window.WpssFormError.summary( form, [] );
			}

			submitBtn.disabled = true;
			submitBtn.textContent = form.dataset.busyLabel;

			var formData = new FormData( form );
			fetch( ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( res && res.success && res.data && res.data.redirect ) {
						window.location.href = res.data.redirect;
						return;
					}

					var msg = ( res && res.data && res.data.message ) || form.dataset.error;
					var fieldName = res && res.data && res.data.field;

					if ( window.WpssFormError ) {
						if ( fieldName && fieldByName[ fieldName ] ) {
							window.WpssFormError.show( fieldByName[ fieldName ], msg );
						}
						window.WpssFormError.summary( form, [ msg ] );
						window.WpssFormError.scrollToFirst( form );
					}

					submitBtn.disabled = false;
					submitBtn.textContent = submitLabel;
				} )
				.catch( function () {
					var fallback = form.dataset.networkError;
					if ( window.WpssFormError ) {
						window.WpssFormError.summary( form, [ fallback ] );
					}
					submitBtn.disabled = false;
					submitBtn.textContent = submitLabel;
				} );
		} );
	};

	/**
	 * Update mini-cart indicator with current cart count.
	 *
	 * @param {number} count Cart item count.
	 */
	WPSS.updateMiniCart = function(count) {
		var $miniCart = $('#wpss-mini-cart');
		var $count = $('.wpss-cart-count');

		$count.text(count);

		if (count > 0) {
			$miniCart.show();
		} else {
			$miniCart.hide();
		}
	};

	/**
	 * Service Gallery.
	 */
	WPSS.initGallery = function() {
		const $gallery = $('.wpss-service-gallery');

		if (!$gallery.length) {
			return;
		}

		$gallery.on('click', '.wpss-gallery-thumb', function() {
			const $thumb = $(this);
			const $main = $gallery.find('.wpss-gallery-active');
			const src = $thumb.data('src');

			// Update active state.
			$gallery.find('.wpss-gallery-thumb').removeClass('active');
			$thumb.addClass('active');

			// Update main image.
			$main.find('img').attr('src', src);
		});
	};

	/**
	 * Package Tabs.
	 */
	WPSS.initPackages = function() {
		const $widget = $('.wpss-packages-widget');

		if (!$widget.length) {
			return;
		}

		$widget.on('click', '.wpss-package-tab', function() {
			const $tab = $(this);
			const index = $tab.data('package');

			// Update tabs.
			$widget.find('.wpss-package-tab').removeClass('active');
			$tab.addClass('active');

			// Update content.
			$widget.find('.wpss-package').removeClass('active');
			$widget.find('.wpss-package[data-package="' + index + '"]').addClass('active');
		});

		// Order button click.
		// Skip on single service pages - handled by single-service.js.
		if (typeof wpssService !== 'undefined') {
			return;
		}

		$widget.on('click', '.wpss-order-btn', function() {
			const $btn = $(this);
			const serviceId = $btn.data('service');
			const packageIndex = $btn.data('package');
			const price = $btn.data('price');

			// Trigger checkout process.
			WPSS.checkout({
				serviceId: serviceId,
				packageIndex: packageIndex,
				price: price
			});
		});
	};

	/**
	 * FAQ Accordion.
	 *
	 * Note: On single service pages, single-service.js handles FAQs with enhanced animations.
	 * This handler only runs when WPSSService is not available.
	 */
	WPSS.initFAQs = function() {
		// Skip if single-service.js handles FAQs (has enhanced handler).
		if (typeof window.WPSSService !== 'undefined') {
			return;
		}

		const $faqs = $('.wpss-service-faqs');

		if (!$faqs.length) {
			return;
		}

		$faqs.on('click', '.wpss-faq-question', function(e) {
			e.preventDefault();

			const $question = $(this);
			const $item = $question.closest('.wpss-faq-item');
			const $answer = $item.length ? $item.find('.wpss-faq-answer') : $question.next('.wpss-faq-answer');
			const isExpanded = $question.attr('aria-expanded') === 'true';

			// Toggle aria-expanded state.
			$question.attr('aria-expanded', !isExpanded);

			// Toggle visibility with animation.
			if (isExpanded) {
				$answer.slideUp(200, function() {
					$(this).prop('hidden', true);
				});
			} else {
				$answer.prop('hidden', false).hide().slideDown(200);
			}
		});
	};

	/**
	 * Order conversation (templates/order/conversation.php): composer, attachments and polling.
	 *
	 * Sends through REST POST /orders/{id}/conversation/messages, which creates the conversation
	 * on first send and echoes its id back so polling can begin. The panel carries what the
	 * page knows: data-order-id, data-conversation-id, data-reading-older (an older page is open),
	 * data-order-closed (a finished order can never gain a conversation) and the i18n strings.
	 */
	WPSS.initMessages = function() {
		var $conversation = $('.wpss-messaging--order');

		if (!$conversation.length) {
			return;
		}

		var $messagesContainer = $('#wpss-messages-container');
		var $messageForm = $('#wpss-message-form');
		var $messageInput = $('#wpss-message-input');
		var $fileInput = $('#wpss-file-input');
		var $attachmentsPreview = $('#wpss-attachments-preview');
		var $sendBtn = $('#wpss-send-btn');
		var selectedFiles = [];
		var readingOlder = !!$conversation.data('reading-older');
		var orderClosed = !!$conversation.data('order-closed');

		// Scroll to bottom on load.
		function scrollToBottom() {
			if ($messagesContainer.length) {
				$messagesContainer.scrollTop($messagesContainer[0].scrollHeight);
			}
		}
		scrollToBottom();
		// Images load after this runs and push the newest message back down, so re-pin on each load.
		$messagesContainer.find('img').each(function() {
			if (!this.complete) {
				this.addEventListener('load', scrollToBottom, { once: true });
			}
		});

		function hydrateIcons() {
			if (window.lucide && typeof window.lucide.createIcons === 'function') {
				window.lucide.createIcons();
			}
		}

		// Auto-resize textarea.
		$messageInput.on('input', function() {
			this.style.height = 'auto';
			this.style.height = Math.min(this.scrollHeight, 120) + 'px';
		});

		// Handle Enter key.
		$messageInput.on('keydown', function(e) {
			if (e.key === 'Enter' && !e.shiftKey) {
				e.preventDefault();
				$messageForm.submit();
			}
		});

		// File selection.
		$fileInput.on('change', function() {
			selectedFiles = selectedFiles.concat(Array.from(this.files));
			updateAttachmentsPreview();
		});

		function updateAttachmentsPreview() {
			$attachmentsPreview.empty();
			selectedFiles.forEach(function(file, index) {
				var $remove = $('<button type="button" class="wpss-messaging__composer-attachment-remove"><i data-lucide="x" class="wpss-icon wpss-icon--sm" aria-hidden="true"></i></button>')
					.attr('data-index', index)
					.attr('aria-label', $conversation.data('i18n-remove-attachment'));
				$('<div class="wpss-messaging__composer-attachment">')
					.append($('<span class="wpss-messaging__composer-attachment-name">').text(file.name))
					.append($remove)
					.appendTo($attachmentsPreview);
			});
			// The icons are inserted after Lucide's one-time swap at load, so hydrate them here.
			hydrateIcons();
		}

		// Remove attachment.
		$attachmentsPreview.on('click', '.wpss-messaging__composer-attachment-remove', function() {
			selectedFiles.splice($(this).data('index'), 1);
			updateAttachmentsPreview();
		});

		$sendBtn.on('click', function(e) {
			e.preventDefault();
			submitMessage();
		});

		$messageForm.on('submit', function(e) {
			e.preventDefault();
			submitMessage();
		});

		var conversationId = $conversation.data('conversation-id') || 0;
		var restBase = wpss.restUrl;
		// System rows count too: they carry an id, and reading only chat bubbles
		// made the first poll re-append every status note already on the page.
		var lastMessageId = $messagesContainer.find('[data-message-id]:last').data('message-id') || 0;

		function submitMessage() {
			var message = $messageInput.val().trim();
			if (!message && selectedFiles.length === 0) {
				return;
			}

			// Multipart for file attachments.
			var formData = new FormData();
			formData.append('content', message);
			selectedFiles.forEach(function(file) {
				formData.append('attachments[]', file);
			});

			$sendBtn.prop('disabled', true);

			$.ajax({
				url: restBase + 'orders/' + $conversation.data('order-id') + '/conversation/messages',
				method: 'POST',
				data: formData,
				processData: false,
				contentType: false,
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpss.restNonce);
				},
				success: function(response) {
					$messagesContainer.find('.wpss-messaging__empty').remove();
					$messagesContainer.append(response.html);
					hydrateIcons();
					scrollToBottom();

					// Track ids so polling does not re-append this message.
					if (response.conversation_id) {
						conversationId = response.conversation_id;
					}
					if (response.data && response.data.id && response.data.id > lastMessageId) {
						lastMessageId = response.data.id;
					}

					// Files the site refused come back as warnings; say so instead of dropping them.
					if (response.warnings && response.warnings.length) {
						wpssToast(response.warnings.join(' | '), 'error');
					}

					$messageInput.val('').css('height', 'auto');
					selectedFiles = [];
					updateAttachmentsPreview();
					$fileInput.val('');
				},
				error: function(xhr) {
					var msg = (xhr.responseJSON && xhr.responseJSON.message) || $conversation.data('i18n-send-failed');
					wpssToast(msg, 'error');
				},
				complete: function() {
					$sendBtn.prop('disabled', false);
					$messageInput.focus();
				}
			});
		}

		// The conversation row is created by the first message, so a page opened before that has no id. Look it up
		// (soft: id 0 until it exists) instead of staying silent for the rest of the visit.
		var discoverTicks = 0;

		function discoverConversation() {
			$.ajax({
				url: restBase + 'orders/' + $conversation.data('order-id') + '/conversation',
				method: 'GET',
				data: { soft: 1 },
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpss.restNonce);
				},
				success: function(conversation) {
					if (conversation && conversation.id) {
						conversationId = conversation.id;
						pollMessages();
					}
				}
			});
		}

		function pollMessages() {
			// Only while the tab is on screen: a background tab polling every 10 seconds is pure server load.
			// Also idle while reading an older page: new messages belong at the end of the latest page.
			if ($conversation.is(':hidden') || document.visibilityState !== 'visible' || readingOlder) {
				return;
			}

			if (!conversationId) {
				// A 404 per lookup shows in the console, so look every third tick (30 seconds), not every one.
				// A closed order can never gain a conversation, so there is nothing to find. An unpaid one still can once
				// payment clears while the tab stays open, so it keeps looking.
				if (!orderClosed && discoverTicks++ % 3 === 0) {
					discoverConversation();
				}
				return;
			}

			// REST: GET /conversations/{id}/messages?after_id=N - only new messages.
			$.ajax({
				url: restBase + 'conversations/' + conversationId + '/messages',
				method: 'GET',
				data: { after_id: lastMessageId, per_page: 50 },
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpss.restNonce);
				},
				success: function(messages) {
					if (!Array.isArray(messages) || !messages.length) {
						return;
					}
					messages.forEach(function(msg) {
						// Skip our own just-sent message (already appended) and anything at/under the high-water mark.
						if (msg.id > lastMessageId) {
							$messagesContainer.find('.wpss-messaging__empty').remove();
							$messagesContainer.append(msg.html);
							lastMessageId = msg.id;
						}
					});
					hydrateIcons();
					scrollToBottom();
				},
				error: function(xhr) {
					// The conversation is gone or no longer this person's (order deleted, signed out): stop asking.
					if (401 === xhr.status || 403 === xhr.status || 404 === xhr.status) {
						clearInterval(pollTimer);
						document.removeEventListener('visibilitychange', pollMessages);
					}
				}
			});
		}

		var pollTimer = setInterval(pollMessages, 10000);
		// Catch up the moment the buyer or seller comes back to the tab.
		document.addEventListener('visibilitychange', pollMessages);
	};

	/**
	 * Order Actions.
	 */
	WPSS.initOrderActions = function() {
		// Status action buttons.
		$(document).on('click', '.wpss-order-action', function(e) {
			e.preventDefault();

			const $btn = $(this);
			const action = $btn.data('action');
			const orderId = $btn.data('order');

			// Actions that require confirmation/reason.
			const reasonActions = ['reject', 'cancel', 'dispute'];

			if (reasonActions.includes(action)) {
				WPSS.showPrompt(WPSS.getActionPrompt(action), function(reason) {
					WPSS.performOrderAction(orderId, action, reason);
				}, { submitText: wpssData.i18n.submit, placeholder: wpssData.i18n.enterReason });
			} else {
				WPSS.showConfirm($btn.data('confirm') || WPSS.getActionConfirm(action), function() {
					WPSS.performOrderAction(orderId, action);
				}, { confirmText: 'complete' === action ? wpssData.i18n.acceptDelivery : '' });
			}
		});

		// Deliver button.
		$(document).on('click', '.wpss-deliver-btn', function(e) {
			e.preventDefault();
			const orderId = $(this).data('order');
			WPSS.showDeliverModal(orderId);
		});

		// Revision button - show modal.
		$(document).on('click', '.wpss-revision-btn', function(e) {
			e.preventDefault();
			WPSS.showModal('wpss-revision-modal');
		});

		// Revision form submission.
		$(document).on('submit', '#wpss-revision-form', function(e) {
			e.preventDefault();
			const $form = $(this);
			const $btn = $form.find('button[type="submit"]');
			const originalText = $btn.html();
			const orderId = $form.find('input[name="order_id"]').val();
			const reason = $form.find('textarea[name="reason"]').val();

			if (!reason || !reason.trim()) {
				WPSS.showNotification(wpssData.i18n.revisionRequired, 'error');
				return;
			}

			$btn.prop('disabled', true).html('<span class="wpss-spinner"></span> ' + wpssData.i18n.submitting);

			WPSS.requestRevision(orderId, reason);

			// Reset form after submission (reload will happen in requestRevision).
			setTimeout(function() {
				$btn.prop('disabled', false).html(originalText);
			}, 3000);
		});
	};

	/**
	 * Perform order action via AJAX.
	 */
	WPSS.performOrderAction = function(orderId, action, reason) {
		// Map frontend action keys to the wpss/v1 order-lifecycle REST action
		// segments (POST /orders/{id}/{action}). The legacy admin-ajax handlers
		// (wpss_start_work, wpss_deliver_order, ...) remain registered as thin
		// delegates for backward compatibility; the frontend now drives the
		// REST twin, which routes through the same OrderService transitions.
		// No accept/reject entries: this product is payment-first, so those
		// verbs and their handlers are gone.
		const restActionMap = {
			start: 'start',
			deliver: 'deliver',
			complete: 'complete',
			cancel: 'cancel',
			'accept-cancellation': 'accept-cancellation',
			'reject-cancellation': 'reject-cancellation'
		};

		const restAction = restActionMap[action] || action;

		$.ajax({
			url: wpssData.apiUrl + 'orders/' + orderId + '/' + restAction,
			type: 'POST',
			beforeSend: function(xhr) {
				xhr.setRequestHeader('X-WP-Nonce', wpssData.restNonce);
			},
			data: { reason: reason || '' },
			success: function() {
				// Reload page to show updated state (consumer ignores body).
				location.reload();
			},
			error: function(xhr) {
				var msg = (xhr.responseJSON && (xhr.responseJSON.message || (xhr.responseJSON.data && xhr.responseJSON.data.message)))
					|| (wpssData.i18n && wpssData.i18n.actionFailed)
					|| wpssData.i18n.error;
				WPSS.showNotification(msg, 'error');
			}
		});
	};

	/**
	 * Get action confirmation text.
	 */
	WPSS.getActionConfirm = function(action) {
		var i18n = (wpssData && wpssData.i18n) || {};
		var confirms = {
			accept: i18n.confirmAcceptOrder,
			start: i18n.confirmStartOrder,
			deliver: i18n.confirmDeliverOrder,
			complete: i18n.confirmCompleteOrder,
			'accept-cancellation': i18n.confirmAcceptCancellation,
			'reject-cancellation': i18n.confirmRejectCancellation
		};

		return confirms[action] || i18n.confirmTitle;
	};

	/**
	 * Get action prompt text.
	 */
	WPSS.getActionPrompt = function(action) {
		var i18n = (wpssData && wpssData.i18n) || {};
		var prompts = {
			reject: i18n.promptReject,
			cancel: i18n.promptCancel,
			dispute: i18n.promptDispute
		};

		return prompts[action] || i18n.promptDefault;
	};

	/**
	 * Reviews.
	 */
	WPSS.initReviews = function() {
		// Load more reviews: the server renders each page with the same partial
		// as page one, for a service (data-service) or a vendor profile (data-vendor).
		$(document).on('click', '.wpss-load-more-reviews', function(e) {
			e.preventDefault();

			const $btn = $(this);
			const page = parseInt($btn.data('page')) || 2;

			$btn.prop('disabled', true).text(wpssData.i18n.loading);

			$.post(wpssData.ajaxUrl, {
				action: 'wpss_load_reviews',
				nonce: wpssData.serviceNonce,
				service_id: $btn.data('service') || 0,
				vendor_id: $btn.data('vendor') || 0,
				page: page
			}).done(function(response) {
				if (!response || !response.success) {
					WPSS.showNotification(wpssData.i18n.reviewsFailed, 'error');
					return;
				}

				$('.wpss-reviews-list').append(response.data.html);
				if (window.lucide && typeof window.lucide.createIcons === 'function') {
					window.lucide.createIcons();
				}

				if (response.data.has_more) {
					$btn.data('page', page + 1).text(wpssData.i18n.loadMoreReviews);
				} else {
					$btn.hide();
				}
			}).fail(function() {
				WPSS.showNotification(wpssData.i18n.reviewsFailed, 'error');
			}).always(function() {
				$btn.prop('disabled', false);
			});
		});

		// Write review button.
		$(document).on('click', '.wpss-write-review-btn', function(e) {
			e.preventDefault();
			const orderId = $(this).data('order');
			WPSS.showReviewModal(orderId);
		});

		// Order again: REST puts the finished order's package and add-ons in the cart, then go to checkout.
		$(document).on('click', '.wpss-reorder-btn', function(e) {
			e.preventDefault();
			const $btn = $(this);
			const $error = $btn.siblings('.wpss-reorder__error');

			// One request at a time, so a double click cannot add the line twice.
			if ($btn.prop('disabled')) { return; }
			$btn.prop('disabled', true);
			$error.prop('hidden', true).text('');

			$.ajax({
				url: wpssData.apiUrl + 'orders/' + $btn.data('order') + '/reorder',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssData.restNonce);
				},
				success: function(response) {
					if (response && response.checkout_url) {
						window.location.href = response.checkout_url;
						return;
					}
					$btn.prop('disabled', false);
				},
				error: function(xhr) {
					const message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : wpssData.i18n.ajaxError;
					$error.text(message).prop('hidden', false);
					$btn.prop('disabled', false);
				}
			});
		});

		// Send tip — open modal.
		$(document).on('click', '.wpss-open-tip-modal', function(e) {
			e.preventDefault();
			const orderId = $(this).data('order');
			const $modal = $('#wpss-tip-modal');
			if (!$modal.length) { return; }
			$modal.data('order', orderId);
			$modal.find('#wpss-tip-amount').val('');
			$modal.find('#wpss-tip-message').val('');
			$modal.find('.wpss-tip-form__error').prop('hidden', true).text('');
			$modal.find('.wpss-tip-form__preset').removeClass('is-selected');
			WPSS.showModal('wpss-tip-modal');
		});

		// Tip quick-amount presets — copy value into the amount input.
		$(document).on('click', '.wpss-tip-form__preset', function(e) {
			e.preventDefault();
			const amount = $(this).data('amount');
			$('.wpss-tip-form__preset').removeClass('is-selected');
			$(this).addClass('is-selected');
			$('#wpss-tip-amount').val(amount).trigger('focus');
		});

		// Tip form submit — call REST endpoint.
		$(document).on('submit', '#wpss-tip-form', function(e) {
			e.preventDefault();
			const $form = $(this);
			const $modal = $('#wpss-tip-modal');
			const orderId = parseInt($modal.data('order'), 10);
			const amount = parseFloat($form.find('#wpss-tip-amount').val());
			const message = $form.find('#wpss-tip-message').val() || '';
			const $error = $form.find('.wpss-tip-form__error');
			const $submit = $form.find('.wpss-tip-form__submit');

			$error.prop('hidden', true).text('');

			if (!orderId || !isFinite(amount) || amount <= 0) {
				$error.text(wpssData.i18n.tipAmountRequired).prop('hidden', false);
				return;
			}

			$submit.prop('disabled', true);

			$.ajax({
				url: wpssData.apiUrl + 'orders/' + orderId + '/tip',
				method: 'POST',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssData.restNonce);
				},
				data: {
					amount: amount,
					message: message
				},
				success: function(response) {
					if (response && response.success && response.checkout_url) {
						WPSS.hideModal();
						WPSS.showNotification(
							wpssData.i18n.tipRedirecting,
							'info'
						);
						window.location.href = response.checkout_url;
					} else {
						$error.text((response && response.message) || wpssData.i18n.tipFailed).prop('hidden', false);
						$submit.prop('disabled', false);
					}
				},
				error: function(xhr) {
					const msg = (xhr.responseJSON && (xhr.responseJSON.message || (xhr.responseJSON.data && xhr.responseJSON.data.message)))
						|| wpssData.i18n.tipFailed;
					$error.text(msg).prop('hidden', false);
					$submit.prop('disabled', false);
				}
			});
		});
	};

	/**
	 * Checkout process.
	 */
	WPSS.checkout = function(options) {
		// This will be overridden by the active e-commerce adapter.
		if (typeof wpssData.checkoutUrl !== 'undefined') {
			// Redirect to checkout with parameters.
			const url = new URL(wpssData.checkoutUrl);
			url.searchParams.set('service', options.serviceId);
			url.searchParams.set('package', options.packageIndex);

			window.location.href = url.toString();
		} else {
			// Default: Add to cart via AJAX.
			$.ajax({
				url: wpssData.ajaxUrl,
				type: 'POST',
				data: {
					action: 'wpss_add_service_to_cart',
					service_id: options.serviceId,
					package_id: options.packageIndex,
					nonce: wpssData.serviceNonce || wpssData.contactNonce
				},
				success: function(response) {
					if (response.success) {
						if (response.data.cart_count !== undefined) {
							WPSS.updateMiniCart(response.data.cart_count);
						}
						if (response.data.redirect) {
							window.location.href = response.data.redirect;
						} else {
							WPSS.showNotification(wpssData.i18n.addedToCart, 'success');
						}
					} else {
						WPSS.showNotification(response.data.message || wpssData.i18n.cartFailed, 'error');
					}
				},
				error: function() {
					WPSS.showNotification(wpssData.i18n.error, 'error');
				}
			});
		}
	};

	/**
	 * Show deliver modal.
	 */
	WPSS.showDeliverModal = function(orderId) {
		const $modal = $('#wpss-deliver-modal');

		if ($modal.length) {
			// Use the proper modal
			$modal.data('order', orderId);
			$modal.find('input[name="order_id"]').val(orderId);
			WPSS.showModal('wpss-deliver-modal');
		} else {
			// Fallback for when modal doesn't exist
			WPSS.showPrompt(wpssData.i18n.describeDelivery, function(message) {
				WPSS.submitDelivery(orderId, message, null);
			}, { placeholder: wpssData.i18n.deliveryPlaceholder });
		}
	};

	/**
	 * Submit delivery via AJAX with file uploads.
	 */
	WPSS.submitDelivery = function(orderId, message, fileInput) {
		// REST: POST /orders/{id}/deliverables (multipart files[]). The endpoint
		// ingests raw uploads via DeliveryService, the same path the legacy
		// admin-ajax handler used.
		var formData = new FormData();
		formData.append('description', message || '');

		if (fileInput && fileInput.files) {
			for (var i = 0; i < fileInput.files.length; i++) {
				formData.append('files[]', fileInput.files[i]);
			}
		}

		$.ajax({
			url: wpssData.apiUrl + 'orders/' + orderId + '/deliverables',
			method: 'POST',
			data: formData,
			processData: false,
			contentType: false,
			beforeSend: function(xhr) {
				xhr.setRequestHeader('X-WP-Nonce', wpssData.restNonce);
			},
			success: function() {
				WPSS.showNotification(wpssData.i18n.deliverySubmitted, 'success');
				setTimeout(function() {
					location.reload();
				}, 1500);
			},
			error: function(xhr) {
				var msg = (xhr.responseJSON && xhr.responseJSON.message)
					|| wpssData.i18n.deliveryFailed;
				WPSS.showNotification(msg, 'error');
			}
		});
	};

	/**
	 * Open / close a modal. The contract lives in wpss-ui.js (window.wpssModal);
	 * these names stay because templates and add-ons call them.
	 */
	WPSS.showModal = function(modalId) {
		window.wpssModal.open(modalId);
	};

	WPSS.hideModal = function(modalId) {
		if (modalId) {
			window.wpssModal.close(modalId);
		} else {
			window.wpssModal.closeAll();
		}
	};

	/**
	 * Report links: open the shared dialog, send it to POST wpss/v1/reports.
	 */
	$(document).on('click', 'button.wpss-report-link', function() {
		var $form = $('#wpss-report-form');
		if (!$form.length) {
			return;
		}
		$form[0].reset();
		$form.find('[name="target_type"]').val($(this).data('report-type'));
		$form.find('[name="target_id"]').val($(this).data('report-id'));
		$form.find('.wpss-report-form__error').prop('hidden', true).text('');
		WPSS.showModal('wpss-report-modal');
	});

	$(document).on('submit', '#wpss-report-form', function(e) {
		e.preventDefault();

		var $form   = $(this);
		var $submit = $form.find('[type="submit"]');
		var $error  = $form.find('.wpss-report-form__error');
		var cfg     = window.wpssData || {};

		if ($submit.prop('disabled')) {
			return;
		}
		$submit.prop('disabled', true);
		$error.prop('hidden', true).text('');

		$.ajax({
			url: cfg.apiUrl + 'reports',
			method: 'POST',
			contentType: 'application/json',
			beforeSend: function(xhr) {
				xhr.setRequestHeader('X-WP-Nonce', cfg.restNonce);
			},
			data: JSON.stringify({
				target_type: $form.find('[name="target_type"]').val(),
				target_id: parseInt($form.find('[name="target_id"]').val(), 10),
				reason: $form.find('[name="reason"]').val(),
				details: $form.find('[name="details"]').val()
			})
		}).done(function(response) {
			WPSS.hideModal('wpss-report-modal');
			if (window.wpssToast && response && response.message) {
				window.wpssToast(response.message, 'success');
			}
		}).fail(function(xhr) {
			$error.text((xhr.responseJSON && xhr.responseJSON.message) || $form.data('error')).prop('hidden', false);
		}).always(function() {
			$submit.prop('disabled', false);
		});
	});

	/**
	 * Show inline error notice in a container.
	 *
	 * @param {jQuery|string} container Selector or jQuery object.
	 * @param {string}        message   Error message.
	 * @param {string}        type      Notice type: error, success, info.
	 */
	WPSS.showNotice = function(container, message, type) {
		type = type || 'error';
		var $container = $(container);
		$container.find('.wpss-notice').remove();
		$container.prepend(
			'<div class="wpss-notice wpss-notice--' + type + '" role="alert">' +
				'<span>' + $('<span>').text(message).html() + '</span>' +
			'</div>'
		);
	};

	/**
	 * Set button to loading state.
	 */
	WPSS.setButtonLoading = function($btn, loading) {
		if (loading) {
			$btn.data('original-text', $btn.html());
			$btn.prop('disabled', true).addClass('wpss-btn--loading')
				.html('<span class="wpss-spinner"></span> ' + (wpssData.i18n?.processing || 'Processing...'));
		} else {
			$btn.prop('disabled', false).removeClass('wpss-btn--loading')
				.html($btn.data('original-text'));
		}
	};

	/**
	 * Initialize modal handlers.
	 */
	WPSS.initModals = function() {
		// Review form submission.
		$(document).on('submit', '#wpss-review-form', function(e) {
			e.preventDefault();
			// The star radios are visually hidden, so the browser cannot show its own "required" bubble.
			if (!$(this).find('input[name="rating"]:checked').length) {
				WPSS.showNotification($(this).data('rating-error'), 'error');
				return;
			}
			WPSS.submitReview($(this));
		});

		// Dispute form submission.
		$(document).on('submit', '#wpss-dispute-form', function(e) {
			e.preventDefault();
			WPSS.submitDispute($(this));
		});

		// Dispute button click.
		$(document).on('click', '.wpss-dispute-btn', function(e) {
			e.preventDefault();
			WPSS.showModal('wpss-dispute-modal');
		});

		// The dispute thread's reply form is assets/js/dispute-thread.js, shared with the admin screen.

		// Escalate a dispute. The REST route requires a reason, so ask for one
		// rather than sending an empty string the API would reject.
		$(document).on('click', '.wpss-dispute-escalate', function(e) {
			e.preventDefault();
			WPSS.disputeAction($(this), 'escalate', {
				requireReason: true,
				confirm: wpssData.i18n.disputeEscalateConfirm,
				confirmText: wpssData.i18n.disputeEscalateBtn,
				tone: 'primary'
			});
		});

		// Withdraw a dispute the member opened. Reason is optional here.
		$(document).on('click', '.wpss-dispute-cancel', function(e) {
			e.preventDefault();
			WPSS.disputeAction($(this), 'cancel', {
				requireReason: false,
				confirm: wpssData.i18n.disputeCancelConfirm,
				confirmText: wpssData.i18n.disputeCancelBtn,
				tone: 'danger'
			});
		});

		// Delivery form submission.
		$(document).on('submit', '#wpss-deliver-form', function(e) {
			e.preventDefault();
			const $form = $(this);
			const $btn = $form.find('button[type="submit"]');
			const originalText = $btn.html();

			// Disable button
			$btn.prop('disabled', true).html('<span class="wpss-spinner"></span> ' + wpssData.i18n.submitting);

			const orderId = $form.find('input[name="order_id"]').val();
			const message = $form.find('#deliver-message').val();
			const fileInput = $form.find('#deliver-files')[0];

			if (!message || !message.trim()) {
				WPSS.showNotification(wpssData.i18n.deliveryRequired, 'error');
				$btn.prop('disabled', false).html(originalText);
				return;
			}

			WPSS.submitDelivery(orderId, message, fileInput);

			// Re-enable button after a delay (in case page doesn't reload)
			setTimeout(function() {
				$btn.prop('disabled', false).html(originalText);
			}, 5000);
		});

		// File input preview for delivery modal.
		$(document).on('change', '#deliver-files', function() {
			const files = this.files;
			const $list = $('#deliver-file-list');
			$list.empty();

			if (files.length > 0) {
				for (let i = 0; i < files.length; i++) {
					const file = files[i];
					const size = (file.size / 1024 / 1024).toFixed(2);
					$list.append($('<div class="wpss-file-item"></div>').append($('<span></span>').text(file.name), $('<small></small>').text('(' + size + ' MB)')));
				}
			}
		});
	};

	/**
	 * Contact Vendor (vendor profile and other non-single-service pages).
	 *
	 * On single service pages, single-service.js handles contact via WPSSService.
	 * This handler covers the vendor profile page and any other page with a contact modal.
	 */
	WPSS.initContactVendor = function() {
		// Skip if single-service.js is active (it has its own handler).
		if (typeof window.WPSSService !== 'undefined') {
			return;
		}

		var $modal = $('#wpss-contact-modal');
		var closeTimer;

		if (!$modal.length) {
			return;
		}

		// Open contact modal on button click; the shared contract closes it.
		$(document).on('click', '.wpss-contact-btn', function(e) {
			e.preventDefault();
			// A sent message left its confirmation here: start over with an empty form.
			clearTimeout(closeTimer);
			$modal.find('.wpss-success-message').remove();
			$modal.find('#wpss-contact-form').show();
			window.wpssModal.open($modal[0]);
			$modal.find('textarea').focus();
		});

		// Contact form submission.
		$modal.on('submit', '#wpss-contact-form', function(e) {
			e.preventDefault();

			var $form = $(this);
			var $btn = $form.find('button[type="submit"]');
			var btnText = $btn.text();

			$btn.prop('disabled', true).text(wpssData.i18n?.submitting || 'Sending...');

			var formData = new FormData($form[0]);
			formData.append('action', 'wpss_contact_vendor');
			formData.append('nonce', wpssData.contactNonce);

			$.ajax({
				url: wpssData.ajaxUrl,
				type: 'POST',
				data: formData,
				processData: false,
				contentType: false,
				success: function(response) {
					if (response.success) {
						$form.hide().after(
							'<div class="wpss-success-message" role="status">' +
							'<span class="wpss-success-icon">&#10003;</span>' +
							'<p>' + WPSS.escapeHtml(response.data.message) + '</p>' +
							(response.data.warnings ? '<p class="wpss-form-hint">' + WPSS.escapeHtml(response.data.warnings.join(' ')) + '</p>' : '') +
							'</div>'
						);

						$form[0].reset();
						$btn.prop('disabled', false).text(btnText);

						closeTimer = setTimeout(function() {
							window.wpssModal.close($modal[0]);
						}, response.data.warnings ? 6000 : 2000);
					} else {
						WPSS.showNotification(response.data.message || wpssData.i18n?.error || 'Failed to send message.', 'error');
						$btn.prop('disabled', false).text(btnText);
					}
				},
				error: function() {
					WPSS.showNotification(wpssData.i18n?.ajaxError || 'An error occurred. Please try again.', 'error');
					$btn.prop('disabled', false).text(btnText);
				}
			});
		});
	};

	/**
	 * Show review modal.
	 */
	WPSS.showReviewModal = function(orderId) {
		WPSS.showModal('wpss-review-modal');
	};

	/**
	 * Submit review via AJAX.
	 */
	WPSS.submitReview = function($form) {
		const $btn = $form.find('button[type="submit"]');
		const btnText = $btn.text();

		$btn.prop('disabled', true).text(wpssData.i18n.submitting);

		$.ajax({
			url: wpssData.ajaxUrl,
			type: 'POST',
			data: $form.serialize() + '&action=wpss_submit_review',
			success: function(response) {
				if (response.success) {
					WPSS.hideModal();
					WPSS.showNotification(response.data.message || wpssData.i18n.reviewSubmitted, 'success');
					setTimeout(function() {
						location.reload();
					}, 1500);
				} else {
					WPSS.showNotification(response.data.message || wpssData.i18n.reviewFailed, 'error');
				}
			},
			error: function() {
				WPSS.showNotification(wpssData.i18n.error, 'error');
			},
			complete: function() {
				$btn.prop('disabled', false).text(btnText);
			}
		});
	};

	/**
	 * Submit dispute via AJAX.
	 */
	WPSS.submitDispute = function($form) {
		const $btn = $form.find('button[type="submit"]');
		const btnText = $btn.text();

		$btn.prop('disabled', true).text(wpssData.i18n.submitting);

		$.ajax({
			url: wpssData.ajaxUrl,
			type: 'POST',
			data: $form.serialize() + '&action=wpss_open_dispute',
			success: function(response) {
				if (response.success) {
					WPSS.hideModal();
					WPSS.showNotification(response.data.message || wpssData.i18n.disputeOpened, 'success');
					setTimeout(function() {
						location.reload();
					}, 1500);
				} else {
					WPSS.showNotification(response.data.message || wpssData.i18n.disputeFailed, 'error');
				}
			},
			error: function() {
				WPSS.showNotification(wpssData.i18n.error, 'error');
			},
			complete: function() {
				$btn.prop('disabled', false).text(btnText);
			}
		});
	};

	/**
	 * Add a message/evidence to a dispute and append it to the thread.
	 *
	 * Uses FormData so the optional file upload rides along; the nonce and
	 * dispute_id are carried by the form's own hidden fields.
	 */
	/**
	 * Escalate or withdraw a dispute.
	 *
	 * Both actions already existed as REST routes with no way to reach them
	 * from the dashboard. The permission and status rules live on the server;
	 * this asks for confirmation, sends the request, and reloads so the page
	 * reflects the new status and the timeline entry the workflow writes.
	 *
	 * @param {jQuery} $btn    The clicked control.
	 * @param {string} action  'escalate' or 'cancel'.
	 * @param {Object} options requireReason, confirm, confirmText, tone.
	 */
	WPSS.disputeAction = function($btn, action, options) {
		const disputeId = parseInt($btn.data('dispute-id'), 10);
		if (!disputeId) {
			return;
		}

		WPSS.showConfirm(options.confirm, function(reason) {
			reason = reason || '';

			const original = $btn.text();
			$btn.prop('disabled', true).text(wpssData.i18n.submitting);

			// wpssData exposes the namespace base as apiUrl; the dashboard bundle
			// calls the same base restUrl, so accept either rather than depend
			// on which script localised the page.
			const apiBase = wpssData.apiUrl
				|| (typeof wpssUnifiedDashboard !== 'undefined' ? wpssUnifiedDashboard.restUrl : '');

			$.ajax({
				url: apiBase + 'disputes/' + disputeId + '/' + action,
				type: 'POST',
				data: { reason: reason },
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssData.restNonce);
				}
			}).done(function(response) {
				WPSS.showNotification((response && response.message) || wpssData.i18n.saved, 'success');
				window.location.reload();
			}).fail(function(xhr) {
				const message = (xhr.responseJSON && xhr.responseJSON.message) || wpssData.i18n.error;
				WPSS.showNotification(message, 'error');
				$btn.prop('disabled', false).text(original);
			});
		}, {
			confirmText: options.confirmText,
			tone: options.tone,
			// The escalate route requires a reason, so collect it in the same
			// dialog rather than a second step.
			prompt: options.requireReason ? wpssData.i18n.disputeReasonPrompt : ''
		});
	};

	/**
	 * Request revision.
	 */
	WPSS.requestRevision = function(orderId, reason) {
		$.ajax({
			url: wpssData.ajaxUrl,
			type: 'POST',
			data: {
				action: 'wpss_request_revision',
				order_id: orderId,
				reason: reason,
				nonce: wpssData.orderNonce || wpssData.nonce
			},
			success: function(response) {
				if (response.success) {
					WPSS.hideModal();
					WPSS.showNotification(response.data.message || wpssData.i18n.revisionSubmitted, 'success');
					setTimeout(function() {
						location.reload();
					}, 1500);
				} else {
					WPSS.showNotification(response.data.message || wpssData.i18n.revisionFailed, 'error');
				}
			},
			error: function() {
				WPSS.showNotification(wpssData.i18n.error, 'error');
			}
		});
	};

	/**
	 * Initialize filter sidebar toggle.
	 */
	WPSS.initFilterSidebar = function() {
		const $toggle = $('.wpss-filter-toggle');
		const $sidebar = $('#wpss-sidebar');
		const $close = $('.wpss-sidebar-close');

		// Handle URL select dropdowns (category/sort filters) - replaces inline onchange.
		$(document).on('change', '.wpss-url-select', function() {
			const url = $(this).val();
			if (url) {
				window.location.href = url;
			}
		});

		// Filters apply as soon as they are picked, the same as sort
		// (Basecamp 10337201764). A keyboard user arrowing through a radio group
		// has not chosen yet, so a keyboard change waits for Enter or the Apply
		// button, which shows on focus. Price applies when committed (Enter or
		// leaving the field) - that is when a number input fires change.
		let pointerPick = false;
		$(document).on('pointerdown', '.wpss-filter-form label, .wpss-filter-form input', function() {
			pointerPick = true;
		});
		$(document).on('change', '.wpss-filter-form input', function() {
			const picked = 'radio' !== this.type || pointerPick;
			pointerPick = false;
			if (picked && this.form) {
				this.form.requestSubmit();
			}
		});

		if (!$toggle.length || !$sidebar.length) {
			return;
		}

		// One open/close path, so the toggle's aria-expanded always tells a screen reader the truth.
		const setOpen = function(open) {
			$sidebar.toggleClass('is-open', open);
			$('body').toggleClass('wpss-sidebar-open', open);
			$toggle.attr('aria-expanded', open ? 'true' : 'false');
		};

		$toggle.on('click', function() {
			setOpen(true);
		});

		$close.on('click', function() {
			setOpen(false);
		});

		// Close on backdrop click.
		$(document).on('click', function(e) {
			if ($sidebar.hasClass('is-open') && !$(e.target).closest('#wpss-sidebar, .wpss-filter-toggle').length) {
				setOpen(false);
			}
		});
	};

	/**
	 * Initialize proposal handlers.
	 */
	WPSS.initProposals = function() {
		// A heads-up, never a block: a price outside the buyer's stated budget can be a real offer, and the buyer decides.
		// The stored shape: a lone figure is a fixed price (min), a maximum alone is a ceiling, two differing are a range.
		$(document).on('input', '#proposal-price', function() {
			var $note = $('#proposal-price-note');
			if (!$note.length) {
				return;
			}
			var min = parseFloat($(this).data('budget-min')) || 0;
			var max = parseFloat($(this).data('budget-max')) || 0;
			var low = (max > 0 && min > 0 && min !== max) ? min : 0;
			var high = max > 0 ? max : min;
			var value = parseFloat($(this).val());
			$note.prop('hidden', !(value > 0 && ((high > 0 && value > high) || (low > 0 && value < low))));
		});

		// Submit proposal button - open modal.
		$(document).on('click', '.wpss-submit-proposal-btn', function(e) {
			e.preventDefault();
			WPSS.showModal('wpss-proposal-modal');
			// Seed the milestone repeater with one empty row the first
			// time the modal opens so the vendor sees the layout immediately
			// when they switch to the Milestone-based contract type.
			WPSS.initContractToggle();
		});

		// Contract type toggle inside the proposal modal.
		$(document).on('change', 'input[name="contract_type"]', function() {
			WPSS.applyContractToggle($(this).val());
		});

		// Add a phase row in the milestone builder.
		$(document).on('click', '[data-add-milestone]', function(e) {
			e.preventDefault();
			WPSS.addMilestoneRow();
		});

		// Remove a phase row.
		$(document).on('click', '[data-remove-milestone]', function(e) {
			e.preventDefault();
			$(this).closest('[data-milestone-row]').remove();
			WPSS.recalcMilestoneTotals();
		});

		// Live recalculation of project total + total days.
		$(document).on('input', '[data-milestone-amount], [data-milestone-days]', function() {
			WPSS.recalcMilestoneTotals();
		});

		// Proposal form submission.
		$(document).on('submit', '#wpss-proposal-form', function(e) {
			e.preventDefault();
			WPSS.submitProposal($(this));
		});

		// Accept proposal.
		$(document).on('click', '.wpss-accept-proposal', function(e) {
			e.preventDefault();

			const $btn = $(this);
			const proposalId = $btn.data('proposal-id') || $btn.data('proposal');

			// Build a contract-aware confirm so the buyer knows what they
			// are about to commit to. Phase count + total + lock-step rule
			// are read off data- attributes the proposal card already
			// renders server-side — keeps the JS dumb and the PHP
			// translatable.
			const contract = $btn.data('contract-type') || 'fixed';
			const phases   = parseInt($btn.data('phase-count') || 0, 10);
			const total    = $btn.data('total-formatted') || '';
			let message;

			if (contract === 'milestone' && phases > 0) {
				const base = (wpssData.i18n?.confirmAcceptMilestoneProposal || 'Accept this {phases}-phase milestone plan ({total} total)?');
				message = base.replace('{phases}', phases).replace('{total}', total) +
					'\n\n' +
					(wpssData.i18n?.milestoneLockstepNote || 'You pay each phase as the seller finishes the one before it. No parent payment: every phase is its own payment.');
			} else {
				message = (wpssData.i18n?.confirmAcceptFixedProposal || 'Accept this fixed-price proposal ({total})?').replace('{total}', total);
			}

			WPSS.showConfirm(
				message,
				function() { WPSS.handleProposalAction($btn, proposalId, 'accept'); },
				{ confirmText: (wpssData.i18n?.accept || 'Accept') }
			);
		});

		// Reject proposal.
		$(document).on('click', '.wpss-reject-proposal', function(e) {
			e.preventDefault();

			const $btn = $(this);
			const proposalId = $btn.data('proposal-id') || $btn.data('proposal');
			WPSS.showPrompt(
				wpssData.i18n?.rejectProposalReason || 'Reason for declining (optional):',
				function(reason) { WPSS.handleProposalAction($btn, proposalId, 'reject', reason); },
				{ required: false, submitText: wpssData.i18n.decline }
			);
		});

		// Withdraw proposal (vendor).
		$(document).on('click', '.wpss-withdraw-proposal', function(e) {
			e.preventDefault();

			const $btn = $(this);
			const proposalId = $btn.data('proposal-id') || $btn.data('proposal');

			WPSS.showConfirm(
				wpssData.i18n?.confirmWithdrawProposal || 'Withdraw this proposal?',
				function() { WPSS.handleProposalAction($btn, proposalId, 'withdraw'); },
				{ confirmText: wpssData.i18n.withdraw }
			);
		});
	};

	/**
	 * Submit proposal via AJAX.
	 */
	WPSS.submitProposal = function($form) {
		const $btn = $form.find('button[type="submit"]');
		const btnText = $btn.text();

		// Validate fields.
		const description = $form.find('[name="description"]').val();
		const contractType = $form.find('input[name="contract_type"]:checked').val() || 'fixed';

		if (!description || !description.trim()) {
			WPSS.showNotification(wpssData.i18n?.proposalDescriptionRequired || 'Please provide a proposal description.', 'warning');
			return;
		}

		if (contractType === 'milestone') {
			// Each milestone row: title + amount > 0 required. Days optional.
			const $rows = $form.find('[data-milestone-row]');
			if (!$rows.length) {
				WPSS.showNotification(wpssData.i18n.milestonePhaseRequired, 'warning');
				return;
			}
			let invalid = false;
			$rows.each(function() {
				const t = $(this).find('input[name$="[title]"]').val();
				const a = parseFloat($(this).find('[data-milestone-amount]').val()) || 0;
				if (!t || !t.trim() || a <= 0) {
					invalid = true;
				}
			});
			if (invalid) {
				WPSS.showNotification(wpssData.i18n.milestonePhaseInvalid, 'warning');
				return;
			}
		} else {
			const price = parseFloat($form.find('[name="price"]').val()) || 0;
			const deliveryDays = parseInt($form.find('[name="delivery_days"]').val()) || 0;
			if (price <= 0) {
				WPSS.showNotification(wpssData.i18n?.proposalPriceRequired || 'Please enter a valid price.', 'warning');
				return;
			}
			if (deliveryDays <= 0) {
				WPSS.showNotification(wpssData.i18n?.proposalDeliveryRequired || 'Please enter delivery time in days.', 'warning');
				return;
			}
		}

		$btn.prop('disabled', true).text(wpssData.i18n?.submitting || 'Submitting...');

		$.ajax({
			url: wpssData.ajaxUrl,
			type: 'POST',
			data: $form.serialize() + '&action=wpss_submit_proposal',
			success: function(response) {
				if (response.success) {
					WPSS.hideModal('wpss-proposal-modal');
					WPSS.showNotification(response.data.message || wpssData.i18n?.proposalSubmitted || 'Proposal submitted successfully!', 'success');
					location.reload();
				} else {
					WPSS.showNotification(response.data.message || wpssData.i18n?.proposalFailed || 'Failed to submit proposal.', 'error');
				}
			},
			error: function() {
				WPSS.showNotification(wpssData.i18n?.ajaxError || 'An error occurred. Please try again.', 'error');
			},
			complete: function() {
				$btn.prop('disabled', false).text(btnText);
			}
		});
	};

	/**
	 * One-time setup of the contract toggle when the proposal modal opens.
	 * Defaults to fixed and seeds the milestone repeater with one empty
	 * row so vendors immediately see what the alternative looks like
	 * after they switch.
	 */
	WPSS.initContractToggle = function() {
		const $modal = $('#wpss-proposal-modal');
		if (!$modal.length || $modal.data('contract-init')) return;
		$modal.data('contract-init', true);
		WPSS.applyContractToggle($modal.find('input[name="contract_type"]:checked').val() || 'fixed');
		// Seed a single empty milestone row up front.
		if (!$modal.find('[data-milestone-row]').length) {
			WPSS.addMilestoneRow();
		}
	};

	/**
	 * Hide / show the right pane and toggle `required` on the inputs in
	 * the inactive pane so the browser does not fail validation on
	 * fields that should not apply.
	 */
	WPSS.applyContractToggle = function(value) {
		const $modal = $('#wpss-proposal-modal');
		const isMilestone = value === 'milestone';
		$modal.find('[data-contract-pane="fixed"]').attr('hidden', isMilestone);
		$modal.find('[data-contract-pane="milestone"]').attr('hidden', !isMilestone);
		// Toggle native `required` so HTML5 validation matches the visible pane.
		$modal.find('[data-contract-pane="fixed"] input').each(function() {
			if (this.name === 'price' || this.name === 'delivery_days') {
				this.required = !isMilestone;
			}
		});
		$modal.find('[data-contract-pane="milestone"] input').each(function() {
			if (this.name && this.name.indexOf('milestones[') === 0) {
				const isTitle = this.name.endsWith('[title]');
				this.required = isMilestone && isTitle;
			}
		});
	};

	/**
	 * Append a new milestone row using the inline <template>. Re-numbers
	 * the visible 1./2./3. labels and the name="milestones[N][...]" indices
	 * so the server receives a clean indexed array on submit.
	 */
	WPSS.addMilestoneRow = function() {
		const $modal = $('#wpss-proposal-modal');
		const $rows = $modal.find('[data-milestone-rows]');
		const $tpl  = $modal.find('template[data-milestone-row-template]');
		if (!$rows.length || !$tpl.length) return;
		const html = $tpl.html();
		$rows.append(html);
		WPSS.renumberMilestoneRows();
		/*
		 * A row that appears AFTER the toggle last ran is a row the toggle
		 * never saw. initContractToggle() applies the toggle and then seeds
		 * the first row, so that seeded row was always missed - and every
		 * later row would be too. Re-applying here makes the toggle the single
		 * authority over `required` for rows that exist at any moment, rather
		 * than only the ones present when the pane last changed.
		 */
		WPSS.applyContractToggle($modal.find('input[name="contract_type"]:checked').val() || 'fixed');
	};

	WPSS.renumberMilestoneRows = function() {
		$('#wpss-proposal-modal [data-milestone-row]').each(function(idx) {
			const n = idx + 1;
			$(this).find('[data-milestone-num]').text(n + '.');
			$(this).find('input, textarea').each(function() {
				if (this.name) {
					this.name = this.name.replace(/milestones\[(__INDEX__|\d+)\]/, 'milestones[' + idx + ']');
				}
			});
		});
		WPSS.recalcMilestoneTotals();
	};

	WPSS.recalcMilestoneTotals = function() {
		let total = 0;
		let days  = 0;
		$('#wpss-proposal-modal [data-milestone-row]').each(function() {
			total += parseFloat($(this).find('[data-milestone-amount]').val()) || 0;
			days  += parseInt($(this).find('[data-milestone-days]').val(), 10) || 0;
		});
		$('#wpss-proposal-modal [data-milestones-total]').text(window.wpssMoney.format(total));
		$('#wpss-proposal-modal [data-milestones-days]').text(days);
	};

	/**
	 * Handle proposal action (accept/reject/withdraw).
	 */
	WPSS.handleProposalAction = function($btn, proposalId, action, reason) {
		const btnText = $btn.text();
		$btn.prop('disabled', true).text(wpssData.i18n?.processing || 'Processing...');

		const data = {
			action: 'wpss_' + action + '_proposal',
			proposal_id: proposalId,
			nonce: wpssData.proposalNonce || wpssData.nonce
		};

		if (reason) {
			data.reason = reason;
		}

		if (action === 'accept') {
			// The offer on this page; the server refuses if the seller has changed it.
			data.expected_price = $btn.data('price');
			data.expected_terms = $btn.data('terms');
		}

		$.ajax({
			url: wpssData.ajaxUrl,
			type: 'POST',
			data: data,
			success: function(response) {
				if (response.success) {
					if (response.data.redirect) {
						window.location.href = response.data.redirect;
					} else {
						location.reload();
					}
				} else if (response.data.code === 'wpss_proposal_changed') {
					// This page still holds the old offer, so the buyer needs a fresh one either way.
					window.wpssConfirm(response.data.message, { confirmText: wpssData.i18n.seeChanges }).then(function() { location.reload(); });
				} else {
					WPSS.showNotification(response.data.message || wpssData.i18n.actionFailed, 'error');
					$btn.prop('disabled', false).text(btnText);
				}
			},
			error: function() {
				WPSS.showNotification(wpssData.i18n?.ajaxError || 'An error occurred. Please try again.', 'error');
				$btn.prop('disabled', false).text(btnText);
			}
		});
	};

	/**
	 * Favorites toggle.
	 *
	 * Wires the heart toggle rendered on archive service cards and on the single
	 * service page. Reads/writes the canonical `_wpss_favorites` user-meta through
	 * the existing REST favorites controller (no AJAX, no new endpoints):
	 *   POST   /wpss/v1/favorites/{id}  -> add
	 *   DELETE /wpss/v1/favorites/{id}  -> remove
	 * The initial favorited state is rendered server-side on each button, so the
	 * toggle paints correctly on first load. Guests are redirected to log in.
	 */
	WPSS.initFavorites = function() {
		// Delegated so dynamically loaded cards (load-more / filters) also work.
		$(document).on('click', '.wpss-fav-toggle', function(e) {
			// The toggle lives inside the card's <a> wrapper on archives — stop
			// the click from navigating to the service page.
			e.preventDefault();
			e.stopPropagation();

			var $btn = $(this);

			if ($btn.prop('disabled') || $btn.hasClass('is-loading')) {
				return;
			}

			// Guest gate — send to login, then back to the current page.
			var isLoggedIn = $btn.data('logged-in') === 1 || $btn.data('logged-in') === '1';
			if (!isLoggedIn) {
				var loginUrl = (window.wpssData && wpssData.loginUrl) ? wpssData.loginUrl : '/wp-login.php';
				var sep = loginUrl.indexOf('?') === -1 ? '?' : '&';
				window.location.href = loginUrl + sep + 'redirect_to=' + encodeURIComponent(window.location.href);
				return;
			}

			var serviceId = parseInt($btn.data('service-id'), 10);
			if (!serviceId) {
				return;
			}

			var willFavorite = !$btn.hasClass('is-favorited');

			$btn.prop('disabled', true).addClass('is-loading');

			$.ajax({
				url: wpssData.apiUrl + 'favorites/' + serviceId,
				method: willFavorite ? 'POST' : 'DELETE',
				beforeSend: function(xhr) {
					xhr.setRequestHeader('X-WP-Nonce', wpssData.restNonce);
				}
			}).done(function(response) {
				// Controller echoes the resulting state; trust it, fall back to intent.
				var favorited = (response && typeof response.favorited !== 'undefined') ? !!response.favorited : willFavorite;
				WPSS.setFavoriteState($btn, favorited);

				var savedMsg = wpssData.i18n.favoriteSaved;
				var removedMsg = wpssData.i18n.favoriteRemoved;
				WPSS.showNotification(favorited ? savedMsg : removedMsg, 'success');
			}).fail(function(xhr) {
				var msg = (xhr.responseJSON && (xhr.responseJSON.message || (xhr.responseJSON.data && xhr.responseJSON.data.message)))
					|| (wpssData.i18n && wpssData.i18n.favoriteFailed)
					|| wpssData.i18n.ajaxError;
				WPSS.showNotification(msg, 'error');
			}).always(function() {
				$btn.prop('disabled', false).removeClass('is-loading');
			});
		});
	};

	/**
	 * Sync a favorite toggle's visual + a11y state.
	 *
	 * @param {jQuery}  $btn      The toggle button.
	 * @param {boolean} favorited Whether the service is now favorited.
	 */
	WPSS.setFavoriteState = function($btn, favorited) {
		$btn.toggleClass('is-favorited', favorited);
		$btn.attr('aria-pressed', favorited ? 'true' : 'false');

		var isInline = $btn.hasClass('wpss-fav-toggle--inline');
		var label;
		if (isInline) {
			label = favorited
				? wpssData.i18n.favoriteSavedLabel
				: wpssData.i18n.favoriteSaveLabel;
		} else {
			label = favorited
				? wpssData.i18n.favoriteRemoveLabel
				: wpssData.i18n.favoriteAddLabel;
			$btn.attr('aria-label', label).attr('title', label);
		}
		$btn.find('.wpss-fav-toggle__label').text(label);
	};

	/**
	 * Escape HTML entities.
	 */
	WPSS.escapeHtml = function(text) {
		const div = document.createElement('div');
		div.textContent = text;
		return div.innerHTML;
	};

	/**
	 * Show toast notification.
	 *
	 * @param {string} message - The message to display.
	 * @param {string} type    - The type: 'success', 'error', 'warning', 'info'.
	 * @param {number} duration - How long to show (ms). Default 4000.
	 */
	WPSS.showNotification = function(message, type, duration) {
		type = type || 'info';
		duration = duration || 4000;

		// Create notification container if it doesn't exist.
		let $container = $('#wpss-notification-container');
		if (!$container.length) {
			$container = $('<div id="wpss-notification-container"></div>');
			$('body').append($container);
		}

		// Icon based on type.
		const icons = {
			success: '<svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>',
			error: '<svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/></svg>',
			warning: '<svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>',
			info: '<svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/></svg>'
		};

		// Create notification element.
		const $notification = $(`
			<div class="wpss-notification wpss-notification--${type}">
				<span class="wpss-notification__icon">${icons[type] || icons.info}</span>
				<span class="wpss-notification__message">${WPSS.escapeHtml(message)}</span>
				<button type="button" class="wpss-notification__close">&times;</button>
			</div>
		`);

		// Add to container.
		$container.append($notification);

		// Trigger animation.
		setTimeout(function() {
			$notification.addClass('wpss-notification--visible');
		}, 10);

		// Close button.
		$notification.find('.wpss-notification__close').on('click', function() {
			$notification.removeClass('wpss-notification--visible');
			setTimeout(function() {
				$notification.remove();
			}, 300);
		});

		// Auto-remove after duration.
		setTimeout(function() {
			$notification.removeClass('wpss-notification--visible');
			setTimeout(function() {
				$notification.remove();
			}, 300);
		}, duration);
	};

	/**
	 * Buyer declines a pending extra-work quote.
	 *
	 * One handler for every Decline button: the order page and the extension
	 * page. The button carries the extension request id in data-request.
	 */
	WPSS.initExtensionDecline = function() {
		$(document).on('click', '.wpss-extension-decline-btn', function(e) {
			e.preventDefault();
			var $btn = $(this);
			var i18n = wpssData.i18n || {};

			WPSS.showConfirm(i18n.confirmDeclineExtension, function() {
				var fail = function(message) {
					$btn.prop('disabled', false);
					WPSS.showNotification(message || i18n.declineFailed, 'error');
				};

				$btn.prop('disabled', true);
				$.post(wpssData.ajaxUrl, {
					action: 'wpss_decline_extension',
					request_id: $btn.data('request') || '',
					_ajax_nonce: wpssData.declineExtensionNonce
				}).done(function(res) {
					if (res && res.success) {
						location.reload();
						return;
					}
					fail(res && res.data && res.data.message);
				}).fail(function(xhr) {
					fail(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message);
				});
			}, { tone: 'danger', confirmText: i18n.decline });
		});
	};

	/**
	 * Show a confirm dialog (replaces browser confirm()).
	 *
	 * A callback wrapper over window.wpssConfirm (wpss-ui.js), which owns the dialog
	 * role, focus trap, Esc, focus return and the prompt field. Nothing here builds markup.
	 *
	 * @param {string}   message   - The message to display.
	 * @param {Function} onConfirm - Called on confirm; receives the reason when options.prompt is set.
	 * @param {Object}   options   - Optional: title, confirmText, cancelText,
	 *                               tone ('danger' renders a danger confirm),
	 *                               prompt (label for a required reason field).
	 */
	WPSS.showConfirm = function(message, onConfirm, options) {
		options = options || {};
		var i18n = (wpssData && wpssData.i18n) || {};
		var opts = { title: options.title, cancelText: options.cancelText, tone: options.tone };
		opts.confirmText = options.confirmText || ('danger' === options.tone ? i18n.delete : i18n.confirm);
		if (options.prompt) {
			opts.prompt = { label: options.prompt, required: true, requiredMessage: i18n.promptRequired };
		}

		window.wpssConfirm(message, opts).then(function(result) {
			if (false === result) {
				return;
			}
			if (onConfirm) {
				onConfirm(options.prompt ? $.trim(result) : '');
			}
		});
	};

	/**
	 * Show a prompt dialog (replaces browser prompt()): a confirm with a text field.
	 *
	 * @param {string}   message  - The prompt message.
	 * @param {Function} onSubmit - Callback with the entered value.
	 * @param {Object}   options  - Optional: placeholder, submitText, cancelText, required.
	 */
	WPSS.showPrompt = function(message, onSubmit, options) {
		options = options || {};
		var i18n = (wpssData && wpssData.i18n) || {};

		window.wpssConfirm(message, {
			confirmText: options.submitText || i18n.submit,
			cancelText: options.cancelText,
			prompt: {
				placeholder: options.placeholder || '',
				required: false !== options.required,
				requiredMessage: i18n.promptRequired
			}
		}).then(function(value) {
			if (false !== value && onSubmit) {
				onSubmit(value);
			}
		});
	};

	/**
	 * Requirements View - Expand/Collapse and Copy to Clipboard.
	 */
	WPSS.initRequirementsView = function() {
		// Expand/Collapse toggle.
		$(document).on('click', '.wpss-requirement-view__expand-btn', function() {
			const $btn = $(this);
			const $answer = $btn.closest('.wpss-requirement-view__answer');
			const isExpanded = $btn.attr('aria-expanded') === 'true';

			if (isExpanded) {
				// Collapse.
				$answer.removeClass('wpss-requirement-view__answer--expanded')
					   .addClass('wpss-requirement-view__answer--collapsed');
				$btn.attr('aria-expanded', 'false');
				$btn.find('.wpss-expand-text').show();
				$btn.find('.wpss-collapse-text').hide();
			} else {
				// Expand.
				$answer.removeClass('wpss-requirement-view__answer--collapsed')
					   .addClass('wpss-requirement-view__answer--expanded');
				$btn.attr('aria-expanded', 'true');
				$btn.find('.wpss-expand-text').hide();
				$btn.find('.wpss-collapse-text').show();
			}
		});

		// Copy to clipboard.
		$(document).on('click', '.wpss-requirement-view__copy-btn', function() {
			const $btn = $(this);
			const text = $btn.data('copy-text');

			if (!text) {
				return;
			}

			// Use modern clipboard API if available.
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(function() {
					WPSS.showCopySuccess($btn);
				}).catch(function() {
					WPSS.fallbackCopy(text, $btn);
				});
			} else {
				WPSS.fallbackCopy(text, $btn);
			}
		});

		// Image preview lightbox — one item, so no prev/next renders.
		$(document).on('click', '.wpss-requirement-view__thumbnail', function() {
			WPSS.openLightbox([{ src: $(this).attr('src'), alt: $(this).attr('alt') || '' }], 0);
		});
	};

	/**
	 * Open the image lightbox.
	 *
	 * The ONE lightbox implementation in the plugin. single-service.js used to
	 * carry a second one under the same `.wpss-lightbox` class name, and it
	 * never set the `--visible` modifier that frontend.css requires — so every
	 * click on a gallery image appended a node with opacity 0 / visibility
	 * hidden and nothing appeared (Basecamp 10244564339).
	 *
	 * @param {Array}  items Items to show, as [{ src, alt }, ...].
	 * @param {number} index Zero-based item to open on.
	 */
	WPSS.openLightbox = function(items, index) {
		items = (items || []).filter(function(item) {
			return item && item.src;
		});

		if (!items.length) {
			return;
		}

		var i18n = (window.wpssData && wpssData.i18n) || {};
		var current = Math.min(Math.max(parseInt(index, 10) || 0, 0), items.length - 1);
		var multiple = items.length > 1;
		var opener = document.activeElement;

		var $lightbox = $(
			'<div class="wpss-lightbox" role="dialog" aria-modal="true" aria-label="' + WPSS.escapeHtml(i18n.imagePreview || 'Image preview') + '">' +
				'<div class="wpss-lightbox__backdrop"></div>' +
				'<div class="wpss-lightbox__content"><img src="" alt=""></div>' +
				'<button type="button" class="wpss-lightbox__close" aria-label="' + WPSS.escapeHtml(i18n.close || 'Close') + '">&times;</button>' +
				(multiple
					? '<button type="button" class="wpss-lightbox__nav wpss-lightbox__nav--prev" aria-label="' + WPSS.escapeHtml(i18n.previousImage || 'Previous image') + '">&#8249;</button>' +
					  '<button type="button" class="wpss-lightbox__nav wpss-lightbox__nav--next" aria-label="' + WPSS.escapeHtml(i18n.nextImage || 'Next image') + '">&#8250;</button>'
					: '') +
			'</div>'
		);

		var $content = $lightbox.find('.wpss-lightbox__content');
		var $img = $content.find('img');

		// Wraps, so prev from the first lands on the last.
		var show = function(next) {
			current = (next + items.length) % items.length;
			$content.removeClass('wpss-lightbox__content--zoomed');
			$img.attr('src', items[current].src).attr('alt', items[current].alt || '');
		};

		show(current);

		$('body').append($lightbox).addClass('wpss-modal-active');

		// Read by the single-service gallery so its own arrow keys stop driving
		// the page image while the overlay owns them.
		WPSS.lightboxOpen = true;

		/*
		 * Animate in, THEN move focus. The overlay starts at visibility:
		 * hidden so the transition has something to animate from, and a
		 * visibility:hidden element cannot take focus — focusing before the
		 * modifier lands silently left focus on the page behind.
		 */
		setTimeout(function() {
			$lightbox.addClass('wpss-lightbox--visible');

			// Native focus(), not $.trigger('focus') — jQuery 3.7 dispatches a
			// focus EVENT there, which does not move the caret.
			$lightbox.find('.wpss-lightbox__close').get(0).focus();
		}, 10);

		var close = function() {
			WPSS.lightboxOpen = false;
			$(document).off('keydown.wpss-lightbox');
			$lightbox.removeClass('wpss-lightbox--visible');
			$('body').removeClass('wpss-modal-active');
			setTimeout(function() {
				$lightbox.remove();
			}, 300);
			if (opener && typeof opener.focus === 'function') {
				opener.focus();
			}
		};

		$lightbox.on('click', '.wpss-lightbox__backdrop, .wpss-lightbox__close', close);
		$lightbox.on('click', '.wpss-lightbox__nav--prev', function() {
			show(current - 1);
		});
		$lightbox.on('click', '.wpss-lightbox__nav--next', function() {
			show(current + 1);
		});

		// Zoom. The cursor promises it and themes commonly ship
		// maximum-scale=1, which kills native pinch on the whole page.
		$img.on('click dblclick', function(e) {
			e.preventDefault();
			$content.toggleClass('wpss-lightbox__content--zoomed');
		});

		$(document).on('keydown.wpss-lightbox', function(e) {
			if ('Escape' === e.key) {
				e.preventDefault();
				close();
				return;
			}

			if (multiple && ('ArrowLeft' === e.key || 'ArrowRight' === e.key)) {
				e.preventDefault();
				show(current + ('ArrowLeft' === e.key ? -1 : 1));
				return;
			}

			if ('Tab' === e.key) {
				var $focusable = $lightbox.find('button');
				var first = $focusable.get(0);
				var last = $focusable.get($focusable.length - 1);

				if (e.shiftKey && document.activeElement === first) {
					e.preventDefault();
					last.focus();
				} else if (!e.shiftKey && document.activeElement === last) {
					e.preventDefault();
					first.focus();
				}
			}
		});
	};

	/**
	 * Show copy success feedback.
	 */
	WPSS.showCopySuccess = function($btn) {
		$btn.addClass('copied');

		// Change icon to checkmark temporarily.
		const originalHtml = $btn.html();
		$btn.html('<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg>');

		setTimeout(function() {
			$btn.removeClass('copied').html(originalHtml);
		}, 2000);
	};

	/**
	 * Fallback copy method for older browsers.
	 */
	WPSS.fallbackCopy = function(text, $btn) {
		const textarea = document.createElement('textarea');
		textarea.value = text;
		textarea.style.position = 'fixed';
		textarea.style.left = '-9999px';
		document.body.appendChild(textarea);
		textarea.select();

		try {
			document.execCommand('copy');
			WPSS.showCopySuccess($btn);
		} catch (err) {
			console.error('Copy failed:', err);
		}

		document.body.removeChild(textarea);
	};

	/**
	 * Portfolio Services Options.
	 */
	WPSS.portfolioServicesOptions = function() {
		const select = document.querySelector('#portfolio-service');
		const canvas = WPSS.textMeasureCanvas || document.createElement('canvas');
		const context = canvas.getContext('2d');
		const ellipsis = '...';

		WPSS.textMeasureCanvas = canvas;

		if (!select || !context) {
			return;
		}

		const getTruncatedText = function(text, maxWidth) {
			if (context.measureText(text).width <= maxWidth) {
				return text;
			}

			let low = 0;
			let high = text.length;

			while (low < high) {
				const mid = Math.ceil((low + high) / 2);
				const trial = text.slice(0, mid) + ellipsis;

				if (context.measureText(trial).width <= maxWidth) {
					low = mid;
				} else {
					high = mid - 1;
				}
			}

			return text.slice(0, low) + ellipsis;
		};

		const updateOptionLabels = function() {
			const computedStyle = window.getComputedStyle(select);
			const selectWidth = Math.max(select.offsetWidth, Math.round(select.getBoundingClientRect().width));
			const availableWidth = Math.max(
				80,
				selectWidth -
				parseFloat(computedStyle.paddingLeft) -
				parseFloat(computedStyle.paddingRight) -
				28
			);

			context.font = computedStyle.font;

			Array.from(select.options).forEach(option => {
				const originalText = option.dataset.fulltext || option.textContent.trim();

				option.dataset.fulltext = originalText;
				option.title = originalText;
				option.textContent = getTruncatedText(originalText, availableWidth);
			});

			select.title = select.selectedOptions[0]?.dataset.fulltext || '';
		};

		updateOptionLabels();
		window.requestAnimationFrame(updateOptionLabels);
		window.setTimeout(updateOptionLabels, 150);

		if (select.dataset.wpssOptionsBound === 'true') {
			return;
		}

		select.dataset.wpssOptionsBound = 'true';
		['change', 'focus', 'mousedown'].forEach(eventName => {
			select.addEventListener(eventName, updateOptionLabels);
		});
		select.addEventListener('touchstart', updateOptionLabels, { passive: true });
		window.addEventListener('resize', updateOptionLabels);
	};

	/**
	 * Let position: sticky survive a clipping ancestor.
	 *
	 * An ancestor with `overflow: hidden` makes `position: sticky` inert on
	 * every descendant. Themes routinely set it on their page wrapper to stop
	 * horizontal scroll, and it silently kills the vertical axis too. Measured
	 * on the stock theme: the single-service sidebar is correctly
	 * `position: sticky; top: 64px` with 1000px of room in its container, yet
	 * scrolled straight off screen. That sidebar carries the price and the
	 * Order button, so on a long service page the buyer loses the buy button.
	 *
	 * Deliberately NOT done in CSS. A selector cannot ask whether an element is
	 * already clipping, so a blanket rule has to clip every ancestor -- which
	 * cut 55px off each end of the theme's full-bleed breadcrumb bar when tried.
	 * Walking the real ancestors lets us relax only the ones that clip and
	 * introduce clipping nowhere.
	 *
	 * This does not emulate sticky (the old initStickyPackages did, and was
	 * removed for good reason). It runs once and lets native sticky work.
	 */
	var STICKY_SURFACES = [
		'.wpss-sticky',
		'.wpss-service-sidebar',
		'.wpss-service-main',
		'.wpss-sidebar-header',
		'.wpss-requirements-page__sidebar',
		'.wpss-dashboard__sidebar'
	].join(',');

	/**
	 * Measure what is actually pinned to the top of the viewport.
	 *
	 * --wpss-sticky-top was admin-bar-only: 32px, 64px with the bar, 78px with
	 * the bar on mobile. It knew nothing about the THEME's header, so on BuddyX
	 * (and any theme with a fixed header) a sticky sidebar pinned underneath it.
	 * Measured on this sandbox with BuddyX's sticky header on: the header is
	 * fixed at top 32px and 79px tall, so it occupies 32-111px, while the
	 * service sidebar pinned at 64px -- 47px of it, including part of the price
	 * and the Order button, sat behind the header (Basecamp 10207973462).
	 *
	 * A stylesheet cannot fix this: the offset depends on a third party's header,
	 * which varies per theme, per breakpoint, and often shrinks on scroll. So it
	 * is measured. Notes on the approach:
	 *
	 * - The admin bar is itself a fixed top bar, so measuring covers
	 *   "admin bar + theme header" in one number rather than adding cases.
	 * - The result is a FLOOR over the CSS value, never a replacement, so a site
	 *   with no theme header keeps exactly the offset it has today. This fixes
	 *   the broken case without moving anything on the working ones.
	 * - Written to <body>, not :root -- `.admin-bar` declares the variable on
	 *   body, and a custom property on a descendant beats one on the ancestor.
	 * - WPSS's own sticky surfaces are excluded, or the sidebar would measure
	 *   itself and walk down the page.
	 * - Recomputed on resize and (throttled) on scroll, because themes routinely
	 *   shrink their header once scrolled.
	 */
	var STICKY_TOP_VAR = '--wpss-sticky-top';

	function measurePinnedTop() {
		var viewportW = window.innerWidth;
		var viewportH = window.innerHeight;
		var bars = [];

		document.querySelectorAll('body *').forEach(function(el) {
			// Never measure our own sticky surfaces.
			if (el.closest(STICKY_SURFACES)) {
				return;
			}

			var cs = getComputedStyle(el);

			if (cs.position !== 'fixed' && cs.position !== 'sticky') {
				return;
			}

			if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) === 0) {
				return;
			}

			var r = el.getBoundingClientRect();

			// A top bar spans most of the width, is tall enough to matter, and is
			// not tall enough to be an overlay, drawer or full-screen menu.
			if (r.height < 8 || r.height > viewportH * 0.4) {
				return;
			}
			if (r.width < viewportW * 0.5) {
				return;
			}
			// In the upper region of the viewport and still visible.
			if (r.bottom <= 0 || r.top > viewportH * 0.3) {
				return;
			}

			bars.push({ top: r.top, bottom: r.bottom });
		});

		// Bars STACK. On an admin-bar site with a fixed theme header the header
		// sits at top: 32px, not 0 — so a naive "is it at the very top" test
		// misses it, which is exactly how the theme header went unmeasured on the
		// first attempt at this fix. Walk them in order instead and grow the
		// pinned region only while each bar starts where the last one ended;
		// anything floating lower is not part of the fixed chrome.
		bars.sort(function(a, b) {
			return a.top - b.top;
		});

		var bottom = 0;

		bars.forEach(function(bar) {
			if (bar.top <= bottom + 2) {
				bottom = Math.max(bottom, bar.bottom);
			}
		});

		return Math.round(bottom);
	}

	WPSS.syncStickyTop = function() {
		var body = document.body;
		if (!body) {
			return;
		}

		// Clear our own value first so the CSS floor can be read back honestly.
		body.style.removeProperty(STICKY_TOP_VAR);

		var cssFloor = parseFloat(getComputedStyle(body).getPropertyValue(STICKY_TOP_VAR)) || 0;
		var extra = (window.wpssData && parseFloat(window.wpssData.stickyTopOffset)) || 0;
		var measured = measurePinnedTop();

		if (measured <= 0) {
			return; // Nothing pinned -- leave the stylesheet in charge.
		}

		var total = measured + extra + STICKY_TOP_GAP;

		if (total > cssFloor) {
			body.style.setProperty(STICKY_TOP_VAR, total + 'px');
		}
	};

	// Breathing room between the theme header and whatever pins below it.
	var STICKY_TOP_GAP = 16;

	WPSS.enableSticky = function() {
		document.querySelectorAll(STICKY_SURFACES).forEach(function(el) {
			if (getComputedStyle(el).position !== 'sticky') {
				return; // Stacked layout (mobile) -- nothing to protect.
			}
			var node = el.parentElement;
			while (node && node !== document.documentElement) {
				var cs = getComputedStyle(node);
				// Only 'hidden'. An ancestor set to auto/scroll is a deliberate
				// scroll container and releasing it would break that surface;
				// sticky simply resolves against it instead of the viewport.
				if (cs.overflowY === 'hidden') {
					// clip is the only value that may pair with visible --
					// hidden + visible computes the visible axis to auto, which
					// creates a scroll container and breaks sticky just as badly.
					if (cs.overflowX === 'hidden') {
						node.style.overflowX = 'clip';
					}
					node.style.overflowY = 'visible';
				}
				node = node.parentElement;
			}
		});
	};

	/**
	 * Stand our container down when the theme already has one.
	 *
	 * The standalone checkout wraps itself in .wpss-container because plenty of
	 * themes never open a content wrapper on that route and the page would
	 * otherwise run the full width of the viewport. But where a theme DOES
	 * constrain, ours nests inside it and adds a second gutter for nothing -
	 * measured at 1170px of content becoming 1100px, and 70px of gutter at
	 * 390px instead of 30px. Owner decision, 2026-08-18: the theme's own
	 * container wins wherever there is one.
	 *
	 * CSS cannot ask "is one of my ancestors already constraining me", so this
	 * walks the real ancestors, the way enableSticky() above does. An ancestor
	 * counts as constraining only if it is actually narrower than the page -
	 * a max-width that never binds at this viewport is not doing anything, and
	 * standing down for it would leave the checkout full-bleed after all.
	 */
	WPSS.relaxRedundantContainer = function() {
		document.querySelectorAll('[data-wpss-auto-container]').forEach(function(el) {
			var pageWidth = document.documentElement.clientWidth;
			var node = el.parentElement;

			while (node && node !== document.documentElement) {
				var width = node.getBoundingClientRect().width;

				// Narrower than the viewport by more than a scrollbar's worth
				// means this ancestor is genuinely holding the content in.
				if (width > 0 && width < pageWidth - 4) {
					el.style.maxWidth = 'none';
					el.style.paddingLeft = '0';
					el.style.paddingRight = '0';
					return;
				}

				node = node.parentElement;
			}
		});
	};

	// Initialize on DOM ready.
	$(document).ready(function() {
		WPSS.init();
		WPSS.enableSticky();
		WPSS.relaxRedundantContainer();
		WPSS.syncStickyTop();

		// Themes shrink their header on scroll and reflow it on resize, so the
		// offset is not a one-time measurement. rAF-throttled: this reads layout,
		// and doing that unthrottled on scroll is how you build a janky page.
		var stickyTopQueued = false;

		function queueStickyTopSync() {
			if (stickyTopQueued) {
				return;
			}
			stickyTopQueued = true;
			window.requestAnimationFrame(function() {
				stickyTopQueued = false;
				WPSS.syncStickyTop();
			});
		}

		window.addEventListener('resize', queueStickyTopSync);
		window.addEventListener('scroll', queueStickyTopSync, { passive: true });

		// One more pass after web fonts and late-loading theme scripts settle —
		// a header measured before its font loads can be several pixels short.
		window.addEventListener('load', queueStickyTopSync);
	});


	/**
	 * Keep the unread badges honest without a reload.
	 *
	 * One small request every 30 seconds, only while the tab is visible, and one more the moment the tab comes
	 * back. The server number replaces the badge text (never "+1"), so it cannot drift from the real count.
	 * Pages with no badge never start the timer.
	 */
	$(function() {
		var restUrl = window.wpss && window.wpss.restUrl;
		var restNonce = window.wpss && window.wpss.restNonce;

		if (!restUrl || !restNonce || !document.querySelector('[data-wpss-notification-count]')) {
			return;
		}

		function refreshBadges() {
			if (document.visibilityState !== 'visible') {
				return;
			}

			window.fetch(restUrl + 'notifications/unread-count', {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': restNonce }
			}).then(function(response) {
				return response.ok ? response.json() : null;
			}).then(function(data) {
				if (!data || typeof data.unread_count !== 'number') {
					return;
				}
				document.querySelectorAll('[data-wpss-notification-count]').forEach(function(badge) {
					badge.textContent = String(data.unread_count);
					badge.hidden = data.unread_count < 1;
				});
			}).catch(function() {
				// Offline or a blip: the next tick tries again.
			});
		}

		setInterval(refreshBadges, 30000);
		document.addEventListener('visibilitychange', refreshBadges);
	});
})(jQuery);
