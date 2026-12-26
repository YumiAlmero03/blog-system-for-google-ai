<?php
declare(strict_types=1);

/**
 * CLI / Cron script to generate sitemap-blog.xml, update sitemap-index.xml,
 * and verify robots.txt at the public website root (outside bloggerist/).
 *
 * Usage:
 *   php bloggerist/admin/scripts/generate-blog-sitemap.php [--output=PATH]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/blog-sitemap.php';

$options = getopt('', ['output:', 'rebuild', 'help']);
if (isset($options['help'])) {
    echo "Generate sitemap-blog.xml and update sitemap-index.xml at the public site root.\n";
    echo "Preserves existing URLs and <lastmod> dates and inserts only newly published blogs.\n";
    echo "Usage: php admin/scripts/generate-blog-sitemap.php [--output=PATH] [--rebuild]\n";
    exit(0);
}

try {
    $output = isset($options['output']) && is_string($options['output']) && trim($options['output']) !== ''
        ? trim($options['output'])
        : null;
    $result = generate_blog_sitemap($output, null, ['rebuild' => isset($options['rebuild'])]);
    printf(
        "Blog sitemap updated in %s\nExisting URLs preserved: %s\nNew blogs inserted: %s\nTotal URLs written: %s\nsitemap-index.xml updated.\nrobots.txt verified.\n",
        $result['output'],
        number_format($result['preserved'] ?? 0),
        number_format($result['added'] ?? 0),
        number_format($result['urls'])
    );
} catch (Throwable $error) {
    fwrite(STDERR, 'Blog sitemap generation failed: ' . $error->getMessage() . "\n");
    exit(1);
}
