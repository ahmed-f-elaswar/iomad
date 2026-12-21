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

namespace local_peermind\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider.
 *
 * Override tracking is stored in module contexts; failure records, break-glass sessions and queued audit events in the
 * system context. Queued audit events are anonymised rather than deleted, so they still reach Peer Mind.
 * Deleting tracking records does not delete the quiz overrides or assignment extensions themselves; those belong to
 * mod_quiz and mod_assign and are handled by their providers.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_peermind_override', [
            'userid' => 'privacy:metadata:override:userid',
            'companyid' => 'privacy:metadata:override:companyid',
            'cmid' => 'privacy:metadata:override:cmid',
            'timelimit' => 'privacy:metadata:override:timelimit',
            'timeclose' => 'privacy:metadata:override:timeclose',
            'extensionduedate' => 'privacy:metadata:override:extensionduedate',
            'status' => 'privacy:metadata:override:status',
            'timemodified' => 'privacy:metadata:override:timemodified',
        ], 'privacy:metadata:override');
        $collection->add_database_table('local_peermind_sync', [
            'userid' => 'privacy:metadata:sync:userid',
            'companyid' => 'privacy:metadata:sync:companyid',
            'courseid' => 'privacy:metadata:sync:courseid',
            'errorcode' => 'privacy:metadata:sync:errorcode',
            'timemodified' => 'privacy:metadata:sync:timemodified',
        ], 'privacy:metadata:sync');
        $collection->add_database_table('local_peermind_breakglass', [
            'userid' => 'privacy:metadata:breakglass:userid',
            'companyid' => 'privacy:metadata:breakglass:companyid',
            'reason' => 'privacy:metadata:breakglass:reason',
            'timecreated' => 'privacy:metadata:breakglass:timecreated',
        ], 'privacy:metadata:breakglass');
        $collection->add_database_table('local_peermind_audit', [
            'actoruserid' => 'privacy:metadata:audit:actoruserid',
            'reason' => 'privacy:metadata:audit:reason',
            'details' => 'privacy:metadata:audit:details',
            'timeoccurred' => 'privacy:metadata:audit:timeoccurred',
        ], 'privacy:metadata:audit');
        $collection->add_external_location_link('peermind', [
            'actorIomadUserId' => 'privacy:metadata:peermind:actor',
            'iomadUserId' => 'privacy:metadata:peermind:userid',
            'iomadCompanyId' => 'privacy:metadata:peermind:companyid',
        ], 'privacy:metadata:peermind');
        $collection->add_external_location_link('nextcloud', [
            'userid' => 'privacy:metadata:nextcloud:userid',
        ], 'privacy:metadata:nextcloud');
        $collection->add_user_preference(\local_peermind\profile::AVATAR_PREFERENCE, 'privacy:metadata:avatarpreference');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql("SELECT ctx.id
                                      FROM {local_peermind_override} o
                                      JOIN {context} ctx ON ctx.instanceid = o.cmid AND ctx.contextlevel = :level
                                     WHERE o.userid = :userid",
            ['level' => CONTEXT_MODULE, 'userid' => $userid]);
        global $DB;
        if ($DB->record_exists('local_peermind_sync', ['userid' => $userid])
                || $DB->record_exists('local_peermind_breakglass', ['userid' => $userid])
                || $DB->record_exists('local_peermind_audit', ['actoruserid' => $userid])) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_MODULE) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_peermind_override} WHERE cmid = :cmid',
                ['cmid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_SYSTEM) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_peermind_sync}', []);
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_peermind_breakglass}', []);
            $userlist->add_from_sql('actoruserid', 'SELECT actoruserid FROM {local_peermind_audit} WHERE actoruserid IS NOT NULL', []);
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = $contextlist->get_user()->id;
        $subcontext = [get_string('pluginname', 'local_peermind')];
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_MODULE) {
                $records = $DB->get_records('local_peermind_override', ['userid' => $userid, 'cmid' => $context->instanceid]);
                foreach ($records as $r) {
                    writer::with_context($context)->export_data($subcontext, (object) [
                        'status' => $r->status,
                        'timelimit' => $r->timelimit,
                        'timeclose' => $r->timeclose ? transform::datetime($r->timeclose) : null,
                        'extensionduedate' => $r->extensionduedate ? transform::datetime($r->extensionduedate) : null,
                        'timemodified' => transform::datetime($r->timemodified),
                    ]);
                }
            } else if ($context->contextlevel == CONTEXT_SYSTEM) {
                $sync = array_values(array_map(fn($r) => (object) [
                    'companyid' => $r->companyid,
                    'courseid' => $r->courseid,
                    'errorcode' => $r->errorcode,
                    'timemodified' => transform::datetime($r->timemodified),
                ], $DB->get_records('local_peermind_sync', ['userid' => $userid])));
                $sessions = array_values(array_map(fn($r) => (object) [
                    'companyid' => $r->companyid,
                    'reason' => $r->reason,
                    'timecreated' => transform::datetime($r->timecreated),
                    'timeexpires' => transform::datetime($r->timeexpires),
                ], $DB->get_records('local_peermind_breakglass', ['userid' => $userid])));
                $audit = array_values(array_map(fn($r) => (object) [
                    'type' => $r->type,
                    'companyid' => $r->companyid,
                    'reason' => $r->reason,
                    'details' => $r->details,
                    'timeoccurred' => transform::datetime($r->timeoccurred),
                ], $DB->get_records('local_peermind_audit', ['actoruserid' => $userid])));
                writer::with_context($context)->export_data($subcontext,
                    (object) ['failures' => $sync, 'breakglass' => $sessions, 'auditqueue' => $audit]);
            }
        }
    }

    #[\Override]
    public static function export_user_preferences(int $userid) {
        $value = get_user_preferences(\local_peermind\profile::AVATAR_PREFERENCE, null, $userid);
        if ($value !== null) {
            writer::export_user_preference('local_peermind', \local_peermind\profile::AVATAR_PREFERENCE, $value,
                get_string('privacy:metadata:avatarpreference', 'local_peermind'));
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context->contextlevel == CONTEXT_MODULE) {
            $DB->delete_records('local_peermind_override', ['cmid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records('local_peermind_sync');
            $DB->delete_records('local_peermind_breakglass');
            // Queued audit events are kept for delivery, without personal data.
            $DB->execute('UPDATE {local_peermind_audit} SET actoruserid = NULL, reason = NULL');
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_for_users($context, [$userid]);
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist) {
        self::delete_for_users($userlist->get_context(), array_map('intval', $userlist->get_userids()));
    }

    /**
     * Delete records of users in a context.
     *
     * @param \context $context
     * @param int[] $userids
     */
    private static function delete_for_users(\context $context, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        if ($context->contextlevel == CONTEXT_MODULE) {
            $DB->delete_records_select('local_peermind_override', "cmid = :cmid AND userid $insql",
                $params + ['cmid' => $context->instanceid]);
        } else if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records_select('local_peermind_sync', "userid $insql", $params);
            $DB->delete_records_select('local_peermind_breakglass', "userid $insql", $params);
            $DB->execute("UPDATE {local_peermind_audit} SET actoruserid = NULL, reason = NULL WHERE actoruserid $insql", $params);
        }
    }
}
