/** End-to-end upload, reconnection and CLI processing. Requires local PHP and headless Chrome. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawn, execFileSync } = require('node:child_process');
const { once } = require('node:events');
const { setTimeout: wait } = require('node:timers/promises');
const temp = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'blog-queue-browser-'));
const base = 'http://127.0.0.1:' + (20000 + Math.floor(Math.random() * 20000));
const root = path.resolve(__dirname, '../..');
const chrome = process.env.CHROME_BINARY || (process.platform === 'darwin'
  ? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' : 'chromium');
const env = {
  ...process.env, APP_STORAGE_DIR: temp, APP_BASE_PATH: '/', DB_TYPE: 'sqlite',
  SITE_BASE_URL: base, FRONTEND_URL: base, BLOG_SITEMAP_OUTPUT_DIR: temp,
  ADMIN_USERNAME: 'queue-test', ADMIN_JWT_SECRET: 'test-only-'.repeat(6),
  ADMIN_PASSWORD_HASH: execFileSync('php', ['-r', 'echo password_hash("test-only", PASSWORD_DEFAULT);'], { encoding: 'utf8' }),
};
const worker = (...args) => execFileSync('php', ['admin/scripts/blog-import-worker.php', ...args], { env, cwd: root, encoding: 'utf8' });
const status = () => JSON.parse(worker('--status'));
let browser, server, session, seq = 0, pending = new Map(), buffer = '';
function send(method, params = {}, sessionId = session) {
  return new Promise((resolve, reject) => {
    const id = ++seq;
    pending.set(id, (message) => message.error ? reject(new Error(message.error.message)) : resolve(message.result));
    browser.stdio[3].write(JSON.stringify({ id, method, params, sessionId: sessionId || undefined }) + '\0');
  });
}
async function evaluate(expression) {
  const response = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
  if (response.exceptionDetails) throw new Error(response.exceptionDetails.exception?.description || response.exceptionDetails.text);
  return response.result.value;
}
async function until(expression) {
  for (let i = 0; i < 100; i++) {
    if (await evaluate(expression)) return;
    await wait(80);
  }
  throw new Error(expression + '\n' + await evaluate('document.body.innerText.slice(0, 1000)'));
}
async function openPage(page, query = '') {
  const { targetId } = await send('Target.createTarget', { url: base + '/admin/' + page + '.php' + query }, null);
  session = (await send('Target.attachToTarget', { targetId, flatten: true }, null)).sessionId;
  await until('document.readyState === "complete" && location.pathname.endsWith(".php")');
  return targetId;
}
const click = (selector) => evaluate('document.querySelector(' + JSON.stringify(selector) + ').click()');
const timer = setTimeout(() => { browser?.kill(); server?.kill(); console.error('Browser test timed out'); process.exitCode = 1; }, 45000);

(async () => {
  // Only serve the fixture's routes, never the repository or runtime storage.
  const router = path.join(temp, 'router.php');
  fs.writeFileSync(router, '<?php $p=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH);' +
    'if(preg_match("~^/admin/(login|login-handler|blogs|blog-list|blog-import|blog-publish|blog-edit|blog-save|blog-tag-list|blog-category-list)\\\\.php$~D",$p)) {$_SERVER["SCRIPT_NAME"]=$p; require getcwd().$p;}' +
    'elseif (in_array($p,["/admin/blog-import.js","/admin/content-editor.js","/admin/content-editor.css","/admin/yoast-analysis.js","/admin/tag-multiselect.js","/admin/tag-multiselect.css","/admin/style.css"])) {' +
    'header("Content-Type: ".(str_ends_with($p,".js")?"text/javascript":"text/css"));readfile(getcwd().$p);} else http_response_code(404);');
  server = spawn('php', ['-d', 'session.save_path=' + temp, '-S', base.slice(7), router], { env, cwd: root, stdio: 'ignore' });
  await wait(450);
  assert.equal(server.exitCode, null, 'PHP test server did not start');
  browser = spawn(chrome, ['--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run',
    '--no-default-browser-check', '--user-data-dir=' + path.join(temp, 'profile'), '--remote-debugging-pipe'],
  { stdio: ['ignore','ignore','ignore','pipe','pipe'] });
  browser.stdio[4].setEncoding('utf8').on('data', (chunk) => {
    buffer += chunk;
    const messages = buffer.split('\0');
    buffer = messages.pop();
    for (const data of messages) {
      const message = JSON.parse(data);
      pending.get(message.id)?.(message);
      pending.delete(message.id);
    }
  });
  const tab = await openPage('login');
  assert.equal(await evaluate('fetch("/admin/blog-import.php", {method:"POST",headers:{Accept:"application/json"},body:new URLSearchParams({queue_action:"list"})}).then(r=>r.status)'), 403, 'Queue requires login');
  await evaluate('document.querySelector("#admin-username").value="queue-test"; document.querySelector("#admin-password").value="test-only"; document.forms[0].submit()');
  await until('document.querySelector("#blog-import-file") && document.readyState === "complete"');
  assert.equal(await evaluate('fetch("/admin/blog-import.php", {method:"POST",headers:{Accept:"application/json"},body:new URLSearchParams({queue_action:"list"})}).then(r=>r.status)'), 403);
  const items = Array.from({ length: 23 }, (_, n) => '<item><title>Post ' + n + '</title><wp:post_id>' + (n + 1) +
    '</wp:post_id><wp:post_type>post</wp:post_type><wp:status>draft</wp:status>' +
    '<wp:postmeta><wp:meta_key>_bybet_seo_title</wp:meta_key><wp:meta_value><![CDATA[Game &amp; stats - BYBET]]></wp:meta_value></wp:postmeta>' +
    '<wp:postmeta><wp:meta_key>_bybet_meta_description</wp:meta_key><wp:meta_value>' + (n === 22 ? '' : 'Analysis &amp; results') + '</wp:meta_value></wp:postmeta>' +
    '<content:encoded><![CDATA[<p>See <a href="https://source.test/news?a=1&amp;b=2">results</a>.</p>]]></content:encoded></item>').join('');
  const xml = '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><wp:wxr_version>1.2</wp:wxr_version>' + items + '</channel></rss>';
  const chooseFile = (name, contents) => evaluate(`(() => {
    const input = document.querySelector('#blog-import-file');
    input.addEventListener('click', event => {
      event.preventDefault();
      const dt = new DataTransfer();
      dt.items.add(new File([${JSON.stringify(contents)}], ${JSON.stringify(name)}));
      input.files = dt.files;
      input.dispatchEvent(new Event('change'));
    }, {once:true});
    document.querySelector('#blog-import-btn').click();
  })()`);
  assert.equal(await evaluate('document.querySelectorAll("input[type=file]").length'), 1);
  await chooseFile('posts.xml', xml);
  await until('document.querySelector("#blog-import-options").open');
  assert.equal(await evaluate('document.querySelector("#blog-import-name").textContent'), 'posts.xml');
  await click('#blog-import-options input[value="update_existing"]');
  await click('#blog-import-options button[value="cancel"]');
  await wait(100);
  assert.equal(status().queued, 0, 'Cancel leaves the queue empty');
  await chooseFile('posts.xml', xml);
  assert.equal(await evaluate('document.querySelector("#blog-import-options input:checked").value'), 'import');
  await click('#blog-import-options button[value="continue"]');
  await until('document.querySelectorAll("#queue-rows tr").length === 20');
  assert.equal(status().queued, 23);
  assert.equal(worker(), '', 'Worker waits for review');
  await click('[data-queue-action="review"]');
  await until('document.querySelector("#queue-review").open');
  assert.equal(await evaluate('document.querySelector("#queue-seo-title").textContent'), 'Game & stats - BYBET');
  assert.equal(await evaluate('document.querySelector("#queue-description").textContent'), 'Analysis & results');
  assert.equal(await evaluate('document.querySelector("#queue-links a").href'), 'https://source.test/news?a=1&b=2');
  await click('#queue-review button');
  await click('#queue-fallbacks');
  await until('document.querySelectorAll("#queue-rows tr").length === 1');
  await click('[data-queue-action="review"]');
  await until('document.querySelector("#queue-review").open');
  assert.equal(await evaluate('document.querySelector("#queue-review-title").textContent'), 'Post 22');
  assert.equal(await evaluate('document.querySelector("#queue-description").textContent'), 'See results.');
  await click('#queue-review button');
  await click('[data-queue-action="start"]');
  await until('document.querySelector("#queue-summary").textContent.includes("Running") && document.querySelectorAll("#queue-rows tr").length === 20');
  await click('[data-queue-action="pause"]');
  await until('document.querySelector("#queue-summary").textContent.includes("Paused")');
  assert.equal(worker(), '');
  await click('#queue-next');
  await until('document.querySelectorAll("#queue-rows tr").length === 3');
  await send('Page.reload');
  await wait(400);
  await until('document.querySelector("#queue-page")?.textContent.includes("Page 2 of 2")');
  await click('[data-queue-action="resume"]');
  await until('document.querySelector("#queue-summary").textContent.includes("Running")');
  worker();
  await until('document.querySelector("#queue-summary").textContent.includes("1 completed")');
  await send('Target.closeTarget', { targetId: tab }, null);
  const daemon = spawn('php', ['admin/scripts/blog-import-worker.php', '--daemon', '--poll=1'], { env, cwd: root, stdio: 'ignore' });
  try {
    for (let i = 0; i < 30 && status().completed !== 23; i++) await wait(200);
    assert.equal(status().completed, 23);
  } finally {
    if (daemon.exitCode === null) { daemon.kill(); await once(daemon, 'exit'); }
  }
  await openPage('blogs');
  await until('document.querySelector("#queue-summary")?.textContent.includes("23 completed")');
  await chooseFile('posts.xml', xml);
  await until('document.querySelector("#blog-import-options").open');
  await click('#blog-import-options input[value="update_existing"]');
  await click('#blog-import-options button[value="continue"]');
  await until('document.querySelector("#queue-update-info")?.hidden === false');
  assert.match(await evaluate('document.querySelector("#queue-update-count").textContent'), /23 matched/);
  assert.equal(worker(), '', 'Update waits for Start Update');
  await click('[data-queue-action="review"]');
  await until('document.querySelector("#queue-review").open');
  assert.equal(await evaluate('document.querySelector("#queue-current").hidden'), false);
  assert.equal(await evaluate('document.querySelector("#queue-current-seoTitle").textContent'), 'Game & stats - BYBET');
  await click('#queue-review button');
  await send('Page.reload');
  await wait(400);
  await until('document.querySelector("#queue-update-info")?.hidden === false');
  await click('[data-queue-action="start"]');
  await until('document.querySelector("#queue-summary").textContent.includes("Updating")');
  worker('--limit=23');
  await click('[data-queue-action="list"]');
  await until('document.querySelector("#queue-summary").textContent.includes("23 completed")');
  assert.equal(status().completed, 46);
  await chooseFile('draft.json', JSON.stringify({
    id:'json-draft', slug:'json-draft', title:'JSON draft', content:'From a JSON file', status:'draft', category:'Guides',
  }));
  assert.equal(await evaluate('document.querySelector("#blog-import-options").open'), false);
  await until('document.querySelector("#notice").textContent.includes("Imported 1")');
  console.log('Browser import passed. Unified picker, cancel, XML import and update, direct JSON import, CSRF, SEO and link review, filtering, pagination, pause, reload, live polling, closed-tab CLI completion and history verified.');
  await openPage('blog-publish', '?id=post-0');
  await send('Emulation.setDeviceMetricsOverride', {width:1440, height:1000, deviceScaleFactor:1, mobile:false});
  await until('document.querySelector("#notice")?.textContent.includes("loaded for editing")');
  await evaluate(`
    window.editTable = value => {
      document.querySelector('#tab-markdown').click();
      const field = document.querySelector('#blog-content');
      field.value = value;
      field.dispatchEvent(new Event('input', {bubbles:true}));
      document.querySelector('#tab-write').click();
    };
    window.cells = () => document.querySelectorAll('#wysiwyg-editor .editor-table-cell');
    window.selectCell = index => {
      cells()[index].focus();
      getSelection().selectAllChildren(cells()[index]);
    };
    window.pasteHtml = (target, html) => {
      const clip = new DataTransfer();
      clip.setData('text/html', html);
      target.dispatchEvent(new ClipboardEvent('paste',{clipboardData:clip,bubbles:true,cancelable:true}));
    };
    editTable('Intro');
    const editor = document.querySelector('#wysiwyg-editor');
    editor.focus();
    getSelection().collapse(editor.querySelector('p').firstChild, 5);
    pasteHtml(editor, '<table><tr><th>Title</th></tr><tr><td><a href="/guide/"><span style="font-weight:700">Read <i>this</i> guide</span></a></td></tr></table>');
  `);
  assert.equal(await evaluate('cells()[1].querySelector("a strong em")?.textContent'), 'this');
  assert.match(await evaluate('document.querySelector("#blog-content").value'), /^Intro\n\n:::table\nheadings: true/);
  await evaluate(`
    editTable('Intro\\n\\n:::table\\nheadings: true\\n| Team stats | Score |\\n| A & B | 42 |\\n:::\\n\\nAfter');
  `);
  const command = name => click('[data-command="' + name + '"]');
  const shortcut = key => send('Input.dispatchKeyEvent', {type:'keyDown', modifiers:2, key, code:'Key'+key.toUpperCase(), windowsVirtualKeyCode:key.toUpperCase().charCodeAt(0)});
  const {left, right, y} = await evaluate(`(async () => {
    const cell = cells()[0];
    cell.scrollIntoView({block:'center',behavior:'instant'});
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    const range = document.createRange();
    range.setStart(cell.firstChild,0);
    range.setEnd(cell.firstChild,4);
    const rect = range.getBoundingClientRect();
    return {left:rect.left+1, right:rect.right-1, y:rect.top+rect.height/2};
  })()`);
  const mouse = (type, x) => send('Input.dispatchMouseEvent', {type, x, y, button:'left',buttons:type==='mouseReleased'?0:1,clickCount:1});
  await mouse('mousePressed', left);
  await mouse('mouseMoved', right);
  await mouse('mouseReleased', right);
  assert.equal(await evaluate('getSelection().toString()'), 'Team', 'Mouse selection inside a draggable table');
  await command('bold');
  assert.equal(await evaluate('cells()[0].querySelector("b,strong")?.textContent'), 'Team');
  await evaluate('selectCell(1)');
  await shortcut('b');
  await command('italic');
  assert.equal(await evaluate('cells()[1].querySelector("b i, i b, strong em, em strong")?.textContent'), 'Score');
  await command('clear');
  assert.equal(await evaluate('cells()[1].innerHTML'), 'Score');
  await evaluate('selectCell(3)');
  await shortcut('i');
  assert.equal(await evaluate('cells()[3].querySelector("i,em")?.textContent'), '42');
  await evaluate('selectCell(2)');
  await command('bold');
  await evaluate('selectCell(2)');
  await shortcut('k');
  await until('document.activeElement.id === "link-url-input"');
  assert.equal(await evaluate('document.querySelector("#link-text-input").value'), 'A & B');
  await evaluate('document.querySelector("#link-url-input").value="/scores/"; document.querySelector("#link-nofollow-input").checked=true');
  await click('#apply-link-btn');
  assert.equal(await evaluate('cells()[2].querySelector("a b,a strong")?.textContent'), 'A & B');
  await evaluate('cells()[2].focus()');
  await shortcut('a');
  await command('link');
  await until('document.activeElement.id === "link-url-input"');
  assert.equal(await evaluate('document.querySelector("#link-url-input").value'), '/scores/');
  await evaluate('document.querySelector("#link-url-input").value="https://scores.test/?a=1&b=2"');
  await click('#apply-link-btn');
  assert.equal(await evaluate('cells()[2].querySelectorAll("a").length'), 1);
  await click('[data-table-add-row]');
  await click('[data-table-add-col]');
  await click('[data-table-toggle-headings]');
  await click('[data-table-toggle-headings]');
  assert.equal(await evaluate('cells().length'), 9);
  await evaluate('selectCell(7)');
  await shortcut('b');
  await send('Input.insertText', {text:'Final'});
  await evaluate(`selectCell(8);
    pasteHtml(cells()[8], '<a href="/guide/"><em>Stats | picks</em></a> <a href="javascript:void(0)">unsafe</a>');`);
  assert.equal(await evaluate('cells()[8].querySelector("a")?.textContent'), 'Stats | picks');
  assert.equal(await evaluate('cells()[8].querySelectorAll("a").length'), 1);
  const storedTable = await evaluate('document.querySelector("#blog-content").value');
  assert.match(storedTable, /\|\s*\*\*Team\*\*/);
  assert.match(storedTable, /\[\*\*A & B\*\*\]\(https:\/\/scores.test\/\?a=1&b=2\)\{nofollow\}/);
  assert.match(storedTable, /\*42\*/);
  assert.match(storedTable, /\*\*Final\*\*/);
  assert.match(storedTable, /Stats \\\| picks/);
  await click('#tab-preview');
  assert.equal(await evaluate('document.querySelector("#markdown-preview td a strong")?.textContent'), 'A & B');
  assert.equal(await evaluate('document.querySelectorAll("#markdown-preview .editor-table [contenteditable],#markdown-preview .editor-table-actions").length'), 0);
  await click('#tab-write');
  await click('#save-draft-btn');
  await until('document.querySelector("#notice").textContent.includes("Draft saved")');
  await send('Page.reload');
  await wait(400);
  await until('document.querySelector("#notice")?.textContent.includes("loaded for editing")');
  assert.equal(await evaluate('document.querySelectorAll("#wysiwyg-editor .editor-table-cell").length'), 9);
  assert.equal(await evaluate('document.querySelectorAll("#wysiwyg-editor .editor-table-cell")[7].querySelector("strong")?.textContent'), 'Final');
  assert.equal(await evaluate('document.querySelector("#wysiwyg-editor td a strong")?.textContent'), 'A & B');
  assert.equal(await evaluate('document.querySelector("#wysiwyg-editor td a")?.getAttribute("href")'), 'https://scores.test/?a=1&b=2');
  assert.equal(await evaluate('document.querySelector("#wysiwyg-editor td a")?.relList.contains("nofollow")'), true);
  assert.equal(await evaluate('document.querySelector("#wysiwyg-editor td a em")?.textContent'), 'Stats | picks');
  console.log('Table editor passed. Toolbar, shortcuts, paste, preview, save and reload verified.');
})().catch((error) => { console.error(error); process.exitCode = 1; }).finally(async () => {
  clearTimeout(timer);
  if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit'); }
  server?.kill();
  fs.rmSync(temp, { recursive: true, force: true, maxRetries: 3 });
});
