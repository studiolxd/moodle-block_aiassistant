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

use html_writer;
use moodleform;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Assistant configuration form with inheritance controlled per parameter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_binding_form extends moodleform {
    /**
     * Define provider-neutral assistant fields.
     */
    protected function definition(): void {
        $mform = $this->_form;

        $mform->addElement('hidden', 'assistantid', (int) $this->_customdata['assistantid']);
        $mform->setType('assistantid', PARAM_INT);
        $mform->addElement('hidden', 'returncontextid', (int) $this->_customdata['returncontextid']);
        $mform->setType('returncontextid', PARAM_INT);
        $mform->addElement(
            'static',
            'assistantname',
            get_string('placement:assistant', 'block_aiassistant'),
            (string) $this->_customdata['assistantname']
        );

        $mform->addElement('header', 'chatheader', get_string('configuration:chat', 'block_aiassistant'));
        $this->add_mode_select('chatmode');

        $mform->addElement(
            'select',
            'connectionid',
            get_string('configuration:chatconnection', 'block_aiassistant'),
            $this->_customdata['connections']
        );
        $mform->setType('connectionid', PARAM_INT);
        $mform->hideIf('connectionid', 'chatmode', 'ne', 'value');

        $catalogues = $this->_customdata['catalogues'] ?? [];
        $mform->addElement(
            'select',
            'modelsource',
            get_string('configuration:modelsource', 'block_aiassistant'),
            [
                'catalogue' => get_string('configuration:modelsource:catalogue', 'block_aiassistant'),
                'manual' => get_string('configuration:modelsource:manual', 'block_aiassistant'),
            ]
        );
        $mform->setType('modelsource', PARAM_ALPHA);
        $mform->setDefault('modelsource', $this->_customdata['defaultmodelsource'] ?? 'manual');
        $mform->hideIf('modelsource', 'chatmode', 'ne', 'value');

        foreach ($this->_customdata['connections'] as $connectionid => $connectionname) {
            $fieldname = 'catalogmodel_' . (int) $connectionid;
            $choices = $catalogues[(int) $connectionid] ?? [];
            if ($choices) {
                $mform->addElement(
                    'select',
                    $fieldname,
                    get_string('configuration:cataloguemodel', 'block_aiassistant'),
                    $choices
                );
                $mform->setType($fieldname, PARAM_TEXT);
            } else {
                $mform->addElement(
                    'static',
                    $fieldname,
                    get_string('configuration:cataloguemodel', 'block_aiassistant'),
                    get_string('configuration:catalogueempty', 'block_aiassistant')
                );
            }
            $mform->hideIf($fieldname, 'chatmode', 'ne', 'value');
            $mform->hideIf($fieldname, 'modelsource', 'ne', 'catalogue');
            $mform->hideIf($fieldname, 'connectionid', 'ne', (string) $connectionid);
        }

        $mform->addElement(
            'text',
            'modelcode',
            get_string('configuration:modelcode', 'block_aiassistant'),
            [
                'maxlength' => 255,
                'size' => 50,
            ]
        );
        $mform->setType('modelcode', PARAM_TEXT);
        $mform->addHelpButton('modelcode', 'configuration:modelcode', 'block_aiassistant');
        $mform->hideIf('modelcode', 'chatmode', 'ne', 'value');
        $mform->hideIf('modelcode', 'modelsource', 'ne', 'manual');
        $this->add_default_note('chat', $this->_customdata['defaultvalues']['chat'] ?? null);

        if (empty($this->_customdata['connections'])) {
            $mform->addElement(
                'static',
                'noconnections',
                '',
                get_string('configuration:noconnections', 'block_aiassistant')
            );
        }

        $mform->addElement(
            'header',
            'instructionsheader',
            get_string('configuration:instructions', 'block_aiassistant')
        );
        $this->add_mode_select('instructionsmode', null, true);
        $mform->addElement(
            'textarea',
            'instructions',
            get_string('configuration:instructionsvalue', 'block_aiassistant'),
            ['rows' => 10, 'cols' => 70]
        );
        $mform->setType('instructions', PARAM_TEXT);
        $mform->hideIf('instructions', 'instructionsmode', 'eq', 'inherit');
        $mform->hideIf('instructions', 'instructionsmode', 'eq', 'disabled');
        $this->add_default_note('instructions', $this->_customdata['defaultvalues']['instructions'] ?? null);

        $mform->addElement(
            'header',
            'generationheader',
            get_string('configuration:generation', 'block_aiassistant')
        );
        $this->add_mode_select(
            'maxoutputtokensmode',
            get_string('configuration:maxoutputtokens', 'block_aiassistant')
        );
        $mform->addElement(
            'text',
            'maxoutputtokens',
            get_string('configuration:maxoutputtokensvalue', 'block_aiassistant'),
            ['size' => 10]
        );
        $mform->setType('maxoutputtokens', PARAM_INT);
        $mform->addHelpButton('maxoutputtokens', 'configuration:maxoutputtokens', 'block_aiassistant');
        $mform->hideIf('maxoutputtokens', 'maxoutputtokensmode', 'ne', 'value');
        $this->add_default_note(
            'maxoutputtokens',
            $this->_customdata['defaultvalues']['maxoutputtokens'] ?? null
        );

        $mform->addElement(
            'header',
            'welcomeheader',
            get_string('configuration:welcomemessage', 'block_aiassistant')
        );
        $this->add_mode_select('welcomemessagemode', null, true);
        $mform->addElement(
            'textarea',
            'welcomemessage',
            get_string('configuration:welcomemessagevalue', 'block_aiassistant'),
            ['rows' => 4, 'cols' => 70]
        );
        $mform->setType('welcomemessage', PARAM_TEXT);
        $mform->addHelpButton('welcomemessage', 'configuration:welcomemessage', 'block_aiassistant');
        $mform->hideIf('welcomemessage', 'welcomemessagemode', 'eq', 'inherit');
        $mform->hideIf('welcomemessage', 'welcomemessagemode', 'eq', 'disabled');
        $this->add_default_note('welcomemessage', $this->_customdata['defaultvalues']['welcomemessage'] ?? null);

        $mform->addElement(
            'header',
            'startersheader',
            get_string('configuration:conversationstarters', 'block_aiassistant')
        );
        $this->add_mode_select('conversationstartersmode', null, true);
        $mform->addElement(
            'textarea',
            'conversationstarters',
            get_string('configuration:conversationstartersvalue', 'block_aiassistant'),
            ['rows' => 6, 'cols' => 70]
        );
        $mform->setType('conversationstarters', PARAM_TEXT);
        $mform->addHelpButton('conversationstarters', 'configuration:conversationstarters', 'block_aiassistant');
        $mform->hideIf('conversationstarters', 'conversationstartersmode', 'eq', 'inherit');
        $mform->hideIf('conversationstarters', 'conversationstartersmode', 'eq', 'disabled');
        $this->add_default_note(
            'conversationstarters',
            $this->_customdata['defaultvalues']['conversationstarters'] ?? []
        );

        $mform->addElement('header', 'websearchheader', get_string('configuration:websearch', 'block_aiassistant'));
        $this->add_mode_select('websearchmode', get_string('configuration:websearch', 'block_aiassistant'));
        $mform->addHelpButton('websearchmode', 'configuration:websearch', 'block_aiassistant');
        $this->add_default_note('websearch', !empty($this->_customdata['defaultvalues']['websearch'])
            ? get_string('configuration:mode:value', 'block_aiassistant')
            : get_string('configuration:mode:disabled', 'block_aiassistant'));

        $mform->addElement(
            'header',
            'autocontextheader',
            get_string('configuration:autocontext', 'block_aiassistant')
        );
        $this->add_mode_select('autocontextmode', get_string('configuration:autocontext', 'block_aiassistant'));
        $mform->addHelpButton('autocontextmode', 'configuration:autocontext', 'block_aiassistant');
        $this->add_default_note('autocontext', !empty($this->_customdata['defaultvalues']['autocontext'])
            ? get_string('configuration:mode:value', 'block_aiassistant')
            : get_string('configuration:mode:disabled', 'block_aiassistant'));

        if (!empty($this->_customdata['showknowledgemode'])) {
            $mform->addElement(
                'header',
                'knowledgeheader',
                get_string('configuration:knowledgemode', 'block_aiassistant')
            );
            $this->add_mode_select(
                'knowledgemode',
                get_string('configuration:knowledgemode', 'block_aiassistant'),
                true
            );
            $mform->addHelpButton('knowledgemode', 'configuration:knowledgemode', 'block_aiassistant');
        }

        $mform->addElement('header', 'toolsheader', get_string('configuration:tools', 'block_aiassistant'));
        $this->add_mode_select('toolsmode', null, true);
        $toolchoices = [];
        foreach (\block_aiassistant\local\tools\registry::names() as $toolname) {
            $toolchoices[$toolname] = get_string('tool:' . $toolname, 'block_aiassistant');
        }
        $mform->addElement(
            'select',
            'tools',
            get_string('configuration:toolsvalue', 'block_aiassistant'),
            $toolchoices,
            ['multiple' => true]
        );
        // Tool names contain underscores (course_info): PARAM_ALPHA would strip them
        // and the select would then drop every value as unknown.
        $mform->setType('tools', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('tools', 'configuration:tools', 'block_aiassistant');
        $mform->hideIf('tools', 'toolsmode', 'eq', 'inherit');
        $mform->hideIf('tools', 'toolsmode', 'eq', 'disabled');
        $this->add_default_note('tools', array_map(
            static fn(string $name): string => get_string('tool:' . $name, 'block_aiassistant'),
            $this->_customdata['defaultvalues']['tools'] ?? []
        ));

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Add an explicit mode selector for one parameter.
     *
     * @param string $name
     * @param ?string $label
     * @param bool $allowextend Offer "extend the default" alongside inherit/value/disabled.
     */
    private function add_mode_select(string $name, ?string $label = null, bool $allowextend = false): void {
        $mform = $this->_form;
        $choices = [
            'inherit' => get_string('configuration:mode:inherit', 'block_aiassistant'),
            'value' => get_string('configuration:mode:value', 'block_aiassistant'),
        ];
        if ($allowextend) {
            $choices['extend'] = get_string('configuration:mode:extend', 'block_aiassistant');
        }
        $choices['disabled'] = get_string('configuration:mode:disabled', 'block_aiassistant');
        $mform->addElement('select', $name, $label ?? get_string('configuration:parametermode', 'block_aiassistant'), $choices);
        $mform->setType($name, PARAM_ALPHA);
        $mform->setDefault($name, 'inherit');
    }

    /**
     * Show the value used when the parameter mode is "default".
     *
     * @param string $name
     * @param mixed $value Scalar, list, or null when the effective default is empty.
     */
    private function add_default_note(string $name, mixed $value): void {
        if (is_array($value)) {
            $display = $value
                ? implode(html_writer::empty_tag('br'), array_map('s', $value))
                : get_string('configuration:defaultempty', 'block_aiassistant');
        } else if ($value === null || $value === '') {
            $display = get_string('configuration:defaultempty', 'block_aiassistant');
        } else {
            $display = nl2br(s((string) $value));
        }
        $note = html_writer::span(
            get_string('configuration:defaultvalue', 'block_aiassistant', $display),
            'text-muted small'
        );
        $this->_form->addElement('static', $name . 'default', '', $note);
    }

    /**
     * Validate only the fields required by the selected explicit mode.
     *
     * @param mixed $data (array<string, mixed>.)
     * @param mixed $files (array<string, mixed>.)
     * @return array<string, string>
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (($data['chatmode'] ?? '') === 'value') {
            $connections = array_map('intval', array_keys($this->_customdata['connections']));
            if (empty($data['connectionid']) || !in_array((int) $data['connectionid'], $connections, true)) {
                $errors['connectionid'] = get_string('error:connectionnotavailable', 'block_aiassistant');
            }
            $modelsource = (string) ($data['modelsource'] ?? '');
            if ($modelsource === 'catalogue') {
                $connectionid = (int) ($data['connectionid'] ?? 0);
                $fieldname = 'catalogmodel_' . $connectionid;
                $catalogue = $this->_customdata['catalogues'][$connectionid] ?? [];
                $modelcode = (string) ($data[$fieldname] ?? '');
                if ($modelcode === '' || !array_key_exists($modelcode, $catalogue)) {
                    $errors['modelsource'] = get_string('error:cataloguemodelrequired', 'block_aiassistant');
                }
            } else if (
                $modelsource !== 'manual'
                    || trim((string) ($data['modelcode'] ?? '')) === ''
            ) {
                $errors['modelcode'] = get_string('error:modelrequired', 'block_aiassistant');
            }
        }
        if (($data['maxoutputtokensmode'] ?? '') === 'value') {
            $tokens = filter_var($data['maxoutputtokens'] ?? null, FILTER_VALIDATE_INT);
            $globalmax = (int) get_config('block_aiassistant', 'maxoutputtokens');
            if ($globalmax < 1) {
                $globalmax = 4096;
            }
            if ($tokens === false || $tokens < 1 || ($globalmax > 0 && $tokens > $globalmax)) {
                $errors['maxoutputtokens'] = get_string('error:maxoutputtokens', 'block_aiassistant', $globalmax);
            }
        }
        if (
            in_array($data['instructionsmode'] ?? '', ['value', 'extend'], true)
                && trim((string) ($data['instructions'] ?? '')) === ''
        ) {
            $errors['instructions'] = get_string('error:instructionsrequired', 'block_aiassistant');
        }
        if (
            in_array($data['conversationstartersmode'] ?? '', ['value', 'extend'], true)
                && trim((string) ($data['conversationstarters'] ?? '')) === ''
        ) {
            $errors['conversationstarters'] = get_string('error:startersrequired', 'block_aiassistant');
        }
        if (in_array($data['toolsmode'] ?? '', ['value', 'extend'], true) && empty($data['tools'])) {
            $errors['tools'] = get_string('error:toolsrequired', 'block_aiassistant');
        }
        if (
            in_array($data['welcomemessagemode'] ?? '', ['value', 'extend'], true)
                && trim((string) ($data['welcomemessage'] ?? '')) === ''
        ) {
            $errors['welcomemessage'] = get_string('error:welcomemessagerequired', 'block_aiassistant');
        }
        return $errors;
    }

    /**
     * Return validated data with catalogue selection normalised to modelcode.
     */
    public function get_configuration_data(): ?\stdClass {
        $data = parent::get_data();
        if (!$data) {
            return null;
        }
        if (($data->chatmode ?? '') === 'value' && ($data->modelsource ?? '') === 'catalogue') {
            $fieldname = 'catalogmodel_' . (int) $data->connectionid;
            $data->modelcode = (string) ($data->$fieldname ?? '');
        }
        return $data;
    }
}
