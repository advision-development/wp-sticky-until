# Sticky Until

A WordPress plugin that makes a post sticky for a number of hours, or until a time of day, and then unsticks it on its own. Nobody has to log in at night to take the morning's post off the top.

## What editors see

- **Post editor:** a **Sticky** panel in the post sidebar. Turn on **Sticky**, then choose **Unstick automatically**:
  - **Never, until someone unsticks it**: the usual WordPress behaviour.
  - **After a number of hours**: type a number, or click a shortcut (6 h, 12 h, 18 h, 24 h).
  - **At a time of day**: for example 23:00, in the site's time zone. That means the next 23:00: set at 22:00 it is an hour later, set at 23:30 it is tomorrow night.

  The panel says when the post will unstick ("Unsticks today, 11:00 pm (in 9 h 12 min)").
- **Classic editor:** posts built with Elementor, and types without the block editor, open in the classic editor. There the same choices are a **Sticky** row in the Publish box, next to Status and Visibility. For posts, its checkbox and WordPress's own "Stick this post to the front page" are the same setting.
- **Posts list:** after the title, where WordPress writes "— Sticky", it says when: "— Sticky until today, 11:00 pm". The same choices are in **Quick Edit**, shown once the post is set to sticky.
- **Admin bar:** on a post's page and its edit screen, a menu with the current state and one-click choices: *Sticky for 6/12/18/24 hours*, *Sticky until 11:59 pm*, *Sticky with no end*, *Unstick now*.

**The clock starts when the post is both sticky and published.** A draft set to "18 hours" the night before unsticks 18 hours after it goes out in the morning, not after it was written. A scheduled post starts its clock when it goes live. Saving the post again later does not restart the clock; choosing a new end does.

Who can use it: anyone who can edit the post and edit other people's posts of that type (Editors and Administrators by default), the same people WordPress lets make posts sticky.

## Settings

**Settings → Sticky Until**:

- **Post types**: Posts by default. Other public types can be switched on. For those types the plugin keeps WordPress's sticky flag (`is_sticky()`, the REST API's sticky list); whether the theme shows them first is up to the theme.
- **Hour choices**: the shortcuts in the editor and the admin bar. Default `6, 12, 18, 24`.
- **Time choices**: 24-hour times offered in the admin bar. Default `23:59`.

## How it unsticks

The end time is stored on the post (`_sticky_until`, Unix seconds). Three things make sure it ends on time:

1. A WP-Cron event at the end time unsticks the post.
2. An hourly sweep unsticks anything overdue, in case an event was missed.
3. Every read of the sticky list leaves out posts whose time has passed. A page built after the end time is right even if cron has not run yet.

When what is sticky changes, the plugin clears the WP Engine page cache once at the end of the request, because sticky posts appear on the home page and archives. Other caches can hook `sticky_until_purge`.

WP-Cron runs when the site gets uncached traffic. On a site with `DISABLE_WP_CRON`, make sure a real cron calls `wp-cron.php` at least every few minutes.

## Updates

Sticky Until updates itself from this repository's [GitHub releases](https://github.com/advision-development/wp-sticky-until/releases), like a plugin from wordpress.org:

- New releases show on **Plugins** and **Dashboard → Updates**, with **update now** and **View details** (the release notes). `wp plugin update sticky-until` works too.
- **Enable auto-updates** on the Plugins screen turns on unattended updates for this site; WordPress then installs new releases on its own, during its twice-daily update check. It is off until someone turns it on, and stays per site.
- **Check for updates**, under the plugin's description, asks GitHub straight away instead of waiting for WordPress's next check, and says what it found.

The site asks GitHub at most every 6 hours (every hour after a failed check), since GitHub allows 60 anonymous requests an hour per server address. It installs only `sticky-until-X.Y.Z.zip` from a published, non-prerelease `vX.Y.Z` release of this repository, newer than what is installed; any other download address is refused. Sites with `DISALLOW_FILE_MODS` or `AUTOMATIC_UPDATER_DISABLED` get no updates or no unattended ones, as WordPress decides.

The first install of 0.2.0 or later is by hand (the zip from the release); 0.1.0 did not know how to update itself.

## For developers

Filters:

| Filter | Default | |
| --- | --- | --- |
| `sticky_until_post_types` | the setting | Post types the plugin works on. |
| `sticky_until_can_manage` | edit post + edit others' posts | `( bool $allowed, WP_Post $post )` |
| `sticky_until_purge_host_cache` | `true` | `( bool $purge, int[] $ids )`. Return false to skip the WP Engine purge. |

Actions:

| Action | Arguments | When |
| --- | --- | --- |
| `sticky_until_started` | `$post_id, $until, $rule` | A post's clock started. |
| `sticky_until_expired` | `$post_id, $until` | A post unstuck itself. |
| `sticky_until_purge` | `int[] $ids` | What is sticky changed; clear your caches here. |

REST: enabled post types get a `sticky_until` field in the `edit` context. Write `{"mode":"hours","hours":18}`, `{"mode":"time","time":"23:00"}`, `{"mode":"none"}` or `{"mode":"keep"}`. For types other than `post`, which have no sticky field of their own, the write can also carry `"sticky": true|false`.

One WordPress quirk this plugin handles: when the classic editor, Quick Edit or the block editor's meta-box save goes through `edit_post()`, WordPress unsticks any post that did not send a `sticky` checkbox, and only posts have one. For other enabled types the plugin tells `edit_post()` to keep the item as it is.

## Development

```sh
docker compose -f dev/docker-compose.yml up -d
dev/setup.sh                       # WordPress at http://localhost:8095, admin/admin, editor/editor, author/author
docker compose -f dev/docker-compose.yml run --rm -T cli wp eval-file wp-content/plugins/sticky-until/tests/run.php
cd dev/ui && npm install && node ui.mjs     # browser tests: block editor, classic editor, Quick Edit, admin bar; uses the installed Google Chrome
docker compose -f dev/docker-compose.yml down -v
```

- `bin/check.sh` lints every PHP file on PHP 7.4 and 8.4, and `bin/test.sh` starts the dev stack and runs the integration tests. CI runs both on every push and pull request.
- `dev/e2e/update.sh` checks updating for real, on a second WordPress at http://localhost:8096: it installs the current build, serves a fake 9.9.9 release in place of GitHub, and checks that WordPress offers it, leaves it alone while auto-updates are off, installs it once they are on (and keeps the plugin active), and updates it by hand. `--down` removes that site afterwards.
- `bin/build-zip.sh` makes `dist/sticky-until-<version>.zip` and its `.sha256`, for **Plugins → Add New → Upload** or `wp plugin install <zip>`.

Requires WordPress 6.6 and PHP 7.4 or later. No build step: the editor script is plain JavaScript.

## Releasing

```sh
bin/bump.sh 0.3.0           # sets the version in the plugin header and STICKY_UNTIL_VERSION, adds a CHANGELOG.md heading
# write the CHANGELOG.md entry: it becomes the release notes and the "View details" text
git commit -am "Release 0.3.0" && git push
git tag v0.3.0 && git push origin v0.3.0
```

The tag starts `.github/workflows/release.yml`. It refuses unless the tag is `vX.Y.Z` on `main`, the plugin header and `STICKY_UNTIL_VERSION` both say X.Y.Z, and CHANGELOG.md has an entry for it; then it lints, runs the integration tests, builds the zip and checksum, and publishes the release. Sites see it within 6 hours (sooner with **Check for updates**), and sites with auto-updates on install it at WordPress's next update run.

Every site with auto-updates on installs whatever is released, so a release is a deploy. Two repository settings make that safer, and both are the owner's call: a tag ruleset that lets only maintainers push `v*` tags, and required reviewers on the `release` environment (**Settings → Environments**), so publishing waits for an approval.
