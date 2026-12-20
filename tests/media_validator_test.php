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
 * Content and upload size regressions.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\media_validator;

/**
 * Validate real decoded content and bytes, independently of client metadata.
 *
 * @covers \quizaccess_tagproctoring\local\media_validator
 */
final class media_validator_test extends \advanced_testcase {
    /**
     * Genuine JPEG and PNG images decode successfully.
     */
    public function test_valid_images(): void {
        $this->resetAfterTest();
        $image = imagecreatetruecolor(2, 2);
        foreach (['imagejpeg' => 'jpg', 'imagepng' => 'png'] as $encoder => $extension) {
            $path = tempnam(make_request_directory(), 'media');
            $encoder($image, $path);
            $this->assertSame($extension, media_validator::validate_image(['tmp_name' => $path, 'error' => UPLOAD_ERR_OK]));
            $this->assertGreaterThan(0, filesize($path));
        }
        $this->assertSame('image/jpeg', media_validator::mime_type('jpg'));
        $this->assertSame('image/png', media_validator::mime_type('png'));
        $this->assertSame('video/webm', media_validator::mime_type('webm'));
        $this->assertSame('video/mp4', media_validator::mime_type('mp4'));
        imagedestroy($image);
    }

    /**
     * Verify the site cap is used for the reported media limit.
     */
    public function test_request_limit_respects_site_cap(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->maxbytes = 1000;
        set_config('max_image_bytes', 100000, 'quizaccess_tagproctoring');
        $this->assertSame(display_size(1000), media_validator::request_too_large([['size' => 1001]], 10));
    }

    /**
     * Requests truncated by the PHP upload limits are reported with the server limit.
     */
    public function test_request_too_large(): void {
        $limit = (int) get_max_upload_file_size();
        $this->assertGreaterThan(0, $limit);
        $this->assertSame('', media_validator::request_too_large([], 10));
        $this->assertSame('', media_validator::request_too_large([['error' => UPLOAD_ERR_OK]], $limit));
        $this->assertSame(display_size($limit), media_validator::request_too_large([], $limit + 1));
        $this->assertSame(display_size($limit), media_validator::request_too_large([['error' => UPLOAD_ERR_INI_SIZE]], 10));
        $this->assertSame(display_size($limit), media_validator::request_too_large([['error' => UPLOAD_ERR_FORM_SIZE]], 10));
    }

    /**
     * Invalid bytes cannot masquerade as an image or a video.
     */
    public function test_invalid_media(): void {
        $this->resetAfterTest();
        $path = tempnam(make_request_directory(), 'media');
        file_put_contents($path, 'Synthetic invalid media');
        foreach (['validate_image', 'validate_video'] as $method) {
            try {
                media_validator::$method([
                    'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'type' => 'image/jpeg', 'size' => 1,
                ]);
                $this->fail('Invalid content was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error_invalid_media', $e->errorcode);
            }
        }
    }

    /**
     * A genuine image cannot be uploaded as a room-scan video, even with a video MIME claim.
     */
    public function test_image_rejected_as_video(): void {
        $this->resetAfterTest();
        $path = tempnam(make_request_directory(), 'media');
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
        imagedestroy($image);

        $this->expectException(\moodle_exception::class);
        media_validator::validate_video([
            'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'type' => 'video/webm',
        ]);
    }

    /**
     * Actual file bytes and upload error take precedence over declared size.
     */
    public function test_size_and_partial_upload(): void {
        $this->resetAfterTest();
        $path = tempnam(make_request_directory(), 'media');
        $handle = fopen($path, 'wb');
        ftruncate($handle, media_validator::VIDEO_BYTES + 1);
        fclose($handle);
        foreach (['validate_image', 'validate_video'] as $method) {
            try {
                media_validator::$method(['tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => 1]);
                $this->fail('Oversized media was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error_invalid_media', $e->errorcode);
            }
        }
        $this->expectException(\moodle_exception::class);
        media_validator::validate_image(['tmp_name' => $path, 'error' => UPLOAD_ERR_PARTIAL]);
    }
    /**
     * Completed uploads are validated by media type, not by multipart body size alone.
     */
    public function test_media_body_limits(): void {
        $this->resetAfterTest();
        set_config('max_image_bytes', 1000, 'quizaccess_tagproctoring');
        set_config('max_video_bytes', 2000, 'quizaccess_tagproctoring');
        $this->assertSame(display_size(1000), media_validator::request_too_large([], 66537));
        $this->assertSame('', media_validator::request_too_large([], 66537, true));
        $this->assertSame(display_size(2000), media_validator::request_too_large([], 67537, true));
        $this->assertSame(display_size(1000), media_validator::request_too_large([['error' => UPLOAD_ERR_OK]], 67537));
        $this->assertSame(display_size(2000), media_validator::request_too_large(
            [['error' => UPLOAD_ERR_OK, 'size' => 2001]],
            2100,
            true
        ));
    }
}
