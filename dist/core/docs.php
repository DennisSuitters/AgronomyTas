<?php
declare(strict_types=1);

/*
 * Public documentation pages for AgronomyTas.
 * Works without JavaScript and without sign-in so the login page can link here.
 * Page slugs are read from ?page=slug. A clean URL such as docs/getting-started
 * can be rewired to this file by the router and .htaccess.
 */

require_once dirname(__DIR__) . '/lib/FarmRuntime.php';
require_once dirname(__DIR__) . '/lib/FarmPage.php';

$config = FarmRuntime::loadConfig();
$base = FarmRuntime::baseUrl($config);
$user = null;
$authMode = strtolower(trim((string) ($config['auth']['mode'] ?? 'login')));
if (($authMode === 'login' || $authMode === 'cms') && FarmRuntime::isInstalled()) {
    try {
        [$store, $accounts, $access, $pdo] = FarmRuntime::openApp($config);
        $user = $access->user();
    } catch (Throwable) {
        $user = null;
    }
}

/** Add stable heading IDs, section anchors and focusable table regions. */
function docsDecorate(string $html, string $base = ''): string
{
    if ($base !== '') {
        $html = str_replace('{{base}}', $base, $html);
    }
    $used = [];
    $html = preg_replace_callback('/<h([23])>(.*?)<\/h\1>/s', static function (array $match) use (&$used): string {
        $plain = trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $plain));
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'section';
        }
        $baseSlug = $slug;
        $count = 2;
        while (isset($used[$slug])) {
            $slug = $baseSlug . '-' . $count;
            $count += 1;
        }
        $used[$slug] = true;
        $label = 'Link to section: ' . $plain;
        return '<h' . $match[1] . ' id="' . htmlspecialchars($slug, ENT_QUOTES) . '">'
            . $match[2]
            . ' <a class="docs-anchor" href="#' . htmlspecialchars($slug, ENT_QUOTES) . '" aria-label="'
            . htmlspecialchars($label, ENT_QUOTES) . '">#</a>'
            . '</h' . $match[1] . '>';
    }, $html) ?? $html;
    $html = preg_replace_callback(
        '/<div class="table-wrap">([\s\S]*?)<\/div>/',
        static function (array $match): string {
            $label = 'Scrollable table';
            if (preg_match('/<th[^>]*>(.*?)<\/th>/s', $match[1], $head)) {
                $text = trim(html_entity_decode(strip_tags($head[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text !== '') {
                    $label = $text . ' table';
                }
            }
            return '<div class="table-wrap" role="region" aria-label="'
                . htmlspecialchars($label, ENT_QUOTES) . '" tabindex="0">' . $match[1] . '</div>';
        },
        $html,
    ) ?? $html;
    return $html;
}

$pages = [
    'getting-started' => [
        'title' => 'Getting started',
        'summary' => 'Install the app, sign in and open the example farm.',
        'body' => <<<'HTML'
<p>AgronomyTas is a farm map editor with livestock records, grazing rotation, reminders, photos, reports, sharing and backups.</p>

<h2>Requirements</h2>
<ul>
    <li>PHP 8.0 or newer with PDO MySQL, sessions, JSON, mbstring, OpenSSL, password hashing and secure random bytes.</li>
    <li>MySQL 8.0 or MariaDB 10.4.</li>
    <li><code>mail()</code> is optional. It is needed for password resets and email sign-in codes. For local use, write mail to a log file with <code>mail.log_file</code>.</li>
</ul>
<p>The install and sign-in pages check these requirements. They show a warning if something is missing and warn when JavaScript is off.</p>

<h2>Install</h2>
<ol>
    <li>Open the site root in a browser.</li>
    <li>On a fresh copy, the app opens the install page.</li>
    <li>Enter the database details and the first manager account.</li>
    <li>The installer creates the database when needed, writes <code>core/config.local.php</code>, creates the tables and adds the example farm.</li>
    <li>Sign in with the new manager account.</li>
</ol>
<p>To use an existing database configuration, copy <code>core/config.example.php</code> to <code>core/config.local.php</code> and set the database login before you open the install page.</p>

<h2>Sign in</h2>
<p>The sign-in page asks for a username and password. A manager can create accounts or reset a password for you.</p>
<ul>
    <li>Choose <strong>Forgot your password?</strong> to get a one-time reset link by email.</li>
    <li>If email two-step sign-in is on for your account, you enter a 6-digit code from your email after your password.</li>
    <li>Choose <strong>Sign out</strong> to end your session and remove saved browser farm data.</li>
</ul>

<h2>Example farm</h2>
<p>A new database gets an example farm with areas, fences, gates, animals, records, reminders and rainfall. It also has example photos, share links, a backup snapshot, an API token, a webhook and alert history. It shows the main features without any setup.</p>
<p>A manager can give you access to this farm. Use a normal account to edit data.</p>

<h2>Server routing</h2>
<p><code>index.php</code> is the only PHP file in the app root. The other pages, the API, the router and the config files are in <code>core/</code>. Serve the folder with <code>index.php</code> (or <code>core/router.php</code>), Apache with the included <code>.htaccess</code>, or Nginx. The router and the rewrite rules keep editor files behind sign-in. The sign-in page, install page and documentation stay public.</p>
<p>Clean URLs use mod_rewrite rules in <code>.htaccess</code> or the same routes in <code>core/router.php</code>: <code>/login</code>, <code>/install</code>, <code>/account</code>, <code>/users</code>, <code>/users/5</code>, <code>/reports</code>, <code>/chemical-stock</code>, <code>/feed-stock</code>, <code>/equipment</code>, <code>/sensors</code>, <code>/soil</code>, <code>/rainfall</code>, <code>/plants</code>, <code>/photos</code>, <code>/docs</code> and <code>/docs/map</code>. Old <code>.php</code> addresses such as <code>/login.php</code>, <code>/account.php</code> and <code>/docs.php?page=map</code> redirect to the clean URL. The old <code>/preferences</code> and <code>/features</code> pages now open the <strong>Site settings</strong> group on the Settings page.</p>
<p>Unknown addresses and missing pages show a short page-not-found screen with links to the map, sign in and docs.</p>
<h2>Nginx example</h2>
<p>Use this <code>server</code> block as a starting point. Set the folder, server name and PHP-FPM socket for your server. The first locations hide private files and allow only the internal rewrite to run <code>core/router.php</code>. Static files go through <code>core/router.php</code> so the sign-in gate still runs. Clean URLs and missing paths also go to <code>core/router.php</code> with the <code>file</code> query used by the Apache rules.</p>
<pre class="code-box"><code>server {
    listen 80;
    server_name farm.example.test;
    root /var/www/AgronomyTas;
    index index.php;

    location = /core/router.php {
        internal;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    location ^~ /core/ { return 404; }
    location ^~ /lib/ { return 404; }
    location ^~ /bin/ { return 404; }
    location ^~ /tests/ { return 404; }
    location ^~ /updates/ { return 404; }
    location ^~ /uploads/login/ { return 404; }
    location ~ ^/vendor/aurora-toasts/(?!(?:auroratoasts|aurora-toastr)\.(?:mjs|js|css)$) { return 404; }
    location ~ ^/(config(\.local|\.example)?\.php|schema\.(sql|php))$ { return 404; }

    location ~* \.(?:js|mjs|css|svg|png|jpe?g|webp|gif|ico|json|webmanifest|txt|html|map|woff2?|ttf|wasm|pdf)$ {
        rewrite ^/(.*)$ /core/router.php?file=$1 last;
    }

    location / {
        try_files $uri $uri/ /core/router.php?file=$uri&amp;$args;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
}</code></pre>
<p>Copy the same <code>server</code> block into a second <code>server</code> block with <code>root /var/www/AgronomyTas/dist;</code> to serve the built <code>dist/</code> folder.</p>
<h2>Read-only access</h2>
<p>Ask a manager for a Viewer account to look at the example farm without changes. A Viewer can read farm data, maps, records and reports, but cannot change data. Use <strong>Sign out</strong> to end your session. The seeded share links, API token and other examples do not expire, so the showcase stays valid.</p>
HTML,
    ],

    'example-farm' => [
        'title' => 'What is in the example farm',
        'summary' => 'The seeded farm, photos, share links, backup snapshot, API token, webhook and alert history.',
        'body' => <<<'HTML'
<p>A new install seeds one example farm with the data and showcase items below. A manager can give your account access to this farm.</p>

<h2>Farm data</h2>
<ul>
    <li>14 areas and fences, such as North Pasture, East Orchard, Home Crop Block and the pivot irrigator.</li>
    <li>10 animals, including Daisy, Bella and Storm.</li>
    <li>Area records, animal records, six reminders, rainfall rows and two treatment withdrawal rules.</li>
    <li>Saved farm settings, map style and example history rows.</li>
</ul>

<h2>Photos</h2>
<p>Two example photos are seeded with the data URL stored in the row, so setup needs no photo folder.</p>
<ul>
    <li><strong>East Orchard</strong> feature photo: “Apple rows in the orchard.” Open the area or its print sheet.</li>
    <li><strong>Daisy</strong> animal photo: “Daisy in North Pasture.” Open the animal or its print sheet.</li>
</ul>
<p>Both show in the photo block and the main photo list.</p>

<h2>Share links</h2>
<p><strong>Layers → Saved views</strong> lists two example share links for managers. Both never expire.</p>
<ul>
    <li>“Whole farm view (example)” shows the pasture, crop and garden layers.</li>
    <li>“Crop and garden (example)” shows the crop and garden layers and hides notes.</li>
</ul>
<p>For each link, the list shows expiry, creator, layer scope, hidden notes, passcode state and use count. Manager accounts can also see visitor IP addresses.</p>

<h2>Backup snapshot</h2>
<p><strong>Settings → Farm tools → Backup → Snapshots</strong> lists one snapshot: “Example snapshot after setup”, made at setup. It holds the example farm with both photos. A manager can view this list, restore it or delete it.</p>

<h2>API token and webhook</h2>
<p>These are manager-only items. Other roles cannot open them.</p>
<ul>
    <li>One read-only API token: “Weather app (example)”. It has no expiry date.</li>
    <li>One webhook: “Farm alerts (example)” with test URL <code>https://alerts.example.test/hooks/agronomy</code> and last status 200.</li>
</ul>

<h2>Alert history</h2>
<p>Two alert delivery rows are seeded: one email and one webhook, both with status “sent” and two items. The example farm shows a last-sent time in <strong>Settings → Farm tools → Outside-editor alerts</strong>. Managers can read this status.</p>

<h2>Viewer account limits</h2>
<ul>
    <li>A Viewer account can open only the farms that a manager allows. Other farms are refused.</li>
    <li>It can read farm data, maps, records, reports and plant information, but cannot add or change farm data unless a manager gives it the plant option.</li>
    <li>It cannot open the users page, site settings, sign-in log, active sessions, API tokens, webhooks, share link list or backups.</li>
    <li>It does not publish presence.</li>
    <li>Use <strong>Sign out</strong> in the map panel or the page menu to end the session. Sign out returns to the sign-in page.</li>
</ul>
HTML,
    ],

    'map' => [
        'title' => 'Map editor basics',
        'summary' => 'Areas, fences, gates, labels, saved views, map styles and offline maps.',
        'body' => <<<'HTML'
<p>The map is the main workspace. The left panel lists the farm, worklist, search and layers for map content. The map toolbar has quick actions such as location, offline save, reports, share and print.</p>

<h2>Panels and the map</h2>
<p>Each side panel has a handle on the map edge. Click the handle to hide or show the panel. Drag the handle to change the panel width. The arrow on the handle shows the direction it moves.</p>
<p>With a handle in focus, press the left or right arrow key to change the panel width by 16 px, or hold Shift for 64 px. Press Home, or double-click the handle, to go back to the default width. On a window at least 1101 px wide, the <strong>Reset layout</strong> button in the map toolbar shows both panels at their default widths. Hover or focus a handle to see its name and shortcut, and its width while the panel is open. Press <strong>Esc</strong> to close a tip. On a touch screen, press and hold the handle to see its tip; a quick tap does not leave a tip open.</p>
<p>Press <strong>[</strong> to hide or show the left panel, or <strong>]</strong> to hide or show the right panel. The <strong>Map only</strong> button in the map toolbar hides both panels, and a second click shows them again.</p>
<p>Your user name and role sit at the top left of the right panel. The <strong>Theme</strong> dropdown on the same line switches between <strong>Light</strong>, <strong>Dark</strong> and <strong>High contrast</strong>. When you are signed in, the editor remembers your choice on your user account. Without an account, it remembers the choice in this browser.</p>
<p>The editor remembers each panel's open or closed state and width in this browser. A wide screen and a smaller screen keep separate choices. When the window gets smaller, the editor shrinks a panel that would leave less than 240 px for the map. If a panel that holds the focus closes, focus moves to its handle. On a narrow screen the left list slides over the map, and the right handle is available from 701 px up.</p>

<p>Reports open in their own <strong>Reports</strong> page at <code>/reports</code>. Rain records have their own <strong>Rainfall log</strong> page at <code>/rainfall</code>. All farm photos have their own <strong>Photos</strong> page at <code>/photos</code>. Plants open on their own <strong>Plants</strong> page at <code>/plants</code>; the old <code>/plant-settings</code> address still opens the same page. All signed-in users can read plant information. A manager edits plants directly. A manager can tick <strong>Allow this user to manage plants</strong> on a user edit page; that user can send plant changes, which wait in <strong>Plant changes for approval</strong> for a manager to approve or reject. Add or edit each garden, crop, tree or shrub plant with sub species or cultivar, group, growing season, regions, soil types and pH, water needs, shade needs, spacings, days to harvest, average full height, years to first fruit, years to full size, life span and companion plants. Built-in plants start with guides for Australian and southern hemisphere conditions, using public OpenPlantDB care data and Atlas of Living Australia native records; use <strong>Edit</strong> to adjust them or <strong>Reset details</strong> to return to the built-in guide. Use <strong>Duplicate</strong> to copy a plant, and <strong>Plant groups</strong> to add or rename groups; group changes use the same approval queue. Plants and plant groups are included in backup export and restore and use <code>?resource=plant-types</code> and <code>?resource=plant-groups</code>; managers use <code>?resource=plant-type-changes</code> for waiting changes. The backup and offline tools open in the <strong>Farm tools</strong> section of the <strong>Settings</strong> page at <code>/account</code>. Manager tools, including feature flags, app updates, the weather API key and the login page background, are in the <strong>Site settings</strong> group on that same page. The report buttons on the map toolbar still open reports.</p>

<h2>Areas, fences and assets</h2>
<p>Every shape is an area or a fence line. Categories are pasture, crop, garden, building, road, fence, other, water, structure and irrigator.</p>
<ul>
    <li><strong>Areas</strong> are closed shapes. They have a category, name, notes and a measured area.</li>
    <li><strong>Fences</strong> are lines. They have a fence type, name, notes and a measured length.</li>
    <li><strong>Crops</strong> can store a crop type and planting and harvest dates.</li>
    <li><strong>Water and irrigation</strong> items can store a type and maintenance records.</li>
    <li><strong>Other</strong> items cover farm assets that do not fit another category.</li>
</ul>
<p>Use the draw tools to add a new area or fence. Edit vertices to change a shape. Use <strong>Divide</strong> or <strong>Merge</strong> to split or join areas. Division lines follow the existing boundary. Hold <strong>Ctrl</strong> or <strong>Cmd</strong> and click an area to add it to the selection, or click it again to remove it. Selected areas show their point handles. Shared corners show a small link mark on the map. A point shared with another area moves there too only when both areas are selected. When several areas are selected, use <strong>Edit one point</strong> to type exact coordinates for one point of one selected area. The <strong>Shared points and edges</strong> block lists shared boundaries and warns about an area that is not selected. Use <strong>Fit selection</strong> to frame every selected item, and <strong>Zoom to point</strong> to move the map close to one point. Use <strong>Link to neighbour corner</strong> to join a point to a nearby corner of another area again. To divide along a boundary edge, choose <strong>Follow a boundary edge</strong>. Only a manager can delete shapes.</p>

<h2>Garden beds, plantings and harvests</h2>
<p>Garden bed presets fill the bed details before you place the bed. Click <strong>Place Garden Bed</strong> with the other add buttons to show the preset list, choose a preset, then click the map. Garden and crop areas can store garden status, bed type, height, material, sun exposure, soil type and pH, mulch, enclosure and frost protection. Tree and shrub areas store a plant type and planted date, with a round canopy handle. A copy can use a row or grid layout, mirror, gap and row spacing; a garden or crop bed copy can also copy its active plantings, with an option to use today as the planted date. A grid makes up to 40 copies.</p>
<p>Select a garden or crop area to add plantings in the <strong>Plantings</strong> block: crop, variety, count, planted date, expected harvest date, spacing, status, days between picks and notes. Each row shows its harvest plan, ready state, planned pick dates and harvest log totals. The <strong>+</strong> button on a bed label opens the plantings panel on the map: add, edit or remove plantings, <strong>Log</strong> a harvest, <strong>Pick</strong> or <strong>Harvest</strong>, <strong>Plant again</strong>, <strong>Use about N plants</strong>, and <strong>Pick all ready</strong> or <strong>Harvest all ready</strong> when more than one planting is ready. The form checks the plant count against bed size and spacing, warns about crop rotation and companion or keep-apart plants, and lists every plant name.</p>
<p>Cut-and-come-again plants show pick dates from the plant days between harvests or the planting's own <strong>Days between picks</strong> value. The <strong>Planting calendar</strong> report groups plant, pick and harvest dates by month. The <strong>Pick list</strong> report lists ready and due plantings for the next seven days. Due planting harvests also appear in the <strong>Worklist</strong> and <strong>Reminders</strong>; clicking one opens the bed plantings panel. A harvest log entry stores date, count, weight in kg and notes. Plantings, harvest logs and irrigation zones use <code>?resource=garden-plantings</code>, <code>?resource=garden-harvests</code> and <code>?resource=irrigation-zones</code>.</p>
<p>Every area also has an <strong>Irrigation zones</strong> block with zone name, water asset, irrigation type, emitter rate, run minutes, interval days, start time and active state. Each area sheet has an <strong>Edit lock</strong> block to lock editing for 15 minutes, and a <strong>Planning calculators</strong> block for perimeter or fence length and cost, plant count from plant and row spacing, and water litres and run time from a water target and total flow.</p>

<h2>Gates</h2>
<p>Add gates to an area boundary or a fence line. Each gate has a width in metres, a swing direction and a hinge side. Select a gate on the map or use its numbered Gate row in the right panel. The selected gate has a ring, a Gate name or number tag on the map, and a selected row that names the gate in the right panel. Drag a gate on the map to move it, or choose an edge and set the distance from its corner in metres. Step buttons move the gate 0.5 m along the boundary. Gate details store a name, notes or access note, gate type, hinge type, lock type and condition log. A condition log entry can include a photo, and the selected gate shows the areas that touch it and its own history of saved changes. A service reminder date opens a linked maintenance task, and completing the task sets the last service date, also after the gate is renamed. Copy gate link copies a link to that gate, and Zoom to gate centres the map on it. The gate list and map show its width, and the list warns when a gate is wider than the edge under it, overlaps or sits too close to another gate, or has a due service. Select gates with the row checkboxes to apply one type, condition or lock change in bulk. Search gates by name, type, condition or service. The <strong>Gate inspection report</strong> lists every gate with its condition, service state, connections and notes, and can change condition and notes, add a photo, and save all changes at once. Escape clears the gate selection.</p>
<p>A gate keeps its place when an area is divided or merged: it moves to the nearest new boundary. A gate is removed when no boundary runs near it.</p>

<h2>Labels and layers</h2>
<p>Open <strong>Layers</strong> to show or hide categories and change labels. The <strong>Labels</strong> choice has three settings:</p>
<ul>
    <li><strong>On hover:</strong> a name shows while the pointer is over the item.</li>
    <li><strong>Always:</strong> every item with room shows its name. A corner note shows how many names are hidden.</li>
    <li><strong>Off:</strong> no names show.</li>
</ul>
<p><strong>Names only</strong> makes labels one short line. Each layer row has an <strong>Aa</strong> button to turn that layer's labels on or off. The map <strong>L</strong> key steps through the label choices. A touch screen shows a name on a tap or a long press.</p>
<p>Open areas that overlap are listed as overlap warnings. Pick a warning to open the first area.</p>

<h2>Saved views and map styles</h2>
<p>Save the current map position and zoom as a named view. A farm keeps up to 20 views. Open a view to move the map there, or create a read-only link from a view.</p>
<p>Switch the base map between satellite and streets. The farm stores its area and distance units, time zone, label choice and saved views, so other users see the same setup.</p>

<h2>Search and location</h2>
<p>Global search finds areas, fences, animals, records, notes, reminders and saved views. Use <strong>My location</strong> to show your position on the map. Use <strong>Fit</strong> to show the whole farm.</p>

<h2>Offline maps</h2>
<p><strong>Save offline</strong> stores the current map tiles in this browser for use without a network. It refuses a view over 500 tiles or 50 MB, so a refused save keeps the old map. Saved maps expire after 7 days.</p>
<p><strong>Offline map area</strong> saves a named box and zoom range. Refresh it to download tiles again, or remove it to delete tiles no other saved area uses.</p>
HTML,
    ],

    'livestock' => [
        'title' => 'Livestock and records',
        'summary' => 'Animals, treatments, withholding, area records, equipment, sensors, stock, reminders, rainfall and photos.',
        'body' => <<<'HTML'
<p>The editor keeps animal records, area records, reminders, rainfall and photos. Lists load in pages with a <strong>Load more</strong> button.</p>

<h2>Animals</h2>
<ul>
    <li>Each animal has an eID, name, species, sex, date of birth, weight, target weight and health state (healthy, watch, sick or treatment). When you change an eID, the old tag moves to tag history and a scan of an old tag still finds the animal.</li>
    <li>The Livestock panel has an eID scan box. Scan with a USB or Bluetooth reader that acts as a keyboard, or type the eID. A known eID opens that animal. A new eID starts a new animal record with the eID filled in. In the animal form, keep the eID field focused to scan directly into it.</li>
    <li><strong>USB reader</strong> connects a USB serial reader in Chrome or Edge. Choose 9600 or 115200 baud, then select the reader in the browser dialog. Bluetooth readers that use a serial or HID keyboard profile type into the scan box. Other Bluetooth tag readers need their own app.</li>
    <li>Assign an animal to an area. Animals show on the map at their saved position.</li>
    <li>Animals keep a status (active, sold, dead or transferred), a status date, a note, and dam and sire links.</li>
    <li>Animal movements record birth, purchase, sale, death, transfer and area moves. A movement can also store a waybill or NVD number, truck or trailer and driver or carrier. Editing a movement rebuilds the animal's area, position and status from the remaining movements.</li>
    <li>Use <strong>Saved destinations</strong> in the eID report or the animal Movements block to store sale yards, abattoirs and properties with an optional type, PIC and contact. Saved destinations show as choices in movement note fields. A new destination in the eID report exit form is added to the list.</li>
    <li>Bulk edit changes the selected animals. Bulk treatment adds one record to each selected animal.</li>
</ul>

<h2>Treatment and withholding</h2>
<ul>
    <li>Treatment records keep the medicine, dose and meat and milk withdrawal end dates.</li>
    <li>Store medicine rules by species in <strong>Treatment withdrawal rules</strong>. A new treatment fills withdrawal dates from a matching rule.</li>
    <li>A treatment with a matching rule adds a <strong>Second dose</strong> reminder and a <strong>Check after withdrawal</strong> reminder.</li>
    <li>Animals in withdrawal show a <strong>Withdrawal until</strong> badge. A sale, death or transfer asks for confirmation before it saves.</li>
</ul>
<p>Reports include the herd report, weight and withdrawal report, medicine report and treatment register. Each can be filtered, printed or exported as CSV.</p>
<p><strong>eID movement &amp; clearance</strong> opens from the reports panel. It works on the selected animals, or on all active animals when none are selected. Scan an eID in the report, or tick animals in the Livestock list, to add or remove animals. The eID report lists each selected animal with its health, withdrawals, movements and treatments. It has From, To, Animal status and Movement type filters. It prints with the farm PIC and ABN and exports CSV for sale yards, abattoirs and slaughter houses. Use Export full CSV for one row for each movement, treatment and weight. Use Record sale or transfer in the report to add a sale or transfer movement to each selected animal at once. Add the date, a destination note and optional waybill, truck and driver details. The report asks once for all selected animals still in withdrawal. The report updates the animal status to sold or transferred. Saved destinations show as choices in movement note fields.</p>
<p>The <strong>Soil &amp; nutrition</strong> page at <code>/soil</code> keeps lab tests in one place for the whole farm, one area or one monitoring section. Each test holds the lab name, sample reference, sampled, received and next due dates, an optional map point, notes and one or more depth rows with depth start and end in cm, pH, organic carbon, N, P, K, S, Ca, Mg, lime requirement and a note. Add lime and fertiliser inputs for each area and optional section with date, kind, product, quantity, unit, nutrient percentages and lime equivalent percent. The page shows lime recommendations, the suggested t/ha rate, the remaining lime gap, a plain advice line, fertiliser nutrient totals and harvest yield against inputs by area and year. Soil test markers with a pH label show on the map. Use <strong>Import lab CSV</strong>, <strong>Download sections CSV</strong>, <strong>Download soil CSV</strong>, <strong>Print report</strong> and <strong>Add reminder</strong> on a test with a next due date. Soil tests and inputs are included in backup export and restore and use <code>?resource=soil-tests</code>, <code>?resource=soil-applications</code> and <code>?resource=soil-summary</code>. Add, Edit and Delete for soil lab tests and soil inputs wait in the offline queue when the connection is down and survive an offline reload.</p>
<p>Monitoring sections also show linked soil tests, soil inputs, pest records, check reminders and a change history list. Set a last checked date and next check date, add a check reminder or follow-up task, and link pest or area records to a section. Check several sections to apply one grade or type, copy them to another area, merge them into one box or delete them. The editor warns when two sections in one area overlap. Use the <strong>Section labels</strong> control to show all labels, the selected section only, labels when zoomed in, or no labels. Records filter by section with <code>?resource=records&amp;section=ID</code>.</p>
<p>In an area or pasture form, <strong>Monitoring sections</strong> places cross-hatched sections inside the area for pests, bad soil or problem weeds. Pick the type, grade 1 to 5, width and height in metres, then click <strong>Place on map</strong> and click inside the area. Grades run from pale yellow for mild to dark red for severe. Select a section on the map, in the right panel list, or in the area's section list. A selected section shows corner resize handles and a round rotation handle. Drag the section to move it, drag a corner handle to resize it, or drag the round handle to turn it. You can also change its type, grade, width, height, rotation, name or notes as the patch worsens or improves. The whole section stays inside its parent area. Monitoring sections use <code>?resource=area-sections</code>, are included in backup export and restore, and their add, edit and delete actions wait in the offline queue and survive an offline reload.</p>
<p>The <strong>Equipment and fuel</strong> page stores tractors, implements, irrigators, loaders, telehandlers, skid steers, forklifts, excavators, dozers, graders, backhoes and tractor backhoe attachments, vehicles and ATVs, trailers, slashers, mowers, mulchers, ploughs, cultivators, disc harrows, rotary hoes, rippers, rollers, seeders, spreaders, post hole diggers, post drivers, carry-alls, sprayers, harvesters, balers, bale wrappers, hay rakes, feed mixers, water carts, mobile stock yards, grain augers, wood chippers, log splitters, stump grinders, Lucas mills, bandsaw mills, traditional saw mills and other farm machines with brand, model number, serial number, registration, status, meter hours or kilometres, fuel type, service intervals, last service and next service due hours and dates, purchase, warranty, insurance and map size and rotation. Equipment icons show a machine shape for each type on the map. Drag an icon to move it, or use <strong>Place on map</strong>. Select an icon and drag the round handle to rotate it. Click empty map space to clear the selection. In the map workspace, <strong>Add Equipment</strong> sits with the add buttons and shows the <strong>Equipment</strong> dropdown. Pick a machine or <strong>New equipment (empty box)</strong>, then click the map. After placement, the machine form opens in the right panel. Edit its name, type and other details there, then save to update the icon and details. Machines with the same name stay separate. Search the equipment picker by name, type, brand or registration. Equipment types are grouped by farm job. Unsaved panel edits ask before they are discarded. The panel has quick actions to log a meter reading, add a service record and change status. Use the Layers panel to filter machines on the map by type or status, and Print equipment map to print the filtered map and machine list. Undo the last map move, turn or delete with Undo or Ctrl+Z. With a machine selected, arrow keys move it, Q and E turn it, and Delete removes it. Touch screens use larger hit areas. CSV import shows a clear problem for an unsupported equipment type. Service records and history entries are kept for each machine. <strong>Fuel stock</strong> stores fuel type, quantity, unit, tank capacity, low stock level, supplier, delivery date and price. <strong>Record fuel in/out</strong> adds a delivery or a use and adjusts stock. A use links a machine, area and meter reading. <strong>Log meter</strong> records a quick meter reading and keeps meter history. Service, warranty, insurance, registration, low fuel and over-capacity alerts appear on the page, in the Worklist and in the daily digest. The cost and usage report shows service, fuel, hours used, downtime and cost per hour or km. Records can link a machine, operator and hours used. Equipment, service, fuel stock, fuel records and meter readings wait in the offline queue, and CSV import and export cover equipment, service and fuel data.</p>
<h2>Sensors</h2>
<p>The <strong>Sensors</strong> page at <code>/sensors</code> lists each registered device with its latest values, units, last reading time, health warnings and open alerts. Use <strong>Add sensor</strong> or <strong>Edit</strong> to set the device ID, name, type, status, area, location, latitude, longitude, stale-after minutes, units and unit conversions. Conversions map a raw metric to a target metric with a scale, offset and unit; readings also get <code>dew_point_c</code> when temperature and humidity are present. Health marks a sensor as stale when its latest reading is older than its stale-after minutes, low battery below 20% or weak signal below -100, and these warnings join the Worklist and daily digest. Sensor markers show on the map at the sensor position, or at the linked area centre when no position is set.</p>
<p>Use <strong>Alert thresholds</strong> to set low and high limits. <strong>Acknowledge</strong>, <strong>Snooze 24 h</strong> and <strong>Resolve</strong> update open alerts; snoozed alerts stay out of the digest until the snooze ends. <strong>Reading history</strong> filters by sensor, metric and date and draws a simple bar chart and table; the CSV buttons export readings and alerts.</p>
<p>The API registers devices with <code>POST ?resource=sensors</code>, stores readings with <code>POST ?resource=sensor-readings</code> as single rows or batches, filters history with <code>GET ?resource=sensor-readings</code> and manages limits and alerts with <code>?resource=sensor-thresholds</code> and <code>?resource=sensor-alerts</code>. Batch readings are applied in time order and backdated readings do not change alert state for newer data. A repeated <code>Idempotency-Key</code> header or <code>idempotency_key</code> returns the first result without a new row. API tokens with write scope can send readings; share links cannot read or write sensor resources.</p>
<p>In <strong>Settings → Scheduled sensor import</strong>, a manager can turn on a source: Sensor.Community country feed or Open-Meteo air quality with latitude and longitude, a sensor limit and an interval. <strong>Run import now</strong> saves the form and runs only when the schedule is on. Run <code>php bin/sync-sensors.php</code> from cron; imported devices and readings use stable IDs so repeats are skipped. <code>--force</code> skips the interval check, not the enabled check. Old sensor readings are pruned after <code>FARM_RETENTION_SENSOR_READINGS_DAYS</code> (default 365 days). Sensors, readings, thresholds and alerts are included in backup export and restore.</p>
<p>The <strong>Chemical stock</strong> page stores product name, active ingredient, batch, quantity, unit, low stock level, expiry date, default rate, re-entry days and withholding days. It shows low stock and expiry warnings, and the daily digest includes them. A treatment can link to a chemical, fill the product, rate and dates from the preset, subtract the used quantity, and restore the quantity on edit or delete. A treatment cannot use more stock than is available. The <strong>Feed stock</strong> page stores feed name, type, batch, quantity, unit, low stock level and best before date. It shows low stock and expiry warnings, and the daily digest includes them. Use the <strong>Add</strong> button to open the form in a dialog. Each chemical and feed row has an <strong>Edit</strong> button to update its quantity or other fields, and a <strong>Delete</strong> button. Delete shows a toast with <strong>Undo</strong> to add the row back as a new row. Add, Edit and Delete wait in the offline queue when the connection is down and survive an offline reload. A queued edit with an older server version goes to <strong>Compare changes</strong> when it syncs. <strong>Weight &amp; withdrawal</strong> includes a withdrawal calendar grouped by end date, and selected animals have a bulk weight record form.</p>
<p><strong>Spray windows</strong> in the weather widget lists calm 3-hour forecast slots for the next 24 hours with wind up to 16 km/h, gusts up to 29 km/h and low rain risk.</p>

<h2>Area records</h2>
<p>Areas keep grazing, crop, spray, fertiliser, harvest, maintenance, water, irrigation, issue and other records.</p>
<ul>
    <li>Grazing areas store grazing days, rest days and rest since dates for the grazing plan.</li>
    <li>Harvest records store yield amount and unit. Harvest reports compare seasons.</li>
    <li>Spray and fertiliser records can store a product, rate, re-entry date and harvest withholding date.</li>
    <li>Scouting issues can store a type, severity, status, pest name, pest count, affected area percent and map pin.</li>
    <li>Pest management is shown for crops, pasture and garden beds. Pest records use the scouting issue record with animal pest, weed, weed pest, invasive plant and invasive weed types. Pest names suggest past values. Each pest record can add photos, open Make task, link chemical stock, set re-entry and grazing or harvest withholding dates, and appear in the Scouting issues report. A follow-up check date creates or moves one linked Pest check task. An open task closes when the date is cleared or the record stops being a pest issue. A saved check with no next date stays as a done task. Pest rows show all photos, a pest pressure history and trend list, filters for name, severity, status, treatment and follow-up date, bulk status and severity updates, and an overdue follow-up check list. A linked Pest check task can save a result and a next check date. Areas with open pest issues show a Pest badge, and Layers can show only those areas.</li>
</ul>

<h2>Reminders, worklist and rain</h2>
<ul>
    <li>Reminders can link to an area or animal, repeat, and be assigned to a worker. They have done state, proof and a completion record.</li>
    <li>A timed reminder has <strong>+1d</strong> and <strong>+7d</strong> snooze buttons. The reminder calendar export saves open, dated reminders as an ICS file.</li>
    <li>The <strong>Worklist</strong> lists open reminders, crop dates, animals that need care and animals outside their assigned area.</li>
    <li>The <strong>Rainfall log</strong> records rain amount, date, area or whole farm, and a note. Use the <strong>Add</strong> button to open the form in a dialog. Each row has <strong>Edit</strong> and <strong>Delete</strong> buttons. Edit opens the same dialog with the row values. Delete shows a toast with <strong>Undo</strong> to add the row back as a new row. Add, Edit and Delete wait in the offline queue when the connection is down. Update a rain record with <code>PATCH ?resource=rainfall&amp;id=ID</code> and send <code>rain_date</code>, <code>amount_mm</code>, <code>area_id</code>, <code>note</code> and <code>base_version</code>. A stale version returns <code>409 stale_version</code>. The rainfall chart shows monthly totals and rain by area.</li>
</ul>

<h2>Photos</h2>
<ul>
    <li>Add photos to an area, fence, animal, record or reminder. Each photo can have a caption, time, latitude and longitude.</li>
    <li><strong>Camera</strong> opens the phone camera. The editor shrinks large photos before upload. The server re-encodes photos, strips metadata and keeps a small preview.</li>
    <li>The photo block shows how much photo storage the farm uses. The server refuses photos over the farm quota.</li>
    <li>The <strong>Photos</strong> page at <code>/photos</code> lists all farm photos. Filter by caption or item, type or item. Use <strong>Select all</strong> and <strong>Clear</strong> to choose photos, then <strong>Remove selected</strong> to delete photos across items. Deleting a photo removes its file and database row. The page shows storage totals. The page loads small thumbnails first and fetches a full image only when the viewer opens it.</li>
</ul>

<h2>Entry, history and recovery</h2>
<p><strong>Quick entry</strong> adds a weight, treatment, rainfall record, animal area move, reminder completion or photo from one short form. Edits wait in the offline queue when the connection is down and sync when the connection returns.</p>
<p><strong>Farm history</strong> shows an activity log with type, item, date and user filters. Restore an earlier value, or undo a bulk action or import. Deleted items go to the <strong>Bin</strong>, where they can be restored.</p>
<p><strong>Data checks</strong> list common problems such as missing shape points, missing crop types, duplicate names or eIDs, bad dates, missing animal places, a missing farm PIC or ABN and future record dates. Each row has a link to the item and a quick fix when one is available.</p>
HTML,
    ],

    'sharing-embedding' => [
        'title' => 'Sharing and embedding',
        'summary' => 'Read-only share links, calendar feeds and putting the editor in another page.',
        'body' => <<<'HTML'
<h2>Share links</h2>
<p>A share link opens a farm without sign-in. It is read-only. Links use a signed token that holds the farm, a map view, an expiry, a link id and a revoke version.</p>
<ul>
    <li>Create a link from a saved view or the share panel.</li>
    <li>Choose an expiry of 7, 30, 90 days or never, and add an optional label.</li>
    <li>Choose the layers to show, hide notes and captions, and add an optional passcode.</li>
    <li>The link list shows expiry, creator, layer scope, hidden-notes state, passcode state, open count, last use time and last IP.</li>
    <li><strong>Revoke</strong> ends one link. <strong>Revoke links</strong> ends every link for the farm.</li>
</ul>
<p>Wrong passcode tries have a limit for each link and address. A locked link asks you to wait before another try. An expired or revoked link shows an error and cannot write.</p>
<p>Share links can read the live change feed. They do not appear in the viewer list.</p>

<h2>Calendar feed</h2>
<p>Turn on a private calendar feed to share dated reminders and active withdrawal dates as an ICS file. Rotating the link ends the old URL. Turning the feed off stops it.</p>

<h2>Embed the editor</h2>
<p>AgronomyTas can run inside another page. Copy the files from <code>dist/</code> and load <code>farm-editor.js</code> as a module, <code>farm-editor.css</code> and <code>vendor/aurorabox.min.js</code>.</p>
<ol>
    <li>Add a mount element with a height.</li>
    <li>Load the styles and the AuroraBox script.</li>
    <li>Call <code>createFarmEditor(mount, options)</code> from a module script.</li>
</ol>
<p>The AuroraBox script is optional. When it is not loaded, dialogs use the browser's native <code>&lt;dialog&gt;</code> element. Submit, Cancel, Escape and focus return still work. The <code>page</code> option accepts <code>preferences</code>, <code>reports</code>, <code>rainfall</code>, <code>photos</code>, <code>chemical-stock</code>, <code>feed-stock</code> and <code>plants</code>. The old <code>plant-settings</code> page value still opens the Plants page.</p>
<p>The mount element and the API must use the same origin so sign-in cookies work. Use a test farm on test pages.</p>

<h2>Embed options and events</h2>
<p>Options include the API URL, icon URL, fallback farm name, storage key, host role, permissions override and read-only flag. The controller has methods such as <code>destroy()</code>, <code>refresh()</code>, <code>switchFarm(id)</code>, <code>setMapStyle(style)</code>, <code>setPermissions()</code> and <code>getState()</code>.</p>
<p>The mount element sends events including <code>farm-editor:ready</code>, <code>farm-editor:farmchange</code>, <code>farm-editor:viewchange</code>, <code>farm-editor:dirtychange</code>, <code>farm-editor:permissionschange</code>, <code>farm-editor:remotechange</code> and <code>farm-editor:shareinvalid</code>.</p>
<p>Read <code>EMBEDDING.md</code> for the full file list, option table, controller methods, events, page URL settings and API examples. Read <code>README.md</code> for server setup, accounts, API tokens and webhooks.</p>
HTML,
    ],

    'backup-data' => [
        'title' => 'Backup, import and export',
        'summary' => 'Backups, snapshots, restore, CSV, GeoJSON, KML, reports and archived farms.',
        'body' => <<<'HTML'
<h2>Backups</h2>
<ul>
    <li><strong>Download backup</strong> saves all farm data in one JSON file. It includes areas, fences, gates, animals, records, reminders, equipment, sensors, sensor readings, thresholds and alerts, photos, settings, saved views and history.</li>
    <li><strong>Restore backup</strong> shows a preview first: the file name, before and after counts, and what will change or be removed. After you confirm, it saves a safety snapshot and replaces the farm data.</li>
    <li><strong>Backup snapshots</strong> keeps up to 10 safety copies for each farm. Restore one or delete one.</li>
    <li><strong>Restore drill</strong> checks the newest automatic backup without changing live data.</li>
    <li>The server writes one automatic backup for each farm every day. It keeps the newest 7 copies by default. You can encrypt backups and upload them to a remote endpoint.</li>
</ul>
<p>Only a manager can read, download, restore or import a backup. A warning shows when a backup is missing, failed, is over 36 hours old or fails a drill.</p>

<h2>CSV import and export</h2>
<ul>
    <li><strong>Export CSV</strong> saves areas and fences, animals, area records, animal records, reminders, equipment, service records, fuel stock, fuel records, sensor readings or sensor alerts.</li>
    <li><strong>Import CSV</strong> reads areas and fences, animals, area records, animal records, reminders, equipment, service records and fuel stock, shows a preview of rows to add and rows to skip, then imports after you confirm.</li>
    <li>The toast offers <strong>Undo</strong> after an import. Farm history labels the action and can restore it.</li>
    <li>Exported CSV files for the supported import kinds can be imported again.</li>
</ul>

<h2>Map data</h2>
<ul>
    <li><strong>Export GeoJSON</strong> saves areas, fences and gates as a GeoJSON FeatureCollection. Scouting issues with a map pin become Point features.</li>
    <li><strong>Export KML</strong> saves areas, fences, gates and scouting issues as a KML file.</li>
    <li><strong>Import GeoJSON</strong> reads Polygon and LineString features. It keeps names, categories, crop dates, notes and gates, and skips bad features with a message. It also skips a feature with the same name and type as an existing item.</li>
    <li>The import preview shows the shapes to add and the skipped rows before it writes. After import, undo moves the new features to the bin and unassigns their animals.</li>
</ul>
<p>Create a farm, restore a backup and import files need a network connection.</p>

<h2>Reports and printing</h2>
<p>The farm summary, area sheet, animal sheet, herd report, harvest, plantings, planting calendar, pick list and rainfall reports, treatment register, eID movement and clearance report and history can print or save as CSV where offered. Print keeps headings and table rows together and adds a farm and date header. On a narrow screen, wide report tables show cards but keep their real table headers for screen readers.</p>

<h2>Archived farms</h2>
<p>A manager can archive a farm after typing its name. The app keeps at least one active farm. Archived farms can be restored, exported or deleted. Deleting an archived farm removes the farm and its photos.</p>

<h2>Retention</h2>
<p>Optional retention limits remove old sign-in log rows, history rows, replay results, backup snapshots, sessions, presence rows and sensor readings. Set a limit to 0 to keep that kind.</p>
HTML,
    ],

    'accounts' => [
        'title' => 'Roles, accounts and settings',
        'summary' => 'Roles, users, password reset, two-step sign-in, feature flags and login background.',
        'body' => <<<'HTML'
<h2>Roles</h2>
<p>Each account has a role and a list of allowed farm numbers, or <code>*</code> for every farm. The server checks the role and farm on every request.</p>
<div class="table-wrap">
<table class="data">
    <thead>
        <tr><th scope="col">Role</th><th scope="col">What it can do</th></tr>
    </thead>
    <tbody>
        <tr><td>Viewer</td><td>Read the farm, maps, records, reports and plant information. No changes unless a manager gives the plant option.</td></tr>
        <tr><td>Worker</td><td>Add and edit animals, area records, animal records, weights, photos, reminders, plantings, harvest logs and irrigation zones. Cannot change farm structure, farm settings, saved views, imports, exports or backups, or read a full backup. Cannot delete. Can send plant changes only with the plant option.</td></tr>
        <tr><td>Editor</td><td>Edit daily farm records and areas, fences and gates. Cannot delete, use bulk actions, import, export, read or download a full backup, or restore backups. Can send plant changes only with the plant option.</td></tr>
        <tr><td>Manager</td><td>All actions: edits, deletes, bulk actions, imports, exports, backups, users, feature flags and login background. Managers edit plants directly and approve or reject plant changes from other users.</td></tr>
    </tbody>
</table>
</div>

<h2>Accounts and sign-in</h2>
<ul>
    <li>A manager creates and edits accounts on the Users page. An account has a username, name, email, password, role, allowed farms, active flag, two-step sign-in flag and the <strong>Allow this user to manage plants</strong> option.</li>
    <li>On the user edit page, each allowed farm has Email and Webhook options for outside-editor alerts, plus an optional user webhook URL. The email option sends the daily digest to the user email address. The webhook option posts the digest to the user webhook URL. Only active users with access to the farm receive its alerts.</li>
    <li>Allowed farms use a tag field with a dropdown of all farms. Each farm tag has a small × button to remove it. Only a manager with access to all farms can change this list.</li>
    <li>The Settings page holds your theme choice. A manager changes your name, email, password and two-step sign-in on your user edit page.</li>
    <li>Disabling an account blocks sign-in and ends its access. A manager cannot disable their own account or remove their own manager role.</li>
    <li>Sessions end after an idle timeout or a total time limit. Repeated wrong passwords lock sign-in for a short time for that user and address.</li>
    <li><strong>Active sessions</strong> lists signed-in devices. Sign out one device or every other device.</li>
    <li><strong>Open sign-in log</strong> (managers) lists sign-ins, sign-outs, failures, lockouts, expired sessions and refused roles. Filter it and export CSV.</li>
</ul>

<h2>Password reset and two-step sign-in</h2>
<ul>
    <li><strong>Forgot your password?</strong> sends a one-time link by email. The link expires, works once and ends older sessions.</li>
    <li>Email two-step sign-in asks for a 6-digit code after the password check. The code expires after 10 minutes by default and allows a limited number of tries.</li>
    <li>Turn two-step sign-in on or off for a user account on the user edit page.</li>
    <li>The server must be able to send email. For local use, set <code>mail.log_file</code> and read the messages there.</li>
</ul>

<h2>Feature flags</h2>
<p>A manager can turn these features on or off in <strong>Settings → Site settings</strong>:</p>
<ul>
    <li>Weather</li>
    <li>Share links</li>
    <li>Backup and restore</li>
    <li>Reports and data tools</li>
    <li>API tokens</li>
    <li>Webhooks</li>
    <li>Reminder alerts</li>
    <li>Offline map areas</li>
</ul>
<p>When a feature is off, the API refuses its requests and the editor hides its controls.</p>

<h2>Weather API key</h2>
<p>A manager sets or clears the OpenWeatherMap API key in <strong>Settings → Site settings</strong> at <code>/account#site-settings</code>. The saved key and forecast source apply to every farm, so the weather widget shows on all farm locations. On the same page a manager chooses the 5-day forecast or One Call 3.0 source, tests the key, and sets a weather location for the current farm. The key is never shown again. The map widget shows the forecast. The page shows the time and result of the last key test.</p>

<h2>App version and license</h2>
<p>The app version comes from the <code>VERSION</code> file. It shows in the editor panel and in the page footers. AgronomyTas is free and open source under the MIT License. The docs pages link to the <code>LICENSE</code> file. The login and forgot password page footers link to the GitHub repository.</p>

<h2>App updates</h2>
<p>A manager can check the GitHub repository for the latest release in <strong>Settings → Site settings → Updates</strong> at <code>/account#updates</code>. Only a manager can check for updates and update the app. The page shows the installed version. To update, choose <strong>Update to latest release</strong>. The app downloads the release ZIP from GitHub and installs it. You can also download the release archive from GitHub and upload the ZIP by hand. No other setting is needed. The app saves the package in its own <code>updates/</code> folder, checks that a downloaded archive version matches the release tag, uses the built files in the archive <code>dist/</code> folder to replace the app files, and removes the archive when the update finishes. It keeps <code>core/config.local.php</code>, uploads and backups, keeps a backup of the replaced files in <code>updates/</code> (three newest), and removes files from the previous update that the new release no longer ships. The <code>updates/</code> folder is not served to the web. Optionally, set <code>update_public_key</code> to require a signed package.</p>
<p>To upgrade by hand, copy the contents of <code>dist/</code> over the app folder and do not replace <code>core/config.local.php</code>. Keep <code>uploads/</code>, <code>backups/</code> and <code>updates/</code>. A manual copy has no rollback and does not remove files from the older version.</p>
<p>To update from v1.0.2 to v1.0.3, you must copy the files from the 1.0.3 <code>dist/</code> folder over the app root folder by hand. The v1.0.2 release has the old update mechanism, so it cannot download or install v1.0.3 from Settings. After v1.0.3 is installed, later updates work from the Settings page.</p>

<h2>Login page background</h2>
<p>A manager can upload or remove a background image in <strong>Settings</strong>. JPEG, PNG, WebP and GIF files up to 8 MB are allowed. The app stores the image outside the public file paths and serves it to the sign-in page through the login background endpoint. The stored file is not served directly.</p>
<p>The settings page shows a live preview of the sign-in crop and overlay. Choose a focal point and a light, normal or strong dark overlay, then save. A new image is optional when a background already exists.</p>

<h2>API tokens and webhooks</h2>
<p>A manager can create API tokens with a <code>read</code> or <code>write</code> scope and an optional expiry. Send a token as a Bearer token or in the <code>X-Farm-API-Token</code> header. Webhooks send a signed POST when farm data changes. Pause, resume, rotate the secret or delete a webhook.</p>
HTML,
    ],

    'accessibility' => [
        'title' => 'Keyboard and accessibility',
        'summary' => 'Keyboard shortcuts, screen readers, dialogs and touch use.',
        'body' => <<<'HTML'
<h2>Keyboard shortcuts</h2>
<p>These keys work when the focus is not in a text field.</p>
<div class="table-wrap">
<table class="data">
    <thead>
        <tr><th scope="col">Key</th><th scope="col">Action</th></tr>
    </thead>
    <tbody>
        <tr><td><strong>Ctrl+K</strong> or <strong>Cmd+K</strong></td><td>Focus global search.</td></tr>
        <tr><td><strong>/</strong></td><td>Focus global search.</td></tr>
        <tr><td><strong>Esc</strong></td><td>Close search results, a dialog, the report, the layers panel, cancel drawing and placing, or clear the gate selection.</td></tr>
        <tr><td><strong>L</strong></td><td>Step through label modes: on hover, always and off.</td></tr>
        <tr><td><strong>P</strong></td><td>While drawing an area, add a point at the map centre.</td></tr>
        <tr><td><strong>Enter</strong></td><td>Finish an area draft, or place the item or gate at the map centre.</td></tr>
        <tr><td><strong>Arrow left</strong> and <strong>Arrow right</strong></td><td>Move the focused gate row along the boundary.</td></tr>
        <tr><td><strong>Shift</strong> with an arrow key</td><td>Move the gate a larger step.</td></tr>
        <tr><td><strong>Arrow left</strong> and <strong>Arrow right</strong> on a panel handle</td><td>Make the panel narrower or wider by 16 px. Hold Shift for 64 px.</td></tr>
        <tr><td><strong>Home</strong> on a panel handle</td><td>Reset the panel to its default width.</td></tr>
    </tbody>
</table>
</div>

<h2>Dialogs and forms</h2>
<ul>
    <li>Dialogs and reports act as modal dialogs. They have a heading label, move focus to the dialog on open, keep Tab inside it, close on Esc and return focus to the button that opened them.</li>
    <li>Buttons and fields use visible focus outlines. Touch targets are larger on small screens.</li>
    <li>Quick entry buttons show a pressed state, and its status and error text are announced.</li>
    <li>Repeated buttons include their row name so a screen reader can tell them apart.</li>
</ul>

<h2>Map and labels</h2>
<ul>
    <li>Use the <strong>Read labels</strong> button to hear the label mode and the selected or hovered item, including gate widths.</li>
    <li>A screen reader hears the name and detail of the hovered or selected item, and the new label choice after the <strong>L</strong> key.</li>
    <li>On a touch screen, tap an item to select it and show its name. Press and hold to show the name under your finger.</li>
    <li>Icon buttons and panel handles show a tip on hover or keyboard focus. Press <strong>Esc</strong> to close a tip without moving focus or the pointer. On a touch screen, press and hold the control to show its tip; an outline shows while the press is held. A touch tap does not leave a tip open.</li>
    <li>On narrow screens, wide tables show card rows but keep their real table headers for assistive technology.</li>
</ul>

<h2>Motion and print</h2>
<p>When the browser asks for reduced motion, the app turns off smooth scrolling. Printable sheets and reports keep headings and table rows together and include a farm and date header where the report supports it.</p>
HTML,
    ],
];

$slug = isset($_GET['page']) ? strtolower(trim((string) $_GET['page'])) : '';
if ($slug === '' || $slug === 'index') {
    $slug = 'index';
}
$found = $slug === 'index' || isset($pages[$slug]);
$status = $found ? 200 : 404;
if (!$found) {
    http_response_code(404);
}

$navBase = $base . 'docs/';
$indexUrl = $base . 'docs';
$pageHeading = $slug === 'index' || !$found ? 'AgronomyTas documentation' : $pages[$slug]['title'];

FarmPage::begin('Documentation', $user, ['base' => $base]);
?>
<style>
.docs-layout { display: grid; gap: 22px; grid-template-columns: 220px minmax(0, 1fr); align-items: start; }
.docs-nav { display: grid; gap: 4px; }
.docs-nav h2 { margin: 0 0 6px; font-size: 1rem; }
.docs-nav a { display: block; padding: 7px 10px; border-radius: 8px; text-decoration: none; font-weight: 600; }
.docs-nav a[aria-current="page"] { background: #eef4fb; color: var(--brand-dark); }
.docs-body h2 { margin-top: 24px; }
.docs-body h2:first-child { margin-top: 0; }
.docs-body .table-wrap { margin: 0 0 12px; }
.docs-body ul, .docs-body ol { margin: 0 0 12px; padding-left: 22px; }
.docs-body li { margin-bottom: 6px; }
.docs-body code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; background: #f1f5f9; padding: 1px 5px; border-radius: 5px; font-size: .92em; }
.docs-cards { list-style: none; padding: 0; margin: 16px 0 0; display: grid; gap: 12px; }
.docs-cards li { border: 1px solid var(--line); border-radius: 10px; padding: 14px 16px; }
.docs-cards h2 { margin: 0 0 4px; font-size: 1.08rem; }
.docs-cards p { margin: 0 0 8px; color: var(--muted); }
.docs-pager { display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; margin-top: 24px; padding-top: 16px; border-top: 1px solid var(--line); }
@media (max-width: 700px) {
  .docs-layout { grid-template-columns: 1fr; }
  .docs-nav { display: flex; flex-wrap: wrap; gap: 4px 6px; }
  .docs-nav h2 { flex-basis: 100%; }
  .docs-nav a { padding: 6px 9px; }
}
</style>
<section class="page-card is-wide" aria-labelledby="docs-title">
    <div class="docs-layout">
        <nav class="docs-nav" aria-label="Documentation">
            <h2>Documentation</h2>
            <a href="<?= FarmPage::escape($indexUrl) ?>"<?= $slug === 'index' ? ' aria-current="page"' : '' ?>>All topics</a>
            <?php foreach ($pages as $key => $info): ?>
                <a href="<?= FarmPage::escape($navBase . $key) ?>"<?= $slug === $key ? ' aria-current="page"' : '' ?>><?= FarmPage::escape($info['title']) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="docs-body">
            <h1 id="docs-title"><?= FarmPage::escape($pageHeading) ?></h1>
            <?php if (!$found): ?>
                <?php FarmPage::alert('error', 'That documentation page was not found.'); ?>
                <p><a href="<?= FarmPage::escape($indexUrl) ?>">See all documentation topics</a>.</p>
            <?php elseif ($slug === 'index'): ?>
                <p class="hint">Short guides for the standalone app. These pages work without sign-in and without JavaScript.</p>
                <p>New here? Read <a href="<?= FarmPage::escape($navBase . 'example-farm') ?>">What is in the example farm</a> for a map of the seeded items, or ask a manager for an account.</p>
                <ul class="docs-cards">
                    <?php foreach ($pages as $key => $info): ?>
                        <li>
                            <h2><a href="<?= FarmPage::escape($navBase . $key) ?>"><?= FarmPage::escape($info['title']) ?></a></h2>
                            <p><?= FarmPage::escape($info['summary']) ?></p>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="hint"><?= FarmPage::escape($pages[$slug]['summary']) ?></p>
                <?= docsDecorate($pages[$slug]['body'], $base) ?>
                <?php
                $keys = array_keys($pages);
                $position = array_search($slug, $keys, true);
                $previous = $position !== false && $position > 0 ? $keys[$position - 1] : null;
                $next = $position !== false && $position < count($keys) - 1 ? $keys[$position + 1] : null;
                ?>
                <div class="docs-pager">
                    <span>
                        <?php if ($previous !== null): ?>
                            <a href="<?= FarmPage::escape($navBase . $previous) ?>">← <?= FarmPage::escape($pages[$previous]['title']) ?></a>
                        <?php endif; ?>
                    </span>
                    <span>
                        <?php if ($next !== null): ?>
                            <a href="<?= FarmPage::escape($navBase . $next) ?>"><?= FarmPage::escape($pages[$next]['title']) ?> →</a>
                        <?php endif; ?>
                    </span>
                </div>
            <?php endif; ?>
            <p class="hint docs-license">AgronomyTas is free and open source under the
                <a href="<?= FarmPage::escape($base) ?>LICENSE">MIT License</a>.</p>
        </div>
    </div>
</section>
<?php FarmPage::end(); ?>
