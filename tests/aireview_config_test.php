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
 * AI review tests.
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

/**
 * Configuration defaults.
 * @covers ::quizaccess_tagproctoring_aireview_config
 */
final class aireview_config_test extends \advanced_testcase {
    /**
     * Check configuration defaults.
     *
     * @dataProvider config_provider
     * @param array $settings Settings.
     * @param array|null $expected Expected overrides.
     */
    public function test_config(array $settings, ?array $expected): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        foreach ($settings as $key => $value) {
            set_config('aireview_' . $key, $value, 'quizaccess_tagproctoring');
        }
        $result = quizaccess_tagproctoring_aireview_config();
        if ($expected === null) {
            $this->assertNull($result);
            return;
        }
        $defaults = ['api' => 'ollama', 'endpoint' => 'http://127.0.0.1:11434', 'external' => false,
            'model' => 'gemma4:12b', 'apikey' => '', 'maxframes' => 20, 'timeout' => 120, 'ffmpeg' => ''];
        $this->assertSame(array_replace($defaults, $expected), $result);
    }

    /**
     * Test external consent and conservative host classification.
     */
    public function test_external_consent(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'https://example.com', 'quizaccess_tagproctoring');
        set_config('aireview_external_ack', 0, 'quizaccess_tagproctoring');
        $this->assertNull(quizaccess_tagproctoring_aireview_config());
        set_config('aireview_external_ack', 1, 'quizaccess_tagproctoring');
        $this->assertTrue(quizaccess_tagproctoring_aireview_config()['external']);
        $this->assertFalse(quizaccess_tagproctoring_aireview_is_external('http://[::1]:11434'));
        $this->assertTrue(quizaccess_tagproctoring_aireview_is_external('http://university.internal'));
    }

    /**
     * Student notice follows active configuration and is escaped in the wizard.
     */
    public function test_student_notice(): void {
        global $CFG, $OUTPUT;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        $this->resetAfterTest();
        $this->assertSame('', quizaccess_tagproctoring_aireview_studentnotice());
        set_config('aireview_enabled', 1, 'quizaccess_tagproctoring');
        set_config('aireview_endpoint', 'http://127.0.0.1:11434', 'quizaccess_tagproctoring');
        $default = get_string('aireview_studentnotice_default', 'quizaccess_tagproctoring');
        $this->assertSame($default, quizaccess_tagproctoring_aireview_studentnotice());
        set_config('aireview_studentnotice', '<b>Custom</b>', 'quizaccess_tagproctoring');
        $notice = quizaccess_tagproctoring_aireview_studentnotice();
        $html = $OUTPUT->render_from_template('quizaccess_tagproctoring/wizard', ['aireviewnotice' => $notice]);
        $this->assertStringContainsString('&lt;b&gt;Custom&lt;/b&gt;', $html);
        $this->assertStringNotContainsString($default, $html);
    }

    /**
     * Supply configuration cases.
     * @return array Test cases.
     */
    public static function config_provider(): array {
        $base = ['enabled' => 1, 'endpoint' => 'http://127.0.0.1:11434/'];
        return [
            'disabled' => [[], null],
            'empty endpoint' => [['enabled' => 1], null],
            'invalid endpoint' => [['enabled' => 1, 'endpoint' => 'bad'], null],
            'defaults and slash' => [$base, []],
            'empty model' => [$base + ['model' => ''], []],
            'empty maxframes' => [$base + ['maxframes' => ''], []],
            'zero maxframes' => [$base + ['maxframes' => '0'], []],
            'negative maxframes' => [$base + ['maxframes' => '-5'], []],
            'seven maxframes' => [$base + ['maxframes' => '7'], ['maxframes' => 7]],
            'empty timeout' => [$base + ['timeout' => ''], []],
            'zero timeout' => [$base + ['timeout' => '0'], []],
            'timeout 30' => [$base + ['timeout' => '30'], ['timeout' => 30]],
            'unknown api' => [$base + ['api' => 'unknown'], []],
        ];
    }
}
