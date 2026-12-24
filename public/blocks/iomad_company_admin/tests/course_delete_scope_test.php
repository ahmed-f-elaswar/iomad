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
use block_iomad_company_admin\forms\course_delete_form;
use context_course;
use core\exception\moodle_exception;
use core_form\external\dynamic_form;
use local_iomad\company;
use local_iomad\custom_context\context_company;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * The course deletion form deletes only the selected company's own courses.
 *
 * company::delete_course() and company::remove_course() never check that the course belongs to the company, and
 * the form took the course ID as sent.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(course_delete_form::class)]
final class course_delete_scope_test extends advanced_testcase {

    /** @var company */
    private company $companya;

    /** @var company */
    private company $companyb;

    /** @var stdClass the manager of company B */
    private stdClass $managerb;

    /** @var int */
    private int $managerroleid;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        // The role definition as IOMAD's own role reset leaves it: no course deletion for company managers.
        $this->managerroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST);
        reset_role_capabilities($this->managerroleid);

        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $this->companya = $iomad->create_company(['name' => 'Delete Company A', 'shortname' => 'delete_a']);
        $this->companyb = $iomad->create_company(['name' => 'Delete Company B', 'shortname' => 'delete_b']);
        $this->managerb = $this->getDataGenerator()->create_user(['username' => 'deletemanagerb']);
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
        $course = $this->getDataGenerator()->create_course(['category' => $category, 'shortname' => "delete-{$label}",
            'fullname' => "Delete course {$label}"]);
        $this->assertTrue($company->add_course($course));
        $DB->set_field('local_iomad_courses', 'shared', $shared, ['courseid' => $course->id]);
        return $course;
    }

    /**
     * Submits the deletion form as its AJAX endpoint does.
     *
     * @param int $companyid
     * @param int $courseid
     * @return array
     */
    private function delete(int $companyid, int $courseid): array {
        $data = course_delete_form::mock_ajax_submit(['companyid' => $companyid, 'courseid' => $courseid]);
        return dynamic_form::execute(course_delete_form::class, http_build_query($data, '', '&'));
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

    public function test_deletion_needs_the_capability(): void {
        $courseb = $this->company_course($this->companyb, 'B');
        $this->setUser($this->managerb);
        $this->assert_refused(fn() => $this->delete((int) $this->companyb->id, (int) $courseb->id), 'nopermissions');
    }

    public function test_deletion_only_reaches_the_companys_own_unshared_courses(): void {
        global $DB;
        $coursea = $this->company_course($this->companya, 'A');
        $courseb = $this->company_course($this->companyb, 'B');
        $shared = $this->company_course($this->companyb, 'shared', 1);
        $both = $this->company_course($this->companyb, 'both');
        $this->assertTrue($this->companya->add_course($both));
        $studenta = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $studenta->id, (int) $coursea->id, 'student');
        // Company managers hold no deletion right by default; this one receives it in company B only.
        assign_capability('block/iomad_company_admin:deletecourses', CAP_ALLOW, $this->managerroleid,
            context_company::instance((int) $this->companyb->id)->id);
        $this->setUser($this->managerb);

        // Another company's course, a shared course and a course that another company also uses.
        foreach ([$coursea, $shared, $both] as $course) {
            $this->assert_refused(fn() => $this->delete((int) $this->companyb->id, (int) $course->id), 'invalidcourseid');
            $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        }
        $this->assertTrue($DB->record_exists('local_iomad_company_courses', ['companyid' => $this->companya->id,
            'courseid' => $coursea->id]));
        $this->assertTrue(is_enrolled(context_course::instance((int) $coursea->id), $studenta));

        // Company B's own unshared course is deleted.
        $result = $this->delete((int) $this->companyb->id, (int) $courseb->id);
        $this->assertTrue($result['submitted']);
        $this->assertFalse($DB->record_exists('course', ['id' => $courseb->id]));
        $this->assertFalse($DB->record_exists('local_iomad_company_courses', ['courseid' => $courseb->id]));
    }

    public function test_the_confirmation_names_the_course(): void {
        global $DB;
        $courseb = $this->company_course($this->companyb, 'named');
        assign_capability('block/iomad_company_admin:deletecourses', CAP_ALLOW, $this->managerroleid,
            context_company::instance((int) $this->companyb->id)->id);
        $this->setUser($this->managerb);

        // The modal loads the form without submitting it.
        $result = dynamic_form::execute(course_delete_form::class,
            http_build_query(['companyid' => $this->companyb->id, 'courseid' => $courseb->id], '', '&'));
        $this->assertFalse($result['submitted']);
        $this->assertStringContainsString('delete course Delete course named?', $result['html']);
        $this->assertTrue($DB->record_exists('course', ['id' => $courseb->id]));
    }
}
