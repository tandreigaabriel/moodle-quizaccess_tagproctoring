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
 * Disconnect Dropbox.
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
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        throw new moodle_exception('invalidrequest');
    }
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url(new moodle_url('/mod/quiz/accessrule/tagproctoring/dropbox_disconnect.php'));
    $PAGE->set_title(get_string('dropbox_disconnect', $plugin));
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('dropbox_disconnect_confirm', $plugin),
        new moodle_url('/mod/quiz/accessrule/tagproctoring/dropbox_disconnect.php', ['sesskey' => sesskey()]),
        $settingsurl
    );
    echo $OUTPUT->footer();
    exit;
}
$store = \quizaccess_tagproctoring\local\dropbox_store::from_config(false);
if ($store) {
    try {
        $store->revoke();
    } catch (\Throwable $exception) {
        // Local disconnect must succeed even when Dropbox is unreachable.
        debugging('Dropbox token revocation failed', DEBUG_DEVELOPER);
    }
}
foreach (['dropbox_refresh_token', 'dropbox_access_token', 'dropbox_access_expires', 'dropbox_account'] as $setting) {
    unset_config($setting, $plugin);
}
redirect($settingsurl, get_string('dropbox_disconnected', $plugin));
