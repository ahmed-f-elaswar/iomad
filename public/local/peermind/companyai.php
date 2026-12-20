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
 * The organization's own AI settings, for company managers (no site configuration capability needed).
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_iomad\custom_context\context_company;
use local_iomad\iomad;
use local_peermind\ai\company_ai;
use local_peermind\ai\company_provider_form;
use local_peermind\ai\narrowing;

require(__DIR__ . '/../../config.php');

require_login(null, false);
$companyid = iomad::get_my_companyid(context_system::instance());
if ($companyid <= 0) {
    throw new moodle_exception('nocompany', 'local_peermind');
}
$companycontext = context_company::instance($companyid);
iomad::require_capability('local/peermind:manageai', $companycontext, $companyid);
if (!class_exists(company_ai::PROVIDER_CLASS)) {
    throw new moodle_exception('providermissing', 'local_peermind');
}

$company = $DB->get_record('local_iomad_companies', ['id' => $companyid], 'id, name', MUST_EXIST);
$url = new moodle_url('/local/peermind/companyai.php');
$PAGE->set_url($url);
$PAGE->set_context($companycontext);
$PAGE->set_pagelayout('base');
$title = get_string('companyai', 'local_peermind');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($company->name));

$manager = \core\di::get(\core_ai\manager::class);
$instance = company_ai::get_instance($companyid);

// Parent organization limits (contract 4a): false = no parent, null = Peer Mind could not answer (saving is refused).
$parentlimits = null;
$parenterror = '';
try {
    $parentlimits = narrowing::parent_limits($companyid);
} catch (moodle_exception $e) {
    $parenterror = $e->getMessage();
}

// After a change, AI tools in this organization's and its child organizations' courses follow the new settings. Where
// the settings cannot be determined they are switched off, and the failure is shown.
$synchronise = static function () use ($companyid, $url): void {
    try {
        company_ai::sync_tree($companyid);
    } catch (moodle_exception $e) {
        redirect($url, get_string('aisyncfailed', 'local_peermind', $e->getMessage()), null,
            \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
};

// Instance and action switches.
$action = optional_param('action', '', PARAM_ALPHA);
if ($action !== '' && $instance) {
    require_sesskey();
    $enabling = $action === 'enable' || ($action === 'setaction' && optional_param('state', 0, PARAM_BOOL));
    if ($enabling) {
        if ($parentlimits === null) {
            redirect($url, get_string('aiparentunavailable', 'local_peermind'), null, \core\output\notification::NOTIFY_ERROR);
        }
        $wanted = $action === 'enable' ? (narrowing::own_limits_of($instance)['actions'])
            : [required_param('actionname', PARAM_ALPHAEXT)];
        if ($parentlimits !== false && array_diff($wanted, $parentlimits['actions'])) {
            redirect($url, get_string('aiparentdisallows', 'local_peermind', implode(', ', array_diff($wanted, $parentlimits['actions']))),
                null, \core\output\notification::NOTIFY_ERROR);
        }
    }
    if ($action === 'enable') {
        $manager->enable_provider_instance($instance);
    } else if ($action === 'disable') {
        $manager->disable_provider_instance($instance);
    } else if ($action === 'setaction') {
        $actionname = required_param('actionname', PARAM_ALPHAEXT);
        $actionclass = 'core_ai\\aiactions\\' . $actionname;
        if (!in_array($actionclass, \aiprovider_peermind\provider::get_action_list(), true)) {
            throw new moodle_exception('error:actionnotfound', 'core_ai', $url, $actionname);
        }
        $manager->set_action_state('aiprovider_peermind', $actionname, required_param('state', PARAM_BOOL),
            (int) $instance->id);
    }
    $synchronise();
}

// Provider instance form (core form, Peer Mind provider only).
$configs = ['aiprovider' => 'aiprovider_peermind'];
if ($instance) {
    $configs = $instance->config + $configs;
    $configs['id'] = $instance->id;
    $configs['name'] = $instance->name;
}
$mform = new company_provider_form($url, ['providerconfigs' => $configs, 'parentlimits' => $parentlimits]);
if ($mform->is_cancelled()) {
    redirect($url);
}
if ($data = $mform->get_data()) {
    $config = (array) $data;
    unset($config['aiprovider'], $config['name'], $config['id'], $config['returnurl'], $config['updateandreturn'],
        $config['createandreturn'], $config['buttonar']);
    $config['companyid'] = $companyid;
    // Two managers saving at once must not create a second instance for the organization.
    $lock = \core\lock\lock_config::get_lock_factory('local_peermind')->get_lock('companyai' . $companyid, 10);
    if (!$lock) {
        throw new moodle_exception('locktimeout');
    }
    try {
        $instance = company_ai::get_instance($companyid);
        if ($instance) {
            $instance->name = $data->name;
            $manager->update_provider_instance(provider: $instance, config: $config);
        } else {
            $manager->create_provider_instance(classname: company_ai::PROVIDER_CLASS, name: $data->name, enabled: false,
                config: $config);
        }
    } finally {
        $lock->release();
    }
    $synchronise();
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::tag('p', get_string('companyai_intro', 'local_peermind'));
foreach (company_ai::foreign_instances() as $foreign) {
    echo $OUTPUT->notification(get_string('aiforeignprovider', 'local_peermind', format_string($foreign->name)), 'error');
}
if ($parentlimits === null) {
    echo $OUTPUT->notification(get_string('aiparentunavailable', 'local_peermind') . ' ' . s($parenterror), 'error');
} else if ($parentlimits !== false) {
    echo $OUTPUT->notification(get_string('aiparentlimits', 'local_peermind', (object) [
        'actions' => $parentlimits['actions'] ? implode(', ', $parentlimits['actions']) : get_string('none'),
        'user' => $parentlimits['userratelimit'] ?? get_string('unlimited'),
        'company' => $parentlimits['companyratelimit'] ?? get_string('unlimited'),
    ]), 'info');
}
$mform->display();

if ($instance) {
    $state = $instance->enabled ? 'disable' : 'enable';
    echo $OUTPUT->heading(get_string('companyai_status', 'local_peermind'), 3);
    echo html_writer::tag('p', get_string($instance->enabled ? 'companyai_on' : 'companyai_off', 'local_peermind'));
    echo $OUTPUT->single_button(new moodle_url($url, ['action' => $state, 'sesskey' => sesskey()]),
        get_string($state), 'post');

    echo $OUTPUT->heading(get_string('companyai_actions', 'local_peermind'), 3);
    $table = new html_table();
    $table->head = [get_string('action'), get_string('status'), ''];
    foreach (\aiprovider_peermind\provider::get_action_list() as $actionclass) {
        $enabled = !empty($instance->actionconfig[$actionclass]['enabled']);
        $table->data[] = [
            $actionclass::get_name(),
            get_string($enabled ? 'enabled' : 'disabled', 'core_admin'),
            $OUTPUT->single_button(new moodle_url($url, ['action' => 'setaction', 'actionname' => $actionclass::get_basename(),
                'state' => (int) !$enabled, 'sesskey' => sesskey()]), get_string($enabled ? 'disable' : 'enable'), 'post'),
        ];
    }
    echo html_writer::table($table);

    echo $OUTPUT->heading(get_string('companyai_usage', 'local_peermind'), 3);
    $usage = company_ai::usage($companyid, time() - 30 * DAYSECS);
    if ($usage) {
        $table = new html_table();
        $table->head = [get_string('action'), get_string('companyai_succeeded', 'local_peermind'),
            get_string('companyai_failed', 'local_peermind')];
        foreach ($usage as $actionname => [$ok, $failed]) {
            $table->data[] = [s($actionname), $ok, $failed];
        }
        echo html_writer::table($table);
    } else {
        echo html_writer::tag('p', get_string('companyai_nousage', 'local_peermind'));
    }
}
echo $OUTPUT->footer();
