=== NeoCDN Media Offload ===
Contributors: neocdn
Tags: media, s3, cdn, offload, uploads
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Offload WordPress Media Library uploads to NeoCDN (S3 SigV4) and serve them from your CDN URL.

== Description ==

* Uploads original + image sizes to NeoCDN's S3 API (path-style, SigV4)
* Rewrites attachment / srcset URLs to your public CDN base path
* Rewrites media URLs baked into post_content to the CDN base active on the current request
* Optional delete of local `wp-content/uploads` files after success
* Optional `NEOCDN_*` constants in `wp-config.php` for secrets
* Automatic updates from GitHub Releases (plugin-update-checker)

Default key prefix `wp-content/uploads/` matches NeoCDN `strip_prefixes`.

== Installation ==

1. Upload the `neocdn-media-offload` folder into `wp-content/plugins/` (or install the release zip)
2. Activate **NeoCDN Media Offload**
3. Open **Media → NeoCDN Media Offload**, set endpoint / bucket / keys / CDN base
4. Click **Test connection**, then upload an image

== Frequently Asked Questions ==

= Do I need AWS SDK? =

No. The plugin ships a small SigV4 client using `wp_remote_request` (or curl when available).

= What about existing media? =

Enable **Rewrite all media URLs** after you have copied files to NeoCDN (manual or bulk). New uploads still use Enable offload + `_neocdn_offloaded`. Or set `NEOCDN_REWRITE_ALL` in wp-config.php.

= How do I update the plugin? =

Releases are published on GitHub. Once installed, the plugin checks GitHub Releases automatically and offers updates from the Plugins screen (via the bundled plugin-update-checker library).

= How do I serve different CDN bases per region? =

Set `NEOCDN_ALT_CDN_BASES` (comma-separated) in wp-config.php; URLs from those bases in stored content are rewritten to the base active on each request. Extend further with the `neocdn_media_offload_alternate_bases` filter.

== Changelog ==

= 1.0.0 =
* Initial release
* Uploads original and image sizes (plus `.webp` / `.avif` companions) to NeoCDN's S3 API (path-style, SigV4)
* Rewrites attachment, `image_src` and `srcset` URLs to the public CDN base
* Output filter rewrites media URLs stored in post content to the CDN base active on the current request
* Optional removal of local `wp-content/uploads` files after a successful offload
* Retry failed uploads from the Media Library
* `NEOCDN_*` constants in `wp-config.php` for connection settings and secrets
* Automatic updates from GitHub Releases via bundled plugin-update-checker 6.0
* `uninstall.php` removes the plugin option and post meta
* Translation template `languages/neocdn-media-offload.pot`
