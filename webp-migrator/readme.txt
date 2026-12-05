=== WebP Migrator ===
Contributors: webpmigrator
Tags: webp, images, media library, convert, optimization
Requires at least: 6.4
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.2.1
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

= Media usage =

WebP Migrator > Media usage finds out which images are used on the site, and where. The scan only reads; nothing is changed or deleted.

* **Every image file** in uploads is listed: each file of every Media Library image (original, scaled, sizes, edit backups), old sizes that are no longer in the metadata, originals kept after a WebP conversion, and image files that belong to no Media Library image.
* **Uses by URL** are found in every table with the site prefix (plain, JSON-escaped, URL-encoded), resolved to the exact file.
* **Uses by ID** are found in featured images, blocks (image, cover, media & text, gallery and media attributes of other blocks), `wp-image-N` classes, gallery and page builder shortcodes, Elementor, site icon and logo, theme settings, image and gallery widgets, ACF image, gallery and file fields (also in ACF blocks), Yoast SEO, Rank Math and WooCommerce galleries, placeholder and category images. More rules can be added with the `wpmig_usage_id_rules` filter.
* **Theme and plugin files** and CSS files in uploads (page builder caches) are scanned too.

A Media Library image is *used* when any of its files or its ID is used; then all of its sizes count as used. The summary shows two separate totals: **Images in the Media Library** (used + only in drafts, trashed posts or caches + unused) and **Image files not in the Media Library** (files in uploads that no Media Library image owns), each with the same breakdown. The two never overlap. Click a row of the summary to list those images. Open an image to see every place it is used, with edit links. Lists and places can be exported as CSV, and the Media Library list shows a Usage column.

Uses from outside the site (emails, other sites, shared links) and IDs built in custom code cannot be detected, so check unused images before deleting them.

**Removing unused images.** In the *Remove unused* box, tick *unused Media Library images*, *unused files not in the Media Library*, or both (only the first is ticked by default), or select single rows in either unused list and choose *Move to plugin Trash*. A confirmation screen lists what will go and what is not included. Media Library images are removed from the Media Library and all their files are moved to the plugin Trash; a snapshot of the database record is kept. Files outside the Media Library are moved to the Trash. Restore a group from the Trash page: images come back with the same ID, title, alt text and files. Removed files are deleted permanently after the Trash retention period, like converted originals.

Safety checks: the removal is refused when posts were edited after the scan (scan again first); images that became a featured image, logo or site icon since the scan, files added to the Media Library since, and files shared by two attachments are skipped.

    wp webp-migrator usage scan
    wp webp-migrator usage list [--status=unused|weak|used|all|stray|stray_weak|stray_used|stray_all|removed] [--format=table|csv|json]
    wp webp-migrator usage where <attachment-id>
    wp webp-migrator usage remove [--status=unused|stray|unused,stray] [--ids=<file-ids>] [--yes]
    wp webp-migrator usage restore <removal-run-id>

= Encoding on your own computer =

If the server cannot encode reliably (WebP images with a grey or striped lower part usually mean the server's temp disk or memory ran out), encode on your computer instead with `tools/wpmig_local_encode.py` (Python 3.8+ and Pillow):

    pip install pillow
    python wpmig_local_encode.py --site https://example.com --user admin

It asks for an Application Password (Users > Profile), downloads each original through the REST API, encodes it with the site's quality settings, compares it with the original and uploads it. Then start the migration as usual: the run uses the uploaded files and does everything else (replacement, verify, trash, rollback) on the server. An uploaded file is only used if its original is unchanged. Images you rolled back earlier are converted again when WebP files were uploaded for them. `--dry-run --save DIR` encodes into a folder without uploading; `--clear` deletes uploaded files that were not used.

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

= 1.2.1 =
* Media usage: the summary is one table with a column for Media Library images and a column for files not in the Media Library (total first, then used, only in drafts/trashed posts/caches, unused), and the "Remove unused" box is a standard WordPress card. Both read correctly with WordPress admin styles alone.
* Plugin styles and scripts are versioned by file time, so browsers and caches load the new files after an update.

= 1.2.0 =
* New: move unused images and unused files outside the Media Library to the plugin Trash from the Media usage page (selected or all), with a confirmation screen, safety re-checks and full restore (same attachment ID) from the Trash page. WP-CLI: `wp webp-migrator usage remove` and `usage restore`.

= 1.1.0 =
* New: Media usage. Finds which images and image files are used on the site and where (by URL in every table, by ID in featured images, blocks, shortcodes, widgets, theme settings, ACF, SEO plugins and WooCommerce, and in theme, plugin and CSS files), and lists unused images and stray files. Read-only; with CSV export, a Media Library column and WP-CLI commands (`wp webp-migrator usage scan|list|where`).

= 1.0.4 =
* Fix: images converted by a run that was cancelled before the replacement step were never finished by later runs.

= 1.0.3 =
* The scan log lists images it did not queue, by status, and how many uploaded WebP files the server sees.

= 1.0.2 =
* WebP files can be encoded on your own computer with tools/wpmig_local_encode.py and uploaded; the migration uses them instead of encoding on the server.
* Rolled-back images are converted again when WebP files were uploaded for them.

= 1.0.1 =
* Every converted image is now decoded and compared with its original before it is used. Fixes damaged WebP files (correct top, noise or green bands below) when ImageMagick stopped decoding part-way, e.g. on a full server temp disk; such files are re-encoded with GD or the original is kept.
* New WP-CLI command `wp webp-migrator check-images` lists already converted images whose WebP does not match the original.
* Security: nested serialized data is limited to 8 levels; SHA-256 path hashes.

= 1.0.0 =
* First release.
