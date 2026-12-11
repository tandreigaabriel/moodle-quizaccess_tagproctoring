<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Library functions for TAG Proctoring quiz access rule.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Serve proctoring files (room scan videos, screenshots).
 *
 * @param stdClass $course
 * @param stdClass $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return void|false
 */
function quizaccess_tagproctoring_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($filearea === 'demovideo') {
        // Room scan demonstration film (site setting): shown to every signed-in student in the wizard.
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return false;
        }
        require_login();
        $filename = array_pop($args);
        $itemid = (int) array_shift($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'quizaccess_tagproctoring', 'demovideo', $itemid, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
    }

    require_login($course, false, $cm);

    if (!has_capability('quizaccess/tagproctoring:viewreport', $context)) {
        return false;
    }

    $itemid = array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'quizaccess_tagproctoring', $filearea, $itemid, $filepath, $filename);

    if (!$file) {
        // Media kept in the object store: hand the browser a short-lived presigned URL.
        $store = \quizaccess_tagproctoring\local\media_stores::from_config();
        if ($store && in_array($filearea, \quizaccess_tagproctoring\local\media_store::AREAS, true) && $filepath === '/') {
            $url = $store->presigned_url($store->object_key((int) $cm->instance, (int) $itemid, $filearea, $filename));
            if ($url !== '') {
                redirect($url);
            }
        }
        return false;
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * URL of the room scan demonstration film uploaded in the plugin settings, or '' when there is none.
 *
 * @return string
 */
function quizaccess_tagproctoring_demo_video_url(): string {
    $context = context_system::instance();
    $files = get_file_storage()->get_area_files(
        $context->id,
        'quizaccess_tagproctoring',
        'demovideo',
        0,
        'sortorder DESC, id ASC',
        false
    );
    $file = reset($files);
    if (!$file) {
        return '';
    }
    return moodle_url::make_pluginfile_url(
        $context->id,
        'quizaccess_tagproctoring',
        'demovideo',
        0,
        $file->get_filepath(),
        $file->get_filename()
    )->out(false);
}

/**
 * Build report URL.
 *
 * @param int $cid
 * @param int $cmid
 * @param int $quizid
 * @return moodle_url
 */
function quizaccess_tagproctoring_get_report_url($cid, $cmid, $quizid) {
    return new moodle_url('/mod/quiz/accessrule/tagproctoring/report.php', [
        'cid' => $cid,
        'cmid' => $cmid,
        'qid' => $quizid,
    ]);
}

/** @var int Default minimum room scan duration; adjustable using scan_min_seconds. */
define('QUIZACCESS_TAGPROCTORING_MIN_SCAN_SECONDS', 30);

/** @var int Default maximum room scan duration; adjustable using scan_max_seconds. Video bitrate is configurable. */
define('QUIZACCESS_TAGPROCTORING_MAX_SCAN_SECONDS', 180);

/** @var int Room scan length used when the site setting has never been saved. */
define('QUIZACCESS_TAGPROCTORING_DEFAULT_SCAN_SECONDS', 45);

/**
 * Room scan length in seconds for a quiz.
 *
 * The site setting "Room scan duration" applies to every quiz; a quiz uses its own value only when a
 * teacher entered one in the quiz settings (0 or empty = follow the site setting). Always within the minimum and maximum.
 *
 * @param int|null $quizvalue The quiz's durationsec (0/null = use the site setting).
 * @return int Seconds.
 */
function quizaccess_tagproctoring_scan_duration(?int $quizvalue = null): int {
    if ($quizvalue !== null && $quizvalue > 0) {
        return quizaccess_tagproctoring_clamp_scan_duration($quizvalue);
    }
    return quizaccess_tagproctoring_site_scan_duration();
}

/**
 * Site-wide room scan length (admin setting "Room scan duration"), within the minimum and maximum.
 *
 * @return int Seconds.
 */
function quizaccess_tagproctoring_site_scan_duration(): int {
    $raw = get_config('quizaccess_tagproctoring', 'scanduration');
    $usedefault = $raw === false || trim((string) $raw) === '' || trim((string) $raw) === '0';
    $seconds = $usedefault ? QUIZACCESS_TAGPROCTORING_DEFAULT_SCAN_SECONDS : (int) $raw;
    return quizaccess_tagproctoring_clamp_scan_duration($seconds);
}

/**
 * Keep a room scan length within the allowed range.
 *
 * @param int $seconds Requested seconds.
 * @return int Seconds between the configured scan_min_seconds and scan_max_seconds.
 */
function quizaccess_tagproctoring_clamp_scan_duration(int $seconds): int {
    return min(
        quizaccess_tagproctoring_limit('scan_max_seconds'),
        max(quizaccess_tagproctoring_limit('scan_min_seconds'), $seconds)
    );
}

/**
 * Defaults for server-side limits.
 *
 * @return int[] Limits indexed by setting name.
 */
function quizaccess_tagproctoring_limit_defaults(): array {
    return [
        'max_image_bytes' => \quizaccess_tagproctoring\local\media_validator::IMAGE_BYTES,
        'max_video_bytes' => \quizaccess_tagproctoring\local\media_validator::VIDEO_BYTES,
        'max_image_pixels' => \quizaccess_tagproctoring\local\media_validator::IMAGE_PIXELS,
        's3_presigned_seconds' => 600,
        's3_timeout_seconds' => 600,
        's3_connect_timeout_seconds' => 20,
        'scan_min_seconds' => QUIZACCESS_TAGPROCTORING_MIN_SCAN_SECONDS,
        'scan_max_seconds' => QUIZACCESS_TAGPROCTORING_MAX_SCAN_SECONDS,
    ];
}

/**
 * Read a server-side limit; empty and zero use its default.
 *
 * @param string $name Setting name.
 * @return int Configured value or default.
 */
function quizaccess_tagproctoring_limit(string $name): int {
    $defaults = quizaccess_tagproctoring_limit_defaults();
    $raw = get_config('quizaccess_tagproctoring', $name);
    return (int) (($raw === false || $raw === '' || (float) $raw == 0) ? ($defaults[$name] ?? 0) : $raw);
}

/**
 * Calculate the event cap for an attempt.
 *
 * @param int $quizid Quiz id.
 * @return int Event cap.
 */
function quizaccess_tagproctoring_event_cap(int $quizid): int {
    return quizaccess_tagproctoring_attempt_cap(
        'maxevents',
        500,
        'maxevents_per_hour',
        $quizid
    );
}

/**
 * Suspicious events that take a screenshot, as configured by the admin ("Screenshot on these events").
 *
 * @return string[] Event names; all events when the setting has never been saved.
 */
function quizaccess_tagproctoring_screenshot_events(): array {
    $all = [
        'tabswitch', 'windowblur', 'contextmenu', 'copypaste', 'devtools', 'fullscreenexit',
        'screensharestop', 'multiplescreen', 'faceaway', 'faceturn', 'multiplefaces',
    ];
    $raw = get_config('quizaccess_tagproctoring', 'screenshotevents');
    if ($raw === false) {
        return $all;
    }
    return array_values(array_intersect($all, array_filter(explode(',', (string) $raw))));
}

/**
 * Defaults of the admin-adjustable timings and limits ("Timings and limits" settings).
 *
 * @return array name => default
 */
function quizaccess_tagproctoring_timing_defaults(): array {
    return [
        'face_check_interval' => 3,
        'face_away_seconds' => 9,
        'face_turn_seconds' => 9,
        'multiplefaces_seconds' => 6,
        'face_alert_cooldown' => 30,
        'devtools_check_interval' => 10,
        'devtools_size_threshold' => 160,
        'multiplescreen_wait' => 300,
        'event_dedupe_seconds' => 5,
        'screenshot_width' => 960,
        'webcam_width' => 480,
        'screenshot_quality' => 55,
        'max_event_screenshots' => 0,
        'maxevents_per_hour' => 200,
        'maxscreenshots_per_hour' => 120,
        'frame_cache_ms' => 2000,
        'sync_interval_ms' => 2000,
        'event_shot_grace_ms' => 500,
        'scan_countdown_seconds' => 5,
        'scan_min_record_seconds' => 10,
        'selfie_min_face_ratio' => 0.05,
        'min_brightness' => 30,
        'min_brightness_idphoto' => 25,
        'idbox_change_threshold' => 30,
        'idbox_changed_ratio' => 0.35,
        'idbox_edge_min' => 6,
        'selfie_max_face_y' => 0.65,
        'scan_video_bitrate' => 1000000,
        'report_shot_match_seconds' => 90,
    ];
}

/**
 * Whole hours of a quiz's time limit (at least 1), or 0 when the quiz has no time limit.
 *
 * @param int $quizid Quiz id.
 * @return int Hours.
 */
function quizaccess_tagproctoring_quiz_hours(int $quizid): int {
    global $DB;

    $timelimit = (int) $DB->get_field('quiz', 'timelimit', ['id' => $quizid]);
    return $timelimit > 0 ? max(1, (int) ceil($timelimit / HOURSECS)) : 0;
}

/**
 * Per-attempt cap sized for the exam length: the larger of the absolute setting and
 * "per hour" x hours of the quiz time limit (quizzes without a time limit use the absolute cap).
 *
 * @param string $absolutesetting Setting name of the absolute cap (e.g. 'maxevents').
 * @param int $absolutedefault Default of the absolute cap.
 * @param string $perhoursetting Timing name of the per-hour value (e.g. 'maxevents_per_hour').
 * @param int $quizid Quiz id.
 * @return int Cap; empty and zero use the default.
 */
function quizaccess_tagproctoring_attempt_cap(
    string $absolutesetting,
    int $absolutedefault,
    string $perhoursetting,
    int $quizid
): int {
    $raw = get_config('quizaccess_tagproctoring', $absolutesetting);
    $absolute = ($raw === false || $raw === '' || (int) $raw <= 0) ? $absolutedefault : (int) $raw;
    $perhour = quizaccess_tagproctoring_timing($perhoursetting);
    $hours = quizaccess_tagproctoring_quiz_hours($quizid);
    return max(0, ($perhour > 0 && $hours > 0) ? max($absolute, $perhour * $hours) : $absolute);
}

/**
 * Read a timing: empty uses its default; zero is literal only for settings with minimum zero.
 *
 * @param string $name Setting name (see quizaccess_tagproctoring_timing_defaults()).
 * @return int Value, never below 0.
 */
function quizaccess_tagproctoring_timing(string $name): int {
    $defaults = quizaccess_tagproctoring_timing_defaults();
    $raw = get_config('quizaccess_tagproctoring', $name);
    $zeroallowed = ['event_shot_grace_ms', 'scan_countdown_seconds',
        'min_brightness', 'min_brightness_idphoto', 'idbox_change_threshold', 'idbox_edge_min',
        'max_event_screenshots', 'maxevents_per_hour', 'maxscreenshots_per_hour', 'event_dedupe_seconds'];
    $default = $raw === false || $raw === '' || ((float) $raw == 0 && !in_array($name, $zeroallowed, true));
    return max(0, $default ? (int) ($defaults[$name] ?? 0) : (int) $raw);
}

/**
 * Read a tuning value: empty uses its default; zero is literal only for settings with minimum zero.
 *
 * @param string $name Setting name.
 * @return float Configured value or default.
 */
function quizaccess_tagproctoring_tuning(string $name): float {
    $defaults = quizaccess_tagproctoring_timing_defaults();
    $raw = get_config('quizaccess_tagproctoring', $name);
    return ($raw === false || $raw === '' || ((float) $raw == 0 && $name !== 'idbox_changed_ratio'))
        ? (float) ($defaults[$name] ?? 0) : (float) $raw;
}

/**
 * Timings passed to the in-exam monitor (amd/src/monitor.js), keyed as the JS expects them.
 *
 * @return array
 */
function quizaccess_tagproctoring_monitor_timings(): array {
    return [
        'faceCheckInterval' => quizaccess_tagproctoring_timing('face_check_interval'),
        'faceAwaySeconds' => quizaccess_tagproctoring_timing('face_away_seconds'),
        'faceTurnSeconds' => quizaccess_tagproctoring_timing('face_turn_seconds'),
        'multipleFacesSeconds' => quizaccess_tagproctoring_timing('multiplefaces_seconds'),
        'faceAlertCooldown' => quizaccess_tagproctoring_timing('face_alert_cooldown'),
        'devtoolsCheckInterval' => quizaccess_tagproctoring_timing('devtools_check_interval'),
        'devtoolsSizeThreshold' => quizaccess_tagproctoring_timing('devtools_size_threshold'),
        'multipleScreenWait' => quizaccess_tagproctoring_timing('multiplescreen_wait'),
        'screenshotWidth' => quizaccess_tagproctoring_timing('screenshot_width'),
        'webcamWidth' => quizaccess_tagproctoring_timing('webcam_width'),
        'screenshotQuality' => quizaccess_tagproctoring_timing('screenshot_quality'),
        'frameCacheMs' => quizaccess_tagproctoring_timing('frame_cache_ms'),
        'syncIntervalMs' => quizaccess_tagproctoring_timing('sync_interval_ms'),
        'eventShotGraceMs' => quizaccess_tagproctoring_timing('event_shot_grace_ms'),
        'scan_countdown_seconds' => quizaccess_tagproctoring_timing('scan_countdown_seconds'),
        'scan_min_record_seconds' => quizaccess_tagproctoring_timing('scan_min_record_seconds'),
        'selfie_min_face_ratio' => quizaccess_tagproctoring_tuning('selfie_min_face_ratio'),
        'min_brightness' => quizaccess_tagproctoring_timing('min_brightness'),
        'min_brightness_idphoto' => quizaccess_tagproctoring_timing('min_brightness_idphoto'),
        'idbox_change_threshold' => quizaccess_tagproctoring_timing('idbox_change_threshold'),
        'idbox_changed_ratio' => quizaccess_tagproctoring_tuning('idbox_changed_ratio'),
        'idbox_edge_min' => quizaccess_tagproctoring_timing('idbox_edge_min'),
        'selfie_max_face_y' => quizaccess_tagproctoring_tuning('selfie_max_face_y'),
        'scan_video_bitrate' => quizaccess_tagproctoring_timing('scan_video_bitrate'),
        'report_shot_match_seconds' => quizaccess_tagproctoring_timing('report_shot_match_seconds'),
    ];
}

/**
 * Minimum seconds between two screenshots of one attempt ("Minimum seconds between screenshots").
 *
 * @return int Seconds, at least 1.
 */
function quizaccess_tagproctoring_screenshot_min_gap(): int {
    $raw = get_config('quizaccess_tagproctoring', 'screenshotmingap');
    return max(1, ($raw === false || $raw === '') ? 2 : (int) $raw);
}

/**
 * Read a risk weight, retaining zero as a valid configured value.
 *
 * @param string $name Setting name.
 * @param int $default Default weight.
 * @return int Configured weight or default.
 */
function quizaccess_tagproctoring_risk_weight(string $name, int $default): int {
    $value = get_config('quizaccess_tagproctoring', $name);
    return ($value === false || $value === '' || (str_starts_with($name, 'risk_threshold_') && (int) $value <= 0))
        ? $default : (int) $value;
}

/**
 * Calculate risk score and level for one attempt.
 *
 * @param array    $eventcounts   Associative array of eventtype => count.
 * @param bool     $scansuspicious  Whether the room scan was flagged.
 * @param int|null $facematch     Face-match result: 1=match, 0=mismatch, -1=unknown, null=not checked.
 * @return array  ['score' => int, 'risk' => 'high'|'medium'|'low']
 */
function quizaccess_tagproctoring_calculate_attempt_risk(
    array $eventcounts,
    bool $scansuspicious,
    ?int $facematch = null
): array {
    $plg = 'quizaccess_tagproctoring';

    $highrisk = [
        'screenshare'     => quizaccess_tagproctoring_risk_weight('risk_score_screenshare', 50),
        'screensharestop' => quizaccess_tagproctoring_risk_weight('risk_score_screenshare', 50),
        'multiplescreen'  => quizaccess_tagproctoring_risk_weight('risk_score_multiplescreen', 50),
        'multiplefaces'   => quizaccess_tagproctoring_risk_weight('risk_score_multiplefaces', 40),
        'noface'          => quizaccess_tagproctoring_risk_weight('risk_score_noface', 20),
        'faceaway'        => quizaccess_tagproctoring_risk_weight('risk_score_faceaway', 20),
    ];
    $medrisk = [
        'fullscreenexit'   => quizaccess_tagproctoring_risk_weight('risk_score_fullscreenexit', 20),
        'tabswitch'        => quizaccess_tagproctoring_risk_weight('risk_score_tabswitch', 10),
        'windowblur'       => quizaccess_tagproctoring_risk_weight('risk_score_tabswitch', 10),
        'visibilityhidden' => quizaccess_tagproctoring_risk_weight('risk_score_visibilityhidden', 10),
        'copypaste'        => quizaccess_tagproctoring_risk_weight('risk_score_copypaste', 10),
        'devtools'         => quizaccess_tagproctoring_risk_weight('risk_score_devtools', 5),
        'faceturn'         => quizaccess_tagproctoring_risk_weight('risk_score_faceturn', 10),
        'capabilitywarning' => quizaccess_tagproctoring_risk_weight('risk_score_capabilitywarning', 20),
    ];
    $scanscore       = quizaccess_tagproctoring_risk_weight('risk_score_suspicious_scan', 30);
    $thresholdhigh   = quizaccess_tagproctoring_risk_weight('risk_threshold_high', 50);
    $thresholdmedium = quizaccess_tagproctoring_risk_weight('risk_threshold_medium', 20);

    $score = 0;

    foreach ($highrisk as $type => $pts) {
        if (!empty($eventcounts[$type])) {
            $score += $pts;
        }
    }

    foreach ($medrisk as $type => $pts) {
        if (!empty($eventcounts[$type])) {
            $score += min($pts * $eventcounts[$type], $pts * 3);
        }
    }

    if ($scansuspicious) {
        $score += $scanscore;
    }

    // Face-match penalty (selfie vs ID photo comparison during room scan).
    if ($facematch !== null) {
        if ($facematch === 0) {
            $score += quizaccess_tagproctoring_risk_weight('risk_score_facematch_mismatch', 40);
        } else if ($facematch === -1) {
            $score += quizaccess_tagproctoring_risk_weight('risk_score_facematch_unknown', 10);
        }
    }

    // The report shows the score out of 100; keep it on that scale.
    $score = min($score, 100);

    $risk = $score >= $thresholdhigh ? 'high' : ($score >= $thresholdmedium ? 'medium' : 'low');

    return ['score' => $score, 'risk' => $risk];
}

/**
 * Read the minimum AI detections, treating empty or zero as the historical default.
 *
 * @return int Minimum detections.
 */
function quizaccess_tagproctoring_min_detections(): int {
    $raw = get_config('quizaccess_tagproctoring', 'ai_min_detections');
    return ($raw === false || $raw === '' || (int) $raw <= 0) ? 3 : (int) $raw;
}

/**
 * Render configuration as inert JSON in the page.
 *
 * @param string $name Configuration name.
 * @param array $config Configuration values.
 * @return string HTML script element.
 */
function quizaccess_tagproctoring_json_config(string $name, array $config): string {
    return '<script type="application/json" id="tagproctoring-' . $name . '-config">' .
        json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . '</script>';
}

/**
 * Return risk statuses for all attempts in a quiz.
 *
 * @param int $quizid Quiz ID.
 * @return array Attempt statuses.
 */
function quizaccess_tagproctoring_attempt_statuses(int $quizid): array {
    global $DB;

    // Get all events for this quiz, grouped by attemptid and eventtype.
    $events = $DB->get_records('quizaccess_tagproctoring_events', ['quizid' => $quizid]);

    $eventcountsbyattempt = [];
    foreach ($events as $e) {
        if (!isset($eventcountsbyattempt[$e->attemptid])) {
            $eventcountsbyattempt[$e->attemptid] = [];
        }
        $eventcountsbyattempt[$e->attemptid][$e->eventtype] =
            ($eventcountsbyattempt[$e->attemptid][$e->eventtype] ?? 0) + 1;
    }

    // Get scan suspicious flag per userid for this quiz.
    $scans = $DB->get_records(
        'quizaccess_tagproctoring_scan',
        ['quizid' => $quizid],
        '',
        'userid, scan_suspicious, face_match_verified'
    );
    $suspiciousbyuser = [];
    $facematchbyuser = [];
    foreach ($scans as $s) {
        $suspiciousbyuser[(int) $s->userid] = !empty($s->scan_suspicious);
        $facematchbyuser[(int) $s->userid] = isset($s->face_match_verified) ? (int) $s->face_match_verified : null;
    }

    // Get all attempts (all states) for this quiz to cover what the grades report shows.
    $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quizid], '', 'id, userid');

    // Teacher decisions ("Mark as Valid" in the Proctoring Report) win over the automatic risk,
    // so the Grades page shows the same verdict as the report.
    $overrides = [];
    if ($attempts) {
        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($attempts));
        $ovrows = $DB->get_records_select(
            'quizaccess_tagproctoring_overrides',
            "attemptid $insql",
            $inparams,
            '',
            'id, attemptid, valid_override'
        );
        foreach ($ovrows as $ov) {
            $overrides[(int) $ov->attemptid] = !empty($ov->valid_override);
        }
    }

    $result = [];
    foreach ($attempts as $attempt) {
        $eventcounts = $eventcountsbyattempt[$attempt->id] ?? [];
        $scansuspicious = $suspiciousbyuser[(int) $attempt->userid] ?? false;
        $result[(string) $attempt->id] = quizaccess_tagproctoring_calculate_attempt_risk(
            $eventcounts,
            $scansuspicious,
            $facematchbyuser[(int) $attempt->userid] ?? null
        );
        if (!empty($overrides[(int) $attempt->id])) {
            $result[(string) $attempt->id]['risk'] = 'low';
        }
    }

    return $result;
}
