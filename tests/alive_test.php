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
 * Alive signal, paper setting, checks in a row and sideways camera (build 2026121218).
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\scan_record;

/**
 * Tests for the build 2026121218 helpers.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::quizaccess_tagproctoring_note_alive
 * @covers ::quizaccess_tagproctoring_alive_summary
 * @covers ::quizaccess_tagproctoring_alive_gaps
 * @covers ::quizaccess_tagproctoring_paper_allowed
 * @covers ::quizaccess_tagproctoring_scan_consecutive
 */
final class alive_test extends \advanced_testcase {
    /**
     * Load the plugin library.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
    }

    /**
     * Signals are saved per minute of the attempt, with the camera and the screen share.
     */
    public function test_note_alive(): void {
        global $DB;
        $attempt = (object) ['id' => 501, 'quiz' => 7, 'userid' => 9, 'timestart' => 1000];

        \quizaccess_tagproctoring_note_alive($attempt, '{"c":1,"s":1}', 1005);
        \quizaccess_tagproctoring_note_alive($attempt, '{"c":1,"s":0}', 1065);
        \quizaccess_tagproctoring_note_alive($attempt, '{"c":1,"s":0}', 1070);
        \quizaccess_tagproctoring_note_alive($attempt, 'not json', 1130);

        $rows = $DB->get_records('quizaccess_tagproctoring_alive', ['attemptid' => 501]);
        $this->assertCount(1, $rows);
        $minutes = json_decode(reset($rows)->minutes, true);
        $this->assertSame([0, 1, 2], $minutes['a']);
        $this->assertSame([0, 1], $minutes['c']);
        $this->assertSame([0], $minutes['s']);
    }

    /**
     * Minutes watched, gaps of 2 minutes or more, and a single missing minute that is not a gap.
     */
    public function test_alive_summary(): void {
        $start = 100000;
        // 10 minutes; signal in 0-3, 5-6 (minute 4 alone missing), 9; minutes 7-8 missing = one gap.
        $json = json_encode(['a' => [0, 1, 2, 3, 5, 6, 9], 'c' => [0, 1, 2, 3, 5, 6, 9], 's' => [0, 1]]);
        $sum = \quizaccess_tagproctoring_alive_summary($json, $start, $start + 600, $start + 9999);
        $this->assertSame(10, $sum['total']);
        $this->assertSame(8, $sum['on']);
        $this->assertSame(8, $sum['cam']);
        $this->assertSame(2, $sum['screen']);
        $this->assertSame([[$start + 420, $start + 540]], $sum['gaps']);

        // An attempt that should have sent signals and sent none.
        $none = \quizaccess_tagproctoring_alive_summary('{}', $start, $start + 300, $start + 9999);
        $this->assertSame(0, $none['on']);
        $this->assertSame(5, $none['total']);
        $this->assertSame([[$start, $start + 300]], $none['gaps']);

        // Not judged.
        $this->assertNull(\quizaccess_tagproctoring_alive_summary(null, $start, $start + 300, $start + 9999));

        // In progress: the length runs to now.
        $live = \quizaccess_tagproctoring_alive_summary(json_encode(['a' => [0, 1]]), $start, 0, $start + 110);
        $this->assertSame(2, $live['total']);
        $this->assertSame(2, $live['on']);
    }

    /**
     * Paper: the exam's own setting, else the site default.
     */
    public function test_paper_allowed(): void {
        global $DB;
        $this->assertFalse(\quizaccess_tagproctoring_paper_allowed(77));
        set_config('allowpaper', 1, 'quizaccess_tagproctoring');
        $this->assertTrue(\quizaccess_tagproctoring_paper_allowed(77));

        $DB->insert_record('quizaccess_tagproctoring_settings', (object) ['quizid' => 77, 'enabled' => 1, 'allowpaper' => 0]);
        $this->assertFalse(\quizaccess_tagproctoring_paper_allowed(77));
        $DB->set_field('quizaccess_tagproctoring_settings', 'allowpaper', 1, ['quizid' => 77]);
        set_config('allowpaper', 0, 'quizaccess_tagproctoring');
        $this->assertTrue(\quizaccess_tagproctoring_paper_allowed(77));
    }

    /**
     * Checks in a row: default 2, kept within 1 to 5.
     */
    public function test_scan_consecutive(): void {
        $this->assertSame(2, \quizaccess_tagproctoring_scan_consecutive());
        set_config('ai_consecutive_checks', 9, 'quizaccess_tagproctoring');
        $this->assertSame(5, \quizaccess_tagproctoring_scan_consecutive());
        set_config('ai_consecutive_checks', 0, 'quizaccess_tagproctoring');
        $this->assertSame(1, \quizaccess_tagproctoring_scan_consecutive());
    }

    /**
     * Clear phone sighting confidence: default 0.6, the admin value, kept within 0 to 1.
     */
    public function test_clear_phone_confidence(): void {
        $this->assertSame(0.6, \quizaccess_tagproctoring_clear_phone_confidence());
        set_config('ai_clear_phone_confidence', '0.75', 'quizaccess_tagproctoring');
        $this->assertSame(0.75, \quizaccess_tagproctoring_clear_phone_confidence());
        set_config('ai_clear_phone_confidence', '0', 'quizaccess_tagproctoring');
        $this->assertSame(0.0, \quizaccess_tagproctoring_clear_phone_confidence());
        set_config('ai_clear_phone_confidence', '7', 'quizaccess_tagproctoring');
        $this->assertSame(1.0, \quizaccess_tagproctoring_clear_phone_confidence());
    }

    /**
     * A sideways camera is kept in the detector record and shown to the reviewer; a second screen is shown like
     * the other objects.
     */
    public function test_sideways_camera_and_second_screen(): void {
        $stats = scan_record::clean_scan_stats('{"checks":{"room":5},"rot":90}');
        $this->assertSame(90, $stats['rot']);
        $this->assertSame(0, scan_record::clean_scan_stats('{"rot":45}')['rot']);
        $this->assertArrayNotHasKey('rot', scan_record::clean_scan_stats('{"checks":{"room":5}}'));

        $shown = scan_record::shown_objects(json_encode(['second_screen' => 3, '_detector' => $stats]), 3);
        $this->assertSame(3, $shown['second_screen']);
        $this->assertSame(1, $shown['camera_sideways']);

        $upright = scan_record::clean_scan_stats('{"checks":{"room":5},"rot":0}');
        $this->assertArrayNotHasKey('camera_sideways', scan_record::shown_objects(json_encode(['_detector' => $upright]), 3));
    }
}
