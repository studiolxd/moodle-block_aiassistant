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

namespace block_aiassistant\local\provider;

use advanced_testcase;
use core\http_client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\qdrant_adapter::class)]
/**
 * Qdrant connectivity check contract fixtures.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\provider\qdrant_adapter
 */
final class qdrant_adapter_test extends advanced_testcase {
    public function test_health_check_succeeds_when_the_endpoint_responds(): void {
        $this->resetAfterTest();
        set_config('requesttimeout', 30, 'block_aiassistant');
        $mock = new MockHandler([new Response(200, [], json_encode(['result' => ['collections' => []]]))]);
        $adapter = new qdrant_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->health_check(
            (object) ['nonsecretjson' => json_encode(['endpoint' => 'https://qdrant.example'])],
            'secret-key'
        );

        $this->assertTrue($result->available);
        $this->assertNotEmpty($result->models);
        $request = $mock->getLastRequest();
        $this->assertSame('secret-key', $request->getHeaderLine('api-key'));
        $this->assertStringContainsString('/collections', (string) $request->getUri());
    }

    public function test_health_check_works_without_an_api_key(): void {
        $this->resetAfterTest();
        set_config('requesttimeout', 30, 'block_aiassistant');
        $mock = new MockHandler([new Response(200, [], json_encode(['result' => []]))]);
        $adapter = new qdrant_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->health_check(
            (object) ['nonsecretjson' => json_encode(['endpoint' => 'https://qdrant.example'])],
            ''
        );

        $this->assertTrue($result->available);
        $this->assertFalse($mock->getLastRequest()->hasHeader('api-key'));
    }

    public function test_health_check_fails_cleanly_on_a_missing_endpoint(): void {
        $adapter = new qdrant_adapter();
        $result = $adapter->health_check((object) ['nonsecretjson' => '{}'], '');
        $this->assertFalse($result->available);
        $this->assertSame('missing_endpoint', $result->errorcode);
    }

    public function test_health_check_fails_cleanly_on_an_http_error(): void {
        $this->resetAfterTest();
        set_config('requesttimeout', 30, 'block_aiassistant');
        $mock = new MockHandler([new Response(401)]);
        $adapter = new qdrant_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->health_check(
            (object) ['nonsecretjson' => json_encode(['endpoint' => 'https://qdrant.example'])],
            'bad-key'
        );

        $this->assertFalse($result->available);
        $this->assertSame('http_401', $result->errorcode);
    }
}
