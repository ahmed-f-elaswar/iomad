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

use core\http_client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Nextcloud profile links and avatar copy, keyed only by the verified OIDC subject (the Nextcloud user ID).
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class profile {
    /** @var string User preference holding the SHA-1 of the copied avatar. */
    public const AVATAR_PREFERENCE = 'local_peermind_avatarsha1';

    /** @var string[] Accepted avatar image types. */
    private const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /**
     * Configured Nextcloud origin without a trailing slash, or '' when it is unset or not a valid origin.
     *
     * @return string
     */
    public static function nextcloud_origin(): string {
        $origin = trim((string) get_config('local_peermind', 'nextcloudorigin'));
        return self::is_valid_origin($origin) ? rtrim($origin, '/') : '';
    }

    /**
     * Whether a value is a Nextcloud origin that profile links and avatar copies may use.
     *
     * An absolute https URL with a host, an optional port and at most the root path, without credentials, query or
     * fragment. Plain http is accepted only for 127.0.0.1, as in Peer Mind's local development setup.
     *
     * @param string $origin
     * @return bool
     */
    public static function is_valid_origin(string $origin): bool {
        $parts = parse_url($origin);
        if (!is_array($parts) || filter_var($origin, FILTER_VALIDATE_URL) === false
                || clean_param($origin, PARAM_URL) !== $origin) {
            return false;
        }
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        return ($scheme === 'https' || ($scheme === 'http' && $host === '127.0.0.1'))
            && $host !== ''
            && !array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path'])
            && ($parts['path'] ?? '/') === '/'
            && ($parts['port'] ?? 1) > 0;
    }

    /**
     * The verified Nextcloud user ID of an IOMAD user, or null.
     *
     * Taken from the stored `auth_iomadoidc` token bound to the `sub` claim, never from names or email.
     *
     * @param int $userid
     * @return string|null
     */
    public static function nextcloud_userid(int $userid): ?string {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], 'id, auth');
        if (!$user || $user->auth !== 'iomadoidc') {
            return null;
        }
        $subjects = $DB->get_fieldset_select('auth_iomadoidc_token', 'iomadoidcusername', 'userid = ?', [$userid]);
        $subjects = array_unique(array_filter($subjects, fn($s): bool => is_string($s) && $s !== ''));
        return count($subjects) === 1 ? reset($subjects) : null;
    }

    /**
     * Whether a user has a verified Nextcloud identity.
     *
     * @param int $userid
     * @return bool
     */
    public static function is_linked_user(int $userid): bool {
        return self::nextcloud_userid($userid) !== null;
    }

    /**
     * Links for the IOMAD profile page.
     *
     * @param int $userid Profile owner.
     * @param bool $iscurrentuser Whether the viewer owns the profile.
     * @return array<string, \moodle_url> Keyed by string identifier.
     */
    public static function links(int $userid, bool $iscurrentuser): array {
        $origin = self::nextcloud_origin();
        $subject = self::nextcloud_userid($userid);
        if ($origin === '' || $subject === null) {
            return [];
        }
        $links = ['nextcloudprofile' => new \moodle_url($origin . '/index.php/u/' . rawurlencode($subject))];
        if ($iscurrentuser) {
            $links['editinnextcloud'] = new \moodle_url($origin . '/index.php/settings/user');
        }
        return $links;
    }

    /**
     * Copy the user's guest-visible Nextcloud avatar.
     *
     * Only a custom avatar that Nextcloud shows to anonymous visitors is copied; a previously copied avatar is
     * removed when Nextcloud no longer shows one. Failures throw so the adhoc task retries; nothing is guessed.
     *
     * @param int $userid
     * @return string Outcome for logs.
     */
    public static function sync_avatar(int $userid): string {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gdlib.php');

        $origin = self::nextcloud_origin();
        $subject = self::nextcloud_userid($userid);
        if ($origin === '' || $subject === null) {
            return 'skipped (no valid Nextcloud origin or no verified identity)';
        }
        try {
            $response = \core\di::get(http_client::class)->request('GET',
                $origin . '/index.php/avatar/' . rawurlencode($subject) . '/512', [
                    'http_errors' => false,
                    'allow_redirects' => false,
                    'timeout' => max(1, (int) get_config('local_peermind', 'requesttimeout') ?: 10),
                ]);
        } catch (GuzzleException $e) {
            throw new peermind_exception('nextcloudunreachable', 0, get_class($e));
        }
        if ($response->getStatusCode() !== 200 || !$response->hasHeader('X-NC-IsCustomAvatar')) {
            throw new peermind_exception('nextcloudavatarfailed', $response->getStatusCode());
        }
        $context = \context_user::instance($userid);
        $previous = get_user_preferences(self::AVATAR_PREFERENCE, null, $userid);

        if ($response->getHeaderLine('X-NC-IsCustomAvatar') !== '1') {
            if ($previous === null) {
                return 'unchanged (no public custom avatar)';
            }
            get_file_storage()->delete_area_files($context->id, 'user', 'icon');
            $DB->set_field('user', 'picture', 0, ['id' => $userid]);
            unset_user_preference(self::AVATAR_PREFERENCE, $userid);
            return 'removed';
        }

        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        if (!isset(self::IMAGE_TYPES[$type])) {
            throw new peermind_exception('nextcloudavatarfailed', 200, 'content type');
        }
        $content = (string) $response->getBody();
        $sha1 = sha1($content);
        if ($previous === $sha1) {
            return 'unchanged';
        }
        $temp = make_request_directory() . '/avatar.' . self::IMAGE_TYPES[$type];
        file_put_contents($temp, $content);
        $picture = process_new_icon($context, 'user', 'icon', 0, $temp);
        if (!$picture) {
            throw new peermind_exception('nextcloudavatarfailed', 200, 'image');
        }
        $DB->set_field('user', 'picture', $picture, ['id' => $userid]);
        set_user_preference(self::AVATAR_PREFERENCE, $sha1, $userid);
        return 'copied';
    }
}
