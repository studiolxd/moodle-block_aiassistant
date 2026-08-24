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

$documentroot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), DIRECTORY_SEPARATOR);
$configfile = $documentroot !== '' ? $documentroot . '/config.php' : __DIR__ . '/../../config.php';
if (!is_readable($configfile)) {
    $configfile = __DIR__ . '/../../config.php';
}
require_once($configfile);

$publicid = required_param('placement', PARAM_ALPHANUMEXT);
$placement = (new \block_aiassistant\local\placement\repository())
    ->get_with_assistant_by_publicid($publicid);
if (!$placement || $placement->status !== 'active') {
    throw new moodle_exception('error:placementnotavailable', 'block_aiassistant');
}

$context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
$PAGE->set_context($context);
$PAGE->set_url('/blocks/aiassistant/chat.php', ['placement' => $publicid]);
require_login();
require_capability('block/aiassistant:use', $context);

$PAGE->set_pagelayout('standard');
$view = \block_aiassistant\local\output\chat_view::build(
    $placement,
    $context,
    'block-aiassistant-page-' . (int) $placement->id
);
$PAGE->set_title($view['name']);
$PAGE->set_heading($view['name']);
$PAGE->navbar->add($view['name']);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('block_aiassistant/full_page', $view);
echo $OUTPUT->footer();
