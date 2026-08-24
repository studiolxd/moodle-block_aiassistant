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

namespace block_aiassistant\local\assistant;

use context;
use core\uuid;
use moodle_exception;
use moodle_url;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Transactional persistence for reusable assistants and their owned scopes.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repository {
    /** @var int[] Context levels that may own an assistant. */
    private const ALLOWED_CONTEXT_LEVELS = [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE];

    /** @var array<string, mixed> Filemanager options shared by the form and file API calls. */
    public const AVATAR_FILE_OPTIONS = [
        'subdirs' => 0,
        'maxfiles' => 1,
        'maxbytes' => 2097152,
        'accepted_types' => ['.jpg', '.jpeg', '.png', '.gif', '.webp'],
    ];

    /**
     * Return assistants owned by one context.
     *
     * @param context $context
     * @return stdClass[]
     */
    public function get_owned(context $context): array {
        global $DB;

        require_capability('block/aiassistant:manageassistant', $context);

        return array_values($DB->get_records(
            'block_aiassistant_asst',
            ['contextid' => $context->id],
            'name ASC, id ASC'
        ));
    }

    /**
     * Return every assistant for a site-level management view.
     *
     * A user holding the management capability at system context inherits it
     * into all supported owner contexts.
     *
     * @return stdClass[]
     */
    public function get_all_managed(): array {
        global $DB;

        require_capability('block/aiassistant:manageassistant', \context_system::instance());
        return array_values($DB->get_records('block_aiassistant_asst', null, 'name ASC, id ASC'));
    }

    /**
     * Return an assistant after checking its owning-context permission.
     * @param int $assistantid
     */
    public function get_managed(int $assistantid): stdClass {
        global $DB;

        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
        require_capability('block/aiassistant:manageassistant', $context);

        return $assistant;
    }

    /**
     * Return enabled or pending assistants inherited by a target context.
     *
     * @param context $context
     * @param ?int $includeassistantid
     * @return stdClass[]
     */
    public function get_visible(context $context, ?int $includeassistantid = null): array {
        global $DB;

        require_capability('block/aiassistant:placeassistant', $context);
        $contextids = array_map('intval', explode('/', trim($context->path, '/')));
        [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED, 'ctx');
        $params['disabled'] = 'disabled';
        $params['deleting'] = 'deleting';
        $statussql = 'status <> :disabled AND status <> :deleting';
        if ($includeassistantid !== null) {
            $statussql = "({$statussql} OR id = :includeassistantid)";
            $params['includeassistantid'] = $includeassistantid;
        }

        return array_values($DB->get_records_select(
            'block_aiassistant_asst',
            "contextid {$insql} AND {$statussql}",
            $params,
            'name ASC, id ASC'
        ));
    }

    /**
     * Create an assistant, configuration scope and base knowledge container.
     *
     * @param context $context
     * @param array $data (array<string, mixed>.) Validated values.
     */
    public function create(context $context, array $data): int {
        global $DB, $USER;

        $this->validate_context($context);
        require_capability('block/aiassistant:createassistant', $context);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new moodle_exception('error:assistantnamerequired', 'block_aiassistant');
        }

        $globalscope = $DB->get_record(
            'block_aiassistant_cfgscope',
            ['scopekind' => 'global', 'parentid' => null],
            '*',
            MUST_EXIST
        );
        $transaction = $DB->start_delegated_transaction();
        $now = time();
        $scopeid = (int) $DB->insert_record('block_aiassistant_cfgscope', (object) [
            'parentid' => $globalscope->id,
            'scopekind' => 'assistant',
            'revision' => 1,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $assistantid = (int) $DB->insert_record('block_aiassistant_asst', (object) [
            'publicid' => uuid::generate(),
            'contextid' => $context->id,
            'configscopeid' => $scopeid,
            'name' => $name,
            'description' => trim((string) ($data['description'] ?? '')),
            'status' => empty($data['enabled']) ? 'disabled' : 'pending_configuration',
            'createdby' => (int) $USER->id,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $DB->insert_record('block_aiassistant_kbase', (object) [
            'scopeid' => $scopeid,
            'kind' => 'assistant',
            'status' => 'active',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $this->audit($context, 'assistant.created', $assistantid, [
            'status' => empty($data['enabled']) ? 'disabled' : 'pending_configuration',
        ]);
        $transaction->allow_commit();
        $this->save_avatar($context, $assistantid, $data);

        return $assistantid;
    }

    /**
     * Update assistant metadata and enabled state.
     *
     * @param int $assistantid
     * @param array $data (array<string, mixed>.) Validated values.
     */
    public function update(int $assistantid, array $data): void {
        global $DB;

        $assistant = $this->get_managed($assistantid);
        $context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new moodle_exception('error:assistantnamerequired', 'block_aiassistant');
        }

        $enabled = !empty($data['enabled']);
        $status = $enabled
            ? ($assistant->status === 'active' ? 'active' : 'pending_configuration')
            : 'disabled';
        $DB->update_record('block_aiassistant_asst', (object) [
            'id' => $assistantid,
            'name' => $name,
            'description' => trim((string) ($data['description'] ?? '')),
            'status' => $status,
            'timemodified' => time(),
        ]);
        $this->audit($context, 'assistant.updated', $assistantid, ['status' => $status]);
        $this->save_avatar($context, $assistantid, $data);
    }

    /**
     * Populate a filemanager draft area with the assistant's current avatar, if any.
     *
     * @param stdClass $assistant
     * @param stdClass $defaults Form defaults, mutated with the draft item id.
     */
    public function prepare_avatar_draft_area(stdClass $assistant, stdClass $defaults): void {
        $context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
        $draftitemid = 0;
        file_prepare_draft_area(
            $draftitemid,
            $context->id,
            'block_aiassistant',
            'avatar',
            (int) $assistant->id,
            self::AVATAR_FILE_OPTIONS
        );
        $defaults->avatarfile = $draftitemid;
    }

    /**
     * Return the assistant's avatar URL, or null when none has been uploaded.
     *
     * @param stdClass $assistant
     */
    public function get_avatar_url(stdClass $assistant): ?moodle_url {
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            (int) $assistant->contextid,
            'block_aiassistant',
            'avatar',
            (int) $assistant->id,
            'itemid, filepath, filename',
            false
        );
        $file = reset($files);
        if (!$file) {
            return null;
        }
        return moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            'block_aiassistant',
            'avatar',
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        );
    }

    /**
     * Persist the avatar filemanager draft area into permanent assistant-scoped storage.
     *
     * @param context $context
     * @param int $assistantid
     * @param array $data (array<string, mixed>.)
     */
    private function save_avatar(context $context, int $assistantid, array $data): void {
        if (!isset($data['avatarfile'])) {
            return;
        }
        file_save_draft_area_files(
            (int) $data['avatarfile'],
            $context->id,
            'block_aiassistant',
            'avatar',
            $assistantid,
            self::AVATAR_FILE_OPTIONS
        );
    }

    /**
     * Delete an assistant that has no placements or knowledge documents.
     * @param int $assistantid
     */
    public function delete(int $assistantid): void {
        global $DB;

        $assistant = $this->get_managed($assistantid);
        $context = context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
        if ($DB->record_exists('block_aiassistant_place', ['assistantid' => $assistantid])) {
            throw new moodle_exception('error:assistantinuse', 'block_aiassistant');
        }
        $knowledgebase = $DB->get_record(
            'block_aiassistant_kbase',
            ['scopeid' => $assistant->configscopeid]
        );
        if (
            $knowledgebase && $DB->record_exists(
                'block_aiassistant_doc',
                ['knowledgebaseid' => $knowledgebase->id]
            )
        ) {
            throw new moodle_exception('error:assistantknowledgeexists', 'block_aiassistant');
        }

        $transaction = $DB->start_delegated_transaction();
        $this->audit($context, 'assistant.deleted', $assistantid, []);
        $DB->delete_records('block_aiassistant_binding', ['scopeid' => $assistant->configscopeid]);
        $DB->delete_records('block_aiassistant_setting', ['scopeid' => $assistant->configscopeid]);
        if ($knowledgebase) {
            (new \block_aiassistant\local\knowledge\repository())
                ->delete_knowledge_base_indexes((int) $knowledgebase->id);
        }
        $DB->delete_records('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid]);
        $DB->delete_records('block_aiassistant_asst', ['id' => $assistantid]);
        $DB->delete_records('block_aiassistant_cfgscope', ['id' => $assistant->configscopeid]);
        $transaction->allow_commit();
        get_file_storage()->delete_area_files(
            (int) $assistant->contextid,
            'block_aiassistant',
            'avatar',
            $assistantid
        );
    }

    /**
     * Limit assistant ownership to the context types agreed for v1.
     * @param context $context
     */
    private function validate_context(context $context): void {
        if (!in_array($context->contextlevel, self::ALLOWED_CONTEXT_LEVELS, true)) {
            throw new moodle_exception('error:assistantcontext', 'block_aiassistant');
        }
    }

    /**
     * Write allowlisted audit metadata without assistant content.
     *
     * @param context $context
     * @param string $action
     * @param int $assistantid
     * @param array $metadata (array<string, scalar|null>.)
     */
    private function audit(context $context, string $action, int $assistantid, array $metadata): void {
        global $DB, $USER;

        $DB->insert_record('block_aiassistant_audit', (object) [
            'contextid' => $context->id,
            'actorid' => empty($USER->id) ? null : (int) $USER->id,
            'actioncode' => $action,
            'targettype' => 'assistant',
            'targetid' => $assistantid,
            'requestid' => null,
            'metadatajson' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'timecreated' => time(),
        ]);
    }
}
