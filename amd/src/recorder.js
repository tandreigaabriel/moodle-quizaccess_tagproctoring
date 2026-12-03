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

define("quizaccess_tagproctoring/recorder", ['core/str', 'quizaccess_tagproctoring/strings', 'core/log'],
function(Str, I18n, Log) {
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
    var faceModel = null;
    var detectedObjects = {};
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
            loadScript(COCO, function() {
                loadScript(FACE, function() {
                    loadScanModels(videoEl);
                });
            });
        });
    }

    /**
     * Load the object and face models, then check the room scan video once a second.
     *
     * @param {HTMLVideoElement} videoEl Room scan video.
     */
    function loadScanModels(videoEl) {
        cocoSsd.load().then(function(model) {
            tfModel = model;
            return blazeface.load();
        }).then(function(face) {
            faceModel = face;
            detectionInterval = setInterval(function() {
                detectScanFrame(videoEl);
            }, 1000);
            return;
        }).catch(Log.error);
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
        tfModel.detect(videoEl).then(function(objects) {
            countScanObjects(objects);
            return new Promise(function(resolve) {
                setTimeout(resolve, 0);
            });
        }).then(function() {
            return faceModel ? faceModel.estimateFaces(videoEl, false) : null;
        }).then(function(faces) {
            if (faces) {
                countScanFaces(faces);
            }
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
     * Count flagged objects and extra people found by COCO-SSD in one frame.
     *
     * @param {Object[]} objects COCO-SSD detections.
     */
    function countScanObjects(objects) {
        var personBoxes = [];
        objects.forEach(function(o) {
            if (o.score < (Number.isFinite(Number(cfg.aiConfidence)) ? Number(cfg.aiConfidence) : 0.35)) {
                return;
            }
            var cls = o.class;
            var flagged = cfg.flaggedObjects || ["cell phone", "book", "laptop", "tablet", "remote"];
            if (flagged.includes(cls)) {
                detectedObjects[cls] = (detectedObjects[cls] || 0) + 1;
            }
            // A second person must be a confident, separate box: COCO-SSD often
            // returns two overlapping boxes for the same student.
            if (cls === "person" && o.score >= 0.5 && !overlapsAny(o.bbox, personBoxes)) {
                personBoxes.push(o.bbox);
            }
        });
        var persons = personBoxes.length;
        if (persons > 1) {
            // eslint-disable-next-line camelcase -- key read by the PHP side.
            detectedObjects.extra_person = (detectedObjects.extra_person || 0) + 1;
        }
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
        if (faces.length > 1) {
            // eslint-disable-next-line camelcase -- key read by the PHP side.
            detectedObjects.multiple_faces = (detectedObjects.multiple_faces || 0) + 1;
        }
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
                showRsPhase(false);
            });
        }
        var testSoundBtn = el('tagwiz-rs-testsound');
        if (testSoundBtn && !testSoundBtn.dataset.bound) {
            testSoundBtn.dataset.bound = '1';
            testSoundBtn.addEventListener('click', function() {
                var msg = el('tagwiz-rs-soundmsg');
                chime(false, function(ok) {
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
        var MIN_SEC = Math.min(T.scanMinRecordSeconds, MAX_SEC);
        var elapsed = 0;
        var recordStart = 0;
        var tickInterval = null;
        var started = false;
        var recordingFormat = getRecordingFormat();
        // Three guided parts in one recording: 1 the room, 2 the desk, 3 under the desk. partStart[n] = second
        // of the video where part n began (saved with the scan, so the reviewer can jump to each part).
        var PART_MIN_SEC = 3;
        var part = 0;
        var partStart = [0, 0, 0, 0];
        var partEls = [null, el('tagwiz-rspart-1'), el('tagwiz-rspart-2'), el('tagwiz-rspart-3')];
        // 1.0.20 (Andrei): with a built-in laptop camera the student turns the whole laptop and cannot see or press
        // the button, so the parts move on by themselves: half the time for the room, a quarter each for the desk and
        // under the desk. A beep and a spoken cue announce each part; the button can still move on earlier.
        var partLen = [0, Math.round(MAX_SEC * 0.5), Math.round(MAX_SEC * 0.25), 0];
        partLen[3] = MAX_SEC - partLen[1] - partLen[2];

        /**
         * Soft chime, so the student knows the part changed even when the screen faces away (Andrei: no voice).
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
                statusEl.textContent = I18n.get('wizard_rspart_now_' + n);
                startBtn.textContent = n < 3 ? I18n.get('wizard_rspart_next_' + (n + 1)) : I18n.get('wizard_rspart_finish');
                chime(false);
            }
        }

        /**
         * Timer text while recording: total time plus when the current part ends.
         *
         * @returns {string}
         */
        function partTimer() {
            var left = Math.max(0, Math.ceil(partStart[part] + partLen[part] - recSeconds()));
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
                // Cap the bitrate: browsers default to ~2.5 Mbps, which pushes a
                // 45-second scan past common PHP post_max_size limits (8 MB).
                var recorderOptions = {videoBitsPerSecond: T.scanVideoBitrate};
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
                    if (replayBtn) {
                        replayBtn.style.display = 'none';
                    }
                    // 5-second get-ready countdown before recording begins.
                    startBtn.disabled = true;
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
                            recordedChunks = [];
                            // A redo starts from zero: objects seen in the previous take must not carry over.
                            detectedObjects = {};
                            mediaRecorder.start();
                            dot.classList.add('is-recording');
                            startBtn.disabled = false;
                            startBtn.classList.remove('tagwiz-btn--record');
                            startBtn.classList.add('tagwiz-btn--danger');
                            setPart(1);
                            timerEl.textContent = partTimer();

                            tickInterval = setInterval(function() {
                                // Real seconds, not timer ticks: a busy page fires the interval late.
                                elapsed = Math.floor((Date.now() - recordStart) / 1000);
                                if (part > 0 && part < 3 && recSeconds() - partStart[part] >= partLen[part]) {
                                    setPart(part + 1);
                                }
                                var partDone = part === 3 && recSeconds() - partStart[3] >= partLen[3] && elapsed >= MIN_SEC;
                                if (elapsed >= MAX_SEC || partDone) {
                                    clearInterval(tickInterval);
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
                    if (part > 0 && part < 3) {
                        if (recSeconds() - partStart[part] < PART_MIN_SEC) {
                            setStatus('tagwiz-rs-status', I18n.get('wizard_rspart_keep_' + part), '');
                            return;
                        }
                        setPart(part + 1);
                        return;
                    }
                    if (elapsed < MIN_SEC) {
                        setStatus('tagwiz-rs-status',
                            I18n.get('wizard_scan_progress', {elapsed: elapsed, minimum: MIN_SEC}),
                            '');
                        return;
                    }
                    clearInterval(tickInterval);
                    chime(true);
                    stopRecording();
                }
            });
        });

        /**
         * Stop the active room-scan recording and trigger upload.
         */
        function stopRecording() {
            setPart(0);
            dot.classList.remove('is-recording');
            startBtn.disabled = true;
            startBtn.textContent = I18n.get('ui_uploading');
            timerEl.textContent = '';
            mediaRecorder.stop();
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
            // Where each part starts in the video (seconds); a part never reached is left out.
            var parts = {room: 0};
            if (partStart[2] > 0) {
                parts.desk = Math.round(partStart[2] * 10) / 10;
            }
            if (partStart[3] > 0) {
                parts.under = Math.round(partStart[3] * 10) / 10;
            }
            fd.append('scan_parts', JSON.stringify(parts));
            fd.append('quizid', cfg.quizid);
            fd.append('sesskey', M.cfg.sesskey);

            fetch(cfg.uploadurl, {method: 'POST', body: fd, credentials: 'same-origin'})
                .then(parseUploadResponse)
                .then(function(data) {
                    if (data && data.status === 'ok') {
                        if (data.suspicious) {
                            var flagged = Array.isArray(data.flagged) && data.flagged.length
                                ? data.flagged.join(', ')
                                : I18n.get('ui_prohibited_item');
                            setStatus('tagwiz-rs-status',
                                I18n.get('wizard_detected', flagged),
                                'danger');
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
            if (captureActive) {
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
         * @returns {{ok: boolean, reason: string}} Validation result.
         */
        function validateSelfieImage(ctx, W, H) {
            var imageData = ctx.getImageData(0, 0, W, H);
            var pixels = imageData.data;
            var bi, lumaSum, lumaCount, avgLuma;
            var ly, lx, idx, g, gU, gD, gL, gR, lapSum, lapCount;

            lumaSum = 0;
            lumaCount = 0;
            for (bi = 0; bi < pixels.length; bi += 40) {
                lumaSum += 0.299 * pixels[bi] + 0.587 * pixels[bi + 1] + 0.114 * pixels[bi + 2];
                lumaCount++;
            }
            avgLuma = lumaCount > 0 ? lumaSum / lumaCount : 128;
            if (avgLuma < T.minBrightness) {
                return {ok: false, reason: I18n.get('ui_lighting_too_dark_move_to_a_brighter_spot')};
            }

            lapSum = 0;
            lapCount = 0;
            for (ly = 1; ly < H - 1; ly += 4) {
                for (lx = 1; lx < W - 1; lx += 4) {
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
            if (lapCount > 0 && lapSum / lapCount < 2.0) {
                return {ok: false, reason: I18n.get('ui_image_too_blurry_hold_the_camera_steady')};
            }

            return {ok: true, reason: ''};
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

            var validation = validateSelfieImage(snapCtx, 640, 480);
            if (!validation.ok) {
                setStatus('tagwiz-selfie-status',
                    I18n.get('wizard_photo_rejected', validation.reason), 'danger');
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
                uploadSelfie(blob);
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
         */
        function uploadSelfie(blob) {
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
                        setStatus('tagwiz-selfie-status', I18n.get('ui_selfie_saved_you_can_continue'), 'success');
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
            if (captureActive) {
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
         * @returns {{ok: boolean, reason: string}} Validation result.
         */
        function validateImage(ctx, W, H) {
            var pixels = ctx.getImageData(0, 0, W, H).data;
            lumaSum = 0; lumaCount = 0;
            for (bi = 0; bi < pixels.length; bi += 4) {
                lumaSum += 0.299 * pixels[bi] + 0.587 * pixels[bi + 1] + 0.114 * pixels[bi + 2];
                lumaCount++;
            }
            avgLuma = lumaCount > 0 ? lumaSum / lumaCount : 128;
            if (avgLuma < T.minBrightness) {
                return {ok: false, reason: I18n.get('ui_lighting_too_dark')};
            }

            lapSum = 0; lapCount = 0;
            for (ly = 1; ly < H - 1; ly += 4) {
                for (lx = 1; lx < W - 1; lx += 4) {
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
                return {ok: false, reason: I18n.get('ui_please_hold_the_id_steady')};
            }

            return {ok: true, reason: ''};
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
            if (!validation.ok) {
                captureActive = false;
                stableFrames = 0;
                setGuide('rgba(156,163,175,.80)', I18n.get('ui_place_your_id_inside_the_green_box'));
                setStatus('tagwiz-id-status',
                    I18n.get('wizard_id_unreadable', validation.reason), 'danger');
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
                uploadIdPhoto(blob);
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
         */
        function uploadIdPhoto(blob) {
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
                        setStatus('tagwiz-id-status',
                            I18n.get('ui_id_photo_saved_your_invigilator_will_verify_your_identity'),
                            'success');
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
                if (!screenStepReady) {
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
