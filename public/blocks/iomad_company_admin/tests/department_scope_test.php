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
use core\exception\moodle_exception;
use local_iomad\company;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Departments are changed, and given a parent, only within their own company.
 *
 * The department page passed the department and parent IDs from the request to company::create_department(), which
 * rewrote any department as one of the selected company's, with the new name and parent.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(company::class)]
final class department_scope_test extends advanced_testcase {

    public function test_departments_stay_in_their_company(): void {
        global $DB;
        $this->resetAfterTest();
        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $companya = $iomad->create_company(['name' => 'Department Company A', 'shortname' => 'department_a']);
        $companyb = $iomad->create_company(['name' => 'Department Company B', 'shortname' => 'department_b']);
        $child = $iomad->create_company(['name' => 'Department Child A', 'shortname' => 'department_child_a',
            'parentid' => $companya->id]);
        $tops = [];
        foreach (['A' => $companya, 'B' => $companyb, 'child' => $child] as $label => $company) {
            $tops[$label] = (int) company::get_company_parentnode((int) $company->id)->id;
        }
        $departmenta = (int) company::create_department(null, (int) $companya->id, 'Sales A', 'sales_a', $tops['A'], true);
        $departmentchild = (int) company::create_department(null, (int) $child->id, 'Sales child', 'sales_child',
            $tops['child'], true);
        $before = $DB->get_records('local_iomad_company_departments', null, 'id');

        foreach ([
            fn() => company::create_department($departmenta, (int) $companyb->id, 'Taken', 'taken', $tops['B']),
            fn() => company::create_department($departmenta, (int) $companyb->id, 'Taken', 'taken', $tops['A']),
            fn() => company::create_department(0, (int) $companyb->id, 'Placed', 'placed', $departmenta),
            fn() => company::create_department($departmentchild, (int) $companya->id, 'Taken by parent', 'taken', $tops['A']),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected a department of another company to be refused.');
            } catch (moodle_exception $exception) {
                $this->assertSame('invaliddepartment', $exception->errorcode);
            }
        }
        $this->assertEquals($before, $DB->get_records('local_iomad_company_departments', null, 'id'));

        $this->assertTrue(company::create_department($departmenta, (int) $companya->id, 'Sales A renamed', 'sales_a',
            $tops['A']));
        $this->assertSame('Sales A renamed', $DB->get_field('local_iomad_company_departments', 'name', ['id' => $departmenta]));
        $this->assertSame((int) $companya->id,
            (int) $DB->get_field('local_iomad_company_departments', 'companyid', ['id' => $departmenta]));
    }
}
