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
 * Delete attempt events AJAX endpoint for TAG Proctoring.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../../../config.php');

require_login();
\quizaccess_tagproctoring\local\request_guard::require_post();
require_sesskey();

$attemptid = \quizaccess_tagproctoring\local\request_guard::post_param('attemptid', PARAM_INT);

global $DB, $PAGE;

// Get attempt + context.
$attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], '*', MUST_EXIST);
$cm = get_coursemodule_from_instance('quiz', $attempt->quiz, 0, false, MUST_EXIST);
$context = context_module::instance($cm->id, MUST_EXIST);

// Set page context.
$PAGE->set_context($context);

// Capability check.
require_capability('quizaccess/tagproctoring:manage', $context);

// Delete.
$DB->delete_records('quizaccess_tagproctoring_events', ['attemptid' => $attemptid]);

// Status without the events: the room scan and the photo check still count.
require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
$scan = $DB->get_record('quizaccess_tagproctoring_scan', ['quizid' => $attempt->quiz, 'userid' => $attempt->userid]);
$risk = quizaccess_tagproctoring_calculate_attempt_risk(
    [],
    $scan && !empty($scan->scan_suspicious),
    ($scan && isset($scan->face_match_verified)) ? (int) $scan->face_match_verified : null
);

echo json_encode(['status' => 'ok', 'risk' => [
    'risk_score' => $risk['score'],
    'risk_level' => ['high' => 'invalid', 'medium' => 'review', 'low' => 'valid'][$risk['risk']],
]]);
die();
