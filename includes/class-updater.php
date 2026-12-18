<?php
/**
 * Updates from this plugin's GitHub releases.
 *
 * The plugin is not on wordpress.org, so WordPress has nowhere to ask whether a newer version
 * exists. The `Update URI` header in sticky-until.php tells WordPress not to ask wordpress.org
 * about it, and to ask the `update_plugins_github.com` filter instead, which this answers from
 * the repository's latest release.
 *
 * Once WordPress knows where updates come from, everything else is WordPress's own: the
 * "update now" link, the Updates screen, `wp plugin update`, and the per-plugin "Enable
 * auto-updates" link on the Plugins screen. Auto-updates are off until somebody turns them on.
 *
 * This hands WordPress a URL to download and unzip over the plugin, so:
 *
 * - the download URL is checked against the pinned host, owner, repository and release tag,
 *   never taken from the response as is;
 * - TLS verification is never turned off;
 * - versions are padded to three parts before comparing, and only newer ones are offered;
 * - failures are cached for an hour, because GitHub allows 60 anonymous requests an hour per IP
 *   and the sites on a shared host share that IP.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells WordPress where this plugin's releases are.
 */
class Sticky_Until_Updater {

	const HOST  = 'github.com';
	const OWNER = 'advision-development';
	const REPO  = 'wp-sticky-until';

	/** The plugin's directory name, and the name of the zip a release carries. */
	const SLUG = 'sticky-until';

	/** Site transient holding the last answer from GitHub. */
	const CACHE = 'sticky_until_release';

	const CACHE_TTL   = 6 * HOUR_IN_SECONDS;
	const FAILURE_TTL = HOUR_IN_SECONDS;

	/** The "Check for updates" link on the Plugins screen. */
	const CHECK_ACTION = 'sticky_until_check_release';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register() {
		// Last, so this plugin's answer about itself is the one WordPress keeps. Other plugins with
		// a github.com Update URI hook the same filter, and one that answers for every plugin
		// (Author Bio 1.7.1 does) would otherwise offer its own zip as this plugin's update.
		add_filter( 'update_plugins_' . self::HOST, array( __CLASS__, 'offer' ), PHP_INT_MAX, 3 );
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'guard' ) );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'refuse_foreign_package' ), 10, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'forget' ), 10, 2 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * This plugin's entry in the plugin list, e.g. `sticky-until/sticky-until.php`.
	 *
	 * @return string
	 */
	public static function basename() {
		return plugin_basename( STICKY_UNTIL_FILE );
	}

	/**
	 * Answer WordPress's update check for this plugin.
	 *
	 * Other plugins can carry a github.com Update URI too; those are left alone.
	 *
	 * WordPress puts the answer under "update available" when its version is higher than the
	 * installed one, and under "no update" otherwise. Both matter: a plugin in neither list gets
	 * no auto-update link on the Plugins screen. So an up-to-date answer still comes back, with
	 * the installed version, rather than nothing.
	 *
	 * @param array|false $update      What other filters answered.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin file.
	 * @return array|false
	 */
	public static function offer( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}

		$release = self::release();

		// Never pass on what another filter answered for this plugin: it is not this repository's.
		if ( empty( $release ) ) {
			return false;
		}

		$entry = self::entry( $release );

		if ( ! self::is_newer( $release['version'], STICKY_UNTIL_VERSION ) ) {
			// WordPress compares without padding, so hand it the installed version itself.
			$entry['version'] = STICKY_UNTIL_VERSION;
			unset( $entry['package'] );
		}

		return $entry;
	}

	/**
	 * Drop an offer for this plugin that would download anything but its own release zip.
	 *
	 * A second line behind offer(): an answer stored while this plugin was inactive, or written
	 * by another plugin's updater, never reaches the Plugins screen or the upgrader.
	 *
	 * @param mixed $transient The update_plugins site transient.
	 * @return mixed
	 */
	public static function guard( $transient ) {
		$file = self::basename();

		if ( is_object( $transient ) && isset( $transient->response[ $file ] ) ) {
			$entry   = (object) $transient->response[ $file ];
			$package = isset( $entry->package ) ? (string) $entry->package : '';

			if ( ! self::is_own_package( $package ) ) {
				unset( $transient->response[ $file ] );
			}
		}

		return $transient;
	}

	/**
	 * The last line: refuse to download anything but this repository's zip as this plugin.
	 *
	 * @param mixed       $reply      False to let WordPress download.
	 * @param string      $package    The URL about to be downloaded.
	 * @param WP_Upgrader $upgrader   Upgrader.
	 * @param array       $hook_extra What is being upgraded.
	 * @return mixed
	 */
	public static function refuse_foreign_package( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && self::basename() === $hook_extra['plugin'] && ! self::is_own_package( (string) $package ) ) {
			return new WP_Error( 'sticky_until_foreign_package', __( 'Sticky Until refused an update that was not one of its own releases.', 'sticky-until' ) );
		}
		return $reply;
	}

	/**
	 * Whether a URL is one of this repository's release zips:
	 * https://github.com/advision-development/wp-sticky-until/releases/download/vX.Y.Z/sticky-until-X.Y.Z.zip
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_own_package( $url ) {
		return (bool) preg_match( '~^' . preg_quote( self::repo_url(), '~' ) . '/releases/download/v([0-9]+(?:\.[0-9]+){0,2})/' . self::SLUG . '-\1\.zip$~', (string) $url );
	}

	/**
	 * What WordPress expects per plugin.
	 *
	 * @param array $release Result of release().
	 * @return array
	 */
	private static function entry( array $release ) {
		return array(
			'slug'         => self::SLUG,
			'version'      => self::normalize( $release['version'] ),
			'url'          => self::repo_url(),
			'package'      => $release['package'],
			'requires'     => '6.6',
			'requires_php' => '7.4',
			'tested'       => '',
			'icons'        => array(),
			'banners'      => array(),
		);
	}

	/**
	 * The "View details" window, which would otherwise ask wordpress.org and find nothing.
	 *
	 * @param mixed  $result Value being filtered.
	 * @param string $action plugins_api action.
	 * @param mixed  $args   Its arguments.
	 * @return mixed
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}

		$release = self::release();

		if ( empty( $release ) ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Sticky Until',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'Advision Development',
			'homepage'      => self::repo_url(),
			'download_link' => $release['package'],
			'requires'      => '6.6',
			'requires_php'  => '7.4',
			'last_updated'  => $release['published'],
			'sections'      => array(
				// Remote text shown inside wp-admin, so escaped and kept as plain text.
				'changelog' => '<pre style="white-space:pre-wrap">' . esc_html( $release['notes'] ) . '</pre>',
			),
		);
	}

	/**
	 * Drop the cached answer once a plugin update has run, so the row stops offering it.
	 *
	 * @param object $upgrader Upgrader instance.
	 * @param array  $extra    What it did.
	 * @return void
	 */
	public static function forget( $upgrader, $extra ) {
		if ( is_array( $extra ) && isset( $extra['type'] ) && 'plugin' === $extra['type'] ) {
			delete_site_transient( self::CACHE );
		}
	}

	/**
	 * A "Check for updates" link under the plugin's description.
	 *
	 * @param string[] $meta Links WordPress shows.
	 * @param string   $file Plugin file.
	 * @return string[]
	 */
	public static function row_meta( $meta, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $meta;
		}

		$meta[] = '<a href="' . esc_url( self::repo_url() . '/releases' ) . '">' . esc_html__( 'Releases', 'sticky-until' ) . '</a>';
		$meta[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::CHECK_ACTION ), self::CHECK_ACTION ) ) . '">' . esc_html__( 'Check for updates', 'sticky-until' ) . '</a>';

		return $meta;
	}

	/**
	 * Ask GitHub now, refresh WordPress's own update list, and go back to the Plugins screen.
	 *
	 * @return void
	 */
	public static function handle_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to update plugins on this site.', 'sticky-until' ), 403 );
		}

		check_admin_referer( self::CHECK_ACTION );

		self::release( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		wp_safe_redirect( add_query_arg( 'sticky_until_checked', '1', admin_url( 'plugins.php' ) ) );
		exit;
	}

	/**
	 * Say what the check found.
	 *
	 * @return void
	 */
	public static function notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( empty( $_GET['sticky_until_checked'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( self::status_text() ) . '</p></div>';
	}

	/**
	 * One sentence about the last check.
	 *
	 * @return string
	 */
	public static function status_text() {
		$cached = get_site_transient( self::CACHE );

		if ( ! is_array( $cached ) ) {
			return __( 'Sticky Until has not checked for a new release yet.', 'sticky-until' );
		}

		if ( empty( $cached['version'] ) ) {
			/* translators: %s: why the check failed. */
			return sprintf( __( 'Sticky Until could not check for a new release: %s.', 'sticky-until' ), $cached['reason'] );
		}

		if ( self::is_newer( $cached['version'], STICKY_UNTIL_VERSION ) ) {
			/* translators: 1: new version, 2: installed version. */
			return sprintf( __( 'Sticky Until %1$s is available (this site has %2$s).', 'sticky-until' ), $cached['version'], STICKY_UNTIL_VERSION );
		}

		/* translators: %s: installed version. */
		return sprintf( __( 'Sticky Until %s is the latest release.', 'sticky-until' ), STICKY_UNTIL_VERSION );
	}

	/**
	 * The latest release, or an empty array when there is none to be had.
	 *
	 * @param bool $force Ask GitHub even if an answer is cached.
	 * @return array { version, package, notes, published } or array().
	 */
	public static function release( $force = false ) {
		$cached = get_site_transient( self::CACHE );

		if ( ! $force && is_array( $cached ) ) {
			return empty( $cached['version'] ) ? array() : $cached;
		}

		$response = wp_remote_get(
			'https://api.' . self::HOST . '/repos/' . self::OWNER . '/' . self::REPO . '/releases/latest',
			array(
				'timeout'   => 10,
				'sslverify' => true,
				'headers'   => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => self::SLUG . '/' . STICKY_UNTIL_VERSION,
				),
			)
		);

		$release = self::parse( $response );

		if ( empty( $release ) ) {
			$stored = array(
				'reason'  => self::failure_reason( $response ),
				'checked' => time(),
			);
		} else {
			$stored            = $release;
			$stored['checked'] = time();
		}

		set_site_transient( self::CACHE, $stored, empty( $release ) ? self::FAILURE_TTL : self::CACHE_TTL );

		return $release;
	}

	/**
	 * Read a release out of GitHub's answer.
	 *
	 * @param mixed $response Result of wp_remote_get().
	 * @return array
	 */
	public static function parse( $response ) {
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['tag_name'] ) || ! empty( $body['draft'] ) || ! empty( $body['prerelease'] ) ) {
			return array();
		}

		$version = self::version_of( $body['tag_name'] );
		$package = self::package_in( isset( $body['assets'] ) ? $body['assets'] : array(), $version );

		// No zip of ours: GitHub's source archive unpacks into a folder named after the tag, which
		// WordPress would install next to this plugin instead of over it.
		if ( '' === $version || '' === $package ) {
			return array();
		}

		return array(
			'version'   => $version,
			'package'   => $package,
			'notes'     => isset( $body['body'] ) ? (string) $body['body'] : '',
			'published' => isset( $body['published_at'] ) ? (string) $body['published_at'] : '',
		);
	}

	/**
	 * Why a check found no release.
	 *
	 * @param mixed $response Result of wp_remote_get().
	 * @return string
	 */
	private static function failure_reason( $response ) {
		if ( is_wp_error( $response ) ) {
			return __( 'the site could not reach github.com', 'sticky-until' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 403 === $code || 429 === $code ) {
			return __( 'github.com refused the request, usually its hourly limit for this server\'s address', 'sticky-until' );
		}

		if ( 404 === $code ) {
			return __( 'the repository has no published release, or is not public', 'sticky-until' );
		}

		if ( 200 !== $code ) {
			/* translators: %d: HTTP status. */
			return sprintf( __( 'github.com answered %d', 'sticky-until' ), $code );
		}

		return __( 'the latest release has no sticky-until zip attached', 'sticky-until' );
	}

	/**
	 * The version a tag names: v1.2.3 or 1.2.3, digits and dots only.
	 *
	 * @param string $tag Tag name.
	 * @return string Empty when the tag is not a version.
	 */
	public static function version_of( $tag ) {
		$tag = trim( (string) $tag );

		if ( 0 === strpos( $tag, 'v' ) ) {
			$tag = substr( $tag, 1 );
		}

		return preg_match( '~^[0-9]+(\.[0-9]+){0,2}$~', $tag ) ? $tag : '';
	}

	/**
	 * The download URL of the one asset this plugin will install, or ''.
	 *
	 * Must be exactly https://github.com/advision-development/wp-sticky-until/releases/download/v<version>/sticky-until-<version>.zip
	 * for this release's version. Matching the whole URL, rather than a prefix, leaves no room
	 * for `..` segments (in any encoding), queries or another repository's release.
	 *
	 * @param array  $assets  The release's assets.
	 * @param string $version The release's version.
	 * @return string
	 */
	public static function package_in( $assets, $version ) {
		if ( ! is_array( $assets ) || '' === $version ) {
			return '';
		}

		$expected = self::repo_url() . '/releases/download/v' . $version . '/' . self::SLUG . '-' . $version . '.zip';

		foreach ( $assets as $asset ) {
			if ( is_array( $asset ) && isset( $asset['browser_download_url'] ) && $expected === $asset['browser_download_url'] ) {
				return $expected;
			}
		}

		return '';
	}

	/**
	 * Whether $remote is newer than $installed, both padded to three parts first
	 * (`version_compare( '1.2', '1.2.0' )` says less-than).
	 *
	 * @param string $remote    Release version.
	 * @param string $installed Installed version.
	 * @return bool
	 */
	public static function is_newer( $remote, $installed ) {
		$remote    = self::normalize( $remote );
		$installed = self::normalize( $installed );

		return '' !== $remote && '' !== $installed && version_compare( $remote, $installed, '>' );
	}

	/**
	 * A version padded to three parts, or '' when it is not one.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	public static function normalize( $version ) {
		$version = trim( (string) $version );

		if ( ! preg_match( '~^[0-9]+(\.[0-9]+){0,2}$~', $version ) ) {
			return '';
		}

		$parts = explode( '.', $version );

		while ( count( $parts ) < 3 ) {
			$parts[] = '0';
		}

		return implode( '.', $parts );
	}

	/**
	 * https://github.com/advision-development/wp-sticky-until
	 *
	 * @return string
	 */
	private static function repo_url() {
		return 'https://' . self::HOST . '/' . self::OWNER . '/' . self::REPO;
	}
}
