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
 * Regression coverage for configurable settings.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/rule.php');
require_once($CFG->dirroot . '/mod/quiz/mod_form.php');
require_once($CFG->libdir . '/adminlib.php');

/**
 * Settings defaults and their consumers.
 *
 * @covers ::quizaccess_tagproctoring_timing
 * @covers ::quizaccess_tagproctoring_tuning
 * @covers ::quizaccess_tagproctoring_limit
 * @covers ::quizaccess_tagproctoring_risk_weight
 */
final class settings_test extends \advanced_testcase {
    /**
     * Test missing, empty and custom values for every new setting.
     */
    public function test_readers(): void {
        $this->resetAfterTest();
        $component = 'quizaccess_tagproctoring';
        $names = [
            'devtools_size_threshold', 'frame_cache_ms', 'sync_interval_ms', 'event_shot_grace_ms',
            'scan_countdown_seconds', 'scan_min_record_seconds', 'selfie_min_face_ratio', 'min_brightness',
            'min_brightness_idphoto', 'idbox_change_threshold', 'idbox_changed_ratio', 'idbox_edge_min',
            'selfie_max_face_y', 'scan_video_bitrate', 'report_shot_match_seconds',
        ];
        $floats = ['selfie_min_face_ratio', 'idbox_changed_ratio', 'selfie_max_face_y'];
        $defaults = quizaccess_tagproctoring_timing_defaults();
        foreach ($names as $name) {
            $reader = in_array($name, $floats, true) ? 'quizaccess_tagproctoring_tuning' : 'quizaccess_tagproctoring_timing';
            unset_config($name, $component);
            $this->assertSame($defaults[$name], $reader($name), $name);
            set_config($name, '', $component);
            $this->assertSame($defaults[$name], $reader($name), $name);
            $custom = in_array($name, $floats, true) ? 0.4 : 123;
            set_config($name, $custom, $component);
            $this->assertSame($custom, $reader($name), $name);
        }
        foreach (quizaccess_tagproctoring_limit_defaults() as $name => $default) {
            unset_config($name, $component);
            $this->assertSame($default, quizaccess_tagproctoring_limit($name), $name);
            set_config($name, '', $component);
            $this->assertSame($default, quizaccess_tagproctoring_limit($name), $name);
            set_config($name, 123, $component);
            $this->assertSame(123, quizaccess_tagproctoring_limit($name), $name);
        }
        $weights = ['multiplefaces' => 40, 'noface' => 20, 'faceaway' => 20, 'faceturn' => 10,
            'capabilitywarning' => 20, 'facematch_mismatch' => 40, 'facematch_unknown' => 10];
        foreach ($weights as $suffix => $default) {
            $name = 'risk_score_' . $suffix;
            unset_config($name, $component);
            $this->assertSame($default, quizaccess_tagproctoring_risk_weight($name, $default));
            set_config($name, '', $component);
            $this->assertSame($default, quizaccess_tagproctoring_risk_weight($name, $default));
            set_config($name, 17, $component);
            $this->assertSame(17, quizaccess_tagproctoring_risk_weight($name, $default));
            set_config($name, 0, $component);
            $this->assertSame(0, quizaccess_tagproctoring_risk_weight($name, $default));
        }
        $monitor = quizaccess_tagproctoring_monitor_timings();
        foreach ($names as $name) {
            $keys = ['devtools_size_threshold' => 'devtoolsSizeThreshold', 'frame_cache_ms' => 'frameCacheMs',
                'sync_interval_ms' => 'syncIntervalMs', 'event_shot_grace_ms' => 'eventShotGraceMs'];
            $key = $keys[$name] ?? $name;
            $this->assertSame(in_array($name, $floats, true) ? 0.4 : 123, $monitor[$key], $key);
        }
    }

    /**
     * Configured image byte limits reject real files larger than the limit.
     */
    public function test_image_limit(): void {
        $this->resetAfterTest();
        set_config('max_image_bytes', 1, 'quizaccess_tagproctoring');
        $path = tempnam(make_request_directory(), 'image');
        $image = imagecreatetruecolor(2, 2);
        imagepng($image, $path);
        imagedestroy($image);
        $this->expectException(\moodle_exception::class);
        \quizaccess_tagproctoring\local\media_validator::validate_image(['tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);
    }

    /**
     * Scan bounds govern quiz form validation, clamping and admin pair validation.
     */
    public function test_scan_bounds(): void {
        $this->resetAfterTest();
        set_config('scan_min_seconds', 40, 'quizaccess_tagproctoring');
        set_config('scan_max_seconds', 80, 'quizaccess_tagproctoring');
        $this->assertSame(40, quizaccess_tagproctoring_clamp_scan_duration(20));
        $this->assertSame(80, quizaccess_tagproctoring_clamp_scan_duration(100));
        $form = $this->createMock(\mod_quiz_mod_form::class);
        foreach ([39 => false, 40 => true, 80 => true, 81 => false] as $value => $valid) {
            $errors = \quizaccess_tagproctoring::validate_settings_form_fields([], [
                'tagproctoring_enabled' => 1, 'tagproctoring_enableroomscan' => 1,
                'tagproctoring_durationsec' => (string) $value,
            ], [], $form);
            $this->assertSame($valid, !isset($errors['tagproctoring_durationsec']));
        }
        $min = new \quizaccess_tagproctoring\admin\setting_scan_limit(
            'quizaccess_tagproctoring/scan_min_seconds',
            'Minimum',
            '',
            30,
            PARAM_INT,
            1,
            3599
        );
        $max = new \quizaccess_tagproctoring\admin\setting_scan_limit(
            'quizaccess_tagproctoring/scan_max_seconds',
            'Maximum',
            '',
            180,
            PARAM_INT,
            2,
            3600
        );
        $error = get_string('settings_scan_bounds_error', 'quizaccess_tagproctoring');
        $this->assertSame($error, $min->validate('80'));
        $this->assertSame($error, $max->validate('40'));
        $this->assertTrue($min->validate('79'));
        $this->assertTrue($max->validate('41'));
    }
    /**
     * Verify zero caps and decimal range inputs.
     */
    public function test_zero_caps_and_float_range(): void {
        $this->resetAfterTest();
        $component = 'quizaccess_tagproctoring';
        set_config('maxevents', 0, $component);
        set_config('maxscreenshots', 0, $component);
        $this->assertSame(0, quizaccess_tagproctoring_event_cap(0));
        $this->assertSame(0, quizaccess_tagproctoring_attempt_cap('maxscreenshots', 20, 'maxscreenshots_per_hour', 0));
        set_config('maxevents', 42, $component);
        $this->assertSame(42, quizaccess_tagproctoring_event_cap(0));
        $setting = new \quizaccess_tagproctoring\admin_setting_range(
            'quizaccess_tagproctoring/test',
            'Test',
            '',
            0.5,
            PARAM_FLOAT,
            0,
            1
        );
        $this->assertTrue($setting->validate('0.50'));
        $this->assertTrue($setting->validate('.5'));
        $this->assertNotTrue($setting->validate('1.1'));
    }
}
