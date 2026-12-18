/**
 * Sticky Until: the "Sticky" panel in the block editor's post sidebar.
 *
 * Reads and writes the post's `sticky_until` REST field (see includes/class-rest.php). For posts,
 * the sticky toggle is WordPress's own `sticky` attribute, the same one as in the Status panel.
 */
( function ( wp, config ) {
	'use strict';

	var el = wp.element.createElement;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var components = wp.components;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var _n = wp.i18n._n;
	var PluginDocumentSettingPanel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	/**
	 * Unix seconds of the next HH:MM in the site's time zone, from now.
	 *
	 * @param {string} time "HH:MM".
	 * @return {number|null} Unix seconds.
	 */
	function nextTime( time ) {
		if ( ! /^([01]\d|2[0-3]):[0-5]\d$/.test( time || '' ) ) {
			return null;
		}
		var now = Date.now();
		var today = wp.date.date( 'Y-m-d', now );
		var at = wp.date.getDate( today + 'T' + time + ':00' ).getTime();
		if ( at <= now ) {
			// Noon plus 24 hours is always tomorrow, whatever daylight saving does that night.
			var noon = wp.date.getDate( today + 'T12:00:00' ).getTime();
			var tomorrow = wp.date.date( 'Y-m-d', noon + 24 * 3600 * 1000 );
			at = wp.date.getDate( tomorrow + 'T' + time + ':00' ).getTime();
		}
		return Math.floor( at / 1000 );
	}

	/**
	 * "today, 11:00 pm" or "Fri Dec 18, 11:00 pm", in the site's time zone and time format.
	 *
	 * @param {number} seconds Unix seconds.
	 * @return {string} Text.
	 */
	function when( seconds ) {
		var ms = seconds * 1000;
		var time = wp.date.dateI18n( wp.date.getSettings().formats.time, ms );
		if ( wp.date.date( 'Y-m-d', ms ) === wp.date.date( 'Y-m-d', Date.now() ) ) {
			/* translators: %s: a time of day. */
			return sprintf( __( 'today, %s', 'sticky-until' ), time );
		}
		/* translators: 1: a date, 2: a time of day. */
		return sprintf( __( '%1$s, %2$s', 'sticky-until' ), wp.date.dateI18n( 'D M j', ms ), time );
	}

	/**
	 * "in 5 h 20 min".
	 *
	 * @param {number} seconds Unix seconds.
	 * @return {string} Text.
	 */
	function fromNow( seconds ) {
		var minutes = Math.max( 0, Math.round( ( seconds * 1000 - Date.now() ) / 60000 ) );
		var h = Math.floor( minutes / 60 );
		var m = minutes % 60;
		if ( h && m ) {
			/* translators: 1: hours, 2: minutes. */
			return sprintf( __( 'in %1$d h %2$d min', 'sticky-until' ), h, m );
		}
		if ( h ) {
			/* translators: %d: hours. */
			return sprintf( __( 'in %d h', 'sticky-until' ), h );
		}
		/* translators: %d: minutes. */
		return sprintf( __( 'in %d min', 'sticky-until' ), m );
	}

	function StickyPanel() {
		var data = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return {
				field: editor.getEditedPostAttribute( 'sticky_until' ),
				saved: editor.getCurrentPostAttribute( 'sticky_until' ),
				coreSticky: editor.getEditedPostAttribute( 'sticky' ),
				status: editor.getEditedPostAttribute( 'status' ),
				savedStatus: editor.getCurrentPostAttribute( 'status' ),
			};
		}, [] );
		var editPost = useDispatch( 'core/editor' ).editPost;

		if ( ! data.field ) {
			return null;
		}

		var field = data.field;
		var saved = data.saved || {};
		var sticky = config.coreFlag ? !! data.coreSticky : !! field.sticky;
		var mode = field.mode || 'none';
		var running = saved.mode === 'keep' && saved.until;

		function change( next ) {
			editPost( { sticky_until: Object.assign( {}, field, next ) } );
		}

		function setSticky( value ) {
			if ( config.coreFlag ) {
				editPost( { sticky: value } );
			} else {
				change( { sticky: value } );
			}
		}

		var modeOptions = [];
		if ( running ) {
			modeOptions.push( {
				/* translators: %s: when the post unsticks. */
				label: sprintf( __( 'Keep: %s', 'sticky-until' ), saved.until_text ),
				value: 'keep',
			} );
		}
		modeOptions.push(
			{ label: __( 'Never, until someone unsticks it', 'sticky-until' ), value: 'none' },
			{ label: __( 'After a number of hours', 'sticky-until' ), value: 'hours' },
			{ label: __( 'At a time of day', 'sticky-until' ), value: 'time' }
		);

		// Whether the clock starts on save, or later when the post is published.
		var startsOnSave = data.status === 'publish' || ( data.savedStatus === 'publish' && data.status !== 'draft' && data.status !== 'future' );
		var help = '';

		if ( mode === 'keep' && running ) {
			/* translators: 1: when, 2: how long from now. */
			help = sprintf( __( 'Unsticks %1$s (%2$s).', 'sticky-until' ), saved.until_text, fromNow( saved.until ) );
		} else if ( mode === 'none' ) {
			help = __( 'Stays sticky until someone unsticks it.', 'sticky-until' );
		} else if ( mode === 'hours' ) {
			var hours = parseInt( field.hours, 10 );
			if ( hours >= 1 && hours <= config.maxHours ) {
				help = startsOnSave
					? sprintf( /* translators: 1: number of hours, 2: when. */ _n( 'Unsticks %1$d hour after you save: about %2$s.', 'Unsticks %1$d hours after you save: about %2$s.', hours, 'sticky-until' ), hours, when( Math.floor( Date.now() / 1000 ) + hours * 3600 ) )
					: sprintf( /* translators: %d: number of hours. */ _n( 'Unsticks %d hour after it is published.', 'Unsticks %d hours after it is published.', hours, 'sticky-until' ), hours );
			} else {
				/* translators: %d: the largest number of hours allowed. */
				help = sprintf( __( 'Enter a whole number of hours from 1 to %d.', 'sticky-until' ), config.maxHours );
			}
		} else if ( mode === 'time' ) {
			var at = nextTime( field.time );
			if ( at ) {
				help = startsOnSave
					? sprintf( /* translators: %s: when. */ __( 'Unsticks %s.', 'sticky-until' ), when( at ) )
					: __( 'Unsticks at the next one of this time after it is published (site time).', 'sticky-until' );
			} else {
				help = __( 'Enter a time.', 'sticky-until' );
			}
		}

		var children = [
			el( components.ToggleControl, {
				key: 'sticky',
				label: __( 'Sticky', 'sticky-until' ),
				checked: sticky,
				onChange: setSticky,
				__nextHasNoMarginBottom: true,
			} ),
		];

		if ( sticky ) {
			children.push(
				el( components.SelectControl, {
					key: 'mode',
					label: __( 'Unstick automatically', 'sticky-until' ),
					value: mode,
					options: modeOptions,
					onChange: function ( value ) {
						change( { mode: value } );
					},
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} )
			);

			if ( mode === 'hours' ) {
				children.push(
					el( components.TextControl, {
						key: 'hours',
						label: __( 'Hours', 'sticky-until' ),
						type: 'number',
						min: 1,
						max: config.maxHours,
						step: 1,
						value: field.hours === null || field.hours === undefined ? '' : String( field.hours ),
						onChange: function ( value ) {
							change( { hours: value } );
						},
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} )
				);

				if ( config.hours && config.hours.length ) {
					children.push(
						el(
							'div',
							{ key: 'presets', className: 'sticky-until-presets', style: { display: 'flex', flexWrap: 'wrap', gap: '4px' } },
							config.hours.map( function ( preset ) {
								return el(
									components.Button,
									{
										key: preset,
										variant: String( preset ) === String( field.hours ) ? 'primary' : 'secondary',
										size: 'small',
										onClick: function () {
											change( { hours: preset } );
										},
									},
									/* translators: %d: number of hours. */
									sprintf( __( '%d h', 'sticky-until' ), preset )
								);
							} )
						)
					);
				}
			}

			if ( mode === 'time' ) {
				children.push(
					el( components.TextControl, {
						key: 'time',
						label: __( 'Time (site time)', 'sticky-until' ),
						type: 'time',
						value: field.time || '',
						onChange: function ( value ) {
							change( { time: value } );
						},
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} )
				);
			}

			children.push( el( 'p', { key: 'help', className: 'components-base-control__help', style: { marginTop: 0 } }, help ) );
		}

		return el(
			PluginDocumentSettingPanel,
			{ name: 'sticky-until', title: __( 'Sticky', 'sticky-until' ), className: 'sticky-until-panel' },
			el( components.__experimentalVStack || 'div', { spacing: 3 }, children )
		);
	}

	wp.plugins.registerPlugin( 'sticky-until', { render: StickyPanel, icon: 'admin-post' } );
} )( window.wp, window.stickyUntil || {} );
