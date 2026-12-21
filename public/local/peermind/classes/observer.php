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

namespace local_peermind;

use local_peermind\accommodation\applier;
use local_peermind\event\guard_setting_changed;
use local_peermind\event\siteadmin_signed_in;
use local_peermind\task\recalculate_course;
use local_peermind\task\recalculate_module;
use local_peermind\task\recalculate_user;
use local_peermind\task\sync_avatar;
use local_peermind\task\withdraw_departed;

/**
 * Event observers. Work that calls Peer Mind is queued as adhoc tasks so it can fail and retry
 * without blocking the page that triggered it.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class observer {
    /** @var string[] Settings whose change must raise an alert. */
    private const GUARD_SETTINGS = ['guardenabled', 'breakglassmaxminutes', 'peermindapiorigin', 'peermindcredential'];

    /**
     * A quiz or assignment was created or its settings (time limit, dates) changed.
     *
     * @param \core\event\base $event
     */
    public static function module_changed(\core\event\base $event): void {
        $companyid = company::for_course_safe((int) $event->courseid);
        if ($companyid) {
            ai\company_ai::sync_modules($companyid);
        }
        $modname = $event->other['modulename'] ?? '';
        if (!in_array($modname, ['quiz', 'assign'], true)) {
            return;
        }
        if ($companyid) {
            recalculate_module::queue((int) $event->objectid);
        }
    }

    /**
     * A user was enrolled in a course.
     *
     * @param \core\event\user_enrolment_created $event
     */
    public static function user_enrolled(\core\event\user_enrolment_created $event): void {
        $companyid = company::for_course_safe((int) $event->courseid);
        if ($companyid && company::is_member((int) $event->relateduserid, $companyid)) {
            recalculate_user::queue((int) $event->relateduserid, $companyid, (int) $event->courseid);
        }
    }

    /**
     * A quiz override or assignment extension/override was changed by someone else.
     *
     * @param \core\event\base $event
     */
    public static function override_changed(\core\event\base $event): void {
        if (applier::is_writing() || empty($event->relateduserid)) {
            return;
        }
        $companyid = company::for_course_safe((int) $event->courseid);
        if ($companyid && company::is_member((int) $event->relateduserid, $companyid)) {
            recalculate_user::queue((int) $event->relateduserid, $companyid, (int) $event->courseid);
        }
    }

    /**
     * A quiz group override changed, or a group (and with it its quiz overrides) was deleted: the access that derived
     * values start from changed for the group's members, who are recalculated with the rest of the course.
     *
     * @param \core\event\base $event
     */
    public static function group_overrides_changed(\core\event\base $event): void {
        global $DB;
        $courseid = (int) $event->courseid;
        if (company::for_course_safe($courseid) && $DB->record_exists('quiz', ['course' => $courseid])) {
            recalculate_course::queue($courseid);
        }
    }

    /**
     * A user joined or left a group that has quiz group overrides.
     *
     * @param \core\event\base $event
     */
    public static function group_membership_changed(\core\event\base $event): void {
        global $DB;
        $userid = (int) $event->relateduserid;
        $companyid = company::for_course_safe((int) $event->courseid);
        if ($companyid && company::is_member($userid, $companyid)
                && $DB->record_exists('quiz_overrides', ['groupid' => $event->objectid])) {
            recalculate_user::queue($userid, $companyid, (int) $event->courseid);
        }
    }

    /**
     * A user was unassigned from, suspended in or deleted from a company: withdraw the plugin's overrides of users who
     * are no longer current members.
     *
     * @param \core\event\base $event
     */
    public static function company_user_left(\core\event\base $event): void {
        withdraw_departed::queue();
    }

    /**
     * A user was assigned to a company or unsuspended in it: recalculate their courses there.
     *
     * @param \core\event\base $event
     */
    public static function company_user_arrived(\core\event\base $event): void {
        // IOMAD names the user in different fields depending on where the change was made.
        if ($event instanceof \block_iomad_company_admin\event\company_user_assigned) {
            $userid = (int) ($event->relateduserid ?: $event->userid);
            $companyid = (int) $event->objectid;
        } else {
            $userid = (int) $event->objectid;
            $companyid = (int) ($event->other['companyid'] ?? 0);
        }
        if ($userid && $companyid && company::is_current_member($userid, $companyid)
                && company::has_enrolled_course($userid, $companyid)) {
            recalculate_user::queue($userid, $companyid);
        }
    }

    /**
     * Copy the avatar and audit site administrator sign-ins.
     *
     * @param \core\event\user_loggedin $event
     */
    public static function user_loggedin(\core\event\user_loggedin $event): void {
        $userid = (int) $event->objectid;
        if (is_siteadmin($userid)) {
            siteadmin_signed_in::create(['context' => \context_system::instance(), 'userid' => $userid])->trigger();
        }
        if (profile::is_linked_user($userid) && profile::nextcloud_origin() !== '') {
            sync_avatar::queue($userid);
        }
    }

    /**
     * Alert on changes to the guard and connection settings.
     *
     * @param \core\event\config_log_created $event
     */
    public static function config_changed(\core\event\config_log_created $event): void {
        $plugin = (string) ($event->other['plugin'] ?? 'core');
        $name = (string) $event->other['name'];
        $ours = $plugin === 'local_peermind' && in_array($name, self::GUARD_SETTINGS, true);
        $secret = $name === 'peermindcredential';
        $details = ['plugin' => $plugin, 'name' => $name];
        if ($ours && !$secret) {
            // Values are sent only for the plugin's own non-secret settings; other settings may hold secrets.
            $details += ['oldValue' => (string) ($event->other['oldvalue'] ?? ''), 'value' => (string) ($event->other['value'] ?? '')];
        }
        $disabled = $plugin === 'local_peermind' && $name === 'guardenabled' && empty($event->other['value']);
        audit::record($disabled ? 'guard_disabled' : 'admin_setting_changed', null,
            $event->userid ? (int) $event->userid : null, null, $details);
        if (!$ours) {
            return;
        }
        guard_setting_changed::create([
            'context' => \context_system::instance(),
            'other' => [
                'name' => $event->other['name'],
                'oldvalue' => $secret ? '(secret)' : (string) ($event->other['oldvalue'] ?? ''),
                'value' => $secret ? '(secret)' : (string) ($event->other['value'] ?? ''),
            ],
        ])->trigger();
    }

    /**
     * Keep a new or edited course's AI switch in line with its organization.
     *
     * @param \core\event\base $event
     */
    public static function course_changed(\core\event\base $event): void {
        $companyid = company::for_course_safe((int) $event->courseid);
        if ($companyid) {
            ai\company_ai::sync_courses($companyid);
        }
    }
}
