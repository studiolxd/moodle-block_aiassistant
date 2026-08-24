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

/**
 * Exact (brute-force) cosine-similarity search over the portable Moodle-backed
 * vector store. Safe for the modest knowledge base sizes expected in v1; a
 * future external vector backend can replace this without changing callers.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class retriever {
    /**
     * Create the retriever, optionally injecting its collaborators for tests.
     * @param ?connection_repository $connections
     * @param ?embedding_provider_manager $providers
     * @param ?vector_store_manager $vectorstores
     */
    public function __construct(
        /** @var ?connection_repository Connection repository. */
        private ?connection_repository $connections = null,
        /** @var ?embedding_provider_manager Embedding provider manager. */
        private ?embedding_provider_manager $providers = null,
        /** @var ?vector_store_manager Vector store manager. */
        private ?vector_store_manager $vectorstores = null
    ) {
        $this->connections = $connections ?? new connection_repository();
        $this->providers = $providers ?? new embedding_provider_manager();
        $this->vectorstores = $vectorstores ?? new vector_store_manager($this->connections);
    }

    /**
     * Search one or more knowledge bases and return the top-k most similar chunks.
     *
     * @param int[] $knowledgebaseids
     * @param string $query
     * @param int $topk
     * @return array<int, array{text: string, document: string, chunkno: int, similarity: float}>
     */
    public function search(array $knowledgebaseids, string $query, int $topk = 5): array {
        global $DB;

        $knowledgebaseids = array_values(array_unique(array_map('intval', $knowledgebaseids)));
        if (!$knowledgebaseids || trim($query) === '') {
            return [];
        }
        [$insql, $inparams] = $DB->get_in_or_equal($knowledgebaseids, SQL_PARAMS_NAMED);
        $indexes = $DB->get_records_select(
            'block_aiassistant_kindex',
            "knowledgebaseid $insql AND isactive = 1 AND status = 'ready'",
            $inparams
        );

        $scored = [];
        foreach ($indexes as $index) {
            foreach ($this->score_index($index, $query, $topk) as $chunkid => $similarity) {
                $scored[$chunkid] = $similarity;
            }
        }
        if (!$scored) {
            return [];
        }
        arsort($scored);
        $topchunkids = array_slice(array_keys($scored), 0, max(1, $topk));
        return $this->hydrate($topchunkids, $scored);
    }

    /**
     * Score one index's chunks by cosine similarity against the query, via its vector store.
     *
     * @param \stdClass $index
     * @param string $query
     * @param int $topk
     * @return array<int, float> chunkid => cosine similarity
     */
    private function score_index(\stdClass $index, string $query, int $topk): array {
        $connection = $this->connections->get((int) $index->embeddingconnid);
        $apikey = $this->connections->get_api_key($connection);
        $provider = $this->providers->get($connection->providercode);
        $embedded = $provider->embed($connection, $apikey, (string) $index->embeddingmodel, [$query]);
        $queryvector = $embedded['vectors'][0];
        $querynorm = sqrt(array_sum(array_map(static fn(float $v): float => $v * $v, $queryvector)));
        if ($querynorm <= 0.0) {
            return [];
        }

        // Never falls back to another backend on failure: a broken external
        // vector store must surface as a clean error, not silently-empty results.
        return $this->vectorstores->for_index($index)->search($index, $queryvector, $topk);
    }

    /**
     * Load chunk text/document metadata for the given chunk ids, attaching their scores.
     *
     * @param int[] $chunkids
     * @param array $scores (array<int, float>.)
     * @return array<int, array{text: string, document: string, chunkno: int, similarity: float}>
     */
    private function hydrate(array $chunkids, array $scores): array {
        global $DB;

        if (!$chunkids) {
            return [];
        }
        [$insql, $inparams] = $DB->get_in_or_equal($chunkids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.contenttext, c.chunkno, d.name AS documentname
               FROM {block_aiassistant_chunk} c
               JOIN {block_aiassistant_docver} v ON v.id = c.documentversionid
               JOIN {block_aiassistant_doc} d ON d.id = v.documentid
              WHERE c.id $insql",
            $inparams
        );
        $results = [];
        foreach ($chunkids as $chunkid) {
            $row = $rows[$chunkid] ?? null;
            if (!$row) {
                continue;
            }
            $results[] = [
                'text' => $row->contenttext,
                'document' => $row->documentname,
                'chunkno' => (int) $row->chunkno,
                'similarity' => round($scores[$chunkid], 4),
            ];
        }
        return $results;
    }
}
