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
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($this->companyb));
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
        $mock->append($this->ai_limits_response($this->companyb), new Response(200, ['Content-Type' => 'application/json'],
            json_encode(['status' => 'completed', 'text' => 'Plants turn light into sugar.'])));

        $response = $this->manager->process_action($this->action());

        $this->assertTrue($response->get_success());
        $this->assertSame('Plants turn light into sugar.', $response->get_response_data()['generatedcontent']);
        $this->assertCount(2, $history, 'Only the requesting company\'s instance calls Peer Mind');
        $this->assertSame('https://peermind.example/api/iomad/companies/' . $this->companyb . '/ai-limits',
            (string) $history[0]['request']->getUri());
        $request = $history[1]['request'];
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
        $mock->append($this->ai_limits_response($this->companyb), new Response(409),
            $this->ai_limits_response($this->companyb), new Response(503));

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
        $mock->append($this->ai_limits_response($this->companyb),
            new Response(200, [], json_encode(['status' => 'completed', 'text' => 'ok'])),
            $this->ai_limits_response($this->companyb));

        $this->assertTrue($this->manager->process_action($this->action())->get_success());
        $limited = $this->manager->process_action($this->action());
        $this->assertFalse($limited->get_success());
        $this->assertSame(429, $limited->get_errorcode());
    }

    /**
     * Make company B a sub-organization of company A, in IOMAD and in the mocked Peer Mind for each listed request.
     *
     * @param \GuzzleHttp\Handler\MockHandler $mock
     * @param array ...$extra Responses after the relationship lookups.
     */
    private function child_of_a(\GuzzleHttp\Handler\MockHandler $mock, Response ...$extra): void {
        global $DB;
        $DB->set_field('local_iomad_companies', 'parentid', $this->companya, ['id' => $this->companyb]);
        $mock->append($this->ai_limits_response($this->companyb, $this->companya), $this->ai_limits_response($this->companya),
            ...$extra);
    }

    public function test_child_may_only_narrow_its_parent(): void {
        $parent = $this->instance($this->companya, ['enableuserratelimit' => 1, 'userratelimit' => 1]);
        $actions = $parent->actionconfig;
        $actions[\core_ai\aiactions\explain_text::class]['enabled'] = false;
        $this->manager->update_provider_instance(provider: $parent, actionconfig: $actions);
        $this->instance($this->companyb, ['enableuserratelimit' => 1, 'userratelimit' => 50]);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $ok = new Response(200, [], json_encode(['status' => 'completed', 'text' => 'ok']));

        // An action the parent switched off is refused without calling the AI.
        $this->child_of_a($mock);
        $explain = new \core_ai\aiactions\explain_text(contextid: \context_course::instance($this->courseb->id)->id,
            userid: (int) $this->user->id, prompttext: 'x');
        $refused = $this->manager->process_action($explain);
        $this->assertFalse($refused->get_success());
        $this->assertSame(403, $refused->get_errorcode());

        // The parent's lower user limit (1/hour) applies to the child's own higher limit (50/hour).
        $this->child_of_a($mock, $ok);
        $this->assertTrue($this->manager->process_action($this->action())->get_success());
        $this->child_of_a($mock);
        $this->assertSame(429, $this->manager->process_action($this->action())->get_errorcode());
        $this->assertSame(0, $mock->count(), 'Every request was checked against Peer Mind');
    }

    public function test_child_of_a_parent_without_ai_gets_nothing(): void {
        $this->instance($this->companyb);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $this->child_of_a($mock);
        $response = $this->manager->process_action($this->action());
        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
    }

    public function test_unreachable_peermind_refuses_instead_of_guessing_limits(): void {
        $this->instance($this->companyb);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append(new Response(503));
        $response = $this->manager->process_action($this->action());
        $this->assertFalse($response->get_success());
        $this->assertSame(503, $response->get_errorcode());
        $this->assertCount(1, $history, 'No AI task is sent when the limits cannot be checked');
    }

    public function test_parent_cycles_and_unknown_parents_fail_explicitly(): void {
        global $DB;
        $DB->set_field('local_iomad_companies', 'parentid', $this->companya, ['id' => $this->companyb]);
        $this->instance($this->companyb);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($this->companyb, $this->companya),
            $this->ai_limits_response($this->companya, $this->companyb));
        try {
            \local_peermind\ai\narrowing::parent_limits($this->companyb);
            $this->fail('Expected a cycle error');
        } catch (\moodle_exception $e) {
            $this->assertSame('aiparentcycle', $e->errorcode);
        }
        $mock->append($this->ai_limits_response($this->companyb, 999999));
        try {
            \local_peermind\ai\narrowing::parent_limits($this->companyb);
            $this->fail('Expected an unknown company error');
        } catch (\moodle_exception $e) {
            $this->assertSame('unknowncompany', $e->errorcode);
        }
        $mock->append(new Response(200, [], json_encode(['iomadCompanyId' => $this->companyb, 'parentIomadCompanyId' => 'x',
            'parentLimits' => null])));
        $this->expectException(\local_peermind\peermind_exception::class);
        \local_peermind\ai\narrowing::parent_limits($this->companyb);
    }

    public function test_settings_beyond_the_parent_are_rejected(): void {
        $parent = ['actions' => ['generate_text'], 'userratelimit' => 20, 'companyratelimit' => null];
        $this->assertSame([], \local_peermind\ai\narrowing::validate_settings($parent,
            ['enableuserratelimit' => 1, 'userratelimit' => 20]));
        $this->assertArrayHasKey('userratelimit', \local_peermind\ai\narrowing::validate_settings($parent,
            ['enableuserratelimit' => 1, 'userratelimit' => 21]));
        $this->assertArrayHasKey('userratelimit', \local_peermind\ai\narrowing::validate_settings($parent, []),
            'Removing the limit would widen the parent');
    }

    /**
     * An image response (contract section 4b).
     *
     * @param string $type
     * @param int $width
     * @param int $height
     * @return Response
     */
    private function image_response(string $type = 'image/png', int $width = 64, int $height = 48): Response {
        $gd = imagecreatetruecolor(64, 48);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 30, 90, 160));
        ob_start();
        $type === 'image/jpeg' ? imagejpeg($gd) : imagepng($gd);
        $bytes = ob_get_clean();
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['status' => 'completed',
            'image' => ['mediaType' => $type, 'dataBase64' => base64_encode($bytes), 'width' => $width, 'height' => $height]]));
    }

    /**
     * A generate_image action in course B.
     *
     * @return \core_ai\aiactions\generate_image
     */
    private function image_action(): \core_ai\aiactions\generate_image {
        return new \core_ai\aiactions\generate_image(contextid: \context_course::instance($this->courseb->id)->id,
            userid: (int) $this->user->id, prompttext: 'A leaf', quality: 'standard', aspectratio: 'square', numimages: 1,
            style: 'natural');
    }

    public function test_generated_image_is_stored_as_the_users_draft_file(): void {
        $this->setUser($this->user);
        $this->instance($this->companyb);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companyb), $this->image_response());

        $response = $this->manager->process_action($this->image_action());

        $this->assertTrue($response->get_success());
        $file = $response->get_response_data()['draftfile'];
        $this->assertInstanceOf(\stored_file::class, $file);
        $this->assertSame('user', $file->get_component());
        $this->assertSame('draft', $file->get_filearea());
        $this->assertSame(\context_user::instance($this->user->id)->id, (int) $file->get_contextid());
        $this->assertStringEndsWith('.png', $file->get_filename());
        $this->assertSame('image/png', $file->get_mimetype());
        $this->assertSame('generate_image', json_decode((string) $history[1]['request']->getBody(), true)['action']);
    }

    public function test_image_that_does_not_match_its_description_is_refused(): void {
        $this->instance($this->companyb);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($this->companyb), $this->image_response('image/png', 1024, 1024),
            $this->ai_limits_response($this->companyb), new Response(409));

        $mismatch = $this->manager->process_action($this->image_action());
        $this->assertFalse($mismatch->get_success());
        $this->assertSame(502, $mismatch->get_errorcode());
        $unavailable = $this->manager->process_action($this->image_action());
        $this->assertSame(409, $unavailable->get_errorcode());
    }

    /**
     * A completed text task response.
     *
     * @return Response
     */
    private function completed(): Response {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['status' => 'completed', 'text' => 'ok']));
    }

    /**
     * A 403 response of the AI task endpoint.
     *
     * @param string|null $code Error code in the body, or none.
     * @return Response
     */
    private function forbidden(?string $code): Response {
        return new Response(403, ['Content-Type' => 'application/json'],
            json_encode($code === null ? ['message' => 'Forbidden'] : ['code' => $code, 'message' => 'Refused']));
    }

    public function test_category_requests_belong_to_the_company_owning_the_category(): void {
        global $DB;
        $this->instance($this->companya);
        $this->instance($this->companyb);
        // IOMAD hides company categories from non-members, so the categories are created as an administrator.
        $this->setAdminUser();
        $root = (int) $DB->get_field('local_iomad_companies', 'coursecategoryid', ['id' => $this->companya]);
        $category = $this->getDataGenerator()->create_category(['parent' => $root]);
        $unowned = $this->getDataGenerator()->create_category();
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companya), $this->forbidden('organization_membership_required'));

        // The requester belongs only to company B; the category is inside company A's.
        $response = $this->manager->process_action(new generate_text(contextid: \context_coursecat::instance($category->id)->id,
            userid: (int) $this->user->id, prompttext: 'x'));

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertCount(2, $history);
        $this->assertSame($this->companya, json_decode((string) $history[1]['request']->getBody(), true)['iomadCompanyId'],
            'Routed through the organization owning the category, where Peer Mind checks membership');

        $refused = $this->manager->process_action(new generate_text(contextid: \context_coursecat::instance($unowned->id)->id,
            userid: (int) $this->user->id, prompttext: 'x'));
        $this->assertSame(403, $refused->get_errorcode());
        $this->assertCount(2, $history, 'A category no organization owns is refused without calling Peer Mind');
    }

    public function test_owning_instance_outcome_is_returned_and_usage_counts_it_once(): void {
        global $DB;
        $companyc = $this->create_test_company();
        $this->instance($this->companya);
        $this->instance($this->companyb);
        $this->instance($companyc);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companyb), new Response(503),
            $this->ai_limits_response($this->companyb), $this->completed());

        $failed = $this->manager->process_action($this->action());
        $this->assertFalse($failed->get_success());
        $this->assertSame(503, $failed->get_errorcode(), 'The owning instance\'s failure, not a later instance\'s refusal');
        $this->assertCount(2, $history, 'Only the owning instance called Peer Mind');
        $this->assertTrue($this->manager->process_action($this->action())->get_success());

        $this->assertSame(5, $DB->count_records('ai_action_register'), 'Core records every instance it tried');
        $this->assertSame(['generate_text' => [1, 1]], \local_peermind\ai\company_ai::usage($this->companyb, 0),
            'Usage counts only the owning instance\'s outcomes');
    }

    public function test_an_organization_without_ai_gets_its_own_refusal(): void {
        $this->instance($this->companya);
        $this->instance($this->create_test_company());
        $history = [];
        $this->get_mocked_http_client($history);

        $response = $this->manager->process_action($this->action());

        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(get_string('error:companyaioff', 'aiprovider_peermind'), $response->get_errormessage());
        $this->assertSame([], $history);
    }

    public function test_membership_refusal_is_reported_as_such(): void {
        $this->instance($this->companyb);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($this->companyb), $this->forbidden('organization_membership_required'));

        $response = $this->manager->process_action($this->action());

        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(get_string('peermindnotmember', 'local_peermind', 403), $response->get_errormessage());
        $client = new \local_peermind\peermind_client();
        foreach (['iomad_plugin_credential_revoked' => 'peermindcredentialrejected', 'unexpected' => 'peermindhttperror',
                '' => 'peermindhttperror'] as $code => $expected) {
            $mock->append($this->forbidden($code === '' ? null : $code));
            try {
                $client->run_ai_task($this->companyb, (int) $this->user->id, 'generate_text', 'x', 1);
                $this->fail('Expected a refusal');
            } catch (\local_peermind\peermind_exception $e) {
                $this->assertSame($expected, $e->errorcode, "403 with code '{$code}'");
            }
        }
    }

    public function test_peermind_fails_closed_while_another_provider_is_enabled(): void {
        global $DB;
        $this->instance($this->companyb);
        $this->manager->create_provider_instance(classname: \aiprovider_openai\provider::class, name: 'Direct OpenAI',
            enabled: true, config: ['apikey' => 'test-key']);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companyb), new Response(503), new Response(500));

        try {
            $this->manager->process_action($this->action());
            $this->fail('Expected Peer Mind to fail closed');
        } catch (\moodle_exception $e) {
            $this->assertSame('error:foreignprovider', $e->errorcode);
        }
        $this->assertSame([], $history, 'Neither Peer Mind nor the other provider received the request');
        $this->assertSame([get_string('aiforeignprovider', 'local_peermind', 'Direct OpenAI')],
            \local_peermind\ai\company_ai::provider_problems());

        $DB->set_field('course', 'enableaitools', 1, ['id' => $this->courseb->id]);
        try {
            \local_peermind\ai\company_ai::sync_courses($this->companyb);
            $this->fail('Expected the organization\'s AI settings to be undeterminable');
        } catch (\moodle_exception $e) {
            $this->assertSame('aiforeignprovider', $e->errorcode);
        }
        $this->assertEquals(0, $DB->get_field('course', 'enableaitools', ['id' => $this->courseb->id]),
            'AI tools are switched off while the other provider is enabled');
    }

    public function test_duplicate_instances_of_an_organization_are_refused(): void {
        $this->instance($this->companyb, ['enableuserratelimit' => 1, 'userratelimit' => 1]);
        $this->instance($this->companyb);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companyb), $this->completed(), $this->ai_limits_response($this->companyb),
            $this->ai_limits_response($this->companyb), $this->completed());

        foreach ([1, 2] as $attempt) {
            $response = $this->manager->process_action($this->action());
            $this->assertFalse($response->get_success(), "Request {$attempt}");
            $this->assertSame(409, $response->get_errorcode(), "Request {$attempt}");
        }
        $this->assertSame([], $history, 'No prompt reached Peer Mind');
        $this->assertSame([get_string('aiduplicateinstances', 'local_peermind', $this->companyb)],
            \local_peermind\ai\company_ai::provider_problems());
    }

    public function test_parent_organization_must_match_iomad(): void {
        global $DB;
        $this->instance($this->companyb);

        // Peer Mind reports company A as the parent, but in IOMAD company B has none.
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companyb, $this->companya), $this->ai_limits_response($this->companya));
        $this->assertSame(503, $this->manager->process_action($this->action())->get_errorcode());
        $this->assertCount(1, $history, 'Refused at the first disagreement');

        // IOMAD has company A as the parent, but Peer Mind reports none.
        $DB->set_field('local_iomad_companies', 'parentid', $this->companya, ['id' => $this->companyb]);
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->ai_limits_response($this->companyb), $this->completed());
        $this->assertSame(503, $this->manager->process_action($this->action())->get_errorcode());
        $this->assertCount(1, $history, 'No AI task was sent');
    }
}
