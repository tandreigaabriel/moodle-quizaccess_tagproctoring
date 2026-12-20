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
 * Risk score regressions.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

/**
 * Tests for quizaccess_tagproctoring_calculate_attempt_risk().
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::quizaccess_tagproctoring_calculate_attempt_risk
 * @covers ::quizaccess_tagproctoring_screenshot_events
 */
final class risk_test extends \advanced_testcase {
    /**
     * Build 2026121207: a single short look to the side ("faceturn") is information only; the pattern
     * ("faceturnrepeat": head turned too long or too often) counts 20 points per event, capped at three
     * events. Periodic evidence captures and the time back on camera ("faceback") add nothing.
     */
    public function test_faceturn_pattern_is_scored_and_single_turns_are_not(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();

        $single = quizaccess_tagproctoring_calculate_attempt_risk(['faceturn' => 7, 'faceback' => 2], false, null);
        $this->assertSame(0, $single['score']);
        $this->assertSame('low', $single['risk']);

        $one = quizaccess_tagproctoring_calculate_attempt_risk(['faceturnrepeat' => 1], false, null);
        $this->assertSame(20, $one['score']);
        $this->assertSame('medium', $one['risk']);

        $many = quizaccess_tagproctoring_calculate_attempt_risk(['faceturnrepeat' => 5], false, null);
        $this->assertSame(60, $many['score']);
        $this->assertSame('high', $many['risk']);

        $this->assertContains('faceturnrepeat', quizaccess_tagproctoring_screenshot_events());

        $everything = quizaccess_tagproctoring_calculate_attempt_risk([
            'screenshare' => 1, 'multiplescreen' => 1, 'multiplefaces' => 1, 'noface' => 1, 'faceaway' => 1,
            'fullscreenexit' => 3, 'tabswitch' => 3, 'windowblur' => 3, 'copypaste' => 3,
        ], true, 0);
        $this->assertSame(100, $everything['score'], 'The score is capped at 100.');
        $this->assertSame('high', $everything['risk']);

        $periodic = quizaccess_tagproctoring_calculate_attempt_risk(['periodic' => 12, 'sessionstart' => 2], false, null);
        $this->assertSame(0, $periodic['score']);
        $this->assertSame('low', $periodic['risk']);
    }
    /**
     * Test defaults, configurable weights and zero across event types.
     */
    public function test_configurable_risk_weights(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        $plugin = 'quizaccess_tagproctoring';
        // A single face turn is information only; the pattern (faceturnrepeat) carries the score.
        $events = ['multiplefaces' => 1, 'faceturn' => 4, 'faceturnrepeat' => 1, 'devtools' => 2];
        $this->assertSame(70, quizaccess_tagproctoring_calculate_attempt_risk($events, false)['score']);
        foreach (['multiplefaces', 'faceturnrepeat', 'devtools'] as $name) {
            set_config('risk_score_' . $name, 0, $plugin);
        }
        $this->assertSame(0, quizaccess_tagproctoring_calculate_attempt_risk($events, false)['score']);
        set_config('risk_score_facematch_mismatch', 17, $plugin);
        set_config('risk_score_facematch_unknown', 7, $plugin);
        $this->assertSame(17, quizaccess_tagproctoring_calculate_attempt_risk([], false, 0)['score']);
        $this->assertSame(7, quizaccess_tagproctoring_calculate_attempt_risk([], false, -1)['score']);
        set_config('risk_score_facematch_mismatch', 0, $plugin);
        $this->assertSame(0, quizaccess_tagproctoring_calculate_attempt_risk([], false, 0)['score']);
        set_config('risk_score_noface', '', $plugin);
        $this->assertSame(20, quizaccess_tagproctoring_calculate_attempt_risk(['noface' => 2], false)['score']);
    }

    /**
     * Verify the DevTools threshold reaches the monitor configuration.
     */
    public function test_devtools_threshold_configuration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        $this->assertSame(160, quizaccess_tagproctoring_monitor_timings()['devtoolsSizeThreshold']);
        set_config('devtools_size_threshold', 240, 'quizaccess_tagproctoring');
        $this->assertSame(240, quizaccess_tagproctoring_monitor_timings()['devtoolsSizeThreshold']);
    }


    /**
     * 1.0.24: Grammarly found or blocked scores 20 points once per attempt (build 2026121201: it was
     * found again on every quiz page); copy and paste inside the exam are information only.
     */
    public function test_writingtool_is_scored_and_exam_clipboard_is_not(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();

        $one = quizaccess_tagproctoring_calculate_attempt_risk(['writingtool' => 1], false, null);
        $this->assertSame(20, $one['score']);
        $this->assertSame('medium', $one['risk']);

        $many = quizaccess_tagproctoring_calculate_attempt_risk(['writingtool' => 9], false, null);
        $this->assertSame(20, $many['score']);

        set_config('risk_score_writingtool', 5, 'quizaccess_tagproctoring');
        $custom = quizaccess_tagproctoring_calculate_attempt_risk(['writingtool' => 1], false, null);
        $this->assertSame(5, $custom['score']);

        $inexam = quizaccess_tagproctoring_calculate_attempt_risk(
            ['copyinexam' => 13, 'pasteinexam' => 13, 'rightclickanswer' => 7, 'writingtoolfound' => 1],
            false,
            null
        );
        $this->assertSame(0, $inexam['score']);
        $this->assertSame('low', $inexam['risk']);
    }

    /**
     * 1.0.24: the writing-tool event takes a screenshot by default and is offered in the admin list.
     */
    public function test_writingtool_takes_a_screenshot(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();

        unset_config('screenshotevents', 'quizaccess_tagproctoring');
        $this->assertContains('writingtool', quizaccess_tagproctoring_screenshot_events());
        set_config('screenshotevents', 'tabswitch,writingtool', 'quizaccess_tagproctoring');
        $this->assertSame(['tabswitch', 'writingtool'], quizaccess_tagproctoring_screenshot_events());
    }

    /**
     * 1.0.24 build 2026121204: an AI browser extension (Monica, Sider) scores 20 points once per attempt and takes a
     * screenshot by default.
     */
    public function test_aiextension_is_scored_once_and_takes_a_screenshot(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();

        $one = quizaccess_tagproctoring_calculate_attempt_risk(['aiextension' => 1], false, null);
        $this->assertSame(20, $one['score']);
        $many = quizaccess_tagproctoring_calculate_attempt_risk(['aiextension' => 4], false, null);
        $this->assertSame(20, $many['score']);

        unset_config('screenshotevents', 'quizaccess_tagproctoring');
        $this->assertContains('aiextension', quizaccess_tagproctoring_screenshot_events());
    }
    /**
     * Zero is a valid weight for every newly introduced event.
     */
    public function test_new_risk_weights_accept_zero(): void {
        $this->resetAfterTest();
        foreach (['writingtool', 'aiextension', 'faceturnrepeat'] as $event) {
            set_config('risk_score_' . $event, 0, 'quizaccess_tagproctoring');
            $this->assertSame(0, quizaccess_tagproctoring_calculate_attempt_risk([$event => 5], false)['score'], $event);
        }
    }
}
