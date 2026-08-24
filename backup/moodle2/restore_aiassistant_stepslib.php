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
 * Restore structure step for a block placement and its cloned or re-linked assistant.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restores one aiassistant block placement.
 *
 * Placement configuration (settings, binding, overlay knowledge base) is
 * always recreated under a brand new scope. An assistant cloned at backup
 * time (mode "clone") is fully recreated too, under a brand new assistant
 * scope. A shared assistant (mode "reference") is re-linked same-site by
 * matching its public id; when that id cannot be resolved (a genuinely
 * different site, or the original assistant was deleted), a minimal
 * `pending_configuration` placeholder assistant is created instead, from
 * the name/description carried in the reference, so the restore never fails
 * and the administrator can re-point it manually.
 *
 * Connection ids on cloned bindings are kept only when that connection still
 * exists on the destination site (the ordinary case for same-site course
 * duplication); otherwise the binding falls back to "inherit" and the
 * cloned assistant is left `pending_configuration`. No connection secret is
 * ever read or written by this step.
 *
 * No chunk or vector is restored: every restored document version is
 * re-queued through the existing indexing ad-hoc task so embeddings are
 * regenerated on the destination site.
 */
class restore_aiassistant_block_structure_step extends restore_structure_step {
    /** @var stdClass|null Buffered placement row, materialised in after_execute(). */
    private $placementdata = null;

    /** @var stdClass|null Buffered assistant_ref row. */
    private $assistantref = null;

    /** @var int|null New id of the assistant row created/resolved for this placement. */
    private $newassistantid = null;

    /** @var bool Whether the cloned assistant lost a connection mapping and needs attention. */
    private $assistantneedsattention = false;

    /** @var array<int, int> New doc id => highest versionno seen so far, to pick currentversion. */
    private $doccurrentversion = [];

    /**
     * Register every XML element this step can restore, for the block and both its scopes.
     */
    protected function define_structure() {
        $prefix = '/block/block_aiassistant';

        $paths = [
            new restore_path_element('aia_placement', "$prefix/placement"),
            new restore_path_element('aia_assistantref', "$prefix/assistant_ref"),

            new restore_path_element('aia_pscope', "$prefix/placement_scope"),
            new restore_path_element('aia_pbinding', "$prefix/placement_scope/pbindings/pbinding"),
            new restore_path_element('aia_psetting', "$prefix/placement_scope/psettings/psetting"),
            new restore_path_element('aia_pkbase', "$prefix/placement_scope/pkbases/pkbase"),
            new restore_path_element('aia_pdoc', "$prefix/placement_scope/pkbases/pkbase/pdocs/pdoc"),
            new restore_path_element('aia_pdocver', "$prefix/placement_scope/pkbases/pkbase/pdocs/pdoc/pdocvers/pdocver"),

            new restore_path_element('aia_ascope', "$prefix/assistant_scope"),
            new restore_path_element('aia_abinding', "$prefix/assistant_scope/abindings/abinding"),
            new restore_path_element('aia_asetting', "$prefix/assistant_scope/asettings/asetting"),
            new restore_path_element('aia_akbase', "$prefix/assistant_scope/akbases/akbase"),
            new restore_path_element('aia_adoc', "$prefix/assistant_scope/akbases/akbase/adocs/adoc"),
            new restore_path_element('aia_adocver', "$prefix/assistant_scope/akbases/akbase/adocs/adoc/adocvers/adocver"),
        ];

        return $paths;
    }

    /**
     * Buffer the placement row; it is materialised in after_execute() once ids are known.
     * @param array $data
     */
    protected function process_aia_placement($data): void {
        $this->placementdata = (object) $data;
    }

    /**
     * Resolve or clone the assistant referenced by this placement, per its saved mode.
     * @param array $data
     */
    protected function process_aia_assistantref($data): void {
        global $DB;

        $data = (object) $data;
        $this->assistantref = $data;

        if ((int) $data->id === 0) {
            return; // No assistant was attached to this placement.
        }

        if ($data->mode === 'reference') {
            $existing = $DB->get_record('block_aiassistant_asst', ['publicid' => $data->assistantpublicid]);
            if ($existing) {
                $this->newassistantid = (int) $existing->id;
                return;
            }
            // Cross-site (or deleted-original) fallback: a minimal placeholder so restore doesn't fail.
            $this->newassistantid = $this->create_placeholder_assistant($data);
            return;
        }

        if ($data->mode === 'clone') {
            // The configscopeid is patched once the assistant scope is created below.
            $this->newassistantid = $this->create_placeholder_assistant($data);
            $this->set_mapping(
                'aia_assistant_avatar' . $this->file_mapping_suffix(),
                $data->id,
                $this->newassistantid,
                false,
                null,
                (int) $data->oldcontextid
            );
        }
    }

    /**
     * Create a minimal assistant row, owned by the restored course, with no scope wired yet.
     *
     * @param stdClass $data
     */
    private function create_placeholder_assistant(stdClass $data): int {
        global $DB;

        $context = \context_course::instance($this->task->get_courseid());
        $now = time();
        $bootstrapscopeid = $this->ensure_bootstrap_scope();
        $assistantid = (int) $DB->insert_record('block_aiassistant_asst', (object) [
            'publicid' => \core\uuid::generate(),
            'contextid' => $context->id,
            'configscopeid' => $bootstrapscopeid,
            'name' => $data->name !== '' ? $data->name : get_string('pluginname', 'block_aiassistant'),
            'description' => $data->description,
            'status' => 'pending_configuration',
            'createdby' => $this->task->get_userid(),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        return $assistantid;
    }

    /**
     * A throwaway scope row temporarily assigned as the placeholder assistant's own
     * scope until (for clone mode) the real assistant scope replaces it, or (for an
     * unresolved reference) it is left in place permanently.
     */
    private function ensure_bootstrap_scope(): int {
        global $DB;

        $globalscope = $DB->get_record(
            'block_aiassistant_cfgscope',
            ['scopekind' => 'global', 'parentid' => null],
            '*',
            MUST_EXIST
        );
        $now = time();
        return (int) $DB->insert_record('block_aiassistant_cfgscope', (object) [
            'parentid' => $globalscope->id,
            'scopekind' => 'assistant',
            'revision' => 1,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Restore the placement's own configuration scope row.
     * @param array $data
     */
    protected function process_aia_pscope($data): void {
        $newscopeid = $this->create_scope($data);
        $this->set_mapping('aia_pscope', $data['id'], $newscopeid);
    }

    /**
     * Restore the (cloned) assistant's own configuration scope row and wire it to the assistant.
     * @param array $data
     */
    protected function process_aia_ascope($data): void {
        global $DB;

        $newscopeid = $this->create_scope($data);
        $this->set_mapping('aia_ascope', $data['id'], $newscopeid);

        if ($this->newassistantid) {
            $bootstrapscopeid = $DB->get_field('block_aiassistant_asst', 'configscopeid', ['id' => $this->newassistantid]);
            $DB->update_record('block_aiassistant_asst', (object) [
                'id' => $this->newassistantid,
                'configscopeid' => $newscopeid,
            ]);
            if ($bootstrapscopeid && $bootstrapscopeid != $newscopeid) {
                $DB->delete_records('block_aiassistant_cfgscope', ['id' => $bootstrapscopeid]);
            }
        }
    }

    /**
     * Insert a new configuration scope row with a placeholder parent, patched later.
     * @param array $data
     */
    private function create_scope(array $data): int {
        global $DB;

        $now = time();
        // Parent is patched to the real placement/assistant parent in after_execute();
        // block_aiassistant_cfgscope.parentid is nullable so this is valid meanwhile.
        return (int) $DB->insert_record('block_aiassistant_cfgscope', (object) [
            'parentid' => null,
            'scopekind' => $data['scopekind'],
            'revision' => 1,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Restore a chat/knowledge binding row on the placement scope.
     * @param array $data
     */
    protected function process_aia_pbinding($data): void {
        $this->create_binding((array) $data, 'aia_pscope');
    }

    /**
     * Restore a chat/knowledge binding row on the assistant scope.
     * @param array $data
     */
    protected function process_aia_abinding($data): void {
        $this->create_binding((array) $data, 'aia_ascope');
    }

    /**
     * Insert a binding row, dropping a connection reference that no longer exists on this site.
     * @param array $data
     * @param string $scopemapping
     */
    private function create_binding(array $data, string $scopemapping): void {
        global $DB;

        $scopeid = $this->get_new_parentid($scopemapping);
        $connectionid = $data['connectionid'] !== null ? (int) $data['connectionid'] : null;
        $modelrecordid = $data['modelrecordid'] !== null ? (int) $data['modelrecordid'] : null;
        $valuemode = $data['valuemode'];

        if ($connectionid !== null && !$DB->record_exists('block_aiassistant_conn', ['id' => $connectionid])) {
            $connectionid = null;
            $modelrecordid = null;
            if ($valuemode === 'value' || $valuemode === 'extend') {
                $valuemode = 'inherit';
                if ($scopemapping === 'aia_ascope') {
                    $this->assistantneedsattention = true;
                }
            }
        }

        $DB->insert_record('block_aiassistant_binding', (object) [
            'scopeid' => $scopeid,
            'purpose' => $data['purpose'],
            'valuemode' => $valuemode,
            'connectionid' => $connectionid,
            'modelrecordid' => $modelrecordid,
            'enginecode' => $data['enginecode'],
            'optionsjson' => $data['optionsjson'],
            'timemodified' => time(),
        ]);
    }

    /**
     * Restore an explicit setting row on the placement scope.
     * @param array $data
     */
    protected function process_aia_psetting($data): void {
        $this->create_setting((array) $data, 'aia_pscope');
    }

    /**
     * Restore an explicit setting row on the assistant scope.
     * @param array $data
     */
    protected function process_aia_asetting($data): void {
        $this->create_setting((array) $data, 'aia_ascope');
    }

    /**
     * Insert a setting row against the given scope mapping.
     * @param array $data
     * @param string $scopemapping
     */
    private function create_setting(array $data, string $scopemapping): void {
        global $DB;

        $DB->insert_record('block_aiassistant_setting', (object) [
            'scopeid' => $this->get_new_parentid($scopemapping),
            'settingkey' => $data['settingkey'],
            'valuemode' => $data['valuemode'],
            'valuejson' => $data['valuejson'],
            'timemodified' => time(),
        ]);
    }

    /**
     * Restore the placement's overlay knowledge base row.
     * @param array $data
     */
    protected function process_aia_pkbase($data): void {
        $newid = $this->create_kbase((array) $data, 'aia_pscope');
        $this->set_mapping('aia_pkbase', $data['id'], $newid);
    }

    /**
     * Restore the assistant's base knowledge base row.
     * @param array $data
     */
    protected function process_aia_akbase($data): void {
        $newid = $this->create_kbase((array) $data, 'aia_ascope');
        $this->set_mapping('aia_akbase', $data['id'], $newid);
    }

    /**
     * Insert a knowledge base row against the given scope mapping.
     * @param array $data
     * @param string $scopemapping
     */
    private function create_kbase(array $data, string $scopemapping): int {
        global $DB;

        $now = time();
        return (int) $DB->insert_record('block_aiassistant_kbase', (object) [
            'scopeid' => $this->get_new_parentid($scopemapping),
            'kind' => $data['kind'],
            'status' => $data['status'],
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Restore a logical document row in the placement's overlay knowledge base.
     * @param array $data
     */
    protected function process_aia_pdoc($data): void {
        $newid = $this->create_doc((array) $data, 'aia_pkbase');
        $this->set_mapping('aia_pdoc', $data['id'], $newid, false, null);
    }

    /**
     * Restore a logical document row in the assistant's base knowledge base.
     * @param array $data
     */
    protected function process_aia_adoc($data): void {
        $newid = $this->create_doc((array) $data, 'aia_akbase');
        $this->set_mapping('aia_adoc', $data['id'], $newid, false, null);
    }

    /**
     * Insert a document row, always starting pending and with no current version yet.
     * @param array $data
     * @param string $kbasemapping
     */
    private function create_doc(array $data, string $kbasemapping): int {
        global $DB;

        $now = time();
        return (int) $DB->insert_record('block_aiassistant_doc', (object) [
            'knowledgebaseid' => $this->get_new_parentid($kbasemapping),
            'publicid' => \core\uuid::generate(),
            'name' => $data['name'],
            'status' => 'pending',
            'currentversion' => null,
            'createdby' => $this->task->get_userid(),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Unique per-block suffix so file-restore mapping names never collide across placements.
     */
    private function file_mapping_suffix(): string {
        return '_' . $this->task->get_blockid();
    }

    /**
     * Restore a document version row and its file for the placement's overlay knowledge base.
     * @param array $data
     */
    protected function process_aia_pdocver($data): void {
        $this->create_docver((array) $data, 'aia_pdoc', 'aia_pdocver_placement' . $this->file_mapping_suffix(), true, null);
    }

    /**
     * Restore a document version row and its file for the assistant's base knowledge base.
     * @param array $data
     */
    protected function process_aia_adocver($data): void {
        $oldassistantcontextid = $this->assistantref ? (int) $this->assistantref->oldcontextid : null;
        $this->create_docver(
            (array) $data,
            'aia_adoc',
            'aia_adocver_assistant' . $this->file_mapping_suffix(),
            false,
            $oldassistantcontextid
        );
    }

    /**
     * Insert a document version row, restore its file, and queue it for re-indexing.
     * @param array $data
     * @param string $docmapping
     * @param string $filemapping
     * @param bool $restorefiles
     * @param ?int $filesctxparentid
     */
    private function create_docver(
        array $data,
        string $docmapping,
        string $filemapping,
        bool $restorefiles,
        ?int $filesctxparentid
    ): void {
        global $DB;

        $newdocid = (int) $this->get_new_parentid($docmapping);
        $now = time();
        $newdocverid = (int) $DB->insert_record('block_aiassistant_docver', (object) [
            'documentid' => $newdocid,
            'versionno' => (int) $data['versionno'],
            'contenthash' => $data['contenthash'],
            'mimetype' => $data['mimetype'],
            'filesize' => (int) $data['filesize'],
            'status' => 'pending',
            'pagecount' => $data['pagecount'] !== null ? (int) $data['pagecount'] : null,
            'charcount' => null,
            'extractorversion' => null,
            'errorcode' => null,
            'errormessage' => null,
            'timecreated' => $now,
            'timeprocessed' => null,
        ]);

        $isnewerversion = !isset($this->doccurrentversion[$newdocid])
            || (int) $data['versionno'] > $this->doccurrentversion[$newdocid]['versionno'];
        if ($isnewerversion) {
            $this->doccurrentversion[$newdocid] = ['versionno' => (int) $data['versionno'], 'docverid' => $newdocverid];
            $DB->set_field('block_aiassistant_doc', 'currentversion', $newdocverid, ['id' => $newdocid]);
        }

        // Restore files per-docver, tagging with the right old context depending on branch.
        $this->set_mapping($filemapping, $data['id'], $newdocverid, $restorefiles, null, $filesctxparentid);
        $task = new \block_aiassistant\task\process_document_task();
        $task->set_custom_data(['documentversionid' => $newdocverid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Restore knowledge/avatar files, finalise the assistant's status, and create the placement.
     */
    protected function after_execute(): void {
        global $DB;

        $suffix = $this->file_mapping_suffix();

        // Restore the placement's own knowledge documents, from the block's own old context.
        $this->add_related_files('block_aiassistant', 'knowledgedoc', 'aia_pdocver_placement' . $suffix);

        if ($this->assistantref && $this->assistantref->mode === 'clone') {
            $oldassistantcontextid = (int) $this->assistantref->oldcontextid;
            $newcoursecontextid = \context_course::instance($this->task->get_courseid())->id;
            \restore_dbops::send_files_to_pool(
                $this->get_basepath(),
                $this->get_restoreid(),
                'block_aiassistant',
                'knowledgedoc',
                $oldassistantcontextid,
                $this->task->get_userid(),
                'aia_adocver_assistant' . $suffix,
                null,
                $newcoursecontextid
            );
            \restore_dbops::send_files_to_pool(
                $this->get_basepath(),
                $this->get_restoreid(),
                'block_aiassistant',
                'avatar',
                $oldassistantcontextid,
                $this->task->get_userid(),
                'aia_assistant_avatar' . $suffix,
                null,
                $newcoursecontextid
            );
        }

        if ($this->newassistantid && $this->assistantref && $this->assistantref->mode === 'clone') {
            // The placeholder was created pending_configuration; restore the original status
            // now that its scope and bindings are fully wired, unless a binding needed attention.
            $finalstatus = $this->assistantneedsattention
                ? 'pending_configuration'
                : ($this->assistantref->status !== '' ? $this->assistantref->status : 'pending_configuration');
            $DB->set_field('block_aiassistant_asst', 'status', $finalstatus, ['id' => $this->newassistantid]);
        }

        // Finally, materialise the placement itself, now that assistant and scope ids are known.
        if (!$this->placementdata) {
            return;
        }
        $blockid = $this->task->get_blockid();
        $blockcontext = \context_block::instance($blockid);
        $newplacementscopeid = $this->get_mappingid('aia_pscope', (int) $this->placementdata->configscopeid) ?: null;
        $newassistantid = $this->newassistantid;

        if (!$newplacementscopeid || !$newassistantid) {
            return;
        }

        $DB->update_record('block_aiassistant_cfgscope', (object) [
            'id' => $newplacementscopeid,
            'parentid' => $DB->get_field('block_aiassistant_asst', 'configscopeid', ['id' => $newassistantid]),
        ]);

        $now = time();
        $DB->insert_record('block_aiassistant_place', (object) [
            'publicid' => \core\uuid::generate(),
            'blockinstanceid' => $blockid,
            'assistantid' => $newassistantid,
            'contextid' => $blockcontext->id,
            'configscopeid' => $newplacementscopeid,
            'status' => $this->placementdata->status ?? 'active',
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }
}
