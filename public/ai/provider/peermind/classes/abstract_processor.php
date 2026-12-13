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

use core_ai\process_base;
use local_peermind\peermind_client;
use local_peermind\peermind_exception;

/**
 * Sends an AI action to Peer Mind (`POST /api/iomad/ai/tasks`) and maps its result or explicit error.
 *
 * @package    aiprovider_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class abstract_processor extends process_base {
    /** @var string Model label recorded by core; the actual model is chosen by the organization's Nextcloud. */
    public const MODEL = 'peermind-nextcloud';

    #[\Override]
    protected function query_ai_api(): array {
        /** @var provider $provider */
        $provider = $this->provider;
        try {
            $text = (new peermind_client())->run_ai_task(
                $provider->get_companyid(),
                (int) $this->action->get_configuration('userid'),
                $this->action::get_basename(),
                (string) $this->action->get_configuration('prompttext'),
                (int) $this->action->get_configuration('contextid'),
            );
        } catch (peermind_exception $e) {
            if ($e->status === 409) {
                return (new \core_ai\error\base(409, get_string('error:aiunavailable', 'aiprovider_peermind')))
                    ->get_error_details();
            }
            $status = $e->status > 0 ? $e->status : 503;
            return \core_ai\error\factory::create($status, $e->getMessage())->get_error_details();
        }
        return [
            'success' => true,
            'generatedcontent' => $text,
            'model' => self::MODEL,
        ];
    }
}
