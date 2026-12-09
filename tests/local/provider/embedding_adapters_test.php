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

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\openai_embedding_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\gemini_embedding_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\voyage_embedding_adapter::class)]
/**
 * Contract fixtures for provider-neutral embedding adapters.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\provider\openai_embedding_adapter
 * @covers \block_aiassistant\local\provider\gemini_embedding_adapter
 * @covers \block_aiassistant\local\provider\voyage_embedding_adapter
 */
final class embedding_adapters_test extends advanced_testcase {
    public function test_openai_embeddings_are_normalised_and_reordered(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'data' => [
                ['index' => 1, 'embedding' => [0.4, 0.5]],
                ['index' => 0, 'embedding' => [0.1, 0.2]],
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_embedding_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->embed(
            (object) ['nonsecretjson' => '{"organization":"org_test"}'],
            'secret-test',
            'text-embedding-test',
            ['first', 'second']
        );
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame(2, $result['dimension']);
        $this->assertSame([0.1, 0.2], $result['vectors'][0]);
        $this->assertSame([0.4, 0.5], $result['vectors'][1]);
        $this->assertSame(['first', 'second'], $payload['input']);
        $this->assertSame('org_test', $mock->getLastRequest()->getHeaderLine('OpenAI-Organization'));
    }

    public function test_voyage_embeddings_are_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'data' => [
                ['index' => 0, 'embedding' => [0.1, 0.2, 0.3]],
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new voyage_embedding_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->embed((object) [], 'secret-test', 'voyage-test', ['only text']);

        $this->assertSame(3, $result['dimension']);
        $this->assertSame([0.1, 0.2, 0.3], $result['vectors'][0]);
        $this->assertSame('secret-test', trim(
            str_replace('Bearer', '', $mock->getLastRequest()->getHeaderLine('Authorization'))
        ));
    }

    public function test_gemini_embeddings_are_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'embeddings' => [
                ['values' => [0.1, 0.2]],
                ['values' => [0.3, 0.4]],
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new gemini_embedding_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->embed((object) [], 'secret-test', 'gemini-embed-test', ['a', 'b']);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame(2, $result['dimension']);
        $this->assertCount(2, $result['vectors']);
        $this->assertSame('models/gemini-embed-test', $payload['requests'][0]['model']);
        $this->assertSame('secret-test', $mock->getLastRequest()->getHeaderLine('x-goog-api-key'));
    }

    public function test_mismatched_result_count_is_rejected(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'data' => [['index' => 0, 'embedding' => [0.1]]],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_embedding_adapter(new http_client(['mock' => $mock]));

        $this->expectException(remote_exception::class);
        $adapter->embed((object) ['nonsecretjson' => '{}'], 'secret-test', 'model', ['one', 'two']);
    }

    public function test_embedding_manager_exposes_all_providers(): void {
        $manager = new embedding_provider_manager();

        $this->assertInstanceOf(openai_embedding_adapter::class, $manager->get('openai'));
        $this->assertInstanceOf(gemini_embedding_adapter::class, $manager->get('gemini'));
        $this->assertInstanceOf(voyage_embedding_adapter::class, $manager->get('voyage'));
        $this->expectException(remote_exception::class);
        $manager->get('anthropic');
    }
}
