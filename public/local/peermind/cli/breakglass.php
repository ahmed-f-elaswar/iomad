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
 * Break-glass sessions for designated super administrators. The only way to open one.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params([
    'open' => false,
    'close' => 0,
    'list' => false,
    'username' => '',
    'companyid' => 0,
    'reason' => '',
    'minutes' => 0,
    'help' => false,
], ['h' => 'help']);

$help = <<<EOT
Break-glass site administrator sessions (organization-scoped, time-limited, logged).

Options:
--open --username=NAME --companyid=ID --minutes=N --reason="..."   Open a session.
--close=ID                                                        Close a session.
--list                                                            List open sessions.
-h, --help                                                        Print this help.

EOT;

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognised)));
}
if ($options['help'] || (!$options['open'] && !$options['close'] && !$options['list'])) {
    echo $help;
    exit(0);
}

\local_peermind\breakglass::close_expired();

if ($options['list']) {
    $sessions = $DB->get_records('local_peermind_breakglass', ['timeclosed' => null], 'timecreated');
    foreach ($sessions as $s) {
        $user = core_user::get_user($s->userid, 'username');
        printf("%d\t%s\tcompany %d\tuntil %s\t%s\n", $s->id, $user->username ?? $s->userid, $s->companyid,
            date('c', $s->timeexpires), $s->reason);
    }
    exit(0);
}

if ($options['close']) {
    $closed = \local_peermind\breakglass::close((int) $options['close']);
    echo $closed ? "Closed session {$options['close']}.\n" : "Session {$options['close']} was already closed.\n";
    exit(0);
}

$user = core_user::get_user_by_username($options['username']);
if (!$user) {
    cli_error('Unknown user.');
}
try {
    $session = \local_peermind\breakglass::open((int) $user->id, (int) $options['companyid'], (string) $options['reason'],
        (int) $options['minutes']);
} catch (moodle_exception $e) {
    cli_error($e->getMessage());
}
printf("Opened session %d for %s in company %d until %s.\n", $session->id, $user->username, $session->companyid,
    date('c', $session->timeexpires));
