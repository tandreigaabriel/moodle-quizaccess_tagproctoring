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

namespace quizaccess_tagproctoring\local;

/**
 * Compares aggregate observations; results are suggestions for a human reviewer.
 */
class aireview_compare {
    /**
     * Compare detector observations and AI results belonging to an attempt.
     * @param int $attemptid Quiz attempt ID.
     * @return array Possible misses and false alarms.
     */
    public static function for_attempt(int $attemptid): array {
        global $DB;
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], '*', MUST_EXIST);
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', [
            'quizid' => $attempt->quiz, 'userid' => $attempt->userid,
        ]);
        $scanflags = [];
        if ($scan && (int) $scan->attemptid === $attemptid) {
            $objects = json_decode($scan->scan_objects ?? '', true);
            if (is_array($objects)) {
                foreach ($objects as $label => $count) {
                    if (is_string($label) && is_numeric($count) && $count > 0) {
                        $scanflags[] = $label;
                    }
                }
            }
        }
        $eventflags = [];
        foreach ($DB->get_records('quizaccess_tagproctoring_events', ['attemptid' => $attemptid]) as $event) {
            $eventflags[] = $event->eventtype;
        }
        $rows = $DB->get_records('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid]);
        $scanrows = [];
        $shotrows = [];
        foreach ($rows as $row) {
            if ($row->source === 'scanframe') {
                $scanrows[] = $row;
            } else if ($row->source === 'screenshot') {
                $shotrows[] = $row;
            }
        }
        $scanresult = self::compare($scanrows, $scanflags);
        $shotresult = self::compare($shotrows, $eventflags);
        $details = [];
        foreach (['scanframe' => [$scanresult, $scanrows], 'screenshot' => [$shotresult, $shotrows]] as $source => $data) {
            [$result, $sourcerows] = $data;
            foreach (['possible_miss', 'possible_false_alarm'] as $kind) {
                foreach ($result[$kind] as $label) {
                    $references = [];
                    foreach ($sourcerows as $row) {
                        if ($row->status !== 'done') {
                            continue;
                        }
                        // Misses can be tied to observations; false alarms are source-wide comparisons.
                        if ($kind === 'possible_miss' && !in_array($label, self::compare([$row], [])['possible_miss'])) {
                            continue;
                        }
                        $references[] = $row->sourceref;
                    }
                    $details[] = ['kind' => $kind, 'label' => $label, 'source' => $source,
                        'references' => array_values(array_unique($references))];
                }
            }
        }
        return [
            'details' => $details,
            'possible_miss' => array_values(array_unique(array_merge(
                $scanresult['possible_miss'],
                $shotresult['possible_miss']
            ))),
            'possible_false_alarm' => array_values(array_unique(array_merge(
                $scanresult['possible_false_alarm'],
                $shotresult['possible_false_alarm']
            ))),
        ];
    }

    /**
     * Compare successful AI rows with the plugin flags for the same source.
     * @param array $airows AI rows, as arrays or objects.
     * @param array $pluginflags Detector labels for the same source.
     * @return array Possible misses and false alarms.
     */
    public static function compare(array $airows, array $pluginflags): array {
        $normalize = static function (string $flag): string {
            $flag = strtolower(trim($flag));
            return match ($flag) {
                'extra_person', 'multiple_faces', 'multiplefaces' => 'person',
                'cell phone', 'cell_phone' => 'phone',
                default => $flag,
            };
        };
        $flags = array_unique(array_map($normalize, $pluginflags));
        $seen = [];
        $successful = false;
        foreach ($airows as $item) {
            $row = (array) $item;
            if (($row['status'] ?? 'done') !== 'done') {
                continue;
            }
            $successful = true;
            if (($row['people'] ?? 0) > 1) {
                $seen[] = 'person';
            }
            $objects = $row['objects'] ?? [];
            if (is_string($objects)) {
                $objects = json_decode($objects, true) ?: [];
            }
            foreach ($objects as $object) {
                if (is_string($object)) {
                    $seen[] = $normalize($object);
                }
            }
        }
        $seen = array_unique($seen);
        $comparable = ['person', 'phone', 'book', 'paper', 'laptop'];
        return [
            'possible_miss' => array_values(array_diff(array_intersect($seen, $comparable), $flags)),
            'possible_false_alarm' => $successful ? array_values(array_diff(array_intersect($flags, $comparable), $seen)) : [],
        ];
    }
}
