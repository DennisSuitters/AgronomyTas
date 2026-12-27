# Changelog

All notable changes to AgronomyTas are listed here. Versions follow the `VERSION` file.

## 1.0.1 - 2026-12-27

### Added
- Chemical stock page, backend, API routes, low-stock and expiry warnings, edit controls, read-only loading, and modal add/edit forms.
- Feed stock page, backend, API routes, low-stock and expiry warnings, and modal add/edit forms.
- Backup, restore, daily digest alerts, and offline queue support with conflict review for chemical and feed stock.
- Undo for stock and rainfall deletes, and rainfall editing with version checks.
- eID scan box, USB serial reader, eID movement and clearance report, and Record sale or transfer form.
- Per-farm destination lists and destination managers with type, PIC, and contact details.
- Group withdrawal confirm, eID report filters, full CSV export, and farm PIC/ABN fields.
- Old eID tag history and search by old tags.
- Waybill, truck, and driver details on movements, reports, and CSV export.
- Spray windows in the weather widget, a withdrawal calendar, and a bulk weight form.
- Per-farm Email and Webhook alert options on the user edit page, plus an optional user webhook URL.
- Area division options that follow boundary angles or a boundary edge, exact point editing, Link to neighbour corner, Fit selection, Zoom to point, and shared-corner marks and warnings.
- Ctrl-click or Cmd-click selection on the map and item list to add or remove areas.
- Reminder modal for Add reminder, linked reminder add, and Make task, with a native dialog fallback.
- Checks for docs help text.

### Changed
- Moved standalone pages, API, router, and config into `core/`; root `index.php` is now the only PHP file in the app root.
- Moved stock and rainfall forms into fixed dialogs so page views can rerender safely.
- Shared weather key, forecast cache, and request limit across the site, while weather location stays per farm.
- Saved weather key, source, and key-test settings now apply to all farms. Old per-farm key rows are migrated.
- Moved page flash messages into their sections, added Docs and stock links for signed-in users, removed Back to map links from standalone tool pages, and placed Sign out beside the theme picker.
- Simplified the Farm overview buttons to Add Area.
- Left-pane **Draw** button is now **Area**.
- Clicking the first point while drawing point by point now closes the area.
- Finishing a drawn area opens the right pane if it is minimised.
- Reminder and area drawing hints now match the new actions.
- Bumped the app version to `1.0.1` and updated the generated dist README version example.

### Fixed
- Shared area points now move together, and point handles stay visible for multi-area selections.
- Adjoining shared points move correctly when shared links are off.
- Feed best-before wording, weather widget tooltips, and notification checkbox sizing.
- Modal forms now have inline errors, stale-version retry, native dialog fallback, Cancel/Escape cleanup, focus return, and double-submit protection.
- API checks now sign in on a login-mode test server.

## 1.0.0 - 2026-12-26

### Added
- First release of AgronomyTas.
- Farm map editor with areas, fences, gates, animals, records, reminders, and rainfall.
- Farm-wide Photos page with filters, bulk removal, and on-demand full images.
- Collapsible and resizable side panels with keyboard shortcuts and saved widths.
- CSS tooltips and map-only view.
- Manager Settings on the account page, farm tag picker, and site feature controls.
- Manager app updates from GitHub releases and the release workflow.
- App version and license files, page-view checks, weather key test history, and dist route checks.

### Changed
- Editor pages were reworked, and sign-in is now required to edit.
- Photo selection can be removed.
