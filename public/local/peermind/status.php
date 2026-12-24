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

/**
 * PeerMind plugin status: the connection, the recorded IOMAD role and feature configuration, failed accommodation
 * recalculations and override conflicts (identifiers only, no learning data).
 *
 * @package    local_peermind
 * @copyright  2026 PeerMind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_peermind_status');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('statuspage', 'local_peermind'));

$configured = \local_peermind\peermind_client::is_configured();
echo $OUTPUT->notification(get_string($configured ? 'status_configured' : 'status_notconfigured', 'local_peermind'),
    $configured ? 'success' : 'error');

$pending = \local_peermind\audit::pending();
echo $OUTPUT->notification(get_string('status_auditpending', 'local_peermind') . ': ' . $pending,
    $pending ? 'warning' : 'info');

foreach (\local_peermind\ai\company_ai::provider_problems() as $problem) {
    echo $OUTPUT->notification($problem, 'error');
}

echo $OUTPUT->heading(get_string('checkiomadconfiguration', 'local_peermind'), 3);
$configuration = (new \local_peermind\check\iomadconfiguration())->get_result();
$levels = [\core\check\result::OK => 'success', \core\check\result::WARNING => 'warning'];
echo $OUTPUT->notification($configuration->get_summary(), $levels[$configuration->get_status()] ?? 'error');
echo $configuration->get_details();

echo $OUTPUT->heading(get_string('status_failures', 'local_peermind'), 3);
$failures = $DB->get_records('local_peermind_sync', null, 'timemodified DESC', '*', 0, 200);
$table = new html_table();
$table->head = ['userid', 'companyid', get_string('course'), get_string('error'),
    get_string('status_failurecount', 'local_peermind'), get_string('lastmodified')];
foreach ($failures as $row) {
    $table->data[] = [$row->userid, $row->companyid, $row->courseid ?: get_string('all'),
        s($row->errorcode . ': ' . $row->errormessage), $row->failures, userdate($row->timemodified)];
}
echo $failures ? html_writer::table($table) : html_writer::tag('p', get_string('none'));

echo $OUTPUT->heading(get_string('status_conflicts', 'local_peermind'), 3);
$conflicts = $DB->get_records('local_peermind_override', ['status' => 'conflict'], 'timemodified DESC', '*', 0, 200);
$table = new html_table();
$table->head = ['userid', 'companyid', 'cmid', get_string('status_reason', 'local_peermind'), get_string('lastmodified')];
foreach ($conflicts as $row) {
    $table->data[] = [$row->userid, $row->companyid, $row->cmid, get_string('conflict_' . $row->conflict, 'local_peermind'),
        userdate($row->timemodified)];
}
echo $conflicts ? html_writer::table($table) : html_writer::tag('p', get_string('none'));

echo $OUTPUT->footer();
