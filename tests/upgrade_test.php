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
 * Regression coverage for media storage.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/upgradelib.php');
require_once(__DIR__ . '/../db/upgrade.php');

/**
 * Tests for storage settings migration.
 *
 * @covers ::xmldb_quizaccess_tagproctoring_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * Test both old S3 settings and preserve an existing selection.
     */
    public function test_storage_backend_migration(): void {
        $this->resetAfterTest();
        $plg = 'quizaccess_tagproctoring';
        foreach ([[1, '', 's3'], ['', '', 'moodle'], [1, 'dropbox', 'dropbox']] as [$old, $existing, $expected]) {
            set_config('version', 2026120403, $plg);
            set_config('s3_enabled', $old, $plg);
            set_config('storage_backend', $existing, $plg);
            ob_start();
            try {
                $this->assertTrue(xmldb_quizaccess_tagproctoring_upgrade(2026120403));
            } finally {
                ob_end_clean();
            }
            $this->assertSame($expected, get_config($plg, 'storage_backend'));
            $this->assertFalse(get_config($plg, 's3_enabled'));
            $this->assertSame('2026121100', get_config($plg, 'version'));
        }
    }
}
