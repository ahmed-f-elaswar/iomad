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

use core_external\external_api;
use GuzzleHttp\Psr7\Response;
use local_peermind\external\get_status;
use local_peermind\external\recalculate_user_overrides;

/**
 * Web services, profile links, avatar copy and organization AI course switches.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\external\get_status
 * @covers     \local_peermind\external\recalculate_user_overrides
 * @covers     \local_peermind\profile
 * @covers     \local_peermind\ai\company_ai
 */
final class services_test extends \advanced_testcase {
    use test\helper_trait;

    /**
     * A service user holding the given capabilities.
     *
     * @param string ...$capabilities
     * @return \stdClass
     */
    private function service_user(string ...$capabilities): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, \context_system::instance()->id);
        }
        role_assign($roleid, $user->id, \context_system::instance()->id);
        return $user;
    }

    public function test_get_status_reports_configuration_without_secrets(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $this->setUser($this->service_user('local/peermind:viewstatus'));

        $status = external_api::clean_returnvalue(get_status::execute_returns(), get_status::execute());

        $this->assertSame('https://peermind.example', $status['peermindapiorigin']);
        $this->assertTrue($status['credentialconfigured']);
        $this->assertSame((int) get_config('local_peermind', 'version'), $status['version']);
        $this->assertStringNotContainsString('plugin-read-credential', json_encode($status));
    }

    public function test_recalculate_requires_capability_and_reports_results(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $companyid = $this->create_test_company();
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($companyid, (int) $course->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->add_company_user($companyid, (int) $student->id);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timelimit' => 1200]);

        $this->setUser($this->service_user('local/peermind:viewstatus'));
        try {
            recalculate_user_overrides::execute((int) $student->id, $companyid);
            $this->fail('Expected a capability exception');
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString(get_string('peermind:recalculateoverrides', 'local_peermind'),
                $e->getMessage());
        }

        $this->setUser($this->service_user('local/peermind:recalculateoverrides'));
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->accommodations_response((int) $student->id, $companyid, [$this->approval(25, null)]));
        $result = external_api::clean_returnvalue(recalculate_user_overrides::execute_returns(),
            recalculate_user_overrides::execute((int) $student->id, $companyid));
        $this->assertSame('created', $result['results'][0]['outcome']);
        $this->assertEquals($quiz->cmid, $result['results'][0]['cmid']);

        $mock->append(new Response(503));
        $this->expectException(peermind_exception::class);
        recalculate_user_overrides::execute((int) $student->id, $companyid);
    }

    /**
     * Create an iomadoidc user bound to a Nextcloud subject.
     *
     * @param string $subject
     * @return \stdClass
     */
    private function oidc_user(string $subject): \stdClass {
        global $DB;
        $user = $this->getDataGenerator()->create_user(['auth' => 'iomadoidc', 'username' => \core_text::strtolower($subject)]);
        $DB->insert_record('auth_iomadoidc_token', (object) [
            'iomadoidcuniqid' => $subject, 'username' => $user->username, 'userid' => $user->id,
            'iomadoidcusername' => $subject, 'useridentifier' => $subject, 'scope' => 'openid', 'tokenresource' => '',
            'authcode' => '', 'token' => '', 'expiry' => 0, 'refreshtoken' => '', 'idtoken' => '',
        ]);
        return $user;
    }

    public function test_profile_links_use_the_verified_subject_only(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $user = $this->oidc_user('Check.Upper');

        $links = profile::links((int) $user->id, true);
        $this->assertSame('https://cloud.example/index.php/u/Check.Upper', $links['nextcloudprofile']->out(false));
        $this->assertSame('https://cloud.example/index.php/settings/user', $links['editinnextcloud']->out(false));
        $this->assertArrayNotHasKey('editinnextcloud', profile::links((int) $user->id, false));

        $manual = $this->getDataGenerator()->create_user(['firstname' => 'Check', 'lastname' => 'Upper']);
        $this->assertSame([], profile::links((int) $manual->id, true), 'No link without a verified OIDC subject');
    }

    public function test_avatar_is_copied_only_when_nextcloud_shows_a_public_custom_avatar(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        $user = $this->oidc_user('alice');
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $custom = ['Content-Type' => 'image/png', 'X-NC-IsCustomAvatar' => '1'];
        $mock->append(new Response(200, $custom, $png), new Response(200, $custom, $png),
            new Response(200, ['Content-Type' => 'image/png', 'X-NC-IsCustomAvatar' => '0'], $png), new Response(404));

        $this->assertSame('copied', profile::sync_avatar((int) $user->id));
        $this->assertGreaterThan(0, (int) $DB->get_field('user', 'picture', ['id' => $user->id]));
        $this->assertSame('https://cloud.example/index.php/avatar/alice/512', (string) $history[0]['request']->getUri());
        $this->assertFalse($history[0]['request']->hasHeader('Authorization'));
        $this->assertSame('unchanged', profile::sync_avatar((int) $user->id));
        $this->assertSame('removed', profile::sync_avatar((int) $user->id));
        $this->assertSame(0, (int) $DB->get_field('user', 'picture', ['id' => $user->id]));
        $this->expectException(peermind_exception::class);
        profile::sync_avatar((int) $user->id);
    }

    public function test_courses_lose_ai_tools_while_their_organization_has_ai_off(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        $companyid = $this->create_test_company();
        $course = $this->getDataGenerator()->create_course();
        $teacheroff = $this->getDataGenerator()->create_course(['enableaitools' => 0]);
        $this->add_company_course($companyid, (int) $course->id);
        $this->add_company_course($companyid, (int) $teacheroff->id);
        $original = $DB->get_field('course', 'enableaitools', ['id' => $course->id]);

        $this->assertSame(1, ai\company_ai::sync_courses($companyid));
        $this->assertEquals(0, $DB->get_field('course', 'enableaitools', ['id' => $course->id]));

        $manager = \core\di::get(\core_ai\manager::class);
        $manager->create_provider_instance(classname: ai\company_ai::PROVIDER_CLASS, name: 'Org AI', enabled: true,
            config: ['companyid' => $companyid]);
        $this->assertTrue(ai\company_ai::is_enabled($companyid));
        $this->assertSame(1, ai\company_ai::sync_courses($companyid));
        $this->assertEquals($original, $DB->get_field('course', 'enableaitools', ['id' => $course->id]));
        $this->assertEquals(0, $DB->get_field('course', 'enableaitools', ['id' => $teacheroff->id]),
            'A teacher\'s own choice is left alone');
    }

    public function test_activity_ai_actions_follow_the_organizations_enabled_actions(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        $companyid = $this->create_test_company();
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($companyid, (int) $course->id);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $DB->set_field('course_modules', 'enabledaiactions', json_encode(['generate_text' => 0, 'summarise_text' => 1]),
            ['id' => $forum->cmid]);
        $manager = \core\di::get(\core_ai\manager::class);
        $instance = $manager->create_provider_instance(classname: ai\company_ai::PROVIDER_CLASS, name: 'Org AI', enabled: true,
            config: ['companyid' => $companyid]);
        $actions = $instance->actionconfig;
        $actions[\core_ai\aiactions\summarise_text::class]['enabled'] = false;
        $instance = $manager->update_provider_instance(provider: $instance, actionconfig: $actions);

        $cms = $DB->count_records('course_modules', ['course' => $course->id]);
        $this->assertSame($cms, ai\company_ai::sync_modules($companyid));
        $pageactions = json_decode($DB->get_field('course_modules', 'enabledaiactions', ['id' => $page->cmid]), true);
        $this->assertSame(['generate_text' => 1, 'summarise_text' => 0, 'explain_text' => 1, 'generate_image' => 1],
            $pageactions);
        $forumactions = json_decode($DB->get_field('course_modules', 'enabledaiactions', ['id' => $forum->cmid]), true);
        $this->assertSame(0, $forumactions['generate_text'], 'A teacher\'s own switch-off is kept');
        $this->assertSame(0, $forumactions['summarise_text']);
        $this->assertSame(0, ai\company_ai::sync_modules($companyid), 'Nothing to change on a second run');

        $actions[\core_ai\aiactions\summarise_text::class]['enabled'] = true;
        $manager->update_provider_instance(provider: $instance, actionconfig: $actions);
        $this->assertSame($cms, ai\company_ai::sync_modules($companyid));
        $this->assertNull($DB->get_field('course_modules', 'enabledaiactions', ['id' => $page->cmid]));
        $this->assertSame(json_encode(['generate_text' => 0, 'summarise_text' => 1]),
            $DB->get_field('course_modules', 'enabledaiactions', ['id' => $forum->cmid]));
    }
}
