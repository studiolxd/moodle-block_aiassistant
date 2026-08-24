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
 * List reusable assistants owned by one context.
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

use block_aiassistant\local\assistant\repository;
use block_aiassistant\local\configuration\resolver;

$contextid = optional_param('contextid', context_system::instance()->id, PARAM_INT);
$context = context::instance_by_id($contextid, MUST_EXIST);
if ($context->contextlevel === CONTEXT_SYSTEM) {
    admin_externalpage_setup('block_aiassistant_assistants');
} else {
    require_login();
    $PAGE->set_context($context);
}
require_capability('block/aiassistant:manageassistant', $context);

$repository = new repository();
$isglobalview = $context->contextlevel === CONTEXT_SYSTEM;
$pageurl = new moodle_url('/blocks/aiassistant/assistants.php', ['contextid' => $contextid]);
$deleteid = optional_param('delete', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('assistants', 'block_aiassistant'));
$PAGE->set_heading(get_string('assistants', 'block_aiassistant'));

if ($deleteid) {
    $assistant = $repository->get_managed($deleteid);
    if (!$isglobalview && (int) $assistant->contextid !== $contextid) {
        throw new moodle_exception('error:assistantcontextmismatch', 'block_aiassistant');
    }
    if ($confirm && confirm_sesskey()) {
        $repository->delete($deleteid);
        redirect(
            $pageurl,
            get_string('assistant:deleted', 'block_aiassistant'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    echo $OUTPUT->header();
    block_aiassistant_print_admin_tabs('assistants', $context);
    echo $OUTPUT->heading(get_string('assistant:delete', 'block_aiassistant'));
    echo $OUTPUT->confirm(
        get_string('assistant:deleteconfirm', 'block_aiassistant', format_string($assistant->name)),
        new moodle_url($pageurl, ['delete' => $deleteid, 'confirm' => 1, 'sesskey' => sesskey()]),
        $pageurl
    );
    echo $OUTPUT->footer();
    exit;
}

$rows = [];
$assistants = $isglobalview ? $repository->get_all_managed() : $repository->get_owned($context);
foreach ($assistants as $assistant) {
    $ownercontext = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
    $displaystatus = resolver::assistant_configuration_status($assistant);
    $rows[] = [
        'name' => (string) $assistant->name,
        'description' => (string) ($assistant->description ?? ''),
        'status' => get_string('assistant:status:' . $displaystatus, 'block_aiassistant'),
        'statusclass' => match ($displaystatus) {
            'configured', 'configured_default' => 'success',
            'disabled' => 'secondary',
            'deleting' => 'danger',
            default => 'warning',
        },
        'ownercontext' => $ownercontext->get_context_name(),
        'configureurl' => (new moodle_url('/blocks/aiassistant/assistant_config.php', [
            'assistantid' => $assistant->id,
            'returncontextid' => $contextid,
        ]))->out(false),
        'editurl' => (new moodle_url('/blocks/aiassistant/assistant.php', [
            'id' => $assistant->id,
            'contextid' => $assistant->contextid,
            'returncontextid' => $contextid,
        ]))->out(false),
        'deleteurl' => (new moodle_url($pageurl, ['delete' => $assistant->id]))->out(false),
    ];
}

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('assistants', $context);
echo $OUTPUT->heading(get_string('assistants', 'block_aiassistant'));
echo $OUTPUT->render_from_template('block_aiassistant/assistants', [
    'assistants' => $rows,
    'hasassistants' => !empty($rows),
    'contextname' => $context->get_context_name(),
    'showallcontexts' => $isglobalview,
    'cancreate' => has_capability('block/aiassistant:createassistant', $context),
    'addurl' => (new moodle_url('/blocks/aiassistant/assistant.php', [
        'contextid' => $contextid,
    ]))->out(false),
]);
echo $OUTPUT->footer();
