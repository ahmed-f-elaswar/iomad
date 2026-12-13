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

use core\http_client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Client for the Peer Mind `/api/iomad/` API (interface contract section 4).
 *
 * Every non-200 response, transport failure or unexpected shape raises a peermind_exception.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class peermind_client {
    /** @var string[] AI actions defined by the contract. */
    public const AI_ACTIONS = ['generate_text', 'summarise_text', 'explain_text', 'generate_image'];

    /**
     * Whether the origin and credential are configured.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        return self::origin() !== '' && (string) get_config('local_peermind', 'peermindcredential') !== '';
    }

    /**
     * Configured Peer Mind API origin without a trailing slash.
     *
     * @return string
     */
    public static function origin(): string {
        return rtrim(trim((string) get_config('local_peermind', 'peermindapiorigin')), '/');
    }

    /**
     * Approved accommodations for a user in a company.
     *
     * @param int $userid IOMAD user id.
     * @param int $companyid IOMAD company id.
     * @return array[] Validated approvals.
     */
    public function get_accommodations(int $userid, int $companyid): array {
        $response = $this->send('GET', '/api/iomad/accommodations?' . http_build_query([
            'iomadUserId' => $userid,
            'iomadCompanyId' => $companyid,
        ]));
        $body = $this->decode($response);
        if (($body['iomadUserId'] ?? null) !== $userid || ($body['iomadCompanyId'] ?? null) !== $companyid
                || !isset($body['approvals']) || !is_array($body['approvals']) || !array_is_list($body['approvals'])) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'accommodations envelope');
        }
        $approvals = [];
        foreach ($body['approvals'] as $approval) {
            $approvals[] = self::validate_approval($approval);
        }
        return $approvals;
    }

    /**
     * Run an AI task through Peer Mind (and that organization's Nextcloud).
     *
     * @param int $companyid
     * @param int $userid
     * @param string $action One of AI_ACTIONS.
     * @param string $prompt
     * @param int $contextid
     * @return string Generated text.
     */
    public function run_ai_task(int $companyid, int $userid, string $action, string $prompt, int $contextid): string {
        if (!in_array($action, self::AI_ACTIONS, true)) {
            throw new \coding_exception('Unsupported AI action ' . $action);
        }
        $response = $this->send('POST', '/api/iomad/ai/tasks', [
            'iomadCompanyId' => $companyid,
            'iomadUserId' => $userid,
            'action' => $action,
            'prompt' => $prompt,
            'contextId' => $contextid,
        ]);
        $body = $this->decode($response);
        if (($body['status'] ?? null) !== 'completed' || !isset($body['text']) || !is_string($body['text'])) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'ai task');
        }
        return $body['text'];
    }

    /**
     * Validate one approval from the contract.
     *
     * @param mixed $approval
     * @return array
     */
    private static function validate_approval(mixed $approval): array {
        if (!is_array($approval)) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'approval');
        }
        $id = $approval['approvalId'] ?? null;
        $version = $approval['version'] ?? null;
        $percent = $approval['extraTimePercent'] ?? null;
        $seconds = $approval['deadlineExtensionSeconds'] ?? null;
        if (!is_string($id) || $id === '' || !is_int($version)
                || !array_key_exists('extraTimePercent', $approval) || !array_key_exists('deadlineExtensionSeconds', $approval)
                || ($percent !== null && (!is_int($percent) || $percent < 0))
                || ($seconds !== null && (!is_int($seconds) || $seconds < 0))) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'approval fields');
        }
        return [
            'approvalId' => $id,
            'version' => $version,
            'extraTimePercent' => $percent,
            'deadlineExtensionSeconds' => $seconds,
            'validFrom' => self::parse_time($approval, 'validFrom'),
            'validUntil' => self::parse_time($approval, 'validUntil'),
        ];
    }

    /**
     * Parse an optional ISO 8601 timestamp.
     *
     * @param array $approval
     * @param string $key
     * @return int|null
     */
    private static function parse_time(array $approval, string $key): ?int {
        $value = $approval[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new peermind_exception('peermindinvalidresponse', 200, $key);
        }
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Exception $e) {
            throw new peermind_exception('peermindinvalidresponse', 200, $key);
        }
    }

    /**
     * Send an authenticated request.
     *
     * @param string $method
     * @param string $path
     * @param array|null $json
     * @return ResponseInterface A 200 response.
     */
    private function send(string $method, string $path, ?array $json = null): ResponseInterface {
        if (!self::is_configured()) {
            throw new peermind_exception('peermindnotconfigured');
        }
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . get_config('local_peermind', 'peermindcredential'),
                'Accept' => 'application/json',
            ],
            'timeout' => max(1, (int) get_config('local_peermind', 'requesttimeout') ?: 10),
            'http_errors' => false,
            'allow_redirects' => false,
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }
        try {
            $response = \core\di::get(http_client::class)->request($method, self::origin() . $path, $options);
        } catch (GuzzleException $e) {
            throw new peermind_exception('peermindunreachable', 0, get_class($e));
        }
        $status = $response->getStatusCode();
        if ($status === 200) {
            return $response;
        }
        $errorcode = match (true) {
            $status === 401, $status === 403 => 'peermindcredentialrejected',
            $status === 404 => 'peermindunknownmapping',
            $status === 409 => 'peermindaiunavailable',
            $status === 503 => 'peermindunavailable',
            default => 'peermindhttperror',
        };
        throw new peermind_exception($errorcode, $status);
    }

    /**
     * Decode a JSON object body.
     *
     * @param ResponseInterface $response
     * @return array
     */
    private function decode(ResponseInterface $response): array {
        try {
            $body = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'json');
        }
        if (!is_array($body)) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'json');
        }
        return $body;
    }
}
