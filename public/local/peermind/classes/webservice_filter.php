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

/**
 * Company filtering for web services that IOMAD does not filter by company: other companies' courses (ISO-03) and,
 * through {@see messaging_filter}, messaging (ISO-02).
 *
 * For the course list, runs the real function and removes courses owned by companies the caller does not belong to.
 * Courses owned by no company (IOMAD shared courses) are kept. Callers in no company (such as the Peer Mind service
 * account) and site administrators are not filtered.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class webservice_filter {
    /** @var string[] Functions whose result has a `courses` list to filter. */
    public const FILTERED_FUNCTIONS = ['core_course_get_courses_by_field'];

    /**
     * Execute and filter, or return false to let core run the function.
     *
     * @param \stdClass $info External function info.
     * @param array $params Validated parameters in order.
     * @return mixed
     */
    public static function execute(\stdClass $info, array $params): mixed {
        global $USER;
        if (in_array($info->name, messaging_filter::FUNCTIONS, true)) {
            return messaging_filter::execute($info, $params);
        }
        if (!in_array($info->name, self::FILTERED_FUNCTIONS, true) || empty($USER->id) || is_siteadmin()) {
            return false;
        }
        $companies = company::for_user((int) $USER->id);
        if (!$companies) {
            return false;
        }
        $result = call_user_func_array([$info->classname, $info->methodname], $params);
        $result['courses'] = array_values(array_filter($result['courses'] ?? [],
            static function ($course) use ($companies): bool {
                $courseid = (int) (is_array($course) ? $course['id'] : $course->id);
                try {
                    $owner = company::for_course($courseid);
                } catch (\moodle_exception $e) {
                    return false;
                }
                return $owner === null || in_array($owner, $companies, true);
            }));
        return $result;
    }
}
