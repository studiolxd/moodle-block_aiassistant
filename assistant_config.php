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
 * Configure an assistant's independently inherited chat, tools, and knowledge settings.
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
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/blocks/aiassistant/lib.php');

use block_aiassistant\form\chat_binding_form;
use block_aiassistant\local\configuration\repository as configuration_repository;
use block_aiassistant\local\connection\provider_registry;
use block_aiassistant\local\connection\repository as connection_repository;

$assistantid = required_param('assistantid', PARAM_INT);
$returncontextid = optional_param('returncontextid', context_system::instance()->id, PARAM_INT);
$assistantrepository = new \block_aiassistant\local\assistant\repository();
$assistant = $assistantrepository->get_managed($assistantid);
$context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
context::instance_by_id($returncontextid, MUST_EXIST);
require_capability('block/aiassistant:selectprovider', $context);

if ($context->contextlevel === CONTEXT_SYSTEM) {
    admin_externalpage_setup('block_aiassistant_assistants');
} else {
    require_login();
    $PAGE->set_context($context);
}

$pageurl = new moodle_url('/blocks/aiassistant/assistant_config.php', [
    'assistantid' => $assistantid,
    'returncontextid' => $returncontextid,
]);
$returnurl = new moodle_url('/blocks/aiassistant/assistants.php', [
    'contextid' => $returncontextid,
]);
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('configuration:assistant', 'block_aiassistant'));
$PAGE->set_heading(get_string('assistants', 'block_aiassistant'));

$configurationrepository = new configuration_repository();
$currentbinding = $configurationrepository->get_chat_binding($assistantid);
$currentsettings = $configurationrepository->get_settings($assistantid);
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

$globaldefaults = \block_aiassistant\local\configuration\resolver::global_defaults();
$globalchatdefault = \block_aiassistant\local\configuration\resolver::global_chat_default();
$globaldefaults['chat'] = $globalchatdefault
    ? format_string($globalchatdefault->connectionname) . ' — ' . $globalchatdefault->modelcode
    : get_string('configuration:defaultchatempty', 'block_aiassistant');
$form = new chat_binding_form($pageurl, [
    'assistantid' => $assistantid,
    'returncontextid' => $returncontextid,
    'assistantname' => format_string($assistant->name, true, ['context' => $context]),
    'connections' => $connections,
    'catalogues' => $catalogues,
    'defaultmodelsource' => !empty($catalogues[(int) array_key_first($connections)]) ? 'catalogue' : 'manual',
    'defaultvalues' => $globaldefaults,
    'showknowledgemode' => true,
]);
if ($form->is_cancelled()) {
    redirect($returnurl);
}
$currentknowledgebinding = $configurationrepository->get_knowledge_binding($assistantid);
$defaults = (object) [
    'chatmode' => $currentbinding ? $currentbinding->valuemode : 'inherit',
    'instructionsmode' => 'inherit',
    'maxoutputtokensmode' => 'inherit',
    'conversationstartersmode' => 'inherit',
    'toolsmode' => 'inherit',
    'welcomemessagemode' => 'inherit',
    'websearchmode' => 'inherit',
    'autocontextmode' => 'inherit',
    'knowledgemode' => $currentknowledgebinding ? $currentknowledgebinding->valuemode : 'inherit',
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
    if ((int) $data->assistantid !== $assistantid) {
        throw new moodle_exception('error:assistantcontextmismatch', 'block_aiassistant');
    }
    $configurationrepository->save_assistant_configuration($assistantid, (array) $data);
    redirect(
        $returnurl,
        get_string('configuration:saved', 'block_aiassistant'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('assistants', $context);
echo $OUTPUT->heading(get_string('configuration:assistant', 'block_aiassistant'));
if (has_capability('block/aiassistant:manageknowledge', $context)) {
    echo html_writer::div(
        html_writer::link(
            new moodle_url('/blocks/aiassistant/knowledge.php', ['assistantid' => $assistantid]),
            get_string('knowledge:managelink', 'block_aiassistant'),
            ['class' => 'btn btn-outline-secondary']
        ),
        'mb-3'
    );
}
$form->display();
echo $OUTPUT->footer();
