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
 * Shared recipients for proctoring notifications.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Resolve configured addresses or users allowed to view the report.
 */
class alert_recipients {
    /**
     * Get configured alert recipients, falling back to quiz teachers.
     *
     * @param \context $context Quiz module context.
     * @return array Recipient records suitable for email_to_user().
     */
    public static function get(\context $context): array {
        $configured = trim((string) get_config('quizaccess_tagproctoring', 'emailrecipients'));

        if ($configured !== '') {
            $emails     = preg_split('/[\s,;]+/', $configured, -1, PREG_SPLIT_NO_EMPTY);
            $recipients = [];

            foreach (array_unique($emails) as $email) {
                $email = trim($email);
                if (!validate_email($email)) {
                    continue;
                }

                $recipient                  = new \stdClass();
                $recipient->id              = -99;
                $recipient->email           = $email;
                $recipient->firstname       = get_string('pluginname', 'quizaccess_tagproctoring');
                $recipient->lastname        = get_string('email_recipient_lastname', 'quizaccess_tagproctoring');
                $recipient->firstnamephonetic = '';
                $recipient->lastnamephonetic  = '';
                $recipient->middlename        = '';
                $recipient->alternatename     = '';
                $recipient->mailformat        = FORMAT_PLAIN;
                $recipient->maildisplay       = 1;
                $recipient->lang              = current_language();
                $recipient->deleted           = 0;
                $recipient->suspended         = 0;
                $recipients[]               = $recipient;
            }

            return $recipients;
        }

        return get_users_by_capability(
            $context,
            'quizaccess/tagproctoring:viewreport',
            'u.*',
            'u.lastname ASC'
        );
    }
}
