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
 * English strings.
 *
 * @package    aiprovider_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['error:limitsunavailable'] = 'The organization\'s AI limits could not be checked with Peer Mind: {$a}';
$string['error:parentdisallows'] = 'The parent organization does not allow this AI action.';
$string['error:aiunavailable'] = 'AI is not available for this organization.';
$string['error:othercompany'] = 'This AI provider instance belongs to another organization.';
$string['error:nocompany'] = 'The organization of this request could not be determined.';
$string['pluginname'] = 'Peer Mind (Nextcloud AI)';
$string['privacy:metadata'] = 'Prompts are sent to Peer Mind, which runs them through the organization\'s Nextcloud account.';
$string['privacy:metadata:peermind'] = 'Data sent to Peer Mind for an AI task.';
$string['privacy:metadata:peermind:companyid'] = 'IOMAD company ID of the organization.';
$string['privacy:metadata:peermind:contextid'] = 'Context in which the request was made.';
$string['privacy:metadata:peermind:prompt'] = 'The prompt text.';
$string['privacy:metadata:peermind:userid'] = 'IOMAD user ID of the person making the request.';
