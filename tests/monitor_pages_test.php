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
 * Monitoring runs during the exam only.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/rule.php');

/**
 * Moodle calls setup_attempt_page() on the attempt, summary and review pages.
 *
 * @covers \quizaccess_tagproctoring::setup_attempt_page
 */
final class monitor_pages_test extends \advanced_testcase {
    /**
     * The monitor starts for an open attempt and stays off on the results of a finished one.
     *
     * @dataProvider attempt_states_provider
     * @param string $state Attempt state.
     * @param bool $monitored Whether the monitor must start.
     */
    public function test_monitor_starts_for_open_attempts_only(string $state, bool $monitored): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => 900090, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => $state, 'timestart' => time() - HOURSECS,
            'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $page = new \moodle_page();
        $page->set_url('/mod/quiz/review.php', ['attempt' => $attemptid]);

        hook_callbacks::$monitorconfig = null;
        $rule = new \quizaccess_tagproctoring(\mod_quiz\quiz_settings::create($quiz->id, $student->id), time());
        $rule->setup_attempt_page($page);
        $started = hook_callbacks::$monitorconfig !== null;
        hook_callbacks::$monitorconfig = null;

        $this->assertSame($monitored, $started);
    }

    /**
     * Attempt states and whether the student is still in the exam.
     *
     * @return array
     */
    public static function attempt_states_provider(): array {
        return [
            'in progress' => ['inprogress', true],
            'time is up, not submitted yet' => ['overdue', true],
            'finished' => ['finished', false],
            'abandoned' => ['abandoned', false],
        ];
    }
}
