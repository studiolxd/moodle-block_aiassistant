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

use block_aiassistant\local\contract\vector_store_interface;
use block_aiassistant\local\provider\remote_exception;
use core\http_client;
use GuzzleHttp\Exception\GuzzleException;
use stdClass;

/**
 * Optional external vector backend backed by a Qdrant REST endpoint.
 *
 * One Qdrant collection per Moodle index, named deterministically from the
 * configured prefix and the index id, so tenant isolation never depends on a
 * caller-supplied filter. Never falls back silently to another backend: any
 * transport or HTTP failure surfaces as a {@see remote_exception}.
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class qdrant_vector_store implements vector_store_interface {
    /**
     * Create the Qdrant vector store backend for one collection prefix.
     * @param string $endpoint
     * @param string $apikey
     * @param string $collectionprefix
     * @param ?http_client $client
     */
    public function __construct(
        /** @var string Qdrant HTTPS endpoint, without a trailing slash. */
        private string $endpoint,
        /** @var string Qdrant API key, empty for a self-hosted instance without auth. */
        private string $apikey,
        /** @var string Prefix used to name this backend's Qdrant collections. */
        private string $collectionprefix,
        /** @var ?http_client Injected HTTP client, or null to create the default one. */
        private ?http_client $client = null
    ) {
        $this->endpoint = rtrim($endpoint, '/');
        $this->client = $client ?? new http_client();
    }

    /**
     * Create this index's dedicated Qdrant collection, sized for the given vector dimension.
     * @param stdClass $index
     * @param int $dimension
     */
    public function create_index(stdClass $index, int $dimension): void {
        $name = $this->collection_name($index);
        if ($this->collection_exists($name)) {
            return;
        }
        $this->request('PUT', "/collections/{$name}", [
            'vectors' => ['size' => $dimension, 'distance' => 'Cosine'],
        ]);
    }

    /**
     * Upsert chunk vectors into this index's Qdrant collection, keyed by chunk id.
     * @param stdClass $index
     * @param array $vectorsbychunkid
     */
    public function upsert(stdClass $index, array $vectorsbychunkid): void {
        global $DB;

        if (!$vectorsbychunkid) {
            return;
        }
        $name = $this->collection_name($index);
        $points = [];
        foreach ($vectorsbychunkid as $chunkid => $vector) {
            $points[] = ['id' => (int) $chunkid, 'vector' => array_values($vector)];
        }
        $this->request('PUT', "/collections/{$name}/points", ['points' => $points]);

        $now = time();
        foreach ($vectorsbychunkid as $chunkid => $vector) {
            $DB->delete_records('block_aiassistant_vector', ['indexid' => $index->id, 'chunkid' => $chunkid]);
            $DB->insert_record('block_aiassistant_vector', (object) [
                'indexid' => $index->id,
                'chunkid' => $chunkid,
                'vectorformat' => 'qdrant',
                'vectorblob' => null,
                'normvalue' => null,
                'remoteid' => (string) $chunkid,
                'timecreated' => $now,
            ]);
        }
    }

    /**
     * Delete the given chunks' points from this index's Qdrant collection.
     * @param stdClass $index
     * @param array $chunkids
     */
    public function delete(stdClass $index, array $chunkids): void {
        global $DB;

        if (!$chunkids) {
            return;
        }
        $name = $this->collection_name($index);
        $this->request('POST', "/collections/{$name}/points/delete", [
            'points' => array_map('intval', $chunkids),
        ]);
        [$insql, $inparams] = $DB->get_in_or_equal($chunkids, SQL_PARAMS_NAMED);
        $inparams['indexid'] = $index->id;
        $DB->delete_records_select('block_aiassistant_vector', "indexid = :indexid AND chunkid $insql", $inparams);
    }

    /**
     * Search this index's Qdrant collection for the nearest chunks to the query vector.
     * @param stdClass $index
     * @param array $queryvector
     * @param int $topk
     */
    public function search(stdClass $index, array $queryvector, int $topk): array {
        $name = $this->collection_name($index);
        $response = $this->request('POST', "/collections/{$name}/points/search", [
            'vector' => array_values($queryvector),
            'limit' => max(1, $topk),
            'with_payload' => false,
        ]);
        $results = [];
        foreach ((array) ($response['result'] ?? []) as $point) {
            if (!isset($point['id'], $point['score'])) {
                continue;
            }
            $results[(int) $point['id']] = (float) $point['score'];
        }
        return $results;
    }

    /**
     * Delete this index's entire Qdrant collection, if it exists.
     * @param stdClass $index
     */
    public function drop_index(stdClass $index): void {
        global $DB;

        $name = $this->collection_name($index);
        if ($this->collection_exists($name)) {
            $this->request('DELETE', "/collections/{$name}");
        }
        $DB->delete_records('block_aiassistant_vector', ['indexid' => $index->id]);
    }

    /**
     * Check whether the connection is reachable and its credentials are valid.
     * @param stdClass $index
     */
    public function health_check(stdClass $index): bool {
        try {
            $this->request('GET', '/collections');
            return true;
        } catch (remote_exception $exception) {
            return false;
        }
    }

    /**
     * Derive this index's deterministic, tenant-isolated Qdrant collection name.
     * @param stdClass $index
     */
    private function collection_name(stdClass $index): string {
        return $this->collectionprefix . '_idx_' . (int) $index->id;
    }

    /**
     * Whether the named Qdrant collection already exists.
     * @param string $name
     */
    private function collection_exists(string $name): bool {
        try {
            $this->request('GET', "/collections/{$name}");
            return true;
        } catch (remote_exception $exception) {
            if ($exception->errorcategory === 'http_404') {
                return false;
            }
            throw $exception;
        }
    }

    /**
     * Send one authenticated JSON request to the Qdrant REST API and decode its response.
     *
     * @param string $method
     * @param string $path
     * @param ?array $payload (array<string, mixed>|null.)
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array {
        $timeout = (int) get_config('block_aiassistant', 'requesttimeout');
        $timeout = max(5, $timeout > 0 ? $timeout : 30);
        $headers = ['Content-Type' => 'application/json'];
        if ($this->apikey !== '') {
            $headers['api-key'] = $this->apikey;
        }
        $options = [
            'headers' => $headers,
            'connect_timeout' => min(10, $timeout),
            'timeout' => $timeout,
            'http_errors' => false,
            'allow_redirects' => false,
        ];
        if ($payload !== null) {
            $options['json'] = $payload;
        }
        try {
            $response = $this->client->request($method, $this->endpoint . $path, $options);
        } catch (GuzzleException $exception) {
            throw new remote_exception('transport');
        }
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new remote_exception('http_' . $status);
        }
        $body = (string) $response->getBody();
        if ($body === '') {
            return [];
        }
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new remote_exception('invalid_response');
        }
        return is_array($decoded) ? $decoded : [];
    }
}
