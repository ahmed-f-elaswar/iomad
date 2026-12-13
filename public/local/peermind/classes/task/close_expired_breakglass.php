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
 * Close break-glass sessions whose time is up.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class close_expired_breakglass extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('task_close_expired_breakglass', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        $closed = \local_peermind\breakglass::close_expired();
        mtrace("Closed {$closed} expired break-glass session(s).");
    }
}
