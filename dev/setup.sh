#!/bin/sh
# Install WordPress in the dev stack, with a custom post type to test other types on.
set -e
cd "$(dirname "$0")"
wp() { docker compose run --rm -T cli wp "$@"; }
until wp db check >/dev/null 2>&1; do sleep 2; done
wp core is-installed 2>/dev/null || wp core install --url=http://localhost:8095 --title="Sticky Until dev" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
wp option update timezone_string America/New_York
wp option update time_format "g:i a"
wp user get editor >/dev/null 2>&1 || wp user create editor editor@example.com --role=editor --user_pass=editor
wp user get author >/dev/null 2>&1 || wp user create author author@example.com --role=author --user_pass=author
wp rewrite structure '/%postname%/' --hard
docker compose exec -T wp sh -c 'mkdir -p /var/www/html/wp-content/mu-plugins && cat > /var/www/html/wp-content/mu-plugins/news-type.php && chown -R www-data:www-data /var/www/html/wp-content/mu-plugins' <<'P'
<?php
add_action( 'init', function () {
	register_post_type( 'news', array( 'public' => true, 'label' => 'News', 'show_in_rest' => true, 'supports' => array( 'title', 'editor' ) ) );
} );
// Posts with this meta open in the classic editor, as Elementor-built posts do.
add_filter( 'use_block_editor_for_post', function ( $use, $post ) {
	return get_post_meta( $post->ID, '_dev_classic', true ) ? false : $use;
}, 10, 2 );
P
wp plugin activate sticky-until
wp option update sticky_until_settings '{"post_types":["post","news"],"hours":[6,12,18,24],"times":["23:00","23:59"]}' --format=json
echo "Ready: http://localhost:8095/wp-admin (admin / admin, editor / editor, author / author)"
