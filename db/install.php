<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

/**
 * Create the root configuration scope after XMLDB has created the tables.
 */
function xmldb_block_aiassistant_install(): void {
    global $DB;

    $now = time();
    $DB->insert_record('block_aiassistant_cfgscope', (object) [
        'parentid' => null,
        'scopekind' => 'global',
        'revision' => 1,
        'timecreated' => $now,
        'timemodified' => $now,
    ]);
}

