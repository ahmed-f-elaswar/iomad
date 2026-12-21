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

namespace local_peermind\task;

use local_peermind\accommodation\applier;
use local_peermind\company;

/**
 * Withdraw the plugin's overrides of every user who is no longer a current member (unassigned or suspended) of the
 * company they were written for. IOMAD's removal events do not identify the user and company consistently, so the
 * tracking records are compared with the current memberships instead. Withdrawal failures are rethrown for a retry.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class withdraw_departed extends \core\task\adhoc_task {
    /**
     * Queue a withdrawal run. Not deduplicated: a run already in progress may have read the memberships before the
     * latest departure.
     */
    public static function queue(): void {
        \core\task\manager::queue_adhoc_task(new self());
    }

    #[\Override]
    public function get_name() {
        return get_string('task_withdraw_departed', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        global $DB;
        $pairs = $DB->get_recordset_sql('SELECT DISTINCT o.userid, o.companyid
                                           FROM {local_peermind_override} o
                                          WHERE NOT EXISTS (SELECT 1
                                                              FROM {local_iomad_company_users} cu
                                                             WHERE cu.userid = o.userid AND cu.companyid = o.companyid
                                                                   AND cu.suspended = 0)');
        $departed = [];
        foreach ($pairs as $pair) {
            $departed[] = [(int) $pair->userid, (int) $pair->companyid];
        }
        $pairs->close();

        $failed = 0;
        $applier = new applier();
        foreach ($departed as [$userid, $companyid]) {
            if (company::is_current_member($userid, $companyid)) {
                continue;
            }
            foreach ($applier->withdraw_user($userid, $companyid) as $result) {
                mtrace("user {$userid} company {$companyid} cm {$result['cmid']} {$result['modname']}: "
                    . "{$result['outcome']} {$result['message']}");
                $failed += $result['outcome'] === 'failed' ? 1 : 0;
            }
        }
        if ($failed) {
            throw new \moodle_exception('activitywritefailed', 'local_peermind', '', $failed);
        }
    }
}
