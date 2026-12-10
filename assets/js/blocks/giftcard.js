/**
 * Registers the gift card / store credit payment method with the
 * WooCommerce Checkout block.
 *
 * The block checkout builds its list of payment methods from this registry, so
 * without this script the gateway never renders there even when it is available
 * server-side.
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;

	if ( ! registry || ! settings ) {
		return;
	}

	var data = settings.getPaymentMethodData( 'gcc_giftcard', {} ) || {};
	var i18n = window.wp && window.wp.i18n;
	var element = window.wp && window.wp.element;
	var entities = window.wp && window.wp.htmlEntities;

	var title =
		( entities && entities.decodeEntities( data.title || '' ) ) ||
		( i18n ? i18n.__( 'Gift Card / Store Credit', 'giftcard-credit' ) : 'Gift Card / Store Credit' );

	function formatMoney( amount ) {
		var currency = window.wc && window.wc.currency && window.wc.currency.formatCurrency;

		return currency ? currency( amount ) : amount;
	}

	function Description() {
		if ( ! data.description ) {
			return null;
		}

		return element.createElement(
			'p',
			{ className: 'gcc-block-description' },
			entities ? entities.decodeEntities( data.description ) : data.description
		);
	}

	function Balance() {
		var available = parseFloat( data.available || 0 );

		if ( ! available ) {
			return null;
		}

		return element.createElement(
			'p',
			{ className: 'gcc-block-balance' },
			( i18n ? i18n.__( 'Available balance: ', 'giftcard-credit' ) : 'Available balance: ' ) +
				formatMoney( available )
		);
	}

	// `PaymentMethodLabel` comes from the render props the Blocks registry passes
	// to every payment method component, not from the registry itself.
	function Label( props ) {
		var LabelComponent = ( props && props.components && props.components.PaymentMethodLabel ) || registry.PaymentMethodLabel;

		return element.createElement( LabelComponent, { text: title } );
	}

	function Details() {
		return element.createElement(
			element.Fragment,
			null,
			element.createElement( Description ),
			element.createElement( Balance )
		);
	}

	registry.registerPaymentMethod( {
		name: 'gcc_giftcard',
		label: element.createElement( Label ),
		content: element.createElement( Details ),
		edit: element.createElement( Description ),
		canMakePayment: function () {
			// The server-side `is_available()` already hides the method when the
			// shopper has nothing to spend, so there is nothing to re-check here.
			return true;
		},
		ariaLabel: title,
		supports: {
			features: data.supports || [ 'products' ]
		}
	} );
} )();