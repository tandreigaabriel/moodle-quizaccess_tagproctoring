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
 * Dropbox storage connection test, run from the plugin's admin settings.
 *
 * Uses the saved settings: uploads, lists, downloads (presigned link) and deletes a small test object.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use quizaccess_tagproctoring\local\dropbox_store;

require_login();
$context = context_system::instance();
require_capability('moodle/site:config', $context);
require_sesskey();

$plg = 'quizaccess_tagproctoring';
$url = new moodle_url('/mod/quiz/accessrule/tagproctoring/dropbox_test.php');
$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'modsettingsquizcattagproctoring']);

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('dropboxtest_title', $plg));
$PAGE->set_heading($SITE->fullname);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('dropboxtest_title', $plg));

// The settings being tested (never the secret).
$accesskey = (string) get_config($plg, 'dropbox_appkey');
$maskedkey = str_repeat('•', strlen($accesskey));
$summary = [
    get_string('settings_dropbox_appkey', $plg) => $maskedkey,
    get_string('settings_dropbox_folder', $plg) => (string) get_config($plg, 'dropbox_folder'),
    get_string('dropbox_account', $plg) => (string) get_config($plg, 'dropbox_account'),
];
$table = new html_table();
$table->attributes['class'] = 'generaltable table-sm w-auto';
foreach ($summary as $label => $value) {
    $table->data[] = [html_writer::tag('strong', s($label)), s($value)];
}
echo $OUTPUT->heading(get_string('s3test_settings_used', $plg), 4);
echo html_writer::table($table);

$missing = dropbox_store::missing_settings();
if ($missing) {
    $labels = array_map(fn($name) => get_string('settings_' . $name, $plg), $missing);
    echo $OUTPUT->notification(get_string('dropboxtest_missing', $plg, implode(', ', $labels)), 'error');
} else {
    $steps = dropbox_store::from_config(false)->check();
    $allok = !in_array(false, array_column($steps, 'ok'), true) && !in_array(null, array_column($steps, 'ok'), true);

    if ($allok && \quizaccess_tagproctoring\local\media_stores::backend() === 'dropbox') {
        echo $OUTPUT->notification(get_string('dropboxtest_ok', $plg), 'success');
    } else if ($allok) {
        echo $OUTPUT->notification(get_string('dropboxtest_ok_disabled', $plg), 'warning');
    } else {
        echo $OUTPUT->notification(get_string('dropboxtest_fail', $plg), 'error');
    }

    $results = new html_table();
    $results->attributes['class'] = 'generaltable';
    $results->head = [
        get_string('s3test_col_step', $plg),
        get_string('s3test_col_result', $plg),
        get_string('s3test_col_details', $plg),
    ];
    $strman = get_string_manager();
    foreach ($steps as $step) {
        if ($step['ok'] === null) {
            $result = html_writer::span(get_string('s3test_result_skipped', $plg), 'badge bg-secondary');
        } else if ($step['ok']) {
            $result = html_writer::span(get_string('s3test_result_ok', $plg), 'badge bg-success');
        } else {
            $result = html_writer::span(get_string('s3test_result_failed', $plg), 'badge bg-danger');
        }
        $details = [];
        if ($step['ok'] === false) {
            $details[] = s(trim(($step['status'] ? get_string('s3test_http', $plg, $step['status']) . ' ' : '')
                . $step['code']));
            if ($step['message'] !== '') {
                $details[] = s($step['message']);
            }
            $hint = 's3test_hint_' . strtolower($step['code']);
            if ($step['code'] !== '' && $strman->string_exists($hint, $plg)) {
                $details[] = html_writer::tag('strong', get_string($hint, $plg));
            } else if ($step['status'] === 403) {
                $details[] = html_writer::tag('strong', get_string('s3test_hint_accessdenied', $plg));
            }
        }
        $results->data[] = [
            get_string('dropboxtest_step_' . $step['name'], $plg),
            $result,
            implode(html_writer::empty_tag('br'), $details),
        ];
    }
    echo html_writer::table($results);
}

echo html_writer::div(
    html_writer::link(
        new moodle_url($url, ['sesskey' => sesskey()]),
        get_string('s3test_again', $plg),
        ['class' => 'btn btn-primary me-2']
    ) . html_writer::link($settingsurl, get_string('s3test_back', $plg), ['class' => 'btn btn-secondary']),
    'mt-3'
);

echo $OUTPUT->footer();
