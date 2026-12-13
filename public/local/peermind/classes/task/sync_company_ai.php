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
 * Keep course AI switches in line with each organization's AI settings.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_company_ai extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('task_sync_company_ai', 'local_peermind');
    }

    #[\Override]
    public function execute() {
        global $DB;
        foreach ($DB->get_fieldset_select('local_iomad_companies', 'id', '1 = 1') as $companyid) {
            $changed = \local_peermind\ai\company_ai::sync_courses((int) $companyid);
            if ($changed) {
                mtrace("Company {$companyid}: {$changed} course AI switch(es) updated.");
            }
        }
    }
}
