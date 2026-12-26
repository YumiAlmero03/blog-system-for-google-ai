<?php
/**
 * Checks that all public file generation (blog sitemap, game sitemaps, sitemap index,
 * robots.txt, llms.txt, .htaccess, static routes) targets the outer public web root outside `bloggerist/`.
 *
 * Uses temporary storage and output directories so live site files are not modified.
 *
 * Run from www: php bloggerist/admin/test/test-public-root-generation.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$tmp = sys_get_temp_dir() . '/pub-gen-test-' . bin2hex(random_bytes(6));
mkdir($tmp . '/storage', 0700, true);
mkdir($tmp . '/public', 0700, true);

putenv('APP_STORAGE_DIR=' . $tmp . '/storage');
putenv('DB_TYPE=sqlite');
putenv('SITE_BASE_URL=https://example.test');
putenv('BLOG_SITEMAP_OUTPUT_DIR=' . $tmp . '/public');
putenv('GAME_SITEMAP_OUTPUT_DIR=' . $tmp . '/public');

require_once __DIR__ . '/../includes/blog-sitemap.php';
require_once __DIR__ . '/../plugin/games/scripts/generate-game-sitemaps.php';
require_once __DIR__ . '/../scripts/generate-llms.php';

$checks = 0;
function pub_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $checks++;
}

function pub_cleanup(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

function pub_run_seo_generator(string ...$options): string
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../scripts/generate-seo-files.php', '--skip-games', '--skip-llms', ...$options],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch the SEO generator.');
    }

    $log = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    pub_check(proc_close($process) === 0, 'SEO generator succeeds. ' . trim($log));
    return $log;
}

try {
    // 1. Default site_root_path resolves outside bloggerist/ when installed inside a website root.
    $installRoot = realpath(bloggerist_root_path());
    $resolvedSiteRoot = realpath(site_root_path());
    if (strtolower(basename((string) $installRoot)) === 'bloggerist' && is_file(dirname((string) $installRoot) . '/index.html')) {
        pub_check($resolvedSiteRoot === realpath(dirname((string) $installRoot)), 'site_root_path() resolves outside bloggerist/ to outer webroot');
        pub_check($resolvedSiteRoot !== $installRoot, 'site_root_path() differs from bloggerist_root_path()');
    }

    // 2. Explicit PUBLIC_ROOT_DIR override works.
    putenv('PUBLIC_ROOT_DIR=' . $tmp . '/public');
    pub_check(realpath(site_root_path()) === realpath($tmp . '/public'), 'PUBLIC_ROOT_DIR overrides site_root_path()');

    // 3. Creating a published blog post auto-generates sitemap-blog.xml, sitemap-index.xml, and robots.txt in public root.
    file_put_contents($tmp . '/public/robots.txt', "User-agent: *\nAllow: /\n");
    file_put_contents($tmp . '/public/sitemap-pages.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"><url><loc>https://example.test/</loc></url></urlset>\n");
    $post = blog_normalize_existing([
        'slug' => 'outside-root-post',
        'title' => 'Outside Root Post',
        'category' => 'Guides',
        'excerpt' => 'Generated outside bloggerist',
        'content' => 'Body content',
        'status' => 'published',
    ]);
    blogs_upsert($post);

    pub_check(is_file($tmp . '/public/sitemap-blog.xml'), 'Blog upsert generates sitemap-blog.xml in public root');
    $blogXml = (string) file_get_contents($tmp . '/public/sitemap-blog.xml');
    pub_check(str_contains($blogXml, 'https://example.test/blogs/') && str_contains($blogXml, 'https://example.test/blog/outside-root-post/'), 'sitemap-blog.xml lists /blogs/ and published post URL');
    pub_check(is_file($tmp . '/public/sitemap-index.xml'), 'sitemap-index.xml created in public root');
    $indexXml = (string) file_get_contents($tmp . '/public/sitemap-index.xml');
    pub_check(str_contains($indexXml, 'https://example.test/sitemap-blog.xml') && str_contains($indexXml, 'https://example.test/sitemap-pages.xml'), 'sitemap-index.xml references /sitemap-blog.xml and /sitemap-pages.xml');
    $robots = (string) file_get_contents($tmp . '/public/robots.txt');
    pub_check(str_contains($robots, 'Allow: /') && str_contains($robots, 'Sitemap: https://example.test/sitemap-index.xml'), 'robots.txt preserved and updated with sitemap-index.xml');
    pub_check(!is_file($tmp . '/public/.blog-sitemap.lock'), 'Blog sitemap lock is kept out of public root');

    // 4. Draft posts are excluded; deleting the published post updates sitemap-blog.xml automatically.
    $draft = blog_normalize_existing([
        'slug' => 'hidden-draft',
        'title' => 'Hidden Draft',
        'category' => 'Guides',
        'excerpt' => 'Draft',
        'content' => 'Draft body',
        'status' => 'draft',
    ]);
    blogs_upsert($draft);
    pub_check(!str_contains((string) file_get_contents($tmp . '/public/sitemap-blog.xml'), 'hidden-draft'), 'Draft post excluded from sitemap-blog.xml');

    // 5. Game sitemap generation preserves sitemap-blog.xml without duplicating sitemap-blog.php.
    file_put_contents($tmp . '/public/sitemap-blog.php', '<?php');
    $gamesDb = games_db_path();
    blogs_pdo();
    $gPdo = new PDO('sqlite:' . $gamesDb);
    $gPdo->exec("INSERT INTO games(api_id,name,slug,provider_slug,published,done_processing,is_viewable,restrictions) VALUES(1,'Sample Game','sample-game','prov',1,1,1,'[]')");
    $gRes = generate_game_sitemaps($gamesDb, $tmp . '/public');
    pub_check($gRes['eligible'] === 1 && is_file($tmp . '/public/sitemap-games-1.xml'), 'Game sitemap generated in public root');
    $indexAfterGames = (string) file_get_contents($tmp . '/public/sitemap-index.xml');
    pub_check(str_contains($indexAfterGames, 'https://example.test/sitemap-blog.xml') && !str_contains($indexAfterGames, 'sitemap-blog.php'), 'sitemap-index.xml keeps sitemap-blog.xml without duplicating sitemap-blog.php');
    pub_check(str_contains($indexAfterGames, 'https://example.test/sitemap-games-1.xml'), 'sitemap-index.xml includes sitemap-games-1.xml');
    pub_check(!is_file($tmp . '/public/.game-sitemaps.lock'), 'Game sitemap lock is kept out of public root');

    // 6. llms.txt reads local sitemap-index.xml -> sitemap-blog.xml from public root and publishes llms.txt without a public .lock file.
    $llmsUrls = llms_sitemap_urls(
        $tmp . '/public/sitemap-index.xml',
        'https://example.test',
        static function (string $url): string {
            throw new RuntimeException('Should have read local XML instead of fetching ' . $url);
        },
        $tmp . '/public'
    );
    pub_check(in_array('https://example.test/blog/outside-root-post/', $llmsUrls, true) && in_array('https://example.test/game/sample-game/', $llmsUrls, true), 'llms.txt discovers blog and game URLs directly from local public root XML sitemaps');

    ob_start();
    llms_publish($tmp . '/public/llms.txt', static fn (): string => "# Example\n\n> Summary\n", false);
    ob_end_clean();
    pub_check(is_file($tmp . '/public/llms.txt'), 'llms.txt published to public root');
    pub_check(!is_file($tmp . '/public/llms.txt.lock'), 'llms.txt lock is kept out of public root');

    // 7. Deleting the published post removes it from sitemap-blog.xml.
    blogs_delete('outside-root-post');
    pub_check(!str_contains((string) file_get_contents($tmp . '/public/sitemap-blog.xml'), 'outside-root-post'), 'Deleted post removed from sitemap-blog.xml');

    // 7b. Existing sitemap-blog.xml URLs and <lastmod> dates are preserved verbatim; new blogs are inserted without rewriting old lastmods.
    $legacySitemap = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url>
    <loc>https://example.test/blogs/</loc>
    <changefreq>daily</changefreq>
    <priority>0.8</priority>
  </url>
  <url>
    <loc>https://example.test/blog/legacy-kept-url/</loc>
    <lastmod>2024-05-10</lastmod>
    <changefreq>weekly</changefreq>
    <priority>0.7</priority>
  </url>
  <url>
    <loc>https://example.test/blog/existing-db-post/</loc>
    <lastmod>2025-01-15</lastmod>
    <changefreq>weekly</changefreq>
    <priority>0.7</priority>
  </url>
</urlset>
XML;
    file_put_contents($tmp . '/public/sitemap-blog.xml', $legacySitemap . "\n");
    $existingDbPost = blog_normalize_existing([
        'slug' => 'existing-db-post',
        'title' => 'Existing DB Post',
        'category' => 'Guides',
        'excerpt' => 'Already in sitemap',
        'content' => 'Body',
        'status' => 'published',
    ]);
    blogs_upsert($existingDbPost);
    $brandNewPost = blog_normalize_existing([
        'slug' => 'brand-new-post',
        'title' => 'Brand New Post',
        'category' => 'Guides',
        'excerpt' => 'Fresh post',
        'content' => 'Body',
        'status' => 'published',
    ]);
    blogs_upsert($brandNewPost);
    $mergedXml = (string) file_get_contents($tmp . '/public/sitemap-blog.xml');
    pub_check(str_contains($mergedXml, '<loc>https://example.test/blog/legacy-kept-url/</loc>') && str_contains($mergedXml, '<lastmod>2024-05-10</lastmod>'), 'Old legacy URL and lastmod kept intact');
    pub_check(str_contains($mergedXml, "<loc>https://example.test/blog/existing-db-post/</loc>\n    <lastmod>2025-01-15</lastmod>"), 'Existing DB post keeps its old lastmod instead of being overwritten');
    pub_check(str_contains($mergedXml, '<loc>https://example.test/blog/brand-new-post/</loc>'), 'New blog post inserted into sitemap-blog.xml');
    pub_check(strpos($mergedXml, 'brand-new-post') < strpos($mergedXml, 'legacy-kept-url'), 'New blog inserted at top after /blogs/ hub');
    $secondRun = generate_blog_sitemap($tmp . '/public');
    pub_check($secondRun['added'] === 0 && $secondRun['preserved'] === 3, 'Repeat run preserves all existing entries and adds 0 duplicates');
    pub_check((string) file_get_contents($tmp . '/public/sitemap-blog.xml') === $mergedXml, 'Repeat run leaves sitemap-blog.xml byte-for-byte identical');

    // 8. The CLI creates missing Apache rules in the output directory and preserves custom rules on reruns.
    $htaccess = $tmp . '/public/.htaccess';
    $log = pub_run_seo_generator();
    pub_check(is_file($htaccess) && file_get_contents($htaccess) === file_get_contents($installRoot . '/.htaccess'), 'Bundled .htaccess generated in public root');
    pub_check(str_contains($log, 'Created ' . realpath($htaccess)), 'CLI reports the new .htaccess');

    $customRules = "# Site rules\nOptions -Indexes\n";
    file_put_contents($htaccess, $customRules);
    $log = pub_run_seo_generator('--output=' . $tmp . '/public');
    pub_check(file_get_contents($htaccess) === $customRules, 'CLI keeps custom .htaccess on reruns');
    pub_check(str_contains($log, 'Kept existing ' . $htaccess), 'CLI reports the preserved .htaccess');

    // 9. Nginx instructions are tied to the deployment URL and only print to stdout.
    putenv('APP_BASE_PATH=/bloggerist');
    $missingOutput = $tmp . '/nginx-only';
    $nginx = pub_run_seo_generator('--nginx-config', '--output=' . $missingOutput);
    pub_check(!file_exists($missingOutput) && !str_contains($nginx, 'Public output directory:'), 'Printing Nginx config skips SEO file generation');
    pub_check(str_contains($nginx, '^/bloggerist/admin/.*\.(?:avif|css|') && str_contains($nginx, '/bloggerist/admin/login.php last;'), 'Mounted admin assets and login use APP_BASE_PATH');
    pub_check(str_contains($nginx, 'try_files $uri /bloggerist$uri /bloggerist/admin$uri =404;'), 'Root image URLs fall back to bundled uploads');
    pub_check(str_contains($nginx, '^/bloggerist(?<bloggerist_upload>/uploads/') && str_contains($nginx, 'try_files $uri /bloggerist/admin$bloggerist_upload $bloggerist_upload =404;'), 'Mounted image URLs check application uploads and legacy locations');
    pub_check(str_contains($nginx, 'settings/seo|slotlaunch-embed') && !str_contains($nginx, 'sports-tv'), 'Legacy root aliases target Bloggerist APIs');

    preg_match_all('#^if \(\$uri ~\* "([^"]+)"\) \{\n    return 404;#m', $nginx, $denyRules);
    $nginxDenies = static function (string $uri) use ($denyRules): bool {
        foreach ($denyRules[1] as $pattern) {
            if (preg_match('#' . $pattern . '#i', $uri) === 1) {
                return true;
            }
        }
        return false;
    };
    pub_check($nginxDenies('/bloggerist/admin/.env') && $nginxDenies('/admin/plugin/games/includes/storage.php'), 'Nginx rules guard mounted private files and legacy internal scripts');
    pub_check($nginxDenies('/bloggerist/admin/uploads/blogs/item.php') && $nginxDenies('/bloggerist/uploads/logos/item.php') && !$nginxDenies('/bloggerist/uploads/logos/item.webp') && !$nginxDenies('/bloggerist/admin/style.css'), 'Nginx rules block executable uploads and allow mounted images and admin styles');

    putenv('APP_BASE_PATH=/');
    $nginx = pub_run_seo_generator('--nginx-config');
    pub_check(str_contains($nginx, '^/admin/.*\.(?:avif|css|') && !str_contains($nginx, 'bloggerist_upload') && !str_contains($nginx, '/bloggerist/'), 'Root installation uses root-level Nginx rules');

    echo "PASS: {$checks} public root generation checks\n";
} finally {
    pub_cleanup($tmp);
}
