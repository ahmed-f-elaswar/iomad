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

/**
 * Copy a user's public Nextcloud avatar into IOMAD.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_avatar extends \core\task\adhoc_task {
    /**
     * Queue a deduplicated avatar copy.
     *
     * @param int $userid
     */
    public static function queue(int $userid): void {
        $task = new self();
        $task->set_custom_data(['userid' => $userid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    #[\Override]
    public function get_name() {
        return get_string('task_sync_avatar', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        $outcome = \local_peermind\profile::sync_avatar((int) $this->get_custom_data()->userid);
        mtrace("Avatar: {$outcome}");
    }
}
