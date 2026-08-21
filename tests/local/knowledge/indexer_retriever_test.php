<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

declare(strict_types=1);

namespace block_aiassistant\local\knowledge;

use advanced_testcase;
use block_aiassistant\local\contract\embedding_provider_interface;
use block_aiassistant\local\provider\embedding_provider_manager;
use context_course;
use context_user;
use stdClass;

defined('MOODLE_INTERNAL') || die();

/** End-to-end tests for the portable RAG pipeline: upload, index, and retrieve. */
final class indexer_retriever_test extends advanced_testcase {
    /** A document is chunked, embedded, indexed, and retrievable by a similar query. */
    public function test_document_is_indexed_and_retrieved_by_similarity(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $this->create_openai_connection();
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Knowledge assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid], '*', MUST_EXIST);

        $repository = new repository();
        $relevanttext = 'Photosynthesis converts sunlight into chemical energy in plants.';
        $unrelatedtext = 'Bananas are a good source of potassium.';
        $relevantdoc = $repository->upload_document(
            (int) $kbase->id,
            $context,
            $this->create_draft_file('biology.txt', $relevanttext),
            (int) $USER->id
        );
        $unrelateddoc = $repository->upload_document(
            (int) $kbase->id,
            $context,
            $this->create_draft_file('fruit.txt', $unrelatedtext),
            (int) $USER->id
        );

        $query = 'How do plants get energy from sunlight?';
        $fakeprovider = new fake_embedding_provider([
            $relevanttext => [1.0, 0.0, 0.0],
            $unrelatedtext => [0.0, 1.0, 0.0],
            $query => [0.9, 0.1, 0.0],
        ]);
        $manager = new embedding_provider_manager(['openai' => $fakeprovider]);
        $indexer = new indexer(providers: $manager);

        $relevantdoc = $DB->get_record('block_aiassistant_doc', ['id' => $relevantdoc->id], '*', MUST_EXIST);
        $unrelateddoc = $DB->get_record('block_aiassistant_doc', ['id' => $unrelateddoc->id], '*', MUST_EXIST);
        $indexer->process((int) $relevantdoc->currentversion);
        $indexer->process((int) $unrelateddoc->currentversion);

        $relevantdoc = $DB->get_record('block_aiassistant_doc', ['id' => $relevantdoc->id], '*', MUST_EXIST);
        $this->assertSame('ready', $relevantdoc->status);
        $docver = $DB->get_record('block_aiassistant_docver', ['id' => $relevantdoc->currentversion], '*', MUST_EXIST);
        $this->assertSame('ready', $docver->status);
        $index = $DB->get_record('block_aiassistant_kindex', ['knowledgebaseid' => $kbase->id, 'isactive' => 1], '*', MUST_EXIST);
        $this->assertSame('ready', $index->status);
        $this->assertSame(3, (int) $index->dimension);
        $this->assertSame(2, $DB->count_records('block_aiassistant_vector', ['indexid' => $index->id]));

        $retriever = new retriever(providers: $manager);
        $results = $retriever->search([(int) $kbase->id], $query, 5);

        $this->assertNotEmpty($results);
        $this->assertSame('biology.txt', $results[0]['document']);
        $this->assertStringContainsString('Photosynthesis', $results[0]['text']);
        $this->assertGreaterThan(0.9, $results[0]['similarity']);
    }

    /** A re-upload of byte-identical content is a no-op: no new version, no re-embedding. */
    public function test_duplicate_upload_is_a_no_op(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $this->create_openai_connection();
        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Duplicate assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid], '*', MUST_EXIST);
        $repository = new repository();
        $text = 'The same content, twice.';

        $repository->upload_document(
            (int) $kbase->id, $context, $this->create_draft_file('notes.txt', $text), (int) $USER->id
        );
        $repository->upload_document(
            (int) $kbase->id, $context, $this->create_draft_file('notes.txt', $text), (int) $USER->id
        );

        $this->assertSame(1, $DB->count_records('block_aiassistant_doc', ['knowledgebaseid' => $kbase->id]));
        $this->assertSame(1, $DB->count_records('block_aiassistant_docver'));
    }

    private function create_draft_file(string $filename, string $content): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => 'text/plain',
        ], $content);
        return $draftitemid;
    }

    private function create_openai_connection(): int {
        return (new \block_aiassistant\local\connection\repository())->create([
            'name' => 'Knowledge test OpenAI',
            'providercode' => 'openai',
            'enabled' => 1,
            'endpoint' => '',
            'organization' => '',
            'project' => '',
            'region' => '',
            'apikey' => 'unit-test-embedding-key',
        ]);
    }
}

/** Deterministic embedding double keyed by exact input text. */
final class fake_embedding_provider implements embedding_provider_interface {
    /** @param array<string, float[]> $vectorsbytext */
    public function __construct(private array $vectorsbytext) {
    }

    public function get_provider_code(): string {
        return 'openai';
    }

    public function embed(stdClass $connection, string $apikey, string $model, array $texts): array {
        $vectors = array_map(fn(string $text): array => $this->vectorsbytext[$text]
            ?? throw new \coding_exception('Unexpected embedding input: ' . $text), $texts);
        return ['vectors' => $vectors, 'dimension' => count(reset($vectors))];
    }
}
