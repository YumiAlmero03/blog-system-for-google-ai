<?php
declare(strict_types=1);

require_once __DIR__ . '/../admin/includes/env.php';
require_once __DIR__ . '/../admin/includes/blog-storage.php';
require_once __DIR__ . '/../admin/includes/blog-taxonomy.php';
require_once __DIR__ . '/../admin/includes/blog-wordpress-import.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function blog_post_api_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    blog_post_api_response(['ok' => false, 'error' => 'POST requests only.'], 405);
}

$configuredKey = env_value('BLOG_POST_API_KEY');
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!is_string($configuredKey) || strlen($configuredKey) < 32
    || !is_string($authorization)
    || !preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
    || !hash_equals($configuredKey, trim($matches[1]))) {
    blog_post_api_response(['ok' => false, 'error' => 'Unauthorized.'], 401);
}

try {
    $json = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    blog_post_api_response(['ok' => false, 'error' => 'Request body must be valid JSON.'], 422);
}
if (!is_array($json) || array_is_list($json)) {
    blog_post_api_response(['ok' => false, 'error' => 'Request body must be a JSON object.'], 422);
}

$title = trim((string) ($json['title'] ?? ''));
$contentHtml = trim((string) ($json['content_html'] ?? ''));
$content = trim((string) ($json['content'] ?? ''));
if ($title === '' || strlen($title) > 160) blog_post_api_response(['ok' => false, 'error' => 'title is required and must be 160 characters or fewer.'], 422);
if ($contentHtml === '' && $content === '') blog_post_api_response(['ok' => false, 'error' => 'content or content_html is required.'], 422);
if ($contentHtml !== '') $content = blog_wordpress_markdown($contentHtml);

$status = strtolower(trim((string) ($json['status'] ?? 'draft')));
if (!in_array($status, BLOG_STATUSES, true)) blog_post_api_response(['ok' => false, 'error' => 'status must be draft, published, or scheduled.'], 422);
$slug = normalize_slug(trim((string) ($json['slug'] ?? $title)));
if ($slug === '') blog_post_api_response(['ok' => false, 'error' => 'slug is invalid.'], 422);

try {
    $pdo = blogs_pdo();
    $categoryName = trim((string) ($json['category'] ?? 'General')) ?: 'General';
    blog_taxonomy_import_category($pdo, $categoryName);
    $category = null;
    foreach (blog_categories_all() as $candidate) {
        if (strcasecmp($candidate['name'], $categoryName) === 0 || strcasecmp($candidate['slug'], $categoryName) === 0 || strcasecmp($candidate['id'], $categoryName) === 0) { $category = $candidate; break; }
    }
    if (!$category) blog_post_api_response(['ok' => false, 'error' => 'category could not be resolved.'], 422);

    $tagIds = [];
    foreach (is_array($json['tags'] ?? null) ? $json['tags'] : [] as $tag) {
        $name = trim((string) $tag); $tagSlug = normalize_slug($name);
        if ($name === '' || $tagSlug === '') continue;
        $stmt = $pdo->prepare('SELECT id FROM tags WHERE slug = ? OR lower(name) = lower(?) LIMIT 1');
        $stmt->execute([$tagSlug, mb_substr($name, 0, 80)]); $id = $stmt->fetchColumn();
        if (!$id) { $id = bin2hex(random_bytes(16)); $insert = $pdo->prepare('INSERT INTO tags(id,name,slug,created_at,updated_at) VALUES(?,?,?,?,?)'); $insert->execute([$id, mb_substr($name, 0, 80), $tagSlug, time(), time()]); }
        if (!in_array((string) $id, $tagIds, true)) $tagIds[] = (string) $id;
    }

    $existing = blogs_find($slug);
    $saved = blogs_upsert([
        'id' => $existing['id'] ?? $slug, 'slug' => $slug, 'title' => $title,
        'seoTitle' => trim((string) ($json['seo_title'] ?? $json['seoTitle'] ?? ($title . ' | ' . blog_website_title()))),
        'category' => $category['name'], 'categoryId' => $category['id'], 'tagIds' => $tagIds,
        'author' => trim((string) ($json['author'] ?? $json['brand'] ?? BLOG_DEFAULT_AUTHOR)) ?: BLOG_DEFAULT_AUTHOR,
        'excerpt' => trim((string) ($json['excerpt'] ?? $json['meta_description'] ?? '')), 'content' => $content,
        'featuredImage' => trim((string) ($json['featured_image'] ?? $json['featuredImage'] ?? BLOG_DEFAULT_IMAGE)) ?: BLOG_DEFAULT_IMAGE,
        'status' => $status, 'focusKeyphrase' => trim((string) ($json['focus_keyphrase'] ?? $json['primary_keyword'] ?? '')),
        'publishedAt' => $json['published_at'] ?? $json['publishedAt'] ?? null, 'scheduledAt' => $json['scheduled_at'] ?? $json['scheduledAt'] ?? null,
    ]);
    blog_post_api_response(['ok' => true, 'blog' => blogs_find($saved['id']) ?? $saved]);
} catch (InvalidArgumentException $error) {
    blog_post_api_response(['ok' => false, 'error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    blog_storage_log_error('blog post api', $error);
    blog_post_api_response(['ok' => false, 'error' => 'Blog storage is unavailable.'], 500);
}
