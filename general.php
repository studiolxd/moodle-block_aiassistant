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
 * Plugin-wide general settings page.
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

admin_externalpage_setup('block_aiassistant_general');

$adminroot = admin_get_root();
$settingspage = $adminroot->locate('blocksettingaiassistant', true);
if (!$settingspage instanceof admin_settingpage || !$settingspage->check_access()) {
    throw new moodle_exception('accessdenied', 'admin');
}

$errormessage = '';
if ($data = data_submitted()) {
    require_sesskey();
    if (isset($data->action) && $data->action === 'save-settings') {
        $count = admin_write_settings($data);
        if (empty($adminroot->errors)) {
            redirect(
                $PAGE->url,
                $count ? get_string('changessaved') : null,
                null,
                $count ? \core\output\notification::NOTIFY_SUCCESS : null
            );
        }
        $errormessage = get_string('errorwithsettings', 'admin');
        $firsterror = reset($adminroot->errors);
        $PAGE->set_focuscontrol($firsterror->id);
        $settingspage = admin_get_root()->locate('blocksettingaiassistant', true);
    }
}

$PAGE->set_title(get_string('settings:general', 'block_aiassistant'));

echo $OUTPUT->header();
block_aiassistant_print_admin_tabs('settings');
echo $OUTPUT->heading(get_string('settings:general', 'block_aiassistant'));
if ($errormessage !== '') {
    echo $OUTPUT->notification($errormessage, \core\output\notification::NOTIFY_ERROR);
}

if (has_capability('block/aiassistant:manageknowledge', context_system::instance())) {
    echo html_writer::div(
        html_writer::link(
            new moodle_url('/blocks/aiassistant/knowledge.php', ['global' => 1]),
            get_string('knowledge:globallink', 'block_aiassistant'),
            ['class' => 'btn btn-outline-secondary']
        ),
        'mb-3'
    );
}

echo $OUTPUT->render_from_template('block_aiassistant/settings', [
    'actionurl' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'settings' => $settingspage->output_html(),
    'showsave' => $settingspage->show_save(),
]);

$PAGE->requires->js_call_amd('core_form/changechecker', 'watchFormById', ['adminsettings']);
if ($settingspage->has_dependencies()) {
    echo $OUTPUT->render_from_template('core_admin/settings_showhide', [
        'dependencies' => json_encode($settingspage->get_dependencies_for_javascript()),
    ]);
}
echo $OUTPUT->footer();
