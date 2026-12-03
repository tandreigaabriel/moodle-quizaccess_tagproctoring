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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../../lib/behat/behat_base.php');

use Behat\Mink\Exception\ExpectationException;

/**
 * Steps for the TAG Proctoring readiness wizard.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_quizaccess_tagproctoring extends behat_base {
    /**
     * Create a finished attempt and synthetic evidence for the review report.
     *
     * @Given /^"(?P<user>[^"]*)" has a proctored attempt at "(?P<quiz>[^"]*)" with "(?P<n>\d+)" tab switches and a three-part room scan$/
     * @param string $user Username.
     * @param string $quiz Quiz name.
     * @param string $n Number of events.
     */
    public function proctored_attempt(string $user, string $quiz, string $n): void {
        global $DB;
        $student = $DB->get_record('user', ['username' => $user], '*', MUST_EXIST);
        $activity = $DB->get_record('quiz', ['name' => $quiz], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $activity->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        // Reuse a real attempt (made with "user ... has attempted ... with responses") so it shows in
        // the Grades report; otherwise create a bare finished attempt.
        $attemptid = $DB->get_field('quiz_attempts', 'id', ['quiz' => $activity->id, 'userid' => $student->id], IGNORE_MULTIPLE);
        if (!$attemptid) {
            $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', $context);
            $usage->set_preferred_behaviour('deferredfeedback');
            \question_engine::save_questions_usage_by_activity($usage);
            $attemptid = $DB->insert_record('quiz_attempts', (object) [
                'quiz' => $activity->id, 'userid' => $student->id, 'attempt' => 1, 'uniqueid' => $usage->get_id(),
                'layout' => '', 'state' => 'finished', 'timestart' => time() - 100, 'timefinish' => time() - 10,
            ]);
        }
        \quizaccess_tagproctoring\local\scan_record::upsert($activity->id, $student->id, [
            'attemptid' => $attemptid, 'filename' => 'roomscan.webm',
            'scan_parts' => \quizaccess_tagproctoring\local\scan_record::clean_scan_parts('{"room":0,"desk":10,"under":20}'),
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'quizaccess_tagproctoring', 'filearea' => 'roomscan',
            'itemid' => $student->id, 'filepath' => '/', 'filename' => 'roomscan.webm',
        ], 'synthetic video');
        for ($i = 0; $i < (int) $n; $i++) {
            $DB->insert_record('quizaccess_tagproctoring_events', (object) [
                'quizid' => $activity->id, 'userid' => $student->id, 'attemptid' => $attemptid,
                'timecreated' => time() - 90 + $i, 'eventtype' => 'tabswitch',
            ]);
        }
    }

    /**
     * Mark a student's attempt valid.
     *
     * @Given /^the proctoring attempt of "(?P<user>[^"]*)" at "(?P<quiz>[^"]*)" is marked valid$/
     * @param string $user Username.
     * @param string $quiz Quiz name.
     */
    public function mark_attempt_valid(string $user, string $quiz): void {
        global $DB, $USER;
        $student = $DB->get_record('user', ['username' => $user], '*', MUST_EXIST);
        $activity = $DB->get_record('quiz', ['name' => $quiz], '*', MUST_EXIST);
        $attempt = $DB->get_record('quiz_attempts', ['quiz' => $activity->id, 'userid' => $student->id], '*', MUST_EXIST);
        \quizaccess_tagproctoring\local\scan_record::set_override((int) $attempt->id, true, (int) $USER->id);
    }

    /**
     * Click "Next" through every exam rule slide and accept the last one ("I Agree & Continue").
     *
     * @Given /^I accept the proctoring exam rules$/
     */
    public function i_accept_the_proctoring_exam_rules(): void {
        $this->ensure_element_is_visible('#tagwiz-rules-next', 'css_element');
        $slides = count($this->getSession()->getPage()->findAll('css', '#tagwiz-rule-slides .tagwiz-rule-slide'));
        if ($slides === 0) {
            throw new ExpectationException('No exam rule slides found in the proctoring wizard.', $this->getSession());
        }
        for ($i = 0; $i < $slides; $i++) {
            $this->execute('behat_general::i_click_on', ['#tagwiz-rules-next', 'css_element']);
        }
    }

    /**
     * Wait until the room scan timer shows "<elapsed>s / <total>s" (recording starts after a 5-second countdown).
     *
     * @Then /^the room scan timer should show a total of "(?P<total>\d+)" seconds$/
     * @param string $total Expected total seconds.
     */
    public function the_room_scan_timer_should_show_a_total_of_seconds(string $total): void {
        $expected = '/ ' . (int) $total . 's';
        try {
            $this->spin(
                function () use ($expected): bool {
                    $timer = $this->getSession()->getPage()->find('css', '#tagwiz-rs-timer');
                    return $timer && strpos($timer->getText(), $expected) !== false;
                },
                false,
                behat_base::get_extended_timeout()
            );
        } catch (Exception $e) {
            // Report what the wizard showed when the wait ran out, not before it started.
            throw new ExpectationException(
                'The room scan timer did not show "' . $expected . '" (timer: "' . $this->element_text('#tagwiz-rs-timer') .
                    '", status: "' . $this->element_text('#tagwiz-rs-status') . '").',
                $this->getSession()
            );
        }
    }

    /**
     * Open the room scan step directly when camera photos cannot be captured.
     *
     * @Given /^I go straight to the proctoring room scan step$/
     */
    public function i_go_straight_to_the_proctoring_room_scan_step(): void {
        $this->getSession()->wait(10000, 'typeof window.tagproctoringBehatRoomScan === "function"');
        $this->getSession()->executeScript('window.tagproctoringBehatRoomScan();');
        $this->ensure_element_is_visible('#tagwiz-rs-start', 'css_element');
    }

    /**
     * Text of the first element matching a CSS selector, or an empty string when it is missing.
     *
     * @param string $selector CSS selector.
     * @return string
     */
    private function element_text(string $selector): string {
        $node = $this->getSession()->getPage()->find('css', $selector);
        return $node ? trim($node->getText()) : '';
    }
}
