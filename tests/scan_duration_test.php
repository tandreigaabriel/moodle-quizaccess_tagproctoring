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
 * Room scan duration: the site setting applies to every quiz unless the quiz sets its own.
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
require_once($CFG->dirroot . '/mod/quiz/mod_form.php');
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/db/upgradelib.php');

/**
 * Tests for the room scan duration.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::quizaccess_tagproctoring_scan_duration
 * @covers \quizaccess_tagproctoring::save_settings
 */
final class scan_duration_test extends \advanced_testcase {
    /**
     * Site setting for empty quizzes, quiz value when set, always within 30-180 seconds.
     *
     * @covers ::quizaccess_tagproctoring_scan_duration
     */
    public function test_site_setting_applies_unless_quiz_overrides(): void {
        $this->resetAfterTest();

        unset_config('scanduration', 'quizaccess_tagproctoring');
        $this->assertSame(45, quizaccess_tagproctoring_scan_duration(0), 'Never saved: default 45.');

        set_config('scanduration', 30, 'quizaccess_tagproctoring');
        $this->assertSame(30, quizaccess_tagproctoring_scan_duration(0), 'Empty quiz follows the site setting.');
        $this->assertSame(30, quizaccess_tagproctoring_scan_duration(null));
        $this->assertSame(60, quizaccess_tagproctoring_scan_duration(60), 'Quiz override wins.');
        $this->assertSame(30, quizaccess_tagproctoring_scan_duration(10), 'Quiz override below the minimum.');
        $this->assertSame(180, quizaccess_tagproctoring_scan_duration(1800), 'Quiz override above the maximum.');

        set_config('scanduration', 5, 'quizaccess_tagproctoring');
        $this->assertSame(30, quizaccess_tagproctoring_scan_duration(0), 'Site setting below the minimum.');

        set_config('scanduration', 1800, 'quizaccess_tagproctoring');
        $this->assertSame(180, quizaccess_tagproctoring_scan_duration(0), 'Site setting above the maximum.');
    }

    /**
     * Saving keeps "empty = site setting" as 0, keeps a typed value, and keeps the previous value when the
     * field was disabled (not submitted).
     *
     * @covers \quizaccess_tagproctoring::save_settings
     */
    public function test_save_settings(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);

        $save = function (array $fields) use ($quiz, $DB): int {
            \quizaccess_tagproctoring::save_settings((object) (['id' => $quiz->id, 'tagproctoring_enabled' => 1,
                'tagproctoring_enableroomscan' => 1] + $fields));
            return (int) $DB->get_field('quizaccess_tagproctoring_settings', 'durationsec', ['quizid' => $quiz->id]);
        };

        $this->assertSame(0, $save(['tagproctoring_durationsec' => 0]), 'Empty field: follow the site setting.');
        $this->assertSame(90, $save(['tagproctoring_durationsec' => 90]));
        $this->assertSame(90, $save([]), 'Disabled field (not submitted) keeps the saved value.');
        $this->assertSame(0, $save(['tagproctoring_durationsec' => -5]));
    }

    /**
     * The quiz form accepts empty or 30-180 seconds.
     *
     * @covers \quizaccess_tagproctoring::validate_settings_form_fields
     */
    public function test_form_validation(): void {
        $form = $this->createMock(\mod_quiz_mod_form::class);
        $validate = function ($value, int $roomscan = 1) use ($form): array {
            return \quizaccess_tagproctoring::validate_settings_form_fields([], [
                'tagproctoring_enabled' => 1,
                'tagproctoring_enableroomscan' => $roomscan,
                'tagproctoring_durationsec' => $value,
            ], [], $form);
        };

        $this->assertSame([], $validate(''));
        $this->assertSame([], $validate('0'));
        $this->assertSame([], $validate('30'));
        $this->assertSame([], $validate('180'));
        $this->assertArrayHasKey('tagproctoring_durationsec', $validate('181'));
        $this->assertArrayHasKey('tagproctoring_durationsec', $validate('29'));
        $this->assertArrayHasKey('tagproctoring_durationsec', $validate('abc'));
        $this->assertArrayHasKey('tagproctoring_durationsec', $validate('45abc'));
        $this->assertSame([], $validate('10', 0), 'Room scan off: duration not checked.');
    }
    /**
     * Empty site setting persists as zero and resolves to the default.
     *
     * @covers \quizaccess_tagproctoring\admin\setting_seconds
     */
    public function test_empty_admin_setting(): void {
        $this->resetAfterTest();
        $setting = new \quizaccess_tagproctoring\admin\setting_seconds(
            'quizaccess_tagproctoring/scanduration',
            'Duration',
            '',
            45,
            PARAM_RAW,
            6
        );
        $this->assertSame('', $setting->write_setting(''));
        $this->assertSame('', (string) get_config('quizaccess_tagproctoring', 'scanduration'));
        $this->assertSame(45, quizaccess_tagproctoring_scan_duration(0));
        $this->assertSame('', $setting->write_setting('0'));
        $this->assertSame(45, quizaccess_tagproctoring_scan_duration(0));
        $this->assertNotSame(true, $setting->validate('29'));
    }
    /**
     * Upgrade preserves the effective settings of previous releases.
     *
     * @covers ::xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour
     */
    public function test_upgrade_preserves_site_scan_behaviour(): void {
        $this->resetAfterTest();
        $component = 'quizaccess_tagproctoring';
        unset_config('scanduration', $component);
        unset_config('enableroomscan', $component);
        $this->assertSame([], xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour());
        $this->assertFalse(get_config($component, 'scanduration'));
        $this->assertFalse(get_config($component, 'enableroomscan'));
        set_config('scanduration', '', $component);
        $this->assertSame([], xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour());
        $this->assertSame('', get_config($component, 'scanduration'));
        set_config('scanduration', 45, $component);
        set_config('enableroomscan', 1, $component);
        $this->assertSame([], xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour());
        set_config('screenshotmingap', '0', $component);
        set_config('scanduration', 120, $component);
        set_config('enableroomscan', 0, $component);
        $this->assertSame(
            ['scanduration' => '120', 'enableroomscan' => '0'],
            xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour()
        );
        $this->assertSame('0', get_config($component, 'screenshotmingap'));
        $this->assertSame('45', get_config($component, 'scanduration'));
        $this->assertSame('1', get_config($component, 'enableroomscan'));
        $this->assertSame([], xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour());
    }
}
