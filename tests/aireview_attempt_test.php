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

use quizaccess_tagproctoring\local\aireview_client;
use quizaccess_tagproctoring\task\aireview_attempt;

/**
 * Tests background processing of attempt evidence.
 * @covers \quizaccess_tagproctoring\task\aireview_attempt
 */
final class aireview_attempt_test extends \advanced_testcase {
    /**
     * The image budget reserves room for exam screenshots.
     *
     * @covers \quizaccess_tagproctoring\task\aireview_attempt::select_items
     * @covers \quizaccess_tagproctoring\task\aireview_attempt::frame_timestamp
     */
    public function test_image_budget_and_timestamps(): void {
        $identity = ['selfie', 'idphoto'];
        $frames = array_fill(0, 30, 'scanframe');
        $shots = array_map(static fn($n) => 'shot' . $n, range(1, 15));
        $items = aireview_attempt::select_items($identity, $frames, $shots, 20);
        $this->assertCount(20, $items);
        $this->assertSame(10, count(array_filter($items, static fn($v) => $v === 'scanframe')));
        $this->assertSame(8, count(array_filter($items, static fn($v) => str_starts_with($v, 'shot'))));
        $this->assertSame('shot1', $items[12]);
        $this->assertSame('shot15', $items[19]);
        // A long scan: the frames cover it from the first to the last one.
        $items = aireview_attempt::select_items([], range(0, 59), [], 20);
        $this->assertCount(10, $items);
        $this->assertSame(0, $items[0]);
        $this->assertSame(59, $items[9]);
        $this->assertSame($items, array_values(array_unique($items)));
        // A short scan sends every frame once.
        $this->assertSame([0, 1, 2], aireview_attempt::select_items([], [0, 1, 2], [], 20));
        $this->assertSame(0, aireview_attempt::frame_timestamp(0));
        $this->assertSame(4, aireview_attempt::frame_timestamp(2));
    }

    /**
     * A failed image does not stop other images; retries do not duplicate rows and the limit applies.
     */
    public function test_review_attempt(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900043, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid, 'timecreated' => time(),
            'filename' => 'not-read.webm', 'selfie_filename' => 'selfie.jpg',
        ]);
        $context = \context_module::instance($quiz->cmid);
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        foreach ([['selfie', 'selfie.jpg'], ['screenshots', 'one.jpg'], ['screenshots', 'two.jpg']] as [$area, $name]) {
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id, 'component' => 'quizaccess_tagproctoring', 'filearea' => $area,
                'itemid' => $user->id, 'filepath' => '/', 'filename' => $name,
            ], $jpeg);
            if ($area === 'screenshots') {
                $DB->insert_record('quizaccess_tagproctoring_screenshots', (object) [
                    'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
                    'timecreated' => time(), 'filename' => $name,
                ]);
            }
        }
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
        $calls = 0;
        aireview_client::set_test_transport(function () use (&$calls, $attemptid, $DB) {
            $this->assertEquals('running', $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'status',
                ['attemptid' => $attemptid, 'source' => 'run']
            ));
            $calls++;
            if ($calls <= 2) {
                return [500, ''];
            }
            return [200, json_encode(['response' => json_encode([
                'people' => 1, 'faces' => 1, 'objects' => [], 'face_turned' => false, 'note' => '',
            ])])];
        });
        try {
            $task = new aireview_attempt();
            $task->set_custom_data(['attemptid' => $attemptid]);
            $task->execute();
            $this->assertEquals(1, $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'faces',
                ['attemptid' => $attemptid, 'status' => 'done', 'source' => 'screenshot'],
                IGNORE_MULTIPLE
            ));
            $this->assertEquals('done', $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'status',
                ['attemptid' => $attemptid, 'source' => 'run']
            ));
            $error = $DB->get_record('quizaccess_tagproctoring_aireview', ['status' => 'error'], '*', MUST_EXIST);
            $this->assertSame('http_500', $error->note);
            $this->assertSame(2, $DB->count_records_select(
                'quizaccess_tagproctoring_aireview',
                "status = :status AND source <> :source",
                ['status' => 'done', 'source' => 'run']
            ));
            set_config('aireview_maxframes', 2, 'quizaccess_tagproctoring');
            $task->execute();
            $this->assertSame(3, $DB->count_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid]));
            $this->assertSame(2, $DB->count_records_select(
                'quizaccess_tagproctoring_aireview',
                "status = :status AND source <> :source",
                ['status' => 'done', 'source' => 'run']
            ));
            // The service is down when a teacher runs it again: what was found before stays.
            $before = $DB->get_fieldset_select('quizaccess_tagproctoring_aireview', 'id', 'attemptid = ?', [$attemptid]);
            aireview_client::set_test_transport(static fn() => [500, '']);
            $task->execute();
            $after = $DB->get_fieldset_select('quizaccess_tagproctoring_aireview', 'id', 'attemptid = ?', [$attemptid]);
            $this->assertEqualsCanonicalizing($before, $after);
            $this->assertSame('failed', $DB->get_field(
                'quizaccess_tagproctoring_aireview',
                'status',
                ['attemptid' => $attemptid, 'source' => 'run']
            ));
        } finally {
            aireview_client::set_test_transport(null);
        }
    }

    /**
     * ID image bytes reach only a local service.
     */
    public function test_idphoto_external_and_local(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900045, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid, 'timecreated' => time(),
            'filename' => '', 'selfie_filename' => 'selfie.jpg', 'idphoto_filename' => 'id.jpg',
        ]);
        $context = \context_module::instance($quiz->cmid);
        foreach (['selfie' => 'SELFIE-SYNTHETIC', 'idphoto' => 'ID-SYNTHETIC'] as $area => $bytes) {
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id, 'component' => 'quizaccess_tagproctoring', 'filearea' => $area,
                'itemid' => $user->id, 'filepath' => '/', 'filename' => $area === 'selfie' ? 'selfie.jpg' : 'id.jpg',
            ], $bytes);
        }
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_external_ack', 1, 'quizaccess_tagproctoring');
        $sent = [];
        aireview_client::set_test_transport(static function ($method, $url, $headers, $body) use (&$sent) {
            $sent[] = $body;
            return [200, json_encode(['response' => json_encode([
                'people' => 0, 'faces' => 0, 'objects' => [], 'face_turned' => false, 'note' => '',
            ])])];
        });
        try {
            $task = new aireview_attempt();
            $task->set_custom_data(['attemptid' => $attemptid]);
            foreach (['https://example.com' => false, 'http://127.0.0.1:11434' => true] as $endpoint => $expectid) {
                set_config('aireview_endpoint', $endpoint, 'quizaccess_tagproctoring');
                $sent = [];
                $task->execute();
                $payload = implode('', $sent);
                $this->assertStringContainsString(base64_encode('SELFIE-SYNTHETIC'), $payload);
                $this->assertSame($expectid, str_contains($payload, base64_encode('ID-SYNTHETIC')));
                $this->assertSame((int) $expectid, $DB->count_records('quizaccess_tagproctoring_aireview', [
                    'attemptid' => $attemptid, 'source' => 'idphoto',
                ]));
            }
        } finally {
            aireview_client::set_test_transport(null);
        }
    }

    /**
     * A task queued before AI review was turned off closes its marker and does not throw (no retries).
     *
     * @covers \quizaccess_tagproctoring\task\aireview_attempt
     */
    public function test_disabled_after_queueing_closes_marker(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $user = $this->getDataGenerator()->create_user();
        $attemptid = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id, 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => 900044, 'layout' => '',
            'currentpage' => 0, 'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
            'timemodified' => time(), 'timemodifiedoffline' => 0,
        ]);
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
            'quizid' => $quiz->id, 'userid' => $user->id, 'attemptid' => $attemptid,
            'source' => 'run', 'sourceref' => '', 'status' => 'queued', 'timecreated' => time(),
        ]);
        set_config('aireview_enabled', 0, 'quizaccess_tagproctoring');
        $task = new aireview_attempt();
        $task->set_custom_data(['attemptid' => $attemptid]);
        $task->execute();
        $this->assertSame('failed', $DB->get_field(
            'quizaccess_tagproctoring_aireview',
            'status',
            ['attemptid' => $attemptid, 'source' => 'run']
        ));
        $this->assertSame(1, $DB->count_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid]));
    }
}
