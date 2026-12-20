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
 * AI review tests.
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\aireview_runs;
use quizaccess_tagproctoring\output\aireview_report;
use quizaccess_tagproctoring\task\aireview_attempt;

/**
 * Tests the AI review shown and started in the proctoring report.
 *
 * @covers \quizaccess_tagproctoring\local\aireview_runs
 * @covers \quizaccess_tagproctoring\output\aireview_report
 */
final class aireview_runs_test extends \advanced_testcase {
    /** @var \stdClass Quiz. */
    private \stdClass $quiz;
    /** @var \stdClass Finished attempt. */
    private \stdClass $attempt;

    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $id = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $this->quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900101, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $this->attempt = $DB->get_record('quiz_attempts', ['id' => $id]);
    }

    /**
     * Connect a local AI service.
     */
    private function connect(): void {
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
    }

    /**
     * Store one AI row.
     *
     * @param array $row Values.
     */
    private function row(array $row): void {
        global $DB;
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($row + [
            'quizid' => $this->quiz->id, 'userid' => $this->attempt->userid, 'attemptid' => $this->attempt->id,
            'sourceref' => '', 'status' => 'done', 'timecreated' => time(),
        ]));
    }

    /**
     * Tasks waiting to run.
     *
     * @return int
     */
    private function queued(): int {
        return count(\core\task\manager::get_adhoc_tasks('\\' . aireview_attempt::class));
    }

    /**
     * Without a connected service there is no button and nothing can be started.
     */
    public function test_not_connected(): void {
        $id = (int) $this->attempt->id;
        $this->assertSame([], aireview_runs::states((int) $this->quiz->id, [$id]));
        $this->assertFalse(aireview_runs::start($this->attempt));
        $this->assertSame(0, $this->queued());
        // Results from the time the service was connected stay visible.
        $this->row(['source' => 'run']);
        $this->row(['source' => 'selfie', 'people' => 1, 'faces' => 1, 'objects' => '[]', 'faceturned' => 0]);
        $this->assertSame('clear', aireview_runs::states((int) $this->quiz->id, [$id])[$id]['state']);
        $data = aireview_report::data($this->attempt, \context_module::instance($this->quiz->cmid), true);
        $this->assertFalse($data['canstart']);
    }

    /**
     * A practice quiz keeps no pictures, so there is nothing to analyse.
     */
    public function test_practice_quiz(): void {
        global $DB;
        $this->connect();
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $this->quiz->id]);
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) [
            'quizid' => $this->quiz->id, 'enabled' => 1, 'practicemode' => 1,
        ]);
        $this->assertSame([], aireview_runs::states((int) $this->quiz->id, [(int) $this->attempt->id]));
        $this->assertFalse(aireview_runs::start($this->attempt));
    }

    /**
     * Starting queues one task, also when pressed twice; a finished or stale review can run again.
     */
    public function test_start(): void {
        global $DB;
        $this->connect();
        $id = (int) $this->attempt->id;
        $this->assertSame('none', aireview_runs::states((int) $this->quiz->id, [$id])[$id]['state']);
        $this->assertTrue(aireview_runs::start($this->attempt));
        $this->assertFalse(aireview_runs::start($this->attempt));
        $this->assertSame(1, $this->queued());
        $run = $DB->get_record('quizaccess_tagproctoring_aireview', ['attemptid' => $id, 'source' => 'run'], '*', MUST_EXIST);
        $this->assertSame('queued', $run->status);
        $this->assertGreaterThan(0, $run->summarysent);
        $this->assertSame('pending', aireview_runs::states((int) $this->quiz->id, [$id])[$id]['state']);

        $DB->set_field('quizaccess_tagproctoring_aireview', 'timecreated', time() - 2 * HOURSECS, ['id' => $run->id]);
        $this->assertTrue(aireview_runs::can_start($this->attempt));
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'failed', ['id' => $run->id]);
        $this->assertTrue(aireview_runs::start($this->attempt));
        $this->assertSame(1, $DB->count_records('quizaccess_tagproctoring_aireview', ['attemptid' => $id, 'source' => 'run']));
    }

    /**
     * An attempt that is open, or a teacher preview, is not analysed.
     */
    public function test_only_finished_attempts(): void {
        $this->connect();
        $open = clone $this->attempt;
        $open->state = 'inprogress';
        $this->assertFalse(aireview_runs::can_start($open));
        $preview = clone $this->attempt;
        $preview->preview = 1;
        $this->assertFalse(aireview_runs::can_start($preview));
    }

    /**
     * Pictures with something to check come first, in plain words, with a link to the picture or the video second.
     */
    public function test_window_data(): void {
        $this->connect();
        $this->row(['source' => 'run']);
        $this->row(['source' => 'selfie', 'sourceref' => 'selfie.jpg', 'people' => 0, 'faces' => 0, 'objects' => '[]',
            'faceturned' => 0]);
        $this->row(['source' => 'scanframe', 'sourceref' => 'scan.webm#72', 'people' => 0, 'faces' => 0,
            'objects' => '["phone"]', 'faceturned' => 0]);
        $this->row(['source' => 'screenshot', 'sourceref' => 'one.jpg', 'people' => 2, 'faces' => 2, 'objects' => '[]',
            'faceturned' => 1]);
        $this->row(['source' => 'screenshot', 'sourceref' => 'two.jpg', 'people' => 0, 'faces' => 0, 'objects' => '[]',
            'faceturned' => 0]);
        $this->row(['source' => 'screenshot', 'sourceref' => 'bad.jpg', 'status' => 'error', 'note' => 'timeout']);
        $context = \context_module::instance($this->quiz->cmid);
        $data = aireview_report::data($this->attempt, $context, true);
        $this->assertSame('findings', $data['state']);
        $this->assertCount(3, $data['findings']);
        $this->assertCount(1, $data['others']);
        $this->assertStringContainsString('timeout', $data['errors']);
        [$selfie, $frame, $shot] = $data['findings'];
        $this->assertSame([get_string('aireview_find_noface', 'quizaccess_tagproctoring')], $selfie['seen']);
        $this->assertStringEndsWith('/selfie/' . $this->attempt->userid . '/selfie.jpg', $selfie['imageurl']);
        $this->assertSame(['Phone'], $frame['seen']);
        $this->assertSame('1:12', $frame['moment']);
        $this->assertSame('', $frame['imageurl']);
        $this->assertStringEndsWith('/roomscan/' . $this->attempt->userid . '/scan.webm#t=72', $frame['videourl']);
        $this->assertSame(['People: 2', 'Face turned away'], $shot['seen']);
        $this->assertTrue($data['canstart']);
        $this->assertFalse(aireview_report::data($this->attempt, $context, false)['canstart']);
    }

    /**
     * An earlier attempt is analysed with its own room scan, never with the photos of a later check.
     *
     * @covers \quizaccess_tagproctoring\task\aireview_attempt::scan_for_attempt
     */
    public function test_scan_of_the_attempt(): void {
        global $DB;
        $owner = ['quizid' => $this->quiz->id, 'userid' => $this->attempt->userid];
        $id = (int) $this->attempt->id;
        $scan = fn($attemptid) => aireview_attempt::scan_for_attempt(
            (int) $owner['quizid'],
            (int) $owner['userid'],
            $attemptid
        );
        $this->assertNull($scan($id));
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) ($owner + [
            'attemptid' => $id + 5, 'timecreated' => time(), 'filename' => 'new.webm', 'selfie_filename' => 'new.jpg',
        ]));
        $this->assertSame('new.webm', $scan($id)->filename);
        $DB->insert_record('quizaccess_tagproctoring_scanhist', (object) ($owner + [
            'attemptid' => $id + 2, 'timecreated' => time(), 'timereplaced' => time(), 'filename' => 'old.webm',
        ]));
        $this->assertSame('old.webm', $scan($id)->filename);
        $this->assertObjectNotHasProperty('selfie_filename', $scan($id));
        $this->assertSame('new.webm', $scan($id + 3)->filename);
        $this->assertSame('new.webm', $scan($id + 5)->filename);
    }

    /**
     * One AI picture row and the effect it must have on a valid attempt.
     *
     * @return array
     */
    public static function effects(): array {
        $cam = ['source' => 'screenshot', 'sourceref' => 'faceaway_cam_1_2_3_ab.jpg'];
        $screen = ['source' => 'screenshot', 'sourceref' => 'tabswitch_1_2_3_ab.jpg'];
        return [
            'phone in the room scan' => [['source' => 'scanframe', 'objects' => '["phone"]'], 'review', 'Phone'],
            'tablet on the camera' => [$cam + ['objects' => '["tablet"]'], 'review', 'Tablet'],
            'tablet in the selfie' => [['source' => 'selfie', 'faces' => 1, 'objects' => '["tablet"]'], 'review', 'Tablet'],
            'book in the selfie' => [['source' => 'selfie', 'faces' => 1, 'objects' => '["book"]'], 'review', 'Book'],
            'second person' => [$cam + ['people' => 2, 'faces' => 1], 'review', 'People: 2'],
            'second face' => [$cam + ['people' => 1, 'faces' => 2], 'review', 'People: 2'],
            'webcam capture' => [['source' => 'screenshot', 'sourceref' => 'webcam_1_2_3_ab.jpg', 'people' => 2], 'review', '2'],
            'laptop' => [['source' => 'scanframe', 'objects' => '["laptop"]'], '', ''],
            'earphones and paper' => [$cam + ['objects' => '["earphones","paper","other"]'], '', ''],
            'head turned' => [$cam + ['faceturned' => 1], '', ''],
            'screen capture of a question' => [$screen + ['people' => 4, 'faces' => 4, 'objects' => '["phone"]'], '', ''],
            'card and student on the ID photo' => [['source' => 'idphoto', 'people' => 2, 'faces' => 2], '', ''],
            'damaged objects' => [['source' => 'selfie', 'faces' => 1, 'objects' => 'phone'], '', ''],
        ];
    }

    /**
     * Only clear signs in a camera picture ask for a review.
     *
     * @dataProvider effects
     * @param array $row AI row.
     * @param string $effect Expected effect.
     * @param string $note Text expected in the note.
     */
    public function test_effect(array $row, string $effect, string $note): void {
        $this->row(['source' => 'run']);
        $this->row($row);
        $state = aireview_runs::states((int) $this->quiz->id, [(int) $this->attempt->id])[(int) $this->attempt->id];
        $this->assertSame($effect, $state['effect']);
        $note === '' ? $this->assertSame('', $state['note']) : $this->assertStringContainsString($note, $state['note']);
    }

    /**
     * Objects count only while the administrator keeps them in "Flagged object types"; another person always counts.
     */
    public function test_effect_follows_the_flagged_objects(): void {
        $seen = fn(array $row) => aireview_runs::reasons([
            (object) ($row + ['source' => 'selfie', 'status' => 'done', 'people' => 1, 'faces' => 1, 'objects' => '[]']),
        ]);
        $all = ['objects' => '["phone","tablet","book","laptop"]'];
        set_config('ai_flagged_objects', "Cell phone\r\ntablet \r\nlaptop", 'quizaccess_tagproctoring');
        $this->assertSame(['Phone', 'Tablet'], $seen($all));
        set_config('ai_flagged_objects', "cell phone\nbook", 'quizaccess_tagproctoring');
        $this->assertSame(['Phone', 'Book'], $seen($all));
        set_config('ai_flagged_objects', 'remote', 'quizaccess_tagproctoring');
        $this->assertSame([], $seen($all));
        $this->assertSame(['People: 2'], $seen(['people' => 2]));
        set_config('ai_flagged_objects', '', 'quizaccess_tagproctoring');
        $this->assertSame(['Phone', 'Tablet', 'Book'], $seen($all));
    }

    /**
     * The face on an ID photo is not something to check.
     */
    public function test_idphoto_is_not_a_second_person(): void {
        $row = (object) [
            'source' => 'idphoto',
            'status' => 'done',
            'people' => 2,
            'faces' => 2,
            'objects' => '[]',
            'faceturned' => 0,
        ];
        $this->assertFalse(aireview_runs::is_finding($row));
        $row->objects = '["phone"]';
        $this->assertTrue(aireview_runs::is_finding($row));
    }

    /**
     * The status waits for the AI, but not for ever, and says when the AI did not check everything.
     */
    public function test_effect_without_complete_results(): void {
        global $DB;
        $unchecked = get_string('aireview_note_unchecked', 'quizaccess_tagproctoring');
        $effect = fn() => aireview_runs::effect(
            $DB->get_records('quizaccess_tagproctoring_aireview', ['attemptid' => $this->attempt->id], 'id')
        );
        $this->assertSame(['effect' => '', 'note' => $unchecked], $effect());
        $this->row(['source' => 'run', 'status' => 'queued']);
        $this->assertSame('checking', $effect()['effect']);
        // Moodle cron does not run: the attempt is not left in "checking".
        $DB->set_field('quizaccess_tagproctoring_aireview', 'timecreated', time() - 2 * HOURSECS);
        $this->assertSame(['effect' => '', 'note' => $unchecked], $effect());
        $this->assertSame('failed', aireview_runs::state(
            $DB->get_records('quizaccess_tagproctoring_aireview', ['attemptid' => $this->attempt->id], 'id')
        )['state']);
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'failed');
        $this->assertSame(['effect' => '', 'note' => $unchecked], $effect());
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'done');
        $this->row(['source' => 'selfie', 'status' => 'error', 'note' => 'timeout']);
        $this->assertSame(['effect' => '', 'note' => $unchecked], $effect());
        $this->row(['source' => 'selfie', 'people' => 1, 'faces' => 1, 'objects' => '[]']);
        $this->assertStringContainsString('1 of 2', $effect()['note']);
        // Running again: earlier results do not give a status until the new ones are there.
        $this->row(['source' => 'scanframe', 'objects' => '["phone"]']);
        $this->assertSame('review', $effect()['effect']);
        $DB->set_field('quizaccess_tagproctoring_aireview', 'timecreated', time());
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'running', ['source' => 'run']);
        $this->assertSame('checking', $effect()['effect']);
    }

    /**
     * The AI only moves a valid attempt, never to high risk and never down.
     */
    public function test_combine(): void {
        foreach (['', 'review', 'checking'] as $effect) {
            $this->assertSame('high', aireview_runs::combine('high', $effect));
            $this->assertSame('medium', aireview_runs::combine('medium', $effect));
        }
        $this->assertSame('low', aireview_runs::combine('low', ''));
        $this->assertSame('medium', aireview_runs::combine('low', 'review'));
        $this->assertSame('checking', aireview_runs::combine('low', 'checking'));
    }

    /**
     * The Grades page uses the same status, the score stays, and "Mark as Valid" wins.
     *
     * @covers ::quizaccess_tagproctoring_grades_status
     */
    public function test_grades_status(): void {
        $id = (int) $this->attempt->id;
        $this->row(['source' => 'run']);
        $this->row(['source' => 'selfie', 'people' => 1, 'faces' => 1, 'objects' => '["phone"]']);
        $status = quizaccess_tagproctoring_grades_status((int) $this->quiz->id)[$id];
        $this->assertSame(['score' => 0, 'risk' => 'medium', 'reviewed' => false], $status);
        \quizaccess_tagproctoring\local\scan_record::set_override($id, true, 2);
        $status = quizaccess_tagproctoring_grades_status((int) $this->quiz->id)[$id];
        $this->assertSame(['score' => 0, 'risk' => 'low', 'reviewed' => true], $status);
    }

    /**
     * Submission starts the review unless the administrator chose "only when a teacher asks".
     *
     * @covers \quizaccess_tagproctoring\local\observer::attempt_submitted
     */
    public function test_automatic_or_manual(): void {
        global $DB;
        // The observer runs after the commit; on PostgreSQL the test itself is a transaction.
        $this->preventResetByRollback();
        $this->connect();
        $DB->delete_records('quizaccess_tagproctoring_settings', ['quizid' => $this->quiz->id]);
        $DB->insert_record('quizaccess_tagproctoring_settings', (object) ['quizid' => $this->quiz->id, 'enabled' => 1]);
        $submit = fn() => \mod_quiz\event\attempt_submitted::create([
            'objectid' => $this->attempt->id, 'relateduserid' => $this->attempt->userid, 'courseid' => $this->quiz->course,
            'context' => \context_module::instance($this->quiz->cmid),
            'other' => ['submitterid' => $this->attempt->userid, 'quizid' => $this->quiz->id, 'studentisonline' => true],
        ])->trigger();
        set_config('aireview_mode', 'manual', 'quizaccess_tagproctoring');
        $submit();
        $this->assertSame(0, $this->queued());
        $this->assertSame(0, $DB->count_records('quizaccess_tagproctoring_aireview'));
        // The button still works.
        $this->assertTrue(aireview_runs::can_start($this->attempt));
        // A site upgraded before the setting was saved, or with an empty value, stays automatic.
        foreach ([null, '', 'auto'] as $mode) {
            set_config('aireview_mode', $mode, 'quizaccess_tagproctoring');
            $this->assertTrue(aireview_runs::automatic());
        }
        $submit();
        $this->assertSame(1, $this->queued());
    }
}
