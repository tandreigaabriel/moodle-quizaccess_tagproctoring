// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Pre-exam wizard: room scan, selfie, ID photo, screen-share verification.
 *
 * @module     quizaccess_tagproctoring/recorder
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global cocoSsd, blazeface */

define("quizaccess_tagproctoring/recorder", ['core/str', 'quizaccess_tagproctoring/strings', 'core/log',
    'quizaccess_tagproctoring/ai_extensions'],
function(Str, I18n, Log, AiExtensions) {
    'use strict';

    var cfg = {};
    var T = {scanMinRecordSeconds: 10, scanVideoBitrate: 1000000, scanCountdownSeconds: 5,
        selfieMinFaceRatio: 0.05, minBrightness: 30, idboxChangeThreshold: 30,
        idboxChangedRatio: 0.35, idboxEdgeMin: 6, minBrightnessIdphoto: 25, selfieMaxFaceY: 0.65};
    // Error strings loaded from Moodle lang on init.
    var ES = {};

    // Step completion flags: 0=rules, 1=roomscan, 2=selfie, 3=idphoto, 4=screenshare.
    var done = [false, false, false, false, false];
    // Order on screen: rules, selfie, ID photo, room scan, ready. The panel ids keep their
    // old numbers (1 = room scan), STEP_POS gives each one its place on the bar.
    var STEP_POS = [0, 3, 1, 2, 4];
    // Step 5 (screen sharing) is ready as soon as the wizard loads, but it is only shown as done when
    // the student gets there: marking it done at load showed a green tick before steps 2-4 were done.
    var screenStepReady = false;

    // Shared webcam stream (reused across steps 1–3).
    var webcamStream = null;
    var mediaRecorder = null;
    var recordedChunks = [];

    // AI detection state.
    var tfModel = null;
    // Object model used for room scan checks.
    var scanModelName = '';
    var faceModel = null;
    var detectedObjects = {};
    // Best confidence (0-1) per flagged class in this take, and how many takes were uploaded.
    var bestScores = {};
    var scanTake = 0;
    // What the room-scan detector did in this take (for the reviewer and for us): when it was ready,
    // how many checks ran per part, in how many a face was seen (a face in the desk / under-desk part
    // means the camera was not turned there), and the best "cell phone" score even below the limit.
    var scanStats = null;
    // Room-scan part being recorded now (1 room, 2 desk, 3 under the desk; 0 = not recording).
    var scanPartNow = 0;
    // Last face checks of the room part (true = a face was seen), newest last (build 2026121209).
    var scanRoomFaces = [];
    // Checks in a row each thing was seen in (build 2026121218): it counts only from "Checks in a row" on.
    var scanRuns = {};
    // Camera picture turned sideways (build 2026121218): 0, 90 or 270 degrees, found before recording from the way
    // the student's face is upright; every check then looks at the picture turned upright.
    var scanRotation = 0;
    var scanRotationSettled = false;
    var scanRotationCandidate = -1;
    var scanRotationHits = 0;
    var scanUprightCanvas = null;
    var scanProbeCanvas = null;
    // Time (ms) the detector models finished loading, and the time this take started recording.
    var detectorReadyAt = 0;
    var scanRecordStart = 0;
    var detectionInterval = null;
    /** True while a room-scan detection is still running (slow computers: never start a second one). */
    var scanDetectBusy = false;
    // Earliest time (ms) the next room-scan detection may start (adaptive pause, see detectScanFrame).
    var scanNextAllowed = 0;

    // Vendor base URL — resolved from cfg.vendorBase at runtime (set in rule.php).
    // Falls back to jsDelivr CDN if local files are not yet deployed.

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Shorthand for getElementById.
     *
     * @param {string} id Element ID.
     * @returns {HTMLElement|null} The element, or null.
     */
    function el(id) {
        return document.getElementById(id);
    }

    /**
     * Show the wizard step at index idx and update indicator states.
     *
     * @param {number} idx Step index to activate (0–4).
     */
    function showStep(idx) {
        var pos = STEP_POS[idx];
        for (var i = 0; i < 5; i++) {
            var panel = el('tagwiz-step-' + i);
            if (panel) {
                panel.style.display = (i === idx) ? 'block' : 'none';
            }
            var ind = el('tagwiz-ind-' + i);
            if (ind) {
                ind.className = 'tagwiz-ind';
                if (STEP_POS[i] < pos || done[i]) {
                    ind.classList.add('tagwiz-ind--done');
                } else if (i === idx) {
                    ind.classList.add('tagwiz-ind--active');
                }
            }
            // Connectors are numbered by position on the bar (0 = after the first circle).
            var conn = el('tagwiz-conn-' + i);
            if (conn) {
                conn.className = 'tagwiz-connector' + (i < pos ? ' tagwiz-connector--done' : '');
            }
        }
    }

    /**
     * Mark a wizard step as complete and update its indicator.
     *
     * @param {number} idx Step index to mark done.
     */
    function markDone(idx) {
        done[idx] = true;
        var ind = el('tagwiz-ind-' + idx);
        if (ind) {
            ind.className = 'tagwiz-ind tagwiz-ind--done tagwiz-ind--pop';
            setTimeout(function() {
                ind.classList.remove('tagwiz-ind--pop');
            }, 500);
        }
    }

    /**
     * Mark a wizard step as failed and update its indicator.
     *
     * @param {number} idx Step index to mark failed.
     */
    function markFailed(idx) {
        var ind = el('tagwiz-ind-' + idx);
        if (ind) {
            ind.className = 'tagwiz-ind tagwiz-ind--failed';
        }
    }

    /**
     * Set a status message element's text and Bootstrap alert class.
     *
     * @param {string} elId Element ID of the status container.
     * @param {string} msg  Message text to display.
     * @param {string} type Bootstrap alert type (e.g. 'danger', 'success'), or '' for plain.
     */
    function setStatus(elId, msg, type) {
        var s = el(elId);
        if (!s) {
            return;
        }
        s.textContent = msg;
        if (s.classList.contains('tagwiz-overlay-status') || elId === 'tagwiz-rs-status') {
            s.className = 'tagwiz-overlay-status' + (type ? ' tagwiz-overlay-status--' + type : '');
            return;
        }
        s.className = 'tagwiz-status-msg' + (type ? ' alert alert-' + type + ' mt-2 py-1 px-2' : '');
    }

    // ── Webcam bootstrap ────────────────────────────────────────────────────

    /**
     * Ensure the shared webcam stream is active, then invoke callback.
     *
     * @param {Function} callback Called with (stream) on success or (null, err) on failure.
     */
    function ensureWebcam(callback) {
        if (webcamStream && webcamStream.active) {
            callback(webcamStream);
            return;
        }

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            callback(null, new Error(ES.mediaUnavailable || I18n.get('ui_media_devices_are_not_available_in_this_browser')));
            return;
        }

        // Camera only: the plugin does not record the student's voice or room sound (Andrei, 1.0.20). An open
        // microphone also makes Windows turn other sounds down, so the room-scan chime was not heard.
        // The callback runs outside the promise chain (setTimeout), so an error inside it is never
        // mistaken for a camera failure.
        getVideoOnlyStream(null)
            .then(function(stream) {
                webcamStream = stream;
                setTimeout(callback, 0, stream);
                return;
            })
            .catch(function(err) {
                setTimeout(callback, 0, null, err);
            });
    }

    /**
     * Attach a media stream to a video element and begin playback.
     *
     * @param {HTMLVideoElement} videoEl Target video element.
     * @param {MediaStream}      stream  Stream to attach.
     */
    function attachStream(videoEl, stream) {
        if (!videoEl || !stream) {
            return;
        }
        videoEl.srcObject = stream;
        videoEl.play().catch(function() {
            // Nothing to do.
        });
    }

    /**
     * Pick the best room-scan recording format supported by the current browser.
     *
     * @returns {{mimeType: string, extension: string}|null} Supported format info.
     */
    function getRecordingFormat() {
        var types = [
            {mimeType: 'video/webm;codecs=vp9,opus', extension: 'webm'},
            {mimeType: 'video/webm;codecs=vp8,opus', extension: 'webm'},
            {mimeType: 'video/webm', extension: 'webm'},
            {mimeType: 'video/mp4;codecs=h264,aac', extension: 'mp4'},
            {mimeType: 'video/mp4', extension: 'mp4'}
        ];

        if (!window.MediaRecorder) {
            return null;
        }

        if (!MediaRecorder.isTypeSupported) {
            return {mimeType: '', extension: 'webm'};
        }

        for (var i = 0; i < types.length; i++) {
            if (MediaRecorder.isTypeSupported(types[i].mimeType)) {
                return types[i];
            }
        }

        return null;
    }

    // ── AI Detection ─────────────────────────────────────────────────────────

    /**
     * Hide RequireJS's AMD flag (define.amd) while a UMD library loads, so TF.js / COCO-SSD / BlazeFace register
     * as browser globals instead of anonymous AMD modules. define() itself stays in place: Moodle may load its own
     * modules at the same moment (hiding define broke them: "define is not a function"). Counted on window so
     * overlapping loads (monitor + recorder) put the flag back only once, after the last one.
     */
    function hideAmd() {
        var d = window.define;
        if (!d) {
            return;
        }
        if (!window.tagproctoringAmdHold) {
            window.tagproctoringSavedAmd = d.amd;
            d.amd = undefined;
        }
        window.tagproctoringAmdHold = (window.tagproctoringAmdHold || 0) + 1;
    }

    /**
     * Put define.amd back after the last overlapping library load finished.
     */
    function restoreAmd() {
        if (!window.tagproctoringAmdHold) {
            return;
        }
        window.tagproctoringAmdHold--;
        if (!window.tagproctoringAmdHold && window.define) {
            window.define.amd = window.tagproctoringSavedAmd;
        }
    }

    /**
     * Dynamically load an external script while temporarily hiding RequireJS define
     * to prevent "Mismatched anonymous define()" errors from TF.js / COCO-SSD / BlazeFace.
     *
     * @param {string}   src      Script URL to load.
     * @param {Function} callback Called with no args on success, or ("error") on failure.
     */
    function loadScript(src, callback) {
        var called = false;
        var finish = function(err) {
            if (!called) {
                called = true;
                callback(err);
            }
        };
        // One shared download per library for the whole page (monitor.js and recorder.js both load TF.js):
        // a second caller waits for the first download instead of continuing before the library is ready.
        var reg = window.tagproctoringScripts = window.tagproctoringScripts || {};
        var pending = reg[src];
        if (!pending) {
            if (document.querySelector('script[src="' + src + '"]')) {
                finish();
                return;
            }
            // Download first with nothing hidden, then run the code in one go: define.amd is hidden only while
            // the library starts (synchronously), so Moodle code that checks define.amd at the same moment (icon
            // system, notifications: "SystemClass is not a constructor") can never see it missing.
            pending = fetch(src, {credentials: 'same-origin'}).then(function(r) {
                if (!r.ok) {
                    throw new Error('HTTP ' + r.status);
                }
                return r.text();
            }).then(function(code) {
                var s = document.createElement('script');
                s.text = code + '\n//# sourceURL=' + src;
                hideAmd();
                document.head.appendChild(s);
                restoreAmd();
                return true;
            });
            reg[src] = pending;
        }
        pending.then(function() {
            finish();
            return true;
        }).catch(function() {
            finish('error');
        });
    }

    /**
     * Load TF.js, COCO-SSD, and BlazeFace, then start a detection interval
     * that populates detectedObjects from the room-scan video feed.
     *
     * @param {HTMLVideoElement} videoEl Live webcam video element to analyse.
     */
    function startAI(videoEl) {
        var jsBase = (cfg && cfg.vendorBase)
            ? cfg.vendorBase + '/js'
            : 'https://cdn.jsdelivr.net/npm';
        var TFJS = (cfg && cfg.vendorBase)
            ? jsBase + '/tf.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@4.11.0/dist/tf.min.js';
        var COCO = (cfg && cfg.vendorBase)
            ? jsBase + '/coco-ssd.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow-models/coco-ssd@2.2.3/dist/coco-ssd.min.js';
        var FACE = (cfg && cfg.vendorBase)
            ? jsBase + '/blazeface.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow-models/blazeface@0.0.7/dist/blazeface.min.js';

        loadScript(TFJS, function() {
            if (!window.tf) {
                return;
            }
            loadScript(FACE, function() {
                loadCocoThenFaces(COCO, videoEl);
            });
        });
    }

    /**
     * Load COCO-SSD for the objects, then the face model.
     *
     * @param {string} cocoUrl COCO-SSD script URL.
     * @param {HTMLVideoElement} videoEl Room scan video.
     */
    function loadCocoThenFaces(cocoUrl, videoEl) {
        loadScript(cocoUrl, function() {
            cocoSsd.load().then(function(model) {
                tfModel = model;
                scanModelName = 'coco-ssd';
                loadScanModels(videoEl);
                return;
            }).catch(Log.error);
        });
    }

    /**
     * Load the face model, then check the room scan video once a second (the object model is loaded).
     *
     * @param {HTMLVideoElement} videoEl Room scan video.
     */
    function loadScanModels(videoEl) {
        blazeface.load().then(function(face) {
            faceModel = face;
            detectorReadyAt = Date.now();
            startScanChecks(videoEl);
            return;
        }).catch(Log.error);
    }

    /**
     * Start the once-a-second room-scan checks (if the models are loaded and they are not running yet).
     *
     * Each upload stops the checks, so a redo must start them again: before build 2026120704 a redo was never
     * checked at all (Andrei's TEST attempt 269: the phone made him redo the scan, the redo had 0 checks).
     *
     * @param {HTMLVideoElement} videoEl Room scan video.
     */
    function startScanChecks(videoEl) {
        if (!tfModel || !faceModel || detectionInterval) {
            return;
        }
        scanDetectBusy = false;
        scanNextAllowed = 0;
        detectionInterval = setInterval(function() {
            detectScanFrame(videoEl);
        }, 1000);
    }

    /**
     * Check one frame of the room scan for flagged objects, extra people and extra faces.
     *
     * @param {HTMLVideoElement} videoEl Room scan video.
     */
    function detectScanFrame(videoEl) {
        // Without a graphics card TensorFlow runs on the CPU and one check can block the page for over a
        // second. Never start a check while one is running (they pile up and freeze the page), and after
        // each check pause twice as long as it took, so the page (Stop button, timer) stays responsive
        // at least two thirds of the time. Fast computers still check every second.
        if (scanDetectBusy || Date.now() < scanNextAllowed || !videoEl || videoEl.readyState < 2) {
            return;
        }
        scanDetectBusy = true;
        var checkStart = Date.now();
        // The two models run one after the other with a short break between them (a timer, not only a
        // promise chain), so clicks and the timer can be handled in between.
        var partNow = scanPartNow;
        // The picture turned upright when the camera sends it sideways (build 2026121218).
        if (!scanUprightCanvas) {
            scanUprightCanvas = document.createElement('canvas');
        }
        var frame = turnedFrame(videoEl, scanRotation, scanUprightCanvas);
        tfModel.detect(frame).then(function(objects) {
            countScanObjects(objects, partNow);
            noteScanCheck(partNow, objects, null);
            return new Promise(function(resolve) {
                setTimeout(resolve, 0);
            });
        }).then(function() {
            return faceModel ? faceModel.estimateFaces(frame, false) : null;
        }).then(function(faces) {
            if (faces) {
                countScanFaces(faces);
                noteScanCheck(partNow, null, faces);
            }
            return findScanRotation(videoEl, faces);
        }).then(function() {
            scanCheckFinished(checkStart);
            return;
        }).catch(function(err) {
            scanCheckFinished(checkStart);
            Log.error(err);
        });
    }

    /**
     * A room-scan check finished: allow the next one after a pause twice as long as this one took.
     *
     * @param {number} checkStart Time (ms) the check started.
     */
    function scanCheckFinished(checkStart) {
        scanDetectBusy = false;
        scanNextAllowed = Date.now() + 2 * (Date.now() - checkStart);
    }

    /**
     * The video frame turned by the given degrees on a canvas, or the video itself for 0 (build 2026121218).
     *
     * @param {HTMLVideoElement} videoEl Video.
     * @param {number} deg 0, 90 or 270.
     * @param {HTMLCanvasElement} canvas Work canvas.
     * @return {HTMLVideoElement|HTMLCanvasElement}
     */
    function turnedFrame(videoEl, deg, canvas) {
        if (!deg) {
            return videoEl;
        }
        var vw = videoEl.videoWidth || 640;
        var vh = videoEl.videoHeight || 480;
        if (canvas.width !== vh || canvas.height !== vw) {
            canvas.width = vh;
            canvas.height = vw;
        }
        var ctx = canvas.getContext('2d');
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.translate(vh / 2, vw / 2);
        ctx.rotate(deg * Math.PI / 180);
        ctx.drawImage(videoEl, -vw / 2, -vh / 2, vw, vh);
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        return canvas;
    }

    /**
     * Before recording, find whether the camera picture is sideways (build 2026121218; live attempt 283052: a
     * sideways video made the detector see a phone and faces that were not there). When no face is found the way the
     * picture is checked now, it is tried turned by the other directions; a direction is kept after two checks in a
     * row, and once the face was found the same way twice nothing more is tried.
     *
     * @param {HTMLVideoElement} videoEl Room scan video.
     * @param {Object[]|null} faces Faces found in the picture as it is checked now.
     * @return {Promise}
     */
    function findScanRotation(videoEl, faces) {
        if (scanRotationSettled || scanPartNow !== 0 || !faceModel) {
            return Promise.resolve();
        }
        if (faces && faces.length) {
            noteScanRotation(scanRotation);
            return Promise.resolve();
        }
        if (!scanProbeCanvas) {
            scanProbeCanvas = document.createElement('canvas');
        }
        return probeScanRotation(videoEl, [0, 90, 270].filter(function(deg) {
            return deg !== scanRotation;
        }));
    }

    /**
     * Try the picture turned each way in the list until a face is found.
     *
     * @param {HTMLVideoElement} videoEl Room scan video.
     * @param {number[]} list Degrees still to try.
     * @return {Promise}
     */
    function probeScanRotation(videoEl, list) {
        if (!list.length) {
            scanRotationCandidate = -1;
            scanRotationHits = 0;
            return Promise.resolve();
        }
        return faceModel.estimateFaces(turnedFrame(videoEl, list[0], scanProbeCanvas), false).then(function(f) {
            if (f && f.length) {
                noteScanRotation(list[0]);
                return null;
            }
            return probeScanRotation(videoEl, list.slice(1));
        });
    }

    /**
     * A face was found with the picture turned this way: keep the direction after two checks in a row.
     *
     * @param {number} deg Degrees.
     */
    function noteScanRotation(deg) {
        scanRotationHits = deg === scanRotationCandidate ? scanRotationHits + 1 : 1;
        scanRotationCandidate = deg;
        if (scanRotationHits >= 2) {
            scanRotation = deg;
            scanRotationSettled = true;
        }
    }

    /**
     * One room-scan check for one thing (an object class, a second person, a second screen or a second face): it
     * counts only once it was seen in "Checks in a row" checks one after the other (build 2026121218); then the
     * checks of that run are counted, and every further check of the run. A phone seen with at least the "Clear phone
     * sighting confidence" counts at once, even alone.
     *
     * @param {string} key What was looked for.
     * @param {number} score Best score in this check (0 or undefined = not seen).
     * @param {boolean} scored Keep the best score (object classes; the phone score decides a clear sighting).
     */
    function scanRun(key, score, scored) {
        var need = Math.max(1, parseInt(cfg.scanConsecutive, 10) || 1);
        if (!score) {
            delete scanRuns[key];
            return;
        }
        var clearPhone = parseFloat(cfg.scanClearPhone) || 0;
        if (key === 'cell phone' && clearPhone > 0 && score >= clearPhone) {
            need = 1;
        }
        var run = scanRuns[key] || {n: 0, waiting: 0, best: 0};
        run.n++;
        run.waiting++;
        run.best = Math.max(run.best, score);
        if (run.n >= need) {
            detectedObjects[key] = (detectedObjects[key] || 0) + run.waiting;
            if (scored) {
                bestScores[key] = Math.max(bestScores[key] || 0, run.best);
            }
            run.waiting = 0;
            run.best = 0;
        }
        scanRuns[key] = run;
    }

    /**
     * Count flagged objects, extra people and a second screen found in one frame.
     *
     * In the room part, once the camera has turned away from the student (no face in the last checks), the
     * student cannot be in the picture, so ONE person is already someone else.
     *
     * @param {Object[]} objects Object detections.
     * @param {number} partNow Part being recorded when the check started (1 = room, 0 = not recording).
     */
    function countScanObjects(objects, partNow) {
        var extraPerson = 'extra_person';
        var secondScreen = 'second_screen';
        var flagged = cfg.flaggedObjects || ["cell phone", "book", "laptop", "tablet", "remote"];
        var personBoxes = [];
        var screenBoxes = [];
        var seen = {};
        objects.forEach(function(o) {
            if (o.score < (Number.isFinite(Number(cfg.aiConfidence)) ? Number(cfg.aiConfidence) : 0.35)) {
                return;
            }
            var cls = o.class;
            if (flagged.includes(cls)) {
                seen[cls] = Math.max(seen[cls] || 0, Math.round(o.score * 100) / 100);
            }
            // A second person must be a confident, separate box: COCO-SSD often
            // returns two overlapping boxes for the same student.
            if (cls === "person" && o.score >= 0.5 && !overlapsAny(o.bbox, personBoxes)) {
                personBoxes.push(o.bbox);
            }
            // Screens (a monitor or TV, a laptop): two separate ones at the same time can be a second monitor.
            if ((cls === 'tv' || cls === 'laptop') && !overlapsAny(o.bbox, screenBoxes)) {
                screenBoxes.push(o.bbox);
            }
        });
        flagged.forEach(function(cls) {
            if (cls !== extraPerson && cls !== secondScreen) {
                scanRun(cls, seen[cls], true);
            }
        });
        var roomAway = partNow === 1 && scanRoomFaces.length >= 3 && !roomCameraOnFace();
        var extra = personBoxes.length > 1 || (roomAway && personBoxes.length > 0);
        scanRun(extraPerson, extra ? 1 : 0, false);
        scanRun(secondScreen, screenBoxes.length > 1 ? 1 : 0, false);
    }

    /**
     * Record what one room-scan check saw, per part (only while recording).
     *
     * @param {number} partNow Part being recorded when the check started (0 = not recording).
     * @param {Object[]|null} objects COCO-SSD detections, or null for the face half of the check.
     * @param {Object[]|null} faces BlazeFace detections, or null for the object half.
     */
    function noteScanCheck(partNow, objects, faces) {
        var key = ['', 'room', 'desk', 'under'][partNow];
        if (!key || !scanStats) {
            return;
        }
        if (objects) {
            scanStats.checks[key]++;
            objects.forEach(function(o) {
                if (o.class === 'cell phone') {
                    scanStats.phone = Math.max(scanStats.phone, Math.round(o.score * 100) / 100);
                }
            });
        }
        if (faces && faces.length > 0) {
            scanStats.face[key]++;
        }
        if (faces && key === 'room') {
            scanRoomFaces.push(faces.length > 0);
            scanRoomFaces = scanRoomFaces.slice(-3);
        }
    }

    /**
     * Whether the camera is still on the student's face in the room part: a face in at least two of the
     * last three checks (build 2026121209). False while the detector has not run yet.
     *
     * @returns {boolean}
     */
    function roomCameraOnFace() {
        return scanRoomFaces.filter(function(f) {
            return f;
        }).length >= 2;
    }

    /**
     * Count extra faces in one frame of the room scan.
     *
     * Only multiple faces are flagged (extra person present in the room). no_face and face_turned
     * are expected during room panning and must NOT be flagged as suspicious in the room scan.
     *
     * @param {Object[]} faces BlazeFace detections.
     */
    function countScanFaces(faces) {
        scanRun('multiple_faces', faces.length > 1 ? 1 : 0, false);
    }

    /**
     * Open the camera without the microphone.
     *
     * @param {Error|null} err Earlier error to report if this request fails without its own error.
     * @returns {Promise<MediaStream>}
     */
    function getVideoOnlyStream(err) {
        return navigator.mediaDevices.getUserMedia({video: true, audio: false}).catch(function(videoErr) {
            throw videoErr || err;
        });
    }

    /**
     * Readable name of a flagged room-scan object. Known names come from the language
     * file; a class an admin added to the flagged list is shown as it is, with spaces instead of "_".
     * @param {string} key Object class, e.g. "cell phone" or "extra_person".
     * @returns {string}
     */
    function scanObjectLabel(key) {
        var known = ['book', 'cell_phone', 'extra_person', 'laptop', 'remote', 'second_screen', 'tablet'];
        var id = String(key).toLowerCase().replace(/[^a-z0-9]+/g, '_');
        return known.indexOf(id) !== -1 ? I18n.get('wizard_obj_' + id) : String(key).replace(/_/g, ' ');
    }

    /**
     * Message for a room scan with flagged objects: readable names, and "make sure you are
     * alone in the room" when another person was seen.
     * @param {Array} flaggedList Flagged object classes from upload.php.
     * @returns {string}
     */
    function scanFlaggedMessage(flaggedList) {
        var list = Array.isArray(flaggedList) ? flaggedList : [];
        if (list.length === 1 && list[0] === 'cell phone') {
            return I18n.get('wizard_detected_phone');
        }
        var person = list.indexOf('extra_person') !== -1;
        if (person && list.length === 1) {
            return I18n.get('wizard_detected_person');
        }
        var names = list.length ? list.map(scanObjectLabel).join(', ') : I18n.get('ui_prohibited_item');
        return I18n.get(person ? 'wizard_detected_person_items' : 'wizard_detected', names);
    }

    /**
     * Read an upload response: JSON body, or an error with the server's message.
     *
     * @param {Response} r Fetch response.
     * @returns {Promise<Object>} Parsed JSON.
     */
    function parseUploadResponse(r) {
        return r.text().then(function(text) {
            return parseUploadText(r, text);
        });
    }

    /**
     * Parse an upload response body.
     *
     * @param {Response} r Fetch response (for the HTTP status).
     * @param {string} text Response body.
     * @returns {Object} Parsed JSON.
     */
    function parseUploadText(r, text) {
        var data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            throw new Error(text ? text.slice(0, 180) : I18n.get('ui_empty_upload_response'));
        }
        if (!r.ok) {
            throw new Error(data.message || ('HTTP ' + r.status));
        }
        return data;
    }

    /**
     * Load the "media unavailable" error string used by getWebcam().
     */
    function loadErrorStrings() {
        Str.get_strings([
            {key: 'error_media_unavailable', component: 'quizaccess_tagproctoring'},
        ]).then(function(strs) {
            ES.mediaUnavailable = strs[0];
            return;
        }).catch(Log.error);
    }

    /**
     * Does a COCO-SSD box overlap (IoU >= 0.4) any box already counted?
     *
     * @param {number[]} box [x, y, width, height]
     * @param {Array<number[]>} boxes Boxes already counted.
     * @returns {boolean} True when the box is mostly the same object as one already counted.
     */
    function overlapsAny(box, boxes) {
        return boxes.some(function(b) {
            var x1 = Math.max(box[0], b[0]);
            var y1 = Math.max(box[1], b[1]);
            var x2 = Math.min(box[0] + box[2], b[0] + b[2]);
            var y2 = Math.min(box[1] + box[3], b[1] + b[3]);
            var inter = Math.max(0, x2 - x1) * Math.max(0, y2 - y1);
            var union = box[2] * box[3] + b[2] * b[3] - inter;
            return union > 0 && inter / union >= 0.4;
        });
    }

    /**
     * Stop the AI detection interval.
     */
    function stopAI() {
        if (detectionInterval) {
            clearInterval(detectionInterval);
            detectionInterval = null;
        }
    }

    /**
     * Ensure BlazeFace is loaded and faceModel is set, then call callback.
     * If room scan already loaded the model, the callback fires immediately.
     *
     * @param {Function} callback Called when model is ready (or unavailable).
     */
    function ensureFaceModel(callback) {
        if (faceModel) {
            callback();
            return;
        }
        var jsBase = (cfg && cfg.vendorBase) ? cfg.vendorBase + '/js' : '';
        var TFJS = jsBase
            ? jsBase + '/tf.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@4.11.0/dist/tf.min.js';
        var FACE = jsBase
            ? jsBase + '/blazeface.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow-models/blazeface@0.0.7/dist/blazeface.min.js';
        loadScript(TFJS, function() {
            if (!window.tf) {
                callback();
                return;
            }
            loadScript(FACE, function() {
                if (!window.blazeface) {
                    callback();
                    return;
                }
                blazeface.load().then(function(model) {
                    faceModel = model;
                    setTimeout(callback, 0);
                    return;
                }).catch(function() {
                    setTimeout(callback, 0);
                });
            });
        });
    }

    // ── Step 0 — Rules ──────────────────────────────────────────────────────

    /**
     * Stop the wizard in browsers the exam monitor cannot support: no camera or
     * screen-sharing API, or no Window Management API (multiple-monitor
     * detection, Chromium >= 100 only). Shows the supported-browser list.
     *
     * @returns {boolean} True when the browser is supported.
     */
    function wizardEnvironmentSupported() {
        var missing = [];
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            missing.push(I18n.get('ui_webcam_access'));
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
            missing.push(I18n.get('ui_screen_sharing'));
        }
        if (!(window.screen && typeof window.screen.isExtended === 'boolean')) {
            missing.push(I18n.get('ui_multiple_monitor_detection'));
        }
        if (!missing.length) {
            return true;
        }
        var wrap = document.getElementById('tagwiz-wrap');
        if (wrap) {
            var box = document.createElement('div');
            box.className = 'alert alert-danger';
            box.setAttribute('role', 'alert');
            var title = document.createElement('strong');
            title.textContent = I18n.get('ui_unsupported_browser');
            var text = document.createElement('p');
            text.className = 'mb-0';
            text.textContent = I18n.get('monitor_missing', missing.join(', ')) + ' ' + I18n.get('ui_supported_browsers');
            box.appendChild(title);
            box.appendChild(text);
            while (wrap.firstChild) {
                wrap.removeChild(wrap.firstChild);
            }
            wrap.appendChild(box);
        }
        return false;
    }

    /**
     * Initialise the rules step as a slide-by-slide walkthrough.
     * Each slide shows one rule; the student presses Next to advance.
     * On the final (consent) slide the button becomes "I Agree & Continue".
     */
    function initRules() {
        var nextBtn = el('tagwiz-rules-next');
        var slides = document.querySelectorAll('#tagwiz-rule-slides .tagwiz-rule-slide');
        var counter = el('tagwiz-rule-counter');
        var fill = el('tagwiz-rule-progress-fill');
        if (!nextBtn || !slides.length) {
            return;
        }
        var total = slides.length;
        var current = 0;
        // Practice exams (1.0.21, Andrei): the "Hi <name>!" welcome has its own screen first; "Let's start" opens
        // the rules.
        var step0 = el('tagwiz-step-0');
        var practiceStart = el('tagwiz-practice-start');
        if (practiceStart && !practiceStart.dataset.bound) {
            practiceStart.dataset.bound = '1';
            practiceStart.addEventListener('click', function() {
                if (step0) {
                    step0.classList.remove('is-welcome');
                }
                nextBtn.focus();
            });
        }

        /** @returns {void} */
        function updateSlide() {
            for (var i = 0; i < slides.length; i++) {
                slides[i].style.display = (i === current) ? 'flex' : 'none';
            }
            if (counter) {
                counter.textContent = I18n.get('wizard_rule_counter', {current: current + 1, total: total});
            }
            if (fill) {
                fill.style.width = Math.round((current + 1) / total * 100) + '%';
            }
            nextBtn.textContent = (current === total - 1) ? I18n.get('wizard_rule_agree') : I18n.get('wizard_rule_next');
        }

        updateSlide();

        nextBtn.addEventListener('click', function() {
            if (checkAiExtensions()) {
                return;
            }
            if (current < total - 1) {
                current++;
                updateSlide();
                return;
            }
            var fsEl = document.documentElement;
            var fsReq = fsEl.requestFullscreen || fsEl.webkitRequestFullscreen || fsEl.mozRequestFullScreen;
            if (fsReq) {
                fsReq.call(fsEl).catch(function() {
                    // Nothing to do.
                });
            }
            markDone(0);
            showStep(2);
            initSelfie();
        });
    }

    // ── Step 1 — Room Scan ──────────────────────────────────────────────────

    /**
     * Create (or wake up) the page's sound player. Call it from a click so the browser allows sound.
     *
     * @returns {AudioContext|null}
     */
    function unlockSound() {
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) {
                return null;
            }
            unlockSound.ctx = unlockSound.ctx || new Ctx();
            if (unlockSound.ctx.state === 'suspended' && unlockSound.ctx.resume) {
                unlockSound.ctx.resume().catch(function() {
                    // Still blocked: the on-screen text changes anyway.
                });
            }
            return unlockSound.ctx;
        } catch (e) {
            return null;
        }
    }

    /**
     * Build a short chime as a WAV sound file (data URL), so it plays like any normal sound file. Some PCs play
     * nothing through the browser's synthesiser (Web Audio) but do play sound files (Andrei heard no chime).
     *
     * @param {number[]} notes Note frequencies in Hz, played one after the other.
     * @returns {string} data:audio/wav URL.
     */
    function chimeWav(notes) {
        var key = notes.join(',');
        chimeWav.cache = chimeWav.cache || {};
        if (chimeWav.cache[key]) {
            return chimeWav.cache[key];
        }
        var rate = 22050;
        // 0.8 s of very quiet hiss first: Bluetooth headphones and monitor (HDMI) speakers sleep when nothing plays
        // and cut the first second of a sound, which swallowed the whole chime on Andrei's PC.
        var lead = Math.round(rate * 0.8);
        var step = Math.round(rate * 0.3);
        var noteLen = Math.round(rate * 0.6);
        var total = lead + step * (notes.length - 1) + noteLen;
        var mix = new Float32Array(total);
        for (var z = 0; z < lead; z++) {
            mix[z] = (Math.random() - 0.5) * 0.002;
        }
        notes.forEach(function(freq, n) {
            for (var i = 0; i < noteLen; i++) {
                var env = Math.min(1, i / (rate * 0.01)) * Math.exp(-5 * i / noteLen);
                mix[lead + n * step + i] += 0.8 * env * Math.sin(2 * Math.PI * freq * i / rate);
            }
        });
        var bin = '';
        var w16 = function(v) {
            bin += String.fromCharCode(v % 256, Math.floor(v / 256) % 256);
        };
        var w32 = function(v) {
            w16(v % 65536);
            w16(Math.floor(v / 65536) % 65536);
        };
        bin += 'RIFF';
        w32(36 + total * 2);
        bin += 'WAVEfmt ';
        w32(16);
        w16(1);
        w16(1);
        w32(rate);
        w32(rate * 2);
        w16(2);
        w16(16);
        bin += 'data';
        w32(total * 2);
        for (var k = 0; k < total; k++) {
            var sample = Math.round(Math.max(-1, Math.min(1, mix[k])) * 32767);
            w16(sample < 0 ? sample + 65536 : sample);
        }
        chimeWav.cache[key] = 'data:audio/wav;base64,' + window.btoa(bin);
        return chimeWav.cache[key];
    }

    /** @type {boolean} Whether the room-scan step has been initialised. */
    var roomScanInitialised = false;

    /**
     * Recorded voice for the room scan: files in the plugin's sounds/ folder say each part,
     * the end, the redo and the sound test. Each file starts with 0.8 s of quiet hiss, like the chime, so Bluetooth
     * headphones and monitor speakers are awake when the words start. Only one plays at a time: a new part stops the
     * one before. When a file cannot be played, the old chime plays instead.
     */
    var VOICE_FILES = {part1: 'part1', part2: 'part2', part3: 'part3', end: 'complete', redo: 'rescan', test: 'test'};

    /**
     * URL of one voice file.
     *
     * @param {string} name Key of VOICE_FILES.
     * @returns {string}
     */
    function voiceUrl(name) {
        return M.cfg.wwwroot + '/mod/quiz/accessrule/tagproctoring/sounds/' + VOICE_FILES[name] + '.mp3';
    }

    /**
     * Download the voice files once (from a click), so each one starts straight away later.
     */
    function preloadVoice() {
        if (preloadVoice.done) {
            return;
        }
        preloadVoice.done = true;
        Object.keys(VOICE_FILES).forEach(function(name) {
            try {
                var file = new Audio(voiceUrl(name));
                file.preload = 'auto';
                file.load();
            } catch (e) {
                // No sound support in this browser: the chime fallback handles it.
            }
        });
    }

    /**
     * Play one voice file. Logged in window.tagproctoringChimes as "<name>:voice", or "<name>:chime" when the
     * fallback played instead.
     *
     * @param {string} name Key of VOICE_FILES.
     * @param {Function} fallback Called with the done callback when the file cannot be played.
     * @param {Function} [done] Called with true when the voice played (or by the fallback).
     * @param {boolean} [afterCurrent] Wait until the voice that is playing now ends, instead of stopping it.
     */
    function say(name, fallback, done, afterCurrent) {
        var log = window.tagproctoringChimes = window.tagproctoringChimes || [];
        var report = done || function() {
            return;
        };
        var now = say.now;
        say.seq = (say.seq || 0) + 1;
        var seq = say.seq;
        if (afterCurrent && now && !now.tagStopped && !now.ended && !now.paused) {
            var next = function() {
                if (say.seq === seq) {
                    say(name, fallback, done);
                }
            };
            now.addEventListener('ended', next);
            now.addEventListener('error', next);
            return;
        }
        if (now && !now.ended) {
            now.tagStopped = true;
            try {
                now.pause();
            } catch (e) {
                // Already stopped.
            }
        }
        var audio = new Audio(voiceUrl(name));
        audio.volume = 1;
        say.now = audio;
        var failed = false;
        var fail = function() {
            if (failed || audio.tagStopped) {
                return;
            }
            failed = true;
            log.push(name + ':chime');
            fallback(report);
        };
        audio.addEventListener('error', fail);
        try {
            var playing = audio.play();
            if (playing && playing.then) {
                playing.then(function() {
                    log.push(name + ':voice');
                    report(true);
                    return;
                }).catch(fail);
                return;
            }
            log.push(name + ':voice');
            report(true);
        } catch (e) {
            fail();
        }
    }

    /**
     * Initialise the room-scan recording step.
     */
    function initRoomScan() {
        if (roomScanInitialised) {
            return;
        }
        roomScanInitialised = true;
        var video = el('tagwiz-rs-video');
        // Demonstration film (if one is set): only downloaded and played once the student reaches this step.
        var film = document.querySelector('#tagwiz-step-1 .tagwiz-rsdemo-video');
        var demoPhase = el('tagwiz-rs-demo-phase');
        var camPhase = el('tagwiz-rs-cam-phase');
        var readyBtn = el('tagwiz-rs-ready');
        var replayBtn = el('tagwiz-rs-replay');

        /**
         * 1.0.20 (Andrei): the example film has its own screen first; the camera comes after "I'm ready".
         *
         * @param {boolean} demo True to show the example film, false to show the camera.
         */
        function showRsPhase(demo) {
            if (demoPhase) {
                demoPhase.style.display = demo ? '' : 'none';
            }
            if (camPhase) {
                camPhase.style.display = demo ? 'none' : '';
            }
            if (film && film.play) {
                if (demo) {
                    var playing = film.play();
                    if (playing && playing.catch) {
                        playing.catch(function() {
                            // Autoplay refused: the film keeps its first frame and has its own play control.
                        });
                    }
                } else if (film.pause) {
                    film.pause();
                }
            }
        }
        if (readyBtn && !readyBtn.dataset.bound) {
            readyBtn.dataset.bound = '1';
            readyBtn.addEventListener('click', function() {
                unlockSound();
                preloadVoice();
                showRsPhase(false);
            });
        }
        var testSoundBtn = el('tagwiz-rs-testsound');
        if (testSoundBtn && !testSoundBtn.dataset.bound) {
            testSoundBtn.dataset.bound = '1';
            testSoundBtn.addEventListener('click', function() {
                var msg = el('tagwiz-rs-soundmsg');
                say('test', function(rep) {
                    chime(false, rep);
                }, function(ok) {
                    if (msg) {
                        msg.textContent = I18n.get(ok ? 'wizard_rs_sound_played' : 'wizard_rs_sound_blocked');
                    }
                });
            });
        }
        if (replayBtn && !replayBtn.dataset.bound) {
            replayBtn.dataset.bound = '1';
            replayBtn.addEventListener('click', function() {
                if (mediaRecorder && mediaRecorder.state === 'recording') {
                    return;
                }
                showRsPhase(true);
            });
        }
        showRsPhase(true);
        var startBtn = el('tagwiz-rs-start');
        var dot = el('tagwiz-rs-dot');
        var statusEl = el('tagwiz-rs-status');
        var timerEl = el('tagwiz-rs-timer');
        var successEl = el('tagwiz-rs-success');
        var nextBtn = el('tagwiz-rs-next');

        var MAX_SEC = (cfg && cfg.scanDuration && parseInt(cfg.scanDuration, 10) > 0)
            ? parseInt(cfg.scanDuration, 10)
            : 45;
        // Build 2026121209 (Andrei): at least 15 s for the room and 5 s for the desk before the button moves on.
        // Build 2026121211 (Andrei): the scan always runs the full time and cannot be finished early; time left
        // after an early "Next" goes to the last part.
        var PART_MIN = [0, 15, 5, 5];
        // Build 2026121211 (Andrei: "if it is too fast, make it slow"): camera speed, measured 4 times a second
        // on a small grey copy of the picture (average change of the pixels since the last look, over 1 s).
        // Calibrated on the live scans of quizzes 4425 and 4426: a normal scan is over 55 for 0-4 s in total,
        // a hurried one for 7 s. Over FAST_REDO_SEC seconds the student is asked once for a new, slower scan.
        // Build 2026121214 (Andrei: nothing fixed in the code): the number of seconds (0 = never ask) and the
        // "Slow down" level come from the site settings. FAST_LIMIT stays: it is the measure the seconds count.
        // The warning uses a 0.5 s average, so it shows sooner.
        // Build 2026121215 (Andrei's very fast test scan showed nothing): the speed is now how far the picture
        // moved in 0.25 s, in pixels of a 160 px wide copy (a blurred picture that cannot be matched counts as
        // 54, the most). The pixel change used before stays low when the picture is blurred by fast movement.
        // Live scans of 4425/4426: slow scans move about 15 px, hurried ones 35-40, Andrei's very fast one 41.
        // FAST_LIMIT 30 = about three quarters of the picture width per second.
        var FAST_LIMIT = 30;
        var FAST_REDO_SEC = (cfg && cfg.scanFastRedo !== undefined && parseInt(cfg.scanFastRedo, 10) >= 0)
            ? parseInt(cfg.scanFastRedo, 10)
            : 25;
        var SLOW_LIMIT = (cfg && parseInt(cfg.scanSlowLimit, 10) > 0) ? parseInt(cfg.scanSlowLimit, 10) : 30;
        // Build 2026121216 (Andrei's TEST scan with the camera left still): how far the camera moved in the room
        // part, in picture widths (site setting, 0 = not checked). Less: the button does not move on to the desk,
        // and once the scan is uploaded the student is asked once for a new scan.
        var ROOM_TURN = (cfg && cfg.scanRoomTurn !== undefined && parseInt(cfg.scanRoomTurn, 10) >= 0)
            ? parseInt(cfg.scanRoomTurn, 10)
            : 3;
        var roomMoved = 0;
        var roomRedoAsked = false;
        var speedCanvas = null;
        var speedPrev = null;
        var speedLast = [];
        var fastSamples = 0;
        var slowShownUntil = 0;
        var speedRedoAsked = false;
        var speedInterval = null;
        // Build 2026121212 (C): the first "Start" waits for the room check to be ready (once, up to 30 s).
        var detectorWaitDone = false;
        var elapsed = 0;
        var recordStart = 0;
        var tickInterval = null;
        var started = false;
        var recordingFormat = getRecordingFormat();
        // Three guided parts in one recording: 1 the room, 2 the desk, 3 under the desk. partStart[n] = second
        // of the video where part n began (saved with the scan, so the reviewer can jump to each part).
        var part = 0;
        // The room part shows "turn the camera away from your face" while the camera is on the face.
        var faceHintShown = false;
        var partStart = [0, 0, 0, 0];
        var partEls = [null, el('tagwiz-rspart-1'), el('tagwiz-rspart-2'), el('tagwiz-rspart-3')];
        // 1.0.20 (Andrei): with a built-in laptop camera the student turns the whole laptop and cannot see or press
        // the button, so the parts move on by themselves: half the time for the room, a quarter each for the desk and
        // under the desk. A beep and a spoken cue announce each part; the button can still move on earlier.
        var partLen = [0, Math.round(MAX_SEC * 0.5), Math.round(MAX_SEC * 0.25), 0];
        partLen[3] = MAX_SEC - partLen[1] - partLen[2];

        /**
         * Soft chime, so the student knows the part changed even when the screen faces away. It plays only when a
         * recorded voice file (say()) cannot be played.
         * Next part = two rising notes; finished = three notes going down. Browsers only allow sound that a click
         * switched on, so unlockSound() runs on "I'm ready" and "Start room scan".
         *
         * First as a sound file (works on PCs where the synthesiser is silent); if the browser refuses it,
         * through Web Audio.
         *
         * @param {boolean} last True when the room scan has finished.
         * @param {Function} [done] Called with true when the sound was played, false when the browser blocked it.
         */
        function chime(last, done) {
            var log = window.tagproctoringChimes = window.tagproctoringChimes || [];
            var report = done || function() {
                return;
            };
            var notes = last ? [784, 659, 523] : [659, 880];
            try {
                var audio = new Audio(chimeWav(notes));
                audio.volume = 1;
                var playing = audio.play();
                if (playing && playing.then) {
                    playing.then(function() {
                        log.push((last ? 'end:' : 'part:') + 'file');
                        report(true);
                        return;
                    }).catch(function() {
                        report(chimeSynth(last));
                    });
                    return;
                }
                log.push((last ? 'end:' : 'part:') + 'file');
                report(true);
            } catch (e) {
                report(chimeSynth(last));
            }
        }

        /**
         * Web Audio version of the chime (fallback).
         *
         * @param {boolean} last True when the room scan has finished.
         * @returns {boolean} True when the sound player was running.
         */
        function chimeSynth(last) {
            var log = window.tagproctoringChimes = window.tagproctoringChimes || [];
            try {
                var ctx = unlockSound();
                if (!ctx) {
                    log.push('no-audio');
                    return false;
                }
                var notes = last ? [784, 659, 523] : [659, 880];
                notes.forEach(function(freq, i) {
                    var t = ctx.currentTime + 0.05 + i * 0.3;
                    var osc = ctx.createOscillator();
                    var gain = ctx.createGain();
                    osc.type = 'triangle';
                    osc.frequency.value = freq;
                    gain.gain.setValueAtTime(0.0001, t);
                    gain.gain.exponentialRampToValueAtTime(0.9, t + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, t + 0.6);
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start(t);
                    osc.stop(t + 0.65);
                });
                log.push((last ? 'end:' : 'part:') + ctx.state);
                return ctx.state !== 'suspended';
            } catch (e) {
                log.push('error');
                return false;
            }
        }

        /**
         * Show part n of the room scan: highlight it, say what to film, and label the button with what comes next.
         *
         * @param {number} n Part 1-3, or 0 when not recording.
         */
        function setPart(n) {
            part = n;
            scanPartNow = n;
            if (n > 0) {
                partStart[n] = Math.max(0, (Date.now() - recordStart) / 1000);
            }
            for (var k = 1; k <= 3; k++) {
                if (partEls[k]) {
                    partEls[k].classList.toggle('is-current', k === n);
                    partEls[k].classList.toggle('is-done', n > 0 && k < n);
                }
            }
            if (n > 0) {
                setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_now_' + n), '');
                slowShownUntil = 0;
                startBtn.textContent = n < 3 ? I18n.get('wizard_rspart_next_' + (n + 1)) : I18n.get('wizard_rspart_autoend');
                startBtn.disabled = n === 3;
                // On a redo, "Part one" waits until the redo message has finished.
                say('part' + n, function(rep) {
                    chime(false, rep);
                }, null, n === 1 && scanTake > 0);
            }
        }

        /**
         * Timer text while recording: total time plus when the current part ends.
         *
         * @returns {string}
         */
        function partTimer() {
            var end = part < 3 ? partStart[part] + partLen[part] : MAX_SEC;
            var left = Math.max(0, Math.ceil(end - recSeconds()));
            return I18n.get(part < 3 ? 'wizard_rspart_timer_next' : 'wizard_rspart_timer_end',
                {elapsed: elapsed, total: MAX_SEC, left: left});
        }

        /**
         * Seconds since recording started.
         *
         * @returns {number}
         */
        function recSeconds() {
            return (Date.now() - recordStart) / 1000;
        }

        if (!recordingFormat) {
            setStatus('tagwiz-rs-status',
                I18n.get('ui_video_recording_is_not_supported_in_this_browser_please_use_a_current_desktop_brow'),
                'danger');
            startBtn.disabled = true;
            return;
        }

        ensureWebcam(function(stream) {
            if (!stream) {
                setStatus('tagwiz-rs-status',
                    I18n.get('ui_camera_access_denied_please_allow_camera_access_in_your_browser_and_reload'), 'danger');
                startBtn.disabled = true;
                return;
            }
            attachStream(video, stream);
            startAI(video);

            try {
                // Build 2026121214: quality from the site setting, more for a larger camera picture, and always
                // under the site upload limit (browsers default to ~2.5 Mbps).
                var recorderOptions = {videoBitsPerSecond: scanBitrate(stream)};
                if (recordingFormat.mimeType) {
                    recorderOptions.mimeType = recordingFormat.mimeType;
                }
                mediaRecorder = new MediaRecorder(stream, recorderOptions);
            } catch (e) {
                setStatus('tagwiz-rs-status',
                    I18n.get('ui_video_recording_could_not_start_in_this_browser_please_use_a_current_desktop_brows'),
                    'danger');
                startBtn.disabled = true;
                return;
            }

            mediaRecorder.ondataavailable = function(e) {
                if (e.data && e.data.size > 0) {
                    recordedChunks.push(e.data);
                }
            };

            mediaRecorder.onstop = function() {
                var blob = new Blob(recordedChunks, {type: recordingFormat.mimeType || mediaRecorder.mimeType});
                recordedChunks = [];
                uploadRoomScan(blob);
                stopAI();
            };

            if (startBtn.dataset.bound) {
                return;
            }
            startBtn.dataset.bound = '1';
            startBtn.addEventListener('click', function() {
                if (mediaRecorder.state === 'inactive' && !started) {
                    unlockSound();
                    preloadVoice();
                    if (replayBtn) {
                        replayBtn.style.display = 'none';
                    }
                    startBtn.disabled = true;
                    // Build 2026121212 (C): on 12 Dec 2 of 11 live scans were never checked because the room check
                    // was not ready. Wait for it (up to 30 s) so the scan is checked from its first second; if it
                    // is still not ready, the scan goes on and the reviewer is told it was not checked.
                    if (!(tfModel && faceModel) && !detectorWaitDone) {
                        detectorWaitDone = true;
                        setStatus('tagwiz-rs-status', I18n.get('wizard_rs_detector_wait'), '');
                        var waitStart = Date.now();
                        var waitTimer = setInterval(function() {
                            if ((tfModel && faceModel) || Date.now() - waitStart > 30000) {
                                clearInterval(waitTimer);
                                startBtn.disabled = false;
                                startBtn.click();
                            }
                        }, 500);
                        return;
                    }
                    // 5-second get-ready countdown before recording begins.
                    var countdown = T.scanCountdownSeconds;
                    statusEl.textContent = '';
                    timerEl.textContent = I18n.get('wizard_start_countdown', countdown);

                    var cdInterval = setInterval(function() {
                        countdown--;
                        if (countdown <= 0) {
                            clearInterval(cdInterval);
                            // Begin actual recording.
                            started = true;
                            elapsed = 0;
                            recordStart = Date.now();
                            partStart = [0, 0, 0, 0];
                            scanRoomFaces = [];
                            faceHintShown = false;
                            recordedChunks = [];
                            // A redo starts from zero: objects seen in the previous take must not carry over.
                            detectedObjects = {};
                            bestScores = {};
                            scanRuns = {};
                            scanRecordStart = Date.now();
                            scanStats = {checks: {room: 0, desk: 0, under: 0}, face: {room: 0, desk: 0, under: 0}, phone: 0};
                            // A redo: the checks were stopped when the previous take was uploaded.
                            startScanChecks(video);
                            mediaRecorder.start();
                            dot.classList.add('is-recording');
                            startBtn.disabled = false;
                            startBtn.classList.remove('tagwiz-btn--record');
                            startBtn.classList.add('tagwiz-btn--danger');
                            speedPrev = null;
                            speedLast = [];
                            fastSamples = 0;
                            roomMoved = 0;
                            slowShownUntil = 0;
                            clearInterval(speedInterval);
                            speedInterval = setInterval(speedSample, 250);
                            setPart(1);
                            timerEl.textContent = partTimer();
                            if (scanTake > 0) {
                                // A redo (the previous scan was flagged) runs for the full time.
                                setStatus('tagwiz-rs-status', I18n.get('wizard_rs_redo_fulltime'), '');
                            }

                            tickInterval = setInterval(function() {
                                // Real seconds, not timer ticks: a busy page fires the interval late.
                                elapsed = Math.floor((Date.now() - recordStart) / 1000);
                                if (part > 0 && part < 3 && recSeconds() - partStart[part] >= partLen[part]) {
                                    setPart(part + 1);
                                }
                                showRoomFaceHint();
                                if (elapsed >= MAX_SEC) {
                                    clearInterval(tickInterval);
                                    // Only the end chime here. "Your room scan is complete" is
                                    // said after the checks, when the scan is accepted.
                                    chime(true);
                                    stopRecording();
                                    return;
                                }
                                timerEl.textContent = partTimer();
                            }, 1000);
                        } else {
                            timerEl.textContent = I18n.get('wizard_start_countdown', countdown);
                        }
                    }, countdown > 0 ? 1000 : 0);

                } else if (mediaRecorder.state === 'recording') {
                    // A redo cannot be clicked through or stopped early: Andrei's TEST attempt 271 redid a flagged
                    // scan in 11 s with the camera on his face. The parts move on by themselves with the voice.
                    if (scanTake > 0) {
                        setStatus('tagwiz-rs-status', I18n.get('wizard_rs_redo_fulltime'), '');
                        return;
                    }
                    if (part === 1 && roomCameraOnFace()) {
                        // The room was not shown yet: the button does not move on (build 2026121209).
                        setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_face_1'), 'warning');
                        return;
                    }
                    if (part > 0 && recSeconds() - partStart[part] < PART_MIN[part]) {
                        setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_keep_' + part), '');
                        return;
                    }
                    if (part === 1 && roomNotShown()) {
                        // Build 2026121216: the camera has hardly moved; the room part still ends at its time.
                        setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_turn_1'), 'warning');
                        return;
                    }
                    if (part > 0 && part < 3) {
                        setPart(part + 1);
                    }
                    // Part 3 has no button: the scan ends by itself at the full time (build 2026121211).
                }
            });
        });

        /**
         * In the room part, tell the student to turn the camera away while it is still on the face, and put the
         * part text back once the room is shown (build 2026121209).
         */
        function showRoomFaceHint() {
            var onFace = part === 1 && roomCameraOnFace();
            if (onFace && !faceHintShown) {
                faceHintShown = true;
                setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_face_1'), 'warning');
            } else if (!onFace && faceHintShown) {
                faceHintShown = false;
                if (part === 1) {
                    setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_now_1'), '');
                }
            }
        }

        /**
         * Room scan video quality (build 2026121214): the site setting is for a 640x480 camera; a larger camera
         * picture gets proportionally more, and the whole scan stays under 80% of the site upload limit.
         *
         * @param {MediaStream} stream Camera stream.
         * @returns {number} Bits per second.
         */
        function scanBitrate(stream) {
            var kbps = (cfg && parseInt(cfg.scanVideoKbps, 10) > 0) ? parseInt(cfg.scanVideoKbps, 10) : 500;
            try {
                var s = stream.getVideoTracks()[0].getSettings();
                if (s.width && s.height) {
                    kbps = kbps * Math.max(1, (s.width * s.height) / (640 * 480));
                }
            } catch (e) {
                // No camera details: keep the setting.
            }
            var maxBytes = (cfg && parseInt(cfg.scanMaxBytes, 10) > 0) ? parseInt(cfg.scanMaxBytes, 10) : 0;
            if (maxBytes) {
                kbps = Math.min(kbps, maxBytes * 0.8 * 8 / 1000 / MAX_SEC);
            }
            return Math.max(150, Math.round(kbps)) * 1000;
        }

        /**
         * Measure how fast the camera moves (build 2026121211, measure changed in 2026121215): how far a small
         * grey copy of the picture moved since 0.25 s before. The 1 s average counts towards a new scan
         * (FAST_LIMIT); the 0.5 s average shows "Slow down" (SLOW_LIMIT, site setting).
         */
        function speedSample() {
            if (part === 0 || !video || video.readyState < 2) {
                return;
            }
            if (!speedCanvas) {
                speedCanvas = document.createElement('canvas');
                speedCanvas.width = 160;
                speedCanvas.height = 120;
            }
            var px;
            try {
                var ctx = speedCanvas.getContext('2d', {willReadFrequently: true});
                ctx.drawImage(video, 0, 0, 160, 120);
                px = ctx.getImageData(0, 0, 160, 120).data;
            } catch (e) {
                return;
            }
            var grey = new Float32Array(160 * 120);
            for (var i = 0, j = 0; j < grey.length; i += 4, j++) {
                grey[j] = 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2];
            }
            var half = halveImage(grey, 160, 120);
            var cur = {half: half, quarter: halveImage(half, 80, 60)};
            if (speedPrev) {
                var moved = pictureShift(speedPrev, cur);
                speedLast.push(moved);
                if (part === 1) {
                    // Pixels of the 160 px wide copy: 160 = one picture width.
                    roomMoved += moved;
                }
                speedLast = speedLast.slice(-4);
                var avg = speedLast.reduce(function(a, b) {
                    return a + b;
                }, 0) / speedLast.length;
                var fast = speedLast.length === 4 && avg > FAST_LIMIT;
                if (fast) {
                    fastSamples++;
                }
                var recent = speedLast.slice(-2);
                var avg2 = (recent[0] + recent[recent.length - 1]) / 2;
                showSlowDown(fast || (speedLast.length >= 2 && avg2 > SLOW_LIMIT));
            }
            speedPrev = cur;
        }

        /**
         * Half-size copy of a grey picture (average of each 2x2 block).
         *
         * @param {Float32Array} a Grey picture.
         * @param {number} w Width.
         * @param {number} h Height.
         * @returns {Float32Array} Picture of w/2 x h/2.
         */
        function halveImage(a, w, h) {
            var w2 = Math.floor(w / 2);
            var h2 = Math.floor(h / 2);
            var out = new Float32Array(w2 * h2);
            for (var y = 0; y < h2; y++) {
                for (var x = 0; x < w2; x++) {
                    var p = 2 * y * w + 2 * x;
                    out[y * w2 + x] = (a[p] + a[p + 1] + a[p + w] + a[p + w + 1]) / 4;
                }
            }
            return out;
        }

        /**
         * Average difference between two pictures when the new one is moved by (dx, dy).
         *
         * @param {Float32Array} p Earlier picture.
         * @param {Float32Array} c New picture.
         * @param {number} w Width.
         * @param {number} h Height.
         * @param {number} dx Horizontal move.
         * @param {number} dy Vertical move.
         * @returns {number} Mean absolute difference over the overlapping part.
         */
        function pictureDiff(p, c, w, h, dx, dy) {
            var x0 = Math.max(0, -dx);
            var x1 = Math.min(w, w - dx);
            var y0 = Math.max(0, -dy);
            var y1 = Math.min(h, h - dy);
            var sum = 0;
            for (var y = y0; y < y1; y++) {
                var rp = y * w;
                var rc = (y + dy) * w + dx;
                for (var x = x0; x < x1; x++) {
                    sum += Math.abs(p[rp + x] - c[rc + x]);
                }
            }
            return sum / Math.max(1, (x1 - x0) * (y1 - y0));
        }

        /**
         * How far the camera picture moved since the last look (build 2026121215), in pixels of a 160 px wide
         * copy: a rough search on a 40x30 copy, then a finer one on 80x60. When even the best match is poor
         * (the picture is blurred or changed completely), the move counts as 54, the most.
         *
         * @param {Object} prev Earlier picture {half, quarter}.
         * @param {Object} cur New picture {half, quarter}.
         * @returns {number} Pixels.
         */
        function pictureShift(prev, cur) {
            var best = null;
            var dx;
            var dy;
            var e;
            for (dy = -7; dy <= 7; dy++) {
                for (dx = -10; dx <= 10; dx++) {
                    e = pictureDiff(prev.quarter, cur.quarter, 40, 30, dx, dy);
                    if (best === null || e < best.e) {
                        best = {e: e, dx: dx, dy: dy};
                    }
                }
            }
            var cx = 2 * best.dx;
            var cy = 2 * best.dy;
            best = null;
            for (dy = cy - 2; dy <= cy + 2; dy++) {
                for (dx = cx - 2; dx <= cx + 2; dx++) {
                    if (Math.abs(dx) > 22 || Math.abs(dy) > 16) {
                        continue;
                    }
                    e = pictureDiff(prev.half, cur.half, 80, 60, dx, dy);
                    if (best === null || e < best.e) {
                        best = {e: e, dx: dx, dy: dy};
                    }
                }
            }
            if (!best || best.e > 18) {
                return 54;
            }
            return 2 * Math.sqrt(best.dx * best.dx + best.dy * best.dy);
        }

        /**
         * Whether the camera has moved less than the site setting in the room part (build 2026121216).
         *
         * @returns {boolean}
         */
        function roomNotShown() {
            return ROOM_TURN > 0 && roomMoved / 160 < ROOM_TURN;
        }

        /**
         * Show "slow down" while the camera moves too fast (at least 2 s), then put the part text back.
         * The room part's "camera on your face" message goes first.
         *
         * @param {boolean} fast True when the camera moves too fast now.
         */
        function showSlowDown(fast) {
            if (fast) {
                if (!(part === 1 && faceHintShown)) {
                    setStatus('tagwiz-rs-status', I18n.get('wizard_rs_slow_down'), 'warning');
                    slowShownUntil = Date.now() + 2000;
                }
            } else if (slowShownUntil && Date.now() > slowShownUntil) {
                slowShownUntil = 0;
                if (part > 0) {
                    setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_now_' + part), '');
                }
            }
        }

        /**
         * Stop the active room-scan recording and trigger upload.
         */
        function stopRecording() {
            clearInterval(speedInterval);
            speedInterval = null;
            setPart(0);
            dot.classList.remove('is-recording');
            startBtn.disabled = true;
            startBtn.textContent = I18n.get('ui_uploading');
            timerEl.textContent = '';
            mediaRecorder.stop();
        }

        /**
         * Say that the scan must be done again: the rescan voice plays when a new scan
         * is asked for, after the checks, and no longer when the student presses Redo Room Scan.
         */
        function sayRedo() {
            say('redo', function(rep) {
                rep(false);
            });
        }

        /**
         * Upload the recorded room-scan video blob.
         *
         * @param {Blob} blob Recorded video blob.
         */
        function uploadRoomScan(blob) {
            statusEl.textContent = I18n.get('ui_uploading_room_scan');
            var fd = new FormData();
            fd.append('video', blob, 'roomscan.' + recordingFormat.extension);
            fd.append('video_mime', recordingFormat.mimeType || blob.type || '');
            fd.append('scan_objects', JSON.stringify(detectedObjects));
            // One clear phone sighting asks for a new scan (upload.php decides, see scan_record::judge_scan).
            scanTake++;
            fd.append('scan_best', JSON.stringify(bestScores));
            fd.append('scan_take', String(scanTake));
            // Where each part starts in the video (seconds); a part never reached is left out.
            var parts = {room: 0};
            if (partStart[2] > 0) {
                parts.desk = Math.round(partStart[2] * 10) / 10;
            }
            if (partStart[3] > 0) {
                parts.under = Math.round(partStart[3] * 10) / 10;
            }
            fd.append('scan_parts', JSON.stringify(parts));
            if (scanStats) {
                // Seconds after recording started that the detector was ready (0 = before; -1 = never).
                scanStats.ready = !detectorReadyAt ? -1
                    : Math.max(0, Math.round((detectorReadyAt - scanRecordStart) / 100) / 10);
                scanStats.model = scanModelName || 'none';
                scanStats.fast = Math.round(fastSamples / 4 * 10) / 10;
                // Picture widths the camera moved in the room part, and the site minimum (build 2026121216).
                scanStats.roomturn = Math.round(roomMoved / 160 * 10) / 10;
                scanStats.roommin = ROOM_TURN;
                // Degrees the picture was turned for the checks (build 2026121218: a sideways camera).
                scanStats.rot = scanRotation;
                fd.append('scan_stats', JSON.stringify(scanStats));
            }
            fd.append('quizid', cfg.quizid);
            fd.append('sesskey', M.cfg.sesskey);

            fetch(cfg.uploadurl, {method: 'POST', body: fd, credentials: 'same-origin'})
                .then(parseUploadResponse)
                .then(function(data) {
                    if (data && data.status === 'ok') {
                        if (data.suspicious) {
                            setStatus('tagwiz-rs-status', scanFlaggedMessage(data.flagged), 'danger');
                            sayRedo();
                            startBtn.disabled = false;
                            startBtn.textContent = I18n.get('ui_redo_room_scan');
                            startBtn.classList.remove('tagwiz-btn--danger');
                            startBtn.classList.add('tagwiz-btn--record');
                            started = false;
                        } else if (!roomRedoAsked && roomNotShown()) {
                            // Build 2026121216: the room was not shown. One new scan; this one is kept for the
                            // reviewer.
                            roomRedoAsked = true;
                            setStatus('tagwiz-rs-status', I18n.get('wizard_rs_room_not_shown_redo'), 'warning');
                            sayRedo();
                            startBtn.disabled = false;
                            startBtn.textContent = I18n.get('ui_redo_room_scan');
                            startBtn.classList.remove('tagwiz-btn--danger');
                            startBtn.classList.add('tagwiz-btn--record');
                            started = false;
                        } else if (FAST_REDO_SEC > 0 && !speedRedoAsked && fastSamples / 4 >= FAST_REDO_SEC) {
                            // Build 2026121211: the camera moved too fast. One new scan, slowly; it runs for the
                            // full time. This one is kept as an earlier scan for the reviewer.
                            speedRedoAsked = true;
                            setStatus('tagwiz-rs-status', I18n.get('wizard_rs_too_fast_redo'), 'warning');
                            sayRedo();
                            startBtn.disabled = false;
                            startBtn.textContent = I18n.get('ui_redo_room_scan');
                            startBtn.classList.remove('tagwiz-btn--danger');
                            startBtn.classList.add('tagwiz-btn--record');
                            started = false;
                        } else {
                            successEl.style.display = 'block';
                            statusEl.textContent = '';
                            startBtn.disabled = true;
                            startBtn.textContent = I18n.get('ui_room_scan_complete');
                            startBtn.classList.remove('tagwiz-btn--danger');
                            startBtn.classList.add('tagwiz-btn--record');
                            nextBtn.disabled = false;
                            markDone(1);
                            say('end', function(rep) {
                                rep(false);
                            });
                        }
                    } else {
                        setStatus('tagwiz-rs-status',
                            I18n.get('wizard_upload_failed', data.message || I18n.get('ui_unknown_error')), 'danger');
                        markFailed(1);
                        startBtn.disabled = false;
                        startBtn.textContent = I18n.get('ui_retry_recording');
                        startBtn.classList.remove('tagwiz-btn--danger');
                        startBtn.classList.add('tagwiz-btn--record');
                        started = false;
                    }
                    return;
                })
                .catch(function(err) {
                    setStatus('tagwiz-rs-status',
                        I18n.get('ui_upload_error') + (err && err.message ? err.message : I18n.get('ui_please_retry')),
                        'danger');
                    markFailed(1);
                    startBtn.disabled = false;
                    startBtn.textContent = I18n.get('ui_retry_recording');
                    startBtn.classList.remove('tagwiz-btn--danger');
                    startBtn.classList.add('tagwiz-btn--record');
                    started = false;
                });
        }

        nextBtn.addEventListener('click', function() {
            if (!done[1]) {
                return;
            }
            showStep(4);
        });
    }

    // ── Step 2 — Selfie ───────────────────────────────────────────────

    /**
     * Remember how a photo check went, for the reviewer. monitor.js logs it as an information event
     * (selfiequality / idphotoquality, no points) once the attempt has started; events need an attempt.
     *
     * @param {string} kind 'selfie' or 'idphoto'.
     * @param {string[]} refusals Reason codes of the refused photos ('blurry', 'dark').
     * @param {boolean} low True when the photo was accepted although it failed the check.
     * @param {number} sharp Sharpness of the accepted photo.
     */
    function rememberPhotoCheck(kind, refusals, low, sharp) {
        try {
            if (!refusals.length) {
                sessionStorage.removeItem('tagproctoring_' + kind);
                return;
            }
            var reasons = refusals.filter(function(c, i) {
                return refusals.indexOf(c) === i;
            });
            sessionStorage.setItem('tagproctoring_' + kind, 'refused=' + refusals.length +
                ';reasons=' + reasons.join(',') + ';low=' + (low ? 1 : 0) + ';sharp=' + sharp.toFixed(1));
        } catch (e) { /* SessionStorage blocked */ }
    }

    /**
     * Initialise the selfie capture step with real-time face detection and auto-capture.
     */
    function initSelfie() {
        var video = el('tagwiz-selfie-video');
        var videoWrap = video ? video.closest('.tagwiz-video-wrap') : null;
        var captureBtn = el('tagwiz-selfie-capture');
        var retakeBtn = el('tagwiz-selfie-retake');
        var previewWrap = el('tagwiz-selfie-preview-wrap');
        var previewImg = el('tagwiz-selfie-preview');
        var nextBtn = el('tagwiz-selfie-next');
        var countdownEl = el('tagwiz-selfie-countdown');

        var selfieCanvas = el('tagwiz-selfie-canvas');
        var selfieCtx = selfieCanvas ? selfieCanvas.getContext('2d') : null;
        var blurAnimId = null;

        // Oval guide appearance -- updated by face detection loop.
        var ovalColor = 'rgba(156,163,175,0.85)';
        var ovalDash = [10, 6];

        // Auto-capture state.
        var stableFrames = 0;
        var captureTimer = null;
        var captureActive = false;
        var faceScanInterval = null;
        var faceScanActive = false;

        // Photo check results. A refused photo keeps its reason on screen for a few seconds (the face loop
        // used to overwrite it within 0.5 s and restart the countdown, so students saw an endless loop).
        // After SELFIE_MAX_REFUSALS refusals the next photo is accepted and marked for the reviewer:
        // identity is checked by a person, so a soft webcam must never block the student.
        var SELFIE_MAX_REFUSALS = 2;
        var SELFIE_PAUSE_MS = 6000;
        var refusals = [];
        var pauseUntil = 0;
        var lastFaceBox = null;

        /**
         * Render one frame: blurred background, dark tint, clear oval, colour-coded border.
         */
        function drawBlurFrame() {
            if (!selfieCtx || !video || video.readyState < 2) {
                blurAnimId = requestAnimationFrame(drawBlurFrame);
                return;
            }
            var W = selfieCanvas.width;
            var H = selfieCanvas.height;
            var cx = W / 2;
            var cy = H / 2;
            var rx = W * 0.38;
            var ry = H * 0.45;

            selfieCtx.filter = 'blur(14px)';
            selfieCtx.drawImage(video, 0, 0, W, H);

            selfieCtx.filter = 'none';
            selfieCtx.fillStyle = 'rgba(0,0,0,0.35)';
            selfieCtx.fillRect(0, 0, W, H);

            selfieCtx.save();
            selfieCtx.beginPath();
            selfieCtx.ellipse(cx, cy, rx, ry, 0, 0, Math.PI * 2);
            selfieCtx.clip();
            selfieCtx.filter = 'none';
            selfieCtx.drawImage(video, 0, 0, W, H);
            selfieCtx.restore();

            selfieCtx.save();
            selfieCtx.beginPath();
            selfieCtx.ellipse(cx, cy, rx, ry, 0, 0, Math.PI * 2);
            selfieCtx.strokeStyle = ovalColor;
            selfieCtx.lineWidth = 3;
            selfieCtx.setLineDash(ovalDash);
            selfieCtx.stroke();
            selfieCtx.restore();

            blurAnimId = requestAnimationFrame(drawBlurFrame);
        }

        if (selfieCanvas) {
            selfieCanvas.width = 640;
            selfieCanvas.height = 480;
        }

        ensureWebcam(function(stream) {
            if (!stream) {
                setStatus('tagwiz-selfie-status', I18n.get('ui_camera_unavailable'), 'danger');
                return;
            }
            attachStream(video, stream);
            if (selfieCtx) {
                drawBlurFrame();
            }
            setStatus('tagwiz-selfie-status', I18n.get('ui_loading_face_detection'), '');
            ensureFaceModel(function() {
                if (!faceModel) {
                    setStatus('tagwiz-selfie-status', I18n.get('ui_centre_your_face_in_the_oval_then_click_take_photo'), '');
                    return;
                }
                setStatus('tagwiz-selfie-status', I18n.get('ui_centre_your_face_in_the_oval'), '');
                startFaceScan();
            });
        });

        /**
         * Start periodic face detection and update the oval guide.
         */
        function startFaceScan() {
            faceScanActive = true;
            faceScanInterval = setInterval(function() {
                if (!faceScanActive || !faceModel || !video || video.readyState < 2) {
                    return;
                }
                faceModel.estimateFaces(video, false).then(function(faces) {
                    if (!faceScanActive) {
                        return;
                    }
                    updateFaceGuide(faces);
                    return;
                }).catch(Log.error);
            }, 500);
        }

        /**
         * Stop the face detection interval.
         */
        function stopFaceScan() {
            faceScanActive = false;
            if (faceScanInterval) {
                clearInterval(faceScanInterval);
                faceScanInterval = null;
            }
        }

        /**
         * Update the oval border and status message based on detected faces.
         *
         * @param {Array} faces BlazeFace detection results array.
         */
        function updateFaceGuide(faces) {
            if (captureActive || Date.now() < pauseUntil) {
                return;
            }
            if (faces.length === 0) {
                ovalColor = 'rgba(239,68,68,0.85)';
                ovalDash = [];
                stableFrames = 0;
                setStatus('tagwiz-selfie-status', I18n.get('ui_no_face_detected_centre_your_face_in_the_oval'), '');
                return;
            }
            if (faces.length > 1) {
                ovalColor = 'rgba(239,68,68,0.85)';
                ovalDash = [];
                stableFrames = 0;
                setStatus('tagwiz-selfie-status', I18n.get('ui_multiple_faces_detected_ensure_only_you_are_visible'), '');
                return;
            }
            var face = faces[0];
            var tl = face.topLeft;
            var br = face.bottomRight;
            var faceArea = (br[0] - tl[0]) * (br[1] - tl[1]);
            // Face box in the 640x480 snapshot, for the sharpness check (BlazeFace answers in video pixels).
            var sx = 640 / (video.videoWidth || 640);
            var sy = 480 / (video.videoHeight || 480);
            lastFaceBox = {x0: tl[0] * sx, y0: tl[1] * sy, x1: br[0] * sx, y1: br[1] * sy};
            if (faceArea / (640 * 480) < T.selfieMinFaceRatio) {
                ovalColor = 'rgba(249,115,22,0.85)';
                ovalDash = [8, 4];
                stableFrames = 0;
                setStatus('tagwiz-selfie-status', I18n.get('ui_move_closer_your_face_is_too_small'), '');
                return;
            }
            ovalColor = 'rgba(34,197,94,0.90)';
            ovalDash = [10, 6];
            stableFrames++;
            setStatus('tagwiz-selfie-status', I18n.get('ui_face_detected_hold_still'), '');
            if (stableFrames >= 4) {
                startCountdown();
            }
        }

        /**
         * Cancel an in-progress auto-capture countdown.
         */
        function cancelCountdown() {
            captureActive = false;
            stableFrames = 0;
            if (captureTimer) {
                clearInterval(captureTimer);
                captureTimer = null;
            }
            if (countdownEl) {
                countdownEl.style.display = 'none';
            }
        }

        /**
         * Begin the 3–2–1 auto-capture countdown.
         */
        function startCountdown() {
            if (captureActive) {
                return;
            }
            captureActive = true;
            var count = 3;
            if (countdownEl) {
                countdownEl.textContent = count;
                countdownEl.style.display = 'flex';
            }
            captureTimer = setInterval(function() {
                count--;
                if (count <= 0) {
                    clearInterval(captureTimer);
                    captureTimer = null;
                    if (countdownEl) {
                        countdownEl.style.display = 'none';
                    }
                    captureActive = false;
                    doCapture();
                } else {
                    if (countdownEl) {
                        countdownEl.textContent = count;
                    }
                }
            }, 1000);
        }

        /**
         * Validate a selfie canvas for brightness and sharpness.
         *
         * @param {CanvasRenderingContext2D} ctx Canvas context to sample.
         * @param {number} W Canvas width in pixels.
         * @param {number} H Canvas height in pixels.
         * @param {Object|null} box Face box {x0, y0, x1, y1} in canvas pixels, or null for the centre of the oval.
         * @returns {{ok: boolean, reason: string, code: string, sharp: number}} Validation result.
         */
        function validateSelfieImage(ctx, W, H, box) {
            var imageData = ctx.getImageData(0, 0, W, H);
            var pixels = imageData.data;
            var bi, lumaSum, lumaCount, avgLuma;
            var ly, lx, idx, g, gU, gD, gL, gR, lapSum, lapCount, sharp;
            // Sharpness is measured on the face only: a plain wall behind the student has no detail and
            // used to pull a sharp face below the limit (live selfies scored 2.1-5.6 whole frame against
            // the limit of 2.0, and about 1.5 times more on the face).
            var r = box || {x0: W * 0.3, y0: H * 0.15, x1: W * 0.7, y1: H * 0.75};
            var padX = (r.x1 - r.x0) * 0.1;
            var padY = (r.y1 - r.y0) * 0.1;
            var x0 = Math.max(1, Math.floor(r.x0 - padX));
            var x1 = Math.min(W - 1, Math.ceil(r.x1 + padX));
            var y0 = Math.max(1, Math.floor(r.y0 - padY));
            var y1 = Math.min(H - 1, Math.ceil(r.y1 + padY));
            if (x1 - x0 < 40 || y1 - y0 < 40) {
                x0 = 1;
                x1 = W - 1;
                y0 = 1;
                y1 = H - 1;
            }

            lumaSum = 0;
            lumaCount = 0;
            for (bi = 0; bi < pixels.length; bi += 40) {
                lumaSum += 0.299 * pixels[bi] + 0.587 * pixels[bi + 1] + 0.114 * pixels[bi + 2];
                lumaCount++;
            }
            avgLuma = lumaCount > 0 ? lumaSum / lumaCount : 128;
            if (avgLuma < T.minBrightness) {
                return {ok: false, reason: I18n.get('ui_lighting_too_dark_move_to_a_brighter_spot'), code: 'dark', sharp: 0};
            }

            lapSum = 0;
            lapCount = 0;
            for (ly = y0; ly < y1; ly += 4) {
                for (lx = x0; lx < x1; lx += 4) {
                    idx = (ly * W + lx) * 4;
                    g = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
                    gU = 0.299 * pixels[idx - W * 4] + 0.587 * pixels[idx - W * 4 + 1] + 0.114 * pixels[idx - W * 4 + 2];
                    gD = 0.299 * pixels[idx + W * 4] + 0.587 * pixels[idx + W * 4 + 1] + 0.114 * pixels[idx + W * 4 + 2];
                    gL = 0.299 * pixels[idx - 4] + 0.587 * pixels[idx - 3] + 0.114 * pixels[idx - 2];
                    gR = 0.299 * pixels[idx + 4] + 0.587 * pixels[idx + 5] + 0.114 * pixels[idx + 6];
                    lapSum += Math.abs(4 * g - gU - gD - gL - gR);
                    lapCount++;
                }
            }
            sharp = lapCount > 0 ? lapSum / lapCount : 99;
            if (sharp < 2.0) {
                return {ok: false, reason: I18n.get('ui_image_too_blurry_hold_the_camera_steady'), code: 'blurry', sharp: sharp};
            }

            return {ok: true, reason: '', code: '', sharp: sharp};
        }

        /**
         * Capture the selfie, validate it, and show preview or rejection message.
         */
        function doCapture() {
            stopFaceScan();
            if (blurAnimId) {
                cancelAnimationFrame(blurAnimId);
                blurAnimId = null;
            }
            var snapCanvas = document.createElement('canvas');
            snapCanvas.width = 640;
            snapCanvas.height = 480;
            var snapCtx = snapCanvas.getContext('2d');
            snapCtx.drawImage(video, 0, 0, 640, 480);

            var validation = validateSelfieImage(snapCtx, 640, 480, faceModel ? lastFaceBox : null);
            var lowQuality = false;
            if (!validation.ok && refusals.length >= SELFIE_MAX_REFUSALS) {
                // Third try: accept it and let the reviewer judge the photo.
                lowQuality = true;
            } else if (!validation.ok) {
                refusals.push(validation.code);
                pauseUntil = Date.now() + SELFIE_PAUSE_MS;
                setStatus('tagwiz-selfie-status',
                    I18n.get('wizard_photo_rejected', validation.reason) + ' ' +
                    I18n.get('ui_selfie_retry_tip'), 'danger');
                ovalColor = 'rgba(156,163,175,0.85)';
                ovalDash = [10, 6];
                stableFrames = 0;
                if (selfieCtx && !blurAnimId) {
                    drawBlurFrame();
                }
                if (faceModel) {
                    startFaceScan();
                }
                return;
            }

            snapCanvas.toBlob(function(blob) {
                if (!blob) {
                    return;
                }
                previewImg.src = URL.createObjectURL(blob);
                previewWrap.style.display = 'block';
                if (videoWrap) {
                    videoWrap.style.display = 'none';
                }
                if (selfieCanvas) {
                    selfieCanvas.style.display = 'none';
                }
                captureBtn.style.display = 'none';
                retakeBtn.style.display = 'inline-block';
                rememberPhotoCheck('selfie', refusals, lowQuality, validation.sharp);
                uploadSelfie(blob, lowQuality);
            }, 'image/jpeg', 0.88);
        }

        captureBtn.addEventListener('click', function() {
            cancelCountdown();
            doCapture();
        });

        retakeBtn.addEventListener('click', function() {
            previewImg.src = '';
            previewWrap.style.display = 'none';
            if (videoWrap) {
                videoWrap.style.display = '';
            }
            if (selfieCanvas) {
                selfieCanvas.style.display = 'block';
            }
            captureBtn.style.display = 'inline-block';
            retakeBtn.style.display = 'none';
            nextBtn.disabled = true;
            done[2] = false;
            ovalColor = 'rgba(156,163,175,0.85)';
            ovalDash = [10, 6];
            stableFrames = 0;
            pauseUntil = 0;
            setStatus('tagwiz-selfie-status', I18n.get('ui_centre_your_face_in_the_oval'), '');
            if (selfieCtx && !blurAnimId) {
                drawBlurFrame();
            }
            if (faceModel) {
                startFaceScan();
            }
        });

        /**
         * Upload a selfie blob.
         *
         * @param {Blob} blob JPEG image blob.
         * @param {boolean} lowQuality True when the photo was accepted after repeated refusals.
         */
        function uploadSelfie(blob, lowQuality) {
            setStatus('tagwiz-selfie-status', I18n.get('ui_uploading_selfie'), '');
            var fd = new FormData();
            fd.append('selfie', blob, 'selfie.jpg');
            fd.append('quizid', cfg.quizid);
            fd.append('sesskey', M.cfg.sesskey);

            fetch(cfg.selfieurl, {method: 'POST', body: fd, credentials: 'same-origin'})
                .then(function(r) {
                    return r.json();
                })
                .then(function(data) {
                    if (data && data.status === 'ok') {
                        setStatus('tagwiz-selfie-status', I18n.get(lowQuality ?
                            'ui_selfie_saved_low_quality' : 'ui_selfie_saved_you_can_continue'), 'success');
                        nextBtn.disabled = false;
                        markDone(2);
                    } else {
                        setStatus('tagwiz-selfie-status', I18n.get('ui_upload_failed_please_retake'), 'danger');
                    }
                    return;
                })
                .catch(function() {
                    setStatus('tagwiz-selfie-status', I18n.get('ui_upload_error_please_retake'), 'danger');
                });
        }

        nextBtn.addEventListener('click', function() {
            if (!done[2]) {
                return;
            }
            stopFaceScan();
            if (cfg && cfg.requireIdPhoto === 0) {
                // This quiz does not ask for an ID document: straight on to the room scan.
                markDone(3);
                goToRoomScanOrReady();
                return;
            }
            showStep(3);
            initIdPhoto();
        });
    }

    // ── Step 3 — ID Photo ───────────────────────────────────────────────────

    /**
     * Initialise the ID-photo capture step.
     */
    function initIdPhoto() {
        var video = el('tagwiz-id-video');
        var videoWrap = video ? video.closest('.tagwiz-video-wrap') : null;
        var captureBtn = el('tagwiz-id-capture');
        var retakeBtn = el('tagwiz-id-retake');
        var previewWrap = el('tagwiz-id-preview-wrap');
        var previewImg = el('tagwiz-id-preview');
        var nextBtn = el('tagwiz-id-next');
        var countdownEl = el('tagwiz-id-countdown');
        var guideEl = el('tagwiz-id-guide');
        var guideLabelEl = el('tagwiz-id-guide-label');

        var stableFrames = 0;
        var captureTimer = null;
        var captureActive = false;
        var scanInterval = null;
        var scanActive = false;

        // Photo check results, as for the selfie: the reason stays on screen for a few seconds, and after
        // ID_MAX_REFUSALS refusals the next photo is accepted and marked for the reviewer.
        var ID_MAX_REFUSALS = 2;
        var ID_PAUSE_MS = 6000;
        var idRefusals = [];
        var idPauseUntil = 0;

        /* Small canvas for quick per-frame brightness sampling */
        var sampleCanvas = document.createElement('canvas');
        sampleCanvas.width = 64;
        sampleCanvas.height = 48;
        var sampleCtx = sampleCanvas.getContext('2d');

        /* Hoisted loop variables for validateImage - avoids no-inner-declarations lint error */
        var bi, lumaSum, lumaCount, avgLuma, ly, lx, idx, g, gU, gD, gL, gR, lapSum, lapCount;

        /* Green-box check. Auto-capture must not fire on a face alone: something new, with the
           edges of printed text, has to appear inside the guide box compared with the empty box
           remembered when the step started. The camera button still captures manually. */
        var boxCanvas = document.createElement('canvas');
        boxCanvas.width = 128;
        boxCanvas.height = 96;
        var boxCtx = boxCanvas.getContext('2d');
        var boxBaseline = null;
        var boxBaselineFrames = 0;
        /* Guide box geometry in the 128x96 sample, mirroring .tagwiz-id-guide (68% wide, 8% bottom gap). */
        var bx0 = Math.round(128 * 0.16);
        var bx1 = Math.round(128 * 0.84);
        var by1 = Math.round(96 * 0.92);
        var by0 = by1 - Math.round((bx1 - bx0) * 54 / 85.6);
        var bxi, byi, bp, bk, bluma, bchanged, btotal, bedgeSum, bedgeCount;

        /**
         * Luma of the current frame, downscaled to 128x96.
         *
         * @returns {Float32Array} One luma value per sample pixel.
         */
        function sampleLuma() {
            boxCtx.drawImage(video, 0, 0, 128, 96);
            var d = boxCtx.getImageData(0, 0, 128, 96).data;
            var out = new Float32Array(128 * 96);
            for (bk = 0, bp = 0; bk < d.length; bk += 4, bp++) {
                out[bp] = 0.299 * d[bk] + 0.587 * d[bk + 1] + 0.114 * d[bk + 2];
            }
            return out;
        }

        /**
         * Is there an ID-like object inside the guide box?
         *
         * The first three scans remember the empty box as baseline. Afterwards at least 35% of the
         * box must differ clearly from that baseline and the box must contain enough edges
         * (printed text, card borders).
         *
         * @returns {boolean} True when the box content looks like a card placed after the step began.
         */
        function idInBox() {
            bluma = sampleLuma();
            if (boxBaselineFrames < 3) {
                if (!boxBaseline) {
                    boxBaseline = new Float32Array(bluma);
                } else {
                    for (bk = 0; bk < bluma.length; bk++) {
                        boxBaseline[bk] = (boxBaseline[bk] + bluma[bk]) / 2;
                    }
                }
                boxBaselineFrames++;
                return false;
            }
            bchanged = 0;
            btotal = 0;
            bedgeSum = 0;
            bedgeCount = 0;
            for (byi = by0; byi < by1; byi++) {
                for (bxi = bx0; bxi < bx1; bxi++) {
                    bp = byi * 128 + bxi;
                    btotal++;
                    if (Math.abs(bluma[bp] - boxBaseline[bp]) > T.idboxChangeThreshold) {
                        bchanged++;
                    }
                    if (byi > by0 && byi < by1 - 1 && bxi > bx0 && bxi < bx1 - 1) {
                        bedgeSum += Math.abs(4 * bluma[bp] - bluma[bp - 128] - bluma[bp + 128] - bluma[bp - 1] - bluma[bp + 1]);
                        bedgeCount++;
                    }
                }
            }
            return btotal > 0 && bedgeCount > 0 && (bchanged / btotal) >= T.idboxChangedRatio
                && (bedgeSum / bedgeCount) >= T.idboxEdgeMin;
        }

        /**
         * Update the guide border colour (via CSS custom property) and label text.
         *
         * @param {string} color Full CSS colour string, e.g. 'rgba(34,197,94,.85)'.
         * @param {string} text  Label text to display inside the guide box.
         */
        function setGuide(color, text) {
            if (guideEl) {
                guideEl.style.setProperty('--id-guide-color', color);
            }
            if (guideLabelEl) {
                guideLabelEl.textContent = text;
            }
        }

        ensureWebcam(function(stream) {
            if (!stream) {
                setStatus('tagwiz-id-status', I18n.get('ui_camera_unavailable'), 'danger');
                return;
            }
            attachStream(video, stream);
            setGuide('rgba(156,163,175,.80)', I18n.get('ui_place_your_id_inside_the_green_box'));
            setStatus('tagwiz-id-status', I18n.get('ui_centre_your_face_above_the_box_and_hold_your_id_inside_it'), '');
            ensureFaceModel(startScan);
        });

        /**
         * Start the periodic face-and-quality scan (every 600 ms).
         */
        function startScan() {
            scanActive = true;
            scanInterval = setInterval(function() {
                if (!scanActive || !video || video.readyState < 2) {
                    return;
                }
                if (!faceModel) {
                    setStatus('tagwiz-id-status',
                        I18n.get('ui_centre_your_face_above_the_box_and_hold_your_id_inside_it'), '');
                    return;
                }
                faceModel.estimateFaces(video, false).then(function(faces) {
                    if (!scanActive) {
                        return;
                    }
                    updateGuide(faces);
                    return;
                }).catch(Log.error);
            }, 600);
        }

        /**
         * Stop the face scan and clear the interval.
         */
        function stopScan() {
            scanActive = false;
            if (scanInterval) {
                clearInterval(scanInterval);
                scanInterval = null;
            }
        }

        /**
         * Update guide colour and status based on the latest BlazeFace predictions.
         *
         * @param {Array} faces BlazeFace prediction array (returnTensors = false).
         */
        function updateGuide(faces) {
            if (captureActive || Date.now() < idPauseUntil) {
                return;
            }

            var videoH = video.videoHeight || 480;

            /* Quick brightness sample */
            sampleCtx.drawImage(video, 0, 0, 64, 48);
            var sData = sampleCtx.getImageData(0, 0, 64, 48).data;
            lumaSum = 0; lumaCount = 0;
            for (bi = 0; bi < sData.length; bi += 4) {
                lumaSum += 0.299 * sData[bi] + 0.587 * sData[bi + 1] + 0.114 * sData[bi + 2];
                lumaCount++;
            }
            avgLuma = lumaCount > 0 ? lumaSum / lumaCount : 128;

            if (avgLuma < T.minBrightnessIdphoto) {
                cancelCountdown();
                stableFrames = 0;
                setGuide('rgba(249,115,22,.85)', I18n.get('ui_improve_room_lighting'));
                setStatus('tagwiz-id-status', I18n.get('ui_lighting_too_dark_improve_your_room_lighting'), 'warning');
                return;
            }

            if (!faces || faces.length === 0) {
                cancelCountdown();
                stableFrames = 0;
                setGuide('rgba(239,68,68,.85)', I18n.get('ui_show_your_face_above_the_id_box'));
                setStatus('tagwiz-id-status', I18n.get('ui_no_face_detected_show_your_face_alongside_your_id'), 'warning');
                return;
            }

            /* Face must be in the upper portion of the frame, not over the ID guide */
            var topLeft = faces[0].topLeft;
            var bottomRight = faces[0].bottomRight;
            if (!topLeft || !bottomRight) {
                return;
            }
            var faceCy = ((topLeft[1] + bottomRight[1]) / 2) / videoH;
            if (faceCy > T.selfieMaxFaceY) {
                cancelCountdown();
                stableFrames = 0;
                setGuide('rgba(249,115,22,.85)', I18n.get('ui_move_your_face_higher_in_the_frame'));
                setStatus('tagwiz-id-status',
                    I18n.get('ui_move_your_face_to_the_upper_part_of_the_frame_and_hold_the_id_below'), 'warning');
                return;
            }

            /* Something must actually be inside the guide box */
            if (!idInBox()) {
                cancelCountdown();
                stableFrames = 0;
                setGuide('rgba(156,163,175,.80)', I18n.get('ui_place_your_id_inside_the_green_box'));
                setStatus('tagwiz-id-status', I18n.get('ui_no_id_in_the_green_box'), 'warning');
                return;
            }
            /* All good */
            stableFrames++;
            setGuide('rgba(34,197,94,.85)', I18n.get('ui_hold_still'));
            setStatus('tagwiz-id-status', I18n.get('ui_face_and_id_detected_hold_steady'), 'success');

            if (stableFrames >= 3 && !captureActive) {
                startCountdown();
            }
        }

        /**
         * Cancel any in-progress countdown and reset the captureActive flag.
         */
        function cancelCountdown() {
            captureActive = false;
            if (captureTimer) {
                clearTimeout(captureTimer); captureTimer = null;
            }
            if (countdownEl) {
                countdownEl.style.display = 'none';
            }
        }

        /**
         * Begin the 3-second countdown then fire doCapture.
         */
        function startCountdown() {
            if (captureActive) {
                return;
            }
            captureActive = true;
            var count = 3;

            /**
             * Advance the countdown by one second.
             */
            function tick() {
                if (!captureActive) {
                    return;
                }
                if (count <= 0) {
                    if (countdownEl) {
                        countdownEl.style.display = 'none';
                    }
                    doCapture();
                    return;
                }
                if (countdownEl) {
                    countdownEl.textContent = count;
                    countdownEl.style.display = 'flex';
                }
                count--;
                captureTimer = setTimeout(tick, 1000);
            }
            tick();
        }

        /**
         * Validate the captured frame for brightness and sharpness.
         *
         * @param {CanvasRenderingContext2D} ctx Canvas 2D context with the snapshot.
         * @param {number} W Canvas width in pixels.
         * @param {number} H Canvas height in pixels.
         * @returns {{ok: boolean, reason: string, code: string, sharp: number}} Validation result.
         */
        function validateImage(ctx, W, H) {
            // Sharpness is measured inside the green ID box (where the card is), not over the whole frame.
            var ix0 = Math.max(1, Math.round(W * 0.16));
            var ix1 = Math.min(W - 1, Math.round(W * 0.84));
            var iy1 = Math.min(H - 1, Math.round(H * 0.92));
            var iy0 = Math.max(1, iy1 - Math.round((ix1 - ix0) * 54 / 85.6));
            var pixels = ctx.getImageData(0, 0, W, H).data;
            lumaSum = 0; lumaCount = 0;
            for (bi = 0; bi < pixels.length; bi += 4) {
                lumaSum += 0.299 * pixels[bi] + 0.587 * pixels[bi + 1] + 0.114 * pixels[bi + 2];
                lumaCount++;
            }
            avgLuma = lumaCount > 0 ? lumaSum / lumaCount : 128;
            if (avgLuma < T.minBrightness) {
                return {ok: false, reason: I18n.get('ui_lighting_too_dark'), code: 'dark', sharp: 0};
            }

            lapSum = 0; lapCount = 0;
            for (ly = iy0; ly < iy1; ly += 4) {
                for (lx = ix0; lx < ix1; lx += 4) {
                    idx = (ly * W + lx) * 4;
                    g = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
                    gU = 0.299 * pixels[idx - W * 4] + 0.587 * pixels[idx - W * 4 + 1] + 0.114 * pixels[idx - W * 4 + 2];
                    gD = 0.299 * pixels[idx + W * 4] + 0.587 * pixels[idx + W * 4 + 1] + 0.114 * pixels[idx + W * 4 + 2];
                    gL = 0.299 * pixels[idx - 4] + 0.587 * pixels[idx - 3] + 0.114 * pixels[idx - 2];
                    gR = 0.299 * pixels[idx + 4] + 0.587 * pixels[idx + 5] + 0.114 * pixels[idx + 6];
                    lapSum += Math.abs(4 * g - gU - gD - gL - gR);
                    lapCount++;
                }
            }
            var lapMean = lapCount > 0 ? lapSum / lapCount : 0;
            if (lapMean < 2.0) {
                return {ok: false, reason: I18n.get('ui_please_hold_the_id_steady'), code: 'blurry', sharp: lapMean};
            }

            return {ok: true, reason: '', code: '', sharp: lapMean};
        }

        /**
         * Capture, validate, and upload the ID photo.
         */
        function doCapture() {
            stopScan();
            if (countdownEl) {
                countdownEl.style.display = 'none';
            }

            var snapCanvas = document.createElement('canvas');
            snapCanvas.width = 640;
            snapCanvas.height = 480;
            var snapCtx = snapCanvas.getContext('2d');
            snapCtx.drawImage(video, 0, 0, 640, 480);

            var validation = validateImage(snapCtx, 640, 480);
            var lowQuality = false;
            if (!validation.ok && idRefusals.length >= ID_MAX_REFUSALS) {
                // Third try: accept it and let the reviewer judge the photo.
                lowQuality = true;
            } else if (!validation.ok) {
                idRefusals.push(validation.code);
                idPauseUntil = Date.now() + ID_PAUSE_MS;
                captureActive = false;
                stableFrames = 0;
                setGuide('rgba(156,163,175,.80)', I18n.get('ui_place_your_id_inside_the_green_box'));
                setStatus('tagwiz-id-status',
                    I18n.get('wizard_id_unreadable', validation.reason) + ' ' + I18n.get('ui_id_retry_tip'), 'danger');
                ensureFaceModel(startScan);
                return;
            }

            snapCanvas.toBlob(function(blob) {
                if (!blob) {
                    captureActive = false;
                    stableFrames = 0;
                    ensureFaceModel(startScan);
                    return;
                }
                previewImg.src = URL.createObjectURL(blob);
                previewWrap.style.display = 'block';
                if (videoWrap) {
                    videoWrap.style.display = 'none';
                }
                captureBtn.style.display = 'none';
                retakeBtn.style.display = 'inline-block';
                if (guideEl) {
                    guideEl.style.display = 'none';
                }
                if (countdownEl) {
                    countdownEl.style.display = 'none';
                }
                rememberPhotoCheck('idphoto', idRefusals, lowQuality, validation.sharp);
                uploadIdPhoto(blob, lowQuality);
            }, 'image/jpeg', 0.88);
        }

        captureBtn.addEventListener('click', function() {
            stopScan();
            cancelCountdown();
            captureActive = false;
            stableFrames = 0;
            doCapture();
        });

        retakeBtn.addEventListener('click', function() {
            previewImg.src = '';
            previewWrap.style.display = 'none';
            if (videoWrap) {
                videoWrap.style.display = '';
            }
            captureBtn.style.display = 'inline-block';
            retakeBtn.style.display = 'none';
            nextBtn.disabled = true;
            done[3] = false;
            captureActive = false;
            stableFrames = 0;
            idPauseUntil = 0;
            if (guideEl) {
                guideEl.style.display = '';
                guideEl.style.removeProperty('--id-guide-color');
            }
            setGuide('rgba(156,163,175,.80)', I18n.get('ui_place_your_id_inside_the_green_box'));
            setStatus('tagwiz-id-status', '', '');
            ensureFaceModel(startScan);
        });

        /**
         * Upload the captured ID-photo blob to the server.
         * Identity verification is done manually by the invigilator.
         *
         * @param {Blob} blob JPEG image blob.
         * @param {boolean} lowQuality True when the photo was accepted after repeated refusals.
         */
        function uploadIdPhoto(blob, lowQuality) {
            setStatus('tagwiz-id-status', I18n.get('ui_uploading_id_photo'), '');
            var fd = new FormData();
            fd.append('idphoto', blob, 'idphoto.jpg');
            fd.append('quizid', cfg.quizid);
            fd.append('sesskey', M.cfg.sesskey);

            fetch(cfg.idphotourl, {method: 'POST', body: fd, credentials: 'same-origin'})
                .then(function(r) {
                    return r.json();
                })
                .then(function(data) {
                    if (data && data.status === 'ok') {
                        setStatus('tagwiz-id-status', I18n.get(lowQuality ? 'ui_id_photo_saved_low_quality' :
                            'ui_id_photo_saved_your_invigilator_will_verify_your_identity'), 'success');
                        nextBtn.disabled = false;
                        markDone(3);
                    } else {
                        setStatus('tagwiz-id-status', I18n.get('ui_upload_failed_please_retake'), 'danger');
                    }
                    return;
                })
                .catch(function() {
                    setStatus('tagwiz-id-status', I18n.get('ui_upload_error_please_retake'), 'danger');
                });
        }

        nextBtn.addEventListener('click', function() {
            if (!done[3]) {
                return;
            }
            nextBtn.disabled = true;
            stopScan();
            goToRoomScanOrReady();
        });
    }

    /**
     * After the ID photo: the room scan (now the last check, the student is already standing up for it), or
     * straight to "Ready to start" when the quiz does not ask for a room scan.
     */
    function goToRoomScanOrReady() {
        if (cfg && cfg.enableRoomScan === 0) {
            markDone(1);
            showStep(4);
            return;
        }
        showStep(1);
        initRoomScan();
    }

    // ── AI browser extensions (1.0.24) ───────────────────────────────────────

    var aiExtBlocked = false;

    /**
     * Show or hide the "switch off Monica / Sider" notices and lock the wizard while one is found: the rules step and
     * the room scan cannot be passed, nor "Start Secure Exam". Switching an extension off needs a page reload, which
     * starts the check again, so the student must hear about it before recording anything.
     *
     * @returns {boolean} True when an AI extension that is not allowed is switched on.
     */
    function checkAiExtensions() {
        var names = AiExtensions.found(document);
        var blocked = names.length > 0;
        var text = blocked ? I18n.get('wizard_ai_extension_block', names.join(', ')) : '';
        // On the last step the notice next to "Start Secure Exam" is enough: hide the one at the top there.
        var checklist = el('tagwiz-checklist');
        var lastStep = !!(checklist && checklist.offsetParent !== null);
        document.querySelectorAll('.tagwiz-aiext-block').forEach(function(notice) {
            var inChecklist = !!(checklist && checklist.contains(notice));
            notice.textContent = text;
            notice.style.display = blocked && (inChecklist || !lastStep) ? 'block' : 'none';
        });
        if (blocked !== aiExtBlocked) {
            ['tagwiz-rules-next', 'tagwiz-rs-ready', 'tagwiz-start-quiz'].forEach(function(id) {
                var btn = el(id);
                if (btn) {
                    btn.disabled = blocked;
                }
            });
        }
        aiExtBlocked = blocked;
        return blocked;
    }

    /**
     * Look for AI extensions now and every few seconds while the wizard is open (they add their marks a little after
     * the page loads).
     */
    function watchAiExtensions() {
        checkAiExtensions();
        setInterval(checkAiExtensions, 3000);
    }

    // ── Step 4 — Screen Share ────────────────────────────────────────────────

    /**
     * Initialise the final readiness step.
     *
     * Screen sharing is requested on the real attempt page by monitor.js. Asking
     * here would trigger a second browser picker immediately after Moodle opens
     * the quiz attempt, so this step only prepares the student for that prompt.
     */
    function initScreenShare() {
        var shareBtn = el('tagwiz-ss-share');
        var checklistEl = el('tagwiz-checklist');
        var chkScanEl = el('tagwiz-chk-scan');
        var startBtn = el('tagwiz-start-quiz');
        var multimonEl = el('tagwiz-ss-multimon');
        var beforeEl = el('tagwiz-ss-before');

        if (shareBtn) {
            shareBtn.style.display = 'none';
        }
        if (multimonEl) {
            multimonEl.style.display = 'none';
        }
        if (beforeEl) {
            beforeEl.style.display = 'block';
        }
        if (chkScanEl && !(cfg && cfg.enableRoomScan !== 0)) {
            chkScanEl.style.display = 'none';
        }
        if (checklistEl) {
            checklistEl.style.display = 'block';
        }
        // No extra "choose Entire Screen" banner here: step 2 of the guide above already says it.
        screenStepReady = true;

        if (startBtn) {
            startBtn.addEventListener('click', function() {
                if (!screenStepReady || checkAiExtensions()) {
                    return;
                }
                startBtn.disabled = true;
                startBtn.textContent = I18n.get('ui_starting');

                var moodleConsent = el('id_tagproctoring_consent');
                if (moodleConsent) {
                    moodleConsent.checked = true;
                }

                var completeField = el('id_tagproctoring_complete');
                if (completeField) {
                    completeField.value = '1';
                }

                try {
                    sessionStorage.setItem('tagproctoring_reset_timer', cfg.quizid || '1');
                } catch (e) { /* SessionStorage blocked */ }

                var fsTarget = document.documentElement;
                var fsReq = fsTarget.requestFullscreen ||
                    fsTarget.webkitRequestFullscreen ||
                    fsTarget.mozRequestFullScreen;
                var fsPromise = fsReq ? fsReq.call(fsTarget) : Promise.resolve();
                Promise.resolve(fsPromise)
                    .catch(function() { /* Fullscreen denied - proceed */ })
                    .then(function() {
                        submitMoodleForm();
                        return;
                    })
                    .catch(Log.error);
            });
        }
    }

    /**
     * Submit the Moodle preflight form via the first available submit button or form.submit().
     */
    function submitMoodleForm() {
        var form = document.getElementById('mod_quiz_preflight_form');
        if (!form) {
            form = document.querySelector('form[action*="startattempt.php"]');
        }
        if (form) {
            var submitButton = form.querySelector('button[type="submit"], input[type="submit"]');
            if (submitButton) {
                form.requestSubmit(submitButton);
                return;
            }
            form.submit();
            return;
        }
        // Fallback: click any visible submit button.
        var btn = document.querySelector('button[type="submit"], input[type="submit"]');
        if (btn) {
            btn.click();
        }
    }

    // ── Init ─────────────────────────────────────────────────────────────────

    var wizardStarted = false;

    /**
     * Initialise the pre-exam wizard.
     *
     * @returns {void}
     */
    function initWizard() {
        if (wizardStarted) {
            return;
        }
        wizardStarted = true;

        var wrap = el('tagwiz-wrap');
        if (wrap) {
            wrap.style.display = '';
        }
        if (!wizardEnvironmentSupported()) {
            // The wrap now shows the unsupported-browser notice over the whole page.
            return;
        }
        showStep(0);
        initRules();
        initScreenShare(); // Attach listener upfront; step panel is hidden until reached
        watchAiExtensions();
        if (cfg && cfg.behat) {
            // Behat only (the test browser's fake camera shows no face, so the selfie step cannot be passed):
            // open the room scan step directly to test it.
            window.tagproctoringBehatRoomScan = function() {
                markDone(0);
                markDone(2);
                markDone(3);
                goToRoomScanOrReady();
                var rb = el('tagwiz-rs-ready');
                if (rb) {
                    rb.click();
                }
            };
        }

        // Preload TF.js in the background so it is ready when the room-scan step starts.
        if (cfg && cfg.enableRoomScan !== 0) {
            var tfUrl = (cfg && cfg.vendorBase)
                ? cfg.vendorBase + '/js/tf.min.js'
                : 'https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@4.11.0/dist/tf.min.js';
            loadScript(tfUrl, function() {
                // Nothing to do.
            });
        }
    }

    /**
     * Is Moodle's "Start attempt" box (with the wizard inside) open on screen?
     *
     * @param {HTMLElement|null} wrap The wizard wrapper.
     * @returns {boolean}
     */
    function preflightDialogueOpen(wrap) {
        var box = wrap ? wrap.closest('.moodle-dialogue-base, .modal') : null;
        if (!box || wrap.closest('.moodle-dialogue-hidden') || box.getAttribute('aria-hidden') === 'true') {
            return false;
        }
        if (box.classList.contains('modal') && !box.classList.contains('show')) {
            return false;
        }
        var form = wrap.closest('form') || box;
        return form.getClientRects().length > 0 && window.getComputedStyle(box).visibility !== 'hidden';
    }

    /**
     * Find Moodle's quiz start-attempt control on the quiz view page.
     *
     * @returns {HTMLElement|null} Attempt trigger element, or null.
     */
    function findAttemptTrigger() {
        var selectors = [
            'form[action*="/mod/quiz/startattempt.php"] button[type="submit"]',
            'form[action*="/mod/quiz/startattempt.php"] input[type="submit"]',
            'form[action*="startattempt.php"] button[type="submit"]',
            'form[action*="startattempt.php"] input[type="submit"]',
            'a[href*="/mod/quiz/startattempt.php"]',
            'a[href*="startattempt.php"]'
        ];
        var trigger = document.querySelector(selectors.join(','));

        if (trigger) {
            return trigger;
        }

        var wrap = el('tagwiz-wrap');
        if (!wrap) {
            return null;
        }

        var form = wrap.closest('form');
        if (form && form.getAttribute('action') &&
                form.getAttribute('action').indexOf('startattempt.php') !== -1) {
            return form.querySelector('button[type="submit"], input[type="submit"]');
        }

        return null;
    }

    return {
        /**
         * Initialise the recorder module with server-provided config.
         *
         */
        init: function() {
            return I18n.load().then(function() {
            cfg = JSON.parse(document.getElementById('tagproctoring-recorder-config')?.textContent || '{}');
            Object.keys(T).forEach(function(key) {
                var configKey = key.replace(/[A-Z]/g, function(letter) {
                    return '_' + letter.toLowerCase();
                });
                var raw = cfg.timings && cfg.timings[configKey];
                var value = raw === null || raw === undefined || raw === '' ? NaN : Number(raw);
                var zeroAllowed = key === 'scanCountdownSeconds' || key.indexOf('minBrightness') === 0 ||
                    key.indexOf('idbox') === 0;
                if (Number.isFinite(value) && (value > 0 || (zeroAllowed && value === 0))) {
                    T[key] = value;
                }
            });
            loadErrorStrings();

            /**
             * @returns {void}
             */
            function setup() {
                var wrap = document.getElementById('tagwiz-wrap');
                var modal = wrap ? wrap.closest('.modal') : null;
                var attemptTrigger = findAttemptTrigger();

                if (wrap && preflightDialogueOpen(wrap)) {
                    // The student already clicked "Attempt quiz" while this module was still loading
                    // (slow connection): Moodle's box is open, so start the wizard now. Waiting for the
                    // click would leave only "Cancel" on screen (Moodle's Start button is hidden).
                    initWizard();
                } else if (wrap && !wrap.closest('.modal, .moodle-dialogue-base') &&
                        window.location.pathname.indexOf('/mod/quiz/startattempt.php') !== -1) {
                    // Moodle's separate "Start attempt" page (the student clicked "Attempt quiz" before the
                    // quiz page had loaded its scripts). Its own Start button is hidden and there is nothing
                    // else to click, so start the wizard now (before: only "Cancel" on screen, stuck).
                    initWizard();
                } else if (modal && !modal.classList.contains('show')) {
                    // Preflight form is inside a hidden Bootstrap modal (pre-rendered on the
                    // quiz view page). Only start the wizard after the student clicks
                    // "Attempt quiz" and the modal is fully open.
                    modal.addEventListener('shown.bs.modal', function onShown() {
                        modal.removeEventListener('shown.bs.modal', onShown);
                        initWizard();
                    });
                } else if (attemptTrigger) {
                    // Preflight markup is on the quiz view page. Keep it hidden until Moodle's
                    // "Attempt quiz" control is used; if Moodle navigates to a separate
                    // preflight page, the wizard will initialise on that page instead.
                    attemptTrigger.addEventListener('click', function onAttemptClick() {
                        attemptTrigger.removeEventListener('click', onAttemptClick);
                        window.setTimeout(initWizard, 0);
                    });
                    // Safety net: if the box opens some other way, start the wizard anyway.
                    var openCheck = window.setInterval(function() {
                        if (wizardStarted) {
                            window.clearInterval(openCheck);
                        } else if (preflightDialogueOpen(wrap)) {
                            window.clearInterval(openCheck);
                            initWizard();
                        }
                    }, 400);
                } else {
                    // Standalone preflight form page, or modal already open.
                    initWizard();
                }
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', setup);
            } else {
                setup();
            }
                return;
            });
        }
    };
});
