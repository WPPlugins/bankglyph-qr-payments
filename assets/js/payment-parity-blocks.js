/** Shared shipping restrictions and provider-method selector for online gateways. */
( function ( windowObject ) {
	'use strict';

	windowObject.shaimRegisterPaymentMethod = function ( config ) {
		const wc = windowObject.wc;
		const wp = windowObject.wp;
		if ( ! wc || ! wp || ! wp.element || ! wp.htmlEntities || ! wc.wcBlocksRegistry || ! wc.wcBlocksRegistry.registerPaymentMethod ) {
			return;
		}

		const createElement = wp.element.createElement;
		const decodeEntities = wp.htmlEntities.decodeEntities;
		const getSetting = wc.wcSettings && wc.wcSettings.getSetting ? wc.wcSettings.getSetting : function () {
			return {};
		};
		const settings = getSetting( config.settingsKey, {} );
		const title = decodeEntities( settings.title || config.fallbackTitle );
		const allowedMethods = Array.isArray( settings.allowedMethods ) ? settings.allowedMethods : [];
		const providerMethods = settings.providerMethods && typeof settings.providerMethods === 'object' ? settings.providerMethods : {};
		const providerCodes = Object.keys( providerMethods );
		// Pasma castek metod (u Comgate splatky a odlozena platba) v setinach meny. Metoda bez pasma
		// nebo s pasmem v jine mene se nezuzuje, stejne jako na serveru.
		const providerMethodBands = settings.providerMethodBands && typeof settings.providerMethodBands === 'object' ? settings.providerMethodBands : {};
		const fieldName = 'shaim_provider_method_' + config.name;

		function offeredCodes( billing ) {
			const total = billing && billing.cartTotal ? Number( billing.cartTotal.value ) : NaN;
			const minorUnit = billing && billing.currency ? Number( billing.currency.minorUnit ) : NaN;
			const currency = billing && billing.currency ? String( billing.currency.code || '' ).toUpperCase() : '';
			if ( ! isFinite( total ) || ! isFinite( minorUnit ) || currency === '' ) {
				return providerCodes;
			}
			const cents = Math.round( total * Math.pow( 10, 2 - minorUnit ) );

			return providerCodes.filter( function ( code ) {
				const band = providerMethodBands[ code ];
				if ( ! band || band.currency !== currency ) {
					return true;
				}
				return ( band.min === null || cents >= band.min ) && cents <= band.max;
			} );
		}

		const Description = function ( props ) {
			const codes = offeredCodes( props && props.billing );
			const state = wp.element.useState( codes.length > 0 ? codes[ 0 ] : '' );
			// Metoda, kterou zmena kosiku vyradila z pasma, se nahradi prvni nabizenou.
			const selectedMethod = codes.indexOf( state[ 0 ] ) !== -1 ? state[ 0 ] : ( codes.length > 0 ? codes[ 0 ] : '' );
			const setSelectedMethod = state[ 1 ];
			wp.element.useEffect( function () {
				if ( providerCodes.length === 0 || ! props || ! props.eventRegistration || ! props.eventRegistration.onPaymentSetup ) {
					return undefined;
				}
				return props.eventRegistration.onPaymentSetup( function () {
					// Prazdny vyber po zuzeni se posila taky: server pak zalozi platbu s method=ALL,
					// a kdyz mu pro jeho castku nejaka metoda vyjde, vyber odmitne.
					const paymentMethodData = {};
					paymentMethodData[ fieldName ] = selectedMethod;
					return {
						type: props.emitResponse.responseTypes.SUCCESS,
						meta: { paymentMethodData: paymentMethodData }
					};
				} );
			}, [selectedMethod, props] );

			const children = [createElement( 'div', { key: 'description' }, decodeEntities( settings.description || '' ) )];
			if ( codes.length > 0 ) {
				children.push( createElement( 'select', {
					key: 'method',
					value: selectedMethod,
					onChange: function ( event ) { setSelectedMethod( event.target.value ); },
					'aria-label': settings.paymentMethodLabel,
					required: true
				}, codes.map( function ( code ) {
					return createElement( 'option', { key: code, value: code }, decodeEntities( providerMethods[ code ] ) );
				} ) ) );
			}

			return createElement( 'div', null, children );
		};

		function selectedMethodIds( selectedShippingMethods ) {
			if ( ! selectedShippingMethods ) {
				return [];
			}
			return Object.values( selectedShippingMethods ).map( function ( method ) {
				if ( typeof method === 'string' ) {
					return method;
				}
				if ( method && typeof method === 'object' ) {
					return method.rate_id || method.id || method.method_id || '';
				}
				return '';
			} ).filter( function ( method ) {
				return method !== '';
			} );
		}

		function canMakePayment( props ) {
			if ( allowedMethods.length === 0 ) {
				return true;
			}
			const selected = selectedMethodIds( props && props.selectedShippingMethods );
			if ( selected.length === 0 ) {
				return true;
			}

			return selected.every( function ( method ) {
				const base = method.split( ':', 1 )[ 0 ];
				return allowedMethods.indexOf( method ) !== -1 || allowedMethods.indexOf( base ) !== -1;
			} );
		}

		wc.wcBlocksRegistry.registerPaymentMethod( {
			name: config.name,
			label: title,
			ariaLabel: title,
			content: createElement( Description, null ),
			edit: createElement( Description, null ),
			canMakePayment: canMakePayment,
			supports: {features: settings.supports || ['products']}
		} );
	};
} )( window );
