<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/blog-storage.php';

require_auth();
$blogCategoryOptions = blog_categories_all();
?>
<!DOCTYPE html>
<html lang="en-PH">
<head>
  <meta name="robots" content="noindex, nofollow">
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Blogs | Admin</title>
  <link rel="preload" href="<?= h(app_url('/admin/style.css')) ?>" as="style"><link rel="stylesheet" href="<?= h(app_url('/admin/style.css')) ?>">
  <link rel="stylesheet" href="<?= h(app_url('/admin/tag-multiselect.css')) ?>">
  <script src="<?= h(app_url('/admin/tag-multiselect.js')) ?>"></script>
  <link rel="icon" type="image/webp" href="<?= h(app_url('/admin/assets-admin/favicon.webp')) ?>">
  <style>
    .admin-container {
      width: 100%;
      margin: 0;
      padding: 18px 20px;
      background: var(--surface);
    }
    .admin-header {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 16px;
      margin-bottom: 16px;
      padding-bottom: 12px;
      border-bottom: 1px solid var(--border);
    }
    .blog-table-wrap {
      width: 100%;
      overflow-x: auto;
      border: 1px solid var(--border);
      border-radius: 8px;
      background: var(--surface);
    }
    .blog-table {
      width: 100%;
      min-width: 1080px;
      border-collapse: collapse;
      font-size: 0.86rem;
    }
    .blog-table th,
    .blog-table td {
      padding: 10px 12px;
      border-bottom: 1px solid var(--border);
      text-align: left;
      vertical-align: middle;
    }
    .blog-table th {
      background: var(--surface-soft);
      color: var(--brand-dark);
      font-size: 0.74rem;
      font-weight: 900;
      text-transform: uppercase;
      white-space: nowrap;
    }
    .blog-table tbody tr:last-child td {
      border-bottom: 0;
    }
    .blog-title-cell strong {
      display: block;
      color: var(--brand-dark);
      font-size: 0.92rem;
      line-height: 1.3;
    }
    .blog-title-cell small,
    .blog-date-cell small {
      display: block;
      margin-top: 3px;
      color: var(--text-muted);
      line-height: 1.35;
    }
    .blog-number-cell {
      text-align: right;
      white-space: nowrap;
    }
    .seo-rating-label {
      display: block;
      font-weight: 900;
      white-space: nowrap;
    }
    .seo-rating-score,
    .seo-rating-details {
      display: block;
      margin-top: 3px;
      color: var(--text-muted);
      font-size: 0.72rem;
    }
    .quick-edit-row td {
      background: var(--surface-soft);
      padding: 14px;
    }
    .quick-edit-form {
      display: grid;
      grid-template-columns: minmax(170px, 1.3fr) minmax(140px, 1fr) minmax(180px, 1.2fr) minmax(140px, 0.9fr) minmax(130px, 0.8fr) minmax(110px, 0.7fr) minmax(140px, 0.8fr) minmax(140px, 0.8fr) auto;
      gap: 10px;
      align-items: start;
    }
    .quick-edit-form label {
      display: grid;
      gap: 4px;
      color: var(--brand-dark);
      font-size: 0.72rem;
      font-weight: 900;
      text-transform: uppercase;
    }
    .quick-edit-form input,
    .quick-edit-form select {
      min-width: 0;
      padding: 8px 9px;
      border: 1px solid var(--border-strong);
      border-radius: var(--radius-sm);
      font: inherit;
      font-size: 0.84rem;
      text-transform: none;
      color: var(--text);
      background: #fff;
    }
    .quick-edit-actions {
      display: flex;
      gap: 8px;
      white-space: nowrap;
      margin-top: 18px;
    }
    .admin-actions {
      display: flex;
      gap: 8px;
      flex-wrap: nowrap;
      justify-content: flex-end;
      white-space: nowrap;
    }
    .blog-status-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 3px 8px;
      border-radius: 999px;
      background: #e9f8ef;
      color: #008a20;
      border: 1px solid #9bd5af;
      font-size: 0.72rem;
      font-weight: 900;
      text-transform: uppercase;
    }
    .blog-status-badge.draft,
    .blog-status-badge.scheduled {
      background: #fff8e5;
      color: #996800;
      border-color: #f0b849;
    }
    .blog-stats {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
    }
    .blog-stat {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 4px 8px;
      border: 1px solid var(--border);
      border-radius: 999px;
      background: #fff;
      color: var(--text-muted);
      font-size: 0.74rem;
      font-weight: 900;
    }
    .blog-list-tools {
      display: flex;
      gap: 8px;
      align-items: center;
      margin-bottom: 12px;
    }
    .blog-search-input {
      flex: 1;
      min-width: 180px;
      padding: 9px 12px;
      border: 1px solid var(--border-strong);
      border-radius: var(--radius-sm);
      font: inherit;
    }
    .blog-search-status {
      color: var(--text-muted);
      font-size: 0.82rem;
      min-width: 120px;
      text-align: right;
    }
    .notice {
      display: none;
      padding: 10px 12px;
      border-radius: var(--radius-sm);
      margin-bottom: 14px;
      font-size: 0.9rem;
    }
    .notice.ok { display: block; background: #e9f8ef; color: #0d6630; border: 1px solid #9bd5af; }
    .notice.error { display: block; background: #fff1f1; color: var(--danger); border: 1px solid #e5aaaa; }
    .import-queue { border: 1px solid var(--border); border-radius: var(--radius-md); margin-bottom: 18px; padding: 14px; }
    .import-queue summary { display: flex; align-items: center; gap: 8px; cursor: pointer; color: var(--brand-dark); font-weight: 700; }
    .import-queue summary span, .import-queue small { color: var(--text-muted); font-size: .82rem; font-weight: 400; }
    .import-queue .queue-close-btn { margin-left: auto; padding: 2px 8px; line-height: 1.2; }
    .import-queue .queue-line { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-top: 12px; }
    .import-queue .queue-line select { max-width: 100%; padding: 7px; border: 1px solid var(--border); border-radius: 6px; }
    .queue-metrics { display: grid; grid-template-columns: repeat(auto-fit,minmax(112px,1fr)); margin: 14px 0; gap: 8px; }
    .queue-metrics div { background: var(--surface-soft); padding: 10px; border-radius: 6px; }
    .queue-metrics dt { font-size: .79rem; color: var(--text-muted); }
    .queue-metrics dd { margin: 4px 0 0; font-size: 1.2rem; font-weight: 700; }
    .import-queue .blog-table-wrap { max-height: 400px; }
    .import-queue th { position: sticky; top: 0; }
    .import-queue td { max-width: 240px; overflow-wrap: anywhere; }
    .import-queue progress { width: 80px; accent-color: var(--brand); }
    .import-queue .queue-error, #queue-error { color: var(--danger); }
    .import-queue .queue-state { font-weight: 700; color: var(--text-muted); }
    .queue-state.completed { color: #097044; }
    .queue-state.processing, .queue-state.uploading_images { color: #1461a3; }
    .queue-state.warnings { color: #925400; }
    .queue-state.failed { color: var(--danger); }
    #queue-filter:not([hidden]) { display: block; margin-top: 14px; font-size: .88rem; cursor: pointer; }
    #queue-update-info { padding: 12px; border-left: 3px solid var(--brand); background: var(--surface-soft); font-size: .9rem; line-height: 1.5; }
    #queue-current { margin-top: 12px; padding: 10px; background: var(--surface-soft); }
    #queue-review, #blog-import-options { width: min(700px, 92vw); max-height: 85vh; border: 1px solid var(--border); border-radius: var(--radius-md); padding: 20px; color: inherit; overflow-wrap: anywhere; }
    #queue-review::backdrop, #blog-import-options::backdrop { background: rgb(15 23 42 / 45%); }
    #queue-review h2, #blog-import-options h2 { font-size: 1.1rem; margin: 0 0 8px; }
    #blog-import-options { width: min(460px, 92vw); }
    #blog-import-options p, #blog-import-options small { display: block; color: var(--text-muted); font-size: .85rem; }
    #blog-import-options label { display: flex; align-items: baseline; gap: 8px; border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 12px; margin-bottom: 10px; cursor: pointer; }
    #blog-import-options label:has(:checked) { border-color: var(--brand); background: var(--surface-soft); }
    #blog-import-options input { accent-color: var(--brand); }
    #blog-import-options .admin-actions { margin-top: 18px; justify-content: flex-end; }
    #queue-review dt { font-weight: 700; margin-top: 14px; }
    #queue-review dd { margin: 4px 0; }
    #queue-review li { margin-bottom: 8px; }
    #queue-review pre { white-space: pre-wrap; font: inherit; }
    #queue-review form { text-align: right; margin-top: 16px; }
    @media (max-width: 760px) {
      .admin-header {
        align-items: flex-start;
        flex-direction: column;
      }
      .admin-container {
        padding: 14px 10px;
      }
      .admin-actions {
        justify-content: flex-start;
      }
      .quick-edit-form {
        grid-template-columns: minmax(180px, 1fr) minmax(180px, 1fr);
      }
      .quick-edit-actions {
        grid-column: 1 / -1;
      }
      .blog-list-tools {
        align-items: stretch;
        flex-direction: column;
      }
      .blog-search-status {
        min-width: 0;
        text-align: left;
      }
    }
  </style>
  <script src="<?= h(app_url('/admin/blog-import.js?v=5')) ?>"></script>
</head>
<body>
  <div class="page-shell">
    <?php require __DIR__ . '/partials/admin-header.php'; ?>

    <main id="main-content" style="padding: 20px 16px;">
      <div class="admin-container">
        <div class="admin-header">
          <div>
            <h1 style="font-size:1.6rem; color:var(--brand-dark);">Blogs</h1>
            <p style="font-size:0.88rem; color:var(--text-muted);">Review published posts, open posts for editing, or delete old entries.</p>
          </div>
          <a href="<?= h(app_url('/admin/blog-publish.php')) ?>" class="btn btn-primary btn-sm">New Blog Post</a>
        </div>

        <input type="hidden" id="csrf-token" value="<?= h(csrf_token()) ?>">
        <div id="notice" class="notice" role="status"></div>
        <?php if (auth_can('admin')): ?>
        <input type="file" id="blog-import-file" accept=".zip,.xml,.json,application/zip,application/xml,text/xml,application/json" hidden>
        <div class="admin-actions" style="justify-content:flex-start; margin-bottom:12px;">
          <a href="<?= h(app_url('/admin/blog-export.php')) ?>" class="btn btn-secondary btn-sm">Download Blogs</a>
          <button type="button" id="blog-import-btn" class="btn btn-secondary btn-sm">Import Blogs</button>
        </div>
        <dialog id="blog-import-options" aria-labelledby="blog-import-title" aria-describedby="blog-import-name">
          <h2 id="blog-import-title">Import WordPress blogs</h2>
          <p id="blog-import-name"></p>
          <form method="dialog">
            <label>
              <input type="radio" name="mode" value="import" checked autofocus>
              <span><strong>Import all blogs</strong>
                <small>Create new posts, update matches and import images. Selecting the same file reopens its original import.</small>
              </span>
            </label>
            <label>
              <input type="radio" name="mode" value="update_existing">
              <span><strong>Update existing blogs only</strong>
                <small>Review changes to matching posts before applying them. Skip new posts and keep uploaded images.</small>
              </span>
            </label>
            <div class="admin-actions">
              <button type="submit" value="cancel" class="btn btn-secondary btn-sm">Cancel</button>
              <button type="submit" value="continue" class="btn btn-primary btn-sm">Continue</button>
            </div>
          </form>
        </dialog>
        <details class="import-queue" id="import-queue-panel" open hidden>
          <summary>WordPress imports <span id="queue-summary" role="status"></span><button type="button" class="btn btn-secondary btn-sm queue-close-btn" id="queue-close-btn" aria-label="Close WordPress imports" title="Close">&times;</button></summary>
          <div class="queue-line">
            <select id="queue-history" aria-label="Import history"></select>
            <small id="queue-note"></small>
          </div>
          <dl class="queue-metrics" id="queue-metrics"></dl>
          <div id="queue-update-info" hidden>
            <strong id="queue-update-count"></strong>
            Starting the update replaces titles, available SEO fields and article text, including links.
            Existing slugs, featured images, publication dates and status stay unchanged.
            <span id="queue-update-pending"></span>
          </div>
          <div id="queue-actions" class="queue-line">
            <?php foreach (['start'=>'Start Queue','pause'=>'Pause Queue','resume'=>'Resume Queue','retry_failed'=>'Retry Failed','cancel'=>'Cancel Pending','list'=>'Refresh Status'] as $action=>$label): ?>
              <button type="button" class="btn btn-secondary btn-sm" data-queue-action="<?= h($action) ?>"><?= h($label) ?></button>
            <?php endforeach; ?>
          </div>
          <label id="queue-filter" hidden>
            <input type="checkbox" id="queue-fallbacks">
            Show only posts with missing BYBET SEO fields (<span id="queue-fallback-count"></span>)
          </label>
          <dialog id="queue-review" aria-labelledby="queue-review-title">
            <h2 id="queue-review-title"></h2>
            <div id="queue-permalink"></div>
            <details id="queue-current" hidden>
              <summary>Compare with saved post</summary>
              <dl>
                <dt>Current slug</dt><dd id="queue-current-slug"></dd>
                <dt>Current title</dt><dd id="queue-current-title"></dd>
                <dt>Current SEO title</dt><dd id="queue-current-seoTitle"></dd>
                <dt>Current meta description</dt><dd id="queue-current-description"></dd>
              </dl>
              <details><summary>Current article Markdown</summary><pre id="queue-current-content"></pre></details>
            </details>
            <dl>
              <dt>SEO title <small id="queue-title-source"></small></dt>
              <dd id="queue-seo-title"></dd>
              <dt>Meta description <small id="queue-description-source"></small></dt>
              <dd id="queue-description"></dd>
              <dt id="queue-link-count"></dt>
              <dd><ol id="queue-links"></ol></dd>
            </dl>
            <details id="queue-article">
              <summary>Article Markdown</summary>
              <pre id="queue-article-content"></pre>
            </details>
            <form method="dialog"><button class="btn btn-secondary btn-sm" autofocus>Close</button></form>
          </dialog>
          <p id="queue-error" role="alert"></p>
          <div class="blog-table-wrap">
            <table class="blog-table" aria-label="Imported WordPress posts">
              <thead><tr><th>Number</th><th>Blog Title</th><th>Slug</th><th>Status</th><th>Images</th><th>Progress</th><th>Error</th><th>Actions</th></tr></thead>
              <tbody id="queue-rows"></tbody>
            </table>
          </div>
          <div class="queue-line">
            <button type="button" class="btn btn-secondary btn-sm" id="queue-prev">Previous</button>
            <small id="queue-page"></small>
            <button type="button" class="btn btn-secondary btn-sm" id="queue-next">Next</button>
          </div>
        </details>
        <?php endif; ?>
        <div class="blog-list-tools">
          <select id="blog-category-filter" class="blog-search-input" aria-label="Filter by category">
            <option value="">All categories</option>
            <?php foreach ($blogCategoryOptions as $category): ?><option value="<?= h($category['id']) ?>"><?= h($category['label']) ?></option><?php endforeach; ?>
          </select>

          <select id="blog-status-filter" class="blog-search-input" aria-label="Filter by status">
            <option value="">All statuses</option>
            <option value="published">Published</option>
            <option value="scheduled">Scheduled</option>
            <option value="draft">Draft</option>
          </select>

          <select id="blog-sort-filter" class="blog-search-input" aria-label="Sort blogs by">
            <option value="publish_date" selected>Sort by: Publish Date (Newest)</option>
            <option value="publish_date_asc">Sort by: Publish Date (Oldest)</option>
            <option value="updated_at">Sort by: Last Updated (Newest)</option>
            <option value="updated_at_asc">Sort by: Last Updated (Oldest)</option>
            <option value="created_at">Sort by: Date Created (Newest)</option>
            <option value="created_at_asc">Sort by: Date Created (Oldest)</option>
            <option value="views">Sort by: Most Views</option>
            <option value="likes">Sort by: Most Likes</option>
            <option value="title">Sort by: Title (A-Z)</option>
            <option value="title_desc">Sort by: Title (Z-A)</option>
          </select>

          <input type="search" id="blog-search" class="blog-search-input" placeholder="Search blogs..." autocomplete="off">
          <button type="button" id="blog-search-clear" class="btn btn-secondary btn-sm">Clear</button>
          <span id="blog-search-status" class="blog-search-status" aria-live="polite"></span>
        </div>
        <div id="custom-blog-list">
          <p style="color:var(--text-muted); font-size:0.9rem;">Loading blog posts...</p>
        </div>
        <div id="blog-pagination" style="display:none; align-items:center; justify-content:flex-end; gap:8px; margin-top:14px;">
          <button type="button" id="blog-prev-page" class="btn btn-secondary btn-sm">Previous</button>
          <span id="blog-page-status" style="font-size:0.85rem; color:var(--text-muted);"></span>
          <button type="button" id="blog-next-page" class="btn btn-secondary btn-sm">Next</button>
        </div>
      </div>
    </main>
  </div>

  <script src="<?= h(app_url('/admin/yoast-analysis.js')) ?>"></script>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      let csrfToken = document.getElementById('csrf-token').value;
      const list = document.getElementById('custom-blog-list');
      const notice = document.getElementById('notice');
      const pagination = document.getElementById('blog-pagination');
      const prevPageBtn = document.getElementById('blog-prev-page');
      const nextPageBtn = document.getElementById('blog-next-page');
      const pageStatus = document.getElementById('blog-page-status');
      const statusFilter = document.getElementById('blog-status-filter');
      const sortFilter = document.getElementById('blog-sort-filter');
      const searchInput = document.getElementById('blog-search');
      const clearSearchBtn = document.getElementById('blog-search-clear');
      const searchStatus = document.getElementById('blog-search-status');
      const params = new URLSearchParams(window.location.search);
      let blogs = [];
      let currentPage = Math.max(1, Number.parseInt(params.get('page') || '1', 10) || 1);
      const pageSize = 10;
      let totalPages = 1;
      let totalBlogs = 0;
      let searchTimer = 0;
      let yoastLoaderPromise = null;
      let yoastAnalysisRun = 0;
      const yoastRatingCache = new Map();
      let quickEditId = '';
      const writerOptions = <?= json_encode(writer_options(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const defaultAuthorName = <?= json_encode(blog_default_author(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
      const legacyWriterLabel = <?= json_encode(writer_fallback_label(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
      const defaultCategory = <?= json_encode(blog_default_category(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const categoryOptions = <?= json_encode($blogCategoryOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const tagOptions = <?= json_encode(blog_tags_all(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      const adminBaseUrl = <?= json_encode(app_url('/admin/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>;
      const yoastModuleUrl = adminBaseUrl + 'assets-admin/vendor/yoastseo/yoastseo.bundle.js?v=3.6.0';
      const yoastResearcherUrl = adminBaseUrl + 'assets-admin/vendor/yoastseo/researcher.bundle.js?v=3.6.0';

      function showNotice(message, type) {
        notice.textContent = message;
        notice.className = 'notice ' + type;
      }

      if (params.get('saved') === '1') {
        showNotice('Blog post saved successfully.', 'ok');
      }
      if (params.get('search') && searchInput) {
        searchInput.value = params.get('search');
      }
      if (params.get('status') && statusFilter) {
        statusFilter.value = params.get('status');
      }
      if (params.get('sort') && sortFilter) {
        sortFilter.value = params.get('sort');
      }

      function updateCsrf(value) {
        if (!value) return;
        csrfToken = value;
        document.getElementById('csrf-token').value = value;
      }

      function currentSearchTerm() {
        return searchInput ? searchInput.value.trim() : '';
      }

      function updateBrowserUrl() {
        const nextParams = new URLSearchParams(window.location.search);
        const searchTerm = currentSearchTerm();
        if (currentPage > 1) {
          nextParams.set('page', String(currentPage));
        } else {
          nextParams.delete('page');
        }
        if (searchTerm) {
          nextParams.set('search', searchTerm);
        } else {
          nextParams.delete('search');
        }
        if (statusFilter && statusFilter.value) {
          nextParams.set('status', statusFilter.value);
        } else {
          nextParams.delete('status');
        }
        if (sortFilter && sortFilter.value && sortFilter.value !== 'publish_date') {
          nextParams.set('sort', sortFilter.value);
        } else {
          nextParams.delete('sort');
        }
        nextParams.delete('saved');
        const nextQuery = nextParams.toString();
        const nextUrl = window.location.pathname + (nextQuery ? '?' + nextQuery : '');
        window.history.replaceState(null, '', nextUrl);
      }

      function updateSearchStatus() {
        const searchTerm = currentSearchTerm();
        if (!searchStatus) return;
        if (searchTerm) {
          searchStatus.textContent = `${totalBlogs.toLocaleString()} ${totalBlogs === 1 ? 'match' : 'matches'}`;
        } else {
          searchStatus.textContent = `${totalBlogs.toLocaleString()} ${totalBlogs === 1 ? 'blog' : 'blogs'}`;
        }
      }

      function escapeHtml(value) {
        return String(value || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
      }

      function cssEscape(value) {
        if (window.CSS && typeof window.CSS.escape === 'function') return window.CSS.escape(String(value || ''));
        return String(value || '').replace(/["\\]/g, '\\$&');
      }

      function slugify(value) {
        return String(value || '')
          .toLowerCase()
          .trim()
          .replace(/[^a-z0-9-]+/g, '-')
          .replace(/-+/g, '-')
          .replace(/^-|-$/g, '')
          .slice(0, 96);
      }

      function optionList(options, current) {
        const values = options.includes(current) ? options : [current, ...options].filter(Boolean);
        return values.map((option) => `<option value="${escapeHtml(option)}" ${option === current ? 'selected' : ''}>${escapeHtml(option)}</option>`).join('');
      }

      function writerOptionList(blog) {
        const current = blog.writerId == null ? '' : String(blog.writerId);
        const options = [{id:'',name:legacyWriterLabel}, ...writerOptions];
        if (current && !options.some(option => String(option.id) === current)) options.push({id:current,name:blog.writer?.name || 'Assigned writer'});
        return options.map(option => `<option value="${escapeHtml(String(option.id))}" ${String(option.id) === current ? 'selected' : ''}>${escapeHtml(option.name)}</option>`).join('');
      }

      function quickEditRow(blog, id, status, category) {
        const publishedAt = blog.publishedAtInput || '';
        const scheduledAt = blog.scheduledAtInput || '';
        return `
          <tr class="quick-edit-row" data-quick-edit-row="${escapeHtml(id)}">
            <td colspan="11">
              <form class="quick-edit-form" data-quick-edit-form="${escapeHtml(id)}">
                <label>Title
                  <input type="text" name="title" value="${escapeHtml(blog.title || '')}" maxlength="160" required>
                </label>
                <label>Slug
                  <input type="text" name="slug" value="${escapeHtml(blog.slug || id)}" maxlength="96" pattern="[a-z0-9-]+" required>
                </label>
                <div class="quick-edit-tags-cell">
                  <label>Tags</label>
                  <div class="quick-edit-tags-mount"></div>
                </div>
                <label>Writer<select name="writer_id">${writerOptionList(blog)}</select></label>
                <label>Category
                  <select name="category_id" required>${categoryOptions.map(c => `<option value="${escapeHtml(c.id)}" ${c.id === blog.categoryId ? 'selected' : ''}>${escapeHtml(c.label)}</option>`).join('')}</select>
                </label>
                <label>Status
                  <select name="status" required>
                    <option value="draft" ${status === 'draft' ? 'selected' : ''}>Draft</option>
                    <option value="published" ${status === 'published' ? 'selected' : ''}>Publish now</option>
                    <option value="scheduled" ${status === 'scheduled' ? 'selected' : ''}>Schedule</option>
                  </select>
                </label>
                <label>Publish date/time
                  <input type="datetime-local" name="published_at" value="${escapeHtml(publishedAt)}">
                </label>
                <label>Scheduled date/time
                  <input type="datetime-local" name="scheduled_at" value="${escapeHtml(scheduledAt)}">
                </label>
                <div class="quick-edit-actions">
                  <button type="submit" class="btn btn-primary btn-sm">Save</button>
                  <button type="button" class="btn btn-secondary btn-sm" data-quick-cancel="true">Cancel</button>
                </div>
              </form>
            </td>
          </tr>
        `;
      }

      function plainTextFromMarkdown(value) {
        return String(value || '')
          .replace(/```[\s\S]*?```/g, ' ')
          .replace(/!\[[^\]]*\]\([^)]+\)/g, ' ')
          .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
          .replace(/[#>*_`~|[\](){}-]/g, ' ')
          .replace(/\s+/g, ' ')
          .trim();
      }

      function countWords(value) {
        const words = plainTextFromMarkdown(value).match(/[\p{L}\p{N}]+(?:['’.-][\p{L}\p{N}]+)*/gu);
        return words ? words.length : 0;
      }

      function normalizeText(value) {
        return String(value || '').toLowerCase().replace(/[^a-z0-9\s-]+/g, ' ').replace(/\s+/g, ' ').trim();
      }

      function countPhrase(text, phrase) {
        const cleanPhrase = normalizeText(phrase);
        if (!cleanPhrase) return 0;
        const words = cleanPhrase.split(/\s+/).map((word) => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
        const pattern = new RegExp('\\b' + words.join('\\s+') + '\\b', 'gi');
        return (normalizeText(text).match(pattern) || []).length;
      }

      function parseMarkdown(markdown) {
        let html = escapeHtml(markdown || '');
        html = html.replace(/```([\s\S]*?)```/g, '<pre><code>$1</code></pre>');
        html = html.replace(/^### (.*)$/gim, '<h3>$1</h3>');
        html = html.replace(/^## (.*)$/gim, '<h2>$1</h2>');
        html = html.replace(/^# (.*)$/gim, '<h1>$1</h1>');
        html = html.replace(/^&gt; (.*)$/gim, '<blockquote>$1</blockquote>');
        html = html.replace(/:::button\s*\n?([\s\S]*?)\n?:::/g, (_, content) => {
          const urlMatch = content.match(/^\s*url\s*:\s*(https?:\/\/[^\s<>]+|\/(?!\/)[^\s<>]*)\s*$/im);
          const labelMatch = content.match(/^\s*(?:label|text)\s*:\s*(.*?)\s*$/im);
          const nofollowMatch = content.match(/^\s*nofollow\s*:\s*(1|true|yes|on)\s*$/im);
          if (!urlMatch) return '';
          const label = (labelMatch && labelMatch[1]) ? labelMatch[1] : 'Open Link';
          return `<p><a href="${urlMatch[1]}"${nofollowMatch ? ' rel="nofollow"' : ''}>${label}</a></p>`;
        });
        html = html.replace(/\[!\[([^\]]*)\]\((\/uploads\/blogs\/[a-zA-Z0-9._/-]+|https?:\/\/[^)\s<>]+)\)\]\((https?:\/\/[^)\s]+|\/[^)\s]*)\)(\{nofollow\})?/g, (_, alt, src, href, nofollow) => `<a href="${href}"${nofollow ? ' rel="nofollow"' : ''}><img src="${src}" alt="${alt}"></a>`);
        html = html.replace(/!\[([^\]]*)\]\((\/uploads\/blogs\/[a-zA-Z0-9._/-]+|https?:\/\/[^)\s<>]+)\)/g, '<img src="$2" alt="$1">');
        html = html.replace(/\[([^\]]+)\]\((https?:\/\/[^)\s<>]+|\/(?!\/)[^)\s<>]*)(?:\s+(?:&quot;[^)]*&quot;|&#039;[^)]*&#039;))?\)(\{nofollow\})?/gi, (_, text, href, nofollow) => `<a href="${href}"${nofollow ? ' rel="nofollow"' : ''}>${text}</a>`);
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/\*([^*]+)\*/g, '<em>$1</em>');
        html = html.replace(/`([^`]+)`/g, '<code>$1</code>');
        return html
          .split(/\n\s*\n/)
          .map((block) => {
            const trimmed = block.trim();
            if (!trimmed) return '';
            if (/^<(h1|h2|h3|blockquote|pre|ul|ol|p|a|img)/i.test(trimmed)) return trimmed;
            if (/^[-*] /.test(trimmed)) return '<ul>' + trimmed.replace(/^[-*] (.*)$/gim, '<li>$1</li>') + '</ul>';
            if (/^\d+\. /.test(trimmed)) return '<ol>' + trimmed.replace(/^\d+\. (.*)$/gim, '<li>$1</li>') + '</ol>';
            return '<p>' + trimmed.replace(/\n/g, '<br>') + '</p>';
          })
          .join('');
      }

      function deriveFocusKeyphrase(blog) {
        return normalizeText(blog.focusKeyphrase || '');
      }

      function normalizeYoastScore(score) {
        if (typeof score !== 'number' || !Number.isFinite(score)) return 0;
        return Math.max(0, Math.min(100, Math.round(score <= 10 ? score * 10 : score)));
      }

      function getYoastAssessorResults(assessor) {
        if (!assessor) return [];
        if (Array.isArray(assessor.results)) return assessor.results;
        if (typeof assessor.getValidResults === 'function') return assessor.getValidResults();
        if (typeof assessor.getAllResults === 'function') return assessor.getAllResults();
        if (typeof assessor.getResults === 'function') return assessor.getResults();
        return [];
      }

      function getYoastOverallScore(assessor) {
        if (!assessor) return 0;
        if (typeof assessor.calculateOverallScore === 'function') return normalizeYoastScore(assessor.calculateOverallScore());
        if (typeof assessor.getOverallScore === 'function') return normalizeYoastScore(assessor.getOverallScore());
        return normalizeYoastScore(assessor.overallScore || assessor.score || 0);
      }

      function measureSeoTitleWidth(value) {
        const text = String(value || '').trim();
        if (!text) return 0;
        const canvas = measureSeoTitleWidth.canvas || document.createElement('canvas');
        measureSeoTitleWidth.canvas = canvas;
        const context = canvas.getContext ? canvas.getContext('2d') : null;
        if (!context) return text.length * 10;
        context.font = '20px Arial, sans-serif';
        return Math.round(context.measureText(text).width);
      }

      function getYoastModules() {
        if (!yoastLoaderPromise) {
          yoastLoaderPromise = Promise.all([
            import(yoastModuleUrl),
            import(yoastResearcherUrl),
          ]).then(([yoastModule, researcherModule]) => ({
            yoast: Object.assign({}, yoastModule.default || {}, yoastModule),
            EnglishResearcher: researcherModule.default || researcherModule.EnglishResearcher || researcherModule.Researcher || researcherModule,
          }));
        }
        return yoastLoaderPromise;
      }

      async function analyzeBlogWithYoast(blog) {
        const modules = await getYoastModules();
        const Paper = modules.yoast.Paper;
        const SeoAssessor = modules.yoast.SeoAssessor;
        const ContentAssessor = modules.yoast.ContentAssessor;
        const EnglishResearcher = modules.EnglishResearcher;
        if (!Paper || !SeoAssessor || !ContentAssessor || !EnglishResearcher) {
          throw new Error('YoastSEO.js modules are incomplete.');
        }

        const keyphrase = deriveFocusKeyphrase(blog);
        const titleText = String(blog.seoTitle || blog.title || '').trim();
        const slugText = String(blog.slug || blog.id || '').trim();
        const excerptText = String(blog.excerpt || '').trim();
        const html = parseMarkdown(blog.content || '');
        const frontendBaseUrl = <?= json_encode(trim((string) (env_value('FRONTEND_URL') ?: '')), JSON_UNESCAPED_SLASHES) ?>;
        const siteBaseUrl = <?= json_encode((string) (site_base_url() ?: ''), JSON_UNESCAPED_SLASHES) ?>;
        const normalizeOrigin = window.BlogYoastAnalysis && typeof window.BlogYoastAnalysis.normalizeOrigin === 'function'
          ? window.BlogYoastAnalysis.normalizeOrigin
          : (v => String(v || '').trim().replace(/\/+$/, ''));
        const primaryOrigin = normalizeOrigin(frontendBaseUrl) || normalizeOrigin(siteBaseUrl) || window.location.origin;
        const yoastHtml = window.BlogYoastAnalysis && typeof window.BlogYoastAnalysis.prepareYoastHtml === 'function'
          ? window.BlogYoastAnalysis.prepareYoastHtml(html, {
              primaryOrigin,
              internalHosts: [window.location.origin, siteBaseUrl, frontendBaseUrl],
            })
          : html;
        const paper = new Paper(yoastHtml, {
          keyword: keyphrase,
          synonyms: '',
          description: excerptText,
          slug: slugText,
          seoTitle: titleText,
          title: titleText,
          textTitle: titleText,
          titleWidth: measureSeoTitleWidth(titleText),
          locale: 'en_US',
          permalink: primaryOrigin + '/blog/' + (slugText || 'blog-article') + '/',
        });
        const researcher = new EnglishResearcher(paper);
        const seoAssessor = new SeoAssessor(researcher);
        const contentAssessor = new ContentAssessor(researcher, { locale: 'en_US' });
        seoAssessor.assess(paper);
        contentAssessor.assess(paper);

        const seoResults = getYoastAssessorResults(seoAssessor);
        const readabilityResults = getYoastAssessorResults(contentAssessor);
        const seoScore = getYoastOverallScore(seoAssessor);
        const readabilityScore = getYoastOverallScore(contentAssessor);
        const state = seoScore >= 80 ? { label: 'Good', className: 'ok' } : (seoScore >= 55 ? { label: 'OK', className: 'warn' } : { label: 'Needs Improvement', className: '' });
        return {
          score: seoScore,
          readabilityScore,
          label: state.label,
          className: state.className,
          keyphrase,
          wordCount: countWords(blog.content || ''),
          passed: seoResults.filter((result) => Number(result.getScore ? result.getScore() : result.score || 0) >= 6).length,
          total: seoResults.length,
          readabilityTotal: readabilityResults.length,
        };
      }

      function updateSeoRating(id, seo, source) {
        const panel = list.querySelector(`[data-seo-id="${cssEscape(id)}"]`);
        if (!panel) return;
        const score = panel.querySelector('.seo-rating-score');
        const label = panel.querySelector('.seo-rating-label');
        const details = panel.querySelector('.seo-rating-details');
        if (score) {
          score.className = 'seo-rating-score ' + seo.className;
          score.textContent = seo.score + '/100';
        }
        if (label) label.textContent = seo.label;
        if (details) {
          details.innerHTML = `${escapeHtml(String(seo.passed) + '/' + String(seo.total))} Yoast checks · ${escapeHtml(String(seo.wordCount))} words<br>Keyphrase: ${escapeHtml(seo.keyphrase || 'none')}<br>${escapeHtml(source)}`;
        }
      }

      function refreshYoastRatings() {
        const runId = ++yoastAnalysisRun;
        blogs.forEach((blog) => {
          const id = blog.id || blog.slug;
          if (!id) return;
          const cacheKey = JSON.stringify([blog.id, blog.slug, blog.updatedAt, blog.title, blog.seoTitle, blog.excerpt, blog.content, blog.focusKeyphrase]);
          if (yoastRatingCache.has(cacheKey)) {
            updateSeoRating(id, yoastRatingCache.get(cacheKey), 'YoastSEO.js local · cached');
            return;
          }
          analyzeBlogWithYoast(blog).then((seo) => {
            yoastRatingCache.set(cacheKey, seo);
            if (runId === yoastAnalysisRun) updateSeoRating(id, seo, 'YoastSEO.js local');
          }).catch(() => {});
        });
      }

      async function parseJsonResponse(response) {
        const contentType = response.headers.get('content-type') || '';
        const text = await response.text();

        if (!contentType.includes('application/json')) {
          const cleanText = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
          throw new Error(cleanText || 'Server returned a non-JSON response.');
        }

        try {
          return JSON.parse(text);
        } catch (error) {
          throw new Error('Server returned invalid JSON.');
        }
      }

      async function loadBlogs() {
        const data = new FormData();
        data.append('csrf_token', csrfToken);
        data.append('count', String(pageSize));
        data.append('page', String(currentPage));
        data.append('search', currentSearchTerm());
        data.append('category', document.getElementById('blog-category-filter').value);
        data.append('status', statusFilter ? statusFilter.value : '');
        data.append('order_by', sortFilter ? sortFilter.value : 'publish_date');

        const response = await fetch(adminBaseUrl + 'blog-list.php', {
          method: 'POST',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' },
          body: data
        });
        const result = await parseJsonResponse(response);
        updateCsrf(result.csrfToken);
        if (!response.ok || !result.ok) {
          throw new Error(result.error || 'Blog list could not be loaded.');
        }
        blogs = result.blogs || [];
        totalBlogs = result.pagination ? Number(result.pagination.total || 0) : blogs.length;
        totalPages = result.pagination ? result.pagination.totalPages : 1;
        currentPage = result.pagination ? result.pagination.page : currentPage;
        if (!blogs.length && currentPage > 1) {
          currentPage = totalPages;
          await loadBlogs();
          return;
        }
        updateBrowserUrl();
        renderList();
      }

      function renderList() {
        updateSearchStatus();
        if (!blogs.length) {
          const message = currentSearchTerm() ? 'No blogs match your search.' : 'No custom blogs added yet.';
          list.innerHTML = `<p style="color:var(--text-muted); font-size:0.9rem; padding:16px;">${escapeHtml(message)}</p>`;
          pagination.style.display = 'none';
          return;
        }

        const rows = blogs.map((blog) => {
          const id = blog.id || blog.slug;
          const slug = blog.slug || id;
          const status = blog.status === 'scheduled' ? 'scheduled' : (blog.status === 'draft' ? 'draft' : 'published');
          const isPublic = Boolean(blog.isPublic || status === 'published');
          const category = blog.categoryLabel || blog.category || 'Uncategorized';
          const quickEditCategory = blog.category || defaultCategory;
          const internalLinkTitles = Array.isArray(blog.internalLinkTitles) ? blog.internalLinkTitles.join(', ') : '';
          const linkedFromTitles = Array.isArray(blog.linkedFromTitles) ? blog.linkedFromTitles.join(', ') : '';
          const publishedDate = (status === 'scheduled' && blog.scheduledAtInput)
            ? `Scheduled: ${blog.scheduledAtInput.replace('T', ' ')}`
            : (blog.publishedAtInput
                ? blog.publishedAtInput.replace('T', ' ')
                : (blog.scheduledAtInput
                    ? `Scheduled: ${blog.scheduledAtInput.replace('T', ' ')}`
                    : (status === 'draft' ? `Draft (${blog.date || 'Unpublished'})` : (blog.date || '—'))));
          const editRow = quickEditId === id ? quickEditRow(blog, id, status, quickEditCategory) : '';
          return `
            <tr>
              <td class="blog-title-cell">
                <strong>${escapeHtml(blog.title)}</strong>
                <small>Slug: <code style="color:var(--brand);">${escapeHtml(slug)}</code><br>${escapeHtml(blog.excerpt || '')}</small>
              </td>
              <td>${escapeHtml(blog.writer?.name || blog.author || defaultAuthorName)}</td>
              <td>${escapeHtml(category)}<div class="category-meta">${(blog.tags || []).map(t => `<span class="badge-tag">${escapeHtml(t.name)}</span>`).join(' ')}</div></td>
              <td><span class="blog-status-badge ${status}">${escapeHtml(status)}</span></td>
              <td class="blog-number-cell">${Number(blog.views || 0).toLocaleString()}</td>
              <td class="blog-number-cell">${Number(blog.likes || 0).toLocaleString()}</td>
              <td class="blog-date-cell">
                <strong style="color:var(--brand-dark);">${escapeHtml(publishedDate)}</strong>
                <small>Updated: ${escapeHtml(blog.updatedAt ? new Date(Number(blog.updatedAt) * 1000).toLocaleDateString() : '')}</small>
              </td>
              <td class="blog-number-cell" title="${escapeHtml(internalLinkTitles || 'No internal blog links')}">${Number(blog.internalLinks || 0).toLocaleString()}</td>
              <td class="blog-number-cell" title="${escapeHtml(linkedFromTitles || 'No inbound blog links')}">${Number(blog.linkedFrom || 0).toLocaleString()}</td>
              <td data-seo-id="${escapeHtml(id)}"><span class="seo-rating-label">Checking...</span><span class="seo-rating-score"></span><small class="seo-rating-details"></small></td>
              <td>
                <div class="admin-actions">
                  ${isPublic ? `<a href="<?= h(rtrim(trim((string) (env_value('FRONTEND_URL') ?? '')), '/')) ?>/blog/${encodeURIComponent(slug)}/" target="_blank" class="btn btn-primary btn-sm" style="text-decoration:none;">View</a>` : `<span class="btn btn-secondary btn-sm" style="opacity:0.55; cursor:not-allowed;">${status === 'scheduled' ? 'Scheduled' : 'Draft'}</span>`}
                  <button type="button" class="btn btn-secondary btn-sm" data-quick-edit="${escapeHtml(id)}">Quick Edit</button>
                  <a href="${escapeHtml(adminBaseUrl)}blog-publish.php?id=${encodeURIComponent(id)}" class="btn btn-secondary btn-sm" style="text-decoration:none;">Edit</a>
                  <button type="button" class="btn btn-secondary btn-sm" data-delete="${escapeHtml(id)}" style="color:var(--danger); border-color:var(--danger);">Delete</button>
                </div>
              </td>
            </tr>
            ${editRow}
          `;
        }).join('');
        list.innerHTML = `
          <div class="blog-table-wrap">
            <table class="blog-table">
              <thead>
                <tr>
                  <th>Title</th>
                  <th>Writer</th>
                  <th>Category / Tags</th>
                  <th>Status</th>
                  <th>Views</th>
                  <th>Likes</th>
                  <th>Publish Date</th>
                  <th>Internal Links</th>
                  <th>Linked From</th>
                  <th>Yoast SEO</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>${rows}</tbody>
            </table>
          </div>
        `;

        pagination.style.display = totalPages > 1 ? 'flex' : 'none';
        pageStatus.textContent = `Page ${currentPage} of ${totalPages}`;
        prevPageBtn.disabled = currentPage <= 1;
        nextPageBtn.disabled = currentPage >= totalPages;
        if (quickEditId && window.TagMultiSelect) {
          const quickBlog = blogs.find((b) => (b.id || b.slug) === quickEditId);
          const mount = list.querySelector('.quick-edit-tags-mount');
          if (mount && quickBlog) {
            new window.TagMultiSelect(mount, {
              tags: tagOptions,
              selectedIds: quickBlog.tagIds || [],
              placeholder: 'Select tags...',
            });
          }
        }
        refreshYoastRatings();
      }

      function scheduleSearchLoad() {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(async () => {
          currentPage = 1;
          await loadBlogs().catch((error) => showNotice(error.message || 'Blog list could not be loaded.', 'error'));
        }, 260);
      }

      document.getElementById('blog-category-filter').addEventListener('change', scheduleSearchLoad);
      if (statusFilter) statusFilter.addEventListener('change', scheduleSearchLoad);
      if (sortFilter) sortFilter.addEventListener('change', scheduleSearchLoad);
      searchInput.addEventListener('input', scheduleSearchLoad);
      clearSearchBtn.addEventListener('click', async () => {
        const catFilter = document.getElementById('blog-category-filter');
        const hasFilters = Boolean(searchInput.value || (catFilter && catFilter.value) || (statusFilter && statusFilter.value) || (sortFilter && sortFilter.value !== 'publish_date'));
        if (!hasFilters) return;
        searchInput.value = '';
        if (catFilter) catFilter.value = '';
        if (statusFilter) statusFilter.value = '';
        if (sortFilter) sortFilter.value = 'publish_date';
        currentPage = 1;
        await loadBlogs().catch((error) => showNotice(error.message || 'Blog list could not be loaded.', 'error'));
        searchInput.focus();
      });

      window.mountBlogImport({
        adminBaseUrl, getCsrf: () => csrfToken, updateCsrf, parseJsonResponse, escapeHtml, showNotice,
        onComplete: () => loadBlogs().catch((error) => showNotice(error.message, 'error')),
      });

      prevPageBtn.addEventListener('click', async () => {
        if (currentPage <= 1) return;
        currentPage -= 1;
        await loadBlogs().catch((error) => showNotice(error.message || 'Blog list could not be loaded.', 'error'));
      });

      nextPageBtn.addEventListener('click', async () => {
        if (currentPage >= totalPages) return;
        currentPage += 1;
        await loadBlogs().catch((error) => showNotice(error.message || 'Blog list could not be loaded.', 'error'));
      });

      list.addEventListener('click', async (event) => {
        const quickEditButton = event.target.closest('[data-quick-edit]');
        if (quickEditButton) {
          quickEditId = quickEditButton.dataset.quickEdit || '';
          renderList();
          return;
        }

        const quickCancelButton = event.target.closest('[data-quick-cancel]');
        if (quickCancelButton) {
          quickEditId = '';
          renderList();
          return;
        }

        const deleteButton = event.target.closest('[data-delete]');
        if (!deleteButton || !confirm('Delete this custom blog post?')) return;

        const data = new FormData();
        data.append('csrf_token', csrfToken);
        data.append('id', deleteButton.dataset.delete);
        const response = await fetch(adminBaseUrl + 'blog-delete.php', {
          method: 'POST',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' },
          body: data
        });
        const result = await parseJsonResponse(response);
        updateCsrf(result.csrfToken);
        if (!response.ok || !result.ok) {
          showNotice(result.error || 'Blog post could not be deleted.', 'error');
          return;
        }
        showNotice('Blog post deleted.', 'ok');
        await loadBlogs().catch((error) => showNotice(error.message || 'Blog list could not be loaded.', 'error'));
      });

      const adminTimezone = <?= json_encode(blog_display_timezone()->getName(), JSON_UNESCAPED_SLASHES) ?>;
      function defaultScheduledDateTimeInput() {
        const target = new Date(Date.now() + 3600000);
        try {
          const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: adminTimezone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
          }).formatToParts(target).reduce((acc, part) => {
            acc[part.type] = part.value;
            return acc;
          }, {});
          if (parts.year && parts.month && parts.day && parts.hour && parts.minute) {
            return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
          }
        } catch (e) {}
        target.setSeconds(0, 0);
        return new Date(target.getTime() - target.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
      }

      list.addEventListener('change', (event) => {
        const statusSelect = event.target.closest('form[data-quick-edit-form] select[name="status"]');
        if (!statusSelect || statusSelect.value !== 'scheduled') return;
        const form = statusSelect.closest('form[data-quick-edit-form]');
        const scheduledInput = form ? form.querySelector('input[name="scheduled_at"]') : null;
        if (scheduledInput && !scheduledInput.value) {
          scheduledInput.value = defaultScheduledDateTimeInput();
        }
      });

      list.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-quick-edit-form]');
        if (!form) return;
        event.preventDefault();

        const id = form.dataset.quickEditForm || '';
        const blog = blogs.find((item) => (item.id || item.slug) === id);
        if (!blog) {
          showNotice('Blog post could not be found in the current list.', 'error');
          return;
        }

        const data = new FormData(form);
        const status = String(data.get('status') || 'published');
        const publishedAt = String(data.get('published_at') || '');
        const scheduledAt = String(data.get('scheduled_at') || '');
        const cleanSlug = slugify(data.get('slug') || data.get('title') || '');

        data.set('csrf_token', csrfToken);
        data.set('id', blog.id || blog.slug || id);
        data.set('slug', cleanSlug);
        data.set('seo_title', blog.seoTitle || blog.title || '');
        data.set('author', blog.author || defaultAuthorName);
        data.set('excerpt', blog.excerpt || '');
        data.set('content', blog.content || '');
        data.set('featured_image', blog.featuredImage || '/uploads/blogs/default-featured.svg');
        data.set('focus_keyphrase', blog.focusKeyphrase || '');
        data.set('published_at', publishedAt);
        data.set('scheduled_at', status === 'scheduled' ? (scheduledAt || publishedAt) : '');

        try {
          const response = await fetch(adminBaseUrl + 'blog-save.php', {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' },
            body: data
          });
          const result = await parseJsonResponse(response);
          updateCsrf(result.csrfToken);
          if (!response.ok || !result.ok) {
            throw new Error((result.errors || [result.error || 'Blog post could not be saved.']).join(' '));
          }
          quickEditId = '';
          showNotice('Blog post updated.', 'ok');
          await loadBlogs();
        } catch (error) {
          showNotice(error.message || 'Blog post could not be saved.', 'error');
        }
      });

      loadBlogs().catch((error) => showNotice(error.message || 'Blog list could not be loaded.', 'error'));
    });
  </script>
</body>
</html>
