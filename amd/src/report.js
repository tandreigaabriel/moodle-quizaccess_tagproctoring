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
 * TAG Proctoring report UI — student list, session cards, violation flags, screenshot viewer.
 *
 * @module     quizaccess_tagproctoring/report
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define("quizaccess_tagproctoring/report", ['core/str', 'core/templates', 'core/notification', 'quizaccess_tagproctoring/strings'],
function(Str, Templates, Notification, I18n) {
    'use strict';

    // Populated by init().
    var DATA = null;
    var CFG2 = {};
    // Loaded from Moodle lang strings — populated before first render.
    var S = {};

    var VIOLATIONS = {
        tabswitch:        {label: '', icon: '🔄', sev: 'medium'},
        windowblur:       {label: '', icon: '🔄', sev: 'medium'},
        visibilityhidden: {label: '', icon: '👁', sev: 'medium'},
        fullscreenexit:   {label: '', icon: '⛶', sev: 'medium'},
        screenshare:      {label: '', icon: '📺', sev: 'critical'},
        screensharestop:  {label: '', icon: '🖥', sev: 'high'},
        multiplescreen:   {label: '', icon: '🖥', sev: 'critical'},
        copypaste:        {label: '', icon: '📋', sev: 'medium'},
        contextmenu:      {label: '', icon: '🖱', sev: 'low'},
        devtools:         {label: '', icon: '🔧', sev: 'high'},
        capabilitywarning: {label: '', icon: '⚠', sev: 'medium'},
        nocamera:         {label: '', icon: '📷', sev: 'high'},
        noface:           {label: '', icon: '🚫', sev: 'high'},
        faceaway:         {label: '', icon: '👤', sev: 'low'},
        faceturn:         {label: '', icon: '👤', sev: 'low'},
        multiplefaces:    {label: '', icon: '👥', sev: 'critical'},
    };

    var SCAN_VIOLATIONS = {
        'cell phone':    {label: '', icon: '📱', sev: 'critical'},
        'book':          {label: '', icon: '📚', sev: 'critical'},
        'tablet':        {label: '', icon: '📱', sev: 'critical'},
        'remote':        {label: '', icon: '🎮', sev: 'high'},
        'extra_person':  {label: '', icon: '👥', sev: 'critical'},
        'face_turned':   {label: '', icon: '👤', sev: 'high'},
        'no_face':       {label: '', icon: '🚫', sev: 'high'},
        'multiple_faces': {label: '', icon: '👥', sev: 'critical'},
    };

    var SEV_COLOR = {critical: '#dc2626', high: '#d97706', medium: '#2563eb', low: '#6b7280'};
    var RISK_COLOR = {invalid: '#dc2626', review: '#b45309', valid: '#15803d'};
    var RISK_LABEL = {invalid: '', review: '', valid: ''};
    var SEV_ORDER = {critical: 0, high: 1, medium: 2, low: 3};

    /**
     * Render a context, discarding responses superseded for the same target.
     *
     * @param {string} name Template name.
     * @param {Object} context Template data.
     * @param {HTMLElement} target Destination element.
     * @returns {Promise} Render completion.
     */
    function renderInto(name, context, target) {
        var revision = (target.renderRevision || 0) + 1;
        target.renderRevision = revision;
        return Templates.renderForPromise('quizaccess_tagproctoring/' + name, context).then(function(result) {
            if (target.renderRevision === revision) {
                Templates.replaceNodeContents(target, result.html, result.js);
            }
            return result;
        }).catch(Notification.exception);
    }

    // State.
    var currentStudent = null;
    var currentAttempt = null;
    var currentCats = [];

    /**
     * Return the element with the given ID.
     *
     * @param {string} id Element ID.
     * @returns {HTMLElement|null} The element.
     */
    function el(id) {
        return document.getElementById(id);
    }

    /**
     * Return a readable evidence source label.
     *
     * @param {string}  source   Stored screenshot source token.
     * @param {boolean} longform Whether to return a lightbox-style label.
     * @param {boolean} camera   True when a screen event was captured from the webcam (no screen share).
     * @returns {string} Human-readable label.
     */
    function evidenceSourceLabel(source, longform, camera) {
        var webcamSources = ['webcam', 'faceaway', 'faceturn', 'periodic', 'multiplefaces', 'screensharestop'];
        if (camera && webcamSources.indexOf(source) === -1) {
            return S.evidenceWebcamNoscreen;
        }
        if (longform && source === 'screen') {
            return S.evidenceScreencapture;
        }
        if (longform && source === 'webcam') {
            return S.evidenceWebcamcapture;
        }
        var labels = {
            screen:      S.evidenceScreen,
            tabswitch:   S.evidenceScreenTabswitch,
            windowblur:  S.evidenceScreenWindowblur,
            contextmenu: S.evidenceScreenContextmenu,
            webcam:      S.evidenceWebcam,
            faceaway:    S.evidenceWebcamFaceaway,
            faceturn:    S.evidenceWebcamFaceturn,
            periodic:    S.evidenceWebcamPeriodic,
            multiplefaces: S.evidenceWebcamMultiplefaces,
            multiplescreen: S.evidenceScreenMultiplescreen,
            copypaste:   S.evidenceScreenCopypaste,
            devtools:    S.evidenceScreenDevtools,
            fullscreenexit: S.evidenceScreenFullscreenexit,
            screensharestop: S.evidenceWebcamScreensharestop,
        };
        return labels[source] || (source ? source.replace(/_/g, ' ') : (S.evidenceDefault));
    }

    /**
     * Format a Unix timestamp as short date and time.
     *
     * @param {number} ts Unix timestamp (seconds).
     * @returns {string} Formatted date-time string, or em-dash for falsy input.
     */
    function fmtDateTime(ts) {
        if (!ts) {
            return '—';
        }
        var d = new Date(ts * 1000);
        return d.toLocaleDateString(undefined, {day: '2-digit', month: 'short'}) +
            ' ' + d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
    }

    /**
     * Format the duration between two Unix timestamps as a human-readable string.
     *
     * @param {number} start Unix start timestamp (seconds).
     * @param {number} end   Unix end timestamp (seconds).
     * @returns {string} Duration string (e.g. "42 min" or "1h 5m"), or em-dash.
     */
    function fmtDuration(start, end) {
        if (!start || !end) {
            return '—';
        }
        var secs = Math.max(0, end - start);
        if (secs < 60) {
            return I18n.get('report_seconds', secs);
        }
        var m = Math.round(secs / 60);
        return m >= 60 ? I18n.get('report_hours_minutes', {hours: Math.floor(m / 60), minutes: m % 60}) :
            I18n.get('report_minutes', m);
    }

    /**
     * Return the effective risk level for an attempt, accounting for overrides.
     *
     * @param {Object} a Attempt data object.
     * @returns {string} Risk level: 'valid', 'review', or 'invalid'.
     */
    function effectiveRisk(a) {
        return a.override_valid ? 'valid' : a.risk_level;
    }

    /**
     * Return the worst risk level across all attempts for a student.
     *
     * @param {Object} s Student data object with an attempts array.
     * @returns {string} Worst risk level.
     */
    function overallRisk(s) {
        var worst = 'valid';
        s.attempts.forEach(function(a) {
            var rl = effectiveRisk(a);
            if (rl === 'invalid') {
                worst = 'invalid';
            } else if (rl === 'review' && worst !== 'invalid') {
                worst = 'review';
            }
        });
        return worst;
    }

    /**
     * Build the context for a coloured risk badge.
     *
     * @param {string} level Risk level key ('valid', 'review', 'invalid').
     * @param {string} extra Optional suffix text appended to the label.
     * @returns {Object} Badge template context.
     */
    function riskBadge(level, extra) {
        return {color: RISK_COLOR[level], label: RISK_LABEL[level] + (extra ? ' ' + extra : '')};
    }

    /**
     * Build a plain-English AI summary block for a single attempt.
     *
     * @param {Object} attempt Attempt data object.
     * @returns {Object} Summary template context.
     */
    function buildSummary(attempt) {
        var counts = {};
        attempt.events.forEach(function(e) {
            if (e.type !== 'sessionstart') {
                counts[e.type] = (counts[e.type] || 0) + 1;
            }
        });

        var parts = [];
        var LABELS = {
            tabswitch:         S.summaryLabelTabswitch,
            visibilityhidden:  S.summaryLabelVisibilityhidden,
            windowblur:        S.summaryLabelWindowblur,
            fullscreenexit:    S.summaryLabelFullscreenexit,
            screenshare:       S.summaryLabelScreenshare,
            screensharestop:   S.summaryLabelScreensharestop,
            multiplescreen:    S.summaryLabelMultiplescreen,
            copypaste:         S.summaryLabelCopypaste,
            devtools:          S.summaryLabelDevtools,
            faceaway:          S.summaryLabelFaceaway,
            faceturn:          S.summaryLabelFaceturn,
            noface:            S.summaryLabelNoface,
            multiplefaces:     S.summaryLabelMultiplefaces,
            contextmenu:       S.summaryLabelContextmenu,
            capabilitywarning: S.summaryLabelCapabilitywarning,
        };

        // High-risk first, then medium/low.
        var order = ['screenshare', 'multiplescreen', 'screensharestop', 'multiplefaces',
                     'fullscreenexit', 'tabswitch', 'windowblur', 'visibilityhidden',
                     'faceaway', 'faceturn', 'noface', 'capabilitywarning', 'copypaste', 'devtools', 'contextmenu'];
        order.forEach(function(t) {
            if (counts[t]) {
                var n = counts[t];
                var lbl = LABELS[t] || t;
                parts.push(n + ' ' + lbl);
            }
        });

        var scan = attempt.scan;
        var suspChips = [];
        if (scan && scan.objects) {
            Object.keys(scan.objects).forEach(function(cls) {
                var def = SCAN_VIOLATIONS[cls] || {label: cls, sev: 'high'};
                suspChips.push({color: SEV_COLOR[def.sev], label: def.label});
            });
        }

        var dispRisk = effectiveRisk(attempt);
        var riskColor = RISK_COLOR[dispRisk];
        var riskIcon = {invalid: '❌', review: '⚠️'}[dispRisk] || '✅';
        var riskTxt = riskIcon + ' ' + RISK_LABEL[dispRisk];
        if (attempt.risk_score) {
            riskTxt += ' (' + attempt.risk_score + '/100)';
        }

        var body = parts.length
            ? (S.summaryViolationsPrefix) + ' ' + parts.join(', ') + '.'
            : (S.summaryNoviolations);

        return {body: body, chips: suspChips, color: riskColor, risk: riskTxt};
    }

    /**
     * Build a label/value row context.
     *
     * @param {string} label Row label text.
     * @param {string} value Row value text.
     * @returns {Object} Row template context.
     */
    function infoRow(label, value) {
        return {label: label, value: value};
    }

    /**
     * Switch the visible panel and update breadcrumb state.
     *
     * @param {string} panel Panel name: 'students', 'sessions', or 'flags'.
     */
    function tagRepNav(panel) {
        el('tagrep-panel-students').style.display = panel === 'students' ? '' : 'none';
        el('tagrep-panel-sessions').style.display = panel === 'sessions' ? '' : 'none';
        el('tagrep-panel-flags').style.display = panel === 'flags' ? '' : 'none';

        el('tagrep-bc-students').className = 'tagrep-nav-item' +
            (panel === 'students' ? ' tagrep-nav-item--active' : '');

        var showS = panel !== 'students' && currentStudent;
        el('tagrep-bc-sep1').style.display = showS ? '' : 'none';
        el('tagrep-bc-sessions').style.display = showS ? '' : 'none';
        el('tagrep-bc-sessions').className = 'tagrep-nav-item' +
            (panel === 'sessions' ? ' tagrep-nav-item--active' : '');
        if (currentStudent) {
            el('tagrep-bc-sessions').textContent = currentStudent.name;
        }

        var showF = panel === 'flags';
        el('tagrep-bc-sep2').style.display = showF ? '' : 'none';
        el('tagrep-bc-flags').style.display = showF ? '' : 'none';
        if (showF) {
            el('tagrep-bc-flags').textContent =
                (S.reportPotentialViolations) +
                ' — ' + (S.reportLabelAttemptNum || 'Attempt #') +
                (currentAttempt ? currentAttempt.attempt_num : '');
        }
    }

    /**
     * Render the student list table rows from the given data array.
     *
     * @param {Array} data Array of student data objects to display.
     */
    function renderStudentList(data) {
        el('tagrep-empty').style.display = data.length ? 'none' : '';
        var rows = data.map(function(student) {
            var last = student.attempts[student.attempts.length - 1];
            return {name: student.name, email: student.email, userid: student.userid,
                count: student.attempts.length, last: fmtDateTime(last ? last.timestart : 0),
                badge: riskBadge(overallRisk(student))};
        });
        renderInto('report_students', {rows: rows}, el('tagrep-tbody'));
    }

    /**
     * Filter and re-render the student list based on a search query.
     *
     * @param {string} q Search string to match against name or email.
     */
    function tagRepSearch(q) {
        q = q.toLowerCase();
        renderStudentList(DATA.filter(function(s) {
            return s.name.toLowerCase().indexOf(q) !== -1 ||
                s.email.toLowerCase().indexOf(q) !== -1;
        }));
    }

    /**
     * Open the sessions panel for the student with the given user ID.
     *
     * @param {number} uid User ID of the student to view.
     */
    function tagRepOpenStudent(uid) {
        currentStudent = DATA.find(function(s) {
            return s.userid === uid;
        });
        if (!currentStudent) {
            return;
        }
        renderSessions(currentStudent);
        tagRepNav('sessions');
    }

    /**
     * Render the session cards for a student into the sessions panel.
     *
     * @param {Object} student Student data object.
     */
    function renderSessions(student) {
        var attempts = student.attempts.map(function(a) {
            var scan = a.scan;
            var fmv = scan ? scan.face_match_verified : null;
            var idColor = '#6b7280';
            var idLabel = S.reportFacematchUnverified;
            if (fmv === 1) {
                idColor = '#15803d';
                idLabel = S.reportFacematchVerified;
            } else if (fmv === 0) {
                idColor = '#dc2626';
                idLabel = S.reportFacematchFailed;
            }
            return {
                userid: student.userid, id: a.id, number: a.attempt_num,
                badge: riskBadge(effectiveRisk(a), a.override_valid ? I18n.get('mmr_overridden') : ''),
                summary: buildSummary(a), scan: scan,
                identity: scan ? {color: idColor, label: idLabel,
                    verify: fmv !== 1, fail: fmv !== 0, clear: fmv === 1 || fmv === 0} : null,
                info: [infoRow(S.reportInforowStart, fmtDateTime(a.timestart)),
                    infoRow(S.reportInforowEnd, fmtDateTime(a.timefinish)),
                    infoRow(S.reportInforowDuration, fmtDuration(a.timestart, a.timefinish)),
                    infoRow(S.reportInforowEvents, a.events.length),
                    infoRow(S.reportInforowEvidence, a.screenshots.length)],
                objects: scan && scan.objects ? Object.keys(scan.objects).map(function(cls) {
                    var def = SCAN_VIOLATIONS[cls] || {label: cls, sev: 'medium'};
                    return {label: def.label, color: SEV_COLOR[def.sev], count: scan.objects[cls]};
                }) : [],
                flags: a.events.length > 0 || (scan && scan.suspicious),
                override: a.override_valid, reviewed: a.reviewed, reviewurl: a.review_url,
                events: a.events.length, screenshots: a.screenshots.length,
                deletescan: scan && (scan.video_url || scan.selfie_url),
                deleteurl: CFG2.deleteScanBase + '&userid=' + student.userid
            };
        });
        renderInto('report_sessions', {name: student.name, email: student.email,
            count: attempts.length, attempts: attempts}, el('tagrep-sessions-content'));
    }

    /**
     * Open the flags panel for the given student's attempt.
     *
     * @param {number} uid       User ID of the student.
     * @param {number} attemptId Attempt ID to show flags for.
     */
    function tagRepOpenFlags(uid, attemptId) {
        currentStudent = DATA.find(function(s) {
            return s.userid === uid;
        });
        currentAttempt = currentStudent ?
            currentStudent.attempts.find(function(a) {
                return a.id === attemptId;
            }) :
            null;
        if (!currentAttempt) {
            return;
        }

        el('tagrep-flags-title').textContent =
            currentStudent.name + ' — ' +
            (S.reportPotentialViolations);

        // Show session-start browser/OS info in the subtitle if available.
        var sessionStartEvent = currentAttempt.events.find(function(e) {
            return e.type === 'sessionstart';
        });
        var subText = fmtDateTime(currentAttempt.timestart) +
            '  →  ' + fmtDateTime(currentAttempt.timefinish);
        if (sessionStartEvent && sessionStartEvent.detail) {
            subText += '  ·  💻 ' + sessionStartEvent.detail;
        }
        el('tagrep-flags-sub').textContent = subText;

        currentCats = [];

        var eCounts = {};
        currentAttempt.events.forEach(function(e) {
            if (e.type === 'sessionstart' || e.type === 'faceturn') {
                return; // Informational only — exclude from violation categories
            }
            eCounts[e.type] = (eCounts[e.type] || 0) + 1;
        });
        Object.keys(eCounts).forEach(function(type) {
            var def = VIOLATIONS[type] || {label: type, icon: '⚠', sev: 'medium'};
            currentCats.push({
                id: 'ev_' + type,
                label: def.label,
                icon: def.icon,
                sev: def.sev,
                count: eCounts[type],
                source: 'event',
                // eslint-disable-next-line camelcase -- name used by the PHP side.
                event_type: type,
            });
        });

        var scan = currentAttempt.scan;
        if (scan && scan.objects) {
            Object.keys(scan.objects).forEach(function(cls) {
                var def = SCAN_VIOLATIONS[cls] || {label: cls, icon: '⚠', sev: 'medium'};
                currentCats.push({
                    id: 'sc_' + cls.replace(/\s/g, '_'),
                    label: def.label,
                    icon: def.icon,
                    sev: def.sev,
                    count: scan.objects[cls],
                    source: 'scan',
                    // eslint-disable-next-line camelcase -- name used by the PHP side.
                    scan_class: cls,
                });
            });
        }

        currentCats.sort(function(a, b) {
            return (SEV_ORDER[a.sev] || 9) - (SEV_ORDER[b.sev] || 9);
        });

        renderInto('report_categories', {categories: currentCats.map(function(cat, i) {
            return {index: i, icon: cat.icon, label: cat.label, color: SEV_COLOR[cat.sev],
                count: cat.count, source: cat.source === 'scan' ? S.reportFlagsSourceScan : S.reportFlagsSourceEvent};
        })}, el('tagrep-cat-list'));

        var scanSec = el('tagrep-scan-section');
        var scanVid = el('tagrep-scan-video');
        var earlier = scan && scan.earlier ? scan.earlier : [];
        if (scan && scan.video_url) {
            scanVid.src = scan.video_url;
            scanVid.style.display = '';
            scanSec.style.display = '';
        } else if (earlier.length) {
            scanVid.src = '';
            scanVid.style.display = 'none';
            scanSec.style.display = '';
        } else {
            scanSec.style.display = 'none';
            scanVid.src = '';
        }
        renderEarlierScans(earlier);
        renderScanParts(scan && scan.video_url ? scan.parts : null, scanVid);

        resetViewer();
        tagRepNav('flags');
    }

    /**
     * Under the room scan video: where each part (room, desk, under the desk) starts, as buttons that jump there.
     *
     * @param {Object|null} parts {room: 0, desk: s, under: s}
     * @param {HTMLVideoElement} video The room scan video.
     */
    function renderScanParts(parts, video) {
        var box = el('tagrep-scan-parts');
        if (!box) {
            return;
        }
        box.textContent = '';
        var keys = ['room', 'desk', 'under'].filter(function(k) {
            return parts && typeof parts[k] === 'number';
        });
        if (keys.length < 2) {
            box.style.display = 'none';
            return;
        }
        var hd = document.createElement('span');
        hd.className = 'tagrep-scan-parts-hd';
        hd.textContent = S.reportScanParts;
        box.appendChild(hd);
        keys.forEach(function(k) {
            var t = parts[k];
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm btn-outline-secondary tagrep-scan-part';
            var mm = Math.floor(t / 60);
            var ss = Math.floor(t % 60);
            var names = {room: S.reportScanPartRoom, desk: S.reportScanPartDesk, under: S.reportScanPartUnder};
            b.textContent = names[k] + ' ' + mm + ':' + (ss < 10 ? '0' : '') + ss;
            b.addEventListener('click', function() {
                var jump = function() {
                    try {
                        video.currentTime = t;
                    } catch (e) {
                        // Not seekable yet: the time on the button still tells the reviewer where to look.
                    }
                    var p = video.play();
                    if (p && p.catch) {
                        p.catch(function() {
                            // Autoplay blocked: the video stays at that point.
                        });
                    }
                };
                if (video.readyState >= 1) {
                    jump();
                } else {
                    video.preload = 'metadata';
                    video.addEventListener('loadedmetadata', jump, {once: true});
                    video.load();
                }
            });
            box.appendChild(b);
        });
        box.style.display = '';
    }

    /**
     * List the student's earlier room scans (replaced by a newer scan) under the current room scan video.
     *
     * @param {Array} earlier Earlier scans: {video_url, time, used_attempt, flagged: [labels]}.
     */
    function renderEarlierScans(earlier) {
        var box = el('tagrep-scan-earlier');
        if (!box) {
            return;
        }
        box.textContent = '';
        if (!earlier.length) {
            box.style.display = 'none';
            return;
        }
        box.style.display = '';
        var hd = document.createElement('div');
        hd.className = 'tagrep-earlier-hd';
        hd.textContent = S.reportEarlierScans + ' (' + earlier.length + ')';
        box.appendChild(hd);
        earlier.forEach(function(e) {
            var item = document.createElement('div');
            item.className = 'tagrep-earlier-item';
            var meta = document.createElement('div');
            meta.className = 'tagrep-earlier-meta';
            meta.textContent = fmtDateTime(e.time) + ' · ' +
                (e.used_attempt ? S.reportEarlierScanUsed + ' ' + e.used_attempt : S.reportEarlierScanNotused);
            item.appendChild(meta);
            if (e.flagged && e.flagged.length) {
                var flag = document.createElement('div');
                flag.className = 'tagrep-earlier-flag';
                flag.textContent = '⚠ ' + S.reportEarlierScanFlagged + ': ' + e.flagged.map(function(cls) {
                    return SCAN_VIOLATIONS[cls] && SCAN_VIOLATIONS[cls].label ? SCAN_VIOLATIONS[cls].label : cls;
                }).join(', ');
                item.appendChild(flag);
            }
            if (e.video_url) {
                var v = document.createElement('video');
                v.controls = true;
                v.muted = true;
                v.preload = 'none';
                v.className = 'tagrep-scan-video';
                v.src = e.video_url;
                item.appendChild(v);
            }
            box.appendChild(item);
        });
    }

    /**
     * Reset the carousel to its default (all screenshots, no highlight) state.
     * Requires currentAttempt to be set before calling.
     */
    function resetViewer() {
        el('tagrep-carousel-title').textContent =
            S.reportCarouselEvidenceTitle;
        el('tagrep-carousel-count').textContent = '';
        if (currentAttempt) {
            renderCarousel(null, '');
        } else {
            el('tagrep-carousel').style.display = 'none';
            el('tagrep-carousel-empty').style.display = '';
        }
    }

    /**
     * Render the screenshot carousel for the current attempt.
     * Thumbnails within 90 s of any time in highlightTimes, or whose source equals
     * highlightSource, receive a highlight border; when the category has screenshots of
     * its own source (e.g. a second-screen capture taken once sharing started, minutes
     * after the event), only those are highlighted.
     * Thumbnails within 5 s of any violation event receive a red dot.
     * Clicking a thumbnail opens the lightbox.
     *
     * @param {Array|null} highlightTimes Unix timestamps to highlight around, or null for no filter.
     * @param {string}     note           Optional override text shown in the count area.
     * @param {string|null} [highlightSource] Screenshot source that is always highlighted.
     */
    function renderCarousel(highlightTimes, note, highlightSource) {
        var shots = currentAttempt ? currentAttempt.screenshots : [];
        var studentName = currentStudent ? currentStudent.name : '';

        if (!shots.length) {
            el('tagrep-carousel').style.display = 'none';
            el('tagrep-carousel-empty').style.display = '';
            el('tagrep-carousel-empty').textContent =
                note || (S.reportCarouselEmptyAttempt);
            el('tagrep-carousel-count').textContent = typeof note === 'string' ? note : '';
            return;
        }

        var allEventTimes = currentAttempt.events
            .filter(function(e) {
                return e.type === 'tabswitch' || e.type === 'windowblur' || e.type === 'contextmenu';
            })
            .map(function(e) {
                return e.time;
            });

        var firstHighlightIdx = -1;
        var highlightedCount = 0;
        var thumbnails = [];
        // When the category's event takes its own screenshots (source = event type), show
        // exactly those; the ±90 s window is only for events without a capture of their own.
        var hasSourceShots = !!highlightSource && shots.some(function(s) {
            return s.source === highlightSource;
        });

        shots.forEach(function(shot, idx) {
            var d = new Date(shot.time * 1000);
            var timeStr = d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'});
            var srcLabel = evidenceSourceLabel(shot.source, false, shot.camera);

            var isHighlighted = hasSourceShots
                ? shot.source === highlightSource
                : !!(highlightTimes && highlightTimes.some(function(t) {
                    return Math.abs(shot.time - t) <= (Number(CFG2.timings && CFG2.timings.report_shot_match_seconds) || 90);
                }));
            var isSuspicious = allEventTimes.some(function(t) {
                return Math.abs(shot.time - t) <= 5;
            });

            if (isHighlighted) {
                highlightedCount++;
                if (firstHighlightIdx === -1) {
                    firstHighlightIdx = idx;
                }
            }

            var cls = 'tagrep-carousel-thumb' + (isHighlighted ? ' tagrep-carousel-thumb--highlight' : '');

            thumbnails.push({"class": cls, index: idx, suspicious: isSuspicious,
                url: shot.url, time: timeStr, source: srcLabel, name: studentName});
        });

        var rendered = renderInto('report_carousel', {thumbnails: thumbnails}, el('tagrep-carousel'));
        el('tagrep-carousel').style.display = '';
        el('tagrep-carousel-empty').style.display = 'none';

        if (typeof note === 'string' && note) {
            el('tagrep-carousel-count').textContent = note;
        } else if (highlightTimes && highlightedCount > 0) {
            el('tagrep-carousel-count').textContent =
                I18n.get('report_flagged_count', {flagged: highlightedCount, total: shots.length});
        } else {
            el('tagrep-carousel-count').textContent =
                I18n.get('report_screenshot_count', shots.length);
        }

        rendered.then(function() {
        // The flags panel opens below the session cards: bring it into view.
        var flagsPanel = el('tagrep-panel-flags');
        if (flagsPanel && flagsPanel.scrollIntoView) {
            flagsPanel.scrollIntoView({behavior: 'smooth', block: 'start'});
        }
        if (firstHighlightIdx !== -1) {
            var firstEl = el('tagrep-thumb-' + firstHighlightIdx);
            if (firstEl) {
                firstEl.scrollIntoView({behavior: 'smooth', block: 'nearest'});
            }
        }
            return;
        }).catch(Notification.exception);
    }

    /**
     * Open the lightbox with the screenshot at the given index.
     *
     * @param {number} idx Index into the current attempt's screenshots array.
     */
    function tagRepOpenLightbox(idx) {
        var shots = currentAttempt ? currentAttempt.screenshots : [];
        var shot = shots[idx];
        if (!shot) {
            return;
        }
        var d = new Date(shot.time * 1000);
        var timeStr = d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'});
        var srcLabel = evidenceSourceLabel(shot.source, true, shot.camera);

        el('tagrep-lightbox-img').src = shot.url;
        el('tagrep-lightbox-caption').textContent =
            srcLabel + ' · ' + timeStr +
            (currentStudent ? ' · ' + currentStudent.name : '');
        el('tagrep-lightbox').style.display = 'flex';
    }

    /**
     * Close the lightbox.
     */
    function tagRepCloseLightbox() {
        el('tagrep-lightbox').style.display = 'none';
        el('tagrep-lightbox-img').src = '';
    }

    /**
     * Select and activate a violation category, highlighting its screenshots in the carousel.
     *
     * @param {number} idx Index into the currentCats array.
     */
    function tagRepSelectCat(idx) {
        currentCats.forEach(function(_, i) {
            var el2 = el('tagrep-cat-' + i);
            if (el2) {
                el2.className = 'tagrep-cat-item' + (i === idx ? ' tagrep-cat-item--active' : '');
            }
        });

        var cat = currentCats[idx];
        if (!cat || !currentAttempt) {
            return;
        }
        el('tagrep-carousel-title').textContent = cat.icon + '  ' + cat.label;

        var highlightTimes = null;
        var highlightSource = null;
        var note = '';

        if (cat.source === 'event') {
            highlightSource = cat.event_type;
            highlightTimes = currentAttempt.events
                .filter(function(e) {
                    return e.type === cat.event_type;
                })
                .map(function(e) {
                    return e.time;
                });
            if (cat.event_type === 'contextmenu') {
                note = S.reportContextmenuNote || '';
            }
        } else if (cat.source === 'scan') {
            var hasVid = currentAttempt.scan && currentAttempt.scan.video_url;
            note = hasVid
                ? (S.reportScanEvidenceInVideo)
                : (S.reportScanNoVideo);
        }

        renderCarousel(highlightTimes, note, highlightSource);
    }

    /**
     * Set or clear the "valid override" flag for an attempt via AJAX.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     * @param {number} override  1 to mark valid, 0 to clear override.
     */
    function tagRepSetOverride(uid, attemptId, override) {
        var msg = override
            ? S.reportConfirmMarkValid
            : S.reportConfirmClearOverride;
        confirmAction(msg).then(function() {
            tagRepSetOverrideConfirmed(uid, attemptId, override);
            return;
        }).catch(function() {
            // Cancelled: nothing to do.
        });
    }

    /**
     * Save the validity override after the teacher confirmed.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     * @param {number} override  1 to mark valid, 0 to clear override.
     */
    function tagRepSetOverrideConfirmed(uid, attemptId, override) {
        var fd = new FormData();
        fd.append('attemptid', attemptId);
        fd.append('override', override ? 1 : 0);
        fd.append('sesskey', CFG2.sesskey);

        fetch(CFG2.setOverrideUrl, {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                if (data.status === 'ok') {
                    DATA.forEach(function(s) {
                        if (s.userid === uid) {
                            s.attempts.forEach(function(a) {
                                if (a.id === attemptId) {
                                    // eslint-disable-next-line camelcase -- name used by the PHP side.
                                    a.override_valid = !!override;
                                }
                            });
                        }
                    });
                    renderStudentList(DATA);
                    if (currentStudent && currentStudent.userid === uid) {
                        renderSessions(currentStudent);
                    }
                } else {
                    showError(I18n.get('report_error', data.message || I18n.get('report_unknown_error')));
                }
                return;
            })
            .catch(function() {
                showError(I18n.get('ui_network_error_saving_override'));
            });
    }

    /**
     * Delete all screenshots for an attempt via AJAX and update local state.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     */
    function tagRepDeleteScreenshots(uid, attemptId) {
        confirmAction(S.reportConfirmDeleteEvidence).then(function() {
            tagRepDeleteScreenshotsConfirmed(uid, attemptId);
            return;
        }).catch(function() {
            // Cancelled: nothing to do.
        });
    }

    /**
     * Delete the screenshots after the teacher confirmed.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     */
    function tagRepDeleteScreenshotsConfirmed(uid, attemptId) {
        var fd = new FormData();
        fd.append('attemptid', attemptId);
        fd.append('sesskey', CFG2.sesskey);

        fetch(CFG2.deleteShotsUrl, {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                if (data.status === 'ok') {
                    DATA.forEach(function(s) {
                        if (s.userid === uid) {
                            s.attempts.forEach(function(a) {
                                if (a.id === attemptId) {
                                    a.screenshots = [];
                                }
                            });
                        }
                    });
                    if (currentStudent && currentStudent.userid === uid) {
                        renderSessions(currentStudent);
                    }
                } else {
                    showError(I18n.get('report_error', data.message || I18n.get('report_unknown_error')));
                }
                return;
            })
            .catch(function() {
                showError(I18n.get('ui_network_error_deleting_screenshots'));
            });
    }

    /**
     * Delete all logged events for an attempt via AJAX and reset its risk state.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     */
    function tagRepDeleteEvents(uid, attemptId) {
        confirmAction(S.reportConfirmDeleteEvents).then(function() {
            tagRepDeleteEventsConfirmed(uid, attemptId);
            return;
        }).catch(function() {
            // Cancelled: nothing to do.
        });
    }

    /**
     * Delete the events after the teacher confirmed.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     */
    function tagRepDeleteEventsConfirmed(uid, attemptId) {
        var fd = new FormData();
        fd.append('attemptid', attemptId);
        fd.append('sesskey', CFG2.sesskey);

        fetch(CFG2.deleteEventsUrl, {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                if (data.status === 'ok') {
                    DATA.forEach(function(s) {
                        if (s.userid === uid) {
                            s.attempts.forEach(function(a) {
                                if (a.id === attemptId) {
                                    a.events = [];
                                    // eslint-disable-next-line camelcase -- name used by the PHP side.
                                    a.risk_score = 0;
                                    // eslint-disable-next-line camelcase -- name used by the PHP side.
                                    a.risk_level = 'valid';
                                }
                            });
                        }
                    });
                    renderStudentList(DATA);
                    if (currentStudent && currentStudent.userid === uid) {
                        renderSessions(currentStudent);
                    }
                } else {
                    showError(I18n.get('report_error', data.message || I18n.get('report_unknown_error')));
                }
                return;
            })
            .catch(function() {
                showError(I18n.get('ui_network_error_deleting_events'));
            });
    }

    /**
     * Toggle the "reviewed" flag for an attempt.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     * @param {number} reviewed  1 to mark reviewed, 0 to clear.
     */
    function tagRepSetReviewed(uid, attemptId, reviewed) {
        var fd = new FormData();
        fd.append('attemptid', attemptId);
        fd.append('reviewed', reviewed ? 1 : 0);
        fd.append('sesskey', CFG2.sesskey);

        fetch(CFG2.setReviewedUrl, {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                if (data.status === 'ok') {
                    DATA.forEach(function(s) {
                        if (s.userid === uid) {
                            s.attempts.forEach(function(a) {
                                if (a.id === attemptId) {
                                    a.reviewed = !!reviewed;
                                }
                            });
                        }
                    });
                    if (currentStudent && currentStudent.userid === uid) {
                        renderSessions(currentStudent);
                    }
                } else {
                    showError(I18n.get('report_error', data.message || I18n.get('report_unknown_error')));
                }
                return;
            })
            .catch(function() {
                showError(I18n.get('ui_network_error_saving_reviewed_status'));
            });
    }

    /**
     * Set or clear the manual identity-verification flag on a student's scan record.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID (used server-side to resolve the scan row).
     * @param {number} value     1 = verified, 0 = failed, -1 = clear.
     */
    function tagRepSetIdentity(uid, attemptId, value) {
        var fd = new FormData();
        fd.append('attemptid', attemptId);
        fd.append('value', value);
        fd.append('sesskey', CFG2.sesskey);

        fetch(CFG2.setIdentityUrl, {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function(r) {
                return r.json();
            })
            .then(function(data) {
                if (data.status === 'ok') {
                    var newVal = (value === -1) ? null : value;
                    DATA.forEach(function(s) {
                        if (s.userid === uid) {
                            s.attempts.forEach(function(a) {
                                if (a.scan) {
                                    // eslint-disable-next-line camelcase -- name used by the PHP side.
                                    a.scan.face_match_verified = newVal;
                                }
                            });
                        }
                    });
                    if (currentStudent && currentStudent.userid === uid) {
                        renderSessions(currentStudent);
                    }
                } else {
                    showError(I18n.get('report_error', data.message || I18n.get('report_unknown_error')));
                }
                return;
            })
            .catch(function() {
                showError(I18n.get('ui_network_error_saving_identity_status'));
            });
    }

    /**
     * Show an error in a Moodle dialogue (instead of the browser's alert box).
     *
     * @param {string} message Message text.
     */
    function showError(message) {
        Str.get_string('error', 'core').then(function(title) {
            return Notification.alert(title, message);
        }).catch(Notification.exception);
    }

    /**
     * Ask for confirmation in a Moodle dialogue (instead of the browser's confirm box).
     *
     * @param {string} message Question to show.
     * @returns {Promise} Resolved on "Yes", rejected on cancel.
     */
    function confirmAction(message) {
        return Str.get_strings([
            {key: 'confirm', component: 'core'},
            {key: 'yes', component: 'core'},
        ]).then(function(strs) {
            return Notification.saveCancelPromise(strs[0], message, strs[1]);
        });
    }

    return {
        /** Initialise using the server configuration. */
        init: function() {
            var data = null;
            return I18n.load().then(function() {
            var cfg = JSON.parse(document.getElementById('tagproctoring-report-config')?.textContent || '{}');
            // Student data may be passed inline or embedded in a <script id="tagrep-data"> tag
            // (the latter avoids Moodle's 1024-char js_call_amd argument limit).
            if (data === null || data === undefined) {
                var elData = document.getElementById('tagrep-data');
                data = elData ? JSON.parse(elData.textContent) : [];
            }
            DATA = data;
            CFG2 = cfg;

            // Expose functions needed by inline onclick handlers in the HTML.
            window.tagRepNav = tagRepNav;
            window.tagRepSearch = tagRepSearch;
            window.tagRepOpenStudent = tagRepOpenStudent;
            window.tagRepOpenFlags = tagRepOpenFlags;
            window.tagRepSelectCat = tagRepSelectCat;
            window.tagRepOpenLightbox = tagRepOpenLightbox;
            window.tagRepCloseLightbox = tagRepCloseLightbox;
            window.tagRepSetOverride = tagRepSetOverride;
            window.tagRepDeleteScreenshots = tagRepDeleteScreenshots;
            window.tagRepDeleteEvents = tagRepDeleteEvents;
            window.tagRepSetReviewed = tagRepSetReviewed;
            window.tagRepSetIdentity = tagRepSetIdentity;

            var comp = 'quizaccess_tagproctoring';
            return Str.get_strings([
                // VIOLATIONS labels (indices 0–15)
                {key: 'violation_tabswitch', component: comp},
                {key: 'violation_windowblur', component: comp},
                {key: 'violation_visibilityhidden', component: comp},
                {key: 'violation_fullscreenexit', component: comp},
                {key: 'violation_screenshare', component: comp},
                {key: 'violation_screensharestop', component: comp},
                {key: 'violation_multiplescreen', component: comp},
                {key: 'violation_copypaste', component: comp},
                {key: 'violation_contextmenu', component: comp},
                {key: 'violation_devtools', component: comp},
                {key: 'violation_capabilitywarning', component: comp},
                {key: 'violation_nocamera', component: comp},
                {key: 'violation_noface', component: comp},
                {key: 'violation_faceaway', component: comp},
                {key: 'violation_faceturn', component: comp},
                {key: 'violation_multiplefaces', component: comp},
                // SCAN_VIOLATIONS labels (indices 16–23)
                {key: 'scan_violation_cellphone', component: comp},
                {key: 'scan_violation_book', component: comp},
                {key: 'scan_violation_tablet', component: comp},
                {key: 'scan_violation_remote', component: comp},
                {key: 'scan_violation_extraperson', component: comp},
                {key: 'scan_violation_faceturned', component: comp},
                {key: 'scan_violation_noface', component: comp},
                {key: 'scan_violation_multiplefaces', component: comp},
                // Risk labels (indices 24–26)
                {key: 'risklabel_invalid', component: comp},
                {key: 'risklabel_review', component: comp},
                {key: 'risklabel_valid', component: comp},
                // Evidence source labels (indices 27–36)
                {key: 'evidence_screen', component: comp},
                {key: 'evidence_screen_tabswitch', component: comp},
                {key: 'evidence_screen_windowblur', component: comp},
                {key: 'evidence_screen_contextmenu', component: comp},
                {key: 'evidence_webcam', component: comp},
                {key: 'evidence_webcam_faceaway', component: comp},
                {key: 'evidence_webcam_faceturn', component: comp},
                {key: 'evidence_screencapture', component: comp},
                {key: 'evidence_webcamcapture', component: comp},
                {key: 'evidence_default', component: comp},
                // Session summary (indices 37–53)
                {key: 'summary_session', component: comp},
                {key: 'summary_noviolations', component: comp},
                {key: 'summary_violations_prefix', component: comp},
                {key: 'summary_label_tabswitch', component: comp},
                {key: 'summary_label_visibilityhidden', component: comp},
                {key: 'summary_label_windowblur', component: comp},
                {key: 'summary_label_fullscreenexit', component: comp},
                {key: 'summary_label_screenshare', component: comp},
                {key: 'summary_label_screensharestop', component: comp},
                {key: 'summary_label_multiplescreen', component: comp},
                {key: 'summary_label_copypaste', component: comp},
                {key: 'summary_label_devtools', component: comp},
                {key: 'summary_label_faceaway', component: comp},
                {key: 'summary_label_noface', component: comp},
                {key: 'summary_label_multiplefaces', component: comp},
                {key: 'summary_label_contextmenu', component: comp},
                {key: 'summary_label_capabilitywarning', component: comp},
                // Report info rows (indices 54–58)
                {key: 'report_inforow_start', component: comp},
                {key: 'report_inforow_end', component: comp},
                {key: 'report_inforow_duration', component: comp},
                {key: 'report_inforow_events', component: comp},
                {key: 'report_inforow_evidence', component: comp},
                // Labels (indices 59–65)
                {key: 'report_action_view_sessions', component: comp},
                {key: 'report_label_selfie', component: comp},
                {key: 'report_label_idphoto', component: comp},
                {key: 'report_label_attempt_num', component: comp},
                {key: 'report_facematch_verified', component: comp},
                {key: 'report_facematch_failed', component: comp},
                {key: 'report_facematch_unverified', component: comp},
                // Action buttons (indices 66–74)
                {key: 'report_action_view_flags', component: comp},
                {key: 'report_action_mark_valid', component: comp},
                {key: 'report_action_clear_override', component: comp},
                {key: 'report_action_mark_reviewed', component: comp},
                {key: 'report_action_reviewed_undo', component: comp},
                {key: 'report_action_quiz_results', component: comp},
                {key: 'report_action_delete_events', component: comp},
                {key: 'report_action_delete_evidence', component: comp},
                {key: 'report_action_delete_scan', component: comp},
                // Flags panel (indices 75–78)
                {key: 'report_flags_no_violations', component: comp},
                {key: 'report_flags_source_scan', component: comp},
                {key: 'report_flags_source_event', component: comp},
                {key: 'report_potential_violations', component: comp},
                // Carousel (indices 79–80)
                {key: 'report_carousel_evidence_title', component: comp},
                {key: 'report_carousel_empty_attempt', component: comp},
                // Scan/contextmenu notes (indices 81–83)
                {key: 'report_scan_evidence_in_video', component: comp},
                {key: 'report_scan_no_video', component: comp},
                {key: 'report_contextmenu_note', component: comp},
                // Confirm dialogs (indices 84–87)
                {key: 'report_confirm_mark_valid', component: comp},
                {key: 'report_confirm_clear_override', component: comp},
                {key: 'report_confirm_delete_evidence', component: comp},
                {key: 'report_confirm_delete_events', component: comp},
                // Identity verification buttons (indices 88–89)
                {key: 'report_identity_mark_verified', component: comp},
                {key: 'report_identity_mark_failed', component: comp},
                {key: 'report_seconds', component: comp},
                {key: 'summary_label_faceturn', component: comp},
                {key: 'evidence_webcam_periodic', component: comp},
                {key: 'evidence_webcam_multiplefaces', component: comp},
                {key: 'evidence_screen_multiplescreen', component: comp},
                {key: 'evidence_screen_copypaste', component: comp},
                {key: 'evidence_screen_devtools', component: comp},
                {key: 'evidence_screen_fullscreenexit', component: comp},
                {key: 'evidence_webcam_screensharestop', component: comp},
                {key: 'evidence_webcam_noscreen', component: comp},
                // Earlier room scans.
                {key: 'report_earlier_scans', component: comp},
                {key: 'report_earlier_scan_used', component: comp},
                {key: 'report_earlier_scan_notused', component: comp},
                {key: 'report_earlier_scan_flagged', component: comp},
                // Room scan parts.
                {key: 'report_scan_parts', component: comp},
                {key: 'report_scan_part_room', component: comp},
                {key: 'report_scan_part_desk', component: comp},
                {key: 'report_scan_part_under', component: comp},
            ]);
            }).then(function(strs) {
                var i = 0;
                // VIOLATIONS labels.
                VIOLATIONS.tabswitch.label = strs[i++];
                VIOLATIONS.windowblur.label = strs[i++];
                VIOLATIONS.visibilityhidden.label = strs[i++];
                VIOLATIONS.fullscreenexit.label = strs[i++];
                VIOLATIONS.screenshare.label = strs[i++];
                VIOLATIONS.screensharestop.label = strs[i++];
                VIOLATIONS.multiplescreen.label = strs[i++];
                VIOLATIONS.copypaste.label = strs[i++];
                VIOLATIONS.contextmenu.label = strs[i++];
                VIOLATIONS.devtools.label = strs[i++];
                VIOLATIONS.capabilitywarning.label = strs[i++];
                VIOLATIONS.nocamera.label = strs[i++];
                VIOLATIONS.noface.label = strs[i++];
                VIOLATIONS.faceaway.label = strs[i++];
                VIOLATIONS.faceturn.label = strs[i++];
                VIOLATIONS.multiplefaces.label = strs[i++];
                // SCAN_VIOLATIONS labels.
                SCAN_VIOLATIONS['cell phone'].label = strs[i++];
                SCAN_VIOLATIONS.book.label = strs[i++];
                SCAN_VIOLATIONS.tablet.label = strs[i++];
                SCAN_VIOLATIONS.remote.label = strs[i++];
                SCAN_VIOLATIONS.extra_person.label = strs[i++];
                SCAN_VIOLATIONS.face_turned.label = strs[i++];
                SCAN_VIOLATIONS.no_face.label = strs[i++];
                SCAN_VIOLATIONS.multiple_faces.label = strs[i++];
                // Risk labels.
                RISK_LABEL.invalid = strs[i++];
                RISK_LABEL.review = strs[i++];
                RISK_LABEL.valid = strs[i++];
                // Evidence source labels.
                S.evidenceScreen = strs[i++];
                S.evidenceScreenTabswitch = strs[i++];
                S.evidenceScreenWindowblur = strs[i++];
                S.evidenceScreenContextmenu = strs[i++];
                S.evidenceWebcam = strs[i++];
                S.evidenceWebcamFaceaway = strs[i++];
                S.evidenceWebcamFaceturn = strs[i++];
                S.evidenceScreencapture = strs[i++];
                S.evidenceWebcamcapture = strs[i++];
                S.evidenceDefault = strs[i++];
                // Session summary.
                S.summarySession = strs[i++];
                S.summaryNoviolations = strs[i++];
                S.summaryViolationsPrefix = strs[i++];
                S.summaryLabelTabswitch = strs[i++];
                S.summaryLabelVisibilityhidden = strs[i++];
                S.summaryLabelWindowblur = strs[i++];
                S.summaryLabelFullscreenexit = strs[i++];
                S.summaryLabelScreenshare = strs[i++];
                S.summaryLabelScreensharestop = strs[i++];
                S.summaryLabelMultiplescreen = strs[i++];
                S.summaryLabelCopypaste = strs[i++];
                S.summaryLabelDevtools = strs[i++];
                S.summaryLabelFaceaway = strs[i++];
                S.summaryLabelNoface = strs[i++];
                S.summaryLabelMultiplefaces = strs[i++];
                S.summaryLabelContextmenu = strs[i++];
                S.summaryLabelCapabilitywarning = strs[i++];
                // Report info rows.
                S.reportInforowStart = strs[i++];
                S.reportInforowEnd = strs[i++];
                S.reportInforowDuration = strs[i++];
                S.reportInforowEvents = strs[i++];
                S.reportInforowEvidence = strs[i++];
                // Labels.
                S.reportActionViewSessions = strs[i++];
                S.reportLabelSelfie = strs[i++];
                S.reportLabelIdphoto = strs[i++];
                S.reportLabelAttemptNum = strs[i++];
                S.reportFacematchVerified = strs[i++];
                S.reportFacematchFailed = strs[i++];
                S.reportFacematchUnverified = strs[i++];
                // Action buttons.
                S.reportActionViewFlags = strs[i++];
                S.reportActionMarkValid = strs[i++];
                S.reportActionClearOverride = strs[i++];
                S.reportActionMarkReviewed = strs[i++];
                S.reportActionReviewedUndo = strs[i++];
                S.reportActionQuizResults = strs[i++];
                S.reportActionDeleteEvents = strs[i++];
                S.reportActionDeleteEvidence = strs[i++];
                S.reportActionDeleteScan = strs[i++];
                // Flags panel.
                S.reportFlagsNoViolations = strs[i++];
                S.reportFlagsSourceScan = strs[i++];
                S.reportFlagsSourceEvent = strs[i++];
                S.reportPotentialViolations = strs[i++];
                // Carousel.
                S.reportCarouselEvidenceTitle = strs[i++];
                S.reportCarouselEmptyAttempt = strs[i++];
                // Scan/contextmenu notes.
                S.reportScanEvidenceInVideo = strs[i++];
                S.reportScanNoVideo = strs[i++];
                S.reportContextmenuNote = strs[i++];
                // Confirm dialogs.
                S.reportConfirmMarkValid = strs[i++];
                S.reportConfirmClearOverride = strs[i++];
                S.reportConfirmDeleteEvidence = strs[i++];
                S.reportConfirmDeleteEvents = strs[i++];
                // Identity verification buttons.
                S.reportIdentityMarkVerified = strs[i++];
                S.reportIdentityMarkFailed = strs[i++];
                S.reportSeconds = strs[i++];
                S.summaryLabelFaceturn = strs[i++];
                S.evidenceWebcamPeriodic = strs[i++];
                S.evidenceWebcamMultiplefaces = strs[i++];
                S.evidenceScreenMultiplescreen = strs[i++];
                S.evidenceScreenCopypaste = strs[i++];
                S.evidenceScreenDevtools = strs[i++];
                S.evidenceScreenFullscreenexit = strs[i++];
                S.evidenceWebcamScreensharestop = strs[i++];
                S.evidenceWebcamNoscreen = strs[i++];
                S.reportEarlierScans = strs[i++];
                S.reportEarlierScanUsed = strs[i++];
                S.reportEarlierScanNotused = strs[i++];
                S.reportEarlierScanFlagged = strs[i++];
                S.reportScanParts = strs[i++];
                S.reportScanPartRoom = strs[i++];
                S.reportScanPartDesk = strs[i++];
                S.reportScanPartUnder = strs[i++];

                renderStudentList(DATA);
                return;
            });
        }
    };
});
