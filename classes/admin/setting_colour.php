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
 * Colour setting that accepts only #rgb and #rrggbb.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\admin;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Moodle's colour picker also accepts colour names and rgb(), which the plugin cannot make lighter or darker.
 */
class setting_colour extends \admin_setting_configcolourpicker {
    /**
     * Validate the colour; an empty field gives the default.
     *
     * @param string $data Submitted value.
     * @return string|false Colour, or false when it is not valid.
     */
    protected function validate($data) {
        $data = trim($data);
        if ($data === '') {
            return $this->get_defaultsetting();
        }
        return \quizaccess_tagproctoring\local\brand_colours::is_hex($data) ? $data : false;
    }
}
