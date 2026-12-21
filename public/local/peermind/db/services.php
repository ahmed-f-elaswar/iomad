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
 * Web service functions called by Peer Mind with its service account.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_peermind_recalculate_user_overrides' => [
        'classname' => \local_peermind\external\recalculate_user_overrides::class,
        'description' => 'Recalculate accommodation-derived overrides for one user in one company.',
        'type' => 'write',
        // Assignment extensions are written with the calling account's mod/assign:grantextension (checked per assignment).
        'capabilities' => 'local/peermind:recalculateoverrides, mod/assign:grantextension',
    ],
    'local_peermind_get_status' => [
        'classname' => \local_peermind\external\get_status::class,
        'description' => 'Plugin version, configured Peer Mind origin and whether the read credential is configured.',
        'type' => 'read',
        'capabilities' => 'local/peermind:viewstatus',
    ],
];
