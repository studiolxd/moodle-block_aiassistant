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
 * Backup task registering the block's own structure step.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/blocks/aiassistant/backup/moodle2/backup_aiassistant_stepslib.php');

/**
 * Specialised backup task for the aiassistant block: it owns its own placement,
 * scope, binding, setting, and knowledge-base rows, none of which Moodle's
 * generic block backup (block_instances + configdata) is aware of.
 */
class backup_aiassistant_block_task extends backup_block_task {
    /**
     * No block-specific backup settings; the default block settings suffice.
     */
    protected function define_my_settings() {
    }

    /**
     * Register this task's structure step.
     */
    protected function define_my_steps() {
        $this->add_step(new backup_aiassistant_block_structure_step('aiassistant_structure', 'aiassistant.xml'));
    }

    /**
     * This block stores no file areas of its own on the block instance.
     */
    public function get_fileareas() {
        return [];
    }

    /**
     * The block's configdata has no encoded (base64) attributes.
     */
    public function get_configdata_encoded_attributes() {
        return [];
    }

    /**
     * No block content contains links that need remapping.
     * @param string $content
     */
    public static function encode_content_links($content) {
        return $content;
    }
}
