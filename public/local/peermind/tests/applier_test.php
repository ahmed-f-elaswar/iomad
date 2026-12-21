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

use GuzzleHttp\Psr7\Response;
use local_peermind\accommodation\applier;
use local_peermind\task\recalculate_module;
use local_peermind\task\recalculate_user;

/**
 * Applying accommodations to quizzes and assignments, observers and retry tasks.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_peermind\accommodation\applier
 * @covers     \local_peermind\observer
 * @covers     \local_peermind\task\recalculate_user
 * @covers     \local_peermind\task\recalculate_module
 */
final class applier_test extends \advanced_testcase {
    use test\helper_trait;

    /** @var int */
    private int $companyid;
    /** @var \stdClass */
    private \stdClass $course;
    /** @var \stdClass */
    private \stdClass $student;
    /** @var \stdClass */
    private \stdClass $quiz;
    /** @var \stdClass */
    private \stdClass $untimed;
    /** @var \stdClass */
    private \stdClass $assign;
    /** @var int */
    private int $close;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->configure_peermind();
        $this->companyid = $this->create_test_company();
        $this->course = $this->getDataGenerator()->create_course();
        $this->add_company_course($this->companyid, (int) $this->course->id);
        $this->student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'student');
        $this->add_company_user($this->companyid, (int) $this->student->id);
        $this->close = time() + WEEKSECS;
        $this->quiz = $this->getDataGenerator()->create_module('quiz',
            ['course' => $this->course->id, 'timelimit' => 600, 'timeclose' => $this->close]);
        $this->untimed = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id]);
        $this->assign = $this->getDataGenerator()->create_module('assign',
            ['course' => $this->course->id, 'duedate' => $this->close]);
    }

    /**
     * Mock Peer Mind answering with the given approvals.
     *
     * @param array ...$responses Approval lists or Response objects, one per request.
     */
    private function peermind(array|Response ...$responses): void {
        ['mock' => $mock] = $this->get_mocked_http_client();
        foreach ($responses as $response) {
            $mock->append($response instanceof Response ? $response
                : $this->accommodations_response((int) $this->student->id, $this->companyid, $response));
        }
    }

    /**
     * The student's quiz override, or false.
     *
     * @param \stdClass $quiz
     * @return \stdClass|false
     */
    private function override(\stdClass $quiz): \stdClass|false {
        global $DB;
        return $DB->get_record('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $this->student->id]);
    }

    /**
     * The student's assignment extension.
     *
     * @return int
     */
    private function extension(): int {
        global $DB;
        return (int) $DB->get_field('assign_user_flags', 'extensionduedate',
            ['assignment' => $this->assign->id, 'userid' => $this->student->id]);
    }

    /**
     * Run the queued adhoc tasks, and the tasks they queue, as cron would.
     *
     * @return string Their output.
     */
    private function run_tasks(): string {
        global $DB;
        ob_start();
        try {
            for ($i = 0; $i < 3 && $DB->record_exists('task_adhoc', []); $i++) {
                $this->runAdhocTasks();
            }
        } finally {
            $output = ob_get_clean();
        }
        return $output;
    }

    public function test_applies_largest_accommodation_to_timed_quiz_dates_and_assignment(): void {
        $this->peermind([$this->approval(50, 86400), $this->approval(20, 172800)]);

        $results = (new applier())->recalculate_user((int) $this->student->id, $this->companyid);

        $override = $this->override($this->quiz);
        $this->assertEquals(900, $override->timelimit);
        $this->assertEquals($this->close + 172800, $override->timeclose);
        $this->assertNull($override->timeopen);
        $this->assertFalse($this->override($this->untimed), 'Untimed, undated quizzes get no override');
        $this->assertSame($this->close + 172800, $this->extension());
        $outcomes = array_column($results, 'outcome', 'cmid');
        $this->assertSame('created', $outcomes[$this->quiz->cmid]);
        $this->assertSame('none', $outcomes[$this->untimed->cmid]);
        $this->assertSame('created', $outcomes[$this->assign->cmid]);
    }

    public function test_recalculation_updates_then_removes_only_its_own_overrides(): void {
        global $DB;
        $this->peermind([$this->approval(50, 86400)], [$this->approval(100, 86400)], []);
        $applier = new applier();
        $applier->recalculate_user((int) $this->student->id, $this->companyid);

        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertEquals(1200, $this->override($this->quiz)->timelimit);

        $results = $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertFalse($this->override($this->quiz));
        $this->assertSame(0, $this->extension());
        $this->assertSame(0, $DB->count_records('local_peermind_override'));
        $this->assertSame('removed', array_column($results, 'outcome', 'cmid')[$this->quiz->cmid]);
    }

    public function test_override_changed_by_someone_else_is_reported_not_overwritten(): void {
        global $DB;
        $this->peermind([$this->approval(50, null)], [$this->approval(100, null)]);
        $applier = new applier();
        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $DB->set_field('quiz_overrides', 'timelimit', 1500, ['id' => $this->override($this->quiz)->id]);

        $sink = $this->redirectEvents();
        $results = $applier->recalculate_user((int) $this->student->id, $this->companyid);

        $this->assertEquals(1500, $this->override($this->quiz)->timelimit);
        $this->assertSame('conflict', array_column($results, 'outcome', 'cmid')[$this->quiz->cmid]);
        $this->assertSame('conflict', $DB->get_field('local_peermind_override', 'status', ['cmid' => $this->quiz->cmid]));
        $reports = array_filter($sink->get_events(), fn($e) => $e instanceof event\foreign_override_change_detected);
        $this->assertCount(1, $reports);
        $this->assertSame('changedbyothers', reset($reports)->other['reason']);
    }

    public function test_existing_teacher_override_and_extension_are_not_overwritten(): void {
        $quiz = $this->quiz;
        $manager = new \mod_quiz\local\override_manager($quiz, \context_module::instance($quiz->cmid));
        $manager->save_override(['userid' => $this->student->id, 'attempts' => 3]);
        $cm = get_coursemodule_from_instance('assign', $this->assign->id);
        $assign = new \assign(\context_module::instance($cm->id), $cm, $this->course);
        $assign->save_user_extension($this->student->id, $this->close + 10);
        $this->peermind([$this->approval(50, 3600)]);

        $results = (new applier())->recalculate_user((int) $this->student->id, $this->companyid);

        $override = $this->override($this->quiz);
        $this->assertNull($override->timelimit);
        $this->assertEquals(3, $override->attempts);
        $this->assertSame($this->close + 10, $this->extension());
        $outcomes = array_column($results, 'outcome', 'cmid');
        $this->assertSame('conflict', $outcomes[$this->quiz->cmid]);
        $this->assertSame('conflict', $outcomes[$this->assign->cmid]);
    }

    public function test_override_deleted_by_someone_else_is_recreated_and_reported(): void {
        global $DB;
        $this->peermind([$this->approval(50, null)], [$this->approval(50, null)]);
        $applier = new applier();
        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $DB->delete_records('quiz_overrides', ['quiz' => $this->quiz->id]);

        $sink = $this->redirectEvents();
        $results = $applier->recalculate_user((int) $this->student->id, $this->companyid);

        $this->assertEquals(900, $this->override($this->quiz)->timelimit);
        $this->assertSame('created', array_column($results, 'outcome', 'cmid')[$this->quiz->cmid]);
        $reasons = array_map(fn($e) => $e->other['reason'],
            array_filter($sink->get_events(), fn($e) => $e instanceof event\foreign_override_change_detected));
        $this->assertContains('removedbyothers', $reasons);
    }

    public function test_peermind_failure_writes_nothing_and_is_recorded_until_success(): void {
        global $DB;
        $this->peermind(new Response(503), [$this->approval(50, null)]);
        $applier = new applier();
        try {
            $applier->recalculate_user((int) $this->student->id, $this->companyid);
            $this->fail('Expected a peermind_exception');
        } catch (peermind_exception $e) {
            $this->assertSame('peermindunavailable', $e->errorcode);
        }
        $this->assertFalse($this->override($this->quiz));
        $this->assertSame('peermindunavailable', $DB->get_field('local_peermind_sync', 'errorcode',
            ['userid' => $this->student->id, 'companyid' => $this->companyid]));

        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertSame(0, $DB->count_records('local_peermind_sync'));
    }

    public function test_departed_users_lose_only_their_unchanged_plugin_overrides_without_asking_peermind(): void {
        global $DB;
        $this->peermind([$this->approval(50, DAYSECS)]);
        $applier = new applier();
        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        // A teacher changes the extension and gives the student an override of their own in another quiz.
        $cm = get_coursemodule_from_instance('assign', $this->assign->id);
        (new \assign(\context_module::instance($cm->id), $cm, $this->course))
            ->save_user_extension($this->student->id, $this->close + 5 * DAYSECS);
        $teacherquiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id, 'timelimit' => 300]);
        (new \mod_quiz\local\override_manager($teacherquiz, \context_module::instance($teacherquiz->cmid)))
            ->save_override(['userid' => $this->student->id, 'attempts' => 2]);

        // The student leaves the company; Peer Mind is not asked (no response is queued).
        $DB->delete_records('local_iomad_company_users', ['userid' => $this->student->id, 'companyid' => $this->companyid]);
        ['mock' => $mock] = $this->get_mocked_http_client();
        $results = $applier->recalculate_user((int) $this->student->id, $this->companyid);

        $outcomes = array_column($results, 'outcome', 'cmid');
        $this->assertSame('removed', $outcomes[$this->quiz->cmid]);
        $this->assertFalse($this->override($this->quiz));
        $this->assertSame('conflict', $outcomes[$this->assign->cmid], 'The changed extension is reported, not removed');
        $this->assertSame($this->close + 5 * DAYSECS, $this->extension());
        $this->assertArrayNotHasKey($teacherquiz->cmid, $outcomes, 'Overrides the plugin never wrote are not looked at');
        $this->assertEquals(2, $this->override($teacherquiz)->attempts);
        $this->assertSame(0, $mock->count());
        $this->assertSame(['changedbyothers'], $DB->get_fieldset_select('local_peermind_override', 'conflict', 'userid = ?',
            [$this->student->id]));
    }

    public function test_company_departure_and_return_events_withdraw_and_restore_overrides(): void {
        global $DB;
        $this->peermind([$this->approval(50, DAYSECS)]);
        (new applier())->recalculate_user((int) $this->student->id, $this->companyid);
        $DB->delete_records('task_adhoc');
        $context = \local_iomad\custom_context\context_company::instance($this->companyid);
        $other = ['userid' => $this->student->id, 'companyname' => 'Org', 'companyid' => $this->companyid];

        // Suspended in the company, as IOMAD's suspend_user service does it.
        \local_iomad\company_user::suspend((int) $this->student->id, $this->companyid);
        \block_iomad_company_admin\event\company_user_suspended::create(['context' => $context,
            'objectid' => $this->student->id, 'userid' => get_admin()->id, 'other' => $other])->trigger();
        $this->assertMatchesRegularExpression('/quiz: removed/', $this->run_tasks());
        $this->assertFalse($this->override($this->quiz));
        $this->assertSame(0, $this->extension());

        // Unsuspended: recalculated from Peer Mind again.
        \local_iomad\company_user::unsuspend((int) $this->student->id, $this->companyid);
        \block_iomad_company_admin\event\company_user_unsuspended::create(['context' => $context,
            'objectid' => $this->student->id, 'userid' => get_admin()->id, 'other' => $other])->trigger();
        $this->peermind([$this->approval(50, DAYSECS)]);
        $this->run_tasks();
        $this->assertEquals(900, $this->override($this->quiz)->timelimit);
        $this->assertSame($this->close + DAYSECS, $this->extension());

        // Unassigned, as IOMAD's company users page does it (the user is named only as the related user).
        $DB->delete_records('local_iomad_company_users', ['userid' => $this->student->id, 'companyid' => $this->companyid]);
        \block_iomad_company_admin\event\company_user_unassigned::create(['context' => \context_system::instance(),
            'userid' => get_admin()->id, 'objectid' => 0, 'relateduserid' => $this->student->id,
            'other' => ['companyid' => 0, 'companyname' => '', 'usertype' => 0, 'usertypename' => '',
                'oldcompany' => json_encode([])]])->trigger();
        $this->run_tasks();
        $this->assertFalse($this->override($this->quiz));
        $this->assertSame(0, $DB->count_records('local_peermind_override'));

        // Assigned again: recalculated.
        $this->add_company_user($this->companyid, (int) $this->student->id);
        \block_iomad_company_admin\event\company_user_assigned::create(['context' => \context_system::instance(),
            'userid' => get_admin()->id, 'objectid' => $this->companyid, 'relateduserid' => $this->student->id,
            'other' => ['companyid' => $this->companyid, 'companyname' => 'Org', 'usertype' => 0, 'usertypename' => '',
                'oldcompany' => json_encode([])]])->trigger();
        $this->peermind([$this->approval(50, DAYSECS)]);
        $this->run_tasks();
        $this->assertEquals(900, $this->override($this->quiz)->timelimit);
    }

    public function test_withdrawal_after_a_teacher_change_is_reported_as_a_conflict(): void {
        global $DB;
        $this->peermind([$this->approval(50, DAYSECS)], [$this->approval(50, DAYSECS)], [$this->approval(50, DAYSECS)], [],
            []);
        $applier = new applier();
        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        // A teacher lengthens the time limit, keeping the derived close date, and changes the extension.
        $manager = new \mod_quiz\local\override_manager($this->quiz, \context_module::instance($this->quiz->cmid));
        $manager->save_override(['id' => $this->override($this->quiz)->id, 'userid' => $this->student->id,
            'timelimit' => 1500, 'timeclose' => $this->close + DAYSECS]);
        $cm = get_coursemodule_from_instance('assign', $this->assign->id);
        (new \assign(\context_module::instance($cm->id), $cm, $this->course))
            ->save_user_extension($this->student->id, $this->close + 5 * DAYSECS);
        $sink = $this->redirectEvents();
        $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $again = array_column($applier->recalculate_user((int) $this->student->id, $this->companyid), 'outcome', 'cmid');

        $withdrawn = array_column($applier->recalculate_user((int) $this->student->id, $this->companyid), 'outcome', 'cmid');

        $this->assertSame('conflict', $again[$this->quiz->cmid]);
        $this->assertSame('conflict', $withdrawn[$this->quiz->cmid], 'Withdrawal must not report the changed override as done');
        $this->assertSame('conflict', $withdrawn[$this->assign->cmid]);
        $override = $this->override($this->quiz);
        $this->assertEquals(1500, $override->timelimit);
        $this->assertEquals($this->close + DAYSECS, $override->timeclose, 'The derived close date is still in force');
        $this->assertSame($this->close + 5 * DAYSECS, $this->extension());
        $this->assertSame(['changedbyothers', 'changedbyothers'], $DB->get_fieldset_select('local_peermind_override',
            'conflict', 'userid = ? AND status = ?', [$this->student->id, applier::STATUS_CONFLICT]));
        $reports = array_map(fn($e) => $e->other['reason'],
            array_filter($sink->get_events(), fn($e) => $e instanceof event\foreign_override_change_detected));
        $this->assertSame(['changedbyothers', 'changedbyothers'], array_values($reports), 'Each change is reported once');

        // Once the teacher removes their override, nothing of the plugin's is left and the conflict ends.
        $manager->delete_overrides([$override]);
        $outcomes = array_column($applier->recalculate_user((int) $this->student->id, $this->companyid), 'outcome', 'cmid');
        $this->assertSame('none', $outcomes[$this->quiz->cmid]);
        $this->assertFalse($DB->record_exists('local_peermind_override', ['cmid' => $this->quiz->cmid]));
    }

    /**
     * Give the student a group with a quiz group override.
     *
     * @param array $settings Override settings.
     * @param bool $member Whether the student is in the group.
     * @return \stdClass The group.
     */
    private function group_override(array $settings, bool $member = true): \stdClass {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        if ($member) {
            $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        }
        (new \mod_quiz\local\override_manager($this->quiz, \context_module::instance($this->quiz->cmid)))
            ->save_override(['groupid' => $group->id] + $settings);
        return $group;
    }

    /**
     * The student's effective quiz access as core computes it.
     *
     * @return \stdClass
     */
    private function effective_access(): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        return quiz_update_effective_access($DB->get_record('quiz', ['id' => $this->quiz->id]), (int) $this->student->id);
    }

    public function test_derived_quiz_values_start_from_the_students_group_overrides(): void {
        $this->group_override(['timelimit' => 1200, 'timeclose' => $this->close + 2 * DAYSECS]);
        $this->group_override(['timelimit' => 900, 'timeclose' => $this->close + DAYSECS]);
        $this->group_override(['timelimit' => 3000], false);
        $this->peermind([$this->approval(50, DAYSECS)]);

        (new applier())->recalculate_user((int) $this->student->id, $this->companyid);

        $override = $this->override($this->quiz);
        $this->assertEquals(1800, $override->timelimit, 'The most lenient group limit, 1200 s, plus 50 %');
        $this->assertEquals($this->close + 3 * DAYSECS, $override->timeclose, 'The latest group close date plus one day');
        $access = $this->effective_access();
        $this->assertEquals(1800, $access->timelimit);
        $this->assertEquals($this->close + 3 * DAYSECS, $access->timeclose);
    }

    public function test_group_overrides_without_a_limit_or_close_date_are_not_shortened(): void {
        $this->group_override(['timelimit' => 0, 'timeclose' => 0]);
        $this->peermind([$this->approval(50, DAYSECS)]);

        $results = (new applier())->recalculate_user((int) $this->student->id, $this->companyid);

        $this->assertSame('none', array_column($results, 'outcome', 'cmid')[$this->quiz->cmid]);
        $this->assertFalse($this->override($this->quiz));
        $access = $this->effective_access();
        $this->assertEquals(0, $access->timelimit);
        $this->assertEquals(0, $access->timeclose);
    }

    public function test_derived_value_equal_to_the_quiz_setting_is_stored(): void {
        // The group shortens the quiz's 600 s to 500 s; 20 % more is exactly the quiz's own limit.
        $this->group_override(['timelimit' => 500]);
        $this->peermind([$this->approval(20, null)]);

        (new applier())->recalculate_user((int) $this->student->id, $this->companyid);

        $this->assertEquals(600, $this->override($this->quiz)->timelimit);
        $this->assertEquals(600, $this->effective_access()->timelimit);
    }

    public function test_quiz_group_override_and_group_changes_are_followed(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $this->peermind([$this->approval(50, null)]);
        (new applier())->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertEquals(900, $this->override($this->quiz)->timelimit);

        // A teacher extends the group's time limit: the course is recalculated from the new access.
        $DB->delete_records('task_adhoc');
        (new \mod_quiz\local\override_manager($this->quiz, \context_module::instance($this->quiz->cmid)))
            ->save_override(['groupid' => $group->id, 'timelimit' => 1200]);
        $this->peermind([$this->approval(50, null)]);
        $this->assertMatchesRegularExpression('/quiz: updated/', $this->run_tasks());
        $this->assertEquals(1800, $this->override($this->quiz)->timelimit);

        // The student leaves the group, and joins it again.
        groups_remove_member($group->id, $this->student->id);
        $this->peermind([$this->approval(50, null)]);
        $this->run_tasks();
        $this->assertEquals(900, $this->override($this->quiz)->timelimit);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $this->peermind([$this->approval(50, null)]);
        $this->run_tasks();
        $this->assertEquals(1800, $this->override($this->quiz)->timelimit);

        // Deleting the group removes its quiz override without an override event.
        groups_delete_group($group->id);
        $this->peermind([$this->approval(50, null)]);
        $this->run_tasks();
        $this->assertEquals(900, $this->override($this->quiz)->timelimit);
    }

    /**
     * A second company course with an assignment whose extension IOMAD refuses (the student may not submit).
     *
     * @return array [course, context of the assignment, student role id]
     */
    private function course_with_refused_extension(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $this->add_company_course($this->companyid, (int) $course->id);
        $this->getDataGenerator()->enrol_user($this->student->id, $course->id, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => $this->close]);
        $context = \context_module::instance($assign->cmid);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability('mod/assign:submit', CAP_PROHIBIT, $roleid, $context->id);
        accesslib_clear_all_caches_for_unit_testing();
        return [$course, $context, $roleid];
    }

    public function test_a_course_scoped_success_keeps_other_courses_failures(): void {
        global $DB;
        [$other, $context, $roleid] = $this->course_with_refused_extension();
        $this->peermind([$this->approval(50, DAYSECS)], [$this->approval(50, DAYSECS)], [$this->approval(50, DAYSECS)]);
        $applier = new applier();
        $results = $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertContains('failed', array_column($results, 'outcome'));

        $applier->recalculate_user((int) $this->student->id, $this->companyid, (int) $this->course->id);

        $this->assertTrue($DB->record_exists('local_peermind_sync',
            ['userid' => $this->student->id, 'companyid' => $this->companyid]), 'The other course\'s failure stays visible');
        $this->assertEquals([$other->id], $DB->get_fieldset_select('local_peermind_sync', 'courseid', 'userid = ?',
            [$this->student->id]));

        // Once the extension can be written, a recalculation of every course clears it.
        unassign_capability('mod/assign:submit', $roleid, $context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $results = $applier->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertNotContains('failed', array_column($results, 'outcome'));
        $this->assertSame(0, $DB->count_records('local_peermind_sync'));
    }

    public function test_activity_write_failures_are_retried_by_the_task(): void {
        $this->course_with_refused_extension();
        $this->peermind([$this->approval(50, DAYSECS)]);
        $task = new recalculate_user();
        $task->set_custom_data(['userid' => $this->student->id, 'companyid' => $this->companyid, 'courseid' => null]);

        ob_start();
        try {
            $task->execute();
            $this->fail('A failed activity must fail the task so that Moodle retries it');
        } catch (\moodle_exception $e) {
            $this->assertSame('activitywritefailed', $e->errorcode);
        } finally {
            $output = ob_get_clean();
        }
        $this->assertMatchesRegularExpression('/assign: failed/', $output);
    }

    public function test_adhoc_task_rethrows_failures_so_it_is_retried(): void {
        $this->peermind(new Response(503));
        $task = new recalculate_user();
        $task->set_custom_data(['userid' => $this->student->id, 'companyid' => $this->companyid, 'courseid' => null]);
        $this->expectException(peermind_exception::class);
        $task->execute();
    }

    public function test_observers_queue_recalculation_but_ignore_the_plugins_own_writes(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
        $this->peermind([$this->approval(50, 3600)]);
        (new applier())->recalculate_user((int) $this->student->id, $this->companyid);
        $this->assertSame(0, $DB->count_records('task_adhoc'), 'Own writes must not trigger recalculation');

        // A teacher edits the override: a recalculation is queued.
        $quiz = $this->quiz;
        $manager = new \mod_quiz\local\override_manager($quiz, \context_module::instance($quiz->cmid));
        $override = $this->override($this->quiz);
        $manager->save_override(['id' => $override->id, 'userid' => $this->student->id, 'timelimit' => 1000]);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(recalculate_user::class));

        // A quiz setting change queues a module fan-out, which queues the enrolled company member.
        $DB->delete_records('task_adhoc');
        \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('quiz', $this->quiz->cmid))->trigger();
        $tasks = \core\task\manager::get_adhoc_tasks(recalculate_module::class);
        $this->assertCount(1, $tasks);
        reset($tasks)->execute();
        $queued = \core\task\manager::get_adhoc_tasks(recalculate_user::class);
        $this->assertCount(1, $queued);
        $this->assertEquals($this->student->id, reset($queued)->get_custom_data()->userid);
    }
}
