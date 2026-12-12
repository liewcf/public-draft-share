![Public Draft Share banner](assets/banner-772x250.png)

# Public Draft Share

Create secure, shareable links so anyone can view a draft post or page without logging in. Links can expire automatically, be revoked at any time, and send noindex headers to discourage search indexing. Your active theme renders each preview.

## Features

- One‑click Create/Disable controls in the post editor
- Optional expiry: 1, 3, 7, 14, 30 days, or Never
- Auto‑disables the link on first publish (and purges caches)
- No login required for viewers; permission granted only to the shared post
- Sends strong no‑cache and `X‑Robots‑Tag: noindex, nofollow`
- Works with posts, pages, and public custom post types

## Requirements

- WordPress 5.8+
- PHP 7.4+

Tested up to WordPress 7.2. Local tests covered WordPress 7.2 on PHP 7.4, 8.4 and 8.6, and WordPress 7.1.3 on PHP 8.4. See `readme.txt` for WordPress.org metadata.

## Installation

1. Copy this folder to `wp-content/plugins/public-draft-share/`.
2. Activate via WP Admin → Plugins, or with WP‑CLI:

```bash
wp plugin activate public-draft-share
```

## Usage

- Open any draft (or pending/future/private) post in the editor.
- Save your draft. In **Public Draft Share**, choose an expiry period and click **Create Link**. The editor shows the deadline in the site’s timezone.
- Copy the generated URL and open it in an incognito/logged‑out window.
- Click **Disable** to revoke access. If WordPress cannot confirm removal, the old link may still work. Reload the editor and retry.
- Publishing the post for the first time auto‑disables the link and purges caches.

## How It Works

- Adds a pretty permalink route: `/pds/{post_id}/{token}` (or query-style for plain permalinks).
- Valid tokens temporarily grant `read_post` for that specific post.
- Shapes the main query to load the target post; your theme renders it.
- Invalid/expired links render a minimal 404‑style page with noindex headers.

The plugin uses your site’s permalink settings. Treat both pretty and plain links as private. Anyone with a working link can open the preview.

### Upgrading and rolling back

Existing links keep their deadlines. Version 1.0.3 stores each new token with its deadline. If you roll back to 1.0.2, links created in 1.0.3 return 404. Restoring 1.0.3 makes those links work again if they’re still valid. Integrations should use `PDS\Core::instance()->get_share_url( $post_id )` to retrieve a link. The raw metadata is internal.

## Available Filters

### Expiry Configuration

**`pds_expiry_days_options`**  
Supply whole numbers of days. Include zero only if editors should be able to select **Never**.

```php
// Example: Add 60-day option and remove 14-day option
add_filter( 'pds_expiry_days_options', function ( $days ) {
    return array( 1, 3, 7, 30, 60, 0 ); // 0 = Never
} );
```

**`pds_default_expiry_days`**  
Set the default expiry period (in days).

```php
// Default to 30 days instead of 7
add_filter( 'pds_default_expiry_days', function ( $default ) {
    return 30;
} );
```

### Access Control

**`pds_can_share_post`**  
The default is `edit_post`. This filter makes the final sharing decision for the post. Returning `false` hides existing links and sharing controls in both editors and blocks creating or disabling links via AJAX.

```php
// Example: Only allow admins to share drafts
add_filter( 'pds_can_share_post', function ( $can, $post_id ) {
    return $can && current_user_can( 'manage_options' );
}, 10, 2 );
```

**`pds_allow_passworded`**  
Allow links for password-protected posts. WordPress still asks visitors for the post password.

```php
// Enable sharing of password-protected posts
add_filter( 'pds_allow_passworded', '__return_true' );
```

### URL & Routing

**`pds_route_base`**  
Customize the URL route base (default: `pds`).

```php
// Change route from /pds/ to /preview/
add_filter( 'pds_route_base', function ( $base ) {
    return 'preview';
} );
```

Before changing routes, clear cached previews on the old paths, especially for **Never** links. These have no scheduled purge. After changing the route base, save **Settings → Permalinks** or run `wp rewrite flush`.

### Security

**`pds_strict_csp`**  
Add a Content Security Policy that blocks scripts on shared views. The plugin preserves enforced policies and framing rules already set by PHP. Check the final response if a proxy or CDN changes headers later.

```php
// Enable strict CSP to reduce XSS risk
add_filter( 'pds_strict_csp', '__return_true' );
```

### Publishing Behavior

**`pds_auto_expire_on_publish`**  
Control whether links auto-disable when a post is first published.

```php
// Keep links active after publishing
add_filter( 'pds_auto_expire_on_publish', '__return_false' );
```

### Caching

**`pds_aggressive_cache_flush`**  
Enable aggressive cache flushing for stubborn caching setups.

```php
// Aggressively flush all caches when links change
add_filter( 'pds_aggressive_cache_flush', '__return_true' );
```

## Actions

**`pds_purge_expired_url`**  
Runs when a scheduled purge is due. Its first argument is a private URL. Keep it out of logs, analytics and notifications. Use the second argument for the post ID.

## Project Structure

- `public-draft-share.php` — Plugin bootstrap, constants, hooks.
- `includes/` — PHP classes: `PDS\\Core`, `PDS\\Admin`.
- `assets/` — Admin CSS/JS and WordPress.org banner/icon assets.
- `languages/public-draft-share.pot` — Translation template.
- `uninstall.php` — Removes share data and pending purge events on each site.
- `phpcs.xml.dist` — WordPress Coding Standards ruleset.
- `readme.txt` — WordPress.org readme metadata.

## Development

This repository does not include GitHub Actions workflows. Run checks and release packaging locally.

- Lint PHP

```bash
phpcs -s --standard=phpcs.xml.dist .
```

- Auto‑fix

```bash
phpcbf --standard=phpcs.xml.dist .
```

- Update POT (requires WP‑CLI)

```bash
wp i18n make-pot . languages/public-draft-share.pot
```

- Run locally

  - Place the folder in `wp-content/plugins/public-draft-share/`.
  - Activate via WP Admin or `wp plugin activate public-draft-share`.

- Run the regression checks on a disposable WordPress installation with the plugin active and `WP_ENVIRONMENT_TYPE` set to `local`. Run this from the installation root. The checks create a temporary scheduled post, simulate storage errors, exercise purge hooks and delete the fixture. Disconnect external integrations first.

```bash
PDS_TEST=1 wp eval-file wp-content/plugins/public-draft-share/tests/regression.php
```

- Package ZIP from a release tag (adjust version as needed). `.gitattributes` `export-ignore` rules keep dev files out, and the `public-draft-share/` prefix makes WordPress install it into the right plugin folder.

```bash
git archive --format=zip --prefix=public-draft-share/ -o public-draft-share-1.0.3.zip v1.0.3
```

### Coding Style & Conventions

- PHP: WordPress‑Core/Docs/Extra per `phpcs.xml.dist`; target PHP 7.4+.
- Namespaces: `PDS\\` (e.g., `PDS\\Core`). New files follow `class-pds-*.php`.
- Prefixes: actions/filters/functions start with `pds_`; constants `PDS_*`.
- JS/CSS: 2‑space indent for `.js`. Admin JS assumes jQuery.

## Manual QA Checklist

- Save a draft, choose an expiry, click **Create Link** and open the copied link while logged out.
- Click “Disable” → link should render the plugin’s invalid/expired message.
- Verify expiry options (1/3/7/14/30 days, Never) behave as expected.
- Publish the post for the first time → link auto‑disables and caches are purged.

## Caching & Configuration

The plugin asks supported caches to purge a preview when you save, disable or replace its link, or publish the post. It targets the unversioned URL, the current version and up to 20 remembered versions. Timed links also schedule a purge at expiry. Access ends at the deadline even if WP-Cron runs late.

For advanced configuration, see the [Available Filters](#available-filters) section above.

## Security Notes

- Do not log tokens or paste share URLs in public threads.
- Links are shareable but sensitive; treat them like private URLs.

## Contributing

- Commits: Conventional Commits (e.g., `feat(admin-ui): …`, `fix(routing): …`).
- PRs: Include summary, rationale, test steps, and screenshots/GIFs for UI changes. Link issues.
- Releases: bump the `Version:` header, `PDS_VERSION`, and `readme.txt` Stable tag in a dedicated commit, then build and publish the ZIP manually.

## Uninstall

Uninstall removes share data, scheduled purges and the rewrite setting on each site. Deactivation keeps links for reactivation. See `uninstall.php` for details.

## License

GPL‑2.0‑or‑later. See `license.txt`.
