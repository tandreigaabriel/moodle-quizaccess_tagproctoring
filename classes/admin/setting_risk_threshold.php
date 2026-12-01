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
 * Validate the risk threshold bounds.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\admin;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Validate a risk threshold against the submitted or saved other threshold.
 *
 * @package quizaccess_tagproctoring
 */
class setting_risk_threshold extends \quizaccess_tagproctoring\admin_setting_range {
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
        $defaults = ['risk_threshold_medium' => 20, 'risk_threshold_high' => 50];
        $ismin = $this->name === 'risk_threshold_medium';
        $othername = $ismin ? 'risk_threshold_high' : 'risk_threshold_medium';
        if (trim((string) $data) === '' || (is_numeric($data) && (float) $data == 0)) {
            $data = $defaults[$this->name];
        }
        $other = optional_param(
            's_quizaccess_tagproctoring_' . $othername,
            quizaccess_tagproctoring_risk_weight($othername, $defaults[$othername]),
            PARAM_RAW_TRIMMED
        );
        if ($other === '' || (is_numeric($other) && (float) $other == 0)) {
            $other = $defaults[$othername];
        }
        if (!preg_match('/^\d+$/', (string) $other) || (int) $other < 1 || (int) $other > 100) {
            $other = quizaccess_tagproctoring_risk_weight($othername, $defaults[$othername]);
        }
        if (($ismin && (int) $data >= $other) || (!$ismin && (int) $data <= $other)) {
            return get_string('validateerror', 'admin');
        }
        return true;
    }
}
