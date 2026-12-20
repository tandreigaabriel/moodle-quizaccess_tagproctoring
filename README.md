# TAG Proctoring — Moodle Quiz Access Rule

**Component:** `quizaccess_tagproctoring`  
**Moodle:** 4.5+  
**PHP:** 8.1+  
**License:** GNU GPL v3 or later

**Guide with screenshots** (installation, settings, what the student sees, how to read each report): [proctoring.tandreig.com/guide](https://proctoring.tandreig.com/guide)

## Overview

TAG Proctoring is a quiz access rule plugin for Moodle that enables lightweight browser-based exam proctoring. Before a student can start a quiz attempt, they are guided through rules, a selfie, a photo ID, a room scan and screen sharing, in that order. During the attempt, the plugin monitors for suspicious behaviour and captures periodic screenshots from both the webcam and the shared screen. Instructors review proctoring data through a dedicated report page with per-attempt risk scores, evidence carousels, and manual override controls.

## Features

### Pre-exam wizard

- Practice exams show a separate “Hi &lt;first name&gt;!” welcome and “Let's start” button; real exams begin with the rules. Practice attempts send no alert emails and store no media, only readiness markers.
- Selfie capture with animated guide, auto-capture countdown, and blur/brightness/face validation.
- Photo ID capture with alignment guide box and face detection; auto-capture requires an ID-like object inside the green box, and the camera button also works.
- Room scan records one guided video in three parts: room (half the duration), desk surface (one quarter), then under the desk (one quarter). Parts advance automatically and a recorded voice (English, in `sounds/`) announces each part, an accepted scan and a scan that must be redone; a chime plays if a voice file cannot be played; “Next” can advance after at least 3 seconds per part. A duration of at least 45 seconds is recommended.
- Before recording, the optional “Room scan demonstration video” plays; otherwise an animated drawing is shown and respects reduced-motion preferences. Students can use “Test the sound”, “I'm ready, open my camera”, and “Watch the example again”.
- Only camera permission is requested; room-scan recordings have no microphone audio.
- On slower computers, object and face checks run sequentially with pauses, and the timer counts elapsed real seconds.
- On Moodle's separate “Start attempt” page, the standard Start button is hidden and the wizard starts.
- AI-assisted room scan object detection flags configured objects after “Minimum detections” intervals; a second person must be a separate confident detection, and “Redo” resets the count.
- Screen share prompt with surface-type enforcement (tab share blocked, full-screen or monitor required)
- Multi-monitor detection — blocks the exam while more than one display is active; the block lifts by itself when the extra display is unplugged and returns if one is connected during the attempt (Chromium only)
- Animated fullscreen takeover overlay with escalating warnings on repeated exits
- Mobile and unsupported browser blocking with clear messaging — Firefox and Safari are blocked before the wizard because they cannot detect a second monitor; the notice lists the supported browsers

### In-exam monitoring

- One departure produces one event: tab, window and full-screen signals arriving within about one second are grouped under the most specific type; short departures are recorded.
- When screen sharing is stopped, screen events use a full webcam photo. The return-to-full-screen panel reappears after sharing resumes, and evidence labels distinguish screenshots from webcam photos.
- Evidence screenshots on suspicious events (tab switch, window blur, right-click, face away, face turned, second person) — from the shared screen when available, from the webcam for face events; rate-limited and capped per attempt
- Evidence is captured when something suspicious happens: tab switch, window focus loss, right click, copy/paste, developer tools, full-screen exit, screen sharing stopped (webcam), second screen, face not visible / turned, second person — capped by "Max event logs per attempt"
- Optional periodic webcam evidence every "Screenshot interval" seconds (0 = off (the historical default); minimum 10 when on), capped by "Max screenshots per attempt"
- Event logging: tab switch, window blur, copy/paste, DevTools open, context menu, fullscreen exit, multiple screens (with a screenshot of the shared screen once sharing starts), screen-share stop
- Screen sharing is requested once per quiz page (a browser stream cannot survive a page load); the attempt summary opens inside the exam page, so it is not requested again for the summary or when going back to the questions; set "New page" to "Never, all questions on one page" so the student is asked only once
- Face presence via AI (BlazeFace, every "Face check interval" seconds): `faceaway` when no face is visible for "Face away after" seconds, `faceturn` when the head stays turned to the side (threshold = "Face-turn sensitivity"), `multiplefaces` when a second person is in front of the camera — all with a webcam screenshot, a risk score and a per-event cooldown
- Nothing is hard-coded: every interval, delay, size and cap is an admin setting ("Timings and limits"); caps scale with the quiz time limit ("per exam hour" values), so a 3-hour exam keeps all its evidence
- Status bar showing webcam dot, screen-share dot, and elapsed timer

### Instructor report

- Three-level drill-down: students → quiz sessions → evidence panel
- Per-attempt risk score (0–100) and risk level (High / Needs Review / Valid); duration shown in seconds under one minute
- AI summary block: plain-English event breakdown per attempt
- Flags panel with violation categories and screenshot carousel
- Room scan playback includes “Jump to: Room / Desk / Under the desk”; “Earlier room scans” retains previous recordings when a new scan replaces the current one.
- Selfie and ID photo display per student
- “Teacher review” groups identity decisions (“Same person” / “Not the same person”, initially “Not checked yet”) and attempt decisions (“Mark as Valid” / “Mark as Reviewed”).
- Moodle dialogues are used for report confirmations and messages.
- Grant rescan (allow student to re-record room scan)
- Delete screenshots, delete events, delete scan data per student; deleting a quiz attempt from Moodle's results flags the student for a new readiness check at the next attempt
- CSV export of all attempt data
- Search/filter student list

### Administration

- Risk scoring with configurable per-event weights and threshold boundaries
- Post-attempt email alerts to configured recipients when risk is Medium or High
- Grades table badges show Valid / Needs Review / Invalid and follow the teacher’s “Mark as Valid” override.
- A retention period of 0 keeps evidence indefinitely.
- Automatic data retention cleanup via scheduled task (also removes rows left behind by deleted attempts)
- Optional S3-compatible object storage for all media (AWS S3, Supabase Storage, MinIO, Cloudflare R2): uploads go straight to the bucket, invigilators open them through 10-minute presigned links, and deletes, retention and privacy requests remove the objects too
- Full Moodle Privacy API (GDPR data export and deletion)
- Retention and the Moodle Privacy API include earlier room scans (`scanhist`); “Delete scan” deletes them too.
- S3 Endpoint URL validation requires a complete HTTP or HTTPS address, for example `https://…`.
- Licence key management with automatic activation

## Requirements

- Moodle 4.5 or later
- PHP 8.1 or later
- HTTPS required — webcam, screen share, and MediaRecorder APIs require a secure context
- Browser: Google Chrome, Microsoft Edge, Brave or Opera — Chromium 100 or newer on Windows, macOS or Linux (the Window Management API is needed for multi-monitor detection). Firefox, Safari, phones and tablets are blocked with a notice.
- PHP `upload_max_filesize` and `post_max_size` of at least 32M (a 45-second room scan is about 5–6 MB; the student sees the server limit if an upload is rejected)
- Storage: by default all media goes through the Moodle File API (so `tool_objectfs` can offload it); alternatively enable the plugin's own "Object storage (S3)" section to keep videos and photos in an S3-compatible bucket. The retention task deletes expired and orphaned files wherever they are stored
- A TAG Proctoring licence key for the site, obtained through Moodle Marketplace (see *Commercial licence*)

## Commercial licence

TAG Proctoring is a **commercial plugin sold through Moodle Marketplace**. The code is GPL v3 or later;
using it on a site requires a licence key for that site.

- **Purchase:** one licence per Moodle site (domain), billed yearly, bought on the plugin's Moodle
  Marketplace listing. The licence key is issued after the purchase and is bound to the site's domain.
- **Without a valid key** proctoring cannot be enabled on quizzes. Quizzes themselves keep working,
  without proctoring. After a licence expires there is a seven-day grace period.
- **What is sent to the licence service:** the site domain, the licence key and the Moodle version, to
  `https://tandreig.com/api/license/activate`, when the key is activated and once a week by a
  scheduled task. No student data, recordings or quiz data are sent to it; all proctoring data stays
  on your Moodle site.
- **AI models:** the TensorFlow.js libraries are bundled with the plugin, but the student's browser
  downloads the COCO-SSD and BlazeFace model files from Google's TensorFlow model hosting when the
  pre-exam check starts. Webcam images are analysed inside the browser and are never sent there.
- Terms: [proctoring.tandreig.com/terms](https://proctoring.tandreig.com/terms) ·
  Privacy: [proctoring.tandreig.com/privacy](https://proctoring.tandreig.com/privacy)

## Source and issue tracker

[Source repository](https://github.com/tandreigaabriel/moodle-quizaccess_tagproctoring) ·
[Issues](https://github.com/tandreigaabriel/moodle-quizaccess_tagproctoring/issues)

## Installation

1. Copy the `tagproctoring` folder into `mod/quiz/accessrule/` inside your Moodle installation so the path is:
   ```
   mod/quiz/accessrule/tagproctoring/
   ```
2. Log in as a Moodle administrator and go to **Site administration → Notifications** to run the database upgrade. This creates the required tables.
3. Enter the licence key received with your Moodle Marketplace purchase: go to **Site administration → Plugins → Activity modules → Quiz → TAG Proctoring** and paste it. The plugin contacts the activation service and stores the licence status.
4. Enable the access rule on a quiz via **Quiz settings → Extra restrictions on attempts → Enable TAG Proctoring**.

## Configuration

### Global settings — Site administration → Plugins → Activity modules → Quiz → TAG Proctoring

For numeric tuning and limits below, empty means the default and 0 means zero where allowed.

| Setting                     | Description                                                             |
| --------------------------- | ----------------------------------------------------------------------- |
| Licence key                 | External activation key — contact the provider for terms                          |
| Room scan demonstration video | Optional `.mp4` or `.webm`; an animated drawing is shown if absent |
| Enable room scan            | Master switch for the room scan wizard step                             |
| Enable screenshots          | Master switch for in-exam screenshot capture                            |
| Screenshot on these events  | Which suspicious events take a screenshot (default: all)                |
| Minimum seconds between screenshots | Spacing between event captures, browser + server (default: 2): the frame is grabbed at the moment of the event and queued, so the gap paces uploads instead of dropping evidence; periodic captures never block an event capture; empty or 0 uses 2 seconds, while sites upgraded from 1.0.6 with 0 retain 1 second |
| Enable event logging        | Master switch for in-exam event tracking                                |
| Data retention period       | Days before scan videos and screenshots are purged (default: 30)        |
| Screenshot interval         | Seconds between periodic webcam captures; 0 = off (default), min 10    |
| Max screenshots per attempt | Cap for periodic captures per attempt (default: 20); event captures are capped by Max event logs |
| AI confidence threshold     | Minimum confidence for object detection (default: 0.35)                 |
| Flagged object types        | One COCO-SSD class per line that triggers a suspicious flag             |
| Minimum detections          | Intervals (~1 s) an object must be seen in before it counts (default: 3)|
| Face-turn sensitivity       | Nose offset / eye distance above which the head counts as turned (0.30)|
| Timings and limits          | Face check interval (3 s), face away after (9 s), face turned after (9 s), second person after (6 s), face alert cooldown (30 s), DevTools check interval (10 s), DevTools size threshold (default 160 px; cannot be disabled via the threshold), second-screen capture wait (300 s), same event repeat window (5 s), screen capture width (1920 px; range 320–1920), webcam capture width (480 px; range 160–1920), JPEG quality (55; range 1–100), max event screenshots per attempt (0 = Max event logs), max event logs per exam hour (200), max periodic screenshots per exam hour (120) — for quizzes with a time limit the caps become max(absolute, per hour x hours) |
| Risk weights | Multiple faces (40), no face (20), face away (20), face turn (10), capability warning (20), face-match mismatch (40), face-match unknown (10); zero disables the respective contribution. High-event weights apply once; face turn and capability warning apply per event up to three. |
| High risk threshold         | Risk score at or above which an attempt is marked High (default: 50)    |
| Medium risk threshold       | Score at or above which an attempt is marked Needs Review (default: 20) |
| Email alerts                | Enable post-attempt alert emails                                        |
| Alert recipients            | Comma-separated email addresses; defaults to quiz teachers when empty   |
| Object storage (S3)         | Enable, endpoint URL, region, bucket, access key, secret, path-style, key prefix — see below |

### Sizing the limits for your exams

Nothing is hard-coded: the monitor stops **storing** evidence for an attempt once a cap is reached (the exam itself continues), so size the caps from your longest exam, not from the default. A screenshot is only stored together with its event: if the event cap is reached, or the same event repeats inside the "Same event repeat window", no picture is taken either.

**How the caps work**

- Quiz **with a time limit**: cap = the larger of the absolute value and `per exam hour x hours` (hours rounded up). Defaults: events 500 absolute / 200 per hour; event screenshots = the event cap; periodic screenshots 20 absolute / 120 per hour (one every 30 s).
- Quiz **without a time limit**: only the absolute values apply - set them for the longest session you expect (rule of thumb: 200 events per hour).

| Exam length (time limit) | Hours used | Event cap (500 / 200 per h) | Periodic cap, interval 30 s (20 / 120 per h) |
| ------------------------ | ---------- | --------------------------- | -------------------------------------------- |
| 45 min                   | 1          | 500                         | 120                                          |
| 125 min                  | 3          | 600                         | 360                                          |
| 3 h                      | 3          | 600                         | 360                                          |
| 4 h                      | 4          | 800                         | 480                                          |

**Recommended set-up for 2-3 hour exams**

1. Quiz settings: give the quiz a time limit (the caps scale from it) and set "Layout → New page: Never, all questions on one page" so screen sharing is requested once.
2. "Screenshot on these events": tick everything you want evidence for (default: all); "Minimum seconds between screenshots": 2.
3. "Max event logs per attempt" 500 and "per exam hour" 200 cover a 3-hour exam (600). Raise the per-hour value if your students generate more alerts (e.g. many face-away alerts when they read printed material - or raise "Face away after" to 15-20 s instead).
4. Periodic screenshots: leave "Screenshot interval" at 0 unless you need a timeline; 60 s with 60 per hour is a good compromise for long exams.
5. "Data retention period": at least the length of your appeal window (default 30 days); evidence is deleted from Moodle **and** from the S3 bucket after that.
6. Storage (measured on real hardware): a screen capture (960 px, quality 55) is roughly 25-100 KB depending on what is on the screen, a webcam capture (480 px) 10-30 KB, a 45-second room scan 3-6 MB. Example: 300 students x 3 h with ~20 events each ~ 300 x 20 x 50 KB ~ 0.3 GB per exam plus ~1.5 GB of room scans; with periodic captures every 30 s add 360 x 15 KB ~ 5 MB per student. Use the S3 option for anything beyond a few hundred students.

### Object storage (S3-compatible)

1. Create a private bucket and an access key with read/write/delete on it.
2. Fill in the "Object storage (S3)" settings: endpoint (AWS: `https://s3.<region>.amazonaws.com`; Supabase: `https://<project>.storage.supabase.co/storage/v1/s3`; MinIO: your server URL), region, bucket, key, secret. Keep "Path-style addressing" on for Supabase/MinIO/R2; turn it off only for AWS virtual-hosted URLs.
3. Select "S3-compatible storage" as Storage backend and save. From now on new room-scan videos, selfies, ID photos and screenshots are uploaded to `<prefix>/<quiz id>/<user id>/<area>/<file>`; files already in Moodle keep being served from Moodle. If an upload to the bucket fails, the file is kept in Moodle instead.
4. The plugin signs requests itself (AWS Signature V4) and does not need the AWS SDK or `tool_objectfs`. Invigilators receive 10-minute presigned links, so the bucket can stay private.

### Dropbox storage

Your institution owns the Dropbox app and pays Dropbox directly. The TAG Proctoring licence does not include storage.

Create an app at https://www.dropbox.com/developers/apps using Scoped access and App folder. Under Permissions enable `files.metadata.read`, `files.metadata.write`, `files.content.read`, and `files.content.write`, then submit the changes. Register the Redirect URI shown in the plugin settings; HTTP is permitted for localhost. Development mode supports up to 50 connected accounts; apply for production to connect more.

Enter the app key and secret in the plugin settings, save, then connect Dropbox and select Dropbox as the storage backend. Use the connection test to check access. Media is stored under `<folder>/<quiz>/<user>/<area>/`. Temporary links last four hours; the S3 presigned link setting applies only to S3. Files larger than 150 MB use upload sessions; Dropbox rate limits also apply.

For GDPR purposes, media is stored on Dropbox servers in the account's region. Privacy deletion removes the relevant quiz or user folder.

### Per-quiz settings — Quiz settings → Extra restrictions on attempts

| Setting                                | Description                                                                |
| -------------------------------------- | -------------------------------------------------------------------------- |
| Enable TAG Proctoring                  | Activates proctoring for this quiz                                         |
| Require room scan                      | Forces the room scan step in the wizard                                    |
| Room scan duration                     | Maximum recording time in seconds for this quiz (overrides global, within configured bounds) |
| Require new room scan for each attempt | The whole readiness check is done again before each attempt, not just the first. The default for new exams is in the site settings |
| Practice exam (do not keep videos and photos) | Students go through every step, but no video, photo or screenshot is kept and no alert email is sent; events are still logged |

## Author & Support

**Author:** Andrei Toma — TAG Digital Solutions Ltd (trading as TAG Web Design & Development), [tandreig.com](https://tandreig.com)  
**Copyright:** © 2026 TAG Digital Solutions Ltd  
**Support:** plugins@tandreig.com (included in the yearly subscription)  
**Licence key:** issued with the Moodle Marketplace purchase

### v1.0.0 — 2026-07-12

- Initial stable release
- Fixed: PHPCS — 0 errors, 0 warnings across all plugin files
- Fixed: Mustache CI — example context added to report.mustache, HTML validation errors resolved
- Fixed: PSR12 — blank line after class opening brace in send_attempt_alert.php
- Fixed: Missing lang string `wizard_id_checklist_title`
- Fixed: Lang file rewritten with all 260+ strings in strict lexicographic order, section comments removed

## Maintenance update 1.0.1

This update requires the standard Moodle plugin upgrade before the new code is used.
It adds a small per-attempt record for one-time preflight timer compensation.
The record is independent of the instructor's editable event list and is included in
Privacy API export and erasure. Retention removes it after the completed attempt expires.

Student uploads never provide the instructor's identity-verification verdict. Replacing
a selfie or ID photo clears the previous verdict so an instructor can review the new evidence.
Images must decode as JPEG or PNG, have at most 16 million pixels, and be at most 10 MiB.
Recordings must be recognised WebM or MP4 containers of at most 100 MiB. Site upload limits also apply.
The video check validates the container type; it does not transcode or decode every video frame.

Regression tests in `tests/` require Moodle's separate PHPUnit database and dataroot.
Never initialise or run that suite against a restored site containing user data.

### Room scan and S3 settings

Upgrades preserve the previous site-wide room-scan behaviour (45 seconds, enabled); administrators can re-save settings afterwards.

In site administration, TAG Proctoring settings provide a room-scan master switch and a site duration between the configured minimum and maximum (defaults 30 and 180 seconds; duration default 45). A quiz can override the duration; an empty quiz setting follows the site value. During upgrade, existing 45-second values become site defaults, including values entered explicitly.

Save the S3 settings and use **Test S3 connection** to check upload, listing, signed download and deletion. The test also works while S3 storage is disabled.

Your institution owns the S3 bucket and pays its storage provider directly. The TAG Proctoring licence does not include storage.

## Upgrading to 1.0.11

Run the Moodle plugin upgrade, then purge caches. The upgrade adds the tables `quizaccess_tagproctoring_alive` and `quizaccess_tagproctoring_aireview`, the quiz settings for an optional ID photo and permitted paper, one scheduled task (AI review summaries, every 15 minutes) and one message provider. It adds no capabilities or web services.

- AI review is a beta feature and is off by default. Nothing is sent to an AI service until an administrator turns it on.
- The settings `scan_min_record_seconds`, `scan_video_bitrate` and `risk_score_faceturn` are removed; they are replaced or no longer needed.
- Main and accent colours can be changed in the plugin settings.

## Upgrading to 1.0.9

Run the Moodle plugin upgrade to create `quizaccess_tagproctoring_scanhist` and add `scan_parts` to the current and historical scan tables, then purge caches. Optionally upload a room scan demonstration video in the plugin's global settings. This release adds no capabilities, web services or scheduled tasks.

## Settings added in 1.0.7

Site administration → Plugins → Activity modules → Quiz → TAG Proctoring. Empty values use defaults; zero is literal only for numeric settings with minimum zero, while other numeric settings (including risk thresholds, minimum 1, and AI confidence and face-turn sensitivity, minimum 0.01) use their defaults. The medium risk threshold must be lower than the high threshold (defaults 20 and 50).


### Risk scoring

| Display name | Key | Default | Allowed range | Purpose |
|---|---|---:|---|---|
| Score: multiple faces | `risk_score_multiplefaces` | 40 | 0–100 | Points once per attempt |
| Score: no face | `risk_score_noface` | 20 | 0–100 | Points once per attempt |
| Score: face away | `risk_score_faceaway` | 20 | 0–100 | Points once per attempt |
| Score: head turned away repeatedly or for a long time | `risk_score_faceturnrepeat` | 20 | 0–100 | Points per event, capped at three; a single short turn scores nothing |
| Score: capability warning | `risk_score_capabilitywarning` | 20 | 0–100 | Points per event, capped at three |
| Score: face match mismatch | `risk_score_facematch_mismatch` | 40 | 0–100 | Points once per attempt |
| Score: face match unknown | `risk_score_facematch_unknown` | 10 | 0–100 | Points once per attempt |

### Timings

| Display name | Key | Default | Allowed range | Purpose |
|---|---|---:|---|---|
| Face check interval | `face_check_interval` | 3 | 1–60 seconds | Face detection polling |
| Face away delay | `face_away_seconds` | 9 | 1–3600 seconds | Delay before alert |
| Face turn delay | `face_turn_seconds` | 9 | 1–3600 seconds | Delay before alert |
| Multiple faces delay | `multiplefaces_seconds` | 6 | 1–3600 seconds | Delay before alert |
| Face alert cooldown | `face_alert_cooldown` | 30 | 1–3600 seconds | Alert spacing |
| Developer tools check interval | `devtools_check_interval` | 10 | 1–3600 seconds | Polling interval |
| Second screen wait | `multiplescreen_wait` | 300 | 1–3600 seconds | Capture wait |
| Event repeat window | `event_dedupe_seconds` | 5 | 0–3600 seconds | Duplicate event suppression |
| Event screenshot cap | `max_event_screenshots` | 0 | 0–100000 | Absolute cap; zero uses event cap |
| Events per hour | `maxevents_per_hour` | 200 | 0–100000 | Time-based event cap |
| Screenshots per hour | `maxscreenshots_per_hour` | 120 | 0–3600 | Time-based periodic cap |
| Screen capture width | `screenshot_width` | 1920 | 320–1920 pixels | Capture width |
| Webcam capture width | `webcam_width` | 480 | 160–1920 pixels | Capture width |
| JPEG quality | `screenshot_quality` | 55 | 1–100 percent | Capture quality |
| Developer tools size threshold (pixels) | `devtools_size_threshold` | 160 | 1–5000 | Window size difference above which developer tools may be open |
| Frame cache ms | `frame_cache_ms` | 2000 | 500–10000 | Frame cache ms |
| Sync interval ms | `sync_interval_ms` | 2000 | 500–10000 | Sync interval ms |
| Event shot grace ms | `event_shot_grace_ms` | 500 | 0–5000 | Event shot grace ms |
| Scan countdown seconds | `scan_countdown_seconds` | 5 | 0–30 | Scan countdown seconds |
| Selfie min face ratio | `selfie_min_face_ratio` | 0.05 | 0.01–0.5 | Selfie min face ratio |
| Min brightness | `min_brightness` | 30 | 0–128 | Min brightness |
| Min brightness idphoto | `min_brightness_idphoto` | 25 | 0–128 | Min brightness idphoto |
| Idbox change threshold | `idbox_change_threshold` | 30 | 0–255 | Idbox change threshold |
| Idbox changed ratio | `idbox_changed_ratio` | 0.35 | 0–1 | Idbox changed ratio |
| Idbox edge min | `idbox_edge_min` | 6 | 0–255 | Idbox edge min |
| Selfie max face y | `selfie_max_face_y` | 0.65 | 0.3–1 | Selfie max face y |
| Report shot match seconds | `report_shot_match_seconds` | 90 | 5–600 | Report shot match seconds |

### Limits

| Display name | Key | Default | Allowed range | Purpose |
|---|---|---:|---|---|
| Maximum image bytes | `max_image_bytes` | 10485760 | 1–1073741824 | Maximum image bytes |
| Maximum video bytes | `max_video_bytes` | 104857600 | 1–1073741824 | Maximum video bytes |
| Maximum image pixels | `max_image_pixels` | 16000000 | 1–100000000 | Maximum image pixels |
| S3 link lifetime in seconds | `s3_presigned_seconds` | 600 | 60–3600 | S3 link lifetime in seconds |
| S3 request timeout in seconds | `s3_timeout_seconds` | 600 | 30–3600 | S3 request timeout in seconds |
| S3 connection timeout in seconds | `s3_connect_timeout_seconds` | 20 | 5–120 | S3 connection timeout in seconds |
| Minimum scan duration in seconds | `scan_min_seconds` | 30 | 1–3599; less than maximum | Minimum scan duration in seconds |
| Maximum scan duration in seconds | `scan_max_seconds` | 180 | 2–3600; greater than minimum | Maximum scan duration in seconds |

## Limits

Site administration → Plugins → Activity modules → Quiz → TAG Proctoring → Limits controls media sizes and image pixels, S3 timeouts and link lifetime, and scan duration bounds. The minimum scan duration must be lower than the maximum; save them in an order that preserves this relationship. PHP and site upload limits also apply. Multipart requests need space for form fields and boundaries. Saved site and quiz durations outside the bounds are clamped at runtime; re-save quizzes to see the effective values. Existing settings retain their previous defaults.

When scan bounds and the site duration are submitted together, each duration is checked against the submitted valid bounds. Moodle may save valid bounds even if it rejects the duration; the previous duration stays saved and is clamped at runtime, and the form displays the validation error. Re-save affected quizzes to see their effective duration.

`retentiondays` and `screenshotinterval` remain text settings: zero disables retention and periodic captures respectively. No new maximum is imposed on these existing settings in this update; changing their validation requires separately testing legacy values and the active interval's minimum of 10 seconds.
