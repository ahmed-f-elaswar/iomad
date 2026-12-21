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

use local_peermind\company;

/**
 * Fan out recalculation to every enrolled company member of a course, for example after a quiz group override or a
 * group changed.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recalculate_course extends \core\task\adhoc_task {
    /**
     * Queue a deduplicated recalculation for a course.
     *
     * @param int $courseid
     */
    public static function queue(int $courseid): void {
        $task = new self();
        $task->set_custom_data(['courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Queue a recalculation of the course for each of its enrolled company members.
     *
     * @param int $courseid
     */
    public static function fan_out(int $courseid): void {
        global $DB;
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            mtrace("Course {$courseid} no longer exists.");
            return;
        }
        $companyid = company::for_course($courseid);
        if (!$companyid) {
            mtrace("Course {$courseid} belongs to no company.");
            return;
        }
        foreach (get_enrolled_users(\context_course::instance($courseid), '', 0, 'u.id') as $user) {
            if (company::is_member((int) $user->id, $companyid)) {
                recalculate_user::queue((int) $user->id, $companyid, $courseid);
            }
        }
    }

    #[\Override]
    public function get_name() {
        return get_string('task_recalculate_course', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        self::fan_out((int) $this->get_custom_data()->courseid);
    }
}
