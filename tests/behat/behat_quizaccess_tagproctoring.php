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
     * Check Grammarly detection and the plugin's own opt-out attributes in the wizard.
     *
     * @Then /^the Grammarly marker blocks the secure exam and its removal unblocks it$/
     */
    public function grammarly_marker_blocks_exam(): void {
        $this->ensure_element_is_visible('#tagwiz-rules-next', 'css_element');
        $session = $this->getSession();
        $session->executeScript("document.body.setAttribute('data-gramm', 'false');" .
            "document.body.setAttribute('data-gramm_editor', 'false');" .
            "document.body.setAttribute('data-enable-grammarly', 'false');");
        $session->wait(4000);
        if ($session->evaluateScript("document.getElementById('tagwiz-start-quiz').disabled")) {
            throw new ExpectationException('Opt-out attributes must not block the exam.', $session);
        }
        $session->executeScript("document.body.appendChild(document.createElement('grammarly-desktop-integration'));");
        if (
            !$session->wait(10000, "document.getElementById('tagwiz-start-quiz').disabled && " .
                "document.getElementById('tagwiz-rules-next').disabled && " .
                "Array.from(document.querySelectorAll('.tagwiz-aiext-block')).some(e => e.textContent.includes('Grammarly'))")
        ) {
            throw new ExpectationException('Grammarly did not block the exam with a notice.', $session);
        }
        $session->executeScript("document.querySelector('grammarly-desktop-integration').remove();");
        if (
            !$session->wait(10000, "!document.getElementById('tagwiz-start-quiz').disabled && " .
            "!document.getElementById('tagwiz-rules-next').disabled")
        ) {
            throw new ExpectationException('The exam remained blocked after removing Grammarly.', $session);
        }
    }

    /**
     * Create a finished attempt and synthetic evidence for the review report.
     *
     * @Given /^"(?P<user>[^"]*)" has a proctored attempt at "(?P<quiz>[^"]*)" with "(?P<n>\d+)" tab switches$/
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
                // The wizard first waits up to 30 s for the room check to be ready, then counts down.
                max(behat_base::get_extended_timeout(), 45)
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
     * Press "Test the sound" on the room scan step, whichever phase of the step is shown.
     *
     * @Given /^I test the room scan sound$/
     */
    public function i_test_the_room_scan_sound(): void {
        $this->getSession()->executeScript('document.getElementById("tagwiz-rs-testsound").click();');
    }

    /**
     * Wait until the browser really started a recorded voice file (not the chime that replaces a missing file).
     *
     * @Then /^the room scan voice "(?P<name>[a-z0-9]+)" should have played$/
     * @param string $name Voice name in amd/src/recorder.js (part1, part2, part3, end, redo, test).
     */
    public function the_room_scan_voice_should_have_played(string $name): void {
        $script = '(window.tagproctoringChimes || []).indexOf(' . json_encode($name . ':voice') . ') !== -1';
        if (!$this->getSession()->wait(45000, $script)) {
            $log = $this->getSession()->evaluateScript('return JSON.stringify(window.tagproctoringChimes || []);');
            throw new ExpectationException('Voice "' . $name . '" did not play. Sounds: ' . $log, $this->getSession());
        }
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

    /**
     * Mark the latest attempt of a student on a quiz as reviewed in the Proctoring Report (optionally as Valid).
     *
     * @Given /^the proctoring attempt of "(?P<username>[^"]*)" on "(?P<quizname>[^"]*)" is marked as reviewed( and valid)?$/
     * @param string $username Student username.
     * @param string $quizname Quiz name.
     * @param string $valid " and valid" when the attempt is also marked Valid.
     */
    public function the_proctoring_attempt_is_marked_as_reviewed(string $username, string $quizname, string $valid = ''): void {
        global $DB;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $quizid = $DB->get_field('quiz', 'id', ['name' => $quizname], MUST_EXIST);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid], 'attempt DESC', 'id', 0, 1);
        if (!$attempts) {
            throw new ExpectationException("No attempt of $username on $quizname.", $this->getSession());
        }
        $DB->insert_record('quizaccess_tagproctoring_overrides', (object) [
            'attemptid' => (int) reset($attempts)->id,
            'valid_override' => $valid ? 1 : 0,
            'overriddenby' => 2,
            'timecreated' => time(),
            'reviewed' => 1,
            'reviewedby' => 2,
            'timereviewed' => time(),
        ]);
    }

    /**
     * Log a proctoring event on the latest attempt of a student (as the browser monitor would).
     *
     * @Given /^the proctoring monitor logged "(?P<eventtype>[a-z]+)" for "(?P<username>[^"]*)" on "(?P<quizname>[^"]*)"$/
     * @param string $eventtype Event type.
     * @param string $username Student username.
     * @param string $quizname Quiz name.
     */
    public function the_proctoring_monitor_logged(string $eventtype, string $username, string $quizname): void {
        global $DB;
        $userid = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $quizid = $DB->get_field('quiz', 'id', ['name' => $quizname], MUST_EXIST);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid], 'attempt DESC', 'id', 0, 1);
        if (!$attempts) {
            throw new ExpectationException("No attempt of $username on $quizname.", $this->getSession());
        }
        $DB->insert_record('quizaccess_tagproctoring_events', (object) [
            'quizid' => $quizid, 'userid' => $userid, 'attemptid' => (int) reset($attempts)->id,
            'timecreated' => time(), 'eventtype' => $eventtype, 'detail' => '',
        ]);
    }

    /**
     * Store finished AI review results for a student's attempt (no AI service is called).
     *
     * @Given /^the AI review of "(?P<user>[^"]*)" on "(?P<quiz>[^"]*)" saw a "(?P<object>[^"]*)" with the note "(?P<note>[^"]*)"$/
     * @param string $user Student username.
     * @param string $quiz Quiz name.
     * @param string $object Object reported in a screenshot.
     * @param string $note Note returned by the AI service.
     */
    public function the_ai_review_saw(string $user, string $quiz, string $object, string $note): void {
        global $DB;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $user], MUST_EXIST);
        $quizid = (int) $DB->get_field('quiz', 'id', ['name' => $quiz], MUST_EXIST);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid], 'attempt DESC', 'id', 0, 1);
        if (!$attempts) {
            throw new ExpectationException("No attempt of $user on $quiz.", $this->getSession());
        }
        $base = ['quizid' => $quizid, 'userid' => $userid, 'attemptid' => (int) reset($attempts)->id,
            'status' => 'done', 'timecreated' => time()];
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + ['source' => 'run', 'sourceref' => '']));
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + ['source' => 'screenshot',
            'sourceref' => 'tabswitch_1.jpg', 'people' => 1, 'faces' => 1, 'objects' => json_encode([$object]),
            'faceturned' => 0, 'note' => $note]));
    }

    /**
     * Store a flagged room scan for a student.
     *
     * @Given /^the room scan of "(?P<user>[^"]*)" on "(?P<quiz>[^"]*)" is suspicious$/
     * @param string $user Student username.
     * @param string $quiz Quiz name.
     */
    public function the_room_scan_is_suspicious(string $user, string $quiz): void {
        global $DB;
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => (int) $DB->get_field('quiz', 'id', ['name' => $quiz], MUST_EXIST),
            'userid' => (int) $DB->get_field('user', 'id', ['username' => $user], MUST_EXIST),
            'attemptid' => 0, 'timecreated' => time() - HOURSECS, 'filename' => '', 'scan_suspicious' => 1,
        ]);
    }

    /**
     * Add a second finished attempt with its own clean room scan; the first attempt had a phone in its room scan.
     *
     * @Given /^"(?P<user>[^"]*)" had a phone in the first room scan on "(?P<quiz>[^"]*)" and a clean scan for a second attempt$/
     * @param string $user Student username.
     * @param string $quiz Quiz name.
     */
    public function phone_first_then_clean_second(string $user, string $quiz): void {
        global $DB;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $user], MUST_EXIST);
        $quizid = (int) $DB->get_field('quiz', 'id', ['name' => $quiz], MUST_EXIST);
        $first = $DB->get_record('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid, 'attempt' => 1], '*', MUST_EXIST);
        $record = \quizaccess_tagproctoring\local\scan_record::class;
        $record::upsert($quizid, $userid, ['attemptid' => (int) $first->id, 'timecreated' => time() - DAYSECS,
            'filename' => 'first.webm', 'selfie_filename' => 'first.jpg', 'scan_suspicious' => 1,
            'scan_objects' => '{"cell phone":5}']);
        $record::save_image($quizid, $userid, 'selfie', 'second.jpg');
        $record::keep_earlier_roomscan($quizid, $userid);
        $usage = \question_engine::make_questions_usage_by_activity(
            'mod_quiz',
            \context_module::instance(get_coursemodule_from_instance('quiz', $quizid)->id)
        );
        $usage->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($usage);
        $second = $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quizid, 'userid' => $userid, 'attempt' => 2, 'uniqueid' => $usage->get_id(),
            'layout' => '', 'state' => 'finished', 'timestart' => time() + 60, 'timefinish' => time() + 120,
        ]);
        $record::upsert($quizid, $userid, ['attemptid' => $second, 'timecreated' => time() + 30,
            'filename' => 'second.webm', 'scan_suspicious' => 0, 'scan_objects' => '']);
    }

    /**
     * Replace the AI review of a student's latest attempt (no AI service is called).
     *
     * @Given /^the AI review of "(?P<user>[^"]*)" on "(?P<quiz>[^"]*)" is "(?P<status>[^"]*)" with pictures:$/
     * @Given /^the AI review of "(?P<user>[^"]*)" on "(?P<quiz>[^"]*)" is "(?P<status>[^"]*)"$/
     * @param string $user Student username.
     * @param string $quiz Quiz name.
     * @param string $status Status of the review: queued, running, done or failed.
     * @param \Behat\Gherkin\Node\TableNode|null $pictures Columns: source, sourceref, status, people, faces, objects.
     */
    public function the_ai_review_is(
        string $user,
        string $quiz,
        string $status,
        ?\Behat\Gherkin\Node\TableNode $pictures = null
    ): void {
        global $DB;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $user], MUST_EXIST);
        $quizid = (int) $DB->get_field('quiz', 'id', ['name' => $quiz], MUST_EXIST);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid], 'attempt DESC', 'id', 0, 1);
        if (!$attempts) {
            throw new ExpectationException("No attempt of $user on $quiz.", $this->getSession());
        }
        $attemptid = (int) reset($attempts)->id;
        $base = ['quizid' => $quizid, 'userid' => $userid, 'attemptid' => $attemptid, 'timecreated' => time()];
        $DB->delete_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid]);
        $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($base + [
            'source' => 'run', 'sourceref' => '', 'status' => $status,
        ]));
        foreach ($pictures ? $pictures->getHash() : [] as $row) {
            $objects = array_values(array_filter(explode(',', $row['objects'])));
            $found = ['objects' => json_encode($objects)];
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) ($found + $row + $base + [
                'faceturned' => 0, 'note' => '',
            ]));
        }
    }

    /**
     * Open the evidence page of a student's latest attempt.
     *
     * @Given /^I open the proctoring evidence of "(?P<username>[^"]*)" on "(?P<quizname>[^"]*)"$/
     * @param string $username Student username.
     * @param string $quizname Quiz name.
     */
    public function i_open_the_proctoring_evidence(string $username, string $quizname): void {
        global $DB;
        $userid = (int) $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['name' => $quizname], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course, false, MUST_EXIST);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $userid], 'attempt DESC', 'id', 0, 1);
        $url = new \moodle_url(
            '/mod/quiz/accessrule/tagproctoring/screenshots.php',
            ['cmid' => $cm->id, 'attemptid' => (int) reset($attempts)->id]
        );
        $this->execute('behat_general::i_visit', [$url->out_as_local_url(false)]);
    }

    /**
     * Open an exam in progress as if the screen was shared: the blocking panels need a real screen and face.
     *
     * @Given /^I open the proctored attempt of "(?P<username>[^"]*)" on "(?P<quizname>[^"]*)" with the screen shared$/
     * @param string $username Username.
     * @param string $quizname Quiz name.
     */
    public function i_open_the_proctored_attempt(string $username, string $quizname): void {
        global $DB;

        $attempt = $this->latest_attempt($username, $quizname);
        $DB->insert_record('quizaccess_tagproctoring_scan', (object) [
            'quizid' => $attempt->quiz,
            'userid' => $attempt->userid,
            'attemptid' => $attempt->id,
            'timecreated' => time(),
            'filename' => 'roomscan_behat.webm',
            'selfie_filename' => 'selfie_behat.jpg',
            'idphoto_filename' => 'idphoto_behat.jpg',
        ]);
        $this->execute('behat_general::i_visit', ['/mod/quiz/attempt.php?attempt=' . $attempt->id]);
        $session = $this->getSession();
        if (!$session->wait(15000, "document.getElementById('tagproctor-fs-reenter') !== null")) {
            throw new ExpectationException('The exam is not proctored.', $session);
        }
        $session->executeScript("var css = document.createElement('style');" .
            "css.textContent = '.tagproctor-blocker { display: none !important; }';" .
            "document.head.appendChild(css);" .
            "setInterval(function() { document.querySelectorAll('[inert]').forEach(function(e) {" .
            "if (e.id !== 'responseform') { e.inert = false; } }); }, 50);" .
            "window.tagproctoringSamePage = true;");
    }

    /**
     * The page was not loaded again since the exam was opened (a new page would end the screen share).
     *
     * @Then /^the proctored exam page should still be open$/
     */
    public function the_proctored_exam_page_should_still_be_open(): void {
        if (!$this->getSession()->evaluateScript('return window.tagproctoringSamePage === true;')) {
            throw new ExpectationException('The exam page was loaded again.', $this->getSession());
        }
    }

    /**
     * An open dialogue is fully visible: its top edge is below the monitoring bar.
     *
     * @Then /^the open dialogue should be below the proctoring bar$/
     */
    public function the_open_dialogue_should_be_below_the_proctoring_bar(): void {
        $below = "(function() {" .
            "var bar = document.getElementById('tagproctor-statusbar');" .
            "var box = document.querySelector('.modal.show .modal-content');" .
            "return !!bar && bar.offsetHeight > 0 && !!box &&" .
            " box.getBoundingClientRect().top >= bar.getBoundingClientRect().bottom; })()";
        if (!$this->getSession()->wait(5000, $below)) {
            throw new ExpectationException('The proctoring bar covers the dialogue.', $this->getSession());
        }
    }

    /**
     * Check the submitted answer to the first question.
     *
     * @Then /^the answer of "(?P<username>[^"]*)" on "(?P<quizname>[^"]*)" should be "(?P<answer>[^"]*)"$/
     * @param string $username Username.
     * @param string $quizname Quiz name.
     * @param string $answer Expected answer.
     */
    public function the_answer_should_be(string $username, string $quizname, string $answer): void {
        $attempt = \mod_quiz\quiz_attempt::create($this->latest_attempt($username, $quizname)->id);
        $saved = $attempt->get_question_attempt(1)->get_response_summary();
        if ($attempt->get_state() !== \mod_quiz\quiz_attempt::FINISHED || $saved !== $answer) {
            throw new ExpectationException("State {$attempt->get_state()}, answer {$saved}.", $this->getSession());
        }
    }

    /**
     * The student's latest attempt.
     *
     * @param string $username Username.
     * @param string $quizname Quiz name.
     * @return stdClass Attempt.
     */
    private function latest_attempt(string $username, string $quizname): stdClass {
        global $DB;

        $attempts = $DB->get_records('quiz_attempts', [
            'quiz' => $DB->get_field('quiz', 'id', ['name' => $quizname], MUST_EXIST),
            'userid' => $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST),
        ], 'id DESC', '*', 0, 1);
        return reset($attempts);
    }
}
