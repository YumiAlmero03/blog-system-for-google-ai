<?php
declare(strict_types=1);

require_once __DIR__ . '/admin/includes/blog-sitemap.php';

header('Content-Type: application/xml; charset=UTF-8');
echo blog_sitemap_render_xml();
