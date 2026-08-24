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
 * List and manage named provider connections.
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

use block_aiassistant\local\connection\repository;

admin_externalpage_setup('block_aiassistant_connections');
require_capability('block/aiassistant:managecredentials', context_system::instance());

$repository = new repository();
$pageurl = new moodle_url('/blocks/aiassistant/connections.php');
$deleteid = optional_param('delete', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('connections', 'block_aiassistant'));
$PAGE->set_heading(get_string('connections', 'block_aiassistant'));

if ($deleteid) {
    $connection = $repository->get($deleteid);
    if ($confirm && confirm_sesskey()) {
        $repository->delete($deleteid);
        redirect(
            $pageurl,
            get_string('connection:deleted', 'block_aiassistant'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    echo $OUTPUT->header();
    block_aiassistant_print_admin_tabs('connections');
    echo $OUTPUT->heading(get_string('connection:delete', 'block_aiassistant'));
    echo $OUTPUT->confirm(
        get_string('connection:deleteconfirm', 'block_aiassistant', format_string($connection->name)),
        new moodle_url($pageurl, ['delete' => $deleteid, 'confirm' => 1, 'sesskey' => sesskey()]),
        $pageurl
    );
    echo $OUTPUT->footer();
    exit;
}

$rows = [];
foreach ($repository->get_all() as $connection) {
    $checkerror = '';
    if ($connection->lastcheckerror) {
        $checkerror = match (true) {
            in_array($connection->lastcheckerror, ['http_401', 'http_403'], true) =>
                get_string('connection:checkerror:authentication', 'block_aiassistant'),
            $connection->lastcheckerror === 'http_429' =>
                get_string('connection:checkerror:ratelimit', 'block_aiassistant'),
            $connection->lastcheckerror === 'transport' =>
                get_string('connection:checkerror:transport', 'block_aiassistant'),
            $connection->lastcheckerror === 'invalid_response' =>
                get_string('connection:checkerror:response', 'block_aiassistant'),
            $connection->lastcheckerror === 'missing_credentials' =>
                get_string('connection:checkerror:credentials', 'block_aiassistant'),
            default => get_string('connection:checkerror:remote', 'block_aiassistant'),
        };
    }
    $rows[] = [
        'name' => format_string($connection->name),
        'provider' => get_string('provider:' . $connection->providercode, 'block_aiassistant'),
        'status' => get_string('connection:status:' . $connection->status, 'block_aiassistant'),
        'statusclass' => match ($connection->status) {
            'ready' => 'success',
            'degraded' => 'warning',
            'disabled' => 'secondary',
            default => 'info',
        },
        'enabled' => (bool) $connection->enabled,
        'hasapikey' => $repository->has_api_key((int) $connection->id),
        'modelcount' => $repository->count_enabled_models((int) $connection->id),
        'modelsurl' => (new moodle_url('/blocks/aiassistant/models.php', [
            'connectionid' => $connection->id,
        ]))->out(false),
        'lastchecked' => $connection->lastchecked ? userdate((int) $connection->lastchecked) : '',
        'checkerror' => $checkerror,
        'editurl' => (new moodle_url('/blocks/aiassistant/connection.php', ['id' => $connection->id]))->out(false),
        'deleteurl' => (new moodle_url($pageurl, ['delete' => $connection->id]))->out(false),
    ];
}

$templatedata = [
    'connections' => $rows,
    'hasconnections' => !empty($rows),
    'addurl' => (new moodle_url('/blocks/aiassistant/connection.php'))->out(false),
];

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('connections');
echo $OUTPUT->heading(get_string('connections', 'block_aiassistant'));
echo $OUTPUT->render_from_template('block_aiassistant/connections', $templatedata);
echo $OUTPUT->footer();
