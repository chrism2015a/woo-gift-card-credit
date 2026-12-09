/**
 * Admin screen behaviour.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		$( document ).on( 'click', '.gcc-toggle-adjust', function () {
			var id  = $( this ).data( 'card' );
			var $el = $( '#gcc-adjust-' + id );

			$el.prop( 'hidden', function ( i, val ) {
				return ! val;
			} );
		} );

		$( document ).on( 'click', '.gcc-copy', function () {
			var text = $( this ).data( 'code' );

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text );
			}

			var $btn = $( this );
			var original = $btn.text();

			$btn.text( gccAdmin.copied );

			window.setTimeout( function () {
				$btn.text( original );
			}, 1200 );
		} );
	} );
}( jQuery ) );