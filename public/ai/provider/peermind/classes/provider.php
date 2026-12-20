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

use core_ai\aiactions\base;
use local_peermind\ai\company_ai;
use local_peermind\ai\narrowing;
use local_peermind\company;
use local_peermind\peermind_client;

/**
 * Per-organization AI provider instance: runs AI tasks through Peer Mind and the organization's Nextcloud account.
 *
 * Each instance belongs to one company (config `companyid`, set by the local_peermind organization AI page) and runs
 * only that company's requests. Core tries every enabled instance in order until one succeeds, so the instances of
 * other companies refuse, or return the owning instance's outcome once it has run (see abstract_processor::process()).
 * Sub-organizations are IOMAD child companies, limited by their parent organization's settings using the parent
 * relationship from Peer Mind. Images (contract section 4b) are stored as the requester's draft file.
 *
 * @package    aiprovider_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider extends \core_ai\provider {
    /** @var \WeakMap|null Per action being processed: its company, enabled foreign providers and the owner's outcome. */
    private static ?\WeakMap $requests = null;

    #[\Override]
    public static function get_action_list(): array {
        return [
            \core_ai\aiactions\generate_text::class,
            \core_ai\aiactions\summarise_text::class,
            \core_ai\aiactions\explain_text::class,
            \core_ai\aiactions\generate_image::class,
        ];
    }

    /**
     * The company owning this instance.
     *
     * @return int 0 when unset.
     */
    public function get_companyid(): int {
        return (int) ($this->config['companyid'] ?? 0);
    }

    #[\Override]
    public function is_provider_configured(): bool {
        return $this->get_companyid() > 0 && peermind_client::is_configured();
    }

    /**
     * What every instance needs to know about a request, determined once for its action object.
     *
     * @param base $action
     * @return \stdClass `companyid` (?int, the company owning the request), `foreign` (names of enabled instances of
     *     other providers) and `outcome` (the owning instance's response, once it has run).
     */
    public static function request(base $action): \stdClass {
        self::$requests ??= new \WeakMap();
        if (!isset(self::$requests[$action])) {
            self::$requests[$action] = (object) [
                'companyid' => company::for_context((int) $action->get_configuration('contextid'),
                    (int) $action->get_configuration('userid')),
                'foreign' => array_map(fn(\core_ai\provider $instance): string => format_string($instance->name),
                    company_ai::foreign_instances()),
                'outcome' => null,
            ];
        }
        return self::$requests[$action];
    }

    #[\Override]
    public function is_request_allowed(base $action): array|bool {
        $companyid = self::request($action)->companyid;
        if ($companyid === null) {
            return self::refusal(403, get_string('error:nocompany', 'aiprovider_peermind'));
        }
        if ($companyid !== $this->get_companyid()) {
            // The owning company's instance decides; this refusal stands only when no instance of it runs the action.
            return self::refusal(403, get_string(company_ai::serves($companyid, $action::class) ? 'error:othercompany'
                : 'error:companyaioff', 'aiprovider_peermind'));
        }
        if (count(company_ai::get_instances($companyid)) > 1) {
            return self::refusal(409, get_string('error:duplicateinstances', 'aiprovider_peermind'));
        }

        // A sub-organization may only narrow its parent organization's settings.
        $userlimit = !empty($this->config['enableuserratelimit']) ? (int) $this->config['userratelimit'] : null;
        $companylimit = !empty($this->config['enableglobalratelimit']) ? (int) $this->config['globalratelimit'] : null;
        try {
            $parent = narrowing::parent_limits($companyid);
        } catch (\moodle_exception $e) {
            return (new \core_ai\error\base(503, get_string('error:limitsunavailable', 'aiprovider_peermind', $e->getMessage()),
                'internal'))->get_error_details();
        }
        if ($parent !== false) {
            if (!in_array($action::get_basename(), $parent['actions'], true)) {
                return self::refusal(403, get_string('error:parentdisallows', 'aiprovider_peermind'));
            }
            $effective = narrowing::intersect(
                ['actions' => [], 'userratelimit' => $userlimit, 'companyratelimit' => $companylimit], $parent);
            [$userlimit, $companylimit] = [$effective['userratelimit'], $effective['companyratelimit']];
        }

        // Rate limits are counted per organization, not across every instance of this provider.
        $ratelimiter = \core\di::get(\core_ai\rate_limiter::class);
        $component = 'aiprovider_peermind_company' . $companyid;
        if ($userlimit !== null && !$ratelimiter->check_user_rate_limit(
                component: $component,
                ratelimit: $userlimit,
                userid: (int) $action->get_configuration('userid'))) {
            return (new \core_ai\error\ratelimit(get_string('error:429:internaluser', 'core_ai')))->get_error_details();
        }
        if ($companylimit !== null && !$ratelimiter->check_global_rate_limit(
                component: $component,
                ratelimit: $companylimit)) {
            return (new \core_ai\error\ratelimit(get_string('error:429:internalsitewide', 'core_ai')))->get_error_details();
        }
        return true;
    }

    /**
     * Error details for a refused request.
     *
     * @param int $errorcode
     * @param string $message
     * @return array
     */
    private static function refusal(int $errorcode, string $message): array {
        return (new \core_ai\error\base($errorcode, $message, 'internal'))->get_error_details();
    }
}
