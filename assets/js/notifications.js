/**
 * Notifications list (templates/partials/notifications-list.php): mark one or all read.
 *
 * Reads the AJAX URL and nonce from the list's data-ajax-url / data-nonce.
 *
 * @package WPSellServices
 * @since   2.1.0
 */
( function () {
	var root = document.querySelector( '.wpss-notif-center' );
	if ( ! root || root.dataset.wpssNotifBound ) {
		return;
	}
	root.dataset.wpssNotifBound = '1';

	var ajaxUrl = root.getAttribute( 'data-ajax-url' );
	var nonce   = root.getAttribute( 'data-nonce' );

	function post( action, extra ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', nonce );
		if ( extra ) {
			Object.keys( extra ).forEach( function ( k ) {
				body.append( k, extra[ k ] );
			} );
		}
		// keepalive: a row click navigates away while its mark-read is in flight.
		return fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, keepalive: true } );
	}

	// Keep the sidebar badge (server-rendered) in step with what was just read.
	function adjustBadge( by ) {
		document.querySelectorAll( '[data-wpss-notification-count]' ).forEach( function ( badge ) {
			var n = by === null ? 0 : Math.max( 0, ( parseInt( badge.textContent, 10 ) || 0 ) + by );
			badge.textContent = String( n );
			if ( ! n ) { badge.setAttribute( 'hidden', '' ); }
		} );
	}

	root.addEventListener( 'click', function ( e ) {
		var allBtn = e.target.closest( '.wpss-notif-mark-all' );
		if ( allBtn ) {
			post( 'wpss_mark_all_notifications_read' ).then( function () {
				root.querySelectorAll( '.wpss-notif-row--unread' ).forEach( function ( li ) {
					li.classList.remove( 'wpss-notif-row--unread' );
					var m = li.querySelector( '.wpss-notif-row__mark' );
					if ( m ) { m.remove(); }
				} );
				allBtn.remove();
				adjustBadge( null );
			} );
			return;
		}
		// The whole row opens what it is about, and opening it reads it.
		var row  = e.target.closest( '.wpss-notif-row' );
		var link = row ? row.querySelector( '.wpss-notif-row__link' ) : null;
		if ( link && ! e.target.closest( '.wpss-notif-row__mark' ) ) {
			if ( row.classList.contains( 'wpss-notif-row--unread' ) ) {
				post( 'wpss_mark_notification_read', { notification_id: row.getAttribute( 'data-id' ) } );
				adjustBadge( -1 );
			}
			if ( ! e.target.closest( 'a' ) ) {
				window.location.href = link.href;
			}
			return;
		}
		var oneBtn = e.target.closest( '.wpss-notif-row__mark' );
		if ( oneBtn ) {
			var li = oneBtn.closest( '.wpss-notif-row' );
			var id = li ? li.getAttribute( 'data-id' ) : 0;
			post( 'wpss_mark_notification_read', { notification_id: id } ).then( function () {
				if ( li ) { li.classList.remove( 'wpss-notif-row--unread' ); }
				oneBtn.remove();
				adjustBadge( -1 );
			} );
		}
	} );
}() );
