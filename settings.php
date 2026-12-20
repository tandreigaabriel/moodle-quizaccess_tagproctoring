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
 * Admin settings for TAG Proctoring quiz access rule.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/lib.php'); // The admin tree includes this file without loading the plugin's lib.php.

if (!class_exists('admin_setting_tagproctoring_licensekey')) {
    /**
     * Custom admin setting for the license key.
     *
     * Triggers license activation on save and shows the current license
     * status badge below the input field.
     *
     * @package    quizaccess_tagproctoring
     * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
     * @author     Andrei Toma
     * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
     */
    class admin_setting_tagproctoring_licensekey extends admin_setting_configtext {
        /**
         * Save the key and immediately attempt activation.
         *
         * @param string $data Value submitted by the form.
         * @return string Empty string on success, error string on failure.
         */
        public function write_setting($data) {
            $waskeyless = trim((string) $this->get_setting()) === '';
            $result = parent::write_setting($data);
            // Saving the page without ever entering a key must not clear an existing activation.
            if ($result === '' && !($waskeyless && trim((string) $data) === '')) {
                \quizaccess_tagproctoring\license::activate($data);
            }
            return $result;
        }

        /**
         * Render the setting HTML with a live status badge appended.
         *
         * @param string $data Current saved value.
         * @param string $query Search query (for highlighting).
         * @return string HTML.
         */
        public function output_html($data, $query = '') {
            $html = parent::output_html($data, $query);

            $status = \quizaccess_tagproctoring\license::get_status();
            $info   = \quizaccess_tagproctoring\license::get_info();

            $badges = [
                \quizaccess_tagproctoring\license::STATUS_VALID => [
                    'success',
                    get_string('license_status_valid', 'quizaccess_tagproctoring'),
                ],
                \quizaccess_tagproctoring\license::STATUS_GRACE => [
                    'warning',
                    get_string('license_status_grace', 'quizaccess_tagproctoring'),
                ],
                \quizaccess_tagproctoring\license::STATUS_EXPIRED => [
                    'danger',
                    get_string('license_status_expired', 'quizaccess_tagproctoring'),
                ],
                \quizaccess_tagproctoring\license::STATUS_UNLICENSED => [
                    'secondary',
                    get_string('license_status_unlicensed', 'quizaccess_tagproctoring'),
                ],
            ];

            [$cls, $label] = $badges[$status] ?? ['secondary', $status];

            $badge = '<span class="badge badge-' . $cls . ' p-2" style="font-size:0.85em">' . $label . '</span>';

            $detail = '';
            if ($info) {
                $plan = !empty($info->plan) ? ucfirst($info->plan) : '';
                if ($plan) {
                    $detail .= ' &nbsp;<strong>'
                        . get_string('license_plan', 'quizaccess_tagproctoring')
                        . ':</strong> ' . htmlspecialchars($plan);
                }
                if (!empty($info->expires_at)) {
                    $detail .= ' &nbsp;<strong>'
                        . get_string('license_expires', 'quizaccess_tagproctoring')
                        . ':</strong> '
                        . userdate($info->expires_at, get_string('strftimedate', 'langconfig'));
                }
                if (!empty($info->domain)) {
                    $detail .= ' &nbsp;<strong>'
                        . get_string('license_domain', 'quizaccess_tagproctoring')
                        . ':</strong> ' . htmlspecialchars($info->domain);
                }
            }

            return $html . '<div class="mt-2 mb-1">' . $badge . $detail . '</div>';
        }
    }
}

if ($ADMIN->fulltree) {
    // License settings.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/license_heading',
        get_string('settings_license', 'quizaccess_tagproctoring'),
        get_string('settings_license_desc', 'quizaccess_tagproctoring')
    ));

    $licencenotice = '<div class="alert alert-info" role="alert">'
        . get_string('license_notice', 'quizaccess_tagproctoring') . '<br><br>'
        . '<a href="https://proctoring.tandreig.com/terms" target="_blank" rel="noopener">'
        . get_string('license_terms_link', 'quizaccess_tagproctoring') . '</a>'
        . '&nbsp;&nbsp;&bull;&nbsp;&nbsp;<a href="https://proctoring.tandreig.com/privacy" target="_blank" rel="noopener">'
        . get_string('license_privacy_link', 'quizaccess_tagproctoring') . '</a>'
        . '</div>';

    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/license_notice',
        '',
        $licencenotice
    ));

    $settings->add(new admin_setting_tagproctoring_licensekey(
        'quizaccess_tagproctoring/license_key',
        get_string('settings_license_key', 'quizaccess_tagproctoring'),
        get_string('settings_license_key_desc', 'quizaccess_tagproctoring'),
        '',
        PARAM_TEXT
    ));

    // AI review is disabled until an administrator configures it.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/aireview_heading',
        get_string('settings_aireview_heading', 'quizaccess_tagproctoring'),
        get_string('settings_aireview_heading_desc', 'quizaccess_tagproctoring')
    ));
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/aireview_enabled',
        get_string('settings_aireview_enabled', 'quizaccess_tagproctoring'),
        '',
        0
    ));
    $settings->add(new admin_setting_configselect(
        'quizaccess_tagproctoring/aireview_mode',
        get_string('settings_aireview_mode', 'quizaccess_tagproctoring'),
        get_string('settings_aireview_mode_desc', 'quizaccess_tagproctoring'),
        'auto',
        [
            'auto' => get_string('settings_aireview_mode_auto', 'quizaccess_tagproctoring'),
            'manual' => get_string('settings_aireview_mode_manual', 'quizaccess_tagproctoring'),
        ]
    ));
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/aireview_external_ack',
        get_string('settings_aireview_external_ack', 'quizaccess_tagproctoring'),
        get_string('settings_aireview_external_ack_desc', 'quizaccess_tagproctoring'),
        0
    ));
    $settings->add(new admin_setting_configtextarea(
        'quizaccess_tagproctoring/aireview_studentnotice',
        get_string('settings_aireview_studentnotice', 'quizaccess_tagproctoring'),
        get_string('settings_aireview_studentnotice_desc', 'quizaccess_tagproctoring'),
        ''
    ));
    $settings->add(new admin_setting_configselect(
        'quizaccess_tagproctoring/aireview_api',
        get_string('settings_aireview_api', 'quizaccess_tagproctoring'),
        '',
        'ollama',
        ['ollama' => 'Ollama', 'openai' => 'OpenAI compatible']
    ));
    foreach (['endpoint', 'model', 'maxframes', 'timeout', 'ffmpeg'] as $name) {
        $settings->add(new admin_setting_configtext(
            'quizaccess_tagproctoring/aireview_' . $name,
            get_string('settings_aireview_' . $name, 'quizaccess_tagproctoring'),
            get_string('settings_aireview_' . $name . '_desc', 'quizaccess_tagproctoring'),
            '',
            in_array($name, ['maxframes', 'timeout'], true) ? PARAM_INT : PARAM_TEXT
        ));
    }
    $settings->add(new admin_setting_configpasswordunmask(
        'quizaccess_tagproctoring/aireview_apikey',
        get_string('settings_aireview_apikey', 'quizaccess_tagproctoring'),
        '',
        ''
    ));

    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/aireview_test_link',
        '',
        html_writer::link(
            new moodle_url('/mod/quiz/accessrule/tagproctoring/aireviewtest.php'),
            get_string('aireviewtest_title', 'quizaccess_tagproctoring')
        )
    ));

    // General settings.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/general',
        get_string('settings_general', 'quizaccess_tagproctoring'),
        ''
    ));

    // Colours of the student and teacher pages of the plugin.
    $settings->add(new \quizaccess_tagproctoring\admin\setting_colour(
        'quizaccess_tagproctoring/colour_main',
        get_string('settings_colour_main', 'quizaccess_tagproctoring'),
        get_string('settings_colour_main_desc', 'quizaccess_tagproctoring'),
        \quizaccess_tagproctoring\local\brand_colours::MAIN
    ));
    $settings->add(new \quizaccess_tagproctoring\admin\setting_colour(
        'quizaccess_tagproctoring/colour_accent',
        get_string('settings_colour_accent', 'quizaccess_tagproctoring'),
        get_string('settings_colour_accent_desc', 'quizaccess_tagproctoring'),
        \quizaccess_tagproctoring\local\brand_colours::ACCENT
    ));

    // Enable room scan step (master switch — overrides per-quiz setting).
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/enableroomscan',
        get_string('settings_enableroomscan', 'quizaccess_tagproctoring'),
        get_string('settings_enableroomscan_desc', 'quizaccess_tagproctoring'),
        1
    ));

    // Default of "Require new room scan for each attempt" for exams; each exam can change it.
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/rescanperattempt',
        get_string('settings_rescanperattempt', 'quizaccess_tagproctoring'),
        get_string('settings_rescanperattempt_desc', 'quizaccess_tagproctoring'),
        1
    ));

    // Ask for an ID photo (master switch: overrides the per-quiz setting when off).
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/requireidphoto',
        get_string('settings_requireidphoto', 'quizaccess_tagproctoring'),
        get_string('settings_requireidphoto_desc', 'quizaccess_tagproctoring'),
        1
    ));

    // Default of "Blank sheet of paper allowed" for exams (build 2026121218); each exam can change it.
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/allowpaper',
        get_string('settings_allowpaper', 'quizaccess_tagproctoring'),
        get_string('settings_allowpaper_desc', 'quizaccess_tagproctoring'),
        0
    ));

    // Room scan demonstration film shown to students before they record (empty: an animated drawing).
    $settings->add(new admin_setting_configstoredfile(
        'quizaccess_tagproctoring/demovideo',
        get_string('settings_demovideo', 'quizaccess_tagproctoring'),
        get_string('settings_demovideo_desc', 'quizaccess_tagproctoring'),
        'demovideo',
        0,
        ['maxfiles' => 1, 'accepted_types' => ['.mp4', '.webm']]
    ));

    // Room scan duration: applies to every quiz that does not set its own.
    $settings->add(new \quizaccess_tagproctoring\admin\setting_seconds(
        'quizaccess_tagproctoring/scanduration',
        get_string('settings_scanduration', 'quizaccess_tagproctoring'),
        get_string('settings_scanduration_desc', 'quizaccess_tagproctoring', (object) [
            'min' => quizaccess_tagproctoring_limit('scan_min_seconds'),
            'max' => quizaccess_tagproctoring_limit('scan_max_seconds'),
        ]),
        QUIZACCESS_TAGPROCTORING_DEFAULT_SCAN_SECONDS,
        PARAM_RAW,
        6
    ));

    // Room scan video quality, "ask for a new scan" after fast movement, "Slow down" warning (build 2026121214).
    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/scanvideokbps',
        get_string('settings_scanvideokbps', 'quizaccess_tagproctoring'),
        get_string('settings_scanvideokbps_desc', 'quizaccess_tagproctoring', (object) [
            'min' => QUIZACCESS_TAGPROCTORING_MIN_SCAN_KBPS,
            'max' => QUIZACCESS_TAGPROCTORING_MAX_SCAN_KBPS,
        ]),
        QUIZACCESS_TAGPROCTORING_DEFAULT_SCAN_KBPS,
        PARAM_INT,
        QUIZACCESS_TAGPROCTORING_MIN_SCAN_KBPS,
        QUIZACCESS_TAGPROCTORING_MAX_SCAN_KBPS
    ));
    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/scanfastredo',
        get_string('settings_scanfastredo', 'quizaccess_tagproctoring'),
        get_string('settings_scanfastredo_desc', 'quizaccess_tagproctoring', (object) [
            'max' => QUIZACCESS_TAGPROCTORING_MAX_FAST_REDO_SECONDS,
        ]),
        QUIZACCESS_TAGPROCTORING_DEFAULT_FAST_REDO_SECONDS,
        PARAM_INT,
        0,
        QUIZACCESS_TAGPROCTORING_MAX_FAST_REDO_SECONDS
    ));
    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/scanroomturn',
        get_string('settings_scanroomturn', 'quizaccess_tagproctoring'),
        get_string('settings_scanroomturn_desc', 'quizaccess_tagproctoring', (object) [
            'max' => QUIZACCESS_TAGPROCTORING_MAX_ROOM_TURN,
        ]),
        QUIZACCESS_TAGPROCTORING_DEFAULT_ROOM_TURN,
        PARAM_INT,
        0,
        QUIZACCESS_TAGPROCTORING_MAX_ROOM_TURN
    ));
    $settings->add(new admin_setting_configselect(
        'quizaccess_tagproctoring/scanslowdown',
        get_string('settings_scanslowdown', 'quizaccess_tagproctoring'),
        get_string('settings_scanslowdown_desc', 'quizaccess_tagproctoring'),
        'medium',
        [
            'low' => get_string('settings_scanslowdown_low', 'quizaccess_tagproctoring'),
            'medium' => get_string('settings_scanslowdown_medium', 'quizaccess_tagproctoring'),
            'high' => get_string('settings_scanslowdown_high', 'quizaccess_tagproctoring'),
        ]
    ));

    // Retention days for videos and screenshots.
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/retentiondays',
        get_string('settings_retentiondays', 'quizaccess_tagproctoring'),
        get_string('settings_retentiondays_desc', 'quizaccess_tagproctoring'),
        30,
        PARAM_INT
    ));

    // Screenshot interval.
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/screenshotinterval',
        get_string('settings_screenshotinterval', 'quizaccess_tagproctoring'),
        get_string('settings_screenshotinterval_desc', 'quizaccess_tagproctoring'),
        0,
        PARAM_INT
    ));

    // Enable screenshots.
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/enablescreenshots',
        get_string('settings_enablescreenshots', 'quizaccess_tagproctoring'),
        get_string('settings_enablescreenshots_desc', 'quizaccess_tagproctoring'),
        1
    ));

    // Enable event tracking.
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/enableevents',
        get_string('settings_enableevents', 'quizaccess_tagproctoring'),
        get_string('settings_enableevents_desc', 'quizaccess_tagproctoring'),
        1
    ));

    // Browser-extension diagnostic (off by default; for the TEST site).
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/extensiondiag',
        get_string('settings_extensiondiag', 'quizaccess_tagproctoring'),
        get_string('settings_extensiondiag_desc', 'quizaccess_tagproctoring'),
        0
    ));

    // Email alerts for high-risk attempts.
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/emailalerts',
        get_string('settings_emailalerts', 'quizaccess_tagproctoring'),
        get_string('settings_emailalerts_desc', 'quizaccess_tagproctoring'),
        1
    ));

    // Optional fixed recipients for post-attempt alert emails.
    $settings->add(new admin_setting_configtextarea(
        'quizaccess_tagproctoring/emailrecipients',
        get_string('settings_emailrecipients', 'quizaccess_tagproctoring'),
        get_string('settings_emailrecipients_desc', 'quizaccess_tagproctoring'),
        '',
        PARAM_TEXT
    ));

    // Max screenshots per attempt.
    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/maxscreenshots',
        get_string('settings_maxscreenshots', 'quizaccess_tagproctoring'),
        get_string('settings_maxscreenshots_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        1,
        PHP_INT_MAX
    ));

    // Max suspicious events per attempt.
    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/maxevents',
        get_string('settings_maxevents', 'quizaccess_tagproctoring'),
        get_string('settings_maxevents_desc', 'quizaccess_tagproctoring'),
        500,
        PARAM_INT,
        1,
        PHP_INT_MAX
    ));

    // Which suspicious events take a screenshot (all by default).
    $screenshotevents = [
        'tabswitch', 'windowblur', 'contextmenu', 'copypaste', 'devtools', 'fullscreenexit',
        'screensharestop', 'multiplescreen', 'faceaway', 'faceturn', 'multiplefaces', 'writingtool',
        'aiextension', 'faceturnrepeat',
    ];
    $eventoptions = [];
    $eventdefaults = [];
    foreach ($screenshotevents as $eventname) {
        $eventoptions[$eventname] = get_string('violation_' . $eventname, 'quizaccess_tagproctoring');
        $eventdefaults[$eventname] = 1;
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'quizaccess_tagproctoring/screenshotevents',
        get_string('settings_screenshotevents', 'quizaccess_tagproctoring'),
        get_string('settings_screenshotevents_desc', 'quizaccess_tagproctoring'),
        $eventdefaults,
        $eventoptions
    ));

    // Minimum seconds between two screenshots of one attempt (client and server).
    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/screenshotmingap',
        get_string('settings_screenshotmingap', 'quizaccess_tagproctoring'),
        get_string('settings_screenshotmingap_desc', 'quizaccess_tagproctoring'),
        2,
        PARAM_INT,
        1,
        PHP_INT_MAX
    ));

    // Detection settings.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/detection_heading',
        get_string('settings_detection', 'quizaccess_tagproctoring'),
        ''
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/ai_confidence_threshold',
        get_string('settings_ai_confidence_threshold', 'quizaccess_tagproctoring'),
        get_string('settings_ai_confidence_threshold_desc', 'quizaccess_tagproctoring'),
        get_string('settings_ai_confidence_threshold_default', 'quizaccess_tagproctoring'),
        PARAM_FLOAT,
        0.01,
        1
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/ai_min_detections',
        get_string('settings_ai_min_detections', 'quizaccess_tagproctoring'),
        get_string('settings_ai_min_detections_desc', 'quizaccess_tagproctoring'),
        3,
        PARAM_INT,
        1,
        PHP_INT_MAX
    ));

    // Build 2026121218: one wrong picture no longer flags the room scan.
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/ai_consecutive_checks',
        get_string('settings_ai_consecutive_checks', 'quizaccess_tagproctoring'),
        get_string('settings_ai_consecutive_checks_desc', 'quizaccess_tagproctoring'),
        2,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/ai_clear_phone_confidence',
        get_string('settings_ai_clear_phone_confidence', 'quizaccess_tagproctoring'),
        get_string('settings_ai_clear_phone_confidence_desc', 'quizaccess_tagproctoring'),
        '0.6',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtextarea(
        'quizaccess_tagproctoring/ai_flagged_objects',
        get_string('settings_ai_flagged_objects', 'quizaccess_tagproctoring'),
        get_string('settings_ai_flagged_objects_desc', 'quizaccess_tagproctoring'),
        get_string('settings_ai_flagged_objects_default', 'quizaccess_tagproctoring'),
        PARAM_TEXT
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/faceturn_sensitivity',
        get_string('settings_faceturn_sensitivity', 'quizaccess_tagproctoring'),
        get_string('settings_faceturn_sensitivity_desc', 'quizaccess_tagproctoring'),
        get_string('settings_faceturn_sensitivity_default', 'quizaccess_tagproctoring'),
        PARAM_FLOAT,
        0.01,
        1
    ));

    // Timings and limits — every interval, delay and size used by the in-exam monitor.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/timings_heading',
        get_string('settings_timings', 'quizaccess_tagproctoring'),
        get_string('settings_timings_desc', 'quizaccess_tagproctoring')
    ));
    $tuningranges = [
        'face_check_interval' => [1, 60],
        'face_away_seconds' => [1, 3600],
        'face_turn_seconds' => [1, 3600],
        'face_turn_long_seconds' => [0, 3600],
        'face_turn_repeat_count' => [0, 100],
        'face_turn_repeat_minutes' => [0, 1440],
        'second_face_min_percent' => [0, 100],
        'alive_seconds' => [0, 60],
        'multiplefaces_seconds' => [1, 3600],
        'face_alert_cooldown' => [1, 3600],
        'devtools_check_interval' => [1, 3600],
        'multiplescreen_wait' => [1, 3600],
        'event_dedupe_seconds' => [0, 3600],
        'max_event_screenshots' => [0, 100000],
        'maxevents_per_hour' => [0, 100000],
        'maxscreenshots_per_hour' => [0, 3600],
        'screenshot_width' => [320, 1920],
        'webcam_width' => [160, 1920],
        'screenshot_quality' => [1, 100],
        'devtools_size_threshold' => [1, 5000],
        'frame_cache_ms' => [500, 10000],
        'sync_interval_ms' => [500, 10000],
        'event_shot_grace_ms' => [0, 5000],
        'scan_countdown_seconds' => [0, 30],
        'selfie_min_face_ratio' => [0.01, 0.5],
        'min_brightness' => [0, 128],
        'min_brightness_idphoto' => [0, 128],
        'idbox_change_threshold' => [0, 255],
        'idbox_changed_ratio' => [0, 1],
        'idbox_edge_min' => [0, 255],
        'selfie_max_face_y' => [0.3, 1],
        'report_shot_match_seconds' => [5, 600],
    ];
    foreach (quizaccess_tagproctoring_timing_defaults() as $timingname => $timingdefault) {
        if ($timingname === 'alive_seconds') {
            $choices = [0 => '0'] + array_combine(range(10, 60), range(10, 60));
            $settings->add(new admin_setting_configselect(
                'quizaccess_tagproctoring/' . $timingname,
                get_string('settings_' . $timingname, 'quizaccess_tagproctoring'),
                get_string('settings_' . $timingname . '_desc', 'quizaccess_tagproctoring'),
                $timingdefault,
                $choices
            ));
            continue;
        }
        if (!isset($tuningranges[$timingname])) {
            debugging('Missing tuning range for ' . $timingname, DEBUG_DEVELOPER);
            $tuningranges[$timingname] = [0, 1];
        }
        $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
            'quizaccess_tagproctoring/' . $timingname,
            get_string('settings_' . $timingname, 'quizaccess_tagproctoring'),
            get_string('settings_' . $timingname . '_desc', 'quizaccess_tagproctoring'),
            $timingdefault,
            is_float($timingdefault) ? PARAM_FLOAT : PARAM_INT,
            $tuningranges[$timingname][0],
            $tuningranges[$timingname][1]
        ));
    }

    // Server-side limits.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/limits_heading',
        get_string('settings_limits', 'quizaccess_tagproctoring'),
        get_string('settings_limits_desc', 'quizaccess_tagproctoring')
    ));
    $limitranges = [
        'max_image_bytes' => [1, 1073741824],
        'max_video_bytes' => [1, 1073741824],
        'max_image_pixels' => [1, 100000000],
        's3_presigned_seconds' => [60, 3600],
        's3_timeout_seconds' => [30, 3600],
        's3_connect_timeout_seconds' => [5, 120],
        'scan_min_seconds' => [1, 3599],
        'scan_max_seconds' => [2, 3600],
    ];
    foreach (quizaccess_tagproctoring_limit_defaults() as $limitname => $limitdefault) {
        $class = in_array($limitname, ['scan_min_seconds', 'scan_max_seconds'], true)
            ? \quizaccess_tagproctoring\admin\setting_scan_limit::class
            : \quizaccess_tagproctoring\admin_setting_range::class;
        $settings->add(new $class(
            'quizaccess_tagproctoring/' . $limitname,
            get_string('settings_' . $limitname, 'quizaccess_tagproctoring'),
            get_string('settings_' . $limitname . '_desc', 'quizaccess_tagproctoring'),
            $limitdefault,
            PARAM_INT,
            $limitranges[$limitname][0],
            $limitranges[$limitname][1]
        ));
    }

    // Risk scoring settings.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/risk_heading',
        get_string('settings_risk', 'quizaccess_tagproctoring'),
        get_string('settings_risk_desc', 'quizaccess_tagproctoring')
    ));

    $settings->add(new \quizaccess_tagproctoring\admin\setting_risk_threshold(
        'quizaccess_tagproctoring/risk_threshold_high',
        get_string('settings_risk_threshold_high', 'quizaccess_tagproctoring'),
        get_string('settings_risk_threshold_high_desc', 'quizaccess_tagproctoring'),
        50,
        PARAM_INT,
        1,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin\setting_risk_threshold(
        'quizaccess_tagproctoring/risk_threshold_medium',
        get_string('settings_risk_threshold_medium', 'quizaccess_tagproctoring'),
        get_string('settings_risk_threshold_medium_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        1,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_screenshare',
        get_string('settings_risk_score_screenshare', 'quizaccess_tagproctoring'),
        '',
        50,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_multiplescreen',
        get_string('settings_risk_score_multiplescreen', 'quizaccess_tagproctoring'),
        '',
        50,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_fullscreenexit',
        get_string('settings_risk_score_fullscreenexit', 'quizaccess_tagproctoring'),
        '',
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_tabswitch',
        get_string('settings_risk_score_tabswitch', 'quizaccess_tagproctoring'),
        '',
        10,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_visibilityhidden',
        get_string('settings_risk_score_visibilityhidden', 'quizaccess_tagproctoring'),
        '',
        10,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_copypaste',
        get_string('settings_risk_score_copypaste', 'quizaccess_tagproctoring'),
        '',
        10,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_writingtool',
        get_string('settings_risk_score_writingtool', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_writingtool_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_aiextension',
        get_string('settings_risk_score_aiextension', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_aiextension_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_faceturnrepeat',
        get_string('settings_risk_score_faceturnrepeat', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_faceturnrepeat_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_devtools',
        get_string('settings_risk_score_devtools', 'quizaccess_tagproctoring'),
        '',
        5,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_suspicious_scan',
        get_string('settings_risk_score_suspicious_scan', 'quizaccess_tagproctoring'),
        '',
        30,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_multiplefaces',
        get_string('settings_risk_score_multiplefaces', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_multiplefaces_desc', 'quizaccess_tagproctoring'),
        40,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_noface',
        get_string('settings_risk_score_noface', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_noface_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_faceaway',
        get_string('settings_risk_score_faceaway', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_faceaway_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_capabilitywarning',
        get_string('settings_risk_score_capabilitywarning', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_capabilitywarning_desc', 'quizaccess_tagproctoring'),
        20,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_facematch_mismatch',
        get_string('settings_risk_score_facematch_mismatch', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_facematch_mismatch_desc', 'quizaccess_tagproctoring'),
        40,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new \quizaccess_tagproctoring\admin_setting_range(
        'quizaccess_tagproctoring/risk_score_facematch_unknown',
        get_string('settings_risk_score_facematch_unknown', 'quizaccess_tagproctoring'),
        get_string('settings_risk_score_facematch_unknown_desc', 'quizaccess_tagproctoring'),
        10,
        PARAM_INT,
        0,
        100
    ));

    $settings->add(new admin_setting_configselect(
        'quizaccess_tagproctoring/storage_backend',
        get_string('settings_storage_backend', 'quizaccess_tagproctoring'),
        get_string('settings_storage_backend_desc', 'quizaccess_tagproctoring'),
        'moodle',
        [
            'moodle' => get_string('storage_backend_moodle', 'quizaccess_tagproctoring'),
            's3' => get_string('storage_backend_s3', 'quizaccess_tagproctoring'),
            'dropbox' => get_string('storage_backend_dropbox', 'quizaccess_tagproctoring'),
        ]
    ));

    // Object store (S3-compatible) for room-scan videos, selfies, ID photos and screenshots.
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/s3heading',
        get_string('settings_s3_heading', 'quizaccess_tagproctoring'),
        get_string('settings_s3_heading_desc', 'quizaccess_tagproctoring')
    ));
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/s3_endpoint',
        get_string('settings_s3_endpoint', 'quizaccess_tagproctoring'),
        get_string('settings_s3_endpoint_desc', 'quizaccess_tagproctoring'),
        '',
        '/^$|' . substr(\quizaccess_tagproctoring\local\s3_store::ENDPOINT_PATTERN, 1)
    ));
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/s3_region',
        get_string('settings_s3_region', 'quizaccess_tagproctoring'),
        get_string('settings_s3_region_desc', 'quizaccess_tagproctoring'),
        'eu-west-2',
        PARAM_ALPHANUMEXT
    ));
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/s3_bucket',
        get_string('settings_s3_bucket', 'quizaccess_tagproctoring'),
        '',
        '',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/s3_key',
        get_string('settings_s3_key', 'quizaccess_tagproctoring'),
        '',
        '',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configpasswordunmask(
        'quizaccess_tagproctoring/s3_secret',
        get_string('settings_s3_secret', 'quizaccess_tagproctoring'),
        '',
        ''
    ));
    $settings->add(new admin_setting_configcheckbox(
        'quizaccess_tagproctoring/s3_pathstyle',
        get_string('settings_s3_pathstyle', 'quizaccess_tagproctoring'),
        get_string('settings_s3_pathstyle_desc', 'quizaccess_tagproctoring'),
        1
    ));
    $settings->add(new admin_setting_configtext(
        'quizaccess_tagproctoring/s3_prefix',
        get_string('settings_s3_prefix', 'quizaccess_tagproctoring'),
        get_string('settings_s3_prefix_desc', 'quizaccess_tagproctoring'),
        'proctoring',
        PARAM_PATH
    ));
    // Connection test button (a link: the settings page is already one big form).
    $settings->add(new admin_setting_description(
        'quizaccess_tagproctoring/s3_test',
        get_string('settings_s3_test', 'quizaccess_tagproctoring'),
        html_writer::link(
            new moodle_url('/mod/quiz/accessrule/tagproctoring/s3_test.php', ['sesskey' => sesskey()]),
            get_string('s3test_button', 'quizaccess_tagproctoring'),
            ['class' => 'btn btn-secondary mb-2']
        ) . html_writer::div(get_string('settings_s3_test_desc', 'quizaccess_tagproctoring'), 'form-text text-muted')
    ));
    $settings->add(new admin_setting_heading(
        'quizaccess_tagproctoring/dropboxheading',
        get_string('settings_dropbox_heading', 'quizaccess_tagproctoring'),
        get_string('settings_dropbox_heading_desc', 'quizaccess_tagproctoring')
    ));
    foreach (['dropbox_appkey', 'dropbox_folder'] as $name) {
        $settings->add(new admin_setting_configtext(
            'quizaccess_tagproctoring/' . $name,
            get_string('settings_' . $name, 'quizaccess_tagproctoring'),
            '',
            $name === 'dropbox_folder' ? 'proctoring' : '',
            PARAM_TEXT
        ));
    }
    $settings->add(new admin_setting_configpasswordunmask(
        'quizaccess_tagproctoring/dropbox_appsecret',
        get_string('settings_dropbox_appsecret', 'quizaccess_tagproctoring'),
        '',
        ''
    ));
    $plugin = 'quizaccess_tagproctoring';
    $account = (string) get_config($plugin, 'dropbox_account');
    $callback = $CFG->wwwroot . '/mod/quiz/accessrule/tagproctoring/dropbox_callback.php';
    $status = $account !== ''
        ? get_string('dropbox_connected', $plugin, s($account)) : get_string('dropbox_not_connected', $plugin);
    if ($account !== '') {
        $action = html_writer::link(new moodle_url(
            '/mod/quiz/accessrule/tagproctoring/dropbox_disconnect.php',
            ['sesskey' => sesskey()]
        ), get_string('dropbox_disconnect', $plugin), ['class' => 'btn btn-secondary']);
    } else {
        $action = html_writer::link(new moodle_url(
            '/mod/quiz/accessrule/tagproctoring/dropbox_connect.php',
            ['sesskey' => sesskey()]
        ), get_string('dropbox_connect', $plugin), ['class' => 'btn btn-secondary']);
    }
    $info = html_writer::div(get_string('dropbox_redirect_uri', $plugin) . ': ' . html_writer::tag('code', s($callback)));
    $info .= html_writer::div($status) . $action . ' ';
    $info .= html_writer::link(new moodle_url(
        '/mod/quiz/accessrule/tagproctoring/dropbox_test.php',
        ['sesskey' => sesskey()]
    ), get_string('dropboxtest_title', $plugin), ['class' => 'btn btn-secondary']);
    $settings->add(new admin_setting_description('quizaccess_tagproctoring/dropbox_status', '', $info));
}
