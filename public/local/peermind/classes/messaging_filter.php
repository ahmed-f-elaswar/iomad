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

use core_message\api;
use moodle_exception;

/**
 * Company boundary for the messaging web services, which IOMAD does not filter by company (ISO-02).
 *
 * For callers other than site administrators, these services refuse to message, block, add as a contact or show a
 * conversation with a user outside the caller's reach, and leave such users out of the users they return. A user is
 * within reach when they are the caller or belong to one of the caller's companies or to an IOMAD child company below
 * one of them, so parent companies keep their inherited access to child-company users. Refusals use one message that
 * does not name the user. Unblocking and declining a contact request stay native: they only remove the caller's own
 * relationship and return no user data.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class messaging_filter {
    /** @var string[] Messaging functions this filter handles. */
    public const FUNCTIONS = [
        'core_message_block_user',
        'core_message_confirm_contact_request',
        'core_message_create_contact_request',
        'core_message_get_blocked_users',
        'core_message_get_conversation_between_users',
        'core_message_get_member_info',
        'core_message_message_search_users',
        'core_message_search_contacts',
        'core_message_send_instant_messages',
        'core_message_send_messages_to_conversation',
    ];

    /**
     * Refuse or filter a messaging function, or return false to let core run it.
     *
     * @param \stdClass $info External function info.
     * @param array $params Validated parameters in order.
     * @return mixed
     */
    public static function execute(\stdClass $info, array $params): mixed {
        global $CFG, $USER;
        // With messaging disabled every one of these functions fails in core before returning any user.
        if (!in_array($info->name, self::FUNCTIONS, true) || empty($USER->id) || is_siteadmin() || empty($CFG->messaging)) {
            return false;
        }
        $args = array_combine(array_keys($info->parameters_desc->keys), $params);
        switch ($info->name) {
            case 'core_message_send_instant_messages':
                return self::send_instant_messages($info, $args);
            case 'core_message_send_messages_to_conversation':
                self::require_reach(...self::individual_conversation_partners((int) $args['conversationid']));
                return false;
            case 'core_message_block_user':
                self::require_reach((int) $args['userid'], (int) $args['blockeduserid']);
                return false;
            case 'core_message_confirm_contact_request':
                self::require_reach((int) $args['userid'], (int) $args['requesteduserid']);
                return false;
            case 'core_message_get_conversation_between_users':
                self::require_reach((int) $args['userid'], (int) $args['otheruserid']);
                return false;
            case 'core_message_create_contact_request':
                if (self::within_reach((int) $args['userid'], (int) $args['requesteduserid'])) {
                    return false;
                }
                // The warning core returns when it refuses a request.
                return ['warnings' => [[
                    'item' => 'user',
                    'itemid' => (int) $args['requesteduserid'],
                    'warningcode' => 'cannotcreatecontactrequest',
                    'message' => 'You are unable to create a contact request for this user',
                ]]];
            case 'core_message_get_member_info':
                $reachable = self::reachable($args['userids']);
                $args['userids'] = array_values(array_filter($args['userids'],
                    static fn($userid): bool => in_array((int) $userid, $reachable, true)));
                return self::run($info, $args);
            case 'core_message_get_blocked_users':
                $result = self::run($info, $args);
                $result['users'] = self::reachable_users($result['users']);
                return $result;
            case 'core_message_message_search_users':
                $result = self::run($info, $args);
                $result['contacts'] = self::reachable_users($result['contacts']);
                $result['noncontacts'] = self::reachable_users($result['noncontacts']);
                return $result;
            case 'core_message_search_contacts':
                return self::reachable_users(self::run($info, $args));
        }
        return false;
    }

    /**
     * Send the instant messages whose recipients are within reach and refuse the others in place.
     *
     * @param \stdClass $info
     * @param array $args
     * @return array|false
     */
    private static function send_instant_messages(\stdClass $info, array $args): array|false {
        $messages = $args['messages'];
        $reachable = self::reachable(array_column($messages, 'touserid'));
        $allowed = array_filter($messages,
            static fn(array $message): bool => in_array((int) $message['touserid'], $reachable, true));
        if (count($allowed) === count($messages)) {
            return false;
        }
        // Core returns one result per message, in order.
        $sent = $allowed ? array_combine(array_keys($allowed),
            self::run($info, array_replace($args, ['messages' => array_values($allowed)]))) : [];
        $results = [];
        foreach ($messages as $index => $message) {
            if (array_key_exists($index, $sent)) {
                $results[] = $sent[$index];
                continue;
            }
            $refusal = isset($message['clientmsgid']) ? ['clientmsgid' => $message['clientmsgid']] : [];
            $results[] = $refusal + [
                'msgid' => -1,
                'errormessage' => get_string('messaginguserunavailable', 'local_peermind'),
                'cantsendtouser' => '',
            ];
        }
        return $results;
    }

    /**
     * The other members of an individual conversation; none for other conversation types or unknown conversations.
     *
     * @param int $conversationid
     * @return int[]
     */
    private static function individual_conversation_partners(int $conversationid): array {
        global $DB, $USER;
        $type = $DB->get_field('message_conversations', 'type', ['id' => $conversationid]);
        if ((int) $type !== api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL) {
            return [];
        }
        return array_map('intval', $DB->get_fieldset_select('message_conversation_members', 'userid',
            'conversationid = ? AND userid <> ?', [$conversationid, $USER->id]));
    }

    /**
     * Refuse unless every user is within reach.
     *
     * @param int ...$userids
     * @throws moodle_exception
     */
    private static function require_reach(int ...$userids): void {
        if (!self::within_reach(...$userids)) {
            throw new moodle_exception('messaginguserunavailable', 'local_peermind');
        }
    }

    /**
     * Whether every user is within reach.
     *
     * @param int ...$userids
     * @return bool
     */
    private static function within_reach(int ...$userids): bool {
        return !array_diff($userids, self::reachable($userids));
    }

    /**
     * Keep the returned users that are within reach.
     *
     * @param array $users Users as arrays or objects with an id.
     * @return array
     */
    private static function reachable_users(array $users): array {
        $id = static fn($user): int => (int) (is_array($user) ? $user['id'] : $user->id);
        $reachable = self::reachable(array_map($id, $users));
        return array_values(array_filter($users, static fn($user): bool => in_array($id($user), $reachable, true)));
    }

    /**
     * The users the current user may reach: themselves and the members of their companies and of the IOMAD child
     * companies below them.
     *
     * @param array $userids
     * @return int[]
     */
    private static function reachable(array $userids): array {
        global $USER;
        $callerid = (int) $USER->id;
        $userids = array_values(array_unique(array_map('intval', $userids)));
        $reachable = in_array($callerid, $userids, true) ? [$callerid] : [];
        $others = array_values(array_diff($userids, [$callerid]));
        $companies = [];
        foreach (company::for_user($callerid) as $companyid) {
            $companies = array_merge($companies, company::with_descendants($companyid));
        }
        if ($others && $companies) {
            $reachable = array_merge($reachable, company::members_among($others, array_values(array_unique($companies))));
        }
        return $reachable;
    }

    /**
     * Run the core function with changed arguments.
     *
     * @param \stdClass $info
     * @param array $args Arguments by name, in the function's parameter order.
     * @return mixed
     */
    private static function run(\stdClass $info, array $args): mixed {
        return call_user_func_array([$info->classname, $info->methodname], array_values($args));
    }
}
