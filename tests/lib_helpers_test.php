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
 * Unit tests for helper functions in the quizaccess_tagproctoring plugin.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');

/**
 * Unit tests for helper functions in the quizaccess_tagproctoring plugin.
 *
 * @covers ::quizaccess_tagproctoring_json_config
 * @covers ::quizaccess_tagproctoring_get_report_url
 * @covers ::quizaccess_tagproctoring_quiz_hours
 * @covers ::quizaccess_tagproctoring_attempt_cap
 * @covers ::quizaccess_tagproctoring_event_cap
 */
final class lib_helpers_test extends \advanced_testcase {
    /**
     * Test the quizaccess_tagproctoring_json_config function.
     */
    public function test_json_config(): void {
        $this->resetAfterTest();
        $html = quizaccess_tagproctoring_json_config('monitor', ['a' => 1, 'url' => 'http://x/y', 'html' => '</script><b>&']);
        $this->assertStringStartsWith('<script type="application/json" id="tagproctoring-monitor-config">', $html);
        $this->assertStringEndsWith('</script>', $html);
        $json = substr($html, strpos($html, '>') + 1, -strlen('</script>'));
        $this->assertStringNotContainsString('</script><b>', $json);
        $this->assertSame(['a' => 1, 'url' => 'http://x/y', 'html' => '</script><b>&'], json_decode($json, true));
    }

    /**
     * Test the quizaccess_tagproctoring_get_report_url function.
     */
    public function test_get_report_url(): void {
        $this->resetAfterTest();
        $url = quizaccess_tagproctoring_get_report_url(3, 7, 9);
        $this->assertInstanceOf(\moodle_url::class, $url);
        $this->assertEquals(3, $url->get_param('cid'));
        $this->assertEquals(7, $url->get_param('cmid'));
        $this->assertEquals(9, $url->get_param('qid'));
        $this->assertStringContainsString('/mod/quiz/accessrule/tagproctoring/report.php', $url->out(false));
    }

    /**
     * Test the quizaccess_tagproctoring_quiz_hours function.
     */
    public function test_quiz_hours(): void {
        $this->resetAfterTest();
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timelimit' => 0]);
        $this->assertSame(0, quizaccess_tagproctoring_quiz_hours($quiz->id));
        foreach ([1800 => 1, 3600 => 1, 3601 => 2, 7200 => 2] as $timelimit => $expected) {
            $DB->set_field('quiz', 'timelimit', $timelimit, ['id' => $quiz->id]);
            $this->assertSame($expected, quizaccess_tagproctoring_quiz_hours($quiz->id));
        }
    }

    /**
     * Test the quizaccess_tagproctoring_attempt_cap function.
     */
    public function test_attempt_cap(): void {
        $this->resetAfterTest();
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timelimit' => 0]);

        // No settings.
        $this->assertSame(500, quizaccess_tagproctoring_attempt_cap('maxevents', 500, 'maxevents_per_hour', $quiz->id));

        // Set maxevents to 0.
        set_config('maxevents', '0', 'quizaccess_tagproctoring');
        $this->assertSame(500, quizaccess_tagproctoring_attempt_cap('maxevents', 500, 'maxevents_per_hour', $quiz->id));

        // Set maxevents to 120.
        set_config('maxevents', '120', 'quizaccess_tagproctoring');
        $this->assertSame(120, quizaccess_tagproctoring_attempt_cap('maxevents', 500, 'maxevents_per_hour', $quiz->id));

        // Set quiz timelimit to 7200 and maxevents_per_hour to 400.
        $DB->set_field('quiz', 'timelimit', 7200, ['id' => $quiz->id]);
        set_config('maxevents_per_hour', '400', 'quizaccess_tagproctoring');
        $this->assertSame(800, quizaccess_tagproctoring_attempt_cap('maxevents', 500, 'maxevents_per_hour', $quiz->id));

        // Set maxevents_per_hour to 10.
        set_config('maxevents_per_hour', '10', 'quizaccess_tagproctoring');
        $this->assertSame(120, quizaccess_tagproctoring_attempt_cap('maxevents', 500, 'maxevents_per_hour', $quiz->id));
    }

    /**
     * Test the quizaccess_tagproctoring_event_cap function.
     */
    public function test_event_cap(): void {
        $this->resetAfterTest();
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timelimit' => 7200]);
        set_config('maxevents', '120', 'quizaccess_tagproctoring');
        set_config('maxevents_per_hour', '400', 'quizaccess_tagproctoring');
        $expected = quizaccess_tagproctoring_attempt_cap('maxevents', 500, 'maxevents_per_hour', $quiz->id);
        $this->assertSame($expected, quizaccess_tagproctoring_event_cap($quiz->id));
        $this->assertSame(800, quizaccess_tagproctoring_event_cap($quiz->id));
    }
    /**
     * A missing object and empty temporary link must not redirect.
     */
    public function test_pluginfile_empty_store_link(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $store = $this->createMock(\quizaccess_tagproctoring\local\media_store::class);
        $store->method('object_key')->willReturn('missing');
        $store->method('presigned_url')->willReturn('');
        \quizaccess_tagproctoring\local\media_stores::set_test_store($store);
        try {
            $this->assertFalse(quizaccess_tagproctoring_pluginfile($course, $cm, $context, 'roomscan', [123, 'missing'], false));
        } finally {
            \quizaccess_tagproctoring\local\media_stores::set_test_store(null);
        }
    }
}
