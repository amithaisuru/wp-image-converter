=== WebP Migrator ===
Contributors: webpmigrator
Tags: webp, images, media library, convert, optimization
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts every Media Library JPEG, PNG and GIF to WebP in place, rewrites all references in the database, clears caches, verifies the result and keeps the originals in a restorable Trash.

== Description ==

WebP Migrator converts images **in place**: every attachment keeps its ID, so featured images, logos, site icons, ACF fields, WooCommerce galleries, block and Elementor image IDs and `wp-image-N` classes keep working. Only URL and path references are rewritten.

= How a migration runs =

1. **Environment check** – blocks the run if no WebP engine is available, uploads are not writable, the trash cannot be created or another run is active. You must confirm you have a backup.
2. **Scan** – finds every JPEG, PNG and GIF attachment.
3. **Convert** – writes `photo.webp` next to `photo.jpg` for the original, the `-scaled` file, every sub-size, edited versions and image-editor backups (1:1, sizes are never regenerated), validates each file and switches the attachment record. Content still points to the originals, which still exist.
4. **Preview** – a dry run with counts per table and column.
5. **Replace** – rewrites references in every table with the site prefix, with compare-and-swap writes.
6. **Clear caches** – Elementor, Divi, Beaver Builder, WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, WP Fastest Cache, Autoptimize, SiteGround and the object cache.
7. **Verify** – rescans the database, reports theme/plugin files that mention old paths (never edits them) and optionally orphaned files.
8. **Move to Trash** – only after you click, only for verified images (or images you force-select).

Restore from the Trash is a full rollback: originals go back, references are reverted, the attachment record is restored from its snapshot and the WebP files are deleted.

= Processing =

Runs in small, resumable batches via WP-Cron, via progress requests while the admin page is open, and via WP-CLI. Each batch has a time and memory budget; a database lock ensures one process at a time. Runs can be paused, resumed and cancelled.

= WP-CLI =

    wp webp-migrator check
    wp webp-migrator start [--auto] [--yes]
    wp webp-migrator run [--continue]
    wp webp-migrator status
    wp webp-migrator pause | resume | cancel
    wp webp-migrator continue
    wp webp-migrator trash [--yes]
    wp webp-migrator finish
    wp webp-migrator rollback <attachment-id>...

= nginx =

Pass missing image requests to WordPress so the redirect safety net works, and deny the trash folder. The Settings page shows both snippets with your exact paths, for example:

    location ~* ^/wp-content/uploads/.+\.(?:jpe?g|png|gif)$ {
        try_files $uri /index.php?$args;
    }

    location ^~ /wp-content/uploads/wpmig-trash-xxxxxxxxxxxxxxxx/ {
        deny all;
        return 404;
    }

= Security =

* Every page, REST route, form handler and action checks the `wpmig_manage` capability (granted to administrators); every state-changing request has a nonce; destructive actions need `DELETE` typed.
* Requests reference images by numeric ID only. File operations go through a single path guard that only builds paths from the uploads/trash base plus a stored relative path, rejects `..`, null bytes, stream wrappers and symlinks, and checks containment with `realpath()`.
* Scanned data is never unserialized: a tokenizer rewrites serialized strings and recomputes their lengths. JSON is never decoded and re-encoded.
* No external HTTP requests, no shell execution, no absolute server paths in the UI or API.

== Frequently Asked Questions ==

= What is never changed? =

`wp_posts.guid`, `post_name`, `post_modified`, titles, alt texts, captions, the attachment ID, the plugin's own tables, theme and plugin files, base64/compressed data and custom-serialized (`C:`) objects. The last ones are reported instead.

= What about URLs on other domains? =

Only URLs on this site's host (with and without `www`) or on hosts you add to the allowlist are rewritten. Others are left unchanged and listed in Reports.

= What happens on uninstall? =

Tables and settings are removed only if "Delete data on uninstall" is enabled; the trash folder only if "Delete Trash on uninstall" is enabled. Converted images and updated references are never reverted.

== Changelog ==

= 1.0.1 =
* Every converted image is now decoded and compared with its original before it is used. Fixes damaged WebP files (correct top, noise or green bands below) when ImageMagick stopped decoding part-way, e.g. on a full server temp disk; such files are re-encoded with GD or the original is kept.
* New WP-CLI command `wp webp-migrator check-images` lists already converted images whose WebP does not match the original.
* Security: nested serialized data is limited to 8 levels; SHA-256 path hashes.

= 1.0.0 =
* First release.
