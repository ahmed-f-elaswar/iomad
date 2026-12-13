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
     * The company an AI request belongs to: the company of its course, or the requesting user's only company.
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
        $companies = self::for_user($userid);
        return count($companies) === 1 ? reset($companies) : null;
    }
}
