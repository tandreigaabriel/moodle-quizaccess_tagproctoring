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
        static function () use ($fs, $USER, $quizid, $filename, $fileinfo, &$store, &$key, &$stored) {
            $store = \quizaccess_tagproctoring\local\media_stores::from_config();
            $stored = false;
            if ($store) {
                $key = $store->object_key($quizid, (int) $USER->id, 'roomscan', $filename);
                $stored = $store->put_file($key, $_FILES['video']['tmp_name'], 'video/webm');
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

            $flaggedfound = [];
            foreach ($flaggedclasses as $cls) {
                if (!empty($decoded[$cls]) && (int)$decoded[$cls] >= $minthreshold) {
                    $flaggedfound[] = $cls;
                    $scansuspicious = 1;
                }
            }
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
        if ($DB->record_exists('quizaccess_tagproctoring_scan', ['quizid' => $quizid, 'userid' => $USER->id])) {
            // Archive the current scan and replace it together. The row exists, so upsert() only updates:
            // no insert can fail inside the transaction (PostgreSQL aborts a transaction on any error).
            $transaction = $DB->start_delegated_transaction();
            \quizaccess_tagproctoring\local\scan_record::keep_earlier_roomscan($quizid, (int) $USER->id);
            \quizaccess_tagproctoring\local\scan_record::upsert($quizid, (int) $USER->id, $fields);
            $transaction->allow_commit();
        } else {
            // Nothing to archive; upsert() handles a concurrent insert from the selfie or ID upload.
            \quizaccess_tagproctoring\local\scan_record::upsert($quizid, (int) $USER->id, $fields);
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
        'suspicious' => (bool) $scansuspicious,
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
