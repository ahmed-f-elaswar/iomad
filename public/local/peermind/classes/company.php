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

use moodle_exception;

/**
 * Company (organization) lookups. Ambiguity is an explicit error, never a guess.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class company {
    /**
     * The company owning a course.
     *
     * @param int $courseid
     * @return int|null Company id, or null when the course belongs to no company.
     * @throws moodle_exception When the course is assigned to more than one company.
     */
    public static function for_course(int $courseid): ?int {
        global $DB;
        if ($courseid <= 0 || $courseid == SITEID) {
            return null;
        }
        $companyids = $DB->get_fieldset_select('local_iomad_company_courses', 'DISTINCT companyid',
            'courseid = ?', [$courseid]);
        if (empty($companyids)) {
            return null;
        }
        if (count($companyids) > 1) {
            throw new moodle_exception('coursemultiplecompanies', 'local_peermind', '', $courseid);
        }
        return (int) reset($companyids);
    }

    /**
     * The company owning a course for observers: an ambiguous course is reported and skipped.
     *
     * @param int $courseid
     * @return int|null
     */
    public static function for_course_safe(int $courseid): ?int {
        try {
            return self::for_course($courseid);
        } catch (moodle_exception $e) {
            debugging('local_peermind: ' . $e->getMessage(), DEBUG_NORMAL);
            return null;
        }
    }

    /**
     * Companies a user belongs to.
     *
     * @param int $userid
     * @return int[]
     */
    public static function for_user(int $userid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('local_iomad_company_users', 'DISTINCT companyid',
            'userid = ?', [$userid]));
    }

    /**
     * Whether a user is a member of a company.
     *
     * @param int $userid
     * @param int $companyid
     * @return bool
     */
    public static function is_member(int $userid, int $companyid): bool {
        global $DB;
        return $DB->record_exists('local_iomad_company_users', ['userid' => $userid, 'companyid' => $companyid]);
    }

    /**
     * The users among $userids who are members of at least one of $companyids.
     *
     * @param int[] $userids
     * @param int[] $companyids
     * @return int[]
     */
    public static function members_among(array $userids, array $companyids): array {
        global $DB;
        if (!$userids || !$companyids) {
            return [];
        }
        [$companysql, $companyparams] = $DB->get_in_or_equal($companyids, SQL_PARAMS_NAMED, 'company');
        $members = [];
        foreach (array_chunk(array_values(array_unique($userids)), 1000) as $chunk) {
            [$usersql, $userparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'user');
            $members = array_merge($members, $DB->get_fieldset_select('local_iomad_company_users', 'DISTINCT userid',
                "userid {$usersql} AND companyid {$companysql}", $userparams + $companyparams));
        }
        return array_map('intval', $members);
    }

    /**
     * Whether a user is a current member of a company: assigned and not suspended in it.
     *
     * @param int $userid
     * @param int $companyid
     * @return bool
     */
    public static function is_current_member(int $userid, int $companyid): bool {
        global $DB;
        return $DB->record_exists('local_iomad_company_users', ['userid' => $userid, 'companyid' => $companyid, 'suspended' => 0]);
    }

    /**
     * Whether a user is enrolled in any course of a company.
     *
     * @param int $userid
     * @param int $companyid
     * @return bool
     */
    public static function has_enrolled_course(int $userid, int $companyid): bool {
        global $DB;
        return $DB->record_exists_sql('SELECT 1
                                         FROM {user_enrolments} ue
                                         JOIN {enrol} e ON e.id = ue.enrolid
                                         JOIN {local_iomad_company_courses} cc ON cc.courseid = e.courseid
                                        WHERE ue.userid = :userid AND cc.companyid = :companyid',
            ['userid' => $userid, 'companyid' => $companyid]);
    }

    /**
     * Course ids assigned to a company.
     *
     * @param int $companyid
     * @return int[]
     */
    public static function course_ids(int $companyid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('local_iomad_company_courses', 'DISTINCT courseid',
            'companyid = ?', [$companyid]));
    }

    /**
     * Whether a company exists.
     *
     * @param int $companyid
     * @return bool
     */
    public static function exists(int $companyid): bool {
        global $DB;
        return $companyid > 0 && $DB->record_exists('local_iomad_companies', ['id' => $companyid]);
    }

    /**
     * The parent of a company in IOMAD's own company hierarchy.
     *
     * @param int $companyid
     * @return int Parent company id, or 0 for a top-level or unknown company.
     */
    public static function parent_of(int $companyid): int {
        global $DB;
        return (int) $DB->get_field('local_iomad_companies', 'parentid', ['id' => $companyid]);
    }

    /**
     * A company and all of its IOMAD child companies, parents first.
     *
     * @param int $companyid
     * @return int[]
     */
    public static function with_descendants(int $companyid): array {
        global $DB;
        $companies = [$companyid];
        for ($i = 0; $i < count($companies); $i++) {
            foreach ($DB->get_fieldset_select('local_iomad_companies', 'id', 'parentid = ?', [$companies[$i]]) as $child) {
                if (!in_array((int) $child, $companies, true)) {
                    $companies[] = (int) $child;
                }
            }
        }
        return $companies;
    }

    /**
     * The company owning a course category: the nearest company whose course category is the category or a parent of it.
     *
     * @param int $categoryid
     * @return int|null Null when no company, or more than one, owns it.
     */
    public static function for_category(int $categoryid): ?int {
        global $DB;
        $path = $DB->get_field('course_categories', 'path', ['id' => $categoryid]);
        if ($path === false) {
            return null;
        }
        foreach (array_reverse(array_filter(explode('/', $path))) as $id) {
            $companyids = $DB->get_fieldset_select('local_iomad_companies', 'id', 'coursecategoryid = ?', [(int) $id]);
            if ($companyids) {
                return count($companyids) === 1 ? (int) reset($companyids) : null;
            }
        }
        return null;
    }

    /**
     * The company an AI request belongs to.
     *
     * In a course, the course's company; elsewhere in a course category, the company owning the category; in a company
     * context, that company; otherwise (user and system contexts) the requesting user's only company.
     *
     * @param int $contextid
     * @param int $userid
     * @return int|null Null when no single company can be determined.
     */
    public static function for_context(int $contextid, int $userid): ?int {
        $context = \context::instance_by_id($contextid, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        $coursecontext = $context->get_course_context(false);
        if ($coursecontext && $coursecontext->instanceid != SITEID) {
            try {
                return self::for_course((int) $coursecontext->instanceid);
            } catch (moodle_exception $e) {
                return null;
            }
        }
        foreach ($context->get_parent_contexts(true) as $parent) {
            if ($parent->contextlevel == CONTEXT_COURSECAT) {
                return self::for_category((int) $parent->instanceid);
            }
            if ($parent instanceof \local_iomad\custom_context\context_company) {
                return self::exists((int) $parent->instanceid) ? (int) $parent->instanceid : null;
            }
        }
        $companies = self::for_user($userid);
        return count($companies) === 1 ? reset($companies) : null;
    }
}
