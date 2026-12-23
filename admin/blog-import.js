(() => {
  'use strict';
  window.runBlogImport = async function ({ file, getCsrf, updateCsrf, parseJsonResponse, onProgress, updateOnly = false, endpoint = '/admin/blog-import.php' }) {
    const xml = /\.xml$/i.test(file.name || '');
    if (updateOnly && !xml) throw new Error('Select a WordPress XML export to update existing blogs.');
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    const request = async (data, retryable) => {
      for (let attempt = 0; ; attempt++) {
        data.set('csrf_token', getCsrf());
        try {
          const response = await fetch(endpoint, {
            method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, body: data,
          });
          if (retryable && (response.status === 429 || response.status >= 500) && attempt < 3) {
            onProgress('Import paused briefly; retrying the current batch… Keep this page open.');
            await wait(response.status === 429 ? Math.max(1, Number(response.headers.get('Retry-After')) || 60) * 1000 : 1000 * (attempt + 1));
            continue;
          }
          const result = await parseJsonResponse(response);
          updateCsrf(result.csrfToken);
          if (!response.ok || !result.ok) throw Object.assign(new Error(result.error || 'Blog import failed.'), { permanent: true });
          return result;
        } catch (error) {
          if (!retryable || error.permanent || attempt >= 3) throw error;
          onProgress('Connection interrupted; retrying the current batch… Keep this page open.');
          await wait(1000 * (attempt + 1));
        }
      }
    };
    const warnBeforeLeaving = (event) => { event.preventDefault(); event.returnValue = ''; };
    if (!xml) window.addEventListener('beforeunload', warnBeforeLeaving);
    try {
      const upload = new FormData();
      upload.append('import_file', file);
      if (updateOnly) upload.append('import_mode', 'update_existing');
      onProgress(xml ? 'Reading the WordPress export…' : 'Uploading and preparing import… Keep this page open.');
      let result = await request(upload, false);
      if (result.queued || xml) return result;
      while (!result.done) {
        onProgress(result.phase === 'images'
          ? `Image queue: ${result.imagesProcessed} / ${result.imagesTotal}${result.counts?.imageFailures ? ` (${result.counts.imageFailures} failed)` : ''}. Keep this page open.`
          : `Importing posts: ${result.processed} / ${result.total}. Keep this page open.`);
        const batch = new FormData();
        batch.append('job_id', result.jobId);
        batch.append('revision', String(result.revision));
        await wait(400);
        result = await request(batch, true);
      }
      return result;
    } catch (error) {
      if (xml) throw error;
      throw new Error(`${error.message || 'Blog import failed.'} Completed batches are saved. You can select the file again to retry.`);
    } finally {
      if (!xml) window.removeEventListener('beforeunload', warnBeforeLeaving);
    }
  };

  window.mountBlogImport = function ({ adminBaseUrl, getCsrf, updateCsrf, parseJsonResponse, escapeHtml, showNotice, onComplete }) {
    const byId = (id) => document.getElementById(id);
    const panel = byId('import-queue-panel');
    if (!panel) return;
    const upload = byId('blog-import-file');
    const button = byId('blog-import-btn');
    const importOptions = byId('blog-import-options');
    const history = byId('queue-history');
    const fallbacks = byId('queue-fallbacks');
    const dialog = byId('queue-review');
    const endpoint = adminBaseUrl + 'blog-import.php';
    const storageKey = endpoint + ':selection';
    const dismissKey = endpoint + ':dismissed';
    const closeBtn = byId('queue-close-btn');
    const getDismissedId = () => { try { return localStorage.getItem(dismissKey) || ''; } catch { return ''; } };
    const setDismissedId = (id) => { try { if (id) localStorage.setItem(dismissKey, id); else localStorage.removeItem(dismissKey); } catch {} };
    const labels = {
      queued: 'Queued', processing: 'Processing', uploading_images: 'Uploading Images',
      completed: 'Completed', warnings: 'Completed with Warnings', failed: 'Failed', skipped: 'Skipped',
      staging: 'Preparing', review: 'Awaiting review', running: 'Running', updating: 'Updating', paused: 'Paused', finished: 'Finished',
    };
    const metrics = {
      total: 'Total blogs', queued: 'Queued', processing: 'Processing', completed: 'Completed',
      failed: 'Failed blogs', imagesTotal: 'Total images', imagesDownloaded: 'Downloaded', imagesFailed: 'Failed images',
    };
    let jobId = '', page = 1, timer, sequence = 0, busy = false, current;
    try {
      const saved = JSON.parse(sessionStorage.getItem(storageKey));
      jobId = saved?.jobId || '';
      page = Number(saved?.page) || 1;
      fallbacks.checked = !!saved?.fallbacksOnly;
    } catch {}

    function schedule(delay = 4000) {
      clearTimeout(timer);
      if (!panel.hidden && panel.open && current && !current.done && !document.hidden && !busy) {
        timer = setTimeout(() => refresh(), delay);
      }
    }

    function showReview(post) {
      const sources = {
        existing: 'Keep saved value',
        _bybet_seo_title: 'BYBET', _bybet_meta_description: 'BYBET',
        _yoast_wpseo_title: 'Yoast', _yoast_wpseo_metadesc: 'Yoast',
        rank_math_title: 'Rank Math', rank_math_description: 'Rank Math',
        title: 'Fallback from post title', excerpt: 'Fallback from excerpt', content: 'Fallback from article',
      };
      function link(url, text) {
        const a = document.createElement('a');
        a.textContent = text;
        if (/^(https?:\/\/|\/(?!\/))/i.test(url)) {
          a.href = url;
          a.target = '_blank';
          a.rel = 'noopener noreferrer nofollow';
        }
        return a;
      }
      byId('queue-review-title').textContent = post.title;
      byId('queue-current').hidden = !post.current;
      byId('queue-current').open = false;
      byId('queue-current').querySelector('details').open = false;
      for (const key of ['slug', 'title', 'seoTitle', 'description', 'content']) {
        byId('queue-current-' + key).textContent = post.current?.[key] || 'Empty';
      }
      byId('queue-permalink').replaceChildren(post.permalink ? link(post.permalink, 'Open original post') : '');
      byId('queue-seo-title').textContent = post.seoTitle || 'Empty';
      byId('queue-description').textContent = post.description || 'Empty';
      byId('queue-title-source').textContent = sources[post.sources.title];
      byId('queue-description-source').textContent = sources[post.sources.description];
      byId('queue-link-count').textContent = post.linksTotal > post.links.length
        ? `Article links (first ${post.links.length} of ${post.linksTotal})` : `Article links (${post.linksTotal})`;
      byId('queue-links').replaceChildren(...post.links.map((entry) => {
        const li = document.createElement('li');
        const label = [entry.label, entry.image && 'Image', entry.nofollow && 'nofollow'].filter(Boolean).join(' · ');
        if (label) li.append(label, document.createElement('br'));
        li.append(link(entry.url, entry.url));
        return li;
      }));
      byId('queue-article').open = false;
      byId('queue-article-content').textContent = post.oversized
        ? 'This article exceeds the editor limit. Shorten it before importing.\n\n' + post.content : post.content;
      dialog.showModal();
      dialog.scrollTop = 0;
    }

    function row(item, retryable) {
      const total = Number(item.images_total), downloaded = Number(item.images_downloaded), failed = Number(item.images_failed);
      const progress = ['completed', 'warnings', 'skipped'].includes(item.status) ? 100
        : item.status === 'uploading_images' ? Math.floor(100 * (1 + downloaded + failed) / (total + 2)) : 0;
      const error = [item.last_error, item.image_error].filter(Boolean).join(' · ');
      const retry = retryable && ['failed', 'warnings'].includes(item.status)
        ? `<button class="btn btn-secondary btn-sm" type="button" data-queue-action="retry_item" data-item="${Number(item.id)}">${item.status === 'warnings' ? 'Retry images' : 'Retry'}</button>` : '';
      const edit = item.post_id ? `<a href="${escapeHtml(adminBaseUrl)}blog-publish.php?id=${encodeURIComponent(item.post_id)}">Edit</a>` : '';
      const review = current.status === 'review' && item.status === 'queued'
        ? `<button class="btn btn-secondary btn-sm" type="button" data-queue-action="review" data-item="${Number(item.id)}">Review</button>` : '';
      const flag = item.stage === 'seo_fallback' ? '<small class="queue-state warnings">SEO fallback</small>' : '';
      const next = item.stage === 'retry' ? `<br><small>Retry after ${new Date(Number(item.available_at) * 1000).toLocaleTimeString()}</small>` : '';
      return `<tr>
        <td>${Number(item.position_no)}</td>
        <td class="blog-title-cell"><strong>${escapeHtml(item.title || 'Untitled')}</strong>${flag}</td>
        <td>${escapeHtml(item.slug)}</td>
        <td><span class="queue-state ${escapeHtml(item.status)}">${labels[item.status]}</span>${next}</td>
        <td>${current.updateOnly ? '—' : `${downloaded} / ${total}${failed ? `<br><small>${failed} failed</small>` : ''}`}</td>
        <td><progress value="${progress}" max="100" aria-label="Import progress"></progress> ${progress}%</td>
        <td class="queue-error">${escapeHtml(error) || '—'}</td>
        <td>${review || retry || edit ? [review, retry, edit].filter(Boolean).join(' ') : '—'}</td>
      </tr>`;
    }

    function render(result) {
      byId('queue-error').textContent = '';
      if (!result.jobId) {
        panel.hidden = true;
        current = null;
        jobId = '';
        return;
      }
      const latestId = result.history?.[0]?.id || result.jobId;
      const dismissedId = getDismissedId();
      if (dismissedId && dismissedId === latestId) {
        panel.hidden = true;
        current = result;
        jobId = result.jobId;
        clearTimeout(timer);
        return;
      }
      if (dismissedId) setDismissedId('');
      panel.hidden = false;
      const justFinished = current?.jobId === result.jobId && !current.done && result.done;
      current = result;
      jobId = result.jobId;
      page = result.page;
      fallbacks.checked = result.fallbacksOnly;
      try { sessionStorage.setItem(storageKey, JSON.stringify({ jobId, page, fallbacksOnly: fallbacks.checked })); } catch {}
      const s = result.stats;
      byId('queue-filter').hidden = result.status !== 'review' || !s.fallbacks;
      byId('queue-fallback-count').textContent = s.fallbacks;
      const options = result.history.map((batch) => {
        const date = new Date(Number(batch.created_at) * 1000).toLocaleString();
        const type = Number(batch.update_only) ? 'Update' : 'Import';
        return `<option value="${escapeHtml(batch.id)}">${type} · ${date} · ${labels[batch.status]} · ${escapeHtml(batch.id.slice(0, 8))}</option>`;
      }).join('');
      if (history.innerHTML !== options) history.innerHTML = options;
      history.value = jobId;
      const reviewingUpdate = result.updateOnly && result.status === 'review';
      byId('queue-update-info').hidden = !reviewingUpdate;
      byId('queue-update-count').textContent = `${s.queued} matched · ${s.skipped} skipped · No new blogs will be created.`;
      byId('queue-update-pending').textContent = result.pendingOriginal
        ? `Starting will pause the original import with ${result.pendingOriginal} pending. You can resume it separately.` : '';
      byId('queue-actions').querySelector('[data-queue-action="start"]').textContent = result.updateOnly ? 'Start Update' : 'Start Queue';
      byId('queue-summary').textContent = `${labels[result.status]} · ${s.completed} completed (${s.warnings} with warnings) · ${s.skipped} skipped · ${s.failed} failed`;
      byId('queue-note').textContent = result.done
        ? (result.retryable ? 'Import history saved.' : 'Retry data has expired. History is still available.')
        : reviewingUpdate ? 'Review the changes, then select Start Update for all matched posts.'
        : result.status === 'review' ? 'BYBET metadata detected. Review SEO and links, then select Start Queue to import all queued posts.'
        : result.status === 'paused' ? 'Paused. Active posts will finish.'
        : result.status === 'staging' ? 'Preparing the upload…'
        : s.processing ? 'Processing on the server. You can close this page.'
        : 'Waiting for the server worker. If the queue stays idle, check Supervisor or cron.';
      byId('queue-metrics').innerHTML = Object.entries(metrics).filter(([key]) => !result.updateOnly || !key.startsWith('images')).map(([key, label]) =>
        `<div><dt>${label}</dt><dd>${Number(s[key]).toLocaleString()}</dd></div>`).join('');
      const enabled = {
        start: result.status === 'review' || (s.cancelled && result.retryable), pause: ['running', 'updating'].includes(result.status), resume: result.status === 'paused',
        retry_failed: s.failed && result.retryable, cancel: s.queued && result.status !== 'staging', list: true,
      };
      for (const action of byId('queue-actions').querySelectorAll('button')) action.disabled = !enabled[action.dataset.queueAction];
      const rows = byId('queue-rows');
      const markup = result.items.map((item) => row(item, result.retryable)).join('');
      if (rows.innerHTML !== markup) rows.innerHTML = markup;
      byId('queue-page').textContent = `Page ${page} of ${result.pages} · ${result.visible} blogs`;
      byId('queue-prev').disabled = page <= 1;
      byId('queue-next').disabled = page >= result.pages;
      if (justFinished) onComplete();
    }

    async function refresh(action = 'list', id = jobId, targetPage = page, item = '') {
      if (busy) return;
      clearTimeout(timer);
      const request = ++sequence;
      busy = action !== 'list';
      const data = new FormData();
      const token = getCsrf();
      data.set('csrf_token', token);
      data.set('queue_action', action);
      data.set('page', String(targetPage));
      if (id === jobId && fallbacks.checked) data.set('fallbacks_only', '1');
      if (id) data.set('job_id', id);
      if (item) data.set('item_id', item);
      let delay = 4000;
      try {
        const response = await fetch(endpoint, {
          method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, body: data,
        });
        const result = await parseJsonResponse(response);
        if (request !== sequence) return;
        if (getCsrf() === token) updateCsrf(result.csrfToken);
        if (response.status === 422 && action === 'list' && id) return refresh('list', '', 1);
        if (response.status === 429) delay = 1000 * (Number(response.headers.get('Retry-After')) || 60);
        if (!response.ok || !result.ok) throw new Error(result.error || 'Could not load import status.');
        if (action === 'review') return showReview(result.review);
        if (!current && action === 'list' && !result.updateOnly) {
          const pending = result.history.find((batch) => Number(batch.update_only) && batch.status === 'review');
          if (pending) return refresh('list', pending.id, 1);
        }
        if (id !== jobId || page !== targetPage) byId('queue-rows').closest('.blog-table-wrap').scrollTop = 0;
        render(result);
      } catch (error) {
        if (request !== sequence) return;
        if (panel.hidden) showNotice(error.message, 'error');
        else byId('queue-error').textContent = error.message;
      } finally {
        if (request === sequence) {
          busy = false;
          schedule(delay);
        }
      }
    }

    history.addEventListener('change', () => refresh('list', history.value, 1));
    fallbacks.addEventListener('change', () => refresh('list', jobId, 1));
    byId('queue-prev').addEventListener('click', () => refresh('list', jobId, page - 1));
    byId('queue-next').addEventListener('click', () => refresh('list', jobId, page + 1));
    if (closeBtn) {
      closeBtn.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        const latestId = current?.history?.[0]?.id || current?.jobId || jobId || '1';
        setDismissedId(latestId);
        panel.hidden = true;
        clearTimeout(timer);
      });
    }
    panel.addEventListener('click', (event) => {
      const action = event.target.closest('[data-queue-action]');
      if (action) refresh(action.dataset.queueAction, jobId, page, action.dataset.item);
    });
    panel.addEventListener('toggle', () => schedule(0));
    document.addEventListener('visibilitychange', () => schedule(0));
    button.addEventListener('click', () => { if (!busy) upload.click(); });
    upload.addEventListener('change', () => {
      const file = upload.files?.[0];
      upload.value = '';
      if (!file || busy) return;
      if (!/\.(zip|xml|json)$/i.test(file.name) || file.size <= 0 || file.size > 100 * 1024 * 1024) {
        showNotice('Select a blog export ZIP, WordPress XML, or JSON file up to 100 MB.', 'error');
        return;
      }
      if (!/\.xml$/i.test(file.name)) return uploadFile(file, false);

      const form = importOptions.querySelector('form');
      form.reset();
      importOptions.returnValue = 'cancel';
      byId('blog-import-name').textContent = file.name;
      importOptions.addEventListener('close', () => {
        if (importOptions.returnValue === 'continue') uploadFile(file, form.elements.mode.value === 'update_existing');
      }, { once: true });
      importOptions.showModal();
    });

    async function uploadFile(file, updateOnly) {
      sequence++;
      clearTimeout(timer);
      busy = button.disabled = true;
      try {
        const result = await window.runBlogImport({
          file, updateOnly, getCsrf, updateCsrf, parseJsonResponse, endpoint, onProgress: (message) => showNotice(message, 'ok'),
        });
        if (result.queued) {
          setDismissedId('');
          panel.open = true;
          render(result);
          showNotice(result.reused ? 'Opened the existing batch for this file.'
            : result.updateOnly ? `Matched ${result.stats.queued} existing blogs. Skipped ${result.stats.skipped}. No changes applied.`
            : `Staged ${result.total} blogs. Private, pending and password-protected posts become drafts.`, 'ok');
        } else {
          const counts = result.counts;
          showNotice(`Imported ${counts.imported} · Updated ${counts.updated} · Skipped ${counts.skipped} · Images restored ${counts.imagesRestored} · Failed ${counts.failed}`, 'ok');
          onComplete();
        }
      } catch (error) {
        showNotice(error.message || 'Blog import failed.', 'error');
        if (/\.xml$/i.test(file.name)) jobId = '';
      } finally {
        busy = button.disabled = false;
        schedule();
      }
    }
    return refresh();
  };
})();
