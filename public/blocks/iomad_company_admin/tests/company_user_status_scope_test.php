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
use block_iomad_company_admin\external\delete_user;
use block_iomad_company_admin\external\suspend_user;
use context_system;
use core\exception\moodle_exception;
use local_iomad\company;
use local_iomad\company_user;
use PHPUnit\Framework\Attributes\CoversClass;
use stdClass;

/**
 * Company managers change the status of their company's users only, never of other managers or themselves, and a
 * company suspension never lifts an administrator's suspension of the account.
 *
 * company_user::unsuspend() cleared the account's suspension whatever had set it, and the suspend and delete services
 * let a manager act on the company's other managers, including those inherited from a parent company, and on itself.
 *
 * @package   block_iomad_company_admin
 * @copyright 2026 PeerMind maintainers
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(company_user::class)]
#[CoversClass(company::class)]
#[CoversClass(suspend_user::class)]
#[CoversClass(delete_user::class)]
final class company_user_status_scope_test extends advanced_testcase {

    /** @var company */
    private company $companya;

    /** @var company a child company of A */
    private company $childa;

    /** @var company */
    private company $companyb;

    /** @var array<string, stdClass> users by key */
    private array $users = [];

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        // IOMAD's own company-manager role, with suspension and deletion, without editmanagers, as PeerMind's
        // configuration leaves it for suspension.
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST);
        reset_role_capabilities($managerrole);
        reset_role_capabilities((int) $DB->get_field('role', 'id', ['shortname' => 'companydepartmentmanager'], MUST_EXIST));
        unassign_capability('block/iomad_company_admin:editmanagers', $managerrole, context_system::instance()->id);

        $iomad = $this->getDataGenerator()->get_plugin_generator('local_iomad');
        $this->companya = $iomad->create_company(['name' => 'Status Company A', 'shortname' => 'status_a']);
        $this->companyb = $iomad->create_company(['name' => 'Status Company B', 'shortname' => 'status_b']);
        foreach (['managera', 'comanagera', 'departmentmanagera', 'studenta', 'managerchild', 'managerb', 'shared'] as $key) {
            $this->users[$key] = $this->getDataGenerator()->create_user(['username' => "status{$key}"]);
        }
        foreach ([['managera', $this->companya, 1], ['comanagera', $this->companya, 1], ['departmentmanagera', $this->companya, 2],
                ['studenta', $this->companya, 0], ['managerb', $this->companyb, 1], ['shared', $this->companya, 0],
                ['shared', $this->companyb, 0]] as [$key, $company, $managertype]) {
            $this->assertTrue($company->assign_user_to_company((int) $this->users[$key]->id, 0, $managertype));
        }
        // A's managers are inherited by the child company as its managers.
        $this->childa = $iomad->create_company(['name' => 'Status Child A', 'shortname' => 'status_child_a',
            'parentid' => $this->companya->id]);
        $this->assertTrue($this->childa->assign_user_to_company((int) $this->users['managerchild']->id, 0, 1));
    }

    /**
     * Acts as a user with a company selected.
     *
     * @param string $key
     * @param company $company
     * @return void
     */
    private function act_as(string $key, company $company): void {
        global $SESSION;
        $this->setUser($this->users[$key]);
        $SESSION->currenteditingcompany = $company->id;
    }

    /**
     * Calls the suspend service as the current user.
     *
     * @param company $company
     * @param string $key the target user
     * @param bool $suspended the target's current state, as the user list sends it
     * @return array
     */
    private function suspend(company $company, string $key, bool $suspended): array {
        return suspend_user::execute((int) $company->id, (int) $this->users[$key]->id, $suspended);
    }

    /**
     * Expects a refusal by the given exception class.
     *
     * @param callable $call
     * @param string $class
     * @return void
     */
    private function assert_refused(callable $call, string $class = moodle_exception::class): void {
        try {
            $call();
        } catch (moodle_exception $exception) {
            $this->assertInstanceOf($class, $exception);
            return;
        }
        $this->fail('Expected a refusal.');
    }

    /**
     * The account's and the company membership's suspension.
     *
     * @param string $key
     * @param company $company
     * @return array{0: int, 1: int}
     */
    private function state(string $key, company $company): array {
        global $DB;
        return [(int) $DB->get_field('user', 'suspended', ['id' => $this->users[$key]->id]),
            (int) $DB->get_field('local_iomad_company_users', 'suspended', ['userid' => $this->users[$key]->id,
                'companyid' => $company->id])];
    }

    public function test_a_company_suspension_is_lifted_again(): void {
        $this->act_as('managera', $this->companya);
        $this->suspend($this->companya, 'studenta', false);
        $this->assertSame([1, 1], $this->state('studenta', $this->companya));
        $this->suspend($this->companya, 'studenta', true);
        $this->assertSame([0, 0], $this->state('studenta', $this->companya));

        // A user of two companies keeps the account while active in one of them.
        $this->suspend($this->companya, 'shared', false);
        $this->assertSame([0, 1], $this->state('shared', $this->companya));
        $this->act_as('managerb', $this->companyb);
        $this->suspend($this->companyb, 'shared', false);
        $this->assertSame([1, 1], $this->state('shared', $this->companyb));
        $this->act_as('managera', $this->companya);
        $this->suspend($this->companya, 'shared', true);
        $this->assertSame([0, 0], $this->state('shared', $this->companya));
        $this->assertSame([0, 1], $this->state('shared', $this->companyb));
    }

    public function test_an_administrators_suspension_stays(): void {
        global $DB;
        foreach (['studenta', 'shared'] as $key) {
            $DB->set_field('user', 'suspended', 1, ['id' => $this->users[$key]->id]);
        }
        $this->act_as('managera', $this->companya);

        // Lifting a company suspension that was never set, or that was set on an already suspended account.
        $this->suspend($this->companya, 'studenta', true);
        $this->assertSame([1, 0], $this->state('studenta', $this->companya));
        $this->suspend($this->companya, 'studenta', false);
        $this->suspend($this->companya, 'studenta', true);
        $this->assertSame([1, 0], $this->state('studenta', $this->companya));

        // The same for a user of two companies suspended in both.
        $this->suspend($this->companya, 'shared', false);
        $this->act_as('managerb', $this->companyb);
        $this->suspend($this->companyb, 'shared', false);
        $this->suspend($this->companyb, 'shared', true);
        $this->assertSame([1, 0], $this->state('shared', $this->companyb));
        $this->assertFalse($DB->record_exists('user_preferences', ['name' => company_user::SUSPENDED_BY_COMPANY_PREFERENCE]));
    }

    public function test_managers_never_change_another_managers_status_or_their_own(): void {
        global $DB;
        foreach ([['managera', $this->companya, 'comanagera'], ['managera', $this->companya, 'departmentmanagera'],
                ['managera', $this->companya, 'managera'], ['managerchild', $this->childa, 'managera'],
                ['departmentmanagera', $this->companya, 'comanagera']] as [$actor, $company, $target]) {
            $this->act_as($actor, $company);
            $this->assert_refused(fn() => $this->suspend($company, $target, false));
            $this->assert_refused(fn() => delete_user::execute((int) $company->id, (int) $this->users[$target]->id));
            $this->assertSame([0, 0], $this->state($target, $company));
        }
        $this->assertFalse(company::check_canedit_user_status((int) $this->companya->id, (int) $this->users['managera']->id));

        // A holder of editmanagers changes another manager's status; the co-manager stays active in the child company.
        $this->act_as('managera', $this->companya);
        assign_capability('block/iomad_company_admin:editmanagers', CAP_ALLOW,
            (int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST), context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->suspend($this->companya, 'comanagera', false);
        $this->assertSame([0, 1], $this->state('comanagera', $this->companya));
    }
}
