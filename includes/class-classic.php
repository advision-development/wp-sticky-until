<?php
/**
 * The "Sticky" row in the classic editor's Publish box.
 *
 * Posts built with Elementor (and any post type without the block editor) open in the classic
 * editor, so the block editor panel never shows for them. This row offers the same choices. The
 * form posts the same fields as Quick Edit, saved by Sticky_Until_List_Table::save().
 *
 * For posts, the sticky checkbox here mirrors WordPress's own "Stick this post to the front page"
 * under Visibility, which is the one that is saved.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Classic editor Publish box row.
 */
final class Sticky_Until_Classic {

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Load the row's script on classic edit screens of enabled types.
	 *
	 * @param string $hook Admin page.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		$post = get_post();
		if ( ! $post || ! Sticky_Until_Settings::enabled( $post->post_type ) || use_block_editor_for_post( $post ) || ! Sticky_Until::can_manage( $post->ID ) ) {
			return;
		}

		wp_enqueue_script( 'sticky-until-classic', STICKY_UNTIL_URL . 'assets/classic.js', array( 'jquery', 'wp-i18n', 'post' ), STICKY_UNTIL_VERSION, true );
		wp_set_script_translations( 'sticky-until-classic', 'sticky-until' );
		wp_add_inline_style(
			'edit',
			'.misc-pub-sticky-until .dashicons{color:#8c8f94;margin-right:2px}.misc-pub-sticky-until.is-on .dashicons{color:#f0b849}'
			. '#sticky-until-fields{margin:.5em 0 0}#sticky-until-fields label.block{display:block;margin:.4em 0 .2em}'
			. '#sticky-until-fields select,#sticky-until-fields input[type=time]{max-width:100%}'
			. '#sticky-until-fields .sticky-until-presets{display:flex;flex-wrap:wrap;gap:4px;margin:.3em 0}'
			. '#sticky-until-fields .sticky-until-actions{margin:.6em 0 .2em}'
		);
	}

	/**
	 * Print the row.
	 *
	 * @param WP_Post $post Post being edited.
	 * @return void
	 */
	public static function render( $post ) {
		if ( ! $post instanceof WP_Post || ! Sticky_Until_Settings::enabled( $post->post_type ) || ! Sticky_Until::can_manage( $post->ID ) ) {
			return;
		}

		$state   = Sticky_Until::state( $post->ID );
		$summary = Sticky_Until_List_Table::summary( $state );
		$mode    = 'none';

		if ( $state['until'] ) {
			$mode = 'keep';
		} elseif ( $state['rule'] ) {
			$mode = $state['rule']['mode'];
		}

		$is_post = 'post' === $post->post_type;
		$hours   = $state['rule'] && 'hours' === $state['rule']['mode'] ? $state['rule']['hours'] : '';
		$time    = $state['rule'] && 'time' === $state['rule']['mode'] ? $state['rule']['time'] : '';
		?>
		<div class="misc-pub-section misc-pub-sticky-until<?php echo $state['sticky'] ? ' is-on' : ''; ?>">
			<span class="dashicons dashicons-admin-post" aria-hidden="true"></span>
			<?php esc_html_e( 'Sticky:', 'sticky-until' ); ?>
			<strong class="sticky-until-display"><?php echo esc_html( $summary ? $summary : __( 'No', 'sticky-until' ) ); ?></strong>
			<a href="#sticky-until-fields" class="edit-sticky-until hide-if-no-js" role="button" aria-expanded="false">
				<span aria-hidden="true"><?php esc_html_e( 'Edit', 'sticky-until' ); ?></span>
				<span class="screen-reader-text"><?php esc_html_e( 'Edit sticky setting', 'sticky-until' ); ?></span>
			</a>
			<div id="sticky-until-fields" class="hide-if-js" data-sticky="<?php echo esc_attr( $state['sticky'] ? '1' : '0' ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-hours="<?php echo esc_attr( $hours ); ?>" data-time="<?php echo esc_attr( $time ); ?>" data-summary="<?php echo esc_attr( $summary ); ?>" data-post-type="<?php echo esc_attr( $post->post_type ); ?>">
				<?php wp_nonce_field( Sticky_Until_List_Table::NONCE, 'sticky_until_nonce' ); ?>
				<input type="hidden" name="sticky_until[present]" value="1" />
				<label>
					<?php if ( $is_post ) : ?>
						<input type="checkbox" class="sticky-until-sticky" <?php checked( $state['sticky'] ); ?> />
					<?php else : ?>
						<input type="checkbox" class="sticky-until-sticky" name="sticky_until[sticky]" value="1" <?php checked( $state['sticky'] ); ?> />
					<?php endif; ?>
					<?php esc_html_e( 'Sticky', 'sticky-until' ); ?>
				</label>
				<div class="sticky-until-when">
					<label class="block" for="sticky-until-mode"><?php esc_html_e( 'Unstick automatically', 'sticky-until' ); ?></label>
					<select name="sticky_until[mode]" id="sticky-until-mode" class="sticky-until-mode">
						<?php if ( 'keep' === $mode ) : ?>
							<?php /* translators: %s: when the post unsticks. */ ?>
							<option value="keep" selected><?php echo esc_html( sprintf( __( 'Keep: %s', 'sticky-until' ), Sticky_Until_Rule::when( $state['until'] ) ) ); ?></option>
						<?php endif; ?>
						<option value="none" <?php selected( $mode, 'none' ); ?>><?php esc_html_e( 'Never, until someone unsticks it', 'sticky-until' ); ?></option>
						<option value="hours" <?php selected( $mode, 'hours' ); ?>><?php esc_html_e( 'After a number of hours', 'sticky-until' ); ?></option>
						<option value="time" <?php selected( $mode, 'time' ); ?>><?php esc_html_e( 'At a time of day', 'sticky-until' ); ?></option>
					</select>
					<div class="sticky-until-hours-row">
						<label class="block" for="sticky-until-hours"><?php esc_html_e( 'Hours', 'sticky-until' ); ?></label>
						<input type="number" id="sticky-until-hours" class="sticky-until-hours small-text" name="sticky_until[hours]" min="1" max="<?php echo (int) Sticky_Until_Rule::MAX_HOURS; ?>" step="1" value="<?php echo esc_attr( $hours ); ?>" />
						<?php $presets = Sticky_Until_Settings::get()['hours']; ?>
						<?php if ( $presets ) : ?>
							<span class="sticky-until-presets hide-if-no-js">
								<?php foreach ( $presets as $preset ) : ?>
									<?php /* translators: %d: number of hours. */ ?>
									<button type="button" class="button button-small sticky-until-preset" data-hours="<?php echo (int) $preset; ?>"><?php echo esc_html( sprintf( __( '%d h', 'sticky-until' ), $preset ) ); ?></button>
								<?php endforeach; ?>
							</span>
						<?php endif; ?>
					</div>
					<div class="sticky-until-time-row">
						<label class="block" for="sticky-until-time">
							<?php
							/* translators: %s: the site's time zone. */
							echo esc_html( sprintf( __( 'Time (%s)', 'sticky-until' ), wp_timezone_string() ) );
							?>
						</label>
						<input type="time" id="sticky-until-time" class="sticky-until-time" name="sticky_until[time]" value="<?php echo esc_attr( $time ); ?>" />
					</div>
					<p class="description">
						<?php
						echo 'publish' === $post->post_status
							? esc_html__( 'A new end counts from when you update.', 'sticky-until' )
							: esc_html__( 'The clock starts when the post is published.', 'sticky-until' );
						?>
					</p>
				</div>
				<p class="sticky-until-actions hide-if-no-js">
					<a href="#sticky-until-fields" class="save-sticky-until hide-if-no-js button"><?php esc_html_e( 'OK', 'sticky-until' ); ?></a>
					<a href="#sticky-until-fields" class="cancel-sticky-until hide-if-no-js button-cancel"><?php esc_html_e( 'Cancel', 'sticky-until' ); ?></a>
				</p>
			</div>
		</div>
		<?php
	}
}
