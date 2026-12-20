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
 * Colours chosen by the administrator.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

use quizaccess_tagproctoring\local\brand_colours;

/**
 * The default colours come from styles.css; chosen ones replace its variables and stay readable.
 *
 * @covers \quizaccess_tagproctoring\local\brand_colours
 * @covers \quizaccess_tagproctoring\admin\setting_colour
 */
final class brand_colours_test extends \advanced_testcase {
    /**
     * CSS variables for the given settings.
     *
     * @param string $main Main colour.
     * @param string $accent Accent colour.
     * @return array Name => value.
     */
    private function variables(string $main, string $accent): array {
        set_config('colour_main', $main, 'quizaccess_tagproctoring');
        set_config('colour_accent', $accent, 'quizaccess_tagproctoring');
        preg_match_all('/(--[a-z-]+):([^;]+);/', brand_colours::css(), $found);
        return array_combine($found[1], $found[2]);
    }

    /**
     * Nothing is added to the page for missing, empty, default or unusable values.
     */
    public function test_default_colours_add_nothing(): void {
        $this->resetAfterTest();
        unset_config('colour_main', 'quizaccess_tagproctoring');
        unset_config('colour_accent', 'quizaccess_tagproctoring');
        $this->assertSame('', brand_colours::css());
        $this->assertSame([], $this->variables('', ''));
        $this->assertSame([], $this->variables('#0B1B3B', '#2DD4BF'));
        $this->assertSame([], $this->variables('red;}body{display:none', 'teal'));
    }

    /**
     * Every brand variable of styles.css is replaced, so no default colour is left over.
     */
    public function test_all_variables_are_replaced(): void {
        global $CFG;
        $this->resetAfterTest();
        $css = file_get_contents($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/styles.css');
        preg_match('/Brand colours\..*?--tp-accent-tint/s', $css, $block);
        preg_match_all('/(--tp-[a-z-]+): (?:#|\d)/', $block[0], $names);
        $this->assertCount(12, $names[1]);
        $this->assertEqualsCanonicalizing($names[1], array_keys($this->variables('#4a1020', '#f5c542')));
        // The theme CSS comes later in the page, so a plain ":root" would lose.
        $this->assertStringStartsWith('html:root{', brand_colours::css());
        $this->assertStringContainsString('--tp-accent: ' . brand_colours::MAIN . ';', $css);
        $this->assertStringContainsString('--tp-accent-lt: ' . brand_colours::ACCENT . ';', $css);
    }

    /**
     * Good colours are used as chosen; the others are adjusted until text can be read.
     *
     * @dataProvider colours_provider
     * @param string $main Main colour.
     * @param string $accent Accent colour.
     * @param bool $unchanged Whether both are used exactly as chosen.
     */
    public function test_text_is_readable(string $main, string $accent, bool $unchanged): void {
        $this->resetAfterTest();
        $vars = array_map(function (string $value): array {
            return $value[0] === '#' ? brand_colours::rgb($value) : array_map('intval', explode(',', $value));
        }, $this->variables($main, $accent));
        $white = [255, 255, 255];
        $this->assertGreaterThanOrEqual(10, brand_colours::contrast($vars['--tp-accent'], $white));
        $this->assertGreaterThanOrEqual(4.5, brand_colours::contrast($vars['--tp-accent-lt'], $vars['--tp-accent']));
        $this->assertGreaterThanOrEqual(4.5, brand_colours::contrast($vars['--tp-accent-soft'], $vars['--tp-panel']));
        $this->assertGreaterThanOrEqual(4.5, brand_colours::contrast($vars['--tp-accent-ink'], $white));
        $this->assertSame($vars['--tp-accent'], $vars['--tp-accent-rgb']);
        $same = $vars['--tp-accent'] === brand_colours::rgb($main) && $vars['--tp-accent-lt'] === brand_colours::rgb($accent);
        $this->assertSame($unchanged, $same);
    }

    /**
     * Colour pairs.
     *
     * @return array
     */
    public static function colours_provider(): array {
        return [
            'burgundy and gold' => ['#4a1020', '#f5c542', true],
            'short form' => ['#123', '#fc0', true],
            'white on white' => ['#ffffff', '#ffffff', false],
            'black on black' => ['#000000', '#000000', false],
            'the same blue' => ['#0f6cbf', '#0f6cbf', false],
        ];
    }

    /**
     * The setting takes #rgb and #rrggbb only; an empty field gives the default.
     */
    public function test_setting_validation(): void {
        $this->resetAfterTest();
        $setting = new admin\setting_colour('quizaccess_tagproctoring/colour_main', 'x', 'x', brand_colours::MAIN);
        $this->assertSame('', $setting->write_setting('#4a1020'));
        $this->assertNotSame('', $setting->write_setting('red'));
        $this->assertNotSame('', $setting->write_setting('#12345'));
        $this->assertSame('#4a1020', get_config('quizaccess_tagproctoring', 'colour_main'));
        $this->assertSame('', $setting->write_setting(''));
        $this->assertSame(brand_colours::MAIN, get_config('quizaccess_tagproctoring', 'colour_main'));
    }
}
