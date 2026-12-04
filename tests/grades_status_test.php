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
        $statuses = quizaccess_tagproctoring_attempt_statuses($quiz->id);
        $this->assertSame('high', $statuses[$attemptid]['risk']);
        $this->assertArrayNotHasKey($otherattemptid, $statuses);
        scan_record::set_override($attemptid, true, $teacher->id);
        $this->assertSame('low', quizaccess_tagproctoring_attempt_statuses($quiz->id)[$attemptid]['risk']);
        scan_record::set_override($attemptid, false, $teacher->id);
        $this->assertSame('high', quizaccess_tagproctoring_attempt_statuses($quiz->id)[$attemptid]['risk']);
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
        $this->assertSame('high', quizaccess_tagproctoring_attempt_statuses($quiz->id)[$attemptid]['risk']);
    }
}
