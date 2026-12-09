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

use advanced_testcase;
use block_aiassistant\local\provider\remote_exception;
use core\http_client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\knowledge\qdrant_vector_store::class)]
/**
 * Contract fixtures for the Qdrant external vector store, without touching a real network.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\knowledge\qdrant_vector_store
 */
final class qdrant_vector_store_test extends advanced_testcase {
    public function test_create_index_creates_the_collection_when_missing(): void {
        $mock = new MockHandler([
            new Response(404), // GET /collections/{name} — does not exist yet.
            new Response(200), // PUT /collections/{name} — create.
        ]);
        $store = new qdrant_vector_store('https://qdrant.example', 'secret-key', 'aiassistant', new http_client(['mock' => $mock]));

        $store->create_index((object) ['id' => 7], 3);

        $this->assertSame(0, $mock->count());
        $create = $mock->getLastRequest();
        $this->assertSame('PUT', $create->getMethod());
        $this->assertStringContainsString('/collections/aiassistant_idx_7', (string) $create->getUri());
        $this->assertSame('secret-key', $create->getHeaderLine('api-key'));
        $payload = json_decode((string) $create->getBody(), true);
        $this->assertSame(3, $payload['vectors']['size']);
        $this->assertSame('Cosine', $payload['vectors']['distance']);
    }

    public function test_create_index_is_a_no_op_when_the_collection_already_exists(): void {
        $mock = new MockHandler([
            new Response(200, [], json_encode(['result' => ['status' => 'green']])),
        ]);
        $store = new qdrant_vector_store('https://qdrant.example', '', 'aiassistant', new http_client(['mock' => $mock]));

        $store->create_index((object) ['id' => 7], 3);

        $request = $mock->getLastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('', $request->getHeaderLine('api-key'));
    }

    public function test_upsert_sends_points_and_records_local_mapping_without_a_blob(): void {
        global $DB;

        $this->resetAfterTest();
        $mock = new MockHandler([new Response(200)]);
        $store = new qdrant_vector_store('https://qdrant.example', 'k', 'aiassistant', new http_client(['mock' => $mock]));
        $index = (object) ['id' => 1];

        $store->upsert($index, [101 => [0.1, 0.2], 102 => [0.3, 0.4]]);

        $request = $mock->getLastRequest();
        $this->assertSame('PUT', $request->getMethod());
        $this->assertStringContainsString('/collections/aiassistant_idx_1/points', (string) $request->getUri());
        $payload = json_decode((string) $request->getBody(), true);
        $this->assertCount(2, $payload['points']);
        $this->assertSame(101, $payload['points'][0]['id']);

        $row = $DB->get_record('block_aiassistant_vector', ['indexid' => 1, 'chunkid' => 101], '*', MUST_EXIST);
        $this->assertNull($row->vectorblob);
        $this->assertSame('101', $row->remoteid);
    }

    public function test_search_returns_chunkid_to_score_map(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'result' => [
                ['id' => 55, 'score' => 0.92],
                ['id' => 12, 'score' => 0.4],
            ],
        ]))]);
        $store = new qdrant_vector_store('https://qdrant.example', 'k', 'aiassistant', new http_client(['mock' => $mock]));

        $scores = $store->search((object) ['id' => 3], [0.1, 0.2, 0.3], 5);

        $this->assertSame(['55' => 0.92, '12' => 0.4], array_combine(array_map('strval', array_keys($scores)), $scores));
        $request = $mock->getLastRequest();
        $payload = json_decode((string) $request->getBody(), true);
        $this->assertSame(5, $payload['limit']);
        $this->assertStringContainsString('/points/search', (string) $request->getUri());
    }

    public function test_delete_removes_remote_points_and_local_rows(): void {
        global $DB;

        $this->resetAfterTest();
        $DB->insert_record('block_aiassistant_vector', (object) [
            'indexid' => 9,
            'chunkid' => 200,
            'vectorformat' => 'qdrant',
            'vectorblob' => null,
            'normvalue' => null,
            'remoteid' => '200',
            'timecreated' => time(),
        ]);
        $mock = new MockHandler([new Response(200)]);
        $store = new qdrant_vector_store('https://qdrant.example', 'k', 'aiassistant', new http_client(['mock' => $mock]));

        $store->delete((object) ['id' => 9], [200]);

        $this->assertFalse($DB->record_exists('block_aiassistant_vector', ['indexid' => 9, 'chunkid' => 200]));
        $request = $mock->getLastRequest();
        $this->assertStringContainsString('/points/delete', (string) $request->getUri());
    }

    public function test_drop_index_deletes_collection_and_local_rows(): void {
        global $DB;

        $this->resetAfterTest();
        $DB->insert_record('block_aiassistant_vector', (object) [
            'indexid' => 4,
            'chunkid' => 1,
            'vectorformat' => 'qdrant',
            'vectorblob' => null,
            'normvalue' => null,
            'remoteid' => '1',
            'timecreated' => time(),
        ]);
        $mock = new MockHandler([
            new Response(200, [], json_encode(['result' => ['status' => 'green']])),
            new Response(200),
        ]);
        $store = new qdrant_vector_store('https://qdrant.example', 'k', 'aiassistant', new http_client(['mock' => $mock]));

        $store->drop_index((object) ['id' => 4]);

        $this->assertFalse($DB->record_exists('block_aiassistant_vector', ['indexid' => 4]));
        $this->assertSame('DELETE', $mock->getLastRequest()->getMethod());
    }

    public function test_a_failed_request_never_falls_back_silently_and_raises_a_sanitised_error(): void {
        $mock = new MockHandler([new Response(500, [], 'internal error with sensitive stack trace')]);
        $store = new qdrant_vector_store('https://qdrant.example', 'secret-key', 'aiassistant', new http_client(['mock' => $mock]));

        try {
            $store->search((object) ['id' => 1], [0.1], 3);
            $this->fail('Expected a remote_exception.');
        } catch (remote_exception $exception) {
            $this->assertSame('http_500', $exception->errorcategory);
            $this->assertStringNotContainsString('secret-key', $exception->getMessage());
        }
    }

    public function test_health_check_reports_availability(): void {
        $mock = new MockHandler([new Response(200, [], json_encode(['result' => []]))]);
        $store = new qdrant_vector_store('https://qdrant.example', 'k', 'aiassistant', new http_client(['mock' => $mock]));
        $this->assertTrue($store->health_check((object) ['id' => 1]));

        $mockdown = new MockHandler([new Response(503)]);
        $storedown = new qdrant_vector_store('https://qdrant.example', 'k', 'aiassistant', new http_client(['mock' => $mockdown]));
        $this->assertFalse($storedown->health_check((object) ['id' => 1]));
    }
}
