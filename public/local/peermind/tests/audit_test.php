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

use GuzzleHttp\Psr7\Response;

/**
 * Audit event reporting to Peer Mind (contract section 4a).
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\audit
 * @covers     \local_peermind\observer
 * @covers     \local_peermind\task\send_audit_events
 */
final class audit_test extends \advanced_testcase {
    use test\helper_trait;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_peermind();
        $_GET = [];
    }

    /**
     * Queued events, oldest first.
     *
     * @return \stdClass[]
     */
    private function queued(): array {
        global $DB;
        return array_values($DB->get_records('local_peermind_audit', null, 'id'));
    }

    public function test_security_events_are_queued_with_contract_bodies(): void {
        global $DB;
        $companyid = $this->create_test_company();
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($companyid, (int) $course->id);
        $this->setAdminUser();
        $admin = (int) get_admin()->id;
        $DB->delete_records('task_adhoc');

        try {
            guard::check($course, null, '/course/view.php');
        } catch (\moodle_exception $e) {
            $this->assertSame('siteadminrefused', $e->errorcode);
        }
        $session = breakglass::open($admin, $companyid, 'Investigating support ticket 42', 30);
        breakglass::close((int) $session->id);
        $sink = $this->redirectEvents();
        add_to_config_log('guardenabled', '1', '0', 'local_peermind');
        add_to_config_log('smtppass', 'old-secret', 'new-secret', 'core');
        foreach ($sink->get_events() as $event) {
            observer::config_changed($event);
        }
        $sink->close();

        $bodies = array_map(fn($e) => audit::body($e), $this->queued());
        $this->assertSame(['site_admin_refused', 'break_glass_opened', 'break_glass_closed', 'guard_disabled',
            'admin_setting_changed'], array_column($bodies, 'type'));
        $this->assertSame($companyid, $bodies[0]['iomadCompanyId']);
        $this->assertSame($admin, $bodies[0]['actorIomadUserId']);
        $this->assertSame('/course/view.php', $bodies[0]['details']->script);
        $this->assertSame('Investigating support ticket 42', $bodies[1]['reason']);
        $this->assertSame((int) $session->id, $bodies[1]['details']->sessionId);
        $this->assertSame('manual', $bodies[2]['details']->closedReason);
        $this->assertSame('0', $bodies[3]['details']->value);
        $this->assertNull($bodies[4]['iomadCompanyId']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $bodies[4]['occurredAt']);
        $this->assertStringNotContainsString('secret', json_encode($bodies), 'Other settings\' values are never sent');
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(task\send_audit_events::class));
    }

    public function test_events_are_delivered_in_order_and_kept_until_accepted(): void {
        audit::record('site_admin_refused', 3, 2, null, ['script' => '/a']);
        audit::record('guard_disabled', null, 2, null, []);
        audit::record('break_glass_opened', 3, 2, 'reason', []);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append(new Response(202), new Response(503));

        try {
            audit::flush();
            $this->fail('Expected a peermind_exception');
        } catch (peermind_exception $e) {
            $this->assertSame('peermindunavailable', $e->errorcode);
        }
        $queued = $this->queued();
        $this->assertSame(['guard_disabled', 'break_glass_opened'], array_column($queued, 'type'));
        $this->assertEquals(1, $queued[0]->attempts);
        $this->assertStringContainsString('peermindunavailable', $queued[0]->lasterror);
        $this->assertSame('https://peermind.example/api/iomad/audit-events', (string) $history[0]['request']->getUri());
        $this->assertSame('Bearer plugin-read-credential', $history[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('site_admin_refused', json_decode((string) $history[0]['request']->getBody(), true)['type']);

        // A 200 is not the contract's 202 acceptance: the event stays queued.
        $mock->append(new Response(200));
        try {
            audit::flush();
            $this->fail('Expected a peermind_exception');
        } catch (peermind_exception $e) {
            $this->assertSame(2, count($this->queued()));
        }

        $mock->append(new Response(202), new Response(202));
        $this->expectOutputRegex('/Delivered 2 audit event/');
        (new task\send_audit_events())->execute();
        $this->assertSame([], $this->queued());
    }

    public function test_uninstall_is_refused_until_peermind_accepts_the_events(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/peermind/db/uninstall.php');
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append(new Response(503));
        try {
            xmldb_local_peermind_uninstall();
            $this->fail('Uninstall must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame('uninstallblocked', $e->errorcode);
        }
        $this->assertContains('plugin_uninstalled', array_column($this->queued(), 'type'));

        $mock->append(...array_fill(0, count($this->queued()) + 2, new Response(202)));
        $this->assertTrue(xmldb_local_peermind_uninstall());
        $this->assertSame([], $this->queued());
    }
}
