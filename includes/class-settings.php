<?php
/**
 * Settings → Sticky Until: which post types it works on, and the choices the admin bar offers.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings page and access to the stored settings.
 */
final class Sticky_Until_Settings {

	/** Option name. */
	const OPTION = 'sticky_until_settings';

	/** Settings page slug. */
	const PAGE = 'sticky-until';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( STICKY_UNTIL_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Stored settings with defaults filled in.
	 *
	 * @return array{post_types: string[], hours: int[], times: string[]}
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'post_types' => isset( $stored['post_types'] ) && is_array( $stored['post_types'] ) ? array_values( array_map( 'strval', $stored['post_types'] ) ) : array( 'post' ),
			'hours'      => isset( $stored['hours'] ) && is_array( $stored['hours'] ) ? array_values( array_map( 'intval', $stored['hours'] ) ) : array( 6, 12, 18, 24 ),
			'times'      => isset( $stored['times'] ) && is_array( $stored['times'] ) ? array_values( array_map( 'strval', $stored['times'] ) ) : array( '23:59' ),
		);
	}

	/**
	 * Post types the plugin works on: the setting, then the `sticky_until_post_types` filter,
	 * limited to types that exist.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = (array) apply_filters( 'sticky_until_post_types', self::get()['post_types'] );
		return array_values( array_filter( array_map( 'strval', $types ), 'post_type_exists' ) );
	}

	/**
	 * Whether the plugin works on this post type.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public static function enabled( $type ) {
		return in_array( (string) $type, self::post_types(), true );
	}

	/**
	 * Register the option.
	 *
	 * @return void
	 */
	public static function register_setting() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Clean the posted settings.
	 *
	 * @param mixed $input Posted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();

		$types = isset( $input['post_types'] ) && is_array( $input['post_types'] ) ? array_map( 'sanitize_key', $input['post_types'] ) : array();
		$types = array_values( array_intersect( $types, array_keys( self::candidate_types() ) ) );

		$hours = array();
		foreach ( self::items( isset( $input['hours'] ) ? $input['hours'] : '' ) as $value ) {
			$rule = Sticky_Until_Rule::sanitize(
				array(
					'mode'  => 'hours',
					'hours' => $value,
				)
			);
			if ( $rule ) {
				$hours[] = $rule['hours'];
			} else {
				add_settings_error( self::OPTION, 'hours', sprintf( /* translators: %s: what was typed. */ __( '"%s" is not a number of hours from 1 to 720, so it was left out.', 'sticky-until' ), $value ) );
			}
		}

		$times = array();
		foreach ( self::items( isset( $input['times'] ) ? $input['times'] : '' ) as $value ) {
			$rule = Sticky_Until_Rule::sanitize(
				array(
					'mode' => 'time',
					'time' => $value,
				)
			);
			if ( $rule ) {
				$times[] = $rule['time'];
			} else {
				add_settings_error( self::OPTION, 'times', sprintf( /* translators: %s: what was typed. */ __( '"%s" is not a 24-hour time such as 23:00, so it was left out.', 'sticky-until' ), $value ) );
			}
		}

		$hours = array_values( array_unique( $hours ) );
		$times = array_values( array_unique( $times ) );
		sort( $hours );
		sort( $times );

		return array(
			'post_types' => $types,
			'hours'      => $hours,
			'times'      => $times,
		);
	}

	/**
	 * The entries of a list setting: typed text ("6, 12 18") from the form, or a list.
	 *
	 * A list arrives on a site's first save: update_option() sanitizes, finds no stored option,
	 * and hands the already clean value to add_option(), which sanitizes it again.
	 *
	 * @param mixed $value Text or list.
	 * @return string[]
	 */
	private static function items( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'strval', array_filter( $value, 'is_scalar' ) );
		}

		return preg_split( '/[\s,]+/', is_scalar( $value ) ? (string) $value : '', -1, PREG_SPLIT_NO_EMPTY );
	}

	/**
	 * Post types an admin can pick: public ones with an admin screen, except attachments.
	 *
	 * @return WP_Post_Type[] By name.
	 */
	public static function candidate_types() {
		$types = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'objects'
		);
		unset( $types['attachment'] );
		return $types;
	}

	/**
	 * Add the page under Settings.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page( __( 'Sticky Until', 'sticky-until' ), __( 'Sticky Until', 'sticky-until' ), 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * A Settings link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'sticky-until' ) . '</a>' );
		return $links;
	}

	/**
	 * The settings page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = self::get();
		$filtered = has_filter( 'sticky_until_post_types' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Sticky Until', 'sticky-until' ); ?></h1>
			<p><?php esc_html_e( 'Editors can make a post sticky for a number of hours, or until a time of day, and it unsticks itself. The clock starts when the post is published, or when it is made sticky if it is already published.', 'sticky-until' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Post types', 'sticky-until' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( self::candidate_types() as $name => $type ) : ?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $settings['post_types'], true ) ); ?> />
										<?php echo esc_html( $type->labels->name ); ?> <code><?php echo esc_html( $name ); ?></code>
									</label><br />
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Posts use WordPress’s own sticky setting. For other types, whether sticky items are shown first is up to the theme.', 'sticky-until' ); ?></p>
							<?php if ( $filtered ) : ?>
								<p class="description"><?php esc_html_e( 'Code on this site also changes this list with the sticky_until_post_types filter.', 'sticky-until' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sticky-until-hours"><?php esc_html_e( 'Hour choices', 'sticky-until' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="sticky-until-hours" name="<?php echo esc_attr( self::OPTION ); ?>[hours]" value="<?php echo esc_attr( implode( ', ', $settings['hours'] ) ); ?>" />
							<p class="description"><?php esc_html_e( 'Shortcuts in the editor and the admin bar, e.g. 6, 12, 18, 24. Editors can still type any number.', 'sticky-until' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sticky-until-times"><?php esc_html_e( 'Time choices', 'sticky-until' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="sticky-until-times" name="<?php echo esc_attr( self::OPTION ); ?>[times]" value="<?php echo esc_attr( implode( ', ', $settings['times'] ) ); ?>" />
							<p class="description">
								<?php
								printf(
									/* translators: %s: the site's time zone. */
									esc_html__( '24-hour times for the admin bar, e.g. 23:00, 23:59. Times are in the site’s time zone (%s).', 'sticky-until' ),
									esc_html( wp_timezone_string() )
								);
								?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
