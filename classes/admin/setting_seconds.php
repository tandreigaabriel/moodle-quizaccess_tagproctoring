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
    /** @var int Smallest accepted value. */
    private int $minimum;

    /** @var int Largest accepted value. */
    private int $maximum;

    /**
     * Constructor.
     *
     * @param string $name Setting name (component/name).
     * @param string $visiblename Label.
     * @param string $description Description.
     * @param int $defaultsetting Default value.
     * @param int $minimum Smallest accepted value.
     * @param int $maximum Largest accepted value.
     */
    public function __construct(
        string $name,
        string $visiblename,
        string $description,
        int $defaultsetting,
        int $minimum,
        int $maximum
    ) {
        $this->minimum = $minimum;
        $this->maximum = $maximum;
        parent::__construct($name, $visiblename, $description, $defaultsetting, PARAM_RAW, 6);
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
            return true;
        }
        $minimum = quizaccess_tagproctoring_limit('scan_min_seconds');
        $maximum = quizaccess_tagproctoring_limit('scan_max_seconds');
        if (!preg_match('/^\d+$/', $data) || (int) $data < $minimum || (int) $data > $maximum) {
            return get_string('error_scan_duration_range', 'quizaccess_tagproctoring', (object) [
                'min' => $minimum,
                'max' => $maximum,
            ]);
        }
        return true;
    }
}
