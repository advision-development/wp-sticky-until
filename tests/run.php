<?php
/**
 * Integration tests, run inside WordPress with the plugin active:
 *
 *   docker compose -f dev/docker-compose.yml run --rm -T cli wp eval-file wp-content/plugins/sticky-until/tests/run.php
 *
 * Needs the dev stack from dev/setup.sh: users "editor" and "author", the "news" post type, and
 * the site in America/New_York. Creates posts and deletes them again.
 *
 * @package StickyUntil
 */

// phpcs:disable

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$GLOBALS['su_pass'] = 0;
$GLOBALS['su_fail'] = array();
$GLOBALS['su_made'] = array();

function check( $label, $ok, $detail = '' ) {
	if ( $ok ) {
		$GLOBALS['su_pass']++;
		return;
	}
	$GLOBALS['su_fail'][] = $label . ( '' !== $detail ? ' — ' . $detail : '' );
	echo "FAIL: $label" . ( '' !== $detail ? " — $detail" : '' ) . "\n";
}

function same( $label, $expected, $actual ) {
	check( $label, $expected === $actual, 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

function near( $label, $expected, $actual, $slack = 10 ) {
	check( $label, null !== $actual && abs( (int) $expected - (int) $actual ) <= $slack, "expected about $expected, got " . var_export( $actual, true ) );
}

function as_user( $login ) {
	$user = get_user_by( 'login', $login );
	wp_set_current_user( $user ? $user->ID : 0 );
}

function make_post( $args = array() ) {
	$id = wp_insert_post(
		array_merge(
			array(
				'post_title'  => 'Sticky Until test ' . wp_generate_password( 6, false ),
				'post_status' => 'draft',
				'post_type'   => 'post',
				'post_author' => get_current_user_id(),
			),
			$args
		)
	);
	$GLOBALS['su_made'][] = $id;
	return $id;
}

function rest( $method, $path, $body = array() ) {
	$request = new WP_REST_Request( $method, $path );
	$request->set_param( 'context', 'edit' );
	foreach ( $body as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
}

function base( $id ) {
	$object = get_post_type_object( get_post_type( $id ) );
	$route  = 'post' === $object->name ? 'posts' : ( $object->rest_base ? $object->rest_base : $object->name );
	return '/wp/v2/' . $route . '/' . $id;
}

function event( $id ) {
	return wp_next_scheduled( Sticky_Until::EXPIRE_HOOK, array( (int) $id ) );
}

function until( $id ) {
	$value = (int) get_post_meta( $id, Sticky_Until::META_UNTIL, true );
	return $value ?: null;
}

function rule( $id ) {
	$value = get_post_meta( $id, Sticky_Until::META_RULE, true );
	return $value ?: null;
}

// A stand-in for WP Engine's cache class, to count page-cache clears.
if ( ! class_exists( 'WpeCommon' ) ) {
	class WpeCommon {
		public static $calls = 0;
		public static function purge_varnish_cache() {
			self::$calls++;
		}
	}
}

do_action( 'rest_api_init', rest_get_server() );
$tz = wp_timezone();
same( 'site time zone is America/New_York', 'America/New_York', $tz->getName() );

// ---------------------------------------------------------------- Rules.

same( 'hours rule', array( 'mode' => 'hours', 'hours' => 18 ), Sticky_Until_Rule::sanitize( array( 'mode' => 'hours', 'hours' => '18' ) ) );
same( 'time rule', array( 'mode' => 'time', 'time' => '23:00' ), Sticky_Until_Rule::sanitize( array( 'mode' => 'time', 'time' => '23:00' ) ) );
foreach ( array( '0', '-3', '721', '1.5', 'abc', '' ) as $bad ) {
	same( "hours '$bad' refused", null, Sticky_Until_Rule::sanitize( array( 'mode' => 'hours', 'hours' => $bad ) ) );
}
foreach ( array( '24:00', '9:00', '23:60', 'noon', '' ) as $bad ) {
	same( "time '$bad' refused", null, Sticky_Until_Rule::sanitize( array( 'mode' => 'time', 'time' => $bad ) ) );
}
same( 'unknown mode refused', null, Sticky_Until_Rule::sanitize( array( 'mode' => 'forever' ) ) );

$at = function ( $text ) use ( $tz ) {
	return ( new DateTimeImmutable( $text, $tz ) )->getTimestamp();
};
same( '23:00 from 22:00 is the same evening', $at( '2026-12-18 23:00' ), Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), $at( '2026-12-18 22:00' ) ) );
same( '23:00 from 23:30 is tomorrow', $at( '2026-12-19 23:00' ), Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), $at( '2026-12-18 23:30' ) ) );
same( '23:00 from exactly 23:00 is tomorrow', $at( '2026-12-19 23:00' ), Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), $at( '2026-12-18 23:00' ) ) );
same( '18 hours is 18 real hours across the clock change', $at( '2027-03-13 20:00' ) + 18 * 3600, Sticky_Until_Rule::resolve( array( 'mode' => 'hours', 'hours' => 18 ), $at( '2027-03-13 20:00' ) ) );
same( '23:00 on the night clocks go forward', $at( '2027-03-14 23:00' ), Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), $at( '2027-03-14 01:00' ) ) );
same( '23:00 the evening before clocks go back', $at( '2027-11-06 23:00' ), Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), $at( '2027-11-06 08:00' ) ) );
same( 'describe hours', '18 hours', Sticky_Until_Rule::describe( array( 'mode' => 'hours', 'hours' => 18 ) ) );
same( 'describe time', 'until 11:00 pm', Sticky_Until_Rule::describe( array( 'mode' => 'time', 'time' => '23:00' ) ) );
same( 'when today', 'today, 11:00 pm', Sticky_Until_Rule::when( $at( '2026-12-18 23:00' ), $at( '2026-12-18 08:00' ) ) );
same( 'when another day', 'Sat Dec 19, 2:00 am', Sticky_Until_Rule::when( $at( '2026-12-19 02:00' ), $at( '2026-12-18 08:00' ) ) );

// ------------------------------------------- Block editor (REST): a draft prepared the night before.

as_user( 'editor' );
$draft = make_post();
$res   = rest( 'POST', base( $draft ), array( 'sticky' => true, 'sticky_until' => array( 'mode' => 'hours', 'hours' => 18 ) ) );
same( 'draft save succeeds', 200, $res->get_status() );
check( 'draft is sticky', Sticky_Until::is_stuck( $draft ) );
same( 'draft rule waits', array( 'mode' => 'hours', 'hours' => 18 ), rule( $draft ) );
same( 'draft clock not started', null, until( $draft ) );
same( 'draft no event', false, event( $draft ) );
$field = $res->get_data()['sticky_until'];
same( 'draft field mode', 'hours', $field['mode'] );
same( 'draft field hours', 18, $field['hours'] );

$res = rest( 'POST', base( $draft ), array( 'status' => 'publish' ) );
same( 'publish succeeds', 200, $res->get_status() );
near( 'clock starts at publish', time() + 18 * 3600, until( $draft ) );
same( 'rule used up', null, rule( $draft ) );
near( 'event at end time', until( $draft ), event( $draft ), 0 );
same( 'field after publish', 'keep', $res->get_data()['sticky_until']['mode'] );

$before = until( $draft );
sleep( 2 );
$res = rest( 'POST', base( $draft ), array( 'title' => 'Edited later' ) );
same( 'editing the post later keeps the end time', $before, until( $draft ) );
$res = rest( 'POST', base( $draft ), array( 'sticky_until' => array( 'mode' => 'keep' ) ) );
same( 'mode keep keeps the end time', $before, until( $draft ) );

$res = rest( 'POST', base( $draft ), array( 'sticky_until' => array( 'mode' => 'time', 'time' => '23:00' ) ) );
same( 'change to a time succeeds', 200, $res->get_status() );
same( 'time rule resolves at once on a live post', Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), time() ), until( $draft ) );
near( 'event moved', until( $draft ), event( $draft ), 0 );

$res = rest( 'POST', base( $draft ), array( 'sticky_until' => array( 'mode' => 'none' ) ) );
same( 'no end: cleared', null, until( $draft ) );
same( 'no end: no event', false, event( $draft ) );
check( 'no end: still sticky', Sticky_Until::is_stuck( $draft ) );

$res = rest( 'POST', base( $draft ), array( 'sticky_until' => array( 'mode' => 'hours', 'hours' => 0 ) ) );
same( 'bad hours refused', 400, $res->get_status() );

// Publish and stick in the same save.
$both = make_post();
$res  = rest( 'POST', base( $both ), array( 'status' => 'publish', 'sticky' => true, 'sticky_until' => array( 'mode' => 'hours', 'hours' => 6 ) ) );
near( 'publish + stick + rule in one save', time() + 6 * 3600, until( $both ) );

// Unstick through the editor.
$res = rest( 'POST', base( $both ), array( 'sticky' => false ) );
check( 'unstuck', ! Sticky_Until::is_stuck( $both ) );
same( 'unstuck: end time gone', null, until( $both ) );
same( 'unstuck: event gone', false, event( $both ) );

// A rule on a post that is not sticky is dropped.
$plain = make_post( array( 'post_status' => 'publish' ) );
rest( 'POST', base( $plain ), array( 'sticky_until' => array( 'mode' => 'hours', 'hours' => 6 ) ) );
same( 'rule without sticky dropped', null, rule( $plain ) );
same( 'rule without sticky: no end time', null, until( $plain ) );

// Scheduled post: clock starts when it goes live.
$future = make_post( array( 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS ) ) );
rest( 'POST', base( $future ), array( 'sticky' => true, 'sticky_until' => array( 'mode' => 'hours', 'hours' => 12 ) ) );
same( 'scheduled: clock not started', null, until( $future ) );
wp_publish_post( $future );
near( 'scheduled: clock starts when it goes live', time() + 12 * 3600, until( $future ) );

// Autosave carries the field but must not fail or change anything.
$auto = rest( 'POST', base( $draft ) . '/autosaves', array( 'title' => 'autosave', 'sticky_until' => array( 'mode' => 'hours', 'hours' => 3 ) ) );
check( 'autosave not broken', in_array( $auto->get_status(), array( 200, 201 ), true ), 'status ' . $auto->get_status() );

// --------------------------------------------------------------- Permissions.

as_user( 'author' );
$own = make_post( array( 'post_status' => 'publish' ) );
$res = rest( 'POST', base( $own ), array( 'sticky_until' => array( 'mode' => 'hours', 'hours' => 6 ) ) );
same( 'author refused', 403, $res->get_status() );
check( 'author cannot manage', ! Sticky_Until::can_manage( $own ) );
$res = rest( 'GET', base( $own ) );
check( 'field still readable for author', isset( $res->get_data()['sticky_until'] ) );
as_user( 'editor' );
check( 'editor can manage', Sticky_Until::can_manage( $own ) );

// --------------------------------------------------------------- Expiry.

$exp = make_post( array( 'post_status' => 'publish' ) );
rest( 'POST', base( $exp ), array( 'sticky' => true, 'sticky_until' => array( 'mode' => 'hours', 'hours' => 1 ) ) );
update_post_meta( $exp, Sticky_Until::META_UNTIL, time() - 60 );
check( 'overdue: hidden from the sticky list at once', ! in_array( $exp, get_option( 'sticky_posts' ), true ) );
check( 'overdue: is_sticky() false at once', ! is_sticky( $exp ) );
check( 'overdue: still in the stored list until cron', Sticky_Until::is_stuck( $exp ) );
$q = new WP_Query( array( 'posts_per_page' => 50, 'fields' => 'ids', 'ignore_sticky_posts' => false ) );
$fired = 0;
add_action( 'sticky_until_expired', function () use ( &$fired ) { $fired++; } );
WpeCommon::$calls = 0;
Sticky_Until::expire( $exp );
check( 'expired: removed from the stored list', ! Sticky_Until::is_stuck( $exp ) );
same( 'expired: end time gone', null, until( $exp ) );
same( 'expired: action fired', 1, $fired );
Sticky_Until::purge_changed();
same( 'expired: page cache cleared once', 1, WpeCommon::$calls );
Sticky_Until::purge_changed();
same( 'no second clear without a change', 1, WpeCommon::$calls );

// An event that fires early (the end time moved later) waits.
$later = make_post( array( 'post_status' => 'publish' ) );
rest( 'POST', base( $later ), array( 'sticky' => true, 'sticky_until' => array( 'mode' => 'hours', 'hours' => 2 ) ) );
Sticky_Until::expire( $later );
check( 'early event: still sticky', Sticky_Until::is_stuck( $later ) );
near( 'early event: rescheduled', until( $later ), event( $later ), 0 );

// Sweep catches overdue posts whose event was lost.
$s1 = make_post( array( 'post_status' => 'publish' ) );
$s2 = make_post( array( 'post_status' => 'publish' ) );
foreach ( array( $s1, $s2 ) as $id ) {
	stick_post( $id );
	update_post_meta( $id, Sticky_Until::META_UNTIL, time() - 3600 );
}
Sticky_Until::sweep();
check( 'sweep: both unstuck', ! Sticky_Until::is_stuck( $s1 ) && ! Sticky_Until::is_stuck( $s2 ) );
check( 'sweep: later post left alone', Sticky_Until::is_stuck( $later ) );

// Deleting a post removes its event.
$gone = make_post( array( 'post_status' => 'publish' ) );
rest( 'POST', base( $gone ), array( 'sticky' => true, 'sticky_until' => array( 'mode' => 'hours', 'hours' => 2 ) ) );
check( 'event before delete', (bool) event( $gone ) );
wp_delete_post( $gone, true );
same( 'event gone after delete', false, event( $gone ) );

// --------------------------------------------------------------- Quick Edit (edit_post with Quick Edit's fields).

function quick_edit( $id, array $fields, $sticky ) {
	$post   = get_post( $id );
	$_POST  = array(
		'post_ID'            => $id,
		'post_type'          => $post->post_type,
		'post_title'         => $post->post_title,
		'post_status'        => $post->post_status,
		'_status'            => $post->post_status,
		'sticky_until_nonce' => wp_create_nonce( Sticky_Until_List_Table::NONCE ),
		'sticky_until'       => array_merge( array( 'present' => '1' ), $fields ),
	);
	if ( $sticky ) {
		$_POST['sticky'] = 'sticky';
	}
	$_REQUEST = $_POST;
	edit_post();
	$_POST = $_REQUEST = array();
}

$qe = make_post( array( 'post_status' => 'publish' ) );
quick_edit( $qe, array( 'mode' => 'hours', 'hours' => '18' ), true );
check( 'quick edit: sticky', Sticky_Until::is_stuck( $qe ) );
near( 'quick edit: sticky + rule in one go', time() + 18 * 3600, until( $qe ) );
$before = until( $qe );
sleep( 1 );
quick_edit( $qe, array( 'mode' => 'keep' ), true );
same( 'quick edit keep: unchanged', $before, until( $qe ) );
quick_edit( $qe, array( 'mode' => 'time', 'time' => '23:59' ), true );
same( 'quick edit time', Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:59' ), time() ), until( $qe ) );
quick_edit( $qe, array( 'mode' => 'hours', 'hours' => 'junk' ), true );
same( 'quick edit junk hours leaves the end alone', Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:59' ), time() ), until( $qe ) );
quick_edit( $qe, array( 'mode' => 'keep' ), false );
check( 'quick edit unchecked: unstuck', ! Sticky_Until::is_stuck( $qe ) );
same( 'quick edit unchecked: end gone', null, until( $qe ) );

$qd = make_post();
quick_edit( $qd, array( 'mode' => 'time', 'time' => '23:00' ), true );
same( 'quick edit draft: rule waits', array( 'mode' => 'time', 'time' => '23:00' ), rule( $qd ) );

$_POST = array( 'post_ID' => $qe, 'sticky_until_nonce' => 'bad', 'sticky_until' => array( 'present' => 1, 'mode' => 'hours', 'hours' => 5 ) );
Sticky_Until_List_Table::save( $qe, get_post( $qe ) );
$_POST = array();
same( 'quick edit bad nonce ignored', null, until( $qe ) );

// --------------------------------------------------------------- Another post type.

$news = make_post( array( 'post_type' => 'news', 'post_status' => 'publish' ) );
$res  = rest( 'POST', base( $news ), array( 'sticky_until' => array( 'sticky' => true, 'mode' => 'hours', 'hours' => 24 ) ) );
same( 'news save', 200, $res->get_status() );
check( 'news sticky', Sticky_Until::is_stuck( $news ) );
near( 'news clock', time() + 24 * 3600, until( $news ) );
same( 'news field reports sticky', true, $res->get_data()['sticky_until']['sticky'] );
rest( 'POST', base( $news ), array( 'sticky_until' => array( 'sticky' => false, 'mode' => 'keep' ) ) );
check( 'news unstuck', ! Sticky_Until::is_stuck( $news ) );
same( 'news end gone', null, until( $news ) );
quick_edit( $news, array( 'sticky' => '1', 'mode' => 'hours', 'hours' => '6' ), false );
near( 'news quick edit', time() + 6 * 3600, until( $news ) );
$kept = until( $news );
// The block editor saves meta boxes (ACF, SEO plugins) through edit_post() with no sticky field.
$_POST = $_REQUEST = array( 'post_ID' => $news, 'post_type' => 'news', 'post_title' => 'meta box save', 'post_status' => 'publish' );
edit_post();
$_POST = $_REQUEST = array();
check( 'news meta box save keeps it sticky', Sticky_Until::is_stuck( $news ) );
same( 'news meta box save keeps the end time', $kept, until( $news ) );
quick_edit( $news, array( 'mode' => 'keep' ), false );
check( 'news quick edit unchecked: unstuck', ! Sticky_Until::is_stuck( $news ) );
same( 'news quick edit unchecked: end gone', null, until( $news ) );

update_option( 'sticky_until_settings', array( 'post_types' => array( 'post' ), 'hours' => array( 6 ), 'times' => array() ) );
check( 'type switched off: cannot manage', ! Sticky_Until::can_manage( $news ) );
update_option( 'sticky_until_settings', array( 'post_types' => array( 'post', 'news' ), 'hours' => array( 6, 12, 18, 24 ), 'times' => array( '23:00', '23:59' ) ) );

// --------------------------------------------------------------- Admin bar choices.

$ab = make_post();
check( 'admin bar hours on a draft', Sticky_Until_Admin_Bar::apply( $ab, 'hours:18' ) );
check( 'admin bar: sticky', Sticky_Until::is_stuck( $ab ) );
same( 'admin bar: rule waits on draft', array( 'mode' => 'hours', 'hours' => 18 ), rule( $ab ) );
wp_publish_post( $ab );
near( 'admin bar: starts at publish', time() + 18 * 3600, until( $ab ) );
check( 'admin bar time', Sticky_Until_Admin_Bar::apply( $ab, 'time:23:00' ) );
same( 'admin bar time resolves', Sticky_Until_Rule::resolve( array( 'mode' => 'time', 'time' => '23:00' ), time() ), until( $ab ) );
check( 'admin bar forever', Sticky_Until_Admin_Bar::apply( $ab, 'forever' ) );
same( 'admin bar forever: no end', null, until( $ab ) );
check( 'admin bar forever: sticky', Sticky_Until::is_stuck( $ab ) );
check( 'admin bar off', Sticky_Until_Admin_Bar::apply( $ab, 'off' ) );
check( 'admin bar off: unstuck', ! Sticky_Until::is_stuck( $ab ) );
check( 'admin bar junk refused', ! Sticky_Until_Admin_Bar::apply( $ab, 'hours:abc' ) );
check( 'admin bar junk: not stuck', ! Sticky_Until::is_stuck( $ab ) );

// --------------------------------------------------------------- Settings.

$clean = Sticky_Until_Settings::sanitize( array( 'post_types' => array( 'post', 'nope', 'attachment' ), 'hours' => '24, 6 abc 6, 900', 'times' => '23:59, 9:00, 08:30' ) );
same( 'settings: unknown types dropped', array( 'post' ), $clean['post_types'] );
same( 'settings: hours cleaned', array( 6, 24 ), $clean['hours'] );
same( 'settings: times cleaned', array( '08:30', '23:59' ), $clean['times'] );

// The first save on a site: update_option() sanitizes, finds no option, and add_option()
// sanitizes the already clean value again.
global $wp_settings_errors;
Sticky_Until_Settings::register_setting(); // admin_init does not run under wp-cli.
$saved = get_option( Sticky_Until_Settings::OPTION );
delete_option( Sticky_Until_Settings::OPTION );
$wp_settings_errors = array();
update_option( Sticky_Until_Settings::OPTION, array( 'post_types' => array( 'post', 'news' ), 'hours' => '6, 12, 18, 24', 'times' => '23:00, 23:59' ) );
same( 'first save: no errors', array(), get_settings_errors( Sticky_Until_Settings::OPTION ) );
same( 'first save: stored', array( 'post_types' => array( 'post', 'news' ), 'hours' => array( 6, 12, 18, 24 ), 'times' => array( '23:00', '23:59' ) ), get_option( Sticky_Until_Settings::OPTION ) );
same( 'sanitize twice changes nothing', $clean, Sticky_Until_Settings::sanitize( $clean ) );
$wp_settings_errors = array();
update_option( Sticky_Until_Settings::OPTION, $saved );

// --------------------------------------------------------------- Updates from GitHub.

require __DIR__ . '/updater.inc.php';

// --------------------------------------------------------------- Clean up.

foreach ( $GLOBALS['su_made'] as $id ) {
	if ( get_post( $id ) ) {
		wp_delete_post( $id, true );
	}
}

$failed = count( $GLOBALS['su_fail'] );
echo "\n" . $GLOBALS['su_pass'] . ' passed, ' . $failed . " failed\n";
exit( $failed ? 1 : 0 );
