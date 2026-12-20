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
     * @var string[] Objects that can send an attempt to the teacher, with their name in the "Flagged object types" setting.
     * A laptop may be the exam computer, so it is only shown.
     */
    private const REVIEW_OBJECTS = ['phone' => 'cell phone', 'tablet' => 'tablet', 'book' => 'book'];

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
     * Whether attempts are analysed without a click, right after submission (the default).
     *
     * @return bool
     */
    public static function automatic(): bool {
        return get_config('quizaccess_tagproctoring', 'aireview_mode') !== 'manual';
    }

    /**
     * People in a picture. An ID photo shows the card and often the student holding it, so nobody is counted there.
     *
     * @param \stdClass $row AI review row.
     * @return int
     */
    public static function people(\stdClass $row): int {
        return $row->source === 'idphoto' ? 0 : max((int) $row->people, (int) $row->faces);
    }

    /**
     * Whether the camera took the picture. A capture of the screen may show people or phones that belong to a question.
     *
     * @param \stdClass $row AI review row.
     * @return bool
     */
    private static function from_camera(\stdClass $row): bool {
        return in_array($row->source, ['selfie', 'scanframe'], true)
            || ($row->source === 'screenshot' && preg_match('/^(webcam|[a-z]+_cam)_/', (string) $row->sourceref));
    }

    /**
     * Objects that send an attempt to the teacher: those the administrator left in "Flagged object types", the same
     * list the room scan uses (an empty setting means the default list, as there).
     *
     * @return string[]
     */
    private static function review_objects(): array {
        $listed = trim((string) get_config('quizaccess_tagproctoring', 'ai_flagged_objects'));
        if ($listed === '') {
            return array_keys(self::REVIEW_OBJECTS);
        }
        $listed = array_map('trim', explode("\n", \core_text::strtolower($listed)));
        return array_keys(array_intersect(self::REVIEW_OBJECTS, $listed));
    }

    /**
     * What the AI saw that sends the attempt to the teacher, in plain words.
     *
     * @param \stdClass[] $rows AI review rows of the attempt.
     * @return string[]
     */
    public static function reasons(array $rows): array {
        $people = 0;
        $objects = [];
        foreach ($rows as $row) {
            if ($row->source === 'run' || $row->status !== 'done' || !self::from_camera($row)) {
                continue;
            }
            $people = max($people, self::people($row));
            $objects = array_merge($objects, self::objects($row));
        }
        $reasons = $people > 1 ? [get_string('aireview_find_people', 'quizaccess_tagproctoring', $people)] : [];
        foreach (array_intersect(self::review_objects(), $objects) as $object) {
            $reasons[] = get_string('aireview_object_' . $object, 'quizaccess_tagproctoring');
        }
        return $reasons;
    }

    /**
     * Whether a review is waiting or running. One that stopped without an answer (for example, the server was
     * restarted) counts as failed after a while, so it can be started again.
     *
     * @param \stdClass $run The "run" row of the attempt.
     * @return bool
     */
    private static function in_progress(\stdClass $run): bool {
        return in_array($run->status, ['queued', 'running'], true)
            && (int) $run->timecreated >= time() - self::STALE_SECONDS;
    }

    /**
     * Effect of the AI review on the status of the attempt. It can only ask for a review: it never lowers a status
     * and never marks an attempt high risk.
     *
     * @param \stdClass[] $rows AI review rows of the attempt.
     * @return array Effect (review, checking or empty) and the note for the teacher.
     */
    public static function effect(array $rows): array {
        $component = 'quizaccess_tagproctoring';
        $run = null;
        $done = 0;
        $total = 0;
        foreach ($rows as $row) {
            if ($row->source === 'run') {
                $run = $row;
            } else {
                $total++;
                $done += (int) ($row->status === 'done');
            }
        }
        if ($run && self::in_progress($run)) {
            return ['effect' => 'checking', 'note' => get_string('aireview_status_checking', $component)];
        }
        if ($reasons = self::reasons($rows)) {
            return ['effect' => 'review', 'note' => get_string('aireview_note_saw', $component, implode(', ', $reasons))];
        }
        if (!$run || $run->status !== 'done' || !$done) {
            return ['effect' => '', 'note' => get_string('aireview_note_unchecked', $component)];
        }
        return ['effect' => '', 'note' => $done < $total
            ? get_string('aireview_note_partial', $component, (object) ['done' => $done, 'total' => $total]) : ''];
    }

    /**
     * Status of an attempt with the AI review taken into account.
     *
     * @param string $risk Automatic risk: high, medium or low.
     * @param string $effect Effect of the AI review.
     * @return string high, medium, low or checking.
     */
    public static function combine(string $risk, string $effect): string {
        if ($risk !== 'low') {
            return $risk;
        }
        return ['review' => 'medium', 'checking' => 'checking'][$effect] ?? $risk;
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
        return self::people($row) > 1 || !empty($row->faceturned) || self::objects($row)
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
        if ($run && self::in_progress($run)) {
            return ['state' => 'pending', 'label' => get_string('aireview_status_pending', $component)];
        }
        if (($run && $run->status !== 'done') || !$done) {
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
     * @return array States and effects on the status, indexed by attempt ID.
     */
    public static function states(int $quizid, array $attemptids): array {
        global $DB;
        $grouped = [];
        $fields = 'id, attemptid, source, status, people, faces, objects, faceturned, sourceref, timecreated';
        $rows = $DB->get_records('quizaccess_tagproctoring_aireview', ['quizid' => $quizid], 'id ASC', $fields);
        foreach ($rows as $row) {
            $grouped[(int) $row->attemptid][] = $row;
        }
        $available = self::available($quizid);
        $states = [];
        foreach ($attemptids as $attemptid) {
            $rows = $grouped[(int) $attemptid] ?? [];
            if ($rows || $available) {
                $states[(int) $attemptid] = self::state($rows) + self::effect($rows);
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
        return !$run || !self::in_progress($run);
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
