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
 * Common storage for proctoring media.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Selects the configured media store.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class media_stores {
    /** @var media_store|null PHPUnit replacement. */
    private static ?media_store $teststore = null;

    /**
     * Return the configured backend, defaulting to Moodle files.
     *
     * @return string Backend name.
     */
    public static function backend(): string {
        $backend = (string) get_config('quizaccess_tagproctoring', 'storage_backend');
        return in_array($backend, ['moodle', 's3', 'dropbox'], true) ? $backend : 'moodle';
    }

    /**
     * Create the selected store when it is configured.
     *
     * @param bool $requireenabled Require the backend to be enabled.
     * @return media_store|null Configured store or null.
     */
    public static function from_config(bool $requireenabled = true): ?media_store {
        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST && self::$teststore !== null) {
            return self::$teststore;
        }
        if (self::backend() === 's3') {
            return s3_store::from_config($requireenabled);
        }
        if (self::backend() === 'dropbox') {
            return dropbox_store::from_config($requireenabled);
        }
        return null;
    }

    /**
     * Set or reset the PHPUnit replacement store.
     *
     * @param media_store|null $store Replacement or null to reset.
     */
    public static function set_test_store(?media_store $store): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test store is only available in PHPUnit');
        }
        self::$teststore = $store;
    }
}
