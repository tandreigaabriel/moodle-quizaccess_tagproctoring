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

/**
 * Client requests and validation.
 * @covers \quizaccess_tagproctoring\local\aireview_client
 */
final class aireview_client_test extends \advanced_testcase {
    /**
     * Test request formats and fenced JSON.
     */
    public function test_requests(): void {
        $answer = ['people' => 1, 'faces' => 1, 'objects' => ['phone'], 'face_turned' => false, 'note' => 'ok'];
        foreach (['ollama', 'openai'] as $api) {
            foreach (['', 'synthetic-key'] as $key) {
                $calls = [];
                aireview_client::set_test_transport(static function ($method, $url, $headers, $body) use (&$calls, $api, $answer) {
                    $calls[] = [$method, $url, $headers, json_decode($body, true)];
                    $text = str_repeat(chr(96), 3) . "json\n" . json_encode($answer) . "\n" . str_repeat(chr(96), 3);
                    return [200, json_encode($api === 'ollama' ? ['response' => $text] :
                        ['choices' => [['message' => ['content' => $text]]]])];
                });
                $client = new aireview_client(['api' => $api, 'endpoint' => 'http://localhost', 'model' => 'model',
                    'apikey' => $key, 'timeout' => 30]);
                $this->assertSame($answer, $client->analyse('jpeg'));
                [$method, $url, $headers, $body] = $calls[0];
                $this->assertSame('POST', $method);
                $this->assertSame('http://localhost' . ($api === 'ollama' ? '/api/generate' : '/v1/chat/completions'), $url);
                $this->assertSame($key !== '', in_array('Authorization: Bearer ' . $key, $headers, true));
                if ($api === 'ollama') {
                    $this->assertArrayNotHasKey('format', $body);
                    $this->assertSame([base64_encode('jpeg')], $body['images']);
                    $this->assertSame(0, $body['options']['temperature']);
                } else {
                    $this->assertSame(
                        'data:image/jpeg;base64,' . base64_encode('jpeg'),
                        $body['messages'][0]['content'][1]['image_url']['url']
                    );
                }
            }
        }
        aireview_client::set_test_transport(null);
    }

    /**
     * Test explicit object answers and endpoint handling.
     */
    public function test_explicit_objects_and_endpoints(): void {
        $answer = ['people' => 0, 'faces' => 0, 'phone' => true, 'book' => false, 'paper' => false,
            'laptop' => false, 'tablet' => false, 'earphones' => false, 'face_turned' => false, 'note' => ''];
        foreach (
            ['https://example.test/v1beta/openai' => 'https://example.test/v1beta/openai/chat/completions',
            'https://example.test/v1/' => 'https://example.test/v1/chat/completions',
            'https://example.test' => 'https://example.test/v1/chat/completions',
            'https://example.test/chat/completions' => 'https://example.test/chat/completions'] as $endpoint => $expected
        ) {
            $sent = '';
            aireview_client::set_test_transport(static function ($method, $url) use (&$sent, $answer) {
                $sent = $url;
                return [200, json_encode(['choices' => [['message' => ['content' => json_encode($answer)]]]])];
            });
            $client = new aireview_client(['api' => 'openai', 'endpoint' => $endpoint, 'model' => 'model',
                'apikey' => '', 'timeout' => 30]);
            $this->assertSame(['phone'], $client->analyse('image')['objects']);
            $this->assertSame($expected, $sent);
        }
        aireview_client::set_test_transport(null);
    }

    /**
     * Invalid results retry once and never leak credentials.
     */
    public function test_invalid_result_retries(): void {
        foreach (
            ['invalid', json_encode(['people' => -1, 'faces' => 1, 'objects' => ['phone'],
                'face_turned' => false, 'note' => ''])] as $bad
        ) {
            $calls = 0;
            aireview_client::set_test_transport(static function () use (&$calls, $bad) {
                $calls++;
                return [200, json_encode(['response' => $bad])];
            });
            $client = new aireview_client(['api' => 'ollama', 'endpoint' => 'http://localhost', 'model' => 'model',
                'apikey' => 'synthetic-secret', 'timeout' => 30]);
            try {
                $client->analyse('jpeg');
                $this->fail('Expected an exception');
            } catch (\RuntimeException $e) {
                $this->assertStringNotContainsString('synthetic-secret', $e->getMessage());
                $this->assertSame(2, $calls);
            }
        }
        aireview_client::set_test_transport(null);
    }

    /**
     * Object synonyms map to the allowed list; unknown objects become "other".
     */
    public function test_object_synonyms(): void {
        $answer = ['people' => 1, 'faces' => 1, 'objects' => ['Cell Phone', 'headphones', 'monitor', 'phone'],
            'face_turned' => true, 'note' => 'x'];
        aireview_client::set_test_transport(static function () use ($answer) {
            return [200, json_encode(['response' => 'Here: ' . json_encode($answer)])];
        });
        $client = new aireview_client(['api' => 'ollama', 'endpoint' => 'http://localhost', 'model' => 'model',
            'apikey' => '', 'timeout' => 30]);
        $this->assertSame(['phone', 'earphones', 'other'], $client->analyse('jpeg')['objects']);
        aireview_client::set_test_transport(null);
    }
    /**
     * Error reasons are short and do not expose credentials.
     * @covers \quizaccess_tagproctoring\local\aireview_client::analyse
     */
    public function test_error_reasons(): void {
        foreach ([[0, '', 'blocked'], [0, '', 'timeout'], [500, 'synthetic-secret', null], [200, '{}', null]] as $response) {
            aireview_client::set_test_transport(static fn() => $response);
            $client = new aireview_client(['api' => 'ollama', 'endpoint' => 'http://localhost', 'model' => 'model',
                'apikey' => 'synthetic-secret', 'timeout' => 30]);
            try {
                $client->analyse('jpeg');
                $this->fail('Expected an exception');
            } catch (\RuntimeException $e) {
                $expected = $response[2] ?? ($response[0] === 500 ? 'http_500' : 'invalid_response');
                $this->assertSame($expected, $e->getMessage());
            } finally {
                aireview_client::set_test_transport(null);
            }
        }
    }

    /**
     * Busy (503) and rate-limited (429) services are retried up to three times.
     * @covers \quizaccess_tagproctoring\local\aireview_client::analyse
     */
    public function test_busy_service_retries(): void {
        $good = json_encode(['people' => 0, 'faces' => 0, 'phone' => true, 'book' => false, 'paper' => false,
            'laptop' => false, 'tablet' => false, 'earphones' => false, 'face_turned' => false, 'note' => 'x']);
        $config = ['api' => 'ollama', 'endpoint' => 'http://localhost', 'model' => 'model', 'apikey' => '', 'timeout' => 30];
        $calls = 0;
        aireview_client::set_test_transport(static function () use (&$calls, $good) {
            $calls++;
            return $calls < 3 ? [503, ''] : [200, json_encode(['response' => $good])];
        });
        $this->assertSame(['phone'], (new aireview_client($config))->analyse('jpeg')['objects']);
        $this->assertSame(3, $calls);

        $calls = 0;
        aireview_client::set_test_transport(static function () use (&$calls) {
            $calls++;
            return [429, ''];
        });
        try {
            (new aireview_client($config))->analyse('jpeg');
            $this->fail('Expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('http_429', $e->getMessage());
            $this->assertSame(3, $calls);
        } finally {
            aireview_client::set_test_transport(null);
        }
    }
}
