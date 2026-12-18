<?php
/**
 * Loads the "Sticky" panel into the block editor for enabled post types.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block editor panel.
 */
final class Sticky_Until_Editor {

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Load the panel when editing an enabled post type the user may manage.
	 *
	 * @return void
	 */
	public static function enqueue() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();

		if ( ! $screen || 'post' !== $screen->base || ! $post || ! Sticky_Until_Settings::enabled( $post->post_type ) || ! Sticky_Until::can_manage( $post->ID ) ) {
			return;
		}

		wp_enqueue_script(
			'sticky-until-editor',
			STICKY_UNTIL_URL . 'assets/editor.js',
			array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-date' ),
			STICKY_UNTIL_VERSION,
			true
		);
		wp_set_script_translations( 'sticky-until-editor', 'sticky-until' );
		wp_add_inline_script(
			'sticky-until-editor',
			'window.stickyUntil = ' . wp_json_encode(
				array(
					'hours'    => Sticky_Until_Settings::get()['hours'],
					'maxHours' => Sticky_Until_Rule::MAX_HOURS,
					// WordPress's own sticky toggle exists only for posts; other types get one here.
					'coreFlag' => 'post' === $post->post_type,
				)
			) . ';',
			'before'
		);
	}
}
