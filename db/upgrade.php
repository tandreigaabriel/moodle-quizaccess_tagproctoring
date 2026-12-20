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
 * Database upgrade steps for TAG Proctoring quiz access rule.
 *
 * @package    quizaccess_tagproctoring
 * @copyright  2026 TAG Digital Solutions Ltd <https://tandreig.com>
 * @author     Andrei Toma
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute database upgrades for quizaccess_tagproctoring.
 *
 * @param int $oldversion The current plugin version.
 * @return bool
 */
function xmldb_quizaccess_tagproctoring_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    // 2026041100 - Initial release of tagproctoring.
    if ($oldversion < 2026041100) {
        upgrade_plugin_savepoint(true, 2026041100, 'quizaccess', 'tagproctoring');
    }

    // 2026041200 - Add face_match_verified and face_match_distance to scan table.
    if ($oldversion < 2026041200) {
        $table = new xmldb_table('quizaccess_tagproctoring_scan');

        $field1 = new xmldb_field(
            'face_match_verified',
            XMLDB_TYPE_INTEGER,
            '2',
            null,
            null,
            null,
            null,
            'scan_suspicious'
        );
        if (!$dbman->field_exists($table, $field1)) {
            $dbman->add_field($table, $field1);
        }

        $field2 = new xmldb_field(
            'face_match_distance',
            XMLDB_TYPE_NUMBER,
            '5',
            null,
            null,
            null,
            null,
            'face_match_verified'
        );
        $field2->setDecimals(3);
        if (!$dbman->field_exists($table, $field2)) {
            $dbman->add_field($table, $field2);
        }

        upgrade_plugin_savepoint(true, 2026041200, 'quizaccess', 'tagproctoring');
    }

    // 2026041300 - Add source column to screenshots table ('webcam' or 'screen').
    if ($oldversion < 2026041300) {
        $table = new xmldb_table('quizaccess_tagproctoring_screenshots');

        $field = new xmldb_field(
            'source',
            XMLDB_TYPE_CHAR,
            '20',
            null,
            false,
            null,
            null,
            'filename'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Back-fill existing rows by deriving source from filename prefix.
        $DB->execute(
            "UPDATE {quizaccess_tagproctoring_screenshots}
                SET source = CASE WHEN " . $DB->sql_like('filename', ':pfx', false) . "
                             THEN 'screen' ELSE 'webcam' END
              WHERE source IS NULL",
            ['pfx' => 'screen_%']
        );

        upgrade_plugin_savepoint(true, 2026041300, 'quizaccess', 'tagproctoring');
    }

    // 2026041400 - Add enableroomscan column to per-quiz settings table.
    if ($oldversion < 2026041400) {
        $table = new xmldb_table('quizaccess_tagproctoring_settings');

        $field = new xmldb_field(
            'enableroomscan',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            1,
            'enabled'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026041400, 'quizaccess', 'tagproctoring');
    }

    // 2026070501 - Add reviewed fields to overrides table; add needs_rescan to scan table.
    if ($oldversion < 2026070501) {
        $ovtable = new xmldb_table('quizaccess_tagproctoring_overrides');

        $f1 = new xmldb_field('reviewed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, 0, 'timecreated');
        if (!$dbman->field_exists($ovtable, $f1)) {
            $dbman->add_field($ovtable, $f1);
        }

        $f2 = new xmldb_field('reviewedby', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'reviewed');
        if (!$dbman->field_exists($ovtable, $f2)) {
            $dbman->add_field($ovtable, $f2);
        }

        $f3 = new xmldb_field('timereviewed', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'reviewedby');
        if (!$dbman->field_exists($ovtable, $f3)) {
            $dbman->add_field($ovtable, $f3);
        }

        $scantable = new xmldb_table('quizaccess_tagproctoring_scan');

        $f4 = new xmldb_field('needs_rescan', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, 0, 'scan_suspicious');
        if (!$dbman->field_exists($scantable, $f4)) {
            $dbman->add_field($scantable, $f4);
        }

        upgrade_plugin_savepoint(true, 2026070501, 'quizaccess', 'tagproctoring');
    }

    // 2026070502 - Add rescanperattempt to per-quiz settings table.
    if ($oldversion < 2026070502) {
        $table = new xmldb_table('quizaccess_tagproctoring_settings');

        $field = new xmldb_field(
            'rescanperattempt',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            0,
            'durationsec'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026070502, 'quizaccess', 'tagproctoring');
    }

    // 2026070505 - Add performance indexes for large concurrent exams.
    if ($oldversion < 2026070505) {
        $scantable = new xmldb_table('quizaccess_tagproctoring_scan');
        $scanattempt = new xmldb_index('attemptid', XMLDB_INDEX_NOTUNIQUE, ['attemptid']);
        if (!$dbman->index_exists($scantable, $scanattempt)) {
            $dbman->add_index($scantable, $scanattempt);
        }

        $screenshotstable = new xmldb_table('quizaccess_tagproctoring_screenshots');
        $screenshotsattempt = new xmldb_index('attemptid', XMLDB_INDEX_NOTUNIQUE, ['attemptid']);
        if (!$dbman->index_exists($screenshotstable, $screenshotsattempt)) {
            $dbman->add_index($screenshotstable, $screenshotsattempt);
        }

        $eventstable = new xmldb_table('quizaccess_tagproctoring_events');
        $eventattempttime = new xmldb_index(
            'attemptid_event_time',
            XMLDB_INDEX_NOTUNIQUE,
            ['attemptid', 'eventtype', 'timecreated']
        );
        if (!$dbman->index_exists($eventstable, $eventattempttime)) {
            $dbman->add_index($eventstable, $eventattempttime);
        }

        upgrade_plugin_savepoint(true, 2026070505, 'quizaccess', 'tagproctoring');
    }

    // 2026071207 - Add timecreated index to scan table for the cleanup task.
    if ($oldversion < 2026071207) {
        $scantable = new xmldb_table('quizaccess_tagproctoring_scan');
        $scantimecreated = new xmldb_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
        if (!$dbman->index_exists($scantable, $scantimecreated)) {
            $dbman->add_index($scantable, $scantimecreated);
        }

        upgrade_plugin_savepoint(true, 2026071207, 'quizaccess', 'tagproctoring');
    }

    // Persist compensation independently of deletable monitoring events.
    if ($oldversion < 2026111200) {
        $table = new xmldb_table('quizaccess_tagproctoring_time');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('attemptid', XMLDB_KEY_UNIQUE, ['attemptid']);
        $table->add_index('quizid_userid', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026111200, 'quizaccess', 'tagproctoring');
    }

    // Room scan duration: the site setting now applies to every quiz; durationsec 0 = use the site setting.
    // 45 was filled in automatically (hard-coded default), so those quizzes now follow the site setting,
    // which is also 45 unless an administrator changed it.
    if ($oldversion < 2026120101) {
        $table = new xmldb_table('quizaccess_tagproctoring_settings');
        $field = new xmldb_field('durationsec', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'enableroomscan');
        $dbman->change_field_default($table, $field);
        $DB->set_field('quizaccess_tagproctoring_settings', 'durationsec', 0, ['durationsec' => 45]);
        upgrade_plugin_savepoint(true, 2026120101, 'quizaccess', 'tagproctoring');
    }

    // One scan row per quiz and student: merge existing duplicates, then make the (quizid, userid) index unique.
    if ($oldversion < 2026120103) {
        require_once(__DIR__ . '/upgradelib.php');
        xmldb_quizaccess_tagproctoring_merge_duplicate_scans();

        $table = new xmldb_table('quizaccess_tagproctoring_scan');
        $oldindex = new xmldb_index('quizid_userid', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'userid']);
        if ($dbman->index_exists($table, $oldindex)) {
            $dbman->drop_index($table, $oldindex);
        }
        $newindex = new xmldb_index('quizid_userid', XMLDB_INDEX_UNIQUE, ['quizid', 'userid']);
        if (!$dbman->index_exists($table, $newindex)) {
            $dbman->add_index($table, $newindex);
        }
        upgrade_plugin_savepoint(true, 2026120103, 'quizaccess', 'tagproctoring');
    }

    // Preserve the previously effective site-wide scan behaviour.
    if ($oldversion < 2026120104) {
        require_once(__DIR__ . '/upgradelib.php');
        $changed = xmldb_quizaccess_tagproctoring_keep_site_scan_behaviour();
        if ($changed) {
            foreach ($changed as $name => $value) {
                mtrace('Previous ' . $name . ': ' . $value);
            }
            mtrace('Site room-scan settings were reset to the behaviour of 1.0.5 (45 s, enabled); '
                . 're-save them in Site administration to apply the new values.');
        }
        upgrade_plugin_savepoint(true, 2026120104, 'quizaccess', 'tagproctoring');
    }

    if ($oldversion < 2026120201) {
        require_once(__DIR__ . '/upgradelib.php');
        foreach (xmldb_quizaccess_tagproctoring_migrate_legacy_zeroes() as $name) {
            if ($name === 'screenshotmingap') {
                mtrace('TAG Proctoring: changed legacy screenshotmingap zero to 1 second');
            } else {
                mtrace('TAG Proctoring: changed legacy zero to default for ' . $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026120201, 'quizaccess', 'tagproctoring');
    }

    if ($oldversion < 2026120300) {
        require_once(__DIR__ . '/upgradelib.php');
        if (xmldb_quizaccess_tagproctoring_migrate_ai_min_detections()) {
            mtrace('TAG Proctoring: changed legacy zero to default for ai_min_detections');
        }
        upgrade_plugin_savepoint(true, 2026120300, 'quizaccess', 'tagproctoring');
    }

    // Keep every room scan: earlier scans are no longer deleted when a new one is recorded.
    if ($oldversion < 2026120401) {
        $table = new xmldb_table('quizaccess_tagproctoring_scanhist');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timereplaced', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('filename', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
        $table->add_field('scan_objects', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('scan_suspicious', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('quizid_userid', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'userid']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120401, 'quizaccess', 'tagproctoring');
    }

    // Room scan in three guided parts (room, desk, under the desk): where each part starts in the video.
    if ($oldversion < 2026120402) {
        foreach (['quizaccess_tagproctoring_scan', 'quizaccess_tagproctoring_scanhist'] as $tablename) {
            $table = new xmldb_table($tablename);
            $field = new xmldb_field('scan_parts', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'scan_suspicious');
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120402, 'quizaccess', 'tagproctoring');
    }

    if ($oldversion < 2026120403) {
        $table = new xmldb_table('quizaccess_tagproctoring_settings');
        $field = new xmldb_field('practicemode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120403, 'quizaccess', 'tagproctoring');
    }

    if ($oldversion < 2026121100) {
        $plg = 'quizaccess_tagproctoring';
        $s3enabled = get_config($plg, 's3_enabled');
        $backend = get_config($plg, 'storage_backend');
        if (empty($backend)) {
            $backend = $s3enabled ? 's3' : 'moodle';
            set_config('storage_backend', $backend, $plg);
        }
        unset_config('s3_enabled', $plg);
        mtrace('quizaccess_tagproctoring: storage_backend set to ' . $backend);
        upgrade_plugin_savepoint(true, 2026121100, 'quizaccess', 'tagproctoring');
    }

    // Per-quiz switch for the ID photo step (on for every existing quiz).
    if ($oldversion < 2026121401) {
        $table = new xmldb_table('quizaccess_tagproctoring_settings');
        $field = new xmldb_field('requireidphoto', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'practicemode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026121401, 'quizaccess', 'tagproctoring');
    }

    // 1.0.24: new "writingtool" event (Grammarly found or blocked) takes a screenshot like the others.
    if ($oldversion < 2026121402) {
        $raw = get_config('quizaccess_tagproctoring', 'screenshotevents');
        if ($raw !== false && $raw !== '') {
            $events = array_filter(explode(',', (string) $raw));
            if (!in_array('writingtool', $events, true)) {
                $events[] = 'writingtool';
                set_config('screenshotevents', implode(',', $events), 'quizaccess_tagproctoring');
            }
        }
        upgrade_plugin_savepoint(true, 2026121402, 'quizaccess', 'tagproctoring');
    }

    // 1.0.24 build 2026121202: screen screenshots 1920 px wide instead of 960 (taskbar icons readable).
    // A width an admin chose (anything other than the old default) is kept.
    if ($oldversion < 2026121403) {
        $width = get_config('quizaccess_tagproctoring', 'screenshot_width');
        if ($width === false || $width === '' || (int) $width === 960) {
            set_config('screenshot_width', 1920, 'quizaccess_tagproctoring');
        }
        upgrade_plugin_savepoint(true, 2026121403, 'quizaccess', 'tagproctoring');
    }

    // 1.0.24 build 2026121204: new "aiextension" event (Monica or Sider found) takes a screenshot like the others.
    if ($oldversion < 2026121404) {
        $raw = get_config('quizaccess_tagproctoring', 'screenshotevents');
        if ($raw !== false && $raw !== '') {
            $events = array_filter(explode(',', (string) $raw));
            if (!in_array('aiextension', $events, true)) {
                $events[] = 'aiextension';
                set_config('screenshotevents', implode(',', $events), 'quizaccess_tagproctoring');
            }
        }
        upgrade_plugin_savepoint(true, 2026121404, 'quizaccess', 'tagproctoring');
    }

    // 1.0.24 build 2026121207: new "faceturnrepeat" event (head turned away too long or too often) takes a
    // webcam photo like the other face events.
    if ($oldversion < 2026121405) {
        $raw = get_config('quizaccess_tagproctoring', 'screenshotevents');
        if ($raw !== false && $raw !== '') {
            $events = array_filter(explode(',', (string) $raw));
            if (!in_array('faceturnrepeat', $events, true)) {
                $events[] = 'faceturnrepeat';
                set_config('screenshotevents', implode(',', $events), 'quizaccess_tagproctoring');
            }
        }
        upgrade_plugin_savepoint(true, 2026121405, 'quizaccess', 'tagproctoring');
    }

    // 1.0.24 build 2026121218: "Blank sheet of paper allowed" per exam, and the alive signal of the exam monitor.
    if ($oldversion < 2026121406) {
        $table = new xmldb_table('quizaccess_tagproctoring_settings');
        $field = new xmldb_field('allowpaper', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'requireidphoto');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('quizaccess_tagproctoring_alive');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('minutes', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('attemptid', XMLDB_KEY_UNIQUE, ['attemptid']);
        $table->add_index('quizid_userid', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Attempts started from now on are expected to send the alive signal; older attempts are not judged.
        set_config('alivesince', time(), 'quizaccess_tagproctoring');
        upgrade_plugin_savepoint(true, 2026121406, 'quizaccess', 'tagproctoring');
    }

    // A single head turn is now information only; the score moved to the face-turn pattern (faceturnrepeat).
    // An administrator who had switched the old weight off keeps face turns out of the score.
    if ($oldversion < 2026121407) {
        $plugin = 'quizaccess_tagproctoring';
        $old = get_config($plugin, 'risk_score_faceturn');
        if ($old !== false && $old !== '' && (int) $old === 0 && get_config($plugin, 'risk_score_faceturnrepeat') === false) {
            set_config('risk_score_faceturnrepeat', 0, $plugin);
        }
        unset_config('risk_score_faceturn', $plugin);
        upgrade_plugin_savepoint(true, 2026121407, 'quizaccess', 'tagproctoring');
    }

    if ($oldversion < 2026121408) {
        // The guided room scan sets its own length and bitrate; these settings no longer did anything.
        unset_config('scan_min_record_seconds', 'quizaccess_tagproctoring');
        unset_config('scan_video_bitrate', 'quizaccess_tagproctoring');
        upgrade_plugin_savepoint(true, 2026121408, 'quizaccess', 'tagproctoring');
    }

    // 1.0.11-dev: AI review suggestions (beta, off by default). Sites that ran the earlier AI review
    // development builds (2026121301/2026121302) already have the table; the faces column is added if missing.
    if ($oldversion < 2026121410) {
        $table = new xmldb_table('quizaccess_tagproctoring_aireview');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_field('source', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null);
        $table->add_field('sourceref', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null);
        $table->add_field('people', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('faces', XMLDB_TYPE_INTEGER, '10', null, null, null);
        $table->add_field('objects', XMLDB_TYPE_TEXT, null, null, null, null);
        $table->add_field('faceturned', XMLDB_TYPE_INTEGER, '1', null, null, null);
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('attemptid', XMLDB_INDEX_NOTUNIQUE, ['attemptid']);
        $table->add_index('quizid_userid', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        } else {
            $field = new xmldb_field('faces', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'people');
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026121410, 'quizaccess', 'tagproctoring');
    }

    if ($oldversion < 2026121411) {
        $table = new xmldb_table('quizaccess_tagproctoring_aireview');
        $field = new xmldb_field('summarysent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            // Reviews finished before this version were never part of a summary: mark them sent so the
            // first run does not email teachers about old exams.
            $DB->set_field_select(
                'quizaccess_tagproctoring_aireview',
                'summarysent',
                time(),
                'status IN (:done, :failed)',
                ['done' => 'done', 'failed' => 'failed']
            );
        }
        $index = new xmldb_index('source_summarysent', XMLDB_INDEX_NOTUNIQUE, ['source', 'summarysent']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026121411, 'quizaccess', 'tagproctoring');
    }

    // 1.0.12: an earlier check keeps its identity verdict, so each attempt is rated by its own check.
    if ($oldversion < 2026122004) {
        $table = new xmldb_table('quizaccess_tagproctoring_scanhist');
        foreach (
            [
            new xmldb_field('face_match_verified', XMLDB_TYPE_INTEGER, '2', null, null, null, null, 'scan_parts'),
            new xmldb_field('face_match_distance', XMLDB_TYPE_NUMBER, '5, 3', null, null, null, null, 'face_match_verified'),
            ] as $field
        ) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122004, 'quizaccess', 'tagproctoring');
    }

    return true;
}
