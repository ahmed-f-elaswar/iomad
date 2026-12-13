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

namespace local_peermind\test;

use GuzzleHttp\Psr7\Response;

/**
 * Test fixtures shared by local_peermind and aiprovider_peermind tests.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait helper_trait {
    /**
     * Configure the Peer Mind and Nextcloud connection.
     */
    protected function configure_peermind(): void {
        set_config('peermindapiorigin', 'https://peermind.example', 'local_peermind');
        set_config('peermindcredential', 'plugin-read-credential', 'local_peermind');
        set_config('nextcloudorigin', 'https://cloud.example', 'local_peermind');
    }

    /**
     * Create an IOMAD company.
     *
     * @return int
     */
    protected function create_test_company(): int {
        return (int) $this->getDataGenerator()->get_plugin_generator('local_iomad')->create_company()->id;
    }

    /**
     * Add a user to a company.
     *
     * @param int $companyid
     * @param int $userid
     */
    protected function add_company_user(int $companyid, int $userid): void {
        global $DB;
        $DB->insert_record('local_iomad_company_users', (object) [
            'companyid' => $companyid, 'userid' => $userid, 'managertype' => 0, 'departmentid' => 0,
            'suspended' => 0, 'educator' => 0, 'lastused' => time(),
        ]);
    }

    /**
     * Assign a course to a company.
     *
     * @param int $companyid
     * @param int $courseid
     */
    protected function add_company_course(int $companyid, int $courseid): void {
        global $DB;
        $DB->insert_record('local_iomad_company_courses', (object) [
            'companyid' => $companyid, 'courseid' => $courseid, 'departmentid' => 0,
        ]);
    }

    /**
     * A contract approval.
     *
     * @param int|null $percent
     * @param int|null $seconds
     * @param string|null $from
     * @param string|null $until
     * @return array
     */
    protected function approval(?int $percent, ?int $seconds, ?string $from = null, ?string $until = null): array {
        static $n = 0;
        $n++;
        return [
            'approvalId' => sprintf('00000000-0000-4000-8000-%012d', $n),
            'version' => 1,
            'extraTimePercent' => $percent,
            'deadlineExtensionSeconds' => $seconds,
            'validFrom' => $from,
            'validUntil' => $until,
        ];
    }

    /**
     * A 200 accommodations response.
     *
     * @param int $userid
     * @param int $companyid
     * @param array $approvals
     * @return Response
     */
    protected function accommodations_response(int $userid, int $companyid, array $approvals): Response {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'iomadUserId' => $userid,
            'iomadCompanyId' => $companyid,
            'approvals' => $approvals,
        ]));
    }

    /**
     * A 200 ai-limits response (contract section 4a).
     *
     * @param int $companyid
     * @param int|null $parentid
     * @return Response
     */
    protected function ai_limits_response(int $companyid, ?int $parentid = null): Response {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'iomadCompanyId' => $companyid,
            'parentIomadCompanyId' => $parentid,
            'parentLimits' => null,
        ]));
    }
}
