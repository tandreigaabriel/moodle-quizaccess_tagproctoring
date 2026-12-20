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
        // The first photo of a new check: the check used for the previous attempt is kept with its verdict.
        self::keep_used_check($quizid, $userid);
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
        if (!$scan) {
            return false;
        }
        if ((int) $scan->attemptid > 0) {
            return self::keep_used_check($quizid, $userid);
        }
        if (!self::is_stored_file($scan->filename)) {
            return false;
        }
        if (
            $DB->record_exists('quizaccess_tagproctoring_scanhist', [
            'quizid' => $quizid, 'userid' => $userid, 'filename' => $scan->filename,
            ])
        ) {
            return false;
        }
        self::insert_earlier($scan);
        return true;
    }

    /**
     * A part of a check that was used for an attempt is about to be replaced: keep what decides the status of
     * that attempt (room scan result and identity verdict). The row then belongs to the new check, not used yet.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @return bool True when the used check was kept.
     */
    public static function keep_used_check(int $quizid, int $userid): bool {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quizid, 'userid' => $userid]);
        $used = $scan && (int) $scan->attemptid > 0;
        if ($used) {
            self::insert_earlier($scan);
            $DB->set_field('quizaccess_tagproctoring_scan', 'attemptid', 0, ['id' => $scan->id]);
        }
        $transaction->allow_commit();
        return $used;
    }

    /**
     * Copy a current check to the history.
     *
     * @param \stdClass $scan Row of the current check.
     */
    private static function insert_earlier(\stdClass $scan): void {
        global $DB;
        $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) [
            'quizid' => (int) $scan->quizid,
            'userid' => (int) $scan->userid,
            'attemptid' => (int) $scan->attemptid,
            'timecreated' => (int) $scan->timecreated,
            'timereplaced' => time(),
            'filename' => $scan->filename,
            'scan_objects' => $scan->scan_objects,
            'scan_suspicious' => (int) $scan->scan_suspicious,
            'scan_parts' => $scan->scan_parts ?? null,
            'face_match_verified' => $scan->face_match_verified ?? null,
            'face_match_distance' => $scan->face_match_distance ?? null,
        ]);
    }

    /**
     * The check that belongs to each attempt: room scan result and identity verdict.
     *
     * There is one current check per student and quiz. A check may be used for several attempts; when it is replaced
     * it is kept with the last attempt it was used for. A check recorded after an attempt ended is never used for it.
     *
     * Each returned row has "earlier" = true when it comes from the history (its photos are no longer stored).
     *
     * @param int $quizid Quiz id.
     * @param array $attempts Attempts of this quiz: id, userid, timefinish.
     * @return array Attempt id => check row, only for attempts that have one.
     */
    public static function for_attempts(int $quizid, array $attempts): array {
        global $DB;
        if (!$attempts) {
            return [];
        }
        $where = ['quizid' => $quizid];
        $users = array_unique(array_map(static fn($attempt) => (int) $attempt->userid, $attempts));
        if (count($users) === 1) {
            $where['userid'] = reset($users);
        }
        $current = [];
        foreach ($DB->get_records('quizaccess_tagproctoring_scan', $where) as $row) {
            $row->earlier = false;
            $current[(int) $row->userid] = $row;
        }
        $earlier = [];
        foreach ($DB->get_records('quizaccess_tagproctoring_scanhist', $where, 'attemptid ASC, id DESC') as $row) {
            if ((int) $row->attemptid > 0) {
                $row->earlier = true;
                $earlier[(int) $row->userid][] = $row;
            }
        }
        $checks = [];
        foreach ($attempts as $attempt) {
            $attemptid = (int) $attempt->id;
            $userid = (int) $attempt->userid;
            $now = $current[$userid] ?? null;
            if ($now && (int) $now->attemptid === $attemptid) {
                $checks[$attemptid] = $now;
                continue;
            }
            $candidates = array_filter(
                $earlier[$userid] ?? [],
                static fn($row) => (int) $row->attemptid >= $attemptid
            );
            if ($now) {
                $candidates[] = $now;
            }
            foreach ($candidates as $row) {
                $ended = (int) ($attempt->timefinish ?? 0);
                if ((int) $row->attemptid === $attemptid || $ended === 0 || (int) $row->timecreated <= $ended) {
                    $checks[$attemptid] = $row;
                    break;
                }
            }
        }
        return $checks;
    }

    /**
     * The check that belongs to one attempt.
     *
     * @param \stdClass $attempt Attempt: id, quiz, userid, timefinish.
     * @return \stdClass|null Check row, see for_attempts().
     */
    public static function for_attempt(\stdClass $attempt): ?\stdClass {
        return self::for_attempts((int) $attempt->quiz, [$attempt])[(int) $attempt->id] ?? null;
    }

    /**
     * Whether a check was flagged, and its identity verdict, as the risk calculation expects them.
     *
     * @param \stdClass|null $check Check row of an attempt.
     * @return array [bool suspicious, int|null identity verdict]
     */
    public static function verdict(?\stdClass $check): array {
        return [
            $check && !empty($check->scan_suspicious),
            isset($check->face_match_verified) ? (int) $check->face_match_verified : null,
        ];
    }

    /**
     * Whether the student may record or replace readiness evidence (room scan, selfie, ID photo) now.
     *
     * Evidence can only be (re)recorded while the readiness check is required: no record yet, an
     * incomplete record, a teacher-granted new check (needs_rescan), or - when the quiz asks for a new
     * room scan before every attempt - while no attempt is in progress. A complete check stays open until
     * it is used for an attempt (a room scan redo asked for by the plugin must be accepted); once used it is
     * locked, so a student cannot overwrite flagged evidence afterwards. The same holds for a check taken to
     * continue an attempt that was already open.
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
            && (string) $scan->selfie_filename !== ''
            && ((string) $scan->idphoto_filename !== '' || !self::id_photo_required($quizid));
        if (!$complete) {
            return true;
        }
        $openbefore = $DB->record_exists_select(
            'quiz_attempts',
            'quiz = :quiz AND userid = :userid AND state = :state AND timestart < :taken',
            ['quiz' => $quizid, 'userid' => $userid, 'state' => 'inprogress', 'taken' => (int) $scan->timecreated]
        );
        if ((int) $scan->attemptid === 0 && $openbefore) {
            // The attempt was already open when this check was taken (e.g. proctoring was switched on later), and
            // the check has not been used to continue it yet: a room scan redo asked for by the plugin is accepted.
            return true;
        }
        if ($settings && !empty($settings->rescanperattempt)) {
            // A fresh check is taken before every attempt: allowed until the next attempt starts.
            return !$DB->record_exists('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid, 'state' => 'inprogress']);
        }
        // One check for the quiz: it stays open until it is used for an attempt, so a room scan redo asked
        // for by the plugin (e.g. a phone seen) is accepted. Earlier room scans are kept in the history.
        return (int) $scan->attemptid === 0
            && !$DB->record_exists('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid]);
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
     * The student is on the attempt page: evidence that belongs to no attempt yet is locked to this one.
     *
     * Covers a student who finished the check while continuing an open attempt and then reloaded the page
     * instead of pressing start, so the quiz never reported the check as passed.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @param int $attemptid Attempt id.
     */
    public static function link_unused(int $quizid, int $userid, int $attemptid): void {
        global $DB;
        $unused = ['quizid' => $quizid, 'userid' => $userid, 'attemptid' => 0, 'needs_rescan' => 0];
        $open = ['id' => $attemptid, 'quiz' => $quizid, 'userid' => $userid, 'state' => 'inprogress'];
        if ($DB->record_exists('quizaccess_tagproctoring_scan', $unused) && $DB->record_exists('quiz_attempts', $open)) {
            self::mark_used($quizid, $userid, $attemptid);
        }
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

    /** Default confidence (0-1) above which ONE sighting of a phone in the room scan counts. */
    public const CLEAR_PHONE_DEFAULT = 0.6;

    /** Takes in which a clear single phone sighting asks for a new scan; later takes are accepted and flagged. */
    public const CLEAR_PHONE_MAX_REDO = 2;

    /**
     * Decide whether a room scan must be redone and whether it is suspicious.
     *
     * An object seen in at least $mindetections checks always asks for a new scan (as before). One clear
     * sighting of a phone (confidence >= $clearphone) also asks for a new scan in the first
     * CLEAR_PHONE_MAX_REDO takes; after that the scan is accepted but marked suspicious, so a student
     * is never stuck by a misdetection and the reviewer still checks it.
     *
     * @param array $counts class => number of checks it was seen in
     * @param array $best class => best confidence (0-1)
     * @param int $take Number of this take (1 = first upload in this wizard)
     * @param int $mindetections Minimum checks before an object counts
     * @param string[] $flaggedclasses Classes that count
     * @param float $clearphone Confidence for a clear phone sighting (0 = off)
     * @return array ['flagged' => string[], 'suspicious' => int, 'redo' => bool, 'clearphone' => int (score %, 0 = none)]
     */
    public static function judge_scan(
        array $counts,
        array $best,
        int $take,
        int $mindetections,
        array $flaggedclasses,
        float $clearphone
    ): array {
        $flagged = [];
        $redo = false;
        foreach ($flaggedclasses as $cls) {
            if (!empty($counts[$cls]) && (int) $counts[$cls] >= $mindetections) {
                $flagged[] = $cls;
                $redo = true;
            }
        }
        $clear = 0;
        $phone = 'cell phone';
        $score = isset($best[$phone]) && is_numeric($best[$phone]) ? (float) $best[$phone] : 0.0;
        $phonewatched = in_array($phone, $flaggedclasses, true) && !in_array($phone, $flagged, true);
        $clearsighting = $clearphone > 0 && $clearphone <= 1 && !empty($counts[$phone]) && $score >= $clearphone;
        if ($phonewatched && $clearsighting) {
            $flagged[] = $phone;
            $clear = (int) round(min(1, $score) * 100);
            if ($take <= self::CLEAR_PHONE_MAX_REDO) {
                $redo = true;
            }
        }
        return ['flagged' => $flagged, 'suspicious' => $flagged ? 1 : 0, 'redo' => $redo, 'clearphone' => $clear];
    }

    /**
     * Objects of a stored scan to show the teacher: those seen in at least $mindetections checks, plus a
     * clear phone sighting ("clear_phone"). Keys starting with "_" are notes (e.g. the phone score), not objects.
     *
     * @param string|null $json Stored scan_objects.
     * @param int $mindetections Minimum checks.
     * @return array class => count
     */
    public static function shown_objects(?string $json, int $mindetections): array {
        $objects = $json ? json_decode($json, true) : null;
        if (!is_array($objects)) {
            return [];
        }
        $shown = [];
        foreach ($objects as $cls => $count) {
            $cls = (string) $cls;
            if ($cls === '' || $cls[0] === '_') {
                continue;
            }
            if (in_array($cls, ['clear_phone', 'earlier_phone'], true) ? (int) $count > 0 : (int) $count >= $mindetections) {
                $shown[$cls] = (int) $count;
            }
        }
        $notturned = self::camera_not_turned($objects['_detector'] ?? null);
        if ($notturned) {
            // Number of parts (desk, under the desk) where the camera seemed to stay on the student.
            $shown['camera_not_turned'] = count($notturned);
        }
        if (self::room_not_shown($objects['_detector'] ?? null)) {
            // The camera hardly moved in the room part (build 2026121216): shown to the reviewer, no points.
            $shown['room_not_shown'] = 1;
        }
        if (!empty($objects['_detector']['rot'])) {
            // The camera picture was sideways and the checks turned it upright (build 2026121218). Information.
            $shown['camera_sideways'] = 1;
        }
        if (self::not_checked($objects['_detector'] ?? null)) {
            // The room check did not run (build 2026121212): shown to the reviewer, no points.
            $shown['scan_not_checked'] = 1;
        }
        return $shown;
    }

    /**
     * Whether the room check looked at (almost) nothing in this scan, because it did not start on the student's
     * computer (build 2026121212): fewer than 3 checks in the whole scan. Scans saved before the detector record
     * existed are not judged.
     *
     * @param mixed $stats Clean detector record (see clean_scan_stats), or anything else.
     * @return bool
     */
    public static function not_checked($stats): bool {
        if (!is_array($stats) || !isset($stats['checks']) || !is_array($stats['checks'])) {
            return false;
        }
        return array_sum(array_map('intval', $stats['checks'])) < 3;
    }

    /**
     * Whether the camera hardly moved in the room part of the scan (build 2026121216): less than the site minimum
     * that applied when the scan was recorded, in picture widths. Scans without the measure are not judged.
     *
     * @param mixed $stats Clean detector record (see clean_scan_stats), or anything else.
     * @return bool
     */
    public static function room_not_shown($stats): bool {
        if (!is_array($stats) || !isset($stats['roomturn'], $stats['roommin'])) {
            return false;
        }
        return (int) $stats['roommin'] > 0 && (float) $stats['roomturn'] < (int) $stats['roommin'];
    }

    /**
     * Clean the detector record sent with a room scan (scan_stats): what the detector did per part.
     *
     * @param string $raw JSON from the browser.
     * @return array|null Clean record, or null when missing or invalid.
     */
    public static function clean_scan_stats(string $raw): ?array {
        $in = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($in)) {
            return null;
        }
        $out = ['checks' => [], 'face' => []];
        foreach (['checks', 'face'] as $group) {
            foreach (['room', 'desk', 'under'] as $part) {
                $n = $in[$group][$part] ?? 0;
                $out[$group][$part] = is_numeric($n) ? max(0, min(1000, (int) $n)) : 0;
            }
        }
        $phone = $in['phone'] ?? 0;
        $out['phone'] = is_numeric($phone) ? max(0.0, min(1.0, round((float) $phone, 2))) : 0.0;
        $ready = $in['ready'] ?? -1;
        $out['ready'] = is_numeric($ready) ? max(-1.0, min(600.0, round((float) $ready, 1))) : -1.0;
        // Object model used in the browser (1.0.22: YOLO11n, COCO-SSD only as a fallback).
        $model = $in['model'] ?? '';
        $out['model'] = in_array($model, ['yolo11n', 'coco-ssd', 'none'], true) ? $model : 'unknown';
        // Seconds the camera moved too fast (build 2026121211).
        $fast = $in['fast'] ?? 0;
        $out['fast'] = is_numeric($fast) ? max(0.0, min(600.0, round((float) $fast, 1))) : 0.0;
        // Picture widths the camera moved in the room part, and the site minimum then (build 2026121216).
        if (isset($in['roomturn'], $in['roommin']) && is_numeric($in['roomturn']) && is_numeric($in['roommin'])) {
            $out['roomturn'] = max(0.0, min(1000.0, round((float) $in['roomturn'], 1)));
            // 10 = QUIZACCESS_TAGPROCTORING_MAX_ROOM_TURN (lib.php may not be loaded here).
            $out['roommin'] = max(0, min(10, (int) $in['roommin']));
        }
        // Degrees the camera picture was turned for the checks (build 2026121218: a sideways camera).
        if (isset($in['rot']) && is_numeric($in['rot'])) {
            $out['rot'] = in_array((int) $in['rot'], [90, 270], true) ? (int) $in['rot'] : 0;
        }
        return $out;
    }

    /**
     * Parts of the room scan (room, desk, under the desk) where the student's face was seen in most checks,
     * which means the camera was not turned there.
     *
     * A part counts when the face was in at least 60% of at least 2 of its checks. When the face was in at
     * least 80% of at least 4 checks of the whole scan, a part with a single check counts too (a short scan
     * with the camera on the student: Andrei's TEST attempt 271, 11 s, 7 checks, face in all 7).
     *
     * @param mixed $stats Clean detector record (see clean_scan_stats), or anything else.
     * @return string[] Part names, e.g. ['desk', 'under'].
     */
    public static function camera_not_turned($stats): array {
        if (!is_array($stats) || !isset($stats['checks'], $stats['face'])) {
            return [];
        }
        $parts = [];
        $allchecks = 0;
        $allfaces = 0;
        foreach (['room', 'desk', 'under'] as $part) {
            $allchecks += (int) ($stats['checks'][$part] ?? 0);
            $allfaces += min((int) ($stats['face'][$part] ?? 0), (int) ($stats['checks'][$part] ?? 0));
        }
        $wholescan = $allchecks >= 4 && $allfaces >= 0.8 * $allchecks;
        foreach (['room', 'desk', 'under'] as $part) {
            $checks = (int) ($stats['checks'][$part] ?? 0);
            $faces = (int) ($stats['face'][$part] ?? 0);
            if (($checks >= 2 && $faces >= 0.6 * $checks) || ($wholescan && $checks === 1)) {
                $parts[] = $part;
            }
        }
        return $parts;
    }

    /**
     * Phone in a stored room scan: the best score in % for a clear sighting, 1 when it was only counted
     * often enough, 0 when there was none.
     *
     * @param string|null $json Stored scan_objects.
     * @param int $mindetections Minimum checks for a counted object.
     * @return int
     */
    public static function phone_in_scan(?string $json, int $mindetections): int {
        $objects = $json ? json_decode($json, true) : null;
        if (!is_array($objects)) {
            return 0;
        }
        if (!empty($objects['clear_phone'])) {
            return max(1, min(100, (int) ($objects['_phone_score'] ?? 1)));
        }
        return (int) ($objects['cell phone'] ?? 0) >= max(1, $mindetections) ? 1 : 0;
    }

    /**
     * Phone in an earlier room scan of the same check (scans replaced in the last 6 hours and not yet used
     * by an attempt). Such an attempt is rated at least Needs Review, even when the last scan is clean.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @param int $mindetections Minimum checks for a counted object.
     * @return int Best phone score in % (1 = counted only), 0 = none.
     */
    public static function earlier_phone(int $quizid, int $userid, int $mindetections): int {
        global $DB;
        // Scans kept before the last used check belong to an earlier attempt, which they already marked.
        $lastused = (int) $DB->get_field_select(
            'quizaccess_tagproctoring_scanhist',
            'MAX(id)',
            'quizid = ? AND userid = ? AND attemptid > 0',
            [$quizid, $userid]
        );
        $rows = $DB->get_records_select(
            'quizaccess_tagproctoring_scanhist',
            'quizid = ? AND userid = ? AND attemptid = 0 AND timereplaced >= ? AND id > ?',
            [$quizid, $userid, time() - 6 * HOURSECS, $lastused],
            '',
            'id, scan_objects'
        );
        $best = 0;
        foreach ($rows as $row) {
            $best = max($best, self::phone_in_scan($row->scan_objects, $mindetections));
        }
        return $best;
    }

    /**
     * Whether the quiz asks for a photo of an ID document.
     *
     * The site master switch wins when it is off; otherwise the per-quiz setting decides (on unless switched off).
     *
     * @param int $quizid Quiz id.
     * @return bool
     */
    public static function id_photo_required(int $quizid): bool {
        global $DB;
        $site = get_config('quizaccess_tagproctoring', 'requireidphoto');
        if ($site !== false && !(int) $site) {
            return false;
        }
        $value = $DB->get_field('quizaccess_tagproctoring_settings', 'requireidphoto', ['quizid' => $quizid]);
        return $value === false || $value === null || (int) $value === 1;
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
