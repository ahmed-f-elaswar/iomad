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

/**
 * Override calculation (interface contract section 5). Pure functions.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class calculator {
    /**
     * Largest in-force value of each kind across approvals.
     *
     * @param array[] $approvals Validated approvals from peermind_client.
     * @param int $now
     * @return array{extratimepercent: int, extensionseconds: int}
     */
    public static function effective(array $approvals, int $now): array {
        $percent = 0;
        $seconds = 0;
        foreach ($approvals as $approval) {
            if ($approval['validFrom'] !== null && $approval['validFrom'] > $now) {
                continue;
            }
            if ($approval['validUntil'] !== null && $approval['validUntil'] <= $now) {
                continue;
            }
            $percent = max($percent, (int) ($approval['extraTimePercent'] ?? 0));
            $seconds = max($seconds, (int) ($approval['deadlineExtensionSeconds'] ?? 0));
        }
        return ['extratimepercent' => $percent, 'extensionseconds' => $seconds];
    }

    /**
     * Quiz user override values; null means "no override of that field".
     *
     * @param \stdClass $quiz Quiz record with timelimit and timeclose.
     * @param array $effective From effective().
     * @return array{timelimit: ?int, timeclose: ?int}
     */
    public static function quiz(\stdClass $quiz, array $effective): array {
        $timelimit = null;
        if ((int) $quiz->timelimit > 0 && $effective['extratimepercent'] > 0) {
            // Integer ceiling of timelimit * (1 + percent / 100).
            $timelimit = intdiv((int) $quiz->timelimit * (100 + $effective['extratimepercent']) + 99, 100);
        }
        $timeclose = null;
        if ((int) $quiz->timeclose > 0 && $effective['extensionseconds'] > 0) {
            $timeclose = (int) $quiz->timeclose + $effective['extensionseconds'];
        }
        return ['timelimit' => $timelimit, 'timeclose' => $timeclose];
    }

    /**
     * Assignment extension due date, or null for none.
     *
     * @param \stdClass $assign Assignment record with duedate.
     * @param array $effective From effective().
     * @return int|null
     */
    public static function assign_extension(\stdClass $assign, array $effective): ?int {
        if ((int) $assign->duedate > 0 && $effective['extensionseconds'] > 0) {
            return (int) $assign->duedate + $effective['extensionseconds'];
        }
        return null;
    }
}
