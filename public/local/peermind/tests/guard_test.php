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
 * Organization guard, break-glass sessions and the course web-service filter.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\guard
 * @covers     \local_peermind\breakglass
 * @covers     \local_peermind\webservice_filter
 */
final class guard_test extends \advanced_testcase {
    use test\helper_trait;

    /** @var int */
    private int $companya;
    /** @var int */
    private int $companyb;
    /** @var \stdClass */
    private \stdClass $coursea;
    /** @var \stdClass */
    private \stdClass $courseb;
    /** @var \stdClass */
    private \stdClass $usera;
    /** @var \stdClass */
    private \stdClass $userb;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->companya = $this->create_test_company();
        $this->companyb = $this->create_test_company();
        $this->coursea = $this->getDataGenerator()->create_course();
        $this->courseb = $this->getDataGenerator()->create_course();
        $this->add_company_course($this->companya, (int) $this->coursea->id);
        $this->add_company_course($this->companyb, (int) $this->courseb->id);
        $this->usera = $this->getDataGenerator()->create_user();
        $this->userb = $this->getDataGenerator()->create_user();
        $this->add_company_user($this->companya, (int) $this->usera->id);
        $this->add_company_user($this->companyb, (int) $this->userb->id);
        $_GET = [];
    }

    #[\Override]
    protected function tearDown(): void {
        $_GET = [];
        parent::tearDown();
    }

    /**
     * Whether the guard refuses.
     *
     * @param mixed $course
     * @param string $script
     * @return bool
     */
    private function refused($course, string $script): bool {
        try {
            guard::check($course, null, $script);
            return false;
        } catch (\moodle_exception $e) {
            return true;
        }
    }

    /**
     * The guard's error code for a page request with the given parameters, or null when it allows the request.
     *
     * @param string $script
     * @param array $params Request parameters.
     * @return string|null
     */
    private function refusal(string $script, array $params): ?string {
        $_GET = $params;
        try {
            guard::check(null, null, $script);
            return null;
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        } finally {
            $_GET = [];
        }
    }

    public function test_site_admin_is_refused_in_organizations_without_breakglass(): void {
        $this->setAdminUser();
        $sink = $this->redirectEvents();
        $this->assertTrue($this->refused($this->coursea, '/course/view.php'));
        $this->assertTrue($this->refused((int) $this->courseb->id, '/mod/quiz/view.php'));
        $this->assertTrue($this->refused(null, '/blocks/iomad_company_admin/editusers.php'));
        $this->assertTrue($this->refused(null, '/local/report_completion/index.php'));
        $this->assertTrue($this->refused(null, '/local/peermind/companyai.php'));
        $_GET['user'] = $this->usera->id;
        $this->assertTrue($this->refused(SITEID, '/course/loginas.php'));
        $_GET = [];
        $refusals = array_filter($sink->get_events(), fn($e) => $e instanceof event\siteadmin_access_refused);
        $this->assertCount(6, $refusals);

        // Outside organizations the site administrator is not restricted.
        $other = $this->getDataGenerator()->create_course();
        $this->assertFalse($this->refused($other, '/course/view.php'));
        $this->assertFalse($this->refused(null, '/admin/settings.php'));
    }

    public function test_breakglass_session_opens_only_its_own_organization(): void {
        global $SESSION;
        $this->setAdminUser();
        $session = breakglass::open(get_admin()->id, $this->companya, 'Investigating support ticket 42', 30);

        $sink = $this->redirectEvents();
        $this->assertFalse($this->refused($this->coursea, '/course/view.php'));
        $this->assertTrue($this->refused($this->courseb, '/course/view.php'));
        $this->assertFalse($this->refused(null, '/blocks/iomad_company_admin/index.php'));
        $this->assertEquals($this->companya, $SESSION->currenteditingcompany);
        $_GET['company'] = $this->companyb;
        $this->assertTrue($this->refused(null, '/blocks/iomad_company_admin/index.php'));
        $_GET = ['user' => $this->usera->id];
        $this->assertFalse($this->refused(SITEID, '/course/loginas.php'));
        $_GET = ['user' => $this->userb->id];
        $this->assertTrue($this->refused(SITEID, '/course/loginas.php'));
        $accesses = array_filter($sink->get_events(), fn($e) => $e instanceof event\siteadmin_breakglass_access);
        $this->assertCount(3, $accesses);
        $this->assertEquals($session->id, reset($accesses)->other['sessionid']);
    }

    public function test_breakglass_sessions_expire_and_close_automatically(): void {
        global $DB;
        $clock = $this->mock_clock_with_frozen(1_800_000_000);
        $this->setAdminUser();
        $session = breakglass::open(get_admin()->id, $this->companya, 'Investigating support ticket 42', 10);
        $this->assertFalse($this->refused($this->coursea, '/course/view.php'));

        $clock->bump(10 * MINSECS);
        $this->assertTrue($this->refused($this->coursea, '/course/view.php'), 'Expired sessions grant nothing');
        $sink = $this->redirectEvents();
        $this->assertSame(1, breakglass::close_expired());
        $this->assertSame('expired', $DB->get_field('local_peermind_breakglass', 'closedreason', ['id' => $session->id]));
        $this->assertInstanceOf(event\breakglass_closed::class, $sink->get_events()[0]);
    }

    public function test_breakglass_open_validation(): void {
        $this->setAdminUser();
        $admin = get_admin();
        $cases = [
            [(int) $this->usera->id, $this->companya, 'Investigating support ticket 42', 30, 'breakglassnotadmin'],
            [(int) $admin->id, 999999, 'Investigating support ticket 42', 30, 'unknowncompany'],
            [(int) $admin->id, $this->companya, 'short', 30, 'breakglassreasonrequired'],
            [(int) $admin->id, $this->companya, 'Investigating support ticket 42', 121, 'breakglassduration'],
        ];
        foreach ($cases as [$userid, $companyid, $reason, $minutes, $errorcode]) {
            try {
                breakglass::open($userid, $companyid, $reason, $minutes);
                $this->fail("Expected {$errorcode}");
            } catch (\moodle_exception $e) {
                $this->assertSame($errorcode, $e->errorcode);
            }
        }
        breakglass::open((int) $admin->id, $this->companya, 'Investigating support ticket 42', 30);
        $this->expectExceptionMessage(get_string('breakglassalreadyopen', 'local_peermind'));
        breakglass::open((int) $admin->id, $this->companyb, 'Investigating support ticket 43', 30);
    }

    public function test_disabled_guard_allows_site_admin_and_the_change_is_logged(): void {
        $this->setAdminUser();
        set_config('guardenabled', 0, 'local_peermind');
        $this->assertFalse($this->refused($this->coursea, '/course/view.php'));

        $sink = $this->redirectEvents();
        add_to_config_log('guardenabled', '1', '0', 'local_peermind');
        $logevent = $sink->get_events()[0];
        $sink->clear();
        observer::config_changed($logevent);
        $alerts = array_filter($sink->get_events(), fn($e) => $e instanceof event\guard_setting_changed);
        $this->assertCount(1, $alerts);
        $this->assertSame('0', reset($alerts)->other['value']);
    }

    public function test_company_users_cannot_open_reports_for_another_companys_course(): void {
        $this->setUser($this->usera);
        $_GET['courseid'] = $this->courseb->id;
        try {
            guard::check(null, null, '/local/report_completion/index.php');
            $this->fail('Expected refusal');
        } catch (\moodle_exception $e) {
            $this->assertSame('coursenotinyourcompany', $e->errorcode);
        }
        $_GET['courseid'] = $this->coursea->id;
        guard::check(null, null, '/local/report_completion/index.php');
        // Course pages for ordinary users stay under core/IOMAD enrolment checks; the guard leaves them alone.
        guard::check($this->courseb, null, '/course/view.php');
    }

    /**
     * Make a user an IOMAD company manager of a company through IOMAD's own assignment.
     *
     * @param int $companyid
     * @param \stdClass $user
     */
    private function make_company_manager(int $companyid, \stdClass $user): void {
        $this->assertTrue((new \local_iomad\company($companyid))->assign_user_to_company((int) $user->id, 0, 1));
    }

    public function test_company_users_cannot_use_reports_or_certificate_downloads_of_another_company(): void {
        $this->redirectEmails();
        $this->setAdminUser();
        $managera = $this->getDataGenerator()->create_user();
        $this->make_company_manager($this->companya, $managera);
        // Also an ordinary member of company B, as a person in two organizations can be.
        $this->add_company_user($this->companyb, (int) $managera->id);
        $departmenta = (int) \local_iomad\company::get_company_parentnode($this->companya)->id;
        $departmentb = (int) \local_iomad\company::get_company_parentnode($this->companyb)->id;
        $completion = '/local/report_completion/index.php';
        $certificates = ['action' => 'downloadcerts', 'sesskey' => sesskey()];

        $this->setUser($managera);
        foreach ([
            ['companyid' => $this->companyb],
            ['companyid' => $this->companyb, 'deptid' => $departmentb, 'courseid' => SITEID],
            ['companyid' => $this->companya, 'deptid' => $departmentb],
            ['deptid' => $departmentb],
            ['departmentid' => $departmentb],
            ['deptid' => $departmenta + $departmentb + 1000],
            ['companyid' => -$this->companya],
            ['companyid' => $this->companya + $this->companyb + 1000],
            $certificates + ['companyid' => $this->companyb],
            $certificates + ['companyid' => $this->companyb, 'certusers' => $this->userb->id],
        ] as $params) {
            $this->assertSame('reportnotallowed', $this->refusal($completion, $params), json_encode($params));
        }
        $this->assertSame('reportnotallowed', $this->refusal('/local/report_users/index.php',
            ['companyid' => $this->companyb]));
        foreach ([
            [],
            ['companyid' => 0],
            ['companyid' => $this->companya],
            ['companyid' => $this->companya, 'deptid' => $departmenta, 'courseid' => SITEID],
            ['departmentid' => $departmenta],
            $certificates + ['companyid' => $this->companya],
            // Their own certificates in the company where they are an ordinary member.
            $certificates + ['companyid' => $this->companyb, 'certusers' => $managera->id],
        ] as $params) {
            $this->assertNull($this->refusal($completion, $params), json_encode($params));
        }
        $this->assertNull($this->refusal('/local/report_users/index.php', ['companyid' => $this->companya]));

        // An ordinary member holds no report capability in their own company, only the download of their own certificates.
        $this->setUser($this->usera);
        $this->assertSame('coursenotinyourcompany', $this->refusal($completion,
            ['companyid' => $this->companya, 'courseid' => $this->courseb->id]));
        $this->assertSame('reportnotallowed', $this->refusal($completion, ['companyid' => $this->companya]));
        $this->assertSame('reportnotallowed', $this->refusal($completion, $certificates + ['companyid' => $this->companya]));
        $this->assertNull($this->refusal($completion,
            $certificates + ['companyid' => $this->companya, 'certusers' => $this->usera->id]));
        $this->assertSame('reportnotallowed', $this->refusal($completion,
            $certificates + ['companyid' => $this->companyb, 'certusers' => $this->usera->id]));
        $this->assertNull($this->refusal($completion, $certificates + ['certusers' => $this->usera->id]));

        // A user in no company names no company of their own.
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('reportnotallowed', $this->refusal($completion, ['companyid' => $this->companya]));
        $this->assertNull($this->refusal($completion, []));
    }

    public function test_parent_company_managers_keep_reports_of_child_companies_but_not_the_reverse(): void {
        $this->redirectEmails();
        $this->setAdminUser();
        $parentmanager = $this->getDataGenerator()->create_user();
        $childmanager = $this->getDataGenerator()->create_user();
        $this->make_company_manager($this->companya, $parentmanager);
        // A child company created under a company with a manager makes that manager a member (IOMAD's inheritance).
        $child = (int) $this->getDataGenerator()->get_plugin_generator('local_iomad')
            ->create_company(['parentid' => $this->companya])->id;
        $this->make_company_manager($child, $childmanager);
        $this->assertTrue(company::is_member((int) $parentmanager->id, $child));
        $this->assertFalse(company::is_member((int) $childmanager->id, $this->companya));
        $parentdepartment = (int) \local_iomad\company::get_company_parentnode($this->companya)->id;
        $childdepartment = (int) \local_iomad\company::get_company_parentnode($child)->id;
        $completion = '/local/report_completion/index.php';
        $certificates = ['action' => 'downloadcerts', 'sesskey' => sesskey()];

        $this->setUser($parentmanager);
        foreach ([
            ['companyid' => $child],
            ['companyid' => $child, 'deptid' => $childdepartment, 'courseid' => SITEID],
            ['companyid' => $this->companya, 'deptid' => $childdepartment],
            ['companyid' => $this->companya, 'deptid' => $parentdepartment],
            $certificates + ['companyid' => $child],
        ] as $params) {
            $this->assertNull($this->refusal($completion, $params), json_encode($params));
        }
        $this->assertSame('reportnotallowed', $this->refusal($completion, ['companyid' => $this->companyb]));

        $this->setUser($childmanager);
        $this->assertNull($this->refusal($completion, ['companyid' => $child, 'deptid' => $childdepartment]));
        foreach ([
            ['companyid' => $this->companya],
            ['companyid' => $this->companya, 'deptid' => $parentdepartment, 'courseid' => SITEID],
            ['companyid' => $child, 'deptid' => $parentdepartment],
            $certificates + ['companyid' => $this->companya],
        ] as $params) {
            $this->assertSame('reportnotallowed', $this->refusal($completion, $params), json_encode($params));
        }
    }

    public function test_course_web_service_lists_only_own_company_courses(): void {
        $this->setUser($this->usera);
        $info = \core_external\external_api::external_function_info('core_course_get_courses_by_field');
        $result = webservice_filter::execute($info, ['', '']);
        $ids = array_map(fn($c) => (int) $c['id'], $result['courses']);
        $this->assertContains((int) $this->coursea->id, $ids);
        $this->assertNotContains((int) $this->courseb->id, $ids);

        // Other functions, and callers in no company, are not touched.
        $this->assertFalse(webservice_filter::execute(
            \core_external\external_api::external_function_info('core_webservice_get_site_info'), []));
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(webservice_filter::execute($info, ['', '']));
    }
}
