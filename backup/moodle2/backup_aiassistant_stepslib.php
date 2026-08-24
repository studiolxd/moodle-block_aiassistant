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
 * Backup structure step for a block placement and its course-owned assistant, if any.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Backs up one aiassistant block placement: the placement row itself, its own
 * configuration scope (settings, binding, overlay knowledge base), and, only
 * when the assistant it shows is owned by the course being backed up, a full
 * clone of that assistant's configuration scope and knowledge base too.
 *
 * A shared assistant (owned by system or category context) is never cloned:
 * only a reference (its public id) is included, resolved same-site on
 * restore. Conversations, messages, runs, usage, and audit records are never
 * included. Connection secrets ({@see block_aiassistant_connsec}) are never
 * included; bindings only carry the numeric connection/model ids, which
 * restore resolves same-site and drops (falling back to inherit) cross-site.
 * Chunks and vectors are never included either: restore re-queues the
 * existing indexing ad-hoc task so embeddings are regenerated from the
 * restored source files.
 */
class backup_aiassistant_block_structure_step extends backup_block_structure_step {
    /**
     * Build the XML structure for this placement, and its assistant's data when it is course-owned.
     */
    protected function define_structure() {
        global $DB;

        $blockid = $this->task->get_blockid();
        $courseid = $this->task->get_courseid();

        $placementrecord = $DB->get_record('block_aiassistant_place', ['blockinstanceid' => $blockid]);
        $assistant = $placementrecord
            ? $DB->get_record('block_aiassistant_asst', ['id' => $placementrecord->assistantid])
            : false;
        $cloning = $assistant && $this->assistant_owned_by_course((int) $assistant->contextid, (int) $courseid);

        $root = new backup_nested_element('block_aiassistant', ['id'], null);

        $placement = new backup_nested_element('placement', ['id'], [
            'publicid', 'assistantid', 'configscopeid', 'status',
        ]);
        $assistantref = new backup_nested_element('assistant_ref', ['id'], [
            'mode', 'assistantpublicid', 'name', 'description', 'status', 'oldcontextid',
        ]);

        $root->add_child($placement);
        $root->add_child($assistantref);

        $placementscope = $this->build_scope_branch('placement_scope', 'p', null);
        $root->add_child($placementscope);

        if ($cloning) {
            $assistantscope = $this->build_scope_branch('assistant_scope', 'a', (int) $assistant->contextid);
            $root->add_child($assistantscope);
            $assistantref->annotate_files('block_aiassistant', 'avatar', 'id', (int) $assistant->contextid);
        }

        // Sources.
        $root->set_source_array([(object) ['id' => $blockid]]);
        $placement->set_source_array($placementrecord ? [$placementrecord] : []);

        $assistantrefrow = (object) [
            'id' => $assistant ? (int) $assistant->id : 0,
            'mode' => $assistant ? ($cloning ? 'clone' : 'reference') : 'none',
            'assistantpublicid' => $assistant ? $assistant->publicid : '',
            'name' => $assistant ? $assistant->name : '',
            'description' => $assistant ? (string) $assistant->description : '',
            'status' => $assistant ? $assistant->status : '',
            'oldcontextid' => $assistant ? (int) $assistant->contextid : 0,
        ];
        $assistantref->set_source_array([$assistantrefrow]);

        $this->set_scope_branch_source($placementscope, $placementrecord ? (int) $placementrecord->configscopeid : 0);
        if ($cloning) {
            $this->set_scope_branch_source($assistantscope, (int) $assistant->configscopeid);
        }

        return $this->prepare_block_structure($root);
    }

    /**
     * Build one {settings, bindings, knowledge base, docs, doc versions} branch.
     *
     * @param string $name Root element name for this branch ('placement_scope' or 'assistant_scope').
     * @param string $prefix Short tag-name prefix ('p' or 'a') keeping this branch's child element
     * @param int|null $filesctxid Fixed context id holding this branch's files, or null for the
     *                       names distinct from the other branch's, as Moodle's backup element
     *                       registry is unique per whole structure tree, not per parent.
     *                             block's own context (the default used for placement knowledge).
     */
    private function build_scope_branch(string $name, string $prefix, ?int $filesctxid): backup_nested_element {
        $scope = new backup_nested_element($name, ['id'], ['scopekind']);

        $bindings = new backup_nested_element("{$prefix}bindings");
        $binding = new backup_nested_element("{$prefix}binding", ['id'], [
            'purpose', 'valuemode', 'connectionid', 'modelrecordid', 'enginecode', 'optionsjson',
        ]);
        $settings = new backup_nested_element("{$prefix}settings");
        $setting = new backup_nested_element("{$prefix}setting", ['id'], [
            'settingkey', 'valuemode', 'valuejson',
        ]);
        $kbases = new backup_nested_element("{$prefix}kbases");
        $kbase = new backup_nested_element("{$prefix}kbase", ['id'], ['kind', 'status']);
        $docs = new backup_nested_element("{$prefix}docs");
        $doc = new backup_nested_element("{$prefix}doc", ['id'], [
            'publicid', 'name', 'status', 'currentversion',
        ]);
        $docvers = new backup_nested_element("{$prefix}docvers");
        $docver = new backup_nested_element("{$prefix}docver", ['id'], [
            'versionno', 'contenthash', 'mimetype', 'filesize', 'status',
            'pagecount', 'charcount', 'extractorversion',
        ]);

        $scope->add_child($bindings);
        $bindings->add_child($binding);
        $scope->add_child($settings);
        $settings->add_child($setting);
        $scope->add_child($kbases);
        $kbases->add_child($kbase);
        $kbase->add_child($docs);
        $docs->add_child($doc);
        $doc->add_child($docvers);
        $docvers->add_child($docver);

        $binding->set_source_table('block_aiassistant_binding', ['scopeid' => backup::VAR_PARENTID]);
        $setting->set_source_table('block_aiassistant_setting', ['scopeid' => backup::VAR_PARENTID]);
        $kbase->set_source_table('block_aiassistant_kbase', ['scopeid' => backup::VAR_PARENTID]);
        $doc->set_source_table('block_aiassistant_doc', ['knowledgebaseid' => backup::VAR_PARENTID]);
        $docver->set_source_table('block_aiassistant_docver', ['documentid' => backup::VAR_PARENTID]);

        if ($filesctxid !== null) {
            $docver->annotate_files('block_aiassistant', 'knowledgedoc', 'id', $filesctxid);
        } else {
            $docver->annotate_files('block_aiassistant', 'knowledgedoc', 'id');
        }

        return $scope;
    }

    /**
     * Attach the given scope's own row as the data source for a scope XML branch.
     * @param backup_nested_element $scope
     * @param int $scopeid
     */
    private function set_scope_branch_source(backup_nested_element $scope, int $scopeid): void {
        global $DB;

        $scoperecord = $scopeid ? $DB->get_record('block_aiassistant_cfgscope', ['id' => $scopeid]) : false;
        $scope->set_source_array($scoperecord ? [$scoperecord] : []);
    }

    /**
     * Whether an assistant's owner context is the backed-up course itself.
     *
     * @param int $assistantcontextid
     * @param int $courseid
     */
    private function assistant_owned_by_course(int $assistantcontextid, int $courseid): bool {
        try {
            $assistantcontext = \context::instance_by_id($assistantcontextid, IGNORE_MISSING);
            $coursecontext = \context_course::instance($courseid);
        } catch (\Throwable $exception) {
            return false;
        }
        return $assistantcontext && $assistantcontext->id === $coursecontext->id;
    }
}
