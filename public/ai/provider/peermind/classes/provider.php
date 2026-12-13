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

use local_peermind\ai\narrowing;
use local_peermind\company;
use local_peermind\peermind_client;

/**
 * Per-organization AI provider instance: runs AI tasks through Peer Mind and the organization's Nextcloud account.
 *
 * Each instance belongs to one company (config `companyid`, set by the local_peermind organization AI page) and refuses
 * requests from any other company, so core's provider loop reaches the requesting organization's own instance.
 * Sub-organizations (separate top-level companies) are limited by their parent organization's settings, using the parent
 * relationship from Peer Mind. Images (contract section 4b) are stored as the requester's draft file.
 *
 * @package    aiprovider_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider extends \core_ai\provider {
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

    #[\Override]
    public function is_request_allowed(\core_ai\aiactions\base $action): array|bool {
        $companyid = company::for_context((int) $action->get_configuration('contextid'),
            (int) $action->get_configuration('userid'));
        if ($companyid === null) {
            return self::refusal(get_string('error:nocompany', 'aiprovider_peermind'));
        }
        if ($companyid !== $this->get_companyid()) {
            return self::refusal(get_string('error:othercompany', 'aiprovider_peermind'));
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
                return self::refusal(get_string('error:parentdisallows', 'aiprovider_peermind'));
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
     * @param string $message
     * @return array
     */
    private static function refusal(string $message): array {
        return (new \core_ai\error\base(403, $message, 'internal'))->get_error_details();
    }
}
