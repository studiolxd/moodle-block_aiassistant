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

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\openai_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\anthropic_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\gemini_adapter::class)]
/**
 * Provider catalogue normalisation tests.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \block_aiassistant\local\provider\openai_adapter
 * @covers \block_aiassistant\local\provider\anthropic_adapter
 * @covers \block_aiassistant\local\provider\gemini_adapter
 */
final class adapters_test extends advanced_testcase {
    public function test_openai_models_and_connection_headers_are_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'data' => [
                [
                    'id' => 'gpt-test',
                    'created' => 123,
                    'owned_by' => 'openai',
                ],
                ['id' => 'text-embedding-3-large'],
                ['id' => 'gpt-image-1'],
                ['id' => 'gpt-4o-realtime-preview'],
                ['id' => 'o3-test'],
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_adapter(new http_client(['mock' => $mock]));
        $models = $adapter->list_models((object) [
            'nonsecretjson' => json_encode([
                'organization' => 'org-test',
                'project' => 'proj-test',
            ], JSON_THROW_ON_ERROR),
        ], 'secret-test');

        $this->assertSame('gpt-test', $models[0]->modelcode);
        $this->assertCount(2, $models);
        $this->assertSame('o3-test', $models[1]->modelcode);
        $this->assertSame('Bearer secret-test', $mock->getLastRequest()->getHeaderLine('Authorization'));
        $this->assertSame('org-test', $mock->getLastRequest()->getHeaderLine('OpenAI-Organization'));
        $this->assertSame('proj-test', $mock->getLastRequest()->getHeaderLine('OpenAI-Project'));
    }

    public function test_anthropic_capabilities_and_limits_are_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'data' => [[
                'id' => 'claude-test',
                'display_name' => 'Claude Test',
                'max_input_tokens' => 200000,
                'max_tokens' => 64000,
                'capabilities' => ['citations' => ['supported' => true]],
            ]],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new anthropic_adapter(new http_client(['mock' => $mock]));
        $models = $adapter->list_models((object) [], 'secret-test');

        $this->assertSame('Claude Test', $models[0]->displayname);
        $this->assertTrue($models[0]->capabilities['chat']['available']);
        $this->assertSame(64000, $models[0]->metadata['max_output_tokens']);
        $this->assertSame('2023-06-01', $mock->getLastRequest()->getHeaderLine('anthropic-version'));
    }

    public function test_gemini_excludes_non_chat_models(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'models' => [
                [
                    'name' => 'models/gemini-test',
                    'displayName' => 'Gemini Test',
                    'supportedGenerationMethods' => ['generateContent'],
                    'inputTokenLimit' => 1000,
                    'outputTokenLimit' => 200,
                    'thinking' => true,
                ],
                [
                    'name' => 'models/embedding-test',
                    'supportedGenerationMethods' => ['embedContent'],
                ],
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new gemini_adapter(new http_client(['mock' => $mock]));
        $models = $adapter->list_models((object) [], 'secret-test');

        $this->assertCount(1, $models);
        $this->assertSame('gemini-test', $models[0]->modelcode);
        $this->assertTrue($models[0]->capabilities['thinking']['available']);
        $this->assertSame('secret-test', $mock->getLastRequest()->getHeaderLine('x-goog-api-key'));
        $this->assertStringNotContainsString('secret-test', (string) $mock->getLastRequest()->getUri());
    }

    public function test_remote_errors_are_sanitised(): void {
        $mock = new MockHandler([new Response(401, [], '{"error":"must not be persisted"}')]);
        $adapter = new openai_adapter(new http_client(['mock' => $mock]));
        $result = $adapter->health_check((object) ['nonsecretjson' => '{}'], 'secret-test');

        $this->assertFalse($result->available);
        $this->assertSame('http_401', $result->errorcode);
    }
}
