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
 * Regression coverage for admin_setting_range.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

/**
 * Tests for the admin_setting_range class.
 *
 * @covers \quizaccess_tagproctoring\admin_setting_range
 */
final class admin_setting_range_test extends \advanced_testcase {
    /**
     * Test the validate method with various inputs.
     */
    public function test_validate(): void {
        $this->resetAfterTest();

        // Test with min > 0.
        $setting = new admin_setting_range('quizaccess_tagproctoring/test_range', 'Title', 'Description', 10, PARAM_INT, 1, 100);
        $this->assertTrue($setting->validate(''));
        $this->assertTrue($setting->validate('0'));
        $this->assertTrue($setting->validate('50'));
        $this->assertTrue($setting->validate('1'));
        $this->assertTrue($setting->validate('100'));
        $this->assertNotTrue($setting->validate('0.5'));
        $this->assertIsString($setting->validate('0.5'));
        $this->assertNotTrue($setting->validate('101'));
        $this->assertIsString($setting->validate('101'));
        $this->assertNotTrue($setting->validate('abc'));
        $this->assertIsString($setting->validate('abc'));
        $this->assertNotTrue($setting->validate('-3'));
        $this->assertIsString($setting->validate('-3'));

        // Test with min = 0.
        $setting = new admin_setting_range('quizaccess_tagproctoring/test_range', 'Title', 'Description', 10, PARAM_INT, 0, 100);
        $this->assertTrue($setting->validate('0'));
        $this->assertNotTrue($setting->validate('-1'));
        $this->assertIsString($setting->validate('-1'));

        // Test with float parameters.
        $setting = new admin_setting_range('quizaccess_tagproctoring/test_range', 'Title', 'Desc', 1.0, PARAM_FLOAT, 0.1, 2.0);
        $this->assertTrue($setting->validate('1.5'));
        $this->assertNotTrue($setting->validate('2.5'));
        $this->assertIsString($setting->validate('2.5'));
    }
}
