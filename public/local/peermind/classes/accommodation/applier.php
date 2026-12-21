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

namespace local_peermind\accommodation;

use context_module;
use local_peermind\company;
use local_peermind\event\foreign_override_change_detected;
use local_peermind\peermind_client;
use local_peermind\peermind_exception;
use moodle_exception;

/**
 * Applies Peer Mind accommodations as IOMAD quiz overrides and assignment extensions.
 *
 * The plugin owns only overrides it wrote (tracked in local_peermind_override). Overrides changed or created
 * by anyone else are reported and never overwritten.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class applier {
    /** @var string Tracking status: the plugin wrote this override and it is unchanged. */
    public const STATUS_APPLIED = 'applied';
    /** @var string Tracking status: another override or change blocks the accommodation. */
    public const STATUS_CONFLICT = 'conflict';

    /** @var bool True while the plugin itself writes, so observers ignore its own events. */
    private static bool $writing = false;

    /** @var peermind_client */
    private peermind_client $client;

    /**
     * Constructor.
     *
     * @param peermind_client|null $client
     */
    public function __construct(?peermind_client $client = null) {
        $this->client = $client ?? new peermind_client();
    }

    /**
     * Whether the plugin is currently writing an override.
     *
     * @return bool
     */
    public static function is_writing(): bool {
        return self::$writing;
    }

    /**
     * Recalculate one user's overrides in one company.
     *
     * A user who is no longer a current member of the company (unassigned or suspended there) has no accommodation in
     * it: Peer Mind is not asked and only the plugin's own overrides are withdrawn (see withdraw_user()).
     *
     * @param int $userid
     * @param int $companyid
     * @param int|null $courseid Limit to one course.
     * @return array[] Per-activity results: cmid, modname, outcome, message.
     * @throws peermind_exception When Peer Mind cannot provide the accommodations; nothing is written then.
     */
    public function recalculate_user(int $userid, int $companyid, ?int $courseid = null): array {
        global $CFG;
        require_once($CFG->dirroot . '/lib/enrollib.php');

        if (!company::exists($companyid)) {
            throw new moodle_exception('unknowncompany', 'local_peermind', '', $companyid);
        }
        if (!company::is_current_member($userid, $companyid)) {
            return $this->withdraw_user($userid, $companyid, $courseid);
        }
        try {
            $approvals = $this->client->get_accommodations($userid, $companyid);
        } catch (peermind_exception $e) {
            failures::record($userid, $companyid, $courseid ?? 0, $e->errorcode, $e->getMessage());
            throw $e;
        }
        $effective = calculator::effective($approvals, \core\di::get(\core\clock::class)->time());

        $companycourses = company::course_ids($companyid);
        $results = [];
        $courses = [];
        foreach (enrol_get_all_users_courses($userid, false, 'id') as $course) {
            if (!in_array((int) $course->id, $companycourses, true) || ($courseid && $course->id != $courseid)) {
                continue;
            }
            $modinfo = get_fast_modinfo($course->id, -1);
            foreach (['quiz', 'assign'] as $modname) {
                foreach ($modinfo->get_instances_of($modname) as $cm) {
                    if ($cm->deletioninprogress) {
                        continue;
                    }
                    $results[] = $this->apply($cm, $userid, $companyid, $effective);
                    $courses[(int) $cm->id] = (int) $course->id;
                }
            }
        }
        self::settle($userid, $companyid, $courseid, $results, $courses);
        return $results;
    }

    /**
     * Withdraw the plugin's own overrides of a user who is no longer a current member of a company.
     *
     * Overrides and extensions the plugin wrote and nobody changed are removed; changed ones are reported as conflicts
     * and kept. Other overrides are never touched, and Peer Mind is not asked.
     *
     * @param int $userid
     * @param int $companyid
     * @param int|null $courseid Limit to one course.
     * @return array[] Per-activity results, as from recalculate_user().
     */
    public function withdraw_user(int $userid, int $companyid, ?int $courseid = null): array {
        global $DB;
        $none = calculator::effective([], 0);
        $results = [];
        $courses = [];
        $tracks = $DB->get_records('local_peermind_override', ['userid' => $userid, 'companyid' => $companyid], 'cmid');
        foreach ($tracks as $track) {
            $cm = get_coursemodule_from_id('', $track->cmid);
            if (!$cm) {
                // The activity was deleted with its overrides.
                $DB->delete_records('local_peermind_override', ['id' => $track->id]);
                continue;
            }
            if (($courseid && (int) $cm->course !== $courseid) || $cm->deletioninprogress) {
                continue;
            }
            $results[] = $this->apply(get_fast_modinfo($cm->course, -1)->get_cm($cm->id), $userid, $companyid, $none);
            $courses[(int) $cm->id] = (int) $cm->course;
        }
        self::settle($userid, $companyid, $courseid, $results, $courses);
        return $results;
    }

    /**
     * Apply the accommodation to one activity; any error becomes a `failed` result.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $companyid
     * @param array $effective
     * @return array Result: cmid, modname, outcome, message.
     */
    private function apply(\cm_info $cm, int $userid, int $companyid, array $effective): array {
        try {
            [$outcome, $message] = $cm->modname === 'quiz'
                ? $this->apply_quiz($cm, $userid, $companyid, $effective)
                : $this->apply_assign($cm, $userid, $companyid, $effective);
        } catch (\Throwable $e) {
            [$outcome, $message] = ['failed', $e->getMessage()];
        }
        return ['cmid' => (int) $cm->id, 'modname' => $cm->modname, 'outcome' => $outcome, 'message' => $message];
    }

    /**
     * Keep the failure records in line with a recalculation that got an answer from Peer Mind: one record per course
     * with failed activities. A recalculation of every course clears the user's other records in the company; one of a
     * single course clears only that course's record, so failures elsewhere stay visible.
     *
     * @param int $userid
     * @param int $companyid
     * @param int|null $courseid The course recalculated, or null for every course.
     * @param array[] $results
     * @param int[] $courses Course of each result's course module.
     */
    private static function settle(int $userid, int $companyid, ?int $courseid, array $results, array $courses): void {
        $failed = [];
        foreach ($results as $result) {
            if ($result['outcome'] === 'failed') {
                $failed[$courses[$result['cmid']]][] = "cm {$result['cmid']}: {$result['message']}";
            }
        }
        failures::clear($userid, $companyid, $courseid, array_keys($failed));
        foreach ($failed as $failedcourse => $messages) {
            failures::record($userid, $companyid, $failedcourse, 'activitywritefailed', implode('; ', $messages));
        }
    }

    /**
     * Apply the accommodation to one quiz.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $companyid
     * @param array $effective
     * @return array [outcome, message]
     */
    private function apply_quiz(\cm_info $cm, int $userid, int $companyid, array $effective): array {
        global $DB;
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $quiz->cmid = $cm->id;
        // Each set user override field replaces the group overrides' value, so derived values start from the user's
        // access with group overrides applied. The manager drops form values equal to the quiz it is given, so it
        // gets that access too: a derived value equal to the quiz's own setting is still stored.
        $access = calculator::group_access($quiz, self::group_overrides($quiz, $userid));
        $desired = calculator::quiz($access, $effective);
        $wanted = $desired['timelimit'] !== null || $desired['timeclose'] !== null;
        $existing = $DB->get_record('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $userid]) ?: null;
        $track = $DB->get_record('local_peermind_override', ['cmid' => $cm->id, 'userid' => $userid]) ?: null;
        $manager = new \mod_quiz\local\override_manager($access, context_module::instance($cm->id));

        if ($track && !$existing) {
            if ($track->status === self::STATUS_APPLIED) {
                $this->report($cm, $userid, $companyid, 'removedbyothers');
            }
            $DB->delete_records('local_peermind_override', ['id' => $track->id]);
            $track = null;
        }

        if ($track && $track->status === self::STATUS_APPLIED) {
            if (!self::quiz_matches($existing, $track)) {
                return $this->conflict($cm, $userid, $companyid, $track, 'changedbyothers', (int) $existing->id);
            }
            if (!$wanted) {
                $this->write(fn() => $manager->delete_overrides([$existing]));
                $DB->delete_records('local_peermind_override', ['id' => $track->id]);
                return ['removed', ''];
            }
            if (self::same($existing->timelimit, $desired['timelimit']) && self::same($existing->timeclose, $desired['timeclose'])) {
                return ['unchanged', ''];
            }
            $this->write(fn() => $manager->save_override(self::quiz_formdata($userid, $desired, (int) $existing->id)));
            $this->track($track, $cm, $userid, $companyid, self::STATUS_APPLIED, (int) $existing->id, $desired, null, null);
            return ['updated', ''];
        }

        if ($existing) {
            if (self::changed_by_others($track, (int) $existing->id)) {
                // The changed override may still hold derived values: it stays reported, also after a withdrawal.
                return $this->conflict($cm, $userid, $companyid, $track, 'changedbyothers', (int) $existing->id);
            }
            if (!$wanted) {
                if ($track) {
                    $DB->delete_records('local_peermind_override', ['id' => $track->id]);
                }
                return ['none', ''];
            }
            return $this->conflict($cm, $userid, $companyid, $track, 'foreignoverride', (int) $existing->id);
        }

        if ($track) {
            $DB->delete_records('local_peermind_override', ['id' => $track->id]);
            $track = null;
        }
        if (!$wanted) {
            return ['none', ''];
        }
        $id = $this->write(fn() => $manager->save_override(self::quiz_formdata($userid, $desired, null)));
        $this->track(null, $cm, $userid, $companyid, self::STATUS_APPLIED, (int) $id, $desired, null, null);
        return ['created', ''];
    }

    /**
     * Apply the accommodation to one assignment as a user extension.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $companyid
     * @param array $effective
     * @return array [outcome, message]
     */
    private function apply_assign(\cm_info $cm, int $userid, int $companyid, array $effective): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $assign = new \assign(context_module::instance($cm->id), $cm, $cm->get_course());
        $desired = calculator::assign_extension($assign->get_instance(), $effective);
        $flags = $assign->get_user_flags($userid, false);
        $current = $flags ? (int) $flags->extensionduedate : 0;
        $track = $DB->get_record('local_peermind_override', ['cmid' => $cm->id, 'userid' => $userid]) ?: null;

        if ($track && $track->status === self::STATUS_APPLIED) {
            if ($current === 0) {
                $this->report($cm, $userid, $companyid, 'removedbyothers');
                $DB->delete_records('local_peermind_override', ['id' => $track->id]);
                $track = null;
            } else if ($current !== (int) $track->extensionduedate) {
                return $this->conflict($cm, $userid, $companyid, $track, 'changedbyothers', null);
            } else if ($desired === null) {
                $this->save_extension($assign, $userid, 0);
                $DB->delete_records('local_peermind_override', ['id' => $track->id]);
                return ['removed', ''];
            } else if ($desired === $current) {
                return ['unchanged', ''];
            } else {
                $this->save_extension($assign, $userid, $desired);
                $this->track($track, $cm, $userid, $companyid, self::STATUS_APPLIED, null, null, $desired, null);
                return ['updated', ''];
            }
        }

        if ($current > 0) {
            if (self::changed_by_others($track, null)) {
                // The changed extension may still hold the derived date: it stays reported, also after a withdrawal.
                return $this->conflict($cm, $userid, $companyid, $track, 'changedbyothers', null);
            }
            if ($desired === null) {
                if ($track) {
                    $DB->delete_records('local_peermind_override', ['id' => $track->id]);
                }
                return ['none', ''];
            }
            return $this->conflict($cm, $userid, $companyid, $track, 'foreignextension', null);
        }

        if ($track) {
            $DB->delete_records('local_peermind_override', ['id' => $track->id]);
            $track = null;
        }
        if ($desired === null) {
            return ['none', ''];
        }
        $this->save_extension($assign, $userid, $desired);
        $this->track(null, $cm, $userid, $companyid, self::STATUS_APPLIED, null, null, $desired, null);
        return ['created', ''];
    }

    /**
     * Save an assignment extension, failing explicitly when IOMAD refuses it.
     *
     * Core requires mod/assign:grantextension of the account running the recalculation (the Peer Mind service account
     * for the web service); it is checked first so that its absence is reported as such.
     *
     * @param \assign $assign
     * @param int $userid
     * @param int $duedate 0 removes the extension.
     */
    private function save_extension(\assign $assign, int $userid, int $duedate): void {
        if (!has_capability('mod/assign:grantextension', $assign->get_context())) {
            throw new moodle_exception('grantextensionrequired', 'local_peermind');
        }
        $saved = $this->write(fn() => $assign->save_user_extension($userid, $duedate));
        if (!$saved) {
            throw new moodle_exception('extensionrefused', 'local_peermind');
        }
    }

    /**
     * Run a write while flagged as the plugin's own change.
     *
     * @param callable $write
     * @return mixed
     */
    private function write(callable $write): mixed {
        self::$writing = true;
        try {
            return $write();
        } finally {
            self::$writing = false;
        }
    }

    /**
     * Record a conflict (reported once per new reason) and return the outcome.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $companyid
     * @param \stdClass|null $track
     * @param string $reason
     * @param int|null $overrideid
     * @return array
     */
    private function conflict(\cm_info $cm, int $userid, int $companyid, ?\stdClass $track, string $reason,
            ?int $overrideid): array {
        if (!$track || $track->status !== self::STATUS_CONFLICT || $track->conflict !== $reason) {
            $this->report($cm, $userid, $companyid, $reason);
        }
        $this->track($track, $cm, $userid, $companyid, self::STATUS_CONFLICT, $overrideid,
            $track ? ['timelimit' => $track->timelimit, 'timeclose' => $track->timeclose] : null,
            $track ? $track->extensionduedate : null, $reason);
        return ['conflict', get_string('conflict_' . $reason, 'local_peermind')];
    }

    /**
     * Trigger the foreign change report event.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param int $companyid
     * @param string $reason
     */
    private function report(\cm_info $cm, int $userid, int $companyid, string $reason): void {
        foreign_override_change_detected::create([
            'context' => context_module::instance($cm->id),
            'relateduserid' => $userid,
            'other' => ['companyid' => $companyid, 'modname' => $cm->modname, 'reason' => $reason],
        ])->trigger();
    }

    /**
     * Insert or update the tracking record.
     *
     * @param \stdClass|null $track
     * @param \cm_info $cm
     * @param int $userid
     * @param int $companyid
     * @param string $status
     * @param int|null $overrideid
     * @param array|null $quizvalues
     * @param int|null $extension
     * @param string|null $conflict
     */
    private function track(?\stdClass $track, \cm_info $cm, int $userid, int $companyid, string $status, ?int $overrideid,
            ?array $quizvalues, ?int $extension, ?string $conflict): void {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        $record = (object) [
            'userid' => $userid,
            'companyid' => $companyid,
            'cmid' => $cm->id,
            'modname' => $cm->modname,
            'overrideid' => $overrideid,
            'timelimit' => $quizvalues['timelimit'] ?? null,
            'timeclose' => $quizvalues['timeclose'] ?? null,
            'extensionduedate' => $extension,
            'status' => $status,
            'conflict' => $conflict,
            'timemodified' => $now,
        ];
        if ($track) {
            $record->id = $track->id;
            $DB->update_record('local_peermind_override', $record);
        } else {
            $record->timecreated = $now;
            $DB->insert_record('local_peermind_override', $record);
        }
    }

    /**
     * Form data for the quiz override manager.
     *
     * @param int $userid
     * @param array $desired
     * @param int|null $id
     * @return array
     */
    private static function quiz_formdata(int $userid, array $desired, ?int $id): array {
        $data = [
            'userid' => $userid,
            'timelimit' => $desired['timelimit'],
            'timeclose' => $desired['timeclose'],
            'reason' => get_string('overridereason', 'local_peermind'),
            'reasonformat' => FORMAT_PLAIN,
        ];
        if ($id) {
            $data['id'] = $id;
        }
        return $data;
    }

    /**
     * The quiz overrides of the user's groups in the quiz's course.
     *
     * @param \stdClass $quiz
     * @param int $userid
     * @return \stdClass[]
     */
    private static function group_overrides(\stdClass $quiz, int $userid): array {
        global $DB;
        $groups = groups_get_user_groups((int) $quiz->course, $userid)[0] ?? [];
        if (!$groups) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($groups), SQL_PARAMS_NAMED);
        return $DB->get_records_select('quiz_overrides', "quiz = :quiz AND groupid $insql", $params + ['quiz' => $quiz->id],
            '', 'id, timelimit, timeclose');
    }

    /**
     * Whether the tracking record is a plugin write that someone else changed and that still exists.
     *
     * @param \stdClass|null $track
     * @param int|null $overrideid The existing quiz override, or null for an assignment extension.
     * @return bool
     */
    private static function changed_by_others(?\stdClass $track, ?int $overrideid): bool {
        return $track !== null && $track->status === self::STATUS_CONFLICT && $track->conflict === 'changedbyothers'
            && ($overrideid === null || (int) $track->overrideid === $overrideid);
    }

    /**
     * Whether an existing quiz override is still exactly what the plugin wrote.
     *
     * @param \stdClass $existing
     * @param \stdClass $track
     * @return bool
     */
    private static function quiz_matches(\stdClass $existing, \stdClass $track): bool {
        return (int) $existing->id === (int) $track->overrideid
            && self::same($existing->timelimit, $track->timelimit)
            && self::same($existing->timeclose, $track->timeclose)
            && $existing->timeopen === null
            && $existing->attempts === null
            && ($existing->password === null || $existing->password === '');
    }

    /**
     * Compare nullable integer values from the database.
     *
     * @param mixed $a
     * @param mixed $b
     * @return bool
     */
    private static function same(mixed $a, mixed $b): bool {
        return ($a === null || $a === '') ? ($b === null || $b === '') : ($b !== null && $b !== '' && (int) $a === (int) $b);
    }
}
