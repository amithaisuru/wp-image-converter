# How the media usage scan finds unused images

*WebP Migrator 1.2 · Media usage*

The scan builds a list of every image file the site has, then searches the database and the code for every place those files are used, and finally gives each image one status. It only reads. Removing images is a separate action that you start yourself.

This document explains the whole process step by step, including the WordPress concepts it relies on. No prior WordPress knowledge is assumed. The structure of every table the plugin creates is in [Plugin database tables](#plugin-database-tables-structure-and-columns).

## Contents

1. [WordPress concepts you need](#wordpress-concepts-you-need)
2. [The five steps at a glance](#the-five-steps-at-a-glance)
3. [Step 1: Build the file inventory (database + folders on disk)](#step-1-build-the-file-inventory)
4. [Step 2: Find image URLs in the database](#step-2-find-image-urls-in-the-database)
5. [Step 3: Find image IDs in the database](#step-3-find-image-ids-in-the-database)
6. [Step 4: Scan theme, plugin and CSS files](#step-4-scan-theme-plugin-and-css-files)
7. [Step 5: Decide each image's status](#step-5-decide-each-images-status)
8. [Reading the result](#reading-the-result)
9. [Plugin database tables: structure and columns](#plugin-database-tables-structure-and-columns)
10. [Reference: tables and folders](#reference-tables-and-folders)
11. [Questions people ask](#questions-people-ask)

---

## WordPress concepts you need

| Term | Meaning |
|---|---|
| **Uploads folder** | Where WordPress stores uploaded files, usually `wp-content/uploads/`, split into year and month folders such as `2024/05/`. Paths in this document are relative to it: `2024/05/photo.jpg`. |
| **Media Library image (attachment)** | One row in the `wp_posts` table with `post_type = 'attachment'` and an image MIME type. Its row ID (for example `123`) is the image's ID everywhere in WordPress. |
| **Image sizes** | On upload WordPress creates smaller copies (thumbnail, medium, large…), each a separate file such as `photo-300x200.jpg`. Very large uploads also get a `photo-scaled.jpg` copy, which becomes the main file. One Media Library image is therefore several files on disk. |
| **Attachment metadata** | Rows in `wp_postmeta` that list those files: `_wp_attached_file` (the main file), `_wp_attachment_metadata` (original and every size) and `_wp_attachment_backup_sizes` (copies kept when someone edits the image in WordPress). |
| **srcset** | An HTML attribute that lets the browser pick the best size. Because WordPress chooses sizes on its own, if any size of an image is used, all its sizes are needed. |
| **Reference (use)** | Anything that points at an image: its URL written in content or settings, or its ID stored somewhere (a featured image stores only the ID). |
| **Primary key** | The column that identifies a row (for example `ID` in `wp_posts`, `meta_id` in `wp_postmeta`). The scan uses it to read large tables in batches and to say exactly which row a use is in. |
| **Plugin Trash** | A protected folder inside uploads where WebP Migrator moves files it takes away, so they can be restored. It is separate from the WordPress trash. |

---

## The five steps at a glance

The scan is a background job. It runs in short batches (about 20 seconds each) through WP-Cron, through the open admin page, or through WP-CLI, so it never hits a server time limit and can be paused and resumed. Only one job runs at a time. Steps run in this order because steps 2 to 4 check everything they find against the inventory from step 1.

```mermaid
flowchart LR
    subgraph READS
        R1["wp_posts · wp_postmeta<br/>+ every image file on disk in uploads/"]
        R2["every wp_ table with text columns<br/>(only rows that mention the uploads path)"]
        R3["wp_posts · wp_postmeta · wp_termmeta<br/>wp_usermeta · wp_options"]
        R4["themes/ · plugins/ · mu-plugins/<br/>+ CSS files in uploads/"]
    end
    subgraph STEPS
        S1["1 Build file inventory<br/>database list vs. files on disk"]
        S2["2 Find URLs<br/>upload URL → exact file"]
        S3["3 Find IDs<br/>featured image, blocks, fields…"]
        S4["4 Scan code and CSS files<br/>image paths written in files"]
        S5["5 Decide status<br/>one status per image"]
    end
    subgraph WRITES
        W1[("wpmig_media_files<br/>one row per file")]
        W2[("wpmig_usage<br/>one row per place of use")]
        W3["status on each image and file<br/>used · weak · unused"]
    end
    R1 --> S1
    R2 --> S2
    R3 --> S3
    R4 --> S4
    S1 --> S2 --> S3 --> S4 --> S5
    S1 -- writes --> W1
    S2 -- writes --> W2
    S3 -- writes --> W2
    S4 -- writes --> W2
    W1 -. lookup .-> S2
    W1 -. lookup .-> S3
    W1 -. lookup .-> S4
    W2 -- grouped by image --> S5
    S5 --> W3
```

Steps 2 to 4 only record a use when the path or ID matches something in the inventory from step 1 (dashed lookups). Step 5 is the only step that decides anything: it groups the uses by image.

---

## Step 1: Build the file inventory

The goal of step 1 is a complete list of image files, each one marked with the Media Library image it belongs to, or with "none". It needs two sources, because neither one is complete on its own:

- **The database** knows which files belong to which Media Library image, but not whether those files still exist, and not about files that were put in uploads some other way.
- **The folders on disk** show which files really exist, but a file name alone does not say which image (if any) it belongs to.

So step 1 reads the database first (part A), then walks the real folders (part B), and compares the two (part C).

### Part A: read the Media Library from the database

The scan selects every image attachment, 200 at a time, ordered by ID:

```sql
SELECT ID FROM wp_posts
WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%' AND ID > /* last ID seen */
ORDER BY ID LIMIT 200
```

For each attachment it reads up to three `wp_postmeta` rows and turns them into a file list. Here is attachment `#123`, a large photo that WordPress scaled down on upload:

```text
wp_postmeta for post_id 123
_wp_attached_file            2024/05/photo-scaled.jpg
_wp_attachment_metadata      original_image: photo.jpg
                             sizes: thumbnail  → photo-150x150.jpg
                                    medium     → photo-300x200.jpg
                                    large      → photo-1024x683.jpg
_wp_attachment_backup_sizes  (none: only present after an edit in WordPress; its files are added the same way)
```

| File (relative to uploads) | Role recorded | Comes from |
|---|---|---|
| `2024/05/photo-scaled.jpg` | main file | `_wp_attached_file` |
| `2024/05/photo.jpg` | original before scaling | `original_image` |
| `2024/05/photo-150x150.jpg` | size: thumbnail | `sizes` |
| `2024/05/photo-300x200.jpg` | size: medium | `sizes` |
| `2024/05/photo-1024x683.jpg` | size: large | `sizes` |

Each file becomes a row in `wpmig_media_files` with `attachment_id = 123`. File names in the metadata have no folder, so the scan puts the main file's folder in front of them. The same file listed twice is stored once. An attachment whose path is not a normal relative path (for example a full URL because the media is offloaded to cloud storage) is skipped and counted, and the page says how many were skipped.

### Part B: walk the actual folders on disk

Next the scan looks at what really exists. It lists every folder under uploads, then opens them one at a time and looks at the files inside. This is where the scan touches the file system directly; nothing here comes from the database.

- **Which folders:** every folder under uploads, recursively, except symbolic links and the plugin Trash folder (`wpmig-trash-…`). Up to 20,000 folders.
- **Which files count as images:** names ending in `.jpg`, `.jpeg`, `.png`, `.gif`, `.webp`, `.avif`, `.svg`, `.bmp`, `.ico`, `.tif`, `.tiff`, `.heic` or `.heif`. The plugin's own temporary files are ignored.
- **File size:** read from the disk for each image. A name that is not a regular file (a folder or a link) is ignored.
- **CSS files** found on the way (up to 2,000) are remembered for step 4, because page builders write CSS with image URLs into uploads.
- **Resumable:** the position in the folder list is saved after each folder, so a timeout only repeats one folder.

### Part C: compare disk and database

For every image file found on disk, the scan asks up to three questions. Paths are compared by a hash of the lower-case path, so `Photo.JPG` and `photo.jpg` match; an exact match is preferred when both exist.

```mermaid
flowchart LR
    F["File found on disk<br/>2024/05/x.jpg"] --> Q1{"In an image's file list?<br/>(part A, from wp_postmeta)"}
    Q1 -- yes --> A1["Part of that image<br/>marked on disk, size recorded"]
    Q1 -- no --> Q2{"Original kept after<br/>WebP conversion?<br/>(from wpmig_files)"}
    Q2 -- yes --> A2["Linked to its image<br/>role: original kept after conversion"]
    Q2 -- no --> Q3{"Another name of an image's file?<br/>(-150x150, -scaled, -e…)"}
    Q3 -- yes --> A3["Linked to its image<br/>role: old size or edit"]
    Q3 -- no --> N["Not in the Media Library<br/>attachment_id = 0"]
```

Only a file that answers "no" three times becomes a file not in the Media Library. Old sizes and kept originals belong to an image, so they share its status instead of being listed as strays.

**Worked example.** Suppose the folder `2024/05/` on disk contains these files:

| File on disk | What the comparison finds | Result |
|---|---|---|
| `photo-scaled.jpg` | In the file list of `#123` as its main file. | Part of image #123 |
| `photo.jpg` | In the file list of `#123` as the original before scaling. | Part of image #123 |
| `photo-300x200.jpg` | In the file list of `#123` as size "medium". | Part of image #123 |
| `photo-768x512.jpg` | Not in any list. Removing `-768x512` gives `photo.jpg`, which belongs to #123 (a size from an older theme that WordPress no longer lists). | Linked to #123 as an old size |
| `logo.png` | Not in any list, but `wpmig_files` shows the migration converted it to `logo.webp` for image #88 and kept the original. | Linked to #88 as a kept original |
| `banner-final.jpg` | Not in any list, not a converted original, and no other name matches an image. | **Not in the Media Library** |
| `style.css` | Not an image. | Remembered for step 4 |

The comparison also works the other way. `photo-150x150.jpg` and `photo-1024x683.jpg` are in #123's list but not in the folder, so they stay marked "not on disk". The summary reports them as files missing on disk.

At the end of step 1, every row in `wpmig_media_files` looks like this:

```text
id 4812   attachment_id 123   rel 2024/05/photo-300x200.jpg   role size   size_name medium
          rel_hash sha256(path)   rel_hash_ci sha256(lowercase path)   bytes 18 220   on_disk 1
… and for a file not in the Media Library:
id 4890   attachment_id 0     rel 2024/05/banner-final.jpg    role unregistered   bytes 412 337   on_disk 1
```

---

## Step 2: Find image URLs in the database

Most uses of an image are its URL written into content or settings: an `<img>` tag in a post, a background image in a page builder's settings, a logo URL in a theme option. Step 2 searches every table for them.

1. **Find the tables.** Every table that starts with the site's prefix (`wp_`), has at least one text column (`CHAR`, `VARCHAR`, `TEXT`, `JSON`) and has a single-column primary key. The plugin's own tables, tables excluded in Settings and, on multisite, other sites' tables are left out. In `wp_posts`, columns that never hold content (`guid`, title, slug, status…) are skipped.
2. **Pre-filter in SQL.** Reading every row would be slow, so the query only returns rows where a text column contains the last part of the uploads path (usually `uploads`). It reads 100 rows at a time and continues after the last primary key it saw (`WHERE ID > last ORDER BY ID`), which stays fast on large tables.
3. **Find URLs in each value.** A regular expression looks for the uploads path followed by a file name with an image extension. It recognizes the URL in every form WordPress data uses: plain (`/wp-content/uploads/…`), JSON-escaped (`\/wp-content\/uploads\/…`, used by blocks and page builders), double-escaped, URL-encoded (`%2Fwp-content%2Fuploads…`) and with `é`-style characters. Serialized PHP data is read as text, never unserialized.
4. **Check the host.** A full URL only counts when its host is this site (with or without `www`), a configured CDN, or an allowed host. A link to another website that happens to have the same path is ignored. Relative URLs always count.
5. **Look up the file.** The part after `uploads/` (for example `2024/05/photo-300x200.jpg`) is looked up in `wpmig_media_files` by its hash. If it is not there, the scan tries the full-size name (`photo.jpg`) the same way as in step 1, so a URL to a size that no longer exists still counts for its image.
6. **Record the use.** One row in `wpmig_usage` per file and place, with the table, row and column, what it belongs to (post #45, option `theme_mods_astra`…) and the status of that place (live, draft, trash…).

An image's own records never count as a use: its `_wp_attached_file`, metadata, backup sizes and alt text are skipped, and a reference from the attachment's own post row is ignored.

```mermaid
flowchart LR
    subgraph "By URL (step 2)"
        U1["Found in a cell<br/>wp_posts.post_content<br/>…/uploads/2024/05/photo-300x200.jpg"] --> U2["Read as a path<br/>host must be this site<br/>JSON and URL encoding undone<br/>2024/05/photo-300x200.jpg"]
        U2 --> U3["Look up the file in wpmig_media_files<br/>by path → file #4812<br/>size medium of image #123<br/>(not found? try photo.jpg)"]
    end
    subgraph "By ID (step 3)"
        I1["Found in a value<br/>_thumbnail_id = 123<br/>class=wp-image-123<br/>wp:image {id:123}"] --> I2["Matched by a rule<br/>featured image, block, shortcode,<br/>widget, logo, theme setting,<br/>ACF, Yoast, Rank Math, WooCommerce"]
        I2 --> I3["Check the ID<br/>is #123 an image in the inventory?<br/>if not: ignored"]
    end
    U3 -- writes --> W[("wpmig_usage row<br/>image 123 · file 4812 (URL only)<br/>how: url · block · featured_image<br/>where: wp_posts #45 post_content<br/>status of the place: live")]
    I3 -- writes --> W
```

A URL is matched to the exact file, so the scan knows which size is used. An ID stands for the whole image. Files not in the Media Library have no ID, so they can only be found by URL.

---

## Step 3: Find image IDs in the database

Many uses never write the URL at all. A featured image is stored as `_thumbnail_id = 123`; the site logo is `custom_logo = 123` inside the theme settings. Searching for URLs would miss these, so step 3 looks for IDs in places known to hold them. Searching every number in the database would match unrelated numbers, so it only uses specific rules.

| Where | What the rule reads | Example |
|---|---|---|
| `wp_postmeta` | Featured images, WooCommerce product galleries, Elementor image objects, Yoast and Rank Math social images | `_thumbnail_id = 123`<br>`_product_image_gallery = 12,15,18` |
| `wp_posts.post_content` | Image classes, block attributes (core image, cover, gallery, media & text, and image fields of other blocks), ACF blocks, shortcodes | `class="wp-image-123"`<br>`<!-- wp:image {"id":123} -->`<br>`[gallery ids="12,15"]` |
| `wp_options` | Site icon, site logo, theme settings, image and gallery widgets, block widgets, Yoast settings, WooCommerce placeholder | `site_icon = 123`<br>`theme_mods_astra → custom_logo: 123` |
| `wp_termmeta` | Category images (WooCommerce) | `thumbnail_id = 123` |
| `wp_usermeta` | Local avatars | `simple_local_avatar → media_id: 123` |
| ACF fields (all meta tables and options) | A value whose sibling row `_name` holds an ACF field key of type image, gallery or file | `hero_image = 123`<br>`_hero_image = field_6a1f…` |

Every ID found is checked against the inventory: only IDs of image attachments count. An ID that turns out to be a post, a PDF or any other number is dropped. Developers can add rules with the `wpmig_usage_id_rules` filter.

---

## Step 4: Scan theme, plugin and CSS files

Images can also be used from code: a theme's `style.css` with a background image, a template with a hard-coded `<img>`, or the CSS files that page builders generate. Step 4 opens these files on disk and reads them.

**Theme and plugin folders**

- Each theme folder, each plugin folder and `mu-plugins`. WebP Migrator's own folder is skipped.
- Files ending in `.php`, `.css`, `.scss`, `.less`, `.js`, `.mjs`, `.json`, `.html`, `.htm` or `.twig`, up to 3 MB each. `node_modules`, `.git`, `.svn` and links are skipped.
- Active themes (the child theme and its parent), active plugins and `mu-plugins` count as **live**. Installed but inactive themes and plugins count as **inactive**.
- Can be switched off with "Scan theme and plugin files" in Settings.

**CSS files in uploads**

- The CSS files remembered during the folder walk in step 1 (up to 2,000), for example `uploads/elementor/css/post-45.css`.
- These are generated caches, so a use there counts as **cache**. The real use is normally also in the database (the builder's settings), where step 2 finds it.
- Always scanned, even when theme and plugin files are switched off.

Each file is read line by line with the same URL matcher as step 2, so the same encodings and host rules apply. For a use, the record stores the file (for example `themes/astra-child/style.css`) and up to ten line numbers, so you can open the file at the right place:

```text
themes/astra-child/style.css, line 42
.hero { background-image: url(/wp-content/uploads/2024/05/photo-1024x683.jpg); }
→ file photo-1024x683.jpg → image #123 → use recorded, place: theme file (live)
```

Code that builds the URL at run time, such as `wp_get_attachment_image( 123 )` with a number written in PHP, cannot be found this way. There is no URL in the file, and a bare number in code is not a reliable sign of an image.

---

## Step 5: Decide each image's status

Steps 2 to 4 only collect uses. Step 5 groups them. A Media Library image is judged as a whole: if any of its files or its ID is used, the image and all its sizes count as used (see srcset above). A file not in the Media Library is judged on its own uses.

```mermaid
flowchart LR
    M["Media Library image<br/>any of its files, or its ID"] --> Q1
    S["File not in the Media Library<br/>uses of that one file"] --> Q1
    Q1{"Used in a live place?<br/>published content, settings,<br/>terms, users, active theme"} -- yes --> U["Used"]
    Q1 -- no --> Q2{"Used anywhere else?<br/>draft, trashed post, revision,<br/>inactive theme, cache"}
    Q2 -- yes --> W["Only in drafts,<br/>trashed posts or caches"]
    Q2 -- no --> X1["Unused image<br/>(in Media Library)"]
    Q2 -- no --> X2["Unused file<br/>(not in Media Library)"]
```

A use in a draft or in a cache still shows up, but it does not make the image count as used: those places are not visible on the site now. The two starting points stay separate all the way: Media Library images and files not in the Media Library are counted, listed and removed as two groups that never overlap.

Each recorded use carries the status of its place:

| Place status | Covers |
|---|---|
| `live` | Published, private or scheduled posts and pages, options, terms, users, approved comments, active themes and plugins, and other plugins' tables. |
| `draft` | Drafts and pending posts, and unapproved comments. |
| `trash` | Trashed posts, spam comments, and meta rows of posts that no longer exist. |
| `revision` | Post revisions (only when revisions are scanned in Settings). |
| `inactive` | Settings of themes that are not active (`theme_mods_oldtheme`) and files of inactive themes and plugins. |
| `cache` | Transients, Elementor CSS caches, oEmbed caches, SEO and link indexes, logs, and CSS files that page builders generate in uploads. |

The decision is a few SQL statements: group `wpmig_usage` by `attachment_id` (or by file for files not in the Media Library), take the highest status, count the distinct places, and add up the sizes of all files of each image. The summary is saved, and the rows of older scans are deleted, so only the latest completed scan is kept.

---

## Reading the result

The Media usage page shows one table with a column per group. The numbers below are an example site.

| | Media Library images | Files not in the Media Library |
|---|---:|---:|
| **Total** | **2,543** | **230** |
| Used | 1,883 | 4 |
| Only in drafts, trashed posts or caches | 13 | 0 |
| Unused | 647 · 615.3 MB | 226 · 56.3 MB |

- **Media Library images column:** counts attachments. Each image counts once, with all its sizes and linked files (old sizes, kept originals). Used + only in drafts + unused = total.
- **Files not in the Media Library column:** counts single files from part C of step 1 that no attachment owns. They have no row of their own in `wp_posts` or `wp_postmeta`, but steps 2 and 4 still search for their URL. The 4 "used" ones are referenced somewhere, for example an image URL typed into a post. They are never part of the Media Library column.

---

## Plugin database tables: structure and columns

The plugin creates nine tables. Their names are the site's table prefix plus `wpmig_`, for example `wp_wpmig_runs`. They are created when the plugin is activated and updated automatically on the first page load after a plugin update, using WordPress's `dbDelta()`, which adds new tables and columns without losing data. On multisite each site has its own set. They are dropped only when the plugin is deleted with "Delete data on uninstall" switched on in Settings.

The tables fall into three groups: the WebP migration (**migration**), the media usage scan and removal (**media usage**), and two shared by both (**shared**). Dates are stored in UTC. All paths are relative to the uploads folder; the plugin never stores absolute server paths.

```mermaid
erDiagram
    wpmig_runs ||--o{ wpmig_items : "run_id"
    wpmig_runs ||--o{ wpmig_files : "run_id"
    wpmig_runs ||--o{ wpmig_changes : "run_id"
    wpmig_runs ||--o{ wpmig_findings : "run_id"
    wpmig_runs ||--o{ wpmig_log : "run_id"
    wpmig_runs ||--o{ wpmig_media_files : "scan_id"
    wpmig_runs ||--o{ wpmig_usage : "scan_id"
    wpmig_runs ||--o{ wpmig_removed : "run_id"
    wpmig_items ||--o{ wpmig_files : "item_id"
    wpmig_media_files ||--o{ wpmig_usage : "file_id"
    wp_posts ||--o| wpmig_items : "attachment_id"
    wp_posts ||--o{ wpmig_files : "attachment_id"
    wp_posts ||--o{ wpmig_media_files : "attachment_id"
    wp_posts ||--o{ wpmig_usage : "attachment_id"
    wp_posts ||--o{ wpmig_removed : "attachment_id"
```

MySQL foreign keys are not declared (WordPress does not use them); the plugin keeps these links in its own code. `wpmig_media_files` and `wpmig_usage` call the run ID `scan_id`, because the run is a scan.

### `wpmig_runs` (shared)

One row per background job: a migration, a rollback, a media usage scan, a removal of unused images, or a restore of removed images. The job's progress lives here, so it can stop after any batch and continue later.

**Rows:** one per job, kept as history. **Indexes:** primary key `id`; `status`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | The run number shown in the UI ("Run #12"). Other tables point here with `run_id` or `scan_id`. |
| `type` | varchar(20) | `migrate`, `rollback`, `usage` (scan), `cleanup` (move unused to the plugin Trash) or `cleanup_restore`. |
| `status` | varchar(20) | `running`, `paused`, `awaiting` (waiting for a click, such as "Apply replacements"), `completed`, `cancelled` or `failed`. Only one run may be running, paused or awaiting at a time. |
| `step` | varchar(32) | The current step. Migration: `scan`, `convert`, `preview`, `replace`, `caches`, `verify`, `trash`. Rollback: `restore_files`, `reverse_replace`, `caches`, `cleanup`. Usage scan: `inventory`, `db_urls`, `db_ids`, `code`, `summarize`. Removal: `remove`; restore: `restore_removed`. `done` when finished. |
| `auto_continue` | tinyint(1) | 1 when a migration should apply replacements after the preview without waiting for a click. |
| `state` | longtext (JSON) | Progress of each step: cursors (last ID or folder handled), counters, and inputs such as the selected image IDs. Read and saved after every batch; this is what makes runs resumable. |
| `message` | text | The last message for the user, for example "Review the preview, then apply the replacements." |
| `created_by` | bigint | ID of the WordPress user who started the run (from `wp_users`). |
| `created_at`, `updated_at`, `finished_at` | datetime | When the run started, last saved progress, and ended (completed, cancelled or failed). |

### `wpmig_log` (shared)

Everything the plugin reports while working: the live log on the run pages and the Logs page.

**Rows:** one per log entry. **Indexes:** `run_id`, `level`, `created_at`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | Entry number. The live log asks for entries after the last ID it has. |
| `run_id` | bigint | The run the entry belongs to (0 for events outside a run, such as converting a new upload). |
| `attachment_id` | bigint | The image the entry is about, or 0. |
| `level` | varchar(10) | `info`, `warning` or `error`. |
| `event` | varchar(64) | A fixed code for the kind of event, for example `run_started`, `usage_inventory_done`, `cleanup_failed`. |
| `message` | text | The readable message, with server paths removed. |
| `context` | text (JSON) | Extra data for the event, for example counts per status. |
| `created_at` | datetime | When it was logged. |

### `wpmig_items` (migration)

The migration's state for each Media Library image it has seen: whether it was converted, why it was skipped, and what is needed to roll it back.

**Rows:** one per image (unique per `attachment_id`). **Indexes:** unique `attachment_id`; `(run_id, status)`; `status`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | Item number. `wpmig_files.item_id` points here. |
| `attachment_id` | bigint, unique | The image's ID in `wp_posts`. |
| `run_id` | bigint | The run that last handled the image. |
| `status` | varchar(20) | `pending`, `converted`, `replaced` (references rewritten), `verified`, `needs_review` (old references remain), `trashed` (originals in the plugin Trash), `purged` (originals deleted), `skipped`, `failed`, `excluded` (by the user), `rolling_back`, `restored`. |
| `reason` | varchar(64) | Why it was skipped or failed, as a code: `animated_gif`, `too_large_dimensions`, `missing`, `offloaded`, `larger` (WebP would be bigger), `validation`, `crashed`… |
| `reason_detail` | varchar(255) | Extra text for the reason, such as an error message. |
| `original_mime`, `new_mime` | varchar(100) | The type before conversion (`image/jpeg`) and after (`image/webp`). |
| `bytes_before`, `bytes_after` | bigint | Total size of all the image's files before and after conversion; the dashboard's "space saved". |
| `remaining_refs` | int | How many old references the verify step still found; above 0 means `needs_review`. |
| `force_trash` | tinyint(1) | 1 when the user chose to move the originals to the plugin Trash despite remaining references. |
| `attempts` | tinyint | Conversion attempts. After 3 the image is marked failed with reason `crashed`, so an image that kills PHP cannot stop the run forever. |
| `snapshot` | longtext (JSON) | A copy of the image's type and its `_wp_attached_file`, `_wp_attachment_metadata` and `_wp_attachment_backup_sizes` rows from before conversion (values base64-encoded). Rollback writes them back. |
| `created_at`, `updated_at` | datetime | When the row was added and last changed. |

### `wpmig_files` (migration)

Every file the migration converted, as an old path → new path pair. Replacing references, the 301 redirects from old URLs, the plugin Trash for originals and rollback all work from this table.

**Rows:** one per converted file (an image with 6 sizes has about 7). **Indexes:** `item_id`, `(run_id, status)`, `attachment_id`, and each of the four hash columns.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | File row number. |
| `item_id` | bigint | The `wpmig_items` row of the image (0 for files converted on upload). |
| `run_id` | bigint | The run that converted it (0 for files converted on upload). |
| `attachment_id` | bigint | The image's ID in `wp_posts`. |
| `kind` | text | Which file of the image it is: `main`, `original`, `size:medium`, `backup:full-orig` or `upload`. Comma-separated when one file plays several roles. |
| `old_rel`, `new_rel` | varchar(1024) | The original path (`2024/05/photo.jpg`) and the WebP path (`2024/05/photo.webp`). |
| `old_hash`, `old_hash_ci`, `new_hash`, `new_hash_ci` | char(64) | SHA-256 of each path, exact and lower-case. Paths can be 1,024 characters, too long to index well, so lookups use these fixed-length hashes. |
| `old_bytes`, `new_bytes` | bigint | Size of the original and of the WebP file. |
| `status` | varchar(20) | `pending`, `missing` (original not on disk), `converted`, `failed`, `trashed` (original in the plugin Trash), `purged` (original deleted for good), `restored` (rolled back). |
| `error` | varchar(255) | Why a file failed or was purged early, for example `original_missing`. |
| `created_by_plugin` | tinyint(1) | 1 when the plugin wrote the WebP file. Only those files are deleted on rollback and served by the redirects. |
| `trash_rel` | varchar(1100) | Where the original is inside the plugin Trash folder: `<run id>/2024/05/photo.jpg`. |
| `trashed_at` | datetime | When the original went to the plugin Trash; the retention period counts from here. |
| `created_at`, `updated_at` | datetime | When the row was added and last changed. |

### `wpmig_changes` (migration)

An audit trail of every database cell the migration or a rollback rewrote. It records where, never the content itself.

**Rows:** one per changed cell. **Indexes:** `run_id`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | Change number. |
| `run_id` | bigint | The run that made the change. |
| `direction` | varchar(10) | `forward` (old URL → WebP URL) or `reverse` (rollback). |
| `table_name`, `pk_column`, `pk_value`, `column_name` | varchar | The exact cell: table, the name and value of its primary key, and the column. For example `wp_posts` / `ID` / `45` / `post_content`. |
| `replacements` | int | How many URLs were replaced in that cell. |
| `created_at` | datetime | When it was written. |

### `wpmig_findings` (migration)

The entries on the Reports page: things the migration found but did not or could not change.

**Rows:** one per finding, at most 20,000 per run and type. **Indexes:** `(run_id, type)`, `(type, status)`, `attachment_id`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | Finding number. |
| `run_id` | bigint | The run that found it. |
| `type` | varchar(32) | `remaining_ref` (old reference still there), `foreign_host` (URL on another domain), `file_ref` (theme or plugin file mentions an old path), `orphan` (old orphaned-files report), `unchangeable`, `encoded` (base64 data), `conflict` (row changed during the run), `no_pk` (table not scanned). |
| `status` | varchar(20) | `open` or `dismissed` by the user. |
| `attachment_id` | bigint | The image it is about, or 0. |
| `table_name`, `pk_value`, `column_name` | varchar | Where in the database it is. |
| `object_type`, `object_id`, `object_ref` | varchar, bigint, varchar(1024) | What that place belongs to, for the edit link: `post` #45, a `term`, a `user`, an `option` name, a theme `file` path… |
| `detail` | varchar(255) | Extra information: the foreign host, issue codes, line numbers. |
| `count` | int | How many references the finding covers. |
| `created_at` | datetime | When it was recorded. |

### `wpmig_media_files` (media usage)

The file inventory built in step 1, and the final status of each image. Only the latest completed scan is kept; rows of older or cancelled scans are deleted.

**Rows:** one per image file found in the database or on disk. **Indexes:** `(scan_id, rel_hash)`, `(scan_id, rel_hash_ci)`, `(scan_id, attachment_id)`, `(scan_id, is_primary, status)`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | File number. `wpmig_usage.file_id` points here; the lists and CLI call it the file ID. |
| `scan_id` | bigint | The scan run (`wpmig_runs.id`) this row belongs to. |
| `attachment_id` | bigint | The image the file belongs to, or **0 for a file not in the Media Library**. |
| `rel` | varchar(1024) | The path relative to uploads, for example `2024/05/photo-300x200.jpg`. |
| `rel_hash`, `rel_hash_ci` | char(64) | SHA-256 of the path, exact and lower-case, used to look up a URL's path quickly in steps 1, 2 and 4. |
| `role` | varchar(20) | `main`, `original` (before scaling), `size`, `backup` (edit backup), `extra_size` (old size or edit not in the metadata), `webp_original` (original kept after conversion) or `unregistered` (not in the Media Library). |
| `size_name` | varchar(64) | For sizes and backups: the size name, for example `medium` or `full-orig`. |
| `bytes` | bigint | File size on disk (0 when missing). |
| `on_disk` | tinyint(1) | 1 when the folder walk found the file; 0 when it is listed in the database but missing. |
| `is_primary` | tinyint(1) | 1 on the row that stands for a whole list entry: the `main` row of each image, and every file not in the Media Library. The lists and the summary read only these rows. |
| `status` | varchar(10) | Set in step 5: `used`, `weak` (only drafts, trashed posts or caches) or `unused`; `removed` after Move to plugin Trash. For an image every row of its files gets the same value. |
| `ref_count` | int | Number of distinct places that use the image (or the file). |
| `group_bytes`, `group_files` | bigint, int | On primary rows: total size and number of files on disk of the whole image. This is the "Size on disk (all sizes)" column. |

### `wpmig_usage` (media usage)

Every place a file or image is used, found in steps 2, 3 and 4. "Where is this image used?" groups these rows by place. Only the latest completed scan is kept.

**Rows:** one per file (or image, for IDs) and place. **Indexes:** `(scan_id, attachment_id)`, `(scan_id, file_id)`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | Row number. |
| `scan_id` | bigint | The scan run. |
| `attachment_id` | bigint | The image that is used, or 0 when the file is not in the Media Library. |
| `file_id` | bigint | The exact file (`wpmig_media_files.id`) for a use by URL; 0 for a use by ID, which stands for the whole image. |
| `via` | varchar(10) | `url` or `id`. |
| `rule` | varchar(64) | How it was found: `url`, `url_variant` (URL of a size that no longer exists), `featured_image`, `block`, `image_class`, `shortcode`, `acf`, `widget`, `theme_mod`, `site_icon`, `site_logo`, `seo_image`, `product_gallery`, `term_image`, `avatar`, `placeholder_image`, `elementor`. |
| `context` | varchar(20) | The status of the place: `live`, `draft`, `trash`, `revision`, `inactive` or `derived` (cache or index). Step 5 uses it to tell "used" from "weak". |
| `table_name`, `pk_value`, `column_name` | varchar | The database cell, for example `wp_posts` / `45` / `post_content`. Empty for uses in files. |
| `object_type`, `object_id`, `object_ref` | varchar, bigint, varchar(1024) | What the place belongs to, for the edit link: `post` #45, `term`, `user`, `comment`, `option` (name in `object_ref`), a theme or plugin `file`, or a CSS file in uploads (`upload`), with its path in `object_ref`. |
| `detail` | varchar(255) | For files: the line numbers, for example "Lines: 42, 87". |
| `count` | int | How many times the file or ID appears in that place. |

### `wpmig_removed` (media usage)

What "Move to plugin Trash" took away, and everything needed to put it back. One removal run is one group on the plugin Trash page.

**Rows:** per removed image one `record` row plus one row per file; one row per removed file not in the Media Library. **Indexes:** `(run_id, status)`, `attachment_id`, `status`.

| Column | Type | What it stores |
|---|---|---|
| `id` | bigint, auto | Row number. |
| `run_id` | bigint | The removal run, which is also the Trash group. |
| `attachment_id` | bigint | The removed image's ID (kept so it can be re-created with the same ID), or 0 for a file not in the Media Library. |
| `role` | varchar(20) | `record` (the image's database copy, no file), `file` (a file of a removed image) or `unregistered` (a removed file not in the Media Library). |
| `rel` | varchar(1024) | The file's original path in uploads (on `record` rows: the image's main file). |
| `trash_rel` | varchar(1100) | Where the file is inside the plugin Trash folder: `<run id>/2024/05/photo.jpg`. |
| `bytes` | bigint | File size (on `record` rows: the total of the image's files). |
| `snapshot` | longtext (JSON) | On `record` rows: a copy of the image's `wp_posts` row, all its `wp_postmeta` rows and its category links, with values base64-encoded so any bytes survive. Restore inserts them back. Cleared when the group is deleted for good. |
| `status` | varchar(20) | `pending` (removal of this image in progress), `trashed`, `restored` or `purged` (deleted for good). |
| `trashed_at`, `updated_at` | datetime | When it went to the plugin Trash (the retention period counts from here) and last changed. |

### Options in `wp_options` (shared)

Small values are stored as WordPress options instead of tables.

| Option name | Format | What it stores |
|---|---|---|
| `wpmig_settings` | array | Everything on the Settings page: quality, engine, batch sizes, time budget, excluded tables, extra hosts, Trash retention days, scan options. |
| `wpmig_db_version` | string | The version of the table structure (currently `4`). When the plugin's version is higher, the tables are updated on the next page load. |
| `wpmig_usage_scan` | array | Summary of the latest completed scan: its run ID, finish time, counts and sizes per group and status, and the notes shown under the summary (missing files, skipped images, tables not scanned). |
| `wpmig_trash_dir` | string | The random name of the plugin Trash folder inside uploads, such as `wpmig-trash-k3j9…`, so it cannot be guessed. |
| `wpmig_lock` | string | "time\|token" of the process that is working on a run. It is created with an atomic insert, so only one process works at a time. A lock older than the batch time plus two minutes is treated as left over from a crashed process and taken over. |

---

## Reference: tables and folders

Table names use the default `wp_` prefix; the scan uses your site's prefix. On multisite, each site is scanned on its own.

| WordPress table | Step | What the scan looks for |
|---|---|---|
| `wp_posts` | 1, 2, 3 | Step 1: every attachment with an image type (the Media Library). Step 2: upload URLs in content, excerpts, menu items, templates and global styles. Step 3: `wp-image-123` classes, block attributes and shortcodes. Post type and status decide whether a use is live, draft, trash or revision. |
| `wp_postmeta` | 1, 2, 3 | Step 1: each image's file list (`_wp_attached_file`, `_wp_attachment_metadata`, `_wp_attachment_backup_sizes`). Step 2: upload URLs in any meta value (page builders, custom fields, plugin data); the image's own records are never a use. Step 3: `_thumbnail_id`, `_product_image_gallery`, `_elementor_data`, SEO image IDs, ACF fields. |
| `wp_options` | 2, 3 | URLs in any option; `site_icon`, `site_logo`, `theme_mods_*`, image, gallery and block widgets, Yoast settings, `woocommerce_placeholder_image`, ACF options pages. Transients count as cache; settings of inactive themes as inactive. |
| `wp_termmeta`, `wp_usermeta` | 2, 3 | URLs, category images, local avatars and ACF fields. |
| `wp_comments`, `wp_commentmeta`, `wp_terms`, `wp_users` | 2 | Upload URLs. Spam and trashed comments count as trash. |
| Every other `wp_` table | 2 | Upload URLs in any text column of any table with a single-column primary key (WooCommerce, forms, sliders, page builders). Known indexes and logs (Yoast indexables, Rank Math links, LiteSpeed, Redirection logs, Action Scheduler) count as cache. |
| Not scanned | — | Tables without a single-column primary key (for example `wp_wc_product_attributes_lookup`, which holds only IDs for filtering), tables excluded in Settings, other sites' tables on multisite, and the plugin's own `wpmig_` tables. |

| Folder or plugin table | Role | What it holds |
|---|---|---|
| `wp-content/uploads/` | read | Walked folder by folder in step 1 (part B). The plugin Trash folder is skipped. CSS files found here are read in step 4. |
| `themes/`, `plugins/`, `mu-plugins/` | read | Code and style files read in step 4. |
| `wpmig_media_files` | written | The inventory: one row per image file with its path, path hashes, image ID (0 when not in the Media Library), role, size on disk, whether it exists, and the final status. |
| `wpmig_usage` | written | One row per place of use: image, file, how it was found, table, row and column (or file and line numbers), and the status of the place. This is what "Where is this image used?" shows. |
| `wpmig_files` | read | The migration's record of converted files, used in step 1 to link kept originals to their image. |
| `wpmig_removed` | written | Only when you remove unused images: each removed file and a copy of each removed image's database record, so it can be restored with the same ID. |
| `wpmig_runs` | written | The progress of the scan job, so it can pause, resume and survive a timeout. |

### What the scan cannot see

- Uses from outside the site: emails, other websites, social posts, shared links.
- Image IDs written only in custom PHP, such as `wp_get_attachment_image( 123 )`.
- Base64 or compressed data, and tables without a single-column primary key.
- Images whose files are not in uploads, for example offloaded to cloud storage.

### Before anything moves to the plugin Trash

- You tick what to remove: unused Media Library images (ticked by default), unused files not in the Media Library (not ticked), or both. A confirmation screen lists what is included and what is not.
- It is refused if any post or page was edited after the scan; scan again first.
- Images that became a featured image, logo or site icon since the scan, files added to the Media Library since, and files shared by two images are skipped.
- Everything goes to the plugin Trash and can be restored with the same ID until the retention period ends.

---

## Questions people ask

**Is a file "not in the Media Library" missing from every database table?**

It has no row of its own: no attachment in `wp_posts` and no file list in `wp_postmeta` mentions it. That is how part C of step 1 identifies it.

Its URL can still appear in other places, for example typed into a post, written in a page builder setting or in a theme's CSS. Steps 2 and 4 search for that. If they find it, the file is "used"; if not, it is "unused".

**Where do files not in the Media Library come from?**

Files uploaded by FTP or a file manager, left behind by a site migration or a backup restore, images whose Media Library entry was deleted while the file stayed, and files that plugins or themes create inside uploads themselves.

**Why is only one size of an image used, but the whole image counts as used?**

WordPress picks sizes on its own through `srcset`, so removing the "unused" sizes of a used image would break pages on some screens. The decision is always per image.

**An image is "Uploaded to" a post. Why is it unused?**

"Uploaded to" (the `post_parent` column) only records where the image was uploaded from. It does not mean the post shows it. Only a URL or an ID reference counts as a use.

**Does the scan change anything?**

No. It reads the database and the files and writes only to its own `wpmig_` tables. Removing images is a separate action that you start from the Media usage page, and it can be undone from the plugin Trash.
