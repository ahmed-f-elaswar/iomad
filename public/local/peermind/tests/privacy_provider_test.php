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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_peermind\privacy\provider;

/**
 * Privacy provider.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\privacy\provider
 */
final class privacy_provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * Create records for a user.
     *
     * @param int $userid
     * @param int $cmid
     */
    private function records(int $userid, int $cmid): void {
        global $DB;
        $DB->insert_record('local_peermind_override', (object) [
            'userid' => $userid, 'companyid' => 1, 'cmid' => $cmid, 'modname' => 'quiz', 'overrideid' => 1,
            'timelimit' => 900, 'status' => 'applied', 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('local_peermind_sync', (object) [
            'userid' => $userid, 'companyid' => 1, 'errorcode' => 'peermindunavailable', 'failures' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    public function test_export_and_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $alice = $this->getDataGenerator()->create_user();
        $bob = $this->getDataGenerator()->create_user();
        $this->records((int) $alice->id, (int) $quiz->cmid);
        $this->records((int) $bob->id, (int) $quiz->cmid);
        $modcontext = \context_module::instance($quiz->cmid);
        $system = \context_system::instance();

        $contexts = provider::get_contexts_for_userid((int) $alice->id)->get_contextids();
        $this->assertEqualsCanonicalizing([$modcontext->id, $system->id], array_map('intval', $contexts));

        $userlist = new userlist($modcontext, 'local_peermind');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$alice->id, $bob->id], $userlist->get_userids());

        provider::export_user_data(new approved_contextlist($alice, 'local_peermind', $contexts));
        $data = writer::with_context($modcontext)->get_data([get_string('pluginname', 'local_peermind')]);
        $this->assertEquals(900, $data->timelimit);

        provider::delete_data_for_users(new approved_userlist($modcontext, 'local_peermind', [$alice->id]));
        $this->assertFalse($DB->record_exists('local_peermind_override', ['userid' => $alice->id]));
        $this->assertTrue($DB->record_exists('local_peermind_override', ['userid' => $bob->id]));

        provider::delete_data_for_user(new approved_contextlist($bob, 'local_peermind', [$modcontext->id, $system->id]));
        $this->assertFalse($DB->record_exists('local_peermind_override', ['userid' => $bob->id]));
        $this->assertFalse($DB->record_exists('local_peermind_sync', ['userid' => $bob->id]));
        $this->assertTrue($DB->record_exists('local_peermind_sync', ['userid' => $alice->id]));

        provider::delete_data_for_all_users_in_context($system);
        $this->assertSame(0, $DB->count_records('local_peermind_sync'));
    }
}
