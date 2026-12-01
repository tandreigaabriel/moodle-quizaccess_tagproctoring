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

namespace quizaccess_tagproctoring\admin;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Admin text setting for a whole number of seconds within a range.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_seconds extends \admin_setting_configtext {
    /**
     * Accept only whole numbers between the minimum and the maximum.
     *
     * @param string $data Submitted value.
     * @return true|string True when valid, otherwise the error message.
     */
    public function validate($data) {
        $data = trim((string) $data);
        if ($data === '' || $data === '0') {
            return true;
        }
        $minimum = optional_param(
            's_quizaccess_tagproctoring_scan_min_seconds',
            quizaccess_tagproctoring_limit('scan_min_seconds'),
            PARAM_INT
        );
        $maximum = optional_param(
            's_quizaccess_tagproctoring_scan_max_seconds',
            quizaccess_tagproctoring_limit('scan_max_seconds'),
            PARAM_INT
        );
        if (!preg_match('/^\d+$/', $data) || (int) $data < $minimum || (int) $data > $maximum) {
            return get_string('error_scan_duration_range', 'quizaccess_tagproctoring', (object) [
                'min' => $minimum,
                'max' => $maximum,
            ]);
        }
        return true;
    }
}
