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
 * Dropbox OAuth tests.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\dropbox_oauth;
use quizaccess_tagproctoring\local\dropbox_store;

/**
 * Tests for OAuth.
 *
 * @covers \quizaccess_tagproctoring\local\dropbox_oauth
 * @covers \quizaccess_tagproctoring\local\dropbox_store
 */
final class dropbox_oauth_test extends \advanced_testcase {
    /**
     * Test authorization exchange using a fake transport.
     */
    public function test_exchange(): void {
        $this->resetAfterTest();
        set_config('dropbox_appkey', 'examplekey', 'quizaccess_tagproctoring');
        set_config('dropbox_appsecret', 'examplesecret', 'quizaccess_tagproctoring');
        $transport = function ($method, $url, $headers, $path) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.dropboxapi.com/oauth2/token', $url);
            parse_str(file_get_contents($path), $params);
            $this->assertSame('authorization_code', $params['grant_type']);
            $this->assertSame('examplecode', $params['code']);
            // Moodle's curl::put() adds anonymous Basic auth unless an Authorization header is set, and Dropbox
            // rejects a request that also carries client_secret, so credentials must travel only in the header.
            $this->assertArrayNotHasKey('client_secret', $params);
            $this->assertContains('Authorization: Basic ' . base64_encode('examplekey:examplesecret'), $headers);
            return [200, json_encode(['refresh_token' => 'exampletoken'])];
        };
        $this->assertTrue(dropbox_store::exchange_code('examplecode', 'http://localhost/callback', $transport));
        $this->assertSame('exampletoken', get_config('quizaccess_tagproctoring', 'dropbox_refresh_token'));
    }

    /**
     * A valid state is accepted once only.
     */
    public function test_state_is_consumed(): void {
        global $SESSION;
        $this->resetAfterTest();
        $SESSION->quizaccess_tagproctoring_dropbox_state = 'valid-state';
        $this->assertSame('examplecode', dropbox_oauth::handle_callback([
            'state' => 'valid-state', 'code' => 'examplecode',
        ]));
        $this->expectException(\moodle_exception::class);
        dropbox_oauth::handle_callback(['state' => 'valid-state']);
    }

    /**
     * A missing state is rejected even if none is stored.
     */
    public function test_missing_state(): void {
        global $SESSION;
        $this->resetAfterTest();
        unset($SESSION->quizaccess_tagproctoring_dropbox_state);
        $this->expectException(\moodle_exception::class);
        dropbox_oauth::handle_callback([]);
    }

    /**
     * Reject a callback with an invalid state.
     */
    public function test_invalid_state(): void {
        $this->resetAfterTest();
        global $SESSION;
        $SESSION->quizaccess_tagproctoring_dropbox_state = 'valid-state';
        $this->expectException(\moodle_exception::class);
        dropbox_oauth::handle_callback(['state' => 'incorrect', 'code' => 'examplecode']);
    }
}
