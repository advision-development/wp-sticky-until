<?php
/**
 * Plugin Name:       Sticky Until
 * Description:       Make a post sticky for a number of hours, or until a time of day, and it unsticks itself. Set it in the post editor (block or classic), in Quick Edit, or from the admin bar.
 * Version:           0.2.2
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Advision Development
 * Plugin URI:        https://github.com/advision-development/wp-sticky-until
 * Update URI:        https://github.com/advision-development/wp-sticky-until
 * License:           GPL-2.0-or-later
 * Text Domain:       sticky-until
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'STICKY_UNTIL_VERSION', '0.2.2' );
define( 'STICKY_UNTIL_FILE', __FILE__ );
define( 'STICKY_UNTIL_DIR', plugin_dir_path( __FILE__ ) );
define( 'STICKY_UNTIL_URL', plugin_dir_url( __FILE__ ) );

require_once STICKY_UNTIL_DIR . 'includes/class-rule.php';
require_once STICKY_UNTIL_DIR . 'includes/class-settings.php';
require_once STICKY_UNTIL_DIR . 'includes/class-sticky.php';
require_once STICKY_UNTIL_DIR . 'includes/class-rest.php';
require_once STICKY_UNTIL_DIR . 'includes/class-editor.php';
require_once STICKY_UNTIL_DIR . 'includes/class-classic.php';
require_once STICKY_UNTIL_DIR . 'includes/class-list-table.php';
require_once STICKY_UNTIL_DIR . 'includes/class-admin-bar.php';
require_once STICKY_UNTIL_DIR . 'includes/class-updater.php';

register_activation_hook( __FILE__, array( 'Sticky_Until', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Sticky_Until', 'deactivate' ) );

Sticky_Until::register();
Sticky_Until_Settings::register();
Sticky_Until_Rest::register();
Sticky_Until_Editor::register();
Sticky_Until_Classic::register();
Sticky_Until_List_Table::register();
Sticky_Until_Admin_Bar::register();
Sticky_Until_Updater::register();
