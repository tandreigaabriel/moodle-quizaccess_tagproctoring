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
 * Site default of "Require new room scan for each attempt".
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
 * New exams follow the site default, existing exams keep their own setting.
 *
 * @covers ::quizaccess_tagproctoring_site_rescan_default
 * @covers \quizaccess_tagproctoring::save_settings
 */
final class rescan_default_test extends \advanced_testcase {
    /**
     * Save quiz settings and return the stored value.
     *
     * @param array $fields Submitted fields.
     * @return int
     */
    private function save(array $fields): int {
        global $DB;
        \quizaccess_tagproctoring::save_settings((object) ($fields + ['id' => 501]));
        return (int) $DB->get_field('quizaccess_tagproctoring_settings', 'rescanperattempt', ['quizid' => 501]);
    }

    /**
     * Missing and empty mean on; only an unticked setting is off.
     */
    public function test_site_default(): void {
        $this->resetAfterTest();
        unset_config('rescanperattempt', 'quizaccess_tagproctoring');
        $this->assertSame(1, quizaccess_tagproctoring_site_rescan_default());
        foreach (['' => 1, '0' => 0, '1' => 1] as $value => $expected) {
            set_config('rescanperattempt', (string) $value, 'quizaccess_tagproctoring');
            $this->assertSame($expected, quizaccess_tagproctoring_site_rescan_default());
        }
    }

    /**
     * An exam saved without proctoring takes the site default and then keeps it.
     */
    public function test_proctoring_off(): void {
        $this->resetAfterTest();
        set_config('rescanperattempt', 1, 'quizaccess_tagproctoring');
        $this->assertSame(1, $this->save(['tagproctoring_enabled' => 0]));
        set_config('rescanperattempt', 0, 'quizaccess_tagproctoring');
        $this->assertSame(1, $this->save(['tagproctoring_enabled' => 0]));
    }

    /**
     * The choice made in the exam wins over the site default; without a room scan there is none to redo.
     */
    public function test_exam_choice_wins(): void {
        $this->resetAfterTest();
        set_config('rescanperattempt', 1, 'quizaccess_tagproctoring');
        $on = ['tagproctoring_enabled' => 1, 'tagproctoring_enableroomscan' => 1];
        $this->assertSame(0, $this->save($on + ['tagproctoring_rescanperattempt' => 0]));
        $this->assertSame(0, $this->save(['tagproctoring_enabled' => 0]));
        $this->assertSame(1, $this->save($on + ['tagproctoring_rescanperattempt' => 1]));
        $this->assertSame(0, $this->save(['tagproctoring_enabled' => 1, 'tagproctoring_enableroomscan' => 0]));
    }
}
