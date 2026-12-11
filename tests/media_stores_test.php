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

use quizaccess_tagproctoring\local\media_stores;
use quizaccess_tagproctoring\local\dropbox_store;
use quizaccess_tagproctoring\local\s3_store;

/**
 * Tests for media storage selection.
 *
 * @covers \quizaccess_tagproctoring\local\media_stores
 */
final class media_stores_test extends \advanced_testcase {
    /**
     * Test selection, incomplete configuration, and the injected store.
     */
    public function test_selection_and_injection(): void {
        $this->resetAfterTest();
        $plg = 'quizaccess_tagproctoring';
        unset_config('storage_backend', $plg);
        $this->assertSame('moodle', media_stores::backend());
        $this->assertNull(media_stores::from_config());
        set_config('storage_backend', 'unknown', $plg);
        $this->assertSame('moodle', media_stores::backend());
        set_config('storage_backend', 's3', $plg);
        foreach (s3_store::REQUIRED_SETTINGS as $name) {
            unset_config($name, $plg);
        }
        $this->assertNull(media_stores::from_config());
        foreach (s3_store::REQUIRED_SETTINGS as $name) {
            set_config($name, 'example', $plg);
        }
        $this->assertInstanceOf(s3_store::class, media_stores::from_config());
        set_config('storage_backend', 'dropbox', $plg);
        $this->assertNull(media_stores::from_config());
        foreach (dropbox_store::REQUIRED_SETTINGS as $name) {
            set_config($name, 'example', $plg);
        }
        $this->assertInstanceOf(dropbox_store::class, media_stores::from_config());
        unset_config('dropbox_appkey', $plg);
        $store = new s3_store('https://example.test', 'region', 'bucket', 'key', 'secret');
        try {
            media_stores::set_test_store($store);
            $this->assertSame($store, media_stores::from_config());
        } finally {
            media_stores::set_test_store(null);
        }
        $this->assertNull(media_stores::from_config());
    }
}
