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

use core_external\external_api;
use core_message\api;

/**
 * Company boundary of the messaging web services, called through core's external-function pipeline.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\messaging_filter
 * @covers     \local_peermind\webservice_filter
 */
final class messaging_filter_test extends \advanced_testcase {
    use test\helper_trait;

    /** @var int */
    private int $companya;
    /** @var int Child company of company A. */
    private int $childa1;
    /** @var \stdClass[] Users by key; each last name occurs once. */
    private array $users = [];

    #[\Override]
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->companya = $this->create_test_company();
        $companyb = $this->create_test_company();
        $this->childa1 = $this->create_test_company();
        $DB->set_field('local_iomad_companies', 'parentid', $this->companya, ['id' => $this->childa1]);
        foreach ([
            'studenta' => ['Amberley', $this->companya],
            'studenta2' => ['Ashcombe', $this->companya],
            'teachera' => ['Aldwych', $this->companya],
            'managera' => ['Ardleigh', $this->companya],
            'studentb' => ['Bramford', $companyb],
            'studentb2' => ['Brockley', $companyb],
            'usera1' => ['Corringham', $this->childa1],
            'nocompany' => ['Dunmore', null],
        ] as $key => [$lastname, $companyid]) {
            $this->users[$key] = $this->getDataGenerator()->create_user(['firstname' => 'Pmfilter', 'lastname' => $lastname]);
            if ($companyid) {
                $this->add_company_user($companyid, (int) $this->users[$key]->id);
            }
        }
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($this->companya, (int) $course->id);
        foreach (['teachera' => 'editingteacher', 'studenta' => 'student', 'studenta2' => 'student'] as $key => $role) {
            $this->getDataGenerator()->enrol_user($this->users[$key]->id, $course->id, $role);
        }
        $_POST = [];
    }

    #[\Override]
    protected function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    /**
     * Call a web service as the current user through core's pipeline, which runs override_webservice_execution.
     *
     * @param string $function
     * @param array $args
     * @return array The response: error, and data or exception.
     */
    private function call(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function($function, $args);
    }

    /**
     * Assert the plugin's generic refusal, which must not name the user.
     *
     * @param array $response
     * @param \stdClass $user
     */
    private function assert_refused(array $response, \stdClass $user): void {
        $this->assertTrue($response['error'], 'Expected a refusal');
        $this->assertSame('messaginguserunavailable', $response['exception']->errorcode);
        $this->assertStringNotContainsString($user->lastname, json_encode($response));
    }

    /**
     * IDs of returned users.
     *
     * @param array $users
     * @return int[]
     */
    private static function ids(array $users): array {
        return array_map(fn(array $user): int => (int) $user['id'], array_values($users));
    }

    public function test_instant_message_refusals_do_not_name_users_of_unrelated_companies(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $generic = get_string('messaginguserunavailable', 'local_peermind');
        $this->setUser($this->users['studentb']);
        $missing = (int) $DB->get_field_sql('SELECT MAX(id) FROM {user}') + 1;
        $response = $this->call('core_message_send_instant_messages', ['messages' => [
            ['touserid' => $this->users['studenta']->id, 'text' => 'Hello', 'clientmsgid' => 'one'],
            ['touserid' => $missing, 'text' => 'Hello', 'clientmsgid' => 'two'],
        ]]);
        $this->assertFalse($response['error']);
        $this->assertSame([['one', -1, $generic, ''], ['two', -1, $generic, '']], array_map(
            fn(array $r): array => [$r['clientmsgid'], $r['msgid'], $r['errormessage'], $r['cantsendtouser']], $response['data']));
        $this->assertStringNotContainsString('Amberley', json_encode($response));

        // In a mixed batch only the other company's recipient is refused; inside the company core decides, and its own
        // refusal of a colleague who shares no course still names that colleague.
        $this->setUser($this->users['studenta']);
        $response = $this->call('core_message_send_instant_messages', ['messages' => [
            ['touserid' => $this->users['studentb']->id, 'text' => 'Hello', 'clientmsgid' => 'one'],
            ['touserid' => $this->users['teachera']->id, 'text' => 'Hello', 'clientmsgid' => 'two'],
            ['touserid' => $this->users['managera']->id, 'text' => 'Hello', 'clientmsgid' => 'three'],
        ]]);
        [$tob, $toteacher, $tomanager] = $response['data'];
        $this->assertSame(['one', -1, $generic], [$tob['clientmsgid'], $tob['msgid'], $tob['errormessage']]);
        $this->assertSame('two', $toteacher['clientmsgid']);
        $this->assertGreaterThan(0, $toteacher['msgid']);
        $this->assertSame(get_string('usercantbemessaged', 'message', fullname($this->users['managera'])),
            $tomanager['errormessage']);
        $this->assertSame(['three', -1], [$tomanager['clientmsgid'], $tomanager['msgid']]);
        $this->assertCount(1, $sink->get_messages());
        $this->assertSame(0, $DB->count_records('messages', ['useridfrom' => $this->users['studentb']->id]));
    }

    public function test_conversations_with_users_of_unrelated_companies_are_refused(): void {
        global $DB;
        $this->redirectMessages();
        [$studenta, $studentb, $teacher] = [$this->users['studenta'], $this->users['studentb'], $this->users['teachera']];
        // A contact and conversation made while both could message, for example while site-wide messaging was on.
        api::add_contact((int) $studenta->id, (int) $studentb->id);
        $conversation = api::create_conversation(api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL,
            [(int) $studenta->id, (int) $studentb->id]);
        $this->setUser($studentb);
        $this->assert_refused($this->call('core_message_send_messages_to_conversation',
            ['conversationid' => $conversation->id, 'messages' => [['text' => 'Hello']]]), $studenta);
        $this->assert_refused($this->call('core_message_get_conversation_between_users', ['userid' => $studentb->id,
            'otheruserid' => $studenta->id, 'includecontactrequests' => true, 'includeprivacyinfo' => true]), $studenta);
        $this->assertFalse($DB->record_exists('messages', ['conversationid' => $conversation->id]));

        $own = api::create_conversation(api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL, [(int) $studenta->id, (int) $teacher->id]);
        $this->setUser($studenta);
        $this->assertFalse($this->call('core_message_send_messages_to_conversation',
            ['conversationid' => $own->id, 'messages' => [['text' => 'Hello']]])['error']);
        $response = $this->call('core_message_get_conversation_between_users', ['userid' => $studenta->id,
            'otheruserid' => $teacher->id, 'includecontactrequests' => false, 'includeprivacyinfo' => false]);
        $this->assertFalse($response['error']);
        $this->assertSame((int) $own->id, (int) $response['data']['id']);
    }

    public function test_users_of_unrelated_companies_cannot_be_blocked_or_listed_as_blocked(): void {
        [$studenta, $studentb, $studentb2] = [$this->users['studenta'], $this->users['studentb'], $this->users['studentb2']];
        $this->setUser($studentb);
        $this->assert_refused($this->call('core_message_block_user',
            ['userid' => $studentb->id, 'blockeduserid' => $studenta->id]), $studenta);
        $this->assertFalse(api::is_blocked((int) $studentb->id, (int) $studenta->id));

        // A block made earlier is not listed; a colleague's block is.
        api::block_user((int) $studentb->id, (int) $studenta->id);
        $this->assertFalse($this->call('core_message_block_user',
            ['userid' => $studentb->id, 'blockeduserid' => $studentb2->id])['error']);
        $response = $this->call('core_message_get_blocked_users', ['userid' => $studentb->id]);
        $this->assertSame([(int) $studentb2->id], self::ids($response['data']['users']));
        $this->assertStringNotContainsString('Amberley', json_encode($response));

        // Unblocking only removes the caller's own block and returns nothing, so it stays available.
        $this->assertFalse($this->call('core_message_unblock_user',
            ['userid' => $studentb->id, 'unblockeduserid' => $studenta->id])['error']);
        $this->assertFalse(api::is_blocked((int) $studentb->id, (int) $studenta->id));
    }

    public function test_contact_requests_across_unrelated_companies_cannot_be_created_or_confirmed(): void {
        global $DB;
        $sink = $this->redirectMessages();
        [$studenta, $studenta2, $studentb] = [$this->users['studenta'], $this->users['studenta2'], $this->users['studentb']];
        set_config('messagingallusers', 1);
        $this->setUser($studentb);
        $response = $this->call('core_message_create_contact_request',
            ['userid' => $studentb->id, 'requesteduserid' => $studenta->id]);
        $this->assertFalse($response['error']);
        $this->assertArrayNotHasKey('request', $response['data']);
        $this->assertSame(['cannotcreatecontactrequest'], array_column($response['data']['warnings'], 'warningcode'));
        $this->assertFalse(api::does_contact_request_exist((int) $studentb->id, (int) $studenta->id));
        $this->assertCount(0, $sink->get_messages());

        // A request made while site-wide messaging was on cannot be confirmed after it is switched off, but can be declined.
        $DB->insert_record('message_contact_requests',
            (object) ['userid' => $studentb->id, 'requesteduserid' => $studenta->id, 'timecreated' => time()]);
        set_config('messagingallusers', 0);
        $this->setUser($studenta);
        $this->assert_refused($this->call('core_message_confirm_contact_request',
            ['userid' => $studentb->id, 'requesteduserid' => $studenta->id]), $studentb);
        $this->assertFalse(api::is_contact((int) $studenta->id, (int) $studentb->id));
        $this->assertTrue(api::does_contact_request_exist((int) $studentb->id, (int) $studenta->id));
        $this->assertFalse($this->call('core_message_decline_contact_request',
            ['userid' => $studentb->id, 'requesteduserid' => $studenta->id])['error']);
        $this->assertFalse(api::does_contact_request_exist((int) $studentb->id, (int) $studenta->id));

        // Users of one company who share a course still become contacts.
        $response = $this->call('core_message_create_contact_request',
            ['userid' => $studenta->id, 'requesteduserid' => $studenta2->id]);
        $this->assertArrayHasKey('request', $response['data']);
        $this->setUser($studenta2);
        $this->assertFalse($this->call('core_message_confirm_contact_request',
            ['userid' => $studenta->id, 'requesteduserid' => $studenta2->id])['error']);
        $this->assertTrue(api::is_contact((int) $studenta->id, (int) $studenta2->id));
    }

    public function test_member_information_and_searches_leave_out_users_of_unrelated_companies(): void {
        [$studenta, $studentb, $studentb2] = [$this->users['studenta'], $this->users['studentb'], $this->users['studentb2']];
        // Core returns contacts without checking whether their profile is visible.
        api::add_contact((int) $studentb->id, (int) $studenta->id);
        api::add_contact((int) $studentb->id, (int) $studentb2->id);
        $this->setUser($studentb);

        $response = $this->call('core_message_get_member_info',
            ['referenceuserid' => $studentb->id, 'userids' => [$studenta->id, $studentb2->id]]);
        $this->assertSame([(int) $studentb2->id], self::ids($response['data']));

        $response = $this->call('core_message_message_search_users', ['userid' => $studentb->id, 'search' => 'Pmfilter']);
        $this->assertSame([(int) $studentb2->id], self::ids($response['data']['contacts']));
        $this->assertNotContains((int) $studenta->id, self::ids($response['data']['noncontacts']));

        // The site-wide contact search returns every user of the site to anyone who can call it.
        $response = $this->call('core_message_search_contacts', ['searchtext' => 'Pmfilter']);
        $this->assertSame([(int) $studentb2->id], self::ids($response['data']));
        foreach (['Amberley', 'Ashcombe', 'Aldwych', 'Ardleigh', 'Corringham', 'Dunmore'] as $lastname) {
            $this->assertStringNotContainsString($lastname, json_encode($response));
        }
    }

    public function test_parent_company_users_reach_child_company_users_but_not_the_reverse(): void {
        [$managera, $usera1] = [$this->users['managera'], $this->users['usera1']];
        $this->setUser($managera);
        $ids = self::ids($this->call('core_message_search_contacts', ['searchtext' => 'Pmfilter'])['data']);
        $expected = array_map(fn(string $key): int => (int) $this->users[$key]->id,
            ['studenta', 'studenta2', 'teachera', 'usera1']);
        $this->assertEqualsCanonicalizing($expected, $ids);

        // A child-company user reaches only members of the child company, which include a parent manager whom IOMAD
        // assigns there.
        $this->setUser($usera1);
        $this->assertSame([], $this->call('core_message_search_contacts', ['searchtext' => 'Pmfilter'])['data']);
        $this->add_company_user($this->childa1, (int) $managera->id);
        $this->assertSame([(int) $managera->id],
            self::ids($this->call('core_message_search_contacts', ['searchtext' => 'Pmfilter'])['data']));
    }

    public function test_site_administrators_keep_native_results_and_users_without_a_company_reach_nobody(): void {
        $this->setAdminUser();
        $this->assertCount(8, $this->call('core_message_search_contacts', ['searchtext' => 'Pmfilter'])['data']);

        $this->setUser($this->users['nocompany']);
        $this->assertSame([], $this->call('core_message_search_contacts', ['searchtext' => 'Pmfilter'])['data']);
        $this->assert_refused($this->call('core_message_get_conversation_between_users', [
            'userid' => $this->users['nocompany']->id, 'otheruserid' => $this->users['studenta']->id,
            'includecontactrequests' => false, 'includeprivacyinfo' => false]), $this->users['studenta']);
    }
}
