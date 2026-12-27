import { cpSync, existsSync, mkdtempSync, mkdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, extname } from 'node:path';
import net from 'node:net';

const root = process.argv[2] || join(import.meta.dir, '..', '..');
const chromePath = process.env.CHROME || '/usr/bin/google-chrome';
const temp = mkdtempSync(join(tmpdir(), 'farm-sw-check-'));
const doc = join(temp, 'site');
const profile = join(temp, 'profile');
mkdirSync(doc, { recursive: true });
mkdirSync(profile, { recursive: true });

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const freePort = () => new Promise((resolve, reject) => {
  const server = net.createServer();
  server.on('error', reject);
  server.listen(0, '127.0.0.1', () => {
    const port = server.address().port;
    server.close(() => resolve(port));
  });
});

function copyApp() {
  for (const dir of ['assets', 'icons', 'vendor']) cpSync(join(root, dir), join(doc, dir), { recursive: true, dereference: true });
  cpSync(join(root, 'sw.js'), join(doc, 'sw.js'));
  cpSync(join(root, 'manifest.webmanifest'), join(doc, 'manifest.webmanifest'));
  for (const file of ['farm-editor.js', 'farm-editor.css']) {
    const from = join(root, 'dist', file);
    if (existsSync(from)) cpSync(from, join(doc, file));
  }
}

const originalSw = await Bun.file(join(root, 'sw.js')).text();
const shellBlock = originalSw.match(/const SHELL = \[([\s\S]*?)\];/)?.[1] || '';
const shellPaths = [...shellBlock.matchAll(/['"]([^'"]+)['"]/g)]
  .map((match) => new URL(match[1], 'http://check.local/').pathname);
const requiredShell = [
  '/index.html', '/assets/editor.js', '/assets/eid.js',
  '/vendor/aurora-toasts/auroratoasts.mjs', '/vendor/aurora-toasts/auroratoasts.js',
  '/vendor/aurora-toasts/auroratoasts.css', '/farm-editor.js', '/farm-editor.css',
];
const expectedShell = [...new Set([...shellPaths, ...requiredShell])];
let build = 'BUILD_ONE';
let swRevision = '';
let mutations = [];

const indexHtml = () => `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="sw-build" content="${build}">
<title>SW check</title>
<link rel="stylesheet" href="assets/style.css">
<link rel="stylesheet" href="vendor/aurorabox.min.css">
<style>html,body{height:100%;margin:0}#farm{height:800px}</style>
</head>
<body data-theme="light">
<div id="farm" data-farm-editor data-api="api.php" data-icons="icons" data-farm-name="SW farm" data-storage-key="check-sw"></div>
<script src="vendor/aurorabox.min.js"></script>
<script type="module">
import { createFarmEditor } from './assets/editor.js';
window.__swEditor = createFarmEditor(document.getElementById('farm'), {});
</script>
</body>
</html>`;

const points = [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751], [-37.651, 144.75]];
async function apiResponse(request, url) {
  if (url.pathname !== '/api.php') return null;
  const resource = url.searchParams.get('resource') || '';
  if (request.method === 'PATCH' && resource === 'livestock') {
    const id = Number(url.searchParams.get('id')) || 1;
    const body = await request.json().catch(() => ({}));
    mutations.push({ resource, id, body });
    return new Response(JSON.stringify({
      id, farm_id: 1, eid: 'SW-1', name: body.name || 'Daisy', species: 'Cattle', sex: 'female',
      dob: '', weight_kg: 450, health: 'healthy', health_notes: '', area_id: 1,
      lat: -37.6505, lng: 144.7505, version: 2, ...body,
    }), { headers: { 'Content-Type': 'application/json; charset=utf-8' } });
  }
  let data = [];
  if (resource === 'farms') {
    data = [{
      id: 1, name: 'SW check farm', area_unit: 'sqm', distance_unit: 'm',
      label_mode: 'hover', label_names_only: false, layer_labels: [], version: 1, created_at: '',
    }];
  } else if (resource === 'features') {
    data = [{
      id: 1, farm_id: 1, name: 'North paddock', category: 'pasture', geometry_type: 'polygon',
      crop_type: '', planted_on: '', harvest_on: '', fence_type: 'Electric', asset_type: '',
      irrigation_type: '', water_supply_type: '', color: '#8a9a5b', notes: '', points,
      area_sqm: 1200, length_m: 0, svg: '', gates: [], version: 1, created_at: '', updated_at: '',
    }];
  } else if (resource === 'livestock') {
    data = [{
      id: 1, farm_id: 1, eid: 'SW-1', name: 'Daisy', species: 'Cattle', sex: 'female', dob: '',
      weight_kg: 450, health: 'healthy', health_notes: '', area_id: 1, lat: -37.6505,
      lng: 144.7505, version: 1,
    }];
  } else if (resource === 'trash') {
    data = { features: [], animals: [] };
  }
  return new Response(JSON.stringify(data), {
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
  });
}

const mime = {
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.html': 'text/html; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.webmanifest': 'application/manifest+json; charset=utf-8',
};

let currentUrl = '';
let server = null;
async function startServer(port) {
  const handler = async (request) => {
    const url = new URL(request.url);
    currentUrl = request.url;
    if (url.pathname === '/api.php') return await apiResponse(request, url);
    if (url.pathname === '/' || url.pathname === '/index.html' || url.pathname === '/index.php') {
      return new Response(indexHtml(), { headers: { 'Content-Type': mime['.html'] } });
    }
    if (url.pathname === '/sw.js') {
      const text = originalSw + (swRevision ? `\n// sw check revision ${swRevision}\n` : '');
      return new Response(text, { headers: { 'Content-Type': mime['.js'], 'Cache-Control': 'no-cache' } });
    }
    const file = Bun.file(join(doc, url.pathname));
    if (!(await file.exists())) return new Response('Not found', { status: 404 });
    const type = mime[extname(url.pathname)] || 'application/octet-stream';
    return new Response(file, { headers: { 'Content-Type': type } });
  };
  server = Bun.serve({ hostname: '127.0.0.1', port, fetch: handler });
  for (let index = 0; index < 50; index += 1) {
    try {
      const response = await fetch(`http://127.0.0.1:${port}/api.php?resource=farms`);
      if (response.ok) return;
    } catch { /* wait for the port */ }
    await wait(50);
  }
  throw new Error('The test server did not start.');
}
async function stopServer() {
  if (!server) return;
  server.stop(true);
  server = null;
  await wait(100);
}

class CDP {
  constructor(url) {
    this.ws = new WebSocket(url);
    this.nextId = 1;
    this.pending = new Map();
    this.listeners = new Map();
    this.ready = new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve);
      this.ws.addEventListener('error', reject);
    });
    this.ws.addEventListener('message', (event) => {
      const message = JSON.parse(String(event.data));
      if (message.id && this.pending.has(message.id)) {
        const { resolve, reject } = this.pending.get(message.id);
        this.pending.delete(message.id);
        if (message.error) reject(new Error(message.error.message || 'CDP error'));
        else resolve(message.result);
        return;
      }
      const list = this.listeners.get(message.method) || [];
      for (const fn of [...list]) fn(message.params);
    });
  }
  async send(method, params = {}) {
    await this.ready;
    const id = this.nextId++;
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }
  on(method, fn) {
    if (!this.listeners.has(method)) this.listeners.set(method, new Set());
    this.listeners.get(method).add(fn);
    return () => this.listeners.get(method)?.delete(fn);
  }
  close() { this.ws.close(); }
}

async function connectChrome(debugPort) {
  let target = null;
  for (let index = 0; index < 100; index += 1) {
    try {
      const response = await fetch(`http://127.0.0.1:${debugPort}/json/list`);
      const list = await response.json();
      target = list.find((item) => item.type === 'page');
      if (target) break;
    } catch { /* wait for Chrome */ }
    await wait(100);
  }
  if (!target) throw new Error('Chrome DevTools endpoint did not start.');
  const cdp = new CDP(target.webSocketDebuggerUrl);
  await cdp.ready;
  await cdp.send('Page.enable');
  await cdp.send('Runtime.enable');
  return cdp;
}

async function navigate(cdp, url) {
  let loaded = false;
  let resolveLoad;
  const loadPromise = new Promise((resolve) => { resolveLoad = resolve; });
  const off = cdp.on('Page.loadEventFired', () => { loaded = true; resolveLoad(); });
  const result = await cdp.send('Page.navigate', { url });
  if (!result.errorText) await Promise.race([loadPromise, wait(12000)]);
  off();
  await wait(200);
  return { loaded, ...result };
}

async function evaluate(cdp, expression) {
  const result = await cdp.send('Runtime.evaluate', {
    expression, awaitPromise: true, returnByValue: true,
  });
  if (result.exceptionDetails) {
    throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text || 'page error');
  }
  return result.result?.value;
}

const inspectArgs = (seedOld, expectUpdate) => `(${async function inspect(seedOld, expectUpdate, expectedShell) {
  const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  const result = {
    build: document.querySelector('meta[name="sw-build"]')?.content || '',
    controlled: false, active: false, shellKeys: [], cachedBuild: '', cachedEditor: false,
    missingShell: [], appReady: false, oldCachePresent: false, errors: [],
  };
  window.addEventListener('error', (event) => result.errors.push(event.message));
  window.addEventListener('unhandledrejection', (event) => result.errors.push(event.reason?.message || String(event.reason)));
  const shellName = 'aurora-map-shell-v4';
  const oldName = 'aurora-map-shell-v3';
  const readCache = async () => {
    const keys = await caches.keys();
    const cache = await caches.open(shellName);
    const requests = await cache.keys();
    const paths = requests.map((request) => new URL(request.url).pathname);
    let match = await cache.match('/index.html');
    if (!match) match = await cache.match('/');
    const text = match ? await match.text() : '';
    return {
      keys, paths,
      build: (text.match(/name="sw-build" content="(BUILD_[A-Z]+)"/) || [])[1] || '',
      editor: paths.includes('/assets/editor.js'),
    };
  };
  try {
    if ('serviceWorker' in navigator) {
      const ready = await Promise.race([navigator.serviceWorker.ready, wait(10000).then(() => null)]);
      result.active = Boolean(ready?.active);
      const start = Date.now();
      while (Date.now() - start < 4000 && !navigator.serviceWorker.controller) await wait(50);
      result.controlled = Boolean(navigator.serviceWorker.controller);
      if (result.active && seedOld) {
        const old = await caches.open(oldName);
        await old.put('/old-shell.txt', new Response('old shell'));
      }
      for (let index = 0; index < 100; index += 1) {
        const info = await readCache();
        if (info.paths.includes('/index.html') && info.editor) break;
        await wait(100);
      }
      if (result.active && expectUpdate) {
        const registration = await navigator.serviceWorker.getRegistration();
        if (registration) await registration.update();
        for (let index = 0; index < 120; index += 1) {
          const info = await readCache();
          if (!info.keys.includes(oldName) && info.build === 'BUILD_TWO') break;
          await wait(150);
        }
      }
      const info = await readCache();
      result.shellKeys = info.keys;
      result.oldCachePresent = info.keys.includes(oldName);
      result.cachedBuild = info.build;
      result.cachedEditor = info.editor;
      result.missingShell = expectedShell.filter((path) => !info.paths.includes(path));
    }
  } catch (error) {
    result.errors.push(error?.message || String(error));
  }
  for (let index = 0; index < 100; index += 1) {
    if (document.querySelector('[data-feature-row="1"]') && document.querySelector('[data-el="canvas"]')) break;
    await wait(100);
  }
  result.appReady = Boolean(document.querySelector('[data-feature-row="1"]') && document.querySelector('[data-el="canvas"]'));
  return result;
}})(${seedOld}, ${expectUpdate}, ${JSON.stringify(expectedShell)})`;

const checks = [];
const check = (name, ok, detail = '') => checks.push({ name, ok: Boolean(ok), detail });

let chrome = null;
let cdp = null;
let debugPort = null;
let httpPort = null;
let exitCode = 0;
try {
  copyApp();
  httpPort = await freePort();
  debugPort = await freePort();
  const url = `http://127.0.0.1:${httpPort}/index.html`;
  build = 'BUILD_ONE';
  swRevision = '';
  await startServer(httpPort);
  chrome = Bun.spawn([
    chromePath, '--headless=new', '--no-sandbox', '--disable-gpu', '--no-first-run',
    '--disable-extensions', '--disable-background-networking', '--remote-allow-origins=*',
    `--user-data-dir=${profile}`, `--remote-debugging-port=${debugPort}`,
    '--window-size=1200,800', 'about:blank',
  ], { stdout: 'ignore', stderr: 'ignore' });
  cdp = await connectChrome(debugPort);

  const navOne = await navigate(cdp, url);
  if (navOne.errorText) console.error('Online build one navigation:', navOne.errorText);
  const one = await evaluate(cdp, inspectArgs(true, false));
  check('the real app boots online through the service worker',
    navOne.loaded && one.appReady && one.active && one.controlled
      && one.build === 'BUILD_ONE' && one.cachedBuild === 'BUILD_ONE'
      && one.cachedEditor && one.missingShell.length === 0 && one.errors.length === 0,
    JSON.stringify({ navOne, one }));
  check('the first install caches the app shell and keeps a seeded old cache for the update test',
    one.shellKeys.includes('aurora-map-shell-v4') && one.oldCachePresent
      && one.missingShell.length === 0,
    JSON.stringify({ keys: one.shellKeys, old: one.oldCachePresent, missing: one.missingShell }));

  await stopServer();
  const offOne = await navigate(cdp, url);
  const offlineOne = offOne.errorText ? { appReady: false, errors: [offOne.errorText] } : await evaluate(cdp, inspectArgs(false, false));
  check('the app starts offline from the saved service worker cache with no server',
    !offOne.errorText && offlineOne.appReady && offlineOne.build === 'BUILD_ONE'
      && offlineOne.cachedBuild === 'BUILD_ONE' && offlineOne.cachedEditor
      && offlineOne.missingShell.length === 0 && offlineOne.errors.length === 0,
    JSON.stringify({ nav: offOne, result: offlineOne }));

  build = 'BUILD_TWO';
  swRevision = 'two';
  await startServer(httpPort);
  const navTwo = await navigate(cdp, url);
  if (navTwo.errorText) console.error('Online build two navigation:', navTwo.errorText);
  const two = await evaluate(cdp, inspectArgs(false, true));
  check('a new build updates the service worker shell cache and removes the old cache',
    navTwo.loaded && two.build === 'BUILD_TWO' && two.cachedBuild === 'BUILD_TWO'
      && two.cachedEditor && two.shellKeys.includes('aurora-map-shell-v4')
      && !two.shellKeys.includes('aurora-map-shell-v3')
      && two.missingShell.length === 0 && two.errors.length === 0,
    JSON.stringify({ nav: navTwo, result: two }));

  await stopServer();
  const offTwo = await navigate(cdp, url);
  const offlineTwo = offTwo.errorText ? { appReady: false, errors: [offTwo.errorText] } : await evaluate(cdp, inspectArgs(false, false));
  check('the updated build starts offline from the refreshed cache after the server stops',
    !offTwo.errorText && offlineTwo.appReady && offlineTwo.build === 'BUILD_TWO'
      && offlineTwo.cachedBuild === 'BUILD_TWO' && offlineTwo.cachedEditor
      && !offlineTwo.shellKeys.includes('aurora-map-shell-v2')
      && offlineTwo.missingShell.length === 0 && offlineTwo.errors.length === 0,
    JSON.stringify({ nav: offTwo, result: offlineTwo }));

  /* Background sync: a service worker flushes the queue when no window is open. */
  await startServer(httpPort);
  mutations = [];
  const navThree = await navigate(cdp, url);
  if (navThree.errorText) console.error('Online build three navigation:', navThree.errorText);
  await evaluate(cdp, inspectArgs(false, false));
  await evaluate(cdp, `(${async function seedQueue(apiUrl) {
    const open = () => new Promise((resolve, reject) => {
      const request = indexedDB.open('aurora-maps-offline', 1);
      request.onupgradeneeded = () => {
        if (!request.result.objectStoreNames.contains('kv')) {
          request.result.createObjectStore('kv', { keyPath: 'key' });
        }
      };
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    const put = async (key, value) => {
      const db = await open();
      await new Promise((resolve, reject) => {
        const tx = db.transaction('kv', 'readwrite');
        tx.objectStore('kv').put({ key, value: JSON.stringify(value) });
        tx.oncomplete = resolve;
        tx.onerror = () => reject(tx.error);
      });
    };
    await put('check-sw-offline-sync-config', {
      storageKey: 'check-sw', farmId: 1, apiUrl, csrf: '', shareToken: '',
    });
    await put('check-sw-offline-queue', {
      farmId: 1,
      items: [{
        opId: 'sw-bg-1', resource: 'livestock', method: 'PATCH', id: 1, params: {},
        body: { name: 'Background edited', base_version: 1 }, state: 'pending', error: '',
      }],
    });
  }})(${JSON.stringify(`http://127.0.0.1:${httpPort}/api.php`)})`);
  await cdp.send('ServiceWorker.enable');
  let registrations = [];
  const stopRegistrations = cdp.on('ServiceWorker.workerRegistrationUpdated', (params) => {
    if (Array.isArray(params?.registrations)) registrations = params.registrations;
  });
  await wait(300);
  const origin = `http://127.0.0.1:${httpPort}`;
  let registration = registrations.find((item) => item.scopeURL?.startsWith(origin));
  if (!registration) {
    await cdp.send('ServiceWorker.stopAllWorkers').catch(() => {});
    await wait(300);
    registration = registrations.find((item) => item.scopeURL?.startsWith(origin));
  }
  await navigate(cdp, 'about:blank');
  let syncError = '';
  if (registration) {
    try {
      await cdp.send('ServiceWorker.dispatchSyncEvent', {
        origin, registrationId: registration.registrationId, tag: 'farm-offline-sync', lastChance: false,
      });
    } catch (error) { syncError = error?.message || String(error); }
  } else {
    syncError = 'No service worker registration was found.';
  }
  for (let index = 0; index < 60 && !mutations.length; index += 1) await wait(100);
  stopRegistrations();
  const backgroundPatch = mutations.find((item) => item.resource === 'livestock'
    && item.id === 1 && item.body?.name === 'Background edited');
  check(
    'a background sync event sends the saved queue with no window open',
    !syncError && Boolean(backgroundPatch),
    JSON.stringify({ syncError, registration: registration?.registrationId || '', mutations }),
  );
  await navigate(cdp, url);
  await evaluate(cdp, inspectArgs(false, false));
  const queueAfterBackground = await evaluate(cdp, `(${async function readQueue() {
    const db = await new Promise((resolve, reject) => {
      const request = indexedDB.open('aurora-maps-offline', 1);
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    const value = await new Promise((resolve) => {
      const get = db.transaction('kv', 'readonly').objectStore('kv').get('check-sw-offline-queue');
      get.onsuccess = () => resolve(get.result ? get.result.value : '');
      get.onerror = () => resolve('');
    });
    try { return JSON.parse(value || '{}').items?.length ?? -1; } catch { return -2; }
  }})()`);
  check(
    'the worker removes the synced change from the stored queue',
    queueAfterBackground === 0,
    JSON.stringify({ queueAfterBackground, mutations }),
  );

  /* Encrypted queue: the worker decrypts the saved queue, sends it and writes it back encrypted. */
  mutations = [];
  await navigate(cdp, url);
  await evaluate(cdp, inspectArgs(false, false));
  await evaluate(cdp, `(${async function seedEncryptedQueue(apiUrl) {
    const open = () => new Promise((resolve, reject) => {
      const request = indexedDB.open('aurora-maps-offline', 1);
      request.onupgradeneeded = () => {
        if (!request.result.objectStoreNames.contains('kv')) {
          request.result.createObjectStore('kv', { keyPath: 'key' });
        }
      };
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    const db = await open();
    const putRow = (key, value) => new Promise((resolve, reject) => {
      const tx = db.transaction('kv', 'readwrite');
      tx.objectStore('kv').put({ key, value });
      tx.oncomplete = resolve;
      tx.onerror = () => reject(tx.error);
    });
    const base64 = (bytes) => {
      let text = '';
      for (const byte of bytes) text += String.fromCharCode(byte);
      return btoa(text);
    };
    const key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const queue = JSON.stringify({
      farmId: 1,
      items: [{
        opId: 'sw-bg-enc', resource: 'livestock', method: 'PATCH', id: 1, params: {},
        body: { name: 'Encrypted background edited', base_version: 1 }, state: 'pending', error: '',
      }],
    });
    const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode(queue));
    const envelope = JSON.stringify({ __auroraEnc: 1, iv: base64(iv), data: base64(new Uint8Array(cipher)) });
    await putRow('__aurora-offline-key__', key);
    await putRow('check-sw-offline-sync-config', JSON.stringify({
      storageKey: 'check-sw', farmId: 1, apiUrl, csrf: '', shareToken: '',
    }));
    await putRow('check-sw-offline-queue', envelope);
  }})(${JSON.stringify(`http://127.0.0.1:${httpPort}/api.php`)})`);
  await navigate(cdp, 'about:blank');
  let encryptedSyncError = '';
  try {
    await cdp.send('ServiceWorker.dispatchSyncEvent', {
      origin, registrationId: registration.registrationId, tag: 'farm-offline-sync', lastChance: false,
    });
  } catch (error) { encryptedSyncError = error?.message || String(error); }
  for (let index = 0; index < 60 && !mutations.length; index += 1) await wait(100);
  const encryptedPatch = mutations.find((item) => item.resource === 'livestock'
    && item.id === 1 && item.body?.name === 'Encrypted background edited');
  check(
    'a background sync event decrypts and sends an encrypted saved queue',
    !encryptedSyncError && Boolean(encryptedPatch),
    JSON.stringify({ encryptedSyncError, mutations }),
  );
  await navigate(cdp, url);
  await evaluate(cdp, inspectArgs(false, false));
  const encryptedQueueAfter = await evaluate(cdp, `(${async function readEncryptedQueue() {
    const db = await new Promise((resolve, reject) => {
      const request = indexedDB.open('aurora-maps-offline', 1);
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
    const row = (key) => new Promise((resolve) => {
      const get = db.transaction('kv', 'readonly').objectStore('kv').get(key);
      get.onsuccess = () => resolve(get.result ? get.result.value : null);
      get.onerror = () => resolve(null);
    });
    const raw = String(await row('check-sw-offline-queue') || '');
    const key = await row('__aurora-offline-key__');
    const base64 = (text) => Uint8Array.from(atob(String(text || '')), (ch) => ch.charCodeAt(0));
    try {
      const envelope = JSON.parse(raw);
      const plain = await crypto.subtle.decrypt(
        { name: 'AES-GCM', iv: base64(envelope.iv) }, key, base64(envelope.data));
      return { encrypted: raw.includes('__auroraEnc'), items: JSON.parse(new TextDecoder().decode(plain)).items?.length };
    } catch {
      return { encrypted: raw.includes('__auroraEnc'), items: -1 };
    }
  }})()`);
  check(
    'the worker writes the encrypted queue back with the synced change removed',
    encryptedQueueAfter.encrypted === true && encryptedQueueAfter.items === 0,
    JSON.stringify(encryptedQueueAfter),
  );
} catch (error) {
  check('the service worker check harness completes', false, error?.stack || String(error));
} finally {
  try { cdp?.close(); } catch { /* ignore */ }
  try { chrome?.kill('SIGKILL'); } catch { /* ignore */ }
  try { await chrome?.exited; } catch { /* ignore */ }
  await stopServer();
  for (let index = 0; index < 10; index += 1) {
    try { rmSync(temp, { recursive: true, force: true }); } catch { /* Chrome may still close files */ }
    if (!existsSync(temp)) break;
    await wait(200);
  }
}

for (const item of checks) {
  console.log((item.ok ? 'PASS ' : 'FAIL ') + item.name + (item.ok || !item.detail ? '' : ' :: ' + item.detail));
}
const failed = checks.filter((item) => !item.ok).length;
console.log(`SERVICE WORKER ${checks.length - failed}/${checks.length} ${failed ? 'FAIL' : 'PASS'}`);
process.exit(failed ? 1 : 0);
