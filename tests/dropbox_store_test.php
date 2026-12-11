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
 * Dropbox storage tests.
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\dropbox_store;

/**
 * Dropbox storage tests.
 *
 * @covers \quizaccess_tagproctoring\local\dropbox_store
 */
final class dropbox_store_test extends \advanced_testcase {
    /**
     * Test refresh, cached token, upload and links using a fake transport.
     */
    public function test_upload_and_link(): void {
        $this->resetAfterTest();
        $calls = [];
        $transport = static function ($method, $url, $headers, $path) use (&$calls) {
            $calls[] = [$method, $url, $headers, $path === null ? null : file_get_contents($path)];
            if (str_contains($url, 'oauth2/token')) {
                return [200, json_encode(['access_token' => 'synthetic', 'expires_in' => 14400])];
            }
            return [200, json_encode(['link' => 'https://example.test/link'])];
        };
        $store = new dropbox_store('key', 'secret', 'refresh', '', $transport);
        $path = tempnam(make_request_directory(), 'test');
        file_put_contents($path, 'content');
        try {
            $this->assertTrue($store->put_file($store->object_key(42, 7, 'roomscan', 'a.webm'), $path, 'video/webm'));
            $this->assertSame('https://example.test/link', $store->presigned_url('proctoring/42/7/a'));
            $this->assertCount(3, $calls);
            $this->assertStringContainsString('grant_type=refresh_token', $calls[0][3]);
            $this->assertStringNotContainsString('secret', $calls[0][1]);
            $this->assertStringNotContainsString('client_secret', $calls[0][3]);
            $this->assertContains('Authorization: Basic ' . base64_encode('key:secret'), $calls[0][2]);
            $this->assertStringContainsString('content.dropboxapi.com/2/files/upload', $calls[1][1]);
            $this->assertStringContainsString('"path":"/proctoring/42/7/roomscan/a.webm"', implode(' ', $calls[1][2]));
            $this->assertStringContainsString('"mode":"overwrite"', implode(' ', $calls[1][2]));
        } finally {
            unlink($path);
        }
    }

    /**
     * Exercise session offsets and paginated listings without Dropbox.
     */
    public function test_sessions_and_listing(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'synthetic', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $calls = [];
        $transport = static function ($method, $url, $headers, $path) use (&$calls) {
            $calls[] = [$url, $headers, $path === null ? '' : file_get_contents($path)];
            if (str_contains($url, 'upload_session/start')) {
                return [200, '{"session_id":"session"}'];
            }
            if (str_ends_with($url, 'list_folder')) {
                return [200, '{"entries":[{".tag":"file","path_display":"/proctoring/42/a"}],"has_more":true,"cursor":"c"}'];
            }
            if (str_ends_with($url, 'list_folder/continue')) {
                return [200, '{"entries":[{".tag":"folder"},{".tag":"file","path_display":"/proctoring/42/b"}],"has_more":false}'];
            }
            return [200, '{}'];
        };
        $store = new dropbox_store('key', 'secret', 'refresh', '', $transport);
        $path = tempnam(make_request_directory(), 'test');
        file_put_contents($path, 'abcdefghij');
        dropbox_store::set_test_chunk_size(4);
        try {
            $this->assertTrue($store->put_file('proctoring/42/a', $path, 'video/webm'));
            $this->assertCount(3, $calls);
            $this->assertStringContainsString('"offset":4', implode(' ', $calls[1][1]));
            $this->assertStringContainsString('"offset":8', implode(' ', $calls[2][1]));
            $this->assertStringContainsString('"path":"/proctoring/42/a"', implode(' ', $calls[2][1]));
            $this->assertStringContainsString('"mode":"overwrite"', implode(' ', $calls[2][1]));
            $this->assertSame(['proctoring/42/a', 'proctoring/42/b'], $store->list_keys('proctoring/42/'));
            $this->assertSame(2, $store->delete_prefix('proctoring/42/'));
            $this->assertTrue($store->delete('proctoring/42/a'));
        } finally {
            dropbox_store::set_test_chunk_size(null);
            unlink($path);
        }
    }

    /**
     * Test a rejected token is refreshed only once per request.
     */
    public function test_expired_token_retry_is_bounded(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'old', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $uploads = 0;
        $refreshes = 0;
        $fail = false;
        $transport = static function ($method, $url) use (&$uploads, &$refreshes, &$fail) {
            if (str_contains($url, 'oauth2/token')) {
                $refreshes++;
                return [200, '{"access_token":"new","expires_in":3600}'];
            }
            $uploads++;
            return (!$fail && $uploads === 2) ? [200, '{}'] : [401, '{"error_summary":"expired_access_token/"}'];
        };
        $store = new dropbox_store('key', 'secret', 'refresh', '', $transport);
        $path = tempnam(make_request_directory(), 'test');
        file_put_contents($path, 'data');
        try {
            $this->assertTrue($store->put_file('a', $path, 'text/plain'));
            $this->assertSame(2, $uploads);
            $this->assertSame(1, $refreshes);
            $fail = true;
            $this->assertFalse($store->put_file('a', $path, 'text/plain'));
            $this->assertDebuggingCalled();
            $this->assertSame(4, $uploads);
            $this->assertSame(2, $refreshes);
        } finally {
            unlink($path);
        }
    }

    /**
     * Test failed token refresh returns safe results.
     */
    public function test_refresh_failure(): void {
        $this->resetAfterTest();
        $store = new dropbox_store('key', 'secret', 'refresh', '', static fn() => [400, '{"error":"invalid_grant"}']);
        $path = tempnam(make_request_directory(), 'test');
        try {
            $this->assertFalse($store->put_file('a', $path, 'text/plain'));
            $this->assertDebuggingCalled();
            $this->assertSame([], $store->list_keys('a'));
            $this->assertDebuggingCalled();
        } finally {
            unlink($path);
        }
    }

    /**
     * Test failed and missing Dropbox objects.
     */
    public function test_failure_results(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'cached', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $response = [409, '{"error_summary":"path_lookup/not_found/"}'];
        $store = new dropbox_store('key', 'secret', 'refresh', '', static function () use (&$response) {
            return $response;
        });
        $this->assertTrue($store->delete('missing'));
        $this->assertSame([], $store->list_keys('missing'));
        $this->assertSame(0, $store->delete_prefix('missing'));
        $this->assertSame('', $store->presigned_url('missing'));
        $response = [500, '{}'];
        $this->assertFalse($store->delete('failed'));
        $this->assertDebuggingCalled();
        $this->assertSame(0, $store->delete_prefix('failed'));
        $this->assertDebuggingCalledCount(2);
        $response = [200, 'invalid'];
        $this->assertSame([], $store->list_keys('invalid'));
        $this->assertDebuggingCalled();
    }

    /**
     * Test deletion counts only after the folder deletion succeeds.
     */
    public function test_delete_prefix_count(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'cached', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $status = 200;
        $store = new dropbox_store('key', 'secret', 'refresh', '', static function ($method, $url) use (&$status) {
            if (str_ends_with($url, 'list_folder')) {
                return [200, json_encode(['entries' => [
                    ['.tag' => 'file', 'path_display' => '/a'], ['.tag' => 'file', 'path_display' => '/b'],
                ], 'has_more' => false])];
            }
            return [$status, '{}'];
        });
        $this->assertSame(2, $store->delete_prefix('folder'));
        $status = 500;
        $this->assertSame(0, $store->delete_prefix('folder'));
        $this->assertDebuggingCalled();
    }

    /**
     * A successful folder deletion has an unknown count when listing fails.
     */
    public function test_delete_prefix_unknown_count(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'cached', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $store = new dropbox_store('key', 'secret', 'refresh', '', static function ($method, $url) {
            return str_ends_with($url, 'list_folder') ? [500, '{}'] : [200, '{}'];
        });
        $this->assertSame(-1, $store->delete_prefix('folder'));
        $this->assertDebuggingCalled();
    }

    /**
     * Test a session with exactly two chunks.
     */
    public function test_two_chunk_upload(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'cached', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $calls = [];
        $store = new dropbox_store('key', 'secret', 'refresh', '', static function ($method, $url, $headers) use (&$calls) {
            $calls[] = [$url, implode(' ', $headers)];
            return [200, str_ends_with($url, '/start') ? '{"session_id":"session"}' : '{}'];
        });
        $path = tempnam(make_request_directory(), 'test');
        file_put_contents($path, 'abcdefgh');
        dropbox_store::set_test_chunk_size(4);
        try {
            $this->assertTrue($store->put_file('folder/file', $path, 'text/plain'));
            $this->assertCount(2, $calls);
            $this->assertStringEndsWith('/finish', $calls[1][0]);
            $this->assertStringContainsString('"offset":4', $calls[1][1]);
            $this->assertStringContainsString('"path":"/folder/file"', $calls[1][1]);
            $this->assertStringContainsString('"mode":"overwrite"', $calls[1][1]);
        } finally {
            dropbox_store::set_test_chunk_size(null);
            unlink($path);
        }
    }

    /**
     * Test connection checks on success and failed upload.
     */
    public function test_check_results(): void {
        $this->resetAfterTest();
        set_config('dropbox_access_token', 'cached', 'quizaccess_tagproctoring');
        set_config('dropbox_access_expires', time() + 3600, 'quizaccess_tagproctoring');
        $fail = false;
        $store = new dropbox_store('key', 'secret', 'refresh', '', static function ($method, $url) use (&$fail) {
            if (str_ends_with($url, 'get_current_account')) {
                return [200, '{"name":{"display_name":"Test Account"}}'];
            }
            if ($fail && str_ends_with($url, 'files/upload')) {
                return [507, '{"error_summary":"insufficient_space/"}'];
            }
            return [200, '{}'];
        });
        $steps = $store->check();
        $this->assertSame('Test Account', $steps[0]['message']);
        $this->assertSame([true, true, true, true], array_column($steps, 'ok'));
        $fail = true;
        $steps = $store->check();
        $this->assertDebuggingCalled();
        $this->assertFalse($steps[1]['ok']);
        $this->assertSame('insufficient_space/', $steps[1]['message']);
        $this->assertNull($steps[2]['ok']);
    }

    /**
     * Test backend selection and missing credentials.
     */
    public function test_from_config_and_missing_settings(): void {
        $this->resetAfterTest();
        $plugin = 'quizaccess_tagproctoring';
        set_config('storage_backend', 'dropbox', $plugin);
        foreach (dropbox_store::REQUIRED_SETTINGS as $name) {
            set_config($name, 'synthetic', $plugin);
        }
        $this->assertInstanceOf(dropbox_store::class, dropbox_store::from_config());
        unset_config('dropbox_refresh_token', $plugin);
        $this->assertNull(dropbox_store::from_config());
        $this->assertContains('dropbox_refresh_token', dropbox_store::missing_settings());
        set_config('dropbox_refresh_token', 'synthetic', $plugin);
        set_config('storage_backend', 's3', $plugin);
        $this->assertNull(dropbox_store::from_config());
    }
}
