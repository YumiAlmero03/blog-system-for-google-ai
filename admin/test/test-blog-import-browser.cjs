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
async function openPage(page) {
  const { targetId } = await send('Target.createTarget', { url: base + '/admin/' + page + '.php' }, null);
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
    'if(preg_match("~^/admin/(login|login-handler|blogs|blog-list|blog-import)\\\\.php$~D",$p)) {$_SERVER["SCRIPT_NAME"]=$p; require getcwd().$p;}' +
    'elseif (in_array($p,["/admin/blog-import.js","/admin/tag-multiselect.js","/admin/tag-multiselect.css","/admin/style.css"])) {' +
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
    '</wp:post_id><wp:post_type>post</wp:post_type><wp:status>draft</wp:status><content:encoded>Content</content:encoded></item>').join('');
  const xml = '<rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><wp:wxr_version>1.2</wp:wxr_version>' + items + '</channel></rss>';
  await evaluate('const file=document.querySelector("#blog-import-file"), dt=new DataTransfer(); dt.items.add(new File([' +
    JSON.stringify(xml) + '],"posts.xml"));file.files=dt.files;file.dispatchEvent(new Event("change"))');
  await until('document.querySelectorAll("#queue-rows tr").length === 20');
  assert.equal(status().queued, 23);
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
  console.log('Browser import passed. CSRF, pagination, pause, reload, live polling, closed-tab CLI completion and history verified.');
})().catch((error) => { console.error(error); process.exitCode = 1; }).finally(async () => {
  clearTimeout(timer);
  if (browser && browser.exitCode === null) { browser.kill(); await once(browser, 'exit'); }
  server?.kill();
  fs.rmSync(temp, { recursive: true, force: true, maxRetries: 3 });
});
