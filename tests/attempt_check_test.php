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

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\scan_record;

/**
 * Each attempt is rated by its own check: a newer room scan or photo check never changes an earlier attempt.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \quizaccess_tagproctoring\local\scan_record
 * @covers     ::quizaccess_tagproctoring_grades_status
 */
final class attempt_check_test extends \advanced_testcase {
    /** @var \stdClass Quiz. */
    private \stdClass $quiz;

    /** @var \stdClass Student. */
    private \stdClass $user;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $this->user = $this->getDataGenerator()->create_user();
    }

    /**
     * Create a finished attempt; attempt 1 ended nine hours ago, attempt 2 eight hours ago, and so on.
     *
     * @param int $number Attempt number.
     * @return int Attempt id.
     */
    private function attempt(int $number): int {
        global $DB;
        $end = time() - (10 - $number) * HOURSECS;
        return $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $this->quiz->id, 'userid' => $this->user->id, 'attempt' => $number, 'uniqueid' => 910000 + $number,
            'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => $end - 600,
            'timefinish' => $end, 'timemodified' => $end,
        ]);
    }

    /**
     * Record a new room scan as upload.php does.
     *
     * @param int $number Attempt it is recorded for.
     * @param bool $suspicious Whether it is flagged.
     */
    private function roomscan(int $number, bool $suspicious): void {
        scan_record::keep_earlier_roomscan((int) $this->quiz->id, (int) $this->user->id);
        scan_record::upsert((int) $this->quiz->id, (int) $this->user->id, [
            'attemptid' => 0, 'filename' => "scan$number.webm", 'scan_suspicious' => (int) $suspicious,
            'scan_objects' => $suspicious ? '{"cell phone":5}' : '',
            'timecreated' => time() - (10 - $number) * HOURSECS - 900,
        ]);
    }

    /**
     * Do a whole check (photos, then room scan) and the attempt that uses it.
     *
     * @param int $number Attempt number.
     * @param bool $suspicious Whether the room scan is flagged.
     * @return int Attempt id.
     */
    private function exam(int $number, bool $suspicious): int {
        scan_record::save_image((int) $this->quiz->id, (int) $this->user->id, 'selfie', "selfie$number.jpg");
        scan_record::save_image((int) $this->quiz->id, (int) $this->user->id, 'idphoto', "id$number.jpg");
        $this->roomscan($number, $suspicious);
        $id = $this->attempt($number);
        scan_record::mark_used((int) $this->quiz->id, (int) $this->user->id, $id);
        return $id;
    }

    /**
     * Status of an attempt on the Grades page.
     *
     * @param int $attemptid Attempt id.
     * @return string
     */
    private function risk(int $attemptid): string {
        return quizaccess_tagproctoring_grades_status((int) $this->quiz->id)[$attemptid]['risk'];
    }

    /**
     * A clean room scan for the second attempt does not clear the first one, at any step of the new check.
     */
    public function test_clean_new_scan_does_not_clear_the_first_attempt(): void {
        global $DB;
        $first = $this->exam(1, true);
        $this->assertSame('medium', $this->risk($first));
        scan_record::save_image((int) $this->quiz->id, (int) $this->user->id, 'selfie', 'selfie2.jpg');
        $this->assertSame('medium', $this->risk($first));
        $this->roomscan(2, false);
        $this->assertSame('medium', $this->risk($first));
        $second = $this->attempt(2);
        scan_record::mark_used((int) $this->quiz->id, (int) $this->user->id, $second);
        $this->assertSame('medium', $this->risk($first));
        $this->assertSame('low', $this->risk($second));
        // The used check is kept once, with the attempt it was used for.
        $this->assertSame(1, $DB->count_records('quizaccess_tagproctoring_scanhist'));
        $this->assertTrue($DB->record_exists('quizaccess_tagproctoring_scanhist', [
            'attemptid' => $first, 'filename' => 'scan1.webm',
        ]));
    }

    /**
     * A phone in the second room scan does not flag the first attempt.
     */
    public function test_flagged_new_scan_does_not_flag_the_first_attempt(): void {
        $first = $this->exam(1, false);
        $second = $this->exam(2, true);
        $third = $this->exam(3, false);
        $this->assertSame(['low', 'medium', 'low'], array_map([$this, 'risk'], [$first, $second, $third]));
    }

    /**
     * The identity verdict stays with the attempt it was given for.
     */
    public function test_identity_verdict_stays_with_its_attempt(): void {
        global $DB;
        $first = $this->exam(1, false);
        $DB->set_field('quizaccess_tagproctoring_scan', 'face_match_verified', 0, ['quizid' => $this->quiz->id]);
        $this->assertSame('medium', $this->risk($first));
        $second = $this->exam(2, false);
        $this->assertSame('medium', $this->risk($first));
        $this->assertSame('low', $this->risk($second));
        $check = scan_record::for_attempt($DB->get_record('quiz_attempts', ['id' => $first]));
        $this->assertTrue($check->earlier);
        $this->assertSame([false, 0], scan_record::verdict($check));
        $check = scan_record::for_attempt($DB->get_record('quiz_attempts', ['id' => $second]));
        $this->assertFalse($check->earlier);
        $this->assertSame([false, null], scan_record::verdict($check));
    }

    /**
     * One room scan used for several attempts counts for all of them, also after it was replaced.
     */
    public function test_shared_scan(): void {
        $first = $this->exam(1, true);
        $second = $this->attempt(2);
        scan_record::mark_used((int) $this->quiz->id, (int) $this->user->id, $second);
        $this->assertSame(['medium', 'medium'], array_map([$this, 'risk'], [$first, $second]));
        $third = $this->exam(3, false);
        $this->assertSame(['medium', 'medium', 'low'], array_map([$this, 'risk'], [$first, $second, $third]));
    }

    /**
     * An attempt made before the student ever did a check is not rated by a later one.
     */
    public function test_attempt_without_a_check(): void {
        global $DB;
        $first = $this->attempt(1);
        $second = $this->exam(2, true);
        $this->assertSame(['low', 'medium'], array_map([$this, 'risk'], [$first, $second]));
        $this->assertNull(scan_record::for_attempt($DB->get_record('quiz_attempts', ['id' => $first])));
        $this->assertSame([false, null], scan_record::verdict(null));
        $this->assertSame([], scan_record::for_attempts((int) $this->quiz->id, []));
    }

    /**
     * A new scan asked for during the attempt is the one that counts for it; other students are not mixed.
     */
    public function test_new_scan_for_the_same_attempt_and_other_students(): void {
        $first = $this->exam(1, true);
        $this->roomscan(1, false);
        scan_record::mark_used((int) $this->quiz->id, (int) $this->user->id, $first);
        $this->assertSame('low', $this->risk($first));
        $sam = $this->user;
        $this->user = $this->getDataGenerator()->create_user();
        $other = $this->exam(5, true);
        $this->assertSame(['low', 'medium'], array_map([$this, 'risk'], [$first, $other]));
        $this->user = $sam;
    }

    /**
     * A phone in a scan that had to be recorded again marks the attempt it was recorded for, not the next one.
     */
    public function test_phone_in_a_redone_scan_does_not_reach_the_next_attempt(): void {
        global $DB;
        $quizid = (int) $this->quiz->id;
        $userid = (int) $this->user->id;

        // Phone seen, scan recorded again: the phone still counts for this attempt.
        $this->roomscan(1, true);
        $this->roomscan(1, false);
        $this->assertGreaterThan(0, scan_record::earlier_phone($quizid, $userid, 3));
        $first = $this->attempt(1);
        $DB->set_field('quizaccess_tagproctoring_scan', 'attemptid', $first, ['quizid' => $quizid, 'userid' => $userid]);

        // A clean check for the next attempt, minutes later.
        $this->roomscan(2, false);
        $this->assertSame(0, scan_record::earlier_phone($quizid, $userid, 3));

        // A phone in the new check itself still counts.
        $this->roomscan(3, true);
        $this->roomscan(4, false);
        $this->assertGreaterThan(0, scan_record::earlier_phone($quizid, $userid, 3));
    }
}
