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
 * @covers     \local_peermind\admin\setting_nextcloud_origin
 * @covers     ::local_peermind_myprofile_navigation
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
     * A company with one course and an enrolled student member.
     *
     * @return array [company id, course, student]
     */
    private function company_with_student(): array {
        $companyid = $this->create_test_company();
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($companyid, (int) $course->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->add_company_user($companyid, (int) $student->id);
        return [$companyid, $course, $student];
    }

    public function test_recalculate_needs_grantextension_for_assignments_and_retries_as_the_caller(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        [$companyid, $course, $student] = $this->company_with_student();
        $due = time() + WEEKSECS;
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => $due]);
        $extension = fn() => (int) $DB->get_field('assign_user_flags', 'extensionduedate',
            ['assignment' => $assign->id, 'userid' => $student->id]);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $DB->delete_records('task_adhoc');

        // Without mod/assign:grantextension: a specific failure, nothing written, and a retry with the same authority.
        $caller = $this->service_user('local/peermind:recalculateoverrides');
        $this->setUser($caller);
        $mock->append($this->accommodations_response((int) $student->id, $companyid, [$this->approval(null, DAYSECS)]));
        $result = external_api::clean_returnvalue(recalculate_user_overrides::execute_returns(),
            recalculate_user_overrides::execute((int) $student->id, $companyid));

        $this->assertSame('failed', $result['results'][0]['outcome']);
        $this->assertStringContainsString('mod/assign:grantextension', $result['results'][0]['message']);
        $this->assertSame(0, $extension());
        $retries = \core\task\manager::get_adhoc_tasks(task\recalculate_user::class);
        $this->assertCount(1, $retries);
        $this->assertEquals($caller->id, reset($retries)->get_userid());

        // With it, the extension is written through the web service.
        $this->setUser($this->service_user('local/peermind:recalculateoverrides', 'mod/assign:grantextension'));
        $mock->append($this->accommodations_response((int) $student->id, $companyid, [$this->approval(null, DAYSECS)]));
        $result = external_api::clean_returnvalue(recalculate_user_overrides::execute_returns(),
            recalculate_user_overrides::execute((int) $student->id, $companyid));
        $this->assertSame('created', $result['results'][0]['outcome']);
        $this->assertSame($due + DAYSECS, $extension());
    }

    public function test_recalculate_withdraws_the_plugins_overrides_of_a_user_who_left_the_company(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        [$companyid, $course, $student] = $this->company_with_student();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timelimit' => 1200]);
        $teacherquiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timelimit' => 600]);
        (new \mod_quiz\local\override_manager($teacherquiz, \context_module::instance($teacherquiz->cmid)))
            ->save_override(['userid' => $student->id, 'attempts' => 3]);
        $this->setUser($this->service_user('local/peermind:recalculateoverrides', 'mod/assign:grantextension'));
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->accommodations_response((int) $student->id, $companyid, [$this->approval(25, null)]));
        $first = recalculate_user_overrides::execute((int) $student->id, $companyid);
        $this->assertSame(['created', 'conflict'], array_column($first['results'], 'outcome'));

        $DB->delete_records('local_iomad_company_users', ['userid' => $student->id, 'companyid' => $companyid]);
        $result = external_api::clean_returnvalue(recalculate_user_overrides::execute_returns(),
            recalculate_user_overrides::execute((int) $student->id, $companyid));

        $outcomes = array_column($result['results'], 'outcome', 'cmid');
        $this->assertSame([(int) $quiz->cmid => 'removed', (int) $teacherquiz->cmid => 'none'], $outcomes);
        $this->assertFalse($DB->record_exists('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $student->id]));
        $this->assertEquals(3, $DB->get_field('quiz_overrides', 'attempts', ['quiz' => $teacherquiz->id,
            'userid' => $student->id]), 'The teacher\'s own override is untouched');
        $this->assertSame(0, $mock->count(), 'Peer Mind is not asked about a user outside the company');
    }

    /**
     * Create an iomadoidc user bound to a Nextcloud subject.
     *
     * @param string $subject
     * @param array $record Further user fields.
     * @return \stdClass
     */
    private function oidc_user(string $subject, array $record = []): \stdClass {
        $user = $this->getDataGenerator()->create_user(['auth' => 'iomadoidc'] + $record
            + ['username' => \core_text::strtolower($subject)]);
        $this->add_subject_token($user, $subject);
        return $user;
    }

    /**
     * Store the auth_iomadoidc token row that binds a user to a subject at sign-in.
     *
     * @param \stdClass $user
     * @param string $subject
     * @param string $resource Token resource; a subject is unique per resource.
     */
    private function add_subject_token(\stdClass $user, string $subject, string $resource = ''): void {
        global $DB;
        $DB->insert_record('auth_iomadoidc_token', (object) [
            'iomadoidcuniqid' => $subject, 'username' => $user->username, 'userid' => $user->id,
            'iomadoidcusername' => $subject, 'useridentifier' => $subject, 'scope' => 'openid', 'tokenresource' => $resource,
            'authcode' => '', 'token' => '', 'expiry' => 0, 'refreshtoken' => '', 'idtoken' => '',
        ]);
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

    public function test_profile_links_follow_each_subject_when_display_names_match(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        // As provisioned: the Nextcloud display name is the first name and '-' the last name.
        $name = ['firstname' => 'Sam Taylor', 'lastname' => '-'];
        $first = $this->oidc_user('sam.taylor', $name);
        $second = $this->oidc_user('sam.taylor2', $name);
        $manual = $this->getDataGenerator()->create_user($name);
        $this->assertSame(fullname($first), fullname($second));

        $this->assertSame('https://cloud.example/index.php/u/sam.taylor',
            profile::links((int) $first->id, false)['nextcloudprofile']->out(false));
        $this->assertSame('https://cloud.example/index.php/u/sam.taylor2',
            profile::links((int) $second->id, false)['nextcloudprofile']->out(false));
        $this->assertSame([], profile::links((int) $manual->id, false));
    }

    public function test_profile_links_refuse_ambiguous_or_unusable_subjects(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        $ambiguous = $this->oidc_user('first.subject');
        $this->add_subject_token($ambiguous, 'second.subject');
        $repeated = $this->oidc_user('same.subject');
        $this->add_subject_token($repeated, 'same.subject', 'second-resource');
        $blank = $this->getDataGenerator()->create_user(['auth' => 'iomadoidc']);
        $this->add_subject_token($blank, '');
        $switched = $this->oidc_user('switched.subject');
        $DB->set_field('user', 'auth', 'manual', ['id' => $switched->id]);

        $this->assertNull(profile::nextcloud_userid((int) $ambiguous->id));
        $this->assertSame('same.subject', profile::nextcloud_userid((int) $repeated->id));
        foreach ([$ambiguous, $blank, $switched] as $user) {
            $this->assertSame([], profile::links((int) $user->id, true), $user->username);
        }
        $history = [];
        $this->get_mocked_http_client($history);
        $this->assertStringStartsWith('skipped', profile::sync_avatar((int) $ambiguous->id));
        $this->assertSame([], $history, 'No avatar is requested for an ambiguous identity');
    }

    public function test_profile_links_encode_the_subject_as_one_path_segment(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $n = 0;
        foreach ([
            'check@at.example' => 'check%40at.example',
            "Check O'Space" => 'Check%20O%27Space',
            'zoë' => 'zo%C3%AB',
            'a/b?c#d%e' => 'a%2Fb%3Fc%23d%25e',
        ] as $subject => $encoded) {
            $user = $this->oidc_user($subject, ['username' => 'encoded' . ++$n]);
            $this->assertSame("https://cloud.example/index.php/u/{$encoded}",
                profile::links((int) $user->id, false)['nextcloudprofile']->out(false), $subject);
        }

        $history = [];
        ['mock' => $mock] = $this->get_mocked_http_client($history);
        $mock->append(new Response(404));
        try {
            profile::sync_avatar((int) $user->id);
            $this->fail('A missing avatar must fail explicitly');
        } catch (peermind_exception $e) {
            $this->assertSame('https://cloud.example/index.php/avatar/a%2Fb%3Fc%23d%25e/512',
                (string) $history[0]['request']->getUri());
        }
    }

    public function test_profile_links_need_a_configured_origin(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $user = $this->oidc_user('alice');
        foreach (['', '   ', '/'] as $origin) {
            set_config('nextcloudorigin', $origin, 'local_peermind');
            $this->assertSame([], profile::links((int) $user->id, true), "origin '{$origin}'");
        }
        set_config('nextcloudorigin', ' https://cloud.example/ ', 'local_peermind');
        $this->assertSame('https://cloud.example/index.php/u/alice',
            profile::links((int) $user->id, false)['nextcloudprofile']->out(false));
    }

    public function test_profile_page_shows_the_links_or_an_explicit_note_without_a_verified_identity(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/local/peermind/lib.php');
        $this->resetAfterTest();
        $this->configure_peermind();
        $verified = $this->oidc_user('ada.lovelace', ['email' => 'ada.verified@example.org']);
        $manual = $this->getDataGenerator()->create_user(['firstname' => 'Ada', 'lastname' => 'Lovelace',
            'email' => 'ada.manual@example.org']);
        $ambiguous = $this->oidc_user('first.subject');
        $this->add_subject_token($ambiguous, 'second.subject');
        $renderer = $PAGE->get_renderer('core_user', 'myprofile');
        $section = function (\stdClass $user, bool $own) use ($renderer): string {
            $tree = new \core_user\output\myprofile\tree();
            $tree->add_category(new \core_user\output\myprofile\category('contact', 'Contact'));
            local_peermind_myprofile_navigation($tree, $user, $own, null);
            $tree->sort_categories();
            $categories = $tree->categories;
            return isset($categories['peermind']) ? $renderer->render($categories['peermind']) : '';
        };
        $note = get_string('nextcloudprofileunavailable', 'local_peermind');

        $html = $section($verified, true);
        $this->assertStringContainsString('local-peermind-nextcloud', $html);
        $this->assertSame(2, substr_count($html, '<a '));
        $this->assertStringContainsString('href="https://cloud.example/index.php/u/ada.lovelace"', $html);
        $this->assertStringContainsString('href="https://cloud.example/index.php/settings/user"', $html);
        $this->assertStringNotContainsString($note, $html);
        $this->assertSame(1, substr_count($section($verified, false), '<a '));

        foreach ([[$manual, true], [$manual, false], [$ambiguous, false]] as [$user, $own]) {
            $html = $section($user, $own);
            $this->assertStringContainsString('local-peermind-nextcloud', $html);
            $this->assertStringContainsString("<dd>{$note}</dd>", $html);
            $this->assertStringNotContainsString('<a ', $html, 'No link without one verified identity');
            $this->assertStringNotContainsString('example.org', $html, 'No email address');
            $this->assertStringNotContainsString('subject', $html, 'No stored subject');
        }

        // Without a configured origin the plugin adds nothing, not even the note.
        set_config('nextcloudorigin', '', 'local_peermind');
        $this->assertSame('', $section($verified, true));
        $this->assertSame('', $section($manual, true));
    }

    public function test_profile_origin_setting_refuses_unsafe_values(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_peermind();
        $setting = admin_get_root(true)->locate('local_peermind')->settings->local_peermindnextcloudorigin;
        $this->assertInstanceOf(admin\setting_nextcloud_origin::class, $setting);
        $error = get_string('nextcloudorigininvalid', 'local_peermind');
        foreach ([
            'javascript:alert(1)', 'data:text/html,x', 'https://user:secret@cloud.example', 'https://user@cloud.example',
            'ftp://cloud.example', 'http://cloud.example', 'http://localhost:8080', 'HTTPS://cloud.example',
            'cloud.example', '/relative/path', '//cloud.example', 'https://', 'https://cloud example',
            'https://cloud.example/nextcloud', 'https://cloud.example//', 'https://cloud.example?x=1', 'https://cloud.example?',
            'https://cloud.example#frag', 'https://cloud.example#', 'https://cloud.example:0', 'https://cloud.example:99999',
        ] as $unsafe) {
            $this->assertSame($error, $setting->write_setting($unsafe), $unsafe);
            $this->assertSame('https://cloud.example', get_config('local_peermind', 'nextcloudorigin'), $unsafe);
        }
    }

    public function test_profile_origin_setting_accepts_https_origins_or_nothing(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $setting = admin_get_root(true)->locate('local_peermind')->settings->local_peermindnextcloudorigin;
        foreach ([
            'https://cloud.example.org' => 'https://cloud.example.org',
            ' https://cloud.example.org:8443/ ' => 'https://cloud.example.org:8443/',
            'http://127.0.0.1:8080' => 'http://127.0.0.1:8080',
            '' => '',
        ] as $value => $stored) {
            $this->assertSame('', $setting->write_setting($value), "'{$value}'");
            $this->assertSame($stored, get_config('local_peermind', 'nextcloudorigin'), "'{$value}'");
        }
    }

    public function test_profile_links_and_avatars_ignore_a_stored_origin_that_is_not_valid(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        $user = $this->oidc_user('alice');
        $history = [];
        $this->get_mocked_http_client($history);
        foreach (['ftp://cloud.example', 'cloud.example', 'http://cloud.example', 'https://cloud.example/nextcloud',
                'https://cloud.example?x=1', 'https://user@cloud.example'] as $stored) {
            set_config('nextcloudorigin', $stored, 'local_peermind');
            $this->assertSame('', profile::nextcloud_origin(), $stored);
            $this->assertSame([], profile::links((int) $user->id, true), $stored);
            $this->assertStringStartsWith('skipped', profile::sync_avatar((int) $user->id), $stored);
        }
        $this->assertSame([], $history, 'Nothing is requested from an invalid origin');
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
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($companyid));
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
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($companyid), $this->ai_limits_response($companyid),
            $this->ai_limits_response($companyid));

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

    /**
     * An enabled organization AI instance for a company.
     *
     * @param int $companyid
     * @param string[] $off Actions switched off.
     * @return \core_ai\provider
     */
    private function org_instance(int $companyid, array $off = []): \core_ai\provider {
        $instance = \core\di::get(\core_ai\manager::class)->create_provider_instance(classname: ai\company_ai::PROVIDER_CLASS,
            name: 'Org AI', enabled: true, config: ['companyid' => $companyid]);
        return $this->switch_off($instance, $off);
    }

    /**
     * Switch exactly the listed actions off in an instance.
     *
     * @param \core_ai\provider $instance
     * @param string[] $off Action base names.
     * @return \core_ai\provider
     */
    private function switch_off(\core_ai\provider $instance, array $off): \core_ai\provider {
        $actions = $instance->actionconfig;
        foreach (array_keys($actions) as $class) {
            $actions[$class]['enabled'] = !in_array($class::get_basename(), $off, true);
        }
        return \core\di::get(\core_ai\manager::class)->update_provider_instance(provider: $instance, actionconfig: $actions);
    }

    /**
     * An activity's decoded AI actions.
     *
     * @param int $cmid
     * @return array|null Null when unset (every action on).
     */
    private function actions_of(int $cmid): ?array {
        global $DB;
        $value = $DB->get_field('course_modules', 'enabledaiactions', ['id' => $cmid]);
        return $value === null ? null : json_decode($value, true);
    }

    /**
     * Set an activity's AI actions as a teacher saving the activity form does.
     *
     * @param int $cmid
     * @param int[] $values Action base name => 1 or 0.
     */
    private function teacher_sets(int $cmid, array $values): void {
        global $DB;
        $DB->set_field('course_modules', 'enabledaiactions', json_encode($values), ['id' => $cmid]);
    }

    /**
     * A company with one course.
     *
     * @return array [company id, course]
     */
    private function company_with_course(): array {
        $companyid = $this->create_test_company();
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($companyid, (int) $course->id);
        return [$companyid, $course];
    }

    public function test_an_action_allowed_again_returns_unless_the_teacher_had_it_off(): void {
        $this->resetAfterTest();
        $this->configure_peermind();
        [$companyid, $course] = $this->company_with_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $this->teacher_sets((int) $forum->cmid,
            ['generate_text' => 1, 'summarise_text' => 0, 'explain_text' => 1, 'generate_image' => 1]);
        $instance = $this->org_instance($companyid, ['summarise_text', 'explain_text']);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($companyid), $this->ai_limits_response($companyid));

        ai\company_ai::sync_modules($companyid);
        $this->switch_off($instance, ['explain_text']);
        ai\company_ai::sync_modules($companyid);

        $this->assertSame(['generate_text' => 1, 'summarise_text' => 1, 'explain_text' => 0, 'generate_image' => 1],
            $this->actions_of((int) $page->cmid), 'The action allowed again returns; the one still blocked stays off');
        $this->assertSame(['generate_text' => 1, 'summarise_text' => 0, 'explain_text' => 0, 'generate_image' => 1],
            $this->actions_of((int) $forum->cmid), 'The teacher\'s own switch-off is kept');
    }

    public function test_teacher_choices_made_during_a_restriction_are_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        [$companyid, $course] = $this->company_with_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $this->teacher_sets((int) $forum->cmid,
            ['generate_text' => 1, 'summarise_text' => 0, 'explain_text' => 1, 'generate_image' => 1]);
        $instance = $this->org_instance($companyid, ['summarise_text']);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($companyid), $this->ai_limits_response($companyid),
            $this->ai_limits_response($companyid));
        ai\company_ai::sync_modules($companyid);

        // While summarising is blocked, a teacher switches text generation off in the page and summarising on in the forum;
        // the activity update runs the synchronisation again.
        $this->teacher_sets((int) $page->cmid,
            ['generate_text' => 0, 'summarise_text' => 0, 'explain_text' => 1, 'generate_image' => 1]);
        $this->teacher_sets((int) $forum->cmid,
            ['generate_text' => 1, 'summarise_text' => 1, 'explain_text' => 1, 'generate_image' => 1]);
        ai\company_ai::sync_modules($companyid);
        $this->assertSame(0, $this->actions_of((int) $forum->cmid)['summarise_text'], 'Still blocked');

        $this->switch_off($instance, []);
        ai\company_ai::sync_modules($companyid);
        $this->assertSame(['generate_text' => 0, 'summarise_text' => 1, 'explain_text' => 1, 'generate_image' => 1],
            $this->actions_of((int) $page->cmid), 'Only the plugin\'s own switch-off is undone');
        $this->assertSame(['generate_text' => 1, 'summarise_text' => 1, 'explain_text' => 1, 'generate_image' => 1],
            $this->actions_of((int) $forum->cmid), 'The teacher\'s newer choice wins over the value before the restriction');
        $this->assertSame(0, $DB->count_records('local_peermind_aimodule'));
    }

    public function test_activities_recorded_before_forced_actions_were_tracked_are_released(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        [$companyid, $course] = $this->company_with_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        // An earlier plugin version switched summarising off and recorded only the original (unset) value.
        $this->teacher_sets((int) $page->cmid,
            ['generate_text' => 1, 'summarise_text' => 0, 'explain_text' => 1, 'generate_image' => 1]);
        $DB->insert_record('local_peermind_aimodule', (object) ['cmid' => $page->cmid, 'companyid' => $companyid,
            'previousvalue' => null, 'timecreated' => time()]);
        $this->org_instance($companyid);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($companyid));

        $this->assertSame(1, ai\company_ai::sync_modules($companyid));
        $this->assertNull($this->actions_of((int) $page->cmid));
        $this->assertSame(0, $DB->count_records('local_peermind_aimodule'));
    }

    public function test_child_activities_and_courses_follow_the_parent_organization(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        $parentid = $this->create_test_company();
        [$childid, $course] = $this->company_with_course();
        $DB->set_field('local_iomad_companies', 'parentid', $parentid, ['id' => $childid]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $parent = $this->org_instance($parentid, ['explain_text']);
        $this->org_instance($childid);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($childid, $parentid), $this->ai_limits_response($parentid),
            $this->ai_limits_response($childid, $parentid), $this->ai_limits_response($parentid));

        ai\company_ai::sync_modules($childid);
        $this->assertSame(['generate_text' => 1, 'summarise_text' => 1, 'explain_text' => 0, 'generate_image' => 1],
            $this->actions_of((int) $page->cmid), 'An action the parent switched off is hidden in the child');

        \core\di::get(\core_ai\manager::class)->disable_provider_instance($parent);
        ai\company_ai::sync_courses($childid);
        $this->assertEquals(0, $DB->get_field('course', 'enableaitools', ['id' => $course->id]),
            'The child\'s courses lose AI tools when the parent switches AI off');
        $this->assertSame(0, $mock->count(), 'The parent relationship was read from Peer Mind each time');
    }

    public function test_changes_of_a_parent_reach_its_child_organizations(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        $parentid = $this->create_test_company();
        [$childid, $course] = $this->company_with_course();
        $DB->set_field('local_iomad_companies', 'parentid', $parentid, ['id' => $childid]);
        $parent = $this->org_instance($parentid);
        $this->org_instance($childid);
        \core\di::get(\core_ai\manager::class)->disable_provider_instance($parent);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append($this->ai_limits_response($childid, $parentid), $this->ai_limits_response($parentid));

        ai\company_ai::sync_tree($parentid);

        $this->assertEquals(0, $DB->get_field('course', 'enableaitools', ['id' => $course->id]));
        $this->assertSame(0, $mock->count());
    }

    public function test_unknown_limits_switch_ai_tools_off_and_fail_explicitly(): void {
        global $DB;
        $this->resetAfterTest();
        $this->configure_peermind();
        [$companyid, $course] = $this->company_with_course();
        $DB->set_field('course', 'enableaitools', 1, ['id' => $course->id]);
        $this->org_instance($companyid);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $mock->append(new Response(503));

        try {
            ai\company_ai::sync_courses($companyid);
            $this->fail('Expected the unanswered parent relationship to be reported');
        } catch (peermind_exception $e) {
            $this->assertSame('peermindunavailable', $e->errorcode);
        }
        $this->assertEquals(0, $DB->get_field('course', 'enableaitools', ['id' => $course->id]),
            'AI tools are switched off while the limits cannot be determined');
    }
}
