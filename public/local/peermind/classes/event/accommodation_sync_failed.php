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

namespace local_peermind\event;

/**
 * Peer Mind accommodations could not be applied; existing overrides were left untouched.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class accommodation_sync_failed extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_accommodation_sync_failed', 'local_peermind');
    }

    #[\Override]
    public function get_description() {
        $scope = empty($this->other['courseid']) ? 'every course' : "course '{$this->other['courseid']}'";
        return "Recalculating Peer Mind accommodations for the user with id '{$this->relateduserid}' in company " .
            "'{$this->other['companyid']}' ($scope) failed: {$this->other['errorcode']}.";
    }
}
