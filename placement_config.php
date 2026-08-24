<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Configure a block placement's independently inherited settings.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

// Prefer the web root so development symlinks resolve correctly.
require_once(!empty($_SERVER['DOCUMENT_ROOT'])
    ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/config.php'
    : __DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/blocks/aiassistant/lib.php');

use block_aiassistant\form\chat_binding_form;
use block_aiassistant\local\configuration\repository as configuration_repository;
use block_aiassistant\local\connection\provider_registry;
use block_aiassistant\local\connection\repository as connection_repository;

$blockinstanceid = required_param('blockinstanceid', PARAM_INT);
$placementrepository = new \block_aiassistant\local\placement\repository();
$placement = $placementrepository->get_by_block_instance($blockinstanceid);
if (!$placement) {
    throw new moodle_exception('notconfigured', 'block_aiassistant');
}
$context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
require_login();
require_capability('block/aiassistant:selectprovider', $context);
$assistant = (new \block_aiassistant\local\assistant\repository())->get_managed(
    (int) $placement->assistantid
);
$returnurl = $context->get_url();
$pageurl = new moodle_url('/blocks/aiassistant/placement_config.php', [
    'blockinstanceid' => $blockinstanceid,
]);
$PAGE->set_context($context);
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('configuration:placement', 'block_aiassistant'));
$PAGE->set_heading(get_string('configuration:placement', 'block_aiassistant'));

$configurationrepository = new configuration_repository();
$currentbinding = $configurationrepository->get_placement_chat_binding((int) $placement->id);
$currentsettings = $configurationrepository->get_placement_settings((int) $placement->id);
$connectionrepository = new connection_repository();
$connections = [];
$catalogues = [];
$availableconnections = $connectionrepository->get_available(
    $context,
    configuration_repository::CHAT_PROVIDERS,
    $currentbinding && $currentbinding->connectionid ? (int) $currentbinding->connectionid : null
);
foreach ($availableconnections as $connection) {
    $connections[(int) $connection->id] = format_string($connection->name)
        . ' — ' . provider_registry::choices()[$connection->providercode];
    $catalogues[(int) $connection->id] = [];
    foreach ($connectionrepository->get_models((int) $connection->id) as $model) {
        if (!$model->enabled) {
            continue;
        }
        $label = trim((string) $model->displayname);
        $catalogues[(int) $connection->id][(string) $model->modelcode] =
            $label !== '' && $label !== $model->modelcode
                ? $label . ' — ' . $model->modelcode
                : (string) $model->modelcode;
    }
}
$assistantdefaults = \block_aiassistant\local\configuration\resolver::global_defaults();
$assistantbinding = $configurationrepository->get_chat_binding((int) $assistant->id);
$assistantsettings = $configurationrepository->get_settings((int) $assistant->id);
$globalchatdefault = \block_aiassistant\local\configuration\resolver::global_chat_default();
$assistantdefaults['chat'] = $globalchatdefault
    ? format_string($globalchatdefault->connectionname) . ' — ' . $globalchatdefault->modelcode
    : get_string('configuration:defaultchatempty', 'block_aiassistant');
if ($assistantbinding && $assistantbinding->valuemode === 'value') {
    $defaultconnection = $DB->get_record('block_aiassistant_conn', [
        'id' => $assistantbinding->connectionid,
    ], '*', MUST_EXIST);
    $defaultmodel = $DB->get_record('block_aiassistant_model', [
        'id' => $assistantbinding->modelrecordid,
    ], '*', MUST_EXIST);
    $assistantdefaults['chat'] = format_string($defaultconnection->name)
        . ' — ' . $defaultmodel->modelcode;
} else if ($assistantbinding && $assistantbinding->valuemode === 'disabled') {
    $assistantdefaults['chat'] = get_string('configuration:defaultdisabled', 'block_aiassistant');
}
foreach ($assistantsettings as $settingkey => $setting) {
    if (!array_key_exists($settingkey, $assistantdefaults) || $setting->valuemode === 'inherit') {
        continue;
    }
    if ($setting->valuemode === 'disabled') {
        $assistantdefaults[$settingkey] = in_array($settingkey, ['conversationstarters', 'tools'], true) ? [] : null;
        continue;
    }
    $assistantdefaults[$settingkey] = json_decode($setting->valuejson, true, 512, JSON_THROW_ON_ERROR);
}

$form = new chat_binding_form($pageurl, [
    'assistantid' => $assistant->id,
    'returncontextid' => $context->id,
    'assistantname' => format_string($assistant->name, true, ['context' => $context]),
    'connections' => $connections,
    'catalogues' => $catalogues,
    'defaultmodelsource' => !empty($catalogues[(int) array_key_first($connections)]) ? 'catalogue' : 'manual',
    'defaultvalues' => $assistantdefaults,
]);
if ($form->is_cancelled()) {
    redirect($returnurl);
}
$defaults = (object) [
    'chatmode' => $currentbinding ? $currentbinding->valuemode : 'inherit',
    'instructionsmode' => 'inherit',
    'maxoutputtokensmode' => 'inherit',
    'conversationstartersmode' => 'inherit',
    'toolsmode' => 'inherit',
    'welcomemessagemode' => 'inherit',
    'websearchmode' => 'inherit',
    'autocontextmode' => 'inherit',
    'modelsource' => !empty($catalogues[(int) array_key_first($connections)]) ? 'catalogue' : 'manual',
];
if ($currentbinding) {
    $defaults->connectionid = $currentbinding->connectionid;
    if ($currentbinding->modelrecordid) {
        $model = $DB->get_record('block_aiassistant_model', [
            'id' => $currentbinding->modelrecordid,
        ], '*', MUST_EXIST);
        if (isset($catalogues[(int) $currentbinding->connectionid][(string) $model->modelcode])) {
            $defaults->modelsource = 'catalogue';
            $fieldname = 'catalogmodel_' . (int) $currentbinding->connectionid;
            $defaults->$fieldname = $model->modelcode;
        } else {
            $defaults->modelsource = 'manual';
            $defaults->modelcode = $model->modelcode;
        }
    }
}
foreach ($currentsettings as $settingkey => $setting) {
    $modekey = $settingkey . 'mode';
    $defaults->$modekey = $setting->valuemode;
    if ($setting->valuemode !== 'value' || $setting->valuejson === null) {
        continue;
    }
    $value = json_decode($setting->valuejson, true, 512, JSON_THROW_ON_ERROR);
    $defaults->$settingkey = $settingkey === 'conversationstarters'
        ? implode("\n", $value)
        : $value;
}
$form->set_data($defaults);
if ($data = $form->get_configuration_data()) {
    $configurationrepository->save_placement_configuration((int) $placement->id, (array) $data);
    redirect(
        $returnurl,
        get_string('configuration:saved', 'block_aiassistant'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('configuration:placement', 'block_aiassistant'));
echo $OUTPUT->notification(get_string('configuration:placementinheritance', 'block_aiassistant'), 'info');
if (has_capability('block/aiassistant:manageknowledge', $context)) {
    echo html_writer::div(
        html_writer::link(
            new moodle_url('/blocks/aiassistant/knowledge.php', ['blockinstanceid' => $blockinstanceid]),
            get_string('knowledge:managelink', 'block_aiassistant'),
            ['class' => 'btn btn-outline-secondary']
        ),
        'mb-3'
    );
}
$form->display();
echo $OUTPUT->footer();
