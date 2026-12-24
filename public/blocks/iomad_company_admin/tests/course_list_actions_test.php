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
use block_iomad_company_admin\tables\iomad_courses_table;
use local_iomad\company;
use local_iomad\custom_context\context_company;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * The company course list offers each course action for its own capability.
 *
 * The copy, delete and delegation actions were shown only to holders of the course visibility capabilities, so a
 * holder of deletecourses alone was offered no deletion, and the actions' div was left unclosed.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(iomad_courses_table::class)]
final class course_list_actions_test extends advanced_testcase {

    /** @var stdClass the company's manager, holding deletecourses in the company */
    private stdClass $manager;

    protected function setUp(): void {
        global $DB, $company, $companycontext, $params;
        parent::setUp();
        $this->resetAfterTest();

        // IOMAD's own role definition, which gives company managers no course list capability, plus deletion.
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST);
        reset_role_capabilities($roleid);
        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $company = $iomad->create_company(['name' => 'Course List Company', 'shortname' => 'course_list']);
        $companycontext = context_company::instance((int) $company->id);
        assign_capability('block/iomad_company_admin:deletecourses', CAP_ALLOW, $roleid, $companycontext->id);
        $this->manager = $this->getDataGenerator()->create_user();
        $this->assertTrue($company->assign_user_to_company((int) $this->manager->id, 0, 1));
        $params = [];
    }

    /**
     * Renders the actions cell of a company course, as the list does for the signed-in manager.
     *
     * @param int $shared 0 unshared, 1 open shared
     * @param bool $editing whether the list is in editing mode
     * @return string
     */
    private function actions(int $shared, bool $editing): string {
        global $DB, $USER, $company;
        $category = (int) $DB->get_field('local_iomad_companies', 'coursecategoryid', ['id' => $company->id], MUST_EXIST);
        $course = $this->getDataGenerator()->create_course(['category' => $category]);
        $this->assertTrue($company->add_course($course));
        $DB->set_field('local_iomad_courses', 'shared', $shared, ['courseid' => $course->id]);
        $this->setUser($this->manager);
        $USER->editing = $editing ? 1 : 0;
        $table = new iomad_courses_table('course_list_actions_test');
        return $table->col_actions((object) ['courseid' => $course->id, 'coursename' => $course->fullname,
            'licensed' => 0, 'shared' => $shared, 'visible' => 1]);
    }

    public function test_a_course_deleter_is_offered_deletion_of_unshared_courses_only(): void {
        $html = $this->actions(0, true);
        $this->assertStringContainsString('data-action="show-deletecourseform"', $html);
        foreach (['hideid=', 'showid=', 'show-copycourseform', 'delegateid='] as $action) {
            $this->assertStringNotContainsString($action, $html);
        }
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));

        $html = $this->actions(1, true);
        $this->assertStringNotContainsString('show-deletecourseform', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }

    public function test_no_action_is_offered_outside_editing_mode(): void {
        $this->assertSame('', $this->actions(0, false));
    }
}
