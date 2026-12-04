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
}
