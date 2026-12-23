# WordPress import worker for aaPanel

Choose **Blogs → Import Blogs** and select a WordPress XML export. Choose **Import all blogs** and **Continue** to import new and matching posts with images. The web request validates the XML, indexes authors and attachments, and stages the posts. Most batches start automatically. The CLI worker must be running or scheduled. Closing the browser after staging is safe.

## Review BYBET posts before importing

If a post contains either BYBET metadata key, the whole batch waits in **Awaiting review**. No articles are created or updated and no images are downloaded during review. Open **Review** on a row to inspect the proposed SEO fields, the original permalink, article links and Markdown. The preview lists up to 200 links per post. The article retains its full set of links.

Use **Show only posts with missing BYBET SEO fields** to check the fallbacks. For each field the importer prefers a populated BYBET value, then Yoast, then Rank Math. The SEO title comes from `_bybet_seo_title` and falls back to the blog title. The meta description comes from `_bybet_meta_description` and is stored in the CMS excerpt field. Its fallback is the WordPress excerpt or the beginning of the article. WordPress text such as `&amp;` is decoded for the editor.

**Start Queue** releases all queued posts in that batch, even when the filter is active. **Cancel Pending** skips them. Choosing **Import all blogs** with the same file reopens its existing batch.

## Update blogs already imported

Choose **Blogs → Import Blogs** and select the same WordPress XML. Choose **Update existing blogs only** and **Continue**. The dashboard stages a separate update and waits in **Awaiting review**. Repeating the upload while that update is pending reopens it. After completion you can run another update from the same file.

1. Check the matched and skipped counts. A WordPress site and post ID identify a previous import. An exact slug can match an older post without a source mapping. Missing, duplicate and conflicting matches are skipped.
2. Open **Review → Compare with saved post** to inspect current and proposed titles, SEO and article Markdown. The XML replaces the article body, so review any manual edits you want to keep. Missing SEO fields retain existing values when available. The preview shows the resulting links.
3. Select **Start Update** to apply all matches through the CLI worker. This pauses any unfinished regular import of the identical file under the same account. Active claims may finish. Use the history menu to resume that original import separately if you want the remaining new posts.

The update only writes the title, SEO title, meta description, article content and modification timestamp. It preserves IDs, slugs, publication state and dates, authors, categories, tags, featured images and engagement. The worker skips any target whose saved text or identity changed after staging. It reuses local inline images in matching positions with matching alt text. Other image references stay remote. No images are downloaded. When saved links with the same labels and paths consistently use a replacement domain, the article retains that domain for links to its original WordPress site.

ZIP and JSON still use the existing revision-based batches. Keep the page open for those formats.

## Install or upgrade

1. Back up the configured database and uploads. Stop any older import worker before replacing the code. Deploy the admin PHP files, JavaScript and worker together. Reload the Blogs page.
2. Use PHP CLI with the same database, site URLs, storage path and filesystem permissions as PHP-FPM. The examples use PHP 8.2, the site account `www` and `/www/wwwroot/example.com/bloggerist`. Substitute the installed paths. Enable PDO with the selected driver, XMLReader, SimpleXML, DOM, mbstring, cURL, fileinfo and DNS resolution. Keep ZIP and GD available for ZIP imports. PCNTL enables graceful shutdown between posts.
3. Check `admin/.env`. Keep SQLite and private app data outside the web root using `APP_STORAGE_DIR`. When relocating an existing installation, move the data with the service stopped before changing that path. A new empty path creates a different SQLite database. Give the site account write access to that storage and both `uploads/blogs` and `admin/uploads/blogs`. Permit the private PHP temporary directory in aaPanel's open_basedir settings. Deny web access to `admin/.env`, `admin/storage`, `admin/includes`, `admin/scripts` and `admin/test` in Nginx or Apache.
4. For large files, allow the intended upload size in PHP-FPM and the web server. For a 100 MiB export, use at least `upload_max_filesize=100M`, `post_max_size=110M` and a request body limit of 110 MiB. Reload the relevant services after changing their settings. Leave room on disk for staging, database journals and the final images.
5. Run the status command as the site account. Verify the database settings before running it.

```sh
cd /www/wwwroot/example.com/bloggerist
/www/server/php/82/bin/php admin/scripts/blog-import-worker.php --status
```

The schema initializes automatically. The database account needs create and index permissions during initialization. There is no SQL file to import. The migration adds these tables and their indexes on SQLite or MySQL.

| Table | Purpose |
| --- | --- |
| `blog_import_batches` | Owner, file fingerprint, batch state, dates, update source fingerprint and a pending sitemap refresh |
| `blog_import_items` | One history row per eligible record, including source ID, slug, stage, attempts, lease, progress and errors |
| `blog_import_payloads` | Private post JSON and the checkpoint of successful image downloads |
| `blog_import_sources` | Stable mapping from WordPress site and post ID to the CMS post |
| `blog_post_categories` | All imported category assignments. The editor uses the first valid category as its primary category |

On an existing installation, initialization adds the nullable `blog_import_batches.update_source_hash` column automatically. The database account needs ALTER permission for this upgrade. Restart long-running workers after deployment. Older workers cannot claim the new update batches.

The XML importer stores records in the database. PHP discards the uploaded XML at the end of the request. The existing `blog_import_jobs` table remains in use for ZIP and JSON. If you used the earlier experimental `blog_import_queue`, its mixed image and post rows have no reliable source identity or leases. They remain untouched and the new worker ignores them. Re-upload any unfinished WXR exports and check the resulting list. Finish legacy ZIP or JSON batches before upgrading where possible.

## Run continuously with Supervisor

In aaPanel's process manager, create a Supervisor program named `blog-import`. Choose the project root for the working directory, the site account for the user, one process, automatic startup and automatic restart. Use this command.

```sh
/www/server/php/82/bin/php /www/wwwroot/example.com/bloggerist/admin/scripts/blog-import-worker.php --daemon --poll=3 --concurrency=1
```

An equivalent Supervisor configuration follows. Create a writable private log directory first.

```ini
[program:blog-import]
directory=/www/wwwroot/example.com/bloggerist
command=/www/server/php/82/bin/php admin/scripts/blog-import-worker.php --daemon --poll=3 --concurrency=1
user=www
numprocs=1
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopsignal=TERM
stopwaitsecs=150
redirect_stderr=true
stdout_logfile=/www/wwwlogs/blog-import-%(process_num)02d.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=3
```

Use **Start**, **Restart** and **Log** on the program in aaPanel. For the configuration above, the equivalent terminal commands are below. Restart after code or environment changes.

```sh
supervisorctl reread
supervisorctl update
supervisorctl status 'blog-import:*'
supervisorctl restart 'blog-import:*'
tail -n 100 /www/wwwlogs/blog-import-00.log
```

Each process handles one post at a time and downloads images sequentially. The default database-wide limit is one active post. To run two posts concurrently, set both `numprocs=2` and `--concurrency=2` on every instance, then reload Supervisor. Use the same limit for all workers. Start at one and monitor CPU, memory, database contention and the source host before increasing it. The limit is capped at eight. The idle polling interval accepts 1–60 seconds.

## Cron alternative

In aaPanel, create a **Shell Script** task scheduled every minute as the site account. Run the following command with the correct installation path. Use a single scheduling method.

```sh
/www/server/php/82/bin/php /www/wwwroot/example.com/bloggerist/admin/scripts/blog-import-worker.php --limit=20 --max-seconds=45 --concurrency=1 >> /www/wwwlogs/blog-import-cron.log 2>&1
```

Without arguments a run claims at most one post. The cron example allows up to 20 sequential claims and stops starting new work after 45 seconds. An active post can take longer. Overlapping runs share the same concurrency limit. Check the task history and `tail -n 100 /www/wwwlogs/blog-import-cron.log`. Configure log rotation for cron output.

## Monitor and recover

- Use the same admin account to reopen **Blogs**. The dashboard remembers the selected page and batch, offers recent imports, and polls every four seconds while visible and unfinished. **Refresh Status** fetches a snapshot. The status command prints totals across all accounts and batches. Logs include the batch ID, item ID, attempt and outcome.
- **Pause Queue** blocks new claims. **Resume Queue** permits claims again. **Cancel Pending** skips queued work, including delayed retries. Active posts finish normally. **Start Queue** restores cancelled items while retry data is available. These controls change database state. Start the operating system process separately if it is stopped.
- For a stuck queue check Supervisor or the cron log, PHP extensions, database configuration and storage permissions. Restart the worker after fixing the problem. Leases last 120 seconds and renew between downloads. When a worker exits unexpectedly, the next polling worker recovers the expired item and applies the retry delay. Do not clear locks manually.
- Failed post writes get up to three attempts with 15- and 30-second delays. After resolving the cause, use **Retry Failed** or **Retry** for one row. Image failures leave the blog in place with **Completed with Warnings**. **Retry images** reuses the successful download checkpoint. A missing source URL requires a corrected export.
- Successfully completed and duplicate items drop their staging records immediately. The worker cleans abandoned staging batches after an hour and retry data seven days after a batch finishes. Active and paused work stays available. History and source mappings remain. When retry data has expired, upload the export again after cleanup runs.
- Uploading an identical file under the same account reopens the existing batch. The first occurrence of a source ID or slug wins within a file. Later exports use the WordPress blog URL and post ID to recognize renamed posts, with a slug fallback for missing IDs. A matching unclaimed slug can update an existing blog. A slug mapped to a different source is skipped.
- Published posts stay published and future posts use the CMS scheduler. Private, pending and password-protected posts become drafts. The existing editor limits include 1 MiB of source HTML and 60,000 bytes of converted content per post. Split files exceeding 100 MiB, 50,000 WXR items or 20,000 eligible posts. A single XML item is limited to 4 MiB of field data and 50,000 nodes.
- The worker counts distinct remote image URLs per post, plus unusable references. It handles up to 256 remote URLs per post. It accepts HTTP and HTTPS on their standard ports, checks each [redirect target](https://curl.se/libcurl/c/CURLINFO_REDIRECT_URL.html) and [pins validated DNS addresses](https://curl.se/libcurl/c/CURLOPT_RESOLVE.html). Each transfer has a 5-second connection cap and shares a 20-second budget across up to three redirects. The system resolver uses the host's DNS timeout settings. The existing 3 MiB size and image type checks apply. Failed inline images retain their original links. A failed featured image leaves the previous or default image in place.
