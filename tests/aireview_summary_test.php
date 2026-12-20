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

use quizaccess_tagproctoring\local\aireview_summary;

/**
 * Summary selection tests.
 * @package quizaccess_tagproctoring
 * @covers \quizaccess_tagproctoring\local\aireview_summary
 */
final class aireview_summary_test extends \advanced_testcase {
    /**
     * Exercise timing, pending work and incremental selection.
     */
    public function test_selection(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $now = 1900000000;
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'sumgrades' => 1]);
        $qgen = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $qgen->create_question_category();
        $question = $qgen->create_question('truefalse', null, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $quiz);
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
        $make = function (bool $finish, string $status) use ($DB, $course, $quiz, $now): int {
            $student = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
            $this->setUser($student);
            $attempt = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt($quiz->id, $student->id);
            if ($finish) {
                \mod_quiz\quiz_attempt::create($attempt->id)->process_finish(time(), false);
                $DB->set_field('quiz_attempts', 'timefinish', $now - 90000, ['id' => $attempt->id]);
                $DB->delete_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attempt->id]);
                $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
                    'quizid' => $quiz->id, 'userid' => $student->id, 'attemptid' => $attempt->id,
                    'source' => 'run', 'sourceref' => '', 'status' => $status, 'timecreated' => time(),
                ]);
            }
            return (int) $attempt->id;
        };
        $a = $make(true, 'done');
        $b = $make(true, 'failed');
        $selector = new aireview_summary();
        $DB->set_field('quiz', 'timeclose', $now - 1, ['id' => $quiz->id]);
        $this->assertEquals([$quiz->id => [$a, $b]], $selector->ready_batches($now));
        $DB->set_field('quiz', 'timeclose', $now + 1, ['id' => $quiz->id]);
        $this->assertSame([], $selector->ready_batches($now));
        $DB->set_field('quiz', 'timeclose', $now - 1, ['id' => $quiz->id]);
        $override = $DB->insert_record('quiz_overrides', (object) [
            'quiz' => $quiz->id, 'userid' => $DB->get_field('quiz_attempts', 'userid', ['id' => $a]),
            'timeclose' => $now + 100,
        ]);
        $this->assertSame([], $selector->ready_batches($now));
        $this->assertNotEmpty($selector->ready_batches($now + 101));
        $DB->set_field('quiz_overrides', 'timeclose', null, ['id' => $override]);
        $this->assertNotEmpty($selector->ready_batches($now));
        $DB->set_field('quiz_overrides', 'timeclose', 0, ['id' => $override]);
        $DB->set_field('quiz_attempts', 'timefinish', $now - 23 * 3600, ['id' => $a]);
        $this->assertSame([], $selector->ready_batches($now));
        $DB->set_field('quiz_attempts', 'timefinish', $now - 25 * 3600, ['id' => $a]);
        $this->assertNotEmpty($selector->ready_batches($now));
        $DB->set_field('quiz', 'timeclose', 0, ['id' => $quiz->id]);
        $this->assertNotEmpty($selector->ready_batches($now));
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'queued', ['attemptid' => $b]);
        $this->assertSame([], $selector->ready_batches($now));
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'running', ['attemptid' => $b]);
        $this->assertSame([], $selector->ready_batches($now));
        $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'done', ['attemptid' => $b]);
        $c = $make(false, '');
        $this->assertSame([], $selector->ready_batches($now));
        $DB->set_field('quiz_attempts', 'state', 'overdue', ['id' => $c]);
        $this->assertSame([], $selector->ready_batches($now));
        $DB->set_field('quiz_attempts', 'state', 'abandoned', ['id' => $c]);
        $selector->mark_sent([$a, $b]);
        $this->assertSame([], $selector->ready_batches($now));
        $d = $make(true, 'done');
        $this->assertEquals([$quiz->id => [$d]], $selector->ready_batches($now));
        set_config('aireview_enabled', 0, 'quizaccess_tagproctoring');
        $this->assertSame([], $selector->ready_batches($now));
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        $DB->set_field('quizaccess_tagproctoring_settings', 'practicemode', 1, ['quizid' => $quiz->id]);
        $this->assertSame([], $selector->ready_batches($now));
    }
    /**
     * Create a closed quiz with two synthetic reviewed attempts.
     * @param string $name Quiz name.
     * @return array Fixture objects.
     */
    private function delivery_fixture(string $name = 'Summary quiz'): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => $name]);
        $DB->set_field('quiz', 'timeclose', time() - 100, ['id' => $quiz->id]);
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
        $students = [];
        $attempts = [];
        foreach ([1, 2] as $n) {
            $user = $this->getDataGenerator()->create_user();
            $students[] = $user;
            $id = $DB->insert_record('quiz_attempts', (object) [
                'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900100 + $n,
                'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished',
                'timestart' => time() - 200, 'timefinish' => time() - 150, 'timemodified' => time(),
                'timemodifiedoffline' => 0,
            ]);
            $attempts[] = $id;
            $row = ['quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $id,
                'source' => 'run', 'sourceref' => '', 'status' => 'done', 'timecreated' => time()];
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) $row);
            $row['source'] = 'selfie';
            $row['people'] = 1;
            $row['faces'] = 1;
            $row['objects'] = $n === 1 ? '["phone"]' : '[]';
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) $row);
        }
        return [$course, $quiz, $students, $attempts];
    }

    /**
     * Verify Moodle messages and idempotence.
     */
    public function test_summary_messages(): void {
        global $DB;
        [$course, $quiz, $students, $attempts] = $this->delivery_fixture();
        foreach ([1, 2] as $unused) {
            $teacher = $this->getDataGenerator()->create_user();
            $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        }
        $sink = $this->redirectMessages();
        $task = new \quizaccess_tagproctoring\task\aireview_summary();
        $task->execute();
        $messages = $sink->get_messages();
        $this->assertCount(2, $messages);
        $this->assertSame('quizaccess_tagproctoring', $messages[0]->component);
        $this->assertSame('aireviewsummary', $messages[0]->eventtype);
        $this->assertStringContainsString(fullname($students[0]), $messages[0]->fullmessage);
        $this->assertStringContainsString('phone', $messages[0]->fullmessage);
        $this->assertStringContainsString('1 attempt(s) without observations', $messages[0]->fullmessage);
        $sink->clear();
        $task->execute();
        $this->assertSame(0, $sink->count());
        foreach ($attempts as $id) {
            $this->assertGreaterThan(0, $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'summarysent',
                ['attemptid' => $id, 'source' => 'run']
            ));
        }
    }

    /**
     * Configured addresses bypass Moodle messages.
     */
    public function test_summary_emails(): void {
        global $DB;
        [$course, $quiz, $students, $attempts] = $this->delivery_fixture();
        set_config('emailrecipients', 'one@example.com, two@example.com', 'quizaccess_tagproctoring');
        $messages = $this->redirectMessages();
        $emails = $this->redirectEmails();
        (new \quizaccess_tagproctoring\task\aireview_summary())->execute();
        $this->assertSame(2, $emails->count());
        $this->assertSame(0, $messages->count());
        $this->assertGreaterThan(0, $DB->get_field(
            'quizaccess_tagproctoring_aireview',
            'summarysent',
            ['attemptid' => $attempts[0], 'source' => 'run']
        ));
    }

    /**
     * The HTML version must escape a quiz name.
     */
    public function test_summary_html_escaping(): void {
        [$course] = $this->delivery_fixture('<script>alert(1)</script>');
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $sink = $this->redirectMessages();
        (new \quizaccess_tagproctoring\task\aireview_summary())->execute();
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringNotContainsString('<script>', $messages[0]->fullmessagehtml);
        $this->assertStringContainsString('&lt;script&gt;', $messages[0]->fullmessagehtml);
    }
    /**
     * Failed analyses are counted and do not block delivery.
     */
    public function test_summary_failed(): void {
        global $DB;
        [$course, $quiz, $students, $attempts] = $this->delivery_fixture();
        $DB->set_field(
            'quizaccess_tagproctoring_aireview',
            'status',
            'failed',
            ['attemptid' => $attempts[0], 'source' => 'run']
        );
        set_config('emailrecipients', 'teacher@example.com', 'quizaccess_tagproctoring');
        $sink = $this->redirectEmails();
        (new \quizaccess_tagproctoring\task\aireview_summary())->execute();
        $this->assertSame(1, $sink->count());
        $this->assertStringContainsString('failed analyses: 1', $sink->get_messages()[0]->body);
    }

    /**
     * An open quiz remains unsent.
     */
    public function test_summary_open_quiz(): void {
        global $DB;
        [$course, $quiz, $students, $attempts] = $this->delivery_fixture();
        $DB->set_field('quiz', 'timeclose', time() + 3600, ['id' => $quiz->id]);
        set_config('emailrecipients', 'teacher@example.com', 'quizaccess_tagproctoring');
        $sink = $this->redirectEmails();
        (new \quizaccess_tagproctoring\task\aireview_summary())->execute();
        $this->assertSame(0, $sink->count());
        $this->assertEquals(0, $DB->get_field(
            'quizaccess_tagproctoring_aireview',
            'summarysent',
            ['attemptid' => $attempts[0], 'source' => 'run']
        ));
    }

    /**
     * Every attempt counts once, and an empty screen capture is not an observation.
     */
    public function test_summary_counts_each_attempt(): void {
        global $DB;
        [$course, $quiz, $students, $attempts] = $this->delivery_fixture();
        $user = $students[1];
        $row = ['quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attempts[1], 'source' => 'screenshot',
            'sourceref' => 'windowblur.jpg', 'status' => 'done', 'people' => 0, 'faces' => 0, 'objects' => '[]',
            'timecreated' => time()];
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) $row);
        $second = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 2, 'uniqueid' => 900200,
            'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished',
            'timestart' => time() - 140, 'timefinish' => time() - 120, 'timemodified' => time(),
            'timemodifiedoffline' => 0,
        ]);
        foreach (['run', 'selfie'] as $source) {
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ['quizid' => $quiz->id,
                'userid' => $user->id, 'attemptid' => $second, 'source' => $source, 'sourceref' => '',
                'status' => 'done', 'people' => 1, 'faces' => 1, 'objects' => '[]', 'timecreated' => time()]);
        }
        set_config('emailrecipients', 'teacher@example.com', 'quizaccess_tagproctoring');
        $sink = $this->redirectEmails();
        (new \quizaccess_tagproctoring\task\aireview_summary())->execute();
        $body = $sink->get_messages()[0]->body;
        $this->assertStringContainsString('Attempts analysed: 3', $body);
        $this->assertStringContainsString('2 attempt(s) without observations', $body);
    }

    /**
     * Without recipients the batch is closed so it is not retried forever.
     */
    public function test_summary_no_recipients(): void {
        global $DB;
        [$course, $quiz, $students, $attempts] = $this->delivery_fixture();
        $sink = $this->redirectMessages();
        $this->expectOutputRegex('/no recipients/');
        (new \quizaccess_tagproctoring\task\aireview_summary())->execute();
        $this->assertSame(0, $sink->count());
        $this->assertGreaterThan(0, $DB->get_field(
            'quizaccess_tagproctoring_aireview',
            'summarysent',
            ['attemptid' => $attempts[0], 'source' => 'run']
        ));
    }
}
