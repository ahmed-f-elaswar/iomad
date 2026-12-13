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

use local_peermind\event\siteadmin_access_refused;
use local_peermind\event\siteadmin_breakglass_access;
use moodle_exception;

/**
 * Organization guard, run from require_login() through the after_require_login callback.
 *
 * Site administrators bypass every capability check, so this refuses them inside organizations (company courses,
 * activities, course-context web services, company administration and reports, "log in as" for organization
 * users) unless a break-glass session for that organization is active. It also stops company users opening IOMAD
 * reports for another company's course. It cannot stop an administrator from disabling it; that is logged.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class guard {
    /** @var string[] Company administration and report pages (script path prefixes). */
    public const COMPANY_PAGE_PREFIXES = [
        '/blocks/iomad_company_admin/',
        '/blocks/iomad_reports/',
        '/blocks/iomad_commerce/',
        '/blocks/iomad_microlearning/',
        '/blocks/iomad_learningpath/',
        '/blocks/iomad_approve_access/',
        '/local/report_',
        '/local/iomad/',
        '/local/peermind/companyai.php',
    ];

    /**
     * Callback entry point.
     *
     * @param mixed $courseorid
     * @param mixed $cm
     * @param string|null $script Script path relative to wwwroot (defaults to $SCRIPT).
     */
    public static function check($courseorid, $cm, ?string $script = null): void {
        global $SCRIPT;
        if (during_initial_install()) {
            return;
        }
        $script = $script ?? (string) $SCRIPT;
        if (is_siteadmin()) {
            if (get_config('local_peermind', 'guardenabled')) {
                self::check_siteadmin(self::courseid($courseorid, $cm), $script);
            }
            return;
        }
        self::check_company_report($script);
    }

    /**
     * Refuse a site administrator inside an organization without a matching break-glass session.
     *
     * @param int $courseid
     * @param string $script
     */
    private static function check_siteadmin(int $courseid, string $script): void {
        global $SESSION, $USER;
        $required = [];
        $sidedoor = false;

        if ($courseid) {
            try {
                $companyid = company::for_course($courseid);
            } catch (moodle_exception $e) {
                self::refuse($script, 0);
            }
            if ($companyid) {
                $required[] = $companyid;
            }
        }
        if ($script === '/course/loginas.php') {
            $required = array_merge($required, company::for_user(optional_param('user', 0, PARAM_INT)));
        }
        foreach (self::COMPANY_PAGE_PREFIXES as $prefix) {
            if (str_starts_with($script, $prefix)) {
                $sidedoor = true;
                foreach (['company', 'companyid'] as $param) {
                    $requested = optional_param($param, 0, PARAM_INT);
                    if ($requested > 0) {
                        $required[] = $requested;
                    }
                }
                break;
            }
        }
        $required = array_values(array_unique($required));
        if (!$required && !$sidedoor) {
            return;
        }

        $session = breakglass::active_for_user((int) $USER->id);
        $sessioncompany = $session ? (int) $session->companyid : 0;
        if (!$session || array_diff($required, [$sessioncompany])) {
            self::refuse($script, (int) ($required[0] ?? ($SESSION->currenteditingcompany ?? 0)));
        }
        if ($sidedoor) {
            // IOMAD administration pages act on the session's selected company; pin it to the break-glass company.
            $SESSION->currenteditingcompany = $sessioncompany;
        }
        siteadmin_breakglass_access::create([
            'context' => \context_system::instance(),
            'other' => ['script' => $script, 'companyid' => $sessioncompany, 'sessionid' => (int) $session->id],
        ])->trigger();
    }

    /**
     * Stop company users from opening IOMAD reports for another company's course.
     *
     * @param string $script
     */
    private static function check_company_report(string $script): void {
        global $USER;
        if (!str_starts_with($script, '/local/report_') || empty($USER->id) || isguestuser()) {
            return;
        }
        $courseid = optional_param('courseid', 0, PARAM_INT);
        if (!$courseid) {
            return;
        }
        $companyid = company::for_course_safe($courseid);
        if ($companyid && !in_array($companyid, company::for_user((int) $USER->id), true)) {
            throw new moodle_exception('coursenotinyourcompany', 'local_peermind');
        }
    }

    /**
     * Log and refuse.
     *
     * @param string $script
     * @param int $companyid
     */
    private static function refuse(string $script, int $companyid): never {
        global $USER;
        audit::record('site_admin_refused', $companyid ?: null, (int) $USER->id, null, ['script' => $script]);
        siteadmin_access_refused::create([
            'context' => \context_system::instance(),
            'other' => ['script' => $script, 'companyid' => $companyid],
        ])->trigger();
        throw new moodle_exception('siteadminrefused', 'local_peermind');
    }

    /**
     * Course id from require_login() arguments.
     *
     * @param mixed $courseorid
     * @param mixed $cm
     * @return int
     */
    private static function courseid($courseorid, $cm): int {
        if (is_object($courseorid) && !empty($courseorid->id)) {
            return (int) $courseorid->id;
        }
        if (is_numeric($courseorid)) {
            return (int) $courseorid;
        }
        if (is_object($cm) && !empty($cm->course)) {
            return (int) $cm->course;
        }
        return 0;
    }
}
