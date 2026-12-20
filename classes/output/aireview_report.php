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
 * AI review of one attempt, shown to teachers in the proctoring report.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\output;

use quizaccess_tagproctoring\local\aireview_runs;
use quizaccess_tagproctoring\local\scan_record;

/**
 * Prepares the AI review window of the proctoring report.
 */
class aireview_report {
    /** @var int Seconds in the queue after which the teacher is told to have Moodle cron checked. */
    private const CRON_HINT_SECONDS = 15 * MINSECS;

    /**
     * Template data for one attempt.
     *
     * @param \stdClass $attempt Quiz attempt.
     * @param \context $context Quiz module context.
     * @param bool $canmanage Whether the viewer may start a review.
     * @return array
     */
    public static function data(\stdClass $attempt, \context $context, bool $canmanage): array {
        global $DB;
        $component = 'quizaccess_tagproctoring';
        $rows = $DB->get_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attempt->id], 'id ASC');
        $state = aireview_runs::state($rows);
        $run = null;
        $findings = [];
        $others = [];
        $errors = [];
        $processed = 0;
        foreach ($rows as $row) {
            // Pictures of an earlier review stay until the new one is complete: do not count them as progress.
            $processed += (int) ($row->source !== 'run' && $run && (int) $row->timecreated >= (int) $run->timecreated);
            if ($row->source === 'run') {
                $run = $row;
            } else if ($row->status !== 'done') {
                $errors[] = (string) $row->note;
            } else {
                $picture = self::picture($row, $context, (int) $attempt->userid);
                if (aireview_runs::is_finding($row)) {
                    $findings[] = $picture;
                } else {
                    $others[] = $picture;
                }
            }
        }
        $pending = $state['state'] === 'pending';
        $canstart = $canmanage && aireview_runs::can_start($attempt);
        $config = quizaccess_tagproctoring_aireview_config();
        return $state + aireview_runs::effect($rows) + [
            'pending' => $pending,
            'none' => $state['state'] === 'none',
            'failed' => $state['state'] === 'failed',
            'clear' => $state['state'] === 'clear',
            'running' => $pending ? get_string(
                'aireview_running',
                $component,
                $run->status === 'running' ? $processed : 0
            ) : '',
            'cronhint' => $pending && $run->status === 'queued' && (int) $run->timecreated < time() - self::CRON_HINT_SECONDS,
            'time' => $run && !$pending ? get_string('aireview_lasttime', $component, userdate($run->timecreated)) : '',
            'errors' => $errors && !$pending ? get_string('aireview_errors', $component, (object) [
                'count' => count($errors),
                'reason' => implode(', ', array_unique($errors)),
            ]) : '',
            'hasfindings' => !$pending && $findings,
            'findingsheading' => get_string('aireview_findings_heading', $component, count($findings)),
            'findings' => $pending ? [] : $findings,
            'hasothers' => !$pending && $others,
            'othersheading' => get_string('aireview_others_heading', $component, count($others)),
            'others' => $pending ? [] : $others,
            'canstart' => $canstart,
            'startlabel' => get_string($rows ? 'aireview_again' : 'aireview_start', $component),
            'startdesc' => $config ? get_string('aireview_start_desc', $component, $config['maxframes']) : '',
        ];
    }

    /**
     * Describe one picture in plain words.
     *
     * @param \stdClass $row AI review row.
     * @param \context $context Quiz module context.
     * @param int $userid Student ID.
     * @return array
     */
    private static function picture(\stdClass $row, \context $context, int $userid): array {
        $component = 'quizaccess_tagproctoring';
        $seen = [];
        $people = aireview_runs::people($row);
        if ($people > 1) {
            $seen[] = get_string('aireview_find_people', $component, $people);
        }
        foreach (aireview_runs::objects($row) as $object) {
            $key = 'aireview_object_' . $object;
            $seen[] = get_string_manager()->string_exists($key, $component) ? get_string($key, $component) : $object;
        }
        if (!empty($row->faceturned)) {
            $seen[] = get_string('aireview_find_turned', $component);
        }
        if ($row->source === 'selfie' && $row->faces !== null && (int) $row->faces === 0) {
            $seen[] = get_string('aireview_find_noface', $component);
        }
        $known = in_array($row->source, ['scanframe', 'screenshot', 'selfie', 'idphoto'], true);
        $source = get_string('aireview_source_' . ($known ? $row->source : 'other'), $component);
        $filename = $row->sourceref;
        $second = null;
        if ($row->source === 'scanframe' && preg_match('/^(.*)#([0-9]+)$/', $row->sourceref, $matches)) {
            [, $filename, $second] = $matches;
        }
        $areas = ['scanframe' => 'roomscan', 'screenshot' => 'screenshots', 'selfie' => 'selfie', 'idphoto' => 'idphoto'];
        $url = '';
        if ($known && scan_record::is_stored_file($filename)) {
            $url = \moodle_url::make_pluginfile_url(
                $context->id,
                $component,
                $areas[$row->source],
                $userid,
                '/',
                $filename
            )->out(false);
        }
        return [
            'source' => $source,
            'seen' => $seen,
            'note' => (string) $row->note,
            // Frames of the room scan are not kept: link to that second of the video.
            'imageurl' => $second === null ? $url : '',
            'videourl' => $second !== null && $url !== '' ? $url . '#t=' . (int) $second : '',
            'moment' => $second !== null ? sprintf('%d:%02d', intdiv((int) $second, 60), (int) $second % 60) : '',
        ];
    }
}
