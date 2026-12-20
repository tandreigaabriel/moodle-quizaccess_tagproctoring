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
 * Compare vision-model suggestions with detector flags.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\output;

use quizaccess_tagproctoring\local\aireview_compare;

/**
 * Prepares the teacher's AI suggestions panel.
 */
class aireview_panel {
    /**
     * Prepare display data for one attempt.
     *
     * @param int $attemptid Attempt ID.
     * @return array|null Panel data, or null when there are no results.
     */
    public static function for_attempt(int $attemptid): ?array {
        global $DB;
        $rows = $DB->get_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid], 'id ASC');
        if (!$rows) {
            return null;
        }
        $data = ['analysed' => 0, 'errors' => 0, 'images' => [], 'signals' => []];
        $pending = 0;
        $runstatus = null;
        foreach ($rows as $row) {
            if ($row->source === 'run') {
                $runstatus = $row->status;
                continue;
            }
            $done = $row->status === 'done';
            $data['analysed'] += (int) $done;
            $data['errors'] += (int) ($row->status === 'error');
            $pending += (int) (!$done && $row->status !== 'error');
            $objects = json_decode($row->objects ?? '', true);
            $objects = is_array($objects) ? array_filter($objects, 'is_string') : [];
            $data['images'][] = [
                'source' => self::source($row->source), 'reference' => self::reference($row->source, $row->sourceref),
                'people' => $done && $row->people !== null ? (string) $row->people : '—',
                'faces' => $done && $row->faces !== null ? (string) $row->faces :
                    get_string('aireview_unavailable', 'quizaccess_tagproctoring'),
                'objects' => implode(', ', $objects),
                'turned' => !$done || $row->faceturned === null ? '—' : get_string(
                    $row->faceturned ? 'yes' : 'no'
                ),
                'note' => $row->note ?? '', 'status' => self::status($row->status),
            ];
        }
        $data['progressunknown'] = $runstatus === null;
        $data['status'] = self::status($runstatus === 'failed' ? 'error' :
            ($runstatus === 'done' ? 'done' : ($runstatus !== null ? 'pending' :
                ($pending ? 'pending' : ($data['errors'] ? 'error' : 'done')))));
        $data['summary'] = get_string('aireview_summary', 'quizaccess_tagproctoring', (object) $data);
        foreach (aireview_compare::for_attempt($attemptid)['details'] as $signal) {
            $references = array_map(
                static fn($ref) => self::reference($signal['source'], $ref),
                $signal['references']
            );
            $data['signals'][] = [
                'kind' => get_string('aireview_' . $signal['kind'], 'quizaccess_tagproctoring'),
                'label' => $signal['label'], 'source' => self::source($signal['source']),
                'references' => implode(', ', $references),
            ];
        }
        return $data;
    }

    /**
     * Localise the source.
     * @param string $source Source identifier.
     * @return string Localised source.
     */
    private static function source(string $source): string {
        $key = in_array($source, ['scanframe', 'screenshot', 'selfie', 'idphoto']) ? $source : 'other';
        return get_string('aireview_source_' . $key, 'quizaccess_tagproctoring');
    }

    /**
     * Format a reference.
     * @param string $source Source identifier.
     * @param string $ref Stored reference.
     * @return string Display reference.
     */
    private static function reference(string $source, string $ref): string {
        if ($source === 'scanframe' && preg_match('/#([0-9]+)$/', $ref, $matches)) {
            return get_string('aireview_second', 'quizaccess_tagproctoring', $matches[1]);
        }
        return $ref;
    }

    /**
     * Localise a status.
     * @param string $status Stored status.
     * @return string Localised status.
     */
    private static function status(string $status): string {
        $key = in_array($status, ['done', 'error']) ? $status : 'pending';
        return get_string('aireview_status_' . $key, 'quizaccess_tagproctoring');
    }
}
