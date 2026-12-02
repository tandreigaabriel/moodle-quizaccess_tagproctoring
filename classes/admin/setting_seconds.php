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
     * Preserve an empty site setting.
     *
     * @param string $data Submitted value.
     * @return string Error message or empty string on success.
     */
    public function write_setting($data) {
        if (trim((string) $data) === '' || trim((string) $data) === '0') {
            $result = $this->validate($data);
            if ($result !== true) {
                return $result;
            }
            return $this->config_write($this->name, '') ? '' : get_string('errorsetting', 'admin');
        }
        return parent::write_setting($data);
    }

    /**
     * Accept only whole numbers between the minimum and the maximum.
     *
     * @param string $data Submitted value.
     * @return true|string True when valid, otherwise the error message.
     */
    public function validate($data) {
        $data = trim((string) $data);
        if ($data === '' || $data === '0') {
            $data = (string) QUIZACCESS_TAGPROCTORING_DEFAULT_SCAN_SECONDS;
        }
        $minimum = quizaccess_tagproctoring_limit('scan_min_seconds');
        $maximum = quizaccess_tagproctoring_limit('scan_max_seconds');
        $submittedmin = $minimum;
        $submittedmax = $maximum;
        foreach (['scan_min_seconds' => [1, 3599], 'scan_max_seconds' => [2, 3600]] as $name => $range) {
            $raw = optional_param('s_quizaccess_tagproctoring_' . $name, null, PARAM_RAW_TRIMMED);
            if ($raw === '' || $raw === '0') {
                $raw = quizaccess_tagproctoring_limit_defaults()[$name];
            }
            if ($raw !== null && preg_match('/^\d+$/', (string) $raw) && (int) $raw >= $range[0] && (int) $raw <= $range[1]) {
                if ($name === 'scan_min_seconds') {
                    $submittedmin = (int) $raw;
                } else {
                    $submittedmax = (int) $raw;
                }
            }
        }
        if ($submittedmin < $submittedmax) {
            $minimum = $submittedmin;
            $maximum = $submittedmax;
        }
        if (!preg_match('/^\d+$/', $data) || (int) $data < $minimum || (int) $data > $maximum) {
            return get_string('error_scan_duration_range', 'quizaccess_tagproctoring', (object) [
                'min' => $minimum,
                'max' => $maximum,
            ]);
        }
        return true;
    }
}
