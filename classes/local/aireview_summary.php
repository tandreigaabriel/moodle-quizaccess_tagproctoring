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
 * Persist student evidence without accepting a teacher identity verdict.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\local;

/**
 * Select completed AI reviews eligible for a quiz summary.
 */
class aireview_summary {
    /**
     * Return unsent attempt IDs grouped by quiz.
     * @param int $now Current timestamp.
     * @return array Quiz IDs mapped to attempt IDs.
     */
    public function ready_batches(int $now): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        if (quizaccess_tagproctoring_aireview_config() === null) {
            return [];
        }
        $sql = "SELECT ar.id, ar.quizid, ar.attemptid
                  FROM {quizaccess_tagproctoring_aireview} ar
                  JOIN {quiz_attempts} a ON a.id = ar.attemptid AND a.quiz = ar.quizid
                 WHERE ar.source = :source AND ar.summarysent = :sent
                   AND ar.status IN (:done, :failed)
              ORDER BY ar.quizid, ar.attemptid, ar.id";
        $rows = $DB->get_records_sql($sql, ['source' => 'run', 'sent' => 0, 'done' => 'done', 'failed' => 'failed']);
        $candidates = [];
        foreach ($rows as $row) {
            $candidates[(int) $row->quizid][] = (int) $row->attemptid;
        }
        $result = [];
        foreach ($candidates as $quizid => $attemptids) {
            if (scan_record::is_practice($quizid)) {
                continue;
            }
            $pending = "SELECT 1 FROM {quiz_attempts} a
                         WHERE a.quiz = :quizid AND (a.state IN (:inprogress, :overdue)
                            OR (a.state = :finished AND EXISTS (
                                SELECT 1 FROM {quizaccess_tagproctoring_aireview} ar
                                 WHERE ar.attemptid = a.id AND ar.source = :source
                                   AND ar.status IN (:queued, :running))))";
            if (
                $DB->record_exists_sql($pending, ['quizid' => $quizid, 'inprogress' => 'inprogress',
                    'overdue' => 'overdue', 'finished' => 'finished', 'source' => 'run',
                    'queued' => 'queued', 'running' => 'running'])
            ) {
                continue;
            }
            $close = (int) $DB->get_field('quiz', 'timeclose', ['id' => $quizid], MUST_EXIST);
            $overrides = $DB->get_records('quiz_overrides', ['quiz' => $quizid], '', 'id,timeclose');
            $unlimited = $close === 0;
            foreach ($overrides as $override) {
                if ($override->timeclose !== null) {
                    $value = (int) $override->timeclose;
                    $unlimited = $unlimited || $value === 0;
                    $close = max($close, $value);
                }
            }
            if ($unlimited) {
                $last = $DB->get_field_sql(
                    'SELECT MAX(timefinish) FROM {quiz_attempts} WHERE quiz = :quiz AND state = :state',
                    ['quiz' => $quizid, 'state' => 'finished']
                );
                if (!$last || $now - (int) $last < DAYSECS) {
                    continue;
                }
            } else if ($now <= $close) {
                continue;
            }
            $result[$quizid] = array_values(array_unique($attemptids));
        }
        return $result;
    }

    /**
     * Mark run rows after successful delivery.
     * @param array $attemptids Attempt IDs.
     */
    public function mark_sent(array $attemptids): void {
        global $DB;
        if (!$attemptids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED);
        $params['source'] = 'run';
        $params['sent'] = time();
        $DB->execute("UPDATE {quizaccess_tagproctoring_aireview} SET summarysent = :sent
                       WHERE source = :source AND attemptid $in", $params);
    }

    /**
     * Build a plain text summary, without images.
     *
     * @param \stdClass $quiz Quiz record.
     * @param array $attemptids Attempt IDs.
     * @param \moodle_url $url Report URL.
     * @return array Subject and body.
     */
    public function content(\stdClass $quiz, array $attemptids, \moodle_url $url): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED);
        $attempts = $DB->get_records_sql("SELECT u.*, a.id, a.attempt FROM {quiz_attempts} a
            JOIN {user} u ON u.id = a.userid WHERE a.id $in", $params);
        $rows = $DB->get_records_select('quizaccess_tagproctoring_aireview', "attemptid $in", $params, 'id');
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->attemptid][] = $row;
        }
        $failed = 0;
        $without = 0;
        $observations = [];
        foreach ($attempts as $attempt) {
            $people = 0;
            $faces = 0;
            $objects = [];
            $turned = false;
            $zero = false;
            foreach ($grouped[$attempt->id] ?? [] as $row) {
                if ($row->source === 'run') {
                    $failed += (int) ($row->status === 'failed');
                    continue;
                }
                if ($row->status !== 'done') {
                    continue;
                }
                if ($row->source !== 'idphoto') {
                    // An ID photo shows the card and often the student holding it: that is not a second person.
                    $people = max($people, (int) $row->people);
                    $faces = max($faces, (int) $row->faces);
                }
                // Screen captures normally show no face, so only an empty selfie is worth reporting.
                $zero = $zero || ($row->source === 'selfie' && $row->faces !== null && (int) $row->faces === 0);
                foreach (json_decode($row->objects ?? '[]', true) ?: [] as $object) {
                    if (is_string($object)) {
                        $objects[$object] = $object;
                    }
                }
                $turned = $turned || (bool) $row->faceturned;
            }
            if ($people > 1 || $faces > 1 || $zero || $objects || $turned) {
                $a = (object) ['student' => fullname($attempt), 'attempt' => $attempt->attempt,
                    'people' => $people, 'faces' => $faces, 'objects' => implode(', ', $objects),
                    'turned' => $turned ? get_string('yes') : get_string('no')];
                $observations[] = get_string('aireview_summary_observation', 'quizaccess_tagproctoring', $a);
            } else {
                $without++;
            }
        }
        $quizname = html_entity_decode(format_string(s($quiz->name), true, ['escape' => false]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $subject = get_string('aireview_summary_subject', 'quizaccess_tagproctoring', (object) ['quiz' => $quizname]);
        $totals = get_string(
            'aireview_summary_totals',
            'quizaccess_tagproctoring',
            (object) ['total' => count($attempts), 'failed' => $failed]
        );
        $body = implode("\n", array_merge([$subject, $totals], $observations, [
            get_string('aireview_summary_without', 'quizaccess_tagproctoring', (object) ['count' => $without]),
            get_string('aireview_summary_decision', 'quizaccess_tagproctoring'), $url->out(false),
        ]));
        return [$subject, $body];
    }
}
