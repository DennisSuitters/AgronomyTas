# Changelog

All notable changes to AgronomyTas are listed here. Versions follow the `VERSION` file.

## 1.0.4 - 2027-01-02

### Added
- Map equipment follow-up: warn before losing unsaved panel edits; group equipment types by farm job; search the equipment picker; distinct color for each equipment type; undo map move, turn and delete with Ctrl+Z; larger touch hit areas; keyboard move, turn and delete for a selected machine; quick meter, service and status actions in the map panel; map equipment filters by type and status; printable filtered equipment map and list; and clear errors for an unsupported equipment type on save and CSV import.
- Equipment type list: add slasher, Lucas mill, bandsaw mill, traditional saw mill, backhoe, tractor backhoe attachment, front-end loader, telehandler, skid steer, forklift, excavator, dozer, grader, plough, cultivator, disc harrow, rotary hoe, ripper, roller, spreader, post hole digger, post driver, carry-all, bale wrapper, hay rake, feed mixer, water cart, mobile stock yards, grain auger, wood chipper, log splitter and stump grinder, with map icons and server checks.
- Map editor equipment: drag the round handle on a selected machine to rotate it and save the angle; click empty map space to clear the equipment selection; **Add Equipment** sits with the add buttons and shows the **Equipment** picker in the right panel without a dialog, including **New equipment (empty box)** to place an empty box and edit it in the right panel; selecting or placing a machine opens its form in the right panel; machines can share a name; **Place Garden Bed** moves to the add buttons and shows its preset list when used; and the rotation field accepts decimal values.

### Fixed
- The map style bar no longer covers the map toolbar.

### Changed
- Bumped the app version to `1.0.4` and updated the generated dist README version example.

## 1.0.3 - 2026-12-30

### Upgrade from 1.0.2
- To update from 1.0.2 to 1.0.3, copy the files from the 1.0.3 `dist/` folder over the app root folder by hand. Do not replace `core/config.local.php`, and keep your `uploads/`, `backups/` and `updates/` folders. The 1.0.2 release has the old update mechanism, so it cannot download or install 1.0.3 from Settings. After 1.0.3 is installed, later updates work from **Settings → Site settings → Updates**.

### Added
- Map equipment follow-up: warn before losing unsaved panel edits; group equipment types by farm job; search the equipment picker; distinct color for each equipment type; undo map move, turn and delete with Ctrl+Z; larger touch hit areas; keyboard move, turn and delete for a selected machine; quick meter, service and status actions in the map panel; map equipment filters by type and status; printable filtered equipment map and list; and clear errors for an unsupported equipment type on save and CSV import.
- Equipment type list: add slasher, Lucas mill, bandsaw mill, traditional saw mill, backhoe, tractor backhoe attachment, front-end loader, telehandler, skid steer, forklift, excavator, dozer, grader, plough, cultivator, disc harrow, rotary hoe, ripper, roller, spreader, post hole digger, post driver, carry-all, bale wrapper, hay rake, feed mixer, water cart, mobile stock yards, grain auger, wood chipper, log splitter and stump grinder, with map icons and server checks.
- Map editor equipment: drag the round handle on a selected machine to rotate it and save the angle; click empty map space to clear the equipment selection; **Add Equipment** sits with the add buttons and shows the **Equipment** picker in the right panel without a dialog, including **New equipment (empty box)** to place an empty box and edit it in the right panel; selecting or placing a machine opens its form in the right panel; machines can share a name; **Place Garden Bed** moves to the add buttons and shows its preset list when used.
- Sensor monitoring follow-up: add, edit and delete sensors with map position and area link; alert thresholds form and list; acknowledge, snooze and resolve alerts; reading history filters, simple trend chart and table; sensor markers on the map; health warnings for stale readings, low battery and weak signal; conversions, derived dew point and time-ordered batch reading handling; backdated readings do not change alert state; CSV export for readings and alerts; sensor alerts and health warnings in the Worklist and daily digest; reading retention; and scheduled Sensor.Community or Open-Meteo import in Settings with `bin/sync-sensors.php`, where **Run import now** saves the form and respects the schedule switch and `--force` skips only the interval check.
- Equipment and fuel follow-up: fuel in/out ledger linked to stock, machines and areas; quick meter readings with meter history; service, warranty, insurance, registration, low fuel and over-capacity alerts in the page, Worklist and daily digest; equipment cost and usage report; area record links to machine, operator and hours used; offline queue support for equipment, service, history, fuel stock, fuel records and meter readings; and CSV import and export for equipment, service records, fuel stock and fuel records.
- Sensor monitoring API with device and sensor registration, single and batch JSON readings, reading history, alert thresholds, open and resolved alerts, idempotency keys and API token access.
- Sensors page with latest values, units and open alerts, plus sensor tables in backup export and restore.
- Standalone Equipment page at `/equipment`, Soil & nutrition page at `/soil` and Sensors page at `/sensors`, with `equipment`, `soil` and `sensors` host page views.
- Monitoring sections link to pest and area records and to soil tests and soil inputs, with section selectors in the record and soil forms and `?resource=records&section=ID` filtering.
- Section check dates, change history, linked items, check reminders and follow-up tasks from a section.
- Bulk section actions: apply grade or type, copy to another area, merge same-type sections into one box, delete checked sections, and an overlap warning for sections in the same area.
- Soil test map markers with pH labels, map point fields, next test due dates, test reminders and a lab CSV import dialog.
- Section labels display control on the map: all, selected only, when zoomed in, or off.
- Sections and soil CSV downloads and a printable monitoring section and soil report.
- Soil balances show the suggested lime rate, lime gap in tonnes and a plain advice line for each area.
- Gate selection in the editor: numbered Gate buttons, selection from the map, a highlighted row and selected gate note in the right panel, and a Gate number tag on the map.
- Gate names and notes, gate type, hinge type, lock type, condition log and service reminder task.
- Gate placement controls for edge, distance from corner in metres and 0.5 m step buttons, overlap and too-close warnings, copy gate link, zoom to gate, and Escape to clear the gate selection.
- Pest management block for crops, pasture and garden beds with animal pest, weed, weed pest, invasive plant and invasive weed types, photos, Make task and scouting report rows.
- Pest treatments link to chemical stock and grazing or harvest withholding dates, with pest name suggestions, count, affected area percent and a linked Pest check follow-up task.
- Gate condition photos, connected-area names, gate-level history, bulk gate edits and a printable Gate inspection report.
- Pest badges on areas and layers, and a Layers filter for areas with open pests.
- Scouting issues report and CSV include pest and treatment fields.
- Pest treatments subtract used chemical quantity from stock, restore it on edit or delete, and chemical stock stores default rate, re-entry days and withholding days.
- Gate inspection report rows are editable with condition, notes and photo fields and one save action.
- Gate service task completion updates the gate last service date, and gate connections include fence lines and show the opening side.
- Gate search, editable pest follow-up check results with next check date, multiple pest photos, pest pressure history and trends, bulk pest updates, pest filters and an overdue pest check list.
- Soil & nutrition page with central lab tests, depth profiles, lime and fertiliser inputs, lime and nutrient balances, and yield-versus-input rows by area and year.
- Cross-hatched monitoring sections inside areas for pests, bad soil and problem weeds, with graded colours from mild to severe and editable size, rotation, grade and notes. Selected sections show corner resize handles and a rotation handle, drag the section to move it, and select a section from the right panel list.
- Monitoring sections, soil tests and soil inputs in backup export and restore.
- Offline queue support for monitoring sections, soil tests and soil inputs: add, edit and delete survive an offline reload and sync when the connection returns.

### Fixed
- Clearing a pest follow-up date or changing the record kind closes an open linked Pest check task.
- Saving a pest check with no next date keeps the completed Pest check task in the list as a done task.
- Changing linked chemical stock updates the product name when the request does not send one.
- Gate history loads into its own section without replacing the gate details panel or losing unsaved gate edits.
- Bulk gate clears and condition photo previews no longer discard unsaved gate details.
- A failed gate condition save removes the unused uploaded photo and keeps the photo draft ready.
- Sensor API checks query and body values before use and returns a clear error for non-scalar or malformed values.
- Sensor batches save under the idempotency key in one step, so a repeated request returns the stored result with status 200 and does not add readings twice.
- Section width and height inputs accept two decimal places, and rotation accepts 0.1 degree steps.

### Changed
- App updates no longer need an update key: a manager can upload the GitHub release ZIP to update. Only a manager can check for updates or install one. The `update_public_key` check is optional now.
- Managers can update with **Update to latest release** in Settings, which downloads and installs the latest GitHub release ZIP. Manual upload of a release ZIP still works.
- App updates keep a backup of the replaced files in `updates/` (three newest) and remove files from the previous update that the new release no longer ships. A downloaded archive must match the GitHub release tag.
- The Updates page disables **Update to latest release** when the last check shows the copy is up to date, asks for confirmation, and the audit log records whether an update was downloaded or uploaded.
- The release workflow runs `bin/check-all.sh` before it signs or publishes a release.
- Added an **Upgrade by hand** section to the README and in-app docs.
- Monitoring section labels draw above map features, and small sections get a callout that does not overlap other labels.
- Schema version 52 adds tables and fields for monitoring sections, soil tests and inputs, gates, pest treatments, equipment, fuel and sensors.
- Updated the README, in-app docs and `EMBEDDING.md` for the new pages, routes, CSV import and export, sensor retention and standalone page views.
- Bumped the app version to `1.0.3` and updated the generated dist README version example.

## 1.0.2 - 2026-12-28

### Added
- Plants page with plant guides and images for crops, garden plants, trees and shrubs, editable plant groups, custom plants, reset to built-in details, and manager approval for pending plant changes.
- Plant option on user accounts so a non-manager can send plant changes for approval.
- Tree and shrub areas with plant type, planted date and a round canopy resize handle.
- Garden bed presets and garden details on areas, including bed type, height, material, sun exposure, soil type, pH, mulch, enclosure and frost protection.
- Area copies with row or grid layout, gap and row spacing, mirror and optional copied plantings with new planted dates.
- Garden and crop plantings with harvest plans, cut-and-come-again pick dates, per-planting days between picks, one-click pick or harvest, pick all ready, plant again, fill count from bed size and spacing, and rotation and companion hints.
- Harvest log for each planting with date, count, weight and notes, and summary totals.
- Planting calendar and Pick list reports.
- Planting harvest reminders in the Worklist and Reminders, and search for beds by plant name.
- Irrigation zones on areas with water asset, emitter rate, run minutes, interval days, start time and active state.
- Edit lock block and planning calculators for fence cost, plant count and water use.
- Multi-item selection with shared-point editing, Link to neighbour corner, Fit selection, Zoom to point, shared-edge healing, merge improvements and boundary-following division.
- Signed release package check for manager updates, plus `bin/sign-release.php`.
- Install lock with a setup key for sites that already have files or database tables.

### Changed
- Forgot-password page now uses the same centered card as the sign-in page, with the title beside the logo and a GitHub link in the footer.
- Deleting a photo removes its database row and stored file, with no Undo or Bin entry; old soft-deleted photo files are purged on upgrade.
- Manager user pages limit farm access changes to managers with all-farm access and keep the plant manager option.
- Added `FARM_ALLOWED_HOSTS` and `FARM_INSTALL_KEY` settings, and blocked hidden files and backups from web access.
- Reading or downloading a full backup now needs a manager.
- Workers can save plantings, harvest logs and irrigation zones; read-only Worklist planting clicks select the bed without the edit panel.
- Updated README, in-app docs, routes, schema and tests for the new pages and release signing.
- Bumped the app version to `1.0.2` and updated the generated dist README version example.

### Fixed
- Harvest weights below 0.01 kg are rejected.
- Pick all ready refreshes saved rows after a partial failure, and the Pick list covers exactly seven days including today.
- Service worker caches the eID and plant info scripts for offline use.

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
