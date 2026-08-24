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

namespace block_aiassistant\local\configuration;

use context;
use core_text;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Persistence for schema-validated inherited assistant configuration.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repository {
    /** @var string[] Chat providers supported equally by the initial release. */
    public const CHAT_PROVIDERS = ['openai', 'anthropic', 'gemini'];

    /** @var string[] Explicit inheritance modes. */
    private const VALUE_MODES = ['inherit', 'value', 'disabled'];

    /** @var string[] Inheritance modes for settings where appending to the inherited value is meaningful. */
    private const EXTENDABLE_VALUE_MODES = ['inherit', 'value', 'extend', 'disabled'];

    /** @var string[] Settings whose value can be appended to, rather than only replaced. */
    private const EXTENDABLE_SETTINGS = ['instructions', 'welcomemessage', 'conversationstarters', 'tools'];

    /**
     * Return the explicit chat binding stored on an assistant scope.
     * @param int $assistantid
     */
    public function get_chat_binding(int $assistantid): ?stdClass {
        $assistant = (new \block_aiassistant\local\assistant\repository())->get_managed($assistantid);
        return $this->get_scope_chat_binding((int) $assistant->configscopeid);
    }

    /**
     * Return explicit settings keyed by their stable schema key.
     *
     * @param int $assistantid
     * @return array<string, stdClass>
     */
    public function get_settings(int $assistantid): array {
        $assistant = (new \block_aiassistant\local\assistant\repository())->get_managed($assistantid);
        return $this->get_scope_settings((int) $assistant->configscopeid);
    }

    /**
     * Return the explicit knowledge base mode stored on an assistant scope.
     *
     * @param int $assistantid
     */
    public function get_knowledge_binding(int $assistantid): ?stdClass {
        global $DB;

        $assistant = (new \block_aiassistant\local\assistant\repository())->get_managed($assistantid);
        $record = $DB->get_record('block_aiassistant_binding', [
            'scopeid' => (int) $assistant->configscopeid,
            'purpose' => 'knowledge',
        ]);
        return $record ?: null;
    }

    /**
     * Save an assistant-level chat binding and update its readiness state.
     *
     * @param int $assistantid
     * @param array $data (array<string, mixed>.)
     */
    public function save_chat_binding(int $assistantid, array $data): void {
        $data['chatmode'] = $data['valuemode'] ?? '';
        unset($data['valuemode']);
        $this->save_assistant_configuration($assistantid, $data);
    }

    /**
     * Save independently inherited parameters in one scope revision.
     *
     * @param int $assistantid
     * @param array $data (array<string, mixed>.)
     */
    public function save_assistant_configuration(int $assistantid, array $data): void {
        $assistantrepository = new \block_aiassistant\local\assistant\repository();
        $assistant = $assistantrepository->get_managed($assistantid);
        $context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
        require_capability('block/aiassistant:selectprovider', $context);
        $this->save_scope_configuration(
            (int) $assistant->configscopeid,
            $context,
            $data,
            'assistant',
            $assistantid,
            $assistant
        );
    }

    /**
     * Return the explicit chat binding stored on a placement scope.
     * @param int $placementid
     */
    public function get_placement_chat_binding(int $placementid): ?stdClass {
        global $DB;

        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        require_capability('block/aiassistant:selectprovider', $context);
        return $this->get_scope_chat_binding((int) $placement->configscopeid);
    }

    /**
     * Return explicit settings stored on a placement scope.
     *
     * @param int $placementid
     * @return array<string, stdClass>
     */
    public function get_placement_settings(int $placementid): array {
        global $DB;

        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        require_capability('block/aiassistant:selectprovider', $context);
        return $this->get_scope_settings((int) $placement->configscopeid);
    }

    /**
     * Save independently inherited parameters on a placement scope.
     *
     * @param int $placementid
     * @param array $data (array<string, mixed>.)
     */
    public function save_placement_configuration(int $placementid, array $data): void {
        global $DB;

        $placement = $DB->get_record('block_aiassistant_place', ['id' => $placementid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $placement->contextid, MUST_EXIST);
        require_capability('block/aiassistant:selectprovider', $context);
        $this->save_scope_configuration(
            (int) $placement->configscopeid,
            $context,
            $data,
            'placement',
            $placementid,
            null
        );
    }

    /**
     * Persist one complete explicit scope configuration.
     *
     * @param int $scopeid
     * @param context $context
     * @param array $data (array<string, mixed>.)
     * @param string $targettype
     * @param int $targetid
     * @param ?stdClass $assistant
     */
    private function save_scope_configuration(
        int $scopeid,
        context $context,
        array $data,
        string $targettype,
        int $targetid,
        ?stdClass $assistant
    ): void {
        global $DB, $USER;

        $chatprovided = array_key_exists('chatmode', $data);
        $chatmode = $chatprovided ? $this->validate_mode((string) $data['chatmode']) : null;
        $connectionid = null;
        $modelrecordid = null;
        $connection = null;
        $modelcode = '';
        if ($chatmode === 'value') {
            $connectionid = (int) ($data['connectionid'] ?? 0);
            $modelcode = trim((string) ($data['modelcode'] ?? ''));
            if (!$connectionid || $modelcode === '') {
                throw new moodle_exception('error:chatbindingrequired', 'block_aiassistant');
            }
            $connectionrepository = new \block_aiassistant\local\connection\repository();
            $connection = $connectionrepository->get_authorised($connectionid, $context);
            if (!in_array($connection->providercode, self::CHAT_PROVIDERS, true)) {
                throw new moodle_exception('error:chatprovider', 'block_aiassistant');
            }
        }

        $knowledgeprovided = array_key_exists('knowledgemode', $data);
        $knowledgemode = $knowledgeprovided
            ? $this->validate_mode((string) $data['knowledgemode'], true)
            : null;

        $settingupdates = [];
        $settingschema = [
            'instructions' => 'instructionsmode',
            'maxoutputtokens' => 'maxoutputtokensmode',
            'conversationstarters' => 'conversationstartersmode',
            'tools' => 'toolsmode',
            'welcomemessage' => 'welcomemessagemode',
            'websearch' => 'websearchmode',
            'autocontext' => 'autocontextmode',
        ];
        foreach ($settingschema as $settingkey => $modekey) {
            if (!array_key_exists($modekey, $data)) {
                continue;
            }
            $mode = $this->validate_mode(
                (string) $data[$modekey],
                in_array($settingkey, self::EXTENDABLE_SETTINGS, true)
            );
            $value = in_array($mode, ['value', 'extend'], true)
                ? $this->normalise_setting($settingkey, $data)
                : null;
            $settingupdates[$settingkey] = ['mode' => $mode, 'value' => $value];
        }

        $transaction = $DB->start_delegated_transaction();
        if ($connection) {
            $modelrecordid = $this->upsert_manual_model($connection, $modelcode);
        }
        if ($chatprovided) {
            $binding = $DB->get_record('block_aiassistant_binding', [
                'scopeid' => $scopeid,
                'purpose' => 'chat',
            ]);
            $values = (object) [
                'scopeid' => $scopeid,
                'purpose' => 'chat',
                'valuemode' => $chatmode,
                'connectionid' => $connectionid,
                'modelrecordid' => $modelrecordid,
                'enginecode' => null,
                'optionsjson' => null,
                'timemodified' => time(),
            ];
            if ($binding) {
                $values->id = $binding->id;
                $DB->update_record('block_aiassistant_binding', $values);
            } else {
                $DB->insert_record('block_aiassistant_binding', $values);
            }
        }
        if ($knowledgeprovided) {
            $knowledgebinding = $DB->get_record('block_aiassistant_binding', [
                'scopeid' => $scopeid,
                'purpose' => 'knowledge',
            ]);
            $knowledgevalues = (object) [
                'scopeid' => $scopeid,
                'purpose' => 'knowledge',
                'valuemode' => $knowledgemode,
                'connectionid' => null,
                'modelrecordid' => null,
                'enginecode' => null,
                'optionsjson' => null,
                'timemodified' => time(),
            ];
            if ($knowledgebinding) {
                $knowledgevalues->id = $knowledgebinding->id;
                $DB->update_record('block_aiassistant_binding', $knowledgevalues);
            } else {
                $DB->insert_record('block_aiassistant_binding', $knowledgevalues);
            }
        }
        foreach ($settingupdates as $settingkey => $update) {
            $this->upsert_setting(
                $scopeid,
                $settingkey,
                $update['mode'],
                $update['value']
            );
        }
        $DB->execute(
            'UPDATE {block_aiassistant_cfgscope}
                SET revision = revision + 1, timemodified = :timemodified
              WHERE id = :id',
            ['timemodified' => time(), 'id' => $scopeid]
        );
        if ($assistant && $assistant->status !== 'disabled') {
            if ($chatmode === null) {
                $currentbinding = $this->get_scope_chat_binding($scopeid);
                $chatmode = $currentbinding ? $currentbinding->valuemode : 'inherit';
            }
            $hasusablechat = $chatmode === 'value'
                || ($chatmode === 'inherit' && resolver::global_chat_default() !== null);
            $DB->update_record('block_aiassistant_asst', (object) [
                'id' => $assistant->id,
                'status' => $hasusablechat ? 'active' : 'pending_configuration',
                'timemodified' => time(),
            ]);
        }
        $DB->insert_record('block_aiassistant_audit', (object) [
            'contextid' => $context->id,
            'actorid' => empty($USER->id) ? null : (int) $USER->id,
            'actioncode' => $targettype . '.configuration_updated',
            'targettype' => $targettype,
            'targetid' => $targetid,
            'requestid' => null,
            'metadatajson' => json_encode([
                'chatmode' => $chatmode,
                'connectionid' => $connectionid,
                'settings' => array_keys($settingupdates),
            ], JSON_THROW_ON_ERROR),
            'timecreated' => time(),
        ]);
        $transaction->allow_commit();
    }

    /**
     * Read one scope chat binding without adding presentation semantics.
     * @param int $scopeid
     */
    private function get_scope_chat_binding(int $scopeid): ?stdClass {
        global $DB;

        $record = $DB->get_record('block_aiassistant_binding', [
            'scopeid' => $scopeid,
            'purpose' => 'chat',
        ]);
        return $record ?: null;
    }

    /**
     * Read settings keyed by stable schema key.
     *
     * @param int $scopeid
     * @return array<string, stdClass>
     */
    private function get_scope_settings(int $scopeid): array {
        global $DB;

        $records = $DB->get_records('block_aiassistant_setting', [
            'scopeid' => $scopeid,
        ], 'settingkey ASC', '*', 0, 0);
        $settings = [];
        foreach ($records as $record) {
            $settings[$record->settingkey] = $record;
        }
        return $settings;
    }

    /**
     * Validate an explicit inheritance mode.
     * @param string $mode
     * @param bool $allowextend
     */
    private function validate_mode(string $mode, bool $allowextend = false): string {
        $allowed = $allowextend ? self::EXTENDABLE_VALUE_MODES : self::VALUE_MODES;
        if (!in_array($mode, $allowed, true)) {
            throw new moodle_exception('error:bindingmode', 'block_aiassistant');
        }
        return $mode;
    }

    /**
     * Validate and normalise one value before JSON persistence.
     *
     * @param string $settingkey
     * @param array $data (array<string, mixed>.)
     * @return string|float|int|string[]
     */
    private function normalise_setting(string $settingkey, array $data): string|float|int|bool|array {
        if ($settingkey === 'instructions') {
            $value = trim((string) ($data['instructions'] ?? ''));
            if ($value === '' || core_text::strlen($value) > 20000) {
                throw new moodle_exception('error:instructionsrequired', 'block_aiassistant');
            }
            return $value;
        }
        if ($settingkey === 'maxoutputtokens') {
            $value = filter_var($data['maxoutputtokens'] ?? null, FILTER_VALIDATE_INT);
            $globalmax = (int) get_config('block_aiassistant', 'maxoutputtokens');
            if ($globalmax < 1) {
                $globalmax = 4096;
            }
            if ($value === false || $value < 1 || ($globalmax > 0 && $value > $globalmax)) {
                throw new moodle_exception('error:maxoutputtokens', 'block_aiassistant', '', $globalmax);
            }
            return (int) $value;
        }
        if ($settingkey === 'conversationstarters') {
            $lines = preg_split('/\R/u', (string) ($data['conversationstarters'] ?? '')) ?: [];
            $lines = array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
            if (!$lines || count($lines) > 20) {
                throw new moodle_exception('error:startersrequired', 'block_aiassistant');
            }
            foreach ($lines as $line) {
                if (core_text::strlen($line) > 500) {
                    throw new moodle_exception('error:startersrequired', 'block_aiassistant');
                }
            }
            return $lines;
        }
        if ($settingkey === 'websearch' || $settingkey === 'autocontext') {
            return true;
        }
        if ($settingkey === 'welcomemessage') {
            $value = trim((string) ($data['welcomemessage'] ?? ''));
            if ($value === '' || core_text::strlen($value) > 2000) {
                throw new moodle_exception('error:welcomemessagerequired', 'block_aiassistant');
            }
            return $value;
        }
        if ($settingkey === 'tools') {
            $requested = (array) ($data['tools'] ?? []);
            $names = array_values(array_intersect(
                array_map('strval', $requested),
                \block_aiassistant\local\tools\registry::names()
            ));
            if (!$names) {
                throw new moodle_exception('error:toolsrequired', 'block_aiassistant');
            }
            return $names;
        }
        throw new moodle_exception('error:unknownsetting', 'block_aiassistant');
    }

    /**
     * Insert or update one explicit setting row.
     *
     * @param int $scopeid
     * @param string $settingkey
     * @param string $mode
     * @param string|float|int|bool|array|null $value Array values are string[].
     */
    private function upsert_setting(
        int $scopeid,
        string $settingkey,
        string $mode,
        string|float|int|bool|array|null $value
    ): void {
        global $DB;

        $current = $DB->get_record('block_aiassistant_setting', [
            'scopeid' => $scopeid,
            'settingkey' => $settingkey,
        ]);
        $values = (object) [
            'scopeid' => $scopeid,
            'settingkey' => $settingkey,
            'valuemode' => $mode,
            'valuejson' => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR),
            'timemodified' => time(),
        ];
        if ($current) {
            $values->id = $current->id;
            $DB->update_record('block_aiassistant_setting', $values);
        } else {
            $DB->insert_record('block_aiassistant_setting', $values);
        }
    }

    /**
     * Create or refresh a manual model record for a connection.
     * @param stdClass $connection
     * @param string $modelcode
     */
    private function upsert_manual_model(stdClass $connection, string $modelcode): int {
        global $DB;

        $current = $DB->get_record('block_aiassistant_model', [
            'connectionid' => $connection->id,
            'modelcode' => $modelcode,
        ]);
        if ($current) {
            return (int) $current->id;
        }
        return (int) $DB->insert_record('block_aiassistant_model', (object) [
            'connectionid' => $connection->id,
            'modelcode' => $modelcode,
            'displayname' => $modelcode,
            'enabled' => 1,
            'capabilitiesjson' => json_encode(['chat' => true], JSON_THROW_ON_ERROR),
            'metadatajson' => null,
            'source' => 'manual',
            'fetchedat' => time(),
            'expiresat' => null,
        ]);
    }
}
