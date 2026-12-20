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
 * Start AI reviews and read their state.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * State of the AI review of quiz attempts, and starting one on request.
 */
class aireview_runs {
    /** @var int Seconds after which a review that never finished can be started again. */
    private const STALE_SECONDS = HOURSECS;

    /**
     * Whether an AI service is connected and this quiz keeps pictures to analyse.
     *
     * @param int $quizid Quiz ID.
     * @return bool
     */
    public static function available(int $quizid): bool {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        return quizaccess_tagproctoring_aireview_config() !== null && !scan_record::is_practice($quizid);
    }

    /**
     * Whether a picture needs a look by the teacher.
     *
     * @param \stdClass $row AI review row.
     * @return bool
     */
    public static function is_finding(\stdClass $row): bool {
        if ($row->source === 'run' || $row->status !== 'done') {
            return false;
        }
        return (int) $row->people > 1 || (int) $row->faces > 1 || !empty($row->faceturned) || self::objects($row)
            // Screen captures normally show no face, so only an empty selfie counts.
            || ($row->source === 'selfie' && $row->faces !== null && (int) $row->faces === 0);
    }

    /**
     * Objects the AI saw in a picture.
     *
     * @param \stdClass $row AI review row.
     * @return string[] Object codes.
     */
    public static function objects(\stdClass $row): array {
        $objects = json_decode($row->objects ?? '', true);
        return is_array($objects) ? array_values(array_filter($objects, 'is_string')) : [];
    }

    /**
     * State of one attempt, from its AI review rows.
     *
     * @param \stdClass[] $rows AI review rows of the attempt.
     * @return array State (none, pending, failed, findings or clear) and its label for the teacher.
     */
    public static function state(array $rows): array {
        $run = null;
        $findings = 0;
        $done = 0;
        foreach ($rows as $row) {
            if ($row->source === 'run') {
                $run = $row;
            } else {
                $findings += (int) self::is_finding($row);
                $done += (int) ($row->status === 'done');
            }
        }
        $component = 'quizaccess_tagproctoring';
        if (!$rows) {
            return ['state' => 'none', 'label' => get_string('aireview_state_none', $component)];
        }
        if ($run && in_array($run->status, ['queued', 'running'], true)) {
            return ['state' => 'pending', 'label' => get_string('aireview_status_pending', $component)];
        }
        if (($run && $run->status === 'failed') || !$done) {
            return ['state' => 'failed', 'label' => get_string('aireview_status_error', $component)];
        }
        return $findings
            ? ['state' => 'findings', 'label' => get_string('aireview_state_findings', $component, $findings)]
            : ['state' => 'clear', 'label' => get_string('aireview_state_clear', $component)];
    }

    /**
     * States for the report buttons. Attempts without results have no button while no AI service is connected.
     *
     * @param int $quizid Quiz ID.
     * @param int[] $attemptids Finished attempt IDs.
     * @return array States indexed by attempt ID.
     */
    public static function states(int $quizid, array $attemptids): array {
        global $DB;
        $grouped = [];
        $fields = 'id, attemptid, source, status, people, faces, objects, faceturned';
        $rows = $DB->get_records('quizaccess_tagproctoring_aireview', ['quizid' => $quizid], 'id ASC', $fields);
        foreach ($rows as $row) {
            $grouped[(int) $row->attemptid][] = $row;
        }
        $available = self::available($quizid);
        $states = [];
        foreach ($attemptids as $attemptid) {
            $rows = $grouped[(int) $attemptid] ?? [];
            if ($rows || $available) {
                $states[(int) $attemptid] = self::state($rows);
            }
        }
        return $states;
    }

    /**
     * Whether a teacher can start the review of an attempt now.
     *
     * @param \stdClass $attempt Quiz attempt.
     * @return bool
     */
    public static function can_start(\stdClass $attempt): bool {
        global $DB;
        if ($attempt->state !== 'finished' || !empty($attempt->preview) || !self::available((int) $attempt->quiz)) {
            return false;
        }
        $run = $DB->get_record('quizaccess_tagproctoring_aireview', ['attemptid' => $attempt->id, 'source' => 'run']);
        return !$run || !in_array($run->status, ['queued', 'running'], true)
            || (int) $run->timecreated < time() - self::STALE_SECONDS;
    }

    /**
     * Queue the review of an attempt.
     *
     * @param \stdClass $attempt Quiz attempt.
     * @return bool False when it cannot be started now.
     */
    public static function start(\stdClass $attempt): bool {
        global $DB;
        if (!self::can_start($attempt)) {
            return false;
        }
        $run = $DB->get_record('quizaccess_tagproctoring_aireview', ['attemptid' => $attempt->id, 'source' => 'run']);
        if ($run) {
            $DB->update_record('quizaccess_tagproctoring_aireview', (object) [
                'id' => $run->id, 'status' => 'queued', 'timecreated' => time(),
            ]);
        } else {
            // The teacher who starts it reads the result in the report: no summary email for this one.
            $DB->insert_record('quizaccess_tagproctoring_aireview', (object) [
                'quizid' => $attempt->quiz, 'userid' => $attempt->userid, 'attemptid' => $attempt->id,
                'source' => 'run', 'sourceref' => '', 'status' => 'queued', 'timecreated' => time(), 'summarysent' => time(),
            ]);
        }
        $task = new \quizaccess_tagproctoring\task\aireview_attempt();
        $task->set_custom_data(['attemptid' => (int) $attempt->id]);
        \core\task\manager::queue_adhoc_task($task, true);
        return true;
    }
}
