=== Public Draft Share ===
Contributors: liewcf
Tags: preview, share, draft, link, private
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create secure, shareable links for viewing draft posts and pages without logging in.

== Description ==

Public Draft Share lets you generate a unique, unguessable URL to share a draft (or pending/future/private) post with anyone—no account required. You can set an optional expiry, revoke the link at any time, and the page is marked `noindex` to prevent search engines from indexing it.

Features:
* One‑click Create/Disable from the post editor
* Optional expiry (1, 3, 7, 14, 30 days, or never)
* Auto‑expires link when the post is published (with cache purge)
* No login required for viewers
* Noindex headers and meta to discourage indexing
* Works with posts, pages, and public custom post types

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/public-draft-share/`.
2. Activate the plugin through the “Plugins” screen in WordPress.
3. Save a draft post or page. In Public Draft Share, choose an expiry period and click “Create Link”.
4. Copy the link and share it privately. The deadline uses your site’s timezone.

== Frequently Asked Questions ==

= Can I revoke a link? =
Yes. Click “Disable” in the meta box. If WordPress cannot confirm removal, the link may still work. Reload the editor and try again.

= Does this affect SEO? =
The shared page sends `X-Robots-Tag: noindex, nofollow` headers to discourage indexing. Your theme renders the content.

= What happens on uninstall? =
Uninstall removes the plugin’s tokens, expiry dates, version history, scheduled purges and rewrite setting on every site. Deactivation keeps links for later reactivation.

== Screenshots ==
1. Meta box with create/disable controls

== Changelog ==

= 1.0.2 =
* Fix: Visitors with a valid share link now pass read-permission checks for the shared post, so themes and plugins that call `current_user_can( 'read_post' )` show it correctly.
* Fix: Share links stop working when the post is moved to the trash, and work again if it is restored.
* Fix: A custom `pds_route_base` no longer triggers a rewrite flush on every admin page load; slashes around the base are now trimmed.
* Fix: Disabling, regenerating, expiring, saving, and publishing now request cache purges for the original URL, the current version and up to 20 earlier versions.
* Dev: Tested up to WordPress 7.1. Updated dev lint tooling and regenerated the translation template.

= 1.0.1 =
* Dev: Verified compatibility with WordPress 7.0 in a disposable Docker smoke test.
* Dev: Removed GitHub Actions workflows; checks and release packaging are now run locally.
* Fix: Prevent creating share links for already-published posts (server guard).
* Change: Theme renders the preview; plugin handles access + headers. Removed bundled template.
* Fix: Rewrite rules self-heal on admin load if missing; avoids 404s until permalinks are flushed.
* Fix: Network uninstall removes post meta and per-site options across all sites.
* Dev: PHPCS/WPCS compliance, docblocks, and i18n sweep (updated POT).
* UI: Removed unused “Regenerate” action; clarified readme.

= 1.0.0 =
* Initial release.
