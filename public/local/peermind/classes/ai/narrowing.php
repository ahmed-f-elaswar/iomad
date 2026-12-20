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

namespace local_peermind\ai;

use local_peermind\company;
use local_peermind\peermind_client;

/**
 * "A child organization may only narrow its parent" for organization AI (contract section 4a).
 *
 * Sub-organizations map to IOMAD child companies. Peer Mind supplies the parent relationship
 * (`GET /api/iomad/companies/{id}/ai-limits`), which must match IOMAD's own `parentid`. The parent's limits are read
 * from the parent company's own Peer Mind provider instance here, and narrowed again by its own parent. Any failure or
 * disagreement is explicit; nothing is assumed.
 *
 * Limits are arrays `['actions' => string[], 'userratelimit' => ?int, 'companyratelimit' => ?int]`; a null rate
 * limit means "no limit", an empty action list means "nothing allowed".
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class narrowing {
    /** @var int Maximum organization depth followed, to stop cycles. */
    private const MAX_DEPTH = 10;

    /**
     * The company's own settings, or null when its AI is off.
     *
     * @param int $companyid
     * @return array|null
     * @throws \moodle_exception When the company has more than one provider instance.
     */
    public static function own_limits(int $companyid): ?array {
        $instance = company_ai::get_instance($companyid);
        if (!$instance || !$instance->enabled) {
            return null;
        }
        return self::own_limits_of($instance);
    }

    /**
     * Settings of a provider instance, whether or not it is enabled.
     *
     * @param \core_ai\provider $instance
     * @return array
     */
    public static function own_limits_of(\core_ai\provider $instance): array {
        $actions = [];
        foreach ($instance->actionconfig as $class => $settings) {
            if (!empty($settings['enabled'])) {
                $actions[] = $class::get_basename();
            }
        }
        $config = $instance->config;
        return [
            'actions' => $actions,
            'userratelimit' => !empty($config['enableuserratelimit']) ? (int) $config['userratelimit'] : null,
            'companyratelimit' => !empty($config['enableglobalratelimit']) ? (int) $config['globalratelimit'] : null,
        ];
    }

    /**
     * Effective limits of the company's parent, or false when it has no parent organization.
     *
     * @param int $companyid
     * @param peermind_client|null $client
     * @param int[] $seen Companies already visited.
     * @return array|false
     * @throws \moodle_exception When Peer Mind cannot answer, the hierarchy is inconsistent, or a parent's own settings
     *     are ambiguous.
     */
    public static function parent_limits(int $companyid, ?peermind_client $client = null, array $seen = []): array|false {
        $client = $client ?? new peermind_client();
        $seen[] = $companyid;
        $parentid = $client->get_ai_limits($companyid)['parentIomadCompanyId'];
        if ($parentid !== null && (in_array($parentid, $seen, true) || count($seen) >= self::MAX_DEPTH)) {
            throw new \moodle_exception('aiparentcycle', 'local_peermind');
        }
        if ($parentid !== null && !company::exists($parentid)) {
            throw new \moodle_exception('unknowncompany', 'local_peermind', '', $parentid);
        }
        $iomadparentid = company::parent_of($companyid);
        if (($parentid ?? 0) !== $iomadparentid) {
            throw new \moodle_exception('aiparentmismatch', 'local_peermind', '', (object) [
                'company' => $companyid,
                'peermind' => $parentid ?? get_string('none'),
                'iomad' => $iomadparentid ?: get_string('none'),
            ]);
        }
        if ($parentid === null) {
            return false;
        }
        $own = self::own_limits($parentid) ?? ['actions' => [], 'userratelimit' => null, 'companyratelimit' => null];
        $grandparent = self::parent_limits($parentid, $client, $seen);
        return $grandparent === false ? $own : self::intersect($own, $grandparent);
    }

    /**
     * Narrow limits by a parent's limits.
     *
     * @param array $own
     * @param array $parent
     * @return array
     */
    public static function intersect(array $own, array $parent): array {
        $min = static fn(?int $a, ?int $b): ?int => $a === null ? $b : ($b === null ? $a : min($a, $b));
        return [
            'actions' => array_values(array_intersect($own['actions'], $parent['actions'])),
            'userratelimit' => $min($own['userratelimit'], $parent['userratelimit']),
            'companyratelimit' => $min($own['companyratelimit'], $parent['companyratelimit']),
        ];
    }

    /**
     * Problems with saving these settings under a parent's limits (empty when allowed).
     *
     * @param array $parent Parent limits from parent_limits().
     * @param array $data Provider form data.
     * @return array field => message
     */
    public static function validate_settings(array $parent, array $data): array {
        $errors = [];
        foreach (['userratelimit' => 'enableuserratelimit', 'companyratelimit' => 'enableglobalratelimit'] as $kind => $flag) {
            $field = $kind === 'userratelimit' ? 'userratelimit' : 'globalratelimit';
            if ($parent[$kind] === null) {
                continue;
            }
            if (empty($data[$flag]) || (int) ($data[$field] ?? 0) > $parent[$kind]) {
                $errors[$field] = get_string('aiparentlimit', 'local_peermind', $parent[$kind]);
            }
        }
        return $errors;
    }
}
