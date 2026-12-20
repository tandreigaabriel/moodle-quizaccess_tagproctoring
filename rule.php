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
 * Quiz access rule class for TAG Proctoring.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');

if (class_exists('\mod_quiz\local\access_rule_base')) {
    class_alias('\mod_quiz\local\access_rule_base', '\quizaccess_tagproctoring_parent_class_alias');
    class_alias('\mod_quiz\form\preflight_check_form', '\quizaccess_tagproctoring_preflight_form_alias');
} else {
    require_once($CFG->dirroot . '/mod/quiz/accessrule/accessrulebase.php');
    class_alias('\quiz_access_rule_base', '\quizaccess_tagproctoring_parent_class_alias');
    class_alias('\mod_quiz_preflight_check_form', '\quizaccess_tagproctoring_preflight_form_alias');
}

/**
 * TAG Proctoring access rule.
 *
 * Handles quiz access restrictions and preflight checks.
 */
class quizaccess_tagproctoring extends quizaccess_tagproctoring_parent_class_alias
{
    /**
     * Add settings fields to quiz form.
     *
     * @param mod_quiz_mod_form $quizform
     * @param MoodleQuickForm $mform
     */
    public static function add_settings_form_fields(mod_quiz_mod_form $quizform, MoodleQuickForm $mform) {
        global $DB;

        // Load existing saved settings so the form shows current values when editing.
        $existing = null;
        $quizid = $quizform->get_instance();
        if ($quizid) {
            $existing = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quizid]);
        }

        $licstatus = \quizaccess_tagproctoring\license::get_status();
        $licensed = !in_array($licstatus, [
            \quizaccess_tagproctoring\license::STATUS_UNLICENSED,
            \quizaccess_tagproctoring\license::STATUS_EXPIRED,
        ]);

        if (!$licensed) {
            $mform->addElement('html', \html_writer::div(
                get_string('license_required_notice', 'quizaccess_tagproctoring'),
                'alert alert-warning'
            ));
        }

        $mform->addElement('advcheckbox', 'tagproctoring_enabled', get_string('enableproctor', 'quizaccess_tagproctoring'));
        $mform->setDefault('tagproctoring_enabled', $existing ? (int) $existing->enabled : 0);
        $mform->addElement(
            'static',
            'tagproctoring_pagesnote',
            '',
            get_string('enableproctor_pagesnote', 'quizaccess_tagproctoring')
        );

        $mform->addElement('advcheckbox', 'tagproctoring_enableroomscan', get_string('enableroomscan', 'quizaccess_tagproctoring'));
        $mform->setDefault('tagproctoring_enableroomscan', $existing ? (int) $existing->enableroomscan : 1);
        $mform->disabledIf('tagproctoring_enableroomscan', 'tagproctoring_enabled', 'notchecked');
        $siteroomscan = get_config('quizaccess_tagproctoring', 'enableroomscan');
        if ($siteroomscan !== false && !(int) $siteroomscan) {
            // Site master switch is off: this checkbox has no effect until an administrator turns it on.
            $mform->addElement(
                'static',
                'tagproctoring_roomscansiteoff',
                '',
                get_string('enableroomscan_siteoff', 'quizaccess_tagproctoring')
            );
        }

        $mform->addElement(
            'text',
            'tagproctoring_durationsec',
            get_string('duration', 'quizaccess_tagproctoring'),
            ['size' => 4]
        );

        // Empty (0) = follow the site setting "Room scan duration"; a number overrides it for this quiz only.
        $mform->setType('tagproctoring_durationsec', PARAM_RAW_TRIMMED);
        $mform->setDefault(
            'tagproctoring_durationsec',
            ($existing && (int) $existing->durationsec > 0) ? (int) $existing->durationsec : ''
        );
        if ($existing && (int) $existing->durationsec > 0) {
            $effective = quizaccess_tagproctoring_scan_duration((int) $existing->durationsec);
            if ($effective !== (int) $existing->durationsec) {
                $mform->addElement(
                    'static',
                    'tagproctoring_durationeffective',
                    '',
                    get_string('duration_effective', 'quizaccess_tagproctoring', $effective)
                );
                $mform->hideIf('tagproctoring_durationeffective', 'tagproctoring_enabled', 'notchecked');
                $mform->hideIf('tagproctoring_durationeffective', 'tagproctoring_enableroomscan', 'notchecked');
            }
        }
        $mform->disabledIf('tagproctoring_durationsec', 'tagproctoring_enabled', 'notchecked');
        $mform->disabledIf('tagproctoring_durationsec', 'tagproctoring_enableroomscan', 'notchecked');
        $mform->addElement(
            'static',
            'tagproctoring_durationnote',
            '',
            get_string('duration_sitedefault', 'quizaccess_tagproctoring', (object) [
                'seconds' => quizaccess_tagproctoring_site_scan_duration(),
                'minimum' => quizaccess_tagproctoring_limit('scan_min_seconds'),
                'maximum' => quizaccess_tagproctoring_limit('scan_max_seconds'),
            ])
        );

        $mform->addElement(
            'advcheckbox',
            'tagproctoring_rescanperattempt',
            get_string('rescanperattempt', 'quizaccess_tagproctoring')
        );
        $mform->addHelpButton('tagproctoring_rescanperattempt', 'rescanperattempt', 'quizaccess_tagproctoring');
        $mform->setDefault('tagproctoring_rescanperattempt', $existing
            ? (int) $existing->rescanperattempt : quizaccess_tagproctoring_site_rescan_default());
        $mform->disabledIf('tagproctoring_rescanperattempt', 'tagproctoring_enabled', 'notchecked');
        $mform->disabledIf('tagproctoring_rescanperattempt', 'tagproctoring_enableroomscan', 'notchecked');

        $mform->addElement('advcheckbox', 'tagproctoring_practicemode', get_string('practicemode', 'quizaccess_tagproctoring'));
        $mform->addHelpButton('tagproctoring_practicemode', 'practicemode', 'quizaccess_tagproctoring');
        $mform->setDefault('tagproctoring_practicemode', $existing ? (int) $existing->practicemode : 0);
        $mform->disabledIf('tagproctoring_practicemode', 'tagproctoring_enabled', 'notchecked');

        // ID photo step (on by default; some exams do not ask for an ID document).
        $mform->addElement(
            'advcheckbox',
            'tagproctoring_requireidphoto',
            get_string('requireidphoto', 'quizaccess_tagproctoring')
        );
        $mform->addHelpButton('tagproctoring_requireidphoto', 'requireidphoto', 'quizaccess_tagproctoring');
        $mform->setDefault('tagproctoring_requireidphoto', $existing ? (int) $existing->requireidphoto : 1);
        $mform->disabledIf('tagproctoring_requireidphoto', 'tagproctoring_enabled', 'notchecked');
        $siteidphoto = get_config('quizaccess_tagproctoring', 'requireidphoto');
        if ($siteidphoto !== false && !(int) $siteidphoto) {
            // Site master switch is off: this checkbox has no effect until an administrator turns it on.
            $mform->addElement(
                'static',
                'tagproctoring_idphotositeoff',
                '',
                get_string('requireidphoto_siteoff', 'quizaccess_tagproctoring')
            );
        }

        // Blank sheet of paper for working out (build 2026121218): it depends on the exam; new exams follow the
        // site default.
        $mform->addElement('advcheckbox', 'tagproctoring_allowpaper', get_string('allowpaper', 'quizaccess_tagproctoring'));
        $mform->addHelpButton('tagproctoring_allowpaper', 'allowpaper', 'quizaccess_tagproctoring');
        $mform->setDefault('tagproctoring_allowpaper', ($existing && isset($existing->allowpaper))
            ? (int) $existing->allowpaper : (int) get_config('quizaccess_tagproctoring', 'allowpaper'));
        $mform->disabledIf('tagproctoring_allowpaper', 'tagproctoring_enabled', 'notchecked');

        if (!$licensed) {
            $mform->freeze([
                'tagproctoring_practicemode',
                'tagproctoring_enabled',
                'tagproctoring_enableroomscan',
                'tagproctoring_durationsec',
                'tagproctoring_rescanperattempt',
                'tagproctoring_requireidphoto',
                'tagproctoring_allowpaper',
            ]);
        }
    }

    /**
     * Save plugin settings.
     *
     * @param stdClass $quiz
     */
    public static function save_settings($quiz) {
        global $DB;

        $record = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);

        // 0 = follow the site setting. A disabled field is not submitted: keep what was saved before.
        if (isset($quiz->tagproctoring_durationsec)) {
            $durationsec = max(0, (int) $quiz->tagproctoring_durationsec);
        } else {
            $durationsec = $record ? (int) $record->durationsec : 0;
        }

        // Not submitted while proctoring is off: keep what was saved before (new exam: the site setting), so the
        // site setting still counts when proctoring is switched on later. Without a room scan there is none to redo.
        if (isset($quiz->tagproctoring_rescanperattempt) || !empty($quiz->tagproctoring_enabled)) {
            $rescan = !empty($quiz->tagproctoring_rescanperattempt) ? 1 : 0;
        } else {
            $rescan = $record ? (int) $record->rescanperattempt : quizaccess_tagproctoring_site_rescan_default();
        }

        $data = (object) [
        'quizid'            => $quiz->id,
        'enabled'           => !empty($quiz->tagproctoring_enabled) ? 1 : 0,
        'enableroomscan'    => !empty($quiz->tagproctoring_enableroomscan) ? 1 : 0,
        'durationsec'       => $durationsec,
        'rescanperattempt'  => $rescan,
        'practicemode'      => isset($quiz->tagproctoring_practicemode) ? (int) !empty($quiz->tagproctoring_practicemode)
            : ($record ? (int) $record->practicemode : 0),
        // A disabled field is not submitted: keep what was saved before (default: ask for the ID photo).
        'requireidphoto'    => isset($quiz->tagproctoring_requireidphoto)
            ? (!empty($quiz->tagproctoring_requireidphoto) ? 1 : 0)
            : ($record ? (int) $record->requireidphoto : 1),
        // A disabled field is not submitted: keep what was saved before (default: the site setting).
        'allowpaper'        => isset($quiz->tagproctoring_allowpaper)
            ? (!empty($quiz->tagproctoring_allowpaper) ? 1 : 0)
            : (($record && isset($record->allowpaper)) ? (int) $record->allowpaper
                : (int) get_config('quizaccess_tagproctoring', 'allowpaper')),
        ];

        if ($record) {
            if (!empty($record->practicemode) && !$data->practicemode) {
                \quizaccess_tagproctoring\local\scan_record::require_new_check_after_practice((int) $quiz->id);
            }
            $data->id = $record->id;
            $DB->update_record('quizaccess_tagproctoring_settings', $data);
        } else {
            $DB->insert_record('quizaccess_tagproctoring_settings', $data);
        }
    }

    /**
     * A room scan duration entered in the quiz settings must be within the allowed range (empty = site setting).
     *
     * @param array $errors Errors so far.
     * @param array $data Submitted data.
     * @param array $files Uploaded files.
     * @param mod_quiz_mod_form $quizform The quiz form.
     * @return array Errors.
     */
    public static function validate_settings_form_fields(array $errors, array $data, $files, mod_quiz_mod_form $quizform) {
        if (empty($data['tagproctoring_enabled']) || empty($data['tagproctoring_enableroomscan'])) {
            return $errors;
        }
        $raw = trim((string) ($data['tagproctoring_durationsec'] ?? ''));
        if ($raw === '' || $raw === '0') {
            return $errors;
        }
        if (
            !preg_match('/^\d+$/', $raw) || (int) $raw < quizaccess_tagproctoring_limit('scan_min_seconds')
                || (int) $raw > quizaccess_tagproctoring_limit('scan_max_seconds')
        ) {
            $errors['tagproctoring_durationsec'] = get_string('error_scan_duration_range', 'quizaccess_tagproctoring', (object) [
                'min' => quizaccess_tagproctoring_limit('scan_min_seconds'),
                'max' => quizaccess_tagproctoring_limit('scan_max_seconds'),
            ]);
        }
        return $errors;
    }

    /**
     * Create access rule instance.
     *
     * @param quiz $quizobj
     * @param int $timenow
     * @param bool $canignoretimelimits
     * @return self|null
     */
    public static function make($quizobj, $timenow, $canignoretimelimits) {
        global $DB;

        $setting = $DB->get_record(
            'quizaccess_tagproctoring_settings',
            ['quizid' => $quizobj->get_quiz()->id]
        );

        if (empty($setting) || empty($setting->enabled)) {
            return null;
        }

        // Disable plugin if license is expired or not activated.
        $licstatus = \quizaccess_tagproctoring\license::get_status();
        if (
            $licstatus === \quizaccess_tagproctoring\license::STATUS_EXPIRED ||
            $licstatus === \quizaccess_tagproctoring\license::STATUS_UNLICENSED
        ) {
            return null;
        }

        return new self($quizobj, $timenow);
    }

    /**
     * Determine if preflight check is required.
     *
     * @param int $attemptid
     * @return bool
     */
    public function is_preflight_check_required($attemptid) {
        global $USER, $DB;

        if ($this->quizobj->is_preview_user()) {
            return false;
        }

        if (is_siteadmin($USER)) {
            return false;
        }

        if (has_capability('quizaccess/tagproctoring:bypassproctoring', $this->quizobj->get_context())) {
            return false;
        }

        $quizid = (int) $this->quizobj->get_quiz()->id;

        $scan = $DB->get_record(
            'quizaccess_tagproctoring_scan',
            [
            'quizid' => $quizid,
            'userid' => (int) $USER->id,
            ]
        );

        // Require preflight unless all required media items were collected.
        $quizsetting = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quizid]);
        $roomscanrequired = \quizaccess_tagproctoring\local\scan_record::room_scan_required($quizsetting);

        // Auto-rescan: a new attempt (attemptid=0) always requires the wizard when this is on.
        if ((int) $attemptid === 0 && $quizsetting && !empty($quizsetting->rescanperattempt)) {
            return true;
        }

        $scanok = !$roomscanrequired || !empty($scan->filename);

        // Teacher has requested the student perform a new scan (manual fallback).
        if ($scan && !empty($scan->needs_rescan)) {
            return true;
        }

        // The ID photo counts only when it is asked for (site switch + quiz setting).
        $idok = !empty($scan->idphoto_filename)
            || !\quizaccess_tagproctoring\local\scan_record::id_photo_required($quizid);
        if ($scan && $scanok && !empty($scan->selfie_filename) && $idok) {
            return false;
        }

        return true;
    }

    /**
     * Add the proctoring wizard HTML and hidden consent fields to the preflight form.
     *
     *
     * @param object $quizform The quiz preflight form object.
     * @param MoodleQuickForm $mform The Moodle quick form.
     * @param int $attemptid The attempt ID (0 for a new attempt).
     */
    public function add_preflight_check_form_fields($quizform, $mform, $attemptid) {
        global $DB, $PAGE, $OUTPUT, $USER;

        // Hidden fields set by JS before form submission.
        // advcheckbox generates both a hidden (value=0) and a visible checkbox (value=1).
        // recorder.js sets .checked=true on id_tagproctoring_consent before submit.
        $mform->addElement('advcheckbox', 'tagproctoring_consent', '', '', [], [0, 1]);
        $mform->setType('tagproctoring_consent', PARAM_BOOL);

        $mform->addElement('hidden', 'tagproctoring_complete', 0);
        $mform->setType('tagproctoring_complete', PARAM_INT);

        $quiz = $this->quizobj->get_quiz();

        // Render the wizard from the Mustache template.
        // Practice exam: a short welcome at the top of step 1.
        $wizardcontext = ['practice' => false, 'aireviewnotice' => quizaccess_tagproctoring_aireview_studentnotice()];
        $requireidphoto = \quizaccess_tagproctoring\local\scan_record::id_photo_required((int) $quiz->id);
        $wizardcontext['noid'] = !$requireidphoto;
        $wizardcontext['paperallowed'] = quizaccess_tagproctoring_paper_allowed((int) $quiz->id);
        if (\quizaccess_tagproctoring\local\scan_record::is_practice((int) $quiz->id)) {
            $wizardcontext['practice'] = true;
            $wizardcontext['practicehello'] = get_string(
                'wizard_practice_hello',
                'quizaccess_tagproctoring',
                $USER->firstname
            );
        }
        // Room scan demonstration film uploaded in the plugin settings (none: the animated drawing is shown).
        $demovideo = quizaccess_tagproctoring_demo_video_url();
        if ($demovideo !== '') {
            $wizardcontext['demovideo'] = $demovideo;
        }
        $wizardhtml = $OUTPUT->render_from_template('quizaccess_tagproctoring/wizard', $wizardcontext);

        $mform->addElement('html', $wizardhtml);

        // Moodle submit button and consent checkbox are hidden via styles.css (wizard controls submission).

        // Read per-quiz settings for room scan toggle and duration.
        $quizsetting = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quiz->id]);

        // Site master switch "Enable room scan step" + the quiz's own "Require room scan for this exam".
        $enableroomscan = \quizaccess_tagproctoring\local\scan_record::room_scan_required($quizsetting) ? 1 : 0;

        $scanduration = quizaccess_tagproctoring_scan_duration($quizsetting ? (int) $quizsetting->durationsec : 0);
        $scanvideo = quizaccess_tagproctoring_scan_video_settings();

        $aiconfidence = get_config('quizaccess_tagproctoring', 'ai_confidence_threshold');
        $aiconfidence = ($aiconfidence === false || $aiconfidence === '' || (float) $aiconfidence <= 0)
            ? 0.35 : (float) $aiconfidence;
        $rawflagged = get_config('quizaccess_tagproctoring', 'ai_flagged_objects');
        $flaggedobjects = $rawflagged
            ? array_values(array_filter(array_map('trim', explode("\n", $rawflagged))))
            : ['cell phone', 'book', 'tablet', 'remote', 'extra_person', 'laptop'];

        $config = [
                'quizid'         => (int) $quiz->id,
                'uploadurl'      => (new moodle_url(
                    '/mod/quiz/accessrule/tagproctoring/upload.php'
                ))->out(false),
                'selfieurl'      => (new moodle_url(
                    '/mod/quiz/accessrule/tagproctoring/selfie_upload.php'
                ))->out(false),
                'idphotourl'     => (new moodle_url(
                    '/mod/quiz/accessrule/tagproctoring/id_upload.php'
                ))->out(false),
                'vendorBase'     => (new moodle_url(
                    '/mod/quiz/accessrule/tagproctoring/vendor'
                ))->out(false),
                'enableRoomScan'  => $enableroomscan,
                'scanDuration'    => $scanduration,
                'scanVideoKbps'   => $scanvideo['videokbps'],
                'scanMaxBytes'    => $scanvideo['maxbytes'],
                'scanFastRedo'    => $scanvideo['fastredo'],
                'scanSlowLimit'   => $scanvideo['slowlimit'],
                'scanRoomTurn'    => $scanvideo['roomturn'],
                'scanConsecutive' => quizaccess_tagproctoring_scan_consecutive(),
                'scanClearPhone'  => quizaccess_tagproctoring_clear_phone_confidence(),
                'aiConfidence'    => $aiconfidence,
                'flaggedObjects'  => $flaggedobjects,
                'timings'         => quizaccess_tagproctoring_monitor_timings(),
                'requireIdPhoto'  => $requireidphoto ? 1 : 0,
                'behat'           => defined('BEHAT_SITE_RUNNING') ? 1 : 0,
        ];
        $mform->addElement('html', quizaccess_tagproctoring_json_config('recorder', $config));
        $PAGE->requires->js_call_amd('quizaccess_tagproctoring/recorder', 'init');
    }

    /**
     * Validate preflight check data.
     *
     * @param array $data
     * @param array $files
     * @param array $errors
     * @param int $attemptid
     * @return array
     */
    public function validate_preflight_check($data, $files, $errors, $attemptid) {
        global $DB, $USER;

        if (!empty($errors)) {
            return $errors;
        }

        // Tagproctoring consent is set by JS before form submission.
        if (empty($data['tagproctoring_consent'])) {
            $errors['tagproctoring_consent'] = get_string('required');
            return $errors;
        }

        $quizid = (int) $this->quizobj->get_quiz()->id;

        $scan = $DB->get_record(
            'quizaccess_tagproctoring_scan',
            [
            'quizid' => $quizid,
            'userid' => (int) $USER->id,
            ]
        );

        $quizsetting2 = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $quizid]);
        $roomscanrequired = \quizaccess_tagproctoring\local\scan_record::room_scan_required($quizsetting2);

        if ($roomscanrequired && (!$scan || empty($scan->filename))) {
            $errors['tagproctoring_complete'] =
            get_string('scanrequired', 'quizaccess_tagproctoring');
            return $errors;
        }

        if (empty($scan->selfie_filename)) {
            $errors['tagproctoring_complete'] =
            get_string('selfierequired', 'quizaccess_tagproctoring');
            return $errors;
        }

        if (empty($scan->idphoto_filename) && \quizaccess_tagproctoring\local\scan_record::id_photo_required($quizid)) {
            $errors['tagproctoring_complete'] =
            get_string('idphotorequired', 'quizaccess_tagproctoring');
            return $errors;
        }

        return $errors;
    }

    /**
     * The readiness check passed and the attempt is starting: lock the evidence to it.
     *
     * @param int|null $attemptid Current attempt id, null when the attempt is about to be created.
     */
    public function notify_preflight_check_passed($attemptid) {
        global $USER;

        if ($this->quizobj->is_preview_user() || is_siteadmin($USER)) {
            return;
        }
        if (has_capability('quizaccess/tagproctoring:bypassproctoring', $this->quizobj->get_context())) {
            return;
        }
        \quizaccess_tagproctoring\local\scan_record::mark_used(
            (int) $this->quizobj->get_quiz()->id,
            (int) $USER->id,
            (int) $attemptid
        );
    }

    /**
     * Setup attempt page JS.
     *
     *
     * @param moodle_page $page
     */
    public function setup_attempt_page($page) {
        global $DB, $USER;

        if (is_siteadmin($USER)) {
            return;
        }

        if (has_capability('quizaccess/tagproctoring:bypassproctoring', $this->quizobj->get_context())) {
            return;
        }

        $attemptid = $page->url->get_param('attempt');

        if (empty($attemptid)) {
            return;
        }

        // Moodle calls this on the review page too: monitor the exam only, never a student reading the results.
        $state = $DB->get_field('quiz_attempts', 'state', [
            'id' => (int) $attemptid,
            'quiz' => (int) $this->quizobj->get_quiz()->id,
            'userid' => (int) $USER->id,
        ]);
        if (!in_array($state, ['inprogress', 'overdue'], true)) {
            return;
        }

        \quizaccess_tagproctoring\local\scan_record::link_unused(
            (int) $this->quizobj->get_quiz()->id,
            (int) $USER->id,
            (int) $attemptid
        );

        // Periodic captures are off (0) unless the admin sets an interval.
        $rawinterval = get_config('quizaccess_tagproctoring', 'screenshotinterval');
        $interval = ($rawinterval === false) ? 0 : (int) $rawinterval;

        $rawss = get_config('quizaccess_tagproctoring', 'enablescreenshots');
        $enablescreenshots = ($rawss !== false) ? (int) $rawss : 1;

        if (\quizaccess_tagproctoring\local\scan_record::is_practice((int) $this->quizobj->get_quiz()->id)) {
            $enablescreenshots = 0;
            $interval = 0;
        }

        $rawev = get_config('quizaccess_tagproctoring', 'enableevents');
        $enableevents = ($rawev !== false) ? (int) $rawev : 1;

        $faceturnsensitivity = get_config('quizaccess_tagproctoring', 'faceturn_sensitivity');
        $faceturnsensitivity = ($faceturnsensitivity === false || $faceturnsensitivity === '' || (float) $faceturnsensitivity <= 0)
            ? 0.30 : (float) $faceturnsensitivity;

        $rawmaxscreenshots = get_config('quizaccess_tagproctoring', 'maxscreenshots');
        $maxscreenshots = ($rawmaxscreenshots === false || $rawmaxscreenshots === '' || (int) $rawmaxscreenshots <= 0)
            ? 20 : (int) $rawmaxscreenshots;

        $config = [
            'cmid'                => (int) $this->quizobj->get_cm()->id,
            'attemptid'           => (int) $attemptid,
            'interval'            => $interval,
            'maxscreenshots'      => $maxscreenshots,
            'enablescreenshots'   => $enablescreenshots,
            'enableevents'        => $enableevents,
            'faceTurnSensitivity' => $faceturnsensitivity,
            'screenshotEvents'    => quizaccess_tagproctoring_screenshot_events(),
            'extensionDiag'       => (int) get_config('quizaccess_tagproctoring', 'extensiondiag'),
            'screenshotMinGap'    => quizaccess_tagproctoring_screenshot_min_gap(),
            'timings'             => quizaccess_tagproctoring_monitor_timings(),
            'vendorBase'          => (new moodle_url(
                '/mod/quiz/accessrule/tagproctoring/vendor'
            ))->out(false),
        ];
        \quizaccess_tagproctoring\hook_callbacks::$monitorconfig = $config;
        $page->requires->js_call_amd('quizaccess_tagproctoring/monitor', 'init');
    }

    /**
     * Return plugin description for quiz page.
     *
     * @return array
     */
    public function description() {
        global $OUTPUT;

        $context = $this->quizobj->get_context();
        $quiz = $this->quizobj->get_quiz();
        $messages = [];

        if (\quizaccess_tagproctoring\local\scan_record::is_practice((int) $quiz->id)) {
            $messages[] = html_writer::div(get_string('practicemode_note', 'quizaccess_tagproctoring'), 'alert alert-info mt-2');
        }

        if (!has_capability('quizaccess/tagproctoring:viewreport', $context)) {
            return $messages;
        }

        $reporturl = quizaccess_tagproctoring_get_report_url(
            $quiz->course,
            $this->quizobj->get_cm()->id,
            $quiz->id
        );

        $icon = html_writer::tag('i', '', ['class' => 'fa fa-bar-chart mr-1']);

        $link = $OUTPUT->action_link(
            $reporturl,
            $icon . ' ' . get_string('report_link_label', 'quizaccess_tagproctoring'),
            null,
            ['class' => 'btn btn-outline-primary btn-sm']
        );

        $messages[] = html_writer::div($link, 'mt-2');
        return $messages;
    }
}
