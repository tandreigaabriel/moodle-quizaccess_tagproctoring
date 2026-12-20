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
 * AJAX: show or start the AI review of one attempt (proctoring report).
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');

use quizaccess_tagproctoring\local\request_guard;

ob_start();
header('Content-Type: application/json');

try {
    require_login();
    request_guard::require_post();
    require_sesskey();

    $attemptid = request_guard::post_param('attemptid', PARAM_INT);
    $action = request_guard::post_param('action', PARAM_ALPHA);

    $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid, 'preview' => 0], '*', MUST_EXIST);
    $cm = get_coursemodule_from_instance('quiz', $attempt->quiz, 0, false, MUST_EXIST);
    $context = context_module::instance($cm->id, MUST_EXIST);
    $PAGE->set_context($context);
    $PAGE->set_url(new moodle_url('/mod/quiz/accessrule/tagproctoring/aireview.php'));
    require_capability('quizaccess/tagproctoring:viewreport', $context);
    $canmanage = has_capability('quizaccess/tagproctoring:manage', $context);

    if ($action === 'start') {
        require_capability('quizaccess/tagproctoring:manage', $context);
        \quizaccess_tagproctoring\local\aireview_runs::start($attempt);
    }

    $data = \quizaccess_tagproctoring\output\aireview_report::data($attempt, $context, $canmanage);
    $html = $OUTPUT->render_from_template('quizaccess_tagproctoring/aireview_report', $data);

    ob_end_clean();
    echo json_encode([
        'status' => 'ok',
        'html' => $html,
        'ai' => ['state' => $data['state'], 'label' => $data['label'],
            'effect' => $data['effect'], 'note' => $data['note']],
    ]);
} catch (Throwable $e) {
    ob_end_clean();
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => get_string('error_general', 'quizaccess_tagproctoring')]);
}
exit;
