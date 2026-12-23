(() => {
  'use strict';
  window.runBlogImport = async function ({ file, getCsrf, updateCsrf, parseJsonResponse, onProgress, endpoint = '/admin/blog-import.php' }) {
    const xml = /\.xml$/i.test(file.name || '');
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
    const history = byId('queue-history');
    const endpoint = adminBaseUrl + 'blog-import.php';
    const storageKey = endpoint + ':selection';
    const labels = {
      queued: 'Queued', processing: 'Processing', uploading_images: 'Uploading Images',
      completed: 'Completed', warnings: 'Completed with Warnings', failed: 'Failed', skipped: 'Skipped',
      staging: 'Preparing', running: 'Running', paused: 'Paused', finished: 'Finished',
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
    } catch {}

    function schedule(delay = 4000) {
      clearTimeout(timer);
      if (panel.open && current && !current.done && !document.hidden && !busy) {
        timer = setTimeout(() => refresh(), delay);
      }
    }

    function row(item, retryable) {
      const total = Number(item.images_total), downloaded = Number(item.images_downloaded), failed = Number(item.images_failed);
      const progress = ['completed', 'warnings', 'skipped'].includes(item.status) ? 100
        : item.status === 'uploading_images' ? Math.floor(100 * (1 + downloaded + failed) / (total + 2)) : 0;
      const error = [item.last_error, item.image_error].filter(Boolean).join(' · ');
      const retry = retryable && ['failed', 'warnings'].includes(item.status)
        ? `<button class="btn btn-secondary btn-sm" type="button" data-queue-action="retry_item" data-item="${Number(item.id)}">${item.status === 'warnings' ? 'Retry images' : 'Retry'}</button>` : '';
      const edit = item.post_id ? `<a href="${escapeHtml(adminBaseUrl)}blog-publish.php?id=${encodeURIComponent(item.post_id)}">Edit</a>` : '';
      const next = item.stage === 'retry' ? `<br><small>Retry after ${new Date(Number(item.available_at) * 1000).toLocaleTimeString()}</small>` : '';
      return `<tr>
        <td>${Number(item.position_no)}</td>
        <td class="blog-title-cell"><strong>${escapeHtml(item.title || 'Untitled')}</strong></td>
        <td>${escapeHtml(item.slug)}</td>
        <td><span class="queue-state ${escapeHtml(item.status)}">${labels[item.status]}</span>${next}</td>
        <td>${downloaded} / ${total}${failed ? `<br><small>${failed} failed</small>` : ''}</td>
        <td><progress value="${progress}" max="100" aria-label="Import progress"></progress> ${progress}%</td>
        <td class="queue-error">${escapeHtml(error) || '—'}</td>
        <td>${retry} ${edit || (retry ? '' : '—')}</td>
      </tr>`;
    }

    function render(result) {
      byId('queue-error').textContent = '';
      panel.hidden = !result.jobId;
      if (!result.jobId) {
        current = null;
        jobId = '';
        return;
      }
      const justFinished = current?.jobId === result.jobId && !current.done && result.done;
      current = result;
      jobId = result.jobId;
      page = result.page;
      try { sessionStorage.setItem(storageKey, JSON.stringify({ jobId, page })); } catch {}
      const s = result.stats;
      const options = result.history.map((batch) => {
        const date = new Date(Number(batch.created_at) * 1000).toLocaleString();
        return `<option value="${escapeHtml(batch.id)}">${date} · ${labels[batch.status]} · ${escapeHtml(batch.id.slice(0, 8))}</option>`;
      }).join('');
      if (history.innerHTML !== options) history.innerHTML = options;
      history.value = jobId;
      byId('queue-summary').textContent = `${labels[result.status]} · ${s.completed} completed (${s.warnings} with warnings) · ${s.skipped} skipped · ${s.failed} failed`;
      byId('queue-note').textContent = result.done
        ? (result.retryable ? 'Import history saved.' : 'Retry data has expired. History is still available.')
        : result.status === 'paused' ? 'Paused. Active posts will finish.'
        : result.status === 'staging' ? 'Preparing the upload…'
        : s.processing ? 'Processing on the server. You can close this page.'
        : 'Waiting for the server worker. If the queue stays idle, check Supervisor or cron.';
      byId('queue-metrics').innerHTML = Object.entries(metrics).map(([key, label]) =>
        `<div><dt>${label}</dt><dd>${Number(s[key]).toLocaleString()}</dd></div>`).join('');
      const enabled = {
        start: s.cancelled && result.retryable, pause: result.status === 'running', resume: result.status === 'paused',
        retry_failed: s.failed && result.retryable, cancel: s.queued && result.status !== 'staging', list: true,
      };
      for (const action of byId('queue-actions').querySelectorAll('button')) action.disabled = !enabled[action.dataset.queueAction];
      const rows = byId('queue-rows');
      const markup = result.items.map((item) => row(item, result.retryable)).join('');
      if (rows.innerHTML !== markup) rows.innerHTML = markup;
      byId('queue-page').textContent = `Page ${page} of ${result.pages} · ${s.total} blogs`;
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
    byId('queue-prev').addEventListener('click', () => refresh('list', jobId, page - 1));
    byId('queue-next').addEventListener('click', () => refresh('list', jobId, page + 1));
    panel.addEventListener('click', (event) => {
      const action = event.target.closest('[data-queue-action]');
      if (action) refresh(action.dataset.queueAction, jobId, page, action.dataset.item);
    });
    panel.addEventListener('toggle', () => schedule(0));
    document.addEventListener('visibilitychange', () => schedule(0));
    button.addEventListener('click', () => upload.click());
    upload.addEventListener('change', async () => {
      const file = upload.files?.[0];
      upload.value = '';
      if (!file || busy) return;
      if (!/\.(zip|xml|json)$/i.test(file.name) || file.size <= 0 || file.size > 100 * 1024 * 1024) {
        showNotice('Select a blog export ZIP, WordPress XML, or JSON file up to 100 MB.', 'error');
        return;
      }
      sequence++;
      clearTimeout(timer);
      busy = button.disabled = true;
      try {
        const result = await window.runBlogImport({
          file, getCsrf, updateCsrf, parseJsonResponse, endpoint, onProgress: (message) => showNotice(message, 'ok'),
        });
        if (result.queued) {
          panel.open = true;
          render(result);
          showNotice(result.reused ? 'Opened the existing import for this file.' : `Staged ${result.total} blogs. Private, pending and password-protected posts become drafts.`, 'ok');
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
    });
    return refresh();
  };
})();
