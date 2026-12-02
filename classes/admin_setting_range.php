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
 * Range validation for numeric admin settings.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Admin text setting with a numeric range.
 *
 * @package quizaccess_tagproctoring
 */
class admin_setting_range extends \admin_setting_configtext {
    /** @var float Minimum allowed value. */
    private $minimum;
    /** @var float Maximum allowed value. */
    private $maximum;

    /**
     * Set the range and initialise the setting.
     *
     * @param string $name Setting name.
     * @param string $title Display title.
     * @param string $description Description.
     * @param mixed $default Default value.
     * @param string $type Moodle parameter type.
     * @param float $minimum Minimum value.
     * @param float $maximum Maximum value.
     */
    public function __construct($name, $title, $description, $default, $type, $minimum, $maximum) {
        parent::__construct($name, $title, $description . ($description === '' ? '' : ' ') . get_string(
            'settings_empty_default',
            'quizaccess_tagproctoring',
            $default
        ), $default, $type);
        $this->minimum = $minimum;
        $this->maximum = $maximum;
    }

    /**
     * Preserve an empty value instead of Moodle's integer conversion to zero.
     *
     * @param string $data Submitted value.
     * @return string Error message or empty string on success.
     */
    public function write_setting($data) {
        if (trim((string) $data) === '' || ($this->minimum > 0 && is_numeric($data) && (float) $data == 0)) {
            $result = $this->validate($this->defaultsetting);
            if ($result !== true) {
                return $result;
            }
            return $this->config_write($this->name, '') ? '' : get_string('errorsetting', 'admin');
        }
        return parent::write_setting($data);
    }

    /**
     * Validate the numeric type and range.
     *
     * @param string $data Submitted value.
     * @return mixed True or an error string.
     */
    public function validate($data) {
        if (trim((string) $data) === '' || ($this->minimum > 0 && is_numeric($data) && (float) $data == 0)) {
            return true;
        }
        $result = $this->paramtype === PARAM_FLOAT ? true : parent::validate($data);
        if ($result !== true || !is_numeric($data) || $data < $this->minimum || $data > $this->maximum) {
            return get_string('error_range', 'quizaccess_tagproctoring', (object) [
                'min' => $this->minimum,
                'max' => $this->maximum,
            ]);
        }
        return true;
    }
}
