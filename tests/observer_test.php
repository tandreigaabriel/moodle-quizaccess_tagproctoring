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
 * Event observer regressions.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

/**
 * Tests for the event observers.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \quizaccess_tagproctoring\local\observer
 */
final class observer_test extends \advanced_testcase {
    /**
     * Deleting a student's attempt flags their room scan for a new readiness check,
     * without touching other students or the stored evidence.
     */
    /**
     * Starting an attempt links the evidence to it and consumes a granted new check.
     */
    public function test_attempt_started_locks_the_evidence(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $quiz->id, 'userid' => $student->id, 'attemptid' => 0, 'timecreated' => time(),
            'filename' => 'roomscan.webm', 'selfie_filename' => 'selfie.jpg', 'idphoto_filename' => 'id.jpg',
            'needs_rescan' => 1,
        ]);
        // Like mod_quiz, do not pass the quiz id in the event data: the observer reads it from the attempt.
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => 900042, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time(), 'timefinish' => 0,
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $event = \mod_quiz\event\attempt_started::create([
            'objectid' => $attemptid,
            'relateduserid' => $student->id,
            'courseid' => $course->id,
            'context' => \context_module::instance($quiz->cmid),
        ]);
        $event->trigger();
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quiz->id, 'userid' => $student->id]);
        $this->assertSame((int) $attemptid, (int) $scan->attemptid);
        $this->assertSame(0, (int) $scan->needs_rescan);
        $this->assertFalse(\quizaccess_tagproctoring\local\scan_record::replacement_allowed($quiz->id, $student->id));
    }

    public function test_attempt_deleted_requires_a_new_scan(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        foreach ([$student, $other] as $user) {
            $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
                'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => 0, 'timecreated' => time(),
                'filename' => 'roomscan.webm', 'selfie_filename' => 'selfie.jpg', 'idphoto_filename' => 'id.jpg',
                'needs_rescan' => 0,
            ]);
        }

        $event = \mod_quiz\event\attempt_deleted::create([
            'objectid' => 123456,
            'relateduserid' => $student->id,
            'context' => \context_module::instance($quiz->cmid),
            'other' => ['quizid' => $quiz->id],
        ]);
        $event->trigger();

        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quiz->id, 'userid' => $student->id]);
        $this->assertSame(1, (int) $scan->needs_rescan);
        $this->assertSame('roomscan.webm', $scan->filename, 'Previous evidence is kept until the new scan.');
        $otherscan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quiz->id, 'userid' => $other->id]);
        $this->assertSame(0, (int) $otherscan->needs_rescan);
    }
    /**
     * Deleting an attempt removes only its own screenshot and event.
     */
    public function test_deleted_attempt_evidence_is_removed(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $context = \context_module::instance($quiz->cmid);
        $fs = get_file_storage();
        require_once($GLOBALS['CFG']->dirroot . '/mod/quiz/locallib.php');
        $this->setAdminUser();
        $attempts = [];
        foreach ([1, 2] as $number) {
            $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $context);
            $usage->set_preferred_behaviour('deferredfeedback');
            \question_engine::save_questions_usage_by_activity($usage);
            $attemptid = $DB->insert_record('quiz_attempts', (object) [
                'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => $number, 'uniqueid' => $usage->get_id(),
                'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time(),
                'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
            ]);
            $attempts[] = $attemptid;
            $filename = $attemptid . '.jpg';
            $fs->create_file_from_string([
                'contextid' => $context->id, 'component' => 'quizaccess_tagproctoring', 'filearea' => 'screenshots',
                'itemid' => $user->id, 'filepath' => '/', 'filename' => $filename,
            ], 'synthetic');
            $DB->insert_record('quizaccess_tagproctoring_screenshots', (object) [
                'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
                'timecreated' => time(), 'filename' => $filename, 'source' => 'tabswitch',
            ]);
            $DB->insert_record('quizaccess_tagproctoring_events', (object) [
                'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
                'timecreated' => time(), 'eventtype' => 'tabswitch', 'detail' => '',
            ]);
        }
        foreach ($attempts as $attemptid) {
            $DB->insert_record('quizaccess_tagproctoring_alive', (object) [
                'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid, 'minutes' => '{}',
            ]);
        }
        $scanid = $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => 0, 'timecreated' => time(),
            'filename' => 'roomscan.webm', 'needs_rescan' => 0,
        ]);
        quiz_delete_attempt($attempts[0], $quiz);
        $this->assertFalse($DB->record_exists('quiz_attempts', ['id' => $attempts[0]]));
        $this->assertTrue($DB->record_exists('quiz_attempts', ['id' => $attempts[1]]));
        $this->assertSame(1, (int) $DB->get_field('quizaccess_tagproctoring_scan', 'needs_rescan', ['id' => $scanid]));
        foreach ([$attempts[0] => false, $attempts[1] => true] as $attemptid => $exists) {
            $this->assertSame($exists, $DB->record_exists('quizaccess_tagproctoring_screenshots', ['attemptid' => $attemptid]));
            $this->assertSame($exists, $DB->record_exists('quizaccess_tagproctoring_events', ['attemptid' => $attemptid]));
            $this->assertSame($exists, $DB->record_exists('quizaccess_tagproctoring_alive', ['attemptid' => $attemptid]));
            $this->assertSame($exists, $fs->file_exists(
                $context->id,
                'quizaccess_tagproctoring',
                'screenshots',
                $user->id,
                '/',
                $attemptid . '.jpg'
            ));
        }
    }

    /**
     * External deletion uses exact keys and failed objects are retried after attempt deletion.
     */
    public function test_external_screenshots_retry_after_attempt_deletion(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('retentiondays', 0, 'quizaccess_tagproctoring');
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $context = \context_module::instance($quiz->cmid);
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $context);
        $usage->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($usage);
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => $usage->get_id(),
            'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time(),
            'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        foreach (['one.jpg', 'two.jpg'] as $filename) {
            $DB->insert_record('quizaccess_tagproctoring_screenshots', (object) [
                'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
                'timecreated' => time(), 'filename' => $filename, 'source' => 'tabswitch',
            ]);
        }
        $keys = [];
        $fail = true;
        $store = $this->createMock(\quizaccess_tagproctoring\local\media_store::class);
        $store->method('object_key')->willReturnCallback(
            fn($quizid, $userid, $area, $filename = '') => "evidence/$quizid/$userid/$area/$filename"
        );
        $store->method('delete')->willReturnCallback(function ($key) use (&$keys, &$fail) {
            $keys[] = $key;
            if ($fail && str_ends_with($key, '/two.jpg')) {
                throw new \RuntimeException('Synthetic failure');
            }
            return true;
        });
        \quizaccess_tagproctoring\local\media_stores::set_test_store($store);
        try {
            quiz_delete_attempt($attemptid, $quiz);
            $this->assertDebuggingCalled('External screenshot deletion failed; retained for retry.');
            $this->assertFalse($DB->record_exists('quiz_attempts', ['id' => $attemptid]));
            $expected = ["evidence/$quiz->id/$user->id/screenshots/one.jpg",
                "evidence/$quiz->id/$user->id/screenshots/two.jpg"];
            sort($keys);
            sort($expected);
            $this->assertSame($expected, $keys);
            $this->assertSame(['two.jpg'], array_values($DB->get_fieldset_select(
                'quizaccess_tagproctoring_screenshots',
                'filename',
                'attemptid = ?',
                [$attemptid]
            )));
            $fail = false;
            $keys = [];
            ob_start();
            try {
                (new \quizaccess_tagproctoring\task\cleanup_files())->execute();
            } finally {
                ob_end_clean();
            }
            $this->assertSame(["evidence/$quiz->id/$user->id/screenshots/two.jpg"], $keys);
            $this->assertFalse($DB->record_exists('quizaccess_tagproctoring_screenshots', ['attemptid' => $attemptid]));
        } finally {
            \quizaccess_tagproctoring\local\media_stores::set_test_store(null);
        }
    }

    /**
     * The actual delete scan POST deletes scan evidence without deleting attempts or screenshots.
     */
    public function test_delete_scan_post_preserves_attempt_and_screenshots(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900777,
            'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time(),
            'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $context = \context_module::instance($quiz->cmid);
        $fs = get_file_storage();
        foreach (['roomscan' => 'scan.webm', 'screenshots' => 'shot.jpg'] as $area => $filename) {
            $fs->create_file_from_string([
                'contextid' => $context->id, 'component' => 'quizaccess_tagproctoring', 'filearea' => $area,
                'itemid' => $user->id, 'filepath' => '/', 'filename' => $filename,
            ], 'synthetic');
        }
        $scanid = $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'filename' => 'scan.webm',
        ]);
        $historyid = $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'timereplaced' => time(), 'filename' => 'old.webm',
        ]);
        $shotid = $DB->insert_record('quizaccess_tagproctoring_screenshots', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'filename' => 'shot.jpg', 'source' => 'tabswitch',
        ]);
        $post = $_POST;
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['cid' => $course->id, 'cmid' => $quiz->cmid, 'qid' => $quiz->id,
            'userid' => $user->id, 'sesskey' => sesskey()];
        try {
            try {
                include($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/delete_scan.php');
                $this->fail('Expected the CLI redirect exception.');
            } catch (\moodle_exception $e) {
                $this->assertSame('redirecterrordetected', $e->errorcode);
            }
        } finally {
            $_POST = $post;
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $method;
            }
        }
        $this->assertFalse($DB->record_exists('quizaccess_tagproctoring_scan', ['id' => $scanid]));
        $this->assertFalse($DB->record_exists('quizaccess_tagproctoring_scanhist', ['id' => $historyid]));
        $this->assertFalse($fs->file_exists($context->id, 'quizaccess_tagproctoring', 'roomscan', $user->id, '/', 'scan.webm'));
        $this->assertTrue($DB->record_exists('quiz_attempts', ['id' => $attemptid]));
        $this->assertTrue($DB->record_exists('quizaccess_tagproctoring_screenshots', ['id' => $shotid]));
        $this->assertTrue($fs->file_exists($context->id, 'quizaccess_tagproctoring', 'screenshots', $user->id, '/', 'shot.jpg'));
    }

    /**
     * Submitting a practice attempt queues no alert email; a normal proctored quiz still does.
     * A queued email is dropped if the quiz became a practice exam before it was sent.
     */
    public function test_practice_exam_sends_no_alert_email(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('emailalerts', 1, 'quizaccess_tagproctoring');
        set_config('emailrecipients', 'reviewer@example.com', 'quizaccess_tagproctoring');

        $course = $this->getDataGenerator()->create_course();
        $practice = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $normal = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        // Creating a quiz may already add its settings row: update it, or add one.
        $setsettings = function (int $quizid, int $practicemode) use ($DB): int {
            $row = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quizid]);
            if ($row) {
                $row->enabled = 1;
                $row->practicemode = $practicemode;
                $DB->update_record('quizaccess_tagproctoring_settings', $row);
                return (int) $row->id;
            }
            $settings = (object) ['quizid' => $quizid, 'enabled' => 1, 'practicemode' => $practicemode];
            return (int) $DB->insert_record('quizaccess_tagproctoring_settings', $settings);
        };
        $setsettings($practice->id, 1);
        $normalsettingsid = $setsettings($normal->id, 0);

        $classname = '\quizaccess_tagproctoring\task\send_attempt_alert';
        $submit = function (\stdClass $quiz, int $uniqueid) use ($DB, $course, $student): int {
            $attemptid = (int) $DB->insert_record('quiz_attempts', (object) [
                'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => $uniqueid, 'layout' => '',
                'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(),
                'timefinish' => time(), 'timemodified' => time(), 'timemodifiedoffline' => 0,
            ]);
            // Call the observer directly: external observers are deferred while a database transaction
            // is open, which made the dispatch-based version of this test depend on the database driver.
            $event = \mod_quiz\event\attempt_submitted::create([
                'objectid' => $attemptid,
                'relateduserid' => $student->id,
                'courseid' => $course->id,
                'context' => \context_module::instance($quiz->cmid),
                'other' => ['quizid' => $quiz->id, 'submitterid' => $student->id, 'studentisonline' => true],
            ]);
            \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
            return $attemptid;
        };

        $submit($practice, 900101);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks($classname), 'Practice exam: no email queued.');

        $normalattemptid = $submit($normal, 900102);
        $tasks = \core\task\manager::get_adhoc_tasks($classname);
        $this->assertCount(1, $tasks, 'Normal proctored quiz: alert email queued.');

        // Enough flags for a high-risk alert: the normal quiz sends one email.
        $types = ['tabswitch', 'tabswitch', 'tabswitch', 'screensharestop', 'fullscreenexit', 'fullscreenexit',
            'fullscreenexit', 'copypaste', 'devtools'];
        foreach ($types as $type) {
            $DB->insert_record('quizaccess_tagproctoring_events', (object) [
                'attemptid' => $normalattemptid, 'userid' => $student->id, 'quizid' => $normal->id,
                'eventtype' => $type, 'detail' => 'test', 'timecreated' => time(),
            ]);
        }
        $task = reset($tasks);
        $sink = $this->redirectEmails();
        $task->execute();
        $this->assertSame(1, $sink->count(), 'Normal proctored quiz: one alert email.');
        $sink->clear();

        // The quiz becomes a practice exam before a queued email is sent: nothing is sent.
        $DB->set_field('quizaccess_tagproctoring_settings', 'practicemode', 1, ['id' => $normalsettingsid]);
        $task->execute();
        $this->assertSame(0, $sink->count(), 'Practice exam: queued email dropped.');
        $sink->close();
    }
    /**
     * AI review is queued once only when enabled.
     * @covers \quizaccess_tagproctoring\local\observer::attempt_submitted
     */
    public function test_ai_review_queue(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900044, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $event = \mod_quiz\event\attempt_submitted::create([
            'objectid' => $attemptid, 'relateduserid' => $user->id,
            'context' => \context_module::instance($quiz->cmid), 'other' => ['quizid' => $quiz->id, 'submitterid' => $user->id],
        ]);
        set_config('emailalerts', 0, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
        set_config('aireview_enabled', 0, 'quizaccess_tagproctoring');
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        $conditions = ['classname' => '\\quizaccess_tagproctoring\\task\\aireview_attempt'];
        $this->assertSame(0, $DB->count_records('task_adhoc', $conditions));
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'https://example.com', 'quizaccess_tagproctoring');
        set_config('aireview_external_ack', 0, 'quizaccess_tagproctoring');
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        $this->assertSame(0, $DB->count_records('task_adhoc', $conditions));
        set_config('aireview_external_ack', 1, 'quizaccess_tagproctoring');
        // Proctoring is off for this quiz (no settings row, then a row with it unticked): nothing to review.
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        $this->assertSame(0, $DB->count_records('task_adhoc', $conditions));
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) ['quizid' => $quiz->id, 'enabled' => 0]);
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        $this->assertSame(0, $DB->count_records('task_adhoc', $conditions));
        $this->assertSame(0, $DB->count_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid]));
        $DB->set_field('quizaccess_tagproctoring_settings', 'enabled', 1, ['quizid' => $quiz->id]);
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        $this->assertSame(1, $DB->count_records('task_adhoc', $conditions));
        $DB->delete_records('task_adhoc', $conditions);
        $DB->delete_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid]);
        set_config('aireview_external_ack', 0, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        \quizaccess_tagproctoring\local\observer::attempt_submitted($event);
        $this->assertSame(1, $DB->count_records('task_adhoc', $conditions));
        $this->assertEquals('queued', $DB->get_field(
            'quizaccess_tagproctoring_aireview',
            'status',
            ['attemptid' => $attemptid, 'source' => 'run']
        ));
        set_config('aireview_enabled', 0, 'quizaccess_tagproctoring');
        $task = new \quizaccess_tagproctoring\task\aireview_attempt();
        $task->set_custom_data(['attemptid' => $attemptid]);
        // Turned off after queueing: the task closes the marker and ends without an exception (no retries).
        $task->execute();
        $this->assertEquals('failed', $DB->get_field(
            'quizaccess_tagproctoring_aireview',
            'status',
            ['attemptid' => $attemptid, 'source' => 'run']
        ));
    }

    /**
     * Deleting an attempt removes only its AI suggestions.
     * @covers \quizaccess_tagproctoring\local\observer::attempt_deleted
     */
    public function test_attempt_deletion_removes_ai_review(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        foreach ([12345, 12346] as $id) {
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
                'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $id,
                'source' => 'selfie', 'sourceref' => 'selfie.jpg', 'status' => 'done', 'timecreated' => time(),
            ]);
        }
        $event = \mod_quiz\event\attempt_deleted::create([
            'objectid' => 12345, 'relateduserid' => $user->id,
            'context' => \context_module::instance($quiz->cmid), 'other' => ['quizid' => $quiz->id],
        ]);
        \quizaccess_tagproctoring\local\observer::attempt_deleted($event);
        $this->assertSame(0, $DB->count_records('quizaccess_tagproctoring_aireview', ['attemptid' => 12345]));
        $this->assertSame(1, $DB->count_records('quizaccess_tagproctoring_aireview', ['attemptid' => 12346]));
    }
}
