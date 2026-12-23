<?php
declare(strict_types=1);

function blog_clean_faq_question(string $question): string
{
    $cleaned = str_replace('****', '', trim($question));
    $cleaned = preg_replace('/^\*+|\*+$/', '', $cleaned) ?? $cleaned;
    return trim(preg_replace('/\s+/u', ' ', $cleaned) ?? '');
}

function blog_wordpress_document(string $html): DOMDocument
{
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    return $doc;
}

// WXR CDATA can contain HTML entities even after XML has been decoded. Only
// decode plain fields here. The DOM already decodes article text and hrefs.
function blog_wordpress_text(string $text): string
{
    return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'));
}

function blog_wordpress_link_url(string $href): string
{
    $href = trim($href);
    if (str_starts_with($href, '//')) $href = 'https:' . $href;
    if (!preg_match('~^(?:https?://[^/?#]|/(?!/))~i', $href) || preg_match('/[\x00-\x20\x7f<>"\\\\]/', $href)) return '';
    return str_replace(['(', ')', '*', "\x60"], ['%28', '%29', '%2A', '%60'], $href);
}

function blog_wordpress_nofollow(DOMElement $link): bool
{
    // Some exported rel lists end in punctuation, e.g. "nofollow.".
    return preg_match('/(?:^|\s)nofollow\.?(?:\s|$)/i', $link->getAttribute('rel')) === 1;
}

function blog_wordpress_image_url(string $url, string $site): string
{
    $url = trim($url);
    if (str_starts_with($url, '//')) $url = 'https:' . $url;
    if (str_starts_with($url, '/') && preg_match('~^https?://[^/?#]+~i', $site, $origin)) $url = $origin[0] . $url;
    return preg_match('#^(https?://|/(?!/))[^\s<>]+$#i', $url) ? str_replace(['(', ')'], ['%28', '%29'], $url) : '';
}

// Share the choice of lazy/srcset candidate between staging and Markdown rendering.
function blog_wordpress_image_source(DOMElement $image, string $site): string
{
    foreach (['data-src', 'data-lazy-src', 'src', 'srcset'] as $attribute) {
        $candidate = trim($image->getAttribute($attribute));
        if ($attribute === 'srcset') $candidate = preg_split('/[\s,]+/', $candidate)[0] ?? '';
        $url = blog_wordpress_image_url($candidate, $site);
        if ($url !== '') return $url;
    }
    return '';
}

// Convert WordPress article HTML to the editor's Markdown, without executing HTML.
function blog_wordpress_markdown(string $html, string $site = ''): string
{
    if (trim($html) === '') return '';
    $doc = blog_wordpress_document($html);
    $render = static function (DOMNode $node) use (&$render, $site): string {
        if ($node instanceof DOMText) return str_replace(':::', ': : :', preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
        if (!$node instanceof DOMElement) return '';
        $tag = strtolower($node->tagName);
        // Never carry inline code/styles into a post; their text would otherwise show as content.
        if (in_array($tag, ['script', 'style', 'noscript', 'template'], true)) return '';
        if ($node->getAttribute('data-faq-block') === '1') {
            return "\n\n" . trim($node->textContent) . "\n\n";
        }
        if ($tag === 'table') {
            $rows = [];
            $hasHeadings = false;
            $trElements = $node->getElementsByTagName('tr');
            $rowIndex = 0;
            foreach ($trElements as $tr) {
                $cells = [];
                $isHeaderRow = false;
                foreach ($tr->childNodes as $cell) {
                    if (!$cell instanceof DOMElement) continue;
                    $cellTag = strtolower($cell->tagName);
                    if (!in_array($cellTag, ['td', 'th'], true)) continue;
                    if ($cellTag === 'th') $isHeaderRow = true;
                    $cellContent = '';
                    foreach ($cell->childNodes as $child) $cellContent .= $render($child);
                    $cleanCell = trim(preg_replace('/\s+/u', ' ', $cellContent) ?? '');
                    $cleanCell = str_replace('|', '\\|', $cleanCell);
                    $cells[] = $cleanCell;
                }
                if ($cells) {
                    if ($rowIndex === 0 && ($isHeaderRow || strtolower($tr->parentNode?->nodeName ?? '') === 'thead')) {
                        $hasHeadings = true;
                    }
                    $rows[] = '| ' . implode(' | ', $cells) . ' |';
                    $rowIndex++;
                }
            }
            if ($rows === []) return '';
            return "\n\n:::table\n" . ($hasHeadings ? "headings: true\n" : "") . implode("\n", $rows) . "\n:::\n\n";
        }
        $text = '';
        foreach ($node->childNodes as $child) $text .= $render($child);
        if ($tag === 'a') {
            $href = blog_wordpress_link_url($node->getAttribute('href'));
            $nofollow = blog_wordpress_nofollow($node) ? '{nofollow}' : '';
            $label = trim($text);
            // A linked image must keep its own brackets: [![alt](src)](href). Stripping them
            // produced "[!alt(src)](href)", which no editor or renderer shows as an image.
            if ($href !== '' && preg_match('/^(?:!\[[^\]]*\]\([^)\s]+\)\s*)+$/', $label) === 1) {
                return "\n\n[" . $label . '](' . $href . ')' . $nofollow . "\n\n";
            }
            return $href !== '' ? '[' . str_replace(['[', ']'], '', $label) . '](' . $href . ')' . $nofollow : $text;
        }
        if ($tag === 'img') {
            $src = blog_wordpress_image_source($node, $site);
            return $src !== '' ? "\n\n![" . str_replace(['[', ']'], '', $node->getAttribute('alt')) . '](' . $src . ")\n\n" : '';
        }
        if (preg_match('/^h([1-6])$/', $tag, $match)) return "\n\n" . str_repeat('#', (int) $match[1]) . ' ' . trim($text) . "\n\n";
        // An empty emphasis span (often just <br>) produces unpaired Markdown
        // markers that can move the next link's text outside its anchor.
        if (in_array($tag, ['strong', 'b'], true)) return trim($text) === '' ? $text : '**' . trim($text) . '**';
        if (in_array($tag, ['em', 'i'], true)) return trim($text) === '' ? $text : '*' . trim($text) . '*';
        if ($tag === 'br') return "\n";
        if ($tag === 'li') return "\n" . ($node->parentNode?->nodeName === 'ol' ? '1. ' : '- ') . trim($text);
        if ($tag === 'blockquote') return "\n\n> " . str_replace("\n", "\n> ", trim($text)) . "\n\n";
        if ($tag === 'pre') return "\n\n```\n" . str_replace(':::', ': : :', $node->textContent) . "\n```\n\n";
        if ($tag === 'code') return '`' . trim($text) . '`';
        if (in_array($tag, ['td', 'th'], true)) return trim($text) . ' | ';
        if (in_array($tag, ['p', 'div', 'section', 'figure', 'ul', 'ol'], true)) return "\n\n" . trim($text) . "\n\n";
        return $text;
    };

    // Detect and convert FAQ structures in DOM before rendering
    $xpath = new DOMXPath($doc);

    // 1. Heading-based FAQ sections: <h1>-<h6> with "faq" / "frequently asked questions"
    $headings = iterator_to_array($xpath->query('//h1 | //h2 | //h3 | //h4 | //h5 | //h6'));
    foreach ($headings as $h) {
        if (!preg_match('/\b(faqs?|frequently asked questions)\b/i', trim($h->textContent))) continue;
        $level = (int) substr($h->nodeName, 1);
        $curr = $h->nextSibling;
        $items = [];
        $currentQ = null;
        $currentA = [];
        $nodesToRemove = [];

        while ($curr) {
            $next = $curr->nextSibling;
            if ($curr instanceof DOMElement) {
                $tag = strtolower($curr->tagName);
                if (preg_match('/^h([1-6])$/', $tag, $m)) {
                    $currLevel = (int) $m[1];
                    if ($currLevel <= $level) {
                        break; // Stop at next heading of same or higher hierarchy
                    }
                    if ($currentQ !== null) {
                        $items[] = ['q' => $currentQ, 'a' => trim(implode(' ', $currentA))];
                        $currentA = [];
                    }
                    $qText = trim($render($curr));
                    $qText = preg_replace('/^#+\s*/', '', $qText);
                    $qText = preg_replace('/^(?:Q|Question)\s*:\s*/i', '', $qText);
                    $currentQ = $qText;
                    $nodesToRemove[] = $curr;
                } else if ($tag === 'details') {
                    $summary = $curr->getElementsByTagName('summary')->item(0);
                    $qText = $summary ? trim($render($summary)) : '';
                    $aText = '';
                    foreach ($curr->childNodes as $c) {
                        if ($c !== $summary) $aText .= ' ' . trim($render($c));
                    }
                    if ($currentQ !== null) {
                        $items[] = ['q' => $currentQ, 'a' => trim(implode(' ', $currentA))];
                        $currentQ = null;
                        $currentA = [];
                    }
                    if ($qText !== '') {
                        $items[] = ['q' => $qText, 'a' => trim($aText)];
                    }
                    $nodesToRemove[] = $curr;
                } else if ($tag === 'dl') {
                    $dlQ = null;
                    $dlA = [];
                    foreach ($curr->childNodes as $dlChild) {
                        if (!$dlChild instanceof DOMElement) continue;
                        $dlTag = strtolower($dlChild->tagName);
                        if ($dlTag === 'dt') {
                            if ($dlQ !== null) {
                                $items[] = ['q' => $dlQ, 'a' => trim(implode(' ', $dlA))];
                                $dlA = [];
                            }
                            $dlQ = trim($render($dlChild));
                        } else if ($dlTag === 'dd') {
                            $dlA[] = trim($render($dlChild));
                        }
                    }
                    if ($dlQ !== null) {
                        $items[] = ['q' => $dlQ, 'a' => trim(implode(' ', $dlA))];
                    }
                    $nodesToRemove[] = $curr;
                } else {
                    $strong = $curr->getElementsByTagName('strong')->item(0) ?? $curr->getElementsByTagName('b')->item(0);
                    $isStrongQuestion = false;
                    if ($strong && $strong->parentNode === $curr && ($curr->childNodes->length === 1 || preg_match('/\?\s*$/', trim($strong->textContent)))) {
                        $textBefore = '';
                        foreach ($curr->childNodes as $cn) {
                            if ($cn === $strong) break;
                            $textBefore .= trim($cn->textContent);
                        }
                        if ($textBefore === '') {
                            $isStrongQuestion = true;
                        }
                    }

                    if ($isStrongQuestion) {
                        if ($currentQ !== null) {
                            $items[] = ['q' => $currentQ, 'a' => trim(implode(' ', $currentA))];
                            $currentA = [];
                        }
                        $qText = trim($render($strong));
                        $qText = preg_replace('/^\*\*|\*\*$/', '', $qText);
                        $qText = preg_replace('/^(?:Q|Question)\s*:\s*/i', '', $qText);
                        $currentQ = $qText;
                        // Gutenberg often stores the entire answer, including
                        // references, after the bold question in the same <p>.
                        $inlineAnswer = '';
                        for ($sibling = $strong->nextSibling; $sibling; $sibling = $sibling->nextSibling) {
                            $inlineAnswer .= $render($sibling);
                        }
                        if (trim($inlineAnswer) !== '') $currentA[] = trim($inlineAnswer);
                        $nodesToRemove[] = $curr;
                    } else if ($currentQ !== null) {
                        $currentA[] = trim($render($curr));
                        $nodesToRemove[] = $curr;
                    }
                }
            }
            $curr = $next;
        }
        if ($currentQ !== null) {
            $items[] = ['q' => $currentQ, 'a' => trim(implode(' ', $currentA))];
        }

        if ($items) {
            $faqLines = [];
            foreach ($items as $item) {
                $q = blog_clean_faq_question((string) $item['q']);
                $a = trim(preg_replace('/\s+/u', ' ', $item['a']) ?? '');
                $a = preg_replace('/^(?:A|Answer)\s*:\s*/i', '', $a);
                if ($q !== '' || $a !== '') {
                    $faqLines[] = 'Q: ' . $q . "\nA: " . $a;
                }
            }
            if ($faqLines) {
                $faqBlock = ":::faq\n" . implode("\n\n", $faqLines) . "\n:::";
                $placeholder = $doc->createElement('div');
                $placeholder->setAttribute('data-faq-block', '1');
                $placeholder->textContent = $faqBlock;
                $h->parentNode->insertBefore($placeholder, $h->nextSibling);
                foreach ($nodesToRemove as $remNode) {
                    if ($remNode->parentNode) {
                        $remNode->parentNode->removeChild($remNode);
                    }
                }
            }
        }
    }

    // 2. Schema.org FAQPage containers, Yoast/RankMath FAQ blocks
    $faqContainers = iterator_to_array($xpath->query('//*[contains(@itemtype, "FAQPage") or contains(@class, "wp-block-yoast-faq-block") or contains(@class, "wp-block-rank-math-faq-block") or contains(@class, "schema-faq-section")]'));
    foreach ($faqContainers as $container) {
        if (!$container->parentNode) continue;
        $qElements = iterator_to_array($xpath->query('.//*[@itemprop="name" or contains(@class, "schema-faq-question") or contains(@class, "rank-math-question")]', $container));
        $items = [];
        foreach ($qElements as $qEl) {
            $parentItem = $qEl->parentNode;
            $aEl = $xpath->query('.//*[@itemprop="text" or @itemprop="acceptedAnswer" or contains(@class, "schema-faq-answer") or contains(@class, "rank-math-answer")]', $parentItem)->item(0);
            $q = trim($render($qEl));
            $a = $aEl ? trim($render($aEl)) : '';
            $q = preg_replace('/^#+\s*/', '', $q);
            $q = blog_clean_faq_question(preg_replace('/^(?:Q|Question)\s*:\s*/i', '', $q) ?? $q);
            $a = trim(preg_replace('/^(?:A|Answer)\s*:\s*/i', '', $a));
            if ($q !== '' || $a !== '') {
                $items[] = 'Q: ' . $q . "\nA: " . $a;
            }
        }
        if ($items) {
            $placeholder = $doc->createElement('div');
            $placeholder->setAttribute('data-faq-block', '1');
            $placeholder->textContent = ":::faq\n" . implode("\n\n", $items) . "\n:::";
            $container->parentNode->insertBefore($placeholder, $container);
            $container->parentNode->removeChild($container);
        }
    }

    // 3. Standalone details elements
    $detailsList = iterator_to_array($doc->getElementsByTagName('details'));
    foreach ($detailsList as $d) {
        if (!$d->parentNode || $d->getAttribute('data-faq-block') === '1') continue;
        $group = [$d];
        $next = $d->nextSibling;
        while ($next) {
            if ($next instanceof DOMElement && strtolower($next->tagName) === 'details') {
                $group[] = $next;
                $next = $next->nextSibling;
            } else if ($next instanceof DOMText && trim($next->textContent) === '') {
                $next = $next->nextSibling;
            } else {
                break;
            }
        }
        $items = [];
        foreach ($group as $itemNode) {
            $summary = $itemNode->getElementsByTagName('summary')->item(0);
            $q = $summary ? trim($render($summary)) : '';
            $a = '';
            foreach ($itemNode->childNodes as $c) {
                if ($c !== $summary) $a .= ' ' . trim($render($c));
            }
            $q = blog_clean_faq_question($q);
            $a = trim(preg_replace('/\s+/u', ' ', $a) ?? '');
            $a = preg_replace('/^(?:A|Answer)\s*:\s*/i', '', $a);
            if ($q !== '' || $a !== '') {
                $items[] = 'Q: ' . $q . "\nA: " . $a;
            }
        }
        if ($items) {
            $placeholder = $doc->createElement('div');
            $placeholder->setAttribute('data-faq-block', '1');
            $placeholder->textContent = ":::faq\n" . implode("\n\n", $items) . "\n:::";
            $d->parentNode->insertBefore($placeholder, $d);
            foreach ($group as $rem) {
                if ($rem->parentNode) $rem->parentNode->removeChild($rem);
            }
        }
    }

    $result = $render($doc->getElementsByTagName('body')->item(0));
    // Disallow executable custom-code blocks in imported content.
    $result = preg_replace('/^:::custom-code\b/im', ': : :custom-code', $result) ?? $result;
    return trim(preg_replace('/\n{3,}/', "\n\n", $result) ?? $result);
}

// Convert Markdown FAQ sections (e.g. ## FAQs followed by ### Question/answer lines) to native :::faq blocks.
function blog_convert_markdown_faqs(string $markdown): string
{
    if (!preg_match('/\b(faqs?|frequently asked questions)\b/i', $markdown)) {
        return $markdown;
    }
    return preg_replace_callback('/((?:^|\n)#{1,4}\s+(?:faqs?|frequently asked questions)\b[^\n]*\n)([\s\S]*?)(?=(?:\n#{1,2}\s+[^\n]+|$))/i', static function (array $m): string {
        $heading = $m[1];
        $body = $m[2];
        if (str_contains($body, ':::faq')) {
            return $m[0];
        }
        $qRegex = '/(?:^|\n)#{3,5}\s+([^\n]+)\n+([\s\S]*?)(?=(?:\n#{3,5}\s+[^\n]+|$))/';
        $matches = [];
        if (!preg_match_all($qRegex, $body, $matches, PREG_SET_ORDER)) {
            return $m[0];
        }
        $items = [];
        foreach ($matches as $match) {
            $q = trim(preg_replace('/^#+\s*/', '', $match[1]));
            $q = blog_clean_faq_question(preg_replace('/^(?:Q|Question)\s*:\s*/i', '', $q) ?? $q);
            $a = trim(preg_replace('/\s+/u', ' ', $match[2]) ?? '');
            $a = trim(preg_replace('/^(?:A|Answer)\s*:\s*/i', '', $a));
            if ($q !== '' || $a !== '') {
                $items[] = "Q: " . $q . "\nA: " . $a;
            }
        }
        if (!$items) {
            return $m[0];
        }
        return $heading . "\n:::faq\n" . implode("\n\n", $items) . "\n:::\n\n";
    }, $markdown) ?? $markdown;
}

/**
 * Repair image Markdown left behind by earlier WordPress imports.
 *  - "[!alt(src)](href){nofollow}" (brackets lost) becomes "[![alt](src)](href){nofollow}".
 *  - Remote image URLs in "![alt](https://…)" are swapped for local copies via $localize(url): string,
 *    which may throw; failed URLs stay untouched and are reported.
 * Returns ['content' => string, 'fixed' => int, 'localized' => int, 'failures' => string[]].
 */
function blog_repair_image_markdown(string $markdown, callable $localize): array
{
    $fixed = $localized = 0;
    $failures = [];
    $markdown = preg_replace_callback(
        '/\[!([^\[\]()\n]*)\((https?:\/\/[^)\s]+)\)\]\((https?:\/\/[^)\s]+|\/[^)\s]*)\)(\{nofollow\})?/',
        static function (array $m) use (&$fixed): string {
            $fixed++;
            return '[![' . $m[1] . '](' . $m[2] . ')](' . $m[3] . ')' . ($m[4] ?? '');
        },
        $markdown
    ) ?? $markdown;
    $markdown = preg_replace_callback('/^(Q:\s*)(.+)$/m', static function (array $m) use (&$fixed): string {
        $cleaned = blog_clean_faq_question($m[2]);
        if ($cleaned !== trim($m[2])) $fixed++;
        return $m[1] . $cleaned;
    }, $markdown) ?? $markdown;
    $cache = [];
    $markdown = preg_replace_callback(
        '/(!\[[^\]]*\]\()(https?:\/\/[^)\s]+)(\))/',
        static function (array $m) use (&$cache, &$localized, &$failures, $localize): string {
            $remote = $m[2];
            if (!array_key_exists($remote, $cache)) {
                try { $cache[$remote] = (string) $localize($remote); }
                catch (Throwable $error) { $cache[$remote] = null; $failures[] = $remote . ' (' . $error->getMessage() . ')'; }
            }
            if ($cache[$remote] === null) return $m[0];
            $localized++;
            return $m[1] . $cache[$remote] . $m[3];
        },
        $markdown
    ) ?? $markdown;
    return ['content' => $markdown, 'fixed' => $fixed, 'localized' => $localized, 'failures' => $failures];
}

// Resolve fields independently. An empty custom value must not hide a usable
// Yoast or Rank Math value. Keep the source for pre-import review.
function blog_wordpress_seo_value(array $meta, array $keys): array
{
    foreach ($keys as $key) {
        $value = blog_wordpress_text($meta[$key] ?? '');
        if ($value !== '' && !str_contains($value, '%%')) return [$value, $key];
    }
    return ['', ''];
}

function blog_wordpress_excerpt(string $html): string
{
    $html = preg_replace('~<(script|style|noscript|template)\b[^>]*>.*?</\1>~is', '', $html) ?? '';
    $html = preg_replace('~<(?:br\b|/(?:p|h[1-6]|li|div)\b)[^>]*>~i', ' ', $html) ?? '';
    $text = blog_wordpress_text(strip_tags($html));
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if (strlen($text) <= 360) return $text;
    $excerpt = mb_strcut($text, 0, 360, 'UTF-8');
    // Prefer complete sentences when the CMS excerpt limit cuts off the text.
    return preg_replace('/(?<=[.!?])\s+[^.!?]*$/u', '', $excerpt) ?? $excerpt;
}

// Shared by the streaming upload and the existing manifest/repair tools.
function blog_wordpress_record(SimpleXMLElement $item, string $wp, string $excerptNamespace, array $authors, array $images, array $parentImages, bool $deferContent): ?array
{
    $data = $item->children($wp);
    $status = (string) $data->status;
    if ((string) $data->post_type !== 'post' || !in_array($status, ['publish', 'draft', 'pending', 'future', 'private'], true)) return null;
    $meta = [];
    foreach ($data->postmeta as $entry) {
        $key = (string) $entry->meta_key;
        $value = trim((string) $entry->meta_value);
        if ($value !== '' || !isset($meta[$key])) $meta[$key] = $value;
    }
    $categories = $tags = [];
    foreach ($item->category as $category) {
        if ((string) $category['domain'] === 'category') $categories[] = blog_wordpress_text((string) $category);
        if ((string) $category['domain'] === 'post_tag') $tags[] = blog_wordpress_text((string) $category);
    }
    $date = static function (string $value): ?int { return $value !== '' && !str_starts_with($value, '0000-') ? (strtotime($value . ' UTC') ?: null) : null; };
    $published = $date((string) $data->post_date_gmt) ?? $date((string) $data->post_date);
    $title = blog_wordpress_text((string) $item->title);
    $postId = trim((string) $data->post_id);
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $postId)) $postId = '';
    $slug = normalize_slug((string) $data->post_name) ?: normalize_slug($title);
    // A slug cut at the editor's length limit can end on a separator. Keep
    // the staged ID identical to the slug after storage normalizes it again.
    $slug = rtrim($slug, '-');
    if ($slug === '' && $postId !== '') $slug = 'wordpress-' . $postId;
    $creator = (string) $item->children('http://purl.org/dc/elements/1.1/')->creator;
    $rawContent = (string) $item->children('http://purl.org/rss/1.0/modules/content/')->encoded;
    [$seoTitle, $titleSource] = blog_wordpress_seo_value($meta, ['_bybet_seo_title', '_yoast_wpseo_title', 'rank_math_title']);
    [$excerpt, $descriptionSource] = blog_wordpress_seo_value($meta, ['_bybet_meta_description', '_yoast_wpseo_metadesc', 'rank_math_description']);
    if ($descriptionSource === '') {
        $excerpt = blog_wordpress_excerpt((string) $item->children($excerptNamespace)->encoded);
        $descriptionSource = $excerpt !== '' ? 'excerpt' : 'content';
        if ($excerpt === '') $excerpt = blog_wordpress_excerpt($rawContent);
    }
    $content = $deferContent ? '' : blog_wordpress_markdown($rawContent);
    $thumbnail = trim($meta['_thumbnail_id'] ?? '');
    $featured = ($images[$thumbnail] ?? '') ?: ($parentImages[$postId] ?? '');
    return [
        'wordpressId' => $postId, 'wordpressCategories' => array_values(array_unique($categories)),
        'missingThumbnail' => $thumbnail !== '' && $featured === '',
        'id' => $slug, 'slug' => $slug, 'title' => $title,
        ...($deferContent ? ['wordpressHtml' => $rawContent] : []),
        'content' => $content, 'author' => blog_wordpress_text($authors[$creator] ?? $creator),
        'category' => $categories[0] ?? '', 'wordpressTags' => array_slice($tags, 0, 100),
        'excerpt' => $excerpt, 'seoTitle' => $titleSource !== '' ? $seoTitle : $title,
        'wordpressSeo' => [
            'bybet' => isset($meta['_bybet_seo_title']) || isset($meta['_bybet_meta_description']),
            'title' => $titleSource ?: 'title', 'description' => $descriptionSource,
        ],
        'wordpressLink' => blog_wordpress_link_url(blog_wordpress_text((string) $item->link)),
        'focusKeyphrase' => blog_wordpress_text($meta['_yoast_wpseo_focuskw'] ?? $meta['rank_math_focus_keyword'] ?? ''),
        'featuredImage' => blog_wordpress_text($featured),
        'status' => trim((string) $data->post_password) !== '' ? 'draft' : match ($status) { 'publish' => 'published', 'future' => 'scheduled', default => 'draft' },
        'publishedAt' => $status === 'publish' ? $published : null,
        'scheduledAt' => $status === 'future' ? $published : null,
        'createdAt' => $published ?? time(), 'updatedAt' => $date((string) $data->post_modified_gmt) ?? $date((string) $data->post_modified) ?? $published ?? time(),
    ];
}

function blog_wordpress_manifest(string $xml, bool $deferContent = false): array
{
    if (!function_exists('simplexml_load_string') || !class_exists('DOMDocument')) throw new RuntimeException('WordPress import requires the PHP XML extension.');
    if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) throw new InvalidArgumentException('XML document types and entities are not supported.');
    $previous = libxml_use_internal_errors(true);
    try {
        $root = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    if ($root === false) throw new InvalidArgumentException('Invalid WordPress XML export.');
    $namespaces = $root->getDocNamespaces(true);
    $wp = $namespaces['wp'] ?? '';
    if ($root->getName() !== 'rss' || !preg_match('#^http://wordpress.org/export/1\.[012]/$#', $wp) || !isset($root->channel) || trim((string) $root->channel->children($wp)->wxr_version) === '') throw new InvalidArgumentException('Select a WordPress WXR XML export.');
    $authors = $images = $parentImages = $blogs = [];
    $remoteImages = [];
    $skipped = 0;
    foreach ($root->channel->children($wp)->author as $author) $authors[(string) $author->author_login] = (string) $author->author_display_name;
    foreach ($root->channel->item as $item) {
        $data = $item->children($wp);
        if ((string) $data->post_type === 'attachment') {
            $attachmentUrl = (string) $data->attachment_url;
            $images[(string) $data->post_id] = $attachmentUrl;
            $parentId = (string) $data->post_parent;
            if ($parentId !== '' && (int) $parentId > 0 && $attachmentUrl !== '' && !isset($parentImages[$parentId])) {
                $parentImages[$parentId] = $attachmentUrl;
            }
        }
    }
    foreach ($root->channel->item as $item) {
        $record = blog_wordpress_record($item, $wp, $namespaces['excerpt'] ?? $wp . 'excerpt/', $authors, $images, $parentImages, $deferContent);
        if ($record === null) { $skipped++; continue; }
        $blogs[] = $record;
        $rawContent = (string) $item->children('http://purl.org/rss/1.0/modules/content/')->encoded;
        if (preg_match_all('#(?:src|srcset)=["\']([^"\']+)["\']#i', $rawContent, $matches)) {
            foreach ($matches[1] as $candidate) {
                foreach (preg_split('/\s*,\s*/', $candidate) ?: [] as $part) {
                    $url = trim((string) preg_split('/\s+/', trim($part))[0]);
                    if (preg_match('#^https?://#i', $url)) $remoteImages[$url] = true;
                }
            }
        }
    }
    if (!$blogs) throw new InvalidArgumentException('The WordPress export contains no importable blog posts.');
    foreach ($images as $url) if (preg_match('#^https?://#i', $url)) $remoteImages[$url] = true;
    return ['format' => 'wordpress-wxr', 'blogs' => $blogs, 'skipped' => $skipped, 'images' => array_keys($remoteImages)];
}
