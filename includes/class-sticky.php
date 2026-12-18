<?php
/**
 * The core: stores each post's rule, starts the clock, and unsticks the post when it runs out.
 *
 * Two post meta keys:
 * - `_sticky_until_rule` — a rule waiting for its clock to start (the post is sticky but not
 *   published yet, or the rule was just set and is about to start).
 * - `_sticky_until`      — the Unix time the post unsticks at, once the clock has started.
 *
 * Unsticking happens three ways, so it does not depend on any one of them:
 * 1. A single WP-Cron event at the end time.
 * 2. An hourly sweep for anything overdue (a missed event, a restored database).
 * 3. Every read of the sticky list leaves out posts whose time has passed, so a page built after
 *    the end time is right even if cron has not run yet.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rules, timing, expiry and cache clearing.
 */
final class Sticky_Until {

	/** End time, Unix seconds. */
	const META_UNTIL = '_sticky_until';

	/** Rule waiting to start. */
	const META_RULE = '_sticky_until_rule';

	/** Cron hook that unsticks one post. */
	const EXPIRE_HOOK = 'sticky_until_expire';

	/** Cron hook that unsticks anything overdue. */
	const SWEEP_HOOK = 'sticky_until_sweep';

	/**
	 * While true, reads of the sticky list are not filtered: the expiry itself needs the stored list.
	 *
	 * @var bool
	 */
	private static $raw = false;

	/**
	 * Whether a cache clear is due at the end of this request.
	 *
	 * @var int[] Post ids that changed.
	 */
	private static $changed = array();

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'option_sticky_posts', array( __CLASS__, 'filter_sticky_posts' ) );

		add_action( 'post_stuck', array( __CLASS__, 'stuck' ) );
		add_action( 'post_unstuck', array( __CLASS__, 'unstuck' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'transition' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'clear' ) );

		add_action( self::EXPIRE_HOOK, array( __CLASS__, 'expire' ) );
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'init', array( __CLASS__, 'ensure_sweep' ) );
		add_action( 'shutdown', array( __CLASS__, 'purge_changed' ) );
	}

	/**
	 * Plugin activated: schedule the sweep, and unstick whatever ran out while it was off.
	 *
	 * @return void
	 */
	public static function activate() {
		self::ensure_sweep();
		self::sweep();
	}

	/**
	 * Plugin deactivated: stop the cron events. Rules stay; the sweep catches up on reactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_unschedule_hook( self::SWEEP_HOOK );
		wp_unschedule_hook( self::EXPIRE_HOOK );
	}

	/**
	 * Schedule the hourly sweep if it is missing.
	 *
	 * @return void
	 */
	public static function ensure_sweep() {
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}
	}

	/**
	 * Whether the current user may make this post sticky and set when it unsticks. Same rule as
	 * WordPress's own sticky checkbox: they can edit the post and edit others' posts of its type.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function can_manage( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! Sticky_Until_Settings::enabled( $post->post_type ) ) {
			return false;
		}

		$type    = get_post_type_object( $post->post_type );
		$allowed = $type && current_user_can( 'edit_post', $post->ID ) && current_user_can( $type->cap->edit_others_posts );

		/**
		 * Filters whether the current user may change a post's sticky timing.
		 *
		 * @param bool    $allowed Whether they may.
		 * @param WP_Post $post    The post.
		 */
		return (bool) apply_filters( 'sticky_until_can_manage', $allowed, $post );
	}

	/**
	 * The stored sticky list, not filtered by end times.
	 *
	 * @return int[]
	 */
	public static function raw_sticky_ids() {
		self::$raw = true;
		$ids       = get_option( 'sticky_posts', array() );
		self::$raw = false;
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Whether a post is in the stored sticky list, whatever its end time.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_stuck( $post_id ) {
		return in_array( (int) $post_id, self::raw_sticky_ids(), true );
	}

	/**
	 * A post's timing: its end time if the clock has started, or the rule waiting to start.
	 *
	 * @param int $post_id Post id.
	 * @return array{sticky: bool, until: int|null, rule: array|null}
	 */
	public static function state( $post_id ) {
		$until = (int) get_post_meta( $post_id, self::META_UNTIL, true );
		$rule  = Sticky_Until_Rule::sanitize( get_post_meta( $post_id, self::META_RULE, true ) );

		return array(
			'sticky' => self::is_stuck( $post_id ),
			'until'  => $until > 0 ? $until : null,
			'rule'   => $rule,
		);
	}

	/**
	 * Set when a post unsticks. Restarts the clock if the post is already sticky and published.
	 *
	 * @param int        $post_id        Post id.
	 * @param array|null $rule           A rule from Sticky_Until_Rule::sanitize(), or null for no end.
	 * @param bool|null  $will_be_sticky Whether the same request is about to make the post sticky.
	 *                                   WordPress's Quick Edit saves the post before it sets sticky,
	 *                                   so the rule must survive that gap. Null: use the current state.
	 * @return void
	 */
	public static function set_rule( $post_id, $rule, $will_be_sticky = null ) {
		$post_id = (int) $post_id;
		self::unschedule( $post_id );
		delete_post_meta( $post_id, self::META_UNTIL );

		if ( null === $rule ) {
			delete_post_meta( $post_id, self::META_RULE );
			return;
		}

		update_post_meta( $post_id, self::META_RULE, $rule );

		if ( self::is_stuck( $post_id ) ) {
			self::start( $post_id );
		} elseif ( ! $will_be_sticky ) {
			delete_post_meta( $post_id, self::META_RULE );
		}
	}

	/**
	 * Start the clock on a waiting rule, if the post is sticky and published.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function start( $post_id ) {
		$post = get_post( $post_id );
		$rule = Sticky_Until_Rule::sanitize( get_post_meta( $post_id, self::META_RULE, true ) );

		if ( ! $post || ! $rule || 'publish' !== $post->post_status || ! self::is_stuck( $post_id ) ) {
			return;
		}

		$until = Sticky_Until_Rule::resolve( $rule, time() );

		update_post_meta( $post_id, self::META_UNTIL, $until );
		delete_post_meta( $post_id, self::META_RULE );
		self::unschedule( $post_id );
		wp_schedule_single_event( $until, self::EXPIRE_HOOK, array( (int) $post_id ) );

		/**
		 * Fires when a sticky post's clock starts.
		 *
		 * @param int   $post_id Post id.
		 * @param int   $until   Unix time it unsticks at.
		 * @param array $rule    The rule.
		 */
		do_action( 'sticky_until_started', (int) $post_id, $until, $rule );
	}

	/**
	 * Forget a post's timing.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function clear( $post_id ) {
		self::unschedule( $post_id );
		delete_post_meta( $post_id, self::META_UNTIL );
		delete_post_meta( $post_id, self::META_RULE );
	}

	/**
	 * Remove a post's expiry event.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private static function unschedule( $post_id ) {
		wp_clear_scheduled_hook( self::EXPIRE_HOOK, array( (int) $post_id ) );
	}

	/**
	 * A post was made sticky: start a waiting rule's clock.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function stuck( $post_id ) {
		self::start( $post_id );
		self::$changed[] = (int) $post_id;
	}

	/**
	 * A post was unstuck, by anyone: its timing no longer applies.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function unstuck( $post_id ) {
		self::clear( $post_id );
		self::$changed[] = (int) $post_id;
	}

	/**
	 * A post was published (now, or by its schedule): start a waiting rule's clock.
	 *
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 * @return void
	 */
	public static function transition( $new, $old, $post ) {
		if ( 'publish' === $new && 'publish' !== $old ) {
			self::start( $post->ID );
		}
	}

	/**
	 * Leave out of the sticky list every post whose end time has passed.
	 *
	 * @param mixed $ids Stored sticky ids.
	 * @return mixed
	 */
	public static function filter_sticky_posts( $ids ) {
		if ( self::$raw || ! is_array( $ids ) || ! $ids ) {
			return $ids;
		}

		$now  = time();
		$kept = array();

		// One query for every sticky post's meta, not one each.
		update_meta_cache( 'post', array_map( 'intval', $ids ) );

		foreach ( $ids as $id ) {
			$until = (int) get_post_meta( (int) $id, self::META_UNTIL, true );
			if ( ! $until || $until > $now ) {
				$kept[] = $id;
			}
		}

		return count( $kept ) === count( $ids ) ? $ids : $kept;
	}

	/**
	 * Cron: unstick a post whose time is up.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function expire( $post_id ) {
		$post_id = (int) $post_id;
		$until   = (int) get_post_meta( $post_id, self::META_UNTIL, true );

		if ( ! $until ) {
			return;
		}

		// Changed since this event was scheduled and not due yet: wait for the new time.
		if ( $until > time() + 5 ) {
			self::unschedule( $post_id );
			wp_schedule_single_event( $until, self::EXPIRE_HOOK, array( $post_id ) );
			return;
		}

		self::$raw = true;
		unstick_post( $post_id );
		self::$raw = false;

		self::clear( $post_id );
		self::$changed[] = $post_id;

		/**
		 * Fires when a post has unstuck itself because its time ran out.
		 *
		 * @param int $post_id Post id.
		 * @param int $until   The end time it had.
		 */
		do_action( 'sticky_until_expired', $post_id, $until );
	}

	/**
	 * Cron, hourly: unstick everything overdue.
	 *
	 * @return void
	 */
	public static function sweep() {
		$ids = get_posts(
			array(
				'post_type'        => 'any',
				'post_status'      => 'any',
				'posts_per_page'   => 100,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- rare, hourly, and only posts with the key.
					array(
						'key'     => self::META_UNTIL,
						'value'   => time(),
						'compare' => '<=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			self::expire( $id );
		}
	}

	/**
	 * At the end of a request that changed what is sticky, clear the page cache once, so cached
	 * pages stop showing (or start showing) the post at the top.
	 *
	 * @return void
	 */
	public static function purge_changed() {
		if ( ! self::$changed ) {
			return;
		}

		$ids           = array_values( array_unique( self::$changed ) );
		self::$changed = array();

		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}

		/**
		 * Filters whether to clear the whole host page cache when what is sticky changes. Sticky
		 * posts show on the home page and archives, so clearing only the post's own page is not
		 * enough. Return false to skip, e.g. when a sticky_until_purge callback does it instead.
		 *
		 * @param bool  $purge Whether to clear it.
		 * @param int[] $ids   Posts that changed.
		 */
		if ( apply_filters( 'sticky_until_purge_host_cache', true, $ids ) && class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
			WpeCommon::purge_varnish_cache();
		}

		/**
		 * Fires after what is sticky changed, for other caches (a CDN, a page cache plugin).
		 *
		 * @param int[] $ids Posts that changed.
		 */
		do_action( 'sticky_until_purge', $ids );
	}
}
