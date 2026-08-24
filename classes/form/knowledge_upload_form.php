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

use block_aiassistant\local\knowledge\repository as knowledge_repository;
use moodleform;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Single-file upload form for one knowledge base (assistant base or placement overlay).
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class knowledge_upload_form extends moodleform {
    /**
     * Define the single required-document-file field.
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement(
            'filepicker',
            'documentfile',
            get_string('knowledge:document', 'block_aiassistant'),
            null,
            knowledge_repository::UPLOAD_FILE_OPTIONS
        );
        $mform->addRule('documentfile', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('documentfile', 'knowledge:document', 'block_aiassistant');

        $this->add_action_buttons(false, get_string('knowledge:upload', 'block_aiassistant'));
    }
}
