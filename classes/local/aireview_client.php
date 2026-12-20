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
 * Vision model client.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Client for Ollama and OpenAI-compatible vision APIs.
 */
class aireview_client {
    /** @var callable|null Test-only HTTP transport. */
    private static $testtransport = null;
    /** @var array Client configuration. */
    private array $config;

    /**
     * Create a client.
     *
     * @param array $config Configuration returned by the config helper.
     */
    public function __construct(array $config) {
        $this->config = $config;
    }

    /**
     * Set a PHPUnit-only transport.
     * @param callable|null $transport Replacement transport.
     */
    public static function set_test_transport(?callable $transport): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test transport is only available in PHPUnit');
        }
        self::$testtransport = $transport;
    }

    /**
     * Analyse one JPEG image.
     * @param string $jpegbytes Image bytes.
     * @param string $mimetype Image MIME type.
     * @return array Structured suggestions.
     */
    public function analyse(string $jpegbytes, string $mimetype = 'image/jpeg'): array {
        // Prompt tested with gemma4:12b on real room scans (11.12.2026).
        $prompt = 'Inspect this image. Return only JSON: {"people": integer, "faces": integer, '
            . '"phone": boolean, "book": boolean, "paper": boolean, "laptop": boolean, '
            . '"tablet": boolean, "earphones": boolean, "face_turned": boolean, "note": "short"}. '
            . 'Count visible people and faces separately. For each object answer true or false explicitly.';
        $image = base64_encode($jpegbytes);
        $openai = $this->config['api'] === 'openai';
        $endpoint = rtrim($this->config['endpoint'], '/');
        if (!$openai) {
            $url = $endpoint . '/api/generate';
        } else if (str_ends_with($endpoint, '/chat/completions')) {
            $url = $endpoint;
        } else if (preg_match('~/(?:v1|v1beta/openai|openai)$~', $endpoint)) {
            $url = $endpoint . '/chat/completions';
        } else {
            $url = $endpoint . '/v1/chat/completions';
        }
        $body = $openai ? [
            'model' => $this->config['model'], 'temperature' => 0,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => $prompt],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mimetype . ';base64,' . $image]],
            ]]],
        ] : [
            'model' => $this->config['model'], 'prompt' => $prompt, 'images' => [$image],
            'stream' => false, 'options' => ['temperature' => 0],
        ];
        $headers = ['Content-Type: application/json'];
        if ($this->config['apikey'] !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->config['apikey'];
        }
        $reason = 'invalid_response';
        // Busy or rate-limited services (HTTP 429/503) get a third attempt after a short pause.
        $maxattempts = 2;
        for ($attempt = 0; $attempt < $maxattempts; $attempt++) {
            if ($attempt > 0 && in_array($reason, ['http_429', 'http_503'], true)) {
                $this->pause(2 * $attempt);
            }
            try {
                [$status, $response, $transporterror] = array_pad(
                    $this->request($url, $headers, json_encode($body)),
                    3,
                    null
                );
                if ($status === 0) {
                    $reason = in_array($transporterror, ['blocked', 'timeout'], true) ? $transporterror : 'invalid_response';
                } else if ($status < 200 || $status >= 300) {
                    $reason = 'http_' . (int) $status;
                    if ($status === 429 || $status === 503) {
                        $maxattempts = 3;
                    }
                } else {
                    $reason = 'invalid_response';
                }
                $outer = json_decode($response, true);
                $content = $openai ? ($outer['choices'][0]['message']['content'] ?? null) : ($outer['response'] ?? null);
                if ($status >= 200 && $status < 300 && is_string($content)) {
                    $start = strpos($content, '{');
                    if ($start !== false) {
                        $result = $this->parse_result(substr($content, $start));
                        if ($result !== null) {
                            return $result;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Do not expose transport errors: they can contain credentials or response bodies.
                continue;
            }
        }
        throw new \RuntimeException($reason);
    }

    /**
     * Validate the first JSON object in model output.
     * @param string $text Text beginning with an opening brace.
     * @return array|null Validated result.
     */
    private function parse_result(string $text): ?array {
        // Locate the end of the first complete JSON object, respecting quoted braces.
        $depth = 0;
        $quoted = false;
        $escaped = false;
        for ($i = 0; $i < strlen($text); $i++) {
            $char = $text[$i];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } else if ($char === '\\') {
                    $escaped = true;
                } else if ($char === '"') {
                    $quoted = false;
                }
            } else if ($char === '"') {
                $quoted = true;
            } else if ($char === '{') {
                $depth++;
            } else if ($char === '}' && --$depth === 0) {
                $data = json_decode(substr($text, 0, $i + 1), true);
                if (
                    !is_array($data) || !isset(
                        $data['people'],
                        $data['faces'],
                        $data['face_turned'],
                        $data['note']
                    ) || !is_int($data['people']) || $data['people'] < 0 ||
                        !is_int($data['faces']) || $data['faces'] < 0 || !is_bool($data['face_turned']) || !is_string($data['note'])
                ) {
                    return null;
                }
                if (!array_key_exists('objects', $data)) {
                    $data['objects'] = [];
                    foreach (['phone', 'book', 'paper', 'laptop', 'tablet', 'earphones'] as $name) {
                        if (!isset($data[$name]) || !is_bool($data[$name])) {
                            return null;
                        }
                        if ($data[$name]) {
                            $data['objects'][] = $name;
                        }
                    }
                }
                if (!is_array($data['objects']) || !array_is_list($data['objects'])) {
                    return null;
                }
                // Models sometimes use other names ("cell phone"); map known synonyms, anything else is "other".
                $allowed = ['phone', 'book', 'laptop', 'tablet', 'paper', 'earphones', 'other'];
                $aliases = ['cell phone' => 'phone', 'cell_phone' => 'phone', 'mobile phone' => 'phone',
                    'smartphone' => 'phone', 'headphones' => 'earphones', 'notebook' => 'book', 'papers' => 'paper'];
                $objects = [];
                foreach ($data['objects'] as $object) {
                    if (!is_string($object)) {
                        return null;
                    }
                    $object = strtolower(trim($object));
                    $object = $aliases[$object] ?? $object;
                    $objects[] = in_array($object, $allowed, true) ? $object : 'other';
                }
                $data['objects'] = array_values(array_unique($objects));
                return array_intersect_key($data, array_flip(['people', 'faces', 'objects', 'face_turned', 'note']));
            }
        }
        return null;
    }

    /**
     * Wait before retrying a busy service; no wait with the PHPUnit transport.
     * @param int $seconds Seconds to wait.
     */
    private function pause(int $seconds): void {
        if (self::$testtransport === null) {
            sleep($seconds);
        }
    }

    /**
     * Send a JSON request through Moodle's HTTP security checks.
     * @param string $url Endpoint.
     * @param array $headers HTTP headers.
     * @param string $body JSON body.
     * @return array HTTP status and body.
     */
    private function request(string $url, array $headers, string $body): array {
        if (self::$testtransport !== null) {
            return call_user_func(self::$testtransport, 'POST', $url, $headers, $body);
        }
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $curl->setHeader($headers);
        $response = $curl->post($url, $body, ['CURLOPT_TIMEOUT' => $this->config['timeout']]);
        $info = $curl->get_info();
        $reason = null;
        if ($curl->get_errno() === CURLE_OPERATION_TIMEDOUT) {
            $reason = 'timeout';
        } else if (
            (string) $curl->error === get_string('curlsecurityurlblocked', 'admin') ||
            stripos((string) $curl->error, 'blocked') !== false ||
                stripos((string) $response, 'blocked') !== false
        ) {
            $reason = 'blocked';
        }
        return [(int) ($info['http_code'] ?? 0), (string) $response, $reason];
    }
}
