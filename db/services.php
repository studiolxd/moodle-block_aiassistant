<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

$functions = [
    'block_aiassistant_get_conversation_state' => [
        'classname' => \block_aiassistant\external\get_conversation_state::class,
        'description' => 'Load the current user conversation navigation and message history.',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
        'capabilities' => 'block/aiassistant:use,block/aiassistant:viewownconversations',
    ],
];
