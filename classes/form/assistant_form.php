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

declare(strict_types=1);

namespace block_aiassistant\form;

use moodleform;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Reusable assistant metadata form.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class assistant_form extends moodleform {
    /**
     * Define fields.
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id', 0);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'contextid', (int) $this->_customdata['contextid']);
        $mform->setType('contextid', PARAM_INT);

        $mform->addElement(
            'static',
            'ownercontext',
            get_string('assistant:ownercontext', 'block_aiassistant'),
            (string) $this->_customdata['contextname']
        );
        $mform->addElement('text', 'name', get_string('assistant:name', 'block_aiassistant'), [
            'maxlength' => 255,
            'size' => 60,
        ]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', get_string('required'), 'required', null, 'client');

        $mform->addElement(
            'textarea',
            'description',
            get_string('assistant:description', 'block_aiassistant'),
            ['rows' => 6, 'cols' => 70]
        );
        $mform->setType('description', PARAM_TEXT);
        $mform->addElement('advcheckbox', 'enabled', get_string('assistant:enabled', 'block_aiassistant'));
        $mform->setDefault('enabled', 1);
        $mform->addHelpButton('enabled', 'assistant:enabled', 'block_aiassistant');

        $mform->addElement(
            'filemanager',
            'avatarfile',
            get_string('assistant:avatar', 'block_aiassistant'),
            null,
            \block_aiassistant\local\assistant\repository::AVATAR_FILE_OPTIONS
        );
        $mform->addHelpButton('avatarfile', 'assistant:avatar', 'block_aiassistant');

        $this->add_action_buttons(true, get_string('savechanges'));
    }
}
