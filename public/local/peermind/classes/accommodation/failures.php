<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_peermind\accommodation;

use local_peermind\event\accommodation_sync_failed;

/**
 * Visible record of failed recalculations, one per user, company and course (course 0: a recalculation of every
 * course). A successful recalculation clears only the records of the courses it recalculated.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class failures {
    /**
     * Record a failure and log it.
     *
     * @param int $userid
     * @param int $companyid
     * @param int $courseid The course recalculated, or 0 for every course.
     * @param string $errorcode
     * @param string $message
     */
    public static function record(int $userid, int $companyid, int $courseid, string $errorcode, string $message): void {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        $existing = $DB->get_record('local_peermind_sync', ['userid' => $userid, 'companyid' => $companyid,
            'courseid' => $courseid]);
        if ($existing) {
            $existing->errorcode = $errorcode;
            $existing->errormessage = $message;
            $existing->failures++;
            $existing->timemodified = $now;
            $DB->update_record('local_peermind_sync', $existing);
        } else {
            $DB->insert_record('local_peermind_sync', (object) [
                'userid' => $userid,
                'companyid' => $companyid,
                'courseid' => $courseid,
                'errorcode' => $errorcode,
                'errormessage' => $message,
                'failures' => 1,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
        accommodation_sync_failed::create([
            'context' => \context_system::instance(),
            'relateduserid' => $userid,
            'other' => ['companyid' => $companyid, 'courseid' => $courseid, 'errorcode' => $errorcode],
        ])->trigger();
    }

    /**
     * Clear failure records after a recalculation in which Peer Mind answered.
     *
     * @param int $userid
     * @param int $companyid
     * @param int|null $courseid The course recalculated; null when every course was, which also clears the records of
     *     earlier recalculations of single courses or of every course.
     * @param int[] $keep Courses that failed again and keep their record.
     */
    public static function clear(int $userid, int $companyid, ?int $courseid, array $keep = []): void {
        global $DB;
        $select = 'userid = :userid AND companyid = :companyid';
        $params = ['userid' => $userid, 'companyid' => $companyid];
        if ($courseid !== null) {
            $select .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        if ($keep) {
            [$notin, $keepparams] = $DB->get_in_or_equal($keep, SQL_PARAMS_NAMED, 'keep', false);
            $select .= " AND courseid $notin";
            $params += $keepparams;
        }
        $DB->delete_records_select('local_peermind_sync', $select, $params);
    }
}
