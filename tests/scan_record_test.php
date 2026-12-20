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
        // Complete but not used for an attempt yet: still open (a room scan redo asked for by the plugin).
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id));
        // Used for an attempt: locked.
        $DB->set_field('quizaccess_tagproctoring_scan', 'attemptid', 76, ['quizid' => $quiz->id, 'userid' => $user->id]);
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
        scan_record::mark_used($quiz->id, $user->id, 78);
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


    /**
     * One clear phone sighting asks for a new room scan in the first two takes, then is accepted but flagged.
     */
    public function test_clear_phone_sighting_asks_for_rescan(): void {
        $classes = ['cell phone', 'book', 'tablet', 'remote', 'extra_person', 'laptop'];
        // Seen once, clearly: new scan, suspicious.
        $v = scan_record::judge_scan(['cell phone' => 1], ['cell phone' => 0.78], 1, 3, $classes, 0.6);
        $this->assertSame(['cell phone'], $v['flagged']);
        $this->assertSame(1, $v['suspicious']);
        $this->assertTrue($v['redo']);
        $this->assertSame(78, $v['clearphone']);
        // Second take still asks; third take is accepted but stays suspicious for the reviewer.
        $this->assertTrue(scan_record::judge_scan(['cell phone' => 1], ['cell phone' => 0.7], 2, 3, $classes, 0.6)['redo']);
        $third = scan_record::judge_scan(['cell phone' => 1], ['cell phone' => 0.7], 3, 3, $classes, 0.6);
        $this->assertFalse($third['redo']);
        $this->assertSame(1, $third['suspicious']);
        // Seen once, not clearly: nothing (as before).
        $weak = scan_record::judge_scan(['cell phone' => 1], ['cell phone' => 0.45], 1, 3, $classes, 0.6);
        $this->assertSame([], $weak['flagged']);
        $this->assertFalse($weak['redo']);
        // Switched off (0) or phone not in the flagged list: nothing.
        $this->assertFalse(scan_record::judge_scan(['cell phone' => 1], ['cell phone' => 0.9], 1, 3, $classes, 0)['redo']);
        $this->assertFalse(scan_record::judge_scan(['cell phone' => 1], ['cell phone' => 0.9], 1, 3, ['book'], 0.6)['redo']);
        // Seen often: always a new scan, whatever the take (unchanged rule), and only listed once.
        $often = scan_record::judge_scan(['cell phone' => 4], ['cell phone' => 0.9], 5, 3, $classes, 0.6);
        $this->assertSame(['cell phone'], $often['flagged']);
        $this->assertTrue($often['redo']);
        $this->assertSame(0, $often['clearphone']);
        // A book seen once clearly is not enough (phones only).
        $this->assertFalse(scan_record::judge_scan(['book' => 1], ['book' => 0.9], 1, 3, $classes, 0.6)['redo']);
    }

    /**
     * The teacher sees objects seen often enough plus a clear phone sighting; notes ("_" keys) are hidden.
     */
    public function test_shown_objects(): void {
        $json = json_encode(['cell phone' => 1, 'book' => 4, 'remote' => 2, 'clear_phone' => 1, '_phone_score' => 78]);
        $this->assertSame(['book' => 4, 'clear_phone' => 1], scan_record::shown_objects($json, 3));
        $this->assertSame([], scan_record::shown_objects('', 3));
        $this->assertSame([], scan_record::shown_objects('not json', 3));
    }

    /**
     * The detector record is cleaned, and a face seen in most desk / under-desk checks means the camera
     * was not turned there (shown to the reviewer, never as a normal object).
     *
     * @covers ::clean_scan_stats
     * @covers ::camera_not_turned
     * @covers ::shown_objects
     */
    public function test_camera_not_turned(): void {
        $this->assertNull(scan_record::clean_scan_stats(''));
        $this->assertNull(scan_record::clean_scan_stats('nope'));
        $clean = scan_record::clean_scan_stats(json_encode([
            'checks' => ['room' => 9, 'desk' => 5, 'under' => 4, 'evil' => 9],
            'face' => ['room' => 9, 'desk' => 5, 'under' => 1],
            'phone' => 3.5, 'ready' => -7, 'fast' => 7.25,
        ]));
        $this->assertSame(7.3, $clean['fast']);
        $this->assertSame(0.0, scan_record::clean_scan_stats('{"fast":"x"}')['fast']);
        $this->assertSame(['room' => 9, 'desk' => 5, 'under' => 4], $clean['checks']);
        $this->assertSame(1.0, $clean['phone']);
        $this->assertSame(-1.0, $clean['ready']);
        $this->assertSame('unknown', $clean['model']);
        $this->assertSame('yolo11n', scan_record::clean_scan_stats('{"model":"yolo11n"}')['model']);
        $this->assertSame('unknown', scan_record::clean_scan_stats('{"model":"<b>x</b>"}')['model']);
        // Room 9/9 and desk 5/5 with a face; under the desk 1/4: the camera did turn there.
        $this->assertSame(['room', 'desk'], scan_record::camera_not_turned($clean));
        // One check in a part: no judgement for that part.
        $few = ['checks' => ['room' => 9, 'desk' => 1, 'under' => 1], 'face' => ['room' => 0, 'desk' => 1, 'under' => 1]];
        $this->assertSame([], scan_record::camera_not_turned($few));
        $this->assertSame([], scan_record::camera_not_turned(null));
        // Andrei's TEST attempt 271: an 11 s redo, face in all 7 checks (3 room, 2 desk, 2 under).
        $short = ['checks' => ['room' => 3, 'desk' => 2, 'under' => 2], 'face' => ['room' => 3, 'desk' => 2, 'under' => 2]];
        $this->assertSame(['room', 'desk', 'under'], scan_record::camera_not_turned($short));
        // Whole scan with the face in 6 of 7 checks: every checked part counts.
        $most = ['checks' => ['room' => 3, 'desk' => 3, 'under' => 1], 'face' => ['room' => 3, 'desk' => 3, 'under' => 0]];
        $this->assertSame(['room', 'desk', 'under'], scan_record::camera_not_turned($most));
        // A proper scan (attempt 270 first take): face only now and then.
        $good = ['checks' => ['room' => 23, 'desk' => 12, 'under' => 10], 'face' => ['room' => 3, 'desk' => 1, 'under' => 2]];
        $this->assertSame([], scan_record::camera_not_turned($good));

        $json = json_encode(['book' => 4, '_detector' => $clean]);
        $this->assertSame(['book' => 4, 'camera_not_turned' => 2], scan_record::shown_objects($json, 3));
        // Build 2026121212: a scan the room check did not look at is shown to the reviewer.
        $none = ['checks' => ['room' => 1, 'desk' => 0, 'under' => 0], 'face' => ['room' => 0, 'desk' => 0, 'under' => 0]];
        $this->assertTrue(scan_record::not_checked($none));
        $this->assertFalse(scan_record::not_checked($good));
        $this->assertFalse(scan_record::not_checked(null));
        $this->assertSame(['scan_not_checked' => 1], scan_record::shown_objects(json_encode(['_detector' => $none]), 3));

        // Build 2026121216: the camera hardly moved in the room part.
        $still = scan_record::clean_scan_stats(json_encode($good + ['roomturn' => 0.4, 'roommin' => 3]));
        $this->assertSame(0.4, $still['roomturn']);
        $this->assertSame(3, $still['roommin']);
        $this->assertTrue(scan_record::room_not_shown($still));
        $this->assertSame(['room_not_shown' => 1], scan_record::shown_objects(json_encode(['_detector' => $still]), 3));
        $turned = scan_record::clean_scan_stats(json_encode($good + ['roomturn' => 9.5, 'roommin' => 3]));
        $this->assertFalse(scan_record::room_not_shown($turned));
        $off = scan_record::clean_scan_stats(json_encode($good + ['roomturn' => 0, 'roommin' => 0]));
        $this->assertFalse(scan_record::room_not_shown($off));
        // Older scans have no measure; nonsense is not judged.
        $this->assertFalse(scan_record::room_not_shown($good));
        $this->assertArrayNotHasKey('roomturn', scan_record::clean_scan_stats('{"roomturn":"x","roommin":3}'));
        $this->assertSame(10, scan_record::clean_scan_stats('{"roomturn":1,"roommin":99}')['roommin']);
    }

    /**
     * A phone in an earlier scan of the same check is found; used or old scans are not.
     *
     * @covers ::phone_in_scan
     * @covers ::earlier_phone
     * @covers ::shown_objects
     */
    public function test_earlier_phone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertSame(77, scan_record::phone_in_scan('{"cell phone":1,"clear_phone":1,"_phone_score":77}', 3));
        $this->assertSame(1, scan_record::phone_in_scan('{"cell phone":4}', 3));
        $this->assertSame(0, scan_record::phone_in_scan('{"cell phone":2}', 3));
        $this->assertSame(0, scan_record::phone_in_scan('', 3));
        $this->assertSame(0, scan_record::phone_in_scan('nope', 3));

        $row = ['quizid' => 5, 'userid' => 7, 'attemptid' => 0, 'timecreated' => time() - 120,
            'timereplaced' => time() - 60, 'filename' => 'roomscan_5_7_1.webm', 'scan_suspicious' => 1];
        $this->assertSame(0, scan_record::earlier_phone(5, 7, 3));
        // Used by an earlier attempt, or replaced long ago: not part of this check.
        $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) (['attemptid' => 12,
            'scan_objects' => '{"clear_phone":1,"_phone_score":90}'] + $row));
        $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) (['timereplaced' => time() - 8 * HOURSECS,
            'scan_objects' => '{"clear_phone":1,"_phone_score":95}'] + $row));
        $this->assertSame(0, scan_record::earlier_phone(5, 7, 3));
        $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) (['scan_objects' =>
            '{"cell phone":1,"clear_phone":1,"_phone_score":77}'] + $row));
        $this->assertSame(77, scan_record::earlier_phone(5, 7, 3));
        $this->assertSame(0, scan_record::earlier_phone(5, 8, 3));

        $this->assertSame(['earlier_phone' => 1], scan_record::shown_objects('{"earlier_phone":1,"_earlier_phone_score":77}', 3));
    }

    /**
     * The ID photo step is on unless the quiz switches it off.
     *
     * @covers ::id_photo_required
     */
    public function test_id_photo_required(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertTrue(scan_record::id_photo_required(41));
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) ['quizid' => 41, 'enabled' => 1]);
        $this->assertTrue(scan_record::id_photo_required(41));
        $DB->set_field('quizaccess_tagproctoring_settings', 'requireidphoto', 0, ['quizid' => 41]);
        $this->assertFalse(scan_record::id_photo_required(41));

        // Site master switch: off wins over the quiz, on lets the quiz decide.
        $DB->set_field('quizaccess_tagproctoring_settings', 'requireidphoto', 1, ['quizid' => 41]);
        set_config('requireidphoto', 0, 'quizaccess_tagproctoring');
        $this->assertFalse(scan_record::id_photo_required(41), 'Site off wins over the quiz.');
        $this->assertFalse(scan_record::id_photo_required(42), 'Site off: also for a quiz with no settings row.');
        set_config('requireidphoto', 1, 'quizaccess_tagproctoring');
        $this->assertTrue(scan_record::id_photo_required(41));
        $DB->set_field('quizaccess_tagproctoring_settings', 'requireidphoto', 0, ['quizid' => 41]);
        $this->assertFalse(scan_record::id_photo_required(41), 'Site on: the quiz decides.');
    }

    /**
     * With the ID photo switched off, a check with selfie + room scan but no ID photo counts as complete
     * (before build 2026120708 the student was sent back to the wizard after "Start exam", for ever).
     *
     * @covers ::replacement_allowed
     */
    public function test_complete_without_id_photo_when_switched_off(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) ['quizid' => 51, 'enabled' => 1,
            'enableroomscan' => 1, 'requireidphoto' => 1]);
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) ['quizid' => 51, 'userid' => 7, 'attemptid' => 99,
            'filename' => 'roomscan_51_7_1.webm', 'selfie_filename' => 'selfie_51_7_1.jpg', 'idphoto_filename' => '',
            'timecreated' => time()]);
        $this->assertTrue(scan_record::replacement_allowed(51, 7), 'ID asked for and missing: not complete yet.');
        $DB->set_field('quizaccess_tagproctoring_settings', 'requireidphoto', 0, ['quizid' => 51]);
        $this->assertFalse(scan_record::replacement_allowed(51, 7), 'Quiz ID off: complete without an ID photo.');
        $DB->set_field('quizaccess_tagproctoring_settings', 'requireidphoto', 1, ['quizid' => 51]);
        set_config('requireidphoto', 0, 'quizaccess_tagproctoring');
        $this->assertFalse(scan_record::replacement_allowed(51, 7), 'Site ID off: complete without an ID photo.');
    }

    /**
     * Without "new room scan before every attempt" (one-attempt exams), a room scan redo asked for by the
     * plugin is accepted until the check is used for an attempt (live 1.0.22 test, 7 Dec 2026: "Upload error").
     *
     * @covers ::replacement_allowed
     */
    public function test_redo_allowed_until_attempt_without_rescan_per_attempt(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) [
            'quizid' => $quiz->id, 'enabled' => 1, 'enableroomscan' => 1, 'durationsec' => 45, 'rescanperattempt' => 0,
        ]);
        set_config('requireidphoto', 0, 'quizaccess_tagproctoring');
        scan_record::upsert($quiz->id, $user->id, ['filename' => 'roomscan_1.webm', 'selfie_filename' => 'selfie.jpg']);
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id), 'Redo after take 1 must be accepted.');
        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900077, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time(), 'timefinish' => 0,
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id), 'Exam started: locked.');
        $DB->set_field('quiz_attempts', 'state', 'finished', ['uniqueid' => 900077]);
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id), 'Exam finished: still locked.');
    }

    /**
     * A check taken to continue an attempt that was already open (proctoring switched on after it started):
     * a redo is accepted until the attempt goes on, then the evidence is locked (18 Dec 2026: "Upload error").
     *
     * @covers ::replacement_allowed
     * @covers ::link_unused
     * @dataProvider rescan_per_attempt_provider
     * @param int $rescanperattempt Quiz setting "new room scan before every attempt".
     */
    public function test_redo_allowed_while_continuing_an_open_attempt(int $rescanperattempt): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) [
            'quizid' => $quiz->id, 'enabled' => 1, 'enableroomscan' => 1, 'durationsec' => 45,
            'rescanperattempt' => $rescanperattempt,
        ]);
        set_config('requireidphoto', 0, 'quizaccess_tagproctoring');
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900078, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress', 'timestart' => time() - HOURSECS,
            'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        scan_record::upsert($quiz->id, $user->id, [
            'filename' => 'roomscan_1.webm', 'selfie_filename' => 'selfie.jpg', 'timecreated' => time(),
        ]);
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $user->id), 'Redo must be accepted.');

        // Reading back a finished attempt does not take a check meant for another attempt.
        $DB->set_field('quiz_attempts', 'state', 'finished', ['id' => $attemptid]);
        scan_record::link_unused($quiz->id, $user->id, $attemptid);
        $this->assertTrue($DB->record_exists('quizaccess_tagproctoring_scan', ['quizid' => $quiz->id, 'attemptid' => 0]));
        $DB->set_field('quiz_attempts', 'state', 'inprogress', ['id' => $attemptid]);

        scan_record::link_unused($quiz->id, $user->id, $attemptid);
        $this->assertSame((int) $attemptid, (int) $DB->get_field(
            'quizaccess_tagproctoring_scan',
            'attemptid',
            ['quizid' => $quiz->id, 'userid' => $user->id]
        ));
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $user->id), 'Exam continued: locked.');
    }

    /**
     * Both values of the quiz setting "new room scan before every attempt".
     *
     * @return array
     */
    public static function rescan_per_attempt_provider(): array {
        return ['one check for the quiz' => [0], 'new check before every attempt' => [1]];
    }
}
