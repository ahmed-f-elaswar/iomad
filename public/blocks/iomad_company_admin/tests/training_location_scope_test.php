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
use block_iomad_company_admin\external\delete_training_location;
use dml_missing_record_exception;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * A company manager deletes only the company's own training locations.
 *
 * delete_training_location checked the capability in the selected company and then deleted the location as sent.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(delete_training_location::class)]
final class training_location_scope_test extends advanced_testcase {

    public function test_another_companys_training_location_stays(): void {
        global $DB, $SESSION;
        $this->resetAfterTest();
        // IOMAD's own company-manager role, which allows block/iomad_company_admin:edit_groups.
        reset_role_capabilities((int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST));

        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $locations = [];
        foreach (['A', 'B'] as $label) {
            $company = $iomad->create_company(['name' => "Location Company {$label}", 'shortname' => "location_{$label}"]);
            $companies[$label] = $company;
            $locations[$label] = $DB->insert_record('local_iomad_training_locations', ['companyid' => $company->id,
                'name' => "Location room {$label}", 'capacity' => 10, 'ispublic' => 1]);
        }
        $manager = $this->getDataGenerator()->create_user(['username' => 'locationmanagera']);
        $this->assertTrue($companies['A']->assign_user_to_company((int) $manager->id, 0, 1));
        $this->setUser($manager);
        $SESSION->currenteditingcompany = $companies['A']->id;

        try {
            delete_training_location::execute((int) $companies['A']->id, $locations['B']);
            $this->fail('Expected the other company\'s training location to be refused.');
        } catch (dml_missing_record_exception $exception) {
            $this->assertTrue($DB->record_exists('local_iomad_training_locations', ['id' => $locations['B']]));
        }

        delete_training_location::execute((int) $companies['A']->id, $locations['A']);
        $this->assertFalse($DB->record_exists('local_iomad_training_locations', ['id' => $locations['A']]));
    }
}
