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
 * Student evidence and teacher review separation regressions.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\scan_record;

/**
 * Persisted review state must not be controlled by student upload parameters.
 *
 * @covers \quizaccess_tagproctoring\local\scan_record
 */
final class scan_record_test extends \advanced_testcase {
    /**
     * New evidence invalidates the old verdict, irrespective of client claims.
     */
    public function test_student_cannot_verify_identity(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $post = $_POST;
        $_POST['face_match_verified'] = 1;
        $_POST['face_match_distance'] = 0.01;
        try {
            scan_record::save_image($quiz->id, $user->id, 'idphoto', 'first.jpg');
            $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quiz->id, 'userid' => $user->id]);
            $this->assertNull($scan->face_match_verified);
            foreach (['selfie', 'idphoto'] as $area) {
                $DB->set_field('quizaccess_tagproctoring_scan', 'face_match_verified', 1, ['id' => $scan->id]);
                scan_record::save_image($quiz->id, $user->id, $area, 'replacement.jpg');
                $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['id' => $scan->id]);
                $this->assertNull($scan->face_match_verified);
                $this->assertNull($scan->face_match_distance);
                $this->assertSame('replacement.jpg', $scan->{$area . '_filename'});
            }
        } finally {
            $_POST = $post;
        }
    }

    /**
     * Clearing valid override preserves reviewed, author and timestamps exactly.
     */
    /**
     * Evidence can be (re)recorded only while the readiness check is required.
     */
    public function test_replacement_allowed_only_while_check_required(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) [
            'quizid' => $quiz->id, 'enabled' => 1, 'enableroomscan' => 1, 'durationsec' => 45, 'rescanperattempt' => 0,
        ]);
        // No record yet.
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id));
        // Incomplete record (selfie only).
        scan_record::save_image($quiz->id, $user->id, 'selfie', 'selfie.jpg');
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id));
        scan_record::save_image($quiz->id, $user->id, 'idphoto', 'id.jpg');
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id), 'room scan still missing');
        $DB->set_field('quizaccess_tagproctoring_scan', 'filename', 'scan.webm', ['quizid' => $quiz->id, 'userid' => $user->id]);
        // Complete: locked.
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id));
        // Teacher grants a new check: allowed until the attempt starts.
        $DB->set_field('quizaccess_tagproctoring_scan', 'needs_rescan', 1, ['quizid' => $quiz->id, 'userid' => $user->id]);
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id));
        scan_record::mark_used($quiz->id, $user->id, 77);
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $quiz->id, 'userid' => $user->id]);
        $this->assertSame(0, (int) $scan->needs_rescan);
        $this->assertSame(77, (int) $scan->attemptid);
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id));
        // Room scan not required by the quiz: selfie + ID make the check complete.
        $DB->set_field('quizaccess_tagproctoring_settings', 'enableroomscan', 0, ['quizid' => $quiz->id]);
        $DB->set_field('quizaccess_tagproctoring_scan', 'filename', '', ['quizid' => $quiz->id, 'userid' => $user->id]);
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id));
        // New room scan before every attempt: allowed between attempts, not while one is in progress.
        $DB->set_field('quizaccess_tagproctoring_settings', 'rescanperattempt', 1, ['quizid' => $quiz->id]);
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id));
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900001, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time(), 'timefinish' => 0,
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id));
        $DB->set_field('quiz_attempts', 'state', 'finished', ['uniqueid' => 900001]);
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id));
    }

    /**
     * One scan row per quiz and student: upsert creates it once and then updates it; the database
     * refuses a second row (unique key on quizid + userid).
     *
     * @covers \quizaccess_tagproctoring\local\scan_record
     */
    public function test_one_scan_row_per_student_and_quiz(): void {
        global $DB;
        $this->resetAfterTest();
        $id = scan_record::upsert(5, 7, ['selfie_filename' => 'selfie.jpg']);
        $this->assertSame($id, scan_record::upsert(5, 7, ['filename' => 'scan.webm', 'scan_suspicious' => 1]));
        scan_record::save_image(5, 7, 'idphoto', 'id.jpg');
        $this->assertSame(1, $DB->count_records('quizaccess_tagproctoring_scan', ['quizid' => 5, 'userid' => 7]));
        $row = $DB->get_record('quizaccess_tagproctoring_scan', ['id' => $id]);
        $this->assertSame(['scan.webm', 'selfie.jpg', 'id.jpg', 1], [
            $row->filename, $row->selfie_filename, $row->idphoto_filename, (int) $row->scan_suspicious,
        ]);
        $this->assertNotSame($id, scan_record::upsert(5, 8, []), 'Another student gets an own row.');

        $this->expectException(\dml_write_exception::class);
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => 5, 'userid' => 7, 'attemptid' => 0, 'timecreated' => time(), 'filename' => '',
        ]);
    }

    /**
     * The site setting "Enable room scan step" is a master switch over the quiz's own setting.
     *
     * @covers \quizaccess_tagproctoring\local\scan_record
     */
    public function test_room_scan_site_master_switch(): void {
        global $DB;
        $this->resetAfterTest();
        $on = (object) ['enableroomscan' => 1];
        $off = (object) ['enableroomscan' => 0];

        unset_config('enableroomscan', 'quizaccess_tagproctoring');
        $this->assertTrue(scan_record::room_scan_required($on), 'Never saved: site on.');
        $this->assertTrue(scan_record::room_scan_required(false), 'No quiz row: required.');

        set_config('enableroomscan', 1, 'quizaccess_tagproctoring');
        $this->assertTrue(scan_record::room_scan_required($on));
        $this->assertFalse(scan_record::room_scan_required($off), 'Site on: the quiz decides.');

        set_config('enableroomscan', 0, 'quizaccess_tagproctoring');
        $this->assertFalse(scan_record::room_scan_required($on), 'Site off wins over the quiz.');
        $this->assertFalse(scan_record::room_scan_required($off));
        $this->assertFalse(scan_record::room_scan_required(false));

        // Site off: selfie + ID complete the check, so the evidence is locked without a room scan.
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) [
            'quizid' => $quiz->id, 'enabled' => 1, 'enableroomscan' => 1, 'durationsec' => 0, 'rescanperattempt' => 0,
        ]);
        scan_record::save_image($quiz->id, $user->id, 'selfie', 'selfie.jpg');
        scan_record::save_image($quiz->id, $user->id, 'idphoto', 'id.jpg');
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id));
        set_config('enableroomscan', 1, 'quizaccess_tagproctoring');
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id), 'Site on again: room scan missing.');
    }


    public function test_override_clear_preserves_review(): void {
        global $DB;
        $this->resetAfterTest();
        $id = $DB->insert_record('quizaccess_tagproctoring_overrides', (object) [
            'attemptid' => 123, 'valid_override' => 1, 'overriddenby' => 234, 'timecreated' => 123456,
            'reviewed' => 1, 'reviewedby' => 345, 'timereviewed' => 234567,
        ]);
        $before = $DB->get_record('quizaccess_tagproctoring_overrides', ['id' => $id]);
        scan_record::clear_override($id);
        $after = $DB->get_record('quizaccess_tagproctoring_overrides', ['id' => $id]);
        $this->assertEquals(0, $after->valid_override);
        foreach (['reviewed', 'reviewedby', 'timereviewed', 'overriddenby', 'timecreated'] as $field) {
            $this->assertSame($before->$field, $after->$field, $field);
        }
    }
    /**
     * Unrelated database errors retain their original exception.
     *
     * @covers \quizaccess_tagproctoring\local\scan_record::upsert
     */
    public function test_upsert_preserves_unrelated_write_exception(): void {
        global $DB;
        $originaldb = $DB;
        $exception = new \dml_write_exception('synthetic failure');
        $mock = $this->getMockBuilder(\moodle_database::class)->disableOriginalConstructor()
            ->onlyMethods(['get_record', 'insert_record'])->getMockForAbstractClass();
        $mock->method('get_record')->willReturn(false);
        $mock->method('insert_record')->willThrowException($exception);
        $DB = $mock;
        try {
            \quizaccess_tagproctoring\local\scan_record::upsert(1, 2, []);
            $this->fail('Expected the original write exception');
        } catch (\dml_write_exception $caught) {
            $this->assertSame($exception, $caught);
        } finally {
            $DB = $originaldb;
        }
    }
}
