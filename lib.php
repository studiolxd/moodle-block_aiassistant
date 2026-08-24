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
 * Library functions called directly by Moodle core.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Print navigation shared by the plugin administration pages.
 *
 * Tabs are capability-aware so a user never receives a navigation link to a
 * page they cannot access.
 *
 * @param string $current Selected tab identifier.
 * @param context|null $assistantcontext Context used by the assistant tab.
 */
function block_aiassistant_print_admin_tabs(
    string $current,
    ?context $assistantcontext = null
): void {
    global $OUTPUT;

    $systemcontext = context_system::instance();
    $assistantcontext = $assistantcontext ?? $systemcontext;
    $tabs = [];
    if (has_capability('moodle/site:config', $systemcontext)) {
        $tabs[] = new tabobject(
            'settings',
            new moodle_url('/blocks/aiassistant/general.php'),
            get_string('settings:general', 'block_aiassistant')
        );
    }
    if (has_capability('block/aiassistant:managecredentials', $systemcontext)) {
        $tabs[] = new tabobject(
            'connections',
            new moodle_url('/blocks/aiassistant/connections.php'),
            get_string('connections', 'block_aiassistant')
        );
    }
    if (has_capability('block/aiassistant:manageassistant', $assistantcontext)) {
        $tabs[] = new tabobject(
            'assistants',
            new moodle_url('/blocks/aiassistant/assistants.php', [
                'contextid' => $assistantcontext->id,
            ]),
            get_string('assistants', 'block_aiassistant')
        );
    }

    if (count($tabs) > 1) {
        echo $OUTPUT->tabtree($tabs, $current);
    }
}

/**
 * Serve an assistant's uploaded avatar image.
 *
 * Avatars are not sensitive; any authenticated, non-guest user may view one.
 *
 * @param stdClass|null $course
 * @param stdClass|null $cm
 * @param context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool
 */
function block_aiassistant_pluginfile(
    $course,
    $cm,
    context $context,
    string $filearea,
    array $args,
    bool $forcedownload,
    array $options = []
): bool {
    if ($filearea !== 'avatar') {
        return false;
    }
    require_login();
    if (isguestuser()) {
        return false;
    }
    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'block_aiassistant', 'avatar', $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
    return true;
}
