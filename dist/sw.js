/* Offline map worker: keeps the app shell and map tiles for use without internet. */
const SHELL_CACHE = 'aurora-map-shell-v4';
const TILE_CACHE = 'aurora-map-tiles-v1';

const SHELL = [
  './',
  './index.php',
  './index.html',
  './assets/editor.js',
  './assets/map.js',
  './assets/geo.js',
  './assets/plant-info.js',
  './assets/svg.js',
  './assets/mapfiles.js',
  './assets/util.js',
  './assets/divide.js',
  './assets/merge.js',
  './assets/qr.js',
  './assets/map-import.js',
  './assets/reports.js',
  './assets/eid.js',
  './assets/style.css',
  './vendor/aurorabox.min.js',
  './vendor/aurorabox.min.css',
  './vendor/aurora-toasts/auroratoasts.mjs',
  './vendor/aurora-toasts/auroratoasts.js',
  './vendor/aurora-toasts/auroratoasts.css',
  './manifest.webmanifest',
  './farm-editor.js',
  './farm-editor.css',
  './icons/area.svg',
  './icons/building.svg',
  './icons/close.svg',
  './icons/crop.svg',
  './icons/download.svg',
  './icons/fence.svg',
  './icons/fit.svg',
  './icons/garden.svg',
  './icons/geometry.svg',
  './icons/irrigator.svg',
  './icons/layers.svg',
  './icons/livestock.svg',
  './icons/marquee.svg',
  './icons/other.svg',
  './icons/pasture.svg',
  './icons/plus.svg',
  './icons/road.svg',
  './icons/satellite.svg',
  './icons/search.svg',
  './icons/select.svg',
  './icons/streets.svg',
  './icons/structure.svg',
  './icons/target.svg',
  './icons/trash.svg',
  './icons/upload.svg',
  './icons/water.svg',
  './icons/zoom-in.svg',
  './icons/zoom-out.svg',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE)
      .then((cache) => Promise.allSettled(SHELL.map((url) => cache.add(new Request(url, { cache: 'reload' })))))
      .then(() => self.skipWaiting()),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys
        .filter((key) => key.startsWith('aurora-map-') && key !== SHELL_CACHE && key !== TILE_CACHE && !key.startsWith(`${TILE_CACHE}-`))
        .map((key) => caches.delete(key))))
      .then(() => self.clients.claim()),
  );
});

const QUEUE_DB_NAME = 'aurora-maps-offline';
const QUEUE_DB_STORE = 'kv';

function openQueueDb() {
  return new Promise((resolve, reject) => {
    if (typeof indexedDB === 'undefined') {
      reject(new Error('No IndexedDB in the worker.'));
      return;
    }
    const request = indexedDB.open(QUEUE_DB_NAME, 1);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(QUEUE_DB_STORE)) {
        db.createObjectStore(QUEUE_DB_STORE, { keyPath: 'key' });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error('The queue database could not open.'));
  });
}

function queueDbRun(mode, action) {
  return openQueueDb().then((db) => new Promise((resolve, reject) => {
    const tx = db.transaction(QUEUE_DB_STORE, mode);
    const request = action(tx.objectStore(QUEUE_DB_STORE));
    tx.oncomplete = () => resolve(request?.result);
    tx.onerror = () => reject(tx.error || request?.error || new Error('The queue database failed.'));
    tx.onabort = () => reject(tx.error || new Error('The queue database stopped.'));
  }));
}

const queueDbPut = (key, value) => queueDbRun('readwrite', (store) => store.put({ key, value: String(value) }));

const OFFLINE_CRYPTO_KEY_ROW = '__aurora-offline-key__';
let workerCryptoPromise = null;
function workerCryptoSupported() {
  return typeof crypto !== 'undefined' && Boolean(crypto.subtle) && typeof TextEncoder !== 'undefined';
}
function workerCryptoKey() {
  if (!workerCryptoSupported()) return Promise.resolve(null);
  if (!workerCryptoPromise) {
    workerCryptoPromise = queueDbRun('readonly', (store) => store.get(OFFLINE_CRYPTO_KEY_ROW))
      .then((row) => {
        const key = row && row.value && typeof row.value === 'object' ? row.value : null;
        if (!key) workerCryptoPromise = null;
        return key;
      })
      .catch(() => { workerCryptoPromise = null; return null; });
  }
  return workerCryptoPromise;
}
function workerBase64ToBytes(text) {
  const raw = atob(String(text || ''));
  return Uint8Array.from(raw, (ch) => ch.charCodeAt(0));
}
function workerBytesToBase64(bytes) {
  let text = '';
  for (const byte of bytes) text += String.fromCharCode(byte);
  return btoa(text);
}
async function decodeStored(value) {
  let parsed;
  try { parsed = JSON.parse(String(value)); } catch { return { text: String(value), encrypted: false }; }
  if (!parsed || parsed.__auroraEnc !== 1) return { text: String(value), encrypted: false };
  const key = await workerCryptoKey();
  if (!key) return { text: String(value), encrypted: false };
  try {
    const plain = await crypto.subtle.decrypt(
      { name: 'AES-GCM', iv: workerBase64ToBytes(parsed.iv) }, key, workerBase64ToBytes(parsed.data));
    return { text: new TextDecoder().decode(plain), encrypted: true };
  } catch {
    return { text: String(value), encrypted: false };
  }
}
async function encodeStored(text, encrypted) {
  if (!encrypted) return text;
  const key = await workerCryptoKey();
  if (!key) return text;
  try {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const cipher = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode(text));
    return JSON.stringify({ __auroraEnc: 1, iv: workerBytesToBase64(iv), data: workerBytesToBase64(new Uint8Array(cipher)) });
  } catch {
    return text;
  }
}

function hasNegativeReference(body) {
  if (!body || typeof body !== 'object') return false;
  return Object.values(body).some((value) => (typeof value === 'number' && value < 0)
    || (Array.isArray(value) && value.some((entry) => typeof entry === 'number' && entry < 0)));
}

async function queueErrorText(response, fallback) {
  try {
    const data = await response.json();
    if (data && typeof data.error === 'string' && data.error) return data.error;
  } catch {
    /* keep the fallback text */
  }
  return fallback;
}

/** Send queued changes with the stored settings, even when no tab is open. */
async function flushQueueInWorker() {
  const result = { synced: 0, failed: 0, conflicts: 0, changed: false };
  try {
    const rows = await queueDbRun('readonly', (store) => store.getAll());
    const list = Array.isArray(rows) ? rows : [];
    const configs = list
      .filter((row) => typeof row.key === 'string' && row.key.endsWith('-offline-sync-config'))
      .map((row) => { try { return JSON.parse(row.value); } catch { return null; } })
      .filter((config) => config && config.storageKey && config.apiUrl);
    for (const config of configs) {
      const queueKey = `${config.storageKey}-offline-queue`;
      const row = list.find((entry) => entry.key === queueKey);
      if (!row) continue;
      const decoded = await decodeStored(row.value);
      let saved;
      try { saved = JSON.parse(decoded.text); } catch { continue; }
      if (!saved || !Array.isArray(saved.items) || !saved.items.length) continue;
      if (config.farmId && saved.farmId && Number(config.farmId) !== Number(saved.farmId)) continue;
      let touched = false;
      for (const item of [...saved.items]) {
        if (!item || item.state !== 'pending') continue;
        if (item.method !== 'POST' && typeof item.id === 'number' && item.id < 0) continue;
        if (hasNegativeReference(item.body)) continue;
        let url;
        try { url = new URL(config.apiUrl); } catch { continue; }
        url.searchParams.set('resource', item.resource);
        if (item.method !== 'POST' && item.id !== null && item.id !== undefined) url.searchParams.set('id', String(item.id));
        if (config.farmId) url.searchParams.set('farm', String(config.farmId));
        for (const [key, value] of Object.entries(item.params && typeof item.params === 'object' ? item.params : {})) {
          if (value !== null && value !== undefined && value !== '') url.searchParams.set(key, String(value));
        }
        if (config.shareToken) url.searchParams.set('share', config.shareToken);
        const headers = { 'Content-Type': 'application/json', 'X-Farm-Request': '1' };
        if (config.csrf) headers['X-Farm-CSRF'] = config.csrf;
        if (item.opId) headers['X-Farm-Op'] = item.opId;
        if (item.batchId) headers['X-Farm-Batch'] = item.batchId;
        let response;
        try {
          response = await fetch(url.toString(), {
            method: item.method,
            headers,
            credentials: 'same-origin',
            body: item.method === 'DELETE' || item.body === null || item.body === undefined
              ? undefined : JSON.stringify(item.body),
          });
        } catch {
          break;
        }
        const nextCsrf = response.headers.get('X-Farm-CSRF');
        if (nextCsrf && nextCsrf !== config.csrf) {
          config.csrf = nextCsrf;
          await queueDbPut(`${config.storageKey}-offline-sync-config`, JSON.stringify(config)).catch(() => {});
        }
        if (response.ok || response.status === 204) {
          const at = saved.items.findIndex((entry) => entry.opId === item.opId);
          if (at >= 0) saved.items.splice(at, 1);
          result.synced += 1;
          result.changed = true;
          touched = true;
          continue;
        }
        if (response.status === 409) {
          item.state = 'conflict';
          item.error = await queueErrorText(response, 'Changed on the server.');
          result.conflicts += 1;
          result.failed += 1;
          result.changed = true;
          touched = true;
          continue;
        }
        if (response.status >= 400 && response.status < 500) {
          item.state = 'failed';
          item.error = await queueErrorText(response, 'A queued change could not be saved.');
          result.failed += 1;
          result.changed = true;
          touched = true;
          continue;
        }
        break;
      }
      if (touched) await queueDbPut(queueKey, await encodeStored(JSON.stringify(saved), decoded.encrypted));
    }
  } catch {
    /* the browser database may not be ready */
  }
  return result;
}

async function notifyWindows(message) {
  try {
    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    clients.forEach((client) => client.postMessage(message));
    return clients.length;
  } catch {
    return 0;
  }
}

self.addEventListener('sync', (event) => {
  if (event.tag !== 'farm-offline-sync') return;
  event.waitUntil((async () => {
    const open = await notifyWindows({ type: 'farm-sync-flush' });
    if (open) return;
    const result = await flushQueueInWorker();
    if (result.changed) await notifyWindows({ type: 'farm-sync-flushed', ...result });
  })());
});

self.addEventListener('message', (event) => {
  if (event.data?.type !== 'farm-worker-sync-now') return;
  event.waitUntil(flushQueueInWorker().then(async (result) => {
    if (result.changed) await notifyWindows({ type: 'farm-worker-sync-result', ...result });
  }));
});

const isTile = (request, url) => {
  if (request.destination === 'image' && url.origin !== self.location.origin) return true;
  return /(^|\.)(tile\.openstreetmap\.org|arcgisonline\.com)$/.test(url.hostname);
};

const isShell = (url) => {
  if (url.origin !== self.location.origin) return false;
  return /\/(assets|icons|vendor)\//.test(url.pathname)
    || /\/farm-editor\.(js|css)$/.test(url.pathname)
    || /\/sw\.js$/.test(url.pathname);
};

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);

  if (isTile(request, url)) {
    event.respondWith(
      caches.open(TILE_CACHE).then(async (cache) => {
        let hit = await cache.match(request, { ignoreVary: true });
        if (!hit) {
          const keys = await caches.keys();
          const farmKeys = keys.filter((key) => key.startsWith(`${TILE_CACHE}-`));
          for (const key of farmKeys) {
            const farmCache = await caches.open(key);
            hit = await farmCache.match(request, { ignoreVary: true });
            if (hit) break;
          }
        }
        // An opaque tile cannot be checked for an Esri placeholder, so load a readable copy.
        if (hit && !(hit.type === 'opaque' && request.mode === 'cors')) return hit;
        if (hit) cache.delete(request, { ignoreVary: true }).catch(() => {});
        try {
          const response = await fetch(request);
          const storable = response
            && (response.type === 'opaque'
              ? request.mode !== 'cors'
              : response.ok);
          if (storable) {
            cache.put(request, response.clone()).catch(() => {});
          }
          return response;
        } catch {
          return Response.error();
        }
      }),
    );
    return;
  }

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(async () => {
        const cache = await caches.open(SHELL_CACHE);
        return (await cache.match('./index.php'))
          || (await cache.match('./index.html'))
          || (await cache.match('./'))
          || Response.error();
      }),
    );
    return;
  }

  if (isShell(url)) {
    event.respondWith((async () => {
      const cache = await caches.open(SHELL_CACHE);
      try {
        const response = await fetch(request);
        if (response && response.ok) cache.put(request, response.clone()).catch(() => {});
        return response;
      } catch {
        return (await cache.match(request, { ignoreVary: true })) || Response.error();
      }
    })());
  }
});
