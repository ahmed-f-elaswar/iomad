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
 * Event observers.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observer = \local_peermind\observer::class;

$observers = [
    ['eventname' => '\core\event\course_module_created', 'callback' => $observer . '::module_changed'],
    ['eventname' => '\core\event\course_module_updated', 'callback' => $observer . '::module_changed'],
    ['eventname' => '\core\event\user_enrolment_created', 'callback' => $observer . '::user_enrolled'],
    ['eventname' => '\mod_quiz\event\user_override_created', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_quiz\event\user_override_updated', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_quiz\event\user_override_deleted', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_assign\event\extension_granted', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_assign\event\user_override_created', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_assign\event\user_override_updated', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_assign\event\user_override_deleted', 'callback' => $observer . '::override_changed'],
    ['eventname' => '\mod_quiz\event\group_override_created', 'callback' => $observer . '::group_overrides_changed'],
    ['eventname' => '\mod_quiz\event\group_override_updated', 'callback' => $observer . '::group_overrides_changed'],
    ['eventname' => '\mod_quiz\event\group_override_deleted', 'callback' => $observer . '::group_overrides_changed'],
    ['eventname' => '\core\event\group_deleted', 'callback' => $observer . '::group_overrides_changed'],
    ['eventname' => '\core\event\group_member_added', 'callback' => $observer . '::group_membership_changed'],
    ['eventname' => '\core\event\group_member_removed', 'callback' => $observer . '::group_membership_changed'],
    ['eventname' => '\block_iomad_company_admin\event\company_user_assigned', 'callback' => $observer . '::company_user_arrived'],
    ['eventname' => '\block_iomad_company_admin\event\company_user_unsuspended',
        'callback' => $observer . '::company_user_arrived'],
    ['eventname' => '\block_iomad_company_admin\event\company_user_unassigned', 'callback' => $observer . '::company_user_left'],
    ['eventname' => '\block_iomad_company_admin\event\company_user_suspended', 'callback' => $observer . '::company_user_left'],
    ['eventname' => '\block_iomad_company_admin\event\company_user_deleted', 'callback' => $observer . '::company_user_left'],
    ['eventname' => '\core\event\user_loggedin', 'callback' => $observer . '::user_loggedin'],
    ['eventname' => '\core\event\config_log_created', 'callback' => $observer . '::config_changed'],
    ['eventname' => '\core\event\course_created', 'callback' => $observer . '::course_changed'],
    ['eventname' => '\core\event\course_updated', 'callback' => $observer . '::course_changed'],
];
