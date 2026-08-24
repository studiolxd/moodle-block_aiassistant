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

use block_aiassistant\local\connection\provider_registry;
use moodleform;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Create or edit a named provider connection.
 *
 * Existing secrets are never supplied as form defaults. A blank API key means
 * “keep the current value” while editing.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class connection_form extends moodleform {
    /**
     * Define fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $isedit = !empty($this->_customdata['isedit']);
        $haskey = !empty($this->_customdata['haskey']);

        $mform->addElement('hidden', 'id', 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('text', 'name', get_string('connection:name', 'block_aiassistant'), [
            'maxlength' => 255,
            'size' => 50,
        ]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', get_string('required'), 'required', null, 'client');

        if ($isedit) {
            $providercode = (string) ($this->_customdata['providercode'] ?? '');
            $providername = provider_registry::choices()[$providercode] ?? $providercode;
            $mform->addElement(
                'static',
                'providerdisplay',
                get_string('connection:provider', 'block_aiassistant'),
                $providername
            );
            $mform->addElement('hidden', 'providercode', $providercode);
            $mform->setType('providercode', PARAM_ALPHANUMEXT);
        } else {
            $mform->addElement(
                'select',
                'providercode',
                get_string('connection:provider', 'block_aiassistant'),
                provider_registry::choices()
            );
            $mform->setType('providercode', PARAM_ALPHANUMEXT);
        }

        $mform->addElement('advcheckbox', 'enabled', get_string('connection:enabled', 'block_aiassistant'));
        $mform->setDefault('enabled', 1);

        $mform->addElement('header', 'connectiondetails', get_string('connection:details', 'block_aiassistant'));
        $mform->hideIf(
            'connectiondetails',
            'providercode',
            'in',
            ['anthropic', 'gemini', 'voyage']
        );
        $mform->addElement('text', 'endpoint', get_string('connection:endpoint', 'block_aiassistant'), [
            'maxlength' => 2048,
            'size' => 70,
        ]);
        $mform->setType('endpoint', PARAM_URL);
        $mform->addHelpButton('endpoint', 'connection:endpoint', 'block_aiassistant');
        $mform->hideIf('endpoint', 'providercode', 'neq', 'qdrant');

        $mform->addElement('text', 'organization', get_string('connection:organization', 'block_aiassistant'), [
            'maxlength' => 255,
            'size' => 50,
        ]);
        $mform->setType('organization', PARAM_TEXT);
        $mform->hideIf('organization', 'providercode', 'neq', 'openai');

        $mform->addElement('text', 'project', get_string('connection:project', 'block_aiassistant'), [
            'maxlength' => 255,
            'size' => 50,
        ]);
        $mform->setType('project', PARAM_TEXT);
        $mform->hideIf('project', 'providercode', 'neq', 'openai');

        $mform->addElement('header', 'credentials', get_string('connection:credentials', 'block_aiassistant'));
        $mform->addElement('password', 'apikey', get_string('connection:apikey', 'block_aiassistant'), [
            'autocomplete' => 'new-password',
            'size' => 50,
        ]);
        $mform->setType('apikey', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('apikey', 'connection:apikey', 'block_aiassistant');
        if ($isedit && $haskey) {
            $mform->addElement(
                'advcheckbox',
                'clearapikey',
                get_string('connection:clearapikey', 'block_aiassistant')
            );
        }

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Validate provider-specific requirements without making remote calls.
     *
     * @param mixed $data (array<string, mixed>.) Submitted values.
     * @param mixed $files (array<string, mixed>.) Submitted files.
     * @return array<string, string>
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $isedit = !empty($this->_customdata['isedit']);
        $haskey = !empty($this->_customdata['haskey']);
        $providercode = (string) ($data['providercode'] ?? '');

        if (!provider_registry::is_supported($providercode)) {
            $errors['providercode'] = get_string('error:unsupportedprovider', 'block_aiassistant');
        }

        $endpoint = trim((string) ($data['endpoint'] ?? ''));
        if (provider_registry::requires_endpoint($providercode)) {
            if ($endpoint === '') {
                $errors['endpoint'] = get_string('error:endpointrequired', 'block_aiassistant');
            } else if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
                $errors['endpoint'] = get_string('error:endpointhttps', 'block_aiassistant');
            }
        }

        $newkey = trim((string) ($data['apikey'] ?? ''));
        $clearkey = !empty($data['clearapikey']);
        $hasresultingkey = $newkey !== '' || ($isedit && $haskey && !$clearkey);
        if (provider_registry::requires_api_key($providercode) && !$hasresultingkey) {
            $errors['apikey'] = get_string('error:apikeyrequired', 'block_aiassistant');
        }
        if ($newkey !== '' && $clearkey) {
            $errors['clearapikey'] = get_string('error:apikeyreplaceorclear', 'block_aiassistant');
        }

        return $errors;
    }
}
