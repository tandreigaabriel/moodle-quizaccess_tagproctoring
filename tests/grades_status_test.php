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
 * Grades status and teacher decisions.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\scan_record;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');

/**
 * Checks grades status overrides.
 *
 * @covers \quizaccess_tagproctoring\local\scan_record
 */
final class grades_status_test extends \advanced_testcase {
    /**
     * Teacher overrides apply only to the requested quiz.
     */
    public function test_override_changes_attempt_status(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $makeattempt = static function (int $quizid, int $uniqueid) use ($DB, $student): int {
            return (int) $DB->insert_record('quiz_attempts', (object) [
                'quiz' => $quizid, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => $uniqueid,
                'layout' => '', 'state' => 'inprogress', 'timestart' => time(), 'timemodified' => time(),
            ]);
        };
        $attemptid = $makeattempt($quiz->id, 900201);
        $otherattemptid = $makeattempt($other->id, 900202);
        $DB->insert_record('quizaccess_tagproctoring_events', (object) [
            'quizid' => $quiz->id, 'userid' => $student->id, 'attemptid' => $attemptid,
            'eventtype' => 'screensharestop', 'detail' => 'test', 'timecreated' => time(),
        ]);
        $statuses = quizaccess_tagproctoring_grades_status($quiz->id);
        $this->assertSame('high', $statuses[$attemptid]['risk']);
        $this->assertArrayNotHasKey($otherattemptid, $statuses);
        $this->assertFalse($statuses[$attemptid]['reviewed']);
        scan_record::set_override($attemptid, true, $teacher->id);
        // A teacher marking "Valid" gives a verdict, so Grades shows it like the Proctoring Report does.
        $this->assertSame('low', quizaccess_tagproctoring_grades_status($quiz->id)[$attemptid]['risk']);
        $this->assertTrue(quizaccess_tagproctoring_grades_status($quiz->id)[$attemptid]['reviewed']);
        scan_record::set_override($attemptid, false, $teacher->id);
        $this->assertSame('high', quizaccess_tagproctoring_grades_status($quiz->id)[$attemptid]['risk']);
        $this->assertFalse(quizaccess_tagproctoring_grades_status($quiz->id)[$attemptid]['reviewed']);
    }
    /**
     * A rejected identity match contributes to the same risk as the report.
     */
    public function test_failed_face_match_contributes_to_risk(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => 900203,
            'layout' => '', 'state' => 'inprogress', 'timestart' => time(), 'timemodified' => time(),
        ]);
        scan_record::upsert($quiz->id, $student->id, ['face_match_verified' => 0]);
        $DB->insert_record('quizaccess_tagproctoring_events', (object) [
            'quizid' => $quiz->id, 'userid' => $student->id, 'attemptid' => $attemptid,
            'eventtype' => 'tabswitch', 'detail' => '', 'timecreated' => time(),
        ]);
        $this->assertSame('high', quizaccess_tagproctoring_grades_status($quiz->id)[$attemptid]['risk']);
    }

    /**
     * Insert a finished attempt for a student.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @param int $uniqueid Distinct question usage id (unique key of quiz_attempts).
     * @return int Attempt id.
     */
    private function attempt(int $quizid, int $userid, int $uniqueid): int {
        global $DB;
        return (int) $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quizid, 'userid' => $userid, 'attempt' => 1, 'uniqueid' => $uniqueid, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time() - 600,
            'timefinish' => time(), 'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
    }

    /**
     * Log one proctoring event.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @param int $attemptid Attempt id.
     * @param string $type Event type.
     */
    private function event(int $quizid, int $userid, int $attemptid, string $type): void {
        global $DB;
        $DB->insert_record('quizaccess_tagproctoring_events', (object) [
            'quizid' => $quizid, 'userid' => $userid, 'attemptid' => $attemptid, 'timecreated' => time(),
            'eventtype' => $type, 'detail' => '',
        ]);
    }

    /**
     * Not reviewed: the automatic risk is returned but flagged as not reviewed; reviewed: the same
     * risk with reviewed = true; Mark as Valid: low; events of other quizzes do not count.
     */
    public function test_verdict_only_after_review(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $other = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $s1 = $this->getDataGenerator()->create_user();
        $s2 = $this->getDataGenerator()->create_user();
        $s3 = $this->getDataGenerator()->create_user();

        $a1 = $this->attempt($quiz->id, $s1->id, 910001);
        $a2 = $this->attempt($quiz->id, $s2->id, 910002);
        $a3 = $this->attempt($quiz->id, $s3->id, 910003);
        $b1 = $this->attempt($other->id, $s1->id, 910004);

        // A1: two tab switches (20, medium), not reviewed.
        $this->event($quiz->id, $s1->id, $a1, 'tabswitch');
        $this->event($quiz->id, $s1->id, $a1, 'tabswitch');
        // Another quiz's events never count here.
        $this->event($other->id, $s1->id, $b1, 'screenshare');
        // A2: multiple faces (40, medium), reviewed by a teacher.
        $this->event($quiz->id, $s2->id, $a2, 'multiplefaces');
        $DB->insert_record('quizaccess_tagproctoring_overrides', (object) [
            'attemptid' => $a2, 'valid_override' => 0, 'overriddenby' => 2, 'timecreated' => time(),
            'reviewed' => 1, 'reviewedby' => 2, 'timereviewed' => time(),
        ]);
        // A3: screen share (50, high), marked Valid and reviewed.
        $this->event($quiz->id, $s3->id, $a3, 'screenshare');
        $DB->insert_record('quizaccess_tagproctoring_overrides', (object) [
            'attemptid' => $a3, 'valid_override' => 1, 'overriddenby' => 2, 'timecreated' => time(),
            'reviewed' => 1, 'reviewedby' => 2, 'timereviewed' => time(),
        ]);

        $status = quizaccess_tagproctoring_grades_status((int) $quiz->id);

        $this->assertCount(3, $status);
        $this->assertSame(['score' => 20, 'risk' => 'medium', 'reviewed' => false], $status[(string) $a1]);
        $this->assertSame(['score' => 40, 'risk' => 'medium', 'reviewed' => true], $status[(string) $a2]);
        $this->assertSame('low', $status[(string) $a3]['risk']);
        $this->assertTrue($status[(string) $a3]['reviewed']);
        $this->assertArrayNotHasKey((string) $b1, $status);
    }

    /**
     * A quiz without attempts gives an empty list.
     */
    public function test_no_attempts(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->assertSame([], quizaccess_tagproctoring_grades_status((int) $quiz->id));
    }
}
