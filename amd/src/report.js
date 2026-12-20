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

define("quizaccess_tagproctoring/report", ['core/str', 'core/templates', 'core/notification', 'quizaccess_tagproctoring/strings',
    'core/modal', 'core/modal_events'],
function(Str, Templates, Notification, I18n, Modal, ModalEvents) {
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
        writingtool:      {label: '', icon: '✍', sev: 'high'},
        aiextension:      {label: '', icon: '🤖', sev: 'high'},
        contextmenu:      {label: '', icon: '🖱', sev: 'low'},
        devtools:         {label: '', icon: '🔧', sev: 'high'},
        capabilitywarning: {label: '', icon: '⚠', sev: 'medium'},
        nocamera:         {label: '', icon: '📷', sev: 'high'},
        noface:           {label: '', icon: '🚫', sev: 'high'},
        faceaway:         {label: '', icon: '👤', sev: 'low'},
        faceturn:         {label: '', icon: '👤', sev: 'low'},
        faceturnrepeat:   {label: '', icon: '👤', sev: 'medium'},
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
        'clear_phone':   {label: '', icon: '📱', sev: 'critical'},
        'camera_not_turned': {label: '', icon: '🎥', sev: 'medium'},
        'earlier_phone': {label: '', icon: '📱', sev: 'high'},
        'scan_not_checked': {label: '', icon: '🔍', sev: 'high'},
        'room_not_shown': {label: '', icon: '🔄', sev: 'medium'},
        'second_screen': {label: '', icon: '🖥️', sev: 'medium'},
        'camera_sideways': {label: '', icon: '↪️', sev: 'low'},
    };

    var SEV_COLOR = {critical: '#b91c1c', high: '#b45309', medium: '#1d4ed8', low: '#4b5563'};
    // Session summary chips: light background, dark text (same family as the rating badges).
    var SEV_CHIP = {
        critical: {bg: '#fde2e5', fg: '#a0172b', bd: '#f5b5bf'},
        high: {bg: '#fff0d1', fg: '#7a4a00', bd: '#f0cf8c'},
        medium: {bg: '#e8eefb', fg: '#1e3a8a', bd: '#c3d1ee'},
        low: {bg: '#f1f3f5', fg: '#374151', bd: '#d9dde3'}
    };
    var RISK_COLOR = {invalid: '#dc2626', review: '#b45309', valid: '#15803d', checking: '#6b7280'};
    var RISK_LABEL = {invalid: '', review: '', valid: '', checking: ''};
    var SEV_ORDER = {critical: 0, high: 1, medium: 2, low: 3};
    // Events that are information only: never counted as violations.
    // Build 2026121207: a single short look to the side ("faceturn") and the time back on camera after the
    // face block ("faceback") are information too; the turned-head pattern is "faceturnrepeat".
    var INFO_EVENTS = ['sessionstart', 'selfiequality', 'idphotoquality', 'briefblur', 'multiplescreenoff',
        'copyinexam', 'pasteinexam', 'extdiag', 'faceturn', 'faceback', 'rightclickanswer',
        'writingtoolfound'];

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
        var webcamSources = ['webcam', 'faceaway', 'faceturn', 'faceturnrepeat', 'periodic', 'multiplefaces',
            'screensharestop'];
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
            faceturnrepeat: S.evidenceWebcamFaceturnrepeat,
            periodic:    S.evidenceWebcamPeriodic,
            multiplefaces: S.evidenceWebcamMultiplefaces,
            multiplescreen: S.evidenceScreenMultiplescreen,
            copypaste:   S.evidenceScreenCopypaste,
            writingtool: S.evidenceScreenWritingtool,
            aiextension: S.evidenceScreenAiextension,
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
     * Return the effective risk level for an attempt, accounting for overrides and for the AI review, which can only
     * ask for a review (same rule as aireview_runs::combine() in PHP).
     *
     * @param {Object} a Attempt data object.
     * @returns {string} Risk level: 'valid', 'checking', 'review', or 'invalid'.
     */
    function effectiveRisk(a) {
        if (a.override_valid) {
            return 'valid';
        }
        return (a.risk_level === 'valid' && a.ai && a.ai.effect) || a.risk_level;
    }

    /**
     * Keep the totals above the list in step with the attempts.
     */
    function updateStats() {
        var totals = {invalid: 0, review: 0, valid: 0, checking: 0};
        DATA.forEach(function(s) {
            s.attempts.forEach(function(a) {
                totals[effectiveRisk(a)]++;
            });
        });
        Object.keys(totals).forEach(function(level) {
            el('tagrep-stat-' + level).textContent = totals[level];
        });
        el('tagrep-stat-checking-box').classList.toggle('tagrep-bc-hide', !totals.checking);
    }

    /**
     * Return the worst risk level across all attempts for a student.
     *
     * @param {Object} s Student data object with an attempts array.
     * @returns {string} Worst risk level.
     */
    function overallRisk(s) {
        var order = ['valid', 'checking', 'review', 'invalid'];
        return order[Math.max.apply(null, s.attempts.map(function(a) {
            return order.indexOf(effectiveRisk(a));
        }))];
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
     * Reviewer note for a photo check ("selfiequality" / "idphotoquality" event, information only).
     *
     * @param {Array} events Attempt events.
     * @param {string} kind 'selfie' or 'idphoto'.
     * @returns {string} Note, or '' when the photo passed first time.
     */
    function photoCheckText(events, kind) {
        var ev = events.filter(function(e) {
            return e.type === kind + 'quality';
        }).pop();
        if (!ev || !ev.detail) {
            return '';
        }
        var info = {};
        String(ev.detail).split(';').forEach(function(pair) {
            var kv = pair.split('=');
            info[kv[0]] = kv[1];
        });
        var refused = parseInt(info.refused, 10) || 0;
        var texts = kind === 'selfie' ?
            {low: S.reportSelfieLow, refused: S.reportSelfieRefused} :
            {low: S.reportIdphotoLow, refused: S.reportIdphotoRefused};
        var text = info.low === '1' ? texts.low : texts.refused;
        return refused ? text.split('{$a}').join(String(refused)) : '';
    }

    /**
     * Summary label for a second monitor: the plugin blocks the exam until it is disconnected, so say
     * so and for how long ("multiplescreenoff" events, blocked=N seconds).
     *
     * @param {Array} events Attempt events.
     * @returns {string}
     */
    function multiScreenLabel(events) {
        var blocked = 0;
        var off = 0;
        events.forEach(function(e) {
            if (e.type === 'multiplescreenoff') {
                off++;
                var m = /blocked=(\d+)/.exec(String(e.detail || ''));
                blocked += m ? parseInt(m[1], 10) : 0;
            }
        });
        if (!off) {
            return S.summaryMultiplescreenNotoff;
        }
        // FmtDuration(start, end) is falsy-guarded: pass 1..N so 0 s never shows '—'.
        return S.summaryMultiplescreenBlocked.split('{$a}').join(fmtDuration(1, 1 + Math.max(1, blocked)));
    }

    /**
     * Reviewer note for brief clicks outside the exam (information only), e.g. on Chrome's sharing bar.
     *
     * @param {Array} events Attempt events.
     * @returns {string} Note, or ''.
     */
    function briefBlurText(events) {
        var n = events.filter(function(e) {
            return e.type === 'briefblur';
        }).length;
        return n ? S.reportBriefblurNote.split('{$a}').join(String(n)) : '';
    }

    /**
     * Reviewer notes for the face checks (build 2026121207, information only): short looks to the side,
     * and how often / how long the exam was blocked because no face was on the camera.
     *
     * @param {Array} events Attempt events.
     * @returns {string} Note, or ''.
     */
    function faceInfoText(events) {
        var notes = [];
        var turns = events.filter(function(e) {
            return e.type === 'faceturn';
        }).length;
        if (turns) {
            notes.push(S.reportFaceturnNote.split('{$a}').join(String(turns)));
        }
        var longest = 0;
        var backs = events.filter(function(e) {
            if (e.type !== 'faceback') {
                return false;
            }
            var m = /away=(\d+)/.exec(e.detail || '');
            longest = Math.max(longest, m ? parseInt(m[1], 10) : 0);
            return true;
        }).length;
        if (backs) {
            notes.push(S.reportFacebackNote.split('{$a->count}').join(String(backs))
                .split('{$a->longest}').join(fmtDuration(1, 1 + Math.max(1, longest))));
        }
        return notes.join('  ·  ');
    }

    /**
     * Reviewer note for copy and paste inside the exam (information only, 1.0.24).
     *
     * @param {Array} events Attempt events.
     * @returns {string} Note, or ''.
     */
    function examClipboardText(events) {
        var notes = [];
        [['copyinexam', S.reportCopyinexamNote], ['pasteinexam', S.reportPasteinexamNote],
            ['rightclickanswer', S.reportRightclickanswerNote],
            ['writingtoolfound', S.reportWritingtoolfoundNote]].forEach(function(pair) {
            var n = events.filter(function(e) {
                return e.type === pair[0];
            }).length;
            if (n) {
                notes.push(pair[1].split('{$a}').join(String(n)));
            }
        });
        return notes.join('  ·  ');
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
            if (INFO_EVENTS.indexOf(e.type) === -1) {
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
            writingtool:       S.summaryLabelWritingtool,
            aiextension:       S.summaryLabelAiextension,
            devtools:          S.summaryLabelDevtools,
            faceaway:          S.summaryLabelFaceaway,
            faceturn:          S.summaryLabelFaceturn,
            faceturnrepeat:    S.summaryLabelFaceturnrepeat,
            noface:            S.summaryLabelNoface,
            multiplefaces:     S.summaryLabelMultiplefaces,
            contextmenu:       S.summaryLabelContextmenu,
            capabilitywarning: S.summaryLabelCapabilitywarning,
        };

        // High-risk first, then medium/low.
        var order = ['screenshare', 'multiplescreen', 'screensharestop', 'multiplefaces',
                     'fullscreenexit', 'tabswitch', 'windowblur', 'visibilityhidden',
                     'faceaway', 'faceturnrepeat', 'faceturn', 'noface', 'capabilitywarning', 'writingtool', 'aiextension',
                     'copypaste', 'devtools',
                     'contextmenu'];
        order.forEach(function(t) {
            if (counts[t]) {
                var n = counts[t];
                var lbl = LABELS[t] || t;
                if (t === 'multiplescreen') {
                    lbl = multiScreenLabel(attempt.events);
                }
                parts.push(n + ' ' + lbl);
            }
        });

        var scan = attempt.scan;
        var suspChips = [];
        if (scan && scan.objects) {
            Object.keys(scan.objects).forEach(function(cls) {
                var def = SCAN_VIOLATIONS[cls] || {label: cls, sev: 'high'};
                var n = parseInt(scan.objects[cls], 10) || 0;
                var chip = SEV_CHIP[def.sev] || SEV_CHIP.high;
                suspChips.push({bg: chip.bg, fg: chip.fg, bd: chip.bd, label: def.label + (n > 1 ? ' ×' + n : '')});
            });
        }

        var dispRisk = effectiveRisk(attempt);
        var riskColor = RISK_COLOR[dispRisk];
        var riskIcon = {invalid: '❌', review: '⚠️', checking: '⏳'}[dispRisk] || '✅';
        var riskTxt = riskIcon + ' ' + RISK_LABEL[dispRisk];
        if (attempt.risk_score) {
            riskTxt += ' (' + attempt.risk_score + '/100)';
        }

        var body = parts.length
            ? (S.summaryViolationsPrefix) + ' ' + parts.join(', ') + '.'
            : (S.summaryNoviolations);
        // Photo check notes (information only): the reviewer should look at a photo accepted as low quality.
        ['selfie', 'idphoto'].forEach(function(kind) {
            var photoNote = photoCheckText(attempt.events, kind);
            if (photoNote) {
                body += ' 📷 ' + photoNote + '.';
            }
        });
        var briefNote = briefBlurText(attempt.events);
        if (briefNote) {
            body += ' ℹ️ ' + briefNote + '.';
        }

        // Gaps in the alive signal of the exam monitor (build 2026121218).
        if (attempt.alive && attempt.alive.gaps && attempt.alive.gaps.length) {
            body += ' ⏸️ ' + I18n.get('report_alive_summary', {on: attempt.alive.on, total: attempt.alive.total}) + '.';
        }

        // What the AI review saw, or that it did not check the attempt (the badge already says "checking").
        if (attempt.ai && attempt.ai.note && attempt.ai.effect !== 'checking') {
            body += ' 🤖 ' + attempt.ai.note;
        }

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
     * Text of the "Monitoring active" row (build 2026121218): minutes of the attempt in which the exam monitor sent
     * its alive signal, with the camera on and with the screen shared, and the gaps of 2 minutes or more.
     *
     * @param {Object} al Alive summary from report.php.
     * @returns {string}
     */
    function aliveText(al) {
        var txt = I18n.get('report_alive_value', {on: al.on, total: al.total, cam: al.cam, screen: al.screen});
        if (al.gaps && al.gaps.length) {
            txt += ' · ' + I18n.get('report_alive_gaps', al.gaps.map(function(g) {
                return fmtClock(g[0]) + '–' + fmtClock(g[1]);
            }).join(', '));
        }
        return txt;
    }

    /**
     * Format a Unix timestamp as hours and minutes.
     *
     * @param {number} ts Unix timestamp (seconds).
     * @returns {string}
     */
    function fmtClock(ts) {
        return new Date(ts * 1000).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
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
     * Show the student list and the totals again after a change, keeping the search.
     */
    function refreshStudents() {
        updateStats();
        tagRepSearch(document.querySelector('#tagrep-root .tagrep-search').value);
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
                    verify: fmv !== 1 && !scan.photos_replaced,
                    fail: fmv !== 0 && !scan.photos_replaced,
                    clear: fmv === 1 || fmv === 0} : null,
                info: [infoRow(S.reportInforowStart, fmtDateTime(a.timestart)),
                    infoRow(S.reportInforowEnd, fmtDateTime(a.timefinish)),
                    infoRow(S.reportInforowDuration, fmtDuration(a.timestart, a.timefinish)),
                    infoRow(S.reportInforowEvents, a.events.length),
                    infoRow(S.reportInforowEvidence, a.screenshots.length)].concat(a.alive
                    ? [infoRow(I18n.get('report_inforow_alive'), aliveText(a.alive))] : []),
                flags: a.events.length > 0 || (scan && scan.suspicious),
                ai: a.ai, override: a.override_valid, reviewed: a.reviewed, reviewurl: a.review_url,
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
        ['selfie', 'idphoto'].forEach(function(kind) {
            var photoNote = photoCheckText(currentAttempt.events, kind);
            if (photoNote) {
                subText += '  ·  📷 ' + photoNote;
            }
        });
        var briefSub = briefBlurText(currentAttempt.events);
        if (briefSub) {
            subText += '  ·  ℹ️ ' + briefSub;
        }
        var clipSub = examClipboardText(currentAttempt.events);
        if (clipSub) {
            subText += '  ·  📋 ' + clipSub;
        }
        var faceSub = faceInfoText(currentAttempt.events);
        if (faceSub) {
            subText += '  ·  👤 ' + faceSub;
        }
        el('tagrep-flags-sub').textContent = subText;

        currentCats = [];

        var eCounts = {};
        currentAttempt.events.forEach(function(e) {
            if (e.type === 'faceturn' || INFO_EVENTS.indexOf(e.type) !== -1) {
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
            var name = document.createElement('span');
            name.textContent = names[k];
            var time = document.createElement('span');
            time.className = 'tagrep-scan-part-time';
            time.textContent = mm + ':' + (ss < 10 ? '0' : '') + ss;
            b.append(name, ' ', time);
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

    // Build 2026121217 (Andrei): the evidence pictures are a carousel. One large picture with what happened written
    // on it, arrows and the keyboard to move; the small pictures below only jump to a picture. When a category is
    // selected, the arrows move through its pictures only. viewList = screenshot indexes in view order.
    var viewList = [];
    var viewPos = 0;

    /**
     * What a screenshot shows, for the text written on the picture.
     *
     * @param {Object} shot Screenshot of the current attempt.
     * @returns {{what: string, meta: string}} Main line and the line with time, source and student.
     */
    function shotCaption(shot) {
        var d = new Date(shot.time * 1000);
        var meta = [d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'})];
        var what = evidenceSourceLabel(shot.source, false, false);
        if (shot.camera && evidenceSourceLabel(shot.source, false, true) === S.evidenceWebcamNoscreen) {
            // A screen event taken with the webcam: name the event, then say it is a webcam photo.
            what = VIOLATIONS[shot.source] && VIOLATIONS[shot.source].label ? VIOLATIONS[shot.source].label : what;
            meta.push(S.evidenceWebcamNoscreen);
        }
        if (currentStudent) {
            meta.push(currentStudent.name);
        }
        return {what: what, meta: meta.join(' · ')};
    }

    /**
     * Whether the full-size view is open.
     *
     * @returns {boolean}
     */
    function lightboxOpen() {
        var box = el('tagrep-lightbox');
        return !!box && box.style.display !== 'none';
    }

    /**
     * Show one picture of viewList in the large view (and in the full-size view when it is open).
     *
     * @param {number} pos Position in viewList; wraps round at both ends.
     */
    function showShot(pos) {
        var shots = currentAttempt ? currentAttempt.screenshots : [];
        if (!viewList.length) {
            return;
        }
        viewPos = (pos % viewList.length + viewList.length) % viewList.length;
        var idx = viewList[viewPos];
        var shot = shots[idx];
        if (!shot) {
            return;
        }
        var text = shotCaption(shot);
        el('tagrep-stage-img').src = shot.url;
        el('tagrep-stage-what').textContent = text.what;
        el('tagrep-stage-meta').textContent = text.meta;
        el('tagrep-stage-pos').textContent = I18n.get('report_picture_position', {pos: viewPos + 1, total: viewList.length});
        shots.forEach(function(s, i) {
            var thumb = el('tagrep-thumb-' + i);
            if (thumb) {
                thumb.classList.toggle('tagrep-carousel-thumb--current', i === idx);
            }
        });
        // Keep the small picture of the one shown in the middle of the strip (the page itself does not scroll).
        var strip = el('tagrep-carousel');
        var cur = el('tagrep-thumb-' + idx);
        if (strip && cur) {
            strip.scrollLeft = cur.offsetLeft - strip.clientWidth / 2 + cur.clientWidth / 2;
        }
        if (lightboxOpen()) {
            tagRepOpenLightbox();
        }
    }

    /**
     * Move to the previous (-1) or next (1) picture.
     *
     * @param {number} step -1 or 1.
     */
    function tagRepStep(step) {
        showShot(viewPos + step);
    }

    /**
     * Show the picture clicked in the strip. A picture outside the selected category shows all pictures again.
     *
     * @param {number} idx Index into the current attempt's screenshots array.
     */
    function tagRepShowShot(idx) {
        var pos = viewList.indexOf(idx);
        if (pos === -1) {
            var shots = currentAttempt ? currentAttempt.screenshots : [];
            viewList = shots.map(function(s, i) {
                return i;
            });
            pos = idx;
        }
        showShot(pos);
    }

    /**
     * Arrow keys move through the pictures while they are on the screen; Escape closes the full-size view.
     * Not while typing (comments, search) or on the room scan video (arrows move its time).
     *
     * @param {KeyboardEvent} e Key event.
     */
    function pictureKeys(e) {
        var stage = el('tagrep-stage');
        if (!stage || stage.style.display === 'none' || !viewList.length) {
            return;
        }
        var t = e.target;
        if (t && (/^(INPUT|TEXTAREA|SELECT|VIDEO)$/.test(t.tagName) || t.isContentEditable)) {
            return;
        }
        var open = lightboxOpen();
        if (e.key === 'Escape' && open) {
            tagRepCloseLightbox();
            return;
        }
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') {
            return;
        }
        var r = stage.getBoundingClientRect();
        if (!open && (r.bottom < 0 || r.top > window.innerHeight)) {
            return;
        }
        e.preventDefault();
        tagRepStep(e.key === 'ArrowLeft' ? -1 : 1);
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
     * Clicking a thumbnail shows it in the large view above (build 2026121217); the large view opens the lightbox.
     *
     * @param {Array|null} highlightTimes Unix timestamps to highlight around, or null for no filter.
     * @param {string}     note           Optional override text shown in the count area.
     * @param {string|null} [highlightSource] Screenshot source that is always highlighted.
     */
    function renderCarousel(highlightTimes, note, highlightSource) {
        var shots = currentAttempt ? currentAttempt.screenshots : [];
        var studentName = currentStudent ? currentStudent.name : '';

        if (!shots.length) {
            viewList = [];
            el('tagrep-stage').style.display = 'none';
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

        var highlightedCount = 0;
        var highlighted = [];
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
                highlighted.push(idx);
            }

            var cls = 'tagrep-carousel-thumb' + (isHighlighted ? ' tagrep-carousel-thumb--highlight' : '');

            thumbnails.push({"class": cls, index: idx, suspicious: isSuspicious,
                url: shot.url, time: timeStr, source: srcLabel, name: studentName});
        });

        // A category with pictures: the arrows move through those; otherwise through all of them.
        viewList = highlighted.length ? highlighted : shots.map(function(s, i) {
            return i;
        });
        var rendered = renderInto('report_carousel', {thumbnails: thumbnails}, el('tagrep-carousel'));
        el('tagrep-stage').style.display = '';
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
        showShot(0);
            return;
        }).catch(Notification.exception);
    }

    /**
     * Open the lightbox with the screenshot at the given index.
     *
     * @param {number} [idx] Index into the current attempt's screenshots array; none = the picture in the large view.
     */
    function tagRepOpenLightbox(idx) {
        var shots = currentAttempt ? currentAttempt.screenshots : [];
        if (idx === undefined) {
            // The picture shown in the large view (build 2026121217).
            idx = viewList[viewPos];
        }
        var shot = shots[idx];
        if (!shot) {
            return;
        }
        var text = shotCaption(shot);
        el('tagrep-lightbox-img').src = shot.url;
        el('tagrep-lightbox-caption').textContent = text.what + ' · ' + text.meta;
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
                    refreshStudents();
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
                                    // The room scan and the photo check still count.
                                    Object.assign(a, data.risk);
                                }
                            });
                        }
                    });
                    refreshStudents();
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
                            var changed = s.attempts.find(function(a) {
                                return a.id === attemptId;
                            });
                            s.attempts.forEach(function(a) {
                                if (a.scan && changed && changed.scan && a.scan.check === changed.scan.check) {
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
     * Ask the server for the AI review of an attempt, optionally starting it first.
     *
     * @param {number} attemptId Attempt ID.
     * @param {string} action    "view" or "start".
     * @returns {Promise<Object>} Server answer.
     */
    function requestAi(attemptId, action) {
        var fd = new FormData();
        fd.append('attemptid', attemptId);
        fd.append('action', action);
        fd.append('sesskey', CFG2.sesskey);
        return fetch(CFG2.aiReviewUrl, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function(r) {
            return r.json();
        }).then(function(data) {
            if (data.status !== 'ok') {
                throw new Error(data.message);
            }
            return data;
        });
    }

    /**
     * Keep the state shown on the attempt's button in step with the window.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     * @param {Object} ai        State and label.
     */
    function updateAiState(uid, attemptId, ai) {
        DATA.forEach(function(s) {
            s.attempts.forEach(function(a) {
                if (s.userid === uid && a.id === attemptId && JSON.stringify(a.ai) !== JSON.stringify(ai)) {
                    a.ai = ai;
                    refreshStudents();
                    if (currentStudent && currentStudent.userid === uid) {
                        renderSessions(currentStudent);
                    }
                }
            });
        });
    }

    /**
     * Open the AI review window of an attempt. It refreshes itself while the review is running.
     *
     * @param {number} uid       User ID.
     * @param {number} attemptId Attempt ID.
     */
    function tagRepOpenAi(uid, attemptId) {
        var ModalClass = Modal.default || Modal;
        var timer = null;
        var closed = false;
        ModalClass.create({title: I18n.get('aireview_panel_title'), body: '', large: true, removeOnClose: true, show: true})
            .then(function(modal) {
                /**
                 * Load the window contents.
                 *
                 * @param {string} action "view" or "start".
                 */
                var load = function(action) {
                    requestAi(attemptId, action).then(function(data) {
                        updateAiState(uid, attemptId, data.ai);
                        if (closed) {
                            return;
                        }
                        modal.setBody(data.html);
                        if (data.ai.state === 'pending') {
                            timer = setTimeout(load, 10000, 'view');
                        }
                        return;
                    }).catch(function() {
                        if (!closed) {
                            showError(I18n.get('report_unknown_error'));
                        }
                    });
                };
                modal.getRoot().on(ModalEvents.hidden, function() {
                    closed = true;
                    clearTimeout(timer);
                });
                modal.getRoot().on('click', '[data-action="aireview-start"]', function(e) {
                    e.currentTarget.disabled = true;
                    load('start');
                });
                load('view');
                return;
            }).catch(Notification.exception);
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
            window.tagRepStep = tagRepStep;
            window.tagRepShowShot = tagRepShowShot;
            document.addEventListener('keydown', pictureKeys);
            window.tagRepSetOverride = tagRepSetOverride;
            window.tagRepDeleteScreenshots = tagRepDeleteScreenshots;
            window.tagRepDeleteEvents = tagRepDeleteEvents;
            window.tagRepSetReviewed = tagRepSetReviewed;
            window.tagRepOpenAi = tagRepOpenAi;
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
                // Selfie photo check (information only).
                {key: 'report_selfie_low', component: comp},
                {key: 'report_selfie_refused', component: comp},
                {key: 'report_idphoto_low', component: comp},
                {key: 'report_idphoto_refused', component: comp},
                // Brief clicks outside the exam and the second-monitor block (information only).
                {key: 'report_briefblur_note', component: comp},
                {key: 'summary_multiplescreen_blocked', component: comp},
                {key: 'summary_multiplescreen_notoff', component: comp},
                {key: 'scan_violation_clearphone', component: comp},
                {key: 'scan_violation_cameranotturned', component: comp},
                {key: 'scan_violation_earlierphone', component: comp},
                {key: 'scan_violation_notchecked', component: comp},
                {key: 'scan_violation_roomnotshown', component: comp},
                {key: 'scan_violation_secondscreen', component: comp},
                {key: 'scan_violation_camerasideways', component: comp},
                // 1.0.24: writing tools and copy / paste inside the exam.
                {key: 'violation_writingtool', component: comp},
                {key: 'summary_label_writingtool', component: comp},
                {key: 'evidence_screen_writingtool', component: comp},
                {key: 'report_copyinexam_note', component: comp},
                {key: 'report_pasteinexam_note', component: comp},
                {key: 'report_rightclickanswer_note', component: comp},
                {key: 'report_writingtoolfound_note', component: comp},
                // 1.0.24 build 2026121204: AI browser extensions (Monica, Sider).
                {key: 'violation_aiextension', component: comp},
                {key: 'summary_label_aiextension', component: comp},
                {key: 'evidence_screen_aiextension', component: comp},
                // Build 2026121207: turned-head pattern and face-check notes.
                {key: 'violation_faceturnrepeat', component: comp},
                {key: 'summary_label_faceturnrepeat', component: comp},
                {key: 'evidence_webcam_faceturnrepeat', component: comp},
                {key: 'report_faceturn_note', component: comp},
                {key: 'report_faceback_note', component: comp},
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
                RISK_LABEL.checking = I18n.get('aireview_status_checking');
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
                S.reportSelfieLow = strs[i++];
                S.reportSelfieRefused = strs[i++];
                S.reportIdphotoLow = strs[i++];
                S.reportIdphotoRefused = strs[i++];
                S.reportBriefblurNote = strs[i++];
                S.summaryMultiplescreenBlocked = strs[i++];
                S.summaryMultiplescreenNotoff = strs[i++];
                SCAN_VIOLATIONS.clear_phone.label = strs[i++];
                SCAN_VIOLATIONS.camera_not_turned.label = strs[i++];
                SCAN_VIOLATIONS.earlier_phone.label = strs[i++];
                SCAN_VIOLATIONS.scan_not_checked.label = strs[i++];
                SCAN_VIOLATIONS.room_not_shown.label = strs[i++];
                SCAN_VIOLATIONS.second_screen.label = strs[i++];
                SCAN_VIOLATIONS.camera_sideways.label = strs[i++];
                VIOLATIONS.writingtool.label = strs[i++];
                S.summaryLabelWritingtool = strs[i++];
                S.evidenceScreenWritingtool = strs[i++];
                S.reportCopyinexamNote = strs[i++];
                S.reportPasteinexamNote = strs[i++];
                S.reportRightclickanswerNote = strs[i++];
                S.reportWritingtoolfoundNote = strs[i++];
                VIOLATIONS.aiextension.label = strs[i++];
                S.summaryLabelAiextension = strs[i++];
                S.evidenceScreenAiextension = strs[i++];
                VIOLATIONS.faceturnrepeat.label = strs[i++];
                S.summaryLabelFaceturnrepeat = strs[i++];
                S.evidenceWebcamFaceturnrepeat = strs[i++];
                S.reportFaceturnNote = strs[i++];
                S.reportFacebackNote = strs[i++];

                renderStudentList(DATA);
                return;
            });
        }
    };
});
