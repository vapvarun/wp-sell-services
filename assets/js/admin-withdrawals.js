/**
 * Admin Withdrawals (Payouts) page.
 *
 * Single mark-paid / approve / reject via the shared confirm dialog, bulk actions via
 * wpssConfirm, feedback via wpssToast. All state changes route through the
 * wpss_process_withdrawal / wpss_bulk_process_withdrawals AJAX handlers,
 * which delegate to EarningsService — mark-paid is idempotent server-side.
 *
 * Localized data: window.wpssWithdrawals { ajaxUrl, nonce, bulkNonce, i18n }.
 *
 * @package WPSellServices
 * @since   1.5.1
 */

( function( $ ) {
	'use strict';

	$( function() {
		var settings = window.wpssWithdrawals;

		if ( ! settings || ! $( '.wpss-withdrawals-page' ).length ) {
			return;
		}

		function notify( message, type ) {
			if ( window.wpssToast ) {
				window.wpssToast( message, type || 'error' );
				return;
			}
			// wpss-ui.js is a dependency, but never fail silently if it changes.
			window.console && console.error( message );
		}

		/**
		 * Format a settlement total the way wpss_format_price() does server-side:
		 * symbol first, grouped thousands, the currency's own decimal count.
		 *
		 * @param {number} amount Raw amount.
		 * @return {string} Display string.
		 */
		function formatMoney( amount ) {
			return window.wpssMoney.format( amount );
		}

		/**
		 * The rows an admin may still act on. Completed and rejected rows render
		 * their checkbox disabled, so they can never be swept into a bulk action
		 * by "select all".
		 *
		 * @return {jQuery} Checked, enabled row checkboxes.
		 */
		function selectedRows() {
			return $( 'input[name="withdrawal_ids[]"]:checked' ).not( ':disabled' );
		}

		/* ---- Single actions: confirm with an optional note ---- */

		// The plugin's own dialog, not a second hand-built one: it moves focus
		// inside, keeps Tab there, closes on Esc and returns focus to the row.
		$( '.wpss-process-withdrawal' ).on( 'click', function( e ) {
			e.preventDefault();

			var $btn   = $( this );
			var action = $btn.data( 'action' );

			window.wpssConfirm(
				( settings.i18n.descriptions[ action ] || '' )
					.replace( '%amount%', $btn.data( 'amount' ) )
					.replace( '%vendor%', $btn.data( 'vendor' ) ),
				{
					title: settings.i18n.titles[ action ] || settings.i18n.titles.fallback,
					tone: 'reject' === action ? 'danger' : '',
					prompt: { label: settings.i18n.noteLabels[ action ] }
				}
			).then( function( note ) {
				if ( false === note ) {
					return;
				}

				$btn.prop( 'disabled', true );

				$.post( settings.ajaxUrl, {
					action: 'wpss_process_withdrawal',
					nonce: settings.nonce,
					withdrawal_id: $btn.data( 'withdrawal-id' ),
					action_type: action,
					admin_note: note
				} ).done( function( response ) {
					if ( response.success ) {
						window.location.reload();
						return;
					}
					notify( ( response.data && response.data.message ) || settings.i18n.error );
					$btn.prop( 'disabled', false );
				} ).fail( function() {
					notify( settings.i18n.error );
					$btn.prop( 'disabled', false );
				} );
			} );
		} );

		/* ---- Balances: record money the owner has already sent ---- */

		$( '.wpss-record-payment' ).on( 'click', function() {
			var data   = this.dataset;
			var text   = settings.i18n.payment;
			var body   = document.getElementById( 'wpss-payment-form' ).content.firstElementChild.cloneNode( true );
			var amount = body.querySelector( '#wpss-payment-amount' );
			var method = body.querySelector( '#wpss-payment-method' );
			var saved;

			amount.value = amount.max = data.available;
			body.querySelector( '#wpss-payment-available' ).textContent = text.available.replace( '%amount%', formatMoney( data.available ) );
			body.querySelector( '#wpss-payment-destination' ).textContent = data.destination ? text.destination.replace( '%destination%', data.destination ) : text.noDetails;
			if ( method.querySelector( 'option[value="' + data.method + '"]' ) ) {
				method.value = data.method;
			}

			function confirmText() {
				return text.confirm.replace( '%amount%', formatMoney( amount.value || 0 ) );
			}
			amount.addEventListener( 'input', function() {
				var error = body.querySelector( '.wpss-confirm__error' );
				if ( error ) {
					error.remove();
				}
				amount.removeAttribute( 'aria-invalid' );
				body.closest( '.wpss-confirm' ).querySelector( '.wpss-btn--primary' ).textContent = confirmText();
			} );

			window.wpssConfirm( text.message, {
				title: text.title.replace( '%vendor%', data.vendor ),
				confirmText: confirmText(),
				body: body,
				onConfirm: function() {
					if ( ! amount.checkValidity() ) {
						amount.setAttribute( 'aria-invalid', 'true' );
						return Promise.reject( {
							message: amount.validity.rangeOverflow ? text.tooMuch.replace( '%amount%', formatMoney( data.available ) ) : text.amount,
							field: amount
						} );
					}
					return window.wp.apiFetch( {
						path: '/wpss/v1/withdrawals',
						method: 'POST',
						data: {
							vendor_id: parseInt( data.vendorId, 10 ),
							amount: parseFloat( amount.value ),
							method: method.value,
							note: body.querySelector( '#wpss-payment-note' ).value
						}
					} ).then( function( row ) {
						saved = row;
					} );
				}
			} ).then( function( done ) {
				if ( done ) {
					var url = new URL( window.location.href );
					url.searchParams.set( 'updated', saved.id );
					window.location.assign( url );
				}
			} );
		} );

		/* ---- Bulk actions ---- */

		$( '#cb-select-all-1, #cb-select-all-2' ).on( 'change', function() {
			$( 'input[name="withdrawal_ids[]"]' ).not( ':disabled' ).prop( 'checked', $( this ).prop( 'checked' ) );
		} );

		$( '.wpss-withdrawals-bulk-apply' ).on( 'click', function( e ) {
			e.preventDefault();

			var bulkAction = $( '.wpss-withdrawals-bulk-select' ).val();
			if ( ! bulkAction ) {
				return;
			}

			var $rows = selectedRows();
			var ids   = $rows.map( function() {
				return this.value;
			} ).get();

			if ( ! ids.length ) {
				notify( settings.i18n.selectFirst );
				return;
			}

			// Before the owner sends money for the whole batch, not after.
			var $short = $rows.filter( '[data-balance-note]' );
			if ( 'complete' === bulkAction && $short.length ) {
				notify( '#' + $short.val() + ': ' + $short.attr( 'data-balance-note' ) );
				return;
			}

			var label      = settings.i18n.bulkLabels[ bulkAction ] || bulkAction;
			var confirmMsg = settings.i18n.bulkConfirm
				.replace( '%action%', label )
				.replace( '%count%', String( ids.length ) );

			var $btn = $( this );

			// No title: the message already opens with the action, and a title of
			// the same word read as "Approve Approve 3 withdrawal(s)?".
			window.wpssConfirm( confirmMsg, {
				confirmText: label,
				tone: 'reject' === bulkAction ? 'danger' : undefined
			} ).then( function( confirmed ) {
				if ( ! confirmed ) {
					return false;
				}

				// Only marking paid moves money records. Approve and reject are
				// reversible bookkeeping, so they stop at one confirmation.
				if ( 'complete' !== bulkAction ) {
					return true;
				}

				// Second confirmation: state the exact total, how many vendors it
				// settles, and that the site does NOT send the money. On the
				// manual rail the admin has already paid out-of-band; this step
				// only records it and debits the wallets.
				var total   = 0;
				var vendors = {};
				var methods = {};

				$rows.each( function() {
					total += parseFloat( this.getAttribute( 'data-amount' ) ) || 0;
					vendors[ this.getAttribute( 'data-vendor-id' ) ] = true;

					// A batch normally spans rails — some vendors take PayPal,
					// some a bank transfer. Show the breakdown so the admin can
					// see what they still have to pay, and by which method.
					var method = this.getAttribute( 'data-method' ) || '';
					methods[ method ] = ( methods[ method ] || 0 ) + 1;
				} );

				var breakdown = Object.keys( methods ).sort().map( function( method ) {
					return method + ' ×' + methods[ method ];
				} ).join( ', ' );

				var settleMsg = settings.i18n.settleBody
					.replace( '%total%', formatMoney( total ) )
					.replace( '%vendors%', String( Object.keys( vendors ).length ) )
					.replace( '%count%', String( ids.length ) )
					.replace( '%methods%', breakdown );

				return window.wpssConfirm( settleMsg, {
					title: settings.i18n.settleTitle,
					confirmText: settings.i18n.settleAction,
					tone: 'danger'
				} );
			} ).then( function( proceed ) {
				if ( ! proceed ) {
					return;
				}

				$btn.prop( 'disabled', true );

				$.post( settings.ajaxUrl, {
					action: 'wpss_bulk_process_withdrawals',
					bulk_action: bulkAction,
					withdrawal_ids: ids,
					nonce: settings.bulkNonce
				} ).done( function( response ) {
					if ( response.success ) {
						window.location.reload();
						return;
					}
					notify( ( response.data && response.data.message ) || settings.i18n.error );
					$btn.prop( 'disabled', false );
				} ).fail( function() {
					notify( settings.i18n.error );
					$btn.prop( 'disabled', false );
				} );
			} );
		} );
	} );
}( jQuery ) );
