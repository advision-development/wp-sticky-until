<?php
/**
 * The "Sticky" column on the posts list, and the matching fields in Quick Edit.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List table column and Quick Edit.
 */
final class Sticky_Until_List_Table {

	/** Column key. */
	const COLUMN = 'sticky_until';

	/** Nonce action for Quick Edit. */
	const NONCE = 'sticky_until_quick_edit';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'add_hooks' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 20, 2 );
	}

	/**
	 * Column hooks for each enabled post type.
	 *
	 * @return void
	 */
	public static function add_hooks() {
		foreach ( Sticky_Until_Settings::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
		}
		add_filter( 'hidden_columns', array( __CLASS__, 'hide_column' ), 10, 2 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_state' ), 10, 2 );
		add_action( 'add_inline_data', array( __CLASS__, 'inline_data' ) );
		add_action( 'quick_edit_custom_box', array( __CLASS__, 'quick_edit' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Register a column that is never shown.
	 *
	 * WordPress prints Quick Edit's extra fields only for registered columns, so one is needed.
	 * A visible column cost the title its width: on list tables where every other column has a
	 * fixed width (AIOSEO's, categories, tags, date…) the title gets what is left, which was
	 * nothing. So this column has no title (Screen Options skips untitled columns), is always
	 * hidden, and the state is shown in the title as WordPress shows "Sticky" itself.
	 *
	 * @param string[] $columns Columns.
	 * @return string[]
	 */
	public static function columns( $columns ) {
		$columns[ self::COLUMN ] = '';
		return $columns;
	}

	/**
	 * Keep the column hidden for everyone, whatever their Screen Options say.
	 *
	 * @param string[]  $hidden Hidden column keys.
	 * @param WP_Screen $screen Screen.
	 * @return string[]
	 */
	public static function hide_column( $hidden, $screen ) {
		if ( $screen instanceof WP_Screen && 'edit' === $screen->base && Sticky_Until_Settings::enabled( $screen->post_type ) ) {
			$hidden   = (array) $hidden;
			$hidden[] = self::COLUMN;
		}
		return $hidden;
	}

	/**
	 * "— Sticky until today, 11:00 pm" after the title, in place of WordPress's "— Sticky".
	 *
	 * @param string[] $states Post states.
	 * @param WP_Post  $post   Post.
	 * @return string[]
	 */
	public static function post_state( $states, $post ) {
		if ( ! $post instanceof WP_Post || ! Sticky_Until_Settings::enabled( $post->post_type ) ) {
			return $states;
		}

		$label = self::state_label( Sticky_Until::state( $post->ID ) );
		if ( '' !== $label ) {
			$states['sticky'] = esc_html( $label );
		}
		return $states;
	}

	/**
	 * The state as a post-state label: "Sticky until today, 11:00 pm", "Sticky 18 hours once
	 * published", "Sticky", or '' when not sticky.
	 *
	 * @param array $state From Sticky_Until::state().
	 * @return string
	 */
	public static function state_label( array $state ) {
		if ( ! $state['sticky'] ) {
			return '';
		}
		if ( $state['until'] ) {
			/* translators: %s: when the post unsticks. */
			return sprintf( __( 'Sticky until %s', 'sticky-until' ), Sticky_Until_Rule::when( $state['until'] ) );
		}
		if ( $state['rule'] ) {
			/* translators: %s: a rule in words, e.g. "18 hours" or "until 11:00 pm". */
			return sprintf( __( 'Sticky %s once published', 'sticky-until' ), Sticky_Until_Rule::describe( $state['rule'] ) );
		}
		return _x( 'Sticky', 'post status', 'sticky-until' );
	}

	/**
	 * A post's state in words, for the column.
	 *
	 * @param array $state From Sticky_Until::state().
	 * @return string
	 */
	public static function summary( array $state ) {
		if ( ! $state['sticky'] ) {
			return '';
		}
		if ( $state['until'] ) {
			/* translators: %s: when the post unsticks. */
			return sprintf( __( 'Until %s', 'sticky-until' ), Sticky_Until_Rule::when( $state['until'] ) );
		}
		if ( $state['rule'] ) {
			/* translators: %s: a rule in words, e.g. "18 hours" or "until 11:00 pm". */
			return sprintf( __( '%s, once published', 'sticky-until' ), Sticky_Until_Rule::describe( $state['rule'] ) );
		}
		return __( 'No end', 'sticky-until' );
	}

	/**
	 * The values Quick Edit reads, next to the ones WordPress keeps for it in each row.
	 *
	 * @param WP_Post $post Post.
	 * @return void
	 */
	public static function inline_data( $post ) {
		if ( ! $post instanceof WP_Post || ! Sticky_Until_Settings::enabled( $post->post_type ) ) {
			return;
		}

		$post_id = $post->ID;
		$state   = Sticky_Until::state( $post_id );

		$mode = 'none';
		if ( $state['until'] ) {
			$mode = 'keep';
		} elseif ( $state['rule'] ) {
			$mode = $state['rule']['mode'];
		}

		printf(
			'<div class="hidden sticky-until-data" data-sticky="%1$s" data-mode="%2$s" data-hours="%3$s" data-time="%4$s" data-until="%5$s" data-can="%6$s"></div>',
			esc_attr( $state['sticky'] ? '1' : '0' ),
			esc_attr( $mode ),
			esc_attr( $state['rule'] && 'hours' === $state['rule']['mode'] ? $state['rule']['hours'] : '' ),
			esc_attr( $state['rule'] && 'time' === $state['rule']['mode'] ? $state['rule']['time'] : '' ),
			esc_attr( $state['until'] ? Sticky_Until_Rule::when( $state['until'] ) : '' ),
			esc_attr( Sticky_Until::can_manage( $post_id ) ? '1' : '0' )
		);
	}

	/**
	 * The fields in Quick Edit. One copy for the whole table; the script fills it per row.
	 *
	 * @param string $column    Column key.
	 * @param string $post_type Post type.
	 * @return void
	 */
	public static function quick_edit( $column, $post_type ) {
		if ( self::COLUMN !== $column || ! Sticky_Until_Settings::enabled( $post_type ) ) {
			return;
		}

		$type = get_post_type_object( $post_type );
		if ( ! $type || ! current_user_can( $type->cap->edit_others_posts ) ) {
			return;
		}
		?>
		<fieldset class="inline-edit-col-right sticky-until-quick-edit">
			<div class="inline-edit-col">
				<?php wp_nonce_field( self::NONCE, 'sticky_until_nonce' ); ?>
				<input type="hidden" name="sticky_until[present]" value="1" />
				<?php if ( 'post' !== $post_type ) : ?>
					<label class="alignleft">
						<input type="checkbox" name="sticky_until[sticky]" value="1" class="sticky-until-sticky" />
						<span class="checkbox-title"><?php esc_html_e( 'Sticky', 'sticky-until' ); ?></span>
					</label>
					<br class="clear" />
				<?php endif; ?>
				<div class="sticky-until-fields">
				<label class="inline-edit-group">
					<span class="title"><?php esc_html_e( 'Unstick', 'sticky-until' ); ?></span>
					<select name="sticky_until[mode]" class="sticky-until-mode">
						<option value="keep" class="sticky-until-keep"><?php esc_html_e( 'Keep current end', 'sticky-until' ); ?></option>
						<option value="none"><?php esc_html_e( 'Never, until someone unsticks it', 'sticky-until' ); ?></option>
						<option value="hours"><?php esc_html_e( 'After a number of hours', 'sticky-until' ); ?></option>
						<option value="time"><?php esc_html_e( 'At a time of day', 'sticky-until' ); ?></option>
					</select>
				</label>
				<label class="inline-edit-group sticky-until-hours-row">
					<span class="title"><?php esc_html_e( 'Hours', 'sticky-until' ); ?></span>
					<input type="number" min="1" max="<?php echo (int) Sticky_Until_Rule::MAX_HOURS; ?>" step="1" name="sticky_until[hours]" class="sticky-until-hours small-text" />
				</label>
				<label class="inline-edit-group sticky-until-time-row">
					<span class="title"><?php esc_html_e( 'Time', 'sticky-until' ); ?></span>
					<input type="time" name="sticky_until[time]" class="sticky-until-time" />
					<span class="description"><?php echo esc_html( wp_timezone_string() ); ?></span>
				</label>
				<p class="description sticky-until-note">
					<?php
					echo 'post' === $post_type
						? esc_html__( 'The clock starts when the post is published.', 'sticky-until' )
						: esc_html__( 'The clock starts when the item is published.', 'sticky-until' );
					?>
				</p>
				</div>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Load the Quick Edit script on list screens of enabled types.
	 *
	 * @param string $hook Admin page.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		$screen = get_current_screen();
		if ( 'edit.php' !== $hook || ! $screen || ! Sticky_Until_Settings::enabled( $screen->post_type ) ) {
			return;
		}

		wp_enqueue_script( 'sticky-until-quick-edit', STICKY_UNTIL_URL . 'assets/quick-edit.js', array( 'jquery', 'inline-edit-post' ), STICKY_UNTIL_VERSION, true );
		wp_add_inline_style( 'list-tables', '.sticky-until-quick-edit .inline-edit-group{display:block;margin:.3em 0}.sticky-until-quick-edit .sticky-until-note{clear:both}' );
	}

	/**
	 * Save Quick Edit's fields, and keep custom types sticky through WordPress's form saves.
	 *
	 * This runs inside edit_post(), which WordPress uses for Quick Edit, the classic editor, and the
	 * meta boxes the block editor saves after the post. When edit_post() finishes, it sticks the post
	 * if the form sent `sticky` and unsticks it if not, for every post type. Only posts have that
	 * checkbox, so without help any other type would lose its sticky flag on every such save. Here,
	 * `$_POST['sticky']` is set to what it should be; edit_post() reads `$_POST` by reference and
	 * applies it right after this hook.
	 *
	 * For posts, WordPress's own checkbox is applied after this hook, so a rule set together with
	 * "Make this post sticky" is kept until that checkbox is applied.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 * @return void
	 */
	public static function save( $post_id, $post ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified below before any input is used.
		if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$custom = 'post' !== $post->post_type && Sticky_Until_Settings::enabled( $post->post_type );
		$quick  = ! empty( $_POST['sticky_until_nonce'] ) && ! empty( $_POST['sticky_until']['present'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sticky_until_nonce'] ) ), self::NONCE )
			&& Sticky_Until::can_manage( $post_id );

		if ( ! $quick ) {
			if ( $custom ) {
				$_POST['sticky'] = Sticky_Until::is_stuck( $post_id ) ? 'sticky' : '';
			}
			return;
		}

		$input = wp_unslash( $_POST['sticky_until'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is checked by Sticky_Until_Rule::sanitize().
		$mode  = isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : 'keep';
		// Posts: WordPress's own checkbox. Other types: the one in these fields.
		$sticky = $custom ? ! empty( $input['sticky'] ) : ! empty( $_POST['sticky'] );
		// phpcs:enable

		if ( 'keep' !== $mode ) {
			$rule = 'none' === $mode ? null : Sticky_Until_Rule::sanitize( $input );
			// An unusable number or time is ignored rather than clearing what was there.
			if ( 'none' === $mode || $rule ) {
				Sticky_Until::set_rule( $post_id, $rule, $sticky );
			}
		}

		if ( $custom ) {
			$_POST['sticky'] = $sticky ? 'sticky' : '';
		}
	}
}
