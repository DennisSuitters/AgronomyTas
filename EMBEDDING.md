# Embedding AgronomyTas

This guide shows how to put AgronomyTas into another page, set its options,
and add farm data such as areas, fences, animals, records and reminders.

## 1. Files to copy

Use the built files from `dist/` after you run `bin/build-dist.sh`.

| File | Use |
| --- | --- |
| `farm-editor.js` | The editor script, loaded as an ES module. |
| `farm-editor.css` | The editor styles and the AuroraBox styles. |
| `icons/` | The SVG icons the editor loads by name. |
| `vendor/aurorabox.min.js` | The dialog and menu script. Load it before the module for AuroraBox dialogs. It is optional: without it, dialogs still work in the browser's native `<dialog>` element. |
| `core/api.php`, `lib/` | The PHP API, SQL accounts and feature flags. Keep the folder structure. |
| `core/config.php`, `core/config.local.php` | The API settings. Copy `core/config.example.php` to `core/config.local.php` and set the database login, or open `/install` to create both. |
| `index.php`, `core/` | `index.php` is the only PHP file in the app root. `core/` holds the optional standalone pages, the router, the API and the config files. Keep it when you want the app to run by itself. |
| `LICENSE` | The MIT license for this copy. |
| `VERSION` | The app version, shown next to the title in the left panel. |
| `version.txt` | The build stamp for the copy. |

The API creates its tables on the first request. A new database gets one example
farm with example areas and animals. To embed clean data, create a new farm with the
API as shown in section 5.1, or replace the example rows.

`VERSION` holds the app version, for example `1.0.0`. The editor shows it next
to the title at the top of the left panel.

`version.txt` holds the build stamp, for example `2026-12-22.0209-62f3268`. It
has the build time in UTC and a short fingerprint of `farm-editor.js` and
`farm-editor.css`. Open `/farm/version.txt` on your server to check which build
it sends. An old stamp means an old file in the browser cache.

## 2. Minimal embed

Put a mount element in your page, load the CSS, load the dialog script, then call
`createFarmEditor` with the mount element.

```html
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/farm/farm-editor.css">
  <style>
    html, body { height: 100%; margin: 0; }
    #farm { height: 100%; min-height: 480px; }
  </style>
</head>
<body data-theme="light">
  <div id="farm"></div>

  <script src="/farm/vendor/aurorabox.min.js"></script>
  <script type="module" src="/farm/start-editor.js"></script>
</body>
</html>
```

Save this module script as `/farm/start-editor.js`:

```js
import { createFarmEditor } from '/farm/farm-editor.js';

createFarmEditor(document.getElementById('farm'), {
  apiUrl: '/farm/api.php',
  iconsUrl: '/farm/icons',
});
```

Notes:

- The mount element needs a height. The editor fills its mount element.
- `farm-editor.js` must load as a module (`type="module"`).
- By default the editor calls `api.php` relative to the page. Set `apiUrl` when
  the API is at another path.
- Use the same page origin for the editor and the API. Login sessions and CSRF
  tokens use same-origin cookies.
- Do not open real farm data on a test page. Use a test farm.
- The AuroraBox script is optional. When it is not loaded, dialogs use the
  browser's native `<dialog>` element. Submit, Cancel, Escape and focus return
  still work.

## 3. Invoke the editor

`createFarmEditor(mount, options)` returns a controller object.

```js
const editor = createFarmEditor(document.getElementById('farm'), options);
```

Pass the DOM element itself as `mount`. `options` is optional.

### Controller methods

| Method | What it does |
| --- | --- |
| `destroy()` | Stops timers, listeners, the map and dialogs, clears the mount and removes the `fe-mount` class. Call this before you remove the page or replace the editor. |
| `refresh()` or `reload()` | Loads the farm data again from the API. |
| `switchFarm(id)` | Switches to another farm id and loads it. Returns `true` when it switched and `false` when the call was refused, for example in a read-only view. |
| `setMapStyle(style)` | Sets the base map to `"satellite"` or `"streets"`. Other values become `"satellite"`. Saves the choice in the browser. |
| `setPermissions({ role, permissions, readOnly })` | Changes the host access settings without a remount. Returns the new permissions object. Read `editor.getState().readOnly` for the read-only flag. A value you leave out keeps its current setting. |
| `getState()` | Returns a copy of the page state: loaded features, animals, reminders, permissions, selected ids, layers, map view, offline queue, report state and more. Good for host integration and tests. |

### Host events

The mount element sends `CustomEvent` events. Each event bubbles and crosses a
shadow root. Listen on the mount element or on `document`.

| Event | `event.detail` |
| --- | --- |
| `farm-editor:ready` | `{ farmId, permissions, readOnly }` after the first load. |
| `farm-editor:farmchange` | `{ farmId, farm }` after a farm switch. |
| `farm-editor:viewchange` | `{ view: { lat, lng, zoom }, farmId }`, sent after a short debounce. |
| `farm-editor:dirtychange` | `{ dirty, pending, drafts }` when forms, the offline queue or shape drafts change. |
| `farm-editor:permissionschange` | `{ permissions, readOnly, role, serverRole }`. |
| `farm-editor:remotechange` | `{ revision, latestHistoryId }` when another session changes the farm. |
| `farm-editor:shareinvalid` | `{ message }` when a share link is wrong or has ended. |

```js
const mount = document.getElementById('farm');
mount.addEventListener('farm-editor:ready', (event) => {
  console.log('Farm ready:', event.detail.farmId);
});
```

### Host lifecycle example

This example listens for host events, changes the host role, sets the map style,
refreshes the farm, switches to the same farm and then removes the editor.

```js
const mount = document.getElementById('farm');
const events = [];
for (const name of ['ready', 'farmchange', 'permissionschange']) {
  mount.addEventListener(`farm-editor:${name}`, (event) => events.push({ name, detail: event.detail }));
}

const ready = new Promise((resolve) => {
  mount.addEventListener('farm-editor:ready', (event) => resolve(event.detail), { once: true });
});

const editor = createFarmEditor(mount, {
  apiUrl: '/farm/api.php',
  iconsUrl: '/farm/icons',
  storageKey: 'farm-host-example',
});

const { farmId } = await ready;
const before = editor.getState();
const workerPermissions = editor.setPermissions({ role: 'worker' });
const workerReadOnly = editor.getState().readOnly;
editor.setPermissions({ role: 'manager' });
editor.setMapStyle('streets');
await editor.refresh();
const switched = await editor.switchFarm(farmId);
const after = editor.getState();
console.log(before.readOnly, workerPermissions, workerReadOnly, switched, after.mapStyle);
editor.destroy();
```

### Page URL settings

When the page is opened in a browser, the editor reads these query parameters.
They are page URL settings, not `createFarmEditor` options.

| Query parameter | Effect |
| --- | --- |
| `farm=ID` | Opens farm `ID` when it exists. A stored farm or the first farm is the fallback. |
| `lat=`, `lng=`, `zoom=` | Starts the map at this view. Latitude must be -85 to 85, longitude -180 to 180, zoom 1 to 22. All three are needed. |
| `layers=pasture,crop,...` | Shows only the listed layers at start. Valid keys: `pasture`, `crop`, `garden`, `building`, `road`, `fence`, `other`, `water`, `structure`, `irrigator`. |
| `item=feature:ID` or `item=animal:ID` | Opens that area, fence or animal at start. |
| `readonly=1`, `readonly=true` or `view=readonly` | Locks the editor to read-only. |
| `share=TOKEN` | Opens a signed read-only share link. |

## 4. All options

Pass these in the second argument of `createFarmEditor`. Some also have a
`data-*` attribute form on the mount element. When both are present, the
JavaScript option wins.

| Option | Mount attribute | Type | Default | Meaning |
| --- | --- | --- | --- | --- |
| `apiUrl` | `data-api` | string | `'api.php'` | URL of the PHP API. Relative URLs resolve against the page base URL. The editor adds `resource`, `id`, `farm` and other query parameters. |
| `iconsUrl` | `data-icons` | string | `'icons'` | Base URL of the icon folder. The editor loads `<iconsUrl>/<name>.svg`. Use this when the icons are not under `icons/` next to the page. |
| `logoUrl` | `data-logo` | string | `'assets/logo.svg'` | URL of the logo shown next to the title at the top of the left panel. |
| `version` | `data-version` | string | `''` | App version shown next to the title at the top of the left panel. Empty shows no version. |
| `page` | `data-page` | string | `''` | Standalone page view: `'preferences'`, `'reports'`, `'rainfall'`, `'photos'`, `'chemical-stock'`, `'feed-stock'`, `'equipment'`, `'soil'`, `'sensors'` or `'plants'` (`'plant-settings'` still opens the Plants page). Any other value shows the map editor. |
| `farmName` | `data-farm-name` | string | `'Briar Ridge Farm'` | Fallback farm name. It shows only before the farm list loads, when the API is not ready, or when there are no farms. The API farm name replaces it. |
| `storageKey` | `data-storage-key` | string | `'farm-editor-theme'` | Prefix for browser storage: theme, map style, area and distance units, labels, saved shapes, side panel state and widths, last farm, offline cache and queue. Use a different key for each independent editor on the same origin. |
| `role` | `data-role` | string | `''` (manager) | Host role: `'viewer'`, `'worker'`, `'editor'` or `'manager'`. An empty value or no role means manager. An unknown value falls back to viewer and becomes read-only. See the role table below. |
| `permissions` | `data-permissions` | object or JSON string | `undefined` | Fine-grained override with boolean keys `edit`, `delete`, `bulk`. Values can only remove a permission the role already has. They cannot add a permission. A bad JSON value makes the editor read-only. See section 4.1. |
| `readOnly` | none | boolean | `false` | `true` locks the editor to read-only. The page URL can also lock it. |
| `credentials` | none | string | `'same-origin'` | The `credentials` value for API `fetch` calls: `'omit'`, `'same-origin'` or `'include'`. Use `'include'` only when your API is on another origin with CORS and cookies. |
| `headers` | none | object | `{}` | Extra HTTP headers added to every API request. Use it for a proxy token or custom header. The editor still sends `X-Farm-Request`. |
| `basemaps` | none | object | `{}` | Overrides or adds map tile sources. Keys `satellite` and `streets` replace the built-in sources. See section 4.3. The map style switch can select only `satellite` and `streets`. |
| `mapStyle` | `data-map-style` | string | `'satellite'` | Start base map: `'streets'` or `'satellite'`. Any other value becomes `'satellite'`. Priority: this option, then the browser saved choice, then the mount attribute. |

### 4.1 Roles and permissions

| Role | `edit` | `delete` | `bulk` | `structure` | Can do |
| --- | --- | --- | --- | --- | --- |
| `viewer` | false | false | false | false | Read only. |
| `worker` | true | false | false | false | Add and edit animals, area records, animal records, weights, photos and reminders. Cannot change areas, fences, farm settings, saved views, imports, exports or backups. Cannot delete. |
| `editor` | true | false | false | true | Edit areas, fences, farm settings, saved views and structure. Cannot delete or use bulk actions. |
| `manager` | true | true | true | true | All actions, including delete, bulk actions, imports, exports and backups. |

The editor computes permissions from the role, then applies `permissions`:

```js
createFarmEditor(document.getElementById('farm'), {
  role: 'editor',
  permissions: { delete: false, bulk: false },
});
```

- Each boolean can only narrow the role. `role: 'editor'` with
  `{ delete: true }` still has no delete permission.
- If you set `edit`, `delete` and `bulk` all to `false`, the editor becomes
  read-only. `structure` is not an option. It follows the role and edit access.
- A bad permissions value, such as invalid JSON in `data-permissions`, locks the
  editor to read-only.
- When the API sends an `X-Farm-User-Role` header, the editor uses the role with
  fewer powers: the host role or the server role. Login and CMS mode send the
  signed-in role. Open mode sends `viewer`, so the editor is read-only.
- The host `role` and `permissions` control the editor UI and block editor
  requests. They are not server security. The API checks all writes. Use API
  `login` or `cms` mode for farm data changes, and protect `api.php` in your web
  server when needed.

### 4.2 Theme

Set `data-theme` on the page `<body>`. The editor watches this attribute and
changes live when you change it.

```html
<body data-theme="dark">
```

| Value | Theme |
| --- | --- |
| `light` | Light theme. Default when missing or unknown. |
| `dark` | Dark theme. |
| `hc` | High-contrast theme. |

```js
document.body.dataset.theme = 'light';
```

### 4.3 Custom map tiles

`basemaps` merges into the built-in map sources. The built-in keys are
`satellite` and `streets`. Each source accepts:

| Field | Meaning |
| --- | --- |
| `label` | Name shown on the map style button. |
| `url` | Tile URL with `{z}`, `{x}` and `{y}` placeholders. |
| `labelsUrl` | Optional second tile layer for labels, for example on satellite imagery. |
| `attribution` | Attribution text shown on the map. |
| `maxZoom` | Highest zoom level for the tiles. |

```js
createFarmEditor(document.getElementById('farm'), {
  mapStyle: 'streets',
  basemaps: {
    streets: {
      label: 'My tiles',
      url: 'https://tiles.example.com/{z}/{x}/{y}.png',
      attribution: '© Example Maps',
      maxZoom: 19,
    },
  },
});
```

To use your own tile URL, override `streets` or `satellite`. The style switch
only accepts those two keys.

### 4.4 Farm unit settings

Area and distance units belong to the farm on the server, not to the mount
options. The editor reads them from the farm row. Change them in the sidebar unit
controls, or use the API:

```js
await api('farms', {
  method: 'PATCH',
  id: farmId,
  body: { area_unit: 'hectares', distance_unit: 'm', timezone: 'Australia/Melbourne' },
});
```

Valid values: `area_unit` is `acres`, `hectares` or `sqm`; `distance_unit` is
`m` or `ft`; `timezone` is an IANA name such as `Australia/Melbourne` or `UTC`.

### 4.5 Page views

Set the `page` option to mount the editor in a full page view instead of the
map. The values are `preferences`, `reports`, `rainfall`, `photos`,
`chemical-stock`, `feed-stock`, `equipment`, `soil`, `sensors` and `plants` (`plant-settings` still opens the Plants page). The mount must fill the page height.

```html
<style>html, body, #rainfall { height: 100%; margin: 0; }</style>
<div id="rainfall" data-farm-editor data-page="rainfall"
     data-api="api.php" data-icons="icons"></div>
<script type="module">
  import { createFarmEditor } from './assets/editor.js';
  createFarmEditor(document.getElementById('rainfall'), { page: 'rainfall' });
</script>
```

Use the same pattern for `preferences`, `reports`, `rainfall`, `photos`,
`chemical-stock`, `feed-stock`, `equipment`, `soil`, `sensors` and `plants`. Each page view has a **Back to map** link to
`./`. The standalone app serves `preferences` as the **Farm tools** section of
the Settings page at `core/account.php` (`/account`), serves reports and rainfall
at `core/reports.php` and `core/rainfall.php` (`/reports` and `/rainfall`), serves
chemical stock and feed stock at `core/chemical-stock.php` and
`core/feed-stock.php` (`/chemical-stock` and `/feed-stock`), equipment at
`core/equipment.php` (`/equipment`), soil at `core/soil.php` (`/soil`), sensors
at `core/sensors.php` (`/sensors`), plants at `core/plant-settings.php`
(`/plants`), and serves photos at `core/photos.php` (`/photos`). The **Site settings** group on `/account` holds the manager forms,
including the feature flags and the weather API key; `core/account.php` handles
their posts. `core/admin-features.php` is the old route and redirects to
`/account#site-settings`. A host page that wants those manager forms must link
`core/account.php`.

## 5. Add data

You can add data in three ways:

1. In the editor: draw areas, add animals, add records, or use **Layers** to
   import CSV, GeoJSON/KML/KMZ/GPX/shapefile ZIP, or restore a backup.
2. Call the JSON API from your page or setup script, as shown below.
3. Add it on the server, then call `editor.reload()` or reload the page.

The API is the best fit when your host page creates a farm from other data.

### 5.1 API basics

Every request uses `api.php` with `resource` in the query string:

```text
GET  api.php?resource=features&farm=12
POST api.php?resource=features&farm=12
GET  api.php?resource=livestock&farm=12&page=1&per_page=50
PATCH api.php?resource=features&id=7&farm=12
```

Rules:

- Send JSON for `POST` and `PATCH`: `Content-Type: application/json`.
- Send the header `X-Farm-Request: 1` on writes. The editor always sends it.
  Login and CMS mode require it. They also require the session cookie and the
  `X-Farm-CSRF` token. Open mode has no session and accepts reads only; writes
  return `401 auth_required`. API tokens with write scope can also change data.
- To get the `X-Farm-CSRF` token in login or CMS mode, read the `X-Farm-CSRF`
  response header. The server sends it on a successful sign-in reply and on
  signed-in replies such as `GET ?resource=auth`. Send it back as the
  `X-Farm-CSRF` request header on each write. The token belongs to the session
  cookie.
- Add `farm=ID` to each request to choose the farm. Without it, the server uses
  its default farm. The editor adds `farm` from its current farm.
- Most `POST` calls return `201` with the new item. Some actions, such as
  `import`, `backup` and `history`, return `200`. `GET` returns JSON data. Most
  `DELETE` calls return `204` with no body.
- Errors use a non-2xx status and JSON such as
  `{ "error": "Give the area a name." }`, with an optional `"code"`.
- API tokens can also send `Authorization: Bearer TOKEN` (or
  `X-Farm-API-Token: TOKEN`). A token is limited to its farm and scope. This is
  useful for server-side data loading, not for the full editor.

This helper adds the CSRF token to writes. It works in login or CMS mode with
an active session. Open mode is read-only and refuses writes.

```js
const API = '/farm/api.php'; // change to your api.php path
let csrfToken = '';
let csrfReady = false;

async function ensureCsrf() {
  if (csrfReady || csrfToken) return;
  const url = new URL(API, window.location.href);
  url.searchParams.set('resource', 'auth');
  const response = await fetch(url, {
    credentials: 'same-origin',
    headers: { 'X-Farm-Request': '1' },
  });
  const token = response.headers.get('X-Farm-CSRF');
  if (token) csrfToken = token;
  if (response.status === 401) throw new Error('Sign in is required.');
  csrfReady = response.ok;
}

async function signIn(username, password) {
  const url = new URL(API, window.location.href);
  url.searchParams.set('resource', 'auth');
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-Farm-Request': '1' },
    body: JSON.stringify({ username, password }),
  });
  const token = response.headers.get('X-Farm-CSRF');
  if (token) {
    csrfToken = token;
    csrfReady = true;
  }
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    throw new Error(payload.error || `Request failed (${response.status})`);
  }
  return response.json();
}

async function api(resource, { method = 'GET', id, farm, body, params = {}, retry = true } = {}) {
  if (method !== 'GET' && method !== 'HEAD') await ensureCsrf();
  const url = new URL(API, window.location.href);
  url.searchParams.set('resource', resource);
  if (id !== undefined) url.searchParams.set('id', String(id));
  if (farm !== undefined) url.searchParams.set('farm', String(farm));
  for (const [key, value] of Object.entries(params)) url.searchParams.set(key, String(value));
  const headers = { 'X-Farm-Request': '1' };
  if (csrfToken) headers['X-Farm-CSRF'] = csrfToken;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const response = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const next = response.headers.get('X-Farm-CSRF');
  if (next) csrfToken = next;
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    if (retry && response.status === 403 && payload.code === 'csrf_failed'
        && method !== 'GET' && method !== 'HEAD') {
      csrfToken = '';
      csrfReady = false;
      return api(resource, { method, id, farm, body, params, retry: false });
    }
    throw new Error(payload.error || `Request failed (${response.status})`);
  }
  return response.status === 204 ? null : response.json();
}
```

Sign-in by mode:

- **Open mode:** no sign-in. The API accepts reads only and returns
  `401 auth_required` on writes. Use login or CMS mode to add farm data.
- **Login mode:** call `await signIn('username', 'password')` before the first
  write. The reply sets the session cookie and the `X-Farm-CSRF` header. You
  can also sign in in the editor and then call `GET ?resource=auth` to read the
  token header. `signIn()` only works in login mode. Accounts live in the SQL
  `users` table (see `core/install.php`, `core/admin-users.php` and `core/account.php`), and
  `auth.users` in `core/config.local.php` still works as a fallback. If the account
  has email two-step sign-in on, the first reply has `two_factor_required: true`;
  send a second `POST ?resource=auth` with `{ code: '123456' }` and the same
  session cookie to finish sign-in.
- **CMS mode:** sign in to the CMS in the same browser first. The CMS session
  cookie is the farm session. Then call `ensureCsrf()` or any `api()` write to
  read `X-Farm-CSRF` from `GET ?resource=auth`.

To choose a farm for the editor, open the page with `?farm=ID`, or call
`editor.switchFarm(id)` after the editor is ready.

### 5.2 Create a clean farm

A fresh database has one example farm. Create a new farm for your data. In login
or CMS mode, this call needs a user who can access all farms.

```js
const farm = await api('farms', {
  method: 'POST',
  body: { name: 'Willow Test Farm', timezone: 'Australia/Melbourne' },
});
console.log(farm.id);
```

Then set units or labels if needed:

```js
await api('farms', {
  method: 'PATCH',
  id: farm.id,
  body: { area_unit: 'hectares', distance_unit: 'm' },
});
```

List farms with `GET ?resource=farms`. A new farm starts with no areas or
animals.

### 5.3 Add areas, fences, gates and other map items

Endpoint: `POST ?resource=features&farm=FARM_ID`.

**Coordinate order:** editor and API points use `[latitude, longitude]`. GeoJSON
files use `[longitude, latitude]`. Check the order carefully.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `name` | string | yes | 1 to 120 characters. |
| `category` | string | no | Default `pasture`. Allowed: `pasture`, `crop`, `garden`, `building`, `road`, `fence`, `other`, `water`, `structure`, `irrigator`. |
| `points` | array | yes | Array of `[lat, lng]` pairs. Polygon areas need 3 or more points. Fences need 2 or more points. Do not repeat the first point at the end. |
| `color` | string | no | `#RRGGBB`. Defaults to the category colour. |
| `notes` | string | no | Up to 2000 characters. |
| `gates` | array | no | Up to 20 gates. Each gate: `{ "at": 0..1, "width": 0.5..12, "swing": "in" or "out", "hinge": "left" or "right" }`. `at` is the position round the boundary: 0 is the first point, 1 is back at the first point. `width` is in metres. |
| `crop_type` | string | no | Up to 60 characters. Stored for `crop` and `garden` areas. |
| `planted_on`, `harvest_on` | date | no | `YYYY-MM-DD`. Use for `crop` and `garden` areas. |
| `fence_type` | string | no | Up to 60 characters. Stored for `fence`. Default `Electric`. |
| `asset_type` | string | no | Up to 40 characters. Stored for `water`, `structure`, `building` and `irrigator`. Examples: `Water tank`, `Trough`, `Pump`, `Shed`, `Pivot`. |
| `irrigation_type` | string | no | Up to 40 characters. Stored for `pasture`, `crop`, `garden` and `other`. Values: `Drip`, `Sprinkler`, `Pivot`, `Flood`, `Hose reel`, `Other`. |
| `water_supply_type` | string | no | Up to 40 characters. Stored for area categories. Values: `Mains water`, `Water tank`, `Dam`, `Bore`, `Trough`, `Pump`, `Pipe`, `Creek`, `Other`. |
| `grazing_days`, `rest_days` | number | no | Whole days from 1 to 3650, or `null`. |
| `pasture_cover` | number | no | 0 to 20000 kg DM/ha. Saved on create for areas. |
| `cover_date` | date | no | `YYYY-MM-DD`. Saved on create when `pasture_cover` is set. |

`geometry_type` is set by the server: `category: "fence"` becomes a line and all
other categories become polygons. The server calculates `area_sqm` and
`length_m`. The response includes the new `id`. Use that id for animals and
records.

Area example:

```js
const area = await api('features', {
  method: 'POST',
  farm: farm.id,
  body: {
    name: 'North paddock',
    category: 'pasture',
    notes: 'Cattle grazing block.',
    grazing_days: 10,
    rest_days: 21,
    points: [
      [-37.6505, 144.7510],
      [-37.6500, 144.7565],
      [-37.6530, 144.7580],
      [-37.6538, 144.7535],
    ],
    gates: [{ at: 0.12, width: 3.6, swing: 'in', hinge: 'left' }],
  },
});
```

Crop area example:

```js
const crop = await api('features', {
  method: 'POST',
  farm: farm.id,
  body: {
    name: 'Home crop block',
    category: 'crop',
    crop_type: 'Oats',
    planted_on: '2026-04-12',
    harvest_on: '2026-11-20',
    points: [
      [-37.6560, 144.7455],
      [-37.6555, 144.7495],
      [-37.6585, 144.7498],
      [-37.6590, 144.7460],
    ],
  },
});
```

Fence example:

```js
const fence = await api('features', {
  method: 'POST',
  farm: farm.id,
  body: {
    name: 'North boundary fence',
    category: 'fence',
    fence_type: 'Post and rail',
    points: [
      [-37.6505, 144.7510],
      [-37.6500, 144.7565],
      [-37.6530, 144.7580],
    ],
  },
});
```

Update an item with `PATCH ?resource=features&id=ID&farm=FARM_ID`. Send only
the fields to change, plus `base_version` from the item to reject stale edits.
`pasture_cover` and `cover_date` are saved on create only; `PATCH` ignores them.
Delete with `DELETE ?resource=features&id=ID&farm=FARM_ID`.

The API also has `chemicals` and `feed-stock` resources for chemical and feed
stock, using `GET`, `POST`, `PATCH` and `DELETE`. Rainfall uses `GET`, `POST`,
`PATCH` and `DELETE` on `?resource=rainfall`. To update a rain record, send
`rain_date`, `amount_mm`, `area_id`, `note` and `base_version` with
`PATCH ?resource=rainfall&id=ID&farm=FARM_ID`. A stale version returns
`409 stale_version` with the current row.

### 5.4 Add animals

Endpoint: `POST ?resource=livestock&farm=FARM_ID`.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `eid` | string | yes | Electronic id. Unique in the farm. Up to 40 characters. |
| `name` | string | no | Up to 80 characters. |
| `species` | string | no | Default `Cattle`. Up to 40 characters. Examples: `Cattle`, `Sheep`, `Goat`, `Horse`. |
| `sex` | string | no | Up to 20 characters, such as `female` or `male`. |
| `dob` | date | no | `YYYY-MM-DD`. |
| `weight_kg` | number | no | 0 or more. |
| `target_weight_kg` | number | no | 0 or more. Used by the sale-ready report. |
| `health` | string | no | `healthy`, `watch`, `sick` or `treatment`. Default `healthy`. |
| `health_notes` | string | no | Up to 2000 characters. |
| `area_id` | number | no | Id of an area with category `pasture`, `crop`, `garden` or `other`. Not a fence, building, road, water, structure or irrigator. |
| `lat`, `lng` | numbers | no | Map position. If you set `area_id` and leave these out, the server places the animal inside the area. |
| `area_since` | date | no | `YYYY-MM-DD`. Defaults to the farm local date when an animal enters an area. |
| `move_on` | date | no | `YYYY-MM-DD`. Planned move date. |
| `status` | string | no | `active`, `sold`, `dead` or `transferred`. Default `active`. |
| `status_date` | date | no | `YYYY-MM-DD`. |
| `status_note` | string | no | Up to 240 characters. |
| `dam_id`, `sire_id` | number | no | Id of another animal in the same farm. |

```js
const cow = await api('livestock', {
  method: 'POST',
  farm: farm.id,
  body: {
    eid: '982000012345671',
    name: 'Daisy',
    species: 'Cattle',
    sex: 'female',
    dob: '2021-08-12',
    weight_kg: 542,
    target_weight_kg: 600,
    health: 'healthy',
    area_id: area.id,
  },
});
```

Update with `PATCH ?resource=livestock&id=ID&farm=FARM_ID`. Deleting uses
`DELETE`. A change of `area_id` adds an area move row.

### 5.5 Add area records

Endpoint: `POST ?resource=records&farm=FARM_ID`.

Common fields:

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `feature_id` | number | yes | Id of the area or fence. |
| `kind` | string | no | Default `grazing`. Allowed: `grazing`, `crop`, `spray`, `fertiliser`, `harvest`, `maintenance`, `water`, `irrigation`, `issue`, `other`. |
| `record_date` | date | no | `YYYY-MM-DD`. Send a date or a note. |
| `note` | string | no | Up to 2000 characters. Send a date or a note. |

Kind fields:

- **Harvest**: `yield_amount` (0 to 1,000,000,000) and `yield_unit` (`kg`, `t`,
  `lb`, `bu` or `bales`; default `kg`). Other kinds ignore yield fields.
- **Spray and fertiliser**: `product`, `rate`, `reentry_until` (`YYYY-MM-DD`),
  `harvest_withhold_until` (`YYYY-MM-DD`). Active dates show as withholding
  warnings on the area form, task sheet and farm map pack.
- **Scouting issue**: `issue_type` (`Weed`, `Pest`, `Disease`, `Fence damage`,
  `Water leak` or `Other`; default `Other`), `severity` (`low`, `medium`, `high`;
  default `medium`), `issue_status` (`open`, `in_progress`, `resolved`; default
  `open`), `lat` and `lng` (map pin; send both, with latitude -85 to 85 and
  longitude -180 to 180). Send `note` to describe the issue.

Delete any field that does not match the kind. Only the fields for the chosen
kind are stored.

```js
await api('records', {
  method: 'POST',
  farm: farm.id,
  body: {
    feature_id: area.id,
    kind: 'grazing',
    record_date: '2026-12-22',
    note: 'Moved 12 cattle in. Good cover.',
  },
});

await api('records', {
  method: 'POST',
  farm: farm.id,
  body: {
    feature_id: area.id,
    kind: 'harvest',
    record_date: '2026-11-20',
    note: 'Oats harvest',
    yield_amount: 8.5,
    yield_unit: 't',
  },
});

await api('records', {
  method: 'POST',
  farm: farm.id,
  body: {
    feature_id: area.id,
    kind: 'spray',
    record_date: '2026-12-22',
    note: 'Spot spray weeds',
    product: 'Glyphosate 450',
    rate: '2 L/ha',
    reentry_until: '2026-12-23',
    harvest_withhold_until: '2027-01-10',
  },
});

await api('records', {
  method: 'POST',
  farm: farm.id,
  body: {
    feature_id: area.id,
    kind: 'issue',
    record_date: '2026-12-22',
    note: 'Thistles by the gate',
    issue_type: 'Weed',
    severity: 'high',
    issue_status: 'open',
    lat: -37.6495,
    lng: 144.7505,
  },
});
```

Read records for one area with
`GET ?resource=records&feature=AREA_ID&farm=FARM_ID&page=1&per_page=50`. Add
`issues=1` to get open and in-progress scouting issues, or `withholding=1` to
get active spray and fertiliser records. Update with
`PATCH ?resource=records&id=ID&farm=FARM_ID`.

### 5.6 Add animal records

Endpoint: `POST ?resource=animal-records&farm=FARM_ID`.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `animal_id` | number | yes | Existing animal id in the farm. |
| `kind` | string | no | `treatment` (default) or `weight`. |
| `record_date` | date | yes | `YYYY-MM-DD`. |
| `weight_kg` | number | for weight | Greater than 0 and up to 10000. |
| `note` | string | no | Up to 2000 characters. |
| `medicine` | string | no | Treatment only. Up to 120 characters. |
| `dose` | string | no | Treatment only. Up to 120 characters. |
| `withdrawal_until` | date | no | Treatment only. `YYYY-MM-DD`. |
| `meat_withdrawal_until` | date | no | Treatment only. `YYYY-MM-DD`. |
| `milk_withdrawal_until` | date | no | Treatment only. `YYYY-MM-DD`. |

A treatment record needs a note or a medicine. Withdrawal dates can be filled
from treatment rules when you leave them empty.

```js
await api('animal-records', {
  method: 'POST',
  farm: farm.id,
  body: {
    animal_id: cow.id,
    kind: 'treatment',
    record_date: '2026-12-22',
    medicine: 'Oxytetracycline',
    dose: '10 mL',
    note: 'Foot rot treatment',
    meat_withdrawal_until: '2027-01-05',
    milk_withdrawal_until: '2027-01-01',
  },
});

await api('animal-records', {
  method: 'POST',
  farm: farm.id,
  body: {
    animal_id: cow.id,
    kind: 'weight',
    record_date: '2026-12-22',
    weight_kg: 548.5,
  },
});
```

To add the same record to many animals, send `animal_ids` instead of
`animal_id`:

```js
await api('animal-records', {
  method: 'POST',
  farm: farm.id,
  body: {
    animal_ids: [cow.id, 42, 43],
    kind: 'treatment',
    record_date: '2026-12-22',
    medicine: 'Vaccine A',
    note: 'Annual booster',
  },
});
```

`animal_ids` accepts up to 500 ids. Each id must be an animal in the farm.
Replace `42` and `43` in the example with real animal ids. The response has
`count`, `records` and a `batch_id`. Two or more animal ids need the bulk
permission.

### 5.7 Add reminders

Endpoint: `POST ?resource=reminders&farm=FARM_ID`.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `title` | string | yes | 1 to 160 characters. |
| `kind` | string | no | `planting`, `harvest`, `dose`, `drench`, `vet`, `maintenance` or `other`. Default `other`. |
| `due_on` | date | no | `YYYY-MM-DD`. |
| `repeat_days` | number | no | 1 to 3650 days. Repeating reminders move to the next date when marked done. |
| `note` | string | no | Up to 500 characters. |
| `entity_type` | string | no | `feature` or `animal`. |
| `entity_id` | number | with entity_type | Id of the linked area, fence or animal. |
| `assignee` | string | no | Worker name, up to 80 characters. |
| `done` | boolean | no | Default `false`. |
| `done_by` | string | no | Name shown as the person who finished it. Used when `done` becomes `true`. |
| `proof_photo_id` | number | no | Id of a photo that belongs to this reminder. Add the reminder first, then add the photo, then patch this field. |

```js
await api('reminders', {
  method: 'POST',
  farm: farm.id,
  body: {
    title: 'Check water trough',
    kind: 'maintenance',
    due_on: '2026-12-29',
    repeat_days: 14,
    assignee: 'Sam',
    entity_type: 'feature',
    entity_id: area.id,
  },
});
```

Update with `PATCH ?resource=reminders&id=ID&farm=FARM_ID`.

### 5.8 Add photos

Endpoint: `POST ?resource=photos&farm=FARM_ID`.

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `entity_type` | string | yes | `feature`, `animal`, `reminder` or `record`. |
| `entity_id` | number | yes | Id of that item. It must exist. |
| `data_url` | string | yes | Image data URL, for example `data:image/jpeg;base64,...`. PNG, JPEG and WebP are accepted. The data URL must be 3,000,000 characters or less. |
| `thumb_url` | string | no | Optional small image data URL. The server makes one if you leave it out. |
| `caption` | string | no | Up to 120 characters. |
| `taken_at` | date-time | no | ISO date-time for when the photo was taken. |
| `lat`, `lng` | numbers | no | Photo place. Send both or leave both empty. |

The server turns the full image into a smaller JPEG (about 1400 px on the
longest side) and a thumbnail. Photo storage has a quota. The response gives the new photo `id`,
`data_url` path and `thumb_url`. Change the caption with
`PATCH ?resource=photos&id=ID&farm=FARM_ID`. List thumbnails without full images with
`GET ?resource=photos&all=1&thumbs=1&farm=FARM_ID`. Get one full photo with
`GET ?resource=photos&id=PHOTO_ID&farm=FARM_ID`.

```js
const photo = await api('photos', {
  method: 'POST',
  farm: farm.id,
  body: {
    entity_type: 'feature',
    entity_id: area.id,
    data_url: 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    caption: 'North paddock gate',
  },
});

await api('photos', {
  method: 'PATCH',
  id: photo.id,
  farm: farm.id,
  body: { caption: 'North paddock gate, dry' },
});
```

### 5.9 Add many rows from CSV data

Use **Layers → Import CSV** in the editor, or send rows as JSON to
`POST ?resource=import&farm=FARM_ID`. The request body has up to five arrays.
Each array holds row objects. The server checks each row and returns the counts
`features`, `animals`, `records`, `animal_records` and `reminders`, plus
`errors`, `batch_id` and `import_id`. Bad rows are skipped and listed. The call
needs the manage permission (manager in login or CMS mode).

```js
const result = await api('import', {
  method: 'POST',
  farm: farm.id,
  body: {
    features: [
      {
        name: 'South paddock',
        category: 'pasture',
        notes: 'River flat.',
        points: [[-37.6560, 144.7505], [-37.6555, 144.7585], [-37.6590, 144.7590], [-37.6595, 144.7515]],
        gates: [],
      },
    ],
    animals: [
      { eid: '982000099900001', name: 'Bella', species: 'Cattle', sex: 'female', weight_kg: 498, area_name: 'South paddock' },
    ],
    records: [
      { feature_name: 'South paddock', kind: 'grazing', record_date: '2026-12-22', note: 'Placed herd.' },
    ],
  },
});
console.log(result);
```

Field names by array:

| Array | Fields |
| --- | --- |
| `features` | `name`, `category`, `crop_type`, `planted_on`, `harvest_on`, `fence_type`, `asset_type`, `irrigation_type`, `water_supply_type`, `color`, `notes`, `points`, `gates`. `points` and `gates` can be arrays or JSON strings. |
| `animals` | `eid`, `name`, `species`, `sex`, `dob`, `weight_kg`, `health`, `health_notes`, `area_name` (or `area`), `lat`, `lng`. |
| `records` | `feature_name` (or `area_name`), `kind`, `record_date`, `note`, `yield_amount`, `yield_unit`. |
| `animal_records` | `animal_eid` (or `eid`), `kind`, `record_date`, `weight_kg`, `note`, `medicine`, `dose`, `withdrawal_until`. |
| `reminders` | `title`, `kind`, `due_on`, `repeat_days`, `note`, `entity_type`, `entity_ref` (area name or animal eID), `done`. |

Limits: 2000 rows in total. Areas are saved before animals and records, so a
single request can link animals and records to new areas by name. Import also
saves `yield_amount` and `yield_unit` for harvest records, and `medicine`,
`dose` and `withdrawal_until` for animal treatments. Spray, fertiliser and
scouting issue fields are not part of this import. Add those records with
`POST ?resource=records`.

To undo an import, restore its history entry with
`POST ?resource=history&farm=FARM_ID` body `{ "id": import_id }`.

### 5.10 Import map shapes from GeoJSON

Send a GeoJSON `FeatureCollection` to `POST ?resource=geojson&farm=FARM_ID`.
Add `&preview=1` to check the file without saving it.

- Up to 500 features.
- `Polygon` and `LineString` features become areas and fences.
- Each feature needs a non-empty `properties.name`.
- Coordinates use `[longitude, latitude]`.
- A feature name and geometry type that already exists on the farm is skipped
  with `An item named "..." already exists.`. The same name in one file is also
  skipped after the first one.
- `properties.category` defaults to `pasture`. A `LineString` always becomes a
  fence. A `Polygon` with category `fence` becomes a pasture area. Other
  supported properties match section 5.3: `crop_type`,
  `planted_on`, `harvest_on`, `fence_type`, `asset_type`, `irrigation_type`,
  `water_supply_type`, `color`, `notes` (or `description`) and `gates`.

```js
const geojson = {
  type: 'FeatureCollection',
  features: [
    {
      type: 'Feature',
      properties: { name: 'Creek paddock', category: 'pasture', notes: 'Shade along the creek.' },
      geometry: {
        type: 'Polygon',
        coordinates: [[
          [144.7600, -37.6525], [144.7650, -37.6523],
          [144.7660, -37.6560], [144.7608, -37.6568], [144.7600, -37.6525],
        ]],
      },
    },
  ],
};

const check = await api('geojson', { method: 'POST', farm: farm.id, params: { preview: '1' }, body: geojson });
console.log(check);

const saved = await api('geojson', { method: 'POST', farm: farm.id, body: geojson });
console.log(saved);

const undo = await api('geojson-undo', { method: 'POST', farm: farm.id, body: { history_id: saved.import_id } });
console.log(undo);
```

The preview response has `total`, `features`, `skipped`, `items` and `errors`.
Without `params: { preview: '1' }`, the import saves the valid shapes. The import
response has `features`, `skipped`, `errors`, `feature_ids`, `import_id` and
`batch_id`. The undo response has `features` (moved to the bin) and `history_id`.

### 5.11 Restore a full backup

For a test farm, add all data at once from the editor with **Settings → Farm tools → Backup**
or from the API:

1. `GET ?resource=backup&farm=FARM_ID` returns the full farm JSON.
2. Change or build the JSON on a test copy.
3. `POST ?resource=backup&preview=1&farm=FARM_ID` with the JSON shows what will
   change.
4. `POST ?resource=backup&farm=FARM_ID` with the JSON restores it. The server
   keeps a safety snapshot first. This needs a manager in login or CMS mode.

The preview response has the counts for each data type, plus `changes`,
`removed`, `has_farm_settings`, `name`, `version` and `current`. The restore
response has `features`, `animals`, `records`, `reminders`, `animal_records`,
`batch_id` and `snapshot_id`.

```js
const backup = await api('backup', { farm: farm.id });
console.log(backup);

// Change or remove rows on a test copy to preview different data.
const changedBackup = structuredClone(backup);
changedBackup.farm.name = 'Willow Test Farm (preview)';
changedBackup.reminders = [];
const backupPreview = await api('backup', {
  method: 'POST',
  farm: farm.id,
  params: { preview: '1' },
  body: changedBackup,
});
console.log(backupPreview);

const restored = await api('backup', {
  method: 'POST',
  farm: farm.id,
  body: backup,
});
console.log(restored);
```

Do not test restore on a farm with real data.

### 5.12 Use an API token

A manager can create an API token for one farm. Use API tokens only in
server-side jobs. Do not put a token in page HTML or browser JavaScript.

A read token can load data but cannot write. A write token can write the same
resources as an editor, but it cannot manage the farm or tokens, and it cannot
use imports, exports or backups. Send the token in the `Authorization: Bearer
TOKEN` or `X-Farm-API-Token: TOKEN` header. Do not send a browser session cookie
with it.

Set an optional `expires_at` date in `YYYY-MM-DD` form, today or later. List
tokens with `GET ?resource=api-tokens&farm=FARM_ID`. Revoke a token with
`DELETE ?resource=api-tokens&id=TOKEN_ID&farm=FARM_ID`. An expired or revoked
token gets `401` with code `invalid_token`.

Run this example in Node.js, not in the browser page. It builds on the farm and
area from sections 5.2 and 5.3.

```js
const tokenResult = await api('api-tokens', {
  method: 'POST',
  farm: farm.id,
  body: { label: 'Report job', scope: 'read' },
});
console.log(tokenResult.id, tokenResult.scope);

const tokenRead = await fetch(`/farm/api.php?resource=features&farm=${farm.id}`, {
  credentials: 'omit',
  headers: { Authorization: `Bearer ${tokenResult.token}` },
});
const features = await tokenRead.json();
console.log(tokenRead.status, features);

const tokenWrite = await fetch(`/farm/api.php?resource=features&farm=${farm.id}`, {
  method: 'POST',
  credentials: 'omit',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${tokenResult.token}` },
  body: JSON.stringify({
    name: 'Token area',
    points: [[-37.65, 144.75], [-37.65, 144.751], [-37.651, 144.751]],
  }),
});
const denied = await tokenWrite.json();
console.log(tokenWrite.status, denied);

const writeToken = await api('api-tokens', {
  method: 'POST',
  farm: farm.id,
  body: { label: 'Weekly report', scope: 'write', expires_at: '2030-01-31' },
});
console.log(writeToken.id, writeToken.scope, writeToken.expires_at);

const tokenCreate = await fetch(`/farm/api.php?resource=features&farm=${farm.id}`, {
  method: 'POST',
  credentials: 'omit',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${writeToken.token}` },
  body: JSON.stringify({
    name: 'Token paddock',
    points: [[-37.64, 144.74], [-37.64, 144.741], [-37.641, 144.741]],
  }),
});
const createdArea = await tokenCreate.json();
console.log(tokenCreate.status, createdArea.id);

const tokenBackup = await fetch(`/farm/api.php?resource=backup&farm=${farm.id}`, {
  credentials: 'omit',
  headers: { Authorization: `Bearer ${writeToken.token}` },
});
const backupDenied = await tokenBackup.json();
console.log(tokenBackup.status, backupDenied);

const revoked = await api('api-tokens', {
  method: 'DELETE',
  id: writeToken.id,
  farm: farm.id,
});
console.log(revoked);

const revokedRead = await fetch(`/farm/api.php?resource=features&farm=${farm.id}`, {
  credentials: 'omit',
  headers: { Authorization: `Bearer ${writeToken.token}` },
});
const revokedBody = await revokedRead.json();
console.log(revokedRead.status, revokedBody);
```

A token in a shell script:

```sh
curl -H "Authorization: Bearer $FARM_API_TOKEN" \
  "https://example.com/farm/api.php?resource=features&farm=12"
```

## 6. Complete seed example

This script creates a farm, adds an area, an animal and a record, then mounts the
editor on that farm. Run it in a page that can reach the API.

Mode notes:

- **Open mode:** the script stops because the API is read-only. Use login or
  CMS mode to create a farm and data.
- **Login mode:** it works only after sign-in. Remove the `//` from the
  `await signIn(...)` line and set the user name and password. Sign-in needs a
  user who can access all farms, because the script creates a farm. The helper
  gets `X-Farm-CSRF` from the sign-in reply and sends it on every write. The same
  session cookie lets the editor open the new farm.
- **CMS mode:** sign in to the CMS in the same browser first. The helper gets
  `X-Farm-CSRF` from `GET ?resource=auth` and sends it on every write.

The helper functions are the same as in section 5.1.

```html
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/farm/farm-editor.css">
  <style>
    html, body { height: 100%; margin: 0; }
    #farm { height: 100%; min-height: 480px; }
  </style>
</head>
<body data-theme="light">
  <div id="farm"></div>
  <script src="/farm/vendor/aurorabox.min.js"></script>
  <script type="module" src="/farm/seed-example.js"></script>
</body>
</html>
```

Save this module script as `/farm/seed-example.js`:

```js
import { createFarmEditor } from '/farm/farm-editor.js';

const API = '/farm/api.php';
let csrfToken = '';
let csrfReady = false;

async function ensureCsrf() {
  if (csrfReady || csrfToken) return;
  const url = new URL(API, window.location.href);
  url.searchParams.set('resource', 'auth');
  const response = await fetch(url, {
    credentials: 'same-origin',
    headers: { 'X-Farm-Request': '1' },
  });
  const token = response.headers.get('X-Farm-CSRF');
  if (token) csrfToken = token;
  if (response.status === 401) throw new Error('Sign in is required.');
  csrfReady = response.ok;
}

async function signIn(username, password) {
  const url = new URL(API, window.location.href);
  url.searchParams.set('resource', 'auth');
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-Farm-Request': '1' },
    body: JSON.stringify({ username, password }),
  });
  const token = response.headers.get('X-Farm-CSRF');
  if (token) {
    csrfToken = token;
    csrfReady = true;
  }
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    throw new Error(payload.error || `Request failed (${response.status})`);
  }
  return response.json();
}

async function api(resource, { method = 'GET', id, farm, body, params = {}, retry = true } = {}) {
  if (method !== 'GET' && method !== 'HEAD') await ensureCsrf();
  const url = new URL(API, window.location.href);
  url.searchParams.set('resource', resource);
  if (id !== undefined) url.searchParams.set('id', String(id));
  if (farm !== undefined) url.searchParams.set('farm', String(farm));
  for (const [key, value] of Object.entries(params)) url.searchParams.set(key, String(value));
  const headers = { 'X-Farm-Request': '1' };
  if (csrfToken) headers['X-Farm-CSRF'] = csrfToken;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  const response = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const next = response.headers.get('X-Farm-CSRF');
  if (next) csrfToken = next;
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    if (retry && response.status === 403 && payload.code === 'csrf_failed'
        && method !== 'GET' && method !== 'HEAD') {
      csrfToken = '';
      csrfReady = false;
      return api(resource, { method, id, farm, body, params, retry: false });
    }
    throw new Error(payload.error || `Request failed (${response.status})`);
  }
  return response.status === 204 ? null : response.json();
}

// Login mode only: sign in before the first write.
// await signIn('manager', 'your-password');

const farm = await api('farms', {
  method: 'POST',
  body: { name: 'Willow Test Farm', timezone: 'Australia/Melbourne' },
});

const area = await api('features', {
  method: 'POST',
  farm: farm.id,
  body: {
    name: 'North paddock',
    category: 'pasture',
    points: [[-37.6505, 144.7510], [-37.6500, 144.7565], [-37.6530, 144.7580], [-37.6538, 144.7535]],
    gates: [{ at: 0.12, width: 3.6, swing: 'in', hinge: 'left' }],
  },
});

const cow = await api('livestock', {
  method: 'POST',
  farm: farm.id,
  body: { eid: '982000012345671', name: 'Daisy', species: 'Cattle', area_id: area.id },
});

await api('records', {
  method: 'POST',
  farm: farm.id,
  body: { feature_id: area.id, kind: 'grazing', record_date: '2026-12-22', note: 'Placed herd.' },
});

history.replaceState(null, '', `?farm=${farm.id}`);
const editor = createFarmEditor(document.getElementById('farm'), {
  apiUrl: API,
  iconsUrl: '/farm/icons',
});
```

## 7. Check before you go live

- Use a new farm for your data. Keep real farms out of tests.
- Set `apiUrl` and `iconsUrl` to the URL paths your web server serves.
- Pick a unique `storageKey` if two editors share one origin.
- Set the API auth mode (`login` or `cms`) in `core/config.local.php`, and give each
  user the narrowest role they need. Open mode is read-only and is for local
  viewing only.
- Do not use open mode on a public site with real data.
- Check the page at phone and desktop widths. The editor fits its mount element.
- Call `editor.destroy()` when you remove the editor from the page.

## 8. Production checklist

- **Use HTTPS.** Serve the host page, the `/farm` files and `api.php` over HTTPS. Do not mix HTTP and HTTPS. HTTPS protects the login cookie, CSRF token and API token in transit.
- **Set a Content Security Policy.** Send a `Content-Security-Policy` header on the host page. Start with this header:

  ```text
  Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' https://tile.openstreetmap.org https://server.arcgisonline.com data: blob:; connect-src 'self'; font-src 'self'; worker-src 'self'; object-src 'none'; base-uri 'self'
  ```

  - `script-src`: keep page scripts in files, as the section 2 and section 6 examples do.
  - `style-src`: `'unsafe-inline'` is needed for the example `<style>` block and the editor's inline `style` attributes.
  - `img-src`: add each map tile host you use and your icon host if it is on another origin. The built-in tile hosts are `tile.openstreetmap.org` and `server.arcgisonline.com`. See section 4.3 for custom tiles.
  - `connect-src`: your origin serves `api.php`. Add any remote source your host page calls.
  - Check the browser console for blocked requests after each policy change.
- **Keep API tokens private.** Use tokens only in server-side jobs. Never put a token in page HTML, browser JavaScript, a URL, a log or source control. Give each token the narrowest scope and an expiry date. Revoke a token when you no longer need it or when it leaks. Send the token in the `Authorization` header without a browser cookie. See section 5.12.

## 9. Troubleshooting

- **The mount is blank.** The mount element needs a height. Load `farm-editor.css`, check `apiUrl` and `iconsUrl`, and read the browser console.
- **The console shows Content Security Policy errors.** Add the blocked host or directive to the header in section 8. Keep scripts in files; do not add `'unsafe-inline'` to `script-src`.
- **A request returns `401`.** The API token is missing, expired or revoked, or the login session has ended. Send a valid token or sign in again.
- **A request returns `403`.** A read token cannot write, and a write token cannot use backups, imports, exports or token management. Use a manager session for those jobs.
- **The editor calls the wrong URL.** `apiUrl` defaults to `api.php` relative to the page. Set `apiUrl` and `iconsUrl` to the paths your server serves.
- **Two editors on one page show the same state.** Give each editor a different `storageKey`.
