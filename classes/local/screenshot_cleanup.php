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
 * Common storage for proctoring media.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Deletes screenshot evidence while retaining failed external deletions for retry.
 */
final class screenshot_cleanup {
    /**
     * Delete one screenshot.
     *
     * @param \stdClass $shot Screenshot record.
     * @param media_store|null $store Configured external store.
     * @return bool Whether all evidence was deleted.
     */
    public static function delete(\stdClass $shot, ?media_store $store): bool {
        global $DB;
        if ($store) {
            try {
                if (
                    !$store->delete($store->object_key(
                        (int) $shot->quizid,
                        (int) $shot->userid,
                        'screenshots',
                        $shot->filename
                    ))
                ) {
                    debugging('External screenshot deletion failed; retained for retry.', DEBUG_DEVELOPER);
                    return false;
                }
            } catch (\Throwable $e) {
                // Do not lose the key: the orphan cleanup task will retry this record.
                debugging('External screenshot deletion failed; retained for retry.', DEBUG_DEVELOPER);
                return false;
            }
        }
        $cm = get_coursemodule_from_instance('quiz', $shot->quizid, 0, false, IGNORE_MISSING);
        if ($cm) {
            $context = \context_module::instance($cm->id);
            $file = get_file_storage()->get_file(
                $context->id,
                'quizaccess_tagproctoring',
                'screenshots',
                $shot->userid,
                '/',
                $shot->filename
            );
            if ($file) {
                $file->delete();
            }
        }
        $DB->delete_records('quizaccess_tagproctoring_screenshots', ['id' => $shot->id]);
        return true;
    }
}
