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
 * Brand colours of the plugin pages, chosen by the administrator.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Turns the two colour settings into the CSS variables of styles.css (":root").
 */
class brand_colours {
    /** @var string Default main colour (navy), the same as --tp-accent in styles.css. */
    public const MAIN = '#0b1b3b';

    /** @var string Default accent colour (turquoise), the same as --tp-accent-lt in styles.css. */
    public const ACCENT = '#2dd4bf';

    /** @var float White text on the main colour: well above WCAG AA, because grey text is used on it too. */
    private const MAIN_CONTRAST = 10.0;

    /** @var float Minimum contrast of normal text (WCAG AA). */
    private const TEXT_CONTRAST = 4.5;

    /**
     * Whether a value is a colour the plugin can use (#rgb or #rrggbb).
     *
     * @param mixed $value Value.
     * @return bool True when it is.
     */
    public static function is_hex($value): bool {
        return is_string($value) && preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value) === 1;
    }

    /**
     * CSS for the chosen colours.
     *
     * @return string CSS, or an empty string when the default colours are used (they are in styles.css).
     */
    public static function css(): string {
        $main = self::setting('colour_main', self::MAIN);
        $accent = self::setting('colour_accent', self::ACCENT);
        if ($main === self::rgb(self::MAIN) && $accent === self::rgb(self::ACCENT)) {
            return '';
        }
        $white = [255, 255, 255];
        $black = [0, 0, 0];
        // Text must stay readable whatever colours are chosen.
        $main = self::until($main, $black, $white, self::MAIN_CONTRAST);
        $accent = self::until($accent, $white, $main, self::TEXT_CONTRAST);
        $panel = self::mix($main, $white, 0.04);
        $vars = [
            '--tp-accent' => self::hex($main),
            '--tp-accent-rgb' => implode(', ', $main),
            '--tp-accent-dk' => self::hex(self::mix($main, $black, 0.35)),
            '--tp-accent-dk-rgb' => implode(', ', self::mix($main, $black, 0.35)),
            '--tp-panel' => self::hex($panel),
            '--tp-raise' => self::hex(self::mix($main, $white, 0.11)),
            '--tp-line' => self::hex(self::mix($main, $white, 0.18)),
            '--tp-line-strong' => self::hex(self::mix($main, $white, 0.27)),
            '--tp-accent-lt' => self::hex($accent),
            '--tp-accent-lt-rgb' => implode(', ', $accent),
            '--tp-accent-soft' => self::hex(self::until(self::mix($accent, $white, 0.25), $white, $panel, 7.0)),
            '--tp-accent-ink' => self::hex(self::until($accent, $black, [246, 245, 241], 5.0)),
        ];
        $css = '';
        foreach ($vars as $name => $value) {
            $css .= $name . ':' . $value . ';';
        }
        // Stronger than ":root" of styles.css, which the page loads after this.
        return 'html:root{' . $css . '}';
    }

    /**
     * A colour setting as RGB; anything unusable gives the default.
     *
     * @param string $name Setting name.
     * @param string $default Default colour.
     * @return int[] Red, green, blue.
     */
    private static function setting(string $name, string $default): array {
        $value = get_config('quizaccess_tagproctoring', $name);
        return self::rgb(self::is_hex($value) ? $value : $default);
    }

    /**
     * Move a colour towards another one in small steps until it has enough contrast with a background.
     *
     * @param int[] $colour Colour to adjust.
     * @param int[] $towards Black or white.
     * @param int[] $against Colour it is seen with.
     * @param float $contrast Wanted contrast ratio.
     * @return int[] Adjusted colour (unchanged when it is already fine).
     */
    private static function until(array $colour, array $towards, array $against, float $contrast): array {
        for ($step = 0; $step <= 50; $step++) {
            $result = self::mix($colour, $towards, $step / 50);
            if (self::contrast($result, $against) >= $contrast) {
                return $result;
            }
        }
        return $towards;
    }

    /**
     * WCAG contrast ratio of two colours.
     *
     * @param int[] $one Colour.
     * @param int[] $two Colour.
     * @return float From 1 to 21.
     */
    public static function contrast(array $one, array $two): float {
        $light = array_map(function (array $colour): float {
            $parts = array_map(function (int $part): float {
                $part /= 255;
                return $part <= 0.04045 ? $part / 12.92 : (($part + 0.055) / 1.055) ** 2.4;
            }, $colour);
            return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
        }, [$one, $two]);
        return (max($light) + 0.05) / (min($light) + 0.05);
    }

    /**
     * Mix two colours.
     *
     * @param int[] $one Colour.
     * @param int[] $two Colour.
     * @param float $share Share of the second one, 0 to 1.
     * @return int[] Mixed colour.
     */
    private static function mix(array $one, array $two, float $share): array {
        return array_map(function (int $a, int $b) use ($share): int {
            return (int) round($a + ($b - $a) * $share);
        }, $one, $two);
    }

    /**
     * Read #rgb or #rrggbb.
     *
     * @param string $hex Colour.
     * @return int[] Red, green, blue.
     */
    public static function rgb(string $hex): array {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        return array_map('hexdec', str_split($hex, 2));
    }

    /**
     * Write as #rrggbb.
     *
     * @param int[] $rgb Colour.
     * @return string Colour.
     */
    private static function hex(array $rgb): string {
        return vsprintf('#%02x%02x%02x', $rgb);
    }
}
