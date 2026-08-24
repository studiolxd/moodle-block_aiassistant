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

namespace block_aiassistant;

use admin_setting;

/**
 * Provider-model setting whose catalogue follows the selected connection.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class admin_setting_model extends admin_setting {
    /** @var array<int, array<string, string>> Models keyed by connection and model code. */
    private array $catalogues;

    /**
     * Create the setting, exposing each connection's cached model catalogue as choices.
     *
     * @param string $name Full admin setting name.
     * @param string $visiblename Visible label.
     * @param string $description Help text.
     * @param string $defaultsetting Default model code.
     * @param array $catalogues (array<int, array<string, string>>.) Model choices by connection.
     */
    public function __construct(
        string $name,
        string $visiblename,
        string $description,
        string $defaultsetting,
        array $catalogues
    ) {
        parent::__construct($name, $visiblename, $description, $defaultsetting);
        $this->catalogues = $catalogues;
    }

    /**
     * Return the persisted model code.
     *
     * @return mixed
     */
    public function get_setting() {
        return $this->config_read($this->name);
    }

    /**
     * Validate the catalogue choice while retaining an explicit manual mode.
     *
     * @param mixed $data Submitted model code.
     * @return string Empty on success, otherwise a localised error.
     */
    public function write_setting($data) {
        $modelcode = trim(clean_param((string) $data, PARAM_TEXT));
        if (\core_text::strlen($modelcode) > 255) {
            return get_string('error:modelrequired', 'block_aiassistant');
        }

        $submitted = data_submitted();
        $sourcefield = $this->get_id() . '_source';
        $source = clean_param((string) ($submitted->$sourcefield ?? 'manual'), PARAM_ALPHA);
        if ($source === 'catalogue' && $modelcode !== '') {
            $connectionid = (int) ($submitted->s_block_aiassistant_defaultchatconnection ?? 0);
            if (!isset($this->catalogues[$connectionid][$modelcode])) {
                return get_string('error:cataloguemodelrequired', 'block_aiassistant');
            }
        }

        return $this->config_write($this->name, $modelcode)
            ? ''
            : get_string('errorsetting', 'admin');
    }

    /**
     * Render a catalogue selector and manual escape hatch using a replaceable template.
     *
     * @param mixed $data Current or submitted value.
     * @param string $query Admin search query.
     * @return string
     */
    public function output_html($data, $query = ''): string {
        global $OUTPUT;

        $modelcode = trim((string) $data);
        $connectionid = optional_param(
            's_block_aiassistant_defaultchatconnection',
            (int) get_config('block_aiassistant', 'defaultchatconnection'),
            PARAM_INT
        );
        $catalogue = $this->catalogues[$connectionid] ?? [];
        $inferredsource = isset($catalogue[$modelcode]) ? 'catalogue' : 'manual';
        $source = optional_param($this->get_id() . '_source', $inferredsource, PARAM_ALPHA);
        if (!in_array($source, ['catalogue', 'manual'], true)) {
            $source = $inferredsource;
        }
        if (!$catalogue && $source === 'catalogue') {
            $source = 'manual';
        }

        $catalogueoptions = [];
        foreach ($catalogue as $value => $label) {
            $catalogueoptions[] = [
                'value' => $value,
                'label' => $label,
                'selected' => $source === 'catalogue' && $value === $modelcode,
            ];
        }
        if ($source === 'catalogue' && $catalogue && !isset($catalogue[$modelcode])) {
            $catalogueoptions[0]['selected'] = true;
        }

        $context = [
            'id' => $this->get_id(),
            'name' => $this->get_full_name(),
            'sourcecatalogue' => $source === 'catalogue',
            'sourcemanual' => $source === 'manual',
            'hascatalogue' => !empty($catalogue),
            'catalogueoptions' => $catalogueoptions,
            'manualvalue' => $source === 'manual' ? $modelcode : '',
            'jsconfig' => json_encode([
                'connectionId' => 's_block_aiassistant_defaultchatconnection',
                'settingId' => $this->get_id(),
                'settingName' => $this->get_full_name(),
                'catalogues' => $this->catalogues,
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR),
        ];
        $element = $OUTPUT->render_from_template('block_aiassistant/admin_setting_model', $context);

        return format_admin_setting(
            $this,
            $this->visiblename,
            $element,
            $this->description,
            true,
            '',
            null,
            $query
        );
    }
}
