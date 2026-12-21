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

namespace local_peermind\admin;

use local_peermind\profile;

/**
 * Nextcloud origin setting: empty, or an origin that {@see profile::is_valid_origin()} accepts.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class setting_nextcloud_origin extends \admin_setting_configtext {
    /**
     * Constructor.
     *
     * @param string $name
     * @param \lang_string|string $visiblename
     * @param \lang_string|string $description
     */
    public function __construct(string $name, $visiblename, $description) {
        parent::__construct($name, $visiblename, $description, '', PARAM_URL, 50);
    }

    #[\Override]
    public function write_setting($data) {
        return parent::write_setting(trim((string) $data));
    }

    #[\Override]
    public function validate($data) {
        $data = (string) $data;
        if ($data === '' || profile::is_valid_origin($data)) {
            return true;
        }
        return get_string('nextcloudorigininvalid', 'local_peermind');
    }
}
