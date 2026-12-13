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

namespace aiprovider_peermind;

use core_ai\ai_image;
use local_peermind\peermind_client;
use local_peermind\peermind_exception;

/**
 * Generate an image through Peer Mind (contract section 4b) and store it as the requesting user's draft file, with
 * the core AI watermark, exactly as core image generation does.
 *
 * @package    aiprovider_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_generate_image extends abstract_processor {
    #[\Override]
    protected function run(peermind_client $client, provider $provider): array {
        $userid = (int) $this->action->get_configuration('userid');
        $image = $client->run_ai_image(
            $provider->get_companyid(),
            $userid,
            (string) $this->action->get_configuration('prompttext'),
            (int) $this->action->get_configuration('contextid'),
        );
        return [
            'success' => true,
            'draftfile' => self::create_draft_file($userid, $image),
            'revisedprompt' => '',
            'model' => self::MODEL,
        ];
    }

    /**
     * Store the image in the user's draft area.
     *
     * @param int $userid
     * @param array $image Validated image from peermind_client::run_ai_image().
     * @return \stored_file
     */
    private static function create_draft_file(int $userid, array $image): \stored_file {
        global $CFG;
        require_once("{$CFG->libdir}/filelib.php");

        $bytes = $image['bytes'];
        $extension = peermind_client::IMAGE_TYPES[$image['mediaType']];
        if ($image['mediaType'] === 'image/webp') {
            // The core watermark supports PNG, JPEG and GIF only; convert WebP to PNG, or fail explicitly.
            if (!function_exists('imagecreatefromwebp')) {
                throw new peermind_exception('imagetypeunsupported', 0, 'webp');
            }
            $gd = imagecreatefromstring($bytes);
            if ($gd === false) {
                throw new peermind_exception('peermindinvalidresponse', 200, 'webp');
            }
            ob_start();
            imagepng($gd);
            $bytes = (string) ob_get_clean();
            $extension = 'png';
        }
        $filename = substr(hash('sha512', $bytes), 0, 16) . '.' . $extension;
        $path = make_request_directory() . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($path, $bytes);
        (new ai_image($path))->add_watermark()->save();

        return get_file_storage()->create_file_from_string((object) [
            'contextid' => \context_user::instance($userid)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => file_get_unused_draft_itemid(),
            'filepath' => '/',
            'filename' => $filename,
        ], file_get_contents($path));
    }
}
