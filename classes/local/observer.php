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
 * Event observer class for TAG Proctoring.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Handles Moodle events relevant to TAG Proctoring.
 */
class observer {
    /**
     * Fires when a quiz attempt is submitted.
     *
     * Queues a lightweight ad-hoc task that does all the heavy DB work and email
     * sending outside the event-dispatch critical path.
     *
     * @param \mod_quiz\event\attempt_submitted $event
     * @return void
     */
    public static function attempt_submitted(\mod_quiz\event\attempt_submitted $event): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        if (
            quizaccess_tagproctoring_aireview_config() !== null && aireview_runs::automatic()
                && ($attempt = $DB->get_record('quiz_attempts', ['id' => $event->objectid]))
                && $DB->record_exists('quizaccess_tagproctoring_settings', ['quizid' => $attempt->quiz, 'enabled' => 1])
                && !scan_record::is_practice((int) $attempt->quiz)
        ) {
            if (
                !$DB->record_exists(
                    'quizaccess_tagproctoring_aireview',
                    ['attemptid' => $attempt->id, 'source' => 'run']
                )
            ) {
                $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
                'quizid' => $attempt->quiz, 'userid' => $attempt->userid, 'attemptid' => $attempt->id,
                'source' => 'run', 'sourceref' => '', 'status' => 'queued', 'timecreated' => time(),
                ]);
            }
            $task = new \quizaccess_tagproctoring\task\aireview_attempt();
            $task->set_custom_data(['attemptid' => (int) $event->objectid]);
            \core\task\manager::queue_adhoc_task($task, true);
        }

        if (!get_config('quizaccess_tagproctoring', 'emailalerts')) {
            return;
        }

        $quizid = (int) ($event->other['quizid'] ?? 0);
        $userid = (int) $event->relateduserid;

        if (!$quizid || !$userid) {
            return;
        }

        if (scan_record::is_practice($quizid)) {
            return;
        }

        $task = new \quizaccess_tagproctoring\task\send_attempt_alert();
        $task->set_custom_data([
            'attemptid' => (int) $event->objectid,
            'quizid'    => $quizid,
            'userid'    => $userid,
            'courseid'  => (int) $event->courseid,
            'cmid'      => (int) $event->get_context()->instanceid,
        ]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * An attempt has started: link the readiness evidence to it and consume a teacher-granted new check.
     *
     * @param \mod_quiz\event\attempt_started $event Event.
     */
    public static function attempt_started(\mod_quiz\event\attempt_started $event): void {
        global $DB;
        $attemptid = (int) $event->objectid;
        $userid = (int) $event->relateduserid;
        // Moodle does not put the quiz id in this event's data: read it from the attempt.
        $quizid = (int) ($event->other['quizid'] ?? 0)
            ?: (int) $DB->get_field('quiz_attempts', 'quiz', ['id' => $attemptid]);
        if (!$quizid || !$userid) {
            return;
        }
        scan_record::mark_used($quizid, $userid, $attemptid);
    }

    /**
     * Fires when a quiz attempt is deleted (teacher/admin, quiz results page).
     *
     * The room scan, selfie and ID photo belong to the user and quiz, not to the attempt, so
     * they would otherwise let the next attempt skip the readiness check. Mark them as needing
     * a new scan: the previous evidence stays until the student records the new one.
     *
     * @param \mod_quiz\event\attempt_deleted $event
     * @return void
     */
    public static function attempt_deleted(\mod_quiz\event\attempt_deleted $event): void {
        global $DB;

        $attemptid = (int) $event->objectid;
        $store = media_stores::from_config();
        foreach ($DB->get_records('quizaccess_tagproctoring_screenshots', ['attemptid' => $attemptid]) as $shot) {
            screenshot_cleanup::delete($shot, $store);
        }
        foreach (['events', 'overrides', 'time', 'alive'] as $table) {
            $DB->delete_records('quizaccess_tagproctoring_' . $table, ['attemptid' => $attemptid]);
        }
        $DB->delete_records('quizaccess_tagproctoring_aireview', ['attemptid' => (int) $event->objectid]);

        $quizid = (int) ($event->other['quizid'] ?? 0);
        $userid = (int) $event->relateduserid;

        if (!$quizid || !$userid) {
            return;
        }

        $DB->set_field('quizaccess_tagproctoring_scan', 'needs_rescan', 1, ['quizid' => $quizid, 'userid' => $userid]);
    }
}
