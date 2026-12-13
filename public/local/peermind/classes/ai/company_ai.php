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
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class company_ai {
    /** @var string Provider class of the only selectable provider type. */
    public const PROVIDER_CLASS = 'aiprovider_peermind\provider';

    /**
     * The company's provider instance.
     *
     * @param int $companyid
     * @return \core_ai\provider|null
     */
    public static function get_instance(int $companyid): ?\core_ai\provider {
        if (!class_exists(self::PROVIDER_CLASS)) {
            return null;
        }
        $manager = \core\di::get(\core_ai\manager::class);
        foreach ($manager->get_provider_instances(['provider' => self::PROVIDER_CLASS]) as $instance) {
            if ((int) ($instance->config['companyid'] ?? 0) === $companyid) {
                return $instance;
            }
        }
        return null;
    }

    /**
     * Whether the company has AI on: an enabled, configured instance with at least one enabled action.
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
     * Switch course AI tools off in a company with AI off, and restore the previous value when AI is turned back on.
     *
     * @param int $companyid
     * @return int Number of courses changed.
     */
    public static function sync_courses(int $companyid): int {
        global $DB;
        $changed = 0;
        if (!self::is_enabled($companyid)) {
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
        foreach ($DB->get_records('local_peermind_aicourse', ['companyid' => $companyid]) as $record) {
            $value = $DB->get_field('course', 'enableaitools', ['id' => $record->courseid]);
            if ($value !== false && $value !== null && (int) $value === 0) {
                $DB->set_field('course', 'enableaitools', $record->previousvalue, ['id' => $record->courseid]);
                rebuild_course_cache((int) $record->courseid, true);
                $changed++;
            }
            $DB->delete_records('local_peermind_aicourse', ['id' => $record->id]);
        }
        return $changed + self::sync_modules($companyid);
    }

    /**
     * Keep each activity's enabled AI actions within the organization's enabled actions.
     *
     * Actions the organization switched off are set to 0 in `course_modules.enabledaiactions` (the original value is
     * recorded once); when every action is allowed again the recorded value is restored. Only the organization's own
     * settings are used here; parent limits are enforced per request.
     *
     * @param int $companyid
     * @return int Number of activities changed.
     */
    public static function sync_modules(int $companyid): int {
        global $DB;
        $instance = self::get_instance($companyid);
        $all = array_map(fn(string $class): string => $class::get_basename(), \aiprovider_peermind\provider::get_action_list());
        $allowed = $instance ? narrowing::own_limits_of($instance)['actions'] : $all;
        $blocked = array_values(array_diff($all, $allowed));
        $changed = 0;
        $courses = [];

        if (!$blocked) {
            foreach ($DB->get_records('local_peermind_aimodule', ['companyid' => $companyid]) as $record) {
                $cm = $DB->get_record('course_modules', ['id' => $record->cmid], 'id, course');
                if ($cm) {
                    $DB->set_field('course_modules', 'enabledaiactions', $record->previousvalue, ['id' => $cm->id]);
                    $courses[$cm->course] = true;
                    $changed++;
                }
                $DB->delete_records('local_peermind_aimodule', ['id' => $record->id]);
            }
        } else if (($courseids = company::course_ids($companyid))) {
            [$insql, $params] = $DB->get_in_or_equal($courseids);
            foreach ($DB->get_records_select('course_modules', "course $insql", $params, 'id', 'id, course, enabledaiactions')
                    as $cm) {
                $current = $cm->enabledaiactions === null ? null : (array) json_decode($cm->enabledaiactions, true);
                $wanted = [];
                foreach ($all as $action) {
                    // Unset means every action is on (core treats a missing list as all enabled).
                    $wanted[$action] = in_array($action, $blocked, true) ? 0 : (int) ($current === null ? 1 : ($current[$action] ?? 0));
                }
                $encoded = json_encode($wanted);
                if ($encoded === $cm->enabledaiactions) {
                    continue;
                }
                if (!$DB->record_exists('local_peermind_aimodule', ['cmid' => $cm->id])) {
                    $DB->insert_record('local_peermind_aimodule', (object) ['cmid' => $cm->id, 'companyid' => $companyid,
                        'previousvalue' => $cm->enabledaiactions, 'timecreated' => \core\di::get(\core\clock::class)->time()]);
                }
                $DB->set_field('course_modules', 'enabledaiactions', $encoded, ['id' => $cm->id]);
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
     * AI usage in the company's courses over a period, per action.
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
        $params += ['since' => $since, 'level' => CONTEXT_COURSE, 'modlevel' => CONTEXT_MODULE];
        $sql = "SELECT r.id, r.actionname, r.success
                  FROM {ai_action_register} r
                  JOIN {context} ctx ON ctx.id = r.contextid
             LEFT JOIN {course_modules} cm ON ctx.contextlevel = :modlevel AND cm.id = ctx.instanceid
                 WHERE r.timecreated >= :since
                   AND r.provider = 'aiprovider_peermind'
                   AND ((ctx.contextlevel = :level AND ctx.instanceid $insql) OR cm.course $insql2)";
        $usage = [];
        foreach ($DB->get_records_sql($sql, $params + $params2) as $row) {
            $usage[$row->actionname] ??= [0, 0];
            $usage[$row->actionname][$row->success ? 0 : 1]++;
        }
        return $usage;
    }
}
