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
            $this->assertSame('2026122004', get_config($plg, 'version'));
        }
    }
    /**
     * Upgrading an existing review preserves its values and leaves the new field null.
     */
    public function test_faces_upgrade_preserves_existing_row(): void {
        global $DB;
        $this->resetAfterTest();
        $table = new \xmldb_table('quizaccess_tagproctoring_aireview');
        $field = new \xmldb_field('faces', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'people');
        $dbman = $DB->get_manager();
        $id = $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
            'quizid' => 42, 'userid' => 43, 'attemptid' => 44, 'source' => 'selfie', 'sourceref' => 'old.jpg',
            'status' => 'done', 'people' => 2, 'timecreated' => 100,
        ]);
        try {
            $dbman->drop_field($table, $field);
            set_config('version', 2026121301, 'quizaccess_tagproctoring');
            ob_start();
            try {
                $this->assertTrue(xmldb_quizaccess_tagproctoring_upgrade(2026121301));
            } finally {
                ob_end_clean();
            }
            $row = $DB->get_record('quizaccess_tagproctoring_aireview', ['id' => $id], '*', MUST_EXIST);
            $this->assertEquals(2, $row->people);
            $this->assertSame('old.jpg', $row->sourceref);
            $this->assertNull($row->faces);
        } finally {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
    }
    /**
     * Upgrading to the summary version marks finished reviews as already summarised and adds the index.
     */
    public function test_summary_upgrade_marks_old_reviews(): void {
        global $DB;
        $this->resetAfterTest();
        $table = new \xmldb_table('quizaccess_tagproctoring_aireview');
        $field = new \xmldb_field('summarysent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated');
        $index = new \xmldb_index('source_summarysent', XMLDB_INDEX_NOTUNIQUE, ['source', 'summarysent']);
        $dbman = $DB->get_manager();
        $base = ['quizid' => 42, 'userid' => 43, 'source' => 'run', 'sourceref' => '', 'timecreated' => 100];
        try {
            $dbman->drop_index($table, $index);
            $dbman->drop_field($table, $field);
            $ids = [];
            foreach (['done' => 44, 'failed' => 45, 'running' => 46] as $status => $attemptid) {
                $ids[$status] = $DB->insert_record(
                    'quizaccess_tagproctoring_aireview',
                    (object) ($base + ['attemptid' => $attemptid, 'status' => $status])
                );
            }
            set_config('version', 2026121410, 'quizaccess_tagproctoring');
            ob_start();
            try {
                $this->assertTrue(xmldb_quizaccess_tagproctoring_upgrade(2026121410));
            } finally {
                ob_end_clean();
            }
            $this->assertGreaterThan(0, (int) $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'summarysent',
                ['id' => $ids['done']]
            ));
            $this->assertGreaterThan(0, (int) $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'summarysent',
                ['id' => $ids['failed']]
            ));
            $this->assertSame(0, (int) $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'summarysent',
                ['id' => $ids['running']]
            ));
            $this->assertTrue($dbman->index_exists($table, $index));
        } finally {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }
    }
    /**
     * Upgrade from 1.0.9 preserves chosen widths and adds screenshot events.
     */
    public function test_upgrade_from_109(): void {
        global $DB;
        $this->resetAfterTest();
        $plugin = 'quizaccess_tagproctoring';
        foreach ([960 => '1920', 1280 => '1280'] as $width => $expected) {
            set_config('version', 2026121100, $plugin);
            set_config('screenshot_width', $width, $plugin);
            set_config('screenshotevents', 'tabswitch', $plugin);
            ob_start();
            try {
                $this->assertTrue(xmldb_quizaccess_tagproctoring_upgrade(2026121100));
            } finally {
                ob_end_clean();
            }
            $this->assertSame($expected, get_config($plugin, 'screenshot_width'));
            $events = explode(',', get_config($plugin, 'screenshotevents'));
            foreach (['tabswitch', 'writingtool', 'aiextension', 'faceturnrepeat'] as $event) {
                $this->assertContains($event, $events);
            }
            $this->assertTrue($DB->get_manager()->field_exists(
                new \xmldb_table('quizaccess_tagproctoring_settings'),
                new \xmldb_field('allowpaper')
            ));
            $this->assertTrue($DB->get_manager()->table_exists(new \xmldb_table('quizaccess_tagproctoring_alive')));
        }
    }

    /**
     * The old single face-turn weight is removed; a weight switched off carries over to the face-turn pattern.
     */
    public function test_faceturn_weight_moves_to_pattern(): void {
        $this->resetAfterTest();
        $plugin = 'quizaccess_tagproctoring';
        // Old value, existing pattern weight, expected pattern weight after the upgrade (false = default 20).
        $cases = [['0', false, '0'], ['15', false, false], ['0', '30', '30'], [false, false, false]];
        foreach ($cases as [$old, $repeat, $expected]) {
            unset_config('risk_score_faceturnrepeat', $plugin);
            unset_config('risk_score_faceturn', $plugin);
            set_config('version', 2026121406, $plugin);
            if ($old !== false) {
                set_config('risk_score_faceturn', $old, $plugin);
            }
            if ($repeat !== false) {
                set_config('risk_score_faceturnrepeat', $repeat, $plugin);
            }
            ob_start();
            try {
                $this->assertTrue(xmldb_quizaccess_tagproctoring_upgrade(2026121406));
            } finally {
                ob_end_clean();
            }
            $this->assertFalse(get_config($plugin, 'risk_score_faceturn'));
            $this->assertSame($expected, get_config($plugin, 'risk_score_faceturnrepeat'));
        }
    }

    /**
     * The upgrade deletes the scan settings that the guided room scan no longer reads.
     *
     * @covers ::xmldb_quizaccess_tagproctoring_upgrade
     */
    public function test_unused_scan_settings_are_removed(): void {
        $this->resetAfterTest();
        $plugin = 'quizaccess_tagproctoring';
        set_config('scan_min_record_seconds', '20', $plugin);
        set_config('scan_video_bitrate', '2000000', $plugin);
        set_config('scan_countdown_seconds', '7', $plugin);
        set_config('version', 2026121407, $plugin);
        ob_start();
        try {
            $this->assertTrue(xmldb_quizaccess_tagproctoring_upgrade(2026121407));
        } finally {
            ob_end_clean();
        }
        $this->assertFalse(get_config($plugin, 'scan_min_record_seconds'));
        $this->assertFalse(get_config($plugin, 'scan_video_bitrate'));
        $this->assertSame('7', get_config($plugin, 'scan_countdown_seconds'));
    }
}
