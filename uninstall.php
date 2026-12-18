<?php
/**
 * Removing the plugin removes its settings, its post meta and its cron events. Posts stay sticky
 * or not as they are at that moment.
 *
 * @package StickyUntil
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'sticky_until_settings' );
delete_post_meta_by_key( '_sticky_until' );
delete_post_meta_by_key( '_sticky_until_rule' );
wp_unschedule_hook( 'sticky_until_expire' );
wp_unschedule_hook( 'sticky_until_sweep' );
