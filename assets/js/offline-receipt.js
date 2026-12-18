/**
 * Offline payment: the buyer's proof-of-payment upload and the receipt's
 * Print button (OfflineGateway::display_buyer_receipt_upload() and
 * ::display_payment_receipt()).
 *
 * REST base, nonce and the error text come from the form's data-* attributes.
 *
 * @package WPSellServices
 * @since   2.1.0
 */
jQuery(function($){
	$('#wpss-receipt-form').on('submit', function(e){
		e.preventDefault();
		var $f = $(this), $b = $f.find('button[type="submit"]');
		$b.prop('disabled', true);
		$.ajax({
			url: $f.attr('data-rest-url') + $f.find('[name="order_id"]').val() + '/receipts',
			method: 'POST',
			data: new FormData(this),
			processData: false,
			contentType: false,
			beforeSend: function(xhr){ xhr.setRequestHeader('X-WP-Nonce', $f.attr('data-nonce')); },
			success: function(){ location.reload(); },
			error: function(xhr){
				var m = (xhr.responseJSON && xhr.responseJSON.message) || $f.attr('data-error');
				window.wpssToast(m, 'error');
				$b.prop('disabled', false);
			}
		});
	});

	$('.wpss-receipt-print').on('click', function(){ window.print(); });
});
