import { execFileSync } from 'node:child_process';
import { cpSync, mkdirSync, readdirSync, symlinkSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import path from 'node:path';

export async function localPort() {
  const listener = createServer();
  await new Promise((resolve, reject) => listener.once('error', reject).listen(0, '127.0.0.1', resolve));
  const { port } = listener.address();
  await new Promise(resolve => listener.close(resolve));
  return port;
}

export function preparePhoneSite(repo, site, sessions, php) {
  mkdirSync(site);
  mkdirSync(sessions);
  for (const folder of ['includes', 'api', 'contracts']) cpSync(path.join(repo, folder), path.join(site, folder), { recursive: true });
  for (const folder of ['assets', 'images']) symlinkSync(path.join(repo, folder), path.join(site, folder), 'dir');
  for (const entry of readdirSync(repo, { withFileTypes: true })) {
    if (entry.isFile() && entry.name !== 'config.php' && (entry.name === 'phone-offline-shopping.html' || /\.(php|css|js|webmanifest)$/.test(entry.name))) {
      cpSync(path.join(repo, entry.name), path.join(site, entry.name));
    }
  }
  mkdirSync(path.join(site, 'private'));
  mkdirSync(path.join(site, 'uploads'));
  writeFileSync(path.join(site, 'config.php'), "<?php return ['db'=>['dsn'=>'sqlite:'.dirname(__DIR__).'/data.sqlite'],'site'=>['name'=>'VP3 Test','base_path'=>'']];");
  writeFileSync(path.join(site, 'health.txt'), 'ready');
  const fixture = path.join(repo, 'tests/phone-tracking-e2e-fixture.php');
  return JSON.parse(execFileSync(php, ['-d', 'session.save_path=' + sessions, fixture, site], { encoding: 'utf8' }));
}

// WebKit can report a canceled, same-origin fetch as an access-control error
// during navigation. Finish active API reads before a deliberate test reload.
// Page errors and actual network failures remain visible to each suite.
export function watchPhoneApi(page, endpoint = '/api/phone-location-v1.php') {
  const pending = new Set();
  page.on('request', request => {
    const path = new URL(request.url()).pathname;
    if (endpoint ? path === endpoint : path.includes('/api/') && ['xhr', 'fetch'].includes(request.resourceType())) pending.add(request);
  });
  // Some Chat integrations return a disabled response in the isolated site.
  // Chromium may never signal body completion if the caller skips that body.
  page.on('response', response => {
    if (!response.ok()) pending.delete(response.request());
  });
  for (const event of ['requestfinished', 'requestfailed']) page.on(event, request => pending.delete(request));
  return async () => {
    const deadline = Date.now() + 10000;
    do {
      await new Promise(resolve => setTimeout(resolve, 60));
      if (pending.size && Date.now() > deadline) {
        const paths = [...pending].map(request => new URL(request.url()).pathname);
        throw Error('API requests still pending before navigation ' + paths.join(', '));
      }
    } while (pending.size);
  };
}
