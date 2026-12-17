/**
 * The invoice page's Print / save as PDF button (templates/order/invoice.php).
 *
 * @since 2.1.0
 */
document.querySelector( '[data-wpss-invoice-print]' )?.addEventListener( 'click', () => window.print() );
