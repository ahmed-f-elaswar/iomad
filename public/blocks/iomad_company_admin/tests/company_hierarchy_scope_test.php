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
use block_iomad_company_admin\forms\company_delete_form;
use block_iomad_company_admin_external;
use core\exception\invalid_parameter_exception;
use core\exception\moodle_exception;
use core_form\external\dynamic_form;
use local_iomad\company;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use stdClass;

/**
 * A company keeps the parent company it was created with.
 *
 * The company edit form saved a parent sent in a hidden field or in the page's parentid parameter, the edit_companies
 * web service saved any parentid, and deleting a parent company moved its child companies to its own parent.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(company::class)]
#[CoversClass(company_delete_form::class)]
final class company_hierarchy_scope_test extends advanced_testcase {

    /** @var company the parent company */
    private company $parent;

    /** @var company a child company of the parent */
    private company $child;

    /** @var company an unrelated company */
    private company $other;

    /** @var stdClass the parent company's manager, inherited by the child company */
    private stdClass $parentmanager;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $this->parent = $iomad->create_company(['name' => 'Hierarchy Parent', 'shortname' => 'hierarchy_parent']);
        $this->other = $iomad->create_company(['name' => 'Hierarchy Other', 'shortname' => 'hierarchy_other']);
        $this->parentmanager = $this->getDataGenerator()->create_user(['username' => 'hierarchyparentmanager']);
        $this->assertTrue($this->parent->assign_user_to_company((int) $this->parentmanager->id, 0, 1));
        $this->child = $iomad->create_company(['name' => 'Hierarchy Child', 'shortname' => 'hierarchy_child',
            'parentid' => $this->parent->id]);
    }

    /**
     * The company record as the company edit form saves it.
     *
     * @param company $company
     * @param array $changes
     * @return stdClass
     */
    private function edit(company $company, array $changes): stdClass {
        global $DB;
        $record = $DB->get_record('local_iomad_companies', ['id' => $company->id], 'id, name, shortname, city, country',
            MUST_EXIST);
        foreach ($changes as $field => $value) {
            $record->$field = $value;
        }
        return $record;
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

    /**
     * Asserts the child's parent and that the parent's manager still manages the child.
     *
     * @return void
     */
    private function assert_hierarchy_kept(): void {
        global $DB;
        $this->assertSame((int) $this->parent->id,
            (int) $DB->get_field('local_iomad_companies', 'parentid', ['id' => $this->child->id]));
        $this->assertSame(0, (int) $DB->get_field('local_iomad_companies', 'parentid', ['id' => $this->other->id]));
        $this->assertTrue($DB->record_exists('local_iomad_company_users', ['companyid' => $this->child->id,
            'userid' => $this->parentmanager->id, 'managertype' => 1]));
    }

    public function test_saving_a_company_never_changes_its_parent(): void {
        global $DB;
        foreach ([[$this->child, $this->other->id], [$this->child, 0], [$this->other, $this->parent->id],
                [$this->parent, $this->child->id]] as [$company, $parentid]) {
            $this->assert_refused(fn() => company::create_company($this->edit($company, ['parentid' => $parentid,
                'name' => "{$company->get_name()} renamed"])), 'companyparentunchangeable');
        }
        $this->assert_hierarchy_kept();
        $this->assertSame('Hierarchy Child', $DB->get_field('local_iomad_companies', 'name', ['id' => $this->child->id]));

        // The same parent, or none sent, keeps the parent and its managers.
        company::create_company($this->edit($this->child, ['parentid' => $this->parent->id, 'name' => 'Child renamed']));
        company::create_company($this->edit($this->child, ['name' => 'Child renamed again']));
        $this->assertSame('Child renamed again', $DB->get_field('local_iomad_companies', 'name', ['id' => $this->child->id]));
        $this->assert_hierarchy_kept();
    }

    /**
     * The legacy externallib.php of block_iomad_company_admin may only be loaded in an isolated process.
     */
    #[RunInSeparateProcess]
    public function test_the_edit_companies_service_never_changes_a_parent(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/blocks/iomad_company_admin/externallib.php');
        foreach ([[$this->child, $this->other->id], [$this->child, 0], [$this->other, $this->child->id]] as [$company, $parentid]) {
            try {
                block_iomad_company_admin_external::edit_companies([['id' => $company->id, 'parentid' => $parentid]]);
                $this->fail('Expected the parent change to be refused.');
            } catch (invalid_parameter_exception $exception) {
                $this->assertSame(get_string('companyparentunchangeable', 'local_iomad'), $exception->debuginfo);
            }
        }
        $this->assert_hierarchy_kept();

        $this->assertTrue(block_iomad_company_admin_external::edit_companies([['id' => $this->child->id,
            'parentid' => $this->parent->id, 'name' => 'Child renamed by service']]));
        $this->assertSame('Child renamed by service',
            $DB->get_field('local_iomad_companies', 'name', ['id' => $this->child->id]));
        $this->assert_hierarchy_kept();
    }

    public function test_a_parent_company_is_deleted_only_after_its_children(): void {
        global $DB;
        $this->assert_refused(fn() => company::delete_company($this->parent->id), 'companydeletechildren');
        $form = company_delete_form::mock_ajax_submit(['companyid' => $this->parent->id, 'confirmdeleteparent' => 1,
            'confirmdeleteusers' => 1, 'confirmdeletedepartments' => 1, 'confirmdeletecourses' => 1,
            'confirmdeletereports' => 1, 'confirmdeletecertificates' => 1]);
        $this->assert_refused(fn() => dynamic_form::execute(company_delete_form::class, http_build_query($form, '', '&')),
            'companydeletechildren');
        $this->assertTrue($DB->record_exists('local_iomad_companies', ['id' => $this->parent->id]));
        $this->assertSame('Hierarchy Parent', $DB->get_field('local_iomad_companies', 'name', ['id' => $this->parent->id]));
        $this->assert_hierarchy_kept();

        company::delete_company($this->child->id);
        $this->assertFalse($DB->record_exists('local_iomad_companies', ['id' => $this->child->id]));
        company::delete_company($this->parent->id);
        $this->assertFalse($DB->record_exists('local_iomad_companies', ['id' => $this->parent->id]));
    }
}
