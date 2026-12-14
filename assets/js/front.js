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

		// Move a gift card's balance into store credit from the account panel.
		$( document ).on( 'click', '.gcc-move-to-credit', function () {
			var $btn = $( this );
			var $msg = $btn.closest( '.gcc-account-panel' ).find( '.gcc-form-message' );
			var code = $btn.data( 'code' );

			if ( ! code ) {
				return;
			}

			$btn.prop( 'disabled', true );
			message( $msg, gccFront.i18n.applying, 'success' );

			$.post( gccFront.ajaxUrl, {
				action: 'gcc_move_to_credit',
				nonce: gccFront.nonce,
				code: code
			} )
				.done( function ( res ) {
					if ( res && res.success ) {
						message( $msg, res.data.message, 'success' );
						// Reload so the card list and credit balance refresh.
						window.setTimeout( function () {
							window.location.reload();
						}, 800 );
					} else {
						message( $msg, ( res && res.data && res.data.message ) || gccFront.i18n.error, 'error' );
						$btn.prop( 'disabled', false );
					}
				} )
				.fail( function () {
					message( $msg, gccFront.i18n.error, 'error' );
					$btn.prop( 'disabled', false );
				} );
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