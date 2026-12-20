# Changes

## 1.0.12 — 2026-12-20

### Added

- Teacher report: each attempt has an "AI review" button when an AI service is connected. It opens the pictures to check first, with what the AI saw in plain words, and links to the moment in the room scan video.
- Teachers who can manage proctoring can start the AI review of an attempt, or run it again, from the same window.
- The status of an attempt takes the AI review into account: "AI checking…" while it runs, and "Needs Review" instead of "Valid" when the camera shows another person, a phone, a tablet or a book, with the reason next to it. Phone, tablet and book count only while they are in the existing "Flagged object types" setting. The AI never lowers a status, never marks an attempt high risk, and "Mark as Valid" always wins. The Grades page follows the same rule.
- New setting "When to run the AI review": automatically after each attempt (default, as before) or only when a teacher asks.
- The report says when the AI did not check an attempt, or checked only some of its pictures.

### Fixed

- AI review results could only be opened by typing the address of the evidence page; the report now leads to them.
- The status of an earlier attempt no longer changes when the student does a new room scan or photo check for another attempt. The report, the Grades page, the alert email and the identity buttons use the check that belongs to each attempt, and the report shows its own room scan video. Photos are kept only for the latest check, and the report says so on earlier attempts.
- A phone seen in a room scan that had to be recorded again marks only the attempt it was recorded for, not another attempt started within six hours.
- AI review of an earlier attempt uses the room scan of that attempt, not a newer one recorded for a later attempt.
- AI review: the face on an ID photo no longer counts as a second person.
- AI review: running it again while the AI service is down no longer deletes the earlier results.
- Teacher report: after "Delete events" the status still counts a suspicious room scan or a failed photo check (it showed "Valid" until the page was loaded again).
- AI review: a review that stopped without an answer no longer shows as in progress for ever; after one hour it can be started again and the report says the pictures were not checked.
- Deleting an attempt also deletes its monitoring minutes when evidence is kept without a time limit.
- During the exam, Moodle dialogs such as "Submit all and finish" open below the monitoring bar instead of partly under it.
- The messages that cover the exam are no longer see-through: another message behind could show through them.
- README and the translated setting texts give the real default screen capture width (1920 pixels).
- Teacher report: the totals at the top and the search stay correct after a change.

## 1.0.11 — 2026-12-20

- AI review never sends ID photos to external services. External services require administrator confirmation of a data agreement and student notification.
- AI settings explain the optional service, costs and responsibilities; an editable student notice appears in the consent step.
- Upgrade: existing external AI review installations are disabled until the confirmation is checked.

### Added

- Room scan: a recorded voice (English) announces each part, an accepted scan and a scan that must be redone, and plays on "Test the sound". The chime still plays when a voice file cannot be played.
- Administrator AI test page for a single temporary image.
- AI review (beta, off by default): after submission a vision model (Ollama or an OpenAI-compatible API) suggests people, faces and objects in screenshots, photos and room scan frames; suggestions only, for the teacher.
- AI review suggestions and per-attempt progress on the attempt screenshots page; face counts stored (older results show them as unavailable).
- AI review results are included in privacy exports and deletion, and follow evidence retention.

### Changed

- "Finish attempt" shows the attempt summary inside the exam page: the screen share, webcam and timer go on, and the student is not asked to share the screen again for the summary or when returning to the questions. If the server does not answer as expected, the normal Moodle summary page opens.
- New site setting "Require new room scan for each attempt (default for new exams)", on by default. Each exam can change it and existing exams keep their own setting; the quiz setting now has a help text.
- New site settings "Main colour" and "Accent colour" for the student and teacher pages; shades are worked out from them and adjusted so text stays readable. Risk and result colours do not change.
- New colours: the readiness check, the exam status bar and messages, and the teacher report use navy and turquoise. Red, amber and green mark risk and results only.
- Room scan messages name the objects in plain words and have their own text when another person is seen.
- Ask explicitly about each object in AI review.
- Remind students to move slowly during each part of the room scan.

### Fixed

- Teacher report: the "Jump to" buttons under the room scan video are lined up in a list, and the video shows its length before it is played.
- Room scan: a phone seen once with at least the "Clear phone sighting confidence" counts at once, even when "Checks in a row" is more than 1.
- Room scan: one person in the picture counts as another person once the camera has turned away from the student in the room part.
- Exam readiness check: card numbers match the step bar when the ID photo step is off, card titles are left-aligned, and the line under the title is shown on laptop screens.
- Exam readiness check: a room scan redo is accepted when the student continues an attempt that was already open before the check (it was refused with "Upload error").
- AI review: the room scan images cover the whole recording (with the default limit they came from the first 20 seconds only).
- AI review is no longer queued for quizzes without proctoring.
- Exam readiness check: Grammarly, Monica or Sider switched on stops the student at the rules, before anything is recorded (it was only refused at the end, after the room scan).
- Monitoring no longer starts on the results page: a student who reads a finished attempt is not asked for full screen or screen sharing.
- Saving the plugin settings with an empty licence key no longer clears an existing activation.
- Support OpenAI-compatible endpoints with existing API paths.
- AI review retries busy or rate-limited services (HTTP 503/429) after a short pause.
- The Terms and Privacy links in the plugin settings open the TAG Proctoring pages on proctoring.tandreig.com.
- Delete attempt evidence immediately and retry orphan cleanup even when retention is unlimited.

## 1.0.10

### Added

- Alive checks, paper permissions, optional identity photo, and room scan video settings.
- Writing-tool and AI-extension events, repeated face-turn detection, and configurable risk weights.
- Room scan review signals for clear phones, earlier scans, camera movement and unchecked areas.

### Changed

- Grammarly (including the Superhuman Go AI assistant) blocks exam start like Monica and Sider. The browser cannot detect the standalone Grammarly desktop application.

- A single head turn is now information only (0 points); the score comes from the face-turn pattern (`risk_score_faceturnrepeat`, default 20). The old `risk_score_faceturn` setting is removed; if it was 0, the upgrade sets the pattern weight to 0 too.
- Removed the `scan_min_record_seconds` and `scan_video_bitrate` settings: the guided room scan sets its own duration and video quality, so they had no effect. The upgrade deletes the stored values.
- Grades show the teacher review state; scan, monitoring and screenshot handling have been extended.
- Updated default screenshot width and event selection for existing installations.
- Not included: YOLO11n object model (licence).

## Earlier changes

### Added

- Dropbox storage backend (App folder, OAuth refresh token, large uploads via upload sessions).

### Changed

- Storage backend setting selects Moodle files, S3 or Dropbox; existing S3 sites are migrated automatically.

### Fixed

- Privacy: deleting all users' data for a quiz now removes the quiz's S3 folder (the prefix wrongly included user id 0, so nothing was deleted from S3).

## 1.0.9 — 2026-12-04

### Added

- Practice exams show a separate welcome; they send no alert emails and store readiness markers without media.
- Record a guided room scan in three parts, with WAV chimes unlocked by a user click.
- Add the optional Room scan demonstration video setting, with an animated fallback.
- Keep earlier scans in `scanhist` and show them in the report; retention, privacy export/deletion and Delete scan cover the history.
- Store `scan_parts` and provide Room, Desk and Under the desk playback shortcuts.
- Group identity and attempt decisions in a Teacher review box.
- Show Grades badges that follow the teacher's valid override.
- Validate complete HTTP or HTTPS S3 endpoint URLs.
- Use Moodle dialogues for report messages and confirmations.

### Improved

- Order the wizard as rules, selfie, photo ID, room scan and screen share.
- Improve contrast and use 16px wizard body text.
- Run detection sequentially with pauses on slow computers and use elapsed time for the scan timer.
- Clarify event labels and distinguish screenshots from webcam photos.
- Fit the room scan at 1536×864 and keep actions visible on short screens.

### Fixed

- Group signals from one departure into one event, including short departures.
- Start the wizard on Moodle's separate Start attempt page.
- Preserve the AMD loader while loading camera and AI libraries, avoiding “define is not a function”.
- Capture a full webcam photo for screen events when screen sharing is off.
- Restore the return-to-full-screen panel after screen sharing resumes.
- Remove the “CAM” text over the camera button.
- Request camera without microphone access for room scans.

### Upgrade notes

- Upgrade step `2026120401` creates the scan history table; `2026120402` adds `scan_parts` to current and historical scans; `2026120403` adds the practice-mode setting. Run the Moodle upgrade and purge caches.

### Testing

- PHPUnit and Behat cover plugin behaviour; see the release review for results.

## 1.0.8

- Validate capture widths and JPEG quality against documented ranges.
- Validate the site scan duration against submitted bounds, while allowing an empty default that is clamped at runtime.
- Report the site upload cap when it limits media uploads.
- Migrate legacy zero AI minimum detections to the default.
- Declare Moodle 4.5–5.3 support and add a Moodle 5.3 PostgreSQL CI job.

### Known limitations

- Previously stored timing values are not clamped to the new ranges at runtime, including screenshot quality.
- The invalid media error mentions fixed 10 MiB / 100 MiB limits even when configured or site upload limits differ.

## 1.0.7

- Apply consistent empty and zero defaults, validate scan bounds together and load configuration before AMD modules.

- Migrate legacy zero values that previously meant default to empty settings during upgrade.

- Add settings regression coverage and document defaults and validation ranges.

- Make media, S3, scan duration and default event limits configurable.

- Make monitor frame caching, synchronization and event capture grace configurable.
- Make room scan and identity capture thresholds configurable.
- Make report screenshot matching configurable and default zero AI confidence.

- Make remaining risk weights and the DevTools size threshold configurable; preserve zero for risk settings.

## 1.0.6

Upgrades preserve the previous site-wide room-scan behaviour (45 seconds, enabled); administrators can re-save settings afterwards.

- Fix quiz and site scan-duration validation, preserve database write errors, and clean up S3 connection-test objects.

- Apply site room-scan duration (30–180 seconds) and master switch, with optional quiz override.
- Merge duplicate scan records and enforce one per quiz and student. Existing 45-second quiz values follow the site setting after upgrade.
- Add an administrator S3 connection test.
- Add PHPUnit and Behat coverage; remove unused report_list.php.

## 1.0.5 (2026-11-25)

- Copyright holder: TAG Digital Solutions Ltd (trading as TAG Web Design & Development); author Andrei Toma. No functional change.


## 1.0.4 (2026-11-22)

### Fixed
- Site administration → Plugins → Quiz access rules → TAG Proctoring (and the admin settings search) threw "Call to undefined function quizaccess_tagproctoring_timing_defaults()": the admin tree includes `settings.php` without loading the plugin's `lib.php`, where the timing defaults introduced in 1.0.3 live. `settings.php` now requires `lib.php` itself.

## 1.0.3 (2026-11-22)

### Added
- Object storage (S3-compatible): new admin section "Object storage (S3)" — endpoint, region, bucket, access key, secret, path-style, prefix. When enabled, room-scan videos, selfies, ID photos and screenshots are uploaded to the bucket (<prefix>/<quiz>/<user>/<area>/<file>) instead of the Moodle file store and served to invigilators through 10-minute presigned links; deleting evidence, the retention task and privacy requests remove the objects too. Own Signature V4 client (no SDK) verified against the AWS documentation example; tested live against Supabase Storage.
- Periodic webcam evidence: "Screenshot interval" (seconds, min 10) now takes a webcam capture at that interval, capped by "Max screenshots per attempt" (source: periodic). Before, the setting had no effect.
- Face turned away: "Face-turn sensitivity" now drives a real check (nose offset relative to the eye distance, 3 polls ≈ 9 s) that logs a `faceturn` event (10 risk points, capped ×3) with a webcam capture.

### Changed
- A screenshot is stored only together with its event: the frame is grabbed at the moment of the event and uploaded only when the server confirms the event was stored (not refused by the per-attempt cap or by the repeat filter). Before, a capture could be kept while its event had been dropped by "Max event logs per attempt". "Minimum seconds between screenshots" now paces the uploads (queue) instead of dropping the second picture when two events fire within the gap (right click, then copy). Developer tools: one event + picture per opening instead of an event on every check while the panel stays open (which filled the event cap in long exams). The repeat filter (same event type within a few seconds counts once) was a fixed 5 s; it is now the admin setting "Same event repeat window". README: new "Sizing the limits for your exams" section with worked examples for 125-minute and 3-hour exams.
- "Timings and limits" settings: face check interval, face away / face turned / second person seconds, face alert cooldown, DevTools check interval, second-screen capture wait, screen and webcam capture widths, JPEG quality, max event screenshots per attempt, max event logs / periodic screenshots per exam hour — nothing in the monitor is hard-coded any more, and for quizzes with a time limit the caps scale with the exam length (max(absolute, per hour x hours)). "Max event logs per attempt" default 200 → 500 (a 3-hour exam needs room; size it for your longest exam).
- New admin settings: "Screenshot on these events" (tick which events take a picture; default all) and "Minimum seconds between screenshots" (default 2; was a fixed 5 s in the browser and on the server, which dropped the picture of a copy right after a right click). A periodic capture no longer blocks an event capture taken right after it.
- Evidence is event-driven: copy/paste, developer tools (once per opening), full-screen exit and "screen sharing stopped" (webcam) now take a screenshot like tab switch / window blur / right click / face events / second screen. Periodic captures are off by default ("Screenshot interval" 0) and, when enabled, are the only captures counted against "Max screenshots per attempt"; event captures are capped by "Max event logs per attempt" (before, 20 periodic shots in a 10-minute exam used up the cap and later tab-switch evidence was silently skipped).

### Fixed
- The `attempt_started` / `attempt_deleted` observers are now internal (plain database writes). As external observers they were deferred until the surrounding transaction committed, so on PostgreSQL (where Moodle runs each PHPUnit test inside a transaction) they never ran in the tests; CI now runs the suite on PostgreSQL 14 as well as MariaDB.
- Readiness evidence can no longer be replaced at will (Marketplace review): the room scan, selfie and ID photo endpoints accept a recording only while the readiness check is required — no record yet, an incomplete record, a teacher-granted new check, or (with "new room scan for each attempt") between attempts. Once the check has been used to start an attempt it is locked (HTTP 403, "Your readiness check is already complete…"); the teacher's grant is consumed when the attempt starts (`notify_preflight_check_passed`), not when the first file is uploaded, so the whole wizard can run after a grant. The scan record now stores the attempt it was used for. PHPUnit test `test_replacement_allowed_only_while_check_required`.
- `upload.php` wrote a line to `moodledata/…/logs/upload.log` on every request before authentication (unbounded, unauthenticated file growth); the leftover debug logging is removed.
- Screen sharing was requested again on the quiz summary page (and on every quiz page): the summary page now keeps webcam/event monitoring without the full-screen + screen-share gate, and the quiz settings explain that "all questions on one page" means a single prompt (a browser screen-share stream cannot survive a page load).
- Report: clicking an event category highlights its screenshots by source as well as by time (±90 s); a second-screen capture taken once the student finally shared the screen was not shown under the event.
- A second screen (`multiplescreen`) only logged an event; it now also attaches a screenshot of the shared screen (waits up to 5 minutes for the student to start sharing; webcam only as a last resort), and the report labels `multiplefaces` / `multiplescreen` evidence instead of showing the raw source name.
- Room scan: pressing "Redo" no longer carries the objects seen in the previous take into the new one.
- Room scan: "Extra Person in Room" / "Multiple Faces Detected" were shown on the report after a single misdetected frame; the report now lists only objects seen in at least "Minimum detections before flagging" intervals, and a second person must be a separate, confident (≥ 0.5) box. Detection now runs every 1 s.
- Report: duration shows seconds under one minute ("23 s"); risk score is capped at 100; session cards fill the available width (no empty third column) with the action buttons on one row; flags panel scrolls into view and takes less empty space; missing selfie/ID thumbnails show a placeholder.
- Wizard: on laptops (≤ 820 px tall) the captured selfie/ID preview is limited so the buttons stay visible.
- Deleting a student's quiz attempt (quiz results page) now flags their room scan, selfie and ID photo as needing a new readiness check; the next attempt starts the wizard again instead of skipping it. Previous evidence is kept until the new scan replaces it (observer on mod_quiz attempt_deleted, with a PHPUnit test).
- Report: the session summary now lists "exam window focus loss" (windowblur) events; before, an attempt scored for them could still read "No violations detected".
- Wizard: the captured selfie / ID photo now replaces the live camera box instead of appearing under it (no empty black box, no extra scrolling).
- Wizard, ID step: auto-capture no longer fires on a face alone — something with printed edges must appear inside the green box compared with the empty box remembered at the start of the step; otherwise the student sees "No ID visible in the green box" and can still use the camera button.
- styles.css: the `@media (max-height: 820px)` block was not closed, which pulled the whole theme CSS into it (pages unstyled on viewports taller than 820 px).

- Fixed: event-triggered screenshots (`tabswitch`, `windowblur`, `contextmenu`, `faceaway`, `faceturn`) were rejected by `screenshot_upload.php` with HTTP 500 because its `source` allow-list only accepted `webcam`/`screen`; violation screenshots were never stored.
- Fixed: uploads larger than the server's PHP limits (`post_max_size` / `upload_max_filesize`) showed the generic "An error occurred. Please try again." The room-scan, selfie and ID endpoints now return HTTP 413 with the actual server limit (`error_upload_too_large`), and `upload.php` logs the exception to `moodledata/quizaccess_tagproctoring/logs/upload.log`.
- Fixed: the "Multiple Monitors Detected" overlay now closes by itself when the second display is disconnected (`screen` `change` event + 2 s poll) and returns if a display is attached later; no page reload needed.
- Changed: room-scan recording capped at 1 Mbps (`videoBitsPerSecond`) — a 45 s scan is ~5–6 MB instead of 12–15 MB. Recommended PHP `upload_max_filesize` / `post_max_size` ≥ 32M.
- Fixed: a second person in front of the camera was never reported (the monitor returned early for 2+ faces although the server scored `multiplefaces`); now logged after ~6 s with a webcam screenshot, max once per 30 s.
- Fixed: `faceaway` did not count towards the risk score and took no screenshot; now 20 points + webcam screenshot. Face-event screenshots always use the webcam.
- Fixed: screenshot rows/files and events of quiz attempts deleted in Moodle were never cleaned up; the cleanup task now removes them on every run (`tests/cleanup_files_test.php`).
- Changed: Firefox/Safari (no `screen.isExtended`) are blocked before the wizard and the attempt, with the list of supported browsers (Chromium 100+: Chrome, Edge, Brave, Opera).
- Changed: the wizard fits laptop screens without scrolling (`@media (max-height: 820px)`), verified at 1366×768, 1280×720, 1024×768.
- Tests: `media_validator_test::test_request_too_large`, `cleanup_files_test` (21 tests, 116 assertions).

## 1.0.2 (2026-11-18)

- Listed as a commercial plugin: the README states the licence terms, the 60-day trial, what is sent to the licence service and where the AI model files are downloaded from.
- Repository renamed to `moodle-quizaccess_tagproctoring`.

## 1.0.1 (2026-11-12)

- Plugins Directory review: GPL licence file, all user-facing text in language strings, HTML in JavaScript built with Mustache templates, upgrade savepoints in order, missing language strings added.
- Security fixes from the pre-release QA; scan deletion asks for confirmation and accepts POST only.
