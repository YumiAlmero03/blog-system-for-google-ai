<?php
declare(strict_types=1);
if (!function_exists('auth_can')) { http_response_code(403); exit; }

$adminCurrentPath = app_route_path($_SERVER['SCRIPT_NAME'] ?? '');
$isSportsRegistry = str_starts_with($adminCurrentPath, '/admin/settings/sports/');
$adminNavItems = [
    [app_url('/admin/blogs.php'), 'Blogs', str_ends_with($adminCurrentPath, '/admin/blogs.php')],
    [app_url('/admin/blog-categories.php'), 'Categories', str_ends_with($adminCurrentPath, '/admin/blog-categories.php')],
    [app_url('/admin/blog-tags.php'), 'Tags', str_ends_with($adminCurrentPath, '/admin/blog-tags.php')],
    [app_url('/admin/seo-checker-v2.php'), 'SEO Checker V2', str_ends_with($adminCurrentPath, '/admin/seo-checker-v2.php')],
    [app_url('/admin/playnow-tracker.php'), 'Play Now Tracker', str_ends_with($adminCurrentPath, '/admin/playnow-tracker.php')],
    [app_url('/admin/playnow-promos.php'), 'Promo Links', str_ends_with($adminCurrentPath, '/admin/playnow-promos.php')],
    [app_url('/admin/contacts.php'), 'Contacts', str_ends_with($adminCurrentPath, '/admin/contacts.php')],
    [app_url('/admin/live-chat.php'), 'Live Chat', str_ends_with($adminCurrentPath, '/admin/live-chat.php')],
    [app_url('/admin/users.php'), 'Users', str_ends_with($adminCurrentPath, '/admin/users.php')],
    [app_url('/admin/index-checker/'), 'Index Checker', str_starts_with($adminCurrentPath, '/admin/index-checker/')],
    [app_url('/admin/settings.php'), 'Settings', (str_ends_with($adminCurrentPath, '/admin/settings.php') || (str_starts_with($adminCurrentPath, '/admin/settings/') && !$isSportsRegistry && !str_starts_with($adminCurrentPath, '/admin/plugin/odds-api/sports/')))],
    [app_url('/admin/blog-publish.php'), 'Publish Post', str_ends_with($adminCurrentPath, '/admin/blog-publish.php')],
    [frontend_url('/blogs/'), 'View Blog Hub', false],
];
if (($_SESSION['user']['role'] ?? '') === 'editor') {
    $adminNavItems = array_values(array_filter($adminNavItems,static fn(array $item): bool => in_array($item[1],['Blogs','Slots','Contacts','Live Chat'],true)));
    foreach ($adminNavItems as &$item) {
        if ($item[1] === 'Blogs' && in_array(auth_route_capability(),['blogs.view','blogs.edit','blogs.publish'],true)) $item[2] = true;
        if ($item[1] === 'Slots' && in_array(auth_route_capability(),['slots.view','slots.edit'],true)) $item[2] = true;
    }
    unset($item);
}
?>
<script src="<?= h(app_url('/admin/table-pagination.js')) ?>" defer></script>
<span id="admin-session-config" hidden data-csrf="<?= h(csrf_token()) ?>" data-idle-timeout="<?= AUTH_INACTIVITY_TIMEOUT ?>"
      data-renew-url="<?= h(app_url('/admin/session-renew.php')) ?>" data-login-url="<?= h(auth_login_url()) ?>"></span>
<script src="<?= h(app_url('/admin/session-renew.js')) ?>" defer></script>
<style>
details.games-nav summary, details.odds-nav summary { list-style: none; user-select: none; }
details.games-nav summary::-webkit-details-marker, details.odds-nav summary::-webkit-details-marker { display: none; }
</style>
<header class="site-header">
  <div class="header-inner">
    <?php
    $appVersion = function_exists('env_value') ? (env_value('APP_VERSION') ?: '') : '';
    if ($appVersion === '') {
        $gitHead = @file_get_contents(__DIR__ . '/../../.git/HEAD');
        if (is_string($gitHead) && str_starts_with(trim($gitHead), 'ref: ')) {
            $refPath = __DIR__ . '/../../.git/' . trim(substr(trim($gitHead), 5));
            $refHash = @file_get_contents($refPath);
            if (is_string($refHash) && strlen(trim($refHash)) >= 7) {
                $appVersion = 'v2 (' . substr(trim($refHash), 0, 7) . ')';
            }
        }
        if ($appVersion === '') {
            $appVersion = 'v2';
        }
    }
    ?>
    <div style="display:flex; align-items:center; gap:8px;">
      <a href="<?= h(app_url('/admin/blogs.php')) ?>" class="brand-logo">
        <span class="badge-tag" style="background-color: var(--brand); color:#fff;"><?= h(strtoupper(str_replace('_',' ',$_SESSION['user']['role'] ?? 'admin'))) ?></span>
      </a>
      <span class="badge-tag" style="font-size:0.75rem; opacity:0.8; background:var(--surface-alt, rgba(128,128,128,0.15)); color:var(--text-muted, inherit);" title="Application Version"><?= h($appVersion) ?></span>
    </div>
    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
      <?php if (is_dir(__DIR__ . '/../plugin/games') && auth_can('slots.view')): ?>
      <details class="games-nav" style="position:relative;">
        <summary class="btn <?= str_starts_with($adminCurrentPath, '/admin/plugin/games/') ? 'btn-primary' : 'btn-secondary' ?> btn-sm">Games ▾</summary>
        <div style="position:absolute;z-index:100;top:calc(100% + 4px);left:0;min-width:180px;padding:8px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);box-shadow:0 4px 14px rgba(0,0,0,0.15);display:grid;gap:6px;">
          <a class="btn btn-secondary btn-sm" href="<?= h(app_url('/admin/plugin/games/')) ?>">All Games</a>
          <?php if (auth_can('admin')): ?>
          <a class="btn btn-secondary btn-sm" href="<?= h(app_url('/admin/plugin/games/providers.php')) ?>">Providers</a>
          <a class="btn btn-secondary btn-sm" href="<?= h(app_url('/admin/plugin/games/settings.php')) ?>">Games Settings</a>
          <?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php if (is_dir(__DIR__ . '/../plugin/odds-api') && auth_can('admin')): ?>
      <details class="odds-nav" style="position:relative;">
        <summary class="btn <?= str_starts_with($adminCurrentPath, '/admin/plugin/odds-api/') ? 'btn-primary' : 'btn-secondary' ?> btn-sm">Odds API ▾</summary>
        <div style="position:absolute;z-index:100;top:calc(100% + 4px);left:0;min-width:180px;padding:8px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);box-shadow:0 4px 14px rgba(0,0,0,0.15);display:grid;gap:6px;">
          <a class="btn btn-secondary btn-sm" href="<?= h(app_url('/admin/plugin/odds-api/sports/')) ?>">Sport / Layouts</a>
          <a class="btn btn-secondary btn-sm" href="<?= h(app_url('/admin/plugin/odds-api/registry/')) ?>">Sports Registry</a>
          <a class="btn btn-secondary btn-sm" href="<?= h(app_url('/admin/plugin/odds-api/settings.php')) ?>">Odds Settings</a>
        </div>
      </details>
      <?php endif; ?>
      <?php foreach ($adminNavItems as [$href, $label, $isActive]): ?>
        <a href="<?= h($href) ?>" class="btn <?= $isActive ? 'btn-primary' : 'btn-secondary' ?> btn-sm"><?= h($label) ?></a>
      <?php endforeach; ?>
      <form action="<?= h(app_url('/admin/logout.php')) ?>" method="post" style="margin:0;">
        <?= csrf_input() ?>
        <button type="submit" class="btn btn-secondary btn-sm">Logout</button>
      </form>
    </div>
  </div>
</header>
<script>
document.addEventListener('click', function(e) {
  document.querySelectorAll('details.games-nav, details.odds-nav').forEach(function(d) {
    if (!d.contains(e.target)) d.removeAttribute('open');
  });
});
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    document.querySelectorAll('details.games-nav, details.odds-nav').forEach(function(d) {
      d.removeAttribute('open');
    });
  }
});
</script>
