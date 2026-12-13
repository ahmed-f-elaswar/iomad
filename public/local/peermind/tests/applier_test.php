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

    public function test_user_outside_the_company_is_refused_without_calling_peermind(): void {
        $outsider = $this->getDataGenerator()->create_user();
        $this->peermind();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('usernotincompany', 'local_peermind'));
        (new applier())->recalculate_user((int) $outsider->id, $this->companyid);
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
