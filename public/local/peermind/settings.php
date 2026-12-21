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
 * Peer Mind integration settings.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_peermind', new lang_string('pluginname', 'local_peermind'));
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_heading('local_peermind/connection',
        new lang_string('settings_connection', 'local_peermind'),
        new lang_string('settings_connection_desc', 'local_peermind')));
    $settings->add(new admin_setting_configtext('local_peermind/peermindapiorigin',
        new lang_string('peermindapiorigin', 'local_peermind'),
        new lang_string('peermindapiorigin_desc', 'local_peermind'), '', PARAM_URL));
    $settings->add(new admin_setting_configpasswordunmask('local_peermind/peermindcredential',
        new lang_string('peermindcredential', 'local_peermind'),
        new lang_string('peermindcredential_desc', 'local_peermind'), ''));
    $settings->add(new admin_setting_configtext('local_peermind/requesttimeout',
        new lang_string('requesttimeout', 'local_peermind'),
        new lang_string('requesttimeout_desc', 'local_peermind'), 10, PARAM_INT));
    $settings->add(new \local_peermind\admin\setting_nextcloud_origin('local_peermind/nextcloudorigin',
        new lang_string('nextcloudorigin', 'local_peermind'),
        new lang_string('nextcloudorigin_desc', 'local_peermind')));

    $settings->add(new admin_setting_heading('local_peermind/guard',
        new lang_string('settings_guard', 'local_peermind'),
        new lang_string('settings_guard_desc', 'local_peermind')));
    $settings->add(new admin_setting_configcheckbox('local_peermind/guardenabled',
        new lang_string('guardenabled', 'local_peermind'),
        new lang_string('guardenabled_desc', 'local_peermind'), 1));
    $settings->add(new admin_setting_configtext('local_peermind/breakglassmaxminutes',
        new lang_string('breakglassmaxminutes', 'local_peermind'),
        new lang_string('breakglassmaxminutes_desc', 'local_peermind'), 120, PARAM_INT));

    $ADMIN->add('localplugins', new admin_externalpage('local_peermind_status',
        new lang_string('statuspage', 'local_peermind'),
        new moodle_url('/local/peermind/status.php'), 'local/peermind:viewstatus'));
}
