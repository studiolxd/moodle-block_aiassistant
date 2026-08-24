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
 * Manage a knowledge base's uploaded documents.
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

use block_aiassistant\form\knowledge_upload_form;
use block_aiassistant\local\knowledge\repository as knowledge_repository;

$assistantid = optional_param('assistantid', 0, PARAM_INT);
$blockinstanceid = optional_param('blockinstanceid', 0, PARAM_INT);
$global = optional_param('global', 0, PARAM_BOOL);
$deleteid = optional_param('delete', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

if ($global) {
    $context = context_system::instance();
    $globalscope = $DB->get_record(
        'block_aiassistant_cfgscope',
        ['scopekind' => 'global', 'parentid' => null],
        '*',
        MUST_EXIST
    );
    $scopeid = (int) $globalscope->id;
    $heading = get_string('knowledge:global', 'block_aiassistant');
    $pageurl = new moodle_url('/blocks/aiassistant/knowledge.php', ['global' => 1]);
    $returnurl = new moodle_url('/blocks/aiassistant/general.php');
} else if ($assistantid) {
    $assistant = (new \block_aiassistant\local\assistant\repository())->get_managed($assistantid);
    $context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
    $scopeid = (int) $assistant->configscopeid;
    $heading = format_string($assistant->name, true, ['context' => $context]);
    $pageurl = new moodle_url('/blocks/aiassistant/knowledge.php', ['assistantid' => $assistantid]);
    $returnurl = new moodle_url('/blocks/aiassistant/assistant_config.php', ['assistantid' => $assistantid]);
} else if ($blockinstanceid) {
    $placement = (new \block_aiassistant\local\placement\repository())->get_by_block_instance($blockinstanceid);
    if (!$placement) {
        throw new moodle_exception('notconfigured', 'block_aiassistant');
    }
    $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
    $scopeid = (int) $placement->configscopeid;
    $heading = get_string('configuration:placement', 'block_aiassistant');
    $pageurl = new moodle_url('/blocks/aiassistant/knowledge.php', ['blockinstanceid' => $blockinstanceid]);
    $returnurl = new moodle_url('/blocks/aiassistant/placement_config.php', ['blockinstanceid' => $blockinstanceid]);
} else {
    throw new moodle_exception('error:placementnotavailable', 'block_aiassistant');
}
require_capability('block/aiassistant:manageknowledge', $context);

if ($context->contextlevel === CONTEXT_SYSTEM) {
    admin_externalpage_setup('block_aiassistant_assistants');
} else {
    require_login();
    $PAGE->set_context($context);
}
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('knowledge:heading', 'block_aiassistant'));
$PAGE->set_heading($heading);

$repository = new knowledge_repository();
$kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $scopeid], '*', MUST_EXIST);

if ($deleteid) {
    if ($confirm && confirm_sesskey()) {
        $repository->delete_document($deleteid, $context);
        redirect(
            $pageurl,
            get_string('knowledge:documentdeleted', 'block_aiassistant'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('knowledge:heading', 'block_aiassistant'));
    echo $OUTPUT->confirm(
        get_string('knowledge:deleteconfirm', 'block_aiassistant'),
        new moodle_url($pageurl, ['delete' => $deleteid, 'confirm' => 1, 'sesskey' => sesskey()]),
        $pageurl
    );
    echo $OUTPUT->footer();
    exit;
}

$form = new knowledge_upload_form($pageurl);
if ($form->is_cancelled()) {
    redirect($returnurl);
}
if ($data = $form->get_data()) {
    $repository->upload_document((int) $kbase->id, $context, (int) $data->documentfile, (int) $USER->id);
    redirect(
        $pageurl,
        get_string('knowledge:documentuploaded', 'block_aiassistant'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$documents = array_map(static function (stdClass $doc) use ($pageurl): array {
    return [
        'name' => $doc->name,
        'status' => get_string('knowledge:status:' . $doc->status, 'block_aiassistant'),
        'statusclass' => match ($doc->status) {
            'ready' => 'success',
            'failed' => 'danger',
            'pending', 'processing' => 'warning',
            default => 'secondary',
        },
        'timemodified' => userdate($doc->timemodified),
        'deleteurl' => (new moodle_url($pageurl, ['delete' => $doc->id]))->out(false),
    ];
}, $repository->get_documents((int) $kbase->id, $context));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('knowledge:heading', 'block_aiassistant'));
echo html_writer::div(
    html_writer::link($returnurl, get_string('back')),
    'mb-3'
);
echo $OUTPUT->notification(get_string('knowledge:formatnotice', 'block_aiassistant'), 'info');
$form->display();
echo $OUTPUT->render_from_template('block_aiassistant/knowledge', [
    'documents' => $documents,
    'hasdocuments' => !empty($documents),
]);
echo $OUTPUT->footer();
