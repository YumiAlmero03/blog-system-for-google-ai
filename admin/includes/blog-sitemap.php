<?php
declare(strict_types=1);

require_once __DIR__ . '/blog-storage.php';

const BLOG_SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

function blog_sitemap_base_url(): string
{
    $frontendUrl = env_value('FRONTEND_URL');
    if (is_string($frontendUrl) && trim($frontendUrl) !== '') {
        return rtrim(trim($frontendUrl), '/');
    }
    return site_base_url();
}

function blog_sitemap_xml_escape(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
}

function blog_sitemap_output_dir(): string
{
    $configured = env_value('BLOG_SITEMAP_OUTPUT_DIR');
    if (is_string($configured) && trim($configured) !== '') {
        return rtrim(trim($configured), '/\\');
    }
    return site_root_path();
}

function blog_sitemap_load_xml(string $xml): DOMDocument
{
    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = false;
    $doc->formatOutput = true;
    $previous = libxml_use_internal_errors(true);
    try {
        if (
            !$doc->loadXML($xml, LIBXML_NONET)
            || $doc->doctype !== null
            || $doc->documentElement === null
            || $doc->documentElement->namespaceURI !== BLOG_SITEMAP_NS
            || !in_array($doc->documentElement->localName, ['urlset', 'sitemapindex'], true)
        ) {
            throw new RuntimeException('Invalid sitemap XML.');
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    return $doc;
}

function blog_sitemap_extract_slug(string $loc): ?string
{
    $path = parse_url(trim($loc), PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return null;
    }
    if (preg_match('~^/blog/([^/]+)/?$~', $path, $matches) !== 1) {
        return null;
    }
    $slug = normalize_slug(rawurldecode($matches[1]));
    return $slug !== '' ? $slug : null;
}

function blog_sitemap_is_hub_loc(string $loc): bool
{
    $path = parse_url(trim($loc), PHP_URL_PATH);
    return is_string($path) && preg_match('~^/blogs/?$~', $path) === 1;
}

function blog_sitemap_parse_existing(string $xml): array
{
    $doc = blog_sitemap_load_xml($xml);
    if ($doc->documentElement->localName !== 'urlset') {
        return [];
    }

    $entries = [];
    foreach ($doc->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'url') as $node) {
        $loc = trim($node->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'loc')->item(0)?->textContent ?? '');
        if ($loc === '') {
            continue;
        }
        $entries[] = [
            'loc' => $loc,
            'lastmod' => trim($node->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'lastmod')->item(0)?->textContent ?? ''),
            'changefreq' => trim($node->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'changefreq')->item(0)?->textContent ?? ''),
            'priority' => trim($node->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'priority')->item(0)?->textContent ?? ''),
        ];
    }

    return $entries;
}

function blog_sitemap_format_entries(array $entries): string
{
    $lines = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<urlset xmlns="' . BLOG_SITEMAP_NS . '">',
    ];

    foreach ($entries as $entry) {
        $lines[] = '  <url>';
        $lines[] = '    <loc>' . blog_sitemap_xml_escape($entry['loc']) . '</loc>';
        if (($entry['lastmod'] ?? '') !== '') {
            $lines[] = '    <lastmod>' . blog_sitemap_xml_escape($entry['lastmod']) . '</lastmod>';
        }
        if (($entry['changefreq'] ?? '') !== '') {
            $lines[] = '    <changefreq>' . blog_sitemap_xml_escape($entry['changefreq']) . '</changefreq>';
        }
        if (($entry['priority'] ?? '') !== '') {
            $lines[] = '    <priority>' . blog_sitemap_xml_escape($entry['priority']) . '</priority>';
        }
        $lines[] = '  </url>';
    }

    $lines[] = '</urlset>';
    return implode("\n", $lines) . "\n";
}

function blog_sitemap_render_xml(
    ?PDO $pdo = null,
    ?int &$postCount = null,
    ?string $existingXml = null,
    array $options = [],
    ?int &$addedCount = null,
    ?int &$preservedCount = null
): string {
    $baseUrl = blog_sitemap_base_url();
    $pdo ??= blogs_pdo();
    $now = time();
    $stmt = $pdo->prepare(
        'SELECT slug, updated_at AS updatedAt, published_at AS publishedAt
         FROM blog_posts
         WHERE ' . blog_public_visibility_sql() . '
         ORDER BY created_at DESC'
    );
    $stmt->execute([':visibility_now' => $now]);
    $posts = $stmt->fetchAll();

    $publishedBySlug = [];
    foreach ($posts as $post) {
        $slug = normalize_slug($post['slug'] ?? '');
        if ($slug !== '' && !isset($publishedBySlug[$slug])) {
            $publishedBySlug[$slug] = $post;
        }
    }

    $removedSlugs = [];
    foreach ($options['removedSlugs'] ?? [] as $removed) {
        $slug = normalize_slug((string) $removed);
        if ($slug !== '') {
            $removedSlugs[$slug] = true;
        }
    }
    $nonPublicStmt = $pdo->prepare(
        'SELECT slug FROM blog_posts WHERE NOT (' . blog_public_visibility_sql() . ')'
    );
    $nonPublicStmt->execute([':visibility_now' => $now]);
    foreach ($nonPublicStmt->fetchAll(PDO::FETCH_COLUMN) as $nonPublicSlug) {
        $slug = normalize_slug((string) $nonPublicSlug);
        if ($slug !== '' && !isset($publishedBySlug[$slug])) {
            $removedSlugs[$slug] = true;
        }
    }

    $updatedSlugs = [];
    foreach ($options['updatedSlugs'] ?? [] as $updated) {
        $slug = normalize_slug((string) $updated);
        if ($slug !== '') {
            $updatedSlugs[$slug] = true;
        }
    }

    $rebuild = !empty($options['rebuild']);
    $existingEntries = [];
    if (!$rebuild && is_string($existingXml) && trim($existingXml) !== '') {
        try {
            $existingEntries = blog_sitemap_parse_existing($existingXml);
        } catch (Throwable) {
            $existingEntries = [];
        }
    }

    $hubEntry = null;
    $preservedEntries = [];
    $seenLocs = [];
    $seenSlugs = [];

    foreach ($existingEntries as $entry) {
        $loc = $entry['loc'];
        if (blog_sitemap_is_hub_loc($loc)) {
            if ($hubEntry === null) {
                $hubEntry = $entry;
            }
            continue;
        }

        $slug = blog_sitemap_extract_slug($loc);
        if ($slug !== null && isset($removedSlugs[$slug])) {
            continue;
        }

        $normLoc = rtrim($loc, '/');
        if (isset($seenLocs[$normLoc]) || ($slug !== null && isset($seenSlugs[$slug]))) {
            continue;
        }

        if ($slug !== null && isset($updatedSlugs[$slug]) && isset($publishedBySlug[$slug])) {
            $post = $publishedBySlug[$slug];
            $updatedAt = max((int) ($post['updatedAt'] ?? 0), (int) ($post['publishedAt'] ?? 0));
            if ($updatedAt <= 0) {
                $updatedAt = $now;
            }
            $entry['lastmod'] = gmdate('Y-m-d', $updatedAt);
        }

        $preservedEntries[] = $entry;
        $seenLocs[$normLoc] = true;
        if ($slug !== null) {
            $seenSlugs[$slug] = true;
        }
    }

    if ($hubEntry === null) {
        $hubEntry = [
            'loc' => $baseUrl . '/blogs/',
            'lastmod' => '',
            'changefreq' => 'daily',
            'priority' => '0.8',
        ];
    }

    $newEntries = [];
    foreach ($publishedBySlug as $slug => $post) {
        $loc = $baseUrl . '/blog/' . rawurlencode($slug) . '/';
        $normLoc = rtrim($loc, '/');
        if (isset($seenSlugs[$slug]) || isset($seenLocs[$normLoc])) {
            continue;
        }

        $timestamp = (int) ($post['publishedAt'] ?? 0);
        if ($timestamp <= 0) {
            $timestamp = (int) ($post['updatedAt'] ?? 0);
        }
        if ($timestamp <= 0) {
            $timestamp = $now;
        }

        $newEntries[] = [
            'loc' => $loc,
            'lastmod' => gmdate('Y-m-d', $timestamp),
            'changefreq' => 'weekly',
            'priority' => '0.7',
        ];
        $seenSlugs[$slug] = true;
        $seenLocs[$normLoc] = true;
    }

    $allEntries = array_merge([$hubEntry], $newEntries, $preservedEntries);
    $addedCount = count($newEntries);
    $preservedCount = count($preservedEntries);
    $postCount = $addedCount + $preservedCount;
    return blog_sitemap_format_entries($allEntries);
}

/**
 * Generate sitemap-blog.xml, update sitemap-index.xml, and ensure robots.txt references sitemap-index.xml
 * in the public site root (outside bloggerist/).
 * Preserves existing URLs and their <lastmod> dates unless $options['rebuild'] is true, inserting only new blogs.
 */
function generate_blog_sitemap(?string $output = null, ?PDO $pdo = null, array $options = []): array
{
    $output = rtrim($output !== null && $output !== '' ? $output : blog_sitemap_output_dir(), '/\\');
    if (!is_dir($output)) {
        throw new RuntimeException('Blog sitemap output directory does not exist.');
    }

    $realOutput = @realpath($output) ?: $output;
    $realSiteRoot = @realpath(site_root_path()) ?: site_root_path();
    $lockPath = $realOutput === $realSiteRoot
        ? app_root_path() . '/.blog-sitemap.lock'
        : $output . '/.blog-sitemap.lock';

    $lockExists = is_file($lockPath);
    $lock = @fopen($lockPath, $lockExists ? 'r' : 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot open the blog sitemap lock.');
    }
    if (!$lockExists) {
        @chmod($lockPath, 0644);
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        throw new RuntimeException('Another blog sitemap generation is running.');
    }

    $staged = [];
    try {
        $postCount = 0;
        $addedCount = 0;
        $preservedCount = 0;
        $existingBlogSitemapPath = $output . '/sitemap-blog.xml';
        $existingBlogXml = is_file($existingBlogSitemapPath) ? (string) @file_get_contents($existingBlogSitemapPath) : null;
        $blogXml = blog_sitemap_render_xml($pdo, $postCount, $existingBlogXml, $options, $addedCount, $preservedCount);
        blog_sitemap_load_xml($blogXml);

        $baseUrl = blog_sitemap_base_url();
        $baseHost = parse_url($baseUrl, PHP_URL_HOST);

        $indexPath = $output . '/sitemap-index.xml';
        $index = is_file($indexPath)
            ? blog_sitemap_load_xml((string) file_get_contents($indexPath))
            : (static function (): DOMDocument {
                $doc = new DOMDocument('1.0', 'UTF-8');
                $doc->formatOutput = true;
                $doc->appendChild($doc->createElementNS(BLOG_SITEMAP_NS, 'sitemapindex'));
                return $doc;
            })();

        $files = ['sitemap-blog.xml' => $blogXml];
        $defaults = [];
        if ($index->documentElement->localName === 'urlset') {
            if (is_file($output . '/sitemap-pages.xml')) {
                throw new RuntimeException('Cannot migrate legacy index: sitemap-pages.xml already exists.');
            }
            $files['sitemap-pages.xml'] = $index->saveXML();
            $index = new DOMDocument('1.0', 'UTF-8');
            $index->formatOutput = true;
            $index->appendChild($index->createElementNS(BLOG_SITEMAP_NS, 'sitemapindex'));
            $defaults[] = 'sitemap-pages.xml';
        }
        foreach (['sitemap.xml', 'sitemap-pages.xml'] as $name) {
            if (is_file($output . '/' . $name)) {
                $defaults[] = $name;
            }
        }
        $defaults[] = 'sitemap-blog.xml';

        $existing = [];
        foreach (iterator_to_array($index->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'sitemap')) as $entry) {
            $loc = trim($entry->getElementsByTagNameNS(BLOG_SITEMAP_NS, 'loc')->item(0)?->textContent ?? '');
            $path = parse_url($loc, PHP_URL_PATH) ?? '';
            $host = parse_url($loc, PHP_URL_HOST);
            if (preg_match('~^/sitemap-blog\.(?:xml|php)$~', $path) && $host === $baseHost) {
                $entry->parentNode->removeChild($entry);
            } else {
                $existing[$loc] = true;
            }
        }

        foreach ($defaults as $name) {
            $loc = rtrim($baseUrl, '/') . '/' . ltrim($name, '/');
            if (!isset($existing[$loc])) {
                $entry = $index->createElementNS(BLOG_SITEMAP_NS, 'sitemap');
                $locEl = $index->createElementNS(BLOG_SITEMAP_NS, 'loc');
                $locEl->appendChild($index->createTextNode($loc));
                $entry->appendChild($locEl);
                $index->documentElement->appendChild($entry);
                $existing[$loc] = true;
            }
        }

        $files['sitemap-index.xml'] = $index->saveXML();
        foreach ($files as $xml) {
            blog_sitemap_load_xml($xml);
        }

        $robotsPath = $output . '/robots.txt';
        $robots = is_file($robotsPath) ? (string) file_get_contents($robotsPath) : '';
        $indexUrl = rtrim($baseUrl, '/') . '/sitemap-index.xml';
        $directive = 'Sitemap: ' . $indexUrl;
        if (!preg_match('~^\h*Sitemap:\h*' . preg_quote($indexUrl, '~') . '\h*$~mi', $robots)) {
            $robots = ($robots === '' ? '' : rtrim($robots) . "\n") . $directive . "\n";
        }
        $files['robots.txt'] = $robots;

        foreach ($files as $name => $contents) {
            $tmp = tempnam($output, '.sitemap-blog-');
            if ($tmp === false) {
                throw new RuntimeException('Cannot stage ' . $name);
            }
            $staged[$name] = $tmp;
            if (file_put_contents($tmp, $contents) !== strlen($contents) || !chmod($tmp, 0644)) {
                throw new RuntimeException('Cannot write staged ' . $name);
            }
        }

        foreach ($staged as $name => $tmp) {
            if (!rename($tmp, $output . '/' . $name)) {
                throw new RuntimeException('Cannot publish ' . $name);
            }
            unset($staged[$name]);
        }

        return [
            'posts' => $postCount,
            'added' => $addedCount,
            'preserved' => $preservedCount,
            'urls' => $postCount + 1,
            'output' => $output,
        ];
    } finally {
        foreach ($staged as $tmp) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Best-effort auto-refresh after blog changes. Skips writing to the real public webroot
 * when running under an isolated temporary APP_STORAGE_DIR (such as automated tests)
 * unless an explicit sitemap/public output directory is configured.
 */
function blog_sitemap_auto_refresh(?PDO $pdo = null, array $options = []): void
{
    $explicitOutput = env_value('BLOG_SITEMAP_OUTPUT_DIR')
        ?? env_value('PUBLIC_ROOT_DIR')
        ?? env_value('SITE_ROOT_DIR');

    if ($explicitOutput === null || trim($explicitOutput) === '') {
        $storageOverride = env_value('APP_STORAGE_DIR');
        if (is_string($storageOverride) && trim($storageOverride) !== '') {
            $resolvedStorage = @realpath($storageOverride) ?: rtrim($storageOverride, '/\\');
            $resolvedApp = @realpath(app_root_path()) ?: app_root_path();
            if (!str_starts_with($resolvedStorage, rtrim($resolvedApp, '/\\') . '/')) {
                return;
            }
        }
    }

    try {
        generate_blog_sitemap(null, $pdo, $options);
    } catch (Throwable $error) {
        error_log('Blog sitemap auto-refresh failed: ' . $error->getMessage());
    }
}
