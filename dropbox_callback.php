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
 * Complete Dropbox OAuth.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author Andrei Toma
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');
require_login();
require_capability('moodle/site:config', context_system::instance());
$plugin = 'quizaccess_tagproctoring';
$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'modsettingsquizcattagproctoring']);
$state = optional_param('state', '', PARAM_RAW);
$code = optional_param('code', '', PARAM_RAW);
$error = optional_param('error', '', PARAM_RAW);
$code = \quizaccess_tagproctoring\local\dropbox_oauth::handle_callback(['state' => $state, 'code' => $code]);
$callback = $CFG->wwwroot . '/mod/quiz/accessrule/tagproctoring/dropbox_callback.php';
if ($error !== '' || !\quizaccess_tagproctoring\local\dropbox_store::exchange_code($code, $callback)) {
    redirect($settingsurl, get_string('dropbox_connect_failed', $plugin), null, \core\output\notification::NOTIFY_ERROR);
}
$store = \quizaccess_tagproctoring\local\dropbox_store::from_config(false);
$name = $store ? $store->account_name() : '';
if ($name === '') {
    foreach (['dropbox_refresh_token', 'dropbox_access_token', 'dropbox_access_expires', 'dropbox_account'] as $setting) {
        unset_config($setting, $plugin);
    }
    redirect($settingsurl, get_string('dropbox_connect_failed', $plugin), null, \core\output\notification::NOTIFY_ERROR);
}
set_config('dropbox_account', $name, $plugin);
redirect($settingsurl, get_string('dropbox_connect_success', $plugin), null, \core\output\notification::NOTIFY_SUCCESS);
