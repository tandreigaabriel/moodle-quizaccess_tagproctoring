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
 * Common storage for proctoring media.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Common media storage operations.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface media_store {
    /** @var string[] Supported media areas. */
    public const AREAS = ['roomscan', 'selfie', 'idphoto', 'screenshots'];

    /**
     * Connection test: upload, list, download through a presigned link and delete a small test object.
     *
     * These are the four operations the plugin uses for real evidence, so a pass means uploads,
     * invigilator links, deletes and the retention task will work with the saved settings.
     * The test object holds no personal data and is removed in the last step.
     *
     * @return array[] One entry per step: name (upload|list|download|delete), ok (true, false, or null
     *         when skipped), status (HTTP code, 0 = no answer), code (S3 error code, 'network',
     *         'notlisted' or 'mismatch'), message (S3 or cURL message).
     */
    public function check(): array;

    /**
     * Return the folder prefix containing all users' media for a quiz.
     *
     * @param int $quizid Quiz instance id.
     * @return string Quiz folder prefix with a trailing slash.
     */
    public function quiz_prefix(int $quizid): string;

    /**
     * Object key for a media file; an empty filename gives the folder prefix (trailing slash).
     *
     * @param int $quizid Quiz instance id.
     * @param int $userid Student id.
     * @param string $area One of self::AREAS.
     * @param string $filename Stored filename, or '' for the folder.
     * @return string
     */
    public function object_key(int $quizid, int $userid, string $area, string $filename = ''): string;

    /**
     * Upload a local file.
     *
     * @param string $key Object key.
     * @param string $pathname Local file path.
     * @param string $mimetype Content type.
     * @return bool True on HTTP 2xx.
     */
    public function put_file(string $key, string $pathname, string $mimetype): bool;

    /**
     * Delete one object.
     *
     * @param string $key Object key.
     * @return bool True on HTTP 2xx or 404.
     */
    public function delete(string $key): bool;

    /**
     * List object keys under a prefix (ListObjectsV2, follows continuation tokens).
     *
     * @param string $prefix Key prefix.
     * @return string[]
     */
    public function list_keys(string $prefix): array;

    /**
     * Delete every object under a prefix.
     *
     * @param string $prefix Key prefix: quiz_prefix() for a whole quiz, object_key() with an empty filename for one area.
     * @return int Number of objects deleted.
     */
    public function delete_prefix(string $prefix): int;

    /**
     * Presigned GET URL (query-string authentication).
     *
     * @param string $key Object key.
     * @param int|null $expires Lifetime in seconds (null uses the configured default).
     * @return string
     */
    public function presigned_url(string $key, ?int $expires = null): string;
}
