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

namespace local_peermind\ai;

/**
 * The core AI provider instance form, limited to the Peer Mind Nextcloud provider.
 *
 * All fields, hooks and validation (name, provider fields, organization and user rate limits) come from core.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class company_provider_form extends \core_ai\form\ai_provider_form {
    #[\Override]
    protected function definition() {
        parent::definition();
        $chooser = $this->_form->getElement('aiprovider');
        $chooser->removeOptions();
        $chooser->addOption(get_string('pluginname', 'aiprovider_peermind'), 'aiprovider_peermind');
        $this->_form->setConstant('aiprovider', 'aiprovider_peermind');
        $this->_form->hardFreeze('aiprovider');
    }
}
