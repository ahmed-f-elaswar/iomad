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

namespace aiprovider_peermind;

use core_ai\aiactions\generate_text;
use GuzzleHttp\Psr7\Response;

/**
 * Per-organization provider instances.
 *
 * @package    aiprovider_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_peermind\provider
 * @covers     \aiprovider_peermind\abstract_processor
 */
final class provider_test extends \advanced_testcase {
    use \local_peermind\test\helper_trait;

    /** @var int */
    private int $companya;
    /** @var int */
    private int $companyb;
    /** @var \stdClass */
    private \stdClass $courseb;
    /** @var \stdClass */
    private \stdClass $user;
    /** @var \core_ai\manager */
    private \core_ai\manager $manager;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_peermind();
        $this->companya = $this->create_test_company();
        $this->companyb = $this->create_test_company();
        $coursea = $this->getDataGenerator()->create_course();
        $this->courseb = $this->getDataGenerator()->create_course();
        $this->add_company_course($this->companya, (int) $coursea->id);
        $this->add_company_course($this->companyb, (int) $this->courseb->id);
        $this->user = $this->getDataGenerator()->create_user();
        $this->add_company_user($this->companyb, (int) $this->user->id);
        $this->manager = \core\di::get(\core_ai\manager::class);
    }

    /**
     * Create an enabled instance for a company.
     *
     * @param int $companyid
     * @param array $config
     * @return provider
     */
    private function instance(int $companyid, array $config = []): provider {
        return $this->manager->create_provider_instance(classname: provider::class, name: "Org {$companyid}",
            enabled: true, config: ['companyid' => $companyid] + $config);
    }

    /**
     * A generate_text action in course B.
     *
     * @return generate_text
     */
    private function action(): generate_text {
        return new generate_text(contextid: \context_course::instance($this->courseb->id)->id,
            userid: (int) $this->user->id, prompttext: 'Explain photosynthesis');
    }

    public function test_instance_refuses_requests_from_other_companies(): void {
        $a = $this->instance($this->companya);
        $b = $this->instance($this->companyb);
        $this->assertTrue($b->is_request_allowed($this->action()));
        $refusal = $a->is_request_allowed($this->action());
        $this->assertSame(403, $refusal['errorcode']);
        $unset = $this->instance(0);
        $this->assertFalse($unset->is_provider_configured());
    }

    public function test_core_loop_reaches_the_requesting_companys_instance(): void {
        $this->instance($this->companya);
        $this->instance($this->companyb);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append(new Response(200, ['Content-Type' => 'application/json'],
            json_encode(['status' => 'completed', 'text' => 'Plants turn light into sugar.'])));

        $response = $this->manager->process_action($this->action());

        $this->assertTrue($response->get_success());
        $this->assertSame('Plants turn light into sugar.', $response->get_response_data()['generatedcontent']);
        $this->assertCount(1, $history, 'Only the requesting company\'s instance calls Peer Mind');
        $request = $history[0]['request'];
        $this->assertSame('https://peermind.example/api/iomad/ai/tasks', (string) $request->getUri());
        $this->assertSame('Bearer plugin-read-credential', $request->getHeaderLine('Authorization'));
        $this->assertSame([
            'iomadCompanyId' => $this->companyb,
            'iomadUserId' => (int) $this->user->id,
            'action' => 'generate_text',
            'prompt' => 'Explain photosynthesis',
            'contextId' => \context_course::instance($this->courseb->id)->id,
        ], json_decode((string) $request->getBody(), true));
    }

    public function test_peermind_errors_are_explicit_failures(): void {
        $this->instance($this->companyb);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append(new Response(409), new Response(503));

        $unavailable = $this->manager->process_action($this->action());
        $this->assertFalse($unavailable->get_success());
        $this->assertSame(409, $unavailable->get_errorcode());

        $down = $this->manager->process_action($this->action());
        $this->assertFalse($down->get_success());
        $this->assertSame(503, $down->get_errorcode());
    }

    public function test_rate_limits_are_counted_per_company(): void {
        $this->instance($this->companyb, ['enableuserratelimit' => 1, 'userratelimit' => 1]);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append(new Response(200, [], json_encode(['status' => 'completed', 'text' => 'ok'])));

        $this->assertTrue($this->manager->process_action($this->action())->get_success());
        $limited = $this->manager->process_action($this->action());
        $this->assertFalse($limited->get_success());
        $this->assertSame(429, $limited->get_errorcode());
    }
}
