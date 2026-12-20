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
 * Practice exam: the full check runs, but no video or photo is kept.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\scan_record;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/rule.php');

/**
 * Practice exam setting, placeholder filenames and switching back to a normal exam.
 *
 * @covers \quizaccess_tagproctoring\local\scan_record
 * @covers \quizaccess_tagproctoring::save_settings
 */
final class practice_mode_test extends \advanced_testcase {
    /**
     * Save the quiz's proctoring settings as the quiz form does.
     *
     * @param int $quizid Quiz id.
     * @param int $practice 1 = practice exam.
     */
    private function save(int $quizid, int $practice): void {
        \quizaccess_tagproctoring::save_settings((object) [
            'id' => $quizid, 'tagproctoring_enabled' => 1, 'tagproctoring_enableroomscan' => 1,
            'tagproctoring_durationsec' => '', 'tagproctoring_rescanperattempt' => 0,
            'tagproctoring_practicemode' => $practice,
        ]);
    }

    /**
     * The quiz setting is saved and read back; a quiz without settings is not a practice exam.
     */
    public function test_setting_is_saved(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);

        $this->assertFalse(scan_record::is_practice($quiz->id), 'No settings row.');
        $this->save($quiz->id, 1);
        $this->assertTrue(scan_record::is_practice($quiz->id));
        $this->save($quiz->id, 0);
        $this->assertFalse(scan_record::is_practice($quiz->id));
    }

    /**
     * The placeholder filename completes a step but never counts as a stored file.
     */
    public function test_placeholder_is_not_a_stored_file(): void {
        $this->assertFalse(scan_record::is_stored_file(scan_record::PRACTICE_FILENAME));
        $this->assertFalse(scan_record::is_stored_file(''));
        $this->assertFalse(scan_record::is_stored_file(null));
        $this->assertTrue(scan_record::is_stored_file('selfie_5_7_1700000000.jpg'));
    }

    /**
     * Practice uploads record readiness placeholders without storing any evidence.
     */
    public function test_practice_uploads_do_not_store_files(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $this->save($quiz->id, 1);
        $context = \context_module::instance($quiz->cmid);
        foreach (['roomscan', 'selfie', 'idphoto'] as $area) {
            $filename = scan_record::store_upload($quiz->id, 'evidence.dat', static function () use ($context, $user, $area) {
                get_file_storage()->create_file_from_string([
                    'contextid' => $context->id, 'component' => 'quizaccess_tagproctoring',
                    'filearea' => $area, 'itemid' => $user->id, 'filepath' => '/', 'filename' => 'evidence.dat',
                ], 'synthetic evidence');
            });
            $this->assertSame(scan_record::PRACTICE_FILENAME, $filename);
            if ($area === 'roomscan') {
                scan_record::upsert($quiz->id, $user->id, ['filename' => $filename]);
            } else {
                scan_record::save_image($quiz->id, $user->id, $area, $filename);
            }
        }
        $this->assertSame(0, $DB->count_records_select(
            'files',
            'component = :component AND itemid = :userid AND filename <> :directory',
            ['component' => 'quizaccess_tagproctoring', 'userid' => $user->id, 'directory' => '.']
        ));
        $this->assertTrue($DB->record_exists(
            'quizaccess_tagproctoring_scan',
            ['quizid' => $quiz->id, 'userid' => $user->id]
        ));
    }

    /**
     * A practice check completes the readiness check (placeholders count as done), so the evidence is locked
     * like a normal one; when the quiz stops being a practice exam, those students must do a new check.
     */
    public function test_switching_back_to_normal_requires_new_check(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $practiceuser = $this->getDataGenerator()->create_user();
        $normaluser = $this->getDataGenerator()->create_user();
        $this->save($quiz->id, 1);

        scan_record::upsert($quiz->id, $practiceuser->id, [
            'filename' => scan_record::PRACTICE_FILENAME,
            'selfie_filename' => scan_record::PRACTICE_FILENAME,
            'idphoto_filename' => scan_record::PRACTICE_FILENAME,
        ]);
        scan_record::upsert($quiz->id, $normaluser->id, [
            'filename' => 'roomscan.webm', 'selfie_filename' => 'selfie.jpg', 'idphoto_filename' => 'id.jpg',
        ]);
        scan_record::mark_used($quiz->id, $practiceuser->id, 5);
        $this->assertFalse(scan_record::replacement_allowed($quiz->id, $practiceuser->id), 'Practice check used: locked.');

        $needsrescan = fn(int $userid): int => (int) $DB->get_field(
            'quizaccess_tagproctoring_scan',
            'needs_rescan',
            ['quizid' => $quiz->id, 'userid' => $userid]
        );

        // Saving again as a practice exam changes nothing.
        $this->save($quiz->id, 1);
        $this->assertSame(0, $needsrescan($practiceuser->id));

        $this->save($quiz->id, 0);
        $this->assertSame(1, $needsrescan($practiceuser->id));
        $this->assertSame(0, $needsrescan($normaluser->id), 'Real evidence stays valid.');
        $this->assertTrue(scan_record::replacement_allowed($quiz->id, $practiceuser->id));
    }
}
