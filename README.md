# NeoCDN Media Offload

![CI](https://github.com/pcmehrdad/neocdn-media-offload/actions/workflows/ci.yml/badge.svg)
![Release](https://github.com/pcmehrdad/neocdn-media-offload/actions/workflows/release.yml/badge.svg)
[![License: GPL v2](https://img.shields.io/badge/License-GPL%20v2-blue.svg)](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html)
![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4)

Offload the WordPress Media Library to [NeoCDN](https://github.com/pcmehrdad/neo-cdn) — an S3-compatible API (SigV4, path-style) — and serve every media URL from your public CDN base.

- Uploads originals + generated image sizes (+ WebP/AVIF optimizer companions) to NeoCDN's S3 API
- Rewrites attachment, `srcset` and `wp_get_attachment_image_src` URLs to your CDN base
- Rewrites media URLs **baked into `post_content`** to the CDN base active on the current request
- Optionally deletes local files from `wp-content/uploads` after successful offload
- Keeps filenames unique even when local copies are gone (no CDN object overwrite)
- Automatic updates from GitHub Releases

## Install from zip

1. Download the latest `neocdn-media-offload.zip` from [Releases](https://github.com/pcmehrdad/neocdn-media-offload/releases)
2. WP admin → **Plugins → Add New → Upload Plugin** → activate
3. **Media → NeoCDN Media Offload** → set endpoint / bucket / keys / CDN base
4. **Save & Test connection** (runs S3 HeadBucket), then upload an image

## Settings

| Field | Example |
|-------|---------|
| S3 API endpoint | `http://127.0.0.1:4101` (dev) / `http://127.0.0.1:4001` (prod) |
| Region | `us-east-1` |
| Bucket | `mybucket` |
| Access / secret | NeoCDN S3 credentials |
| Public CDN base | `https://cdn.example.com/myfiles/` |
| S3 key prefix | `wp-content/uploads/` (matches NeoCDN `strip_prefixes`) |

## wp-config.php constants (optional)

```php
// Lock secrets / prod values (override admin UI).
define( 'NEOCDN_ENDPOINT', 'http://127.0.0.1:4001' );
define( 'NEOCDN_REGION', 'us-east-1' );
define( 'NEOCDN_BUCKET', 'mybucket' );
define( 'NEOCDN_ACCESS_KEY', '...' );
define( 'NEOCDN_SECRET_KEY', '...' );
define( 'NEOCDN_CDN_BASE', 'https://cdn.example.com/myfiles/' );
define( 'NEOCDN_OBJECT_PREFIX', 'wp-content/uploads/' );
define( 'NEOCDN_REMOVE_LOCAL', true );
define( 'NEOCDN_ENABLED', true );
define( 'NEOCDN_REWRITE_ALL', true ); // after manual migrate: all attachment URLs → CDN base

// Alternate media CDN base(s) baked into older post_content — comma-separated.
define( 'NEOCDN_ALT_CDN_BASES', 'https://cdn-eu.example.com/myfiles/,https://cdn-alt.example.com/myfiles/' );

// Hostnames whose uploads URLs may appear in stored content — comma-separated.
define( 'NEOCDN_KNOWN_MEDIA_HOSTS', 'www.example.com,alt.example.com' );
```

### Multi-region / alternate base rewriting

`post_content` stores literal `<img src>` URLs, so a post authored while one CDN base was active keeps that base for every visitor — the attachment-URL filters never see raw HTML.

An output filter (`the_content`, `the_excerpt`, `post_thumbnail_html`, `widget_block_content`, priority 999) rewrites known media bases to the CDN base active on the current request:

- Bases listed in `NEOCDN_ALT_CDN_BASES` are always rewritten to the active base.
- Local uploads URLs (`…/wp-content/uploads/…`) are rewritten on every known host — the current request's uploads baseurl plus the hosts in `NEOCDN_KNOWN_MEDIA_HOSTS` — since content keeps the host that was active at authoring time. NeoCDN strips `wp-content/uploads/`, so `{uploads base}2026/07/x.webp` maps directly to `{cdn base}2026/07/x.webp`. Assumes the referenced files exist on the CDN (true when offload was enabled when they were uploaded).
- Extend or replace the lists programmatically with the `neocdn_media_offload_alternate_bases` and `neocdn_media_offload_known_media_hosts` filters.

**Caching caveat:** any full-page cache must vary on whatever request signal selects the CDN base, otherwise visitors can receive cached HTML pointing at the wrong base — same constraint as any per-request base selection.

## Updates

The plugin bundles [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker) (v6.0) pointed at this repo's GitHub **Releases**. Each tagged release (`v*`) attaches a zip built by CI; installed copies see the update in **Dashboard → Updates** / the Plugins screen.

## Filters

| Filter | Purpose |
|--------|---------|
| `neocdn_media_offload_alternate_bases` | Add/replace alternate media base URLs rewritten in content |
| `neocdn_media_offload_known_media_hosts` | Add/replace hostnames matched for stored uploads URLs |
| `neocdn_media_offload_content_url_bases` | Final override of the full base list in content rewriting |
| `neocdn_media_offload_companion_suffixes` | Optimizer companion suffixes offloaded alongside originals (default `.webp`, `.avif`) |

## Development

```bash
composer install        # dev deps (WPCS)
composer lint           # phpcs with WordPress standards
```

CI (`.github/workflows/ci.yml`) runs `php -l` on PHP 8.2 (the minimum supported version), phpcs (WPCS + PHPCompatibilityWP) and the [WordPress Plugin Check](https://github.com/WordPress/plugin-check-action) on every push/PR. Tagging `v*` triggers `.github/workflows/release.yml`, which verifies tag/header/readme version agreement and publishes a clean zip.

## Uninstall

`uninstall.php` removes the plugin option (`neocdn_media_offload_settings`) and its post meta (`_neocdn_offloaded`, `_neocdn_keys`, `_neocdn_error`). Objects already on NeoCDN are not deleted by uninstall.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
