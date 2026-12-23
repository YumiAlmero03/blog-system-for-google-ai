<?php
declare(strict_types=1);

// Resolve only an existing row. The identity from WordPress takes precedence
// over a renamed slug. A slug claimed by another source is never a fallback.
function blog_import_update_lookup(PDO $pdo, bool $lock = false): PDOStatement
{
    return $pdo->prepare('SELECT p.id,p.slug,p.title,p.seo_title,p.excerpt,p.content,p.created_at,p.updated_at,s.source_key
        FROM blog_posts p LEFT JOIN blog_import_sources s ON s.post_id=p.id
        WHERE p.id=(SELECT post_id FROM blog_import_sources WHERE source_key=?) OR p.slug=?'
        . ($lock && app_db_is_mysql($pdo) ? ' FOR UPDATE' : ''));
}

function blog_import_update_target(PDOStatement $lookup, string $key, string $slug): ?array
{
    $lookup->execute([$key, $slug]);
    $rows = $lookup->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) return null;
    $row = $rows[0];
    if ($row['source_key'] !== null && $row['source_key'] !== $key) return null;
    return $row;
}

function blog_import_update_version(array $post): string
{
    // Include the actual fields. Edits can share a timestamp, and image
    // localization can change content without touching updated_at.
    return hash('sha256', serialize(array_map('strval', $post)));
}

function blog_import_update_matches(?array $post, array $record): bool
{
    return $post !== null && ($record['updateId'] ?? null) === $post['id']
        && ($record['updateVersion'] ?? null) === blog_import_update_version($post);
}

// Match a migrated site's existing links by label, path, query and fragment.
// Only reuse a replacement origin when all matches for the old site agree.
function blog_import_update_origin(string $site, string $incoming, string $current): ?string
{
    if (!preg_match('~^https?://[^/?#\s]+~i', $site, $base)) return null;
    $pattern = '~(?<!!)\[([^\]\n]+)\]\((https?://[^/?#\s)]+)([^)\s]*)\)~i';
    preg_match_all($pattern, $current, $saved, PREG_SET_ORDER);
    $origins = [];
    foreach ($saved as $link) {
        $origins[$link[1] . "\n" . $link[3]][$link[2]] = true;
    }
    preg_match_all($pattern, $incoming, $links, PREG_SET_ORDER);
    $matches = [];
    foreach ($links as $link) {
        if ($link[2] !== $base[0]) continue;
        $matches += $origins[$link[1] . "\n" . $link[3]] ?? [];
    }
    if (count($matches) !== 1) return null;
    $origin = array_key_first($matches);
    if ($origin === $base[0] || !preg_match('~^https?://[a-z0-9.-]+(?::[0-9]+)?$~iD', $origin)) return null;
    return $origin;
}

// Shared by the preview and worker. Keep uploaded files attached to their
// original image slots. No HTTP request is necessary to repair article links.
function blog_import_update_values(array $record, array $post): array
{
    $markdown = blog_wordpress_markdown($record['wordpressHtml'], $record['wordpressSite']);
    $origin = blog_import_update_origin($record['wordpressSite'], $markdown, $post['content']);
    if ($origin !== null) {
        $from = preg_quote((string) parse_url($record['wordpressSite'], PHP_URL_HOST), '~');
        $markdown = preg_replace_callback('~\]\(https?://' . $from . '(?=[/?#)])~i',
            static fn() => '](' . $origin, $markdown) ?? $markdown;
    }
    $image = '~!\[([^\]]*)\]\(([^\s)]+)\)~';
    preg_match_all($image, $post['content'], $saved, PREG_SET_ORDER);
    $index = 0;
    $markdown = preg_replace_callback($image, static function (array $match) use ($saved, &$index): string {
        $old = $saved[$index++] ?? null;
        if ($old && $old[1] === $match[1] && str_starts_with($old[2], '/uploads/blogs/')) return $old[0];
        return $match[0];
    }, $markdown) ?? $markdown;
    $seo = $record['wordpressSeo'];
    $title = mb_strcut(trim($record['title']), 0, 160, 'UTF-8');
    $seoTitle = $record['seoTitle'];
    $description = $record['excerpt'];
    // A missing SEO field in the XML must not erase an existing value.
    if ($seo['title'] === 'title' && trim($post['seo_title']) !== '') {
        $seoTitle = blog_wordpress_text($post['seo_title']);
        $seo['title'] = 'existing';
    }
    if (in_array($seo['description'], ['excerpt', 'content'], true) && trim($post['excerpt']) !== '') {
        $description = blog_wordpress_text($post['excerpt']);
        $seo['description'] = 'existing';
    }
    return [
        'title' => $title, 'seoTitle' => normalize_seo_title(mb_strcut($seoTitle, 0, 160, 'UTF-8')),
        'description' => mb_strcut($description, 0, 360, 'UTF-8'),
        'content' => blog_normalize_content_links($markdown), 'sources' => $seo,
    ];
}
