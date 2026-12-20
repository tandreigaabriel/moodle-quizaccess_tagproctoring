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
 * Unit tests for license status and info.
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
 * Tests for the license status and info helpers.
 *
 * @covers \quizaccess_tagproctoring\license
 */
final class license_test extends \advanced_testcase {
    /**
     * Test get_status scenarios.
     */
    public function test_get_status(): void {
        $this->resetAfterTest();
        // 1. Missing setting.
        $this->assertSame(license::STATUS_UNLICENSED, license::get_status());

        // 2. Invalid JSON.
        set_config('license_token', 'nu-e-json', 'quizaccess_tagproctoring');
        $this->assertSame(license::STATUS_UNLICENSED, license::get_status());

        // 3. JSON without expires_at.
        set_config('license_token', json_encode(['foo' => 1]), 'quizaccess_tagproctoring');
        $this->assertSame(license::STATUS_UNLICENSED, license::get_status());

        // 4. Expiry in the future.
        $future = time() + 3600;
        set_config('license_token', json_encode(['expires_at' => $future]), 'quizaccess_tagproctoring');
        $this->assertSame(license::STATUS_VALID, license::get_status());

        // 5. Expired but grace_until in the future.
        $past = time() - 3600;
        $grace = time() + 3600;
        set_config('license_token', json_encode(['expires_at' => $past, 'grace_until' => $grace]), 'quizaccess_tagproctoring');
        $this->assertSame(license::STATUS_GRACE, license::get_status());

        // 6. Expired and grace_until past or missing.
        set_config('license_token', json_encode(['expires_at' => $past]), 'quizaccess_tagproctoring');
        $this->assertSame(license::STATUS_EXPIRED, license::get_status());
    }

    /**
     * Test get_info scenarios.
     */
    public function test_get_info(): void {
        $this->resetAfterTest();
        // Missing setting.
        $this->assertNull(license::get_info());

        // Valid JSON.
        $arr = ['expires_at' => time() + 3600, 'foo' => 'bar'];
        set_config('license_token', json_encode($arr), 'quizaccess_tagproctoring');
        $info = license::get_info();
        $this->assertInstanceOf(\stdClass::class, $info);
        $this->assertSame($arr['expires_at'], $info->expires_at);
        $this->assertSame($arr['foo'], $info->foo);
    }

    /**
     * Saving the settings page with a key that was already empty keeps the activation; removing a key clears it.
     *
     * @covers \quizaccess_tagproctoring\license::activate
     */
    public function test_saving_settings_without_a_key_keeps_the_token(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $plugin = 'quizaccess_tagproctoring';
        $token = json_encode(['expires_at' => time() + DAYSECS]);
        admin_get_root(true, true);

        set_config('license_key', '', $plugin);
        set_config('license_token', $token, $plugin);
        admin_write_settings((object) ['s_' . $plugin . '_license_key' => '']);
        $this->assertSame($token, get_config($plugin, 'license_token'));

        set_config('license_key', 'OLD-KEY', $plugin);
        admin_write_settings((object) ['s_' . $plugin . '_license_key' => '']);
        $this->assertSame('', get_config($plugin, 'license_token'));
    }
}
