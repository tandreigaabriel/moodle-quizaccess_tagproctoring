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
 * Room scan voice files (build 2026121220): every file the page plays is in the plugin and is a small MP3.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 Andrei Toma <https://www.tandreig.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

/**
 * Tests for the room scan voice files.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 Andrei Toma <https://www.tandreig.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class voice_files_test extends \basic_testcase {
    /**
     * The six files named in amd/src/recorder.js (VOICE_FILES) exist, are MP3 and are small enough to download fast.
     */
    public function test_voice_files_exist(): void {
        global $CFG;
        $dir = $CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/sounds/';
        $js = file_get_contents($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/amd/src/recorder.js');
        $this->assertMatchesRegularExpression('/var VOICE_FILES = \{[^}]+\}/', $js);
        preg_match('/var VOICE_FILES = \{([^}]+)\}/', $js, $m);
        preg_match_all("/'([a-z0-9]+)'/", $m[1], $names);
        $this->assertCount(6, $names[1]);
        foreach ($names[1] as $name) {
            $file = $dir . $name . '.mp3';
            $this->assertFileExists($file);
            $size = filesize($file);
            $this->assertGreaterThan(5000, $size, $name);
            $this->assertLessThan(500000, $size, $name);
            $head = file_get_contents($file, false, null, 0, 3);
            $ismp3 = $head === 'ID3' || (ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0);
            $this->assertTrue($ismp3, $name . ' is not an MP3 file');
        }
    }
}
