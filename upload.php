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
 * Room scan video upload endpoint for TAG Proctoring.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/lib.php');

// Prevent output corruption.
ob_start();

header('Content-Type: application/json');

try {
    require_login();

    $toolarge = \quizaccess_tagproctoring\local\media_validator::request_too_large(null, null, true);
    if ($toolarge !== '') {
        http_response_code(413);
        echo json_encode([
            'status' => 'error',
            'message' => get_string('error_upload_too_large', 'quizaccess_tagproctoring', $toolarge),
        ]);
        exit;
    }

    require_sesskey();

    $quizid = required_param('quizid', PARAM_INT);

    if (empty($_FILES['video']) || !is_uploaded_file($_FILES['video']['tmp_name'])) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => get_string('error_no_video', 'quizaccess_tagproctoring'),
        ]);
        exit;
    }

    global $DB, $USER;

    $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, MUST_EXIST);


    $context = context_module::instance($cm->id, MUST_EXIST);
    require_capability('mod/quiz:attempt', $context);
    \quizaccess_tagproctoring\local\scan_record::require_replacement_allowed($quizid, (int) $USER->id);
    $fs = get_file_storage();

    $extension = \quizaccess_tagproctoring\local\media_validator::validate_video($_FILES['video']);

    $filename = 'roomscan_' . $quizid . '_' . $USER->id . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $extension;

    $fileinfo = [
        'contextid' => $context->id,
        'component' => 'quizaccess_tagproctoring',
        'filearea' => 'roomscan',
        'itemid' => $USER->id,
        'filepath' => '/',
        'filename' => $filename,
    ];

    $store = null;
    $key = null;
    $stored = false;
    $filename = \quizaccess_tagproctoring\local\scan_record::store_upload(
        $quizid,
        $filename,
        static function () use ($fs, $USER, $quizid, $filename, $fileinfo, $extension, &$store, &$key, &$stored) {
            $store = \quizaccess_tagproctoring\local\media_stores::from_config();
            $stored = false;
            if ($store) {
                $key = $store->object_key($quizid, (int) $USER->id, 'roomscan', $filename);
                $stored = $store->put_file(
                    $key,
                    $_FILES['video']['tmp_name'],
                    \quizaccess_tagproctoring\local\media_validator::mime_type($extension)
                );
            }
            if (!$stored) {
                $fs->create_file_from_pathname($fileinfo, $_FILES['video']['tmp_name']);
            }
        }
    );

    try {
        $record = (object) [
            'quizid' => $quizid,
            'userid' => $USER->id,
            'attemptid' => 0,
            'timecreated' => time(),
            'filename' => $filename,
        ];

        // AI scan parsing.
        // JSON payload — PARAM_TEXT strips control characters/null bytes while preserving valid JSON.
        // The decoded value is further validated below with json_decode + is_array.
        $rawobjects = optional_param('scan_objects', '{}', PARAM_TEXT);
        $scanobjects = '';
        $scansuspicious = 0;

        $decoded = json_decode($rawobjects, true);

        if (is_array($decoded) && !empty($decoded)) {
            $scanobjects = json_encode($decoded);

            // Minimum number of detection intervals (each ~1.5 s) an object must appear
            // in before being flagged as suspicious. Requiring at least 3 (~4.5 s of
            // presence) eliminates brief false positives from momentary misclassification.
            $minthreshold = quizaccess_tagproctoring_min_detections();

            $rawflagged = get_config('quizaccess_tagproctoring', 'ai_flagged_objects');
            $flaggedclasses = $rawflagged
                ? array_values(array_filter(array_map('trim', explode("\n", $rawflagged))))
                : ['cell phone', 'book', 'tablet', 'remote', 'extra_person', 'laptop'];

            // Best confidence per class (0-1) and the take number, for "one clear phone sighting = new scan".
            $best = json_decode(optional_param('scan_best', '{}', PARAM_TEXT), true);
            $take = max(1, optional_param('scan_take', 1, PARAM_INT));
            $clearphone = quizaccess_tagproctoring_clear_phone_confidence();
            $verdict = \quizaccess_tagproctoring\local\scan_record::judge_scan(
                $decoded,
                is_array($best) ? $best : [],
                $take,
                $minthreshold,
                $flaggedclasses,
                $clearphone
            );
            $flaggedfound = $verdict['flagged'];
            $scansuspicious = $verdict['suspicious'];
            $scanredo = $verdict['redo'];
            if ($verdict['clearphone']) {
                // Shown to the reviewer (scan_record::shown_objects) with the best score as a note.
                $decoded['clear_phone'] = 1;
                $decoded['_phone_score'] = $verdict['clearphone'];
                $scanobjects = json_encode($decoded);
            }
        }

        // What the detector did (checks and faces per part, best phone score, when it was ready). Stored with
        // the objects under "_detector" (never shown as an object; see scan_record::shown_objects).
        $scanstats = \quizaccess_tagproctoring\local\scan_record::clean_scan_stats(
            optional_param('scan_stats', '', PARAM_RAW_TRIMMED)
        );
        if ($scanstats !== null) {
            $withstats = $scanobjects !== '' ? (json_decode($scanobjects, true) ?: []) : [];
            $withstats['_detector'] = $scanstats;
            $scanobjects = json_encode($withstats);
        }

        // Archive the prior scan before inspecting history; keep archive and replacement atomic.
        if ($DB->record_exists('quizaccess_tagproctoring_scan', ['quizid' => $quizid, 'userid' => $USER->id])) {
            $transaction = $DB->start_delegated_transaction();
            \quizaccess_tagproctoring\local\scan_record::keep_earlier_roomscan($quizid, (int) $USER->id);
        }

        // A phone in an earlier scan of this check (the student was asked to scan again): the attempt is rated
        // at least Needs Review even when this scan is clean, and the reviewer is told to watch both scans.
        $minforearlier = quizaccess_tagproctoring_min_detections();
        $earlierphone = \quizaccess_tagproctoring\local\scan_record::earlier_phone($quizid, (int) $USER->id, $minforearlier);
        if ($earlierphone > 0) {
            $withnote = $scanobjects !== '' ? (json_decode($scanobjects, true) ?: []) : [];
            $withnote['earlier_phone'] = 1;
            $withnote['_earlier_phone_score'] = $earlierphone;
            $scanobjects = json_encode($withnote);
            $scansuspicious = 1;
        }

        $record->scan_objects    = $scanobjects;
        $record->scan_suspicious = $scansuspicious;
        $record->scan_parts = \quizaccess_tagproctoring\local\scan_record::clean_scan_parts(
            optional_param('scan_parts', '', PARAM_RAW_TRIMMED)
        );
        // A teacher-granted new check (needs_rescan) stays set until the attempt starts, so the selfie and
        // ID steps of the same wizard are still allowed; rule::notify_preflight_check_passed() clears it.

        // One row per quiz and student (unique key); safe when the selfie or ID upload runs at the same moment.
        $fields = (array) $record;
        unset($fields['quizid'], $fields['userid']);
        \quizaccess_tagproctoring\local\scan_record::upsert($quizid, (int) $USER->id, $fields);
        if (isset($transaction)) {
            $transaction->allow_commit();
        }
    } catch (Throwable $e) {
        if (isset($transaction)) {
            try {
                $transaction->rollback($e);
            } catch (Throwable $rollbackerror) {
                $e = $rollbackerror;
            }
        }
        if ($stored && $store && $key) {
            $store->delete($key);
        } else if ($filename !== \quizaccess_tagproctoring\local\scan_record::PRACTICE_FILENAME) {
            $file = $fs->get_file($context->id, 'quizaccess_tagproctoring', 'roomscan', $USER->id, '/', $filename);
            if ($file) {
                $file->delete();
            }
        }
        throw $e;
    }

    ob_end_clean();

    echo json_encode([
        'status' => 'ok',
        // The "suspicious" flag tells the wizard to ask for a new scan.
        'suspicious' => !empty($scanredo),
        'flagged' => $flaggedfound ?? [],
    ]);
} catch (Throwable $e) {
    ob_end_clean();

    http_response_code(500);

    echo json_encode([
        'status' => 'error',
        'message' => get_string('error_general', 'quizaccess_tagproctoring'),
    ]);
}
exit;
