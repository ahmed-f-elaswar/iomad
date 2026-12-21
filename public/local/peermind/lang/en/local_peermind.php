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
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['activitywritefailed'] = '{$a} quiz override(s) or assignment extension(s) could not be written; the recalculation will be retried.';
$string['aiduplicateinstances'] = 'Organization {$a} has more than one Peer Mind AI provider instance. Its AI is refused, and AI tools are hidden in its courses, until a site administrator removes the extra instance.';
$string['aiforeignprovider'] = 'The AI provider instance "{$a}" is enabled but is not the Peer Mind provider. Peer Mind AI refuses every request, and AI tools are hidden in organizations\' courses, until it is disabled.';
$string['aiparentcycle'] = 'The parent organizations reported by Peer Mind form a cycle or are nested too deeply.';
$string['aiparentdisallows'] = 'The parent organization does not allow: {$a}. Nothing was changed.';
$string['aiparentlimit'] = 'The parent organization allows at most {$a} requests per hour.';
$string['aiparentlimits'] = 'Parent organization limits: actions {$a->actions}; per user {$a->user} and for the organization {$a->company} requests per hour. This organization may only narrow them.';
$string['aiparentmismatch'] = 'Peer Mind and IOMAD report different parent organizations for organization {$a->company} (Peer Mind: {$a->peermind}; IOMAD: {$a->iomad}).';
$string['aiparentunavailable'] = 'The parent organization\'s AI limits could not be checked with Peer Mind, so AI settings cannot be widened or saved now.';
$string['aisyncfailed'] = 'Changes saved, but AI tools could not be synchronised, so they are switched off in the affected organizations\' courses until the next successful synchronisation: {$a}';
$string['aisynctaskfailed'] = 'AI tools could not be synchronised for organizations {$a}; they stay switched off in those organizations\' courses.';
$string['breakglassalreadyopen'] = 'This administrator already has an open break-glass session. Close it first.';
$string['breakglassduration'] = 'The session length must be between 1 and {$a} minutes.';
$string['breakglassmaxminutes'] = 'Maximum break-glass session length (minutes)';
$string['breakglassmaxminutes_desc'] = 'Upper limit for break-glass sessions opened with the command-line script.';
$string['breakglassnotadmin'] = 'Break-glass sessions can only be opened for site administrators.';
$string['breakglassreasonrequired'] = 'A reason of at least {$a} characters is required.';
$string['companyai'] = 'Organization AI';
$string['companyai_actions'] = 'AI actions';
$string['companyai_failed'] = 'Failed or refused';
$string['companyai_intro'] = 'AI for this organization runs only through Peer Mind and the organization\'s Nextcloud account. Settings here apply to this organization\'s courses only.';
$string['companyai_nousage'] = 'No AI requests in the last 30 days.';
$string['companyai_off'] = 'AI is switched off for this organization. AI tools are hidden in its courses.';
$string['companyai_on'] = 'AI is switched on for this organization.';
$string['companyai_status'] = 'Status';
$string['companyai_succeeded'] = 'Succeeded';
$string['companyai_usage'] = 'Usage in the last 30 days';
$string['conflict_changedbyothers'] = 'The override or extension written by Peer Mind was changed by someone else; it is kept as they left it and is neither updated nor removed.';
$string['conflict_foreignextension'] = 'Another extension already exists for this user; it was not overwritten.';
$string['conflict_foreignoverride'] = 'Another override already exists for this user; it was not overwritten.';
$string['conflict_removedbyothers'] = 'The override written by Peer Mind was removed by someone else.';
$string['coursemultiplecompanies'] = 'Course {$a} belongs to more than one organization.';
$string['coursenotinyourcompany'] = 'This course does not belong to your organization.';
$string['editinnextcloud'] = 'Edit in Nextcloud';
$string['event_accommodation_sync_failed'] = 'Peer Mind accommodation recalculation failed';
$string['event_breakglass_closed'] = 'Break-glass session closed';
$string['event_breakglass_opened'] = 'Break-glass session opened';
$string['event_foreign_override_change_detected'] = 'Foreign change to an accommodation override detected';
$string['event_guard_setting_changed'] = 'Peer Mind guard setting changed';
$string['event_siteadmin_access_refused'] = 'Site administrator refused inside an organization';
$string['event_siteadmin_breakglass_access'] = 'Site administrator access under break-glass';
$string['event_siteadmin_signed_in'] = 'Site administrator signed in';
$string['extensionrefused'] = 'IOMAD refused the assignment extension (user not enrolled, cannot submit, or date before the due date).';
$string['grantextensionrequired'] = 'The account running the recalculation does not have the capability mod/assign:grantextension in this assignment, so its extension was not changed.';
$string['guardenabled'] = 'Organization guard';
$string['guardenabled_desc'] = 'Refuse site administrators inside organizations unless a break-glass session is open. Changing this is logged.';
$string['imagetypeunsupported'] = 'This server cannot process WebP images (PHP GD without WebP support).';
$string['messaginguserunavailable'] = 'This messaging action is not available for this user.';
$string['nextcloudavatarfailed'] = 'The Nextcloud avatar could not be read (status {$a}).';
$string['nextcloudorigin'] = 'Nextcloud origin';
$string['nextcloudorigin_desc'] = 'Public Nextcloud address used for profile links and avatar copies: an https origin such as https://cloud.example.org, without a path, query, fragment or credentials. Leave it empty to turn both off.';
$string['nextcloudorigininvalid'] = 'Enter an https origin such as https://cloud.example.org, without a path, query, fragment or credentials (http only for 127.0.0.1 in local development), or leave the field empty.';
$string['nextcloudprofile'] = 'Nextcloud profile';
$string['nextcloudprofileunavailable'] = 'No verified Nextcloud identity is linked to this account.';
$string['nextcloudunreachable'] = 'Nextcloud could not be reached.';
$string['nocompany'] = 'Select an organization first.';
$string['overridereason'] = 'Peer Mind approved accommodation (managed automatically).';
$string['peermind:manageai'] = 'Manage the organization\'s AI settings';
$string['peermind:recalculateoverrides'] = 'Recalculate Peer Mind accommodation overrides';
$string['peermind:viewstatus'] = 'View Peer Mind plugin status';
$string['peermindaccommodationcaps'] = 'Peer Mind did not release the accommodations because the organization\'s accommodation limits exceed the current platform limits and need review (HTTP {$a}). No override was changed.';
$string['peermindaiunavailable'] = 'AI is not available for this organization in Peer Mind.';
$string['peermindapiorigin'] = 'Peer Mind API origin';
$string['peermindapiorigin_desc'] = 'Address of the Peer Mind API, for example https://peermind.example.org. Requests go to /api/iomad/.';
$string['peermindcredential'] = 'Peer Mind read credential';
$string['peermindcredential_desc'] = 'The dedicated read-only credential generated by Peer Mind for this plugin.';
$string['peermindcredentialrejected'] = 'Peer Mind rejected the plugin credential (HTTP {$a}).';
$string['peermindhttperror'] = 'Peer Mind returned an unexpected HTTP status {$a}.';
$string['peermindinvalidresponse'] = 'Peer Mind returned a response that does not match the interface contract.';
$string['peermindnotconfigured'] = 'The Peer Mind API origin or credential is not configured.';
$string['peermindnotmember'] = 'Peer Mind refused the request because the user is not a current member of the organization (HTTP {$a}).';
$string['peermindunavailable'] = 'Peer Mind is unavailable (HTTP {$a}).';
$string['peermindunknownmapping'] = 'Peer Mind does not know this user or organization (HTTP {$a}).';
$string['peermindunreachable'] = 'Peer Mind could not be reached.';
$string['pluginname'] = 'Peer Mind';
$string['privacy:metadata:avatarpreference'] = 'Fingerprint of the avatar copied from Nextcloud, to avoid copying it again.';
$string['privacy:metadata:audit'] = 'Security events queued until Peer Mind accepts them.';
$string['privacy:metadata:audit:actoruserid'] = 'The person who caused the event.';
$string['privacy:metadata:audit:details'] = 'Event details such as the page or setting name.';
$string['privacy:metadata:audit:reason'] = 'Reason given, for break-glass sessions.';
$string['privacy:metadata:audit:timeoccurred'] = 'When the event happened.';
$string['privacy:metadata:breakglass'] = 'Break-glass site administrator sessions.';
$string['privacy:metadata:breakglass:companyid'] = 'Organization the session was limited to.';
$string['privacy:metadata:breakglass:reason'] = 'Reason given when opening the session.';
$string['privacy:metadata:breakglass:timecreated'] = 'When the session was opened.';
$string['privacy:metadata:breakglass:userid'] = 'The site administrator.';
$string['privacy:metadata:nextcloud'] = 'The avatar is read from Nextcloud using the person\'s verified Nextcloud user ID.';
$string['privacy:metadata:nextcloud:userid'] = 'Nextcloud user ID.';
$string['privacy:metadata:override'] = 'Quiz overrides and assignment extensions written for approved accommodations.';
$string['privacy:metadata:override:cmid'] = 'The quiz or assignment.';
$string['privacy:metadata:override:companyid'] = 'The organization.';
$string['privacy:metadata:override:extensionduedate'] = 'Extension due date written.';
$string['privacy:metadata:override:status'] = 'Whether the override is applied or blocked by another change.';
$string['privacy:metadata:override:timeclose'] = 'Quiz close date written.';
$string['privacy:metadata:override:timelimit'] = 'Quiz time limit written.';
$string['privacy:metadata:override:timemodified'] = 'When the record changed.';
$string['privacy:metadata:override:userid'] = 'The person with the accommodation.';
$string['privacy:metadata:peermind'] = 'Approved accommodations are requested from Peer Mind.';
$string['privacy:metadata:peermind:actor'] = 'IOMAD user ID of the person who caused an audit event.';
$string['privacy:metadata:peermind:companyid'] = 'IOMAD company ID.';
$string['privacy:metadata:peermind:userid'] = 'IOMAD user ID.';
$string['privacy:metadata:sync'] = 'Failed accommodation recalculations awaiting retry.';
$string['privacy:metadata:sync:companyid'] = 'The organization.';
$string['privacy:metadata:sync:courseid'] = 'The course whose recalculation failed, or 0 when every course was recalculated.';
$string['privacy:metadata:sync:errorcode'] = 'Why the recalculation failed.';
$string['privacy:metadata:sync:timemodified'] = 'When it last failed.';
$string['privacy:metadata:sync:userid'] = 'The person whose overrides could not be recalculated.';
$string['profilecategory'] = 'Nextcloud';
$string['providermissing'] = 'The Peer Mind AI provider plugin is not installed.';
$string['reportnotallowed'] = 'You cannot use reports for this organization or department.';
$string['requesttimeout'] = 'Request timeout (seconds)';
$string['requesttimeout_desc'] = 'Timeout for requests to Peer Mind and Nextcloud.';
$string['settings_connection'] = 'Connections';
$string['settings_connection_desc'] = 'Peer Mind and Nextcloud addresses. Failures are reported and retried; nothing is guessed.';
$string['settings_guard'] = 'Organization guard';
$string['settings_guard_desc'] = 'Site administrators are break-glass only. Sessions are opened with local/peermind/cli/breakglass.php.';
$string['siteadminrefused'] = 'Site administrators cannot access organization content without a break-glass session for that organization.';
$string['status_configured'] = 'The Peer Mind connection is configured.';
$string['status_conflicts'] = 'Overrides blocked by other changes';
$string['status_failurecount'] = 'Failures';
$string['status_failures'] = 'Failed recalculations';
$string['status_notconfigured'] = 'The Peer Mind connection is not configured; accommodations cannot be applied.';
$string['status_auditpending'] = 'Audit events waiting for Peer Mind';
$string['status_reason'] = 'Reason';
$string['statuspage'] = 'Peer Mind status';
$string['task_close_expired_breakglass'] = 'Close expired break-glass sessions';
$string['task_recalculate_course'] = 'Recalculate accommodations for a course';
$string['task_recalculate_module'] = 'Recalculate accommodations for a quiz or assignment';
$string['task_recalculate_user'] = 'Recalculate a user\'s accommodation overrides';
$string['task_report_audit_events'] = 'Report queued audit events to Peer Mind';
$string['task_send_audit_events'] = 'Send queued audit events to Peer Mind';
$string['task_sync_avatar'] = 'Copy a Nextcloud avatar';
$string['task_sync_company_ai'] = 'Synchronise course AI switches with organization AI settings';
$string['task_withdraw_departed'] = 'Withdraw accommodation overrides of users who left an organization';
$string['uninstallblocked'] = 'Uninstalling is refused until Peer Mind accepts the queued audit events, including this removal: {$a}';
$string['unknowncompany'] = 'Unknown organization {$a}.';
