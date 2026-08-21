<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\knowledge;

use context;
use core\task\manager as task_manager;
use core\uuid;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/** Component and filearea storing permanent knowledge document files. */
final class repository {
    public const FILE_COMPONENT = 'block_aiassistant';
    public const FILE_AREA = 'knowledgedoc';

    /** @var array<string, mixed> Filepicker options shared by the upload form and file API calls. */
    public const UPLOAD_FILE_OPTIONS = [
        'subdirs' => 0,
        'maxfiles' => 1,
        'maxbytes' => 0,
        'accepted_types' => ['.txt', '.md', '.markdown', '.html', '.htm', '.csv'],
    ];

    /** @return stdClass[] Documents in a knowledge base, most recently modified first. */
    public function get_documents(int $knowledgebaseid, context $context): array {
        global $DB;

        require_capability('block/aiassistant:manageknowledge', $context);
        return array_values($DB->get_records(
            'block_aiassistant_doc',
            ['knowledgebaseid' => $knowledgebaseid],
            'timemodified DESC, id DESC'
        ));
    }

    /**
     * Store an uploaded file as a new document, or a new version of an existing
     * document sharing the same name, and queue it for processing.
     *
     * A byte-identical re-upload of the current version is a silent no-op.
     */
    public function upload_document(
        int $knowledgebaseid,
        context $context,
        int $draftitemid,
        int $userid
    ): stdClass {
        global $DB;

        require_capability('block/aiassistant:manageknowledge', $context);
        $draftfile = $this->get_single_draft_file($draftitemid);
        $mimetype = (string) $draftfile->get_mimetype();
        if (!(new extractor())->supports($mimetype)) {
            throw new moodle_exception('error:unsupporteddocumentformat', 'block_aiassistant', '', $mimetype);
        }
        $name = $draftfile->get_filename();
        $contenthash = hash('sha256', $draftfile->get_content());
        $now = time();

        $transaction = $DB->start_delegated_transaction();
        $doc = $DB->get_record('block_aiassistant_doc', [
            'knowledgebaseid' => $knowledgebaseid,
            'name' => $name,
        ]);
        if (!$doc) {
            $doc = (object) [
                'knowledgebaseid' => $knowledgebaseid,
                'publicid' => uuid::generate(),
                'name' => $name,
                'status' => 'pending',
                'currentversion' => null,
                'createdby' => $userid,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
            $doc->id = (int) $DB->insert_record('block_aiassistant_doc', $doc);
        }

        $existingversion = $DB->get_record('block_aiassistant_docver', [
            'documentid' => $doc->id,
            'contenthash' => $contenthash,
        ]);
        if ($existingversion) {
            $transaction->allow_commit();
            return $doc;
        }

        $nextversion = 1 + (int) $DB->get_field_sql(
            'SELECT COALESCE(MAX(versionno), 0) FROM {block_aiassistant_docver} WHERE documentid = :documentid',
            ['documentid' => $doc->id]
        );
        $docverid = (int) $DB->insert_record('block_aiassistant_docver', (object) [
            'documentid' => $doc->id,
            'versionno' => $nextversion,
            'contenthash' => $contenthash,
            'mimetype' => $mimetype,
            'filesize' => (int) $draftfile->get_filesize(),
            'status' => 'pending',
            'pagecount' => null,
            'charcount' => null,
            'extractorversion' => null,
            'errorcode' => null,
            'errormessage' => null,
            'timecreated' => $now,
            'timeprocessed' => null,
        ]);
        get_file_storage()->create_file_from_storedfile([
            'contextid' => $context->id,
            'component' => self::FILE_COMPONENT,
            'filearea' => self::FILE_AREA,
            'itemid' => $docverid,
            'filepath' => '/',
            'filename' => $name,
        ], $draftfile);
        $DB->update_record('block_aiassistant_doc', (object) [
            'id' => $doc->id,
            'status' => 'pending',
            'currentversion' => $docverid,
            'timemodified' => $now,
        ]);
        $transaction->allow_commit();

        $task = new \block_aiassistant\task\process_document_task();
        $task->set_custom_data(['documentversionid' => $docverid]);
        task_manager::queue_adhoc_task($task, true);

        $doc = $DB->get_record('block_aiassistant_doc', ['id' => $doc->id], '*', MUST_EXIST);
        return $doc;
    }

    /** Delete a document, its versions, chunks, vectors, and stored files. */
    public function delete_document(int $documentid, context $context): void {
        global $DB;

        require_capability('block/aiassistant:manageknowledge', $context);
        $DB->get_record('block_aiassistant_doc', ['id' => $documentid], '*', MUST_EXIST);
        $versionids = $DB->get_fieldset_select(
            'block_aiassistant_docver',
            'id',
            'documentid = :documentid',
            ['documentid' => $documentid]
        );
        $fs = get_file_storage();
        $transaction = $DB->start_delegated_transaction();
        foreach ($versionids as $versionid) {
            $chunkids = $DB->get_fieldset_select(
                'block_aiassistant_chunk',
                'id',
                'documentversionid = :documentversionid',
                ['documentversionid' => $versionid]
            );
            if ($chunkids) {
                [$insql, $inparams] = $DB->get_in_or_equal($chunkids, SQL_PARAMS_NAMED);
                $DB->delete_records_select('block_aiassistant_vector', "chunkid $insql", $inparams);
            }
            $DB->delete_records('block_aiassistant_chunk', ['documentversionid' => $versionid]);
            $this->delete_version_files($fs, $versionid);
        }
        $DB->delete_records('block_aiassistant_docver', ['documentid' => $documentid]);
        $DB->delete_records('block_aiassistant_doc', ['id' => $documentid]);
        $transaction->allow_commit();
    }

    /** Delete the stored file(s) for one document version, wherever their context lives. */
    private function delete_version_files(\file_storage $fs, int $documentversionid): void {
        global $DB;

        $contextids = $DB->get_fieldset_select(
            'files',
            'DISTINCT contextid',
            'component = :component AND filearea = :filearea AND itemid = :itemid',
            [
                'component' => self::FILE_COMPONENT,
                'filearea' => self::FILE_AREA,
                'itemid' => $documentversionid,
            ]
        );
        foreach ($contextids as $contextid) {
            $fs->delete_area_files((int) $contextid, self::FILE_COMPONENT, self::FILE_AREA, $documentversionid);
        }
    }

    private function get_single_draft_file(int $draftitemid): \stored_file {
        global $USER;

        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        $files = array_values(array_filter(
            $fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false),
            static fn(\stored_file $file): bool => !$file->is_directory()
        ));
        if (!$files) {
            throw new moodle_exception('error:documentrequired', 'block_aiassistant');
        }
        return $files[0];
    }
}
