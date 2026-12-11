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
 * Scheduled task to delete expired proctoring files.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\task;

/**
 * Scheduled task: delete room scan videos, selfies, ID photos, and webcam
 * screenshots that are older than the configured retention period.
 *
 * Runs daily at 03:00 server time (configurable via Site Admin → Tasks).
 * Retention window is set at:
 * Site Admin → Plugins → Quiz access rules → TAG Proctoring → Data retention period.
 */
class cleanup_files extends \core\task\scheduled_task
{
    /**
     * Return the task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanup_files', 'quizaccess_tagproctoring');
    }

    /**
     * Execute the scheduled cleanup task.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $retentiondays = (int) get_config('quizaccess_tagproctoring', 'retentiondays');

        if ($retentiondays <= 0) {
            // Retention set to 0 means keep data forever.
            mtrace(get_string('cron_cleanup_skip', 'quizaccess_tagproctoring'));
            return;
        }

        $cutoff = time() - ($retentiondays * DAYSECS);

        // Get file storage.
        $fs = get_file_storage();

        // Delete old room scan records and files.
        $scans = $DB->get_records_select(
            'quizaccess_tagproctoring_scan',
            'timecreated < :cutoff',
            ['cutoff' => $cutoff]
        );

        $scancount = 0;

        $store = \quizaccess_tagproctoring\local\media_stores::from_config();

        foreach ($scans as $scan) {
            if ($store && \quizaccess_tagproctoring\local\scan_record::is_stored_file($scan->filename)) {
                $store->delete($store->object_key((int) $scan->quizid, (int) $scan->userid, 'roomscan', $scan->filename));
            }
            if ($store) {
                foreach (['selfie', 'idphoto'] as $area) {
                    $store->delete_prefix($store->object_key((int) $scan->quizid, (int) $scan->userid, $area));
                }
            }
            $cm = get_coursemodule_from_instance('quiz', $scan->quizid, 0, false, IGNORE_MISSING);

            if ($cm) {
                $context = \context_module::instance($cm->id);

                $file = $fs->get_file($context->id, 'quizaccess_tagproctoring', 'roomscan', $scan->userid, '/', $scan->filename);
                if ($file) {
                    $file->delete();
                }
                $fs->delete_area_files($context->id, 'quizaccess_tagproctoring', 'selfie', $scan->userid);
                $fs->delete_area_files($context->id, 'quizaccess_tagproctoring', 'idphoto', $scan->userid);
            }

            $DB->delete_records('quizaccess_tagproctoring_scan', ['id' => $scan->id]);
            $scancount++;
        }

        // Earlier room scans past the retention period (the student's current scan may be newer).
        $earlier = $DB->get_records_select(
            'quizaccess_tagproctoring_scanhist',
            'timecreated < :cutoff',
            ['cutoff' => $cutoff]
        );
        foreach ($earlier as $old) {
            if ($store) {
                $store->delete($store->object_key((int) $old->quizid, (int) $old->userid, 'roomscan', $old->filename));
            }
            $cm = get_coursemodule_from_instance('quiz', $old->quizid, 0, false, IGNORE_MISSING);
            if ($cm) {
                $context = \context_module::instance($cm->id);
                $file = $fs->get_file($context->id, 'quizaccess_tagproctoring', 'roomscan', $old->userid, '/', $old->filename);
                if ($file) {
                    $file->delete();
                }
            }
            $DB->delete_records('quizaccess_tagproctoring_scanhist', ['id' => $old->id]);
        }
        // Remove old local uploads that never acquired a current or historical reference.
        $orphanfiles = $DB->get_recordset_sql(
            "SELECT f.* FROM {files} f
              WHERE f.component = :component AND f.filearea = :area AND f.filename <> :directory
                AND f.timecreated < :cutoff
                AND NOT EXISTS (SELECT 1 FROM {quizaccess_tagproctoring_scan} s WHERE s.filename = f.filename)
                AND NOT EXISTS (SELECT 1 FROM {quizaccess_tagproctoring_scanhist} h WHERE h.filename = f.filename)",
            ['component' => 'quizaccess_tagproctoring', 'area' => 'roomscan', 'directory' => '.', 'cutoff' => $cutoff]
        );
        foreach ($orphanfiles as $orphanfile) {
            $file = $fs->get_file_by_id($orphanfile->id);
            if ($file) {
                $file->delete();
            }
        }
        $orphanfiles->close();

        mtrace('TAG Proctoring cleanup: deleted ' . count($earlier) . " earlier room scan(s) older than $retentiondays days.");

        mtrace("TAG Proctoring cleanup: deleted $scancount scan record(s) older than $retentiondays days.");

        // Delete old screenshots and files.
        $sql = "SELECT s.id, s.attemptid, s.userid, s.filename, a.quiz
                  FROM {quizaccess_tagproctoring_screenshots} s
                  JOIN {quiz_attempts} a ON a.id = s.attemptid
                 WHERE a.timefinish < :cutoff AND a.timefinish > 0";

        $shots = $DB->get_records_sql($sql, ['cutoff' => $cutoff]);

        $shotcount = 0;

        foreach ($shots as $shot) {
            if ($store) {
                $store->delete($store->object_key((int) $shot->quiz, (int) $shot->userid, 'screenshots', $shot->filename));
            }
            $cm = get_coursemodule_from_instance('quiz', $shot->quiz, 0, false, IGNORE_MISSING);

            if ($cm) {
                $context = \context_module::instance($cm->id);
                $file = $fs->get_file(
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
            $shotcount++;
        }

        mtrace("TAG Proctoring cleanup: deleted $shotcount screenshot record(s) older than $retentiondays days.");

        // Rows and files left behind when a quiz attempt was deleted in Moodle (there is no
        // attempt-deleted observer): remove them regardless of age, otherwise they live forever.
        $orphans = $DB->get_records_sql(
            "SELECT s.id, s.quizid, s.userid, s.filename
               FROM {quizaccess_tagproctoring_screenshots} s
          LEFT JOIN {quiz_attempts} a ON a.id = s.attemptid
              WHERE a.id IS NULL"
        );
        $orphancount = 0;
        foreach ($orphans as $shot) {
            if ($store) {
                $store->delete($store->object_key((int) $shot->quizid, (int) $shot->userid, 'screenshots', $shot->filename));
            }
            $cm = get_coursemodule_from_instance('quiz', $shot->quizid, 0, false, IGNORE_MISSING);
            if ($cm) {
                $context = \context_module::instance($cm->id);
                $file = $fs->get_file($context->id, 'quizaccess_tagproctoring', 'screenshots', $shot->userid, '/', $shot->filename);
                if ($file) {
                    $file->delete();
                }
            }
            $DB->delete_records('quizaccess_tagproctoring_screenshots', ['id' => $shot->id]);
            $orphancount++;
        }
        $DB->delete_records_select(
            'quizaccess_tagproctoring_events',
            'attemptid > 0 AND attemptid NOT IN (SELECT id FROM {quiz_attempts})'
        );
        mtrace("TAG Proctoring cleanup: deleted $orphancount orphan screenshot record(s) and events of deleted attempts.");

        $DB->delete_records_select(
            'quizaccess_tagproctoring_time',
            'attemptid IN (SELECT id FROM {quiz_attempts} WHERE timefinish > 0 AND timefinish < :cutoff)',
            ['cutoff' => $cutoff]
        );

        // Delete orphaned event records.
        $oldattemptids = $DB->get_fieldset_select(
            'quiz_attempts',
            'id',
            'timefinish < :cutoff AND timefinish > 0',
            ['cutoff' => $cutoff]
        );

        if ($oldattemptids) {
            [$insql, $inparams] = $DB->get_in_or_equal($oldattemptids);

            $evcount = $DB->count_records_select(
                'quizaccess_tagproctoring_events',
                "attemptid $insql",
                $inparams
            );

            $DB->delete_records_select(
                'quizaccess_tagproctoring_events',
                "attemptid $insql",
                $inparams
            );

            mtrace("TAG Proctoring cleanup: deleted $evcount event record(s) for old attempts.");
        }
    }
}
