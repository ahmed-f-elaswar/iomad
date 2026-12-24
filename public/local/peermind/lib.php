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
 * Callbacks.
 *
 * @package    local_peermind
 * @copyright  2026 PeerMind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Organization guard, called by require_login() for every user including site administrators.
 *
 * @param mixed $courseorid
 * @param bool $autologinguest
 * @param mixed $cm
 * @param bool $setwantsurltome
 * @param bool $preventredirect
 */
function local_peermind_after_require_login($courseorid, $autologinguest, $cm, $setwantsurltome, $preventredirect) {
    \local_peermind\guard::check($courseorid, $cm);
}

/**
 * Add Nextcloud profile links to the IOMAD profile page, or a note when the user has no verified Nextcloud identity.
 *
 * Nothing is added while no Nextcloud origin is configured.
 *
 * @param \core_user\output\myprofile\tree $tree
 * @param stdClass $user
 * @param bool $iscurrentuser
 * @param stdClass|null $course
 */
function local_peermind_myprofile_navigation(\core_user\output\myprofile\tree $tree, $user, $iscurrentuser, $course) {
    if (\local_peermind\profile::nextcloud_origin() === '') {
        return;
    }
    $tree->add_category(new \core_user\output\myprofile\category('peermind',
        get_string('profilecategory', 'local_peermind'), 'contact', 'local-peermind-nextcloud'));
    $links = \local_peermind\profile::links((int) $user->id, (bool) $iscurrentuser);
    if (!$links) {
        $tree->add_node(new \core_user\output\myprofile\node('peermind', 'nextcloudprofileunavailable',
            get_string('nextcloudprofile', 'local_peermind'), null, null,
            get_string('nextcloudprofileunavailable', 'local_peermind')));
        return;
    }
    foreach ($links as $key => $url) {
        $tree->add_node(new \core_user\output\myprofile\node('peermind', $key, get_string($key, 'local_peermind'),
            null, $url));
    }
}

/**
 * Restrict web-service results that IOMAD does not filter by company.
 *
 * @param stdClass $externalfunctioninfo
 * @param array $params
 * @return mixed False to run the function normally.
 */
function local_peermind_override_webservice_execution($externalfunctioninfo, $params) {
    return \local_peermind\webservice_filter::execute($externalfunctioninfo, $params);
}

/**
 * Status checks: whether IOMAD's company-manager roles and turned-off features still match PeerMind's recorded
 * configuration.
 *
 * @return \core\check\check[]
 */
function local_peermind_status_checks(): array {
    return [new \local_peermind\check\iomadconfiguration()];
}
