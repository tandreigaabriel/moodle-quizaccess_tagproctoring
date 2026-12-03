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
 * Persist student evidence without accepting a teacher identity verdict.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Scan image record updates shared by selfie and ID uploads.
 */
class scan_record {
    /** Filename recorded for evidence of a practice exam: the step was done, but no file was kept. */
    public const PRACTICE_FILENAME = 'practice-not-stored';

    /**
     * Whether the quiz is a practice exam (videos and photos are not kept, not on S3 and not on the server).
     *
     * @param int $quizid Quiz id.
     * @return bool
     */
    public static function is_practice(int $quizid): bool {
        global $DB;
        return (bool) $DB->get_field('quizaccess_tagproctoring_settings', 'practicemode', ['quizid' => $quizid]);
    }

    /**
     * Store evidence only for a normal quiz and return the recorded filename.
     *
     * @param int $quizid Quiz id.
     * @param string $filename Filename for normal evidence.
     * @param callable $store Storage operation for normal evidence.
     * @return string Recorded filename.
     */
    public static function store_upload(int $quizid, string $filename, callable $store): string {
        if (self::is_practice($quizid)) {
            return self::PRACTICE_FILENAME;
        }
        $store();
        return $filename;
    }

    /**
     * The quiz is no longer a practice exam: every student whose check was done in practice mode (so no
     * video or photo was kept) must do a new check before the next attempt.
     *
     * @param int $quizid Quiz id.
     */
    public static function require_new_check_after_practice(int $quizid): void {
        global $DB;
        $DB->execute(
            "UPDATE {quizaccess_tagproctoring_scan}
                SET needs_rescan = 1
              WHERE quizid = :quizid
                AND (filename = :f1 OR selfie_filename = :f2 OR idphoto_filename = :f3)",
            ['quizid' => $quizid, 'f1' => self::PRACTICE_FILENAME, 'f2' => self::PRACTICE_FILENAME,
                'f3' => self::PRACTICE_FILENAME]
        );
    }

    /**
     * Whether a recorded filename points to a real stored file (and not to a practice exam placeholder).
     *
     * @param string|null $filename Filename from the scan or screenshots table.
     * @return bool
     */
    public static function is_stored_file(?string $filename): bool {
        return (string) $filename !== '' && $filename !== self::PRACTICE_FILENAME;
    }

    /**
     * Whether students of this quiz must record a room scan.
     *
     * The site setting "Enable room scan step" is a master switch: when it is off no quiz asks for a
     * room scan. When it is on (the default), the quiz's own "Require room scan for this exam" decides
     * (on by default when the quiz has no settings row yet).
     *
     * @param \stdClass|null|false $quizsettings The quiz's quizaccess_tagproctoring_settings row, if any.
     * @return bool
     */
    public static function room_scan_required($quizsettings): bool {
        $site = get_config('quizaccess_tagproctoring', 'enableroomscan');
        if ($site !== false && !(int) $site) {
            return false;
        }
        if (!$quizsettings || !isset($quizsettings->enableroomscan)) {
            return true;
        }
        return (bool) $quizsettings->enableroomscan;
    }

    /**
     * Store an image reference and invalidate the old evidence's manual verdict.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid Evidence owner.
     * @param string $area Either selfie or idphoto.
     * @param string $filename Validated, stored image filename.
     */
    public static function save_image(int $quizid, int $userid, string $area, string $filename): void {
        global $DB;
        if (!in_array($area, ['selfie', 'idphoto'], true)) {
            throw new \coding_exception('Unsupported image area');
        }
        self::upsert($quizid, $userid, [
            $area . '_filename' => $filename,
            'face_match_verified' => null,
            'face_match_distance' => null,
        ]);
    }

    /**
     * Create or update the single scan row of a student on a quiz (unique key quizid + userid).
     *
     * Two uploads at the same moment (e.g. selfie and room scan) can both find no row; the second insert then
     * hits the unique key, so it re-reads the row the first one created and updates it instead.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid Student ID.
     * @param array $fields Columns to set.
     * @return int The row id.
     */
    public static function upsert(int $quizid, int $userid, array $fields): int {
        global $DB;
        $conditions = ['quizid' => $quizid, 'userid' => $userid];
        $existing = $DB->get_record('quizaccess_tagproctoring_scan', $conditions, 'id');
        if (!$existing) {
            $record = (object) ($fields + [
                'attemptid' => 0,
                'timecreated' => time(),
                'filename' => '',
                'selfie_filename' => '',
                'idphoto_filename' => '',
            ] + $conditions);
            try {
                return (int) $DB->insert_record('quizaccess_tagproctoring_scan', $record);
            } catch (\dml_write_exception $e) {
                // Another request created the row in the meantime: fall through and update it.
                $existing = $DB->get_record('quizaccess_tagproctoring_scan', $conditions, 'id');
                if (!$existing) {
                    throw $e;
                }
            }
        }
        $DB->update_record('quizaccess_tagproctoring_scan', (object) (['id' => $existing->id] + $fields));
        return (int) $existing->id;
    }

    /**
     * A new room scan is about to replace the current one: keep the current one as an earlier scan
     * (its row goes to the scan history table; its video file stays where it is, on S3 or in Moodle).
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @return bool True when an earlier scan was kept.
     */
    public static function keep_earlier_roomscan(int $quizid, int $userid): bool {
        global $DB;
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quizid, 'userid' => $userid]);
        if (!$scan || !self::is_stored_file($scan->filename)) {
            return false;
        }
        if (
            $DB->record_exists('quizaccess_tagproctoring_scanhist', [
            'quizid' => $quizid, 'userid' => $userid, 'filename' => $scan->filename,
            ])
        ) {
            return false;
        }
        $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) [
            'quizid' => $quizid,
            'userid' => $userid,
            'attemptid' => (int) $scan->attemptid,
            'timecreated' => (int) $scan->timecreated,
            'timereplaced' => time(),
            'filename' => $scan->filename,
            'scan_objects' => $scan->scan_objects,
            'scan_suspicious' => (int) $scan->scan_suspicious,
            'scan_parts' => $scan->scan_parts ?? null,
        ]);
        return true;
    }

    /**
     * Earlier room scans of a student on a quiz, oldest first.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @return \stdClass[]
     */
    public static function earlier_roomscans(int $quizid, int $userid): array {
        global $DB;
        return array_values($DB->get_records(
            'quizaccess_tagproctoring_scanhist',
            ['quizid' => $quizid, 'userid' => $userid],
            'timecreated ASC, id ASC'
        ));
    }

    /**
     * Whether the student may record or replace readiness evidence (room scan, selfie, ID photo) now.
     *
     * Evidence can only be (re)recorded while the readiness check is required: no record yet, an
     * incomplete record, a teacher-granted new check (needs_rescan), or - when the quiz asks for a new
     * room scan before every attempt - while no attempt is in progress. A complete check that has been
     * used for an attempt is locked, so a student cannot overwrite flagged evidence afterwards.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @return bool
     */
    public static function replacement_allowed(int $quizid, int $userid): bool {
        global $DB;
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quizid, 'userid' => $userid]);
        if (!$scan) {
            return true;
        }
        if (!empty($scan->needs_rescan)) {
            return true;
        }
        $settings = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quizid]);
        $roomscanrequired = self::room_scan_required($settings);
        $complete = (!$roomscanrequired || (string) $scan->filename !== '')
            && (string) $scan->selfie_filename !== '' && (string) $scan->idphoto_filename !== '';
        if (!$complete) {
            return true;
        }
        if ($settings && !empty($settings->rescanperattempt)) {
            // A fresh check is taken before every attempt: allowed until the next attempt starts.
            return !$DB->record_exists('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid, 'state' => 'inprogress']);
        }
        return false;
    }

    /**
     * The readiness check has been used to start (or continue) an attempt: consume a teacher-granted
     * new check and remember the attempt the evidence belongs to.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @param int $attemptid Attempt id, 0 when the attempt is only about to be created.
     */
    public static function mark_used(int $quizid, int $userid, int $attemptid = 0): void {
        global $DB;
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quizid, 'userid' => $userid]);
        if (!$scan) {
            return;
        }
        $update = (object) ['id' => $scan->id, 'needs_rescan' => 0];
        if ($attemptid > 0) {
            $update->attemptid = $attemptid;
        }
        $DB->update_record('quizaccess_tagproctoring_scan', $update);
    }

    /**
     * Refuse the request with 403 unless the student may (re)record evidence now.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     */
    public static function require_replacement_allowed(int $quizid, int $userid): void {
        if (self::replacement_allowed($quizid, $userid)) {
            return;
        }
        ob_end_clean();
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => get_string('error_scan_locked', 'quizaccess_tagproctoring')]);
        exit;
    }

    /**
     * Set or clear a teacher override.
     *
     * @param int $attemptid Attempt ID.
     * @param bool $valid Whether the attempt is marked valid.
     * @param int $userid Teacher ID.
     */
    public static function set_override(int $attemptid, bool $valid, int $userid): void {
        global $DB;

        $existing = $DB->get_record('quizaccess_tagproctoring_overrides', ['attemptid' => $attemptid]);

        if ($valid) {
            if ($existing) {
                $existing->valid_override = 1;
                $existing->overriddenby = $userid;
                $existing->timecreated = time();
                $DB->update_record('quizaccess_tagproctoring_overrides', $existing);
            } else {
                $DB->insert_record('quizaccess_tagproctoring_overrides', (object) [
                    'attemptid' => $attemptid,
                    'valid_override' => 1,
                    'overriddenby' => $userid,
                    'timecreated' => time(),
                ]);
            }
        } else {
            if ($existing) {
                self::clear_override((int) $existing->id);
            }
        }
    }

    /**
     * Clear only the manual risk override, preserving the independent review.
     *
     * @param int $recordid Existing override record ID.
     */
    public static function clear_override(int $recordid): void {
        global $DB;
        $DB->update_record('quizaccess_tagproctoring_overrides', (object) [
            'id' => $recordid,
            'valid_override' => 0,
        ]);
    }

    /**
     * Clean the "scan_parts" sent by the browser: {room: 0, desk: s, under: s}, seconds within the video.
     *
     * @param string $raw JSON from the browser.
     * @return string|null JSON to store, or null when there is nothing usable.
     */
    public static function clean_scan_parts(string $raw): ?string {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $parts = [];
        foreach (['room', 'desk', 'under'] as $key) {
            if (isset($decoded[$key]) && is_numeric($decoded[$key])) {
                $parts[$key] = round(max(0, min(3600, (float) $decoded[$key])), 1);
            }
        }
        return $parts ? json_encode($parts) : null;
    }

    /**
     * Stored "scan_parts" as an array for the report.
     *
     * @param string|null $json Stored value.
     * @return array part => seconds
     */
    public static function scan_parts(?string $json): array {
        $decoded = $json ? json_decode($json, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}
