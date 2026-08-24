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

namespace block_aiassistant\local\connection;

use context;
use context_system;
use core_text;
use core\encryption;
use moodle_exception;
use stdClass;

/**
 * Persistence boundary for named provider connections and their secrets.
 *
 * Secret values are encrypted before they cross into the database. They are
 * never added to connection records returned to presentation code.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repository {
    /** @var string The secret name used to store a connection's encrypted API key. */
    private const SECRET_API_KEY = 'apikey';

    /**
     * Return all connections ordered for the administration page.
     *
     * @return stdClass[]
     */
    public function get_all(): array {
        global $DB;

        return array_values($DB->get_records('block_aiassistant_conn', null, 'name ASC, id ASC'));
    }

    /**
     * Return enabled connections inherited by a context.
     *
     * @param context $context
     * @param ?array $providercodes Optional provider code allowlist (string[]).
     * @param ?int $includeconnectionid
     * @return stdClass[]
     */
    public function get_available(
        context $context,
        ?array $providercodes = null,
        ?int $includeconnectionid = null
    ): array {
        global $DB;

        require_capability('block/aiassistant:selectprovider', $context);
        $connections = $DB->get_records('block_aiassistant_conn', null, 'name ASC, id ASC');
        $contextpath = array_map('intval', explode('/', trim($context->path, '/')));
        $available = [];
        foreach ($connections as $connection) {
            $included = $includeconnectionid !== null && (int) $connection->id === $includeconnectionid;
            if (
                (!$connection->enabled && !$included)
                    || ($providercodes !== null
                        && !in_array($connection->providercode, $providercodes, true))
            ) {
                continue;
            }
            $allowedcontexts = array_map('intval', $DB->get_fieldset_select(
                'block_aiassistant_connctx',
                'contextid',
                'connectionid = :connectionid',
                ['connectionid' => $connection->id]
            ));
            if ($allowedcontexts && !array_intersect($allowedcontexts, $contextpath)) {
                continue;
            }
            $available[] = $connection;
        }
        return $available;
    }

    /**
     * Return one connection, without secrets.
     * @param int $connectionid
     */
    public function get(int $connectionid): stdClass {
        global $DB;

        return $DB->get_record('block_aiassistant_conn', ['id' => $connectionid], '*', MUST_EXIST);
    }

    /**
     * Return a connection after checking context visibility and capability.
     * @param int $connectionid
     * @param context $context
     */
    public function get_authorised(int $connectionid, context $context): stdClass {
        global $DB;

        require_capability('block/aiassistant:selectprovider', $context);
        $connection = $this->get($connectionid);
        if (!$connection->enabled) {
            throw new moodle_exception('error:connectiondisabled', 'block_aiassistant');
        }

        $allowedcontexts = $DB->get_fieldset_select(
            'block_aiassistant_connctx',
            'contextid',
            'connectionid = :connectionid',
            ['connectionid' => $connectionid]
        );
        if (!$allowedcontexts) {
            return $connection;
        }

        $contextpath = array_map('intval', explode('/', trim($context->path, '/')));
        if (!array_intersect(array_map('intval', $allowedcontexts), $contextpath)) {
            throw new moodle_exception('error:connectionnotavailable', 'block_aiassistant');
        }

        return $connection;
    }

    /**
     * Insert a connection and its optional API key atomically.
     *
     * @param array $data (array<string, mixed>.) Validated form data.
     */
    public function create(array $data): int {
        global $DB, $USER;

        require_capability('block/aiassistant:managecredentials', context_system::instance());
        $this->validate_data((string) ($data['providercode'] ?? ''), $data, false);
        $transaction = $DB->start_delegated_transaction();
        $now = time();
        $record = (object) [
            'name' => trim((string) $data['name']),
            'providercode' => (string) $data['providercode'],
            'adapterversion' => '1',
            'enabled' => empty($data['enabled']) ? 0 : 1,
            'status' => empty($data['enabled']) ? 'disabled' : 'unchecked',
            'nonsecretjson' => $this->encode_options((string) $data['providercode'], $data),
            'lastchecked' => null,
            'lastcheckerror' => null,
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $connectionid = (int) $DB->insert_record('block_aiassistant_conn', $record);
        if (!empty($data['apikey'])) {
            $this->replace_api_key($connectionid, (string) $data['apikey']);
        }
        $transaction->allow_commit();

        return $connectionid;
    }

    /**
     * Update non-secret values and optionally replace or clear the API key.
     *
     * @param int $connectionid
     * @param array $data (array<string, mixed>.) Validated form data.
     */
    public function update(int $connectionid, array $data): void {
        global $DB;

        require_capability('block/aiassistant:managecredentials', context_system::instance());
        $current = $this->get($connectionid);
        $this->validate_data(
            (string) $current->providercode,
            $data,
            $this->has_api_key($connectionid)
        );
        $transaction = $DB->start_delegated_transaction();
        $enabled = empty($data['enabled']) ? 0 : 1;
        $record = (object) [
            'id' => $connectionid,
            'name' => trim((string) $data['name']),
            // Provider type is immutable after creation.
            'providercode' => $current->providercode,
            'enabled' => $enabled,
            'status' => $enabled ? 'unchecked' : 'disabled',
            'nonsecretjson' => $this->encode_options((string) $current->providercode, $data),
            'lastchecked' => null,
            'lastcheckerror' => null,
            'timemodified' => time(),
        ];
        $DB->update_record('block_aiassistant_conn', $record);

        if (!empty($data['clearapikey'])) {
            $DB->delete_records('block_aiassistant_connsec', [
                'connectionid' => $connectionid,
                'secretname' => self::SECRET_API_KEY,
            ]);
        } else if (!empty($data['apikey'])) {
            $this->replace_api_key($connectionid, (string) $data['apikey']);
        }
        $transaction->allow_commit();
    }

    /**
     * Delete an unused connection and its owned records.
     * @param int $connectionid
     */
    public function delete(int $connectionid): void {
        global $DB;

        require_capability('block/aiassistant:managecredentials', context_system::instance());
        $this->get($connectionid);
        if (
            (int) get_config('block_aiassistant', 'defaultchatconnection') === $connectionid
                || $DB->record_exists('block_aiassistant_binding', ['connectionid' => $connectionid])
                || $DB->record_exists('block_aiassistant_remote', ['connectionid' => $connectionid])
                || $DB->record_exists('block_aiassistant_usage', ['connectionid' => $connectionid])
        ) {
            throw new moodle_exception('error:connectioninuse', 'block_aiassistant');
        }

        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('block_aiassistant_model', ['connectionid' => $connectionid]);
        $DB->delete_records('block_aiassistant_connctx', ['connectionid' => $connectionid]);
        $DB->delete_records('block_aiassistant_connsec', ['connectionid' => $connectionid]);
        $DB->delete_records('block_aiassistant_conn', ['id' => $connectionid]);
        $transaction->allow_commit();
    }

    /**
     * Whether this connection has an API key stored.
     * @param int $connectionid
     */
    public function has_api_key(int $connectionid): bool {
        global $DB;

        return $DB->record_exists('block_aiassistant_connsec', [
            'connectionid' => $connectionid,
            'secretname' => self::SECRET_API_KEY,
        ]);
    }

    /**
     * Decrypt the API key for backend adapters only.
     * @param stdClass $connection
     */
    public function get_api_key(stdClass $connection): string {
        global $DB;

        $secret = $DB->get_record('block_aiassistant_connsec', [
            'connectionid' => $connection->id,
            'secretname' => self::SECRET_API_KEY,
        ], '*', MUST_EXIST);

        return encryption::decrypt($secret->ciphertext);
    }

    /**
     * Persist a valid remote catalogue atomically and mark the connection ready.
     *
     * @param int $connectionid
     * @param \block_aiassistant\local\provider\model_descriptor[] $models
     */
    public function save_successful_check(int $connectionid, array $models): void {
        global $DB;

        $this->get($connectionid);
        $now = time();
        $seenids = [];
        $transaction = $DB->start_delegated_transaction();
        foreach ($models as $model) {
            if ($model->modelcode === '' || core_text::strlen($model->modelcode) > 255) {
                continue;
            }
            $current = $DB->get_record('block_aiassistant_model', [
                'connectionid' => $connectionid,
                'modelcode' => $model->modelcode,
            ]);
            $values = (object) [
                'connectionid' => $connectionid,
                'modelcode' => $model->modelcode,
                'displayname' => core_text::substr($model->displayname, 0, 255),
                'enabled' => 1,
                'capabilitiesjson' => json_encode($model->capabilities, JSON_THROW_ON_ERROR),
                'metadatajson' => json_encode($model->metadata, JSON_THROW_ON_ERROR),
                'source' => 'remote',
                'fetchedat' => $now,
                'expiresat' => $now + DAYSECS,
            ];
            if ($current) {
                $values->id = $current->id;
                $DB->update_record('block_aiassistant_model', $values);
                $seenids[] = (int) $current->id;
            } else {
                $seenids[] = (int) $DB->insert_record('block_aiassistant_model', $values);
            }
        }
        $params = ['connectionid' => $connectionid, 'source' => 'remote'];
        $select = 'connectionid = :connectionid AND source = :source';
        if ($seenids) {
            [$insql, $inparams] = $DB->get_in_or_equal($seenids, SQL_PARAMS_NAMED, 'seen', false);
            $select .= ' AND id ' . $insql;
            $params += $inparams;
        }
        $DB->set_field_select('block_aiassistant_model', 'enabled', 0, $select, $params);
        $DB->update_record('block_aiassistant_conn', (object) [
            'id' => $connectionid,
            'status' => 'ready',
            'lastchecked' => $now,
            'lastcheckerror' => null,
        ]);
        $transaction->allow_commit();
    }

    /**
     * Record only a safe error category and retain the previous valid catalogue.
     * @param int $connectionid
     * @param string $errorcode
     */
    public function save_failed_check(int $connectionid, string $errorcode): void {
        global $DB;

        $this->get($connectionid);
        $DB->update_record('block_aiassistant_conn', (object) [
            'id' => $connectionid,
            'status' => 'degraded',
            'lastchecked' => time(),
            'lastcheckerror' => $errorcode,
        ]);
    }

    /**
     * Count enabled models in the latest retained catalogue.
     * @param int $connectionid
     */
    public function count_enabled_models(int $connectionid): int {
        global $DB;

        return $DB->count_records('block_aiassistant_model', [
            'connectionid' => $connectionid,
            'enabled' => 1,
        ]);
    }

    /**
     * Return the retained model catalogue for one connection.
     *
     * @param int $connectionid
     * @return stdClass[]
     */
    public function get_models(int $connectionid): array {
        global $DB;

        $this->get($connectionid);
        return array_values($DB->get_records('block_aiassistant_model', [
            'connectionid' => $connectionid,
        ], 'enabled DESC, displayname ASC, modelcode ASC'));
    }

    /**
     * Store a replacement API key without ever retaining its plaintext.
     * @param int $connectionid
     * @param string $apikey
     */
    private function replace_api_key(int $connectionid, string $apikey): void {
        global $DB;

        $apikey = trim($apikey);
        $record = $DB->get_record('block_aiassistant_connsec', [
            'connectionid' => $connectionid,
            'secretname' => self::SECRET_API_KEY,
        ]);
        $values = (object) [
            'connectionid' => $connectionid,
            'secretname' => self::SECRET_API_KEY,
            'ciphertext' => encryption::encrypt($apikey),
            // Provider API keys are high-entropy values. A one-way digest is enough
            // to recognise replacements without relying on deprecated Moodle salts.
            'fingerprint' => hash('sha256', $apikey),
            'timemodified' => time(),
        ];
        if ($record) {
            $values->id = $record->id;
            $DB->update_record('block_aiassistant_connsec', $values);
        } else {
            $DB->insert_record('block_aiassistant_connsec', $values);
        }
    }

    /**
     * Encode the allowlisted, non-secret connection options.
     *
     * @param string $providercode
     * @param array $data (array<string, mixed>.)
     */
    private function encode_options(string $providercode, array $data): string {
        $options = [];
        $allowedkeys = [];
        if ($providercode === 'qdrant') {
            $allowedkeys[] = 'endpoint';
        } else if ($providercode === 'openai') {
            $allowedkeys[] = 'organization';
            $allowedkeys[] = 'project';
        }
        foreach ($allowedkeys as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            if ($value !== '') {
                $options[$key] = $value;
            }
        }

        return json_encode($options, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Enforce connection invariants below the presentation layer.
     *
     * @param string $providercode
     * @param array $data (array<string, mixed>.)
     * @param bool $hasexistingkey
     */
    private function validate_data(string $providercode, array $data, bool $hasexistingkey): void {
        if (!provider_registry::is_supported($providercode)) {
            throw new moodle_exception('error:unsupportedprovider', 'block_aiassistant');
        }

        $endpoint = trim((string) ($data['endpoint'] ?? ''));
        if (provider_registry::requires_endpoint($providercode)) {
            if ($endpoint === '') {
                throw new moodle_exception('error:endpointrequired', 'block_aiassistant');
            }
            if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
                throw new moodle_exception('error:endpointhttps', 'block_aiassistant');
            }
        }

        $newkey = trim((string) ($data['apikey'] ?? ''));
        $clearkey = !empty($data['clearapikey']);
        if ($newkey !== '' && $clearkey) {
            throw new moodle_exception('error:apikeyreplaceorclear', 'block_aiassistant');
        }
        $hasresultingkey = $newkey !== '' || ($hasexistingkey && !$clearkey);
        if (provider_registry::requires_api_key($providercode) && !$hasresultingkey) {
            throw new moodle_exception('error:apikeyrequired', 'block_aiassistant');
        }
    }
}
