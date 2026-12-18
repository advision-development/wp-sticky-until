/**
 * Sticky Until: fills the Quick Edit fields from the values each row carries, and shows them only
 * while the post is set to sticky.
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.inlineEditPost === 'undefined' ) {
		return;
	}

	var original = window.inlineEditPost.edit;

	// The sticky checkbox: WordPress's "Make this post sticky" for posts, the plugin's own for other types.
	function stickyBox( $box ) {
		var $own = $box.find( '.sticky-until-sticky' );
		return $own.length ? $own : $box.closest( '.inline-edit-row' ).find( 'input[name="sticky"]' );
	}

	function showFields( $box ) {
		$box.find( '.sticky-until-fields' ).toggle( stickyBox( $box ).is( ':checked' ) );
	}

	function showRows( $box ) {
		var mode = $box.find( '.sticky-until-mode' ).val();
		$box.find( '.sticky-until-hours-row' ).toggle( mode === 'hours' );
		$box.find( '.sticky-until-time-row' ).toggle( mode === 'time' );
	}

	window.inlineEditPost.edit = function ( id ) {
		original.apply( this, arguments );

		var postId = typeof id === 'object' ? parseInt( this.getId( id ), 10 ) : parseInt( id, 10 );
		if ( ! postId ) {
			return;
		}

		var $data = $( '#post-' + postId ).find( '.sticky-until-data' );
		var $box = $( '#edit-' + postId ).find( '.sticky-until-quick-edit' );
		if ( ! $data.length || ! $box.length ) {
			return;
		}

		if ( $data.data( 'can' ) !== 1 ) {
			$box.remove();
			return;
		}

		var mode = String( $data.data( 'mode' ) || 'none' );
		var until = String( $data.data( 'until' ) || '' );
		var $keep = $box.find( '.sticky-until-keep' );

		if ( mode === 'keep' && until ) {
			$keep.text( $keep.text().split( ':' )[ 0 ] + ': ' + until ).prop( 'disabled', false ).show();
		} else {
			$keep.prop( 'disabled', true ).hide();
		}

		$box.find( '.sticky-until-sticky' ).prop( 'checked', String( $data.data( 'sticky' ) ) === '1' );
		$box.find( '.sticky-until-mode' ).val( mode );
		$box.find( '.sticky-until-hours' ).val( $data.data( 'hours' ) || '' );
		$box.find( '.sticky-until-time' ).val( $data.data( 'time' ) || '' );
		showRows( $box );
		showFields( $box );
	};

	$( document ).on( 'change', '.inline-edit-row input[name="sticky"], .sticky-until-sticky', function () {
		var $box = $( this ).closest( '.inline-edit-row' ).find( '.sticky-until-quick-edit' );
		if ( $box.length ) {
			showFields( $box );
		}
	} );

	$( document ).on( 'change', '.sticky-until-mode', function () {
		var $box = $( this ).closest( '.sticky-until-quick-edit' );
		showRows( $box );
		if ( this.value === 'hours' ) {
			$box.find( '.sticky-until-hours' ).trigger( 'focus' );
		} else if ( this.value === 'time' ) {
			$box.find( '.sticky-until-time' ).trigger( 'focus' );
		}
	} );
} )( window.jQuery );
