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
 * Scheduled safety net: keeps retrying queued audit events after adhoc retries are exhausted.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_audit_events extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('task_report_audit_events', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        if (\local_peermind\audit::pending()) {
            mtrace('Delivered ' . \local_peermind\audit::flush() . ' audit event(s).');
        }
    }
}
