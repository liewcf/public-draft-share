# Tasks

## Current Follow-Ups

- [ ] Optional cache integrations: consider Cloudflare and host-specific purge hooks behind explicit filters.
- [ ] For cache-dependent installations, verify disable, expiry and publish through the configured cache layer. Local tests check purge targets and hook dispatch only.
- [ ] CI/static-analysis improvements: consider PHPStan with a baseline, Composer cache in CI, and ESLint for `assets/admin.js`.
- [ ] Before a release, rerun the WP-CLI regression checks and test the exact release ZIP. Bump versions separately when preparing a release.

## Manual QA Checklist

- [ ] Save a draft, choose an expiry, click "Create Link", and open the generated URL in a logged-out/incognito window.
- [ ] Disable the link and confirm it renders the invalid/expired 404-style page.
- [ ] Verify expiry options: 1, 3, 7, 14, 30 days, and Never.
- [ ] Publish a post for the first time and confirm the link auto-disables and cache purge hooks run.
- [ ] When routing changes, check both pretty permalinks and plain permalink fallback.

## Recently Completed / Historical

- [x] 2026-12-12 fixed the audit findings in the working copy. Verified link storage, privacy headers, permissions, both editors, cache targets, 101-site cleanup and performance. Updated `Tested up to` to 7.2. Release preparation remains separate.

- [x] 2026-10-09 released 1.0.2: tag `v1.0.2`, GitHub release with `public-draft-share-1.0.2.zip` (SHA256 `75f592f2…5f1741`, installed and smoke-tested on WP 7.1.3 before tagging); OpenSpec change archived into `openspec/specs/share-link-access/`.

- [x] 2026-10-09 maintenance: patched dev lint dependencies (3 high Dependabot alerts), PHPCS runs clean on PHP 8.5, Plugin URI set to GitHub, Contributors set to `liewcf`, POT regenerated.

- [x] WordPress 7.0 compatibility smoke test in disposable Docker: activation, AJAX create/disable, expiry options, publish auto-disable, pretty permalink route, plain permalink fallback, targeted PHPCS, and clean post-check debug log.
- [x] Fixed Codex Security P2 token alias finding: non-canonical raw `pds_token` values are rejected before comparison while canonical tokens still validate.
- [x] Plain permalink fallback for `index.php?pds_post={id}&pds_token={token}`.
- [x] Localized admin JS labels and Clipboard API copy fallback.
- [x] Filterable expiry options and default expiry handling in PHP and JS.
- [x] `wp_head` noindex meta backup for PDS views.
- [x] CSP handling that preserves existing directives while adding `frame-ancestors`.
- [x] Scheduled cache purge on expiry and cache purge on disable/regenerate.
- [x] Capability, route-base, password-protected-post, and public-post-type filters/guards.
- [x] README filter documentation, permalink examples, admin docblock cleanup, and token-length clamp.
- [x] Project memory setup migrated the old root `TASKS.md` into this docs-based memory file.
