<?php
/**
 * The `sticky_until` REST field, which the block editor panel reads and saves.
 *
 * Read (edit context):
 *   { "sticky": true, "until": 1797487199, "until_text": "Fri Dec 18, 11:00 pm",
 *     "mode": "keep", "hours": null, "time": null }
 * `mode` is "keep" when the clock is running, "hours" or "time" when a rule waits for the post to
 * be published, and "none" when the post stays sticky until someone unsticks it.
 *
 * Write: { "mode": "hours", "hours": 18 } | { "mode": "time", "time": "23:00" } | { "mode": "none" }
 * | { "mode": "keep" }. Types other than `post` have no sticky field of their own in the REST API,
 * so for them the write may also carry "sticky": true|false.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST field.
 */
final class Sticky_Until_Rest {

	/** Field name. */
	const FIELD = 'sticky_until';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );
	}

	/**
	 * Register the field on every enabled post type.
	 *
	 * @return void
	 */
	public static function register_field() {
		register_rest_field(
			Sticky_Until_Settings::post_types(),
			self::FIELD,
			array(
				'get_callback'    => array( __CLASS__, 'get' ),
				'update_callback' => array( __CLASS__, 'update' ),
				'schema'          => array(
					'description' => __( 'When a sticky post unsticks itself.', 'sticky-until' ),
					'type'        => 'object',
					'context'     => array( 'edit' ),
					'properties'  => array(
						'sticky'     => array( 'type' => 'boolean' ),
						'mode'       => array(
							'type' => 'string',
							'enum' => array( 'keep', 'none', 'hours', 'time' ),
						),
						'hours'      => array( 'type' => array( 'integer', 'string', 'null' ) ),
						'time'       => array( 'type' => array( 'string', 'null' ) ),
						'until'      => array(
							'type'     => array( 'integer', 'null' ),
							'readonly' => true,
						),
						'until_text' => array(
							'type'     => array( 'string', 'null' ),
							'readonly' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * The field's value for a post.
	 *
	 * @param array $data Prepared post data.
	 * @return array
	 */
	public static function get( $data ) {
		return self::value( (int) $data['id'] );
	}

	/**
	 * The field's value for a post id.
	 *
	 * @param int $post_id Post id.
	 * @return array
	 */
	public static function value( $post_id ) {
		$state = Sticky_Until::state( $post_id );
		$mode  = 'none';

		if ( $state['until'] ) {
			$mode = 'keep';
		} elseif ( $state['rule'] ) {
			$mode = $state['rule']['mode'];
		}

		return array(
			'sticky'     => $state['sticky'],
			'mode'       => $mode,
			'hours'      => $state['rule'] && 'hours' === $state['rule']['mode'] ? $state['rule']['hours'] : null,
			'time'       => $state['rule'] && 'time' === $state['rule']['mode'] ? $state['rule']['time'] : null,
			'until'      => $state['until'],
			'until_text' => $state['until'] ? Sticky_Until_Rule::when( $state['until'] ) : null,
		);
	}

	/**
	 * Save the field. Runs after WordPress has saved the post and its own sticky setting.
	 *
	 * @param mixed   $value New value.
	 * @param WP_Post $post  The saved post.
	 * @return true|WP_Error
	 */
	public static function update( $value, $post ) {
		// Autosaves and revisions carry the editor's edits too; they are not the post.
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || ! Sticky_Until_Settings::enabled( $post->post_type ) || ! is_array( $value ) ) {
			return true;
		}

		if ( ! Sticky_Until::can_manage( $post->ID ) ) {
			return new WP_Error( 'sticky_until_forbidden', __( 'Sorry, you are not allowed to change when this post unsticks.', 'sticky-until' ), array( 'status' => rest_authorization_required_code() ) );
		}

		$mode = isset( $value['mode'] ) ? (string) $value['mode'] : 'keep';
		$rule = null;

		if ( 'hours' === $mode || 'time' === $mode ) {
			$rule = Sticky_Until_Rule::sanitize( $value );
			if ( ! $rule ) {
				return new WP_Error(
					'sticky_until_invalid',
					'hours' === $mode ? __( 'Enter a whole number of hours from 1 to 720.', 'sticky-until' ) : __( 'Enter a time such as 23:00.', 'sticky-until' ),
					array( 'status' => 400 )
				);
			}
		}

		// The `post` type's sticky flag is WordPress's own REST field, already saved by now.
		$own_flag = 'post' !== $post->post_type && array_key_exists( 'sticky', $value );
		$sticky   = $own_flag ? (bool) $value['sticky'] : Sticky_Until::is_stuck( $post->ID );

		if ( 'keep' !== $mode ) {
			Sticky_Until::set_rule( $post->ID, $rule, $sticky );
		}

		if ( $own_flag ) {
			if ( $sticky ) {
				stick_post( $post->ID );
			} else {
				unstick_post( $post->ID );
			}
		}

		return true;
	}
}
