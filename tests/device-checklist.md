# Real-device and real-browser checklist

Use a test farm or demo data only. Do not open real farm data for these checks.
Run `bash bin/check-all.sh` first: it covers Chrome, Firefox, Orca screen reader,
touch profile, soft-keyboard overlap, 320 px to tablet layouts and live resize.

## Before you start

- [ ] Run `bash bin/check-all.sh`. All checks pass.
- [ ] Cross-browser check reports Chrome and Firefox PASS, including the
      Firefox follow-up key pages.
- [ ] Screen-reader check reports Orca PASS (or SKIP when Orca is not installed).
- [ ] If a WebKit build is installed, set `WEBKIT=/path/to/browser` and run
      `bash tests/cross-browser/run.sh`. Otherwise the check prints a clear SKIP.

## Separate pages

- [ ] Open the **Reports** page at `/reports`. No page errors show. Check the
      report buttons open their reports. Press **Back to map** and check it
      returns to the editor.
- [ ] Open the **Rainfall log** page at `/rainfall`. Add a rain row, check it
      shows in the list, delete it, and press **Back to map**.
- [ ] Open the **Settings** page at `/account` as a manager. Check the
      **Site settings** group shows the feature flags and the **Weather API key**
      section. Check the **Farm tools** section shows below, and **Back to map**
      returns to the editor.

## iOS Safari and VoiceOver

- [ ] Open the editor in Safari on a test farm. No page errors show.
- [ ] The page fits the screen. No sideways scroll at portrait or landscape.
- [ ] Tap **Layers**. The panel fits and its Close button works. Toggle
      **Patterns (print safe)** and check the map shows hatch patterns.
- [ ] Turn VoiceOver on. Swipe through the toolbar, farm box, lists and map.
- [ ] Open **Farm → Rename**, choose a time zone and save. VoiceOver reads the
      dialog title, the Time zone field and the save button.
- [ ] Open **Areas & features → By list**, enter a name and three
      `latitude, longitude` lines, then create the area. It shows in the list.
- [ ] Open an animal record. VoiceOver reaches the Latitude and Longitude
      fields, and the form saves a typed place.
- [ ] Open a photo **Time and place** block. VoiceOver reaches the photo time,
      latitude and longitude fields, and **Save time and place** saves them.
      In **Quick entry → Photo caption**, check the photo time field and that
      **Use my location** adds the place.
- [ ] Select an area and tap **Camera** in its photo block. Check the phone
      camera opens, the photo uploads to that area, and the saved file is a
      smaller JPEG. Open **Quick entry**, choose an animal, tap **Take photo**,
      enter a weight, and save. Check the JPEG uploads to the chosen animal.
- [ ] Open **Settings → Farm tools → Offline storage → App lock**. Set a 4-digit passcode,
      lock with **Lock now**, check a wrong passcode keeps the lock screen, then
      unlock with the right passcode. Check the app locks after 15 minutes
      without use. Check the hint says unlock asks the server. On a test copy,
      end the server session while locked and unlock: the app clears the local
      farm copy and asks for sign in. Remove the lock afterward.
- [ ] Open a crop area, add a harvest record with a yield amount and unit.
      Check the row shows the yield. Open **Reports → Harvest yield**
      and check the area total, crop, yield per hectare and date range. Filter
      by crop and season year. Set **Season** and **Compare season**, check the
      side-by-side kg, kg per hectare, change and rain totals, then tap **Export
      compare CSV** and open it.
- [ ] Open **Reports → Weight & withdrawal**. Check first and last
      weight, gain, gain per day, treatment count and meat and milk withdrawal
      dates for the date range. Export the CSV and open it. Open **Data checks**,
      check the issue list, and tap **Run checks**. Tap **Quick fix** on a
      missing animal eID or crop type, save a value, and check the issue clears.
      Tap **Go to item** and check the area or animal opens.
- [ ] Add a treatment rule with **Second dose** days. Add a treatment record
      that matches the rule, then check the reminder list shows a **Second dose**
      reminder and a **Check after withdrawal** reminder. Open the area form and
      tap **Task sheet**. Check the notes, open tasks, map snapshot and print
      preview. Turn on airplane mode and check **Task sheet** still opens.
- [ ] Set grazing and rest days on a test pasture. Open **Reports →
      Grazing plan**. Check **Next to graze**, the area status rows and the next
      30 days tasks, then check print preview fits the page.
- [ ] Add rain records for whole farm and one area. Open **Reports →
      Rainfall chart**, check the monthly bars, switch **Area** and a date, check
      the table updates, and tap **Export CSV** and open it.
- [ ] Put more than 1 MB of queued photos in **Settings → Farm tools → Waiting changes** while
      offline. Check the photo size warning and each row size show, then remove
      one photo and check the warning updates.
- [ ] Open a water area, add maintenance with a **Service reminder** repeat.
      Check the linked service reminder appears and can be marked done.
- [ ] Tap **My location**, then check the **Nearest** list shows close animals
      and areas. Choose one and check it opens.
- [ ] Choose a JPEG photo with EXIF time and place in **Quick entry → Add
      photo**. Check the photo time and place fields fill. Add a photo to an
      area and check the map shows a photo marker.
- [ ] Open **Settings → Farm tools → Offline map area**, save a named map box and zoom range,
      check progress and **Show**. Check the row shows **Expires in** days and
      **Refresh** updates the saved time. Check **Share** copies a read-only link
      to the area view. Start a larger save and check **Cancel save** removes
      partial tiles. Check **Remove** clears the map and its tiles.
- [ ] Open **Settings → Farm tools → Offline storage** and check usage, quota, the low-space
      warning and **Ask browser to keep data**.
- [ ] Open **Settings → Farm tools → Waiting changes**. Check the background sync status,
      last sync time and **Sync now** button. Make a change while offline, tap
      **Sync now**, and check the change saves once. On a test copy, close all
      app windows, let a background sync run, and reopen the app. Check the
      change saved once.
- [ ] Open an area, add a gate with **Add at start**, then change its
      **Position** field. The gate moves without dragging.
- [ ] Tap a field near the bottom of a form. The soft keyboard does not cover
      the focused field. Close the keyboard and check the layout returns.
- [ ] Turn the phone to landscape and back. The layout still fits.
- [ ] Open the farm summary report, then **Audit report**. The title, table and
      Close button are reachable. Print preview fits the page.

## Android Chrome and TalkBack

- [ ] Open the editor in Chrome on a test farm. No page errors show.
- [ ] Turn TalkBack on. Swipe through the map toolbar, lists and the inspector.
- [ ] Open **Settings → Farm tools → Backup → Restore drill**. TalkBack reads the result message.
      A failed or old backup warning is announced.
- [ ] In a test copy with remote backup settings, open **Settings → Farm tools → Backup
      safety**. Check **Check remote backup** shows the check time, result and
      checksum. Check **Restore remote backup** asks first and keeps a safety
      snapshot.
- [ ] Open **Settings → Farm tools → Outside-editor alerts**. The last alert job run time and
      any job warning are announced.
- [ ] Sign in as a worker test user. The worker banner shows. Structure
      controls and exports are hidden or blocked. A record and a weight still
      save.
- [ ] Tap **My location** and allow location access. The map shows your
      position and accuracy. Select an area or animal and check the distance
      to it shows on the map and is announced.
- [ ] With two or more shape conflicts, open **Review**. Check the bulk
      **Use my shape for all** and **Use server shape for all** buttons work.
- [ ] With two or more conflicts of the same resource and method (for example
      two livestock edits), open **Review**. Check **Keep mine for all** and
      **Use server for all** resolve the group.
- [ ] Open **Settings → Farm tools → Offline storage**. Check tile count, size and the 50 MB
      limit text. On a test copy, check saved offline data older than 7 days is
      removed after a reload.
- [ ] Add a reminder. The due date defaults to the farm's local date, not UTC.
- [ ] Tap **Quick entry** for a weight. The soft keyboard does not cover the
      focused field.
- [ ] Tap **Camera** in an area photo block and **Take photo** in Quick
      entry. Check the phone camera opens and both photos upload as smaller
      JPEGs to the selected area and chosen animal.
- [ ] Open **Settings → Farm tools → Waiting changes**. The last sync time, background sync
      status, **Sync now** button and conflict guide are readable. Make an
      offline change, tap **Sync now**, and check it saves once.
- [ ] Open **Settings → Farm tools → Offline map area**. Save a named map box and zoom range,
      check progress and **Show**. Check the expiry text and **Refresh**. Check
      **Share** copies a read-only link. Start a larger save and check
      **Cancel save** removes partial tiles. Check **Remove** clears the map and
      its tiles.
- [ ] Open **Reports**. Check **Harvest yield** with crop, yield per
      hectare, crop and season filters, **Compare season** beside it and
      **Export compare CSV**. Check **Weight & withdrawal** with gain, gain per
      day and withdrawal dates, and export the CSV. Check **Rainfall chart**
      bars, area and date filters and CSV export. Check **Grazing plan** with
      next area, statuses and next 30 days tasks. Open **Data checks**, check the
      issue list, **Quick fix**, **Go to item** and **Run checks**. Open an area
      **Task sheet** and check TalkBack reads the headings and print preview.
      Check a treatment rule **Second dose** days adds both derived reminders.
- [ ] Open a reminder form and assign it to a worker. Mark it done, check the
      row shows the worker and time, and add a proof photo. Check the proof
      preview and that the photo is smaller after upload.
- [ ] Add pasture cover and a cover date to a pasture. Open **Reports
      → Grazing plan** and check the cover and feed days columns update.
- [ ] Add a spray record with product, rate, re-entry date and harvest
      withholding date. Add a fertiliser record. Check both rows show the
      product details.
- [ ] Open **Reports → QR labels**. Check area, trough and gate
      labels appear and print. Scan one code with the phone camera and check it
      opens the linked item.
- [ ] Add a scouting issue with type, severity, status, note and map pin. Tap
      **Use my location** and check the pin fields fill. Check the pin shows on
      the map, then tap the pin and check the issue record opens. Add a photo to
      the issue and tap **Make task**. Set the due date and worker, save, and
      check the new task appears in the reminder list. Open **Reports →
      Scouting issues**, filter by status and area, and export the CSV.
- [ ] Set a target sale weight on an animal. Open **Reports →
      Sale-ready list** and check current weight, target, weight to go and
      status. Print the list.
- [ ] Open **Settings → Site settings → Weather API key** (manager only). Paste a bad key
      and press **Test key**; check the page shows the provider error and the
      **Last key test** line shows the time and result. Test a good key and
      press **Save API key**. Check the map widget shows today, an
      **Updated** time and age, and the forecast. Switch to One Call 3.0 with a
      5-day key and save the key; check the warning says a 5-day key cannot call
      One Call 3.0. Switch back to 5-day forecast. Check that the **Layers**
      panel no longer has any weather controls. Save a town or `lat,lng` and
      check the status line shows the location. Press **Use farm centre** and
      check the location clears. Press **Clear saved key** and check the key is
      not shown and the widget hides.
- [ ] In the weather widget, check alert rows show High or Watch badges and
      times in the farm or forecast time zone. Check the note says forecast
      alerts and farm advice are not official warnings. Check day rows show
      rain total, chance and wind or gust, and the 3-hour rows show the same
      details. If the forecast has frost, heat or poor spray advice, check the
      row and the note that the rows are not official warnings. If more than 8
      alert rows exist, check the widget states how many rows are hidden. Hover
      or focus the drag header, reset button and minimise button, and check the
      shared tooltip shows for each. Use the arrow keys on the drag header,
      check the reset button returns the widget to the corner, and check
      minimise and expand work with the larger phone icon targets. With the widget minimised, check it shows only the current
      day: icon, temperature, description, today's high and low, and today's
      rain and wind summary, with no alert list or refresh button. Tap
      **Refresh forecast** and check it shows a busy state, loads a new
      forecast, and changes the **Updated** time. Check the screen reader
      announces the update. Run refresh many times to reach the limit and check
      the wait message shows and the last forecast stays. Turn off the network,
      check the offline notice shows and the age is clear, then turn it on and
      check the widget refreshes. Switch tabs and return, and check the forecast
      refreshes. If a provider error leaves a saved forecast on screen, check
      the stale warning and its age. Close the network, reload the page and
      check the widget shows the last forecast saved on the device with its age.
      Turn the app lock on and check the saved weather copy leaves browser
      storage and does not come back while the lock is on.
      Open **Settings → Farm tools → Outside-editor alerts** with a weather key and check high
      weather alerts or advice show in the due list and in a sent alert.
- [ ] Open **Settings → Farm tools → Map data → Import GeoJSON** and choose a KML, KMZ, GPX,
      GeoJSON or shapefile ZIP file. Check the preview draws the shapes on a map
      and lists skipped points or duplicate names before import. Tap **Export
      KML** and open the file in a map app.
- [ ] Open **Reports → Farm map pack**. Check the map snapshot,
      numbered list, pasture cover and open issues print.
- [ ] On a test copy, check saved offline data older than 7 days is removed
      after a reload.
- [ ] Open **Settings → Farm tools → Offline storage** and check it says saved offline data
      in the browser database is encrypted, the small localStorage copy is not
      encrypted, and with the app lock on it keeps no farm notes or waiting
      changes. With the app lock on, check browser developer tools show no
      plain farm notes or queue rows in localStorage.
- [ ] Rotate the phone or open split screen. The map, lists and dialog still
      fit without sideways scroll.
- [ ] Open the **Audit report** and check TalkBack reads the report title and
      table headings.

## eID readers and live weather key

- [ ] Plug in a USB serial eID reader. In Chrome or Edge open the Livestock
      panel, choose the reader speed, tap **USB reader** and pick the reader.
      Scan one known tag and one new tag. Check the known tag opens the animal
      and the new tag fills the new animal form. Check **Stop USB reader**
      releases the port.
- [ ] Pair a Bluetooth eID reader that acts as a keyboard. Focus the eID scan
      box, scan a tag, and check it finds or starts the animal. Repeat with the
      **Scan eID** button in the animal form.
- [ ] In a test farm with a forecast location, open **Reports → eID movement
      & clearance**. Scan tags or tick animals. Record a sale or transfer, then
      check the report, print preview, summary CSV and full CSV.
- [ ] As a manager, open **Settings → Site settings → Weather API key**. Save a
      real OpenWeatherMap key. Check the widget shows on two different farms,
      and each farm can keep its own weather location. Check **Test key**, then
      check the clear key button asks for a confirm first.

## Desktop Safari or WebKit

- [ ] Open the editor and repeat the list, pattern, report and dialog checks.
- [ ] Use only the keyboard: Tab to controls, Enter to activate, Escape to close
      dialogs and reports.
- [ ] Open **Layers → Patterns (print safe)** and print the map. Patterns show
      in the print preview.
- [ ] Open a backup restore preview. The heading receives focus and Escape
      closes the dialog.

## Record the result

Note the device, OS version, browser version, pass or fail, and any step that
failed. Add a short note in the release ticket.

| Date | Device | OS and browser | Screen reader | Result | Notes |
| --- | --- | --- | --- | --- | --- |
| 2026-12-21 | None connected | iOS Safari (iPhone) | VoiceOver | NOT RUN | No iPhone is connected to the build machine. `idevice_id -l` returned an error, and USB shows no Apple device. No manual step was run, including the new tool steps. |
| 2026-12-21 | None connected | Android Chrome | TalkBack | NOT RUN | No Android phone is connected to the build machine. `adb` is not installed, and USB shows no phone. No manual step was run, including the new tool steps. |
| 2026-12-22 | None connected | iOS Safari and Android Chrome | VoiceOver and TalkBack | NOT RUN | Recheck before the follow-up release: `idevice_id -l` and `idevice_id -n` return `ERROR: Unable to retrieve device list`, `adb` is not installed, and USB shows no Apple or Android device. No manual step was run. New scouting issue, report, withholding, KML export and shapefile steps are also open. |
| 2026-12-23 | None connected | iOS Safari and Android Chrome | VoiceOver and TalkBack | NOT RUN | No phone is connected. The weather widget phone rows (touch drag, location and key controls, badge and zoom size, minimised and expanded states, offline and online refresh) were not run on a real device. |
| 2026-12-23 | None connected | iOS Safari and Android Chrome | VoiceOver and TalkBack | NOT RUN | Recheck after the weather follow-ups: no phone is connected (`adb` is not installed and `idevice_id -l` returns an error). No real-phone step was run, including larger icon touch targets, town choice buttons, busy test state, **Refresh forecast**, tab-visible refresh, rain and wind details and farm advice. |
| 2026-12-23 | None connected | iOS Safari and Android Chrome | VoiceOver and TalkBack | NOT RUN | Weather provider mode, minimised current day view, forced refresh and busy state, update age, alert row limit note, rate limit wait message, stale age and refresh announcement were not run on a real phone. No phone is connected. |
| 2026-12-23 | None connected | iOS Safari and Android Chrome | VoiceOver and TalkBack | NOT RUN | Requested real-phone weather checklist could not run. `adb` is not installed, `idevice_id -l` returns `ERROR: Unable to retrieve device list!`, and `lsusb` shows no phone (only a camera and a Bluetooth radio). No real-phone step was run, so no touch, layout or screen reader issue could be checked or fixed. |
| 2026-12-24 | None connected | iOS Safari and Android Chrome | VoiceOver and TalkBack | NOT RUN | Recheck after the weather follow-ups: `adb` is not installed, `idevice_id -l` returns `ERROR: Unable to retrieve device list!`, and `lsusb` shows no phone. The forecast source select, save warning, high weather alerts in the alert list and the saved offline forecast after a reload were not run on a real phone. |

These results are open. Run the iOS and Android lists on real phones with a test
farm, then replace **NOT RUN** with **PASS** or **FAIL** and list any failed step.
