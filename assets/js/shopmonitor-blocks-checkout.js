/**
 * WooCommerce Blocks checkout integration for the ShopMonitor test payment gateway.
 *
 * @package ShopMonitor
 */
( function () {
	'use strict';

	var __ = window.wp.i18n.__;
	var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
	var decodeEntities = window.wp.htmlEntities.decodeEntities;
	var getSetting = window.wc.wcSettings.getSetting;
	var createElement = window.wp.element.createElement;

	var settings = getSetting( 'shopmonitor_test_data', {} );
	var defaultLabel = __( 'ShopMonitor Testing', 'shopmonitorio' );

	/**
	 * Escape HTML entities in gateway title/description from wcSettings.
	 *
	 * @param {string} value Raw string.
	 * @return {string} Escaped string.
	 */
	function escapeHtml( value ) {
		return value.replace( /[&<>"'`=\/]/g, function ( char ) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;',
				'/': '&#x2F;',
				'`': '&#x60;',
				'=': '&#x3D;',
			}[ char ];
		} );
	}

	var label = escapeHtml( settings.title ) || defaultLabel;
	var description = escapeHtml( settings.description || '' );
	var decodedLabel = decodeEntities( label );

	function Content() {
		return decodeEntities( description );
	}

	function Label( props ) {
		var PaymentMethodLabel = props.components.PaymentMethodLabel;
		return createElement( PaymentMethodLabel, { text: decodedLabel } );
	}

	registerPaymentMethod( {
		name: 'shopmonitor_test',
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		paymentMethodId: 'shopmonitor_test',
		canMakePayment: function () {
			return true;
		},
		ariaLabel: decodedLabel,
		supports: { features: settings.supports },
	} );
} )();
