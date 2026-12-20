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
 * Background review of a submitted attempt.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\task;

/**
 * Scheduled summary selection; delivery is implemented separately.
 */
class aireview_summary extends \core\task\scheduled_task {
    /**
     * Return the task name.
     *
     * @return string Task name.
     */
    public function get_name(): string {
        return get_string('task_aireview_summary', 'quizaccess_tagproctoring');
    }

    /**
     * Send each eligible batch independently.
     */
    public function execute(): void {
        global $DB;
        $selector = new \quizaccess_tagproctoring\local\aireview_summary();
        foreach ($selector->ready_batches(time()) as $quizid => $attemptids) {
            try {
                $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
                $cm = get_coursemodule_from_instance('quiz', $quizid, $quiz->course, false, MUST_EXIST);
                $context = \context_module::instance($cm->id);
                $recipients = \quizaccess_tagproctoring\local\alert_recipients::get($context);
                if (!$recipients) {
                    mtrace('AI review summary: no recipients for quiz ' . $quizid);
                    $selector->mark_sent($attemptids);
                    continue;
                }
                $url = new \moodle_url('/mod/quiz/accessrule/tagproctoring/report.php', [
                    'cid' => $quiz->course, 'cmid' => $cm->id, 'qid' => $quizid,
                ]);
                [$subject, $body] = $selector->content($quiz, $attemptids, $url);
                $html = \html_writer::tag('div', nl2br(s($body)));
                $success = false;
                foreach ($recipients as $recipient) {
                    if ($recipient->id == -99) {
                        $sent = email_to_user($recipient, \core_user::get_noreply_user(), $subject, $body);
                    } else {
                        $message = new \core\message\message();
                        $message->component = 'quizaccess_tagproctoring';
                        $message->name = 'aireviewsummary';
                        $message->userfrom = \core_user::get_noreply_user();
                        $message->userto = $recipient;
                        $message->subject = $subject;
                        $message->fullmessage = $body;
                        $message->fullmessageformat = FORMAT_PLAIN;
                        $message->fullmessagehtml = $html;
                        $message->smallmessage = $subject;
                        $message->contexturl = $url->out(false);
                        $message->contexturlname = get_string('aireview_summary_report', 'quizaccess_tagproctoring');
                        $message->courseid = $quiz->course;
                        $message->notification = 1;
                        $sent = message_send($message);
                    }
                    $success = (bool) $sent || $success;
                }
                if ($success) {
                    $selector->mark_sent($attemptids);
                }
            } catch (\Throwable $e) {
                mtrace('AI review summary failed for quiz ' . $quizid . ': ' . $e->getMessage());
            }
        }
    }
}
