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
 * Upgrade helpers for TAG Proctoring quiz access rule.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Merge duplicate scan rows into one per quiz + student (needed before the unique key can be added).
 *
 * The newest row (highest id) is kept. Its empty evidence fields (room scan, selfie, ID photo and the
 * matching detection / face-match data) are filled from the newest older row that has them, a teacher's
 * "new check" request and the attempt link are kept if any row has them, and the other rows are deleted.
 * Stored files are not touched: they belong to the student and area, not to a row.
 *
 * @return int Number of rows deleted.
 */
function xmldb_quizaccess_tagproctoring_merge_duplicate_scans(): int {
    global $DB;
    $pairs = $DB->get_records_sql(
        'SELECT ' . $DB->sql_concat('quizid', "'-'", 'userid') . ' AS pairkey, quizid, userid
           FROM {quizaccess_tagproctoring_scan}
       GROUP BY quizid, userid
         HAVING COUNT(1) > 1'
    );
    $deleted = 0;
    foreach ($pairs as $pair) {
        $rows = array_values($DB->get_records(
            'quizaccess_tagproctoring_scan',
            ['quizid' => $pair->quizid, 'userid' => $pair->userid],
            'id DESC'
        ));
        $keep = array_shift($rows);
        $update = (object) ['id' => $keep->id];
        foreach ($rows as $older) {
            if ((string) $keep->filename === '' && !isset($update->filename) && (string) $older->filename !== '') {
                $update->filename = $older->filename;
                $update->scan_objects = $older->scan_objects;
                $update->scan_suspicious = $older->scan_suspicious;
            }
            if (
                (string) $keep->selfie_filename === '' && !isset($update->selfie_filename)
                    && (string) $older->selfie_filename !== ''
            ) {
                $update->selfie_filename = $older->selfie_filename;
            }
            if (
                (string) $keep->idphoto_filename === '' && !isset($update->idphoto_filename)
                    && (string) $older->idphoto_filename !== ''
            ) {
                $update->idphoto_filename = $older->idphoto_filename;
                $update->face_match_verified = $older->face_match_verified;
                $update->face_match_distance = $older->face_match_distance;
            }
            if (!empty($older->needs_rescan)) {
                $update->needs_rescan = 1;
            }
            if (empty($keep->attemptid) && !empty($older->attemptid) && !isset($update->attemptid)) {
                $update->attemptid = $older->attemptid;
            }
            $DB->delete_records('quizaccess_tagproctoring_scan', ['id' => $older->id]);
            $deleted++;
        }
        if (count((array) $update) > 1) {
            $DB->update_record('quizaccess_tagproctoring_scan', $update);
        }
    }
    return $deleted;
}

/**
 * Preserve the site-wide room scan behaviour used before 1.0.6.
 *
 * @return array Old values of settings that were changed, keyed by setting name.
 */
function xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour(): array {
    $component = 'quizaccess_tagproctoring';
    $changed = [];
    $duration = get_config($component, 'scanduration');
    if ($duration !== false && $duration !== '' && (string) $duration !== '45') {
        $changed['scanduration'] = $duration;
        set_config('scanduration', 45, $component);
    }
    $enabled = get_config($component, 'enableroomscan');
    if ($enabled !== false && (string) $enabled === '0') {
        $changed['enableroomscan'] = $enabled;
        set_config('enableroomscan', 1, $component);
    }
    return $changed;
}

/**
 * Preserve legacy zero-as-default settings during upgrade.
 *
 * @return array Names of settings changed.
 */
function xmldb_quizaccess_tagproctoring_migrate_legacy_zeroes(): array {
    $names = ['maxevents', 'maxscreenshots', 'risk_score_screenshare', 'risk_score_multiplescreen',
        'risk_score_fullscreenexit', 'risk_score_tabswitch', 'risk_score_visibilityhidden', 'risk_score_copypaste',
        'risk_score_devtools', 'risk_score_suspicious_scan', 'risk_threshold_high', 'risk_threshold_medium',
        'ai_confidence_threshold', 'faceturn_sensitivity', 'face_check_interval', 'face_away_seconds',
        'face_turn_seconds', 'multiplefaces_seconds', 'face_alert_cooldown', 'devtools_check_interval',
        'multiplescreen_wait', 'screenshot_width', 'webcam_width', 'screenshot_quality', 'frame_cache_ms',
        'sync_interval_ms', 'scan_min_record_seconds', 'selfie_min_face_ratio', 'selfie_max_face_y',
        'scan_video_bitrate', 'report_shot_match_seconds'];
    $changed = [];
    foreach ($names as $name) {
        $value = get_config('quizaccess_tagproctoring', $name);
        if ($value !== false && (string) $value === '0') {
            set_config($name, '', 'quizaccess_tagproctoring');
            $changed[] = $name;
        }
    }
    if (get_config('quizaccess_tagproctoring', 'screenshotmingap') === '0') {
        set_config('screenshotmingap', '1', 'quizaccess_tagproctoring');
        $changed[] = 'screenshotmingap';
    }
    return $changed;
}

/**
 * Migrate the legacy AI detection default.
 *
 * @return bool Whether the value changed.
 */
function xmldb_quizaccess_tagproctoring_migrate_ai_min_detections(): bool {
    if (get_config('quizaccess_tagproctoring', 'ai_min_detections') === '0') {
        set_config('ai_min_detections', '', 'quizaccess_tagproctoring');
        return true;
    }
    return false;
}
