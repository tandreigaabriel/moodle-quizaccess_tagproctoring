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
 * Hook callbacks for TAG Proctoring.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use core\hook\output\before_footer_html_generation;
use core\hook\output\before_standard_head_html_generation;

/**
 * Hook callback class.
 */
class hook_callbacks {
    /** @var array|null Configuration for the current attempt. */
    public static $monitorconfig = null;

    /**
     * Use the administrator's colours on the quiz pages (the plugin's own pages are there too).
     *
     * @param before_standard_head_html_generation $hook
     */
    public static function before_standard_head_html_generation(before_standard_head_html_generation $hook): void {
        global $PAGE;

        if (!$PAGE->has_set_url() || strpos($PAGE->url->get_path(), '/mod/quiz/') === false) {
            return;
        }
        $css = local\brand_colours::css();
        if ($css !== '') {
            $hook->add_html(\html_writer::tag('style', $css, ['id' => 'tagproctoring-colours']));
        }
    }

    /**
     * Inject proctoring status column into quiz overview report.
     *
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        global $PAGE, $DB;

        if (self::$monitorconfig !== null) {
            $hook->add_html(quizaccess_tagproctoring_json_config('monitor', self::$monitorconfig));
            self::$monitorconfig = null;
        }

        // Only act on the quiz overview report page.
        $path = $PAGE->url->get_path();
        if (substr($path, -strlen('/mod/quiz/report.php')) !== '/mod/quiz/report.php') {
            return;
        }

        $cmid = (int) $PAGE->url->get_param('id');
        if (!$cmid) {
            return;
        }

        $cm = get_coursemodule_from_id('quiz', $cmid);
        if (!$cm) {
            return;
        }

        $context = \context_module::instance($cm->id);
        if (!has_capability('quizaccess/tagproctoring:viewreport', $context)) {
            return;
        }

        // Only inject if proctoring is enabled for this quiz.
        $setting = $DB->get_record('quizaccess_tagproctoring_settings', ['quizid' => $cm->instance]);
        if (!$setting || empty($setting->enabled)) {
            return;
        }

        $ajaxurl = (new \moodle_url(
            '/mod/quiz/accessrule/tagproctoring/ajax_proctoring_status.php'
        ))->out(false);

        $reporturl = (new \moodle_url('/mod/quiz/accessrule/tagproctoring/report.php', [
            'cid'  => (int) $cm->course,
            'cmid' => $cmid,
            'qid'  => (int) $cm->instance,
        ]))->out(false);

        $config = [
                'cmid'      => $cmid,
                'ajaxurl'   => $ajaxurl,
                'sesskey'   => sesskey(),
                'reporturl' => $reporturl,
                'strings'   => [
                    'header' => get_string('grades_col_proctoring', 'quizaccess_tagproctoring'),
                    'high'   => get_string('grades_status_high', 'quizaccess_tagproctoring'),
                    'medium' => get_string('grades_status_medium', 'quizaccess_tagproctoring'),
                    'low'    => get_string('grades_status_low', 'quizaccess_tagproctoring'),
                    'notreviewed' => get_string('grades_status_notreviewed', 'quizaccess_tagproctoring'),
                ],
        ];
        $hook->add_html(quizaccess_tagproctoring_json_config('grades', $config));
        $PAGE->requires->js_call_amd('quizaccess_tagproctoring/grades_column', 'init');
    }
}
