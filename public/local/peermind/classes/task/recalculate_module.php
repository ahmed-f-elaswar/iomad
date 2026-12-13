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
 * Fan out recalculation to every enrolled company member after a quiz or assignment changed.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recalculate_module extends \core\task\adhoc_task {
    /**
     * Queue a deduplicated recalculation for a course module.
     *
     * @param int $cmid
     */
    public static function queue(int $cmid): void {
        $task = new self();
        $task->set_custom_data(['cmid' => $cmid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    #[\Override]
    public function get_name() {
        return get_string('task_recalculate_module', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        global $DB;
        $cmid = (int) $this->get_custom_data()->cmid;
        $cm = $DB->get_record('course_modules', ['id' => $cmid]);
        if (!$cm) {
            mtrace("Course module {$cmid} no longer exists.");
            return;
        }
        $companyid = company::for_course((int) $cm->course);
        if (!$companyid) {
            mtrace("Course {$cm->course} belongs to no company.");
            return;
        }
        $context = \context_course::instance($cm->course);
        foreach (get_enrolled_users($context, '', 0, 'u.id') as $user) {
            if (company::is_member((int) $user->id, $companyid)) {
                recalculate_user::queue((int) $user->id, $companyid, (int) $cm->course);
            }
        }
    }
}
