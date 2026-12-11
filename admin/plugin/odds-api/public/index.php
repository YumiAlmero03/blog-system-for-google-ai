<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../includes/env.php';
if (($_GET['credits'] ?? '') === '1') { require __DIR__ . '/image-credits.php'; exit; }
$imageOrigin = site_origin();
$assetVersion = max(filemtime(__DIR__ . '/app.js'), filemtime(__DIR__ . '/render.js'));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$imageSources = $imageOrigin === '' ? '' : ' ' . $imageOrigin;
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' https: data:{$imageSources}; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors *");
?>
<!doctype html>
<html lang="en"<?= ($_GET['theme'] ?? '') === 'jade' ? ' data-theme="jade"' : '' ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <title>Sports Odds</title>
  <link rel="stylesheet" href="<?= htmlspecialchars(app_url('/admin/plugin/odds-api/public/index-Iycxdcl7.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(app_url('/admin/plugin/odds-api/public/tailwind.min.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(app_url('/admin/plugin/odds-api/public/layout.css'), ENT_QUOTES, 'UTF-8') ?>">
  <script type="module" src="<?= htmlspecialchars(app_url('/admin/plugin/odds-api/public/app.js?v=' . $assetVersion), ENT_QUOTES, 'UTF-8') ?>"></script>
</head>
<body class="min-h-screen text-white antialiased p-3 sm:p-5">
  <main class="max-w-7xl mx-auto flex flex-col gap-4">
    <header id="iframe-header" class="flex items-center justify-between gap-4 pb-4 border-b border-white/10 w-full">
      <div class="iframe-header-titles flex items-center flex-wrap gap-3 min-w-0 flex-1">
        <h1 id="iframe-title" class="text-xl sm:text-2xl font-black text-white tracking-tight">Sports Odds</h1>
        <div id="iframe-title-section" class="flex items-center flex-wrap gap-3 min-w-0" hidden></div>
      </div>
      <button id="refresh" type="button" class="secondary-glass-button px-4 py-2 rounded-lg text-sm font-semibold flex items-center gap-2 cursor-pointer disabled:opacity-50">Refresh</button>
    </header>
    <div id="events" class="w-full"
         data-layout-url="<?= htmlspecialchars(app_url('/odds-api/sports-layout.php'), ENT_QUOTES, 'UTF-8') ?>"
         data-app-base-path="<?= htmlspecialchars(app_base_path(), ENT_QUOTES, 'UTF-8') ?>"
         data-upload-base-url="<?= htmlspecialchars($imageOrigin . app_url('/uploads/'), ENT_QUOTES, 'UTF-8') ?>"></div>
  </main>
</body>
</html>
