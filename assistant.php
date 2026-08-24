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
 * Create, edit, or delete a reusable assistant.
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

use block_aiassistant\form\assistant_form;
use block_aiassistant\local\assistant\repository;

$assistantid = optional_param('id', 0, PARAM_INT);
$contextid = required_param('contextid', PARAM_INT);
$returncontextid = optional_param('returncontextid', $contextid, PARAM_INT);
$context = context::instance_by_id($contextid, MUST_EXIST);
context::instance_by_id($returncontextid, MUST_EXIST);
$repository = new repository();
$assistant = $assistantid ? $repository->get_managed($assistantid) : null;
if ($assistant && (int) $assistant->contextid !== $contextid) {
    throw new moodle_exception('error:assistantcontextmismatch', 'block_aiassistant');
}
if (!$assistant) {
    require_capability('block/aiassistant:createassistant', $context);
}

if ($context->contextlevel === CONTEXT_SYSTEM) {
    admin_externalpage_setup('block_aiassistant_assistants');
} else {
    require_login();
    $PAGE->set_context($context);
}

$returnurl = new moodle_url('/blocks/aiassistant/assistants.php', ['contextid' => $returncontextid]);
$pageurl = new moodle_url('/blocks/aiassistant/assistant.php', [
    'contextid' => $contextid,
    'returncontextid' => $returncontextid,
]);
if ($assistantid) {
    $pageurl->param('id', $assistantid);
}
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string($assistant ? 'assistant:edit' : 'assistant:add', 'block_aiassistant'));
$PAGE->set_heading(get_string('assistants', 'block_aiassistant'));

$form = new assistant_form($pageurl, [
    'contextid' => $contextid,
    'contextname' => $context->get_context_name(),
]);
if ($form->is_cancelled()) {
    redirect($returnurl);
}
if ($assistant) {
    $defaults = clone $assistant;
    $defaults->enabled = $assistant->status !== 'disabled';
    $repository->prepare_avatar_draft_area($assistant, $defaults);
    $form->set_data($defaults);
}
if ($data = $form->get_data()) {
    if ((int) $data->contextid !== $contextid) {
        throw new moodle_exception('error:assistantcontextmismatch', 'block_aiassistant');
    }
    if ($assistant) {
        $repository->update($assistantid, (array) $data);
        $message = get_string('assistant:updated', 'block_aiassistant');
    } else {
        $repository->create($context, (array) $data);
        $message = get_string('assistant:created', 'block_aiassistant');
    }
    redirect($returnurl, $message, null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('assistants', $context);
echo $OUTPUT->heading(get_string($assistant ? 'assistant:edit' : 'assistant:add', 'block_aiassistant'));
$form->display();
echo $OUTPUT->footer();
