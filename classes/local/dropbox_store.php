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
 * Dropbox media storage.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../../lib.php');

/**
 * Dropbox API v2 client.
 */
final class dropbox_store implements media_store {
    /**
     * @var string[] Required settings.
     */
    public const REQUIRED_SETTINGS = ['dropbox_appkey', 'dropbox_appsecret', 'dropbox_refresh_token'];
    /**
     * @var int Maximum single request size.
     */
    private const UPLOAD_LIMIT = 150 * 1024 * 1024;
    /**
     * @var int Default session chunk size.
     */
    private const CHUNK_SIZE = 64 * 1024 * 1024;
    /**
     * @var callable|null Test transport.
     */
    private static $testtransport = null;
    /**
     * @var int|null Test chunk size.
     */
    private static ?int $testchunksize = null;
    /**
     * @var callable|null HTTP transport.
     */
    private $transport;
    /**
     * @var string App key.
     */
    private string $appkey;
    /**
     * @var string App secret.
     */
    private string $appsecret;
    /**
     * @var string Refresh token.
     */
    private string $refreshtoken;
    /**
     * @var string Key prefix.
     */
    private string $folder;

    /**
     * Construct a store.
     * @param string $appkey App key.
     * @param string $appsecret App secret.
     * @param string $refreshtoken Refresh token.
     * @param string $folder Folder prefix.
     * @param callable|null $transport Test HTTP transport.
     */
    public function __construct(
        string $appkey,
        string $appsecret,
        string $refreshtoken,
        string $folder,
        ?callable $transport = null
    ) {
        $this->appkey = $appkey;
        $this->appsecret = $appsecret;
        $this->refreshtoken = $refreshtoken;
        $this->folder = trim($folder, '/') ?: 'proctoring';
        $this->transport = $transport;
    }

    /**
     * Create a store from configuration.
     *
     * @param bool $requireenabled Require selected backend.
     * @return self|null Configured store.
     */
    public static function from_config(bool $requireenabled = true): ?self {
        $plugin = 'quizaccess_tagproctoring';
        if (($requireenabled && media_stores::backend() !== 'dropbox') || self::missing_settings()) {
            return null;
        }
        return new self(
            (string) get_config($plugin, 'dropbox_appkey'),
            (string) get_config($plugin, 'dropbox_appsecret'),
            (string) get_config($plugin, 'dropbox_refresh_token'),
            (string) get_config($plugin, 'dropbox_folder'),
            defined('PHPUNIT_TEST') && PHPUNIT_TEST ? self::$testtransport : null
        );
    }

    /**
     * Find missing Dropbox settings.
     *
     * @return string[] Missing settings.
     */
    public static function missing_settings(): array {
        return array_values(array_filter(self::REQUIRED_SETTINGS, static function ($name) {
            return trim((string) get_config('quizaccess_tagproctoring', $name)) === '';
        }));
    }

    /**
     * Exchange an authorization code and save its refresh token.
     *
     * @param string $code Authorization code.
     * @param string $redirecturi Registered redirect URI.
     * @param callable|null $transport Test transport.
     * @return bool Whether the exchange succeeded.
     */
    public static function exchange_code(string $code, string $redirecturi, ?callable $transport = null): bool {
        $plugin = 'quizaccess_tagproctoring';
        $key = (string) get_config($plugin, 'dropbox_appkey');
        $secret = (string) get_config($plugin, 'dropbox_appsecret');
        if ($key === '' || $secret === '' || $code === '') {
            return false;
        }
        $store = new self($key, $secret, '', '', $transport);
        $result = $store->send_body(
            'https://api.dropboxapi.com/oauth2/token',
            $store->token_headers(),
            http_build_query([
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirecturi,
            ], '', '&')
        );
        $data = json_decode($result[1], true);
        if (!$store->successful($result) || !is_array($data) || empty($data['refresh_token'])) {
            $store->log_failure('oauth2/token', $result);
            return false;
        }
        set_config('dropbox_refresh_token', $data['refresh_token'], $plugin);
        unset_config('dropbox_access_token', $plugin);
        unset_config('dropbox_access_expires', $plugin);
        return true;
    }

    /**
     * Obtain the current account name.
     * @return string Account name, or empty on failure.
     */
    public function account_name(): string {
        $result = $this->api('users/get_current_account', null);
        $data = json_decode($result[1], true);
        return $this->successful($result) && is_array($data) ? (string) ($data['name']['display_name'] ?? '') : '';
    }

    /**
     * Revoke the current token on a best-effort basis.
     */
    public function revoke(): void {
        $this->api('auth/token/revoke', null);
    }

    /**
     * Set the test transport.
     *
     * @param callable|null $transport Replacement transport.
     */
    public static function set_test_transport(?callable $transport): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test transport is only available in PHPUnit');
        }
        self::$testtransport = $transport;
    }

    /**
     * Set the test chunk size.
     *
     * @param int|null $size Chunk size for PHPUnit, or null to reset.
     */
    public static function set_test_chunk_size(?int $size): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST || ($size !== null && $size < 1)) {
            throw new \coding_exception('Invalid test chunk size');
        }
        self::$testchunksize = $size;
    }

    /**
     * Build a quiz folder prefix.
     *
     * @param int $quizid Quiz id.
     * @return string Quiz prefix.
     */
    public function quiz_prefix(int $quizid): string {
        return $this->folder . '/' . $quizid . '/';
    }

    /**
     * Build an object key.
     *
     * @param int $quizid Quiz id.
     * @param int $userid User id.
     * @param string $area Area.
     * @param string $filename File name.
     * @return string Object key.
     */
    public function object_key(int $quizid, int $userid, string $area, string $filename = ''): string {
        return implode('/', array_filter([$this->folder, (string) $quizid, (string) $userid, $area], 'strlen')) . '/' . $filename;
    }

    /**
     * Upload a local file.
     *
     * @param string $key Key.
     * @param string $pathname Local path.
     * @param string $mimetype Content type.
     * @return bool Whether upload succeeded.
     */
    public function put_file(string $key, string $pathname, string $mimetype): bool {
        if (!is_readable($pathname) || ($size = filesize($pathname)) === false) {
            return false;
        }
        $chunk = self::$testchunksize ?? self::CHUNK_SIZE;
        $limit = self::$testchunksize === null ? self::UPLOAD_LIMIT : $chunk;
        $commit = ['path' => '/' . ltrim($key, '/'), 'mode' => 'overwrite', 'mute' => true];
        if ($size <= $limit) {
            return $this->successful($this->api('files/upload', $commit, $pathname, true));
        }
        $input = fopen($pathname, 'rb');
        if (!$input) {
            return false;
        }
        $offset = 0;
        $session = '';
        try {
            while ($offset < $size) {
                $length = min($chunk, $size - $offset);
                $tmp = tempnam(make_request_directory(), 'dbx');
                if ($tmp === false || !($out = fopen($tmp, 'wb'))) {
                    return false;
                }
                try {
                    if (stream_copy_to_stream($input, $out, $length) !== $length) {
                        return false;
                    }
                    fclose($out);
                    $out = null;
                    if ($offset === 0) {
                        $result = $this->api('files/upload_session/start', ['close' => false], $tmp, true);
                        $data = json_decode($result[1], true);
                        $session = $data['session_id'] ?? '';
                        if (!$this->successful($result) || $session === '') {
                            return false;
                        }
                    } else {
                        $cursor = ['session_id' => $session, 'offset' => $offset];
                        $last = $offset + $length === $size;
                        $args = $last ? ['cursor' => $cursor, 'commit' => $commit] : ['cursor' => $cursor, 'close' => false];
                        $result = $this->api('files/upload_session/' . ($last ? 'finish' : 'append_v2'), $args, $tmp, true);
                        if (!$this->successful($result)) {
                            return false;
                        }
                    }
                } finally {
                    if (is_resource($out)) {
                        fclose($out);
                    }
                    unlink($tmp);
                }
                $offset += $length;
            }
        } finally {
            fclose($input);
        }
        return true;
    }

    /**
     * Delete an object.
     *
     * @param string $key Key.
     * @return bool Whether deletion succeeded.
     */
    public function delete(string $key): bool {
        $result = $this->api('files/delete_v2', ['path' => '/' . trim($key, '/')]);
        return $this->successful($result) || $this->not_found($result);
    }

    /**
     * List objects under a prefix.
     *
     * @param string $prefix Folder prefix.
     * @return string[] Matching keys.
     */
    public function list_keys(string $prefix): array {
        return $this->list_keys_or_null($prefix) ?? [];
    }

    /**
     * List keys, distinguishing a failed listing from an empty folder.
     *
     * @param string $prefix Folder prefix.
     * @return array|null Matching keys, or null on failure.
     */
    private function list_keys_or_null(string $prefix): ?array {
        $keys = [];
        $result = $this->api('files/list_folder', ['path' => '/' . trim($prefix, '/'), 'recursive' => true]);
        do {
            if ($this->not_found($result)) {
                return [];
            }
            if (!$this->successful($result)) {
                return null;
            }
            $data = json_decode($result[1], true);
            if (!is_array($data) || !isset($data['entries'], $data['has_more']) || !is_array($data['entries'])) {
                debugging('Dropbox: files/list_folder failed: invalid JSON', DEBUG_DEVELOPER);
                return null;
            }
            foreach ($data['entries'] as $entry) {
                if (($entry['.tag'] ?? '') === 'file' && isset($entry['path_display'])) {
                    $keys[] = ltrim($entry['path_display'], '/');
                }
            }
            if (!$data['has_more']) {
                break;
            }
            if (empty($data['cursor'])) {
                debugging('Dropbox: files/list_folder failed: invalid JSON', DEBUG_DEVELOPER);
                return null;
            }
            $result = $this->api('files/list_folder/continue', ['cursor' => $data['cursor']]);
        } while (true);
        return $keys;
    }

    /**
     * Delete a folder and count its objects.
     *
     * @param string $prefix Folder prefix.
     * @return int Number deleted; -1 = folder deleted, count unknown.
     */
    public function delete_prefix(string $prefix): int {
        $keys = $this->list_keys_or_null($prefix);
        $result = $this->api('files/delete_v2', ['path' => '/' . trim($prefix, '/')]);
        if ($this->not_found($result)) {
            return 0;
        }
        return $this->successful($result) ? ($keys === null ? -1 : count($keys)) : 0;
    }

    /**
     * Dropbox links always last four hours; $expires is ignored.
     *
     * @param string $key Key.
     * @param int|null $expires Ignored.
     * @return string
     */
    public function presigned_url(string $key, ?int $expires = null): string {
        $result = $this->api('files/get_temporary_link', ['path' => '/' . ltrim($key, '/')]);
        if (!$this->successful($result)) {
            return '';
        }
        $data = json_decode($result[1], true);
        if (empty($data['link']) || !is_string($data['link'])) {
            debugging('Dropbox: files/get_temporary_link failed: invalid JSON', DEBUG_DEVELOPER);
            return '';
        }
        return $data['link'];
    }

    /**
     * Check Dropbox connectivity.
     *
     * @return array[] Account, upload, link and delete results.
     */
    public function check(): array {
        $steps = [];
        $result = $this->api('users/get_current_account', null);
        $data = json_decode($result[1], true);
        $steps[] = $this->step('account', $result, (string) ($data['name']['display_name'] ?? ''));
        $key = $this->folder . '/_connectiontest/' . time() . '_' . random_string(8) . '.txt';
        $path = tempnam(make_request_directory(), 'dbx');
        if ($path === false) {
            return array_merge($steps, [['name' => 'upload', 'ok' => false, 'status' => 0,
                'code' => 'local', 'message' => 'Temporary file unavailable']]);
        }
        try {
            file_put_contents($path, 'TAG Proctoring connection test');
            $result = $this->api('files/upload', ['path' => '/' . $key, 'mode' => 'overwrite', 'mute' => true], $path, true);
            $steps[] = $this->step('upload', $result);
            if ($this->successful($result)) {
                $result = $this->api('files/get_temporary_link', ['path' => '/' . $key]);
                $steps[] = $this->step('link', $result);
                $result = $this->api('files/delete_v2', ['path' => '/' . $key]);
                $steps[] = $this->step('delete', $result);
            } else {
                foreach (['link', 'delete'] as $name) {
                    $steps[] = ['name' => $name, 'ok' => null, 'status' => 0, 'code' => '', 'message' => ''];
                }
            }
        } finally {
            unlink($path);
        }
        return $steps;
    }

    /**
     * Build a connection check step.
     *
     * @param string $name Step name.
     * @param array $result Response.
     * @param string $message Success message.
     * @return array Step result.
     */
    private function step(string $name, array $result, string $message = ''): array {
        $data = json_decode($result[1], true);
        $ok = $this->successful($result);
        return ['name' => $name, 'ok' => $ok, 'status' => $result[0],
            'code' => $ok ? '' : ($result[0] === 0 ? 'network' : 'dropbox'),
            'message' => $ok ? $message : (string) ($data['error_summary'] ?? 'Dropbox request failed')];
    }

    /**
     * Determine whether a response succeeded.
     *
     * @param array $result Response.
     * @return bool Whether the response matches.
     */
    private function successful(array $result): bool {
        return $result[0] >= 200 && $result[0] < 300;
    }

    /**
     * Determine whether an object is missing.
     *
     * @param array $result Response.
     * @return bool Whether the response matches.
     */
    private function not_found(array $result): bool {
        $data = json_decode($result[1], true);
        return $result[0] === 409 && str_contains((string) ($data['error_summary'] ?? ''), 'not_found');
    }

    /**
     * Obtain or refresh an access token.
     *
     * @param bool $force Force refresh.
     * @return string Access token.
     */
    private function access_token(bool $force = false): string {
        $plugin = 'quizaccess_tagproctoring';
        $token = (string) get_config($plugin, 'dropbox_access_token');
        if (!$force && $token !== '' && (int) get_config($plugin, 'dropbox_access_expires') > time() + 300) {
            return $token;
        }
        $body = http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshtoken], '', '&');
        $result = $this->send_body('https://api.dropboxapi.com/oauth2/token', $this->token_headers(), $body);
        if (!$this->successful($result)) {
            $this->log_failure('oauth2/token', $result);
            return '';
        }
        $data = json_decode($result[1], true);
        if (empty($data['access_token']) || empty($data['expires_in'])) {
            debugging('Dropbox: oauth2/token failed: invalid JSON', DEBUG_DEVELOPER);
            return '';
        }
        set_config('dropbox_access_token', $data['access_token'], $plugin);
        set_config('dropbox_access_expires', time() + (int) $data['expires_in'], $plugin);
        return $data['access_token'];
    }

    /**
     * Build the token endpoint headers.
     *
     * The app credentials travel as HTTP Basic auth. An explicit Authorization header also replaces the
     * anonymous credentials that Moodle's curl::put() adds, which Dropbox rejects next to client_secret.
     *
     * @return string[] Headers.
     */
    private function token_headers(): array {
        return [
            'Authorization: Basic ' . base64_encode($this->appkey . ':' . $this->appsecret),
            'Content-Type: application/x-www-form-urlencoded',
        ];
    }

    /**
     * Call a Dropbox API endpoint.
     *
     * @param string $endpoint API endpoint.
     * @param array|null $args Arguments.
     * @param string|null $path Body file.
     * @param bool $content Content endpoint.
     * @return array HTTP response.
     */
    private function api(string $endpoint, ?array $args, ?string $path = null, bool $content = false): array {
        $url = 'https://' . ($content ? 'content' : 'api') . '.dropboxapi.com/2/' . $endpoint;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = $this->access_token($attempt === 1);
            if ($token === '') {
                return [0, ''];
            }
            $headers = ['Authorization: Bearer ' . $token];
            if ($content) {
                $headers[] = 'Content-Type: application/octet-stream';
                $headers[] = 'Dropbox-API-Arg: ' . json_encode($args, JSON_UNESCAPED_SLASHES);
                $result = $this->request($url, $headers, $path);
            } else {
                $headers[] = 'Content-Type: application/json';
                $result = $this->send_body($url, $headers, $args === null ? 'null' : json_encode($args));
            }
            $data = json_decode($result[1], true);
            $error = (string) ($data['error_summary'] ?? '');
            if (
                $result[0] !== 401 || (!str_contains($error, 'expired_access_token') &&
                    !str_contains($error, 'invalid_access_token'))
            ) {
                if (!$this->successful($result) && !$this->not_found($result)) {
                    $this->log_failure($endpoint, $result);
                }
                return $result;
            }
        }
        $this->log_failure($endpoint, $result);
        return $result;
    }

    /**
     * Send a request with a string body.
     *
     * @param string $url URL.
     * @param array $headers Headers.
     * @param string $body Body.
     * @return array HTTP response.
     */
    private function send_body(string $url, array $headers, string $body): array {
        $path = tempnam(make_request_directory(), 'dbx');
        if ($path === false) {
            return [0, ''];
        }
        try {
            file_put_contents($path, $body);
            return $this->request($url, $headers, $path);
        } finally {
            unlink($path);
        }
    }

    /**
     * Log a failed request without including credentials.
     *
     * @param string $endpoint Endpoint name.
     * @param array $result HTTP response.
     */
    private function log_failure(string $endpoint, array $result): void {
        $data = json_decode($result[1], true);
        $summary = $data['error_summary'] ?? $data['error'] ?? '';
        // Dropbox error summaries are machine-readable tags, not arbitrary response text.
        if (!is_string($summary) || !preg_match('~^[a-zA-Z0-9_./-]+$~', $summary)) {
            $summary = 'HTTP ' . $result[0];
        }
        debugging('Dropbox: ' . $endpoint . ' failed: ' . $summary, DEBUG_DEVELOPER);
    }

    /**
     * Send a file body using the S3 connect and overall timeout settings.
     *
     * @param string $url URL.
     * @param array $headers Headers.
     * @param string|null $path Body file.
     * @return array
     */
    private function request(string $url, array $headers, ?string $path): array {
        if ($this->transport !== null) {
            return call_user_func($this->transport, 'POST', $url, $headers, $path);
        }
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        // The endpoint is configured by an administrator and verified by check().
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader($headers);
        $options = [
            'CURLOPT_CONNECTTIMEOUT' => quizaccess_tagproctoring_limit('s3_connect_timeout_seconds'),
            'CURLOPT_TIMEOUT' => quizaccess_tagproctoring_limit('s3_timeout_seconds'),
            'CURLOPT_RETURNTRANSFER' => true,
            'CURLOPT_CUSTOMREQUEST' => 'POST',
        ];
        // Moodle's put() streams a file via CURLOPT_INFILE; the custom method keeps Dropbox's POST.
        $body = (string) $curl->put($url, ['file' => $path], $options);
        $info = $curl->get_info();
        if ($curl->get_errno()) {
            debugging('Dropbox: POST request failed: ' . $curl->error, DEBUG_DEVELOPER);
            return [0, ''];
        }
        return [(int) ($info['http_code'] ?? 0), $body];
    }
}
