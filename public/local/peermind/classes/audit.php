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

/**
 * Audit events for Peer Mind (contract section 4a), queued in local_peermind_audit and delivered in order.
 *
 * A row is deleted only after Peer Mind answered `202`; failures keep it queued for the adhoc and scheduled
 * senders, so events are never dropped.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class audit {
    /** @var int Events delivered per flush, so one run stays bounded. */
    private const BATCH = 200;

    /**
     * Queue an event and schedule delivery.
     *
     * @param string $type One of peermind_client::AUDIT_TYPES.
     * @param int|null $companyid
     * @param int|null $actoruserid
     * @param string|null $reason
     * @param array $details
     * @param bool $schedule Queue the adhoc sender.
     */
    public static function record(string $type, ?int $companyid, ?int $actoruserid, ?string $reason, array $details,
            bool $schedule = true): void {
        global $CFG, $DB;
        static $ready = null;
        if (!in_array($type, peermind_client::AUDIT_TYPES, true)) {
            throw new \coding_exception('Unsupported audit event type ' . $type);
        }
        if (in_array($type, ['admin_setting_changed', 'guard_disabled'], true)
                && (during_initial_install() || !empty($CFG->upgraderunning) || (CLI_SCRIPT && (!PHPUNIT_TEST || (defined('PHPUNIT_UTIL') && PHPUNIT_UTIL))))) {
            // Only changes made in the web administration are reported. Install/upgrade scripts write hundreds of
            // defaults from the command line; those stay in the config log.
            return;
        }
        $ready = $ready ?: $DB->get_manager()->table_exists('local_peermind_audit');
        if (!$ready) {
            // Only while the plugin itself is being installed or upgraded.
            debugging("local_peermind: audit queue not installed yet; {$type} not queued", DEBUG_NORMAL);
            return;
        }
        $now = \core\di::get(\core\clock::class)->time();
        $DB->insert_record('local_peermind_audit', (object) [
            'type' => $type,
            'companyid' => $companyid ?: null,
            'actoruserid' => $actoruserid ?: null,
            'reason' => $reason,
            'details' => json_encode((object) $details),
            'timeoccurred' => $now,
            'attempts' => 0,
            'timemodified' => $now,
        ]);
        if ($schedule) {
            \core\task\manager::queue_adhoc_task(new task\send_audit_events(), true);
        }
    }

    /**
     * Deliver queued events oldest first, stopping at the first failure.
     *
     * @param peermind_client|null $client
     * @return int Number delivered.
     * @throws peermind_exception When Peer Mind did not accept an event; it stays queued.
     */
    public static function flush(?peermind_client $client = null): int {
        global $DB;
        $client = $client ?? new peermind_client();
        $sent = 0;
        foreach ($DB->get_records('local_peermind_audit', null, 'id', '*', 0, self::BATCH) as $event) {
            try {
                $client->post_audit_event(self::body($event));
            } catch (peermind_exception $e) {
                $event->attempts++;
                $event->lasterror = \core_text::substr($e->errorcode . ': ' . $e->getMessage(), 0, 255);
                $event->timemodified = \core\di::get(\core\clock::class)->time();
                $DB->update_record('local_peermind_audit', $event);
                throw $e;
            }
            $DB->delete_records('local_peermind_audit', ['id' => $event->id]);
            $sent++;
        }
        return $sent;
    }

    /**
     * Contract body for a queued event.
     *
     * @param \stdClass $event
     * @return array
     */
    public static function body(\stdClass $event): array {
        return [
            'iomadCompanyId' => $event->companyid === null ? null : (int) $event->companyid,
            'type' => $event->type,
            'actorIomadUserId' => $event->actoruserid === null ? null : (int) $event->actoruserid,
            'reason' => $event->reason,
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z', (int) $event->timeoccurred),
            'details' => (object) json_decode($event->details, true),
        ];
    }

    /**
     * Number of events not yet accepted by Peer Mind.
     *
     * @return int
     */
    public static function pending(): int {
        global $DB;
        return $DB->count_records('local_peermind_audit');
    }
}
