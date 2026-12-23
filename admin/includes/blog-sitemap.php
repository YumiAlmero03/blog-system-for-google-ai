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
    return sitemap_output_dir('BLOG_SITEMAP_OUTPUT_DIR');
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

function blog_sitemap_render_xml(?PDO $pdo = null, ?int &$postCount = null): string
{
    $baseUrl = blog_sitemap_base_url();
    $pdo ??= blogs_pdo();
    $stmt = $pdo->prepare(
        'SELECT slug, updated_at AS updatedAt, published_at AS publishedAt
         FROM blog_posts
         WHERE ' . blog_public_visibility_sql() . '
         ORDER BY created_at DESC'
    );
    $stmt->execute([':visibility_now' => time()]);
    $posts = $stmt->fetchAll();

    $lines = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<urlset xmlns="' . BLOG_SITEMAP_NS . '">',
        '  <url>',
        '    <loc>' . blog_sitemap_xml_escape($baseUrl . '/blogs/') . '</loc>',
        '    <changefreq>daily</changefreq>',
        '    <priority>0.8</priority>',
        '  </url>',
    ];

    $written = 0;
    foreach ($posts as $post) {
        $slug = normalize_slug($post['slug'] ?? '');
        if ($slug === '') {
            continue;
        }
        $updatedAt = max((int) ($post['updatedAt'] ?? 0), (int) ($post['publishedAt'] ?? 0));
        if ($updatedAt <= 0) {
            $updatedAt = time();
        }
        $lines[] = '  <url>';
        $lines[] = '    <loc>' . blog_sitemap_xml_escape($baseUrl . '/blog/' . rawurlencode($slug) . '/') . '</loc>';
        $lines[] = '    <lastmod>' . gmdate('Y-m-d', $updatedAt) . '</lastmod>';
        $lines[] = '    <changefreq>weekly</changefreq>';
        $lines[] = '    <priority>0.7</priority>';
        $lines[] = '  </url>';
        $written++;
    }

    $lines[] = '</urlset>';
    $postCount = $written;
    return implode("\n", $lines) . "\n";
}

/**
 * Generate sitemap-blog.xml, update sitemap-index.xml, and ensure robots.txt references sitemap-index.xml
 * in the public site root (outside bloggerist/).
 */
function generate_blog_sitemap(?string $output = null, ?PDO $pdo = null): array
{
    $output = rtrim($output !== null && $output !== '' ? $output : blog_sitemap_output_dir(), '/\\');
    if (!is_dir($output)) {
        throw new RuntimeException('Blog sitemap output directory does not exist.');
    }

    $realOutput = @realpath($output) ?: $output;
    $realSiteRoot = @realpath(site_root_path()) ?: site_root_path();
    $configuredSitemapDir = env_value('BLOG_SITEMAP_OUTPUT_DIR') === null ? env_value('SITEMAP_OUTPUT_DIR') : null;
    $realConfiguredSitemapDir = is_string($configuredSitemapDir) && trim($configuredSitemapDir) !== ''
        ? (@realpath(sitemap_output_dir()) ?: sitemap_output_dir())
        : null;
    $lockPath = ($realOutput === $realSiteRoot || ($realConfiguredSitemapDir !== null && $realOutput === $realConfiguredSitemapDir))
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
        $blogXml = blog_sitemap_render_xml($pdo, $postCount);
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
function blog_sitemap_auto_refresh(?PDO $pdo = null): void
{
    $explicitOutput = env_value('BLOG_SITEMAP_OUTPUT_DIR')
        ?? env_value('SITEMAP_OUTPUT_DIR')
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
        generate_blog_sitemap(null, $pdo);
    } catch (Throwable $error) {
        error_log('Blog sitemap auto-refresh failed: ' . $error->getMessage());
    }
}
