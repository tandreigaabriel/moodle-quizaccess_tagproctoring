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
 * Earlier room scans are kept when a new scan replaces them.
 *
 * @covers \quizaccess_tagproctoring\local\scan_record
 */
final class earlier_scans_test extends \advanced_testcase {
    /**
     * A new room scan keeps the replaced one (row + attempt + AI result) and nothing is lost.
     */
    public function test_replaced_roomscan_is_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $quizid = 501;
        $userid = 7;

        // No current scan: nothing to keep.
        $this->assertFalse(local\scan_record::keep_earlier_roomscan($quizid, $userid));

        // First scan (flagged, used for attempt 33).
        local\scan_record::upsert($quizid, $userid, ['filename' => 'roomscan_501_7_1000.webm', 'timecreated' => 1000,
            'scan_objects' => '{"cell phone":5}', 'scan_suspicious' => 1, 'attemptid' => 33,
            'scan_parts' => '{"room":0,"desk":15,"under":23}']);
        $this->assertTrue(local\scan_record::keep_earlier_roomscan($quizid, $userid));
        $this->assertFalse(local\scan_record::keep_earlier_roomscan($quizid, $userid));
        $this->assertCount(1, self::earlier($quizid, $userid));
        local\scan_record::upsert($quizid, $userid, ['filename' => 'roomscan_501_7_2000.webm', 'timecreated' => 2000,
            'scan_objects' => '', 'scan_suspicious' => 0, 'attemptid' => 0]);

        // Second scan replaced by a third.
        $this->assertTrue(local\scan_record::keep_earlier_roomscan($quizid, $userid));
        local\scan_record::upsert($quizid, $userid, ['filename' => 'roomscan_501_7_3000.webm', 'timecreated' => 3000]);

        $earlier = self::earlier($quizid, $userid);
        $this->assertCount(2, $earlier);
        $this->assertSame('roomscan_501_7_1000.webm', $earlier[0]->filename);
        $this->assertEquals(1, $earlier[0]->scan_suspicious);
        $this->assertEquals(33, $earlier[0]->attemptid);
        $this->assertSame('{"cell phone":5}', $earlier[0]->scan_objects);
        $this->assertSame('{"room":0,"desk":15,"under":23}', $earlier[0]->scan_parts);
        $this->assertSame('roomscan_501_7_2000.webm', $earlier[1]->filename);
        $this->assertEquals(0, $earlier[1]->attemptid);
        $this->assertGreaterThan(0, $earlier[1]->timereplaced);

        // The current scan is the newest one; only one current row per student and quiz.
        $current = $DB->get_field('quizaccess_tagproctoring_scan', 'filename', ['quizid' => $quizid, 'userid' => $userid]);
        $this->assertSame('roomscan_501_7_3000.webm', $current);
        $this->assertSame([], self::earlier($quizid, 8));
    }

    /**
     * A practice exam placeholder is not a video, so it is never kept as an earlier scan.
     */
    public function test_practice_placeholder_not_kept(): void {
        $this->resetAfterTest();
        local\scan_record::upsert(502, 7, ['filename' => local\scan_record::PRACTICE_FILENAME]);
        $this->assertFalse(local\scan_record::keep_earlier_roomscan(502, 7));
        $this->assertSame([], self::earlier(502, 7));
    }

    /**
     * Earlier room scans of a student on a quiz, oldest first.
     *
     * @param int $quizid Quiz id.
     * @param int $userid Student id.
     * @return \stdClass[]
     */
    private static function earlier(int $quizid, int $userid): array {
        global $DB;
        return array_values($DB->get_records(
            'quizaccess_tagproctoring_scanhist',
            ['quizid' => $quizid, 'userid' => $userid],
            'timecreated ASC, id ASC'
        ));
    }

    /**
     * Validate browser timestamps and ignore unknown or invalid entries.
     */
    public function test_scan_parts_are_cleaned_and_decoded(): void {
        $this->assertNull(scan_record::clean_scan_parts('invalid'));
        $this->assertNull(scan_record::clean_scan_parts('{"other":1}'));
        $clean = scan_record::clean_scan_parts('{"room":-2,"desk":12.34,"under":4000,"other":9}');
        $this->assertEquals(['room' => 0, 'desk' => 12.3, 'under' => 3600], scan_record::scan_parts($clean));
        $this->assertSame([], scan_record::scan_parts('invalid'));
    }
}
