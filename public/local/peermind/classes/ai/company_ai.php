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

/**
 * Per-company AI: each company owns at most one Peer Mind Nextcloud provider instance.
 *
 * Course AI switches and activity AI actions follow the company's effective settings: its own, narrowed by every parent
 * organization's. The plugin records what it switches off and later restores only values it forced that are still in
 * place, so teachers' edits are never overwritten.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class company_ai {
    /** @var string Provider class of the only selectable provider type. */
    public const PROVIDER_CLASS = 'aiprovider_peermind\provider';

    /** @var string Model recorded by core for attempts of instances that do not own the request; usage excludes them. */
    public const NOT_OWNER_MODEL = 'peermind-not-owner';

    /**
     * Base names of the provider's AI actions.
     *
     * @return string[]
     */
    public static function action_names(): array {
        return array_map(fn(string $class): string => $class::get_basename(), \aiprovider_peermind\provider::get_action_list());
    }

    /**
     * All Peer Mind provider instances of a company, enabled or not.
     *
     * @param int $companyid
     * @return \core_ai\provider[]
     */
    public static function get_instances(int $companyid): array {
        if (!class_exists(self::PROVIDER_CLASS)) {
            return [];
        }
        $manager = \core\di::get(\core_ai\manager::class);
        return array_values(array_filter($manager->get_provider_instances(['provider' => self::PROVIDER_CLASS]),
            fn(\core_ai\provider $instance): bool => (int) ($instance->config['companyid'] ?? 0) === $companyid));
    }

    /**
     * The company's provider instance.
     *
     * @param int $companyid
     * @return \core_ai\provider|null
     * @throws \moodle_exception When the company has more than one instance: which one applies would be a guess.
     */
    public static function get_instance(int $companyid): ?\core_ai\provider {
        $instances = self::get_instances($companyid);
        if (count($instances) > 1) {
            throw new \moodle_exception('aiduplicateinstances', 'local_peermind', '', $companyid);
        }
        return $instances[0] ?? null;
    }

    /**
     * Whether the company has AI on by its own settings: an enabled, configured instance with at least one enabled action.
     *
     * @param int $companyid
     * @return bool
     */
    public static function is_enabled(int $companyid): bool {
        $instance = self::get_instance($companyid);
        if (!$instance || !$instance->enabled || !$instance->is_provider_configured()) {
            return false;
        }
        foreach ($instance->actionconfig as $action) {
            if (!empty($action['enabled'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether core hands the company's requests for an action to one of the company's instances.
     *
     * @param int $companyid
     * @param string $actionclass
     * @return bool
     */
    public static function serves(int $companyid, string $actionclass): bool {
        foreach (self::get_instances($companyid) as $instance) {
            if ($instance->enabled && $instance->is_provider_configured()
                    && !empty($instance->actionconfig[$actionclass]['enabled'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Enabled instances of any AI provider other than Peer Mind.
     *
     * @return \core_ai\provider[]
     */
    public static function foreign_instances(): array {
        $manager = \core\di::get(\core_ai\manager::class);
        return array_values(array_filter($manager->get_provider_instances(['enabled' => 1]),
            fn(\core_ai\provider $instance): bool => !is_a($instance, self::PROVIDER_CLASS)));
    }

    /**
     * Provider configuration that makes AI fail closed: enabled instances of other providers, and companies with more
     * than one Peer Mind instance.
     *
     * @return string[] Messages for administrators.
     */
    public static function provider_problems(): array {
        $problems = [];
        foreach (self::foreign_instances() as $instance) {
            $problems[] = get_string('aiforeignprovider', 'local_peermind', format_string($instance->name));
        }
        $counts = [];
        if (class_exists(self::PROVIDER_CLASS)) {
            $manager = \core\di::get(\core_ai\manager::class);
            foreach ($manager->get_provider_instances(['provider' => self::PROVIDER_CLASS]) as $instance) {
                $companyid = (int) ($instance->config['companyid'] ?? 0);
                $counts[$companyid] = ($counts[$companyid] ?? 0) + 1;
            }
        }
        foreach ($counts as $companyid => $count) {
            if ($companyid > 0 && $count > 1) {
                $problems[] = get_string('aiduplicateinstances', 'local_peermind', $companyid);
            }
        }
        return $problems;
    }

    /**
     * Limits that apply to the company's requests: its own settings narrowed by every parent organization's.
     *
     * @param int $companyid
     * @return array|null Limits (see narrowing), or null while the company's own AI is off.
     * @throws \moodle_exception When they cannot be determined: a provider other than Peer Mind is enabled, the company
     *     has more than one instance, or Peer Mind cannot confirm the parent organizations.
     */
    public static function effective_limits(int $companyid): ?array {
        $instance = self::get_instance($companyid);
        if (!$instance || !$instance->enabled || !$instance->is_provider_configured()) {
            return null;
        }
        $own = narrowing::own_limits_of($instance);
        if (!$own['actions']) {
            return $own;
        }
        if ($foreign = self::foreign_instances()) {
            throw new \moodle_exception('aiforeignprovider', 'local_peermind', '', format_string($foreign[0]->name));
        }
        $parent = narrowing::parent_limits($companyid);
        return $parent === false ? $own : narrowing::intersect($own, $parent);
    }

    /**
     * Keep the company's course AI switches and activity AI actions in line with its effective settings.
     *
     * While the company's AI is off, or its limits cannot be determined, AI tools are switched off in its courses (the
     * previous value is recorded once). When AI is on again, a course still switched off by the plugin gets that value
     * back, and activities follow the effective actions (see sync_modules()).
     *
     * @param int $companyid
     * @return int Number of courses and activities changed.
     * @throws \moodle_exception When the limits cannot be determined, after switching AI tools off.
     */
    public static function sync_courses(int $companyid): int {
        try {
            $limits = self::effective_limits($companyid);
        } catch (\moodle_exception $e) {
            self::hide_courses($companyid);
            throw $e;
        }
        if (!$limits || !$limits['actions']) {
            return self::hide_courses($companyid);
        }
        return self::restore_courses($companyid) + self::apply_module_actions($companyid, $limits['actions']);
    }

    /**
     * Synchronise the company and every IOMAD child company below it, whose effective settings depend on it.
     *
     * @param int $companyid
     * @return int Number of courses and activities changed.
     * @throws \moodle_exception The first failure, after every company was synchronised or had its AI tools switched off.
     */
    public static function sync_tree(int $companyid): int {
        $changed = 0;
        $failure = null;
        foreach (company::with_descendants($companyid) as $id) {
            try {
                $changed += self::sync_courses($id);
            } catch (\moodle_exception $e) {
                $failure ??= $e;
            }
        }
        if ($failure) {
            throw $failure;
        }
        return $changed;
    }

    /**
     * Keep each activity's enabled AI actions within the company's effective actions.
     *
     * An action the company does not allow is set to 0 in `course_modules.enabledaiactions`, recording the value it
     * replaced. A value other than 0 found there later is a teacher's newer choice: it is recorded and the action is set
     * to 0 again. When the action is allowed again, the recorded value is restored if the plugin's 0 is still in place.
     * Allowed actions are never changed. While the company's AI is off, its course switch hides AI tools (see
     * sync_courses()) and activities are left unchanged.
     *
     * @param int $companyid
     * @return int Number of activities changed.
     * @throws \moodle_exception When the limits cannot be determined; nothing is changed.
     */
    public static function sync_modules(int $companyid): int {
        $limits = self::effective_limits($companyid);
        return $limits && $limits['actions'] ? self::apply_module_actions($companyid, $limits['actions']) : 0;
    }

    /**
     * Switch AI tools off in the company's courses, recording each previous value once.
     *
     * @param int $companyid
     * @return int Number of courses changed.
     */
    private static function hide_courses(int $companyid): int {
        global $DB;
        $changed = 0;
        foreach (company::course_ids($companyid) as $courseid) {
            $value = $DB->get_field('course', 'enableaitools', ['id' => $courseid]);
            if ($value === false || ($value !== null && (int) $value === 0)) {
                continue;
            }
            if (!$DB->record_exists('local_peermind_aicourse', ['courseid' => $courseid])) {
                $DB->insert_record('local_peermind_aicourse', (object) [
                    'courseid' => $courseid,
                    'companyid' => $companyid,
                    'previousvalue' => $value === null ? null : (int) $value,
                    'timecreated' => \core\di::get(\core\clock::class)->time(),
                ]);
            }
            $DB->set_field('course', 'enableaitools', 0, ['id' => $courseid]);
            rebuild_course_cache($courseid, true);
            $changed++;
        }
        return $changed;
    }

    /**
     * Give each course the plugin switched off its previous value back, unless it was changed since.
     *
     * @param int $companyid
     * @return int Number of courses changed.
     */
    private static function restore_courses(int $companyid): int {
        global $DB;
        $changed = 0;
        foreach ($DB->get_records('local_peermind_aicourse', ['companyid' => $companyid]) as $record) {
            $value = $DB->get_field('course', 'enableaitools', ['id' => $record->courseid]);
            if ($value !== false && $value !== null && (int) $value === 0) {
                $DB->set_field('course', 'enableaitools', $record->previousvalue, ['id' => $record->courseid]);
                rebuild_course_cache((int) $record->courseid, true);
                $changed++;
            }
            $DB->delete_records('local_peermind_aicourse', ['id' => $record->id]);
        }
        return $changed;
    }

    /**
     * Keep the actions the company does not allow off in its activities, and release the others (see sync_modules()).
     *
     * @param int $companyid
     * @param string[] $allowed Allowed action base names.
     * @return int Number of activities changed.
     */
    private static function apply_module_actions(int $companyid, array $allowed): int {
        global $DB;
        $blocked = array_values(array_diff(self::action_names(), $allowed));
        $records = [];
        foreach ($DB->get_records('local_peermind_aimodule', ['companyid' => $companyid]) as $record) {
            $records[(int) $record->cmid] = $record;
        }
        $cms = [];
        if ($courseids = company::course_ids($companyid)) {
            [$insql, $params] = $DB->get_in_or_equal($courseids);
            $cms = $DB->get_records_select('course_modules', "course $insql", $params, 'id', 'id, course, enabledaiactions');
        }
        $changed = 0;
        $courses = [];
        foreach ($records as $cmid => $record) {
            if (isset($cms[$cmid])) {
                continue;
            }
            // An activity no longer in the company's courses is released completely.
            $cm = $DB->get_record('course_modules', ['id' => $cmid], 'id, course, enabledaiactions');
            if (!$cm) {
                $DB->delete_records('local_peermind_aimodule', ['id' => $record->id]);
            } else if (self::update_module($companyid, $cm, $record, [])) {
                $courses[$cm->course] = true;
                $changed++;
            }
        }
        foreach ($cms as $cm) {
            if (self::update_module($companyid, $cm, $records[(int) $cm->id] ?? null, $blocked)) {
                $courses[$cm->course] = true;
                $changed++;
            }
        }
        foreach (array_keys($courses) as $courseid) {
            rebuild_course_cache($courseid, true);
        }
        return $changed;
    }

    /**
     * Keep the blocked actions off in one activity and release the others the plugin forced off.
     *
     * @param int $companyid
     * @param \stdClass $cm Course module with `enabledaiactions`.
     * @param \stdClass|null $record Its local_peermind_aimodule record.
     * @param string[] $blocked Action base names to keep off.
     * @return bool Whether `enabledaiactions` changed.
     */
    private static function update_module(int $companyid, \stdClass $cm, ?\stdClass $record, array $blocked): bool {
        global $DB;
        $current = $cm->enabledaiactions;
        $values = self::action_values($current);
        if ($record === null) {
            $forced = [];
        } else if ($record->forcedactions === null) {
            // Recorded before forced actions were tracked: every action off now was forced over its original value.
            $forced = array_intersect_key(self::action_values($record->previousvalue),
                array_filter($values, fn(int $value): bool => $value === 0));
        } else {
            $forced = (array) json_decode($record->forcedactions, true);
        }
        $stillforced = [];
        foreach ($values as $action => $value) {
            if (in_array($action, $blocked, true)) {
                // A value other than the plugin's 0 is the teacher's newer choice, kept for when the action is allowed.
                $stillforced[$action] = $value !== 0 || !array_key_exists($action, $forced) ? $value : (int) $forced[$action];
                $values[$action] = 0;
            } else if (array_key_exists($action, $forced) && $value === 0) {
                $values[$action] = (int) $forced[$action];
            }
        }
        if (!$stillforced && $record === null) {
            return false;
        }
        $wanted = json_encode(array_merge($current === null ? [] : (array) json_decode($current, true), $values));
        if (!$stillforced) {
            $DB->delete_records('local_peermind_aimodule', ['id' => $record->id]);
            if (self::same_effect($wanted, $record->previousvalue)) {
                // Nothing differs from before the plugin's first change: restore that exact value (null = every action on).
                $wanted = $record->previousvalue;
            }
        } else if ($record === null) {
            $DB->insert_record('local_peermind_aimodule', (object) [
                'cmid' => $cm->id,
                'companyid' => $companyid,
                'previousvalue' => $current,
                'forcedactions' => json_encode($stillforced),
                'timecreated' => \core\di::get(\core\clock::class)->time(),
            ]);
        } else if ($record->forcedactions !== json_encode($stillforced)) {
            $DB->set_field('local_peermind_aimodule', 'forcedactions', json_encode($stillforced), ['id' => $record->id]);
        }
        if ($wanted === $current) {
            return false;
        }
        $DB->set_field('course_modules', 'enabledaiactions', $wanted, ['id' => $cm->id]);
        return true;
    }

    /**
     * Each action's state in a `course_modules.enabledaiactions` value, as core reads it.
     *
     * @param string|null $json
     * @return int[] Action base name => 1 (on) or 0 (off).
     */
    private static function action_values(?string $json): array {
        $decoded = $json === null ? null : (array) json_decode($json, true);
        $values = [];
        foreach (self::action_names() as $action) {
            // An unset list switches every action on; otherwise only entries equal to 1 are on.
            $values[$action] = $decoded === null || ($decoded[$action] ?? 0) == 1 ? 1 : 0;
        }
        return $values;
    }

    /**
     * Whether two `enabledaiactions` values switch on the same actions.
     *
     * @param string|null $a
     * @param string|null $b
     * @return bool
     */
    private static function same_effect(?string $a, ?string $b): bool {
        $on = static function (?string $json): ?array {
            if ($json === null) {
                return null;
            }
            $values = (array) json_decode($json, true);
            $enabled = array_keys(array_filter($values, fn($value): bool => $value == 1));
            sort($enabled);
            // A list switching every action on and nothing off acts as an unset one.
            return count($enabled) === count($values) && !array_diff(self::action_names(), $enabled) ? null : $enabled;
        };
        return $on($a) === $on($b);
    }

    /**
     * AI usage in the company's courses over a period, per action.
     *
     * Core tries every enabled provider instance in turn and records each attempt; attempts by instances of other
     * organizations are marked with NOT_OWNER_MODEL and excluded.
     *
     * @param int $companyid
     * @param int $since
     * @return array actionname => [success, failed]
     */
    public static function usage(int $companyid, int $since): array {
        global $DB;
        $courseids = company::course_ids($companyid);
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        [$insql2, $params2] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c2');
        $params += ['since' => $since, 'level' => CONTEXT_COURSE, 'modlevel' => CONTEXT_MODULE,
            'notowner' => self::NOT_OWNER_MODEL];
        $sql = "SELECT r.id, r.actionname, r.success
                  FROM {ai_action_register} r
                  JOIN {context} ctx ON ctx.id = r.contextid
             LEFT JOIN {course_modules} cm ON ctx.contextlevel = :modlevel AND cm.id = ctx.instanceid
                 WHERE r.timecreated >= :since
                   AND r.provider = 'aiprovider_peermind'
                   AND (r.model IS NULL OR r.model <> :notowner)
                   AND ((ctx.contextlevel = :level AND ctx.instanceid $insql) OR cm.course $insql2)";
        $usage = [];
        foreach ($DB->get_records_sql($sql, $params + $params2) as $row) {
            $usage[$row->actionname] ??= [0, 0];
            $usage[$row->actionname][$row->success ? 0 : 1]++;
        }
        return $usage;
    }
}
