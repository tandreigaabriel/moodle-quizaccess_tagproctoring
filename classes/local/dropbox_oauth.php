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
 * Dropbox OAuth callback validation.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * OAuth callback helper.
 */
final class dropbox_oauth {
    /**
     * Validate callback state and return the authorization code.
     * @param array $params Callback parameters.
     * @return string Authorization code.
     */
    public static function handle_callback(array $params): string {
        global $SESSION;
        $expected = $SESSION->quizaccess_tagproctoring_dropbox_state ?? '';
        unset($SESSION->quizaccess_tagproctoring_dropbox_state);
        $state = (string) ($params['state'] ?? '');
        if ($expected === '' || $state === '' || !hash_equals($expected, $state)) {
            throw new \moodle_exception('dropbox_state_invalid', 'quizaccess_tagproctoring');
        }
        return (string) ($params['code'] ?? '');
    }
}
