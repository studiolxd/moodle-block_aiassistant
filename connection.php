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
 * Create or edit a named provider connection.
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

use block_aiassistant\form\connection_form;
use block_aiassistant\local\connection\checker;
use block_aiassistant\local\connection\repository;

admin_externalpage_setup('block_aiassistant_connections');
require_capability('block/aiassistant:managecredentials', context_system::instance());

$connectionid = optional_param('id', 0, PARAM_INT);
$repository = new repository();
$connection = $connectionid ? $repository->get($connectionid) : null;
$haskey = $connection ? $repository->has_api_key($connectionid) : false;
$returnurl = new moodle_url('/blocks/aiassistant/connections.php');
$pageurl = new moodle_url('/blocks/aiassistant/connection.php', $connectionid ? ['id' => $connectionid] : []);
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string($connection ? 'connection:edit' : 'connection:add', 'block_aiassistant'));
$PAGE->set_heading(get_string('connections', 'block_aiassistant'));

$form = new connection_form($pageurl, [
    'isedit' => (bool) $connection,
    'haskey' => $haskey,
    'providercode' => $connection ? (string) $connection->providercode : '',
]);

if ($form->is_cancelled()) {
    redirect($returnurl);
}

if ($connection) {
    $defaults = (array) $connection;
    $options = json_decode((string) $connection->nonsecretjson, true) ?: [];
    $defaults += array_intersect_key($options, array_flip(['endpoint', 'organization', 'project']));
    $form->set_data($defaults);
}

if ($data = $form->get_data()) {
    $values = (array) $data;
    if ($connection) {
        $repository->update($connectionid, $values);
        $savedconnectionid = $connectionid;
        $message = get_string('connection:updated', 'block_aiassistant');
    } else {
        $savedconnectionid = $repository->create($values);
        $message = get_string('connection:created', 'block_aiassistant');
    }
    $messagetype = \core\output\notification::NOTIFY_SUCCESS;
    if (
        !empty($data->enabled) && in_array(
            (string) $data->providercode,
            \block_aiassistant\local\configuration\repository::CHAT_PROVIDERS,
            true
        )
    ) {
        $result = (new checker($repository))->check($savedconnectionid);
        $message = get_string(
            $result->available ? 'connection:savedandchecked' : 'connection:savedcheckfailed',
            'block_aiassistant',
            $result->available ? count($result->models) : null
        );
        $messagetype = $result->available
            ? \core\output\notification::NOTIFY_SUCCESS
            : \core\output\notification::NOTIFY_WARNING;
    }
    redirect($returnurl, $message, null, $messagetype);
}

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('connections');
echo $OUTPUT->heading(get_string($connection ? 'connection:edit' : 'connection:add', 'block_aiassistant'));
$form->display();
echo $OUTPUT->footer();
