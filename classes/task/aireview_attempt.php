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
 * Background review of a submitted attempt.
 *
 * @package quizaccess_tagproctoring
 * @copyright 2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_tagproctoring\task;

use quizaccess_tagproctoring\local\aireview_client;
use quizaccess_tagproctoring\local\media_stores;
use quizaccess_tagproctoring\local\scan_record;

/**
 * Processes the available evidence with the configured vision model.
 */
class aireview_attempt extends \core\task\adhoc_task {
    /** Safety limit of frames taken from one room scan (20 minutes at one frame every two seconds). */
    private const MAX_EXTRACTED_FRAMES = 600;

    /**
     * Execute the background review.
     */
    public function execute(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/accessrule/tagproctoring/lib.php');
        require_once($CFG->libdir . '/filelib.php');
        $config = quizaccess_tagproctoring_aireview_config();
        $attemptid = (int) $this->get_custom_data()->attemptid;
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt) {
            return;
        }
        if (!$config || scan_record::is_practice((int) $attempt->quiz)) {
            // AI review was turned off after queueing (or a practice quiz): close the marker, do not retry the task.
            $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'failed', ['attemptid' => $attemptid, 'source' => 'run']);
            return;
        }
        $marker = $DB->get_record('quizaccess_tagproctoring_aireview', ['attemptid' => $attemptid, 'source' => 'run']);
        if (!$marker) {
            $marker = (object) ['quizid' => $attempt->quiz, 'userid' => $attempt->userid, 'attemptid' => $attemptid,
                'source' => 'run', 'sourceref' => '', 'status' => 'queued', 'timecreated' => time()];
            $marker->id = $DB->insert_record('quizaccess_tagproctoring_aireview', $marker);
        }
        try {
            $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'running', ['id' => $marker->id]);
            $quizid = (int) $attempt->quiz;
            $userid = (int) $attempt->userid;
            $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, MUST_EXIST);
            $context = \context_module::instance($cm->id);
            $scan = self::scan_for_attempt($quizid, $userid, $attemptid);
            $items = [];
            foreach ($config['external'] ? ['selfie'] : ['selfie', 'idphoto'] as $area) {
                $filename = $scan->{$area . '_filename'} ?? '';
                if (scan_record::is_stored_file($filename)) {
                    $items[] = [$area, $filename, null];
                }
            }
            $identity = $items;
            $scanframes = [];
            $dir = make_request_directory() . '/aireview-' . bin2hex(random_bytes(8));
            if (!mkdir($dir, 0700)) {
                throw new \moodle_exception('cannotcreatetempdir');
            }
            try {
                if (
                    $config['ffmpeg'] !== '' && intdiv($config['maxframes'], 2) > 0 && $scan
                    && scan_record::is_stored_file($scan->filename)
                ) {
                    $video = $this->read_media($context->id, $quizid, $userid, 'roomscan', $scan->filename);
                    if ($video !== null) {
                        $path = $dir . '/scan';
                        file_put_contents($path, $video);
                        foreach (self::extract_frames($config['ffmpeg'], $path, $dir) as $index => $frame) {
                            $scanframes[] = ['scanframe', $scan->filename . '#' . self::frame_timestamp($index), $frame];
                        }
                    }
                }
                $shots = array_values($DB->get_records(
                    'quizaccess_tagproctoring_screenshots',
                    ['attemptid' => $attemptid],
                    'timecreated ASC, id ASC'
                ));
                $shots = array_map(static fn($shot) => ['screenshot', $shot->filename, null], $shots);
                $items = self::select_items($identity, $scanframes, $shots, $config['maxframes']);
                // Earlier results stay until there are new ones: a service that is down must not erase what was found.
                $select = 'attemptid = :attemptid AND id <> :markerid';
                $params = ['attemptid' => $attemptid, 'markerid' => $marker->id];
                $earlier = $DB->get_records_select_menu('quizaccess_tagproctoring_aireview', $select, $params, '', 'id, status');
                $new = [];
                $analysed = false;
                $client = new aireview_client($config);
                foreach (array_slice($items, 0, $config['maxframes']) as [$source, $ref, $path]) {
                    $row = (object) ['quizid' => $quizid, 'userid' => $userid, 'attemptid' => $attemptid,
                        'source' => $source, 'sourceref' => $ref, 'status' => 'error', 'note' => 'invalid_response',
                        'timecreated' => time()];
                    try {
                        $bytes = $path ? file_get_contents($path) : $this->read_media(
                            $context->id,
                            $quizid,
                            $userid,
                            $source === 'screenshot' ? 'screenshots' : $source,
                            $ref
                        );
                        if (!$bytes) {
                            throw new \RuntimeException('invalid_response');
                        }
                        $result = $client->analyse($bytes);
                        $row->status = 'done';
                        $analysed = true;
                        $row->people = $result['people'];
                        $row->faces = $result['faces'];
                        $row->objects = json_encode($result['objects']);
                        $row->faceturned = (int) $result['face_turned'];
                        $row->note = $result['note'];
                    } catch (\Throwable $e) {
                        $reason = $e->getMessage();
                        $row->note = preg_match('/^(blocked|timeout|invalid_response|http_[1-5][0-9]{2})$/D', $reason)
                        ? $reason : 'invalid_response';
                    }
                    $new[] = $DB->insert_record('quizaccess_tagproctoring_aireview', $row);
                }
                $keep = !$analysed && in_array('done', $earlier, true);
                $DB->delete_records_list('quizaccess_tagproctoring_aireview', 'id', $keep ? $new : array_keys($earlier));
            } finally {
                fulldelete($dir);
            }
            $DB->set_field('quizaccess_tagproctoring_aireview', 'status', $keep ? 'failed' : 'done', ['id' => $marker->id]);
        } catch (\Throwable $e) {
            $DB->set_field('quizaccess_tagproctoring_aireview', 'status', 'failed', ['id' => $marker->id]);
            throw $e;
        }
    }

    /**
     * Extract one frame every two seconds from the whole room scan; select_items() picks the ones to send.
     * @param string $ffmpeg FFmpeg executable.
     * @param string $path Video file.
     * @param string $dir Directory for the frames.
     * @return string[] Frame files in order.
     */
    public static function extract_frames(string $ffmpeg, string $path, string $dir): array {
        $command = escapeshellarg($ffmpeg) . ' -v error -i ' . escapeshellarg($path)
            . ' -vf fps=1/2 -frames:v ' . self::MAX_EXTRACTED_FRAMES . ' ' . escapeshellarg($dir . '/frame-%06d.jpg')
            . ' 2>/dev/null';
        exec($command, $output, $exitcode);
        return glob($dir . '/frame-*.jpg') ?: [];
    }

    /**
     * Pick evenly spaced items, the first and the last included (one item: the middle one).
     * @param array $items Items in chronological order.
     * @param int $count Number of items wanted.
     * @return array Selected items.
     */
    private static function spread(array $items, int $count): array {
        $items = array_values($items);
        $count = min($count, count($items));
        $selected = [];
        for ($i = 0; $i < $count; $i++) {
            $selected[] = $items[$count === 1 ? intdiv(count($items) - 1, 2)
                : (int) round($i * (count($items) - 1) / ($count - 1))];
        }
        return $selected;
    }

    /**
     * Select identity images, then evenly spaced room scan frames and screenshots.
     * @param array $identity Identity images.
     * @param array $scanframes Extracted scan frames.
     * @param array $shots Screenshot items in chronological order.
     * @param int $max Total image limit.
     * @return array Selected items.
     */
    public static function select_items(array $identity, array $scanframes, array $shots, int $max): array {
        $max = max(0, $max);
        $items = array_slice($identity, 0, $max);
        $items = array_merge($items, self::spread($scanframes, min(intdiv($max, 2), $max - count($items))));
        return array_merge($items, self::spread($shots, $max - count($items)));
    }

    /**
     * Output timeline timestamp produced by fps=1/2, not the exact source capture time.
     * @param int $index Zero-based frame index.
     * @return int Output timestamp in seconds.
     */
    public static function frame_timestamp(int $index): int {
        return $index * 2;
    }

    /**
     * Room scan and identity photos used for an attempt.
     *
     * A student who did the readiness check again has a newer scan. Its selfie and ID photo belong to the later
     * attempt, so for an earlier attempt only the room scan that was kept is returned.
     *
     * @param int $quizid Quiz ID.
     * @param int $userid Student ID.
     * @param int $attemptid Attempt ID.
     * @return \stdClass|null Scan record.
     */
    public static function scan_for_attempt(int $quizid, int $userid, int $attemptid): ?\stdClass {
        global $DB;
        $owner = ['quizid' => $quizid, 'userid' => $userid];
        $scan = $DB->get_record('quizaccess_tagproctoring_scan', $owner) ?: null;
        if ($scan && (int) $scan->attemptid === $attemptid) {
            return $scan;
        }
        $earlier = $DB->get_records_select(
            'quizaccess_tagproctoring_scanhist',
            'quizid = :quizid AND userid = :userid AND attemptid >= :attemptid',
            $owner + ['attemptid' => $attemptid],
            'attemptid ASC, id DESC',
            '*',
            0,
            1
        );
        return $earlier ? reset($earlier) : $scan;
    }

    /**
     * Read a local or external evidence file.
     * @param int $contextid Module context.
     * @param int $quizid Quiz ID.
     * @param int $userid Student ID.
     * @param string $area File area.
     * @param string $filename Stored file name.
     * @return string|null File contents, or null when unavailable.
     */
    private function read_media(int $contextid, int $quizid, int $userid, string $area, string $filename): ?string {
        $file = get_file_storage()->get_file($contextid, 'quizaccess_tagproctoring', $area, $userid, '/', $filename);
        if ($file) {
            return $file->get_content();
        }
        $store = media_stores::from_config(false);
        if (!$store) {
            return null;
        }
        $url = $store->presigned_url($store->object_key($quizid, $userid, $area, $filename));
        if (!$url) {
            return null;
        }
        $curl = new \curl();
        $bytes = $curl->get($url);
        $info = $curl->get_info();
        return ($info['http_code'] ?? 0) === 200 ? $bytes : null;
    }
}
