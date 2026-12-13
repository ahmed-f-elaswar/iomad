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

use local_peermind\event\breakglass_closed;
use local_peermind\event\breakglass_opened;
use moodle_exception;

/**
 * Break-glass sessions: organization-scoped, time-limited site administrator access, opened only from the CLI.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class breakglass {
    /** @var int Minimum reason length, so every session has a meaningful justification. */
    private const MIN_REASON_LENGTH = 10;

    /**
     * Open a session.
     *
     * @param int $userid Site administrator.
     * @param int $companyid
     * @param string $reason
     * @param int $minutes
     * @return \stdClass The session record.
     */
    public static function open(int $userid, int $companyid, string $reason, int $minutes): \stdClass {
        global $DB;
        $max = (int) get_config('local_peermind', 'breakglassmaxminutes') ?: 120;
        $reason = trim($reason);
        if (!is_siteadmin($userid)) {
            throw new moodle_exception('breakglassnotadmin', 'local_peermind');
        }
        if (!company::exists($companyid)) {
            throw new moodle_exception('unknowncompany', 'local_peermind', '', $companyid);
        }
        if (\core_text::strlen($reason) < self::MIN_REASON_LENGTH) {
            throw new moodle_exception('breakglassreasonrequired', 'local_peermind', '', self::MIN_REASON_LENGTH);
        }
        if ($minutes < 1 || $minutes > $max) {
            throw new moodle_exception('breakglassduration', 'local_peermind', '', $max);
        }
        self::close_expired();
        if (self::active_for_user($userid)) {
            throw new moodle_exception('breakglassalreadyopen', 'local_peermind');
        }
        $now = \core\di::get(\core\clock::class)->time();
        $session = (object) [
            'userid' => $userid,
            'companyid' => $companyid,
            'reason' => $reason,
            'timecreated' => $now,
            'timeexpires' => $now + $minutes * MINSECS,
            'timeclosed' => null,
            'closedreason' => null,
        ];
        $session->id = $DB->insert_record('local_peermind_breakglass', $session);
        breakglass_opened::create([
            'context' => \context_system::instance(),
            'objectid' => $session->id,
            'relateduserid' => $userid,
            'other' => ['companyid' => $companyid, 'timeexpires' => $session->timeexpires],
        ])->trigger();
        audit::record('break_glass_opened', $companyid, $userid, $reason,
            ['sessionId' => (int) $session->id, 'expiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', $session->timeexpires)]);
        return $session;
    }

    /**
     * Close a session.
     *
     * @param int $id
     * @param string $reason manual or expired.
     * @return bool False when already closed.
     */
    public static function close(int $id, string $reason = 'manual'): bool {
        global $DB;
        $session = $DB->get_record('local_peermind_breakglass', ['id' => $id], '*', MUST_EXIST);
        if ($session->timeclosed !== null) {
            return false;
        }
        $session->timeclosed = \core\di::get(\core\clock::class)->time();
        $session->closedreason = $reason;
        $DB->update_record('local_peermind_breakglass', $session);
        breakglass_closed::create([
            'context' => \context_system::instance(),
            'objectid' => $session->id,
            'relateduserid' => $session->userid,
            'other' => ['companyid' => $session->companyid, 'closedreason' => $reason],
        ])->trigger();
        audit::record('break_glass_closed', (int) $session->companyid, (int) $session->userid, null,
            ['sessionId' => (int) $session->id, 'closedReason' => $reason]);
        return true;
    }

    /**
     * Close every session past its expiry.
     *
     * @return int Number closed.
     */
    public static function close_expired(): int {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        $ids = $DB->get_fieldset_select('local_peermind_breakglass', 'id', 'timeclosed IS NULL AND timeexpires <= ?', [$now]);
        foreach ($ids as $id) {
            self::close((int) $id, 'expired');
        }
        return count($ids);
    }

    /**
     * The open, unexpired session of a user, if any.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function active_for_user(int $userid): ?\stdClass {
        global $DB;
        $now = \core\di::get(\core\clock::class)->time();
        $sessions = $DB->get_records_select('local_peermind_breakglass',
            'userid = ? AND timeclosed IS NULL AND timeexpires > ?', [$userid, $now], 'timecreated DESC', '*', 0, 1);
        return $sessions ? reset($sessions) : null;
    }
}
