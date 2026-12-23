<?php
declare(strict_types=1);

require_once __DIR__ . '/blog-wordpress-import.php';

function blog_wordpress_reader(string $source): XMLReader
{
    $reader = new XMLReader();
    if (!$reader->open($source, null, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new InvalidArgumentException('Cannot read WordPress XML.');
    }
    $reader->setParserProperty(XMLReader::LOADDTD, false);
    $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
    $reader->setParserProperty(XMLReader::VALIDATE, false);
    return $reader;
}

// A thumbnail or author can appear after the post using it. Validate the entire
// document and index only these references before expanding any individual item.
function blog_wordpress_index(XMLReader $reader): array
{
    $wp = $excerpt = $section = $field = '';
    $header = $fields = $authors = $images = $parents = [];
    $channels = $entries = $bytes = $nodes = $indexBytes = 0;
    $inChannel = false;
    while ($reader->read()) {
        $depth = $reader->depth;
        $type = $reader->nodeType;
        $name = $reader->name;
        if ($type === XMLReader::DOC_TYPE || $type === XMLReader::ENTITY_REF || $type === XMLReader::ENTITY) {
            throw new InvalidArgumentException('XML document types and entities are not supported.');
        }
        if (libxml_get_last_error() || $depth > 64) throw new InvalidArgumentException('Invalid or deeply nested WordPress XML.');
        if ($type === XMLReader::ELEMENT) {
            if ($depth === 0) {
                $wp = (string) $reader->lookupNamespace('wp');
                $excerpt = $reader->lookupNamespace('excerpt') ?: $wp . 'excerpt/';
                if ($name !== 'rss' || !preg_match('#^https?://wordpress.org/export/1\.[012]/$#D', $wp)) {
                    throw new InvalidArgumentException('Select a WordPress WXR XML export.');
                }
            } elseif ($depth === 1) {
                $inChannel = $name === 'channel';
                if (!$inChannel || ++$channels !== 1) throw new InvalidArgumentException('Expected one WordPress channel.');
            } elseif ($depth === 2 && $inChannel) {
                $bytes = $nodes = 0;
                $fields = [];
                $section = $name;
                $field = '';
                if ($section === 'item' && ++$entries > 50000) throw new InvalidArgumentException('Split exports larger than 50,000 items.');
            } elseif ($depth === 3) {
                $field = $reader->namespaceURI === $wp ? $reader->localName : '';
            }

            $bytes += strlen($name);
            if ($reader->moveToFirstAttribute()) {
                do {
                    $bytes += strlen($reader->name) + strlen($reader->value);
                } while ($reader->moveToNextAttribute());
                $reader->moveToElement();
            }
        } elseif ($type === XMLReader::END_ELEMENT && $depth === 2) {
            $id = trim($fields['post_id'] ?? '');
            if ($section === 'item' && ($fields['post_type'] ?? '') === 'attachment' && $id !== '') {
                $url = trim($fields['attachment_url'] ?? '');
                $parent = trim($fields['post_parent'] ?? '');
                $images[$id] = $url;
                if ((int) $parent > 0 && $url !== '') $parents[$parent] ??= $url;
                $indexBytes += strlen($id . $parent . $url);
            } elseif ($section === 'wp:author') {
                $login = $fields['author_login'] ?? '';
                $authors[$login] = $fields['author_display_name'] ?? $login;
                $indexBytes += strlen($login . $authors[$login]);
            }
            $section = '';
        } elseif ($reader->hasValue) {
            $value = $reader->value;
            $bytes += strlen($value);
            if (in_array($type, [XMLReader::TEXT, XMLReader::CDATA], true)) {
                if ($depth === 3 && in_array($section, ['wp:wxr_version', 'wp:base_blog_url', 'wp:base_site_url', 'link'], true)) {
                    $header[$section] = ($header[$section] ?? '') . $value;
                    $indexBytes += strlen($value);
                } elseif ($depth === 4 && in_array($field, ['post_type','post_id','post_parent','attachment_url','author_login','author_display_name'], true)) {
                    $fields[$field] = ($fields[$field] ?? '') . $value;
                    if (strlen($fields[$field]) > 4096) throw new InvalidArgumentException('Oversized WordPress reference.');
                }
            }
        }
        if (++$nodes > 50000 || $bytes > 4 * 1024 * 1024 || $indexBytes > 8 * 1024 * 1024 || count($authors) > 10000) {
            throw new InvalidArgumentException('Oversized WordPress item or reference index. Please split the export.');
        }
    }
    if (libxml_get_last_error() || $channels !== 1 || !preg_match('/^1\.[012]$/D', trim($header['wp:wxr_version'] ?? ''))) {
        throw new InvalidArgumentException('Invalid WordPress WXR XML export.');
    }
    $site = trim($header['wp:base_blog_url'] ?? $header['link'] ?? $header['wp:base_site_url'] ?? '');
    if (strlen($site) > 2048 || !preg_match('~^https?://~i', $site)) $site = '';
    return compact('wp', 'excerpt', 'authors', 'images', 'parents', 'site');
}

function blog_wordpress_stream(string $source, callable $stage): void
{
    if (!class_exists('XMLReader') || !class_exists('DOMDocument') || !function_exists('simplexml_load_string')) {
        throw new RuntimeException('WordPress import requires XMLReader, DOM and SimpleXML.');
    }
    $source = realpath($source);
    if (!$source || !is_file($source) || !is_readable($source) || filesize($source) > BLOG_IMPORT_MAX_BYTES
        || !preg_match('/^(?:\xEF\xBB\xBF)?[\s<]/', (string) file_get_contents($source, false, null, 0, 4))) {
        throw new InvalidArgumentException('Select an uncompressed WordPress XML file up to 100 MB.');
    }
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = null;
    try {
        $reader = blog_wordpress_reader($source);
        $index = blog_wordpress_index($reader);
        $reader->close();
        $reader = blog_wordpress_reader($source);
        $count = 0;
        while ($reader->read()) {
            if ($reader->depth !== 2 || $reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'item') continue;
            $item = simplexml_load_string($reader->readOuterXml(), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($item === false || libxml_get_last_error()) throw new InvalidArgumentException('Invalid WordPress item.');
            $record = blog_wordpress_record($item, $index['wp'], $index['excerpt'], $index['authors'], $index['images'], $index['parents'], true);
            unset($item);
            if ($record === null) continue;
            if (++$count > 20000) throw new InvalidArgumentException('Split exports larger than 20,000 posts.');
            $record['wordpressSite'] = $index['site'];
            $stage($record);
        }
        if (libxml_get_last_error()) throw new InvalidArgumentException('Invalid WordPress XML export.');
        if (!$count) throw new InvalidArgumentException('The WordPress export contains no importable blog posts.');
    } finally {
        $reader?->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
