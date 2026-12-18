<?php
/**
 * Updater tests, included by run.php. GitHub and wordpress.org are answered by a stand-in;
 * nothing goes over the network.
 *
 * @package StickyUntil
 */

// phpcs:disable

$GLOBALS['su_http'] = array(
	'github'   => null,  // array( code, body ) GitHub answers with.
	'calls'    => 0,     // Requests that reached the GitHub stand-in.
	'org_body' => null,  // What WordPress sent to wordpress.org's plugin update check.
);

function su_release_json( $version, $extra = array() ) {
	$tag = 'v' . $version;
	return wp_json_encode(
		array_merge(
			array(
				'tag_name'     => $tag,
				'draft'        => false,
				'prerelease'   => false,
				'published_at' => '2026-12-18T12:00:00Z',
				'body'         => "- Better things\n<script>alert(1)</script>",
				'assets'       => array(
					array(
						'name'                 => "sticky-until-$version.zip.sha256",
						'browser_download_url' => "https://github.com/advision-development/wp-sticky-until/releases/download/$tag/sticky-until-$version.zip.sha256",
					),
					array(
						'name'                 => "sticky-until-$version.zip",
						'browser_download_url' => "https://github.com/advision-development/wp-sticky-until/releases/download/$tag/sticky-until-$version.zip",
					),
				),
			),
			$extra
		)
	);
}

function su_answer( $code, $body ) {
	return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 0 === strpos( $url, 'https://api.github.com/repos/advision-development/wp-sticky-until/' ) ) {
			$GLOBALS['su_http']['calls']++;
			$g = $GLOBALS['su_http']['github'];
			return $g ? su_answer( $g[0], $g[1] ) : new WP_Error( 'http_request_failed', 'offline' );
		}
		if ( false !== strpos( $url, 'api.wordpress.org/plugins/update-check/' ) ) {
			$GLOBALS['su_http']['org_body'] = $args['body'];
			return su_answer( 200, wp_json_encode( array( 'plugins' => array(), 'translations' => array(), 'no_update' => array() ) ) );
		}
		return $pre;
	},
	10,
	3
);

$file = Sticky_Until_Updater::basename();
same( 'updater: basename', 'sticky-until/sticky-until.php', $file );

// Versions.
check( 'is_newer 0.10.0 > 0.9.0', Sticky_Until_Updater::is_newer( '0.10.0', '0.9.0' ) );
check( 'is_newer 1.2 is not newer than 1.2.0', ! Sticky_Until_Updater::is_newer( '1.2', '1.2.0' ) );
check( 'is_newer 1.2.0 is not newer than 1.2', ! Sticky_Until_Updater::is_newer( '1.2.0', '1.2' ) );
check( 'is_newer 0.2.1 > 0.2', Sticky_Until_Updater::is_newer( '0.2.1', '0.2' ) );
check( 'is_newer refuses junk', ! Sticky_Until_Updater::is_newer( '9.9.9-beta', '0.1.0' ) );
check( 'is_newer never downgrades', ! Sticky_Until_Updater::is_newer( '0.1.0', '0.2.0' ) );
same( 'version_of v1.2.3', '1.2.3', Sticky_Until_Updater::version_of( 'v1.2.3' ) );
same( 'version_of branch name', '', Sticky_Until_Updater::version_of( 'main' ) );
same( 'version_of suffix', '', Sticky_Until_Updater::version_of( 'v1.2.3-rc1' ) );

// Package URL pinning.
$good = 'https://github.com/advision-development/wp-sticky-until/releases/download/v1.2.3/sticky-until-1.2.3.zip';
$bad  = array(
	'lookalike host'   => 'https://github.com.evil.test/advision-development/wp-sticky-until/releases/download/v1.2.3/sticky-until-1.2.3.zip',
	'plain http'       => 'http://github.com/advision-development/wp-sticky-until/releases/download/v1.2.3/sticky-until-1.2.3.zip',
	'other repo'       => 'https://github.com/someone/wp-sticky-until/releases/download/v1.2.3/sticky-until-1.2.3.zip',
	'dot segments'     => 'https://github.com/advision-development/wp-sticky-until/releases/download/v1.2.3/../../../../someone/x/releases/download/v1.2.3/sticky-until-1.2.3.zip',
	'encoded dots'     => 'https://github.com/advision-development/wp-sticky-until/releases/download/%2e%2e/%2e%2e/sticky-until-1.2.3.zip',
	'other version'    => 'https://github.com/advision-development/wp-sticky-until/releases/download/v1.2.2/sticky-until-1.2.2.zip',
	'query string'     => $good . '?x=1',
	'source archive'   => 'https://github.com/advision-development/wp-sticky-until/archive/refs/tags/v1.2.3.zip',
);
same( 'package: the real asset', $good, Sticky_Until_Updater::package_in( array( array( 'browser_download_url' => $good ) ), '1.2.3' ) );
foreach ( $bad as $label => $url ) {
	same( "package refused: $label", '', Sticky_Until_Updater::package_in( array( array( 'browser_download_url' => $url ) ), '1.2.3' ) );
}

// Parsing GitHub's answer.
check( 'parse: a release', ! empty( Sticky_Until_Updater::parse( su_answer( 200, su_release_json( '1.2.3' ) ) ) ) );
same( 'parse: draft refused', array(), Sticky_Until_Updater::parse( su_answer( 200, su_release_json( '1.2.3', array( 'draft' => true ) ) ) ) );
same( 'parse: prerelease refused', array(), Sticky_Until_Updater::parse( su_answer( 200, su_release_json( '1.2.3', array( 'prerelease' => true ) ) ) ) );
same( 'parse: no zip refused', array(), Sticky_Until_Updater::parse( su_answer( 200, su_release_json( '1.2.3', array( 'assets' => array() ) ) ) ) );
same( 'parse: 404 refused', array(), Sticky_Until_Updater::parse( su_answer( 404, '{}' ) ) );

// Caching, including failures.
delete_site_transient( Sticky_Until_Updater::CACHE );
$GLOBALS['su_http']['github'] = array( 403, '{"message":"API rate limit exceeded"}' );
$GLOBALS['su_http']['calls']  = 0;
same( 'release: rate limited gives nothing', array(), Sticky_Until_Updater::release() );
Sticky_Until_Updater::release();
same( 'release: failure cached, GitHub asked once', 1, $GLOBALS['su_http']['calls'] );
check( 'status names the rate limit', false !== strpos( Sticky_Until_Updater::status_text(), 'hourly limit' ), Sticky_Until_Updater::status_text() );

$next = '9.0.0';
$GLOBALS['su_http']['github'] = array( 200, su_release_json( $next ) );
same( 'release: forced check asks again', $next, Sticky_Until_Updater::release( true )['version'] ?? null );
Sticky_Until_Updater::release();
same( 'release: success cached', 2, $GLOBALS['su_http']['calls'] );
check( 'status says available', false !== strpos( Sticky_Until_Updater::status_text(), "$next is available" ), Sticky_Until_Updater::status_text() );

// What WordPress's update check receives.
same( 'offer: another plugin left alone', false, Sticky_Until_Updater::offer( false, array(), 'other/other.php' ) );
$offer = Sticky_Until_Updater::offer( false, array(), $file );
same( 'offer: newer version', $next, $offer['version'] ?? null );
same( 'offer: pinned package', "https://github.com/advision-development/wp-sticky-until/releases/download/v$next/sticky-until-$next.zip", $offer['package'] ?? null );

$GLOBALS['su_http']['github'] = array( 200, su_release_json( STICKY_UNTIL_VERSION ) );
Sticky_Until_Updater::release( true );
$offer = Sticky_Until_Updater::offer( false, array(), $file );
same( 'offer: up to date reports the installed version', STICKY_UNTIL_VERSION, $offer['version'] ?? null );
check( 'offer: up to date has no package', ! isset( $offer['package'] ) );

// Another updater answering for every github.com plugin, as Author Bio 1.7.1 does.
$rogue = array( 'version' => '1.7.1', 'package' => 'https://github.com/advision-development/author-bio/releases/download/v1.7.1/author-bio-1.7.1.zip' );
$GLOBALS['su_http']['github'] = array( 500, '' );
Sticky_Until_Updater::release( true );
same( 'offer: another updater\'s answer not passed on when GitHub fails', false, Sticky_Until_Updater::offer( $rogue, array(), $file ) );
$GLOBALS['su_http']['github'] = array( 200, su_release_json( $next ) );
Sticky_Until_Updater::release( true );
same( 'offer: replaces another updater\'s answer', $next, Sticky_Until_Updater::offer( $rogue, array(), $file )['version'] ?? null );

$poisoned = (object) array( 'response' => array( $file => (object) array( 'new_version' => '1.7.1', 'package' => $rogue['package'] ), 'other/other.php' => (object) array( 'package' => 'x' ) ) );
$poisoned = Sticky_Until_Updater::guard( $poisoned );
check( 'guard: foreign offer dropped', ! isset( $poisoned->response[ $file ] ) );
check( 'guard: other plugins untouched', isset( $poisoned->response['other/other.php'] ) );
$own = (object) array( 'response' => array( $file => (object) array( 'new_version' => $next, 'package' => "https://github.com/advision-development/wp-sticky-until/releases/download/v$next/sticky-until-$next.zip" ) ) );
check( 'guard: own offer kept', isset( Sticky_Until_Updater::guard( $own )->response[ $file ] ) );
check( 'download: foreign zip refused', is_wp_error( Sticky_Until_Updater::refuse_foreign_package( false, $rogue['package'], null, array( 'plugin' => $file ) ) ) );
same( 'download: own zip allowed', false, Sticky_Until_Updater::refuse_foreign_package( false, "https://github.com/advision-development/wp-sticky-until/releases/download/v$next/sticky-until-$next.zip", null, array( 'plugin' => $file ) ) );
same( 'download: other plugins untouched', false, Sticky_Until_Updater::refuse_foreign_package( false, $rogue['package'], null, array( 'plugin' => 'author-bio/author-bio.php' ) ) );
check( 'own package: mismatched versions refused', ! Sticky_Until_Updater::is_own_package( 'https://github.com/advision-development/wp-sticky-until/releases/download/v1.0.0/sticky-until-2.0.0.zip' ) );

// A rogue github.com updater registered the usual way, through WordPress's whole update check.
$rogue_filter = function ( $update, $data, $plugin_file ) use ( $rogue ) {
	return $rogue;
};
add_filter( 'update_plugins_github.com', $rogue_filter, 10, 3 );
delete_site_transient( Sticky_Until_Updater::CACHE );
delete_site_transient( 'update_plugins' );
wp_update_plugins();
$updates = get_site_transient( 'update_plugins' );
same( 'with a rogue updater: still offers its own release', $next, $updates->response[ $file ]->new_version ?? null );
remove_filter( 'update_plugins_github.com', $rogue_filter, 10 );

// The whole of wp_update_plugins(), as WordPress runs it twice a day.
$GLOBALS['su_http']['github'] = array( 200, su_release_json( $next ) );
delete_site_transient( Sticky_Until_Updater::CACHE );
delete_site_transient( 'update_plugins' );
wp_update_plugins();
$updates = get_site_transient( 'update_plugins' );
check( 'wp_update_plugins: offered', isset( $updates->response[ $file ] ) );
same( 'wp_update_plugins: version', $next, $updates->response[ $file ]->new_version ?? null );
same( 'wp_update_plugins: slug', 'sticky-until', $updates->response[ $file ]->slug ?? null );
$sent = json_decode( (string) ( $GLOBALS['su_http']['org_body']['plugins'] ?? '' ), true );
// WordPress lists every plugin to wordpress.org; the Update URI it sends along is what tells
// wordpress.org to leave this one alone, so a same-named plugin there can never replace it.
same( 'wordpress.org told where updates come from', 'https://github.com/advision-development/wp-sticky-until', $sent['plugins'][ $file ]['UpdateURI'] ?? null );

$GLOBALS['su_http']['github'] = array( 200, su_release_json( STICKY_UNTIL_VERSION ) );
delete_site_transient( Sticky_Until_Updater::CACHE );
delete_site_transient( 'update_plugins' );
wp_update_plugins();
$updates = get_site_transient( 'update_plugins' );
check( 'wp_update_plugins: up to date is listed as no update', isset( $updates->no_update[ $file ] ) && ! isset( $updates->response[ $file ] ) );

// Auto-updates follow WordPress's own per-plugin toggle.
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
$item     = (object) array( 'plugin' => $file, 'slug' => 'sticky-until', 'new_version' => $next, 'package' => 'x' );
$auto     = new WP_Automatic_Updater();
$was      = get_site_option( 'auto_update_plugins', array() );
update_site_option( 'auto_update_plugins', array() );
check( 'auto-update off by default', ! $auto->should_update( 'plugin', $item, WP_PLUGIN_DIR ) );
update_site_option( 'auto_update_plugins', array( $file ) );
check( 'auto-update on when turned on', $auto->should_update( 'plugin', $item, WP_PLUGIN_DIR ) );
update_site_option( 'auto_update_plugins', $was );

// View details.
$GLOBALS['su_http']['github'] = array( 200, su_release_json( $next ) );
Sticky_Until_Updater::release( true );
$info = Sticky_Until_Updater::details( false, 'plugin_information', (object) array( 'slug' => 'sticky-until' ) );
same( 'details: version', $next, $info->version ?? null );
check( 'details: notes escaped', isset( $info->sections['changelog'] ) && false === strpos( $info->sections['changelog'], '<script>' ) );
same( 'details: other plugin left alone', false, Sticky_Until_Updater::details( false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );

// After an update runs, the cached answer goes.
Sticky_Until_Updater::forget( null, array( 'type' => 'plugin', 'action' => 'update' ) );
check( 'forget: cache cleared', false === get_site_transient( Sticky_Until_Updater::CACHE ) );

// The Plugins screen link.
wp_set_current_user( 1 );
check( 'row meta: admin gets Check for updates', false !== strpos( implode( ' ', Sticky_Until_Updater::row_meta( array(), $file ) ), 'Check for updates' ) );
as_user( 'editor' );
same( 'row meta: editor gets nothing', array(), Sticky_Until_Updater::row_meta( array(), $file ) );

delete_site_transient( Sticky_Until_Updater::CACHE );
delete_site_transient( 'update_plugins' );
