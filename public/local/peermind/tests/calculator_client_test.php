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

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use local_peermind\accommodation\calculator;

/**
 * Override calculation and the Peer Mind client contract.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\accommodation\calculator
 * @covers     \local_peermind\peermind_client
 */
final class calculator_client_test extends \advanced_testcase {
    use test\helper_trait;

    public function test_effective_takes_the_largest_in_force_value_of_each_kind(): void {
        $now = 1_800_000_000;
        $approvals = [
            ['extraTimePercent' => 25, 'deadlineExtensionSeconds' => null, 'validFrom' => null, 'validUntil' => null],
            ['extraTimePercent' => 50, 'deadlineExtensionSeconds' => 3600, 'validFrom' => $now - 10, 'validUntil' => $now + 10],
            ['extraTimePercent' => 300, 'deadlineExtensionSeconds' => 999999, 'validFrom' => $now + 1, 'validUntil' => null],
            ['extraTimePercent' => 200, 'deadlineExtensionSeconds' => 999999, 'validFrom' => null, 'validUntil' => $now],
        ];
        $this->assertSame(['extratimepercent' => 50, 'extensionseconds' => 3600], calculator::effective($approvals, $now));
        $this->assertSame(['extratimepercent' => 0, 'extensionseconds' => 0], calculator::effective([], $now));
    }

    public function test_quiz_values_round_up_and_skip_untimed_or_undated_quizzes(): void {
        $effective = ['extratimepercent' => 33, 'extensionseconds' => 86400];
        $this->assertSame(['timelimit' => 800, 'timeclose' => 1_000_086_400],
            calculator::quiz((object) ['timelimit' => 601, 'timeclose' => 1_000_000_000], $effective));
        $this->assertSame(['timelimit' => 798, 'timeclose' => null],
            calculator::quiz((object) ['timelimit' => 600, 'timeclose' => 0], $effective));
        $this->assertSame(['timelimit' => null, 'timeclose' => null],
            calculator::quiz((object) ['timelimit' => 0, 'timeclose' => 0], $effective));
        $this->assertSame(['timelimit' => 1200, 'timeclose' => null],
            calculator::quiz((object) ['timelimit' => 300, 'timeclose' => 0], ['extratimepercent' => 300, 'extensionseconds' => 0]));
        $this->assertSame(1_000_086_400, calculator::assign_extension((object) ['duedate' => 1_000_000_000], $effective));
        $this->assertNull(calculator::assign_extension((object) ['duedate' => 0], $effective));
    }

    public function test_group_access_combines_group_overrides_as_core_does(): void {
        $quiz = (object) ['id' => 7, 'timelimit' => 600, 'timeclose' => 1_000_000_000];
        $access = fn(array $overrides): array => array_intersect_key((array) calculator::group_access($quiz,
            array_map(fn(array $o): \stdClass => (object) $o, $overrides)), ['timelimit' => 0, 'timeclose' => 0]);

        $this->assertSame(['timelimit' => 600, 'timeclose' => 1_000_000_000], $access([]));
        $this->assertSame(['timelimit' => 1200, 'timeclose' => 1_000_172_800], $access([
            ['timelimit' => '1200', 'timeclose' => null],
            ['timelimit' => '900', 'timeclose' => '1000172800'],
            ['timelimit' => null, 'timeclose' => '1000086400'],
        ]), 'The most lenient value of each field; unset fields are ignored');
        $this->assertSame(['timelimit' => 0, 'timeclose' => 0], $access([
            ['timelimit' => '1200', 'timeclose' => '0'],
            ['timelimit' => '0', 'timeclose' => '1000172800'],
        ]), 'No limit or close date wins');
        $this->assertSame(['timelimit' => 500, 'timeclose' => 1_000_000_000], $access([['timelimit' => '500']]),
            'A group override may also shorten the quiz');
        $this->assertSame(600, $quiz->timelimit, 'The quiz record itself is not changed');
    }

    public function test_client_sends_the_contract_request_and_validates_the_response(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append($this->accommodations_response(5, 2,
            [$this->approval(50, 259200, '2026-01-01T00:00:00Z', null)]));

        $approvals = (new peermind_client())->get_accommodations(5, 2);

        $this->assertCount(1, $approvals);
        $this->assertSame(50, $approvals[0]['extraTimePercent']);
        $this->assertSame(1767225600, $approvals[0]['validFrom']);
        /** @var Request $request */
        $request = $history[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://peermind.example/api/iomad/accommodations?iomadUserId=5&iomadCompanyId=2',
            (string) $request->getUri());
        $this->assertSame('Bearer plugin-read-credential', $request->getHeaderLine('Authorization'));
    }

    /**
     * Failure cases.
     *
     * @return array
     */
    public static function failure_provider(): array {
        $ok = ['iomadUserId' => 5, 'iomadCompanyId' => 2, 'approvals' => []];
        return [
            'unknown mapping' => [new Response(404), 'peermindunknownmapping'],
            'credential' => [new Response(401), 'peermindcredentialrejected'],
            'forbidden' => [new Response(403), 'peermindcredentialrejected'],
            'unavailable' => [new Response(503), 'peermindunavailable'],
            'accommodation limits need review' => [new Response(409), 'peermindaccommodationcaps'],
            'other status' => [new Response(500), 'peermindhttperror'],
            'not json' => [new Response(200, [], 'oops'), 'peermindinvalidresponse'],
            'wrong user' => [new Response(200, [], json_encode(['iomadUserId' => 6] + $ok)), 'peermindinvalidresponse'],
            'fractional percent' => [new Response(200, [], json_encode(['approvals' => [[
                'approvalId' => 'a', 'version' => 1, 'extraTimePercent' => 12.5, 'deadlineExtensionSeconds' => null,
                'validFrom' => null, 'validUntil' => null]]] + $ok)), 'peermindinvalidresponse'],
            'missing field' => [new Response(200, [], json_encode(['approvals' => [[
                'approvalId' => 'a', 'version' => 1, 'extraTimePercent' => 10]]] + $ok)), 'peermindinvalidresponse'],
            'bad date' => [new Response(200, [], json_encode(['approvals' => [[
                'approvalId' => 'a', 'version' => 1, 'extraTimePercent' => 10, 'deadlineExtensionSeconds' => null,
                'validFrom' => 'yesterday-ish', 'validUntil' => null]]] + $ok)), 'peermindinvalidresponse'],
        ];
    }

    /**
     * Every non-contract answer is an explicit error.
     *
     * @dataProvider failure_provider
     * @param Response $response
     * @param string $errorcode
     */
    public function test_client_failures_are_explicit(Response $response, string $errorcode): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($response);
        try {
            (new peermind_client())->get_accommodations(5, 2);
            $this->fail('Expected a peermind_exception');
        } catch (peermind_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
    }

    public function test_client_reports_unreachable_and_unconfigured(): void {
        $this->resetAfterTest();
        ['mock' => $mock] = $this->get_mocked_http_client();
        try {
            (new peermind_client())->get_accommodations(5, 2);
            $this->fail('Expected a peermind_exception');
        } catch (peermind_exception $e) {
            $this->assertSame('peermindnotconfigured', $e->errorcode);
        }
        $this->configure_peermind();
        $mock->append(new ConnectException('refused', new Request('GET', 'https://peermind.example')));
        try {
            (new peermind_client())->get_accommodations(5, 2);
            $this->fail('Expected a peermind_exception');
        } catch (peermind_exception $e) {
            $this->assertSame('peermindunreachable', $e->errorcode);
            $this->assertSame(0, $e->status);
        }
    }
}
