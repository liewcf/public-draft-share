# Project Context

## Overview

- Project purpose: Public Draft Share is a WordPress plugin that creates secure, revocable public links for unpublished posts/pages so reviewers can view drafts without logging in.
- Primary users: WordPress site editors/admins who need to share drafts externally.
- The last release is 1.0.2. The working copy includes unreleased fixes and passed local testing on WordPress 7.2. The plugin header, `PDS_VERSION` and stable tag still identify 1.0.2.

## Architecture

- `public-draft-share.php` bootstraps constants, loads translations, registers `PDS\Core` and `PDS\Admin`, and flushes rewrite rules on activation/deactivation.
- `includes/class-pds-core.php` owns token generation, `/pds/{post_id}/{token}` and plain-permalink routing, request validation, query shaping, temporary `read_post` access, no-cache/noindex/security headers, cache purges, expiry cleanup, and auto-disable on first publish.
- `includes/class-pds-admin.php` owns the editor meta box, localized jQuery admin script data, AJAX create/disable handlers, expiry options, capability checks, and admin UI rendering.
- `assets/admin.js` updates the meta box with jQuery, calls `wp_ajax_pds_generate` / `wp_ajax_pds_disable`, and copies links using Clipboard API with `execCommand` fallback.
- `uninstall.php` deletes `_pds_token`, `_pds_expires`, `_pds_versions`, `pds_rewrite_version` and scheduled purge jobs on every site in batches of 100.

## Share Link Access Rules

These are security rules. Changing them needs a dated entry in `docs/DECISIONS.md` first.

- **Editor access.** The default is `edit_post`. The existing `pds_can_share_post` filter makes the final decision for displaying links and controls and for authenticated AJAX changes. Creation requires an eligible saved post. Password-protected posts need the `pds_allow_passworded` opt-in. The normal WordPress password form still applies.
- **Deadlines.** Only an explicit zero means Never. A missing, malformed or elapsed deadline denies access. An old token must be gone before its expiry can change. Storage failure can mean the old link still works or a replacement was never issued. Return an error, reload and retry.
- **Stored links.** New `_pds_token` values bind the private token to its deadline. The deadline must match `_pds_expires`. Existing bare tokens keep their original explicit deadlines. Use `Core::get_share_url()` to build URLs. After a failed purge cancellation, a retry marker in `_pds_expires` identifies the retired job without retaining another copy of the URL.
- **Read access only.** On a request with a valid, unexpired share link, read checks for the shared post pass: `read_post`, `read_page`, and the post type's renamed read capability. `grant_read_cap()` grants the basic capabilities `map_meta_cap()` requires for that one check.
  - It never grants `do_not_allow`.
  - It never affects non-read checks: `edit_post` stays false for an anonymous viewer.
  - It never affects checks for any other post.
- **Post eligibility.** Require a public post type, a registered status and a saved post. Exclude attachments and deny links in `trash`, `auto-draft` or `inherit`. Restoring a post restores a link only if it is still valid. Custom editorial statuses work. Publishing revokes the link unless a site opts out with `pds_auto_expire_on_publish`. Editors cannot create a new link for published content.
- History: originally written as an OpenSpec spec (`share-link-access`, 2026-10-09). The full proposal, design notes, and scenarios are in git history at commit `ef29236` under `openspec/`.

## Development Workflow

- Package manager: Composer for development tooling only.
- Lint command: `composer run lint` or `phpcs -s --standard=phpcs.xml.dist .`
- Auto-fix command: `composer run fix` or `phpcbf --standard=phpcs.xml.dist .`
- POT command: `wp i18n make-pot . languages/public-draft-share.pot`
- Run locally: copy the repo folder to `wp-content/plugins/public-draft-share/`, then activate in WP Admin or with `wp plugin activate public-draft-share`.
- Package command: `git archive --format=zip --prefix=public-draft-share/ -o public-draft-share-1.0.2.zip v1.0.2` (run against the release tag; `.gitattributes` `export-ignore` keeps dev files and `docs/` out; the prefix gives WordPress the correct plugin folder).
- On an isolated local install with external integrations disconnected, run `PDS_TEST=1 wp eval-file wp-content/plugins/public-draft-share/tests/regression.php` from the WordPress root. See `README.md`. Repeat the editor, HTTP and multisite checks separately.
- Compatibility check: on 2026-05-26, version 1.0.1 passed a disposable Docker smoke test on WordPress 7.0 with PHP 8.3 and MySQL 8.4. On 2026-10-09, the 1.0.2 code passed Docker QA on WordPress 7.1.3 with PHP 8.3 and MySQL 8.4 (19 regression + 20 follow-up checks).
- On 2026-12-12, the corrected source passed the editor and HTTP checks on WordPress 7.2 with PHP 7.4, 8.4 and 8.6 and on 7.1.3 with PHP 8.4. The WP-CLI suite and both permalink header checks also passed on 5.8, 6.0 and 6.1 with PHP 7.4. See `docs/CHANGELOG_WORK.md` for scope and limits.

## Manual QA

- Save a draft, choose an expiry, click "Create Link", and open the generated URL logged out or in an incognito window.
- Disable the link and confirm it renders the plugin's invalid/expired 404-style page.
- Check expiry choices: 1, 3, 7, 14, 30 days, and Never.
- Publish a post for the first time and confirm the share link auto-disables and cache purge hooks run.
- Verify both pretty permalink URLs and plain permalink fallback URLs when changing routing behavior.

## Coding Conventions

- PHP targets WordPress 5.8+ and PHP 7.4+.
- Follow WordPress-Core/Docs/Extra rules from `phpcs.xml.dist`; PHP uses WPCS tab indentation.
- Use namespace `PDS\`; new classes should follow `class-pds-*.php`.
- Prefix plugin hooks/functions with `pds_`; constants use `PDS_*`.
- JS/CSS are admin-only assets; JS uses jQuery and 2-space indentation.
- Use WordPress escaping, sanitization, nonce, capability, post meta, cron, rewrite, and i18n APIs.

## Constraints

- Do not log or publicly paste share tokens/share URLs; links are sensitive even though `noindex` headers/meta are emitted.
- Preserve active-theme rendering for valid public draft views; the plugin controls access, headers, and error rendering.
- Keep changes surgical and WordPress-compatible; do not introduce a build pipeline unless required.
- Security or behavior changes need a dated entry in `docs/DECISIONS.md` (what changes and why) before they are merged. Plain bug fixes that restore intended behavior, and small docs/config updates, don't.
- Release version bumps must update the plugin header `Version:`, `PDS_VERSION`, and `readme.txt` Stable tag together, preferably in a separate commit.
- If caches are sticky, the documented opt-in is `add_filter( 'pds_aggressive_cache_flush', '__return_true' );`.
- Root `AGENTS.md` is the short instruction file; durable repo memory lives in `docs/PROJECT_CONTEXT.md`, `docs/DECISIONS.md`, `docs/TASKS.md`, and `docs/CHANGELOG_WORK.md`.
