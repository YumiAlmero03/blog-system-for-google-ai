<?php
declare(strict_types=1);

/**
 * Generates public SEO files at the outer website root (outside `bloggerist/`):
 *   1. sitemap-blog.xml (+ sitemap-index.xml & robots.txt)
 *   2. sitemap-games-*.xml (+ sitemap-index.xml & robots.txt, when Games plugin is installed)
 *   3. llms.txt (when OPENROUTER_API_KEY is configured in admin/.env)
 *   4. Static route index.html files (optional: pass --with-routes)
 *
 * Usage:
 *   php bloggerist/admin/scripts/generate-seo-files.php
 *   php bloggerist/admin/scripts/generate-seo-files.php --output=/path/to/www
 *   php bloggerist/admin/scripts/generate-seo-files.php --skip-llms
 *   php bloggerist/admin/scripts/generate-seo-files.php --with-routes
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/blog-sitemap.php';
require_once __DIR__ . '/generate-llms.php';

$options = getopt('', [
    'output:',
    'base-url:',
    'model:',
    'max-pages:',
    'skip-games',
    'skip-llms',
    'with-routes',
    'help',
]);

if (isset($options['help'])) {
    echo "Generate public sitemaps (blog & games), sitemap-index.xml, robots.txt, and llms.txt outside bloggerist/.\n\n";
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
    echo "  --help            Show this help message\n";
    exit(0);
}

$output = isset($options['output']) && is_string($options['output']) && trim($options['output']) !== ''
    ? rtrim(trim($options['output']), '/\\')
    : site_root_path();

if (!is_dir($output)) {
    fwrite(STDERR, "Output directory does not exist: {$output}\n");
    exit(1);
}

echo "Public output directory: {$output}\n";
$failed = false;

// 1. Blog sitemap (+ sitemap-index.xml + robots.txt)
try {
    $blogResult = generate_blog_sitemap($output);
    printf(
        "[1/3] Blog sitemap OK: %s/sitemap-blog.xml (%s post(s), %s URL(s))\n",
        $blogResult['output'],
        number_format($blogResult['posts']),
        number_format($blogResult['urls'])
    );
} catch (Throwable $error) {
    $failed = true;
    fwrite(STDERR, "[1/3] Blog sitemap FAILED: " . $error->getMessage() . "\n");
}

// 2. Game sitemaps (+ sitemap-index.xml + robots.txt)
$gameScript = __DIR__ . '/../plugin/games/scripts/generate-game-sitemaps.php';
if (isset($options['skip-games'])) {
    echo "[2/3] Game sitemaps skipped (--skip-games).\n";
} elseif (!is_file($gameScript)) {
    echo "[2/3] Game sitemaps skipped (Games plugin not installed).\n";
} else {
    try {
        require_once $gameScript;
        blogs_pdo();
        $gameResult = generate_game_sitemaps(games_db_path(), $output);
        printf(
            "[2/3] Game sitemaps OK: %d chunk(s), %s eligible game(s) (%s PH-restricted excluded)\n",
            $gameResult['chunks'],
            number_format($gameResult['eligible']),
            number_format($gameResult['excluded'])
        );
    } catch (Throwable $error) {
        $failed = true;
        fwrite(STDERR, "[2/3] Game sitemaps FAILED: " . $error->getMessage() . "\n");
    }
}

// 3. llms.txt
if (isset($options['skip-llms'])) {
    echo "[3/3] llms.txt skipped (--skip-llms).\n";
} else {
    $openRouterKey = env_value('OPENROUTER_API_KEY');
    if (!is_string($openRouterKey) || trim($openRouterKey) === '') {
        echo "[3/3] llms.txt skipped: set OPENROUTER_API_KEY in bloggerist/admin/.env to enable AI generation.\n";
    } else {
        try {
            $base = rtrim(
                (isset($options['base-url']) && is_string($options['base-url']) && trim($options['base-url']) !== '')
                    ? trim($options['base-url'])
                    : (env_value('SITE_BASE_URL') ?? site_base_url()),
                '/'
            );
            llms_origin($base);

            $source = is_file($output . '/sitemap-index.xml')
                ? $output . '/sitemap-index.xml'
                : (is_file($output . '/sitemap.xml')
                    ? $output . '/sitemap.xml'
                    : (is_file($output . '/sitemap-blog.xml')
                        ? $output . '/sitemap-blog.xml'
                        : $base . '/sitemap-index.xml'));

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
                    preg_match('~^https?://~', $source) ? null : $output
                ),
                false
            );
            echo "[3/3] llms.txt OK: {$llmsOutput}\n";
        } catch (Throwable $error) {
            $failed = true;
            fwrite(STDERR, "[3/3] llms.txt FAILED: " . $error->getMessage() . "\n");
        }
    }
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
