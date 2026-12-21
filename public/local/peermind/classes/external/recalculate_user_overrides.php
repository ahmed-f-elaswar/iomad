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

namespace local_peermind\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_peermind\accommodation\applier;
use local_peermind\task\recalculate_user;

/**
 * Recalculate accommodation-derived overrides for one user in one company (contract section 3).
 *
 * A Peer Mind failure is returned as an exception; no override is written in that case. Activities that could not be
 * written are reported as `failed` and retried in the background with the calling account's authority. For a user who
 * is no longer a current member of the company, only the plugin's own unchanged overrides are withdrawn.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recalculate_user_overrides extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'userid' => new external_value(PARAM_INT, 'IOMAD user id'),
            'companyid' => new external_value(PARAM_INT, 'IOMAD company id'),
        ]);
    }

    /**
     * Recalculate.
     *
     * @param int $userid
     * @param int $companyid
     * @return array
     */
    public static function execute(int $userid, int $companyid): array {
        global $USER;
        ['userid' => $userid, 'companyid' => $companyid] = self::validate_parameters(self::execute_parameters(),
            ['userid' => $userid, 'companyid' => $companyid]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/peermind:recalculateoverrides', $context);

        $results = (new applier())->recalculate_user($userid, $companyid);
        if (in_array('failed', array_column($results, 'outcome'), true)) {
            recalculate_user::queue($userid, $companyid, null, (int) $USER->id);
        }
        return ['userid' => $userid, 'companyid' => $companyid, 'results' => $results];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'userid' => new external_value(PARAM_INT, 'IOMAD user id'),
            'companyid' => new external_value(PARAM_INT, 'IOMAD company id'),
            'results' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'modname' => new external_value(PARAM_ALPHA, 'quiz or assign'),
                'outcome' => new external_value(PARAM_ALPHA,
                    'created, updated, removed, unchanged, none, conflict or failed'),
                'message' => new external_value(PARAM_TEXT, 'Conflict or failure detail'),
            ])),
        ]);
    }
}
