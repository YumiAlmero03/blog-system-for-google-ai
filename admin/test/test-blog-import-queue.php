<?php
/** Run with PHP CLI, XML, SQLite, GD and mbstring. --mysql requires a fresh, explicitly configured test database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (($argv[1] ?? '') === '--crash-in-images') {
    require_once __DIR__ . '/../includes/blog-import-worker.php';
    blog_import_queue_process(blogs_pdo(), 1, static function (string $url) use ($argv) {
        if (str_ends_with($url, 'second.png')) exit(27);
        return $argv[2];
    });
    exit(1);
}
if (($argv[1] ?? '') === '--claim') {
    require_once __DIR__ . '/../includes/blog-import-worker.php';
    $pdo = blogs_pdo();
    fgets(STDIN);
    echo json_encode(blog_import_queue_claim($pdo), JSON_THROW_ON_ERROR);
    exit; // Simulate process death immediately after committing a claim.
}

$mysql = ($argv[1] ?? '') === '--mysql';
if ($mysql && (!preg_match('/^import_queue_test[a-z0-9_]*$/D', (string) getenv('MYSQL_DATABASE')) || !getenv('MYSQL_SOCKET'))) {
    throw new RuntimeException('Supply a disposable local MYSQL_SOCKET and empty MYSQL_DATABASE named import_queue_test…');
}
$dir = sys_get_temp_dir() . '/test-blog-queue-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
putenv('DB_TYPE=' . ($mysql ? 'mysql' : 'sqlite'));
putenv('APP_STORAGE_DIR=' . $dir);
putenv('SITE_BASE_URL=https://site.test');
putenv('BLOG_SITEMAP_OUTPUT_DIR=' . $dir);
require_once __DIR__ . '/../includes/blog-import-worker.php';

function queue_check(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}
function queue_rejected(callable $operation, string $label): void
{
    try { $operation(); }
    catch (InvalidArgumentException|RuntimeException $error) {
        if ($error instanceof PDOException) throw $error;
        return;
    }
    throw new RuntimeException($label);
}
function queue_remove(string $dir): void
{
    foreach (scandir($dir) as $name) {
        if ($name === '.' || $name === '..') continue;
        $child = $dir . '/' . $name;
        is_dir($child) ? queue_remove($child) : unlink($child);
    }
    rmdir($dir);
}
function queue_fixture(int $id, string $slug, string $body = 'Body', string $extra = '', string $title = 'Article'): string
{
    return "<item><title>$title</title><wp:post_type>post</wp:post_type><wp:post_id>$id</wp:post_id>"
        . "<wp:post_name>$slug</wp:post_name><wp:status>publish</wp:status><category domain=\"category\">News</category>"
        . "<content:encoded><![CDATA[$body]]></content:encoded>$extra</item>";
}
const QUEUE_HEADER = '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://source.test/</wp:base_blog_url>';
const QUEUE_FOOTER = '</channel></rss>';
function queue_stage(PDO $pdo, string $items, bool $updateOnly = false): array
{
    $path = blog_storage_dir() . '/sample.xml';
    file_put_contents($path, QUEUE_HEADER . $items . QUEUE_FOOTER);
    return blog_import_start($pdo, $path, 'xml', 'alice', $updateOnly);
}
function queue_race(): array
{
    $workers = [];
    for ($i = 0; $i < 2; $i++) {
        $proc = proc_open([PHP_BINARY, __FILE__, '--claim'], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
        $workers[] = [$proc, $pipes];
    }
    foreach ($workers as [, $pipes]) { fwrite($pipes[0], "\n"); fclose($pipes[0]); }
    $claims = [];
    foreach ($workers as [$proc, $pipes]) {
        $body = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        queue_check(proc_close($proc) === 0, 'Child claim failed ' . $errors);
        $claim = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if ($claim) $claims[] = $claim;
    }
    return $claims;
}

$images = [];
try {
    $pdo = blogs_pdo();
    blog_import_queue_init($pdo);
    blog_import_queue_init($pdo);
    $count = static fn(string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    queue_check($count('blog_posts') + $count('blog_import_batches') === 0, 'Use a clean test database');
    $file = $dir . '/large.xml';
    foreach (['<rss/>', QUEUE_HEADER . QUEUE_FOOTER, QUEUE_HEADER . queue_fixture(1, 'x'),
        '<!DOCTYPE rss [<!ENTITY test SYSTEM "file:///not-a-file">]>' . QUEUE_HEADER . queue_fixture(1, 'x') . QUEUE_FOOTER,
        QUEUE_HEADER . queue_fixture(1, 'x') . QUEUE_FOOTER . '<oops>'] as $invalid) {
        file_put_contents($file, $invalid);
        queue_rejected(fn() => blog_import_start($pdo, $file, 'xml', 'alice'), 'Unsafe or malformed WXR accepted');
    }
    queue_check(!$count('blog_import_batches') && !$count('blog_import_items'), 'Invalid imports leave no work');

    $f = fopen($file, 'wb');
    fwrite($f, QUEUE_HEADER);
    for ($i = 1; $i <= 721; $i++) fwrite($f, queue_fixture($i, 'post-' . $i, '<p>' . str_repeat('content ', 2048) . '</p>'));
    fwrite($f, QUEUE_FOOTER);
    fclose($f);
    $start = microtime(true);
    $first = blog_import_start($pdo, $file, true, 'alice');
    $batch = $first['jobId'];
    printf("Staged 721 posts in %.2fs, PHP peak %.1f MiB\n", microtime(true) - $start, memory_get_peak_usage(true) / 1048576);
    queue_check($first['stats']['queued'] === 721 && count($first['items']) === 20 && $count('blog_posts') === 0, 'Only stage on upload');
    queue_check($count('blog_import_payloads') === 721 && !isset($first['items'][0]['record_json']), 'Private, persistent staging');
    queue_check(blog_import_start($pdo, $file, 'xml', 'alice')['jobId'] === $batch && $count('blog_import_items') === 721, 'Deduplicate upload');
    $view = blog_import_queue_view(blog_import_status_pdo(), 'alice', null, 37);
    queue_check($view['jobId'] === $batch && count($view['items']) === 1 && $view['items'][0]['slug'] === 'post-721', 'Reconnect from a new connection with pagination');
    queue_rejected(fn() => blog_import_queue_view($pdo, 'bob', $batch), 'Read another account');
    queue_rejected(fn() => blog_import_queue_control($pdo, 'bob', $batch, 'cancel'), 'Controlled another account');
    blog_import_queue_control($pdo, 'alice', $batch, 'pause');
    queue_check(blog_import_queue_process($pdo) === null, 'Pause prevents claims');
    blog_import_queue_control($pdo, 'alice', $batch, 'resume');
    queue_check(blog_import_queue_process($pdo)['status'] === 'completed' && $count('blog_posts') === 1, 'One blog per run');

    $claims = queue_race();
    queue_check(count($claims) === 1 && (int) $claims[0]['position_no'] === 2, 'Default global concurrency of one');
    $abandoned = $claims[0];
    $other = blog_import_queue_claim($pdo, 2);
    queue_check($other && $other['id'] !== $abandoned['id'], 'Two slots claim different items');
    blog_import_queue_run_item($pdo, $other);
    $pdo->exec('UPDATE blog_import_items SET lease_until=1 WHERE lease_until IS NOT NULL');
    blog_import_queue_control($pdo, 'alice', $batch, 'pause');
    queue_check(blog_import_queue_claim($pdo) === null, 'Expired items respect pause');
    $pdo->exec("UPDATE blog_import_items SET available_at=0 WHERE stage='retry'");
    blog_import_queue_control($pdo, 'alice', $batch, 'resume');
    $replacement = blog_import_queue_claim($pdo);
    queue_check($replacement['id'] === $abandoned['id'] && $replacement['lock_token'] !== $abandoned['lock_token'], 'Recover crashed claim');
    queue_rejected(fn() => blog_import_queue_run_item($pdo, $abandoned), 'Stale worker saved a post');
    blog_import_queue_run_item($pdo, $replacement);
    for ($i = 3; $i < 721; $i++) queue_check(blog_import_queue_process($pdo)['status'] === 'completed', "Processing item $i");
    queue_check($count('blog_posts') === 721 && !$count('blog_import_payloads'), 'All posts persisted and payloads cleaned');
    queue_check(blog_import_queue_view($pdo, 'alice', $batch)['done'] && blog_import_queue_process($pdo) === null, 'Queue drains fully');
    queue_check(blog_import_start($pdo, $file, 'xml', 'alice')['done'], 'Completed upload remains idempotent');

    $dupes = queue_stage($pdo, queue_fixture(1, 'renamed') . queue_fixture(1, 'another') . queue_fixture(800, 'renamed') . queue_fixture(801, 'post-2'));
    queue_check($dupes['stats']['skipped'] === 2 && $dupes['stats']['queued'] === 2, 'Duplicate source ID and slug in file');
    queue_check(blog_import_queue_process($pdo)['status'] === 'completed' && blog_import_queue_process($pdo)['status'] === 'skipped', 'Source rename and unrelated slug conflict');
    queue_check($count('blog_posts') === 721 && $pdo->query("SELECT slug FROM blog_posts WHERE id='post-1'")->fetchColumn() === 'renamed', 'Source identity is stable');

    $fixture = imagecreatetruecolor(8, 8);
    imagesetpixel($fixture, 0, 0, random_int(1, 0xffffff));
    imagesetpixel($fixture, 1, 0, random_int(1, 0xffffff));
    imagepng($fixture, $dir . '/valid.png');
    $png = file_get_contents($dir . '/valid.png');
    $path = '/uploads/blogs/' . substr(hash('sha256', $png), 0, 32) . '.png';
    foreach ([dirname(__DIR__), dirname(__DIR__, 2)] as $root) {
        queue_check(!file_exists($root . $path), 'Unexpected test file collision');
        $images[] = $root . $path;
    }
    $imagePost = queue_fixture(900, 'pictures', '<p>Body</p><a href="https://example.test"><img src="/cover.png"></a><img data-src="https://source.test/gone.png">', <<<'XML'
<dc:creator>alice</dc:creator><wp:post_date_gmt>2020-01-01 00:00:00</wp:post_date_gmt><wp:post_modified_gmt>2020-02-01 00:00:00</wp:post_modified_gmt>
<category domain="category">Sports</category><category domain="post_tag">Football</category>
<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>999</wp:meta_value></wp:postmeta>
<wp:postmeta><wp:meta_key>_yoast_wpseo_title</wp:meta_key><wp:meta_value>My title</wp:meta_value></wp:postmeta>
<wp:postmeta><wp:meta_key>_yoast_wpseo_metadesc</wp:meta_key><wp:meta_value>My excerpt</wp:meta_value></wp:postmeta>
<wp:postmeta><wp:meta_key>_yoast_wpseo_focuskw</wp:meta_key><wp:meta_value>SEO</wp:meta_value></wp:postmeta>
XML) . '<item><wp:post_id>999</wp:post_id><wp:post_type>attachment</wp:post_type><wp:attachment_url>https://source.test/cover.png</wp:attachment_url></item>'
        . '<wp:author><wp:author_login>alice</wp:author_login><wp:author_display_name>Alice Writer</wp:author_display_name></wp:author>';
    $pictures = queue_stage($pdo, $imagePost);
    queue_check($pictures['imagesTotal'] === 2 && $pictures['total'] === 1, 'Late attachment, featured and inline deduplication');
    $seen = [];
    $unlocked = true;
    $simulate = static function (string $url) use (&$seen, &$unlocked, $png, $pdo, $pictures): string {
        $seen[] = $url;
        $view = blog_import_queue_view($pdo, 'alice', $pictures['jobId']);
        $unlocked = $unlocked && !$pdo->inTransaction() && $view['items'][0]['status'] === 'uploading_images'
            && (int) $pdo->query("SELECT COUNT(*) FROM blog_posts WHERE slug='pictures'")->fetchColumn() === 1;
        if (!app_db_is_mysql($pdo)) {
            $check = new PDO('sqlite:' . blogs_db_path());
            $check->exec('BEGIN IMMEDIATE');
            $check->exec('ROLLBACK');
        } else {
            $unlocked = $unlocked && (bool) $pdo->query("SELECT IS_FREE_LOCK(SHA2(CONCAT(DATABASE(),':app:write'),256))")->fetchColumn();
        }
        if (str_ends_with($url, 'gone.png')) throw new RuntimeException('HTTP 404');
        return blog_import_localize_remote_image($url, static function ($url, $path) use ($png) {
            blog_import_download_image($url, $path, static fn() => ['93.184.216.34'], static function ($url, $addresses, $timeout, $write) use ($png) {
                queue_check($addresses === ['source.test:443:93.184.216.34'] && $timeout <= 20000, 'DNS pinned, timeout bounded');
                $write(null, $png);
                return [200, null];
            });
        });
    };
    $result = blog_import_queue_process($pdo, 1, $simulate);
    $post = $pdo->query("SELECT * FROM blog_posts WHERE slug='pictures'")->fetch();
    queue_check($unlocked && $result['status'] === 'warnings' && count($seen) === 2, 'Independent, sequential downloads outside locks');
    queue_check($post['featured_image'] === $path && str_contains($post['content'], $path) && str_contains($post['content'], 'gone.png'), 'Local image with broken fallback');
    queue_check($post['author'] === 'Alice Writer' && $post['excerpt'] === 'My excerpt' && $post['seo_title'] === 'My title' && $post['focus_keyphrase'] === 'SEO', 'Author and SEO');
    queue_check($post['status'] === 'published' && (int) $post['published_at'] === 1577836800 && (int) $post['updated_at'] === 1580515200, 'Publication and dates');
    queue_check($count('blog_post_tags') === 1 && (int) $pdo->query("SELECT COUNT(*) FROM blog_post_categories WHERE post_id='pictures'")->fetchColumn() === 2, 'Tags and categories');
    foreach ($images as $image) queue_check(file_get_contents($image) === $png, 'Stored validated content');
    $view = blog_import_queue_view($pdo, 'alice', $pictures['jobId']);
    queue_check($view['stats']['imagesDownloaded'] === 1 && $view['stats']['imagesFailed'] === 1 && !$view['stats']['failed'], 'Separate image and blog failures');
    blog_import_queue_control($pdo, 'alice', $pictures['jobId'], 'retry_item', (int) $pictures['items'][0]['id']);
    $retry = blog_import_queue_process($pdo, 1, static function ($url) use (&$seen, $png) {
        $seen[] = $url;
        return blog_import_localize_remote_image($url, static fn($url, $out) => file_put_contents($out, $png));
    });
    queue_check($retry['status'] === 'completed' && count($seen) === 3 && $seen[2] === $seen[1] && $count('blog_posts') === 722, 'Resume only failed image, reuse content hash');
    queue_check(substr_count($pdo->query("SELECT content FROM blog_posts WHERE slug='pictures'")->fetchColumn(), $path) === 2, 'Both localized URLs share a file');
    queue_stage($pdo, queue_fixture(901, 'missing', '<img><p>Still here</p>'));
    queue_check(blog_import_queue_process($pdo)['status'] === 'warnings', 'Missing image is a warning');

    $interrupted = queue_stage($pdo, queue_fixture(905, 'crash', '<img src="/first.png"><img src="/second.png">'));
    $child = proc_open([PHP_BINARY, __FILE__, '--crash-in-images', $path], [], $pipes);
    queue_check(proc_close($child) === 27, 'Crash after one download');
    $view = blog_import_queue_view($pdo, 'alice', $interrupted['jobId']);
    queue_check($view['stats']['processing'] === 1 && $view['stats']['imagesDownloaded'] === 1, 'Per-image checkpoint committed');
    $pdo->exec("UPDATE blog_import_items SET lease_until=1 WHERE status='uploading_images'");
    queue_check(blog_import_queue_claim($pdo) === null, 'Backoff after interrupted image upload');
    $pdo->exec("UPDATE blog_import_items SET available_at=0 WHERE stage='retry'");
    $redownloads = [];
    blog_import_queue_process($pdo, 1, static function (string $url) use (&$redownloads, $path) {
        $redownloads[] = $url;
        return $path;
    });
    queue_check($redownloads === ['https://source.test/second.png'] &&
        substr_count($pdo->query("SELECT content FROM blog_posts WHERE slug='crash'")->fetchColumn(), $path) === 2, 'Resume interrupted images without duplicates');

    $publicDns = static fn() => ['93.184.216.34'];
    foreach (['http://localhost/private', 'http://127.0.0.1/', 'http://169.254.169.254/', 'http://10.1.2.3/',
        'http://2130706433/', 'http://0x7f000001/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/',
        'http://[fd00::1]/', 'http://[64:ff9b::7f00:1]/', 'http://100.64.0.1/', 'http://224.1.1.1/',
        'file:///tmp/file', 'https://user@source.test/', 'https://source.test:8080/a', 'http://source.test\\@example.test/'] as $url) {
        queue_rejected(fn() => blog_import_image_target($url, $publicDns), 'Accepted unsafe URL ' . $url);
    }
    queue_rejected(fn() => blog_import_image_target('https://source.test/', static fn() => ['8.8.8.8', '192.168.1.1']), 'Mixed DNS answers');
    $requests = 0;
    $redirect = static function () use (&$requests) { $requests++; return [302, 'http://127.0.0.1/private']; };
    queue_rejected(fn() => blog_import_download_image('https://source.test/a', $dir . '/image', $publicDns, $redirect), 'Private redirect accepted');
    queue_check($requests === 1, 'Redirect target blocked before connecting');
    queue_rejected(fn() => blog_import_localize_remote_image('https://source.test/a', static fn($url, $out) => file_put_contents($out, '<html>not an image</html>')), 'Bad MIME');
    $oversized = static function ($url, $addresses, $timeout, $write) {
        $write(null, str_repeat('a', BLOG_IMPORT_MAX_IMAGE_BYTES));
        $write(null, 'one more byte');
        return [200, null];
    };
    queue_rejected(fn() => blog_import_download_image('https://source.test/a', $dir . '/image', $publicDns, $oversized), 'Oversized image accepted');
    queue_check(filesize($dir . '/image') <= BLOG_IMPORT_MAX_IMAGE_BYTES, 'Enforce byte cap while writing');

    queue_stage($pdo, queue_fixture(906, 'edited', '<img src="/same.png">',
        '<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>1000</wp:meta_value></wp:postmeta>', str_repeat('a', 159) . '🍀')
        . '<item><wp:post_id>1000</wp:post_id><wp:post_type>attachment</wp:post_type><wp:attachment_url>https://source.test/same.png</wp:attachment_url></item>');
    blog_import_queue_process($pdo, 1, static function () use ($pdo, $path) {
        $pdo->exec("UPDATE blog_posts SET content='Edited',featured_image='/uploads/blogs/manual.png' WHERE slug='edited'");
        return $path;
    });
    $editedPost = $pdo->query("SELECT title,content,featured_image FROM blog_posts WHERE slug='edited'")->fetch();
    queue_check($editedPost['content'] === 'Edited' && $editedPost['featured_image'] === '/uploads/blogs/manual.png', 'Preserve edits made during downloads');
    queue_check($editedPost['title'] === str_repeat('a', 159), 'Preserve whole UTF-8 characters at the CMS limit');

    $bad = queue_stage($pdo, queue_fixture(902, 'invalid', 'body', '', '') . queue_fixture(903, 'later'));
    $id = $bad['jobId'];
    for ($n = 1; $n <= 3; $n++) {
        $before = time();
        $failure = blog_import_queue_process($pdo);
        $row = blog_import_queue_view($pdo, 'alice', $id)['items'][0];
        queue_check($failure['attempt'] === $n && $row['last_error'], 'Attempts and last error persisted');
        if ($n === 1) queue_check(blog_import_queue_process($pdo)['status'] === 'completed', 'Other posts proceed during backoff');
        if ($n < 3) {
            queue_check($row['stage'] === 'retry' && $row['available_at'] >= $before + 15 * 2 ** ($n-1) && blog_import_queue_claim($pdo) === null, 'Exponential retry delay');
            $pdo->exec("UPDATE blog_import_items SET available_at=0 WHERE stage='retry'");
        } else queue_check($row['status'] === 'failed', 'Stop retrying at three attempts');
    }
    blog_import_queue_control($pdo, 'alice', $id, 'retry_failed');
    queue_check(blog_import_queue_view($pdo, 'alice', $id)['stats']['queued'] === 1, 'Manual retry');
    blog_import_queue_control($pdo, 'alice', $id, 'cancel');
    queue_check(blog_import_queue_view($pdo, 'alice', $id)['stats']['cancelled'] === 1, 'Cancel only pending');
    blog_import_queue_control($pdo, 'alice', $id, 'start');
    queue_check(blog_import_queue_view($pdo, 'alice', $id)['stats']['queued'] === 1, 'Start cancelled items');
    blog_import_queue_control($pdo, 'alice', $id, 'cancel');
    $example = 'Pacers vs Trail Blazers Prediction | How the Teams Match Up';
    $description = 'See how the Pacers vs Trail Blazers compare ahead of tipoff, with a detailed prediction, matchup analysis, and key factors to watch.';
    $seo = '<wp:postmeta><wp:meta_key>_bybet_seo_title</wp:meta_key><wp:meta_value><![CDATA[' . $example . ' - BYBET]]></wp:meta_value></wp:postmeta>'
        . '<wp:postmeta><wp:meta_key>_bybet_meta_description</wp:meta_key><wp:meta_value><![CDATA[' . $description . ']]></wp:meta_value></wp:postmeta>';
    $body = '<p><a href="https://partner.test/go?ref=1&amp;src=2" rel="nofollow"><img src="/cover.webp" alt="Cover"></a></p>'
        . '<h2>FAQ</h2><p><strong>More?</strong><br>See <a href="/sports/">sports</a>.</p><a href="javascript:void(0)">Unsafe</a>';
    $sample = queue_fixture(2730, 'pacers-preview', $body, '<link>https://source.test/pacers/</link>' . $seo, $example)
        . queue_fixture(2731, 'preview-empty', '<p>A &amp; B</p>', str_replace($description, '', $seo), '<![CDATA[Preview &amp; fallback]]>');
    $review = queue_stage($pdo, $sample);
    $job = $review['jobId'];
    $item = (int) $review['items'][0]['id'];
    $before = $count('blog_posts');
    queue_check($review['status'] === 'review' && $review['stats']['fallbacks'] === 1 && blog_import_queue_claim($pdo) === null, 'Wait for BYBET review before worker claims');
    queue_check(queue_stage($pdo, $sample)['jobId'] === $job, 'Repeat upload stays in review');
    queue_rejected(fn() => blog_import_queue_control($pdo, 'alice', $job, 'resume'), 'Resume bypassed review');
    queue_rejected(fn() => blog_import_queue_review($pdo, 'bob', $job, $item), 'Read another owner preview');
    queue_rejected(fn() => blog_import_queue_review($pdo, 'alice', $id, $item), 'Read preview through a different batch');
    $filter = blog_import_queue_view(blog_import_status_pdo(), 'alice', $job, 1, true);
    queue_check($filter['visible'] === 1 && $filter['total'] === 2 && $filter['items'][0]['title'] === 'Preview & fallback', 'Missing SEO filter preserves global counts');
    $preview = blog_import_queue_review(blog_import_status_pdo(), 'alice', $job, $item)['review'];
    queue_check($preview['seoTitle'] === $example . ' - BYBET' && $preview['description'] === $description && $preview['permalink'] === 'https://source.test/pacers/', 'Review matches the WordPress SEO fields');
    queue_check($preview['linksTotal'] === 2 && $preview['links'][0]['image'] && $preview['links'][0]['nofollow']
        && $preview['links'][0]['url'] === 'https://partner.test/go?ref=1&src=2' && $preview['links'][1]['label'] === 'sports', 'Preview includes safe linked images and FAQ references');
    queue_check($count('blog_posts') === $before && !isset($preview['wordpressHtml']), 'Preview is read-only');
    blog_import_queue_control($pdo, 'alice', $job, 'start');
    $downloaded = [];
    blog_import_queue_process($pdo, 1, static function ($url) use (&$downloaded, $path) { $downloaded[] = $url; return $path; });
    blog_import_queue_process($pdo);
    $saved = $pdo->query("SELECT * FROM blog_posts WHERE slug='pacers-preview'")->fetch();
    queue_check($saved['title'] === $example && $saved['seo_title'] === $preview['seoTitle'] && $saved['excerpt'] === $description, 'Worker keeps SEO separate from post title');
    queue_check($downloaded === ['https://source.test/cover.webp'] && str_contains($saved['content'], '[![Cover](' . $path . ')](https://partner.test/go?ref=1&src=2){nofollow}')
        && str_contains($saved['content'], '[sports](/sports/)'), 'Only localize image sources, preserving links');
    queue_check(blog_import_queue_view($pdo, 'alice', $job)['done'] && $count('blog_posts') === $before + 2, 'Start Queue processes all reviewed posts');

    // Reparse an already completed file, retaining IDs, migrated links and local assets.
    $pdo->exec("UPDATE blog_posts SET slug='renamed-pacers',status='draft',seo_title='Old SEO',excerpt='Old description',
        countdown_enabled=1,featured_image='/uploads/blogs/existing.png' WHERE id='pacers-preview'");
    $pdo->exec("UPDATE blog_posts SET excerpt='Custom description' WHERE slug='preview-empty'");
    $update = queue_stage($pdo, $sample, true);
    $updateId = $update['jobId'];
    queue_check($update['updateOnly'] && $update['status']==='review' && $updateId !== $job && !$update['imagesTotal']
        && blog_import_queue_claim($pdo) === null, 'Update gets a separate review without downloads');
    queue_check(queue_stage($pdo, $sample, true)['jobId'] === $updateId && queue_stage($pdo, $sample)['jobId'] === $job, 'Deduplicate uploads within each mode');
    $preview = blog_import_queue_review(blog_import_status_pdo(), 'alice', $updateId, (int) $update['items'][0]['id'])['review'];
    queue_check($preview['current']['slug'] === 'renamed-pacers' && $preview['current']['seoTitle'] === 'Old SEO'
        && $preview['description'] === $description && str_contains($preview['content'], $path), 'Update preview shows current and proposed values');
    $fallbackPreview = blog_import_queue_review($pdo, 'alice', $updateId, (int) $update['items'][1]['id'])['review'];
    queue_check($fallbackPreview['description'] === 'Custom description' && $fallbackPreview['sources']['description'] === 'existing', 'Blank XML description keeps existing value');
    blog_import_queue_control($pdo, 'alice', $updateId, 'start');
    $noDownload = static fn() => throw new RuntimeException('Unexpected download');
    queue_check(blog_import_queue_process($pdo, 1, $noDownload)['status'] === 'completed'
        && blog_import_queue_process($pdo, 1, $noDownload)['status'] === 'completed', 'Existing only re-import completes');
    $saved = $pdo->query("SELECT * FROM blog_posts WHERE id='pacers-preview'")->fetch();
    queue_check($saved['title'] === $example && $saved['seo_title'] === $preview['seoTitle'] && $saved['excerpt'] === $description
        && $saved['slug'] === 'renamed-pacers' && $saved['status'] === 'draft' && $saved['countdown_enabled']
        && $saved['content'] === $preview['content'] && $saved['featured_image'] === '/uploads/blogs/existing.png'
        && $count('blog_posts') === $before + 2, 'Preserve CMS fields and never insert on update');
    $again = queue_stage($pdo, $sample, true);
    queue_check($again['jobId'] !== $updateId && blog_import_queue_view($pdo, 'alice', $updateId)['done'], 'Repeat an explicit update while keeping history');
    $pdo->exec("UPDATE blog_posts SET content='Newer edit' WHERE id='pacers-preview'");
    $pdo->exec("DELETE FROM blog_posts WHERE id='preview-empty'");
    blog_import_queue_control($pdo, 'alice', $again['jobId'], 'start');
    queue_check(blog_import_queue_process($pdo)['status'] === 'skipped' && blog_import_queue_process($pdo)['status'] === 'skipped'
        && $pdo->query("SELECT content FROM blog_posts WHERE id='pacers-preview'")->fetchColumn() === 'Newer edit'
        && $count('blog_posts') === $before + 1, 'Skip concurrent edits and deleted targets');
    $unmatched = queue_stage($pdo, queue_fixture(9001, 'not-imported') . queue_fixture(9002, 'renamed-pacers'), true);
    queue_check($unmatched['done'] && $unmatched['stats']['skipped'] === 2 && !blog_import_queue_claim($pdo), 'Unknown or conflicting sources are skipped');

    $legacy = queue_fixture(9003, 'legacy-blog', '<a href="https://source.test/news/?a=1&amp;b=2">News</a>'
        . '<h2>FAQ</h2><p><strong>More?</strong><br><a href="https://source.test/more/">Here</a></p>');
    $pending = $legacy . queue_fixture(9004, 'missing-post');
    $oldJob = queue_stage($pdo, $pending);
    blog_import_queue_process($pdo);
    $pdo->exec("DELETE FROM blog_import_sources WHERE post_id='legacy-blog'");
    $pdo->exec("UPDATE blog_posts SET content='[News](https://new.test/news/?a=1&b=2)' WHERE id='legacy-blog'");
    $repair = queue_stage($pdo, $pending, true);
    queue_check($repair['pendingOriginal'] === 1 && $repair['stats']['queued'] === 1 && $repair['stats']['skipped'] === 1, 'Match a legacy slug and expose pending jobs');
    blog_import_queue_control($pdo, 'alice', $repair['jobId'], 'start');
    queue_check(blog_import_queue_process($pdo)['batch'] === $repair['jobId'] && blog_import_queue_claim($pdo) === null
        && blog_import_queue_view($pdo, 'alice', $oldJob['jobId'])['status'] === 'paused', 'Original unimported posts stay pending');
    queue_check(str_contains($pdo->query("SELECT content FROM blog_posts WHERE id='legacy-blog'")->fetchColumn(), '[Here](https://new.test/more/)'), 'Restore links on the migrated site');
    blog_import_queue_control($pdo, 'alice', $oldJob['jobId'], 'cancel');
    $cancelReview = queue_stage($pdo, queue_fixture(2732, 'cancel-review', 'body', $seo));
    blog_import_queue_control($pdo, 'alice', $cancelReview['jobId'], 'cancel');
    queue_check(blog_import_queue_view($pdo, 'alice', $cancelReview['jobId'])['done'], 'Cancelling a review closes the batch');
    $pdo->exec("UPDATE blog_import_batches SET completed_at=1 WHERE status='finished'");
    blog_import_queue_cleanup($pdo);
    queue_check(!$count('blog_import_payloads') && blog_import_queue_view($pdo, 'alice', $id)['done'], 'Expire staging but keep history');
    queue_check(!$pdo->inTransaction(), 'No leaked transaction');
    echo "WordPress background queue tests passed.\n";
} finally {
    foreach ($images as $image) if (is_file($image)) unlink($image);
    queue_remove($dir);
}
