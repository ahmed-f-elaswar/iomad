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

/**
 * Uninstall hook: record the removal of the guard so it is visible in the configuration log.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Record plugin removal.
 *
 * @return bool
 */
function xmldb_local_peermind_uninstall() {
    add_to_config_log('pluginstate', 'installed', 'uninstalled', 'local_peermind');
    debugging('local_peermind uninstalled: the Peer Mind organization guard is no longer active.', DEBUG_NORMAL);
    return true;
}
