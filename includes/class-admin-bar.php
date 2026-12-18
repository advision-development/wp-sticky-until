<?php
/**
 * A "Sticky" menu in the admin bar, on a post's own page and its edit screen.
 *
 * The menu's links go to admin-post.php, which changes the post and comes back.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin bar menu.
 */
final class Sticky_Until_Admin_Bar {

	/** admin-post action. */
	const ACTION = 'sticky_until';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'menu' ), 85 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'wp_head', array( __CLASS__, 'style' ) );
		add_action( 'admin_head', array( __CLASS__, 'style' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * The post the current screen is about, if any.
	 *
	 * @return WP_Post|null
	 */
	public static function current_post() {
		if ( is_admin() ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which post is open.
			$id = $screen && 'post' === $screen->base && isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
			return $id ? get_post( $id ) : null;
		}

		if ( is_singular() ) {
			$post = get_queried_object();
			return $post instanceof WP_Post ? $post : null;
		}

		return null;
	}

	/**
	 * Add the menu.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public static function menu( $bar ) {
		$post = self::current_post();
		if ( ! $post || ! Sticky_Until::can_manage( $post->ID ) ) {
			return;
		}

		$state = Sticky_Until::state( $post->ID );
		$title = __( 'Not sticky', 'sticky-until' );

		if ( $state['sticky'] && $state['until'] ) {
			/* translators: %s: when the post unsticks. */
			$title = sprintf( __( 'Sticky until %s', 'sticky-until' ), Sticky_Until_Rule::when( $state['until'] ) );
		} elseif ( $state['sticky'] && $state['rule'] ) {
			/* translators: %s: a rule in words, e.g. "18 hours". */
			$title = sprintf( __( 'Sticky %s once published', 'sticky-until' ), Sticky_Until_Rule::describe( $state['rule'] ) );
		} elseif ( $state['sticky'] ) {
			$title = __( 'Sticky, no end', 'sticky-until' );
		}

		$bar->add_node(
			array(
				'id'    => 'sticky-until',
				'title' => '<span class="ab-icon dashicons dashicons-admin-post" aria-hidden="true"></span><span class="ab-label">' . esc_html( $title ) . '</span>',
				'href'  => false,
				'meta'  => array( 'class' => $state['sticky'] ? 'sticky-until-on' : 'sticky-until-off' ),
			)
		);

		$settings = Sticky_Until_Settings::get();
		$items    = array();

		foreach ( $settings['hours'] as $hours ) {
			/* translators: %d: number of hours. */
			$items[ 'hours-' . $hours ] = array( sprintf( _n( 'Sticky for %d hour', 'Sticky for %d hours', $hours, 'sticky-until' ), $hours ), 'hours:' . $hours );
		}
		foreach ( $settings['times'] as $time ) {
			/* translators: %s: a time of day. */
			$items[ 'time-' . str_replace( ':', '', $time ) ] = array( sprintf( __( 'Sticky until %s', 'sticky-until' ), Sticky_Until_Rule::time_label( $time ) ), 'time:' . $time );
		}
		$items['forever'] = array( __( 'Sticky with no end', 'sticky-until' ), 'forever' );
		if ( $state['sticky'] ) {
			$items['off'] = array( __( 'Unstick now', 'sticky-until' ), 'off' );
		}

		foreach ( $items as $id => $item ) {
			$bar->add_node(
				array(
					'parent' => 'sticky-until',
					'id'     => 'sticky-until-' . $id,
					'title'  => esc_html( $item[0] ),
					'href'   => self::link( $post->ID, $item[1] ),
				)
			);
		}
	}

	/**
	 * A link that applies a choice to a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $choice  "hours:18", "time:23:59", "forever" or "off".
	 * @return string
	 */
	public static function link( $post_id, $choice ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'post'   => (int) $post_id,
					'set'    => rawurlencode( $choice ),
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . (int) $post_id
		);
	}

	/**
	 * Apply a choice from the menu, then go back.
	 *
	 * @return void
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked by check_admin_referer().
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		check_admin_referer( self::ACTION . '_' . $post_id );

		if ( ! $post_id || ! Sticky_Until::can_manage( $post_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change when this post unsticks.', 'sticky-until' ), 403 );
		}

		$choice = isset( $_GET['set'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['set'] ) ) ) : '';
		// phpcs:enable
		$result = self::apply( $post_id, $choice );

		$back = wp_get_referer();
		$back = $back ? remove_query_arg( 'sticky_until_done', $back ) : get_edit_post_link( $post_id, 'url' );

		// On an admin screen, a notice says what happened. On the site, the menu's own title does,
		// and the page's address stays clean.
		if ( 0 === strpos( $back, admin_url() ) ) {
			$back = add_query_arg( 'sticky_until_done', $result ? '1' : '0', $back );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Apply a choice to a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $choice  "hours:18", "time:23:59", "forever" or "off".
	 * @return bool Whether the choice was understood.
	 */
	public static function apply( $post_id, $choice ) {
		if ( 'off' === $choice ) {
			unstick_post( $post_id );
			Sticky_Until::clear( $post_id );
			return true;
		}

		if ( 'forever' === $choice ) {
			Sticky_Until::set_rule( $post_id, null );
			stick_post( $post_id );
			return true;
		}

		$parts = explode( ':', $choice, 2 );
		$rule  = 2 === count( $parts ) ? Sticky_Until_Rule::sanitize(
			array(
				'mode'      => $parts[0],
				$parts[0]   => $parts[1],
			)
		) : null;

		if ( ! $rule ) {
			return false;
		}

		Sticky_Until::set_rule( $post_id, $rule, true );
		stick_post( $post_id );
		return true;
	}

	/**
	 * After a menu choice on an admin screen, say what happened.
	 *
	 * @return void
	 */
	public static function notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! isset( $_GET['sticky_until_done'] ) ) {
			return;
		}
		$post = self::current_post();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$ok = '1' === $_GET['sticky_until_done'];
		$text = $ok ? __( 'Sticky setting saved.', 'sticky-until' ) : __( 'That sticky choice was not understood, so nothing changed.', 'sticky-until' );
		if ( $ok && $post ) {
			$state = Sticky_Until::state( $post->ID );
			$text  = Sticky_Until_List_Table::summary( $state );
			$text  = $text ? sprintf( /* translators: %s: e.g. "Until today, 11:00 pm". */ __( 'Sticky: %s.', 'sticky-until' ), $text ) : __( 'No longer sticky.', 'sticky-until' );
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', $ok ? 'success' : 'error', esc_html( $text ) );
	}

	/**
	 * Tint the menu when the post is sticky.
	 *
	 * @return void
	 */
	public static function style() {
		if ( ! is_admin_bar_showing() ) {
			return;
		}
		echo '<style id="sticky-until-admin-bar">#wpadminbar .sticky-until-on > .ab-item{background:#2c3338}#wpadminbar .sticky-until-on .ab-icon:before{color:#f0b849}#wpadminbar #wp-admin-bar-sticky-until .ab-icon{top:2px}</style>';
	}
}
