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

namespace block_iomad_company_admin;

use advanced_testcase;
use block_iomad_company_admin\forms\group_edit_form;
use core\exception\moodle_exception;
use core_form\external\dynamic_form;
use local_iomad\company;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Company course groups stay within the courses that belong to or are shared with the company.
 *
 * The group form and company::create_company_course_group() took the course and group IDs as sent.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(group_edit_form::class)]
#[CoversClass(company::class)]
final class company_course_group_scope_test extends advanced_testcase {

    /** @var company */
    private company $companya;

    /** @var company */
    private company $companyb;

    /** @var stdClass a course of company A */
    private stdClass $coursea;

    /** @var stdClass a course of company B */
    private stdClass $courseb;

    /** @var stdClass the manager of company B */
    private stdClass $managerb;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        // The role definition as IOMAD's own role reset leaves it, with block/iomad_company_admin:edit_groups.
        reset_role_capabilities((int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST));

        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $this->companya = $iomad->create_company(['name' => 'Group Company A', 'shortname' => 'group_a']);
        $this->companyb = $iomad->create_company(['name' => 'Group Company B', 'shortname' => 'group_b']);
        $this->coursea = $this->company_course($this->companya, 'A');
        $this->courseb = $this->company_course($this->companyb, 'B');
        $this->managerb = $this->getDataGenerator()->create_user(['username' => 'groupmanagerb']);
        $this->assertTrue($this->companyb->assign_user_to_company((int) $this->managerb->id, 0, 1));
    }

    /**
     * Creates a course in the company's category and assigns it to the company.
     *
     * @param company $company
     * @param string $label
     * @param int $shared 0 unshared, 1 open shared, 2 closed shared
     * @return stdClass
     */
    private function company_course(company $company, string $label, int $shared = 0): stdClass {
        global $DB;
        $category = (int) $DB->get_field('local_iomad_companies', 'coursecategoryid', ['id' => $company->id], MUST_EXIST);
        $course = $this->getDataGenerator()->create_course(['category' => $category, 'shortname' => "group-{$label}",
            'fullname' => "Group course {$label}", 'groupmode' => SEPARATEGROUPS]);
        $this->assertTrue($company->add_course($course));
        $DB->set_field('local_iomad_courses', 'shared', $shared, ['courseid' => $course->id]);
        return $course;
    }

    /**
     * Submits the group form as its AJAX endpoint does.
     *
     * @param array $data
     * @return array
     */
    private function submit(array $data): array {
        $data = group_edit_form::mock_ajax_submit($data);
        return dynamic_form::execute(group_edit_form::class, http_build_query($data, '', '&'));
    }

    /**
     * Expects a moodle_exception with the given error code.
     *
     * @param callable $call
     * @param string $errorcode
     * @return void
     */
    private function assert_refused(callable $call, string $errorcode): void {
        try {
            $call();
        } catch (moodle_exception $exception) {
            $this->assertSame($errorcode, $exception->errorcode);
            return;
        }
        $this->fail("Expected a refusal with {$errorcode}.");
    }

    public function test_course_available_to_company(): void {
        global $DB;
        $this->assertTrue(company::course_available_to_company((int) $this->companyb->id, (int) $this->courseb->id));
        $this->assertFalse(company::course_available_to_company((int) $this->companyb->id, (int) $this->coursea->id));

        $open = $this->company_course($this->companya, 'open', 1);
        $this->assertTrue(company::course_available_to_company((int) $this->companyb->id, (int) $open->id));

        $closed = $this->company_course($this->companya, 'closed', 2);
        $this->assertFalse(company::course_available_to_company((int) $this->companyb->id, (int) $closed->id));
        $DB->insert_record('local_iomad_company_shared_courses', ['companyid' => $this->companyb->id,
            'courseid' => $closed->id]);
        $this->assertTrue(company::course_available_to_company((int) $this->companyb->id, (int) $closed->id));
    }

    public function test_group_form_stays_within_the_companys_courses(): void {
        global $DB;
        $this->setAdminUser();
        $groupa = company::create_company_course_group((int) $this->companya->id, (int) $this->coursea->id);
        $description = $DB->get_field('groups', 'description', ['id' => $groupa]);
        $groupsincoursea = $DB->count_records('groups', ['courseid' => $this->coursea->id]);
        $this->setUser($this->managerb);

        // A new group in another company's course.
        $this->assert_refused(fn() => $this->submit(['companyid' => $this->companyb->id,
            'selectedcourse' => $this->coursea->id, 'description' => 'Placed by B']), 'invalidcourseid');
        // Another company's group, sent with its own course or with company B's course.
        foreach ([$this->coursea, $this->courseb] as $course) {
            $this->assert_refused(fn() => $this->submit(['companyid' => $this->companyb->id,
                'selectedcourse' => $course->id, 'groupid' => $groupa, 'description' => 'Rewritten by B']),
                'invalidgroupid');
        }
        $this->assertSame($groupsincoursea, $DB->count_records('groups', ['courseid' => $this->coursea->id]));
        $this->assertSame($description, $DB->get_field('groups', 'description', ['id' => $groupa]));
        $this->assertFalse($DB->record_exists('local_iomad_company_course_groups', ['companyid' => $this->companyb->id,
            'courseid' => $this->coursea->id]));
    }

    public function test_group_form_creates_and_renames_the_companys_groups(): void {
        global $DB;
        $open = $this->company_course($this->companya, 'open', 1);
        $this->setUser($this->managerb);

        // Company B's own course and an open shared course take company B's groups.
        foreach ([$this->courseb, $open] as $course) {
            $result = $this->submit(['companyid' => $this->companyb->id, 'selectedcourse' => $course->id,
                'description' => 'Own group']);
            $this->assertTrue($result['submitted']);
            $groupid = (int) $DB->get_field('local_iomad_company_course_groups', 'groupid',
                ['companyid' => $this->companyb->id, 'courseid' => $course->id], MUST_EXIST);
            $this->assertSame((int) $course->id, (int) $DB->get_field('groups', 'courseid', ['id' => $groupid]));
        }
        $groupb = (int) $DB->get_field('local_iomad_company_course_groups', 'groupid',
            ['companyid' => $this->companyb->id, 'courseid' => $this->courseb->id], MUST_EXIST);
        $result = $this->submit(['companyid' => $this->companyb->id, 'selectedcourse' => $this->courseb->id,
            'groupid' => $groupb, 'description' => 'Renamed']);
        $this->assertTrue($result['submitted']);
        $this->assertSame('Renamed', $DB->get_field('groups', 'description', ['id' => $groupb]));
    }

    public function test_removing_a_closed_shared_course_still_works(): void {
        global $DB;
        // Course removal creates the company's default group internally, without form data, after the course
        // has already been taken from the company.
        $closed = $this->company_course($this->companya, 'closed', 2);
        $DB->insert_record('local_iomad_company_shared_courses', ['companyid' => $this->companyb->id,
            'courseid' => $closed->id]);
        $this->assertTrue($this->companyb->add_course($closed));
        // Adding the course to a second company enrols company B's manager; local_peermind reports a course that
        // belongs to more than one organization.
        $messages = $this->getDebuggingMessages();
        $this->assertNotEmpty($messages);
        foreach ($messages as $message) {
            $this->assertSame("local_peermind: Course {$closed->id} belongs to more than one organization.",
                $message->message);
        }
        $this->resetDebugging();
        $this->setAdminUser();

        $this->assertTrue(company::remove_course($closed, (int) $this->companyb->id));
        $this->assertFalse($DB->record_exists('local_iomad_company_courses', ['companyid' => $this->companyb->id,
            'courseid' => $closed->id]));
        $this->assertTrue($DB->record_exists('local_iomad_company_courses', ['companyid' => $this->companya->id,
            'courseid' => $closed->id]));
    }
}
