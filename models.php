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
 * Show the cached model catalogue for one connection.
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

$connectionid = required_param('connectionid', PARAM_INT);
$repository = new repository();
$connection = $repository->get($connectionid);
$pageurl = new moodle_url('/blocks/aiassistant/models.php', ['connectionid' => $connectionid]);
$returnurl = new moodle_url('/blocks/aiassistant/connections.php');
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('connection:modelcatalogue', 'block_aiassistant'));
$PAGE->set_heading(get_string('connections', 'block_aiassistant'));

$rows = [];
foreach ($repository->get_models($connectionid) as $model) {
    $rows[] = [
        'displayname' => format_string($model->displayname),
        'modelcode' => $model->modelcode,
        'source' => get_string('connection:modelsource:' . $model->source, 'block_aiassistant'),
        'enabled' => (bool) $model->enabled,
        'status' => get_string(
            $model->enabled ? 'connection:modelenabled' : 'connection:modelunavailable',
            'block_aiassistant'
        ),
        'statusclass' => $model->enabled ? 'success' : 'secondary',
        'fetchedat' => $model->fetchedat ? userdate((int) $model->fetchedat) : '',
        'expiresat' => $model->expiresat ? userdate((int) $model->expiresat) : '',
    ];
}

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('connections');
echo $OUTPUT->heading(get_string(
    'connection:modelcataloguefor',
    'block_aiassistant',
    format_string($connection->name)
));
echo $OUTPUT->render_from_template('block_aiassistant/models', [
    'models' => $rows,
    'hasmodels' => !empty($rows),
    'returnurl' => $returnurl->out(false),
]);
echo $OUTPUT->footer();
