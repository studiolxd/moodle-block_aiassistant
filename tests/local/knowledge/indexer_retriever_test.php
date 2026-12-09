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
 * Tests for document indexing and retrieval.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

declare(strict_types=1);

namespace block_aiassistant\local\knowledge;

use advanced_testcase;
use block_aiassistant\local\provider\embedding_provider_manager;
use context_course;
use context_user;
use stdClass;

defined('MOODLE_INTERNAL') || die();

// Test doubles used only by this test case, one class per file per PSR-1.
require_once(__DIR__ . '/fake_embedding_provider_fixture.php');
require_once(__DIR__ . '/fake_vector_store_fixture.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\knowledge\indexer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\knowledge\retriever::class)]
/**
 * End-to-end tests for the portable RAG pipeline: upload, index, and retrieve.
 * @covers \block_aiassistant\local\knowledge\indexer
 * @covers \block_aiassistant\local\knowledge\retriever
 */
final class indexer_retriever_test extends advanced_testcase {
    /**
     * A document is chunked, embedded, indexed, and retrievable by a similar query.
     */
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

    /**
     * A re-upload of byte-identical content is a no-op: no new version, no re-embedding.
     */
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
            (int) $kbase->id,
            $context,
            $this->create_draft_file('notes.txt', $text),
            (int) $USER->id
        );
        $repository->upload_document(
            (int) $kbase->id,
            $context,
            $this->create_draft_file('notes.txt', $text),
            (int) $USER->id
        );

        $this->assertSame(1, $DB->count_records('block_aiassistant_doc', ['knowledgebaseid' => $kbase->id]));
        $this->assertSame(1, $DB->count_records('block_aiassistant_docver'));
    }

    /**
     * End-to-end indexing and retrieval against a simulated Qdrant backend (no real network).
     */
    public function test_document_is_indexed_and_retrieved_with_a_qdrant_backend(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $this->create_openai_connection();
        $qdrantconnectionid = $this->create_qdrant_connection();
        set_config('ragvectorbackend', 'qdrant', 'block_aiassistant');
        set_config('ragqdrantconnection', $qdrantconnectionid, 'block_aiassistant');

        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Qdrant-backed assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid], '*', MUST_EXIST);

        $repository = new repository();
        $relevanttext = 'Photosynthesis converts sunlight into chemical energy in plants.';
        $doc = $repository->upload_document(
            (int) $kbase->id,
            $context,
            $this->create_draft_file('biology.txt', $relevanttext),
            (int) $USER->id
        );

        $query = 'How do plants get energy from sunlight?';
        $fakeprovider = new fake_embedding_provider([
            $relevanttext => [1.0, 0.0, 0.0],
            $query => [0.9, 0.1, 0.0],
        ]);
        $embeddings = new embedding_provider_manager(['openai' => $fakeprovider]);
        $fakestore = new fake_vector_store();
        $vectorstores = new vector_store_manager(overrides: ['qdrant' => $fakestore]);
        $indexer = new indexer(providers: $embeddings, vectorstores: $vectorstores);

        $doc = $DB->get_record('block_aiassistant_doc', ['id' => $doc->id], '*', MUST_EXIST);
        $indexer->process((int) $doc->currentversion);

        $index = $DB->get_record('block_aiassistant_kindex', ['knowledgebaseid' => $kbase->id, 'isactive' => 1], '*', MUST_EXIST);
        $this->assertSame('qdrant', $index->vectorbackend);
        $this->assertSame($qdrantconnectionid, (int) $index->vectorconnid);
        $this->assertSame('ready', $index->status);
        $this->assertTrue($fakestore->indexcreated);
        $this->assertNotEmpty($fakestore->vectors);
        // Nothing is written to the local vector table for an externally-backed index.
        $this->assertSame(0, $DB->count_records('block_aiassistant_vector', ['indexid' => $index->id]));

        $retriever = new retriever(providers: $embeddings, vectorstores: $vectorstores);
        $results = $retriever->search([(int) $kbase->id], $query, 5);

        $this->assertNotEmpty($results);
        $this->assertSame('biology.txt', $results[0]['document']);
    }

    /**
     * A knowledge index is not created with the Qdrant backend unless it is fully configured.
     */
    public function test_qdrant_backend_selected_without_a_ready_connection_fails_indexing(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $context = context_course::instance($course->id);
        $this->create_openai_connection();
        set_config('ragvectorbackend', 'qdrant', 'block_aiassistant');
        set_config('ragqdrantconnection', 0, 'block_aiassistant');

        $assistantid = (new \block_aiassistant\local\assistant\repository())->create($context, [
            'name' => 'Misconfigured Qdrant assistant',
            'description' => '',
            'enabled' => 1,
        ]);
        $assistant = $DB->get_record('block_aiassistant_asst', ['id' => $assistantid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['scopeid' => $assistant->configscopeid], '*', MUST_EXIST);
        $repository = new repository();
        $doc = $repository->upload_document(
            (int) $kbase->id,
            $context,
            $this->create_draft_file('notes.txt', 'Some content.'),
            (int) $USER->id
        );
        $doc = $DB->get_record('block_aiassistant_doc', ['id' => $doc->id], '*', MUST_EXIST);

        $indexer = new indexer(providers: new embedding_provider_manager([
            'openai' => new fake_embedding_provider(['Some content.' => [1.0]]),
        ]));
        $this->expectException(\moodle_exception::class);
        $indexer->process((int) $doc->currentversion);
    }

    /**
     * Create a filemanager draft area containing one plain-text file.
     * @param string $filename
     * @param string $content
     */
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

    /**
     * Create an enabled OpenAI connection for embedding tests.
     */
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

    /**
     * Create an enabled Qdrant connection for vector store backend tests.
     */
    private function create_qdrant_connection(): int {
        $connections = new \block_aiassistant\local\connection\repository();
        $connectionid = $connections->create([
            'name' => 'Knowledge test Qdrant',
            'providercode' => 'qdrant',
            'enabled' => 1,
            'endpoint' => 'https://qdrant.example',
            'organization' => '',
            'project' => '',
            'region' => '',
            'apikey' => '',
        ]);
        // Simulate a successful "test connection" without a real network call: only
        // an enabled connection with status 'ready' is offered as the active backend.
        global $DB;
        $DB->set_field('block_aiassistant_conn', 'status', 'ready', ['id' => $connectionid]);
        return $connectionid;
    }
}
