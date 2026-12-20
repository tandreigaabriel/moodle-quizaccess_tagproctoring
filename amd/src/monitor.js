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
 * Proctoring monitor module — handles webcam screenshots and suspicious event tracking.
 *
 * @module     quizaccess_tagproctoring/monitor
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define("quizaccess_tagproctoring/monitor", ["core/ajax", 'quizaccess_tagproctoring/strings', 'core/templates', 'core/notification',
    'quizaccess_tagproctoring/ai_extensions', 'quizaccess_tagproctoring/summary'],
function(Ajax, I18n, Templates, Notification, AiExtensions, Summary) {

    /**
     * Render the current overlay content, discarding superseded requests.
     * @param {string} name Template name.
     * @param {Object} context Template context.
     * @param {HTMLElement} target Target element.
     * @returns {Promise} Render completion.
     */
    function renderInto(name, context, target) {
        var revision = (target.renderRevision || 0) + 1;
        target.renderRevision = revision;
        return Templates.renderForPromise('quizaccess_tagproctoring/' + name, context).then(function(result) {
            if (target.renderRevision === revision) {
                Templates.replaceNodeContents(target, result.html, result.js);
            }
            return target.renderRevision === revision ? result : null;
        });
    }

    var screenshotInterval = null;
    var webcamStream = null;
    // Overlay strings loaded from Moodle lang on init.
    var OS = {};
    var liveVideo = null; // Persistent hidden video element for webcam frame capture
    var screenVideo = null; // Persistent hidden video element for screen-share frame capture
    var cfg = {};
    var statusBarWebcamDot = null;
    var statusBarScreenDot = null;

    // Face-turn / face-away detection.
    var faceDetectModel = null;
    var faceWorker = null; // Background worker running the face model off the page (null = runs on the page)
    var faceWorkerReply = null; // {resolve, reject, timer} of the face check waiting for the worker
    var faceFrameCanvas = null; // Canvas used to copy one webcam frame for the worker
    var faceMonitorStarted = false;
    var noFaceCount = 0; // Consecutive 3-s polls with no face in frame
    var lastNoFaceShot = 0; // Date.now() of last face-away screenshot
    var multiFaceCount = 0; // Consecutive 3-s polls with more than one face
    var faceRotation = 0; // Camera picture turned sideways: 0, 90 or 270 degrees (build 2026121218)
    var faceRotationCandidate = -1; // Direction a face was last found in when it was not found the current way
    var faceRotationHits = 0; // Checks in a row the face was found in that direction
    var faceTurnCanvas = null; // Canvas for a turned copy of the webcam frame (face checks on the page)
    var lastMultiFaceShot = 0; // Date.now() of last multiple-faces event
    var faceTurnCount = 0; // Consecutive 3-s polls with the head turned to the side
    var lastFaceTurnShot = 0; // Date.now() of last face-turn event
    // Build 2026121207: one look to the side is information only; a pattern is a violation.
    var faceTurnRunPolls = 0; // Polls in the current run of a turned head (not reset by the event cooldown)
    var faceTurnRunCounted = false; // The current run already counted as one turn
    var faceTurnLongLogged = false; // The current run already logged as a long turn
    var faceTurnTimes = []; // Date.now() of each counted turn inside the "repeat" window
    // Build 2026121207: no face on camera = the exam is covered until the student is back.
    var faceAwayOverlay = null;
    var faceAwaySince = 0; // Date.now() of the first check without a face in the current absence
    var periodicShots = 0; // Periodic webcam captures uploaded in this session

    // Cached last-good frame so screenshots succeed even when live videos are paused.
    var lastFrameCanvas = null;
    var lastEventShotSent = 0; // Time of the last event-triggered capture (periodic ones excluded)
    var T = {}; // Admin "Timings and limits" (cfg.timings), filled in init()
    var TIMING_DEFAULTS = {faceCheckInterval: 3, faceAwaySeconds: 9, faceTurnSeconds: 9, multipleFacesSeconds: 6,
        faceAlertCooldown: 30, devtoolsCheckInterval: 10, devtoolsSizeThreshold: 160, multipleScreenWait: 300, screenshotWidth: 960,
        webcamWidth: 480, screenshotQuality: 55, frameCacheMs: 2000, syncIntervalMs: 2000, eventShotGraceMs: 500,
        faceTurnLongSeconds: 30, faceTurnRepeatCount: 4, faceTurnRepeatMinutes: 5, secondFaceMinPercent: 50, aliveSeconds: 30};

    // Set to true while we are requesting our own screen share so detectScreenShare()
    // does not log it as a student-initiated share event.
    var ownScreenShareActive = false;
    var multiScreenOverlay = null;
    var multiScreenSince = 0;
    var sidePanelOverlay = null;
    var tabTrapAdded = false;

    // Set to true while the getDisplayMedia picker is open.
    // The picker causes fullscreen to exit and window to blur — both of which would
    // otherwise log spurious violations and show the overlay over the picker.
    var awaitingScreenShare = false;

    // Screenshot rate-limiting: enforce a minimum gap between uploads and prevent
    // concurrent requests. With 800+ simultaneous students this avoids server overload.
    var lastScreenshotSent = 0;
    var screenshotInFlight = false; // A periodic upload is running
    var evidenceQueue = []; // Frames of stored events waiting for the minimum gap
    var evidenceSending = false; // An event-evidence upload is running
    // Browser clock -> server clock (build 2026121208): learned from log_event answers, so each event and its
    // picture keep the moment they happened even when the server answers late. Null until the first answer.
    var serverOffsetMs = null;
    var bestSyncRtt = Infinity;

    /**
     * Detect the current browser name and version from the user-agent string.
     *
     * @returns {string} Browser name and version, e.g. "Chrome 124".
     */
    function detectBrowser() {
        var ua = navigator.userAgent;
        var m;
        if ((m = ua.match(/Edg\/(\d+)/))) {
            return 'Edge ' + m[1];
        }
        if ((m = ua.match(/OPR\/(\d+)/))) {
            return 'Opera ' + m[1];
        }
        if ((m = ua.match(/Firefox\/(\d+)/))) {
            return 'Firefox ' + m[1];
        }
        if ((m = ua.match(/Version\/(\d+).+Safari/))) {
            return 'Safari ' + m[1];
        }
        if ((m = ua.match(/Chrome\/(\d+)/))) {
            return 'Chrome ' + m[1];
        }
        return I18n.get('ui_unknown_browser');
    }

    /**
     * Detect the current operating system from the user-agent string.
     *
     * @returns {string} OS name, e.g. "Windows 11" or "macOS".
     */
    function detectOS() {
        var ua = navigator.userAgent;
        if (/Windows NT 10/.test(ua)) {
            return 'Windows 10/11';
        }
        if (/Windows NT 6\.3/.test(ua)) {
            return 'Windows 8.1';
        }
        if (/Windows/.test(ua)) {
            return 'Windows';
        }
        if (/Mac OS X/.test(ua)) {
            return 'macOS';
        }
        if (/Linux/.test(ua)) {
            return 'Linux';
        }
        if (/Android/.test(ua)) {
            return 'Android';
        }
        if (/iPhone|iPad/.test(ua)) {
            return 'iOS';
        }
        return I18n.get('ui_unknown_os');
    }

    /**
     * Log a proctoring event via the Moodle external API.
     *
     * @param {string} eventtype Short event-type token.
     * @param {string} detail    Optional detail string.
     */
    function logEvent(eventtype, detail) {
        var sentAt = Date.now();
        return Ajax.call([{
            methodname: "quizaccess_tagproctoring_log_event",
            args: {
                cmid:      cfg.cmid,
                attemptid: cfg.attemptid,
                eventtype: eventtype,
                detail:    detail || "",
                eventtime: serverNow()
            }
        }])[0].then(function(r) {
            noteServerTime(r, sentAt);
            return r;
        });
    }

    /**
     * Now on the server clock, in seconds; 0 while the clock difference is not known yet (the server
     * then uses its own time).
     *
     * @returns {number}
     */
    function serverNow() {
        return serverOffsetMs === null ? 0 : Math.round((Date.now() + serverOffsetMs) / 1000);
    }

    /**
     * Learn the difference between the browser clock and the server clock from a log_event answer.
     * The fastest answer so far wins: its middle is the closest to the moment the server read its clock.
     *
     * @param {Object} r      Answer of log_event (servertime in milliseconds).
     * @param {number} sentAt Date.now() when the call was sent.
     */
    function noteServerTime(r, sentAt) {
        if (!r || !r.servertime) {
            return;
        }
        var now = Date.now();
        var rtt = now - sentAt;
        if (rtt < bestSyncRtt) {
            bestSyncRtt = rtt;
            serverOffsetMs = r.servertime - (sentAt + now) / 2;
        }
    }

    /**
     * Whether the server stored the event (log_event answers stored:false when the per-attempt
     * cap is reached or the same event repeats inside "Same event repeat window").
     *
     * @param {Object} r Response of the log_event web service.
     * @returns {boolean}
     */
    function eventStored(r) {
        return !!(r && r.stored === true);
    }

    /**
     * Log an event and take its evidence screenshot only if the server stored the event (not
     * refused by the per-attempt cap or the "Same event repeat window"), so the report never
     * shows a picture without its event.
     *
     * @param {string} eventtype Short event-type token (also the screenshot source).
     * @param {string} detail    Optional detail string.
     */
    function logEventWithEvidence(eventtype, detail) {
        // The frame is grabbed now, at the moment of the event; it is uploaded only once the
        // server confirms the event was stored.
        var frame = evidenceWanted(eventtype) ? grabFrame(eventtype) : null;
        logEvent(eventtype, detail).then(function(r) {
            if (frame && eventStored(r)) {
                queueEvidence(frame, eventtype);
            }
            return null;
        }).catch(function() {
            // The event call itself failed (network): keep the picture rather than lose the moment.
            if (frame) {
                queueEvidence(frame, eventtype);
            }
        });
    }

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
     * Dynamically load an external script while hiding RequireJS define
     * to prevent "Mismatched anonymous define()" errors from TF.js / BlazeFace.
     *
     * @param {string}   src      Script URL to load.
     * @param {Function} callback Called with no args on success, ("error") on failure.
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
     * Create a persistent 1-pixel hidden video element bound to the webcam stream.
     * Used for face-direction analysis and as fallback screenshot source.
     */
    function createLiveVideo() {
        if (liveVideo) {
            return;
        }
        var v = document.createElement('video');
        v.muted = true;
        v.playsInline = true;
        v.setAttribute('playsinline', '');
        v.style.cssText = 'position:fixed;width:1px;height:1px;top:-200px;left:-200px;' +
                          'opacity:0;pointer-events:none';
        v.srcObject = webcamStream;
        document.body.appendChild(v);
        v.play().catch(function() {
            // Nothing to do.
        });
        liveVideo = v;
    }

    /**
     * Show a blocking overlay when the student stops screen sharing mid-exam.
     * Logs the violation and gives them a button to restart sharing.
     */
    function showScreenShareStopOverlay() {
        var el = document.createElement('div');
        el.id = 'tagproctor-ss-stop-overlay';
        el.className = 'tagproctor-blocker tagproctor-blocker-row';
        el.style.cssText = [
            'position:fixed;top:0;left:0;right:0;bottom:0;z-index:10000;',
            'background:rgba(var(--tp-accent-dk-rgb),.97);font-family:sans-serif;'
        ].join('');
        document.body.appendChild(el);
        renderInto('monitor_sharestop', OS, el).then(function() {
            document.getElementById('tagproctor-ss-restart').addEventListener('click', function() {
                restartScreenShare(el);
            });
            return;
        }).catch(Notification.exception);
    }

    /**
     * Ask the student to share the screen again after sharing stopped.
     *
     * @param {HTMLElement} el The "screen sharing stopped" overlay.
     */
    function restartScreenShare(el) {
        el.style.display = 'none';
        ownScreenShareActive = true;
        awaitingScreenShare = true;
        navigator.mediaDevices.getDisplayMedia({
            video: {displaySurface: 'monitor'},
            audio: false
        }).then(function(stream) {
            ownScreenShareActive = false;
            awaitingScreenShare = false;
            if (el.parentNode) {
                el.parentNode.removeChild(el);
            }
            createScreenVideo(stream);
            // Full-screen changes are ignored while the share picker is open: check again now.
            document.dispatchEvent(new CustomEvent('tagproctoring:fsrecheck'));
            return;
        }).catch(function() {
            ownScreenShareActive = false;
            awaitingScreenShare = false;
            logEvent('screensharefailed', I18n.get('ui_student_failed_to_restart_screen_sharing'));
            el.style.display = 'flex'; // Show overlay again if they cancelled
        });
    }

    /**
     * Create a persistent 1-pixel hidden video element bound to the screen-share stream.
     * Used as the primary source for event-triggered screenshots.
     *
     * @param {MediaStream} stream Screen-share stream from getDisplayMedia.
     */
    function createScreenVideo(stream) {
        if (screenVideo) {
            return;
        }
        var v = document.createElement('video');
        v.muted = true;
        v.playsInline = true;
        v.setAttribute('playsinline', '');
        v.style.cssText = 'position:fixed;width:1px;height:1px;top:-200px;left:-200px;' +
                          'opacity:0;pointer-events:none';
        v.srcObject = stream;
        document.body.appendChild(v);
        v.play().catch(function() {
            // Nothing to do.
        });
        screenVideo = v;
        updateStatusScreen(true);

        // Detect when the student stops sharing (clicks "Stop sharing" in browser UI).
        stream.getTracks().forEach(function(track) {
            track.addEventListener('ended', function() {
                updateStatusScreen(false);
                if (screenVideo && screenVideo.parentNode) {
                    screenVideo.parentNode.removeChild(screenVideo);
                }
                screenVideo = null;
                // The shared screen is gone — keep a webcam frame of who is at the desk right now.
                logEventWithEvidence('screensharestop', I18n.get('ui_screen_share_stream_ended_during_exam'));
                showScreenShareStopOverlay();
            });
        });
    }

    /**
     * Update the module-level lastFrameCanvas with the latest decoded video frame.
     * Called every 2 s so captureScreenshot can use a cached frame when the live
     * videos are paused (e.g. the moment the window blurs on a tab switch).
     */
    function cacheLatestFrame() {
        var src = null;
        if (screenVideo && screenVideo.readyState >= 2 && screenVideo.videoWidth > 0) {
            src = screenVideo;
        } else if (liveVideo && liveVideo.readyState >= 2) {
            src = liveVideo;
        }
        if (!src) {
            return;
        }
        if (!lastFrameCanvas) {
            lastFrameCanvas = document.createElement('canvas');
        }
        var w = src.videoWidth || 320;
        var h = src.videoHeight || 240;
        var scale = Math.min(T.screenshotWidth / w, 1);
        lastFrameCanvas.width = Math.round(w * scale);
        lastFrameCanvas.height = Math.round(h * scale);
        lastFrameCanvas.getContext('2d').drawImage(src, 0, 0, lastFrameCanvas.width, lastFrameCanvas.height);
        lastFrameCanvas.tagCamera = (src === liveVideo);
    }

    /**
     * Draw the evidence frame for a trigger into a new canvas, at this very moment: the shared
     * screen for screen events, the webcam for face / periodic / share-stopped events, and the
     * last cached frame when both videos are paused (tab just hidden).
     *
     * @param {string} trigger Screenshot source: 'tabswitch', 'faceaway', 'periodic', etc.
     * @returns {HTMLCanvasElement|null} Null when nothing can be drawn yet.
     */
    function grabFrame(trigger) {
        var canvas = document.createElement('canvas');
        // Face events capture the webcam feed — invigilators need to see the student's face to
        // understand why the alert fired. All other events prefer the screen-share stream so the
        // invigilator can see what the student switched to.
        var wantWebcam = ['faceaway', 'multiplefaces', 'faceturn', 'faceturnrepeat', 'periodic',
            'screensharestop'].indexOf(trigger) !== -1;
        if (!wantWebcam && screenVideo && screenVideo.readyState >= 2 && screenVideo.videoWidth > 0) {
            var w = screenVideo.videoWidth;
            var h = screenVideo.videoHeight;
            // Scale down to the admin "Screen capture width" — smaller reduces storage and I/O.
            var scale = Math.min(T.screenshotWidth / w, 1);
            canvas.width = Math.round(w * scale);
            canvas.height = Math.round(h * scale);
            canvas.getContext('2d').drawImage(screenVideo, 0, 0, canvas.width, canvas.height);
        } else if (liveVideo && liveVideo.readyState >= 2) {
            // Webcam frame — evidence of who is in front of the camera, and the fallback when
            // screen share is unavailable.
            // Full webcam size also when a screen event falls back to the webcam (screen sharing off):
            // the picture is marked so the report calls it a webcam photo, not a screenshot.
            canvas.width = T.webcamWidth;
            canvas.tagCamera = true;
            canvas.height = Math.round(canvas.width * 3 / 4);
            canvas.getContext('2d').drawImage(liveVideo, 0, 0, canvas.width, canvas.height);
        } else if (lastFrameCanvas && lastFrameCanvas.width > 0) {
            // Both live videos are paused — copy the last cached frame (the cache keeps changing).
            canvas.width = lastFrameCanvas.width;
            canvas.height = lastFrameCanvas.height;
            canvas.getContext('2d').drawImage(lastFrameCanvas, 0, 0);
            canvas.tagCamera = !!lastFrameCanvas.tagCamera;
        } else {
            return null;
        }
        canvas.tagTime = serverNow();
        return canvas;
    }

    /**
     * Upload a frame as JPEG to screenshot_upload.php.
     *
     * @param {HTMLCanvasElement} canvas  Frame to send.
     * @param {string}            trigger Screenshot source.
     * @param {Function}          done    Called once the request has finished (success or not).
     */
    function uploadFrame(canvas, trigger, done) {
        canvas.toBlob(function(blob) {
            if (!blob) {
                done();
                return;
            }
            var fd = new FormData();
            fd.append('screenshot', blob, 'shot.jpg');
            fd.append('cmid', cfg.cmid);
            fd.append('attemptid', cfg.attemptid);
            fd.append('sesskey', M.cfg.sesskey);
            fd.append('source', trigger || 'screen');
            if (canvas.tagCamera) {
                fd.append('camera', 1);
            }
            if (canvas.tagTime) {
                fd.append('eventtime', canvas.tagTime);
            }
            fetch(M.cfg.wwwroot + '/mod/quiz/accessrule/tagproctoring/screenshot_upload.php', {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            }).then(function() {
                setTimeout(done, 0);
                return null;
            }).catch(function() {
                setTimeout(done, 0);
            });
        }, 'image/jpeg', T.screenshotQuality / 100);
    }

    /**
     * Admin "Minimum seconds between screenshots", in milliseconds.
     *
     * @returns {number}
     */
    function minGapMs() {
        return (parseInt(cfg.screenshotMinGap, 10) || 2) * 1000;
    }

    /**
     * Queue the evidence frame of a stored event. Frames are sent one at a time, at least the
     * admin minimum gap after the previous event capture (+0.5 s so the server's whole-second
     * check agrees): the gap paces the uploads instead of dropping them, so every stored event
     * keeps its picture even when two events fire within a second (right click, then copy).
     *
     * @param {HTMLCanvasElement} canvas  Frame grabbed at event time.
     * @param {string}            trigger Event type, also the screenshot source.
     */
    function queueEvidence(canvas, trigger) {
        evidenceQueue.push({canvas: canvas, trigger: trigger});
        pumpEvidenceQueue();
    }

    /**
     * Send the next queued evidence frame when the gap allows.
     */
    function pumpEvidenceQueue() {
        if (evidenceSending || !evidenceQueue.length) {
            return;
        }
        var wait = lastEventShotSent ? (lastEventShotSent + minGapMs() + T.eventShotGraceMs - Date.now()) : 0;
        if (wait > 0) {
            setTimeout(pumpEvidenceQueue, wait);
            return;
        }
        evidenceSending = true;
        var item = evidenceQueue.shift();
        uploadFrame(item.canvas, item.trigger, function() {
            lastEventShotSent = Date.now();
            lastScreenshotSent = lastEventShotSent;
            evidenceSending = false;
            pumpEvidenceQueue();
        });
    }

    /**
     * Periodic capture ("Screenshot interval"): take and upload a webcam frame now, unless a
     * capture is in flight or the last capture of any kind is closer than the minimum gap
     * (a periodic frame is a timeline sample, so skipping one is fine).
     *
     * @returns {boolean} True when a frame was captured and the upload started.
     */
    function capturePeriodic() {
        if (!cfg.enablescreenshots) {
            return false;
        }
        if (screenshotInFlight || evidenceSending ||
                (Date.now() - Math.max(lastScreenshotSent, lastEventShotSent)) < minGapMs()) {
            return false;
        }
        var canvas = grabFrame('periodic');
        if (!canvas) {
            return false;
        }
        screenshotInFlight = true;
        uploadFrame(canvas, 'periodic', function() {
            lastScreenshotSent = Date.now();
            screenshotInFlight = false;
            periodicShots++;
        });
        return true;
    }

    /**
     * Whether the admin ticked this event under "Screenshot on these events".
     *
     * @param {string} eventtype Event type.
     * @returns {boolean}
     */
    function evidenceWanted(eventtype) {
        return !!cfg.enablescreenshots && (cfg.screenshotEvents || []).indexOf(eventtype) !== -1;
    }

    /**
     * Screen evidence for the "second screen" event. The overlay appears at session start,
     * before the student has shared the screen, so wait for the screen-share stream (every
     * 2 s, up to "Second-screen capture wait") and capture the shared monitor; if it never comes, fall back to
     * whatever grabFrame() can get (webcam). The event itself is already stored.
     *
     * @param {number} [left] Remaining attempts.
     */
    function captureMultipleScreensEvidence(left) {
        if (!evidenceWanted('multiplescreen')) {
            return;
        }
        var remaining = (left === undefined) ? Math.ceil(T.multipleScreenWait / 2) : left;
        var screenReady = screenVideo && screenVideo.readyState >= 2 && screenVideo.videoWidth > 0;
        var frame = (screenReady || remaining <= 0) ? grabFrame('multiplescreen') : null;
        if (frame) {
            queueEvidence(frame, 'multiplescreen');
            return;
        }
        if (remaining <= 0 && !screenReady) {
            return;
        }
        setTimeout(function() {
            captureMultipleScreensEvidence(remaining - 1);
        }, 2000);
    }

    /**
     * Code of the background worker that loads TF.js + BlazeFace and checks the faces off the page's main thread.
     * 1.0.24 build 2026121206: loading TF.js and the first face check on the page froze the exam page for 0.6-5 s,
     * 6-10 s after it opened (Exam Telemetry on live, 12 Dec 2026). The worker gets one webcam frame (ImageData) at
     * a time and sends back only the face landmarks. A first check on an empty frame at load time prepares the model.
     */
    var FACE_WORKER_CODE = [
        'var model = null;',
        'function fail(err) { self.postMessage({type: "error", message: String(err)}); }',
        'self.onmessage = function(e) {',
        '  var m = e.data || {};',
        '  if (m.type === "init") {',
        '    try { importScripts(m.tf, m.face); } catch (err) { fail(err); return; }',
        '    var gl = typeof OffscreenCanvas !== "undefined" ? tf.setBackend("webgl") : Promise.resolve(false);',
        '    gl.catch(function() { return false; }).then(function(ok) {',
        '      return ok ? true : tf.setBackend("cpu");',
        '    }).then(function() { return blazeface.load(); }).then(function(md) {',
        '      model = md;',
        '      return model.estimateFaces(new ImageData(m.w, m.h), false);',
        '    }).then(function() {',
        '      self.postMessage({type: "ready", backend: tf.getBackend()});',
        '    }).catch(fail);',
        '  } else if (m.type === "frame" && model) {',
        '    model.estimateFaces(m.frame, false).then(function(faces) {',
        '      self.postMessage({type: "faces", faces: (faces || []).map(function(f) {',
        '        return {landmarks: f.landmarks, topLeft: f.topLeft, bottomRight: f.bottomRight};',
        '      })});',
        '    }).catch(function(err) { self.postMessage({type: "faces", error: String(err)}); });',
        '  }',
        '};'
    ].join('\n');

    /**
     * Absolute URL (a worker made from a Blob cannot resolve relative URLs).
     *
     * @param {string} src URL, absolute or relative to the page.
     * @returns {string} Absolute URL.
     */
    function absoluteUrl(src) {
        try {
            return new URL(src, window.location.href).href;
        } catch (e) {
            return src;
        }
    }

    /**
     * Answer the face check waiting for the worker (faces) or fail it (null).
     *
     * @param {Array|null} faces Faces from the worker, null when the check failed.
     */
    function answerFaceCheck(faces) {
        var w = faceWorkerReply;
        faceWorkerReply = null;
        if (!w) {
            return;
        }
        clearTimeout(w.timer);
        if (faces) {
            w.resolve(faces);
        } else {
            w.reject(new Error('face check failed'));
        }
    }

    /**
     * Start the face model in a background worker. When the browser cannot run it there (no worker, blocked, or
     * the model failed to load), fall back to loading it on the page as before.
     *
     * @param {string} tfUrl TF.js URL.
     * @param {string} faceUrl BlazeFace URL.
     * @param {Function} fallback Loads the model on the page.
     */
    function startFaceWorker(tfUrl, faceUrl, fallback) {
        var w = null;
        var url = '';
        var done = false;
        var giveUp = function() {
            if (done) {
                return;
            }
            done = true;
            if (w) {
                w.terminate();
            }
            if (url) {
                URL.revokeObjectURL(url);
            }
            faceWorker = null;
            window.tagproctoringFaceWorker = false;
            answerFaceCheck(null);
            fallback();
        };
        try {
            url = URL.createObjectURL(new Blob([FACE_WORKER_CODE], {type: 'text/javascript'}));
            w = new Worker(url);
        } catch (e) {
            giveUp();
            return;
        }
        w.onerror = giveUp;
        w.onmessage = function(e) {
            var m = e.data || {};
            if (m.type === 'ready') {
                faceWorker = w;
                window.tagproctoringFaceWorker = m.backend || true;
                startFaceMonitor();
            } else if (m.type === 'error') {
                giveUp();
            } else if (m.type === 'faces') {
                answerFaceCheck(m.error ? null : (m.faces || []));
            }
        };
        w.postMessage({type: 'init', tf: absoluteUrl(tfUrl), face: absoluteUrl(faceUrl), w: 320, h: 240});
    }

    /**
     * Check the faces in the current webcam frame: in the background worker when it runs, else on the page.
     *
     * @param {number} deg Degrees the frame is turned (0, 90 or 270).
     * @returns {Promise} Resolves with the faces (each with landmarks).
     */
    function detectFaces(deg) {
        if (!faceWorker) {
            if (!deg) {
                return faceDetectModel.estimateFaces(liveVideo, false);
            }
            if (!faceTurnCanvas) {
                faceTurnCanvas = document.createElement('canvas');
            }
            return faceDetectModel.estimateFaces(drawTurnedFrame(faceTurnCanvas, deg), false);
        }
        // Inside the promise, so an error while copying the frame fails this check instead of stopping the checks.
        return new Promise(function(resolve, reject) {
            if (!faceFrameCanvas) {
                faceFrameCanvas = document.createElement('canvas');
            }
            var c = drawTurnedFrame(faceFrameCanvas, deg);
            var frame = c.getContext('2d', {willReadFrequently: true}).getImageData(0, 0, c.width, c.height);
            answerFaceCheck(null);
            faceWorkerReply = {resolve: resolve, reject: reject, timer: setTimeout(function() {
                answerFaceCheck(null);
            }, 20000)};
            faceWorker.postMessage({type: 'frame', frame: frame}, [frame.data.buffer]);
        });
    }

    /**
     * Copy the current webcam frame onto a canvas, turned by the given degrees (0, 90 or 270).
     *
     * @param {HTMLCanvasElement} canvas Work canvas.
     * @param {number} deg Degrees.
     * @returns {HTMLCanvasElement}
     */
    function drawTurnedFrame(canvas, deg) {
        var w = liveVideo.videoWidth || 320;
        var h = liveVideo.videoHeight || 240;
        var side = deg === 90 || deg === 270;
        var cw = side ? h : w;
        var ch = side ? w : h;
        if (canvas.width !== cw || canvas.height !== ch) {
            canvas.width = cw;
            canvas.height = ch;
        }
        var ctx = canvas.getContext('2d', {willReadFrequently: true});
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        if (deg) {
            ctx.translate(cw / 2, ch / 2);
            ctx.rotate(deg * Math.PI / 180);
            ctx.drawImage(liveVideo, -w / 2, -h / 2, w, h);
            ctx.setTransform(1, 0, 0, 1, 0, 0);
        } else {
            ctx.drawImage(liveVideo, 0, 0, w, h);
        }
        return canvas;
    }

    /**
     * Faces in the current webcam frame, looked at the way the camera picture is turned (build 2026121218). When no
     * face is found, the picture is also tried turned the other ways (a camera that sends a sideways picture: live
     * attempt 283052). A face found that way counts, and after two checks in a row the checks keep that direction.
     *
     * @returns {Promise} Resolves with the faces.
     */
    function findFaces() {
        return detectFaces(faceRotation).then(function(faces) {
            if (faces && faces.length) {
                faceRotationCandidate = -1;
                faceRotationHits = 0;
                return faces;
            }
            return findTurnedFaces([0, 90, 270].filter(function(deg) {
                return deg !== faceRotation;
            }), faces);
        });
    }

    /**
     * Try the picture turned each way in the list until a face is found.
     *
     * @param {number[]} list Degrees still to try.
     * @param {Array} none What to answer when no face is found.
     * @returns {Promise} Resolves with the faces.
     */
    function findTurnedFaces(list, none) {
        if (!list.length) {
            faceRotationCandidate = -1;
            faceRotationHits = 0;
            return Promise.resolve(none);
        }
        var deg = list[0];
        return detectFaces(deg).then(function(faces) {
            if (!faces || !faces.length) {
                return findTurnedFaces(list.slice(1), none);
            }
            faceRotationHits = deg === faceRotationCandidate ? faceRotationHits + 1 : 1;
            faceRotationCandidate = deg;
            if (faceRotationHits >= 2) {
                faceRotation = deg;
                faceRotationCandidate = -1;
                faceRotationHits = 0;
            }
            return faces;
        });
    }

    /**
     * Faces that count as a person (build 2026121218): a face much smaller than the largest one (a photo or a
     * poster behind the student, a face on a screen) is not counted. Admin "Second face minimum size" (% of the
     * width of the largest face; 0 = every face counts).
     *
     * @param {Array} faces Faces of one check.
     * @returns {number}
     */
    function countRealFaces(faces) {
        var widths = faces.map(function(f) {
            return (f.topLeft && f.bottomRight) ? Math.abs(f.bottomRight[0] - f.topLeft[0]) : 0;
        });
        var biggest = Math.max.apply(null, widths);
        if (!T.secondFaceMinPercent || !biggest) {
            return faces.length;
        }
        return widths.filter(function(w) {
            return w >= biggest * T.secondFaceMinPercent / 100;
        }).length;
    }

    /**
     * Alive signal (build 2026121218): tell the server the monitor is running, with the camera and the screen share
     * on or off. Never an event; the report shows the minutes of the attempt that were watched.
     */
    function sendAlive() {
        var cam = liveVideo && liveVideo.readyState >= 2 ? 1 : 0;
        var screen = screenVideo && screenVideo.readyState >= 2 && screenVideo.videoWidth > 0 ? 1 : 0;
        logEvent('alive', JSON.stringify({c: cam, s: screen})).catch(function() {
            // A lost signal shows as a gap in the report.
        });
    }

    /**
     * Load TF.js + BlazeFace in the background and start periodic face-direction checks.
     * If the student's face turns significantly, log an event and capture a screenshot.
     */
    function loadFaceDetection() {
        /**
         * Load the face model and start face monitoring (optional: ignored if it fails).
         */
        function loadFaceDetectModel() {
            window.blazeface.load().then(function(model) {
                faceDetectModel = model;
                startFaceMonitor();
                return;
            }).catch(function() {
                // Face monitoring is optional.
            });
        }

        var TFJS = (cfg && cfg.vendorBase)
            ? cfg.vendorBase + '/js/tf.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow/tfjs@4.11.0/dist/tf.min.js';
        var FACE = (cfg && cfg.vendorBase)
            ? cfg.vendorBase + '/js/blazeface.min.js'
            : 'https://cdn.jsdelivr.net/npm/@tensorflow-models/blazeface@0.0.7/dist/blazeface.min.js';

        /**
         * Old way, on the page itself (browsers without workers).
         */
        function loadOnPage() {
            loadScript(TFJS, function(err) {
                if (err || !window.tf) {
                    return;
                }
                loadScript(FACE, function(e2) {
                    if (e2 || !window.blazeface) {
                        return;
                    }
                    loadFaceDetectModel();
                });
            });
        }

        if (window.Worker && window.Blob && window.URL && URL.createObjectURL) {
            startFaceWorker(TFJS, FACE, loadOnPage);
        } else {
            loadOnPage();
        }
    }

    /**
     * Poll the webcam every 3 s for face direction.
     * Captures a screenshot (max once per 30 s) when the nose-to-eye ratio
     * indicates the student is looking significantly to the side.
     */
    function startFaceMonitor() {
        // Only one timer, also when the worker fails later and the model is then loaded on the page.
        if (faceMonitorStarted) {
            return;
        }
        faceMonitorStarted = true;
        // Turns already counted on the earlier pages of this attempt (build 2026121208).
        loadFaceTurnTimes();
        // Never start a check while the previous one is still running (slow computers).
        var faceCheckBusy = false;
        setInterval(function() {
            if (faceCheckBusy || (!faceDetectModel && !faceWorker) || !liveVideo || liveVideo.readyState < 2) {
                // No camera picture or no face model: the exam is never left covered by the face block.
                if (!faceCheckBusy) {
                    noFaceCount = 0;
                    hideFaceAwayOverlay(false);
                }
                return;
            }
            faceCheckBusy = true;
            findFaces().then(function(faces) {
                faceCheckBusy = false;
                // Count of finished checks and faces in the last one, read by the QA robots.
                window.tagproctoringFaceChecks = (window.tagproctoringFaceChecks || 0) + 1;
                window.tagproctoringFacesSeen = faces ? faces.length : 0;
                // No face in frame: the student left the camera. After "Face away seconds" of checks in a
                // row without a face the exam is covered until the face is back (build 2026121207), and a
                // "faceaway" event with a webcam photo is logged (at most once per "Face alert cooldown").
                if (!faces || faces.length === 0) {
                    if (noFaceCount === 0) {
                        faceAwaySince = Date.now();
                    }
                    noFaceCount++;
                    endFaceTurnRun();
                    if (noFaceCount >= polls(T.faceAwaySeconds) && !faceAwayOverlay) {
                        showFaceAwayOverlay();
                        var nowAway = Date.now();
                        if (nowAway - lastNoFaceShot > T.faceAlertCooldown * 1000) {
                            lastNoFaceShot = nowAway;
                            logEventWithEvidence('faceaway', I18n.get('ui_face_not_visible_for_seconds', T.faceAwaySeconds));
                        }
                    }
                    return;
                }

                noFaceCount = 0; // Reset when face is visible again
                hideFaceAwayOverlay(true);

                var people = countRealFaces(faces);
                if (people > 1) {
                    // A second person in frame: flag after "Second person seconds", at most once
                    // per "Face alert cooldown", with a webcam screenshot as evidence.
                    multiFaceCount++;
                    if (multiFaceCount >= polls(T.multipleFacesSeconds) &&
                            Date.now() - lastMultiFaceShot > T.faceAlertCooldown * 1000) {
                        lastMultiFaceShot = Date.now();
                        multiFaceCount = 0;
                        logEventWithEvidence('multiplefaces', I18n.get('ui_faces_visible_in_the_camera', people));
                    }
                    return;
                }
                multiFaceCount = 0;
                var lm = faces[0].landmarks;
                if (!lm || lm.length < 3) {
                    return;
                }
                // Head turned clearly to one side: the nose offset from the eye midpoint, relative to
                // the eye distance, stays above the admin "Face-turn sensitivity" for "Face turn seconds".
                // BlazeFace landmarks: [rightEye, leftEye, nose, mouth, rightEar, leftEar].
                var eyeMidX = (lm[0][0] + lm[1][0]) / 2;
                var eyeDist = Math.abs(lm[1][0] - lm[0][0]) || 1;
                var turnRatio = Math.abs(lm[2][0] - eyeMidX) / eyeDist;
                var turnValue = Number(cfg.faceTurnSensitivity);
                var turnThreshold = Number.isFinite(turnValue) && turnValue > 0 ? turnValue : 0.3;
                if (turnRatio > turnThreshold) {
                    // One look to the side ("faceturn") is information only: students look around while
                    // they think. A pattern is a violation (build 2026121207), see noteFaceTurnRun().
                    faceTurnCount++;
                    faceTurnRunPolls++;
                    if (faceTurnCount >= polls(T.faceTurnSeconds) &&
                            Date.now() - lastFaceTurnShot > T.faceAlertCooldown * 1000) {
                        lastFaceTurnShot = Date.now();
                        faceTurnCount = 0;
                        logEventWithEvidence('faceturn', I18n.get('ui_face_turned_away_for_seconds', T.faceTurnSeconds));
                    }
                    noteFaceTurnRun();
                } else {
                    faceTurnCount = 0;
                    endFaceTurnRun();
                }
                return;
            }).catch(function() {
                faceCheckBusy = false;
                // The face model failed: never leave the exam covered because of it.
                noFaceCount = 0;
                hideFaceAwayOverlay(false);
            });
        }, T.faceCheckInterval * 1000);
    }

    /**
     * Turned-head pattern (build 2026121207): a violation "faceturnrepeat" with a webcam photo when the head
     * stays turned for "Face turned too long" seconds without a break, or turns away "Face turns before a
     * violation" times within "Face turns window" minutes. Each run of a turned head counts once.
     */
    function noteFaceTurnRun() {
        if (!faceTurnRunCounted && faceTurnRunPolls >= polls(T.faceTurnSeconds)) {
            faceTurnRunCounted = true;
            var now = Date.now();
            var windowMs = T.faceTurnRepeatMinutes * 60000;
            faceTurnTimes = faceTurnTimes.filter(function(t) {
                return now - t < windowMs;
            });
            faceTurnTimes.push(now);
            if (T.faceTurnRepeatCount > 0 && faceTurnTimes.length >= T.faceTurnRepeatCount) {
                faceTurnTimes = [];
                logEventWithEvidence('faceturnrepeat', I18n.get('ui_face_turned_repeatedly',
                    {count: T.faceTurnRepeatCount, minutes: T.faceTurnRepeatMinutes}));
            }
            saveFaceTurnTimes();
        }
        if (!faceTurnLongLogged && T.faceTurnLongSeconds > 0 && faceTurnRunPolls >= polls(T.faceTurnLongSeconds)) {
            faceTurnLongLogged = true;
            faceTurnTimes = [];
            saveFaceTurnTimes();
            logEventWithEvidence('faceturnrepeat', I18n.get('ui_face_turned_long', T.faceTurnLongSeconds));
        }
    }

    /**
     * Key of this attempt's turn times in the tab's session storage.
     *
     * @returns {string}
     */
    function faceTurnKey() {
        return 'tagproctoring_faceturns_' + cfg.attemptid;
    }

    /**
     * Read the turns counted on earlier pages of this attempt (each quiz page is a new page load).
     */
    function loadFaceTurnTimes() {
        try {
            var saved = JSON.parse(window.sessionStorage.getItem(faceTurnKey()) || '[]');
            faceTurnTimes = Array.isArray(saved) ? saved.filter(function(t) {
                return typeof t === 'number';
            }) : [];
        } catch (e) {
            faceTurnTimes = [];
        }
    }

    /**
     * Keep the counted turns for the next page of this attempt.
     */
    function saveFaceTurnTimes() {
        try {
            window.sessionStorage.setItem(faceTurnKey(), JSON.stringify(faceTurnTimes));
        } catch (e) {
            // Storage blocked or full: the count then starts again on the next page.
        }
    }

    /**
     * The head is straight again (or no face is seen): the next turn is a new run.
     */
    function endFaceTurnRun() {
        faceTurnRunPolls = 0;
        faceTurnRunCounted = false;
        faceTurnLongLogged = false;
    }

    /**
     * Cover the exam while no face is seen on the camera (build 2026121207). Same look and lock as the
     * side-panel block; it closes by itself when the face is back (see hideFaceAwayOverlay()).
     */
    function showFaceAwayOverlay() {
        var overlay = document.createElement('div');
        overlay.id = 'tagproctor-face-overlay';
        overlay.className = 'tagproctor-blocker';
        // Under the full-screen panel (999999), so "Return to Full Screen" stays on top and clickable.
        overlay.style.cssText = [
            'position:fixed;inset:0;z-index:999997',
            'background:rgba(var(--tp-accent-dk-rgb),.97)',
            'color:#fff',
            'font-family:sans-serif',
            'text-align:center',
            'padding:32px'
        ].join(';');
        renderInto('monitor_message', {
            title: I18n.get('ui_face_away_title'),
            message: I18n.get('ui_face_away_message'),
            subtitle: I18n.get('ui_face_away_subtitle')
        }, overlay).catch(Notification.exception);
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.tabIndex = -1;
        faceAwayOverlay = overlay;
        document.body.appendChild(overlay);
        setPageInert(true);
        overlay.focus();
    }

    /**
     * Remove the face block, if it is shown.
     *
     * @param {boolean} faceSeen True when the face is back on the camera: the time away is logged for the
     *     reviewer as "faceback" (information only, no points).
     */
    function hideFaceAwayOverlay(faceSeen) {
        if (!faceAwayOverlay) {
            return;
        }
        faceAwayOverlay.remove();
        faceAwayOverlay = null;
        releasePageIfFree();
        if (faceSeen) {
            var secondsAway = Math.max(1, Math.round((Date.now() - faceAwaySince) / 1000));
            logEvent('faceback', 'away=' + secondsAway);
        }
    }

    /**
     * Unlock the exam page when no block (second screen, side panel, no face) is shown any more.
     */
    function releasePageIfFree() {
        if (!multiScreenOverlay && !sidePanelOverlay && !faceAwayOverlay) {
            setPageInert(false);
        }
    }

    /**
     * Number of consecutive face-check polls that cover the given number of seconds.
     *
     * @param {number} seconds Admin setting in seconds.
     * @returns {number} Polls, at least 1.
     */
    function polls(seconds) {
        return Math.max(1, Math.round(seconds / T.faceCheckInterval));
    }

    /**
     * Zero-pad a number to two digits for the session timer display.
     *
     * @param {number} n Number to pad.
     * @returns {string} Two-digit string.
     */
    function pad(n) {
        return (n < 10 ? '0' : '') + n;
    }

    /**
     * Inject a fixed status bar at the top of the quiz page showing live monitoring status.
     * Creates webcam and screen-share indicators and starts an elapsed-time counter.
     */
    function createStatusBar() {
        var style = document.createElement('style');
        style.textContent = [
            '#tagproctor-statusbar{',
            'position:fixed;top:0;left:0;right:0;height:44px;z-index:9998;',
            'background:rgba(var(--tp-accent-rgb),.97);backdrop-filter:blur(12px);',
            'border-bottom:2px solid var(--tp-accent-lt);',
            'display:flex;align-items:center;justify-content:space-between;',
            'padding:0 20px;font-family:sans-serif;font-size:13px;color:#c3cde0;',
            'box-shadow:0 2px 16px rgba(0,0,0,.5)}',
            '#tagproctor-statusbar .tp-sb-left{display:flex;align-items:center;gap:6px;',
            'font-size:13px;font-weight:700;color:#e2e8f0;letter-spacing:.01em}',
            '#tagproctor-statusbar .tp-sb-indicators{display:flex;align-items:center;gap:20px}',
            '#tagproctor-statusbar .tp-sb-item{display:flex;align-items:center;gap:6px}',
            '#tagproctor-statusbar .tp-sb-dot{width:8px;height:8px;border-radius:50%;',
            'background:#6b7280;flex-shrink:0}',
            '#tagproctor-statusbar .tp-sb-dot.active{background:var(--tp-accent-lt);',
            'animation:tp-sb-pulse 2s ease-in-out infinite}',
            '@keyframes tp-sb-pulse{0%,100%{box-shadow:0 0 0 0 rgba(var(--tp-accent-lt-rgb),.5)}',
            '50%{box-shadow:0 0 0 4px rgba(var(--tp-accent-lt-rgb),0)}}',
            '#tagproctor-statusbar .tp-sb-timer{font-size:13px;color:#c3cde0;',
            'font-variant-numeric:tabular-nums}',
            // Moodle dialogs (for example "Submit all and finish") open below the bar, not under it.
            'body .modal{top:44px;height:calc(100% - 44px)}'
        ].join('');
        document.head.appendChild(style);

        var bar = document.createElement('div');
        bar.id = 'tagproctor-statusbar';
        document.body.appendChild(bar);
        renderInto('monitor_status', {}, bar).then(function() {
        document.body.style.paddingTop = '44px';

        statusBarWebcamDot = document.getElementById('tp-sb-dot-cam');
        statusBarScreenDot = document.getElementById('tp-sb-dot-scr');

        var startTime = Date.now();
        var timerEl = document.getElementById('tp-sb-timer');
        setInterval(function() {
            var elapsed = Math.floor((Date.now() - startTime) / 1000);
            var h = Math.floor(elapsed / 3600);
            var m = Math.floor((elapsed % 3600) / 60);
            var s = elapsed % 60;
            var display = (h > 0 ? pad(h) + ':' : '') + pad(m) + ':' + pad(s);
            if (timerEl) {
                timerEl.textContent = display;
            }
        }, 1000);
        updateStatusWebcam(!!webcamStream);
        updateStatusScreen(!!screenVideo);
            return;
        }).catch(Notification.exception);
    }

    /**
     * Update the webcam status indicator in the top bar.
     *
     * @param {boolean} active True if webcam stream is live.
     */
    function updateStatusWebcam(active) {
        if (!statusBarWebcamDot) {
            return;
        }
        var lbl = document.getElementById('tp-sb-lbl-cam');
        if (active) {
            statusBarWebcamDot.className = 'tp-sb-dot active';
            if (lbl) {
                lbl.style.color = '#e2e8f0'; lbl.textContent = I18n.get('ui_webcam_active');
            }
        } else {
            statusBarWebcamDot.className = 'tp-sb-dot';
            if (lbl) {
                lbl.style.color = '#fcd34d'; lbl.textContent = I18n.get('ui_webcam_inactive');
            }
        }
    }

    /**
     * Update the screen-share status indicator in the top bar.
     *
     * @param {boolean} active True if screen-share stream is live.
     */
    function updateStatusScreen(active) {
        if (!statusBarScreenDot) {
            return;
        }
        var lbl = document.getElementById('tp-sb-lbl-scr');
        if (active) {
            statusBarScreenDot.className = 'tp-sb-dot active';
            if (lbl) {
                lbl.style.color = '#e2e8f0'; lbl.textContent = I18n.get('ui_screen_shared');
            }
        } else {
            statusBarScreenDot.className = 'tp-sb-dot';
            if (lbl) {
                lbl.style.color = '#fcd34d'; lbl.textContent = I18n.get('ui_screen_share_stopped');
            }
        }
    }

    /**
     * Request webcam access, create the live video element, and load face detection.
     * Screenshots are event-triggered only — no periodic timer is set here.
     */
    function startWebcam() {
        navigator.mediaDevices.getUserMedia({video: {width: 320, height: 240}, audio: false})
            .then(function(stream) {
                webcamStream = stream;
                createLiveVideo();
                updateStatusWebcam(true);
                // Cache the latest video frame every 2 s so screenshots work
                // even if videos are momentarily paused on tab switch / window blur.
                setInterval(cacheLatestFrame, T.frameCacheMs);
                // Load face detection in the background — non-blocking.
                loadFaceDetection();
                return;
            })
            .catch(function() {
                logEvent('nocamera', I18n.get('ui_webcam_unavailable_during_attempt'));
            });
    }

    /**
     * Whether a second screen is currently attached (Window Management API).
     *
     * @returns {boolean} True when the browser reports an extended display.
     */
    function hasExtendedScreen() {
        return !!(window.screen && window.screen.isExtended === true);
    }

    /**
     * Block the attempt and log when the student uses multiple screens.
     *
     * The overlay closes by itself once the second screen is disconnected
     * (screen 'change' event, with a 2 s poll as fallback) and comes back if
     * a screen is attached later during the attempt.
     */
    function detectMultipleScreens() {
        if (!canDetectExtendedScreen()) {
            return;
        }
        var sync = function() {
            if (hasExtendedScreen()) {
                showMultipleScreensOverlay();
            } else if (multiScreenOverlay) {
                multiScreenOverlay.remove();
                multiScreenOverlay = null;
                releasePageIfFree();
                // Tell the reviewer the exam was blocked and for how long (information only, no points).
                var blocked = Math.max(1, Math.round((Date.now() - multiScreenSince) / 1000));
                logEvent('multiplescreenoff', 'blocked=' + blocked);
            }
        };
        sync();
        if (typeof window.screen.addEventListener === 'function') {
            window.screen.addEventListener('change', sync);
        }
        setInterval(sync, T.syncIntervalMs);
    }

    /**
     * Render the blocking overlay for multiple screens (once per detection).
     */
    function showMultipleScreensOverlay() {
        if (multiScreenOverlay) {
            return;
        }
        logEvent("multiplescreen", "window.screen.isExtended = true").then(function(r) {
            if (eventStored(r)) {
                captureMultipleScreensEvidence();
            }
            return null;
        }).catch(function() {
            return null;
        });

        var overlay = document.createElement('div');
        overlay.id = 'tagproctor-ms-overlay';
        overlay.className = 'tagproctor-blocker';
        overlay.style.cssText = [
            'position:fixed;inset:0;z-index:1000000',
            'background:rgba(var(--tp-accent-dk-rgb),.97)',
            'color:#fff',
            'font-family:sans-serif',
            'text-align:center',
            'padding:32px'
        ].join(';');
        renderInto('monitor_message', {
            title: I18n.get('monitor_multiple_title'),
            message: I18n.get('ui_a_second_screen_has_been_detected_you_must_disconnect_it_before_continuing'),
            subtitle: I18n.get('ui_once_disconnected_this_message_closes_and_you_can_continue')
        }, overlay).catch(Notification.exception);
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.tabIndex = -1;
        multiScreenOverlay = overlay;
        multiScreenSince = Date.now();
        document.body.appendChild(overlay);
        // The keyboard must not reach the exam behind the overlay (Tab, Enter, Space).
        setPageInert(true);
        overlay.focus();
    }

    /**
     * Make everything on the page except the second-monitor overlay unreachable (or reachable again).
     *
     * @param {boolean} on True to lock the page behind the overlay.
     */
    function setPageInert(on) {
        Array.prototype.forEach.call(document.body.children, function(el) {
            // The full-screen panel stays usable: its button is the way back to the exam.
            if (el === multiScreenOverlay || el === sidePanelOverlay || el === faceAwayOverlay ||
                    el.id === 'tagproctor-fs-overlay') {
                return;
            }
            if (on && !el.inert) {
                el.inert = true;
                el.setAttribute('data-tagproctor-inert', '1');
            } else if (!on && el.getAttribute('data-tagproctor-inert')) {
                el.inert = false;
                el.removeAttribute('data-tagproctor-inert');
            }
        });
        if (on && !tabTrapAdded) {
            // Tab would move the focus out of the locked page into the browser bar (= "left the exam window").
            tabTrapAdded = true;
            document.addEventListener('keydown', function(e) {
                var blocker = multiScreenOverlay || sidePanelOverlay || faceAwayOverlay;
                if (blocker && e.key === 'Tab') {
                    e.preventDefault();
                    blocker.focus();
                }
            }, true);
        }
        if (on && document.activeElement && document.activeElement !== document.body &&
                !(multiScreenOverlay && multiScreenOverlay.contains(document.activeElement)) &&
                !(sidePanelOverlay && sidePanelOverlay.contains(document.activeElement)) &&
                !(faceAwayOverlay && faceAwayOverlay.contains(document.activeElement))) {
            document.activeElement.blur();
        }
    }

    /**
     * Whether a side panel or side-docked developer tools take part of the full-screen exam page.
     *
     * In full screen the page should fill the screen. A browser side panel (Grammarly AI chat, Chrome's
     * own side panel, an assistant extension) or DevTools docked at the side leave it narrower. Page zoom
     * changes width and height together, so the page's width/height ratio is compared with the
     * screen's: more than 5% NARROWER = something is open next to the exam (1.0.24 build 2026121201).
     * A page that is only shorter (a browser bar at the top, the MacBook notch, DevTools at the bottom)
     * does not count: it made the page look 5.5% "wider" in the robots' browser and blocked the exam
     * (build 2026121202).
     *
     * @returns {boolean} True when a panel is open next to the exam in full screen.
     */
    function sidePanelOpen() {
        if (!inFullscreen() || !window.screen || !window.screen.width || !window.screen.height ||
                !window.innerWidth || !window.innerHeight) {
            return false;
        }
        var ratio = (window.innerWidth / window.innerHeight) / (window.screen.width / window.screen.height);
        return ratio < 0.95;
    }

    /**
     * Block the exam while a side panel or DevTools is open next to it in full screen.
     *
     * Same behaviour as the second-screen block: the page is covered and locked, a "devtools" event
     * with a screenshot is logged once each time the panel opens, and the block closes by itself when
     * the panel is closed (or full screen is left: the full-screen panel then takes over).
     * Two checks in a row are needed, so the short resize when entering full screen is not counted.
     */
    function detectSidePanel() {
        var seen = 0;
        var sync = function() {
            if (sidePanelOpen()) {
                seen++;
                if (seen >= 2 && !sidePanelOverlay) {
                    showSidePanelOverlay();
                }
            } else {
                seen = 0;
                if (sidePanelOverlay) {
                    sidePanelOverlay.remove();
                    sidePanelOverlay = null;
                    releasePageIfFree();
                }
            }
        };
        window.addEventListener('resize', function() {
            setTimeout(sync, 700);
        });
        setInterval(sync, 1000);
    }

    /**
     * Render the blocking screen for an open side panel and log it (once per opening).
     */
    function showSidePanelOverlay() {
        var detail = I18n.get('ui_side_panel_open_detail') + ' ' + window.innerWidth + 'x' + window.innerHeight +
            ' / ' + window.screen.width + 'x' + window.screen.height;
        logEventWithEvidence('devtools', detail);

        var overlay = document.createElement('div');
        overlay.id = 'tagproctor-sp-overlay';
        overlay.className = 'tagproctor-blocker';
        overlay.style.cssText = [
            'position:fixed;inset:0;z-index:1000000',
            'background:rgba(var(--tp-accent-dk-rgb),.97)',
            'color:#fff',
            'font-family:sans-serif',
            'text-align:center',
            'padding:32px'
        ].join(';');
        renderInto('monitor_message', {
            title: I18n.get('ui_side_panel_title'),
            message: I18n.get('ui_side_panel_message'),
            subtitle: I18n.get('ui_side_panel_subtitle')
        }, overlay).catch(Notification.exception);
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.tabIndex = -1;
        sidePanelOverlay = overlay;
        document.body.appendChild(overlay);
        setPageInert(true);
        overlay.focus();
    }

    /**
     * Patch getDisplayMedia to detect if the student initiates screen sharing.
     * Calls from our own enforceFullscreen handler are excluded via ownScreenShareActive.
     */
    function detectScreenShare() {
        if (navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia) {
            var original = navigator.mediaDevices.getDisplayMedia.bind(navigator.mediaDevices);
            navigator.mediaDevices.getDisplayMedia = function(constraints) {
                if (!ownScreenShareActive) {
                    logEvent("screenshare", I18n.get('ui_student_initiated_screen_share'));
                }
                return original(constraints);
            };
        }
    }

    // One departure from the exam = one violation. Switching to another tab in Chrome also takes the
    // focus away from the window and leaves full screen, so the browser reports up to three signals
    // within about a second. They are collected here and logged as ONE event of the most specific
    // type: tabswitch (page hidden), else windowblur (other window/app), else fullscreenexit.
    var pageUnloading = false;
    var away = {open: false, type: '', timer: null, signals: {}, closedType: '', closedAt: 0};
    var awayCounts = {tabswitch: 0, windowblur: 0, fullscreenexit: 0};
    // Build 2026121207: the full-screen panel names the real reason of the departure, with the same count
    // as the report. lastAway = the departure logged since full screen was last on; fsOverlayRefresh redraws
    // the panel once logAway() has decided the reason (about 1 s after the full-screen exit).
    var lastAway = null;
    var fsOverlayRefresh = null;

    /**
     * Note one away signal from the browser.
     * @param {string} signal 'hidden', 'blur' or 'fsexit'
     */
    function noteAway(signal) {
        if (pageUnloading || awaitingScreenShare) {
            return;
        }
        // Already counted, unless only full screen was left before and the student now leaves the page too.
        if (away.open && !(away.type === 'fullscreenexit' && signal !== 'fsexit')) {
            return;
        }
        // Chrome often reports the full-screen exit of a tab switch only when the student comes back
        // to the exam tab: that exit belongs to the departure just counted, not a new one.
        if (signal === 'fsexit' && away.closedType && away.closedType !== 'fullscreenexit' &&
                Date.now() - away.closedAt < 3000) {
            return;
        }
        away.signals[signal] = true;
        if (!away.timer) {
            away.timer = setTimeout(logAway, 1200);
        }
    }

    /**
     * Whether the exam page is in full screen now.
     * @returns {boolean}
     */
    function inFullscreen() {
        return !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement);
    }

    /**
     * Decide what the student did (by the page state now) and log it once.
     *
     * A click on Chrome's "sharing your screen" bar (a separate small browser window) takes the focus
     * away from the exam while the page stays visible and in full screen. So a focus loss with the page
     * visible and full screen kept gets a second look 1.5 s later (about 3 s after the click): focus back
     * by then = a brief click outside the exam, logged as "briefblur" for information only (no points).
     *
     * @param {boolean} secondLook True on the second look at a short focus loss.
     */
    function logAway(secondLook) {
        var signals = away.signals;
        away.timer = null;
        away.signals = {};
        if (pageUnloading || awaitingScreenShare) {
            return;
        }
        var type;
        if (document.hidden || signals.hidden) {
            type = 'tabswitch';
        } else if (!document.hasFocus() || signals.blur) {
            type = 'windowblur';
        } else if (signals.fsexit) {
            type = 'fullscreenexit';
        } else {
            if (secondLook === true) {
                logEvent('briefblur', I18n.get('ui_brief_blur_detail'));
            }
            return; // Focus came straight back (system dialog): nothing to record.
        }
        if (type === 'windowblur' && secondLook !== true && !signals.fsexit && inFullscreen()) {
            // Keep collecting signals (noteAway adds to them) and look again shortly.
            away.signals = signals;
            away.timer = setTimeout(function() {
                logAway(true);
            }, 1500);
            return;
        }
        away.open = true;
        away.type = type;
        awayCounts[type]++;
        var detail;
        if (type === 'tabswitch') {
            detail = I18n.get('ui_exam_page_was_hidden_count') + awayCounts.tabswitch;
        } else if (type === 'windowblur') {
            detail = I18n.get('ui_student_switched_away_from_the_exam_window');
        } else {
            detail = I18n.get('ui_student_exited_fullscreen_count') + awayCounts.fullscreenexit;
        }
        if (type !== 'fullscreenexit' && signals.fsexit) {
            detail += ' (' + I18n.get('ui_away_also_left_fullscreen') + ')';
        }
        logEventWithEvidence(type, detail);
        backAtExam();
        lastAway = {type: type, count: awayCounts[type]};
        if (fsOverlayRefresh) {
            fsOverlayRefresh();
        }
    }

    /** The student is back: the next departure is a new violation. */
    function backAtExam() {
        if (!away.open || document.hidden || !document.hasFocus()) {
            return;
        }
        var fs = !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement);
        // A full-screen-only incident ends when full screen is back; the others when the page is back.
        if (away.type !== 'fullscreenexit' || fs) {
            away.open = false;
            away.closedType = away.type;
            away.closedAt = Date.now();
            if (fs) {
                lastAway = null;
            }
        }
    }

    /**
     * Watch for the student leaving the exam page or window (one event per departure, see noteAway).
     */
    function detectTabSwitch() {
        // Set flag so blur during navigation (Finish attempt, etc.) is ignored.
        window.addEventListener('beforeunload', function() {
            pageUnloading = true;
        });
        window.addEventListener('focus', backAtExam);
        document.addEventListener('visibilitychange', backAtExam);
        document.addEventListener('fullscreenchange', backAtExam);
        document.addEventListener('webkitfullscreenchange', backAtExam);

        document.addEventListener("visibilitychange", function() {
            if (document.hidden) {
                if (awaitingScreenShare) {
                    return;
                }
                // Some browser permission dialogs and transient UI can briefly hide the
                // page. Only log this if the page remains hidden.
                setTimeout(function() {
                    if (pageUnloading || awaitingScreenShare || !document.hidden) {
                        return;
                    }
                    noteAway('hidden');
                }, 1000);
            }
        });

        window.addEventListener("blur", function() {
            if (awaitingScreenShare || pageUnloading) {
                return;
            }
            // Debounce 500 ms: Moodle confirm dialogs and system dialogs briefly steal
            // focus then return it. Only log if focus stays away (real app switch).
            setTimeout(function() {
                if (pageUnloading || document.hasFocus()) {
                    return;
                }
                noteAway('blur');
            }, 500);
        });
    }

    // Browser-extension diagnostic (setting "extensiondiag", off by default; for TEST): lists what browser
    // extensions add to the exam page (element names, ids, classes, page attributes; never page text), so AI
    // side-panel extensions can be recognised later. Information only, no points, no screenshot.
    var extDiagLast = '';
    var EXT_DIAG_SKIP = {SCRIPT: 1, STYLE: 1, LINK: 1, NOSCRIPT: 1, TEMPLATE: 1, META: 1};

    /**
     * Short signature of an element: tag#id.class1.class2 (+ [shadow] when it hosts an open shadow root).
     *
     * @param {Element} el Element.
     * @returns {string} Signature.
     */
    function extDiagSig(el) {
        var s = el.tagName.toLowerCase();
        if (el.id) {
            s += '#' + el.id;
        }
        var cls = typeof el.className === 'string' ? el.className.trim().split(/\s+/).slice(0, 3).join('.') : '';
        if (cls) {
            s += '.' + cls;
        }
        if (el.shadowRoot) {
            s += '[shadow]';
        }
        return s.slice(0, 80);
    }

    /**
     * What is on the exam page besides Moodle: page attributes, top-level elements, custom elements, extension frames.
     *
     * @returns {string} Snapshot text.
     */
    function extensionSnapshot() {
        var root = document.documentElement;
        var names = function(el, prefix) {
            return Array.prototype.map.call(el.attributes, function(a) {
                return prefix + a.name;
            });
        };
        var top = [];
        Array.prototype.forEach.call(root.children, function(el) {
            if (el !== document.head && el !== document.body && !EXT_DIAG_SKIP[el.tagName]) {
                top.push('html>' + extDiagSig(el));
            }
        });
        Array.prototype.forEach.call(document.body.children, function(el) {
            if (!EXT_DIAG_SKIP[el.tagName] && !/^(tagproctor|tagwiz)/i.test(el.id || '')) {
                top.push(extDiagSig(el));
            }
        });
        var custom = {};
        Array.prototype.forEach.call(document.querySelectorAll('*'), function(el) {
            var t = el.tagName.toLowerCase();
            if (t.indexOf('-') !== -1) {
                custom[t] = (custom[t] || 0) + 1;
            }
        });
        var frames = [];
        Array.prototype.forEach.call(document.querySelectorAll('iframe'), function(f) {
            var src = f.getAttribute('src') || '';
            if (/^[a-z-]*extension:/i.test(src)) {
                frames.push(src.split('/').slice(0, 3).join('/'));
            }
        });
        return ['page attributes: ' + names(root, 'html:').concat(names(document.body, 'body:')).join(', '),
            'top elements: ' + top.join(', '),
            'custom elements: ' + Object.keys(custom).map(function(t) {
                return t + ' x' + custom[t];
            }).join(', '),
            'extension frames: ' + frames.join(', ')].join(' | ').slice(0, 4000);
    }

    /**
     * Log the extension snapshot 8 s and 45 s after the page opens (the second only when it changed).
     */
    function runExtensionDiag() {
        [8000, 45000].forEach(function(ms) {
            setTimeout(function() {
                var snap;
                try {
                    snap = extensionSnapshot();
                } catch (e) {
                    return;
                }
                if (snap !== extDiagLast) {
                    extDiagLast = snap;
                    logEvent('extdiag', snap);
                }
            }, ms);
        });
    }

    // Paste control and writing tools (1.0.24).
    // - Text copied on the exam page may be pasted back: allowed, logged as information ("pasteinexam").
    // - A paste or drop from outside the exam is blocked and reported ("copypaste", screenshot, points).
    // - Grammarly and similar writing tools are switched off in the answer boxes. Found in the browser =
    //   information only ("writingtoolfound"); when one tries to change an answer, it is blocked and reported
    //   ("writingtool", screenshot, points).
    // Only short fingerprints of copied text are kept (sessionStorage, this attempt), never the text.
    var COPIED_KEY = 'tagproctoring_copied_';
    var WRITING_TOOL_KEY = 'tagproctoring_writingtool_';
    var MAX_COPIED = 100;
    var copiedPrints = null;
    var dragFromExam = false;
    var writingToolFound = false;
    var noticeEl = null;
    var noticeTimer = null;
    // Grammarly honours these attributes on an editable element (or an ancestor) and stays off there.
    var WRITING_TOOLS_OFF = ['data-gramm', 'data-gramm_editor', 'data-enable-grammarly'];
    var EDITABLE_SELECTOR = 'textarea, input[type=text], [contenteditable], body';

    /**
     * Collapse white space so a paste can be compared with what was copied.
     *
     * @param {string} text Raw text.
     * @returns {string} Normalised text.
     */
    function normText(text) {
        return String(text || '').replace(/\s+/g, ' ').trim();
    }

    /**
     * Short fingerprint (length + two polynomial hashes modulo primes) of a normalised text,
     * so the text itself is never kept. All products stay below 2^53, so the numbers are exact.
     *
     * @param {string} text Normalised text.
     * @returns {string} Fingerprint.
     */
    function textPrint(text) {
        var a = 7;
        var b = 11;
        for (var i = 0; i < text.length; i++) {
            var c = text.charCodeAt(i);
            a = (a * 131 + c) % 2147483647;
            b = (b * 257 + c) % 1000000007;
        }
        return text.length + ':' + a.toString(36) + ':' + b.toString(36);
    }

    /**
     * Fingerprints of text copied on the exam pages of this attempt.
     *
     * @returns {string[]} Fingerprints.
     */
    function copiedList() {
        if (copiedPrints === null) {
            copiedPrints = [];
            try {
                var saved = JSON.parse(sessionStorage.getItem(COPIED_KEY + cfg.attemptid) || '[]');
                if (Array.isArray(saved)) {
                    copiedPrints = saved;
                }
            } catch (e) { /* SessionStorage blocked or damaged: start empty */ }
        }
        return copiedPrints;
    }

    /**
     * Remember that this text was copied on the exam page (fingerprint only).
     *
     * @param {string} text Copied text.
     */
    function rememberCopied(text) {
        var t = normText(text);
        if (!t) {
            return;
        }
        var list = copiedList();
        var print = textPrint(t);
        if (list.indexOf(print) !== -1) {
            return;
        }
        list.push(print);
        if (list.length > MAX_COPIED) {
            list.shift();
        }
        try {
            sessionStorage.setItem(COPIED_KEY + cfg.attemptid, JSON.stringify(list));
        } catch (e) { /* SessionStorage blocked: this page still remembers it */ }
    }

    /**
     * Text selected in a document, also inside a text box.
     *
     * @param {Document} doc Exam page or editor frame document.
     * @returns {string} Selected text.
     */
    function selectedText(doc) {
        var a = doc.activeElement;
        if (a && (a.tagName === 'TEXTAREA' || a.tagName === 'INPUT') && typeof a.selectionStart === 'number') {
            return String(a.value || '').substring(a.selectionStart, a.selectionEnd);
        }
        var sel = doc.getSelection ? doc.getSelection() : null;
        return sel ? sel.toString() : '';
    }

    /**
     * Whether pasted text comes from the exam itself: copied on an exam page of this attempt,
     * or found word for word in the questions and answers on this page.
     *
     * @param {string} text Pasted text.
     * @returns {boolean} True when it comes from the exam.
     */
    function fromExam(text) {
        var t = normText(text);
        if (!t) {
            return false;
        }
        if (copiedList().indexOf(textPrint(t)) !== -1) {
            return true;
        }
        var form = document.getElementById('responseform') || document.body;
        return normText(form.textContent).indexOf(t) !== -1;
    }

    /**
     * Stop a paste, drop or text insertion before the editor sees it.
     *
     * @param {Event} e Event.
     */
    function stopInput(e) {
        e.preventDefault();
        e.stopImmediatePropagation();
    }

    /**
     * Short message to the student at the bottom of the exam page.
     *
     * @param {string} text Message.
     */
    function showNotice(text) {
        if (!noticeEl) {
            noticeEl = document.createElement('div');
            noticeEl.id = 'tagproctor-paste-notice';
            noticeEl.setAttribute('role', 'alert');
            noticeEl.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:999998;' +
                'max-width:90vw;background:#7f1d1d;color:#fff;padding:12px 18px;border-radius:6px;' +
                'font:600 15px/1.4 sans-serif;box-shadow:0 4px 16px rgba(0,0,0,.3)';
            document.body.appendChild(noticeEl);
        }
        noticeEl.textContent = text;
        noticeEl.style.display = 'block';
        clearTimeout(noticeTimer);
        noticeTimer = setTimeout(function() {
            noticeEl.style.display = 'none';
        }, 6000);
    }

    /**
     * A writing tool tried to change an answer: block it, tell the student, report it.
     *
     * @param {string} detail Event detail.
     */
    function writingToolBlocked(detail) {
        showNotice(I18n.get('ui_writing_tool_notice'));
        logEventWithEvidence('writingtool', detail);
    }

    /**
     * Switch Grammarly off on every editable element inside root (and root itself).
     *
     * @param {Node} root Element or document to scan.
     */
    function switchOffWritingTools(root) {
        if (!root || !root.querySelectorAll) {
            return;
        }
        var els = Array.prototype.slice.call(root.querySelectorAll(EDITABLE_SELECTOR));
        if (root.nodeType === 1 && root.matches(EDITABLE_SELECTOR)) {
            els.push(root);
        }
        els.forEach(function(el) {
            WRITING_TOOLS_OFF.forEach(function(attr) {
                if (el.getAttribute(attr) !== 'false') {
                    el.setAttribute(attr, 'false');
                }
            });
        });
    }

    /**
     * Report once per attempt when Grammarly is present in this browser (it stays switched off).
     *
     * @param {Document} doc Exam page or editor frame document.
     */
    function checkWritingTools(doc) {
        if (writingToolFound || !doc || !doc.querySelector) {
            return;
        }
        if (doc.querySelector(AiExtensions.writingToolSelector)) {
            writingToolFound = true;
            // Every quiz page is a new page load: report it on the first page only (this attempt).
            var key = WRITING_TOOL_KEY + cfg.attemptid;
            try {
                if (sessionStorage.getItem(key) === '1') {
                    return;
                }
                sessionStorage.setItem(key, '1');
            } catch (e) {
                // Session storage blocked: report on this page.
            }
            // Build 2026121213 (Andrei): installed only = information, no screenshot, no points.
            showNotice(I18n.get('ui_writing_tool_notice'));
            logEvent('writingtoolfound', I18n.get('ui_writing_tool_found'));
        }
    }

    /**
     * AI browser extensions (Monica, Sider): the wizard does not let the exam start while one is switched on. If one
     * shows up on an exam page anyway (switched on after the start), report it once per attempt with a screenshot.
     */
    function detectAiExtensions() {
        var key = 'tagproctoring_aiextension_' + cfg.attemptid;
        var look = setInterval(function() {
            var names = AiExtensions.found(document);
            if (!names.length) {
                return;
            }
            clearInterval(look);
            try {
                // Every quiz page is a new page load: report it on the first page only (this attempt).
                if (sessionStorage.getItem(key) === '1') {
                    return;
                }
                sessionStorage.setItem(key, '1');
            } catch (e) {
                // Session storage blocked: report on this page.
            }
            var list = names.join(', ');
            showNotice(I18n.get('ui_ai_extension_notice', list));
            logEventWithEvidence('aiextension', I18n.get('ui_ai_extension_found', list));
        }, 5000);
    }

    /**
     * Copy or cut on the exam page: remember the text (fingerprint) and log it as information.
     *
     * @param {ClipboardEvent} e Event.
     * @param {Document} doc Document the event happened in.
     */
    function onCopy(e, doc) {
        // Keyboard focus can stay in an editor frame while the text is selected on the page around it.
        var text = selectedText(doc) || (doc !== document ? selectedText(document) : '');
        if (!normText(text)) {
            return; // Ctrl+C with nothing selected.
        }
        rememberCopied(text);
        logEvent('copyinexam', I18n.get(e.type === 'cut' ? 'ui_cut_in_exam' : 'ui_copied_in_exam', normText(text).length));
    }

    /**
     * Paste: allowed when the text comes from the exam, otherwise blocked and reported.
     *
     * @param {ClipboardEvent} e Event.
     */
    function onPaste(e) {
        var data = e.clipboardData;
        var text = data ? data.getData('text/plain') : '';
        var files = data && data.files ? data.files.length : 0;
        var html = data ? data.getData('text/html') : '';
        var len = normText(text).length;
        if (!e.isTrusted) {
            // A script or browser extension (for example Grammarly), not the student's keyboard.
            stopInput(e);
            writingToolBlocked(I18n.get('ui_writing_tool_insert_blocked', len));
            return;
        }
        if (!len && !files && !html) {
            return; // Empty clipboard: nothing gets pasted, nothing to report.
        }
        if (!files && len && fromExam(text)) {
            logEvent('pasteinexam', I18n.get('ui_paste_in_exam', len));
            return;
        }
        stopInput(e);
        showNotice(I18n.get('ui_paste_blocked_notice'));
        logEventWithEvidence('copypaste', I18n.get('ui_paste_outside_blocked', len));
    }

    /**
     * Drag and drop of text or files: same rules as paste (a drag inside the exam page is allowed).
     *
     * @param {DragEvent} e Event.
     */
    function onDrop(e) {
        var dt = e.dataTransfer;
        var text = dt ? dt.getData('text/plain') : '';
        var files = dt && dt.files ? dt.files.length : 0;
        var len = normText(text).length;
        if (!e.isTrusted) {
            // A script or browser extension, not the student's mouse.
            stopInput(e);
            writingToolBlocked(I18n.get('ui_writing_tool_insert_blocked', len));
            return;
        }
        if (dragFromExam || (!text && !files)) {
            return;
        }
        if (!files && len && fromExam(text)) {
            logEvent('pasteinexam', I18n.get('ui_paste_in_exam', len));
            return;
        }
        stopInput(e);
        showNotice(I18n.get('ui_paste_blocked_notice'));
        logEventWithEvidence('copypaste', I18n.get('ui_drop_outside_blocked', len));
    }

    /**
     * Text replaced by a writing tool (Grammarly suggestions, autocorrect) or input made up by a script:
     * blocked and reported.
     *
     * @param {InputEvent} e Event.
     */
    function onBeforeInput(e) {
        if (e.inputType === 'insertReplacementText') {
            stopInput(e);
            writingToolBlocked(I18n.get('ui_writing_tool_replace_blocked'));
        } else if (!e.isTrusted) {
            // Text input made up by a script or browser extension, not typed by the student.
            stopInput(e);
            writingToolBlocked(I18n.get('ui_writing_tool_insert_blocked', normText(e.data).length));
        }
    }

    /**
     * Watch one window (the exam page or an editor frame such as TinyMCE) for copy, paste and drop.
     *
     * @param {Window} win Window.
     * @param {Document} doc Its document.
     */
    function watchClipboard(win, doc) {
        win.addEventListener('copy', function(e) {
            onCopy(e, doc);
        }, true);
        win.addEventListener('cut', function(e) {
            onCopy(e, doc);
        }, true);
        win.addEventListener('paste', onPaste, true);
        win.addEventListener('dragstart', function() {
            dragFromExam = true;
        }, true);
        win.addEventListener('dragend', function() {
            dragFromExam = false;
        }, true);
        win.addEventListener('drop', onDrop, true);
        win.addEventListener('beforeinput', onBeforeInput, true);
    }

    /**
     * Hook an editor frame (TinyMCE) once its document is ready; frames from other sites are skipped.
     *
     * @param {HTMLIFrameElement} frame Frame.
     */
    function watchFrame(frame) {
        var hook = function() {
            try {
                var win = frame.contentWindow;
                var doc = frame.contentDocument;
                if (!win || !doc || !doc.body) {
                    return;
                }
                switchOffWritingTools(doc);
                checkWritingTools(doc);
                if (win.tagproctoringWatched) {
                    return;
                }
                win.tagproctoringWatched = true;
                watchClipboard(win, doc);
            } catch (e) { /* Frame from another site: not an answer box */ }
        };
        if (!frame.tagproctoringLoadHook) {
            frame.tagproctoringLoadHook = true;
            frame.addEventListener('load', hook);
        }
        hook();
    }

    /**
     * Paste control and writing tools for the exam page, its editors and editors added later.
     */
    function detectCopyPaste() {
        watchClipboard(window, document);
        switchOffWritingTools(document);
        document.querySelectorAll('iframe').forEach(watchFrame);
        checkWritingTools(document);
        if (window.MutationObserver) {
            new MutationObserver(function(mutations) {
                mutations.forEach(function(m) {
                    m.addedNodes.forEach(function(node) {
                        if (node.nodeType !== 1) {
                            return;
                        }
                        switchOffWritingTools(node);
                        if (node.tagName === 'IFRAME') {
                            watchFrame(node);
                        } else if (node.querySelectorAll) {
                            node.querySelectorAll('iframe').forEach(watchFrame);
                        }
                    });
                });
            }).observe(document.documentElement, {childList: true, subtree: true});
        }
        // Grammarly marks the page a little after it loads; look again every few seconds until found.
        var lookAgain = setInterval(function() {
            if (writingToolFound) {
                clearInterval(lookAgain);
                return;
            }
            checkWritingTools(document);
            document.querySelectorAll('iframe').forEach(function(frame) {
                try {
                    checkWritingTools(frame.contentDocument);
                } catch (e) { /* Frame from another site */ }
            });
        }, 5000);
    }

    /**
     * Whether an element is an answer box or a notes box (text area, text field or editor).
     *
     * @param {EventTarget} target Element that was clicked.
     * @returns {boolean} True inside an answer or notes box.
     */
    function inAnswerBox(target) {
        var el = target && target.nodeType === 1 ? target : (target && target.parentElement);
        return !!(el && el.closest && el.closest('textarea, input, [contenteditable="true"], [contenteditable=""], ' +
            '.editor_atto_content, .tox-edit-area'));
    }

    /**
     * Prevent right-click menus. Build 2026121210 (Andrei): a right-click in an answer or notes box (usually the
     * spelling suggestions) is information only, without a screenshot; elsewhere on the page it is reported as before.
     */
    function detectContextMenu() {
        document.addEventListener("contextmenu", function(e) {
            e.preventDefault();
            if (inAnswerBox(e.target)) {
                logEvent('rightclickanswer', I18n.get('ui_right_click_answer'));
                return;
            }
            logEventWithEvidence('contextmenu', I18n.get('ui_right_click_detected'));
        });
    }

    /**
     * Show a blocking overlay whenever the student is not in fullscreen.
     * Overlay severity escalates on repeated exits to deter violations.
     */
    function enforceFullscreen() {
        var enteredFullscreen = false;
        var exitCount = 0;
        var overlay = document.createElement('div');
        overlay.id = 'tagproctor-fs-overlay';
        overlay.className = 'tagproctor-blocker';
        overlay.style.cssText = [
            'position:fixed;inset:0;z-index:999999',
            'background:rgba(var(--tp-accent-dk-rgb),.97)',
            'color:#fff',
            'font-family:sans-serif',
            'text-align:center',
            'padding:32px'
        ].join(';');
        document.body.appendChild(overlay);

        /** Request fullscreen on the document element. */
        function enterFs() {
            var fsReq = document.documentElement.requestFullscreen ||
                        document.documentElement.webkitRequestFullscreen ||
                        document.documentElement.mozRequestFullScreen;
            if (fsReq) {
                fsReq.call(document.documentElement).catch(function() {
                    // Nothing to do.
                });
            }
        }

        /**
         * Request screen-share and keep the stream alive for event screenshots.
         * Called on the same user gesture as enterFs() so the browser allows it.
         */
        function requestScreenShare() {
            /**
             * Try to enter fullscreen; a refusal is fine (the fullscreen overlay handles it).
             */
            function requestFullscreenQuietly() {
                var fsReq = document.documentElement.requestFullscreen ||
                            document.documentElement.webkitRequestFullscreen ||
                            document.documentElement.mozRequestFullScreen;
                if (fsReq) {
                    fsReq.call(document.documentElement).catch(function() {
                        // Fullscreen refused: nothing to do.
                    });
                }
            }

            if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
                return;
            }
            ownScreenShareActive = true;
            awaitingScreenShare = true;
            navigator.mediaDevices.getDisplayMedia({
                video: {displaySurface: 'monitor'},
                audio: false
            }).then(function(stream) {
                ownScreenShareActive = false;
                awaitingScreenShare = false;
                createScreenVideo(stream);
                // RequestFullscreen inside a Promise .then() is not a direct user gesture,
                // so some browsers block it. A short setTimeout works in Chromium and
                // harmlessly falls back to the fullscreen overlay elsewhere.
                setTimeout(requestFullscreenQuietly, 100);
                return;
            }).catch(function() {
                ownScreenShareActive = false;
                awaitingScreenShare = false;
            });
        }

        /** Rebuild the overlay panel content and button for the current exitCount. */
        function renderOverlay() {
            var title, msg, sub, btnText, btnBg, borderCol, panelBg, countLine;
            if (exitCount === 0) {
                title = I18n.get('ui_full_screen_required');
                msg = I18n.get('ui_this_exam_must_be_taken_in_full_screen_with_screen_sharing_active');
                sub = I18n.get('monitor_select_screen');
                btnText = I18n.get('ui_enter_full_screen');
                btnBg = 'var(--tp-accent-ink)';
                borderCol = 'rgba(var(--tp-accent-lt-rgb),.55)';
                panelBg = 'rgba(var(--tp-accent-lt-rgb),.10)';
                countLine = I18n.get('monitor_begin');
            } else {
                // Departures recorded so far (left the page, clicked away, left full screen): the same
                // numbers the report shows. The current one may still be on its way (logAway, ~1 s).
                var total = Math.max(1, awayCounts.tabswitch + awayCounts.windowblur + awayCounts.fullscreenexit);
                var level = Math.min(total, 3) - 1;
                title = I18n.get(['ui_exam_monitoring_alert', 'ui_repeated_violation_recorded',
                    'ui_critical_multiple_violations'][level]);
                msg = lastAway ? I18n.get('monitor_away_' + lastAway.type, lastAway.count) :
                    I18n.get('monitor_away_fullscreen_now');
                sub = I18n.get(['monitor_level_recorded', 'monitor_level_review', 'monitor_level_flagged'][level]) +
                    ' ' + I18n.get('monitor_away_hint');
                btnText = I18n.get(total >= 2 ? 'ui_return_to_full_screen_now' : 'ui_return_to_full_screen');
                if (total >= 3) {
                    btnBg = '#b91c1c';
                    borderCol = 'rgba(239,68,68,.70)';
                    panelBg = 'rgba(239,68,68,.14)';
                } else if (total === 2) {
                    btnBg = '#c2410c';
                    borderCol = 'rgba(249,115,22,.65)';
                    panelBg = 'rgba(249,115,22,.12)';
                } else {
                    btnBg = '#b45309';
                    borderCol = 'rgba(234,179,8,.60)';
                    panelBg = 'rgba(234,179,8,.10)';
                }
                countLine = I18n.get('monitor_departures_count', total);
            }
            renderInto('monitor_fullscreen', {
                title: title, message: msg, subtitle: sub, count: countLine,
                button: btnText, buttonbg: btnBg, border: borderCol, panelbg: panelBg
            }, overlay).then(function(result) {
                if (!result) {
                    return;
                }
            document.getElementById('tagproctor-fs-reenter').addEventListener('click', function() {
                if (!screenVideo) {
                    requestScreenShare();
                } else {
                    enterFs();
                }
            });
                return;
            }).catch(Notification.exception);
        }

        /** Handle fullscreen change events, hiding the overlay when in fullscreen. */
        function onFsChange() {
            var isFs = !!(document.fullscreenElement ||
                          document.webkitFullscreenElement ||
                          document.mozFullScreenElement);
            if (isFs) {
                enteredFullscreen = true;
                lastAway = null;
                overlay.style.display = 'none';
            } else {
                if (awaitingScreenShare) {
                    return;
                }
                if (enteredFullscreen) {
                    exitCount++;
                    noteAway('fsexit');
                }
                renderOverlay();
                overlay.style.display = 'flex';
            }
        }

        // Standard event plus the prefixed ones of older browsers.
        ['fullscreenchange', 'webkitfullscreenchange', 'mozfullscreenchange'].forEach(function(fullscreenEventName) {
            document.addEventListener(fullscreenEventName, onFsChange);
        });

        // After a stopped screen share is restarted the browser may have left full screen while the
        // picker was open (ignored then): show the "return to full screen" panel again.
        document.addEventListener('tagproctoring:fsrecheck', function() {
            if (document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement) {
                return;
            }
            renderOverlay();
            overlay.style.display = 'flex';
        });

        // Redraw the panel with the real reason once the departure is logged (logAway()).
        fsOverlayRefresh = function() {
            if (overlay.style.display !== 'none' && exitCount > 0) {
                renderOverlay();
            }
        };

        // Show the overlay immediately on load.
        onFsChange();
    }

    /**
     * Return true if the current device is a mobile or tablet.
     *
     * @returns {boolean}
     */
    function isMobileDevice() {
        return /Mobi|Android|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent);
    }

    /**
     * Return whether core monitoring APIs are available.
     *
     * @returns {Object} Capability status.
     */
    function getCapabilityStatus() {
        var missing = [];
        var fsEl = document.documentElement;
        var fsReq = fsEl.requestFullscreen || fsEl.webkitRequestFullscreen || fsEl.mozRequestFullScreen;

        if (!window.isSecureContext) {
            missing.push(I18n.get('ui_secure_https_context'));
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            missing.push(I18n.get('ui_webcam_access'));
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
            missing.push(I18n.get('ui_screen_sharing'));
        }
        if (!fsReq) {
            missing.push(I18n.get('ui_full_screen_required'));
        }
        if (!canDetectExtendedScreen()) {
            // Window Management API (Chromium >= 100). Firefox and Safari cannot
            // tell us about a second monitor, so the exam cannot be secured there.
            missing.push(I18n.get('ui_multiple_monitor_detection'));
        }

        return {
            supported: missing.length === 0,
            missing: missing
        };
    }

    /**
     * Return true if the browser exposes the multi-monitor detection signal.
     *
     * @returns {boolean} True when the signal is available.
     */
    function canDetectExtendedScreen() {
        return !!(window.screen && typeof window.screen.isExtended === 'boolean');
    }

    /**
     * Show a blocking overlay when the device or browser is unsupported.
     * Returns true if the check failed (caller should abort init).
     *
     * @returns {boolean} True if environment is unsupported.
     */
    function checkEnvironment() {
        var mobile = isMobileDevice();
        var caps = getCapabilityStatus();
        if (!mobile && caps.supported) {
            return false;
        }

        var title, msg, sub;
        if (mobile) {
            title = I18n.get('ui_desktop_or_laptop_required');
            msg = I18n.get('ui_secure_exams_cannot_be_taken_on_a_mobile_phone_or_tablet');
            sub = I18n.get('ui_please_use_a_desktop_or_laptop_computer_with_a_current_browser');
        } else {
            title = I18n.get('ui_unsupported_browser');
            msg = I18n.get('ui_this_secure_exam_requires_camera_screen_sharing_fullscreen_and_https_support');
            sub = I18n.get('monitor_missing', caps.missing.join(', ')) + ' ' + I18n.get('ui_supported_browsers');
        }
        logEvent('capabilitywarning', title + ': ' + detectBrowser() + (mobile ? '' : ' - ' + caps.missing.join(', ')));

        var overlay = document.createElement('div');
        overlay.className = 'tagproctor-blocker';
        overlay.style.cssText = [
            'position:fixed;inset:0;z-index:1000001',
            'background:rgba(var(--tp-accent-dk-rgb),.97)',
            'color:#fff;font-family:sans-serif;text-align:center;padding:32px'
        ].join(';');
        renderInto('monitor_message', {title: title, message: msg, subtitle: sub}, overlay)
            .catch(Notification.exception);
        document.body.appendChild(overlay);
        return true;
    }

    /**
     * Periodically detect if DevTools may be open via window-size heuristic.
     */
    function detectDevTools() {
        var threshold = T.devtoolsSizeThreshold;
        var devToolsOpen = false;
        setInterval(function() {
            if (inFullscreen()) {
                return; // Checked by detectSidePanel(), which also blocks the exam.
            }
            var widthDiff = window.outerWidth - window.innerWidth;
            var heightDiff = window.outerHeight - window.innerHeight;
            if (widthDiff > threshold || heightDiff > threshold) {
                var devtoolsDetail = I18n.get('ui_possible_devtools_open_w') + widthDiff + " h=" + heightDiff;
                if (!devToolsOpen) {
                    // One event + screenshot when the panel opens, not on every check while it
                    // stays open (a 3-hour exam would otherwise fill the event cap with heartbeats).
                    logEventWithEvidence("devtools", devtoolsDetail);
                }
                devToolsOpen = true;
            } else {
                devToolsOpen = false;
            }
        }, T.devtoolsCheckInterval * 1000);
    }

    return {
        /** Initialise using the server configuration. */
        init: function() {
            return I18n.load().then(function() {
            cfg = JSON.parse(document.getElementById('tagproctoring-monitor-config')?.textContent || '{}');
            if (!cfg.attemptid || !cfg.cmid) {
                return;
            }
            OS.sharestop_title = I18n.get('overlay_sharestop_title'); // eslint-disable-line camelcase -- template variable.
            OS.sharestop_body1 = I18n.get('overlay_sharestop_body1'); // eslint-disable-line camelcase -- template variable.
            OS.sharestop_body2 = I18n.get('overlay_sharestop_body2'); // eslint-disable-line camelcase -- template variable.
            OS.sharestop_btn = I18n.get('overlay_sharestop_btn'); // eslint-disable-line camelcase -- template variable.
            if (checkEnvironment()) {
                return;
            }

            // Admin "Timings and limits"; a missing or non-positive value falls back to the default,
            // except the turned-head pattern limits, where 0 switches that check off.
            var zeroMeansOff = ['faceTurnLongSeconds', 'faceTurnRepeatCount', 'secondFaceMinPercent', 'aliveSeconds'];
            Object.keys(TIMING_DEFAULTS).forEach(function(k) {
                var v = cfg.timings ? parseInt(cfg.timings[k], 10) : NaN;
                T[k] = Number.isFinite(v) && (v > 0 || (v === 0 && (k === 'eventShotGraceMs'
                    || zeroMeansOff.indexOf(k) !== -1))) ? v : TIMING_DEFAULTS[k];
            });

            // Log browser and OS info once at session start so invigilators can
            // see what environment the student used without reading raw user-agent strings.
            logEvent('sessionstart', detectBrowser() + ' / ' + detectOS());

            // Selfie and ID photo checks from the setup steps (recorder.js): refused tries and whether the photo
            // was accepted only after them. Information for the reviewer, no points.
            try {
                ['selfie', 'idphoto'].forEach(function(kind) {
                    var photoCheck = sessionStorage.getItem('tagproctoring_' + kind);
                    if (photoCheck) {
                        sessionStorage.removeItem('tagproctoring_' + kind);
                        logEvent(kind + 'quality', photoCheck);
                    }
                });
            } catch (e) { /* SessionStorage blocked */ }

            // Optional periodic webcam evidence: admin "Screenshot interval" (seconds; 0 = off,
            // minimum 10 when on) capped by "Max screenshots per attempt". Event-triggered captures
            // are separate and capped by "Max event logs per attempt" on the server.
            var periodicEvery = parseInt(cfg.interval, 10) || 0;
            var periodicMax = parseInt(cfg.maxscreenshots, 10);
            periodicMax = Number.isFinite(periodicMax) ? periodicMax : 20;
            if (cfg.enablescreenshots && periodicEvery > 0) {
                setInterval(function() {
                    if (periodicShots < periodicMax) {
                        capturePeriodic();
                    }
                }, Math.max(periodicEvery, 10) * 1000);
            }

            // Alive signal (build 2026121218): every "Alive signal" seconds (10 to 60; 0 = off), the first one a few
            // seconds after the page opened, when the camera is on.
            if (T.aliveSeconds > 0) {
                setTimeout(sendAlive, 5000);
                setInterval(sendAlive, Math.min(60, Math.max(10, T.aliveSeconds)) * 1000);
            }

            // Reset quiz timer if the student just completed the pre-exam wizard.
            // recorder.js sets this flag in sessionStorage right before form submit.
            try {
                var resetFlag = sessionStorage.getItem('tagproctoring_reset_timer');
                if (resetFlag) {
                    sessionStorage.removeItem('tagproctoring_reset_timer');
                    Ajax.call([{
                        methodname: 'quizaccess_tagproctoring_reset_timer',
                        args: {cmid: cfg.cmid, attemptid: cfg.attemptid},
                        done: function(data) {
                            var added = data && data.added_seconds ? data.added_seconds : 0;
                            if (added > 0 &&
                                    window.M && M.mod_quiz && M.mod_quiz.timer &&
                                    M.mod_quiz.timer.endtime) {
                                // Push the timer end-time forward by the same amount.
                                M.mod_quiz.timer.endtime += added * 1000;
                            }
                        },
                        fail: function() { /* Non-critical — quiz timer stays as-is */ }
                    }]);
                }
            } catch (e) { /* SessionStorage blocked — skip timer reset */ }

            createStatusBar();
            startWebcam();
            // A screen-share stream cannot survive a page load, so every quiz page asks the student to pick the
            // screen again. Build 2026121216 (Andrei's TEST attempt 493): the summary page ("Submit all and
            // finish") asks too. Without it a student could look at another tab there, with webcam pictures only,
            // and then go back to the answers. From the exam page the summary opens in the same page (summary.js), so
            // the share goes on and nothing is asked again.
            enforceFullscreen();
            Summary.init();
            detectMultipleScreens();
            detectScreenShare();
            detectTabSwitch();
            detectCopyPaste();
            detectContextMenu();
            detectDevTools();
            detectSidePanel();
            detectAiExtensions();
            if (cfg.extensionDiag) {
                runExtensionDiag();
            }

            // Stop streams and remove hidden video elements when quiz is submitted.
            window.addEventListener("beforeunload", function() {
                if (webcamStream) {
                    webcamStream.getTracks().forEach(function(t) {
                        t.stop();
                    });
                }
                if (screenshotInterval) {
                    clearInterval(screenshotInterval);
                }
                if (liveVideo && liveVideo.parentNode) {
                    liveVideo.parentNode.removeChild(liveVideo);
                }
                if (screenVideo && screenVideo.parentNode) {
                    screenVideo.parentNode.removeChild(screenVideo);
                }
            });
                return;
            });
        }
    };
});
