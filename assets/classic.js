/**
 * Sticky Until: the "Sticky" row in the classic editor's Publish box. Opens and closes like the
 * Status and Visibility rows; nothing is saved until the post is updated.
 *
 * For posts, the checkbox mirrors WordPress's own "Stick this post to the front page" (#sticky),
 * which is the one that is saved.
 */
( function ( $, wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var _n = wp.i18n._n;

	var $row = $( '.misc-pub-sticky-until' );
	var $fields = $( '#sticky-until-fields' );
	if ( ! $row.length || ! $fields.length ) {
		return;
	}

	var isPost = $fields.data( 'post-type' ) === 'post';
	var $mine = $fields.find( '.sticky-until-sticky' );
	var $core = $( '#sticky' );
	var $mode = $fields.find( '.sticky-until-mode' );
	var $hours = $fields.find( '.sticky-until-hours' );
	var $time = $fields.find( '.sticky-until-time' );
	var $display = $row.find( '.sticky-until-display' );
	var $edit = $row.find( '.edit-sticky-until' );
	var initial = {
		sticky: String( $fields.data( 'sticky' ) ) === '1',
		mode: String( $fields.data( 'mode' ) ),
		hours: String( $fields.data( 'hours' ) || '' ),
		time: String( $fields.data( 'time' ) || '' ),
		text: $display.text(),
	};

	function sticky() {
		return $mine.prop( 'checked' );
	}

	function showRows() {
		var mode = $mode.val();
		$fields.find( '.sticky-until-when' ).toggle( sticky() );
		$fields.find( '.sticky-until-hours-row' ).toggle( mode === 'hours' );
		$fields.find( '.sticky-until-time-row' ).toggle( mode === 'time' );
		$fields.find( '.sticky-until-preset' ).each( function () {
			$( this ).toggleClass( 'button-primary', String( $( this ).data( 'hours' ) ) === String( $hours.val() ) );
		} );
	}

	// Keep WordPress's own sticky checkbox and its "Public, Sticky" label in step with this one.
	function syncCore() {
		if ( ! isPost || ! $core.length ) {
			return;
		}
		$core.prop( 'checked', sticky() );
		if ( $( '#visibility-radio-public' ).prop( 'checked' ) ) {
			$( '#post-visibility-display' ).text( sticky() ? __( 'Public, Sticky' ) : __( 'Public' ) );
		}
	}

	function describe() {
		if ( ! sticky() ) {
			return __( 'No', 'sticky-until' );
		}
		var mode = $mode.val();
		if ( mode === 'keep' ) {
			return initial.text;
		}
		if ( mode === 'hours' ) {
			var h = parseInt( $hours.val(), 10 );
			/* translators: %d: number of hours. */
			return h > 0 ? sprintf( _n( '%d hour', '%d hours', h, 'sticky-until' ), h ) : __( 'No end', 'sticky-until' );
		}
		if ( mode === 'time' && $time.val() ) {
			/* translators: %s: a 24-hour time. */
			return sprintf( __( 'until %s', 'sticky-until' ), $time.val() );
		}
		return __( 'No end', 'sticky-until' );
	}

	function open( event ) {
		event.preventDefault();
		$fields.slideDown( 'fast', function () {
			$mode.trigger( 'focus' );
		} );
		$edit.hide().attr( 'aria-expanded', 'true' );
		showRows();
	}

	function close() {
		$fields.slideUp( 'fast' );
		$edit.show().attr( 'aria-expanded', 'false' ).trigger( 'focus' );
	}

	$edit.on( 'click', open );

	$fields.on( 'click', '.save-sticky-until', function ( event ) {
		event.preventDefault();
		var changed = sticky() !== initial.sticky || $mode.val() !== initial.mode || $hours.val() !== initial.hours || $time.val() !== initial.time;
		$display.text( changed ? sprintf( /* translators: %s: the new setting. */ __( '%s (on update)', 'sticky-until' ), describe() ) : initial.text );
		$row.toggleClass( 'is-on', sticky() );
		close();
	} );

	$fields.on( 'click', '.cancel-sticky-until', function ( event ) {
		event.preventDefault();
		$mine.prop( 'checked', initial.sticky );
		$mode.val( initial.mode );
		$hours.val( initial.hours );
		$time.val( initial.time );
		$display.text( initial.text );
		$row.toggleClass( 'is-on', initial.sticky );
		syncCore();
		close();
	} );

	$fields.on( 'click', '.sticky-until-preset', function () {
		$hours.val( $( this ).data( 'hours' ) );
		showRows();
	} );

	$mine.on( 'change', function () {
		syncCore();
		showRows();
	} );
	$mode.on( 'change', function () {
		showRows();
		if ( this.value === 'hours' ) {
			$hours.trigger( 'focus' );
		} else if ( this.value === 'time' ) {
			$time.trigger( 'focus' );
		}
	} );
	$hours.on( 'input', showRows );

	// WordPress's checkbox changed under Visibility: follow it.
	$core.on( 'change', function () {
		$mine.prop( 'checked', $core.prop( 'checked' ) );
		showRows();
	} );

	showRows();
} )( window.jQuery, window.wp );
