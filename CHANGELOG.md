# Changelog

## 0.2.2 (2026-12-18)

- Quick Edit shows the **Unstick** choices only while the post is set to sticky: after **Make this post sticky** is checked for posts, or the **Sticky** box for other post types. Unchecking hides them again.

## 0.2.1 (2026-12-18)

- Fix: the first time **Settings → Sticky Until** was saved on a site, it reported "Array" is not a number of hours / not a 24-hour time, and dropped the hour and time shortcuts. WordPress checks a brand-new setting twice, and the second check received the already-cleaned lists.

## 0.2.0 (2026-12-18)

- Updates from GitHub releases. WordPress now shows new Sticky Until releases on the Plugins and Updates screens like any other plugin, with **View details** release notes and a **Check for updates** link under the plugin's description.
- **Enable auto-updates** on the Plugins screen now works for Sticky Until: turn it on and WordPress installs new releases by itself, twice a day at most.
- Versioned releases: each `vX.Y.Z` tag on `main` builds `sticky-until-X.Y.Z.zip` and a `.sha256` checksum, and publishes them as a GitHub release.

## 0.1.0 (2026-12-18)

- First version: sticky for N hours or until a time of day, from the block editor, the classic editor, Quick Edit and the admin bar, for any enabled post type.
