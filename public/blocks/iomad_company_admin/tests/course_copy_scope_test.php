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
use block_iomad_company_admin\forms\course_copy_form;
use context_system;
use core\exception\moodle_exception;
use core_form\external\dynamic_form;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Course copies need block/iomad_company_admin:createcourse in the system context.
 *
 * The copy form took the source course, the target category and the company-created flag as sent and, for a
 * company-level holder of createcourse, assigned the site manager role in the source course during the copy.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(course_copy_form::class)]
final class course_copy_scope_test extends advanced_testcase {

    public function test_company_level_course_creators_copy_no_course(): void {
        global $DB;
        $this->resetAfterTest();
        $managerroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST);
        reset_role_capabilities($managerroleid);
        // As a site configuration letting company managers create courses in their own company does.
        assign_capability('block/iomad_company_admin:createcourse', CAP_ALLOW, $managerroleid,
            context_system::instance()->id);

        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $companya = $iomad->create_company(['name' => 'Copy Company A', 'shortname' => 'copy_a']);
        $companyb = $iomad->create_company(['name' => 'Copy Company B', 'shortname' => 'copy_b']);
        $courses = [];
        foreach (['A' => $companya, 'B' => $companyb] as $label => $company) {
            $category = (int) $DB->get_field('local_iomad_companies', 'coursecategoryid', ['id' => $company->id]);
            $courses[$label] = $this->getDataGenerator()->create_course(['category' => $category,
                'shortname' => "copy-{$label}"]);
            $this->assertTrue($company->add_course($courses[$label], 0, true));
        }
        $managerb = $this->getDataGenerator()->create_user();
        $this->assertTrue($companyb->assign_user_to_company((int) $managerb->id, 0, 1));
        $categoryb = (int) $DB->get_field('local_iomad_companies', 'coursecategoryid', ['id' => $companyb->id]);
        $coursecount = $DB->count_records('course');
        $this->setUser($managerb);

        // Another company's course and company B's own company-created course.
        foreach ($courses as $course) {
            try {
                $data = course_copy_form::mock_ajax_submit(['companyid' => $companyb->id,
                    'courseid' => $course->id, 'companycreatedcourse' => 1, 'owncourse' => 1, 'category' => $categoryb,
                    'fullname' => 'Copied course', 'shortname' => 'copied-' . $course->id, 'visible' => 1, 'userdata' => 0]);
                dynamic_form::execute(course_copy_form::class, http_build_query($data, '', '&'));
                $this->fail('A company-level course creator copied a course.');
            } catch (moodle_exception $exception) {
                $this->assertSame('nopermissions', $exception->errorcode);
            }
        }
        $this->assertSame($coursecount, $DB->count_records('course'));
        $sitemanager = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        $this->assertFalse($DB->record_exists('role_assignments', ['roleid' => $sitemanager, 'userid' => $managerb->id]));

        // A site-level course creator still reaches the form.
        $this->setAdminUser();
        $form = new course_copy_form(null, null, 'post', '', [], true,
            ['companyid' => $companyb->id, 'courseid' => $courses['B']->id], true);
        $this->assertInstanceOf(course_copy_form::class, $form);
    }
}
