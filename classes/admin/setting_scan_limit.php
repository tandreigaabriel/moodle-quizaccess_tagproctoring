<?php
// This file is part of Moodle - http://moodle.org/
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
 * Validate the room scan duration bounds.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\admin;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Validate a scan bound against the currently saved other bound.
 *
 * @package quizaccess_tagproctoring
 */
class setting_scan_limit extends \quizaccess_tagproctoring\admin_setting_range {
    /**
     * Validate the individual range and the pair.
     *
     * @param string $data Submitted value.
     * @return true|string Validation result.
     */
    public function validate($data) {
        $result = parent::validate($data);
        if ($result !== true) {
            return $result;
        }
        if (trim((string) $data) === '' || trim((string) $data) === '0') {
            $data = quizaccess_tagproctoring_limit_defaults()[$this->name];
        }
        $ismin = $this->name === 'scan_min_seconds';
        $othername = $ismin ? 'scan_max_seconds' : 'scan_min_seconds';
        $other = optional_param(
            's_quizaccess_tagproctoring_' . $othername,
            quizaccess_tagproctoring_limit($othername),
            PARAM_RAW_TRIMMED
        );
        if ($other === '' || $other === '0') {
            $other = quizaccess_tagproctoring_limit_defaults()[$othername];
        }
        $range = $ismin ? [2, 3600] : [1, 3599];
        if (!preg_match('/^\d+$/', (string) $other) || (int) $other < $range[0] || (int) $other > $range[1]) {
            $other = quizaccess_tagproctoring_limit($othername);
        }
        if (($ismin && (int) $data >= $other) || (!$ismin && (int) $data <= $other)) {
            return get_string('settings_scan_bounds_error', 'quizaccess_tagproctoring');
        }
        return true;
    }
}
