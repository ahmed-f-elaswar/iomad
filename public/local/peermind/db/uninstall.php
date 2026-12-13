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
 * Uninstall hook: Peer Mind must accept the plugin_uninstalled audit event (and every queued event) before the
 * plugin and its queue are removed; otherwise uninstalling is refused so no event is lost.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Report the removal, or refuse it.
 *
 * @return bool
 */
function xmldb_local_peermind_uninstall() {
    global $USER;
    add_to_config_log('pluginstate', 'installed', 'uninstalled', 'local_peermind');
    \local_peermind\audit::record('plugin_uninstalled', null, empty($USER->id) ? null : (int) $USER->id, null, ['stage' => 'requested'], false);
    try {
        \local_peermind\audit::flush();
    } catch (\local_peermind\peermind_exception $e) {
        throw new \moodle_exception('uninstallblocked', 'local_peermind', '', $e->getMessage());
    }
    return true;
}
