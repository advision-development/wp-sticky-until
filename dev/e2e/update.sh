#!/bin/sh
# End-to-end: install the current build, publish a fake 9.9.9 "release" through a stand-in for
# GitHub, and check that WordPress offers it, leaves it alone while auto-updates are off,
# installs it once they are on, and that a manual update works too.
#   dev/e2e/update.sh          # leaves the site running at http://localhost:8096
#   dev/e2e/update.sh --down   # and removes it afterwards
set -e
cd "$(dirname "$0")"
root=../..
"$root/bin/build-zip.sh" >/dev/null
version=$(sed -n 's/^ \* Version: *//p' "$root/sticky-until.php")

# The fake next release: the same plugin, saying 9.9.9.
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
(cd "$stage" && unzip -q "$OLDPWD/$root/dist/sticky-until-$version.zip")
sed -i.bak -e "s/^\( \* Version: *\).*/\19.9.9/" -e "s/'STICKY_UNTIL_VERSION', '[^']*'/'STICKY_UNTIL_VERSION', '9.9.9'/" "$stage/sticky-until/sticky-until.php"
rm "$stage/sticky-until/sticky-until.php.bak"
mkdir -p "$root/dist/e2e"
rm -f "$root/dist/e2e/sticky-until-9.9.9.zip"
(cd "$stage" && zip -qr - sticky-until) > "$root/dist/e2e/sticky-until-9.9.9.zip"

docker compose up -d --quiet-pull
wp() { docker compose run --rm -T cli wp "$@"; }
until wp db check >/dev/null 2>&1; do sleep 2; done
wp core is-installed 2>/dev/null || wp core install --url=http://localhost:8096 --title="Sticky Until updates" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email >/dev/null

docker compose exec -T wp sh -c 'mkdir -p /var/www/html/wp-content/mu-plugins && cat > /var/www/html/wp-content/mu-plugins/fake-github.php && chown -R www-data:www-data /var/www/html/wp-content/mu-plugins' <<'P'
<?php
// Stand-ins for GitHub (one release, 9.9.9) and wordpress.org (nothing to update).
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$ok = function ( $body ) {
		return array( 'headers' => array(), 'body' => $body, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	$dl = 'https://github.com/advision-development/wp-sticky-until/releases/download/v9.9.9/sticky-until-9.9.9.zip';
	if ( 'https://api.github.com/repos/advision-development/wp-sticky-until/releases/latest' === $url ) {
		return $ok( wp_json_encode( array(
			'tag_name' => 'v9.9.9', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-12-18T12:00:00Z',
			'body' => "- The fake release dev/e2e/update.sh publishes.",
			'assets' => array( array( 'name' => 'sticky-until-9.9.9.zip', 'browser_download_url' => $dl ) ),
		) ) );
	}
	if ( $dl === $url ) {
		copy( '/src/dist/e2e/sticky-until-9.9.9.zip', $args['filename'] );
		return array_merge( $ok( '' ), array( 'filename' => $args['filename'] ) );
	}
	if ( false !== strpos( $url, 'api.wordpress.org/plugins/update-check/' ) ) {
		return $ok( '{"plugins":[],"translations":[],"no_update":[]}' );
	}
	if ( false !== strpos( $url, 'api.wordpress.org/themes/update-check/' ) ) {
		return $ok( '{"themes":[],"translations":[],"no_update":[]}' );
	}
	if ( false !== strpos( $url, 'api.wordpress.org/' ) ) {
		return $ok( '{}' );
	}
	// After an auto-update WordPress loads the site once to check the new code does not crash
	// it, and rolls back if it cannot. From the wp-cli container the site is at http://wp.
	if ( 0 === strpos( $url, 'http://localhost:8096/' ) ) {
		$args['headers']['Host'] = 'localhost:8096';
		return wp_remote_request( 'http://wp/' . substr( $url, strlen( 'http://localhost:8096/' ) ), $args );
	}
	return $pre;
}, 10, 3 );
// Another plugin's updater that answers for every github.com plugin, as Author Bio 1.7.1 does.
add_filter( 'update_plugins_github.com', function () {
	return array( 'version' => '1.7.1', 'package' => 'https://github.com/advision-development/author-bio/releases/download/v1.7.1/author-bio-1.7.1.zip' );
}, 10, 3 );
add_filter( 'auto_update_core', '__return_false' );
add_filter( 'auto_update_theme', '__return_false' );
add_filter( 'auto_update_translation', '__return_false' );
P

fail=0
expect() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected $2, got $3"; fail=1; fi; }
installed() { wp plugin get sticky-until --field=version; }
fresh() {
	wp plugin install "/src/dist/sticky-until-$version.zip" --force --activate >/dev/null 2>&1
	wp transient delete sticky_until_release --network >/dev/null 2>&1 || true
	wp transient delete update_plugins --network >/dev/null 2>&1 || true
	wp eval 'wp_update_plugins();'
}

fresh
expect "installed from the zip" "$version" "$(installed)"
expect "update offered, despite another plugin's updater" "9.9.9" "$(wp plugin list --name=sticky-until --field=update_version)"

wp plugin auto-updates disable sticky-until >/dev/null 2>&1 || true
wp eval 'define( "DOING_CRON", true ); delete_option( "auto_updater.lock" ); wp_maybe_auto_update();'
expect "auto-updates off: left alone" "$version" "$(installed)"

# As WP-Cron runs it: outside cron WordPress deactivates a plugin while updating it.
wp plugin auto-updates enable sticky-until >/dev/null
wp eval 'define( "DOING_CRON", true ); delete_option( "auto_updater.lock" ); wp_maybe_auto_update();'
expect "auto-updates on: updated by WordPress" "9.9.9" "$(installed)"
expect "still active after the update" "active" "$(wp plugin get sticky-until --field=status)"
expect "nothing more offered" "" "$(wp plugin list --name=sticky-until --field=update_version)"

wp plugin auto-updates disable sticky-until >/dev/null
fresh
wp plugin update sticky-until >/dev/null
expect "manual update" "9.9.9" "$(installed)"

# Back to the current build, with the update on offer, for a look at the Plugins screen.
fresh
echo "Plugins screen: http://localhost:8096/wp-admin/plugins.php (admin / admin)"
[ "$1" = "--down" ] && docker compose down -v
exit $fail
