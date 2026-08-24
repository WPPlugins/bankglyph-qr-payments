/**
 * Block checkout registration for the Shaim bankwire + QR gateway.
 *
 * Plain JS against the WP/WC globals (no build step): registers a payment
 * method in the Cart/Checkout Blocks. The QR code itself is shown after the
 * order is placed (order-received page + e-mail), so the in-checkout content is
 * just the configured description.
 */
( function ( wc, element, htmlEntities ) {
	'use strict';

	if ( ! wc || ! wc.wcBlocksRegistry || ! wc.wcBlocksRegistry.registerPaymentMethod ) {
		return;
	}

	const createElement = element.createElement;
	const decodeEntities = htmlEntities.decodeEntities;
	const getSetting = wc.wcSettings && wc.wcSettings.getSetting ? wc.wcSettings.getSetting : function () {
		return {};
	};

	const settings = getSetting( 'shaim_bankwire_data', {} );
	const title = decodeEntities( settings.title || 'Bankovní převod (QR platba)' );

	const Description = function () {
		return createElement(
			'div',
			{ className: 'shaim-bankwire-qr-description' },
			decodeEntities( settings.description || '' )
		);
	};

	wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'shaim_bankwire',
		label: title,
		ariaLabel: title,
		content: createElement( Description, null ),
		edit: createElement( Description, null ),
		canMakePayment: function () {
			return true;
		},
		supports: {
			features: settings.supports || ['products']
		}
	} );
} )( window.wc, window.wp.element, window.wp.htmlEntities );
