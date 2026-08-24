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

namespace block_aiassistant\local\placement;

use context;
use context_block;
use core\uuid;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Persistence and lifecycle for assistant block placements.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repository {
    /** @var int[] Context levels that may own reusable assistants. */
    private const ASSISTANT_OWNER_LEVELS = [CONTEXT_SYSTEM, CONTEXT_COURSECAT, CONTEXT_COURSE];

    /**
     * Find the closest context allowed to own an assistant.
     * @param context $context
     */
    public function get_owner_context(context $context): context {
        $contextids = array_reverse(array_map('intval', explode('/', trim($context->path, '/'))));
        foreach ($contextids as $contextid) {
            $candidate = context::instance_by_id($contextid, MUST_EXIST);
            if (in_array($candidate->contextlevel, self::ASSISTANT_OWNER_LEVELS, true)) {
                return $candidate;
            }
        }
        throw new moodle_exception('error:assistantcontext', 'block_aiassistant');
    }

    /**
     * Get the placement attached to a block instance.
     * @param int $blockinstanceid
     */
    public function get_by_block_instance(int $blockinstanceid): ?stdClass {
        global $DB;

        $record = $DB->get_record('block_aiassistant_place', ['blockinstanceid' => $blockinstanceid]);
        return $record ?: null;
    }

    /**
     * Resolve one placement by its non-sequential public identifier.
     *
     * @param string $publicid
     */
    public function get_by_publicid(string $publicid): ?stdClass {
        global $DB;

        $record = $DB->get_record('block_aiassistant_place', ['publicid' => $publicid]);
        return $record ?: null;
    }

    /**
     * Get a placement together with the assistant shown by the block.
     * @param int $blockinstanceid
     */
    public function get_with_assistant(int $blockinstanceid): ?stdClass {
        global $DB;

        $record = $DB->get_record_sql(
            'SELECT p.*, a.name AS assistantname, a.description AS assistantdescription,
                    a.status AS assistantstatus, a.contextid AS assistantcontextid
               FROM {block_aiassistant_place} p
               JOIN {block_aiassistant_asst} a ON a.id = p.assistantid
              WHERE p.blockinstanceid = :blockinstanceid',
            ['blockinstanceid' => $blockinstanceid]
        );
        return $record ?: null;
    }

    /**
     * Get a public placement together with the assistant shown by it.
     *
     * @param string $publicid
     */
    public function get_with_assistant_by_publicid(string $publicid): ?stdClass {
        global $DB;

        $record = $DB->get_record_sql(
            'SELECT p.*, a.name AS assistantname, a.description AS assistantdescription,
                    a.status AS assistantstatus, a.contextid AS assistantcontextid
               FROM {block_aiassistant_place} p
               JOIN {block_aiassistant_asst} a ON a.id = p.assistantid
              WHERE p.publicid = :publicid',
            ['publicid' => $publicid]
        );
        return $record ?: null;
    }

    /**
     * Create or update the placement graph for a block instance.
     * @param int $blockinstanceid
     * @param int $assistantid
     */
    public function save(int $blockinstanceid, int $assistantid): int {
        global $DB;

        $blockcontext = context_block::instance($blockinstanceid, MUST_EXIST);
        require_capability('block/aiassistant:placeassistant', $blockcontext);
        $assistant = $this->get_available_assistant($assistantid, $blockcontext);
        $placement = $this->get_by_block_instance($blockinstanceid);
        $now = time();

        if ($placement) {
            $assistantswitched = (int) $placement->assistantid !== $assistantid;
            if (
                $assistantswitched
                    && $DB->record_exists('block_aiassistant_conv', ['placementid' => $placement->id])
            ) {
                throw new moodle_exception('error:placementhasconversations', 'block_aiassistant');
            }

            $transaction = $DB->start_delegated_transaction();
            if ($assistantswitched) {
                $DB->update_record('block_aiassistant_cfgscope', (object) [
                    'id' => $placement->configscopeid,
                    'parentid' => $assistant->configscopeid,
                    'revision' => $DB->get_field('block_aiassistant_cfgscope', 'revision', [
                        'id' => $placement->configscopeid,
                    ], MUST_EXIST) + 1,
                    'timemodified' => $now,
                ]);
            }
            $DB->update_record('block_aiassistant_place', (object) [
                'id' => $placement->id,
                'assistantid' => $assistantid,
                'contextid' => $blockcontext->id,
                'status' => 'active',
                'timemodified' => $now,
            ]);
            if ($assistantswitched) {
                $this->audit($blockcontext, 'placement.updated', (int) $placement->id, [
                    'assistantid' => $assistantid,
                ]);
            }
            $transaction->allow_commit();
            return (int) $placement->id;
        }

        $transaction = $DB->start_delegated_transaction();
        $scopeid = (int) $DB->insert_record('block_aiassistant_cfgscope', (object) [
            'parentid' => $assistant->configscopeid,
            'scopekind' => 'placement',
            'revision' => 1,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $placementid = (int) $DB->insert_record('block_aiassistant_place', (object) [
            'publicid' => uuid::generate(),
            'blockinstanceid' => $blockinstanceid,
            'assistantid' => $assistantid,
            'contextid' => $blockcontext->id,
            'configscopeid' => $scopeid,
            'status' => 'active',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $DB->insert_record('block_aiassistant_kbase', (object) [
            'scopeid' => $scopeid,
            'kind' => 'placement',
            'status' => 'active',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $this->audit($blockcontext, 'placement.created', $placementid, [
            'assistantid' => $assistantid,
            'blockinstanceid' => $blockinstanceid,
        ]);
        $transaction->allow_commit();

        return $placementid;
    }

    /**
     * Delete the empty placement graph when Moodle removes a block instance.
     * @param int $blockinstanceid
     */
    public function delete_by_block_instance(int $blockinstanceid): void {
        global $DB;

        $placement = $this->get_by_block_instance($blockinstanceid);
        if (!$placement) {
            return;
        }
        if ($DB->record_exists('block_aiassistant_conv', ['placementid' => $placement->id])) {
            throw new moodle_exception('error:placementhasconversations', 'block_aiassistant');
        }

        $knowledgebase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $placement->configscopeid]);
        if (
            $knowledgebase && $DB->record_exists('block_aiassistant_doc', [
                'knowledgebaseid' => $knowledgebase->id,
            ])
        ) {
            throw new moodle_exception('error:placementknowledgeexists', 'block_aiassistant');
        }

        $transaction = $DB->start_delegated_transaction();
        $context = context::instance_by_id((int) $placement->contextid, IGNORE_MISSING);
        if ($context) {
            $this->audit($context, 'placement.deleted', (int) $placement->id, [
                'assistantid' => (int) $placement->assistantid,
                'blockinstanceid' => $blockinstanceid,
            ]);
        }
        $DB->delete_records('block_aiassistant_binding', ['scopeid' => $placement->configscopeid]);
        $DB->delete_records('block_aiassistant_setting', ['scopeid' => $placement->configscopeid]);
        if ($knowledgebase) {
            (new \block_aiassistant\local\knowledge\repository())
                ->delete_knowledge_base_indexes((int) $knowledgebase->id);
        }
        $DB->delete_records('block_aiassistant_kbase', ['scopeid' => $placement->configscopeid]);
        $DB->delete_records('block_aiassistant_place', ['id' => $placement->id]);
        $DB->delete_records('block_aiassistant_cfgscope', ['id' => $placement->configscopeid]);
        $transaction->allow_commit();
    }

    /**
     * Check that an assistant is inherited by this block context.
     * @param int $assistantid
     * @param context_block $blockcontext
     */
    private function get_available_assistant(int $assistantid, context_block $blockcontext): stdClass {
        global $DB;

        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $contextids = array_map('intval', explode('/', trim($blockcontext->path, '/')));
        if (
            !in_array((int) $assistant->contextid, $contextids, true)
                || in_array($assistant->status, ['disabled', 'deleting'], true)
        ) {
            $current = $this->get_by_block_instance((int) $blockcontext->instanceid);
            if (!$current || (int) $current->assistantid !== $assistantid || $assistant->status === 'deleting') {
                throw new moodle_exception('error:assistantnotavailable', 'block_aiassistant');
            }
        }
        return $assistant;
    }

    /**
     * Write allowlisted placement lifecycle metadata.
     *
     * @param context $context
     * @param string $action
     * @param int $placementid
     * @param array $metadata (array<string, scalar|null>.)
     */
    private function audit(context $context, string $action, int $placementid, array $metadata): void {
        global $DB, $USER;

        $DB->insert_record('block_aiassistant_audit', (object) [
            'contextid' => $context->id,
            'actorid' => empty($USER->id) ? null : (int) $USER->id,
            'actioncode' => $action,
            'targettype' => 'placement',
            'targetid' => $placementid,
            'requestid' => null,
            'metadatajson' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'timecreated' => time(),
        ]);
    }
}
