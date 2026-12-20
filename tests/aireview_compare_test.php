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
 * AI review tests.
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\aireview_compare;

/**
 * Tests comparisons between AI observations and detector flags.
 */
final class aireview_compare_test extends \advanced_testcase {
    /**
     * Detector observations are linked to AI results.
     *
     * @covers \quizaccess_tagproctoring\local\aireview_compare::for_attempt
     */
    public function test_for_attempt_uses_detector_data(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $context = \context_module::instance($quiz->cmid);
        $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $context);
        $usage->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($usage);
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1,
            'uniqueid' => $usage->get_id(), 'layout' => '', 'state' => 'finished',
        ]);
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'filename' => 'scan.webm', 'scan_objects' => '{"extra_person":5}',
        ]);
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'source' => 'scanframe', 'sourceref' => 'scan.webm#0',
            'status' => 'done', 'people' => 1, 'objects' => '["phone"]',
        ]);
        $result = aireview_compare::for_attempt($attemptid);
        $this->assertSame(['phone'], $result['possible_miss']);
        $this->assertSame(['person'], $result['possible_false_alarm']);
        $DB->insert_record('quizaccess_tagproctoring_events', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'eventtype' => 'multiplefaces', 'detail' => '', 'timecreated' => time(),
        ]);
        $this->assertSame(['person'], aireview_compare::for_attempt($attemptid)['possible_false_alarm']);
        // A scan frame does not disprove an event from a screenshot source.
        $DB->set_field('quizaccess_tagproctoring_scan', 'scan_objects', '{}', ['quizid' => $quiz->id]);
        $this->assertSame([], aireview_compare::for_attempt($attemptid)['possible_false_alarm']);
    }

    /**
     * Panel is isolated by attempt and presents source-level suggestions.
     * @covers \quizaccess_tagproctoring\output\aireview_panel::for_attempt
     */
    public function test_panel_data(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $context = \context_module::instance($quiz->cmid);
        $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $context);
        $usage->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($usage);
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1,
            'uniqueid' => $usage->get_id(), 'layout' => '', 'state' => 'finished',
        ]);
        $panel = \quizaccess_tagproctoring\output\aireview_panel::class;
        $this->assertNull($panel::for_attempt($attemptid));
        $base = ['quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'source' => 'screenshot'];
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + [
            'sourceref' => 'shot.jpg', 'status' => 'done', 'people' => 1, 'objects' => '["phone"]',
        ]));
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + [
            'sourceref' => 'error.jpg', 'status' => 'error',
        ]));
        $DB->insert_record('quizaccess_tagproctoring_events', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'timecreated' => time(), 'eventtype' => 'multiplefaces', 'detail' => '',
        ]);
        $result = $panel::for_attempt($attemptid);
        $this->assertSame(1, $result['analysed']);
        $this->assertSame(1, $result['errors']);
        $this->assertCount(2, $result['images']);
        $this->assertCount(2, $result['signals']);
        $this->assertSame('phone', $result['signals'][0]['label']);
        $this->assertSame('shot.jpg', $result['signals'][0]['references']);
        $this->assertNull($panel::for_attempt($attemptid + 10000));
    }

    /**
     * Compare a missed phone, a false person flag and matching results.
     * @covers \quizaccess_tagproctoring\local\aireview_compare::compare
     */
    public function test_compare(): void {
        $this->assertSame(
            ['possible_miss' => ['phone'], 'possible_false_alarm' => []],
            aireview_compare::compare([['people' => 1, 'objects' => ['phone']]], [])
        );
        $this->assertSame(
            ['possible_miss' => [], 'possible_false_alarm' => ['person']],
            aireview_compare::compare([['people' => 1, 'objects' => []]], ['extra_person'])
        );
        $this->assertSame(
            ['possible_miss' => [], 'possible_false_alarm' => []],
            aireview_compare::compare([['people' => 2, 'objects' => ['phone']]], ['multiple_faces', 'cell phone'])
        );
    }
    /**
     * Verify face counts and legacy unavailable values in the panel.
     * @covers \quizaccess_tagproctoring\output\aireview_panel::for_attempt
     */
    public function test_panel_faces_and_run_status(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 912345, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $base = ['quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid, 'timecreated' => time()];
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + [
            'source' => 'run', 'sourceref' => '', 'status' => 'done',
        ]));
        foreach ([2, null] as $faces) {
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + [
                'source' => 'selfie', 'sourceref' => 'photo.jpg', 'status' => 'done', 'faces' => $faces,
            ]));
        }
        $panel = \quizaccess_tagproctoring\output\aireview_panel::for_attempt($attemptid);
        $this->assertCount(2, $panel['images']);
        $this->assertSame('2', $panel['images'][0]['faces']);
        $this->assertSame(get_string('aireview_unavailable', 'quizaccess_tagproctoring'), $panel['images'][1]['faces']);
        $this->assertFalse($panel['progressunknown']);
    }
}
