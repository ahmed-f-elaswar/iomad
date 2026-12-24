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

namespace local_peermind\check;

use core\check\check;
use core\check\result;

/**
 * Whether IOMAD's company-manager roles and the IOMAD features PeerMind turns off still match the configuration
 * that PeerMind's IOMAD configure step recorded in local_peermind/iomadconfiguration.
 *
 * IOMAD's role reset (its resetrolestask, or Reset on the Define roles page), the block, activity and scheduled task
 * administration pages and the site settings can each undo that configuration; the configure step then has to run
 * again. Shown on the site's status report, by admin/cli/checks.php and on the PeerMind status page.
 *
 * @package    local_peermind
 * @copyright  2026 PeerMind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class iomadconfiguration extends check {
    /** The local_peermind setting that holds the recorded configuration as JSON. */
    public const SETTING = 'iomadconfiguration';

    /**
     * A link to the PeerMind status page.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(new \moodle_url('/local/peermind/status.php'), get_string('statuspage', 'local_peermind'));
    }

    /**
     * Compares the site with the recorded configuration.
     *
     * @return result
     */
    public function get_result(): result {
        $recorded = get_config('local_peermind', self::SETTING);
        if ($recorded === false || $recorded === '') {
            return new result(result::WARNING, get_string('iomadconfiguration_notrecorded', 'local_peermind'), '');
        }
        $expected = json_decode((string) $recorded, true);
        $drift = is_array($expected) ? self::drift($expected) : [get_string('iomadconfiguration_unreadable', 'local_peermind')];
        if ($drift === []) {
            return new result(result::OK, get_string('iomadconfiguration_ok', 'local_peermind'), '');
        }
        return new result(result::ERROR, get_string('iomadconfiguration_drift', 'local_peermind', count($drift)),
            \html_writer::alist(array_map('s', $drift)));
    }

    /**
     * The differences between the site and an expected configuration.
     *
     * A capability to allow must be allowed in the role's system-context definition. A capability to remove must
     * not be allowed there or in any other context. Blocks, activities and scheduled tasks must be disabled and
     * settings equal; plugins that are not installed have nothing to compare.
     *
     * @param array $expected roles (shortname => ['allow' => capabilities, 'remove' => capabilities]), blocks,
     *        modules and tasks (lists of names to be disabled) and config (plugin => setting => value)
     * @return string[] one description per difference, empty when the site matches
     */
    public static function drift(array $expected): array {
        global $DB;
        if (!self::valid($expected)) {
            return [get_string('iomadconfiguration_unreadable', 'local_peermind')];
        }
        $systemcontextid = (int) \context_system::instance()->id;
        $drift = [];
        foreach ($expected['roles'] as $shortname => $capabilities) {
            $roleid = $DB->get_field('role', 'id', ['shortname' => $shortname]);
            if ($roleid === false) {
                $drift[] = get_string('iomadconfiguration_rolemissing', 'local_peermind', $shortname);
                continue;
            }
            foreach (['allow', 'remove'] as $action) {
                foreach ($capabilities[$action] as $capability) {
                    $a = (object) ['role' => $shortname, 'capability' => $capability];
                    $allowed = (int) $DB->get_field('role_capabilities', 'permission', ['roleid' => $roleid,
                        'contextid' => $systemcontextid, 'capability' => $capability]) === CAP_ALLOW;
                    if ($action === 'allow') {
                        if (!$allowed) {
                            $drift[] = get_string('iomadconfiguration_notallowed', 'local_peermind', $a);
                        }
                        continue;
                    }
                    if ($allowed) {
                        $drift[] = get_string('iomadconfiguration_allowed', 'local_peermind', $a);
                    }
                    $a->count = $DB->count_records_select('role_capabilities',
                        'roleid = :roleid AND capability = :capability AND contextid <> :contextid AND permission = :allow',
                        ['roleid' => $roleid, 'capability' => $capability, 'contextid' => $systemcontextid,
                            'allow' => CAP_ALLOW]);
                    if ($a->count > 0) {
                        $drift[] = get_string('iomadconfiguration_override', 'local_peermind', $a);
                    }
                }
            }
        }
        foreach (['blocks' => ['block', 'iomadconfiguration_blockenabled'],
                'modules' => ['modules', 'iomadconfiguration_moduleenabled']] as $key => [$table, $string]) {
            foreach ($expected[$key] as $name) {
                if ((int) $DB->get_field($table, 'visible', ['name' => $name]) !== 0) {
                    $drift[] = get_string($string, 'local_peermind', $name);
                }
            }
        }
        foreach ($expected['tasks'] as $classname) {
            $task = \core\task\manager::get_scheduled_task($classname);
            if ($task && !$task->get_disabled()) {
                $drift[] = get_string('iomadconfiguration_taskenabled', 'local_peermind', $classname);
            }
        }
        foreach ($expected['config'] as $plugin => $settings) {
            foreach ($settings as $name => $value) {
                $actual = get_config($plugin, $name);
                if ($actual === false || (string) $actual !== (string) $value) {
                    $drift[] = get_string('iomadconfiguration_setting', 'local_peermind', (object) ['plugin' => $plugin,
                        'name' => $name, 'actual' => $actual === false ? '' : (string) $actual,
                        'expected' => (string) $value]);
                }
            }
        }
        return $drift;
    }

    /**
     * Whether an expected configuration has the shape the configure step records.
     *
     * @param array $expected
     * @return bool
     */
    private static function valid(array $expected): bool {
        $names = static fn($list): bool => is_array($list) && array_is_list($list)
            && array_filter($list, static fn($item): bool => !is_string($item) || $item === '') === [];
        if (!is_array($expected['roles'] ?? null) || !is_array($expected['config'] ?? null)
                || !$names($expected['blocks'] ?? null) || !$names($expected['modules'] ?? null)
                || !$names($expected['tasks'] ?? null)) {
            return false;
        }
        foreach ($expected['roles'] as $shortname => $capabilities) {
            if (!is_string($shortname) || !is_array($capabilities) || !$names($capabilities['allow'] ?? null)
                    || !$names($capabilities['remove'] ?? null)) {
                return false;
            }
        }
        foreach ($expected['config'] as $plugin => $settings) {
            if (!is_string($plugin) || !is_array($settings)
                    || array_filter($settings, static fn($value): bool => !is_scalar($value)) !== []) {
                return false;
            }
        }
        return true;
    }
}
