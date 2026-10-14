/**
 * Block checkout registration for the Shaim bankwire + QR gateway.
 *
 * Plain JS against the WP/WC globals (no build step): registers a payment
 * method in the Cart/Checkout Blocks. The QR code itself is shown after the
 * order is placed (order-received page + e-mail), so the in-checkout content is
 * just the configured description.
 */
( function ( windowObject ) {
	'use strict';

	if ( typeof windowObject.shaimRegisterPaymentMethod !== 'function' ) {
		return;
	}
	windowObject.shaimRegisterPaymentMethod( {
		name: 'shaim_bankwire',
		settingsKey: 'shaim_bankwire_data',
		fallbackTitle: 'Bankovní převod (QR platba)'
	} );
} )( window );
