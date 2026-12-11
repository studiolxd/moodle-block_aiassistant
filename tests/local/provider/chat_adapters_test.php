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
use block_aiassistant\local\chat\chat_message;
use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\chat_tool;
use block_aiassistant\local\chat\chat_tool_call;
use block_aiassistant\local\chat\null_cancellation;
use block_aiassistant\local\chat\cancelled_exception;
use block_aiassistant\local\contract\cancellation_interface;
use core\http_client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\openai_chat_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\anthropic_chat_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_aiassistant\local\provider\gemini_chat_adapter::class)]
/**
 * Contract fixtures for provider-neutral generation adapters.
 * @covers \block_aiassistant\local\provider\openai_chat_adapter
 * @covers \block_aiassistant\local\provider\anthropic_chat_adapter
 * @covers \block_aiassistant\local\provider\gemini_chat_adapter
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chat_adapters_test extends advanced_testcase {
    public function test_openai_responses_are_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'resp_test',
            'model' => 'gpt-test',
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [['type' => 'output_text', 'text' => 'Hello from OpenAI']],
            ]],
            'usage' => [
                'input_tokens' => 12,
                'output_tokens' => 7,
                'input_tokens_details' => ['cached_tokens' => 3],
                'output_tokens_details' => ['reasoning_tokens' => 2],
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));
        $result = $adapter->create_response(
            (object) ['nonsecretjson' => '{"project":"proj_test"}'],
            'secret-test',
            $this->request('gpt-test')
        );
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('Hello from OpenAI', $result->text);
        $this->assertSame(12, $result->usage->inputtokens);
        $this->assertSame(3, $result->usage->cachedtokens);
        $this->assertFalse($payload['store']);
        $this->assertSame('Course instructions', $payload['instructions']);
        $this->assertSame('message', $payload['input'][0]['type']);
        $this->assertSame('user', $payload['input'][0]['role']);
        $this->assertSame('Hello', $payload['input'][0]['content']);
        $this->assertSame('assistant', $payload['input'][1]['role']);
        $this->assertSame('Hi', $payload['input'][1]['content']);
        $this->assertSame('user', $payload['input'][2]['role']);
        $this->assertSame('Help me', $payload['input'][2]['content']);
        $this->assertSame('proj_test', $mock->getLastRequest()->getHeaderLine('OpenAI-Project'));
    }

    public function test_anthropic_messages_are_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'msg_test',
            'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => 'Hello from Claude']],
            'stop_reason' => 'end_turn',
            'usage' => [
                'input_tokens' => 10,
                'cache_creation_input_tokens' => 2,
                'cache_read_input_tokens' => 4,
                'output_tokens' => 6,
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new anthropic_chat_adapter(new http_client(['mock' => $mock]));
        $result = $adapter->create_response((object) [], 'secret-test', $this->request('claude-test'));
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('Hello from Claude', $result->text);
        $this->assertSame('stop', $result->finishreason);
        $this->assertSame(16, $result->usage->inputtokens);
        $this->assertSame(4, $result->usage->cachedtokens);
        $this->assertSame('Course instructions', $payload['system']);
        $this->assertSame(512, $payload['max_tokens']);
    }

    public function test_anthropic_buffered_request_offers_tools_and_merges_tool_results(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'msg_tool',
            'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => 'You are 42% done.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new anthropic_chat_adapter(new http_client(['mock' => $mock]));

        $request = new chat_request('claude-test', [
            new chat_message('user', 'How am I doing?'),
            new chat_message('assistant', '', [
                new chat_tool_call('call_1', 'course_progress', []),
                new chat_tool_call('call_2', 'course_grades', []),
            ]),
            new chat_message('tool', json_encode(['progresspercent' => 42]), [], 'call_1'),
            new chat_message('tool', json_encode(['grades' => []]), [], 'call_2'),
        ], '', null, [], [
            new chat_tool('course_progress', 'Get the user progress.', ['type' => 'object', 'properties' => []]),
        ]);
        $adapter->create_response((object) [], 'secret-test', $request);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('course_progress', $payload['tools'][0]['name']);
        $this->assertArrayHasKey('input_schema', $payload['tools'][0]);
        $this->assertCount(3, $payload['messages']);
        $this->assertSame('tool_use', $payload['messages'][1]['content'][0]['type']);
        $this->assertCount(2, $payload['messages'][1]['content']);
        $this->assertSame('tool_result', $payload['messages'][2]['content'][0]['type']);
        $this->assertSame('call_1', $payload['messages'][2]['content'][0]['tool_use_id']);
        $this->assertCount(2, $payload['messages'][2]['content']);
    }

    public function test_anthropic_buffered_response_parses_a_requested_tool_call(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'msg_tool_call',
            'model' => 'claude-test',
            'content' => [[
                'type' => 'tool_use',
                'id' => 'call_42',
                'name' => 'course_progress',
                'input' => ['foo' => 'bar'],
            ]],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 0],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new anthropic_chat_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->create_response((object) [], 'secret-test', $this->request('claude-test'));

        $this->assertSame('tool_call', $result->finishreason);
        $this->assertCount(1, $result->toolcalls);
        $this->assertSame('call_42', $result->toolcalls[0]->id);
        $this->assertSame(['foo' => 'bar'], $result->toolcalls[0]->arguments);
    }

    public function test_anthropic_stream_yields_a_tool_call_request_instead_of_completion(): void {
        $body = $this->sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_stream_tool', 'usage' => []]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => [
                'type' => 'tool_use', 'id' => 'call_stream_1', 'name' => 'course_progress',
            ]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => [
                'type' => 'input_json_delta', 'partial_json' => '{}',
            ]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'usage' => ['output_tokens' => 3]],
            ['type' => 'message_stop'],
        ]);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $adapter = new anthropic_chat_adapter(new http_client(['mock' => $mock]));

        $events = iterator_to_array($adapter->stream_response(
            (object) [],
            'secret-test',
            $this->request('claude-test'),
            new null_cancellation()
        ));

        $this->assertSame(
            ['response.started', 'usage.updated', 'tool_call.requested'],
            array_map(static fn($event): string => $event->type, $events)
        );
        $this->assertSame('call_stream_1', $events[2]->payload['toolcalls'][0]['id']);
        $this->assertSame('course_progress', $events[2]->payload['toolcalls'][0]['name']);
    }

    public function test_gemini_content_is_normalised(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'responseId' => 'gemini_test',
            'modelVersion' => 'gemini-test-001',
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [
                    ['text' => 'hidden thought', 'thought' => true],
                    ['text' => 'Hello from Gemini'],
                ]],
            ]],
            'usageMetadata' => [
                'promptTokenCount' => 9,
                'candidatesTokenCount' => 5,
                'thoughtsTokenCount' => 2,
                'cachedContentTokenCount' => 3,
            ],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new gemini_chat_adapter(new http_client(['mock' => $mock]));
        $result = $adapter->create_response((object) [], 'secret-test', $this->request('gemini-test'));
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('Hello from Gemini', $result->text);
        $this->assertSame(7, $result->usage->outputtokens);
        $this->assertSame(2, $result->usage->reasoningtokens);
        $this->assertSame('model', $payload['contents'][1]['role']);
        $this->assertSame(512, $payload['generationConfig']['maxOutputTokens']);
        $this->assertSame('secret-test', $mock->getLastRequest()->getHeaderLine('x-goog-api-key'));
        $this->assertStringNotContainsString('secret-test', (string) $mock->getLastRequest()->getUri());
    }

    public function test_gemini_buffered_request_offers_tools_and_replays_tool_round(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'responseId' => 'gemini_tool',
            'modelVersion' => 'gemini-test-001',
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => 'You are 42% done.']]],
            ]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new gemini_chat_adapter(new http_client(['mock' => $mock]));

        $request = new chat_request('gemini-test', [
            new chat_message('user', 'How am I doing?'),
            new chat_message('assistant', '', [new chat_tool_call('call_1', 'course_progress', [])]),
            new chat_message('tool', json_encode(['progresspercent' => 42]), [], 'call_1', 'course_progress'),
        ], '', null, [], [
            new chat_tool('course_progress', 'Get the user progress.', ['type' => 'object', 'properties' => []]),
        ]);
        $adapter->create_response((object) [], 'secret-test', $request);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('course_progress', $payload['tools'][0]['functionDeclarations'][0]['name']);
        $this->assertSame('functionCall', array_key_first($payload['contents'][1]['parts'][0]));
        $this->assertSame('call_1', $payload['contents'][1]['parts'][0]['functionCall']['id']);
        $this->assertSame('functionResponse', array_key_first($payload['contents'][2]['parts'][0]));
        $this->assertSame('course_progress', $payload['contents'][2]['parts'][0]['functionResponse']['name']);
        $this->assertSame(42, $payload['contents'][2]['parts'][0]['functionResponse']['response']['progresspercent']);
    }

    public function test_gemini_buffered_response_parses_a_requested_tool_call(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'responseId' => 'gemini_tool_call',
            'modelVersion' => 'gemini-test-001',
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [[
                    'functionCall' => ['id' => 'call_42', 'name' => 'course_progress', 'args' => ['foo' => 'bar']],
                ]]],
            ]],
            'usageMetadata' => ['promptTokenCount' => 10],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new gemini_chat_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->create_response((object) [], 'secret-test', $this->request('gemini-test'));

        $this->assertSame('tool_call', $result->finishreason);
        $this->assertCount(1, $result->toolcalls);
        $this->assertSame('call_42', $result->toolcalls[0]->id);
        $this->assertSame(['foo' => 'bar'], $result->toolcalls[0]->arguments);
    }

    public function test_gemini_stream_yields_a_tool_call_request_instead_of_completion(): void {
        $body = $this->sse([
            [
                'responseId' => 'gemini_stream_tool',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'functionCall' => ['id' => 'call_stream_1', 'name' => 'course_progress', 'args' => []],
                    ]]],
                ]],
            ],
        ]);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $adapter = new gemini_chat_adapter(new http_client(['mock' => $mock]));

        $events = iterator_to_array($adapter->stream_response(
            (object) [],
            'secret-test',
            $this->request('gemini-test'),
            new null_cancellation()
        ));

        $this->assertSame(
            ['response.started', 'tool_call.requested'],
            array_map(static fn($event): string => $event->type, $events)
        );
        $this->assertSame('call_stream_1', $events[1]->payload['toolcalls'][0]['id']);
        $this->assertSame('course_progress', $events[1]->payload['toolcalls'][0]['name']);
    }

    public function test_openai_sse_uses_the_common_event_contract(): void {
        $body = $this->sse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_test']],
            ['type' => 'response.output_text.delta', 'delta' => 'Hello '],
            ['type' => 'response.output_text.delta', 'delta' => 'world'],
            ['type' => 'response.completed', 'response' => [
                'id' => 'resp_test',
                'usage' => ['input_tokens' => 2, 'output_tokens' => 3],
            ]],
        ]);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));
        $events = iterator_to_array($adapter->stream_response(
            (object) ['nonsecretjson' => '{}'],
            'secret-test',
            $this->request('gpt-test'),
            new null_cancellation()
        ));

        $this->assertSame([
            'response.started', 'text.delta', 'text.delta', 'usage.updated', 'response.completed',
        ], array_column($events, 'type'));
        $this->assertSame([0, 1, 2, 3, 4], array_column($events, 'sequence'));
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);
        $this->assertTrue($payload['stream']);
    }

    public function test_anthropic_sse_is_normalised(): void {
        $body = $this->sse([
            ['type' => 'message_start', 'message' => [
                'id' => 'msg_test', 'usage' => ['input_tokens' => 4],
            ]],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'Claude']],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'],
                'usage' => ['output_tokens' => 2]],
            ['type' => 'message_stop'],
        ]);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $adapter = new anthropic_chat_adapter(new http_client(['mock' => $mock]));
        $events = iterator_to_array($adapter->stream_response(
            (object) [],
            'secret-test',
            $this->request('claude-test'),
            new null_cancellation()
        ));

        $this->assertSame([
            'response.started', 'usage.updated', 'text.delta', 'usage.updated', 'response.completed',
        ], array_column($events, 'type'));
        $this->assertSame('Claude', $events[2]->payload['text']);
        $this->assertSame('stop', $events[4]->payload['finishreason']);
    }

    public function test_gemini_sse_is_normalised(): void {
        $body = $this->sse([
            ['responseId' => 'gem_test', 'candidates' => [[
                'content' => ['parts' => [['text' => 'Gemini ']]],
            ]]],
            ['responseId' => 'gem_test', 'candidates' => [[
                'content' => ['parts' => [['text' => 'stream']]], 'finishReason' => 'STOP',
            ]], 'usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 2]],
        ]);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $adapter = new gemini_chat_adapter(new http_client(['mock' => $mock]));
        $events = iterator_to_array($adapter->stream_response(
            (object) [],
            'secret-test',
            $this->request('gemini-test'),
            new null_cancellation()
        ));

        $this->assertSame([
            'response.started', 'text.delta', 'text.delta', 'usage.updated', 'response.completed',
        ], array_column($events, 'type'));
        $this->assertStringContainsString(
            ':streamGenerateContent?alt=sse',
            (string) $mock->getLastRequest()->getUri()
        );
    }

    public function test_stream_cancellation_is_a_safe_terminal_event(): void {
        $cancellation = new class implements cancellation_interface {
            /**
             * Whether cancellation has been requested.
             */
            public function is_cancelled(): bool {
                return true;
            }

            /**
             * Throw if cancellation has been requested.
             */
            public function throw_if_cancelled(): void {
                throw new cancelled_exception('cancelled');
            }
        };
        $adapter = new openai_chat_adapter(new http_client(['mock' => new MockHandler([])]));
        $events = iterator_to_array($adapter->stream_response(
            (object) ['nonsecretjson' => '{}'],
            'secret-test',
            $this->request('gpt-test'),
            $cancellation
        ));

        $this->assertCount(1, $events);
        $this->assertSame('response.cancelled', $events[0]->type);
        $this->assertSame([], $events[0]->payload);
    }

    public function test_buffered_request_retries_transient_failures_and_succeeds(): void {
        $this->resetAfterTest();
        set_config('maxretries', 2, 'block_aiassistant');
        $mock = new MockHandler([
            new Response(503, [], 'Service unavailable'),
            new Response(200, [], json_encode([
                'id' => 'resp_retry',
                'model' => 'gpt-test',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'Recovered']],
                ]],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->create_response(
            (object) ['nonsecretjson' => '{}'],
            'secret-test',
            $this->request('gpt-test')
        );

        $this->assertSame('Recovered', $result->text);
        $this->assertSame(0, count($mock));
    }

    public function test_buffered_request_does_not_retry_non_transient_failures(): void {
        $this->resetAfterTest();
        set_config('maxretries', 3, 'block_aiassistant');
        $mock = new MockHandler([
            new Response(400, [], 'Bad request'),
            new Response(200, [], json_encode(['id' => 'unused'], JSON_THROW_ON_ERROR)),
        ]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));

        try {
            $adapter->create_response(
                (object) ['nonsecretjson' => '{}'],
                'secret-test',
                $this->request('gpt-test')
            );
            $this->fail('Expected a remote_exception for a non-retryable failure.');
        } catch (remote_exception $exception) {
            $this->assertSame('http_400', $exception->errorcategory);
        }
        $this->assertSame(1, count($mock));
    }

    public function test_openai_buffered_request_offers_tools_and_replays_tool_round(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'resp_tool',
            'model' => 'gpt-test',
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [['type' => 'output_text', 'text' => 'You are 42% done.']],
            ]],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));

        $request = new chat_request('gpt-test', [
            new chat_message('user', 'How am I doing?'),
            new chat_message('assistant', '', [new chat_tool_call('call_1', 'course_progress', [])]),
            new chat_message('tool', json_encode(['progresspercent' => 42]), [], 'call_1'),
        ], '', null, [], [
            new chat_tool('course_progress', 'Get the user progress.', ['type' => 'object', 'properties' => []]),
        ]);
        $adapter->create_response((object) ['nonsecretjson' => '{}'], 'secret-test', $request);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('course_progress', $payload['tools'][0]['name']);
        $this->assertSame('function', $payload['tools'][0]['type']);
        $this->assertSame('function_call', $payload['input'][1]['type']);
        $this->assertSame('call_1', $payload['input'][1]['call_id']);
        $this->assertSame('function_call_output', $payload['input'][2]['type']);
        $this->assertSame('call_1', $payload['input'][2]['call_id']);
        $this->assertStringContainsString('42', $payload['input'][2]['output']);
    }

    public function test_openai_buffered_response_parses_a_requested_tool_call(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'resp_tool_call',
            'model' => 'gpt-test',
            'status' => 'completed',
            'output' => [[
                'type' => 'function_call',
                'call_id' => 'call_42',
                'name' => 'course_progress',
                'arguments' => '{"foo":"bar"}',
            ]],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 0],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));

        $result = $adapter->create_response(
            (object) ['nonsecretjson' => '{}'],
            'secret-test',
            $this->request('gpt-test')
        );

        $this->assertSame('tool_call', $result->finishreason);
        $this->assertCount(1, $result->toolcalls);
        $this->assertSame('call_42', $result->toolcalls[0]->id);
        $this->assertSame('course_progress', $result->toolcalls[0]->name);
        $this->assertSame(['foo' => 'bar'], $result->toolcalls[0]->arguments);
    }

    public function test_openai_stream_yields_a_tool_call_request_instead_of_completion(): void {
        $body = $this->sse([
            ['type' => 'response.created', 'response' => ['id' => 'resp_stream_tool']],
            ['type' => 'response.output_item.done', 'item' => [
                'type' => 'function_call',
                'call_id' => 'call_stream_1',
                'name' => 'course_progress',
                'arguments' => '{}',
            ]],
            ['type' => 'response.completed', 'response' => ['id' => 'resp_stream_tool']],
        ]);
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));

        $events = iterator_to_array($adapter->stream_response(
            (object) ['nonsecretjson' => '{}'],
            'secret-test',
            $this->request('gpt-test'),
            new null_cancellation()
        ));

        $this->assertSame(['response.started', 'tool_call.requested'], array_map(
            static fn($event): string => $event->type,
            $events
        ));
        $this->assertSame('call_stream_1', $events[1]->payload['toolcalls'][0]['id']);
        $this->assertSame('course_progress', $events[1]->payload['toolcalls'][0]['name']);
    }

    public function test_openai_websearch_flag_adds_the_native_tool(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'resp_search', 'model' => 'gpt-test', 'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Answer']]]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new openai_chat_adapter(new http_client(['mock' => $mock]));
        $request = new chat_request('gpt-test', [new chat_message('user', 'Hi')], '', null, [], [], true);

        $adapter->create_response((object) ['nonsecretjson' => '{}'], 'secret-test', $request);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame([['type' => 'web_search']], $payload['tools']);
    }

    public function test_anthropic_websearch_flag_adds_the_native_tool(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'msg_search', 'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => 'Answer']],
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new anthropic_chat_adapter(new http_client(['mock' => $mock]));
        $request = new chat_request('claude-test', [new chat_message('user', 'Hi')], '', null, [], [], true);

        $adapter->create_response((object) [], 'secret-test', $request);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertSame('web_search', $payload['tools'][0]['name']);
    }

    public function test_gemini_websearch_flag_adds_the_native_tool(): void {
        $mock = new MockHandler([new Response(200, [], json_encode([
            'responseId' => 'resp_search', 'modelVersion' => 'gemini-test-001',
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Answer']]]]],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
        ], JSON_THROW_ON_ERROR))]);
        $adapter = new gemini_chat_adapter(new http_client(['mock' => $mock]));
        $request = new chat_request('gemini-test', [new chat_message('user', 'Hi')], '', null, [], [], true);

        $adapter->create_response((object) [], 'secret-test', $request);
        $payload = json_decode((string) $mock->getLastRequest()->getBody(), true);

        $this->assertArrayHasKey('googleSearch', $payload['tools'][0]);
    }

    public function test_chat_manager_exposes_all_initial_providers(): void {
        $manager = new chat_provider_manager();

        $this->assertInstanceOf(openai_chat_adapter::class, $manager->get('openai'));
        $this->assertInstanceOf(anthropic_chat_adapter::class, $manager->get('anthropic'));
        $this->assertInstanceOf(gemini_chat_adapter::class, $manager->get('gemini'));
    }

    /**
     * Build a minimal single-message chat request for the given model.
     * @param string $model
     */
    private function request(string $model): chat_request {
        return new chat_request($model, [
            new chat_message('user', 'Hello'),
            new chat_message('assistant', 'Hi'),
            new chat_message('user', 'Help me'),
        ], 'Course instructions', 512);
    }

    /**
     * Encode a list of decoded event payloads as a raw SSE response body.
     *
     * @param array $events (array<int, array<string, mixed>>.)
     */
    private function sse(array $events): string {
        return implode("\n\n", array_map(
            static fn(array $event): string => 'data: ' . json_encode($event, JSON_THROW_ON_ERROR),
            $events
        )) . "\n\n";
    }
}
