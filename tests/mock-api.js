/*
 * Shared helpers for the browser checks.
 * Each check page mocks the PHP API with window.fetch, so no farm data is read
 * or written by these helpers.
 */

export const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

export const until = async (fn, label, ms = 8000) => {
  const start = Date.now();
  while (Date.now() - start < ms) {
    let value;
    try { value = fn(); } catch { value = null; }
    if (value) return value;
    await wait(50);
  }
  throw new Error('timeout: ' + label);
};

export const click = (node) => node.dispatchEvent(new MouseEvent('click', { bubbles: true }));

export const change = (node, value) => {
  node.value = value;
  node.dispatchEvent(new Event('change', { bubbles: true }));
};

export const json = (data, status = 200, headers = {}) => new Response(JSON.stringify(data), {
  status,
  headers: { 'Content-Type': 'application/json', ...headers },
});

/** Read the URL, method, query and JSON body of one fetch call. */
function requestDetails(input, init = {}) {
  const url = new URL(typeof input === 'string' ? input : input.url, location.href);
  const method = (init.method || 'GET').toUpperCase();
  let body = null;
  if (typeof init.body === 'string' && init.body) {
    try { body = JSON.parse(init.body); } catch { body = init.body; }
  }
  return {
    url,
    method,
    resource: url.searchParams.get('resource') || '',
    params: Object.fromEntries(url.searchParams.entries()),
    body,
    init,
  };
}

/** Route fetch calls to one handler. */
export function installFetch(handler) {
  window.fetch = async (input, init = {}) => {
    const response = await handler(requestDetails(input, init));
    return response || json({});
  };
}

export function makeHost(attrs = '', {
  api = '../api.php', icons = '../icons', farmName = 'Check farm',
  storageKey = 'check-additions', id = '',
} = {}) {
  const host = document.createElement('div');
  host.style.cssText = 'position:fixed;left:0;top:0;width:640px;height:520px';
  host.innerHTML = `<div data-farm-editor data-api="${api}" data-icons="${icons}" data-farm-name="${farmName}" data-storage-key="${storageKey}"${id ? ` id="${id}"` : ''} ${attrs}></div>`;
  document.body.appendChild(host);
  return host.firstElementChild;
}

export function featureRow(host, name) {
  return [...host.querySelectorAll('[data-feature-row]')]
    .find((row) => row.textContent.includes(name));
}

export async function openLayers(host) {
  const panel = host.querySelector('[data-el="layers-panel"]');
  if (panel && !panel.hidden) {
    if (!host.querySelector('.fe-page-view')) return panel;
    return until(() => {
      const node = host.querySelector('[data-el="layers-panel"]');
      return node && node.querySelector('.fe-layer-box') ? node : null;
    }, 'page open');
  }
  click(await until(() => host.querySelector('.fe-basemap-switch [data-action="toggle-layers"]'), 'layers chip'));
  return until(() => {
    const node = host.querySelector('[data-el="layers-panel"]');
    return node && !node.hidden ? node : null;
  }, 'layers open');
}

export function clearKeys(prefix) {
  for (let index = localStorage.length - 1; index >= 0; index -= 1) {
    const key = localStorage.key(index);
    if (key && key.startsWith(prefix)) localStorage.removeItem(key);
  }
}
