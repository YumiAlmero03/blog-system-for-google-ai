# Tests

All automated test scripts live here. Run commands from the `www` directory:

```sh
php admin/test/test-blog-import-batches.php
php -d memory_limit=64M admin/test/test-blog-import-queue.php
node admin/test/test-blog-import-browser.cjs
php admin/test/test-blog-wordpress-import.php
node admin/test/test-blog-import-client.cjs
python3 admin/test/test-updater.py
php admin/test/test-blog-demo-search.php
node admin/test/test-blog-demo-search-client.cjs
php admin/test/test-game-ph-recheck.php
php admin/test/test-game-sitemaps.php
node admin/test/test-game-ph-recheck-client.cjs
```

PHP tests require PHP CLI and the extensions used by the feature being tested (including SQLite, XML, ZIP, and GD for import tests). JavaScript tests use Node.js. Browser tests additionally require Chrome/Chromium and may accept `CHROME_BINARY`.

The queue test uses a disposable SQLite database by default. It exercises 721 posts, competing PHP processes, a crash during a download, backoff and image validation using offline fixtures. The three logged post errors exercise the retry limit. To repeat on MySQL, set `MYSQL_SOCKET`, `MYSQL_USER`, `MYSQL_PASSWORD` and `MYSQL_DATABASE` explicitly for a fresh, disposable local database whose name begins with `import_queue_test`. Then run `php admin/test/test-blog-import-queue.php --mysql`. This leaves the MySQL test data in that database. The browser test uses a temporary PHP server, Chrome profile and SQLite database.

For the chat socket integration test, install the relay's dependencies first:

```sh
npm ci --prefix admin/scripts/chat-socket
node admin/test/test-chat-socket.mjs
```

Some integration tests start local HTTP servers. The test directory is blocked from web access by the site's Apache configuration; include `/admin/test/` in equivalent Nginx private-path rules.

Maintenance tools and production workers remain in `admin/scripts` and the plugin script directories.

The updater test builds and installs a small fixture in a temporary directory. It checks frontend preservation, backend cleanup/backups, private runtime files, SQLite data, and web-readable code permissions under umask `077`; it does not update this site.
