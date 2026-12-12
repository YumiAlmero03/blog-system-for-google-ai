<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../includes/auth.php';
require_admin();
require_once __DIR__ . '/../includes/sports-api.php';
$error='';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    require_valid_csrf();
    $preview=($_POST['action']??'')==='preview';
    try {
        if (($_POST['action']??'')==='reset-active-layouts') {
            $created=sports_api_reset_saved_layouts();
            csrf_rotate();header('Location: ' . app_url('/admin/plugin/odds-api/sports/?id=1&reset=') . $created,true,303);exit;
        }
        if (($_POST['action']??'')==='import-designs') {
            $file=$_FILES['layout_file']??null;
            if (!is_array($file) || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??'')) throw new InvalidArgumentException('Choose a valid saved sports-layout JSON file.');
            if (($file['size']??0)>5*1024*1024) throw new InvalidArgumentException('Layout file must be 5 MB or smaller.');
            $json=file_get_contents($file['tmp_name']);
            if (!is_string($json)) throw new InvalidArgumentException('The uploaded layout file could not be read.');
            $sourceIndex=filter_var($_POST['source_index']??'',FILTER_VALIDATE_INT);
            $targetGroup=$_POST['target_group']??'';
            if($sourceIndex===false||$sourceIndex<0||!is_string($targetGroup))throw new InvalidArgumentException('Choose a saved layout and destination category.');
            $result=sports_api_import_category_layout($json,$sourceIndex,$targetGroup);
            csrf_rotate();header('Location: ' . app_url('/admin/plugin/odds-api/sports/?id=') . $result['editor_id'] . '&imported=1&feeds=' . $result['feed_count'],true,303);exit;
        }
        if ($preview) {
            $config=sports_api_configure($_POST);
            $sport=$_POST['sport']??''; if(!is_string($sport))throw new InvalidArgumentException('Invalid sport.');
            $source=sports_api_source($config,$sport);
            $root=sports_api_root($source['data'],$config['root_path']);
            header('Content-Type: application/json');header('Cache-Control: no-store');
            echo json_encode(['ok'=>true,'fields'=>sports_api_discover($root),'raw_data'=>array_slice(is_array($root)?$root:[$root],0,10),'preview'=>sports_api_project($root,$config['layout_config'],$config['columns_per_row'])],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);exit;
        }
        if(($_POST['action']??'')!=='save')throw new InvalidArgumentException('Invalid action.');
        $id=sports_api_save($_POST);csrf_rotate();header('Location: ' . app_url('/admin/plugin/odds-api/sports/?id=') . $id . '&saved=1',true,303);exit;
    } catch(InvalidArgumentException $e){http_response_code(422);$error=$e->getMessage();}
    catch(OutOfBoundsException $e){http_response_code(404);$error='Configuration not found.';}
    catch(Throwable $e){http_response_code(503);$error='API or storage temporarily unavailable. Check the URL, root path and provider settings.';}
    if($preview){header('Content-Type: application/json');echo json_encode(['ok'=>false,'error'=>$error]);exit;}
}
try {
    $id=$_GET['id']??'1';if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,9}$/D',$id))throw new InvalidArgumentException();
    sports_api_ensure_active_layouts();
    $config=sports_api_get((int)$id);
    $availableSports = sports_api_available_sports(null, true);
    if(empty($config['sport'])) { $config['sport'] = 'basketball_nba'; }
    if (!empty($config['sport']) && !in_array($config['sport'], array_column($availableSports, 'key'), true)) {
        $t = tournament_get($config['sport']);
        if ($t) {
            $availableSports[] = [
                'key' => $t['odds_sport_key'],
                'title' => $t['title'] . ' (Inactive/Disabled)',
                'group' => $t['category_name'] ?: 'Other',
                'description' => $t['description'] ?? '',
                'active' => (bool)$t['active'],
                'has_outrights' => (bool)$t['has_outrights'],
            ];
        }
    }
    $layoutGroups=sports_api_layout_groups();
    $currentLayoutGroup=null;
    foreach($layoutGroups as $group){
        if(in_array((int)$config['id'],$group['ids'],true)){$currentLayoutGroup=$group;break;}
    }
} catch(Throwable $e){http_response_code(404);exit('Configuration unavailable.');}
$title='Sports Category Layouts';require __DIR__ . '/../../../partials/support-head.php';
?>
<link rel="stylesheet" href="<?= h(app_url('/admin/plugin/odds-api/sports/editor.css')) ?>">
<p><a href="<?= h(app_url('/admin/plugin/odds-api/')) ?>">Odds API</a> / Sports Category Layouts · <a href="<?= h(app_url('/admin/plugin/odds-api/registry/')) ?>">Sports Registry</a> · <a href="<?= h(app_url('/admin/plugin/odds-api/settings.php')) ?>">Provider credentials</a></p>
<?php if($error):?><p role="alert"><?=h($error)?></p><?php endif ?>
<?php if(isset($_GET['saved'])):?><p role="status">Layout saved.</p><?php endif ?>
<?php if(isset($_GET['reset'])):?><p role="status">Old saved layouts were deleted. <?= (int)$_GET['reset'] ?> blank feed layouts were created for active sports. They remain unpublished until you save a visual design.</p><?php endif ?>
<?php if(isset($_GET['imported'])):?><p role="status">Selected design imported into <?=h($currentLayoutGroup ? $currentLayoutGroup['category'].' — '.ucfirst($currentLayoutGroup['type']) : 'the selected category')?> and applied to <?=(int)($_GET['feeds']??0)?> active feed(s).</p><?php endif ?>
<h2>Design active sports</h2>
<p>Choose an active sports category to create its shared visual design. Saving copies the layout, columns per row, item limit and markets to every feed in that group, and new tournaments in the category inherit it automatically; each feed keeps its own sport key, API URL and bookmakers. Outrights are separate designs.</p>
<form method="post" class="support-actions" data-confirm="This permanently deletes every saved iframe/layout row and replaces them with blank feeds for currently enabled active registry tournaments. Existing custom iframe embeds will stop working. This cannot be undone.">
<?=csrf_input()?><input type="hidden" name="action" value="reset-active-layouts">
<button type="submit" class="btn btn-danger btn-sm">Delete old layouts and rebuild active sports</button>
</form>
<h3>Import saved designs</h3>
<p>Choose one saved design from a version 1 sports-layout JSON export and the active category/type to receive it. Only visual blocks are imported; feed URLs, IDs and provider settings remain unchanged.</p>
<form method="post" id="import-design-form" enctype="multipart/form-data" class="support-actions">
<?=csrf_input()?><input type="hidden" name="action" value="import-designs">
<label>Saved layout JSON <input type="file" id="import-layout-file" name="layout_file" accept="application/json,.json" required></label>
<label>Layout in file<select id="import-source-index" name="source_index" required disabled><option value="" selected disabled>Choose a file first</option></select></label>
<label>Destination category/type<select name="target_group" required><option value="" selected disabled>Choose a destination</option><?php foreach($layoutGroups as $group):?><option value="<?=h($group['key'])?>"><?=h($group['category'].' — '.ucfirst($group['type']))?></option><?php endforeach ?></select></label>
<p id="import-layout-status" role="status" aria-live="polite">Upload a saved JSON file to choose a design.</p>
<button type="submit" class="btn btn-primary btn-sm">Import selected design</button>
</form>
<?php if($layoutGroups): ?>
<div class="support-table"><table><thead><tr><th>Sports category</th><th>Layout type</th><th>Feeds sharing the layout</th><th>Action</th></tr></thead><tbody>
<?php foreach($layoutGroups as $group): ?>
<tr><td><?=h($group['category'])?></td><td><?=h(ucfirst($group['type']))?></td><td><?=count($group['ids'])?></td><td><a href="?id=<?=(int)$group['editor_id']?>">Edit category layout</a></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php else: ?>
<p>No enabled active registry tournaments are available to design. Enable the sports categories and tournaments in Sports Registry first.</p>
<?php endif ?>
<?php if($currentLayoutGroup): ?>
<p role="status"><strong>Editing shared layout:</strong> <?=h($currentLayoutGroup['category'])?> — <?=h(ucfirst($currentLayoutGroup['type']))?>. Saving will update the visual layout on <?=count($currentLayoutGroup['ids'])?> matching iframe<?=count($currentLayoutGroup['ids'])===1?'':'s'?>.</p>
<?php endif ?>
<form method="post" id="layout-form">
<?=csrf_input()?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=(int)$config['id']?>">
<input type="hidden" name="layout_config" id="layout-json" value="<?=h(json_encode($config['layout_config'],JSON_THROW_ON_ERROR))?>">
<input type="hidden" name="item_limit" id="item-limit-input" value="<?=(int)($config['item_limit']??2)?>">
<div class="api-settings">
<label class="api-field-span-2">Name<input name="name" required maxlength="200" value="<?=h($config['title'])?>"></label>
<label><span>API source sport <span style="color:#ef4444">*</span></span>
  <select name="sport" id="sport-select" required>
    <option value="" disabled <?=empty($config['sport'])?'selected':''?>>Select a sport…</option>
    <?php
    $grouped = [];
    foreach ($availableSports as $s) {
        $grp = $s['group'] ?: 'Other';
        $grouped[$grp][] = $s;
    }
    foreach ($grouped as $grp => $items): ?>
      <optgroup label="<?=h($grp)?>">
        <?php foreach ($items as $s): ?>
          <option value="<?=h($s['key'])?>" <?=$config['sport']===$s['key']?'selected':''?>><?=h($s['title'])?> (<?=h($s['key'])?>)</option>
        <?php endforeach ?>
      </optgroup>
    <?php endforeach ?>
  </select>
  <div id="sport-image-preview-wrap" style="display:flex;align-items:center;gap:8px;margin-top:6px;">
    <img id="sport-image-preview-img" src="" alt="Sport" style="width:32px;height:32px;border-radius:4px;object-fit:contain;background:#1e293b;border:1px solid #334155;display:none;">
    <span id="sport-image-preview-label" style="font-size:0.75rem;color:#94a3b8;"></span>
  </div>
</label>
<?php
$registeredSportsList = sports_registry_get_all();
foreach ($registeredSportsList as &$sp) {
    $sp['image_url'] = sports_api_image_url((string)($sp['image_path'] ?? ''));
}
unset($sp);
$registeredSportsMap = array_column($registeredSportsList, null, 'slug');
foreach (tournament_get_all(null, true) as $tournament) {
    $key = $tournament['odds_sport_key'];
    $registeredSportsMap[$key] = ['name'=>$tournament['title'],'slug'=>$key,'image_url'=>sports_api_image_url(sports_registry_resolve_sport_image($key, false))];
}

$registeredTeamsMap = [];
try {
    $allTeams = sports_registry_pdo()->query('SELECT id, sports_category_id AS sport_id, name, slug, NULL AS code, image_path, image_key FROM participants WHERE enabled = 1')->fetchAll();
    foreach ($allTeams as $t) {
        if (!empty($t['image_path'])) {
            $u = sports_api_image_url((string)$t['image_path']);
            $registeredTeamsMap[$t['slug']] = $u;
            $registeredTeamsMap[strtolower($t['name'])] = $u;
            if (!empty($t['code'])) {
                $registeredTeamsMap[strtoupper($t['code'])] = $u;
            }
        }
    }
} catch (Throwable) {}
?>
<script id="default-image-data" type="application/json"><?= json_encode(sports_api_image_url(site_default_image()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script id="registered-sports-data" type="application/json"><?= json_encode($registeredSportsMap, JSON_UNESCAPED_SLASHES) ?></script>
<script id="registered-teams-data" type="application/json"><?= json_encode($registeredTeamsMap, JSON_UNESCAPED_SLASHES) ?></script>
<?php if($config['catalog_url']):?>
<label>Markets<input name="markets" value="<?=h($config['markets'])?>"></label>
<label>Bookmakers (fallback)<input name="bookmakers" value="<?=h($config['bookmakers']??'')?>" placeholder="Leave blank – set per tournament in the registry" maxlength="1000" title="Only used when the tournament has no bookmakers set."></label>
<?php endif ?>
<label>Status<select name="enabled"><option value="0">Off</option><option value="1" <?=$config['enabled']?'selected':''?>>On</option></select></label>
<label>Columns per row<select name="columns_per_row" id="columns-select"><?php for($i=1;$i<=3;$i++):?><option value="<?=$i?>" <?=$i==(int)$config['columns_per_row']?'selected':''?>><?=$i?> Column<?=$i>1?'s':''?></option><?php endfor ?></select></label>
<label class="<?=!empty($config['catalog_url']) ? 'api-field-span-2' : ''?>">Root / data path<input name="root_path" value="<?=h($config['root_path'])?>" required></label>
<label class="api-url-field">API URL<input name="api_url" required maxlength="4096" value="<?=h($config['api_url'])?>" autocomplete="off" spellcheck="false"></label>
</div>
<div class="support-actions"><button type="button" id="load-api" class="btn btn-secondary">Test / Load API</button><button type="button" id="undo">Undo</button><button type="button" id="redo">Redo</button><button type="submit" class="btn btn-primary">Save layout</button></div>
<p id="builder-status" role="status" aria-live="polite">Load an API to discover fields and preview your layout.</p>

<!-- Wireframe Odds Layout Builder Window -->
<div class="wireframe-window">
  <div class="wireframe-titlebar">
    <p class="wireframe-window-title">Window Title — Odds Layout Builder</p>
    <div class="wireframe-controls">
      <span class="wireframe-dot wireframe-dot-red" title="Close"></span>
      <span class="wireframe-dot wireframe-dot-yellow" title="Minimize"></span>
      <span class="wireframe-dot wireframe-dot-green" title="Expand"></span>
    </div>
  </div>

  <div class="wireframe-layout">
    <!-- Left Sidebar -->
    <aside class="wireframe-sidebar">
      <!-- Components Toolbox -->
      <div class="wireframe-box">
        <div class="wireframe-box-title" style="display:flex;justify-content:space-between;align-items:center;">
          <span>Components</span>
          <span style="font-size:0.7rem;color:#fbbf24;text-transform:none;font-weight:normal;">Drag or click</span>
        </div>
        <div class="component-grid">
          <button type="button" class="component-btn" id="btn-add-text" draggable="true">📝 Text</button>
          <button type="button" class="component-btn" id="btn-add-button" draggable="true">🔘 Button</button>
          <button type="button" class="component-btn" id="btn-add-container" draggable="true">📦 Container</button>
          <button type="button" class="component-btn" id="btn-add-image" draggable="true">🖼 Custom Image</button>
          <button type="button" class="component-btn" id="btn-add-sport-cat" draggable="true">🏷️ Sport Category</button>
          <button type="button" class="component-btn" id="btn-add-sport-img" draggable="true">🏀 Sport Image</button>
          <button type="button" class="component-btn" id="btn-add-home-img" draggable="true">🏠 Home Team Logo</button>
          <button type="button" class="component-btn" id="btn-add-away-img" draggable="true">✈️ Away Team Logo</button>
          <button type="button" class="component-btn" id="btn-add-team-img" draggable="true">🛡️ Contender Logo</button>
        </div>
      </div>

      <!-- Generated Paths -->
      <div class="wireframe-box">
        <div class="wireframe-box-title" style="display:flex;justify-content:space-between;align-items:center;">
          <span>Generated Paths</span>
          <span style="font-size:0.7rem;color:#fbbf24;text-transform:none;font-weight:normal;">Drag or click</span>
        </div>
        <input type="search" class="paths-search" id="field-search" aria-label="Search paths" placeholder="Search paths...">
        <div class="paths-list" id="available-fields"></div>
      </div>

      <!-- Loop Settings -->
      <div class="wireframe-box">
        <div class="wireframe-box-title">Loop Settings</div>
        <div class="settings-control-row">
          <div class="settings-control-item">
            <label for="wireframe-loop-columns">Columns:</label>
            <select id="wireframe-loop-columns">
              <?php for($i=1;$i<=3;$i++):?><option value="<?=$i?>" <?=$i==(int)$config['columns_per_row']?'selected':''?>><?=$i?> Column<?=$i>1?'s':''?></option><?php endfor ?>
            </select>
          </div>
          <div class="settings-control-item">
            <label for="wireframe-loop-limit">Limit:</label>
            <input type="number" id="wireframe-loop-limit" min="0" max="100" value="<?=(int)($config['item_limit']??2)?>">
          </div>
        </div>
      </div>
    </aside>

    <!-- Right Canvas -->
    <div class="wireframe-canvas">
      <!-- Title Section -->
      <section class="canvas-section">
        <div class="canvas-section-header">
          <p class="canvas-section-title">Title Section</p>
          <span class="canvas-section-badge">Header / Static</span>
        </div>
        <div class="title-dropzone" id="title-section-canvas"></div>
      </section>

      <!-- Loop section -->
      <section class="canvas-section">
        <div class="canvas-section-header">
          <p class="canvas-section-title">Loop section</p>
          <span class="canvas-section-badge">Event Card Template</span>
        </div>

        <div class="container-sample-box">
          <div class="container-sample-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;">
            <span>Container sample</span>
            <div style="display:flex;gap:6px;align-items:center;">
              <button type="button" id="btn-preset-outrights" class="btn btn-secondary btn-sm" style="font-size:0.75rem;padding:3px 8px;border-color:#f59e0b;color:#fbbf24;">🏆 Outrights Preset</button>
              <button type="button" id="btn-preset-match" class="btn btn-secondary btn-sm" style="font-size:0.75rem;padding:3px 8px;">📋 Match Card Preset</button>
              <button type="button" id="btn-add-sample-row" class="btn btn-secondary btn-sm" style="font-size:0.75rem;padding:3px 8px;">+ Add Container Row</button>
            </div>
          </div>
          <div class="sample-rows-container" id="loop-section-canvas"></div>
        </div>
      </section>

      <!-- Inspector Panel for Selected Block -->
      <div class="wireframe-inspector" id="inspector-panel" hidden>
        <p class="inspector-title">Block Settings</p>
        <div id="inspector-content"></div>
      </div>

      <!-- View section (Live Preview) -->
      <section class="canvas-section">
        <div class="canvas-section-header">
          <p class="canvas-section-title">View section</p>
          <span class="canvas-section-badge">Live Preview Output</span>
        </div>
        <div class="view-section-canvas" id="layout-preview"
             data-app-base-path="<?= h(app_base_path()) ?>"
             data-upload-base-url="<?= h(site_origin() . app_url('/uploads/')) ?>"></div>
      </section>
    </div>
  </div>
</div>

<!-- Fallback hidden tree container to maintain compatibility -->
<div id="layout-tree" style="display:none;"></div>
<div id="inspector" style="display:none;"></div>
</form>
<?php if ($config['id']): $embedPath = app_url('/odds-api/?iframe=' . (int) $config['id']); ?>
<h2>Embed</h2>
<p><a href="<?= h($embedPath) ?>" target="_blank" rel="noopener">Open saved iframe</a></p>
<textarea readonly aria-label="Embed code"><?= h(sports_api_embed_code(site_origin() . $embedPath, $config['title'])) ?></textarea>
<?php endif ?>
<?php $assetVersion = max(filemtime(__DIR__ . '/editor.js'), filemtime(__DIR__ . '/../public/render.js')); ?>
<script src="<?= h(app_url('/admin/plugin/odds-api/sports/import-designs.js')) ?>" defer></script>
<script type="module" src="<?= h(app_url('/admin/plugin/odds-api/sports/editor.js?v=' . $assetVersion)) ?>"></script></main></body></html>
