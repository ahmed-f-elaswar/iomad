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
 * Recalculate one user's accommodation overrides. A Peer Mind failure is rethrown so the task
 * is retried with Moodle's adhoc back-off; nothing is written in the meantime.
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
     */
    public static function queue(int $userid, int $companyid, ?int $courseid = null): void {
        $task = new self();
        $task->set_custom_data(['userid' => $userid, 'companyid' => $companyid, 'courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    #[\Override]
    public function get_name() {
        return get_string('task_recalculate_user', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        $data = $this->get_custom_data();
        if (!\local_peermind\company::is_member((int) $data->userid, (int) $data->companyid)) {
            mtrace("User {$data->userid} is no longer in company {$data->companyid}; nothing to do.");
            return;
        }
        $results = (new applier())->recalculate_user((int) $data->userid, (int) $data->companyid,
            $data->courseid ? (int) $data->courseid : null);
        foreach ($results as $result) {
            mtrace("cm {$result['cmid']} {$result['modname']}: {$result['outcome']} {$result['message']}");
        }
    }
}
