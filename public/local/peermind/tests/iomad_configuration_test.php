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

use context_system;
use core\check\result;
use local_peermind\check\iomadconfiguration;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The status check that compares IOMAD's company-manager roles and turned-off features with the configuration
 * PeerMind's IOMAD configure step recorded.
 *
 * @package    local_peermind
 * @copyright  2026 PeerMind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(iomadconfiguration::class)]
final class iomad_configuration_test extends \advanced_testcase {
    /** A capability PeerMind allows company managers; IOMAD's own role definition does not. */
    private const CREATECOURSE = 'block/iomad_company_admin:createcourse';

    /** A capability PeerMind removes from company managers; IOMAD's own role definition allows it. */
    private const EDITUSERS = 'block/iomad_company_admin:editusers';

    /** A scheduled task PeerMind turns off. */
    private const TASK = '\local_iomad_oidc_sync\task\oidc_sync_task';

    /** @var int the company-manager role */
    private int $roleid;

    #[\Override]
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'companymanager'], MUST_EXIST);
        reset_role_capabilities($this->roleid);
        set_config('commerce_enable_external', 0);
    }

    /**
     * An expected configuration of the shape the configure step records.
     *
     * @return array
     */
    private function expected(): array {
        return [
            'roles' => ['companymanager' => ['allow' => [self::CREATECOURSE], 'remove' => [self::EDITUSERS]]],
            'blocks' => ['iomad_commerce'],
            'modules' => ['trainingevent'],
            'tasks' => [self::TASK],
            'config' => ['core' => ['commerce_enable_external' => '0']],
        ];
    }

    /**
     * Brings the site to the expected configuration.
     *
     * @return void
     */
    private function configure(): void {
        $systemcontextid = context_system::instance()->id;
        assign_capability(self::CREATECOURSE, CAP_ALLOW, $this->roleid, $systemcontextid);
        unassign_capability(self::EDITUSERS, $this->roleid, $systemcontextid);
        \core\plugininfo\block::enable_plugin('iomad_commerce', 0);
        \core\plugininfo\mod::enable_plugin('trainingevent', 0);
        $task = \core\task\manager::get_scheduled_task(self::TASK);
        $task->set_disabled(true);
        \core\task\manager::configure_scheduled_task($task);
    }

    /**
     * The check's result for the recorded configuration.
     *
     * @return result
     */
    private function check_result(): result {
        return (new iomadconfiguration())->get_result();
    }

    public function test_an_unrecorded_configuration_is_a_warning(): void {
        $this->assertSame(result::WARNING, $this->check_result()->get_status());
    }

    public function test_each_difference_is_reported_until_the_site_matches(): void {
        set_config(iomadconfiguration::SETTING, json_encode($this->expected()), 'local_peermind');
        $drift = iomadconfiguration::drift($this->expected());
        $this->assertEqualsCanonicalizing([
            get_string('iomadconfiguration_notallowed', 'local_peermind',
                (object) ['role' => 'companymanager', 'capability' => self::CREATECOURSE]),
            get_string('iomadconfiguration_allowed', 'local_peermind',
                (object) ['role' => 'companymanager', 'capability' => self::EDITUSERS]),
            get_string('iomadconfiguration_blockenabled', 'local_peermind', 'iomad_commerce'),
            get_string('iomadconfiguration_moduleenabled', 'local_peermind', 'trainingevent'),
            get_string('iomadconfiguration_taskenabled', 'local_peermind', self::TASK),
        ], $drift);
        $this->assertSame(result::ERROR, $this->check_result()->get_status());

        $this->configure();
        $this->assertSame([], iomadconfiguration::drift($this->expected()));
        $this->assertSame(result::OK, $this->check_result()->get_status());

        // IOMAD's role reset restores user editing and takes course creation away again.
        reset_role_capabilities($this->roleid);
        $this->assertCount(2, iomadconfiguration::drift($this->expected()));
        $result = $this->check_result();
        $this->assertSame(result::ERROR, $result->get_status());
        $this->assertStringContainsString(self::EDITUSERS, $result->get_details());
    }

    public function test_an_override_and_a_changed_setting_are_differences(): void {
        $this->configure();
        $companycontext = \local_iomad\custom_context\context_company::instance(
            $this->getDataGenerator()->get_plugin_generator('local_iomad')->create_company()->id);
        assign_capability(self::EDITUSERS, CAP_ALLOW, $this->roleid, $companycontext->id);
        set_config('commerce_enable_external', 1);
        $this->assertEqualsCanonicalizing([
            get_string('iomadconfiguration_override', 'local_peermind',
                (object) ['role' => 'companymanager', 'capability' => self::EDITUSERS, 'count' => 1]),
            get_string('iomadconfiguration_setting', 'local_peermind', (object) ['plugin' => 'core',
                'name' => 'commerce_enable_external', 'actual' => '1', 'expected' => '0']),
        ], iomadconfiguration::drift($this->expected()));
    }

    public function test_a_missing_role_and_an_unreadable_record_are_errors(): void {
        $expected = $this->expected();
        $expected['roles']['peermindmissingrole'] = ['allow' => [], 'remove' => []];
        $this->configure();
        $this->assertSame([get_string('iomadconfiguration_rolemissing', 'local_peermind', 'peermindmissingrole')],
            iomadconfiguration::drift($expected));

        foreach (['{not json', json_encode(['roles' => 'companymanager']), json_encode(array_diff_key($this->expected(),
                ['tasks' => true]))] as $recorded) {
            set_config(iomadconfiguration::SETTING, $recorded, 'local_peermind');
            $result = $this->check_result();
            $this->assertSame(result::ERROR, $result->get_status());
            $this->assertStringContainsString(get_string('iomadconfiguration_unreadable', 'local_peermind'),
                $result->get_details());
        }
    }

    public function test_it_is_a_site_status_check(): void {
        $refs = array_map(static fn(\core\check\check $check): string => $check->get_ref(),
            \core\check\manager::get_checks('status'));
        $this->assertContains('local_peermind_iomadconfiguration', $refs);
    }
}
