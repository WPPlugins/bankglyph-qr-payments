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
		const fieldName = 'shaim_provider_method_' + config.name;

		const Description = function ( props ) {
			const state = wp.element.useState( providerCodes.length > 0 ? providerCodes[ 0 ] : '' );
			const selectedMethod = state[ 0 ];
			const setSelectedMethod = state[ 1 ];
			wp.element.useEffect( function () {
				if ( providerCodes.length === 0 || ! props || ! props.eventRegistration || ! props.eventRegistration.onPaymentSetup ) {
					return undefined;
				}
				return props.eventRegistration.onPaymentSetup( function () {
					if ( providerCodes.indexOf( selectedMethod ) === -1 ) {
						return {
							type: props.emitResponse.responseTypes.ERROR,
							message: 'Vyberte platnou platebni metodu.'
						};
					}
					const paymentMethodData = {};
					paymentMethodData[ fieldName ] = selectedMethod;
					return {
						type: props.emitResponse.responseTypes.SUCCESS,
						meta: { paymentMethodData: paymentMethodData }
					};
				} );
			}, [selectedMethod, props] );

			const children = [createElement( 'div', { key: 'description' }, decodeEntities( settings.description || '' ) )];
			if ( providerCodes.length > 0 ) {
				children.push( createElement( 'select', {
					key: 'method',
					value: selectedMethod,
					onChange: function ( event ) { setSelectedMethod( event.target.value ); },
					'aria-label': 'Platebni metoda',
					required: true
				}, providerCodes.map( function ( code ) {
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
