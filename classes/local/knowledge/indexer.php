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

namespace block_aiassistant\local\knowledge;

use block_aiassistant\local\connection\repository as connection_repository;
use block_aiassistant\local\provider\embedding_provider_manager;
use context;
use moodle_exception;
use stdClass;

/**
 * Extracts, chunks, embeds, and indexes one document version.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class indexer {
    /** @var array<string, string> Default embedding model per provider, when none is configured. */
    private const DEFAULT_MODELS = [
        'openai' => 'text-embedding-3-small',
        'gemini' => 'text-embedding-004',
        'voyage' => 'voyage-3',
    ];

    /**
     * Batch size kept well under provider request limits.
     */
    private const EMBED_BATCH_SIZE = 32;

    /**
     * Create the indexer, optionally injecting its collaborators for tests.
     * @param ?connection_repository $connections
     * @param ?embedding_provider_manager $providers
     * @param ?chunker $chunker
     * @param ?extractor $extractor
     * @param ?vector_store_manager $vectorstores
     */
    public function __construct(
        /** @var ?connection_repository Connection repository. */
        private ?connection_repository $connections = null,
        /** @var ?embedding_provider_manager Embedding provider manager. */
        private ?embedding_provider_manager $providers = null,
        /** @var ?chunker Document chunker. */
        private ?chunker $chunker = null,
        /** @var ?extractor Document text extractor. */
        private ?extractor $extractor = null,
        /** @var ?vector_store_manager Vector store manager. */
        private ?vector_store_manager $vectorstores = null
    ) {
        $this->connections = $connections ?? new connection_repository();
        $this->providers = $providers ?? new embedding_provider_manager();
        $this->chunker = $chunker ?? new chunker();
        $this->extractor = $extractor ?? new extractor();
        $this->vectorstores = $vectorstores ?? new vector_store_manager($this->connections);
    }

    /**
     * Process one pending or failed document version end to end.
     *
     * @param int $documentversionid
     */
    public function process(int $documentversionid): void {
        global $DB;

        $docver = $DB->get_record('block_aiassistant_docver', ['id' => $documentversionid], '*', MUST_EXIST);
        $doc = $DB->get_record('block_aiassistant_doc', ['id' => $docver->documentid], '*', MUST_EXIST);
        $kbase = $DB->get_record('block_aiassistant_kbase', ['id' => $doc->knowledgebaseid], '*', MUST_EXIST);
        $context = $this->resolve_owner_context($kbase);

        $DB->update_record('block_aiassistant_docver', (object) ['id' => $docver->id, 'status' => 'processing']);
        try {
            $file = $this->get_stored_file($context, (int) $docver->id);
            $text = $this->extractor->extract($file);
            $chunktexts = $this->chunker->chunk($text);
            if (!$chunktexts) {
                throw new moodle_exception('error:documentextractedempty', 'block_aiassistant');
            }
            $chunkids = $this->store_chunks((int) $docver->id, $chunktexts);
            $index = $this->get_or_create_active_index($kbase, $context);
            $this->embed_and_store_vectors($index, $chunkids, $chunktexts);
            if ($index->status !== 'ready') {
                $DB->update_record('block_aiassistant_kindex', (object) [
                    'id' => $index->id,
                    'status' => 'ready',
                    'timeready' => time(),
                ]);
            }

            $now = time();
            $DB->update_record('block_aiassistant_docver', (object) [
                'id' => $docver->id,
                'status' => 'ready',
                'charcount' => mb_strlen($text),
                'extractorversion' => '1',
                'errorcode' => null,
                'errormessage' => null,
                'timeprocessed' => $now,
            ]);
            $DB->update_record('block_aiassistant_doc', (object) [
                'id' => $doc->id,
                'status' => 'ready',
                'timemodified' => $now,
            ]);
        } catch (\Throwable $exception) {
            $DB->update_record('block_aiassistant_docver', (object) [
                'id' => $docver->id,
                'status' => 'failed',
                'errorcode' => 'processing_failed',
                'errormessage' => $exception->getMessage(),
                'timeprocessed' => time(),
            ]);
            $DB->update_record('block_aiassistant_doc', (object) [
                'id' => $doc->id,
                'status' => 'failed',
                'timemodified' => time(),
            ]);
            throw $exception;
        }
    }

    /**
     * Replace a document version's stored chunks with the given texts.
     *
     * @param int $documentversionid
     * @param array $chunktexts
     * @return int[] Chunk ids, in order.
     */
    private function store_chunks(int $documentversionid, array $chunktexts): array {
        global $DB;

        $DB->delete_records('block_aiassistant_chunk', ['documentversionid' => $documentversionid]);
        $chunkids = [];
        $now = time();
        foreach ($chunktexts as $index => $text) {
            $chunkids[] = (int) $DB->insert_record('block_aiassistant_chunk', (object) [
                'documentversionid' => $documentversionid,
                'chunkno' => $index,
                'contenttext' => $text,
                'contenthash' => hash('sha256', $text),
                'tokenestimate' => $this->chunker->estimate_tokens($text),
                'locatorjson' => json_encode(['chunkno' => $index], JSON_THROW_ON_ERROR),
                'timecreated' => $now,
            ]);
        }
        return $chunkids;
    }

    /**
     * Embed the given chunks in batches and store their vectors in the index's backend.
     *
     * @param stdClass $index
     * @param int[] $chunkids
     * @param string[] $chunktexts
     */
    private function embed_and_store_vectors(stdClass $index, array $chunkids, array $chunktexts): void {
        global $DB;

        $connection = $this->connections->get((int) $index->embeddingconnid);
        $apikey = $this->connections->get_api_key($connection);
        $provider = $this->providers->get($connection->providercode);
        $store = $this->vectorstores->for_index($index);
        $dimension = $index->dimension ? (int) $index->dimension : null;
        $collectionready = $dimension !== null;

        foreach (array_chunk($chunkids, self::EMBED_BATCH_SIZE, true) as $batch) {
            $texts = array_map(static fn(int $position): string => $chunktexts[$position], array_keys($batch));
            $result = $provider->embed($connection, $apikey, (string) $index->embeddingmodel, $texts);
            $dimension ??= $result['dimension'];
            if ($result['dimension'] !== $dimension) {
                throw new moodle_exception('error:embeddingdimensionmismatch', 'block_aiassistant');
            }
            if (!$collectionready) {
                $store->create_index($index, $dimension);
                $collectionready = true;
            }
            $vectorsbychunkid = [];
            foreach (array_values($batch) as $offset => $chunkid) {
                $vectorsbychunkid[$chunkid] = $result['vectors'][$offset];
            }
            $store->upsert($index, $vectorsbychunkid);
        }
        if ($dimension !== null && (int) $index->dimension !== $dimension) {
            $DB->update_record('block_aiassistant_kindex', (object) ['id' => $index->id, 'dimension' => $dimension]);
        }
    }

    /**
     * Return the knowledge base's active index, creating a "portable RAG in Moodle" one if none exists.
     *
     * @param stdClass $kbase
     * @param context $context
     */
    private function get_or_create_active_index(stdClass $kbase, context $context): stdClass {
        global $DB;

        $index = $DB->get_record('block_aiassistant_kindex', [
            'knowledgebaseid' => $kbase->id,
            'isactive' => 1,
        ]);
        if ($index) {
            return $index;
        }
        [$providercode, $connection] = $this->pick_embedding_connection($context);
        $model = self::DEFAULT_MODELS[$providercode] ?? '';
        [$vectorbackend, $vectorconnid] = $this->pick_vector_backend();
        $nextgeneration = 1 + (int) $DB->get_field_sql(
            'SELECT COALESCE(MAX(generation), 0) FROM {block_aiassistant_kindex} WHERE knowledgebaseid = :id',
            ['id' => $kbase->id]
        );
        $now = time();
        $indexid = (int) $DB->insert_record('block_aiassistant_kindex', (object) [
            'knowledgebaseid' => $kbase->id,
            'generation' => $nextgeneration,
            'enginecode' => 'portable',
            'embeddingconnid' => $connection->id,
            'embeddingmodel' => $model,
            'vectorbackend' => $vectorbackend,
            'vectorconnid' => $vectorconnid,
            'dimension' => null,
            'configjson' => json_encode(['provider' => $providercode], JSON_THROW_ON_ERROR),
            'status' => 'building',
            'isactive' => 1,
            'errorcode' => null,
            'errormessage' => null,
            'timecreated' => $now,
            'timeready' => null,
        ]);
        return $DB->get_record('block_aiassistant_kindex', ['id' => $indexid], '*', MUST_EXIST);
    }

    /**
     * Choose the active RAG vector storage backend. Qdrant is only chosen when
     * explicitly selected as the global backend and its connection is enabled and
     * has passed a successful connection test — otherwise this fails loudly
     * (the plan explicitly forbids a silent fallback to the Moodle backend once
     * Qdrant has been selected) rather than silently indexing into Moodle.
     *
     * @return array{0: string, 1: ?int}
     */
    private function pick_vector_backend(): array {
        global $DB;

        $backend = (string) get_config('block_aiassistant', 'ragvectorbackend');
        if ($backend !== 'qdrant') {
            return ['moodle', null];
        }
        $connectionid = (int) get_config('block_aiassistant', 'ragqdrantconnection');
        if (!$connectionid) {
            throw new moodle_exception('error:qdrantbackendnotconfigured', 'block_aiassistant');
        }
        $connection = $DB->get_record('block_aiassistant_conn', ['id' => $connectionid]);
        if (!$connection || !$connection->enabled || $connection->status !== 'ready') {
            throw new moodle_exception('error:qdrantbackendnotconfigured', 'block_aiassistant');
        }
        return ['qdrant', $connectionid];
    }

    /**
     * Pick the first enabled embedding connection available to this context, by provider priority.
     *
     * @param context $context
     * @return array{0: string, 1: stdClass}
     */
    private function pick_embedding_connection(context $context): array {
        global $DB;

        foreach (['openai', 'gemini', 'voyage'] as $providercode) {
            $connection = $DB->get_records('block_aiassistant_conn', [
                'providercode' => $providercode,
                'enabled' => 1,
            ], 'id ASC', '*', 0, 1);
            if ($connection) {
                return [$providercode, reset($connection)];
            }
        }
        throw new moodle_exception('error:noembeddingconnection', 'block_aiassistant');
    }

    /**
     * Resolve the Moodle context that owns a knowledge base, by its scope kind.
     * @param stdClass $kbase
     */
    private function resolve_owner_context(stdClass $kbase): context {
        global $DB;

        if ($kbase->kind === 'global') {
            return \context_system::instance();
        }
        $assistant = $DB->get_record('block_aiassistant_asst', ['configscopeid' => $kbase->scopeid]);
        if ($assistant) {
            return context::instance_by_id((int) $assistant->contextid, MUST_EXIST);
        }
        $placement = $DB->get_record('block_aiassistant_place', ['configscopeid' => $kbase->scopeid], '*', MUST_EXIST);
        return context::instance_by_id((int) $placement->contextid, MUST_EXIST);
    }

    /**
     * Fetch the single uploaded file for a document version.
     * @param context $context
     * @param int $documentversionid
     */
    private function get_stored_file(context $context, int $documentversionid): \stored_file {
        $fs = get_file_storage();
        $files = array_values(array_filter(
            $fs->get_area_files(
                $context->id,
                repository::FILE_COMPONENT,
                repository::FILE_AREA,
                $documentversionid,
                'id',
                false
            ),
            static fn(\stored_file $file): bool => !$file->is_directory()
        ));
        if (!$files) {
            throw new moodle_exception('error:documentfilemissing', 'block_aiassistant');
        }
        return $files[0];
    }
}
