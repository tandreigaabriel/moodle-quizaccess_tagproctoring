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
        $_POST['s_quizaccess_tagproctoring_scan_max_seconds'] = '';
        $this->assertTrue($min->validate('100'));
        $this->assertSame($error, $min->validate('500'));
        unset($_POST['s_quizaccess_tagproctoring_scan_max_seconds']);
        set_config('scan_min_seconds', '20', 'quizaccess_tagproctoring');
        set_config('scan_max_seconds', '25', 'quizaccess_tagproctoring');
        $this->assertSame($error, $min->write_setting(''));
        $this->assertSame('20', get_config('quizaccess_tagproctoring', 'scan_min_seconds'));
        $this->assertSame('', $max->write_setting(''));
        $this->assertSame('', get_config('quizaccess_tagproctoring', 'scan_max_seconds'));
    }
    /**
     * Verify zero caps and decimal range inputs.
     */
    public function test_zero_caps_and_float_range(): void {
        $this->resetAfterTest();
        $component = 'quizaccess_tagproctoring';
        set_config('maxevents', 0, $component);
        set_config('maxscreenshots', 0, $component);
        $this->assertSame(500, quizaccess_tagproctoring_event_cap(0));
        $this->assertSame(20, quizaccess_tagproctoring_attempt_cap('maxscreenshots', 20, 'maxscreenshots_per_hour', 0));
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
        $positive = new \quizaccess_tagproctoring\admin_setting_range(
            'quizaccess_tagproctoring/maxevents',
            'Test',
            '',
            500,
            PARAM_INT,
            1,
            PHP_INT_MAX
        );
        $this->assertSame('', $positive->write_setting('0'));
        $this->assertSame('', get_config($component, 'maxevents'));
        $this->assertTrue($setting->validate('0.50'));
        $this->assertTrue($setting->validate('.5'));
        $this->assertNotTrue($setting->validate('1.1'));
    }
    /**
     * Verify empty settings are stored and read as defaults.
     */
    public function test_empty_settings_are_preserved(): void {
        $this->resetAfterTest();
        foreach (
            [['frame_cache_ms', 2000, PARAM_INT, 500, 10000],
                  ['idbox_changed_ratio', 0.35, PARAM_FLOAT, 0, 1]] as [$name, $default, $type, $min, $max]
        ) {
            $setting = new admin_setting_range('quizaccess_tagproctoring/' . $name, 'Test', '', $default, $type, $min, $max);
            $this->assertSame('', $setting->write_setting(''));
            $this->assertSame('', get_config('quizaccess_tagproctoring', $name));
            $reader = $type === PARAM_FLOAT ? 'quizaccess_tagproctoring_tuning' : 'quizaccess_tagproctoring_timing';
            $this->assertSame($default, $reader($name));
        }
    }

    /**
     * Verify legacy zero migration leaves custom and missing values alone.
     */
    public function test_legacy_zero_migration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/db/upgradelib.php');
        $this->resetAfterTest();
        set_config('maxevents', '0', 'quizaccess_tagproctoring');
        set_config('maxscreenshots', '25', 'quizaccess_tagproctoring');
        unset_config('risk_score_screenshare', 'quizaccess_tagproctoring');
        set_config('devtools_size_threshold', '0', 'quizaccess_tagproctoring');
        $this->assertSame(160, quizaccess_tagproctoring_timing('devtools_size_threshold'));
        set_config('face_check_interval', '0', 'quizaccess_tagproctoring');
        $this->assertSame(3, quizaccess_tagproctoring_timing('face_check_interval'));
        set_config('screenshotmingap', '0', 'quizaccess_tagproctoring');
        $changed = xmldb_quizaccess_tagproctoring_migrate_legacy_zeroes();
        $this->assertContains('screenshotmingap', $changed);
        $this->assertSame('1', get_config('quizaccess_tagproctoring', 'screenshotmingap'));
        $this->assertSame(1, quizaccess_tagproctoring_screenshot_min_gap());
        $this->assertContains('face_check_interval', $changed);
        $this->assertSame('', get_config('quizaccess_tagproctoring', 'face_check_interval'));
        $this->assertContains('maxevents', $changed);
        $this->assertSame('', get_config('quizaccess_tagproctoring', 'maxevents'));
        $this->assertSame('25', get_config('quizaccess_tagproctoring', 'maxscreenshots'));
        $this->assertFalse(get_config('quizaccess_tagproctoring', 'risk_score_screenshare'));
    }
    /**
     * Test footer configuration registered after head generation.
     */
    public function test_footer_javascript_configuration(): void {
        global $PAGE, $OUTPUT, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $DB->set_field('quizaccess_tagproctoring_settings', 'enabled', 1, ['quizid' => $quiz->id]);
        $PAGE->set_url('/mod/quiz/report.php', ['id' => $quiz->cmid]);
        $PAGE->set_context(\context_module::instance($quiz->cmid));
        $renderer = $PAGE->get_renderer('core');
        $PAGE->requires->get_head_code($PAGE, $renderer);
        $report = quizaccess_tagproctoring_json_config('report', ['attemptid' => 42]);
        $hook = new \core\hook\output\before_footer_html_generation($renderer);
        hook_callbacks::before_footer_html_generation($hook);
        $this->assertStringContainsString('id="tagproctoring-report-config">{"attemptid":42}', $report);
        $this->assertStringContainsString('id="tagproctoring-grades-config">{"cmid":' . $quiz->cmid, $hook->get_output());
    }

    /**
     * Test risk threshold defaults and ordering.
     */
    public function test_risk_thresholds(): void {
        $this->resetAfterTest();
        set_config('risk_threshold_high', '0', 'quizaccess_tagproctoring');
        $this->assertSame(50, quizaccess_tagproctoring_risk_weight('risk_threshold_high', 50));
        set_config('risk_threshold_high', '50', 'quizaccess_tagproctoring');
        $setting = new \quizaccess_tagproctoring\admin\setting_risk_threshold(
            'quizaccess_tagproctoring/risk_threshold_medium',
            'Medium',
            '',
            20,
            PARAM_INT,
            1,
            100
        );
        $this->assertNotTrue($setting->validate('60'));
    }

    /**
     * Verify the new upgrade migrates only legacy AI zeroes.
     */
    public function test_ai_detection_upgrade(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/db/upgradelib.php');
        $this->resetAfterTest();
        set_config('ai_min_detections', '0', 'quizaccess_tagproctoring');
        $this->assertTrue(xmldb_quizaccess_tagproctoring_migrate_ai_min_detections());
        $this->assertSame('', get_config('quizaccess_tagproctoring', 'ai_min_detections'));
        $this->assertFalse(xmldb_quizaccess_tagproctoring_migrate_ai_min_detections());
        set_config('ai_min_detections', '4', 'quizaccess_tagproctoring');
        $this->assertFalse(xmldb_quizaccess_tagproctoring_migrate_ai_min_detections());
        $this->assertSame('4', get_config('quizaccess_tagproctoring', 'ai_min_detections'));
    }

    /**
     * Verify an empty duration is accepted even when the default is outside the site limits.
     */
    public function test_default_scan_duration_in_range(): void {
        $this->resetAfterTest();
        set_config('scan_min_seconds', '60', 'quizaccess_tagproctoring');
        set_config('scan_max_seconds', '180', 'quizaccess_tagproctoring');
        $setting = new \quizaccess_tagproctoring\admin\setting_seconds(
            'quizaccess_tagproctoring/scanduration',
            'Duration',
            '',
            45,
            PARAM_RAW,
            6
        );
        $this->assertTrue($setting->validate(''));
        $this->assertSame('', $setting->write_setting(''));
        $this->assertSame(60, quizaccess_tagproctoring_scan_duration(0));
        $this->assertTrue($setting->validate('90'));
    }

    /**
     * Submitted scan bounds and duration are validated as one request.
     */
    public function test_submitted_scan_settings(): void {
        $this->resetAfterTest();
        set_config('scan_min_seconds', '30', 'quizaccess_tagproctoring');
        set_config('scan_max_seconds', '180', 'quizaccess_tagproctoring');
        set_config('scanduration', '45', 'quizaccess_tagproctoring');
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
        $duration = new \quizaccess_tagproctoring\admin\setting_seconds(
            'quizaccess_tagproctoring/scanduration',
            'Duration',
            '',
            45,
            PARAM_RAW,
            6
        );
        try {
            $_POST['s_quizaccess_tagproctoring_scan_min_seconds'] = '60';
            $_POST['s_quizaccess_tagproctoring_scan_max_seconds'] = '120';
            $_POST['s_quizaccess_tagproctoring_scanduration'] = '90';
            $this->assertTrue($min->validate('60'));
            $this->assertTrue($max->validate('120'));
            $this->assertTrue($duration->validate('90'));
            $this->assertNotTrue($duration->validate('50'));
            $this->assertSame('', $min->write_setting('60'));
            $this->assertSame('', $max->write_setting('120'));
            $this->assertNotSame('', $duration->write_setting('50'));
            $this->assertSame('45', get_config('quizaccess_tagproctoring', 'scanduration'));
            $_POST['s_quizaccess_tagproctoring_scan_min_seconds'] = '120';
            $_POST['s_quizaccess_tagproctoring_scan_max_seconds'] = '60';
            $this->assertNotTrue($min->validate('120'));
            $this->assertNotTrue($max->validate('60'));
        } finally {
            unset(
                $_POST['s_quizaccess_tagproctoring_scan_min_seconds'],
                $_POST['s_quizaccess_tagproctoring_scan_max_seconds'],
                $_POST['s_quizaccess_tagproctoring_scanduration']
            );
        }
    }

    /**
     * Reversed submitted bounds are rejected even when the duration itself is valid.
     */
    public function test_reversed_submitted_scan_bounds(): void {
        $this->resetAfterTest();
        $min = new \quizaccess_tagproctoring\admin\setting_scan_limit(
            'quizaccess_tagproctoring/scan_min_seconds',
            'Minimum',
            '',
            30,
            PARAM_INT,
            1,
            3599
        );
        try {
            $_POST['s_quizaccess_tagproctoring_scan_min_seconds'] = '120';
            $_POST['s_quizaccess_tagproctoring_scan_max_seconds'] = '60';
            $_POST['s_quizaccess_tagproctoring_scanduration'] = '90';
            $this->assertSame(
                get_string('settings_scan_bounds_error', 'quizaccess_tagproctoring'),
                $min->validate('120')
            );
        } finally {
            unset(
                $_POST['s_quizaccess_tagproctoring_scan_min_seconds'],
                $_POST['s_quizaccess_tagproctoring_scan_max_seconds'],
                $_POST['s_quizaccess_tagproctoring_scanduration']
            );
        }
    }

    /**
     * Test legacy zero and empty settings.
     */
    public function test_legacy_zero_settings(): void {
        $this->resetAfterTest();
        set_config('screenshotmingap', '0', 'quizaccess_tagproctoring');
        $this->assertSame(1, quizaccess_tagproctoring_screenshot_min_gap());
        set_config('ai_min_detections', '0', 'quizaccess_tagproctoring');
        $this->assertSame(3, quizaccess_tagproctoring_min_detections());
        set_config('ai_min_detections', '4', 'quizaccess_tagproctoring');
        $this->assertSame(4, quizaccess_tagproctoring_min_detections());
        $this->assertSame(0.0, quizaccess_tagproctoring_tuning('unknown_setting'));
    }
}
