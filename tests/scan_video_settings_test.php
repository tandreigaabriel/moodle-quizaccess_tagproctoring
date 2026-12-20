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
 * Room scan video settings (build 2026121214).
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

/**
 * Tests for quizaccess_tagproctoring_scan_video_settings().
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::quizaccess_tagproctoring_scan_video_settings
 */
final class scan_video_settings_test extends \advanced_testcase {
    /**
     * Defaults when never saved, and every value kept within its range.
     */
    public function test_defaults_and_ranges(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();

        $s = \quizaccess_tagproctoring_scan_video_settings();
        $this->assertSame(500, $s['videokbps']);
        $this->assertSame(25, $s['fastredo']);
        $this->assertSame(3, $s['roomturn']);
        $this->assertSame(30, $s['slowlimit']);
        $this->assertGreaterThan(0, $s['maxbytes']);
        $this->assertLessThanOrEqual(local\media_validator::VIDEO_BYTES, $s['maxbytes']);

        set_config('scanvideokbps', 5000, 'quizaccess_tagproctoring');
        set_config('scanfastredo', 99, 'quizaccess_tagproctoring');
        set_config('scanroomturn', 99, 'quizaccess_tagproctoring');
        set_config('scanslowdown', 'high', 'quizaccess_tagproctoring');
        $s = \quizaccess_tagproctoring_scan_video_settings();
        $this->assertSame(2000, $s['videokbps']);
        $this->assertSame(60, $s['fastredo']);
        $this->assertSame(10, $s['roomturn']);
        $this->assertSame(22, $s['slowlimit']);

        set_config('scanvideokbps', 50, 'quizaccess_tagproctoring');
        set_config('scanfastredo', 0, 'quizaccess_tagproctoring');
        set_config('scanslowdown', 'low', 'quizaccess_tagproctoring');
        $s = \quizaccess_tagproctoring_scan_video_settings();
        $this->assertSame(200, $s['videokbps']);
        $this->assertSame(0, $s['fastredo']);
        $this->assertSame(40, $s['slowlimit']);

        set_config('scanslowdown', 'nonsense', 'quizaccess_tagproctoring');
        $this->assertSame(30, \quizaccess_tagproctoring_scan_video_settings()['slowlimit']);
    }
}
