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

defined('MOODLE_INTERNAL') || die();

/**
 * Configuration form for an assistant block placement.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class block_aiassistant_edit_form extends block_edit_form {
    /**
     * The site-wide default presentation mode, falling back to inline.
     *
     * @return string
     */
    private static function default_presentation(): string {
        $default = get_config('block_aiassistant', 'defaultpresentation');
        return in_array($default, ['inline', 'modal', 'drawer', 'floating', 'fullpage'], true)
            ? $default
            : 'inline';
    }

    /**
     * Add assistant selection and inline creation controls.
     *
     * @param MoodleQuickForm $mform
     */
    protected function specific_definition($mform): void {
        $mform->addElement('header', 'configheader', get_string('placement:settings', 'block_aiassistant'));

        $presentations = [
            'inherit' => get_string('placement:presentation:inherit', 'block_aiassistant', get_string(
                'placement:presentation:' . self::default_presentation(),
                'block_aiassistant'
            )),
        ];
        foreach (['inline', 'modal', 'drawer', 'floating', 'fullpage'] as $presentation) {
            $presentations[$presentation] = get_string(
                'placement:presentation:' . $presentation,
                'block_aiassistant'
            );
        }
        $mform->addElement(
            'select',
            'config_presentation',
            get_string('placement:presentation', 'block_aiassistant'),
            $presentations
        );
        $mform->setType('config_presentation', PARAM_ALPHA);
        $mform->setDefault('config_presentation', $this->block->config->presentation ?? 'inherit');

        $placementrepository = new \block_aiassistant\local\placement\repository();
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $context = $this->block->context;
        $currentplacement = null;
        if (!empty($this->block->instance->id)) {
            $currentplacement = $placementrepository->get_by_block_instance((int) $this->block->instance->id);
        }
        $currentassistantid = $currentplacement ? (int) $currentplacement->assistantid : null;

        $assistants = [];
        if (has_capability('block/aiassistant:placeassistant', $context)) {
            foreach ($assistantrepository->get_visible($context, $currentassistantid) as $assistant) {
                $label = format_string($assistant->name, true, [
                    'context' => context::instance_by_id((int) $assistant->contextid),
                ]);
                if ($assistant->status === 'disabled') {
                    $label .= ' (' . get_string('assistant:status:disabled', 'block_aiassistant') . ')';
                }
                $assistants[(int) $assistant->id] = $label;
            }
        }

        $ownercontext = $placementrepository->get_owner_context($context);
        $cancreate = has_capability('block/aiassistant:createassistant', $ownercontext);
        $canselect = !empty($assistants);

        if ($cancreate && $canselect) {
            $methods = [
                $mform->createElement(
                    'radio',
                    'config_method',
                    '',
                    get_string('placement:existing', 'block_aiassistant'),
                    'existing'
                ),
                $mform->createElement(
                    'radio',
                    'config_method',
                    '',
                    get_string('placement:new', 'block_aiassistant'),
                    'new'
                ),
            ];
            $mform->addGroup(
                $methods,
                'config_method_group',
                get_string('placement:method', 'block_aiassistant'),
                '<br>',
                false
            );
        } else {
            $mform->addElement('hidden', 'config_method', $canselect ? 'existing' : 'new');
            $mform->setType('config_method', PARAM_ALPHA);
        }

        if ($canselect) {
            $mform->addElement(
                'select',
                'config_assistantid',
                get_string('placement:assistant', 'block_aiassistant'),
                $assistants
            );
            $mform->setType('config_assistantid', PARAM_INT);
            if ($currentassistantid !== null) {
                $mform->setDefault('config_assistantid', $currentassistantid);
            }
            if ($cancreate) {
                $mform->hideIf('config_assistantid', 'config_method', 'ne', 'existing');
            }
        } else {
            $mform->addElement(
                'static',
                'config_noassistants',
                get_string('placement:assistant', 'block_aiassistant'),
                get_string($cancreate ? 'placement:noassistantscreate' : 'placement:noassistants', 'block_aiassistant')
            );
        }

        if ($cancreate) {
            $mform->addElement(
                'text',
                'config_newassistantname',
                get_string('assistant:name', 'block_aiassistant'),
                ['maxlength' => 255]
            );
            $mform->setType('config_newassistantname', PARAM_TEXT);
            $mform->addElement(
                'textarea',
                'config_newassistantdescription',
                get_string('assistant:description', 'block_aiassistant'),
                ['rows' => 4]
            );
            $mform->setType('config_newassistantdescription', PARAM_TEXT);
            $mform->addElement(
                'advcheckbox',
                'config_newassistantenabled',
                get_string('assistant:enabled', 'block_aiassistant')
            );
            $mform->setDefault('config_newassistantenabled', 1);
            if ($canselect) {
                foreach (
                    ['config_newassistantname', 'config_newassistantdescription',
                        'config_newassistantenabled'] as $elementname
                ) {
                    $mform->hideIf($elementname, 'config_method', 'ne', 'new');
                }
            }
            $mform->addElement(
                'static',
                'config_newassistantcontext',
                get_string('assistant:ownercontext', 'block_aiassistant'),
                $ownercontext->get_context_name()
            );
            if ($canselect) {
                $mform->hideIf('config_newassistantcontext', 'config_method', 'ne', 'new');
            }
        }

        $mform->setDefault('config_method', $canselect ? 'existing' : 'new');
    }

    /**
     * Validate selection against current context and inline creation permission.
     *
     * @param mixed $data (array<string, mixed>.)
     * @param mixed $files (array<string, mixed>.)
     * @return array<string, string>
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $placementrepository = new \block_aiassistant\local\placement\repository();

        if (($data['config_method'] ?? '') === 'new') {
            $ownercontext = $placementrepository->get_owner_context($this->block->context);
            if (!has_capability('block/aiassistant:createassistant', $ownercontext)) {
                $errors['config_method_group'] = get_string('error:cannotcreateassistant', 'block_aiassistant');
            } else if (trim((string) ($data['config_newassistantname'] ?? '')) === '') {
                $errors['config_newassistantname'] = get_string('error:assistantnamerequired', 'block_aiassistant');
            }
            return $errors;
        }

        $assistantid = (int) ($data['config_assistantid'] ?? 0);
        $currentplacement = empty($this->block->instance->id) ? null
            : $placementrepository->get_by_block_instance((int) $this->block->instance->id);
        $currentid = $currentplacement ? (int) $currentplacement->assistantid : null;
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $visibleids = array_map(
            static fn(stdClass $assistant): int => (int) $assistant->id,
            $assistantrepository->get_visible($this->block->context, $currentid)
        );
        if (!$assistantid || !in_array($assistantid, $visibleids, true)) {
            $errors['config_assistantid'] = get_string('error:assistantnotavailable', 'block_aiassistant');
        }
        return $errors;
    }

    /**
     * Require configuration as part of adding the block.
     */
    public static function display_form_when_adding(): bool {
        return true;
    }
}
