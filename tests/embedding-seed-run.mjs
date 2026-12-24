// Run an EMBEDDING.md example module in Node with small browser stand-ins.
// PHP check: tests/embedding-guide-check.php passes the module path and API base URL.
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const [modulePath, baseUrl] = process.argv.slice(2);
if (!modulePath || !baseUrl) {
  console.error('Use: node tests/embedding-seed-run.mjs <module.mjs> <base-url>');
  process.exit(2);
}

const jar = new Map();
const realFetch = globalThis.fetch;
const absolute = (input) => new URL(String(input), baseUrl).href;

// Node fetch does not keep cookies like a browser. Add a small cookie jar so
// the login-mode seed example keeps its session cookie between requests.
globalThis.fetch = async (input, init = {}) => {
  const { credentials = 'same-origin', ...rest } = init;
  const withCookies = credentials !== 'omit';
  const headers = new Headers(rest.headers || {});
  if (withCookies && jar.size > 0) {
    headers.set('Cookie', [...jar].map(([name, value]) => `${name}=${value}`).join('; '));
  }
  const response = await realFetch(absolute(input), { ...rest, headers });
  if (withCookies) {
    const setCookies = typeof response.headers.getSetCookie === 'function'
      ? response.headers.getSetCookie()
      : (response.headers.get('set-cookie') ? [response.headers.get('set-cookie')] : []);
    for (const line of setCookies) {
      const pair = String(line).split(';')[0];
      const at = pair.indexOf('=');
      if (at <= 0) continue;
      const name = pair.slice(0, at).trim();
      const value = pair.slice(at + 1).trim();
      if (value === '' || /max-age=0/i.test(line)) jar.delete(name);
      else jar.set(name, value);
    }
  }
  return response;
};

const result = { ok: false, error: '', editor: null, historyUrl: '', state: null };
globalThis.__seedEditor = null;
globalThis.__embeddingState = null;
globalThis.window = { location: { href: new URL('/seed-page.html', baseUrl).href } };
globalThis.document = { getElementById: (id) => ({ id }) };
globalThis.history = {
  replaceState: (_state, _title, url) => {
    result.historyUrl = String(url);
  },
};

const originalLog = console.log;
console.log = () => {};
try {
  await import(pathToFileURL(path.resolve(modulePath)).href + `?run=${Date.now()}`);
  result.editor = globalThis.__seedEditor;
  result.state = globalThis.__embeddingState;
  result.ok = true;
} catch (error) {
  result.editor = globalThis.__seedEditor;
  result.state = globalThis.__embeddingState;
  result.error = error && error.stack ? error.stack : String(error);
} finally {
  console.log = originalLog;
}
console.log(JSON.stringify(result));
process.exit(result.ok ? 0 : 1);
