/**
 * Front-end gift card redemption.
 */
( function ( $ ) {
	'use strict';

	function message( $el, text, kind ) {
		$el.removeClass( 'is-error is-success' ).addClass( 'is-' + kind ).text( text );
	}

	function submitCode( $form ) {
		var $input  = $form.find( 'input[name="code"]' );
		var $msg    = $form.siblings( '.gcc-form-message' );
		var code    = $.trim( $input.val() );

		if ( ! code ) {
			message( $msg, gccFront.i18n.error, 'error' );
			return;
		}

		message( $msg, gccFront.i18n.applying, 'success' );

		$.post( gccFront.ajaxUrl, {
			action: 'gcc_redeem',
			nonce: gccFront.nonce,
			code: code
		} )
			.done( function ( res ) {
				if ( res && res.success ) {
					message( $msg, res.data.message, 'success' );
					$input.val( '' );
					$( document.body ).trigger( 'wc_updated_cart_fragment' );
					$( document.body ).trigger( 'update_checkout' );

					var redirect = $form.data( 'redirect' );
					if ( redirect ) {
						window.setTimeout( function () {
							window.location.href = redirect;
						}, 800 );
					}
				} else {
					message( $msg, ( res && res.data && res.data.message ) || gccFront.i18n.error, 'error' );
				}
			} )
			.fail( function () {
				message( $msg, gccFront.i18n.error, 'error' );
			} );
	}

	$( function () {
		$( document ).on( 'submit', '.gcc-code-form', function ( e ) {
			e.preventDefault();
			submitCode( $( this ) );
		} );

		// Toggle the gift recipient fields on the product page.
		$( document ).on( 'change', '#gcc-is-gift', function () {
			$( '#gcc-gift-fields' ).prop( 'hidden', ! this.checked );
		} );

		// Carry gift options into the cart item.
		$( document ).on( 'click', '.single_add_to_cart_button', function () {
			var $form = $( this ).closest( 'form.cart' );

			if ( ! $form.length ) {
				return;
			}

			$( '#gcc-gift-fields' )
				.find( 'input, textarea' )
				.each( function () {
					var $field = $( this );
					var name  = $field.attr( 'name' );

					if ( ! name ) {
						return;
					}

					if ( ! $form.find( 'input[name="' + name + '"]' ).length ) {
						$( '<input>' )
							.attr( { type: 'hidden', name: name, value: $field.val() } )
							.appendTo( $form );
					}
				} );
		} );
	} );
}( jQuery ) );