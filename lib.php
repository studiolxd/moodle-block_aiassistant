<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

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
