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
 * Start Dropbox OAuth.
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
require_sesskey();
$key = (string) get_config($plugin, 'dropbox_appkey');
$secret = (string) get_config($plugin, 'dropbox_appsecret');
if ($key === '' || $secret === '') {
    redirect($settingsurl, get_string('dropbox_credentials_missing', $plugin), null, \core\output\notification::NOTIFY_ERROR);
}
$callback = $CFG->wwwroot . '/mod/quiz/accessrule/tagproctoring/dropbox_callback.php';
$SESSION->quizaccess_tagproctoring_dropbox_state = random_string(32);
$url = new moodle_url('https://www.dropbox.com/oauth2/authorize', [
    'client_id' => $key, 'response_type' => 'code', 'token_access_type' => 'offline',
    'redirect_uri' => $callback, 'state' => $SESSION->quizaccess_tagproctoring_dropbox_state,
]);
redirect($url);
