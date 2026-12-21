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

/**
 * Recalculate one user's accommodation overrides. A Peer Mind failure or an activity that could not be written is
 * rethrown so the task is retried with Moodle's adhoc back-off; nothing is written while Peer Mind fails.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recalculate_user extends \core\task\adhoc_task {
    /**
     * Queue a deduplicated recalculation.
     *
     * @param int $userid
     * @param int $companyid
     * @param int|null $courseid
     * @param int|null $runas Account to run as, so that a retry has the authority of the original caller; null runs
     *     as the cron user.
     */
    public static function queue(int $userid, int $companyid, ?int $courseid = null, ?int $runas = null): void {
        $task = new self();
        $task->set_custom_data(['userid' => $userid, 'companyid' => $companyid, 'courseid' => $courseid]);
        if ($runas) {
            $task->set_userid($runas);
        }
        \core\task\manager::queue_adhoc_task($task, true);
    }

    #[\Override]
    public function get_name() {
        return get_string('task_recalculate_user', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        $data = $this->get_custom_data();
        [$userid, $companyid, $courseid] = [(int) $data->userid, (int) $data->companyid,
            $data->courseid ? (int) $data->courseid : null];
        $applier = new applier();
        // Users of a deleted company are no longer members of it either.
        $results = \local_peermind\company::exists($companyid)
            ? $applier->recalculate_user($userid, $companyid, $courseid)
            : $applier->withdraw_user($userid, $companyid, $courseid);
        $failed = 0;
        foreach ($results as $result) {
            mtrace("cm {$result['cmid']} {$result['modname']}: {$result['outcome']} {$result['message']}");
            $failed += $result['outcome'] === 'failed' ? 1 : 0;
        }
        if ($failed) {
            throw new \moodle_exception('activitywritefailed', 'local_peermind', '', $failed);
        }
    }
}
