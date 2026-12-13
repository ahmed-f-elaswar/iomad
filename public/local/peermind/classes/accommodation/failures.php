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
 * Visible record of failed recalculations; cleared by the next successful one.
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
     * @param string $errorcode
     * @param string $message
     */
    public static function record(int $userid, int $companyid, string $errorcode, string $message): void {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        $existing = $DB->get_record('local_peermind_sync', ['userid' => $userid, 'companyid' => $companyid]);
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
            'other' => ['companyid' => $companyid, 'errorcode' => $errorcode],
        ])->trigger();
    }

    /**
     * Clear the failure record after a successful recalculation.
     *
     * @param int $userid
     * @param int $companyid
     */
    public static function clear(int $userid, int $companyid): void {
        global $DB;
        $DB->delete_records('local_peermind_sync', ['userid' => $userid, 'companyid' => $companyid]);
    }
}
