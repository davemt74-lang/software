// Exercise an actual sidebar poll during the interval between beforeunload and pagehide.
// VP3_REPLY_WEBKIT=1 node tests/page-navigation-v1.mjs
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';

const { chromium, webkit } = createRequire(import.meta.url)(process.env.VP3_PLAYWRIGHT_MODULE || 'playwright');
const useWebKit = !!process.env.VP3_REPLY_WEBKIT;
const scripts = new Map(['page-navigation-v1.js', 'chat-sidebar-unread-v1.js'].map(file =>
  ['/' + file, readFileSync(new URL('../' + file, import.meta.url))]));
let reads = 0;
const server = createServer((request, response) => {
  const path = new URL(request.url, 'http://localhost').pathname;
  if (scripts.has(path)) {
    response.setHeader('Content-Type', 'text/javascript');
    return response.end(scripts.get(path));
  }
  if (path === '/sidebar') {
    response.setHeader('Content-Type', 'application/json');
    return response.end(JSON.stringify({ok:true, owner_user_id:1, conversations:[
      {conversation_id:8, agent_id:0, phone_count:++reads, agent_count:0}
    ]}));
  }
  response.setHeader('Content-Type', 'text/html');
  if (path === '/next') {
    // Keep the old page alive long enough for a scheduled poll to fire.
    return setTimeout(() => response.end('<title>Next</title>'), 300);
  }
  response.end(`<!doctype html><title>Chat</title>
    <div id="chatHistory"><button class="chat-history-item" data-main-feed data-conversation-id="8">Main</button></div>
    <script>window.VP3_CHAT_SIDEBAR_UNREAD_V1={owner_id:1,binding:'fixture',endpoint:'/sidebar'};</script>
    <script src="/page-navigation-v1.js"></script><script src="/chat-sidebar-unread-v1.js"></script>`);
});
const browser = await (useWebKit ? webkit.launch() : chromium.launch({
  executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH
}));
try {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const origin = 'http://127.0.0.1:' + server.address().port;
  const page = await browser.newPage();
  const errors = [];
  let fired = false;
  page.on('pageerror', error => errors.push(error.message));
  page.on('console', message => { if (message.text() === 'poll tick') fired = true; });
  await page.goto(origin);
  const badge = page.locator('[data-count-kind="phone_count"]');
  await badge.waitFor();
  const leaving = () => page.evaluate(() => window.VP3PageLeavingV1());
  const refresh = () => page.evaluate(() => window.VP3ChatSidebarUnreadV1.refresh());
  assert.equal(await leaving(), false);
  await page.evaluate(() => window.dispatchEvent(new Event('beforeunload')));
  assert.equal(await leaving(), true);
  const first = reads;
  await refresh();
  assert.equal(reads, first, 'No background request during navigation');
  // A canceled navigation can leave the document visible without a pageshow.
  await page.locator('button').click();
  assert.equal(await leaving(), false);
  await refresh();
  assert.ok(reads > first, 'Sidebar recovered after staying on the page');
  await page.evaluate(() => {
    window.dispatchEvent(new PageTransitionEvent('pagehide', {persisted:true}));
    window.dispatchEvent(new Event('focus'));
  });
  assert.equal(await leaving(), true);
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted:true})));
  assert.equal(await leaving(), false);
  const parked = reads;
  await page.waitForFunction(n => Number(document.querySelector('[data-count-kind]').textContent.split(' ')[1]) > n, parked);
  await page.evaluate(() => window.addEventListener('beforeunload', () => {
    setTimeout(() => {
      console.log('poll tick');
      void window.VP3ChatSidebarUnreadV1.refresh();
    }, 20);
  }, {once:true}));
  const before = reads;
  await page.goto(origin + '/next');
  assert.equal(await page.title(), 'Next');
  if (useWebKit) assert.ok(fired, 'The outgoing WebKit document ran the scheduled poll');
  assert.deepEqual(errors, []);
  assert.equal(reads, before, 'No sidebar poll reached the server from the outgoing page');
  console.log('PASS', useWebKit ? 'WebKit' : 'Chromium', 'sidebar navigation, canceled departure and page restoration');
} finally {
  await browser.close();
  server.close();
}
