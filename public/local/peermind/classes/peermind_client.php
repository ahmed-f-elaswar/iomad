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
        ]), null, 200, [], self::ACCOMMODATION_STATUSES);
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
        if ($action === 'generate_image' || !in_array($action, self::AI_ACTIONS, true)) {
            throw new \coding_exception('Unsupported text AI action ' . $action);
        }
        $body = $this->post_ai_task($companyid, $userid, $action, $prompt, $contextid);
        if (!isset($body['text']) || !is_string($body['text'])) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'ai task');
        }
        return $body['text'];
    }

    /** @var string[] Image media types allowed by contract section 4b, with file extensions. */
    public const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    /**
     * Generate an image through Peer Mind (contract section 4b).
     *
     * @param int $companyid
     * @param int $userid
     * @param string $prompt
     * @param int $contextid
     * @return array{mediaType: string, bytes: string, width: int, height: int} Validated image.
     */
    public function run_ai_image(int $companyid, int $userid, string $prompt, int $contextid): array {
        $body = $this->post_ai_task($companyid, $userid, 'generate_image', $prompt, $contextid);
        $image = $body['image'] ?? null;
        $type = is_array($image) ? ($image['mediaType'] ?? null) : null;
        $bytes = is_array($image) && is_string($image['dataBase64'] ?? null) ? base64_decode($image['dataBase64'], true) : false;
        if (!isset(self::IMAGE_TYPES[$type]) || $bytes === false || $bytes === ''
                || !is_int($image['width'] ?? null) || !is_int($image['height'] ?? null)) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'image');
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info['mime'] !== $type || $info[0] !== $image['width'] || $info[1] !== $image['height']) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'image content');
        }
        return ['mediaType' => $type, 'bytes' => $bytes, 'width' => $image['width'], 'height' => $image['height']];
    }

    /**
     * Send an AI task and check the completed status.
     *
     * @param int $companyid
     * @param int $userid
     * @param string $action
     * @param string $prompt
     * @param int $contextid
     * @return array Decoded body.
     */
    private function post_ai_task(int $companyid, int $userid, string $action, string $prompt, int $contextid): array {
        $body = $this->decode($this->send('POST', '/api/iomad/ai/tasks', [
            'iomadCompanyId' => $companyid,
            'iomadUserId' => $userid,
            'action' => $action,
            'prompt' => $prompt,
            'contextId' => $contextid,
        ], 200, self::AI_REFUSALS));
        if (($body['status'] ?? null) !== 'completed') {
            throw new peermind_exception('peermindinvalidresponse', 200, 'ai task status');
        }
        return $body;
    }

    /** @var string[] Error codes of the AI task endpoint's 403 refusals (contract section 4), by response `code`. */
    private const AI_REFUSALS = [
        'organization_membership_required' => 'peermindnotmember',
        'iomad_plugin_credential_revoked' => 'peermindcredentialrejected',
    ];

    /** @var string[] Error codes of the accommodation endpoint by status where they differ from other endpoints'. */
    private const ACCOMMODATION_STATUSES = [
        // The organization's accommodation limits exceed the current platform limits and need review.
        409 => 'peermindaccommodationcaps',
    ];

    /** @var string[] Audit event types defined by contract section 4a. */
    public const AUDIT_TYPES = ['break_glass_opened', 'break_glass_closed', 'site_admin_refused', 'guard_disabled',
        'plugin_uninstalled', 'admin_setting_changed'];

    /**
     * Report one audit event (contract section 4a). Only `202` counts as delivered.
     *
     * @param array $event Body fields as defined by the contract.
     */
    public function post_audit_event(array $event): void {
        if (!in_array($event['type'] ?? null, self::AUDIT_TYPES, true)) {
            throw new \coding_exception('Unsupported audit event type');
        }
        $this->send('POST', '/api/iomad/audit-events', $event, 202);
    }

    /**
     * The parent relationship of a company for AI narrowing (contract section 4a).
     *
     * @param int $companyid
     * @return array{iomadCompanyId: int, parentIomadCompanyId: ?int, parentLimits: ?array}
     */
    public function get_ai_limits(int $companyid): array {
        $body = $this->decode($this->send('GET', '/api/iomad/companies/' . $companyid . '/ai-limits'));
        $parent = $body['parentIomadCompanyId'] ?? null;
        $limits = $body['parentLimits'] ?? null;
        if (($body['iomadCompanyId'] ?? null) !== $companyid || !array_key_exists('parentIomadCompanyId', $body)
                || ($parent !== null && (!is_int($parent) || $parent <= 0 || $parent === $companyid))
                || !array_key_exists('parentLimits', $body) || ($limits !== null && !self::valid_limits($limits))) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'ai-limits');
        }
        return ['iomadCompanyId' => $companyid, 'parentIomadCompanyId' => $parent, 'parentLimits' => $limits];
    }

    /**
     * Shape check for `parentLimits`.
     *
     * @param mixed $limits
     * @return bool
     */
    private static function valid_limits(mixed $limits): bool {
        if (!is_array($limits) || !isset($limits['enabledActions']) || !is_array($limits['enabledActions'])
                || !array_key_exists('userRateLimit', $limits) || !array_key_exists('companyRateLimit', $limits)) {
            return false;
        }
        foreach ($limits['enabledActions'] as $action) {
            if (!is_string($action)) {
                return false;
            }
        }
        foreach (['userRateLimit', 'companyRateLimit'] as $key) {
            if ($limits[$key] !== null && (!is_int($limits[$key]) || $limits[$key] < 0)) {
                return false;
            }
        }
        return true;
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
     * @param int $expected The only status that counts as success.
     * @param string[] $refusals Error codes for 403 responses by their body's `code`. When given, a 403 with another
     *     code is an unexpected status rather than a credential rejection.
     * @param string[] $statuses Error codes by status for this endpoint, replacing the shared mapping.
     * @return ResponseInterface
     */
    private function send(string $method, string $path, ?array $json = null, int $expected = 200,
            array $refusals = [], array $statuses = []): ResponseInterface {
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
        if ($status === $expected) {
            return $response;
        }
        if ($status === 403 && $refusals) {
            $code = self::error_code($response);
            throw new peermind_exception($code !== null && isset($refusals[$code]) ? $refusals[$code] : 'peermindhttperror',
                $status);
        }
        $errorcode = $statuses[$status] ?? match (true) {
            $status === 401, $status === 403 => 'peermindcredentialrejected',
            $status === 404 => 'peermindunknownmapping',
            $status === 409 => 'peermindaiunavailable',
            $status === 503 => 'peermindunavailable',
            default => 'peermindhttperror',
        };
        throw new peermind_exception($errorcode, $status);
    }

    /**
     * The `code` of an error response body, if it has one.
     *
     * @param ResponseInterface $response
     * @return string|null
     */
    private static function error_code(ResponseInterface $response): ?string {
        $body = json_decode((string) $response->getBody(), true, 32);
        return is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : null;
    }

    /**
     * Decode a JSON object body.
     *
     * @param ResponseInterface $response
     * @return array
     */
    private function decode(ResponseInterface $response): array {
        try {
            $body = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'json');
        }
        if (!is_array($body)) {
            throw new peermind_exception('peermindinvalidresponse', 200, 'json');
        }
        return $body;
    }
}
