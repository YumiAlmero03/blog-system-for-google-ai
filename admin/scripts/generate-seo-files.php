<?php
declare(strict_types=1);

/**
 * Generates public SEO files at the outer website root (outside `bloggerist/`):
 *   1. sitemap-blog.xml (+ sitemap-index.xml & robots.txt)
 *   2. sitemap-games-*.xml (+ sitemap-index.xml & robots.txt, when Games plugin is installed)
 *   3. llms.txt (when OPENROUTER_API_KEY is configured in admin/.env)
 *   4. .htaccess from the bundled Apache configuration (when missing)
 *   5. Static route index.html files (optional: pass --with-routes)
 *
 * Usage:
 *   php bloggerist/admin/scripts/generate-seo-files.php
 *   php bloggerist/admin/scripts/generate-seo-files.php --output=/path/to/www
 *   php bloggerist/admin/scripts/generate-seo-files.php --skip-llms
 *   php bloggerist/admin/scripts/generate-seo-files.php --with-routes
 *   php bloggerist/admin/scripts/generate-seo-files.php --nginx-config
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/blog-sitemap.php';
require_once __DIR__ . '/generate-llms.php';

function generate_seo_htaccess(string $output): bool
{
    $destination = $output . '/.htaccess';
    if (is_file($destination) || is_link($destination)) {
        return false;
    }

    $template = @file_get_contents(bloggerist_root_path() . '/.htaccess');
    if ($template === false || trim($template) === '') {
        throw new RuntimeException('Unable to read the bundled .htaccess template.');
    }

    $staged = @tempnam($output, '.htaccess-');
    if ($staged === false) {
        throw new RuntimeException('Unable to stage .htaccess in ' . $output);
    }

    try {
        if (@file_put_contents($staged, $template) !== strlen($template) || !@chmod($staged, 0644)) {
            throw new RuntimeException('Unable to write the staged .htaccess.');
        }

        // Publish the complete file only if the destination name is still free.
        if (@link($staged, $destination)) {
            return true;
        }

        clearstatcache(true, $destination);
        if (is_file($destination) || is_link($destination)) {
            return false;
        }

        throw new RuntimeException('Unable to publish ' . $destination);
    } finally {
        @unlink($staged);
    }
}

function generate_seo_nginx_config(): string
{
    $basePath = app_base_path();
    $basePattern = preg_quote($basePath);
    $config = <<<'NGINX'
# Bloggerist Nginx rules for APP_BASE_PATH=__APP_LABEL__
# Place inside the site's server block above generic static asset locations.

# Block private files and scripts before rewriting either URL form.
if ($uri ~* "^__APP_MATCH__/(?:\.(?!well-known(?:/|$))|(?:storage|update-packages)(?:/|$))") {
    return 404;
}
if ($uri ~* "^__APP_MATCH__/(?:admin|api|game-api|odds-api|promo-code|uploads)/(?:[^/]+/)*\.") {
    return 404;
}
if ($uri ~* "^__APP_MATCH__/admin/(?:(?:includes|scripts|test|storage|chats|data|partials|update-packages)(?:/|$)|(?:plugin/[^/]+|games|odds-api|sports-livescore)/(?:[^/]+/)*(?:includes|scripts|storage)(?:/|$)|.*\.(?:md|sh|sqlite3?)(?:/|$))") {
    return 404;
}
if ($uri ~* "^__APP_MATCH__/(?:admin/)?uploads/.*\.(?:php[0-9s]*|phtml|phar)(?:/|$)") {
    return 404;
}

# Keep bookmarked admin routes and Odds API styles working.
rewrite "^__APP_MATCH__/admin/(games|odds-api)/(.*)$" __APP_BASE__/admin/plugin/$1/$2 last;
rewrite "^__APP_MATCH__/admin/sports-livescore/(.*)$" __APP_BASE__/admin/plugin/odds-api/livescore/$1 last;
rewrite "^__APP_MATCH__/admin/settings/sports/?$" __APP_BASE__/admin/index.php last;
rewrite "^__APP_MATCH__/admin/(?:plugin/odds-api/registry|settings/sports)/(?:tournaments/[0-9]+(?:/edit)?|[A-Za-z0-9_-]+/(?:edit|registration|teams(?:/[0-9]+)?))/?$" __APP_BASE__/admin/index.php last;

if (!-f $request_filename) {
    rewrite "^__APP_MATCH__/(login(?:-handler)?|logout)\.php$" __APP_BASE__/admin/$1.php last;
    rewrite "^__APP_MATCH__/odds-api/([A-Za-z0-9_.-]+\.(?:css|js))$" __APP_BASE__/admin/plugin/odds-api/public/$1 last;
}

location ~* "^__APP_PATTERN__/admin/.*\.(?:avif|css|gif|ico|jpe?g|js|json|map|mjs|png|svg|webp|woff2?)$" {
    try_files $uri =404;
}
NGINX;

    if ($basePath !== '') {
        $config .= "\n\n" . <<<'NGINX'
location ~* "^__APP_PATTERN__(?<bloggerist_upload>/uploads/.+\.(?:avif|gif|jpe?g|png|svg|webp))$" {
    try_files $uri __APP_BASE__/admin$bloggerist_upload $bloggerist_upload =404;
}

rewrite "^__APP_PATTERN__/login/?$" __APP_BASE__/admin/login.php last;

# Map legacy root URLs only when a physical root file or directory is absent.
if (!-e $request_filename) {
    rewrite "^__EXCLUDE_APP__/(admin(?:/.*)?)$" __APP_BASE__/$1 last;
    rewrite "^/(api/(?:blog(?:-category-list|-engagement|-post|-post-list|-public-token)?|chat-(?:auto-responses|link-preview|session)|customer-ticket|playnow-click|settings/seo|slotlaunch-embed)\.php)$" __APP_BASE__/$1 last;
    rewrite "^/(game-api/(?:game|game-play|provider-list|slot-list)\.php|odds-api/(?:index|sports|sports-layout)\.php|promo-code(?:/view)?\.php)$" __APP_BASE__/$1 last;
    rewrite "^/odds-api/?$" __APP_BASE__/odds-api/index.php last;
    rewrite "^/promo-code/([A-Za-z0-9_-]{8,64})/?$" __APP_BASE__/promo-code/view.php?code=$1 last;
}
NGINX;
    }

    $config .= "\n\n" . <<<'NGINX'
location ~* "^/uploads/.+\.(?:avif|gif|jpe?g|png|svg|webp)$" {
    try_files $uri __UPLOAD_MOUNT____APP_BASE__/admin$uri =404;
}
NGINX;

    return strtr($config, [
        '__APP_BASE__' => $basePath,
        '__APP_LABEL__' => $basePath === '' ? '/' : $basePath,
        '__APP_MATCH__' => $basePath === '' ? '' : '(?:' . $basePattern . ')?',
        '__APP_PATTERN__' => $basePattern,
        '__EXCLUDE_APP__' => '(?!' . $basePattern . '(?:/|$))',
        '__UPLOAD_MOUNT__' => $basePath === '' ? '' : $basePath . '$uri ',
    ]) . "\n";
}

$options = getopt('', [
    'output:',
    'base-url:',
    'model:',
    'max-pages:',
    'skip-games',
    'skip-llms',
    'with-routes',
    'nginx-config',
    'help',
]);

if (isset($options['help'])) {
    echo "Generate public sitemaps, robots.txt, llms.txt, and a missing .htaccess in the public webroot.\n\n";
    echo "Usage:\n";
    echo "  php bloggerist/admin/scripts/generate-seo-files.php [options]\n\n";
    echo "Options:\n";
    echo "  --output=PATH     Target public webroot (default: auto-detected outside bloggerist/)\n";
    echo "  --base-url=URL    Override SITE_BASE_URL for llms.txt generation\n";
    echo "  --model=NAME      Override OpenRouter model for llms.txt generation\n";
    echo "  --max-pages=N     Max pages to scan for llms.txt (1-100, default 40)\n";
    echo "  --skip-games      Skip game sitemap generation\n";
    echo "  --skip-llms       Skip llms.txt generation\n";
    echo "  --with-routes     Also run sync-static-routes.php\n";
    echo "  --nginx-config    Print Nginx rules for APP_BASE_PATH and exit\n";
    echo "  --help            Show this help message\n";
    exit(0);
}

if (isset($options['nginx-config'])) {
    echo generate_seo_nginx_config();
    exit(0);
}

$cliOutput = isset($options['output']) && is_string($options['output']) && trim($options['output']) !== ''
    ? rtrim(trim($options['output']), '/\\')
    : null;
$output = $cliOutput ?? site_root_path();
$blogSitemapDir = $cliOutput ?? blog_sitemap_output_dir();
$gameSitemapDir = $cliOutput ?? sitemap_output_dir('GAME_SITEMAP_OUTPUT_DIR');

if (!is_dir($output)) {
    fwrite(STDERR, "Output directory does not exist: {$output}\n");
    exit(1);
}

echo "Public output directory: {$output}\n";
if ($blogSitemapDir !== $output) {
    echo "Blog sitemap directory: {$blogSitemapDir}\n";
}
if ($gameSitemapDir !== $output && $gameSitemapDir !== $blogSitemapDir) {
    echo "Game sitemap directory: {$gameSitemapDir}\n";
}
$failed = false;

// 1. Blog sitemap (+ sitemap-index.xml + robots.txt)
try {
    $blogResult = generate_blog_sitemap($blogSitemapDir);
    printf(
        "[1/4] Blog sitemap OK: %s/sitemap-blog.xml (%s post(s), %s URL(s))\n",
        $blogResult['output'],
        number_format($blogResult['posts']),
        number_format($blogResult['urls'])
    );
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, "[1/4] Blog sitemap FAILED: " . $error->getMessage() . "\n");
}

// 2. Game sitemaps (+ sitemap-index.xml + robots.txt)
$gameScript = __DIR__ . '/../plugin/games/scripts/generate-game-sitemaps.php';
if (isset($options['skip-games'])) {
    echo "[2/4] Game sitemaps skipped (--skip-games).\n";
} elseif (!is_file($gameScript)) {
    echo "[2/4] Game sitemaps skipped (Games plugin not installed).\n";
} else {
    try {
        require_once $gameScript;
        blogs_pdo();
        $gameResult = generate_game_sitemaps(games_db_path(), $gameSitemapDir);
        printf(
            "[2/4] Game sitemaps OK: %d chunk(s), %s eligible game(s) (%s PH-restricted excluded)\n",
            $gameResult['chunks'],
            number_format($gameResult['eligible']),
            number_format($gameResult['excluded'])
        );
    } catch (Throwable $error) {
        $failed = true;
        fwrite(STDERR, "[2/4] Game sitemaps FAILED: " . $error->getMessage() . "\n");
    }
}

// 3. llms.txt
if (isset($options['skip-llms'])) {
    echo "[3/4] llms.txt skipped (--skip-llms).\n";
} else {
    $openRouterKey = env_value('OPENROUTER_API_KEY');
    if (!is_string($openRouterKey) || trim($openRouterKey) === '') {
        echo "[3/4] llms.txt skipped: set OPENROUTER_API_KEY in bloggerist/admin/.env to enable AI generation.\n";
    } else {
        try {
            $base = rtrim(
                (isset($options['base-url']) && is_string($options['base-url']) && trim($options['base-url']) !== '')
                    ? trim($options['base-url'])
                    : (env_value('SITE_BASE_URL') ?? site_base_url()),
                '/'
            );
            llms_origin($base);

            $sourceDir = $blogSitemapDir;
            $source = is_file($blogSitemapDir . '/sitemap-index.xml')
                ? $blogSitemapDir . '/sitemap-index.xml'
                : (is_file($blogSitemapDir . '/sitemap.xml')
                    ? $blogSitemapDir . '/sitemap.xml'
                    : (is_file($blogSitemapDir . '/sitemap-blog.xml')
                        ? $blogSitemapDir . '/sitemap-blog.xml'
                        : null));
            if ($source === null) {
                $sourceDir = $output;
                $source = is_file($output . '/sitemap-index.xml')
                    ? $output . '/sitemap-index.xml'
                    : (is_file($output . '/sitemap.xml')
                        ? $output . '/sitemap.xml'
                        : (is_file($output . '/sitemap-blog.xml')
                            ? $output . '/sitemap-blog.xml'
                            : $base . '/sitemap-index.xml'));
            }

            $maxPages = filter_var($options['max-pages'] ?? 40, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 100],
            ]);
            if ($maxPages === false) {
                throw new RuntimeException('--max-pages must be between 1 and 100.');
            }

            $endpoint = env_value('OPENROUTER_API_URL') ?: LLMS_DEFAULT_OPENROUTER_URL;
            $model = (isset($options['model']) && is_string($options['model']) && trim($options['model']) !== '')
                ? trim($options['model'])
                : (env_value('LLMS_AI_MODEL') ?? env_value('OPENROUTER_MODEL') ?? LLMS_DEFAULT_OPENROUTER_MODEL);

            $llmsOutput = $output . '/llms.txt';
            llms_publish(
                $llmsOutput,
                static fn (): string => llms_generate(
                    $source,
                    $base,
                    $endpoint,
                    $model,
                    $maxPages,
                    'llms_http',
                    'llms_http',
                    preg_match('~^https?://~', $source) ? null : $sourceDir
                ),
                false
            );
            echo "[3/4] llms.txt OK: {$llmsOutput}\n";
        } catch (Throwable $error) {
            $failed = true;
            fwrite(STDERR, "[3/4] llms.txt FAILED: " . $error->getMessage() . "\n");
        }
    }
}

// 4. Apache configuration for a new public webroot
try {
    if (generate_seo_htaccess($output)) {
        echo "[4/4] Created {$output}/.htaccess\n";
    } else {
        echo "[4/4] Kept existing {$output}/.htaccess\n";
    }
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, "[4/4] .htaccess FAILED: " . $error->getMessage() . "\n");
}

// Optional: static route index.html files
if (isset($options['with-routes'])) {
    $env = array_merge($_ENV, ['PUBLIC_ROOT_DIR' => $output]);
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/sync-static-routes.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        $failed = true;
        fwrite(STDERR, "[Routes] FAILED: could not launch sync-static-routes.php\n");
    } else {
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($stdout !== '') {
            echo "[Routes] {$stdout}\n";
        }
        if ($code !== 0) {
            $failed = true;
            fwrite(STDERR, "[Routes] FAILED: " . ($stderr !== '' ? $stderr : "exit code {$code}") . "\n");
        }
    }
}

exit($failed ? 1 : 0);
