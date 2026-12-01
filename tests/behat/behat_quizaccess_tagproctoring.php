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
