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
 * Test the configured AI with a temporary image.
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
require_once(__DIR__ . '/lib.php');

require_login();
$context = context_system::instance();
require_capability('moodle/site:config', $context);
$plugin = 'quizaccess_tagproctoring';
$url = new moodle_url('/mod/quiz/accessrule/tagproctoring/aireviewtest.php');
$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('aireviewtest_title', $plugin));
$PAGE->set_heading($SITE->fullname);
$message = '';
$endpoint = trim((string) get_config($plugin, 'aireview_endpoint'));
$needsack = get_config($plugin, 'aireview_enabled') && filter_var($endpoint, FILTER_VALIDATE_URL)
    && quizaccess_tagproctoring_aireview_is_external($endpoint) && !get_config($plugin, 'aireview_external_ack');
if ($needsack) {
    $message = get_string('aireviewtest_external_ack', $plugin);
}
$messagetype = \core\output\notification::NOTIFY_ERROR;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $file = $_FILES['image'] ?? null;
    if (
        !$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 5 * 1024 * 1024 ||
            $file['size'] < 1 || !is_uploaded_file($file['tmp_name'])
    ) {
        $message = get_string('aireviewtest_invalid', $plugin);
    } else {
        $bytes = file_get_contents($file['tmp_name']);
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png'], true)) {
            $message = get_string('aireviewtest_invalid', $plugin);
        } else if (($config = quizaccess_tagproctoring_aireview_config()) === null) {
            $message = get_string($needsack ? 'aireviewtest_external_ack' : 'aireviewtest_missing', $plugin);
        } else {
            $start = microtime(true);
            try {
                $client = new \quizaccess_tagproctoring\local\aireview_client($config);
                $result = $client->analyse($bytes, $info['mime']);
                $values = (object) ['people' => $result['people'], 'faces' => $result['faces'],
                    'objects' => implode(', ', $result['objects']), 'seconds' => round(microtime(true) - $start, 1)];
                $message = get_string('aireviewtest_result', $plugin, $values);
                $messagetype = \core\output\notification::NOTIFY_SUCCESS;
            } catch (\Throwable $e) {
                $reason = $e->getMessage();
                if (!preg_match('/^(?:invalid_response|timeout|blocked|http_[0-9]{3})$/', $reason)) {
                    $reason = 'invalid_response';
                }
                $message = get_string('aireviewtest_error', $plugin, $reason);
            }
        }
        unset($bytes);
    }
}
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('aireviewtest_title', $plugin));
echo html_writer::tag('p', get_string('aireviewtest_description', $plugin));
if ($message !== '') {
    echo $OUTPUT->notification(s($message), $messagetype);
}
echo html_writer::start_tag('form', ['method' => 'post', 'enctype' => 'multipart/form-data', 'action' => $url]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::tag('label', get_string('aireviewtest_image', $plugin), ['for' => 'aiimage']);
echo html_writer::empty_tag('input', ['type' => 'file', 'id' => 'aiimage', 'name' => 'image',
    'accept' => 'image/jpeg,image/png', 'required' => 'required']);
echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary ms-2',
    'value' => get_string('aireviewtest_submit', $plugin)]);
echo html_writer::end_tag('form');
echo $OUTPUT->footer();
