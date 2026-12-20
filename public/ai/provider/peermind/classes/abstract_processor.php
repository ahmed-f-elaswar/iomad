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

use core_ai\aiactions\responses\response_base;
use core_ai\process_base;
use local_peermind\ai\company_ai;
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

    /**
     * Process the action only in the instance of the company that owns it.
     *
     * Core tries every enabled instance in order until one succeeds and returns the last attempt's result. An instance of
     * another company therefore returns the owning instance's failure once that has run, and its own refusal before; its
     * attempt is recorded with company_ai::NOT_OWNER_MODEL so that usage reports exclude it.
     *
     * @return response_base
     * @throws \moodle_exception While an instance of another AI provider is enabled. Throwing ends core's loop, so no
     *     later instance receives the request.
     */
    #[\Override]
    public function process(): response_base {
        $request = provider::request($this->action);
        if ($request->foreign) {
            throw new \moodle_exception('error:foreignprovider', 'aiprovider_peermind', '', implode(', ', $request->foreign));
        }
        if ($request->companyid !== null && $request->companyid === $this->provider->get_companyid()) {
            return $request->outcome = parent::process();
        }
        $owner = $request->outcome;
        $details = $owner && !$owner->get_success() ? [
            'errorcode' => $owner->get_errorcode(),
            'error' => $owner->get_error(),
            'errormessage' => $owner->get_errormessage(),
        ] : $this->provider->is_request_allowed($this->action);
        $response = $this->get_response(success: false, errorcode: $details['errorcode'], error: $details['error'],
            errormessage: $details['errormessage']);
        $response->set_response_data(['model' => company_ai::NOT_OWNER_MODEL]);
        return $response;
    }

    #[\Override]
    protected function query_ai_api(): array {
        try {
            return $this->run(new peermind_client(), $this->provider);
        } catch (peermind_exception $e) {
            if ($e->status === 409) {
                return (new \core_ai\error\base(409, get_string('error:aiunavailable', 'aiprovider_peermind')))
                    ->get_error_details();
            }
            $status = match ($e->errorcode) {
                'peermindinvalidresponse' => 502,
                'imagetypeunsupported' => 415,
                default => $e->status > 0 ? $e->status : 503,
            };
            return \core_ai\error\factory::create($status, $e->getMessage())->get_error_details();
        }
    }

    /**
     * Run the task; Peer Mind failures are thrown as peermind_exception.
     *
     * @param peermind_client $client
     * @param provider $provider
     * @return array Successful response data.
     */
    protected function run(peermind_client $client, provider $provider): array {
        $text = $client->run_ai_task(
            $provider->get_companyid(),
            (int) $this->action->get_configuration('userid'),
            $this->action::get_basename(),
            (string) $this->action->get_configuration('prompttext'),
            (int) $this->action->get_configuration('contextid'),
        );
        return ['success' => true, 'generatedcontent' => $text, 'model' => self::MODEL];
    }
}
