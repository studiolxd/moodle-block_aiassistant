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

use block_aiassistant\local\chat\chat_message;
use block_aiassistant\local\chat\chat_request;
use block_aiassistant\local\chat\chat_response;
use block_aiassistant\local\chat\chat_tool_call;
use block_aiassistant\local\chat\chat_usage;
use block_aiassistant\local\chat\cancelled_exception;
use block_aiassistant\local\chat\response_event;
use block_aiassistant\local\contract\cancellation_interface;
use stdClass;

/**
 * Anthropic Messages API adapter.
 *
 * @package    block_aiassistant
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class anthropic_chat_adapter extends base_chat_adapter {
    /**
     * Return this adapter's provider code.
     */
    public function get_provider_code(): string {
        return 'anthropic';
    }

    /**
     * Generate a buffered chat response.
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     */
    public function create_response(stdClass $connection, string $apikey, chat_request $request): chat_response {
        $data = $this->post_json(
            'https://api.anthropic.com/v1/messages',
            $this->headers($apikey),
            $this->payload($request)
        );
        return $this->normalise_response($data, $request);
    }

    /**
     * Stream a chat response as normalised, ordered provider events.
     * @param stdClass $connection
     * @param string $apikey
     * @param chat_request $request
     * @param cancellation_interface $cancellation
     */
    public function stream_response(
        stdClass $connection,
        string $apikey,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable {
        $sequence = 0;
        $requestid = '';
        $terminal = false;
        /** @var array<int, array{type: string, id?: string, name?: string, json?: string}> $blocks */
        $blocks = [];
        $toolcalls = [];
        try {
            $payload = $this->payload($request);
            $payload['stream'] = true;
            foreach (
                $this->post_sse(
                    'https://api.anthropic.com/v1/messages',
                    $this->headers($apikey),
                    $payload,
                    $cancellation
                ) as $event
            ) {
                $type = (string) ($event['type'] ?? '');
                if ($type === 'message_start') {
                    $requestid = (string) ($event['message']['id'] ?? '');
                    yield new response_event('response.started', $sequence++, [
                        'providerrequestid' => $requestid,
                    ]);
                    $usage = is_array($event['message']['usage'] ?? null) ? $event['message']['usage'] : [];
                    if ($usage) {
                        yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                    }
                } else if ($type === 'content_block_start') {
                    $index = (int) ($event['index'] ?? 0);
                    $block = is_array($event['content_block'] ?? null) ? $event['content_block'] : [];
                    if (($block['type'] ?? '') === 'tool_use') {
                        $blocks[$index] = [
                            'type' => 'tool_use',
                            'id' => (string) ($block['id'] ?? ''),
                            'name' => (string) ($block['name'] ?? ''),
                            'json' => '',
                        ];
                    }
                } else if ($type === 'content_block_delta') {
                    $index = (int) ($event['index'] ?? 0);
                    $delta = is_array($event['delta'] ?? null) ? $event['delta'] : [];
                    if (($delta['type'] ?? '') === 'text_delta') {
                        yield new response_event('text.delta', $sequence++, [
                            'text' => (string) ($delta['text'] ?? ''),
                        ]);
                    } else if (($delta['type'] ?? '') === 'input_json_delta' && isset($blocks[$index])) {
                        $blocks[$index]['json'] .= (string) ($delta['partial_json'] ?? '');
                    }
                } else if ($type === 'content_block_stop') {
                    $index = (int) ($event['index'] ?? 0);
                    $block = $blocks[$index] ?? null;
                    if ($block !== null && $block['type'] === 'tool_use' && $block['id'] !== '' && $block['name'] !== '') {
                        $arguments = json_decode($block['json'] !== '' ? $block['json'] : '{}', true);
                        $toolcalls[] = [
                            'id' => $block['id'],
                            'name' => $block['name'],
                            'arguments' => is_array($arguments) ? $arguments : [],
                        ];
                    }
                } else if ($type === 'message_delta') {
                    $usage = is_array($event['usage'] ?? null) ? $event['usage'] : [];
                    if ($usage) {
                        yield new response_event('usage.updated', $sequence++, $this->usage_payload($usage));
                    }
                } else if ($type === 'message_stop') {
                    if ($toolcalls) {
                        yield new response_event('tool_call.requested', $sequence, ['toolcalls' => $toolcalls]);
                    } else {
                        yield new response_event('response.completed', $sequence++, [
                            'providerrequestid' => $requestid,
                            'finishreason' => 'stop',
                        ]);
                    }
                    $terminal = true;
                } else if ($type === 'error') {
                    yield new response_event('response.failed', $sequence++, ['errorcode' => 'provider_failed']);
                    return;
                }
            }
            if (!$terminal) {
                yield new response_event('response.failed', $sequence, ['errorcode' => 'unexpected_end']);
            }
        } catch (cancelled_exception $exception) {
            yield new response_event('response.cancelled', $sequence);
        } catch (remote_exception $exception) {
            yield new response_event('response.failed', $sequence, ['errorcode' => $exception->errorcategory]);
        }
    }

    /**
     * Build the Anthropic Messages API request headers.
     *
     * @param string $apikey
     * @return array<string, string>
     */
    private function headers(string $apikey): array {
        return ['x-api-key' => $apikey, 'anthropic-version' => '2023-06-01'];
    }

    /**
     * Serialise a normalised chat request into an Anthropic Messages API payload.
     *
     * @param chat_request $request
     * @return array<string, mixed>
     */
    private function payload(chat_request $request): array {
        $payload = [
            'model' => $request->model,
            'max_tokens' => $request->maxoutputtokens ?? 4096,
            'messages' => $this->api_messages($request->messages),
        ];
        if ($request->instructions !== '') {
            $payload['system'] = $request->instructions;
        }
        $tools = array_map(static fn($tool): array => [
            'name' => $tool->name,
            'description' => $tool->description,
            'input_schema' => $tool->parameters,
        ], $request->tools);
        if ($request->websearch) {
            $tools[] = ['type' => 'web_search_20250305', 'name' => 'web_search'];
        }
        if ($tools) {
            $payload['tools'] = $tools;
        }
        return $payload;
    }

    /**
     * Build Anthropic API messages, merging consecutive 'tool' turns into a single
     * user message with multiple tool_result blocks, as the API expects.
     *
     * @param chat_message[] $messages
     * @return array<int, array<string, mixed>>
     */
    private function api_messages(array $messages): array {
        $apimessages = [];
        foreach ($messages as $message) {
            $role = $message->role === 'tool' ? 'user' : $message->role;
            $last = $apimessages ? $apimessages[array_key_last($apimessages)] : null;
            if (
                $message->role === 'tool' && $last !== null && $last['role'] === 'user'
                    && ($last['content'][0]['type'] ?? '') === 'tool_result'
            ) {
                $lastindex = array_key_last($apimessages);
                $apimessages[$lastindex]['content'] = array_merge(
                    $apimessages[$lastindex]['content'],
                    $this->content_blocks($message)
                );
                continue;
            }
            $apimessages[] = ['role' => $role, 'content' => $this->content_blocks($message)];
        }
        return $apimessages;
    }

    /**
     * Convert one normalised message into Anthropic's content-block array.
     *
     * @param chat_message $message
     * @return array<int, array<string, mixed>>
     */
    private function content_blocks(chat_message $message): array {
        if ($message->role === 'tool') {
            return [[
                'type' => 'tool_result',
                'tool_use_id' => $message->toolcallid,
                'content' => $message->text,
            ]];
        }
        if ($message->role === 'assistant' && $message->toolcalls) {
            return array_map(static fn(chat_tool_call $call): array => [
                'type' => 'tool_use',
                'id' => $call->id,
                'name' => $call->name,
                'input' => $call->arguments,
            ], $message->toolcalls);
        }
        return [['type' => 'text', 'text' => $message->text]];
    }

    /**
     * Convert a raw Anthropic Messages API response into a normalised chat response.
     * @param array $data
     * @param chat_request $request
     */
    private function normalise_response(array $data, chat_request $request): chat_response {
        $text = '';
        $toolcalls = [];
        foreach ($data['content'] ?? [] as $content) {
            if (!is_array($content)) {
                continue;
            }
            if (($content['type'] ?? '') === 'text') {
                $text .= (string) ($content['text'] ?? '');
            } else if (
                ($content['type'] ?? '') === 'tool_use'
                    && !empty($content['id']) && !empty($content['name'])
            ) {
                $toolcalls[] = new chat_tool_call(
                    (string) $content['id'],
                    (string) $content['name'],
                    is_array($content['input'] ?? null) ? $content['input'] : []
                );
            }
        }
        if ($text === '' && !$toolcalls) {
            throw new remote_exception('invalid_response');
        }
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        return new chat_response(
            (string) ($data['id'] ?? ''),
            (string) ($data['model'] ?? $request->model),
            $text,
            $toolcalls ? 'tool_call' : $this->finish_reason($data['stop_reason'] ?? null),
            new chat_usage(
                (int) ($usage['input_tokens'] ?? 0)
                    + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                    + (int) ($usage['cache_read_input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['cache_read_input_tokens'] ?? 0),
                (int) ($usage['output_tokens_details']['thinking_tokens'] ?? 0),
                array_filter($usage, static fn($value): bool => is_scalar($value) || $value === null)
            ),
            $toolcalls
        );
    }

    /**
     * Normalise Anthropic's token usage payload into the plugin's common shape.
     *
     * @param array $usage
     * @return array{inputtokens: int, outputtokens: int, cachedtokens: int, reasoningtokens: int}
     */
    private function usage_payload(array $usage): array {
        return [
            'inputtokens' => (int) ($usage['input_tokens'] ?? 0)
                + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                + (int) ($usage['cache_read_input_tokens'] ?? 0),
            'outputtokens' => (int) ($usage['output_tokens'] ?? 0),
            'cachedtokens' => (int) ($usage['cache_read_input_tokens'] ?? 0),
            'reasoningtokens' => (int) ($usage['output_tokens_details']['thinking_tokens'] ?? 0),
        ];
    }
}
